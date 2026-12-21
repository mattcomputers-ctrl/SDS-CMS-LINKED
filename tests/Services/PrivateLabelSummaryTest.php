#!/usr/bin/env php
<?php
/**
 * Private label "Summary Spreadsheet" (owner, 2026-12-21) — DB-free.
 *
 * "On the private label SDS page, when inside a manufacturer, can you
 * provide a way to download to excel a list of the codes, their
 * descriptions, and all the H codes (and statements) and P codes (and
 * statements) associated with each product code, and all the Prop65 info
 * for each product code. Call it "Summary Spreadsheet"."
 *
 * Checks:
 *   a. PrivateLabelSummary::publishedRow() from a snapshot (the shape
 *      SDSGenerator stores, JSON round trip): H/P codes and statements,
 *      not classified, Prop 65 warning, text and chemicals, older
 *      snapshots, no snapshot; unpublishedRow(); fileName()
 *   b. PrivateLabelSummary::rows() with a fake database: active items in
 *      the page's order, the latest English document, drafts and other
 *      languages ignored, unpublished items by their identity
 *   c. XlsxWriter: column letters, cell text, and the written workbook
 *      (needs the PHP zip extension; skipped without it)
 *   d. wiring: route, read permission, button, audit, session lock
 *
 * Run: php tests/Services/PrivateLabelSummaryTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Core\Database;
use SDS\Services\PrivateLabelSummary as PLS;
use SDS\Services\XlsxWriter;

$failures = 0;
$checks   = 0;
function check(bool $ok, string $label, $actual = null): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}

date_default_timezone_set('America/Chicago');
$ref = new ReflectionClass(\SDS\Core\App::class);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

// A snapshot as SDSGenerator stores it (json_encode: sections keyed "1".."16").
$snapshot = static function (array $s2, array $p65): array {
    return json_decode((string) json_encode(['meta' => ['product_code' => 'X'], 'sections' => [1 => ['title' => 'S1'], 2 => $s2, 15 => ['prop65' => $p65]]]), true);
};
$xy = $snapshot(
    ['is_classified' => true, 'not_classified_text' => 'Not classified as a hazardous substance or mixture under GHS.', 'signal_word' => 'Warning',
     'h_statements' => [['code' => 'H315', 'text' => 'Causes skin irritation'], ['code' => 'H319', 'text' => 'Causes serious eye irritation'], ['code' => 'H351', 'text' => 'Suspected of causing cancer']],
     'p_statements' => [['code' => 'P201', 'text' => 'Obtain special instructions before use'], ['code' => 'P302+P352', 'text' => 'IF ON SKIN: Wash with plenty of water'], ['code' => 'P201', 'text' => 'Obtain special instructions before use']]],
    ['cancer_chemicals' => ['Ethylbenzene'], 'repro_chemicals' => [], 'requires_warning' => true,
     'warning_text' => 'WARNING: This product can expose you to chemicals including Ethylbenzene, which is known to the State of California to cause cancer. For more information go to www.P65Warnings.ca.gov.',
     'listed_lines' => ["Ethylbenzene (CAS 100-41-4) \u{2014} cancer", 'Toluene (CAS 108-88-3) — developmental']]
);

// ---------------------------------------------------------------------
echo "a. rows from a document\n";
check(count(PLS::HEADERS) === 10 && count(PLS::WIDTHS) === 10
    && PLS::HEADERS === ['Product Code', 'Description', 'H Codes', 'Hazard Statements', 'P Codes', 'Precautionary Statements',
                         'Prop 65 Warning', 'Prop 65 Warning Text', 'Prop 65 Chemicals', 'SDS Version'],
    'columns: code, description, H codes + statements, P codes + statements, Prop 65 (warning, text, chemicals), SDS version');
$r = PLS::publishedRow('XY100', 'XYLENE BLEND', $xy, 3, '2026-12-21 21:47:36');
check($r === [
    'XY100', 'XYLENE BLEND',
    'H315, H319, H351', "H315: Causes skin irritation\nH319: Causes serious eye irritation\nH351: Suspected of causing cancer",
    'P201, P302+P352', "P201: Obtain special instructions before use\nP302+P352: IF ON SKIN: Wash with plenty of water",
    'Yes', 'WARNING: This product can expose you to chemicals including Ethylbenzene, which is known to the State of California to cause cancer. For more information go to www.P65Warnings.ca.gov.',
    "Ethylbenzene (CAS 100-41-4) \u{2014} cancer\nToluene (CAS 108-88-3) — developmental",
    'v3 (12/21/2026)',
], 'a classified product with Prop 65: codes listed once, "CODE: text" lines in the document\'s order, the printed warning and chemicals, version + date (admin zone)', $r);

// Review finding: the H columns follow what Section 2 of the PDF prints (PDFService): one line per
// classification (physical, health, environmental, each by its first H code) with its statement, an OSHA
// hazard without an H code by its own statement (combustible dust), then the H statements no classification
// line carries (GHSStatements::uncoveredHStatements(): an override code without a class; H303 & co. never).
$pdfLike = $snapshot([
    'is_classified' => true,
    'hazard_classes' => [
        ['class' => 'Aquatic Toxicity (Chronic)', 'category' => 'Category 2', 'h_codes' => ['H411']],
        ['class' => 'Skin Corrosion/Irritation', 'category' => 'Category 2', 'h_codes' => ['H315']],
        ['class' => 'Acute Toxicity', 'category' => 'Category 4', 'h_codes' => ['H302+H332']],
        ['class' => 'Combustible Dust', 'class_translated' => 'Combustible Dust', 'category' => '', 'h_codes' => [], 'statement' => 'May form combustible dust concentrations in air'],
        ['class' => 'Flammable Liquids', 'category' => 'Category 3', 'h_codes' => ['H226']],
        ['class' => 'Skin Corrosion/Irritation', 'category' => 'Category 2', 'h_codes' => ['H315']],   // a second source of the same line
    ],
    'h_statements' => [
        ['code' => 'H226', 'text' => 'Flammable liquid and vapor'], ['code' => 'H302', 'text' => 'Harmful if swallowed'],
        ['code' => 'H332', 'text' => 'Harmful if inhaled'], ['code' => 'H315', 'text' => 'Causes skin irritation'],
        ['code' => 'H410', 'text' => 'Very toxic to aquatic life with long lasting effects'], ['code' => 'H303', 'text' => 'May be harmful if swallowed'],
    ],
    'p_statements' => [],
], ['requires_warning' => false]);
$r = PLS::publishedRow('PDF', 'AS PRINTED', $pdfLike, 1, '2026-12-21 18:00:00');
check($r[2] === 'H226, H302+H332, H315, H411, H410'
    && $r[3] === "H226: Flammable liquid and vapor\nCombustible Dust: May form combustible dust concentrations in air\nH302+H332: Harmful if swallowed\nH315: Causes skin irritation\nH411\nH410: Very toxic to aquatic life with long lasting effects",
    'as the PDF prints Section 2: physical (flammable, combustible dust by its own statement), health by H number (a combined code by its first part\'s statement), environmental; the same line once; then an H code no class carries (H410); H303 never', $r);
$dust = $snapshot(['is_classified' => true, 'signal_word' => 'Warning', 'h_statements' => [], 'p_statements' => [],
    'hazard_classes' => [['class' => 'Combustible Dust', 'class_translated' => 'Polvo combustible', 'category' => '', 'h_codes' => [], 'statement' => 'Puede formar concentraciones de polvo combustible en el aire']]],
    ['requires_warning' => false]);
$r = PLS::publishedRow('DUST', 'POWDER', $dust, 1, '2026-12-21 18:00:00');
check($r[2] === '' && $r[3] === 'Polvo combustible: Puede formar concentraciones de polvo combustible en el aire',
    'a powder classified only as combustible dust: its line, not blank (the class name as printed)', $r);
$old = json_decode((string) json_encode(['sections' => [2 => ['signal_word' => '', 'pictograms' => [], 'hazard_classes' => [], 'h_statements' => [], 'p_statements' => []]]]), true);
$r = PLS::publishedRow('OLDPLAIN', 'OLD PLAIN', $old, 1, '2026-01-05 18:00:00');
check($r[3] === 'Not classified as a hazardous substance or mixture under GHS.' && $r[6] === 'No',
    'an older document without is_classified and without hazards: not classified, as its PDF decides (section2IsClassified)', $r);

$plain = $snapshot(['is_classified' => false, 'not_classified_text' => 'No clasificado.', 'h_statements' => [], 'p_statements' => []],
                   ['requires_warning' => false, 'warning_text' => '', 'listed_lines' => []]);
$r = PLS::publishedRow('LO200', 'LINSEED OIL', $plain, 1, '2026-12-22 03:00:00');
check($r === ['LO200', 'LINSEED OIL', '', 'No clasificado.', '', '', 'No', '', '', 'v1 (12/21/2026)'],
    'not classified: the document\'s sentence; no Prop 65 warning: "No", nothing else; the date in the admin zone (UTC 03:00 = 12/21 Chicago)', $r);

$oldP65 = $snapshot(['is_classified' => true, 'h_statements' => [['code' => 'H304', 'text' => 'May be fatal if swallowed and enters airways']], 'p_statements' => []],
                    ['requires_warning' => true, 'warning_text' => 'WARNING: …', 'cancer_chemicals' => ['Benzene'], 'repro_chemicals' => ['Toluene']]);
$r = PLS::publishedRow('OLD', 'OLD ONE', $oldP65, 2, '2026-06-01 12:00:00');
check($r[8] === "Benzene (cancer)\nToluene (reproductive toxicity)" && $r[2] === 'H304' && $r[5] === '',
    'an older document without the listed lines: the cancer and reproductive chemical names', $r);

$r = PLS::publishedRow('NOSNAP', 'NO SNAPSHOT', null, 1, '2026-06-01 12:00:00');
check($r === ['NOSNAP', 'NO SNAPSHOT', '', '', '', '', '', '', '', 'v1 (06/01/2026) — no stored data'], 'a document without stored data: code, description, version', $r);
check(PLS::unpublishedRow('ACME-9', 'NEW ONE') === ['ACME-9', 'NEW ONE', '', '', '', '', '', '', '', 'Not published yet'], 'an unpublished item: "Not published yet"');
check(PLS::fileName('Acme Inks, Inc.', 7, '2026-12-21') === sds_manufacturer_file_part('Acme Inks, Inc.') . '_Summary_2026-12-21.xlsx'
    && PLS::fileName('', 7, '2026-12-21') === 'Manufacturer_7_Summary_2026-12-21.xlsx',
    'file name {Manufacturer}_Summary_{date}.xlsx (as the .zip: Manufacturer_{id} without a name)', PLS::fileName('Acme Inks, Inc.', 7, '2026-12-21'));

// ---------------------------------------------------------------------
echo "\nb. rows() with a fake database\n";

/** Answers the queries PrivateLabelItem::forManufacturer(), latestByItem() and PrivateLabelSummary send. */
final class SummaryFakeDb extends Database
{
    public array $fetched = [];

