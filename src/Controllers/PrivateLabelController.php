<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Models\FinishedGood;
use SDS\Models\Manufacturer;
use SDS\Models\PrivateLabelItem;
use SDS\Models\RawMaterial;
use SDS\Services\AliasResolver;
use SDS\Services\AuditService;
use SDS\Services\PrivateLabelPublisher;
use SDS\Services\SDSGenerator;

/**
 * PrivateLabelController — manufacturer-scoped private label registry.
 *
 * Private label SDS documents are stored in a separate table
 * (private_label_sds) and are NOT exported by any other utility in the
 * system (bulk export, SDS lookup, SDS book, etc.). They are only
 * accessible from this section.
 *
 * Pages:
 *   /private-label                         manufacturers overview
 *   /private-label/manufacturer/{id}       items of one manufacturer -> latest PDF per language
 *   /private-label/manufacturer/{id}/download-all  those PDFs in one ZIP (active items; every language, or ?lang=es for one)
 *   /private-label/manufacturer/{id}/summary-spreadsheet  Excel list of the active items: code, description,
 *                                          H/P codes and statements, Prop 65 (latest English documents)
 *   /private-label/items/{id}/history      every version of one item
 *   /private-label/documents               flat cross-manufacturer audit view
 *   /private-label/product-info            JSON for the item form (aliases, publish-now state)
 *
 * An item's base product is a finished good or (migration 077, owner
 * 2026-12-21) a raw material (PrivateLabelItem::baseProduct()). A raw
 * material's documents are built from its own data; no SDS is ever made
 * under the raw material's own code for them. The item form's Product box
 * lists both ("fg:N" / "rm:N" option values, eligibleProducts()).
 *
 * Identity (what is printed on the document) is resolved by
 * PrivateLabelPublisher::resolveIdentity() — custom code, then shared
 * alias, then the base product — and frozen into each published
 * row. All publishing goes through PrivateLabelPublisher::republishItems().
 *
 * Permissions: 'private_label' read = browse / download / preview;
 * edit = item CRUD, publish, retire, delete, republish-stale.
 */
class PrivateLabelController
{
    /** Display names for the configured language codes (fallback: upper-cased code). */
    private const LANGUAGE_NAMES = [
        'en' => 'English',
        'es' => 'Spanish',
        'fr' => 'French',
        'de' => 'German',
    ];

    /** Help under "Publish SDS now" when the product cannot be published (no product chosen, or a finished good without a base SDS). */
    private const PUBLISH_HELP_NONE = 'Publish the base SDS for this product first.';

    /* ------------------------------------------------------------------
     *  Overview pages
     * ----------------------------------------------------------------*/

    /**
     * GET /private-label — manufacturers with item / published / stale counts.
     */
    public function index(): void
    {
        $this->requireRead();

        $search    = trim($_GET['search'] ?? '');
        $languages = self::languages();
        $summaries = PrivateLabelItem::manufacturerSummaries($search);

        // Per-manufacturer stale / never-published counts: gather every active
        // item once, then one status pass (one latestByItem query + one
        // fgLatestBaseVersions query for the whole set, and one
        // rawMaterialDataChangedAt() lookup for raw-material items).
        $allItems = [];
        foreach ($summaries as $s) {
            if ((int) ($s['active_count'] ?? 0) === 0) {
                continue;
            }
            foreach (PrivateLabelItem::forManufacturer((int) $s['id'], false, '') as $it) {
                $allItems[] = $it;
            }
        }

        $staleCounts = [];
        $neverCounts = [];
        foreach ($this->buildRows($allItems, $languages) as $row) {
            $mid  = (int) $row['item']['manufacturer_id'];
            $code = $row['status']['code'];
            if ($code === 'stale') {
                $staleCounts[$mid] = ($staleCounts[$mid] ?? 0) + 1;
            } elseif ($code === 'never') {
                $neverCounts[$mid] = ($neverCounts[$mid] ?? 0) + 1;
            }
        }

        view('private-label/index', [
            'pageTitle'   => 'Private Label SDS',
            'summaries'   => $summaries,
            'staleCounts' => $staleCounts,
            'neverCounts' => $neverCounts,
            'search'      => $search,
        ]);
    }

