<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\FinishedGood;
use SDS\Models\LabelTemplate;
use SDS\Models\Manufacturer;
use SDS\Services\AliasResolver;
use SDS\Services\SDSGenerator;
use SDS\Services\LabelPDFService;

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

        $templates = LabelTemplate::all();

        // Load net weight unit options from admin settings
        $unitRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'label.net_weight_units'");
        $netWeightUnits = [];
        if ($unitRow && trim($unitRow['value']) !== '') {
            $netWeightUnits = array_filter(array_map('trim', explode("\n", $unitRow['value'])), 'strlen');
        }

        $manufacturers = Manufacturer::all();

        // Company name (from admin settings, falling back to config) so the
        // manufacturer dropdown's default option reads as the real company
        // rather than a generic "Default (company settings)" label.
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

        view('labels/index', [
            'pageTitle'      => 'GHS Labels',
            'products'       => $products,
            'selectedCode'   => $selectedCode,
            'aliasRefusal'   => is_array($aliasRefusal) ? $aliasRefusal : null,
            'templates'      => $templates,
            'netWeightUnits' => $netWeightUnits,
            'manufacturers'  => $manufacturers,
            'colorOptions'   => LabelPDFService::colorOptions(),
            'companyName'    => $companyName,
        ]);
    }

    public function generate(): void
    {
        if (!can_read('labels')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to generate labels.';
            redirect('/');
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
        $privateLabel    = !empty($_POST['private_label']);
        $manufacturerId  = (int) ($_POST['manufacturer_id'] ?? 0);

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

        if ($resaleCode !== '') {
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
        if ($template === null) {
            $template = LabelTemplate::getDefault();
        }
        if ($template === null) {
            $_SESSION['_flash']['error'] = 'No label template found. Please create one first.';
            redirect('/labels');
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

            // Override manufacturer info if a specific manufacturer is selected
            if ($manufacturerId > 0) {
                $mfg = Manufacturer::findById($manufacturerId);
                if ($mfg) {
                    $mfgInfo = Manufacturer::toCompanyInfo($mfg);
                    // Same supplier builder as the SDS itself (name, address
                    // incl. country, phone, email, website).
                    $sdsData['sections'][1] = array_merge(
                        $sdsData['sections'][1] ?? [],
                        SDSGenerator::buildManufacturerBlock($mfgInfo)
                    );
                }
            }

            // Generate PDF
            $pdfService = new LabelPDFService();
            $pdfContent = $pdfService->generateFromTemplate($sdsData, $fg, $lotNumber, $template, $quantity, $netWeight, $privateLabel, $colorCode);

            // Output PDF
            $filename = $productCode . '_label_' . $lotNumber . '.pdf';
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