    public function __construct(public array $items, public array $pl)
    {
        // no connection
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
            return ['x' => 1];
        }
        if (str_contains($sql, 'pl.snapshot_json') && str_contains($sql, 'WHERE pl.id = ?')
            && str_contains($sql, 'LEFT JOIN finished_goods fg') && str_contains($sql, 'LEFT JOIN aliases a')) {
            $this->fetched[] = (int) $params[0];
            foreach ($this->pl as $r) {
                if ((int) $r['id'] === (int) $params[0]) {
                    return $r + ['alias_code' => null, 'alias_description' => null, 'fg_product_code' => 'FGCODE', 'fg_description' => 'FG DESC'];
                }
            }
            return null;
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'FROM private_label_items i')) {
            $activeOnly = str_contains($sql, 'i.is_active = 1');
            return array_values(array_filter($this->items, static fn(array $i): bool => (int) $i['manufacturer_id'] === (int) $params[0] && (!$activeOnly || (int) $i['is_active'] === 1)));
        }
        if (str_contains($sql, 'MAX(version) AS max_ver')) {
            $max = [];
            foreach ($this->pl as $r) {
                if (in_array((int) $r['item_id'], array_map('intval', $params), true)) {
                    $k       = $r['item_id'] . '|' . $r['language'];
                    $max[$k] = max($max[$k] ?? 0, (int) $r['version']);
                }
            }
            $out = array_values(array_filter($this->pl, static fn(array $r): bool => ($max[$r['item_id'] . '|' . $r['language']] ?? -1) === (int) $r['version']));
            usort($out, static fn(array $a, array $b): int => [$a['item_id'], $a['language'], -$a['id']] <=> [$b['item_id'], $b['language'], -$b['id']]);
            return $out;
        }
        throw new \RuntimeException('unexpected fetchAll: ' . $sql);
    }
}