    /**
     * GET /private-label/documents — flat cross-manufacturer audit view
     * (the old index). Shows the frozen identity of every published row.
     */
    public function documents(): void
    {
        $this->requireRead();

        $db = Database::getInstance();

        $search             = trim($_GET['search'] ?? '');
        $manufacturerFilter = (int) ($_GET['manufacturer_id'] ?? 0);
        $fgFilter           = (int) ($_GET['fg_id'] ?? 0);
        $rmFilter           = (int) ($_GET['rm_id'] ?? 0);
        $itemFilter         = (int) ($_GET['item_id'] ?? 0);

        $where  = [];
        $params = [];

        if ($search !== '') {
            $like    = '%' . $search . '%';
            $where[] = '(pl.product_code LIKE ? OR pl.product_description LIKE ? OR fg.product_code LIKE ?'
                     . ' OR fg.description LIKE ? OR rm.internal_code LIKE ? OR rm.supplier_product_name LIKE ?'
                     . ' OR a.customer_code LIKE ? OR m.name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
        }
        if ($manufacturerFilter > 0) {
            $where[]  = 'pl.manufacturer_id = ?';
            $params[] = $manufacturerFilter;
        }
        if ($fgFilter > 0) {
            $where[]  = 'pl.finished_good_id = ?';
            $params[] = $fgFilter;
        }
        if ($rmFilter > 0) {
            // Before migration 077 no document is made from a raw material.
            if (PrivateLabelItem::hasRawMaterialColumn($db)) {
                $where[]  = 'pl.raw_material_id = ?';
                $params[] = $rmFilter;
            } else {
                $where[] = '1 = 0';
            }
        }
        if ($itemFilter > 0) {
            $where[]  = 'pl.item_id = ?';
            $params[] = $itemFilter;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // The base product is a finished good or (migration 077) a raw material.
        $items = $db->fetchAll(
            "SELECT pl.*,
                    fg.product_code AS fg_product_code, fg.description AS fg_description,
                    rm.internal_code AS rm_internal_code, rm.supplier_product_name AS rm_description,
                    m.name AS manufacturer_name,
                    a.customer_code AS alias_code, a.description AS alias_description,
                    u.display_name AS published_by_name
             FROM private_label_sds pl
             LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id
             " . PrivateLabelItem::rawMaterialJoin('pl', $db) . "
             JOIN manufacturers m ON m.id = pl.manufacturer_id
             LEFT JOIN aliases a ON a.id = pl.alias_id
             LEFT JOIN users u ON u.id = pl.published_by
             {$whereSQL}
             ORDER BY m.name ASC,
                      COALESCE(pl.product_code, a.customer_code, fg.product_code, rm.internal_code) ASC,
                      pl.item_id ASC, pl.version DESC, pl.language ASC",
            $params
        );

        foreach ($items as &$row) {
            $row['display_code']        = self::frozenCode($row);
            $row['display_description'] = self::frozenDescription($row);
            $row['base']                = PrivateLabelItem::baseProduct($row);
        }
        unset($row);

        view('private-label/documents', [
            'pageTitle'          => 'Private Label SDS — All Documents',
            'items'              => $items,
            'manufacturers'      => Manufacturer::all(),
            'search'             => $search,
            'manufacturerFilter' => $manufacturerFilter,
            'fgFilter'           => $fgFilter,
            'rmFilter'           => $rmFilter,
            'itemFilter'         => $itemFilter,
        ]);
    }

    /**
     * GET /private-label/create — the old create page. Bookmark safety:
     * items are now created from a manufacturer page.
     */
    public function legacyCreate(): void
    {
        $this->requireRead();

        $_SESSION['_flash']['info'] = 'Private label documents are now managed per manufacturer: pick a manufacturer, then use "Add item".';
        redirect('/private-label');
    }

    /**
     * GET /private-label/aliases-for-fg?fg_id=N — JSON [{id, code, description}]
     * of the shared aliases whose base code is the finished good's product
     * code, deduplicated by base code (pack extension stripped).
     * Superseded by productInfo() (migration 077); kept for item forms
     * still open in a browser from before the update.
     */
    public function aliasesForFg(): void
    {
        header('Content-Type: application/json');

        if (!can_read('private_label')) {
            http_response_code(403);
            echo json_encode(['error' => 'Permission denied']);
            return;
        }

        $fgId = (int) ($_GET['fg_id'] ?? 0);
        echo json_encode(self::aliasOptionsForFg($fgId), JSON_UNESCAPED_UNICODE);
    }

    /**
     * GET /private-label/product-info?product=fg:N|rm:N[&prefer_alias_id=N]
     * — JSON for the item form when a product is chosen: its shared aliases,
     * whether "Publish SDS now" can publish it and the help text under that
     * box (productInfoFor()).
     */
    public function productInfo(): void
    {
        header('Content-Type: application/json');

        if (!can_read('private_label')) {
            http_response_code(403);
            echo json_encode(['error' => 'Permission denied']);
            return;
        }

        $key    = PrivateLabelItem::parseProductKey((string) ($_GET['product'] ?? ''));
        $prefer = (int) ($_GET['prefer_alias_id'] ?? 0);
        $info   = $key !== null ? self::productInfoFor($key['kind'], $key['id'], $prefer > 0 ? $prefer : null) : null;
        if ($info === null) {
            http_response_code(404);
            echo json_encode(['error' => 'Please select a valid product.']);
            return;
        }
        echo json_encode($info, JSON_UNESCAPED_UNICODE);
    }

    /**
     * GET /private-label/live-preview — fresh SDS data with the private
     * label identity applied. Accepts item_id (saved item) OR the ad-hoc
     * form fields (product = fg:N | rm:N — finished_good_id=N from older
     * forms —, manufacturer_id, identity_mode, alias_id / borrow_alias_id,
     * custom_code, custom_description) plus lang (default: first configured
     * language). A raw material's preview is built from its own data (what
     * Publish prints) with the manufacturer's identity; why Publish would
     * refuse it is listed among the preview's warnings.
     */
    public function livePreview(): void
    {
        $this->requireRead();

        $languages = self::languages();
        $lang      = (string) ($_GET['lang'] ?? '');
        if (!in_array($lang, $languages, true)) {
            $lang = $languages[0];
        }

        $itemId  = (int) ($_GET['item_id'] ?? 0);
        $backUrl = '/private-label';

        try {
            if ($itemId > 0) {
                $item = PrivateLabelItem::findById($itemId);
                if ($item === null) {
                    throw new \RuntimeException('Private label item not found.');
                }
                $manufacturer = Manufacturer::findById((int) $item['manufacturer_id']);
                if ($manufacturer === null) {
                    throw new \RuntimeException('Manufacturer not found.');
                }
                $base    = PrivateLabelItem::baseProduct($item);
                $backUrl = '/private-label/manufacturer/' . (int) $item['manufacturer_id'];

                // R4 — same refusal as PrivateLabelPublisher::publishOne() and
                // adHocItem(): a CMS sync can re-point the shared alias to a
                // different product (or drop it), and the preview must not show
                // a document the Publish button on the same row would refuse.
                $aliasId = ((int) ($item['alias_id'] ?? 0) > 0) ? (int) $item['alias_id'] : null;
                if ($aliasId !== null) {
                    $aliasBase = $item['alias_internal_code_base'] ?? null;
                    if ($aliasBase === null) {
                        throw new \RuntimeException('Shared alias #' . $aliasId . ' not found.');
                    }
                    if (!PrivateLabelItem::aliasBelongsTo($base, (string) $aliasBase)) {
                        throw new \RuntimeException(
                            'Shared alias ' . \SDS\Services\PackExtensions::strip((string) ($item['alias_customer_code'] ?? ('#' . $aliasId)))
                            . ' no longer belongs to ' . $base['code'] . '.'
                        );
                    }
                }
            } else {
                $manufacturerId = (int) ($_GET['manufacturer_id'] ?? 0);

                $manufacturer = $manufacturerId > 0 ? Manufacturer::findById($manufacturerId) : null;
                if ($manufacturer === null) {
                    throw new \RuntimeException('Please select a valid manufacturer.');
                }
                $backUrl = '/private-label/manufacturer/' . $manufacturerId;

                // product=fg:N|rm:N; finished_good_id=N from a form opened before migration 077.
                $key     = PrivateLabelItem::parseProductKey((string) ($_GET['product'] ?? $_GET['finished_good_id'] ?? ''));
                $product = $key !== null ? PrivateLabelItem::productRow($key['kind'], $key['id']) : null;
                if ($product === null) {
                    throw new \RuntimeException('Please select a valid product.');
                }

                $item = $this->adHocItem($product, $manufacturer, $_GET);
                $base = PrivateLabelItem::baseProduct($item);
            }

            $identity = PrivateLabelPublisher::resolveIdentity($item);

            $generator = new SDSGenerator();
            $blockNote = null;
            if ($base['kind'] === 'rm') {
                // Built from the raw material's own data, as Publish builds it
                // (PrivateLabelPublisher: computeBaseForResaleRawMaterial() +
                // generateFromBase()); refused like SDSController::previewResale()
                // when it is marked No SDS required.
                $rm = RawMaterial::findById($base['id']);
                if ($rm === null) {
                    throw new \RuntimeException('Raw material #' . $base['id'] . ' not found.');
                }
                if (RawMaterial::isSdsNotRequired($rm)) {
                    throw new \RuntimeException(RawMaterial::sdsNotRequiredMessage((string) ($rm['internal_code'] ?? '')));
                }
                $sdsData   = $generator->generateForResaleRawMaterial($base['id'], $lang);
                $blockNote = PrivateLabelPublisher::rawMaterialBlock($rm, Database::getInstance());
            } else {
                $sdsData = $generator->generate($base['id'], $lang);
            }
            $sdsData = SDSGenerator::createPrivateLabelVariant(
                $sdsData,
                $identity['code'],
                $identity['description'],
                Manufacturer::toCompanyInfo($manufacturer)
            );
            if ($blockNote !== null) {
                // Why Publish would refuse this item now (PrivateLabelPublisher::rawMaterialBlock()).
                $sdsData['warnings'][] = 'Publish refuses this item now: ' . $blockNote;
            }
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Private label preview failed: ' . $e->getMessage();
            redirect($backUrl);
        }

        // Audit #38 — the preview is the real PDF (see SDSPreviewResponse).
        $mode = \SDS\Services\SDSPreviewResponse::mode($_GET);
        if ($mode === \SDS\Services\SDSPreviewResponse::MODE_PDF) {
            try {
                $bytes = (new \SDS\Services\PDFService())->generateString($sdsData);
            } catch (\Throwable $e) {
                $_SESSION['_flash']['error'] = 'Private label preview failed: ' . $e->getMessage();
                redirect($backUrl);
            }
            // A draft: {Manufacturer}_{code}_DRAFT[_{lang}]_SDS.pdf, the name printed on it.
            \SDS\Services\SDSPreviewResponse::send($bytes, \SDS\Services\SDSPreviewResponse::filename(
                $sdsData,
                \SDS\Services\SdsFileName::printedManufacturer($sdsData, (string) ($manufacturer['name'] ?? ''))
            ));
        }

        view($mode === \SDS\Services\SDSPreviewResponse::MODE_HTML ? 'sds/preview' : 'sds/preview-pdf', [
            'pageTitle'      => 'Private Label SDS Live Preview (' . strtoupper($lang) . '): '
                                . $identity['code'] . ' / ' . $manufacturer['name'],
            'finishedGood'   => ['product_code' => $identity['code']],
            'sds'            => $sdsData,
            'language'       => $lang,
            'privateLabelId' => 0,
            'backUrl'        => $backUrl,
            'backLabel'      => 'Back to ' . $manufacturer['name'],
        ]);
    }

    /* ------------------------------------------------------------------
     *  Manufacturer page
     * ----------------------------------------------------------------*/

    /**
     * GET /private-label/manufacturer/{id} — items with the latest PDF per
     * language and a staleness badge.
     */
    public function manufacturer(string $id): void
    {
        $this->requireRead();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }

        $search      = trim($_GET['search'] ?? '');
        $showRetired = !empty($_GET['show_retired']);
        $languages   = self::languages();

        $items = PrivateLabelItem::forManufacturer($mid, $showRetired, $search);
        $rows  = $this->buildRows($items, $languages, true);

        // "Republish stale (n)" acts on every active item of the manufacturer
        // regardless of the search box, so n is counted on the unfiltered set.
        $countRows = $search === ''
            ? $rows
            : $this->buildRows(PrivateLabelItem::forManufacturer($mid, false, ''), $languages);
        $staleCount = 0;
        // PDFs in "Download all (.zip)", per language: every active item (PrivateLabelZip)
        $zipCounts  = array_fill_keys($languages, 0);
        foreach ($countRows as $r) {
            if ((int) $r['item']['is_active'] !== 1) {
                continue;
            }
            if (in_array($r['status']['code'], ['stale', 'never'], true)) {
                $staleCount++;
            }
            foreach ($languages as $lang) {
                $pl = $r['langs'][$lang] ?? null;
                if ($pl !== null && (string) ($pl['status'] ?? '') === 'published' && (string) ($pl['pdf_path'] ?? '') !== '') {
                    $zipCounts[$lang]++;
                }
            }
        }

        view('private-label/manufacturer', [
            'pageTitle'    => 'Private Label: ' . $manufacturer['name'],
            'manufacturer' => $manufacturer,
            'rows'         => $rows,
            'languages'    => $languages,
            'langNames'    => self::languageNames($languages),
            'search'       => $search,
            'showRetired'  => $showRetired,
            'staleCount'   => $staleCount,
            'zipCounts'    => $zipCounts,
        ]);
    }

    /* ------------------------------------------------------------------
     *  Item CRUD
     * ----------------------------------------------------------------*/

    /**
     * GET /private-label/manufacturer/{id}/items/create
     */
    public function createItem(string $id): void
    {
        $this->requireEdit();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }

        $languages = self::languages();
        $products  = self::eligibleProducts();
        // A finished good's "Publish SDS now" state is known as soon as it is
        // picked (its latest base SDS version, on its option), as before
        // migration 077; only a raw material's waits for productInfo().
        $fgIds            = array_values(array_map(static fn (array $p): int => $p['id'], array_filter($products, static fn (array $p): bool => $p['kind'] === 'fg')));
        $fgLatestVersions = $fgIds !== [] ? PrivateLabelItem::fgLatestBaseVersions($fgIds) : [];

        // Redirect-back after a validation error: the product the user had
        // picked (product = fg:N | rm:N; finished_good_id from an older form),
        // with its alias options and publish-now state preloaded (the alias
        // the user had picked stays its base code's representative). The
        // other products' aliases and publish state come per selection from
        // productInfo().
        $old         = $_SESSION['_flash']['_old_input'] ?? [];
        $old         = is_array($old) ? $old : [];
        $oldKey      = PrivateLabelItem::parseProductKey((string) ($old['product'] ?? $old['finished_good_id'] ?? ''));
        $productKey  = '';
        $productInfo = null;
        if ($oldKey !== null) {
            $k = $oldKey['kind'] . ':' . $oldKey['id'];
            foreach ($products as $p) {
                if ($p['key'] === $k) {
                    $productKey = $k;
                    break;
                }
            }
        }
        if ($productKey !== '') {
            $oldAlias    = (int) (($old['identity_mode'] ?? '') === 'custom' ? ($old['borrow_alias_id'] ?? 0) : ($old['alias_id'] ?? 0));
            $productInfo = self::productInfoFor($oldKey['kind'], $oldKey['id'], $oldAlias > 0 ? $oldAlias : null);
        }

