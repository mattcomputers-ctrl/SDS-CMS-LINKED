<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\FinishedGood;
use SDS\Models\LabelTemplate;
use SDS\Models\Manufacturer;
use SDS\Models\PrivateLabelItem;
use SDS\Services\AliasResolver;
use SDS\Services\PrivateLabelPublisher;
use SDS\Services\SDSGenerator;
use SDS\Services\SDSReadinessService;
use SDS\Services\LabelPDFService;
use SDS\Services\SpanishLabel;
use SDS\Services\SpanishLabelLists;

class LabelController
{
    public function index(): void
    {
        if (!can_read('labels')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to access GHS Labels.';
            redirect('/');
        }

        $db = Database::getInstance();

        // Unified product search: one list of every printable target, all
        // under our own codes: finished goods and resale raw materials. GHS
        // (manufacturing) labels never show an alias (owner, 2026-12-17:
        // "manufacturing labels (GHS labels) should not contain aliases"), so
        // customer codes are not listed; resolveLabelTarget() refuses one. Each
        // entry carries the fields the generate() endpoint needs: an FG id
        // (formula products) or a resale code (raw materials).
        // A direct query is used instead of FinishedGood::all() so the list
        // isn't capped at the model's 100-row pagination limit.
        $finishedGoods = $db->fetchAll(
            "SELECT id, product_code, description
             FROM finished_goods
             WHERE is_active = 1
             ORDER BY product_code ASC"
        );

        $rawMaterials = $db->fetchAll(
            "SELECT id, internal_code, supplier_product_name
             FROM raw_materials
             ORDER BY internal_code ASC"
        );

        $products = [];

        // Migration 064: bases whose representative raw material is marked
        // "No SDS required" (non-chemicals) get no GHS label, so those raw
        // materials are not offered. Keys from RawMaterial::baseKey(); a
        // finished good with a current formula is never in the set. generate()
        // refuses them too.
        $noSdsBases = \SDS\Models\RawMaterial::sdsNotRequiredBases($db);

        foreach ($finishedGoods as $fg) {
            $products[] = [
                'type'        => 'fg',
                'fg_id'       => (int) $fg['id'],
                'resale_code' => '',
                'code'        => $fg['product_code'],
                'description' => $fg['description'],
            ];
        }

        // Resale raw materials: printable directly under their own code.
        // Dedupe by base code — pack variants (DSS0100, DSS0100-20) share
        // hazard data and print identical labels. generate() finds the raw
        // material by the code before the first hyphen (the first by id,
        // AliasResolver::resolveByRawMaterialCode()); the entry shows the code
        // that raw material's label and SDS print, its code without the pack
        // size (KT25-024U-01HA for KT25-024U-01HA-5GR, not KT25).
        $rmEntries = self::rawMaterialEntries($rawMaterials);
        foreach ($rmEntries as $entry) {
            if (isset($noSdsBases[\SDS\Models\RawMaterial::baseKey($entry['resale_code'])])) {
                continue;
            }
            $products[] = $entry;
        }

        // Archived templates are not offered (owner, 2026-12-23).
        $allTemplates = LabelTemplate::all();
        $templates = array_values(array_filter($allTemplates, static fn(array $t): bool => !LabelTemplate::isArchived($t)));

        // Load net weight unit options from admin settings
        $unitRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'label.net_weight_units'");
        $netWeightUnits = [];
        if ($unitRow && trim($unitRow['value']) !== '') {
            $netWeightUnits = array_filter(array_map('trim', explode("\n", $unitRow['value'])), 'strlen');
        }

        $manufacturers = Manufacturer::all();

        // Company name (from admin settings, falling back to config) so the
        // manufacturer dropdown's option for us reads as the real company.
        // The default is no manufacturer (owner, 2026-12-23).
        $companyRow  = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.name'");
        $companyName = ($companyRow['value'] ?? '') !== ''
            ? $companyRow['value']
            : App::config('company.name', 'Company default');

        // A customer code (alias) refused by generate(), shown once with a
        // link to our own code's label (/labels?code=..., which selects it).
        // /labels?code= with a customer code says the same.
        $aliasRefusal = $_SESSION['label_alias_refused'] ?? null;
        unset($_SESSION['label_alias_refused']);
        $selectedCode = trim((string) ($_GET['code'] ?? ''));
        if ($selectedCode !== '' && !is_array($aliasRefusal)
            && !in_array(mb_strtoupper($selectedCode), array_map(static fn(array $p): string => mb_strtoupper((string) $p['code']), $products), true)) {
            $aliasRefusal = self::resolveLabelTarget($selectedCode)['refused'] ?? null;
        }

        // Mexico / South America labels (Spanish, OL835 only; owner,
        // 2026-12-17/18): the box shows only while an OL835 template is
        // picked; its lists need migration 076.
        $esAvailable = SpanishLabelLists::available($db);

        view('labels/index', [
            'pageTitle'      => 'GHS Labels',
            'products'       => $products,
            'selectedCode'   => $selectedCode,
            'aliasRefusal'   => is_array($aliasRefusal) ? $aliasRefusal : null,
            'templates'      => $templates,
            'netWeightUnits' => $netWeightUnits,
            'manufacturers'  => $manufacturers,
            'colorOptions'   => LabelPDFService::colorOptions(),
            'colorHex'       => LabelPDFService::colorHex(),
            'companyName'    => $companyName,
            'esTemplateIds'  => array_values(array_map(static fn(array $t): int => (int) $t['id'], array_filter($templates, [SpanishLabel::class, 'isTemplate']))),
            'esArchived'     => array_filter(array_filter($allTemplates, [LabelTemplate::class, 'isArchived']), [SpanishLabel::class, 'isTemplate']) !== [],
            'esAvailable'    => $esAvailable,
            'esImporters'    => $esAvailable ? SpanishLabelLists::importers($db) : [],
            'esProductTypes' => $esAvailable ? SpanishLabelLists::productTypes($db) : [],
            'esCanManage'    => can_edit('label_templates'),
            'esWeightUnits'  => array_values(array_filter($netWeightUnits, [SpanishLabel::class, 'isWeightUnit'])),
        ]);
    }