$pl = static fn(int $id, int $item, string $lang, int $v, string $status, ?string $code, ?string $desc, ?array $snap): array => [
    'id' => $id, 'item_id' => $item, 'language' => $lang, 'version' => $v, 'status' => $status, 'pdf_path' => 'public/generated-pdfs/x.pdf',
    'product_code' => $code, 'product_description' => $desc, 'snapshot_json' => $snap === null ? null : json_encode($snap),
    'published_at' => '2026-12-21 18:00:00', 'created_at' => '2026-12-21 18:00:00', 'source_fg_version' => null, 'published_by' => 1,
];
$db = new SummaryFakeDb(
    [
        ['id' => 21, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 1],
        ['id' => 22, 'manufacturer_id' => 7, 'is_active' => 0, 'finished_good_id' => 2],   // retired
        ['id' => 23, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 3, 'custom_code' => 'ACME-NEW', 'custom_description' => 'NEW PRODUCT'],   // never published
        ['id' => 24, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 4, 'custom_code' => 'ACME-DRAFT', 'custom_description' => 'ONLY A DRAFT'],
        ['id' => 25, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 5],   // legacy row: no frozen code
        ['id' => 26, 'manufacturer_id' => 8, 'is_active' => 1, 'finished_good_id' => 6],   // another manufacturer
    ],
    [
        $pl(101, 21, 'en', 1, 'published', 'XY100', 'OLD DESC', $plain),
        $pl(102, 21, 'en', 2, 'published', 'XY100', 'XYLENE BLEND', $xy),   // latest English
        $pl(103, 21, 'es', 3, 'published', 'XY100', 'MEZCLA', $plain),      // another language: never read
        $pl(104, 22, 'en', 1, 'published', 'RET', 'RETIRED', $xy),
        $pl(105, 24, 'en', 1, 'draft', 'ACME-DRAFT', 'ONLY A DRAFT', $xy),
        $pl(106, 25, 'en', 1, 'published', null, null, $plain),
        $pl(107, 26, 'en', 1, 'published', 'OTHER', 'OTHER MFG', $xy),
    ]
);
$dbRef = new ReflectionProperty(Database::class, 'instance');
$dbRef->setAccessible(true);
$dbRef->setValue(null, $db);
$rows = PLS::rows($db, 7);
check(array_column($rows, 0) === ['XY100', 'ACME-NEW', 'ACME-DRAFT', 'FGCODE'], 'active items of the manufacturer, in the page\'s order; the retired one and another manufacturer\'s left out', array_column($rows, 0));
check(($rows[0] ?? []) === PLS::publishedRow('XY100', 'XYLENE BLEND', $xy, 2, '2026-12-21 18:00:00'), 'the latest English document (v2), not an older version or another language', $rows[0] ?? null);
check(($rows[1] ?? []) === PLS::unpublishedRow('ACME-NEW', 'NEW PRODUCT') && ($rows[2] ?? []) === PLS::unpublishedRow('ACME-DRAFT', 'ONLY A DRAFT'),
    'never published, or only a draft: its code and description, "Not published yet"', [$rows[1] ?? null, $rows[2] ?? null]);