        view('private-label/item-form', [
            'pageTitle'       => 'Add Private Label Item — ' . $manufacturer['name'],
            'mode'            => 'create',
            'item'            => null,
            'manufacturer'    => $manufacturer,
            'product'         => null,
            'products'        => $products,
            'productKey'      => $productKey,
            'productInfo'     => $productInfo,
            'fgLatestVersions' => $fgLatestVersions,
            'publishHelpFg'   => self::fgPublishHelp(),
            'publishHelpNone' => self::PUBLISH_HELP_NONE,
            'languages'       => $languages,
            'langNames'       => self::languageNames($languages),
            'identity'        => null,
            'identityMode'    => 'base',
        ]);
    }

    /**
     * POST /private-label/manufacturer/{id}/items
     */
    public function storeItem(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }

        $formUrl = '/private-label/manufacturer/' . $mid . '/items/create';
        $listUrl = '/private-label/manufacturer/' . $mid;

        // product = fg:N | rm:N (migration 077); finished_good_id=N from a form opened before the update.
        $key     = PrivateLabelItem::parseProductKey((string) ($_POST['product'] ?? $_POST['finished_good_id'] ?? ''));
        $product = $key !== null ? PrivateLabelItem::productRow($key['kind'], $key['id']) : null;
        if ($product === null) {
            $this->failBack('Please select a valid product.', $formUrl);
        }
        $isRm   = $product['kind'] === 'rm';
        $baseId = (int) $product['id'];
        $base   = PrivateLabelItem::baseProduct(PrivateLabelItem::joinedBaseKeys($product));

        $fields = $this->identityFields($_POST);
        $notes  = trim((string) ($_POST['notes'] ?? ''));

        $data = [
            'manufacturer_id'    => $mid,
            'finished_good_id'   => $isRm ? null : $baseId,
            'raw_material_id'    => $isRm ? $baseId : null,
            'identity_mode'      => $fields['identity_mode'],
            'alias_id'           => $fields['alias_id'],
            'custom_code'        => $fields['custom_code'],
            'custom_description' => $fields['custom_description'],
            'is_active'          => 1,
            'auto_republish'     => !empty($_POST['auto_republish']) ? 1 : 0,
            'notes'              => $notes !== '' ? $notes : null,
            'created_by'         => current_user_id(),
        ];

        $newId = 0;
        try {
            $error = PrivateLabelItem::validate($data, $product);
            if ($error !== null) {
                $this->failBack($error, $formUrl);
            }

            $createData = $data;
            unset($createData['identity_mode']);
            $newId = PrivateLabelItem::create($createData);
        } catch (\PDOException $e) {
            $this->failBack(self::pdoMessage($e), $formUrl);
        } catch (\Throwable $e) {
            $this->failBack($e->getMessage(), $formUrl);
        }

        // A finished-good item's audit data is as before migration 077; a
        // raw-material item names its raw material instead.
        AuditService::log('private_label_item', (string) $newId, 'create', [
            'manufacturer_id'    => $mid,
            'manufacturer'       => $manufacturer['name'],
            'finished_good_id'   => $isRm ? null : $baseId,
        ] + ($isRm ? [
            'raw_material_id'    => $baseId,
            'rm_internal_code'   => $base['code'],
        ] : [
            'fg_product_code'    => $product['product_code'],
        ]) + [
            'identity_mode'      => $fields['identity_mode'],
            'alias_id'           => $fields['alias_id'],
            'custom_code'        => $fields['custom_code'],
            'custom_description' => $fields['custom_description'],
            'auto_republish'     => $data['auto_republish'],
            'notes'              => $data['notes'],
        ]);

        $success = 'Item saved.';
        $warning = null;

        if (!empty($_POST['publish_now'])) {
            $result = (new PrivateLabelPublisher())->republishItems(
                [$newId],
                current_user_id(),
                'Initial private label SDS',
                'item_create'
            );
            [$ok, $problems] = $this->summarisePublish($result, self::languages());
            if ($ok !== null) {
                $success = 'Item saved (' . $ok . ').';
            }
            if ($problems !== null) {
                $warning = 'Private label SDS not published: ' . $problems;
            }
        }

        $_SESSION['_flash']['success'] = $success;
        if ($warning !== null) {
            $_SESSION['_flash']['warning'] = $warning;
        }
        redirect($listUrl);
    }

    /**
     * GET /private-label/items/{id}/edit
     */
    public function editItem(string $id): void
    {
        $this->requireEdit();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $manufacturer = Manufacturer::findById((int) $item['manufacturer_id']);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }

        // The base product (finished good or raw material) never changes on
        // edit; its aliases and publish-now state as productInfo() gives them.
        // The stored alias_id is preferred as its base code's representative.
        $base      = PrivateLabelItem::baseProduct($item);
        $languages = self::languages();

        view('private-label/item-form', [
            'pageTitle'       => 'Edit Private Label Item — ' . $manufacturer['name'],
            'mode'            => 'edit',
            'item'            => $item,
            'manufacturer'    => $manufacturer,
            'product'         => $base,
            'products'        => [],
            'productKey'      => $base['kind'] . ':' . $base['id'],
            'productInfo'     => self::productInfoFor(
                $base['kind'],
                $base['id'],
                $item['alias_id'] !== null ? (int) $item['alias_id'] : null
            ),
            'publishHelpNone' => self::PUBLISH_HELP_NONE,
            'languages'       => $languages,
            'langNames'       => self::languageNames($languages),
            'identity'        => PrivateLabelPublisher::resolveIdentity($item),
            'identityMode'    => self::identityModeOf($item),
        ]);
    }

    /**
     * POST /private-label/items/{id}
     */
    public function updateItem(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $mid     = (int) $item['manufacturer_id'];
        $formUrl = '/private-label/items/' . $itemId . '/edit';
        $listUrl = '/private-label/manufacturer/' . $mid;

        // The base product is immutable on edit (history must not be
        // re-pointed): any posted product / finished_good_id is ignored.
        $base    = PrivateLabelItem::baseProduct($item);
        $isRm    = $base['kind'] === 'rm';
        $product = PrivateLabelItem::productRow($base['kind'], $base['id']);
        if ($product === null) {
            $this->failBack('The base product for this item no longer exists.', $formUrl);
        }

        $fields = $this->identityFields($_POST);
        $notes  = trim((string) ($_POST['notes'] ?? ''));

        $updateData = [
            'alias_id'           => $fields['alias_id'],
            'custom_code'        => $fields['custom_code'],
            'custom_description' => $fields['custom_description'],
            'auto_republish'     => !empty($_POST['auto_republish']) ? 1 : 0,
            'notes'              => $notes !== '' ? $notes : null,
        ];

        $data = $updateData + [
            'manufacturer_id'  => $mid,
            'finished_good_id' => $isRm ? null : $base['id'],
            'raw_material_id'  => $isRm ? $base['id'] : null,
            'identity_mode'    => $fields['identity_mode'],
            'is_active'        => (int) $item['is_active'],
        ];

        try {
            $error = PrivateLabelItem::validate($data, $product, $itemId);
            if ($error !== null) {
                $this->failBack($error, $formUrl);
            }
            PrivateLabelItem::update($itemId, $updateData);
        } catch (\PDOException $e) {
            $this->failBack(self::pdoMessage($e), $formUrl);
        } catch (\Throwable $e) {
            $this->failBack($e->getMessage(), $formUrl);
        }

        $before = [];
        foreach (array_keys($updateData) as $col) {
            $before[$col] = $item[$col] ?? null;
        }
        $diff = AuditService::diff($before, $updateData);
        AuditService::log('private_label_item', (string) $itemId, 'update', [
            'manufacturer_id'  => $mid,
            'finished_good_id' => $isRm ? null : $base['id'],
        ] + ($isRm ? ['raw_material_id' => $base['id']] : []) + [
            'changes'          => $diff,
        ]);

        $identityChanged = isset($diff['alias_id']) || isset($diff['custom_code']) || isset($diff['custom_description']);

        $success = 'Item updated.';
        $warning = null;

        if (!empty($_POST['publish_now'])) {
            $result = (new PrivateLabelPublisher())->republishItems(
                [$itemId],
                current_user_id(),
                'Republished after identity change',
                'item_edit'
            );
            [$ok, $problems] = $this->summarisePublish($result, self::languages());
            if ($ok !== null) {
                $success = 'Item updated (' . $ok . ').';
            }
            if ($problems !== null) {
                $warning = 'Private label SDS not published: ' . $problems;
            }
        } elseif ($identityChanged) {
            $success .= ' The identity changed, so the item is marked stale until it is republished.';
        }

        $_SESSION['_flash']['success'] = $success;
        if ($warning !== null) {
            $_SESSION['_flash']['warning'] = $warning;
        }
        redirect($listUrl);
    }

    /**
     * POST /private-label/items/{id}/publish — explicit republish of one
     * item (frozen auto_republish = 0 items included: operator action).
     */
    public function publishItem(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $listUrl = '/private-label/manufacturer/' . (int) $item['manufacturer_id'];
        $code    = PrivateLabelPublisher::resolveIdentity($item)['code'];

        if ((int) $item['is_active'] !== 1) {
            $_SESSION['_flash']['error'] = $code . ' is retired — restore it before publishing.';
            redirect($listUrl);
        }

        $result = (new PrivateLabelPublisher())->republishItems(
            [$itemId],
            current_user_id(),
            'Republished from private label page',
            'manual_item'
        );
        [$ok, $problems] = $this->summarisePublish($result, self::languages());

        if ($ok !== null) {
            $_SESSION['_flash']['success'] = $code . ': ' . $ok;
        }
        if ($problems !== null) {
            $_SESSION['_flash'][$ok === null ? 'error' : 'warning'] = 'Private label SDS not published: ' . $problems;
        }
        redirect($listUrl);
    }

    /**
     * POST /private-label/items/{id}/retire — toggles is_active.
     */
    public function retireItem(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $listUrl   = '/private-label/manufacturer/' . (int) $item['manufacturer_id'];
        $code      = PrivateLabelPublisher::resolveIdentity($item)['code'];
        $newActive = (int) $item['is_active'] === 1 ? 0 : 1;

        try {
            PrivateLabelItem::update($itemId, ['is_active' => $newActive]);
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Could not update item: ' . $e->getMessage();
            redirect($listUrl);
        }

        AuditService::log('private_label_item', (string) $itemId, $newActive === 1 ? 'restore' : 'retire', [
            'manufacturer_id'  => (int) $item['manufacturer_id'],
            'finished_good_id' => $item['finished_good_id'] !== null ? (int) $item['finished_good_id'] : null,
        ] + self::rawMaterialAudit($item) + [
            'code'             => $code,
        ]);

        $_SESSION['_flash']['success'] = $newActive === 1
            ? $code . ' restored.'
            : $code . ' retired — it is excluded from every republish until restored; its history stays downloadable.';
        redirect($listUrl);
    }

    /**
     * POST /private-label/items/{id}/delete — only when the item has no
     * published history (FK RESTRICT would refuse anyway).
     */
    public function deleteItem(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $listUrl = '/private-label/manufacturer/' . (int) $item['manufacturer_id'];
        $code    = PrivateLabelPublisher::resolveIdentity($item)['code'];
        $db      = Database::getInstance();

        $history = $db->fetch(
            "SELECT COUNT(*) AS c FROM private_label_sds WHERE item_id = ?",
            [$itemId]
        );
        if ((int) ($history['c'] ?? 0) > 0) {
            $_SESSION['_flash']['error'] = 'This item has published history — retire it instead.';
            redirect($listUrl);
        }

        try {
            $db->query("DELETE FROM private_label_items WHERE id = ?", [$itemId]);
        } catch (\PDOException $e) {
            $_SESSION['_flash']['error'] = (string) $e->getCode() === '23000'
                ? 'This item has published history — retire it instead.'
                : 'Could not delete item: ' . $e->getMessage();
            redirect($listUrl);
        }

        AuditService::log('private_label_item', (string) $itemId, 'delete', [
            'manufacturer_id'    => (int) $item['manufacturer_id'],
            'finished_good_id'   => $item['finished_good_id'] !== null ? (int) $item['finished_good_id'] : null,
        ] + self::rawMaterialAudit($item) + [
            'alias_id'           => $item['alias_id'] !== null ? (int) $item['alias_id'] : null,
            'custom_code'        => $item['custom_code'],
            'custom_description' => $item['custom_description'],
            'code'               => $code,
        ]);

        $_SESSION['_flash']['success'] = 'Item ' . $code . ' deleted.';
        redirect($listUrl);
    }

    /**
     * GET /private-label/items/{id}/history — every version of one item.
     */
    public function itemHistory(string $id): void
    {
        $this->requireRead();

        $itemId = (int) $id;
        $item   = PrivateLabelItem::findById($itemId);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Private label item not found.';
            redirect('/private-label');
        }

        $languages = self::languages();
        $rows      = $this->buildRows([$item], $languages, true);
        $row       = $rows[$itemId];

        $versions = Database::getInstance()->fetchAll(
            "SELECT pl.*, u.display_name AS published_by_name
             FROM private_label_sds pl
             LEFT JOIN users u ON u.id = pl.published_by
             WHERE pl.item_id = ?
             ORDER BY pl.version DESC, pl.language ASC",
            [$itemId]
        );

        view('private-label/history', [
            'pageTitle' => 'Private Label History: ' . $row['identity']['code'] . ' / ' . ($item['manufacturer_name'] ?? ''),
            'item'      => $item,
            'row'       => $row,
            'versions'  => $versions,
            'languages' => $languages,
            'langNames' => self::languageNames($languages),
        ]);
    }

    /**
     * POST /private-label/manufacturer/{id}/republish-stale — every active
     * item whose status is stale or never published (regardless of
     * auto_republish: the operator asked explicitly).
     */
    public function republishStale(string $id): void
    {
        $this->requireEdit();
        CSRF::validateRequest();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }

        $listUrl   = '/private-label/manufacturer/' . $mid;
        $languages = self::languages();

        $ids = [];
        foreach ($this->buildRows(PrivateLabelItem::forManufacturer($mid, false, ''), $languages) as $row) {
            if ((int) $row['item']['is_active'] === 1 && in_array($row['status']['code'], ['stale', 'never'], true)) {
                $ids[] = (int) $row['item']['id'];
            }
        }

        if ($ids === []) {
            $_SESSION['_flash']['info'] = 'No stale or unpublished private label items for ' . $manufacturer['name'] . '.';
            redirect($listUrl);
        }

        $result = (new PrivateLabelPublisher())->republishItems(
            $ids,
            current_user_id(),
            'Republished (stale) from private label page',
            'manufacturer_republish_stale'
        );

        $published = (int) ($result['published'] ?? 0);
        $problems  = array_merge($result['skipped'] ?? [], $result['failed'] ?? []);

        if ($published > 0) {
            $_SESSION['_flash']['success'] = $published . ' of ' . count($ids) . ' private label item(s) republished for '
                . $manufacturer['name'] . ': ' . implode(', ', array_map('strtoupper', $languages)) . '.';
        }
        if ($problems !== []) {
            $_SESSION['_flash'][$published > 0 ? 'warning' : 'error'] = 'Not republished: ' . implode('; ', $problems);
        }
        redirect($listUrl);
    }

    /* ------------------------------------------------------------------
     *  Document download / preview
     * ----------------------------------------------------------------*/

    /**
     * GET /private-label/{id}/download — streams the stored PDF.
     * File name: the code frozen on the row (never re-resolved) and the
     * manufacturer name printed on the document (SdsFileName::forPrivateLabel()).
     */
    public function download(string $id): void
    {
        $this->requireRead();

        $db      = Database::getInstance();
        // LEFT JOINs: the base product is a finished good or (migration 077) a raw material.
        $version = $db->fetch(
            "SELECT pl.*, fg.product_code AS fg_product_code, fg.description AS fg_description,
                    rm.internal_code AS rm_internal_code, rm.supplier_product_name AS rm_description,
                    m.name AS manufacturer_name,
                    a.customer_code AS alias_code, a.description AS alias_description
             FROM private_label_sds pl
             LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id
             " . PrivateLabelItem::rawMaterialJoin('pl', $db) . "
             JOIN manufacturers m ON m.id = pl.manufacturer_id
             LEFT JOIN aliases a ON a.id = pl.alias_id
             WHERE pl.id = ?",
            [(int) $id]
        );

        if ($version === null) {
            $_SESSION['_flash']['error'] = 'Private label SDS not found.';
            redirect('/private-label');
        }

        $backUrl = '/private-label/manufacturer/' . (int) $version['manufacturer_id'];
        $pdfPath = App::basePath() . '/' . (string) $version['pdf_path'];

        if (empty($version['pdf_path']) || !file_exists($pdfPath)) {
            $_SESSION['_flash']['error'] = 'PDF file not found on disk.';
            redirect($backUrl);
        }

        // Audit the primary key of the row actually served (the route segment
        // is matched as [^/]+ and only cast to int for the lookup above).
        AuditService::log('private_label_sds', (string) (int) $version['id'], 'download', [
            'item_id'         => $version['item_id'] !== null ? (int) $version['item_id'] : null,
            'manufacturer_id' => (int) $version['manufacturer_id'],
            'product_code'    => self::frozenCode($version),
            'version'         => (int) $version['version'],
            'language'        => $version['language'],
        ]);

        // Owner, 2026-12-15: Acme_R1234_SDS.pdf / Acme_R1234_ESP_SDS.pdf —
        // the manufacturer name printed on this document (its snapshot; the
        // live name when none was stored), the frozen code as printed (a
        // custom code keeps its hyphen), "_v{n}" only on an older version.
        $filename = \SDS\Services\SdsFileName::forPrivateLabel(
            $db,
            $version,
            self::frozenCode($version),
            (string) $version['manufacturer_name']
        );

        $disposition = !empty($_COOKIE['sds_pdf_download']) ? 'attachment' : 'inline';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($pdfPath));
        readfile($pdfPath);
        exit;
    }

    /**
     * GET /private-label/manufacturer/{id}/download-all — one ZIP with the
     * latest PDF of every active item in every language, named as each
     * single download is (PrivateLabelZip). ?lang=es (the dropdown next to the
     * button; owner, 2026-12-30): that language only.
     */
    public function downloadAll(string $id): void
    {
        $this->requireRead();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }
        $backUrl = '/private-label/manufacturer/' . $mid;
        $name    = (string) $manufacturer['name'];

        $languages = self::languages();
        $lang      = $_GET['lang'] ?? '';
        $lang      = is_string($lang) ? trim($lang) : '';   // '' = every language
        if ($lang !== '' && !in_array($lang, $languages, true)) {
            $_SESSION['_flash']['error'] = 'That is not one of the SDS languages. Pick a language from the list.';
            redirect($backUrl);
        }
        $langName = $lang === '' ? '' : self::languageNames([$lang])[$lang] . ' ';

        set_time_limit(0);

        $entries = \SDS\Services\PrivateLabelZip::entries(Database::getInstance(), $mid, $name, $lang === '' ? $languages : [$lang]);
        if ($entries === []) {
            $_SESSION['_flash']['info'] = 'No published ' . $langName . 'private label SDSs for ' . $name . ' yet.';
            redirect($backUrl);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pl_zip_');
        try {
            if ($tmp === false) {
                throw new \RuntimeException('no temporary file');
            }
            $count = \SDS\Services\PrivateLabelZip::write($entries, $tmp);
        } catch (\Throwable $e) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            $_SESSION['_flash']['error'] = 'Could not build the ZIP: ' . $e->getMessage() . '.';
            redirect($backUrl);
        }

        AuditService::log('manufacturer', (string) $mid, 'private_label_zip_download', [
            'manufacturer' => $name,
            'language'     => $lang === '' ? 'all' : $lang,
            'files'        => $count,
        ]);

        // Free the session lock: a large ZIP must not hold up the user's other tabs.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $zipName = \SDS\Services\PrivateLabelZip::zipName($name, $mid, date('Y-m-d'), $lang);
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zipName . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /**
     * GET /private-label/manufacturer/{id}/summary-spreadsheet — "Summary
     * Spreadsheet" (owner, 2026-12-21): an .xlsx with one row per active
     * item: code, description, H codes and statements, P codes and
     * statements, Prop 65 warning and chemicals, from its latest published
     * English document (PrivateLabelSummary). Unpublished items are listed
     * as "Not published yet".
     */
    public function summarySpreadsheet(string $id): void
    {
        $this->requireRead();

        $mid          = (int) $id;
        $manufacturer = Manufacturer::findById($mid);
        if ($manufacturer === null) {
            $_SESSION['_flash']['error'] = 'Manufacturer not found.';
            redirect('/private-label');
        }
        $backUrl = '/private-label/manufacturer/' . $mid;
        $name    = (string) $manufacturer['name'];

        set_time_limit(0);

        $rows = \SDS\Services\PrivateLabelSummary::rows(Database::getInstance(), $mid);
        if ($rows === []) {
            $_SESSION['_flash']['info'] = 'No active private label items for ' . $name . ' yet.';
            redirect($backUrl);
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pl_xlsx_');
        try {
            if ($tmp === false) {
                throw new \RuntimeException('no temporary file');
            }
            \SDS\Services\XlsxWriter::write($tmp, 'Summary', \SDS\Services\PrivateLabelSummary::HEADERS, $rows, \SDS\Services\PrivateLabelSummary::WIDTHS);
        } catch (\Throwable $e) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            $_SESSION['_flash']['error'] = 'Could not build the spreadsheet: ' . $e->getMessage() . '.';
            redirect($backUrl);
        }

        AuditService::log('manufacturer', (string) $mid, 'private_label_summary_download', [
            'manufacturer' => $name,
            'items'        => count($rows),
        ]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $fileName = \SDS\Services\PrivateLabelSummary::fileName($name, $mid, date('Y-m-d'));
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /**
     * GET /private-label/{id}/preview — renders the stored snapshot (what
     * the customer received). Falls back to live regeneration only when
     * no snapshot was stored.
     */
    public function preview(string $id): void
    {
        $this->requireRead();

        $db      = Database::getInstance();
        // LEFT JOINs: the base product is a finished good or (migration 077) a raw material.
        $version = $db->fetch(
            "SELECT pl.*, fg.product_code AS fg_product_code, fg.description AS fg_description,
                    rm.internal_code AS rm_internal_code, rm.supplier_product_name AS rm_description,
                    m.name AS manufacturer_name,
                    a.customer_code AS alias_code, a.description AS alias_description
             FROM private_label_sds pl
             LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id
             " . PrivateLabelItem::rawMaterialJoin('pl', $db) . "
             JOIN manufacturers m ON m.id = pl.manufacturer_id
             LEFT JOIN aliases a ON a.id = pl.alias_id
             WHERE pl.id = ?",
            [(int) $id]
        );

        if ($version === null) {
            $_SESSION['_flash']['error'] = 'Private label SDS not found.';
            redirect('/private-label');
        }

        $code        = self::frozenCode($version);
        $description = self::frozenDescription($version);
        $language    = (string) $version['language'];
        $backUrl     = '/private-label/manufacturer/' . (int) $version['manufacturer_id'];

        $sdsData = null;
        if ($version['snapshot_json'] !== null && $version['snapshot_json'] !== '') {
            $decoded = json_decode((string) $version['snapshot_json'], true);
            if (is_array($decoded) && !empty($decoded['sections'])) {
                $sdsData = $decoded;
            }
        }
        $isSnapshot = $sdsData !== null;

        if ($sdsData === null) {
            try {
                $generator = new SDSGenerator();
                // A raw material's private label is built from its own data (migration 077).
                $sdsData   = (int) ($version['raw_material_id'] ?? 0) > 0
                    ? $generator->generateForResaleRawMaterial((int) $version['raw_material_id'], $language)
                    : $generator->generate((int) $version['finished_good_id'], $language);

                $manufacturer = Manufacturer::findById((int) $version['manufacturer_id']);
                $mfgInfo      = $manufacturer !== null ? Manufacturer::toCompanyInfo($manufacturer) : [];

                $sdsData = SDSGenerator::createPrivateLabelVariant($sdsData, $code, $description, $mfgInfo);
                // Audit #69 — a published record regenerated for want of a snapshot
                // shows its own version and effective date, not "Draft".
                if (($version['status'] ?? '') === 'published' && !empty($version['effective_date'])) {
                    $sdsData = SDSGenerator::stampPublishedVersion($sdsData, (int) $version['version'], (string) $version['effective_date']);
                }
            } catch (\Throwable $e) {
                $_SESSION['_flash']['error'] = 'SDS preview failed: ' . $e->getMessage();
                redirect($backUrl);
            }
        }

        // Audit #38 — the preview is the real PDF, rendered from the stored
        // snapshot (or the regenerated data above when none was stored).
        $mode = \SDS\Services\SDSPreviewResponse::mode($_GET);
        if ($mode === \SDS\Services\SDSPreviewResponse::MODE_PDF) {
            try {
                $bytes = (new \SDS\Services\PDFService())->generateString($sdsData);
            } catch (\Throwable $e) {
                $_SESSION['_flash']['error'] = 'SDS preview failed: ' . $e->getMessage();
                redirect($backUrl);
            }
            // A published row previews under its download name (the same
            // call as download(); judged by the row's status, not the
            // snapshot: snapshots stored before 2026-10-08 carry no
            // meta.sds_version). A draft row: {Manufacturer}_{code}_DRAFT_SDS.pdf.
            \SDS\Services\SDSPreviewResponse::send($bytes, \SDS\Services\SdsFileName::forPrivateLabel(
                $db,
                $version,
                $code,
                (string) $version['manufacturer_name']
            ));
        }

        $storedPdfUrl = null;
        if (!empty($version['pdf_path']) && file_exists(App::basePath() . '/' . (string) $version['pdf_path'])) {
            $storedPdfUrl = '/private-label/' . (int) $version['id'] . '/download';
        }

        $livePreviewUrl = null;
        if ($version['item_id'] !== null) {
            $livePreviewUrl = '/private-label/live-preview?item_id=' . (int) $version['item_id']
                            . '&lang=' . rawurlencode($language);
        }

        view($mode === \SDS\Services\SDSPreviewResponse::MODE_HTML ? 'sds/preview' : 'sds/preview-pdf', [
            'pageTitle'      => 'Private Label SDS v' . (int) $version['version'] . ' (' . strtoupper($language) . ') — '
                                . $code . ' / ' . $version['manufacturer_name']
                                . ($isSnapshot ? ' — published snapshot' : ' — regenerated (no snapshot stored)'),
            'finishedGood'   => ['product_code' => $code],
            'sds'            => $sdsData,
            'language'       => $language,
            'privateLabelId' => (int) $id,
            'backUrl'        => $backUrl,
            'backLabel'      => 'Back to ' . $version['manufacturer_name'],
            'livePreviewUrl' => $livePreviewUrl,
            'storedPdfUrl'   => $storedPdfUrl,
        ]);
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    private function requireRead(): void
    {
        if (!can_read('private_label')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/');
        }
    }

    private function requireEdit(): void
    {
        if (!can_edit('private_label')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/private-label');
        }
    }

    /**
     * Flash the error and the submitted input, then redirect back to the form.
     */
    private function failBack(string $message, string $url): never
    {
        $_SESSION['_flash']['error']      = $message;
        $_SESSION['_flash']['_old_input'] = $_POST;
        redirect($url);
    }

    /**
     * Configured SDS languages (never empty).
     *
     * @return list<string>
     */
    private static function languages(): array
    {
        $langs = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        if (!is_array($langs) || $langs === []) {
            return ['en'];
        }
        return array_values(array_map('strval', $langs));
    }

    /**
     * @param  list<string> $languages
     * @return array<string, string>  code => display name
     */
    private static function languageNames(array $languages): array
    {
        $names = [];
        foreach ($languages as $lang) {
            $names[$lang] = self::LANGUAGE_NAMES[$lang] ?? strtoupper($lang);
        }
        return $names;
    }

    /**
     * The item form's Product options (productOptions()):
     *   - finished goods: active with a current formula (validate() enforces
     *     the same);
     *   - raw materials (migration 077; owner, 2026-12-21: "Every raw
     *     material"): every row except those marked No SDS required, and those
     *     whose code before the first hyphen is a finished good with a
     *     current formula (their SDS comes from that finished good, which is
     *     listed itself: PrivateLabelItem::shadowingFinishedGood()). Before
     *     migration 077 only finished goods are listed.
     *
     * @return list<array{key:string,kind:string,id:int,code:string,printed_code:string,description:string,text:string}>
     */
    public static function eligibleProducts(): array
    {
        $db  = Database::getInstance();
        $fgs = $db->fetchAll(
            "SELECT fg.id, fg.product_code, fg.description
             FROM finished_goods fg
             WHERE fg.is_active = 1
               AND EXISTS (SELECT 1 FROM formulas f WHERE f.finished_good_id = fg.id AND f.is_current = 1)
             ORDER BY fg.product_code ASC"
        );

        $rms = [];
        if (PrivateLabelItem::hasRawMaterialColumn($db)) {
            $isResale = RawMaterial::hasIsResaleColumn($db) ? 'rm.is_resale' : '0';
            $rms      = $db->fetchAll(
                "SELECT rm.id, rm.internal_code, rm.supplier_product_name, {$isResale} AS is_resale
                 FROM raw_materials rm
                 WHERE " . RawMaterial::sqlNeedsSds('rm') . "
                   AND TRIM(COALESCE(rm.internal_code, '')) <> ''
                   AND NOT EXISTS (
                       SELECT 1 FROM finished_goods fg
                       INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                       WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, '-', 1)
                   )"
            );
        }

        return self::productOptions($fgs, $rms);
    }

    /**
     * DB-free: one Product list from finished-good rows (id, product_code,
     * description) and raw-material rows (id, internal_code,
     * supplier_product_name, is_resale). searchable-select.js shows only the
     * option text (it flattens optgroups), so the text says the kind:
     *   "R1055 — Blue ink (finished good)"
     *   "DSS0100-20 — Soybean oil (raw material)"   (the full code: pack siblings differ)
     *   "OIL7 — Castor oil (raw material, resale)"  (is_resale)
     * " — description" is left out when the description is blank. Sorted by
     * code (case-insensitive); a finished good first on equal codes.
     *
     * key:          "fg:N" / "rm:N" (the option value, PrivateLabelItem::parseProductKey())
     * code:         the product's own code (FG product_code / full internal_code)
     * printed_code: what the identity prints for it (sds_pack_code(code))
     *
     * @return list<array{key:string,kind:string,id:int,code:string,printed_code:string,description:string,text:string}>
     */
    public static function productOptions(array $fgs, array $rms): array
    {
        $out = [];
        foreach ($fgs as $fg) {
            $code  = (string) ($fg['product_code'] ?? '');
            $desc  = (string) ($fg['description'] ?? '');
            $out[] = [
                'key'          => 'fg:' . (int) $fg['id'],
                'kind'         => 'fg',
                'id'           => (int) $fg['id'],
                'code'         => $code,
                'printed_code' => sds_pack_code($code),
                'description'  => $desc,
                'text'         => self::productText($code, $desc, 'finished good'),
            ];
        }
        foreach ($rms as $rm) {
            $code  = trim((string) ($rm['internal_code'] ?? ''));
            $desc  = trim((string) ($rm['supplier_product_name'] ?? ''));
            $out[] = [
                'key'          => 'rm:' . (int) $rm['id'],
                'kind'         => 'rm',
                'id'           => (int) $rm['id'],
                'code'         => $code,
                'printed_code' => sds_pack_code($code),
                'description'  => $desc,
                'text'         => self::productText($code, $desc, (int) ($rm['is_resale'] ?? 0) === 1 ? 'raw material, resale' : 'raw material'),
            ];
        }

        usort($out, static function (array $a, array $b): int {
            // strcmp, not <=>: two numeric codes must not compare as numbers.
            $byCode = strcmp(strtolower($a['code']), strtolower($b['code']));
            if ($byCode !== 0) {
                return $byCode;
            }
            return [$a['kind'] === 'fg' ? 0 : 1, $a['id']] <=> [$b['kind'] === 'fg' ? 0 : 1, $b['id']];
        });
        return $out;
    }

    /** "CODE — description (label)"; "CODE (label)" when the description is blank. */
    private static function productText(string $code, string $description, string $label): string
    {
        return $code . (trim($description) !== '' ? ' — ' . $description : '') . ' (' . $label . ')';
    }

    /**
     * Item form state for one product (productInfo() JSON; the
     * server-rendered state of the create form after a validation error and
     * of the edit form). null when the product does not exist.
     *
     *   kind, key, code (printed code), aliases (shared aliases it may print:
     *   aliasOptionsForFg() / aliasOptionsForRm()), alias_note (why a raw
     *   material offers none although its base code has aliases),
     *   base_version (a finished good's latest published base SDS; null for a
     *   raw material, which has none), publish_ok ("Publish SDS now" can
     *   publish it), block (why not, for a raw material: PrivateLabelPublisher::
     *   rawMaterialBlock(), the by-hand gates), help (the text under "Publish
     *   SDS now").
     *
     * Finished good: publishable once it has a published base SDS, as before
     * migration 077. Raw material: when the by-hand gates pass (No SDS
     * required, shadowed by a finished good, reviewed); the render gates are
     * only known when Publish generates the documents.
     *
     * @return array{kind:string,key:string,code:string,aliases:list<array{id:int,code:string,description:string}>,alias_note:?string,base_version:?int,publish_ok:bool,block:?string,help:string}|null
     */
    private static function productInfoFor(string $kind, int $id, ?int $preferAliasId): ?array
    {
        $langList = implode(', ', array_map('strtoupper', self::languages()));

        if ($kind === 'fg') {
            $fg = $id > 0 ? FinishedGood::findById($id) : null;
            if ($fg === null) {
                return null;
            }
            $latest = PrivateLabelItem::fgLatestBaseVersions([$id])[$id] ?? null;
            return [
                'kind'         => 'fg',
                'key'          => 'fg:' . $id,
                'code'         => sds_pack_code((string) $fg['product_code']),
                'aliases'      => self::aliasOptionsForFg($id, $preferAliasId),
                'alias_note'   => null,
                'base_version' => $latest,
                'publish_ok'   => $latest !== null,
                'block'        => null,
                'help'         => $latest !== null ? self::fgPublishHelp() : self::PUBLISH_HELP_NONE,
            ];
        }

        if ($kind !== 'rm') {
            return null;
        }
        $rm = $id > 0 ? RawMaterial::findById($id) : null;
        if ($rm === null) {
            return null;
        }
        $db   = Database::getInstance();
        $code = trim((string) ($rm['internal_code'] ?? ''));

        $block = PrivateLabelItem::hasRawMaterialColumn($db)
            ? PrivateLabelPublisher::rawMaterialBlock($rm, $db)
            : 'Raw materials can be chosen once the database update (migration 077) has been applied.';

        return [
            'kind'         => 'rm',
            'key'          => 'rm:' . $id,
            'code'         => sds_pack_code($code),
            'aliases'      => self::aliasOptionsForRm($id, $preferAliasId),
            'alias_note'   => self::rawMaterialAliasNote($rm, $db),
            'base_version' => null,
            'publish_ok'   => $block === null,
            'block'        => $block,
            'help'         => $block ?? ('Generates a PDF for each language (' . $langList . ') from the current data of raw material '
                . ($code !== '' ? $code : '#' . $id) . '. Publishing it makes no SDS under the raw material\'s own code.'),
        ];
    }

    /** "Publish SDS now" help for a finished good with a published base SDS (the text before migration 077). */
    private static function fgPublishHelp(): string
    {
        return 'Generates a PDF for each language (' . implode(', ', array_map('strtoupper', self::languages())) . ') from the latest published base SDS.';
    }

    /** Audit data naming a raw-material item's raw material ([] for a finished-good item: its audit data is as before migration 077). */
    private static function rawMaterialAudit(array $item): array
    {
        $rmId = (int) ($item['raw_material_id'] ?? 0);
        return $rmId > 0 ? ['raw_material_id' => $rmId] : [];
    }

    /**
     * Shared aliases for a finished good, deduplicated by base code
     * (aliasOptionsForBase() of its product code).
     *
     * @return list<array{id:int, code:string, description:string}>
     */
    private static function aliasOptionsForFg(int $fgId, ?int $preferId = null): array
    {
        if ($fgId <= 0) {
            return [];
        }
        $fg = FinishedGood::findById($fgId);
        if ($fg === null) {
            return [];
        }
        return self::aliasOptionsForBase((string) $fg['product_code'], $preferId);
    }

    /**
     * Shared aliases a raw-material item may print (migration 077): those
     * of its code before the first hyphen, and only when they resolve to
     * this very raw material (PrivateLabelItem::aliasBelongsTo(): no
     * finished good with a current formula has that code, and this is the
     * lowest id for it). Otherwise none: a pack sibling's private label
     * never prints an alias that belongs to another product
     * (rawMaterialAliasNote() says whose they are).
     *
     * @return list<array{id:int, code:string, description:string}>
     */
    private static function aliasOptionsForRm(int $rmId, ?int $preferId = null): array
    {
        $rm = $rmId > 0 ? RawMaterial::findById($rmId) : null;
        if ($rm === null) {
            return [];
        }
        $base = PrivateLabelItem::baseProduct(PrivateLabelItem::joinedBaseKeys($rm + ['kind' => 'rm']));
        if ($base['match_code'] === '' || !PrivateLabelItem::aliasBelongsTo($base, $base['match_code'])) {
            return [];
        }
        return self::aliasOptionsForBase($base['match_code'], $preferId);
    }

    /**
     * Why a raw material offers no shared alias although aliases exist for
     * its code before the first hyphen: they resolve to another product
     * (AliasResolver::sourceForBase()). null when it offers its aliases or
     * none exist.
     */
    private static function rawMaterialAliasNote(array $rm, Database $db): ?string
    {
        $code = trim((string) ($rm['internal_code'] ?? ''));
        $base = AliasResolver::stripPack($code);
        if ($base === '' || $db->fetch("SELECT id FROM aliases WHERE internal_code_base = ? LIMIT 1", [$base]) === null) {
            return null;
        }
        $src = AliasResolver::sourceForBase($base, $db);
        if ($src === null || ($src['fg'] === null && (int) $src['rm'] === (int) ($rm['id'] ?? 0))) {
            return null;
        }
        if ($src['fg'] !== null) {
            $fg    = FinishedGood::findById((int) $src['fg']);
            $owner = 'finished good ' . (string) ($fg['product_code'] ?? $base);
        } else {
            $other = RawMaterial::findById((int) $src['rm']);
            $owner = 'raw material ' . (string) ($other['internal_code'] ?? ('#' . (int) $src['rm']));
        }
        return "Aliases of {$base} belong to {$owner}, so none can be printed for this raw material.";
    }

    /**
     * Shared aliases whose internal_code_base is $base, deduplicated by base
     * code.
     *
     * $preferId (the item's stored alias_id on the edit form) is moved to
     * the front of the list before deduplication so it becomes the single
     * representative for its base code. Without this, a CMS sync that adds
     * a pack size sorting before the stored row (e.g. CODE-1G after the
     * item stored CODE-2G) would drop the stored id from the options, the
     * form would force the operator to re-pick the visually identical
     * representative, and that alias_id change would flag the item stale
     * ("identity changed") although nothing printed changed.
     *
     * @return list<array{id:int, code:string, description:string}>
     */
    private static function aliasOptionsForBase(string $base, ?int $preferId = null): array
    {
        $rows = Database::getInstance()->fetchAll(
            "SELECT id, customer_code, description
             FROM aliases
             WHERE internal_code_base = ?
             ORDER BY customer_code ASC",
            [$base]
        );

        if ($preferId !== null && $preferId > 0) {
            foreach ($rows as $idx => $row) {
                if ((int) $row['id'] === $preferId) {
                    unset($rows[$idx]);
                    array_unshift($rows, $row);
                    break;
                }
            }
        }

        $out = [];
        foreach (BulkPublishController::deduplicateAliasesByBaseCode($rows) as $a) {
            $out[] = [
                'id'          => (int) $a['id'],
                // What a shared-alias item prints: PrivateLabelPublisher::resolveIdentity().
                'code'        => sds_pack_code((string) ($a['member_code'] ?? $a['customer_code'])),
                'description' => (string) ($a['description'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Normalise the identity inputs according to identity_mode:
     *   base         -> alias_id NULL, custom_code NULL
     *   shared_alias -> custom_code NULL (alias_id required — validated by the model)
     *   custom       -> custom_code as typed (trimmed, verbatim otherwise);
     *                   alias_id optional ("borrow description"), read from
     *                   borrow_alias_id when present, else alias_id.
     * custom_description applies to every mode. '' -> NULL throughout.
     *
     * @return array{identity_mode:string, alias_id:?int, custom_code:?string, custom_description:?string}
     */
    private function identityFields(array $in): array
    {
        $mode = (string) ($in['identity_mode'] ?? 'base');
        if (!in_array($mode, ['base', 'shared_alias', 'custom'], true)) {
            $mode = 'base';
        }

        $aliasRaw = $in['alias_id'] ?? null;
        if ($mode === 'custom' && isset($in['borrow_alias_id']) && (string) $in['borrow_alias_id'] !== '') {
            $aliasRaw = $in['borrow_alias_id'];
        }
        $aliasId = (int) ($aliasRaw ?? 0);
        $aliasId = $aliasId > 0 ? $aliasId : null;

        $customCode = trim((string) ($in['custom_code'] ?? ''));
        $customDesc = trim((string) ($in['custom_description'] ?? ''));

        if ($mode === 'base') {
            $aliasId    = null;
            $customCode = '';
        } elseif ($mode === 'shared_alias') {
            $customCode = '';
        }

        return [
            'identity_mode'      => $mode,
            'alias_id'           => $aliasId,
            'custom_code'        => $customCode !== '' ? $customCode : null,
            'custom_description' => $customDesc !== '' ? $customDesc : null,
        ];
    }

    /**
     * Identity mode implied by a stored item row (for the edit form radios).
     */
    private static function identityModeOf(array $item): string
    {
        if ($item['custom_code'] !== null && trim((string) $item['custom_code']) !== '') {
            return 'custom';
        }
        if ($item['alias_id'] !== null) {
            return 'shared_alias';
        }
        return 'base';
    }

    /**
     * Build a pseudo "joined row" from ad-hoc form fields so the live
     * preview resolves identity exactly like a saved item would.
     *
     * @param array $product  PrivateLabelItem::productRow(): a finished_goods or raw_materials row plus 'kind'
     */
    private function adHocItem(array $product, array $manufacturer, array $in): array
    {
        $fields = $this->identityFields($in);
        $keys   = PrivateLabelItem::joinedBaseKeys($product);
        $base   = PrivateLabelItem::baseProduct($keys);

        $alias = null;
        if ($fields['alias_id'] !== null) {
            $alias = Database::getInstance()->fetch(
                "SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?",
                [$fields['alias_id']]
            );
            if ($alias === null || !PrivateLabelItem::aliasBelongsTo($base, (string) $alias['internal_code_base'])) {
                throw new \RuntimeException('The selected shared alias does not belong to ' . $base['code'] . '.');
            }
        }

        return [
            'id'                       => 0,
            'manufacturer_id'          => (int) $manufacturer['id'],
            'alias_id'                 => $alias !== null ? (int) $alias['id'] : null,
            'custom_code'              => $fields['custom_code'],
            'custom_description'       => $fields['custom_description'],
            'is_active'                => 1,
            'auto_republish'           => 1,
            'notes'                    => null,
        ] + $keys + [
            'manufacturer_name'        => $manufacturer['name'],
            'manufacturer_updated_at'  => $manufacturer['updated_at'] ?? null,
            'manufacturer_logo_path'   => $manufacturer['logo_path'] ?? null,
            'alias_customer_code'      => $alias['customer_code'] ?? null,
            'alias_description'        => $alias['description'] ?? null,
            'alias_internal_code_base' => $alias['internal_code_base'] ?? null,
        ];
    }

    /**
     * Decorate joined item rows with resolved identity, latest-version data
     * and staleness status. One latestByItem query + one
     * fgLatestBaseVersions query for the whole set; for raw-material items
     * (migration 077) one rawMaterialDataChangedAt() lookup (their staleness
     * input: they have no base sheet) and one query for raw materials
     * shadowed by a finished good.
     *
     * Row keys: item, identity, status, base (PrivateLabelItem::baseProduct()
     * + shadowed_by: the finished good with a current formula whose code the
     * raw material has, else null), latest_*, base_latest_version (a finished
     * good's latest published base SDS; always null for a raw material),
     * langs, preview_id, has_history, bulk_block.
     *
     * $withBulkBlocks: also say why bulk publish skips an active, automatic
     * raw-material item (PrivateLabelPublisher::rawMaterialAutoBlocks(), the
     * automatic gates) in bulk_block (else null). Off for the overview's
     * counts.
     *
     * @return array<int, array>  keyed by item id, in input order
     */
    private function buildRows(array $items, array $languages, bool $withBulkBlocks = false): array
    {
        if ($items === []) {
            return [];
        }

        $itemIds = [];
        $fgIds   = [];
        $rmIds   = [];
        $rmBases = [];
        $autoRm  = [];
        foreach ($items as $it) {
            $itemIds[] = (int) $it['id'];
            $base      = PrivateLabelItem::baseProduct($it);
            if ($base['kind'] === 'rm') {
                $rmIds[$base['id']] = true;
                $rmBases[strtolower($base['match_code'])] = $base['match_code'];
                if ((int) ($it['is_active'] ?? 0) === 1 && (int) ($it['auto_republish'] ?? 0) === 1) {
                    $autoRm[] = $it;
                }
            } else {
                $fgIds[$base['id']] = true;
            }
        }

        $db        = Database::getInstance();
        $latest    = PrivateLabelItem::latestByItem($itemIds);
        $fgLatest  = PrivateLabelItem::fgLatestBaseVersions(array_keys($fgIds));
        $rmChanged = $rmIds !== [] ? PrivateLabelItem::rawMaterialDataChangedAt(array_keys($rmIds), $db) : [];
        $shadowBy  = self::shadowingFinishedGoods(array_values($rmBases), $db);
        $bulkBlock = $withBulkBlocks && $autoRm !== [] ? PrivateLabelPublisher::rawMaterialAutoBlocks($autoRm, $db) : [];

        $rows = [];
        foreach ($items as $it) {
            $id    = (int) $it['id'];
            $base  = PrivateLabelItem::baseProduct($it);
            $isRm  = $base['kind'] === 'rm';
            $langs = $latest[$id] ?? [];

            $fgLatestVersion = !$isRm && isset($fgLatest[$base['id']]) ? (int) $fgLatest[$base['id']] : null;
            $base['shadowed_by'] = $isRm ? ($shadowBy[strtolower($base['match_code'])] ?? null) : null;

            $identity = PrivateLabelPublisher::resolveIdentity($it);
            $status   = $isRm
                ? PrivateLabelItem::status($it, $langs, null, $languages, $rmChanged[$base['id']] ?? null)
                : PrivateLabelItem::status($it, $langs, $fgLatestVersion, $languages);

            // V = max version across languages; date / source / frozen code
            // are taken from the rows at V.
            $v = null;
            foreach ($langs as $plRow) {
                $rv = (int) $plRow['version'];
                if ($v === null || $rv > $v) {
                    $v = $rv;
                }
            }

            $vDate   = null;
            $vSource = null;
            $vCode   = null;
            $vDesc   = null;
            if ($v !== null) {
                foreach ($langs as $plRow) {
                    if ((int) $plRow['version'] !== $v) {
                        continue;
                    }
                    $d = $plRow['published_at'] ?? $plRow['created_at'] ?? null;
                    if ($d !== null && $d !== '' && ($vDate === null || strtotime((string) $d) > strtotime((string) $vDate))) {
                        $vDate = (string) $d;
                    }
                    if ($vSource === null && isset($plRow['source_fg_version']) && $plRow['source_fg_version'] !== null) {
                        $vSource = (int) $plRow['source_fg_version'];
                    }
                    if ($vCode === null && !empty($plRow['product_code'])) {
                        $vCode = (string) $plRow['product_code'];
                    }
                    if ($vDesc === null && !empty($plRow['product_description'])) {
                        $vDesc = (string) $plRow['product_description'];
                    }
                }
            }

            // Preview target: latest row in the first configured language,
            // else the first language that has one.
            $previewId = null;
            foreach ($languages as $lang) {
                if (!empty($langs[$lang]['id'])) {
                    $previewId = (int) $langs[$lang]['id'];
                    break;
                }
            }
            if ($previewId === null) {
                foreach ($langs as $plRow) {
                    if (!empty($plRow['id'])) {
                        $previewId = (int) $plRow['id'];
                        break;
                    }
                }
            }

            $rows[$id] = [
                'item'                     => $it,
                'identity'                 => $identity,
                'status'                   => $status,
                'latest_version'           => $v,
                'latest_date'              => $vDate,
                'latest_source_fg_version' => $vSource,
                'latest_code'              => $vCode,
                'latest_description'       => $vDesc,
                'base'                     => $base,
                'base_latest_version'      => $fgLatestVersion,
                'langs'                    => $langs,
                'preview_id'               => $previewId,
                'has_history'              => $langs !== [],
                'bulk_block'               => $bulkBlock[$id] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * Which of these codes (raw-material codes before the first hyphen) are
     * finished goods with a current formula (PrivateLabelItem::
     * shadowingFinishedGood() for many at once).
     *
     * @param  string[] $bases
     * @return array<string,string>  strtolower(base) => finished good product_code
     */
    private static function shadowingFinishedGoods(array $bases, Database $db): array
    {
        $bases = array_values(array_unique(array_filter(array_map('strval', $bases), static fn (string $b): bool => $b !== '')));
        if ($bases === []) {
            return [];
        }
        $out = [];
        foreach ($db->fetchAll(
            "SELECT DISTINCT fg.product_code
               FROM finished_goods fg
              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.product_code IN (" . implode(',', array_fill(0, count($bases), '?')) . ")",
            $bases
        ) as $r) {
            $out[strtolower((string) $r['product_code'])] = (string) $r['product_code'];
        }
        return $out;
    }

    /**
     * Turn a republishItems() result into [success text|null, problems text|null].
     *
     * @return array{0:?string, 1:?string}
     */
    private function summarisePublish(array $result, array $languages): array
    {
        $published = (int) ($result['published'] ?? 0);
        $versions  = $result['versions'] ?? [];
        $problems  = array_merge($result['skipped'] ?? [], $result['failed'] ?? []);
        $langList  = implode(', ', array_map('strtoupper', $languages));

        $success = null;
        if ($published > 0) {
            if (count($versions) === 1) {
                $success = 'private label SDS v' . (int) reset($versions) . ' published: ' . $langList;
            } else {
                $success = $published . ' private label SDS published: ' . $langList;
            }
        }

        return [$success, $problems !== [] ? implode('; ', $problems) : null];
    }

    /**
     * Friendly message for a PDOException raised by a registry write.
     */
    private static function pdoMessage(\PDOException $e): string
    {
        if ((string) $e->getCode() === '23000') {
            return 'This manufacturer already has an item with that code / alias / base product.';
        }
        return 'Database error: ' . $e->getMessage();
    }

    /**
     * The product code printed on a private_label_sds row: the frozen
     * pl.product_code, falling back (legacy rows) to the alias code without
     * its pack size (pack extension list), then the FG product code. Expects
     * the row joined with alias_code and fg_product_code.
     */
    public static function frozenCode(array $pl): string
    {
        if (isset($pl['product_code']) && $pl['product_code'] !== null && $pl['product_code'] !== '') {
            return (string) $pl['product_code'];
        }
        if (!empty($pl['alias_code'])) {
            return \SDS\Services\PackExtensions::strip((string) $pl['alias_code']);
        }
        return (string) ($pl['fg_product_code'] ?? '');
    }

    /**
     * The description printed on a private_label_sds row (frozen, with the
     * same legacy fallbacks as frozenCode()).
     */
    public static function frozenDescription(array $pl): string
    {
        if (isset($pl['product_description']) && $pl['product_description'] !== null && $pl['product_description'] !== '') {
            return (string) $pl['product_description'];
        }
        if (!empty($pl['alias_description'])) {
            return (string) $pl['alias_description'];
        }
        return (string) ($pl['fg_description'] ?? '');
    }
}