    /**
     * GET /labels/es-codes?finished_good_id=..|resale_code=..&label_source=..
     * (JSON): the Product code (CLAVE DEL PRODUCTO) choices of the product
     * picked at the top of the GHS Labels page, for the Mexico / South
     * America box: our own code and the codes of its aliases, each without
     * its pack size (spanishProductCodes()). The page asks again whenever
     * the product changes. {ok, codes, message}; a customer code (alias) or
     * an unknown code is refused as generate() refuses it.
     */
    public function esCodes(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        if (!can_read('labels')) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'codes' => [], 'message' => 'You do not have permission to access GHS Labels.']);
            exit;
        }
        session_release();
        $target = self::spanishTarget((int) ($_GET['finished_good_id'] ?? 0), trim((string) ($_GET['resale_code'] ?? '')), (($_GET['label_source'] ?? '') === 'rm'));
        if (isset($target['error']) || isset($target['refused'])) {
            $message = isset($target['refused']) ? (string) $target['refused']['message'] : (string) $target['error'];
            echo json_encode(['ok' => false, 'codes' => [], 'message' => $message], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['ok' => true, 'codes' => self::spanishProductCodes(Database::getInstance(), $target), 'message' => ''], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * GET /labels/private-label-items?finished_good_id=..|resale_code=..&label_source=..
     * (JSON): the Private Label Item choices of the product picked at the
     * top of the GHS Labels page (owner, 2026-12-23), one per active item of
     * the private label registry: {id, code, description, manufacturer_id,
     * manufacturer}, the code and description its next SDS prints. The page
     * asks again whenever the product changes. {ok, items, message}.
     */
    public function privateLabelItems(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        if (!can_read('labels')) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'items' => [], 'message' => 'You do not have permission to access GHS Labels.']);
            exit;
        }
        session_release();
        $items = array_map(static function (array $item): array {
            $identity = PrivateLabelPublisher::resolveIdentity($item);
            return [
                'id'              => (int) $item['id'],
                'code'            => $identity['code'],
                'description'     => $identity['description'],
                'manufacturer_id' => (int) $item['manufacturer_id'],
                'manufacturer'    => (string) $item['manufacturer_name'],
            ];
        }, self::privateLabelItemsOf(
            (int) ($_GET['finished_good_id'] ?? 0),
            trim((string) ($_GET['resale_code'] ?? '')),
            (($_GET['label_source'] ?? '') === 'rm')
        ));
        echo json_encode(['ok' => true, 'items' => $items, 'message' => ''], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    /**
     * The active private label items (joined PrivateLabelItem rows, frozen
     * ones too) of a product as the GHS Labels page posts it, by
     * manufacturer, then code. A finished good: its own items. A raw
     * material: the items of every raw material with its code before the
     * first hyphen, as the product list shows them as one entry (an item on
     * KT25-024U-01HA-5GR is found under KT25-024U-01HA). A code that is a
     * customer code (alias), or unknown, has none.
     *
     * @return list<array>
     */
    private static function privateLabelItemsOf(int $finishedGoodId, string $resaleCode, bool $rawMaterialOnly): array
    {
        $rmId = 0;
        if ($resaleCode !== '') {
            $target = self::resolveLabelTarget($resaleCode, $rawMaterialOnly);
            if ($target === null || isset($target['refused'])) {
                return [];
            }
            $rmId = (int) ($target['rm_id'] ?? 0);
            $finishedGoodId = $rmId > 0 ? 0 : (int) $target['fg']['id'];
        }

        if ($rmId > 0) {
            $items = [];
            $rows = Database::getInstance()->fetchAll(
                "SELECT id FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id",
                [AliasResolver::stripPack($resaleCode)]
            );
            foreach ($rows as $row) {
                array_push($items, ...PrivateLabelItem::forRawMaterial((int) $row['id'], false));
            }
        } else {
            $items = $finishedGoodId > 0 ? PrivateLabelItem::forFinishedGood($finishedGoodId, false) : [];
        }
        usort($items, static fn(array $a, array $b): int => strcasecmp((string) $a['manufacturer_name'], (string) $b['manufacturer_name'])
            ?: strnatcasecmp(PrivateLabelPublisher::resolveIdentity($a)['code'], PrivateLabelPublisher::resolveIdentity($b)['code'])
            ?: (int) $a['id'] <=> (int) $b['id']);
        return $items;
    }

    /** Back to the page with why a private label item's label does not print. */
    private static function refusePrivateLabel(array $item, string $why): never
    {
        $_SESSION['_flash']['error'] = 'No label printed for ' . PrivateLabelPublisher::resolveIdentity($item)['code'] . '. ' . $why;
        redirect('/labels');
    }

    public function generate(): void
    {
        if (!can_read('labels')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to generate labels.';
            redirect('/');
        }

        // The Mexico / South America box (Spanish OL835 label): its own path.
        // Unticked, nothing below changes.
        if (($_POST['es_label'] ?? '') !== '') {
            $this->generateSpanish();
        }

        $finishedGoodId  = (int) ($_POST['finished_good_id'] ?? 0);
        $resaleCode      = trim($_POST['resale_code'] ?? '');
        // 'rm' when a raw material was picked from the product list: it prints as that raw material, as before.
        $rawMaterialOnly = (($_POST['label_source'] ?? '') === 'rm');
        $lotNumber       = trim($_POST['lot_number'] ?? '');
        $templateId      = (int) ($_POST['template_id'] ?? 0);
        $sheets          = max(1, (int) ($_POST['sheets'] ?? 1));
        $netWeightValue  = trim($_POST['net_weight_value'] ?? '');
        $netWeightUnit   = trim($_POST['net_weight_unit'] ?? '');
        $netWeight       = $netWeightValue !== '' ? $netWeightValue . ($netWeightUnit !== '' ? ' ' . $netWeightUnit : '') : '';
        // The manufacturer on the label (owner, 2026-12-23): none unless one is
        // picked, 'company' (ours, as the SDS prints it) or a manufacturer's id.
        $manufacturerPick = trim((string) ($_POST['manufacturer_id'] ?? ''));
        // A private label item of the product (PrivateLabelItem id), or 0: our own label.
        $privateLabelId  = (int) ($_POST['private_label_item_id'] ?? 0);
        // Whose item (owner, 2026-12-24: the product, then the private label manufacturer, then the item).
        $privateLabelMfgId = (int) ($_POST['private_label_manufacturer_id'] ?? 0);

        // Product-identification color block. Validate against the known
        // options; anything unexpected falls back to 'none' (outline only).
        $colorCode = strtolower(trim($_POST['color_code'] ?? 'none'));
        if (!array_key_exists($colorCode, LabelPDFService::colorOptions())) {
            $colorCode = 'none';
        }

        // Resolve the label target. Two input modes, checked in order:
        //   1. resale_code — a code: our own finished good code, else our
        //      own raw material code (resolveLabelTarget(); only the raw
        //      material when one was picked from the list). A customer code
        //      (alias) is refused: GHS labels print our own code only.
        //   2. finished_good_id — the existing FG dropdown.
        // The resolved target is encoded as either ($fg, $sdsData,
        // $productCode) for FG labels, or ($rm, $sdsData, $productCode)
        // with a synthetic $fg dict for resale labels.
        $fg         = null;  // real FG row, OR synthetic row for resale
        $sdsData    = null;
        $productCode = null;

        // A private label of the product: one of the choices the page lists.
        $privateLabelItem = null;
        if ($privateLabelMfgId > 0 && $privateLabelId <= 0) {
            // Never our own label by mistake.
            $_SESSION['_flash']['error'] = 'Pick the private label item too, or set Private Label Manufacturer to None for our own label.';
            redirect('/labels');
        }
        if ($privateLabelId > 0) {
            foreach (self::privateLabelItemsOf($finishedGoodId, $resaleCode, $rawMaterialOnly) as $item) {
                if ((int) $item['id'] === $privateLabelId && ($privateLabelMfgId <= 0 || (int) $item['manufacturer_id'] === $privateLabelMfgId)) {
                    $privateLabelItem = $item;
                    break;
                }
            }
            if ($privateLabelItem === null) {
                $_SESSION['_flash']['error'] = 'That private label item is not (or no longer) an active item of this product. Pick the product and its private label item again.';
                redirect('/labels');
            }
            // Refused where its private label SDS is: its alias now belongs to
            // another product (the code would print with the wrong product's
            // hazards), or its raw material is not reviewed, has no
            // composition, ... (it would print with no hazards).
            $block = PrivateLabelPublisher::aliasBlock($privateLabelItem);
            $block = $block !== null ? $block . '. Correct the item under Private Label SDS.'
                : (PrivateLabelPublisher::rawMaterialAutoBlocks([$privateLabelItem], Database::getInstance())[$privateLabelId] ?? null);
            if ($block !== null) {
                self::refusePrivateLabel($privateLabelItem, $block);
            }
        }

        if ($privateLabelItem !== null && (int) ($privateLabelItem['raw_material_id'] ?? 0) > 0) {
            // The item's own raw material, whose data its private label SDS
            // prints (the page's entry may stand for several pack sizes).
            $itemRmId = (int) $privateLabelItem['raw_material_id'];
            $rm = \SDS\Models\RawMaterial::findById($itemRmId);
            if ($rm === null) {
                $_SESSION['_flash']['error'] = 'Please select a valid product.';
                redirect('/labels');
            }
            $productCode = AliasResolver::rawMaterialPrintCode($rm, $resaleCode);
            $fg          = self::buildResaleFg($rm, $productCode, (string) ($rm['supplier_product_name'] ?? $productCode));
            $sdsData     = (new SDSGenerator())->generateForResaleRawMaterial($itemRmId, 'en');
        } elseif ($resaleCode !== '') {
            $resolved = self::resolveLabelTarget($resaleCode, $rawMaterialOnly);
            if (isset($resolved['refused'])) {
                // A customer code (alias): no label. The page says whose code it is and links our own code's label.
                $_SESSION['label_alias_refused'] = $resolved['refused'];
                redirect('/labels');
            }
            if ($resolved === null) {
                $_SESSION['_flash']['error'] =
                    'Could not find a finished good or raw material with the code "' . $resaleCode . '".';
                redirect('/labels');
            }
            // Resale import (2026-10-13): a resale label needs the same data as
            // an automatic resale publish (reviewed, and composition entered or
            // a sheet published by hand), or it would print with no hazards.
            if (!empty($resolved['rm_id'])) {
                $resaleBlock = \SDS\Services\SDSReadinessService::resaleAutoPublishError((int) $resolved['rm_id'], Database::getInstance());
                if ($resaleBlock !== null) {
                    $_SESSION['_flash']['error'] = 'No label printed for ' . $resolved['display_code'] . '. ' . $resaleBlock;
                    redirect('/labels');
                }
            }
            $fg          = $resolved['fg'];
            $sdsData     = $resolved['sds_builder']();
            $productCode = $resolved['display_code'];
        } else {
            $fg = FinishedGood::findById($finishedGoodId);
            if ($fg === null) {
                $_SESSION['_flash']['error'] = 'Please select a valid product.';
                redirect('/labels');
            }
            $productCode = $fg['product_code'];
        }

        // Validate lot number: must be 1 to 12 digits
        if (!preg_match('/^\d{1,12}$/', $lotNumber)) {
            $_SESSION['_flash']['error'] = 'Lot number must be 1 to 12 digits.';
            redirect('/labels');
        }

        // Get template
        $template = null;
        if ($templateId > 0) {
            $template = LabelTemplate::findById($templateId);
        }
        if ($template !== null && LabelTemplate::isArchived($template)) {
            $_SESSION['_flash']['error'] = 'Label template "' . $template['name'] . '" has been archived. Pick another one.';
            redirect('/labels');
        }
        if ($template === null) {
            $template = LabelTemplate::getDefault();
        }
        if ($template === null) {
            $_SESSION['_flash']['error'] = 'No label template found. Please create one first.';
            redirect('/labels');
        }

        if ($privateLabelItem !== null && !LabelTemplate::hasPrivateLabelField($template)) {
            $_SESSION['_flash']['error'] = 'Label template "' . $template['name'] . '" has no space for the private label item code and description. '
                . 'Pick another template, or add the Private Label Item field to it on Label Templates.';
            redirect('/labels');
        }

        // The manufacturer picked, if any.
        $manufacturer = null;
        if ($manufacturerPick !== '' && $manufacturerPick !== 'company') {
            $manufacturer = ctype_digit($manufacturerPick) ? Manufacturer::findById((int) $manufacturerPick) : null;
            if ($manufacturer === null) {
                $_SESSION['_flash']['error'] = 'That manufacturer no longer exists. Pick the manufacturer again.';
                redirect('/labels');
            }
            // One customer's item never prints with another customer's name.
            if ($privateLabelItem !== null && (int) $manufacturer['id'] !== (int) $privateLabelItem['manufacturer_id']) {
                $_SESSION['_flash']['error'] = 'The private label item belongs to ' . $privateLabelItem['manufacturer_name'] . ', not ' . $manufacturer['name']
                    . '. Pick ' . $privateLabelItem['manufacturer_name'] . ' or no manufacturer.';
                redirect('/labels');
            }
        }

        // Convert sheets to total label count
        $labelsPerSheet = (int) $template['cols'] * (int) $template['rows'];
        $quantity = $sheets * $labelsPerSheet;

        try {
            // Generate SDS data only if not already built by the resale
            // resolver — formula-based FGs still use the regular path.
            if ($sdsData === null) {
                $generator = new SDSGenerator();
                $sdsData   = $generator->generate($finishedGoodId, 'en');
            }

            // A customer's label never says "Not classified as hazardous"
            // because hazard data is missing: the gate its SDS has.
            $block = $privateLabelItem !== null ? SDSReadinessService::missingHazardDataError($sdsData, Database::getInstance()) : null;
            if ($block !== null) {
                // $block names formula CAS numbers and percentages: only for
                // users who can open the SDS itself.
                self::refusePrivateLabel($privateLabelItem, can_read('sds') ? $block
                    : 'Hazard data is missing for one or more of its ingredients, so its SDS cannot be published either. Ask someone who publishes SDSs.');
            }

            // Override manufacturer info if a specific manufacturer is selected
            if ($manufacturer !== null) {
                // Same supplier builder as the SDS itself (name, address
                // incl. country, phone, email, website).
                $sdsData['sections'][1] = array_merge(
                    $sdsData['sections'][1] ?? [],
                    SDSGenerator::buildManufacturerBlock(Manufacturer::toCompanyInfo($manufacturer))
                );
            }

            // Generate PDF
            $identity   = $privateLabelItem !== null ? PrivateLabelPublisher::resolveIdentity($privateLabelItem) : null;
            $pdfService = new LabelPDFService();
            $pdfContent = $pdfService->generateFromTemplate($sdsData, $fg, $lotNumber, $template, $quantity, $netWeight, $manufacturerPick === '', $colorCode, $identity);

            // Output PDF: a private label is named after the customer's code.
            $filename = ($identity !== null ? sds_file_code($identity['code']) : $productCode) . '_label_' . $lotNumber . '.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfContent));
            echo $pdfContent;
            exit;
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Label generation failed: ' . $e->getMessage();
            redirect('/labels');
        }
    }

    /**
     * POST /labels/generate with the Mexico / South America box ticked
     * (es_label): the Spanish OL835 label (owner, 2026-12-17/18;
     * LabelPDFService::generateSpanishFromTemplate()). Same permission as
     * the English label (read access to GHS Labels; the form carries the
     * CSRF token as before, the label POST does not check it: it changes
     * nothing). Everything is checked here, in the page's order, each
     * refusal back on the page with its message:
     *   - the product, as generate() resolves it (a customer code (alias) is
     *     refused with the link to our own code, as before; a resale item
     *     prints when its English label would, spanishTarget());
     *   - the lot: 1 to 12 digits as always, and 9 or 10 digits starting with
     *     a real YYMMDD date (SpanishLabel::lotError());
     *   - the template: OL835 (SpanishLabel::isTemplate(); when no template
     *     is named OL835 any more, the message says so);
     *   - migration 076 (the lists);
     *   - the product code: one of spanishProductCodes() for the product;
     *   - the product type and the importer: on their lists;
     *   - the net weight: a number in a weight unit (SpanishLabel::netWeightKg()).
     * The Color Block is not read: the Spanish label has none (owner,
     * 2026-12-18; the page does not post it while the box is ticked).
     * The PDF is named {code}_label_{lot}_ES.pdf. Never returns.
     */
    private function generateSpanish(): never
    {
        $db = Database::getInstance();
        $refuse = static function (string $message): never {
            $_SESSION['_flash']['error'] = $message;
            redirect('/labels');
        };

        $target = self::spanishTarget((int) ($_POST['finished_good_id'] ?? 0), trim((string) ($_POST['resale_code'] ?? '')), (($_POST['label_source'] ?? '') === 'rm'));
        if (isset($target['refused'])) {
            $_SESSION['label_alias_refused'] = $target['refused'];
            redirect('/labels');
        }
        if (isset($target['error'])) {
            $refuse($target['error']);
        }

        $lotNumber = trim((string) ($_POST['lot_number'] ?? ''));
        if (!preg_match('/^\d{1,12}$/', $lotNumber)) {
            $refuse('Lot number must be 1 to 12 digits.');
        }
        $lotError = SpanishLabel::lotError($lotNumber);
        if ($lotError !== null) {
            $refuse($lotError);
        }

        $templateId = (int) ($_POST['template_id'] ?? 0);
        $template = $templateId > 0 ? LabelTemplate::findById($templateId) : null;
        $template ??= LabelTemplate::getDefault();
        if ($template === null || !SpanishLabel::isTemplate($template) || LabelTemplate::isArchived($template)) {
            $spanishTemplates = array_filter(LabelTemplate::all(), [SpanishLabel::class, 'isTemplate']);
            if ($spanishTemplates !== [] && array_filter($spanishTemplates, static fn(array $t): bool => !LabelTemplate::isArchived($t)) === []) {
                $refuse('Mexico / South America labels print on the ' . SpanishLabel::TEMPLATE_NAME . ' template, which is archived. Restore it on Label Templates.');
            }
            if ($spanishTemplates === []) {
                $refuse('Mexico / South America labels print on the template named ' . SpanishLabel::TEMPLATE_NAME . ', and no label template has that name now. '
                    . 'On Label Templates, rename the 6" x 1.5" template back to ' . SpanishLabel::TEMPLATE_NAME . ' (the label finds it by its name).');
            }
            $refuse('Mexico / South America labels print on the ' . SpanishLabel::TEMPLATE_NAME . ' template only. Pick ' . SpanishLabel::TEMPLATE_NAME
                . ' as the label template, or untick Mexico / South America for an English label.');
        }

        if (!SpanishLabelLists::available($db)) {
            $refuse('Mexico / South America labels need migration 076 (the importer and product type lists): run update.sh.');
        }

        $codes = self::spanishProductCodes($db, $target);
        $posted = trim((string) ($_POST['es_product_code'] ?? ''));
        $productCode = null;
        foreach ($codes as $code) {
            if (mb_strtoupper($code, 'UTF-8') === mb_strtoupper($posted, 'UTF-8')) {
                $productCode = $code;
                break;
            }
        }
        if ($posted === '') {
            $refuse('Pick the product code to print (Product code, CLAVE DEL PRODUCTO).');
        }
        if ($productCode === null) {
            $refuse('"' . $posted . '" is not ' . ($codes[0] ?? $target['display_code']) . ' or one of its aliases. Pick the product code (CLAVE DEL PRODUCTO) from the list.');
        }

        $productType = SpanishLabelLists::productType($db, (int) ($_POST['es_product_type_id'] ?? 0));
        if ($productType === null) {
            $refuse('Pick a product type (PRODUCTO) from the list. To add one, use Manage lists next to it.');
        }
        $importer = SpanishLabelLists::importer($db, (int) ($_POST['es_importer_id'] ?? 0));
        if ($importer === null) {
            $refuse('Pick an importer (IMPORTADOR) from the list. To add one, use Manage lists next to it.');
        }

        $net = SpanishLabel::netWeightKg((string) ($_POST['net_weight_value'] ?? ''), (string) ($_POST['net_weight_unit'] ?? ''));
        if ($net['error'] !== null) {
            $refuse($net['error']);
        }

        $sheets = max(1, (int) ($_POST['sheets'] ?? 1));
        $quantity = $sheets * max(1, (int) $template['cols']) * max(1, (int) $template['rows']);

        try {
            $sdsData = $target['sds_builder']();
            $pdfContent = (new LabelPDFService())->generateSpanishFromTemplate($sdsData, $template, $quantity, [
                'product_type'     => (string) $productType['name'],
                'importer_name'    => (string) $importer['name'],
                'importer_address' => (string) $importer['address'],
                'product_code'     => $productCode,
                'lot'              => $lotNumber,
                'manufacture_date' => (string) SpanishLabel::lotDate($lotNumber),
                'net_kg'           => (string) $net['kg'],
            ]);
            $filename = sanitize_filename($productCode) . '_label_' . $lotNumber . '_ES.pdf';
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdfContent));
            echo $pdfContent;
            exit;
        } catch (\Throwable $e) {
            $refuse('Label generation failed: ' . $e->getMessage());
        }
    }

    /**
     * The product picked at the top of the GHS Labels page, for the Mexico
     * / South America label (the box, its Product code list and its POST):
     * generate()'s two modes, with the sheet data in Spanish. A finished
     * good by id (finished_good_id), else the code posted as resale_code
     * (resolveLabelTarget(): our own finished good, else our own raw
     * material; a customer code (alias) is refused: ['refused' =>
     * aliasRefusal()]). ['error' => message] when there is no product. A
     * raw material (a resale item) prints like our own products (owner,
     * 2026-12-18: "Allow them"; HECHO EN: EUA and the FECHA DE FABRICACIÓN
     * from the lot number as for every label), under the same gate as its
     * English label (generate(): SDSReadinessService::
     * resaleAutoPublishError(), the same message), from its resale sheet in
     * Spanish (SDSGenerator::generateForResaleRawMaterial()). The target's
     * sds_builder gives the Spanish sheet data; it also has 'base' and
     * 'source' (the aliases that point at it, spanishProductCodes(): for a
     * resale item its base code, the code before the first hyphen, and the
     * raw material).
     */
    private static function spanishTarget(int $finishedGoodId, string $resaleCode, bool $rawMaterialOnly): array
    {
        if ($resaleCode !== '') {
            $resolved = self::resolveLabelTarget($resaleCode, $rawMaterialOnly);
            if ($resolved === null) {
                return ['error' => 'Could not find a finished good or raw material with the code "' . $resaleCode . '".'];
            }
            if (isset($resolved['refused'])) {
                return $resolved;
            }
            if (!empty($resolved['rm_id'])) {
                $rmId = (int) $resolved['rm_id'];
                $resaleBlock = \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, Database::getInstance());
                if ($resaleBlock !== null) {
                    return ['error' => 'No label printed for ' . $resolved['display_code'] . '. ' . $resaleBlock];
                }
                $resolved['sds_builder'] = static fn(): array => (new SDSGenerator())->generateForResaleRawMaterial($rmId, SpanishLabel::LANGUAGE);
                $resolved['base']   = AliasResolver::stripPack(trim($resaleCode));
                $resolved['source'] = ['fg' => null, 'rm' => $rmId];
                return $resolved;
            }
            $fgId = (int) $resolved['fg']['id'];
            $resolved['sds_builder'] = static fn(): array => (new SDSGenerator())->generate($fgId, SpanishLabel::LANGUAGE);
        } else {
            $fg = $finishedGoodId > 0 ? FinishedGood::findById($finishedGoodId) : null;
            if ($fg === null) {
                return ['error' => 'Please select a valid product.'];
            }
            $resolved = [
                'fg'           => $fg,
                'display_code' => (string) $fg['product_code'],
                'sds_builder'  => static fn(): array => (new SDSGenerator())->generate($finishedGoodId, SpanishLabel::LANGUAGE),
            ];
        }
        $resolved['base']   = (string) $resolved['fg']['product_code'];
        $resolved['source'] = ['fg' => (int) $resolved['fg']['id'], 'rm' => null];
        return $resolved;
    }

    /**
     * The Product code (CLAVE DEL PRODUCTO) choices of a spanishTarget():
     * its own code without its pack size (R1055-84 -> R1055), then the
     * codes of the aliases that point at it,
     * each without its pack size, once, in order
     * (SpanishLabel::productCodeOptions(), SpanishLabel::aliasCodes()).
     *
     * @return list<string>
     */
    private static function spanishProductCodes(Database $db, array $target): array
    {
        return SpanishLabel::productCodeOptions(
            (string) $target['display_code'],
            SpanishLabel::aliasCodes($db, (string) $target['base'], $target['source'])
        );
    }

    /**
     * Resolve a code posted as resale_code into a label target, under our
     * own codes only (owner, 2026-12-17: GHS labels are the manufacturing
     * labels and never show an alias; a shipping label with the alias may
     * come later). Checked in order:
     *   1. our own finished good with a current formula: the code as given,
     *      then its code before the first hyphen (R1055-84 -> R1055); not
     *      when $rawMaterialOnly (a raw material picked from the product
     *      list prints as that raw material, as before);
     *   2. our own raw material, found by the code before the first hyphen
     *      (AliasResolver::resolveByRawMaterialCode(): resale items);
     *   3. a customer code (alias, AliasResolver::resolveByCustomerCode()):
     *      refused, ['refused' => aliasRefusal()], naming our own code.
     * Returns null when the code matches nothing.
     *
     * The returned target has:
     *   fg            — either a real FG row (formula path) or a
     *                   synthetic row shaped like an FG (resale path)
     *   sds_builder   — closure returning the SDSData array (our own
     *                   sheet data, never an alias variant). Deferred so
     *                   the caller doesn't pay the generation cost on
     *                   resolution failure.
     *   display_code  — the code printed after the lot number and used in
     *                   the PDF file name: the finished good's own code
     *                   (E6391-50, as from the product list), or the code
     *                   the raw material's resale SDS prints (KT25-024U-01HA).
     *   rm_id         — resale targets only.
     */
    private static function resolveLabelTarget(string $code, bool $rawMaterialOnly = false): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $db = Database::getInstance();

        // 1. Our own finished good (with a current formula, as the alias and
        // send resolution require): the code as given first.
        $own = $rawMaterialOnly ? null : $db->fetch(
            "SELECT fg.id
               FROM finished_goods fg
              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.product_code IN (?, ?)
              ORDER BY fg.product_code = ? DESC
              LIMIT 1",
            [$code, AliasResolver::stripPack($code), $code]
        );
        $fg = $own !== null ? FinishedGood::findById((int) $own['id']) : null;
        if ($fg !== null) {
            $fgId = (int) $fg['id'];
            return [
                'fg'           => $fg,
                'display_code' => (string) $fg['product_code'],
                'sds_builder'  => function () use ($fgId) {
                    return (new SDSGenerator())->generate($fgId, 'en');
                },
            ];
        }

        // 2. Our own raw material (e.g. "DSS0100" or "DSS0100-20"): found by
        // the code before the first hyphen; pack size doesn't change label content.
        $rmResolution = AliasResolver::resolveByRawMaterialCode($code);
        if ($rmResolution !== null) {
            $rm          = $rmResolution['rm'];
            $rmId        = (int) $rm['id'];
            $displayCode = $rmResolution['display_code'];
            $description = (string) ($rm['supplier_product_name'] ?? $displayCode);
            return [
                'fg'           => self::buildResaleFg($rm, $displayCode, $description),
                'display_code' => $displayCode,
                'rm_id'        => $rmId,
                'sds_builder'  => function () use ($rmId) {
                    $generator = new SDSGenerator();
                    return $generator->generateForResaleRawMaterial($rmId, 'en');
                },
            ];
        }

        // 3. Only a customer code (alias): refused, naming our own code.
        $alias = AliasResolver::resolveByCustomerCode($code);
        if ($alias !== null) {
            $ownCode = $alias['type'] === 'formula'
                ? (string) $alias['fg']['product_code']
                : AliasResolver::rawMaterialPrintCode($alias['rm'], (string) $alias['alias']['internal_code_base']);
            return ['refused' => self::aliasRefusal($code, $ownCode)];
        }

        return null;
    }

    /**
     * Pure: the GHS Labels page's message for a customer code (alias)
     * refused by generate(), e.g. "UV49-9800 is a customer code (alias) for
     * 2UG0188. Manufacturing labels print our own code. Print the 2UG0188
     * label." The page shows the message and links its last sentence to
     * /labels?code={our code}, which selects that product.
     *
     * @return array{message:string, own_code:string, link:string}
     */
    public static function aliasRefusal(string $aliasCode, string $ownCode): array
    {
        $aliasCode = trim($aliasCode);
        $ownCode   = trim($ownCode);
        return [
            'message'  => $aliasCode . ' is a customer code (alias) for ' . $ownCode . '. Manufacturing labels print our own code.',
            'own_code' => $ownCode,
            'link'     => '/labels?code=' . rawurlencode($ownCode),
        ];
    }

    /**
     * Pure: one GHS Labels entry per raw-material base code (the code before
     * the first hyphen, case ignored, as MySQL matches it), in the order of
     * $rawMaterials. The entry's resale_code is that base (generate()
     * resolves it to the base's first raw material by id,
     * AliasResolver::resolveByRawMaterialCode()); its code is what that raw
     * material's label and SDS print (AliasResolver::rawMaterialPrintCode():
     * the code without its pack size from the pack extension list).
     *
     * @param list<array{id:int|string, internal_code:string, supplier_product_name?:?string}> $rawMaterials
     * @return list<array{type:string, fg_id:null, resale_code:string, code:string, description:string}>
     */
    public static function rawMaterialEntries(array $rawMaterials): array
    {
        $first = [];   // upper-case base => the raw material with the lowest id
        foreach ($rawMaterials as $rm) {
            $base = AliasResolver::stripPack((string) $rm['internal_code']);
            if ($base === '') {
                continue;
            }
            $k = mb_strtoupper($base);
            if (!isset($first[$k]) || (int) $rm['id'] < (int) $first[$k]['id']) {
                $first[$k] = $rm;
            }
        }
        $out  = [];
        $seen = [];
        foreach ($rawMaterials as $rm) {
            $base = AliasResolver::stripPack((string) $rm['internal_code']);
            $k    = mb_strtoupper($base);
            if ($base === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $rep   = $first[$k];
            $out[] = [
                'type'        => 'rm',
                'fg_id'       => null,
                'resale_code' => $base,
                'code'        => AliasResolver::rawMaterialPrintCode($rep, $base),
                'description' => (string) ($rep['supplier_product_name'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * Build an FG-shaped dict from a raw material for LabelPDFService.
     * The label service reads product_code, description, physical_state,
     * and color off this dict — all of which map cleanly from the RM.
     */
    private static function buildResaleFg(array $rm, string $displayCode, string $description): array
    {
        return [
            'id'                  => null,
            'product_code'        => $displayCode,
            'description'         => $description,
            'family'              => null,
            'is_active'           => 1,
            'physical_state'      => $rm['physical_state'] ?? null,
            'color'               => $rm['color'] ?? null,
            'recommended_use'     => null,
            'restrictions_on_use' => null,
        ];
    }
}