check(($rows[3][0] ?? '') === 'FGCODE' && ($rows[3][1] ?? '') === 'FG DESC' && ($rows[3][3] ?? '') === 'No clasificado.',
    'a row stored without its code: the same fallback as the page (frozenCode/frozenDescription)', $rows[3] ?? null);
check($db->fetched === [102, 106], 'one document read per published item (the English one)', $db->fetched);
check(PLS::rows($db, 99) === [], 'no items: no rows');

// ---------------------------------------------------------------------
echo "\nc. XlsxWriter\n";
check(XlsxWriter::columnLetter(1) === 'A' && XlsxWriter::columnLetter(10) === 'J' && XlsxWriter::columnLetter(26) === 'Z'
    && XlsxWriter::columnLetter(27) === 'AA' && XlsxWriter::columnLetter(703) === 'AAA', 'column letters');
check(XlsxWriter::cellText("a <b> & \"c\"\r\nd\x01\x0Be") === "a &lt;b&gt; &amp; &quot;c&quot;\nde", 'cell text: escaped, CRLF as a line break, characters XML cannot hold dropped');
check(mb_strlen(html_entity_decode(XlsxWriter::cellText(str_repeat('é', 40000)), ENT_XML1, 'UTF-8'), 'UTF-8') === XlsxWriter::MAX_CELL_CHARS, 'cut at Excel\'s 32,767 characters');

if (!class_exists(\ZipArchive::class)) {
    echo "  SKIP no PHP zip extension here (the workbook itself is checked where it is installed)\n";
} else {
    $file = sys_get_temp_dir() . '/plsum_' . getmypid() . '.xlsx';
    XlsxWriter::write($file, 'Sum[mary]/Acme', PLS::HEADERS, [
        PLS::publishedRow('XY100', 'XYLENE BLEND', $xy, 3, '2026-12-21 21:47:36'),
        ['=HYPERLINK("http://x")', "@SUM(A1)\nline 2", '', 'Ünïcödé — ✓'],
    ], PLS::WIDTHS);
    $zip   = new \ZipArchive();
    $okZip = $zip->open($file) === true;
    $names = [];
    for ($i = 0; $okZip && $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    sort($names);
    check($names === ['[Content_Types].xml', '_rels/.rels', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml'],
        'the workbook parts', $names);
    $wellFormed = true;
    foreach ($names as $n) {
        $doc = new \DOMDocument();
        if (!@$doc->loadXML((string) $zip->getFromName($n))) {
            $wellFormed = false;
        }
    }
    check($wellFormed, 'every part is well-formed XML');
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $wb    = (string) $zip->getFromName('xl/workbook.xml');
    $zip->close();
    @unlink($file);
    check(str_contains($sheet, '<c r="A1" s="1" t="inlineStr"><is><t xml:space="preserve">Product Code</t></is></c>') && str_contains($sheet, '<c r="J1" s="1" t="inlineStr"><is><t xml:space="preserve">SDS Version</t></is></c>'),
        'row 1: the headers, bold style');
    check(str_contains($sheet, '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>') && str_contains($sheet, '<autoFilter ref="A1:J3"/>')
        && str_contains($wb, '<definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">&apos;Sum mary  Acme&apos;!$A$1:$J$3</definedName>'),
        'header row frozen, a filter on it; the sheet name cleaned for Excel', $wb);
    check(str_contains($sheet, '<col min="4" max="4" width="60" customWidth="1"/>') && str_contains($sheet, '<col min="6" max="6" width="70" customWidth="1"/>'), 'column widths');
    check(str_contains($sheet, '<c r="D2" s="2" t="inlineStr"><is><t xml:space="preserve">H315: Causes skin irritation' . "\n" . 'H319: Causes serious eye irritation'),
        'statements: one per line in a wrapped cell');
    check(str_contains($sheet, '<c r="A3" s="2" t="inlineStr"><is><t xml:space="preserve">=HYPERLINK(&quot;http://x&quot;)</t></is></c>') && !str_contains($sheet, '<f>'),
        'a value starting with "=" is text, never a formula');
    check(str_contains($sheet, '<c r="C3" s="2"/>') && str_contains($sheet, '<c r="E3" s="2"/>') && str_contains($sheet, 'Ünïcödé — ✓'),
        'empty and missing cells written empty; Unicode kept');
}

// ---------------------------------------------------------------------
echo "\nd. wiring\n";
$src  = static fn(string $p): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $p));
$app  = $src('src/Core/App.php');
$ctl  = $src('src/Controllers/PrivateLabelController.php');
$view = $src('src/Views/private-label/manufacturer.php');
check(str_contains($app, "\$router->get('/private-label/manufacturer/{id}/summary-spreadsheet', 'PrivateLabelController@summarySpreadsheet');"), 'route');
$start = strpos($ctl, 'public function summarySpreadsheet(');
$body  = $start === false ? '' : substr($ctl, $start, (int) strpos($ctl, "\n    }\n", $start) - $start);
check(str_contains($body, '$this->requireRead();'), 'private label read permission (as the other downloads)');
check(str_contains($body, "AuditService::log('manufacturer', (string) \$mid, 'private_label_summary_download'"), 'audited per download');
check(str_contains($body, 'session_write_close()') && strpos($body, 'session_write_close()') < strpos($body, 'readfile($tmp)')
    && str_contains($body, "header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');"),
    'the session lock is released before the file is sent; an Excel content type');
check(str_contains($body, '@unlink($tmp);') && str_contains($body, "'No active private label items for '"), 'temp file removed; no items: a message, no empty file');
check(str_contains($view, 'href="/private-label/manufacturer/<?= $mid ?>/summary-spreadsheet"') && str_contains($view, '>Summary Spreadsheet</a>'), 'button "Summary Spreadsheet" on the manufacturer page');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
