#!/usr/bin/env php
<?php
/**
 * Mexico / South America GHS label (Spanish, OL835; owner, 2026-12-17/18)
 * — DB-free. Checked on real label PDFs read back with
 * tests/Support/PdfText.php (mm, top-left origin, y = baseline):
 *
 *   [1] net weight in kg (SpanishLabel::netWeightKg()): LB/LBS/POUND(S),
 *       OZ, G/GR/GRAM(S), KG/KGS/KILOGRAM(S), case ignored; 2 decimals,
 *       trailing zeros dropped, decimal point (5 LBS 2.27, 50 LBS 22.68,
 *       20 KG 20); a volume unit, an unknown unit, a value that is not a
 *       number (commas, signs, words), a weight under 0.01 kg, a value
 *       longer than 10 characters and a weight over 100000 kg refused,
 *       each with its message (review 2026-12-18: forged values printed
 *       'inf');
 *   [2] lot -> FECHA DE FABRICACIÓN (lotDate(), lotError()): 9 or 10
 *       digits (CMS lots are YYMMDD###; the owner wrote YYMMDD####), the
 *       first six a real date in 2000-2099, DD/MM/AAAA; a date after today
 *       (one day of slack) refused (review 2026-12-18);
 *   [3] Product code (CLAVE DEL PRODUCTO) list (productCodeOptions()): our
 *       code without its pack size first, then the alias codes once each
 *       (case ignored), natural order; isTemplate(); the fixed words
 *       (texts(), es.php labels.ghs_label_*); the list entries
 *       (SpanishLabelLists::cleanImporter() / cleanProductType(): accents
 *       typed as separate marks composed, an unprintable character named
 *       by its code point; hasPhone()) and
 *       LabelPDFService::unprintableCharacters();
 *   [4] the Spanish OL835 label for the base, danger, stress (16 H, 18 P),
 *       not classified and H227-only fixtures, the sample importer (3
 *       address lines) and a long one (4 lines): the seven header lines in
 *       order; the signal word (PELIGRO and ATENCIÓN bold black, owner
 *       2026-12-18; none when not classified); the statements as the
 *       Spanish SDS prints them
 *       (ghs_es.php), "Consulte la HDS ..." when they do not all fit; the
 *       no-hazard texts in Spanish; no English fixed word, no Prop 65
 *       warning (even when the product has one), no product name, no
 *       supplier block; accents print (FABRICACIÓN, LITOGRAFÍA, MÉXICO), no
 *       '?'; every run inside its field and at 6 pt or more; pictograms in
 *       their field (down to the foot of the label), at most 11 mm, six of
 *       them 10.1 mm; no colour block: no rectangle anywhere on the sheet
 *       (owner 2026-12-18: "Leave out the color box on the spanish label";
 *       generateSpanishFromTemplate() takes no colour); every label of the
 *       sheet the same;
 *       an importer too long for 6 pt prints smaller on its own, the other
 *       header lines keeping 6 pt; sub-coded statements (H350i, H360FD ...)
 *       in their own Spanish words; a service that printed a Spanish label
 *       prints English labels after it;
 *   [5] source checks for what the HTTP layer does (no web server here):
 *       generate() branches before the English path, every refusal, the
 *       routes, the lists' permission and CSRF, the page's box (hidden and
 *       disabled until OL835 is picked), migration 076; a resale item
 *       prints (owner 2026-12-18: "Allow them") from its Spanish resale
 *       sheet, under the English label's gate (resaleAutoPublishError()),
 *       its code list its printed code and its aliases; the Color Block not
 *       read in Spanish mode and hidden (not posted) on the page.
 *
 * Run (PHP 8.4, production):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/SpanishLabelTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);

require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';
require_once $basePath . '/tests/Support/SdsFixture.php';

use SDS\Services\GHSStatements;
use SDS\Services\LabelPDFService;
use SDS\Services\SpanishLabel;
use SDS\Services\SpanishLabelLists;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);
ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'eslbl'));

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
        echo '       actual: ' . (is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
    }
}

// ── [1] kg ─────────────────────────────────────────────────────────────
echo "[1] Net weight in kg\n";
$kg = static fn(string $v, string $u): ?string => SpanishLabel::netWeightKg($v, $u)['kg'];
foreach ([
    ['5', 'LBS', '2.27'], ['50', 'LBS', '22.68'], ['20', 'KG', '20'], ['1', 'lb', '0.45'], ['2', 'Pounds', '0.91'], ['1', 'POUND', '0.45'],
    ['16', 'OZ', '0.45'], ['1', 'oz', '0.03'], ['500', 'G', '0.5'], ['1000', 'gr', '1'], ['250', 'Grams', '0.25'], ['1', 'GRAM', '0'],
    ['2.5', 'kgs', '2.5'], ['1', 'Kilograms', '1'], ['.5', 'KG', '0.5'], ['5.', 'LBS', '2.27'], ['5', 'lbs.', '2.27'], ['400', 'LBS', '181.44'],
    ['2000', 'KG', '2000'], ['0.004', 'KG', '0'], ['0.005', 'KG', '0.01'], ['55', 'LB', '24.95'],
] as [$v, $u, $want]) {
    $r = SpanishLabel::netWeightKg($v, $u);
    if ($want === '0') {
        check($r['kg'] === null && str_contains((string) $r['error'], 'less than 0.01 kg'), "{$v} {$u}: under 0.01 kg refused", $r);
    } else {
        check($r['kg'] === $want && $r['error'] === null, "{$v} {$u} -> {$want} kg", $r);
    }
}
foreach (['GAL', 'gal', 'L', 'ML', 'FL OZ', 'fl. oz', 'FLOZ', 'QT', 'PT', 'Liters'] as $u) {
    $r = SpanishLabel::netWeightKg('5', $u);
    check($r['kg'] === null && str_contains((string) $r['error'], 'is a volume unit') && str_contains((string) $r['error'], 'LBS, OZ, G or KG'), "5 {$u}: volume unit refused", $r);
}
foreach (['EA', 'PAIL', 'TON'] as $u) {
    $r = SpanishLabel::netWeightKg('5', $u);
    check($r['kg'] === null && str_contains((string) $r['error'], 'is not a weight unit'), "5 {$u}: not a weight unit", $r);
}
foreach (['1,000', '-5', '5 lbs', 'five', '1e3', '5..2', '+5', '0x10'] as $v) {
    $r = SpanishLabel::netWeightKg($v, 'LBS');
    check($r['kg'] === null && str_contains((string) $r['error'], 'is not a number'), "\"{$v}\" LBS: not a number", $r);
}
$r = SpanishLabel::netWeightKg('', 'LBS');
check($r['kg'] === null && str_contains((string) $r['error'], 'Enter the net weight'), 'blank value refused', $r);
foreach ([str_repeat('9', 400), '12345678901', str_repeat('9', 30)] as $v) {
    $r = SpanishLabel::netWeightKg($v, 'KG');
    check($r['kg'] === null && str_contains((string) $r['error'], 'longer than 10 characters') && !str_contains((string) $r['error'], $v),
        strlen($v) . ' characters refused (the page\'s box holds 10; no \'inf\')', $r);
}
foreach ([['9999999999', 'KG'], ['100001', 'KG'], ['220463', 'LBS'], ['99999999', 'GR'], ['9999999.99', 'KGS']] as [$v, $u]) {
    $r = SpanishLabel::netWeightKg($v, $u);
    $ok = $u === 'GR' ? $r['kg'] === '100000' : ($r['kg'] === null && str_contains((string) $r['error'], 'more than 100000 kg'));
    check($ok, "{$v} {$u}: " . ($u === 'GR' ? 'just under the cap' : 'over 100000 kg refused'), $r);
}
foreach ([['100000', 'KG', '100000'], ['220462', 'LBS', '99999.88'], ['9999999999', 'G', null]] as [$v, $u, $want]) {
    $r = SpanishLabel::netWeightKg($v, $u);
    check($want === null ? ($r['kg'] === null && str_contains((string) $r['error'], 'more than 100000 kg')) : ($r['kg'] === $want && $r['error'] === null), "{$v} {$u} -> " . ($want ?? 'refused'), $r);
}
$r = SpanishLabel::netWeightKg('5', '');
check($r['kg'] === null && str_contains((string) $r['error'], 'Pick the unit'), 'blank unit refused', $r);
check(SpanishLabel::formatKg(22.6796185) === '22.68' && SpanishLabel::formatKg(20.0) === '20' && SpanishLabel::formatKg(2.5) === '2.5' && SpanishLabel::formatKg(0.004) === '0',
    'formatKg(): 2 decimals, no trailing zeros, decimal point');
check(SpanishLabel::isWeightUnit('LBS') && SpanishLabel::isWeightUnit('kg') && !SpanishLabel::isWeightUnit('GAL') && !SpanishLabel::isWeightUnit('FL OZ') && SpanishLabel::isVolumeUnit('fl oz'),
    'isWeightUnit() / isVolumeUnit()');
check(SpanishLabel::normalizeUnit(' fl.  oz ') === 'FL OZ' && SpanishLabel::normalizeUnit('lbs.') === 'LBS', 'normalizeUnit()');

// ── [2] lot date ───────────────────────────────────────────────────────
echo "\n[2] Lot -> FECHA DE FABRICACIÓN\n";
foreach ([
    ['261218014', '18/12/2026'], ['2412170001', '17/12/2024'], ['240229001', '29/02/2024'], ['000101001', '01/01/2000'], ['991231999', '31/12/2099'],
    [' 2412170001 ', '17/12/2024'],
    ['250229001', null], ['240230001', null], ['241301001', null], ['241200001', null], ['12345678', null], ['24121700011', null], ['', null],
    ['2412A7001', null], ['24-12-17-001', null],
] as [$lot, $want]) {
    check(SpanishLabel::lotDate($lot) === $want, "lotDate(\"{$lot}\") = " . var_export($want, true), SpanishLabel::lotDate($lot));
}
check(SpanishLabel::lotError('261218014') === null && SpanishLabel::lotError('2412170001') === null, 'lotError(): a 9 and a 10 digit lot print');
check(str_contains((string) SpanishLabel::lotError('123456'), 'must be the 9 or 10 digit lot'), 'lotError(): 6 digits refused with the format', SpanishLabel::lotError('123456'));
check(str_contains((string) SpanishLabel::lotError('240230001'), 'does not start with a real date') && str_contains((string) SpanishLabel::lotError('240230001'), '24-02-30'),
    'lotError(): Feb 30 refused, naming the date read', SpanishLabel::lotError('240230001'));
// A date after today is a typo (review 2026-12-18: 621218014 for 261218014 printed 18/12/2062).
foreach ([['621218014', 'refused'], ['991231001', 'refused'], ['261220001', 'refused'], ['261219001', null], ['261218014', null], ['190107008', null], ['000101001', null]] as [$lot, $want]) {
    $e = SpanishLabel::lotError($lot, '2026-12-18');
    check($want === null ? $e === null : (str_contains((string) $e, 'manufacturing date in the future') && str_contains((string) $e, SpanishLabel::lotDate($lot) ?? '?')),
        "lotError(\"{$lot}\") on 2026-12-18: " . ($want ?? 'prints') . ($lot === '261219001' ? ' (one day of slack)' : ''), $e);
}
check(SpanishLabel::lotError('270101001', '2026-12-31') === null && SpanishLabel::lotError('270102001', '2026-12-31') !== null, 'lotError(): the slack crosses the year end');
check(SpanishLabel::lotError('261218014') === null && str_contains((string) SpanishLabel::lotError('991231001'), 'in the future'), 'lotError(): today from the clock by default');

// ── [3] product codes, template, texts, lists ──────────────────────────
echo "\n[3] Product codes, template, words, lists\n";
check(SpanishLabel::productCodeOptions('R1055-84', ['UV49-9800', 'uv49-9800', 'R1055', 'AB-10', 'AB-2', '', '  ']) === ['R1055', 'AB-2', 'AB-10', 'UV49-9800'],
    'master without its pack size first; aliases once each (case ignored), natural order; our code not repeated', SpanishLabel::productCodeOptions('R1055-84', ['UV49-9800', 'uv49-9800', 'R1055', 'AB-10', 'AB-2', '', '  ']));
check(SpanishLabel::productCodeOptions('KT25-024U-01HA', []) === ['KT25-024U-01HA'], 'a resale item\'s printed code as it is, no aliases');
check(SpanishLabel::productCodeOptions('E6391-50-10', ['ZZ-1']) === ['E6391', 'ZZ-1'], 'E6391-50-10 -> E6391 (pack extension list)');
check(SpanishLabel::isTemplate(['name' => 'OL835']) && SpanishLabel::isTemplate(['name' => ' ol835 ']) && !SpanishLabel::isTemplate(['name' => 'OL835 copy'])
    && !SpanishLabel::isTemplate(['name' => 'OL2097WR']) && !SpanishLabel::isTemplate([]), 'isTemplate(): the OL835 row by name');
$es = SpanishLabel::texts();
foreach (['product' => 'PRODUCTO', 'importer' => 'IMPORTADOR', 'made_in' => 'HECHO EN', 'country_of_origin' => 'EUA', 'product_code' => 'CLAVE DEL PRODUCTO', 'lot' => 'LOTE',
          'manufacture_date' => 'FECHA DE FABRICACIÓN', 'net_contents_kg' => 'CONTENIDO EN KGS', 'h_heading' => 'Indicaciones de Peligro:', 'p_heading' => 'Consejos de Prudencia:',
          'no_pictograms' => 'No se requieren pictogramas SGA.', 'none_required' => 'No se requieren.'] as $k => $want) {
    check(($es[$k] ?? null) === $want, "texts()['{$k}'] = {$want}", $es[$k] ?? null);
}
$esFile = require $basePath . '/templates/translations/es.php';
foreach ($es as $k => $v) {
    check(is_string($v) && $v !== '' && !str_starts_with($v, 'labels.'), "texts()['{$k}'] comes from es.php", $v);
}
check(str_contains($es['not_classified'], 'No clasificado') && str_contains($es['h_note_more'], 'Consulte la HDS') && $esFile['labels']['ghs_label_manufacture_date'] === 'FECHA DE FABRICACIÓN',
    'the no-hazard sentence and the notes are Spanish, in es.php labels');
$c = SpanishLabelLists::cleanImporter("  IMPORTADORA   EJEMPLO S.A. DE C.V. ", "AV. UNO 1\r\n\r\n  COL. CENTRO \n06000 CDMX, MÉXICO\n");
check($c['error'] === null && $c['name'] === 'IMPORTADORA EJEMPLO S.A. DE C.V.' && $c['address'] === "AV. UNO 1\nCOL. CENTRO\n06000 CDMX, MÉXICO", 'cleanImporter(): spaces and blank lines tidied', $c);
check(str_contains((string) SpanishLabelLists::cleanImporter('', 'X')['error'], 'name'), 'cleanImporter(): a name is needed');
check(str_contains((string) SpanishLabelLists::cleanImporter('A', "1\n2\n3\n4\n5\n6")['error'], 'room for 5'), 'cleanImporter(): 6 address lines refused');
check(str_contains((string) SpanishLabelLists::cleanImporter('A', str_repeat('x', 101))['error'], 'longer than 100'), 'cleanImporter(): a line over 100 characters refused');
check(str_contains((string) SpanishLabelLists::cleanImporter('A → B', 'X')['error'], '"→" (U+2192)'), 'cleanImporter(): a character the label cannot print refused, named with its code point',
    SpanishLabelLists::cleanImporter('A → B', 'X')['error']);
// Accents typed as separate marks (pasted from a Mac or a PDF) are composed (review 2026-12-18).
$c = SpanishLabelLists::cleanImporter("A\u{0301}CME DISTRIBUCIO\u{0301}N", "CALLE NIN\u{0303}OS HE\u{0301}ROES 1\nC\u{0327}A U\u{0308}");
check($c['error'] === null && $c['name'] === 'ÁCME DISTRIBUCIÓN' && $c['address'] === "CALLE NIÑOS HÉROES 1\nÇA Ü", 'cleanImporter(): A + U+0301 is Á, N + U+0303 is Ñ (composed)', $c);
check(SpanishLabelLists::cleanProductType("TINTAS PARA LITOGRAFI\u{0301}A")['name'] === 'TINTAS PARA LITOGRAFÍA', 'cleanProductType(): composed accents (LITOGRAFÍA)');
$e = (string) SpanishLabelLists::cleanImporter("Q\u{0301}UIMICA", '')['error'];
check(str_contains($e, 'U+0301') && str_contains($e, 'accent typed on its own') && !str_contains($e, '""') && !str_contains($e, "\u{0301}"),
    'cleanImporter(): an accent on a letter the font has no accented form of is named U+0301, not shown as empty quotes', $e);
check(SpanishLabelLists::composeAccents("e\u{0301}n\u{0303}") === 'éñ' && SpanishLabelLists::composeAccents('ÁÉÍÓÚ ñ') === 'ÁÉÍÓÚ ñ', 'composeAccents()');
// A telephone line (GHS: the importer's name, address and telephone; Manage lists warns without one).
foreach ([["AV. UNO 1\nTEL. 55 1234", true], ["AV. UNO 1\nTeléfono: (55) 1234-5678", true], ["CALLE 5\n+52 55 1234 5678", true], ["06500 CDMX\n55-1234-5678", true],
          ["AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO", false], ["RFC IEJ123456AB1\nC.P. 06500", false], ['', false]] as [$a, $want]) {
    check(SpanishLabelLists::hasPhone($a) === $want, 'hasPhone(' . json_encode($a, JSON_UNESCAPED_UNICODE) . ') = ' . var_export($want, true));
}
check(SpanishLabelLists::cleanProductType(' tintas  para litografía ')['name'] === 'tintas para litografía' && SpanishLabelLists::cleanProductType('')['error'] !== null
    && SpanishLabelLists::cleanProductType(str_repeat('A', 101))['error'] !== null && SpanishLabelLists::cleanProductType('CO₂ INK')['error'] !== null, 'cleanProductType()');
check(LabelPDFService::unprintableCharacters('TINTAS PARA LITOGRAFÍA ñ ü € “x” – ¿¡') === [] && LabelPDFService::unprintableCharacters('CO₂ → ≥ ₂') === ['₂', '→', '≥'],
    'unprintableCharacters(): WinAnsi prints, others listed once', LabelPDFService::unprintableCharacters('CO₂ → ≥ ₂'));

// ── [4] the label ──────────────────────────────────────────────────────
echo "\n[4] The Spanish OL835 label\n";
$ol835 = ['id' => 1, 'name' => 'OL835', 'label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6, 'margin_left' => '31.7500',
    'margin_top' => '17.4625', 'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'];

$base = SdsFixture::localise(SdsFixture::base(), 'es');
$base['prop65_result'] = ['requires_warning' => true, 'cancer_chemicals' => ['Carbon black'], 'repro_chemicals' => ['Toluene']];   // never printed on this label
$danger = SdsFixture::danger($base);
$stress = $danger;
$stressH = ['H315', 'H319', 'H411', 'H225', 'H318', 'H350', 'H302', 'H317', 'H335', 'H361', 'H373', 'H412', 'H340', 'H360', 'H370', 'H372'];
$stressP = ['P303+P361+P353', 'P264', 'P280', 'P302+P352', 'P305+P351+P338', 'P337+P313', 'P273', 'P501', 'P201', 'P210', 'P233', 'P240', 'P261', 'P270', 'P272', 'P308+P313', 'P403+P235', 'P405'];
$stress['sections'][2]['h_statements'] = array_map(static fn(string $c): array => ['code' => $c, 'text' => ''], $stressH);
$stress['sections'][2]['p_statements'] = array_map(static fn(string $c): array => ['code' => $c, 'text' => ''], $stressP);
$unclassified = $base;
$unclassified['sections'][2] = array_merge($unclassified['sections'][2], ['signal_word' => null, 'signal_word_en' => null, 'pictograms' => [], 'hazard_classes' => [],
    'h_statements' => [], 'p_statements' => [], 'is_classified' => false]);
$unclassified['hazard_result']['signal_word'] = null;
$h227 = $base;
$h227['sections'][2] = array_merge($h227['sections'][2], ['signal_word' => 'Warning', 'signal_word_en' => 'Warning', 'pictograms' => [],
    'hazard_classes' => [['class' => 'Flammable Liquids', 'category' => 'Category 4', 'h_codes' => ['H227']]],
    'h_statements' => [['code' => 'H227', 'text' => '']], 'p_statements' => [['code' => 'P210', 'text' => ''], ['code' => 'P280', 'text' => ''], ['code' => 'P501', 'text' => '']]]);
$fixtures = [];
foreach (['base' => $base, 'danger' => $danger, 'stress' => $stress, 'unclassified' => $unclassified, 'h227' => $h227] as $n => $d) {
    $fixtures[$n] = SdsFixture::ghsInLanguage($d, 'es');
}

$header = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.',
    'importer_address' => "AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO",
    'product_code' => 'R1055', 'lot' => '2412170001', 'manufacture_date' => '17/12/2024', 'net_kg' => '22.68'];
$longHeader = $header;
$longHeader['importer_address'] = "AV. PASEO DE LA REFORMA 505, PISO 12, OFICINA 1203\nCOL. CUAUHTÉMOC, ALCALDÍA CUAUHTÉMOC\n06500 CIUDAD DE MÉXICO, CDMX, MÉXICO\nTEL. +52 55 1234 5678  RFC IEJ123456AB1";
$longHeader['product_code'] = 'KT25-024U-01HA';

$W = 152.4; $Hh = 38.1; $ML = 31.75; $MT = 17.4625; $VS = 3.175;
$englishWords = ['Hazard Statements', 'Precautionary Statements', 'See SDS', 'None required', 'No GHS pictograms', 'Not classified as hazardous', 'LOT:', 'NET WT',
    'DANGER', 'WARNING', 'Warning', 'Danger', 'Test Co', 'Testville', '(555) 000-0000', 'Smoke Test Ink', 'TEST-001', 'DANGER-5', 'P65Warnings', 'California', 'ADVERTENCIA',
    'Causes', 'Wash hands', 'Wear protective', 'Dispose of', 'OSHA', 'HazCom', '1910.1200'];
$sizesSeen = [];

$normal = static fn(string $t): string => (string) preg_replace('/(?<=\p{L})- (?=\p{L})/u', '-', (string) preg_replace('/\s+/u', ' ', $t));
foreach ($fixtures as $name => $data) {
    foreach (['sample' => $header, 'long importer' => $longHeader] as $hk => $hdr) {
        $pdf = (new LabelPDFService())->generateSpanishFromTemplate($data, $ol835, 6, $hdr);
        $doc = PdfText::fromString($pdf);
        $tag = "{$name}/{$hk}";
        check($doc->pageCount() === 1, "{$tag}: one sheet");
        $f = LabelPDFService::spanishFieldRects($ML, $MT, $W, $Hh);
        $rules = [$ML + 1 + 0.365 * ($W - 2), $ML + 1 + 0.525 * ($W - 2)];
        $runs = array_values(array_filter($doc->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && !str_starts_with(trim($r['text']), 'Powered by')));
        $first = array_values(array_filter($runs, static fn(array $r): bool => $r['y'] < $MT + $Hh));
        $inBox = static fn(array $r, array $b): bool => $r['x'] >= $b['x'] - 0.01 && $r['x2'] <= $b['x'] + $b['w'] + 0.01
            && $r['y'] - 0.931 * $r['size'] / 2.834645669 >= $b['y'] - 0.05 && $r['y'] + 0.225 * $r['size'] / 2.834645669 <= $b['y'] + $b['h'] + 0.05;
        $text = static function (array $rs) use ($normal): string {
            usort($rs, static fn(array $a, array $b): int => [round($a['y'], 2), $a['x']] <=> [round($b['y'], 2), $b['x']]);
            return $normal(implode(' ', array_column($rs, 'text')));
        };
        $hdrRuns = array_values(array_filter($first, static fn(array $r): bool => $r['x'] < $rules[0]));
        $stRuns = array_values(array_filter($first, static fn(array $r): bool => $r['x'] > $rules[1]));
        $midRuns = array_values(array_filter($first, static fn(array $r): bool => $r['x'] >= $rules[0] && $r['x'] <= $rules[1]));
        $hdrText = $text($hdrRuns);
        $stText = $text($stRuns);
        $all = $text($first);

        // The seven header lines, in order.
        $pos = -1;
        $order = true;
        $lines = ['PRODUCTO: TINTAS PARA LITOGRAFÍA', 'IMPORTADOR: IMPORTADORA EJEMPLO S.A. DE C.V.', 'HECHO EN: EUA', 'CLAVE DEL PRODUCTO: ' . $hdr['product_code'],
            'LOTE: 2412170001', 'FECHA DE FABRICACIÓN: 17/12/2024', 'CONTENIDO EN KGS: 22.68'];
        foreach ($lines as $want) {
            $p = mb_strpos($hdrText, $want);
            $order = $order && $p !== false && $p > $pos;
            $pos = $p === false ? $pos : $p;
        }
        check($order, "{$tag}: the seven header lines in order", $hdrText);
        $addr = SpanishLabelLists::addressLines($hdr['importer_address']);
        $pAddr = mb_strpos($hdrText, $addr[0]);
        check($pAddr !== false && $pAddr > mb_strpos($hdrText, 'IMPORTADOR:') && $pAddr < mb_strpos($hdrText, 'HECHO EN:') && mb_strpos($hdrText, end($addr)) !== false,
            "{$tag}: the importer's address under its name", $hdrText);
        $bold = array_values(array_filter($hdrRuns, static fn(array $r): bool => $r['font'] === 'Helvetica-Bold'));
        check(array_map(static fn(array $r): string => trim($r['text']), $bold) === ['PRODUCTO:', 'IMPORTADOR:', 'HECHO EN:', 'CLAVE DEL PRODUCTO:', 'LOTE:', 'FECHA DE FABRICACIÓN:', 'CONTENIDO EN KGS:'],
            "{$tag}: the header words bold, the values regular", array_column($bold, 'text'));
        check(str_contains($all, 'FABRICACIÓN') && str_contains($all, 'LITOGRAFÍA') && str_contains($all, 'MÉXICO') && !str_contains($all, '?'), "{$tag}: accents print, no '?'");
        $eng = array_values(array_filter($englishWords, static fn(string $w): bool => str_contains($all, $w)));
        check($eng === [], "{$tag}: no English fixed word, no Prop 65, no product name, no supplier block", $eng);

        // Every run inside its field, 6 pt or more.
        $out = [];
        foreach ($first as $r) {
            $box = $r['x'] < $rules[0] ? 'header' : ($r['x'] > $rules[1] ? 'statements' : ($r['y'] <= $f['signal_word']['y'] + $f['signal_word']['h'] + 0.5 ? 'signal_word' : 'pictograms'));
            if (!$inBox($r, $f[$box]) || $r['size'] < 6 - 1e-9) {
                $out[] = [$box, $r['text'], round($r['x'], 2), round($r['x2'], 2), round($r['y'], 2), $r['size']];
            }
        }
        check($out === [], "{$tag}: every run inside its field, at 6 pt or more", $out);
        $stSize = $stRuns === [] ? null : min(array_column($stRuns, 'size'));
        $hdrSize = $hdrRuns === [] ? null : min(array_column($hdrRuns, 'size'));
        $sizesSeen[$tag] = [$hdrSize, $stSize];

        // Signal word.
        $sw = array_values(array_filter($midRuns, static fn(array $r): bool => in_array(trim($r['text']), ['PELIGRO', 'ATENCIÓN'], true)));
        if ($name === 'unclassified') {
            check($sw === [], "{$tag}: no signal word");
        } elseif ($name === 'danger' || $name === 'stress') {
            // Black, not red (owner, 2026-12-18: "DANGER shouldn't be in red").
            check(count($sw) === 1 && $sw[0]['color'] === [0.0, 0.0, 0.0] && $sw[0]['font'] === 'Helvetica-Bold', "{$tag}: PELIGRO, bold, black", $sw);
        } else {
            check(count($sw) === 1 && trim($sw[0]['text']) === 'ATENCIÓN' && $sw[0]['color'] === [0.0, 0.0, 0.0] && $sw[0]['font'] === 'Helvetica-Bold', "{$tag}: ATENCIÓN, bold, black", $sw);
        }

        // Statements as the Spanish SDS prints them.
        $s2 = $data['sections'][2];
        $hTexts = array_map(static fn(array $s): string => rtrim((string) $s['text'], '.'), $s2['h_statements']);
        $pTexts = array_map(static fn(array $s): string => rtrim((string) $s['text'], '.'), $s2['p_statements']);
        $spanishOk = true;
        foreach (array_merge($s2['h_statements'], $s2['p_statements']) as $s) {
            $want = $s['code'][0] === 'H' ? GHSStatements::hText($s['code'], 'es') : GHSStatements::pText($s['code'], 'es');
            $english = $s['code'][0] === 'H' ? GHSStatements::hText($s['code']) : GHSStatements::pText($s['code']);
            $spanishOk = $spanishOk && $s['text'] === $want && $want !== '' && $want !== $english;
        }
        check($spanishOk, "{$tag}: the fixture's statements are the Spanish SDS texts (ghs_es.php)");
        if (in_array($name, ['base', 'danger', 'h227'], true)) {
            $missing = array_values(array_filter(array_merge($hTexts, $pTexts), static fn(string $t): bool => !str_contains($stText, $normal($t))));
            check($missing === [] && str_starts_with($stText, 'Indicaciones de Peligro:') && str_contains($stText, 'Consejos de Prudencia:'),
                "{$tag}: every hazard and precautionary statement, Spanish headings", ['missing' => $missing, 'text' => $stText]);
        } elseif ($name === 'stress') {
            check(str_starts_with($stText, 'Indicaciones de Peligro:') && str_contains($stText, 'Consulte la HDS'), "{$tag}: the statements that fit, then \"Consulte la HDS ...\"", $stText);
        } else {
            // Not the OSHA sentence: OSHA does not apply in Mexico / South America (owner; review 2026-12-18).
            check($stText === 'Indicaciones de Peligro: No se requieren. Consejos de Prudencia: No se requieren. No clasificado como peligroso según el SGA.',
                "{$tag}: the no-hazard texts in Spanish, not classified under GHS (SGA)", $stText);
        }
        $note = $text(array_values(array_filter($midRuns, static fn(array $r): bool => !in_array(trim($r['text']), ['PELIGRO', 'ATENCIÓN'], true))));
        if (in_array($name, ['unclassified', 'h227'], true)) {
            check($note === 'No se requieren pictogramas SGA.', "{$tag}: \"No se requieren pictogramas SGA.\" in the pictogram field", $note);
        } else {
            check($note === '', "{$tag}: no pictogram note", $note);
        }

        // Pictograms (the middle column below the signal word, down to the foot), no colour block, rules.
        $imgs = array_values(array_filter($doc->images(1), static fn(array $i): bool => $i['y'] < $MT + $Hh));
        $pf = $f['pictograms'];
        $imgOut = array_values(array_filter($imgs, static fn(array $i): bool => $i['x'] < $pf['x'] - 0.01 || $i['x'] + $i['w'] > $pf['x'] + $pf['w'] + 0.01
            || $i['y'] < $pf['y'] - 0.01 || $i['y'] + $i['h'] > $pf['y'] + $pf['h'] + 0.01 || $i['w'] > 11.0 + 1e-6));
        check(count($imgs) === count($s2['pictograms']) && $imgOut === [] && abs($pf['y'] + $pf['h'] - ($MT + $Hh - 1)) < 1e-6,
            "{$tag}: " . count($s2['pictograms']) . ' pictograms inside their field (to the foot of the label), at most 11 mm', ['n' => count($imgs), 'out' => $imgOut]);
        if (count($imgs) === 6) {
            // Six: 2 a row, 3 rows, 10.1 mm (8.3 mm while the colour block took the foot of the column).
            check(abs($imgs[0]['w'] - ((0.87 * ($Hh - 2) - 1) / 3)) < 0.001 && count(array_unique(array_map(static fn(array $i): string => sprintf('%.3f', $i['y']), $imgs))) === 3,
                "{$tag}: six pictograms 2 a row in 3 rows, " . round($imgs[0]['w'], 2) . ' mm', $imgs[0]['w']);
        }
        // No colour block anywhere: the sheet has no rectangle at all, filled or outlined (re, or four
        // stroked sides), in the middle column or elsewhere (the top-right corner, where
        // renderColorBlockForLabel() puts a block when the template places none, included).
        $boxes = ['rects' => $doc->rects(1), 'borders' => $doc->borders(1)];
        check($boxes['rects'] === [] && $boxes['borders'] === [], "{$tag}: no colour block (no rectangle, filled or outlined) anywhere on the sheet", $boxes);
        $vert = array_values(array_filter($doc->segments(1), static fn(array $s): bool => abs($s['x1'] - $s['x2']) < 0.001 && $s['y1'] < $MT + $Hh));
        check(count($vert) === 2 && abs($vert[0]['x1'] - $rules[0]) < 0.01 && abs($vert[1]['x1'] - $rules[1]) < 0.01, "{$tag}: a thin rule between the columns", $vert);

        // Every label of the sheet prints the same.
        $sig = static fn(array $rs, float $dy): array => array_map(static fn(array $r): array => [round($r['x'], 3), round($r['y'] - $dy, 3), $r['size'], $r['font'], $r['text']], $rs);
        $same = true;
        for ($i = 1; $i < 6; $i++) {
            $dy = $i * ($Hh + $VS);
            $li = array_values(array_filter($runs, static fn(array $r): bool => $r['y'] > $MT + $dy && $r['y'] < $MT + $dy + $Hh));
            $same = $same && $sig($li, $dy) === $sig($first, 0.0);
        }
        check($same && count($doc->images(1)) === 6 * count($imgs), "{$tag}: the six labels of the sheet are the same");
    }
}
// The worst case fits at 6 pt or more (reported).
foreach ($sizesSeen as $tag => [$h, $s]) {
    echo sprintf("  info %-28s header %s pt, statements %s pt\n", $tag, $h === null ? '-' : (string) $h, $s === null ? '-' : (string) $s);
}
$minAll = min(array_map(static fn(array $v): float => (float) min(array_filter($v, static fn($x): bool => $x !== null)), $sizesSeen));
check($minAll >= 6.0, 'worst case (stress fixture, long importer): nothing below 6 pt', $minAll);

// A label sheet starting at another row (quantity 8 = one sheet and two labels).
$pdf = (new LabelPDFService())->generateSpanishFromTemplate($fixtures['danger'], $ol835, 8, $header);
check(PdfText::fromString($pdf)->pageCount() === 2, '8 labels on OL835 (6 a sheet): two sheets');
// The sheet geometry comes from the template row: margins moved 2 mm move the label.
$moved = $ol835;
$moved['margin_left'] = '33.7500';
$moved['margin_top'] = '19.4625';
$a = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($fixtures['base'], $ol835, 1, $header))->runs(1)[0];
$b = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($fixtures['base'], $moved, 1, $header))->runs(1)[0];
check(abs($b['x'] - $a['x'] - 2) < 0.001 && abs($b['y'] - $a['y'] - 2) < 0.001, 'OL835 margins read from the template row (printer alignment carries over)');
// A sheet signal word in English (not generated in Spanish) still prints in Spanish.
$enSignal = $fixtures['danger'];
$enSignal['sections'][2]['signal_word'] = 'Danger';
$t = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($enSignal, $ol835, 1, $header))->text(1);
check(str_contains($t, 'PELIGRO') && !str_contains($t, 'DANGER'), 'an English signal word is printed in Spanish (PELIGRO)');
// Sub-codes: their own Spanish words (ghs_es.php h_sub_statements; review 2026-12-18), as the English
// label prints the English sub-code text; the case of the letters is part of the code.
$sub = $fixtures['base'];
$sub['sections'][2]['h_statements'] = [['code' => 'H350i', 'text' => ''], ['code' => 'H360FD', 'text' => ''], ['code' => 'H361fd', 'text' => ''], ['code' => 'H360Df', 'text' => ''],
    ['code' => 'H373xyz', 'text' => ''], ['code' => 'H315', 'text' => GHSStatements::hText('H315', 'es')]];
$sub['sections'][2]['p_statements'] = [['code' => 'P201', 'text' => '']];
$subDoc = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($sub, $ol835, 1, $header));
$t = $normal($subDoc->boxText(1, $ML + 1 + 0.53 * ($W - 2), 0, $ML + $W, $MT + $Hh));
foreach (['Puede provocar cáncer por inhalación', 'Puede perjudicar la fertilidad. Puede dañar al feto', 'Se sospecha que perjudica la fertilidad. Se sospecha que daña al feto',
          'Puede dañar al feto. Se sospecha que perjudica la fertilidad', rtrim(GHSStatements::hText('H373', 'es'), '.')] as $want) {
    check(str_contains($t, $want), "sub-code in Spanish: {$want}", $t);
}
check(!str_contains($t, 'May ') && !str_contains($t, 'Suspected') && !str_contains($t, 'o dañar al feto'), 'sub-codes: no English, and not the broader base-code text (H360 "o dañar al feto")', $t);
$gs = new ReflectionClass(GHSStatements::class);
$esSub = (require $basePath . '/templates/translations/ghs_es.php')['h_sub_statements'] ?? [];
check(array_keys($esSub) === array_keys($gs->getConstant('H_SUB_STATEMENTS')), 'ghs_es.php h_sub_statements: every sub-code GHSStatements knows, case kept', array_keys($esSub));
check(GHSStatements::subCodeHText('H350I', 'es') === 'Puede provocar cáncer por inhalación' && GHSStatements::subCodeHText('H360fd', 'es') === ''
    && GHSStatements::subCodeHText('H350i') === 'May cause cancer by inhalation' && GHSStatements::subCodeHText('H350i', 'xx') === '',
    'subCodeHText(): Spanish; an ambiguous case (H360fd) none; English unchanged; a language without the file none');
// A service that printed a Spanish label prints English after it (review 2026-12-18: its words were left Spanish).
$enData = SdsFixture::danger(SdsFixture::base());
$fresh = PdfText::fromString((new LabelPDFService())->generateFromTemplate($enData, ['product_code' => 'X'], '1', $ol835, 1));
$svc = new LabelPDFService();
$svc->generateSpanishFromTemplate($fixtures['danger'], $ol835, 1, $header);
$reused = PdfText::fromString($svc->generateFromTemplate($enData, ['product_code' => 'X'], '1', $ol835, 1));
check($reused->runs(1) === $fresh->runs(1) && str_contains($reused->text(1), 'Hazard Statements:') && !str_contains($reused->text(1), 'Indicaciones'),
    'the same service: an English OL835 label after a Spanish one prints exactly as from a new service');
$unc = $fixtures['unclassified'];
$enUnc = SdsFixture::base();
$enUnc['sections'][2] = array_merge($enUnc['sections'][2], ['signal_word' => null, 'pictograms' => [], 'hazard_classes' => [], 'h_statements' => [], 'p_statements' => [], 'is_classified' => false]);
$enUnc['hazard_result']['signal_word'] = null;
$svc->generateSpanishFromTemplate($unc, $ol835, 1, $header);
$a = PdfText::fromString($svc->generateFromTemplate($enUnc, ['product_code' => 'X'], '1', $ol835, 1));
$b = PdfText::fromString((new LabelPDFService())->generateFromTemplate($enUnc, ['product_code' => 'X'], '1', $ol835, 1));
check($a->runs(1) === $b->runs(1) && !str_contains($a->text(1), 'No se requieren'), 'the same service: the English no-hazard texts after a Spanish label');
$threw = false;
try {
    $svc->generateSpanishFromTemplate(['sections' => [2 => 'broken']], $ol835, 1, $header);   // fails after the words were switched
} catch (\Throwable $e) {
    $threw = true;
}
$c2 = PdfText::fromString($svc->generateFromTemplate($enData, ['product_code' => 'X'], '1', $ol835, 1));
check($threw && $c2->runs(1) === $fresh->runs(1), 'the same service: English again after a Spanish label that failed (the words come back on an exception too)');
$es2 = PdfText::fromString($svc->generateSpanishFromTemplate($fixtures['danger'], $ol835, 1, $header))->text(1);
check(str_contains($es2, 'Indicaciones de Peligro:') && !str_contains($es2, 'Hazard Statements'), 'the same service: Spanish again after English');

// An importer too long for 6 pt: it alone prints smaller; PRODUCTO, HECHO EN, CLAVE DEL PRODUCTO,
// LOTE, FECHA DE FABRICACIÓN and CONTENIDO EN KGS keep 6 pt (review 2026-12-18), inside the header.
$hf = LabelPDFService::spanishFieldRects($ML, $MT, $W, $Hh)['header'];
$realistic = $header;
$realistic['importer_name'] = 'IMPORTADORA Y DISTRIBUIDORA DE TINTAS GRÁFICAS DEL BAJÍO, S.A. DE C.V.';
$realistic['importer_address'] = "BLVD. ADOLFO LÓPEZ MATEOS 1234 PTE., INTERIOR 5, COL. JARDINES DEL MORAL\nC.P. 37160, LEÓN DE LOS ALDAMA, GUANAJUATO, ESTADOS UNIDOS MEXICANOS\n"
    . "TEL. +52 477 123 4567, +52 477 765 4321, FAX +52 477 111 2222, LADA 800\nRFC IDT0101011A1, CORREO: VENTAS.TINTAS@IMPORTADORA-BAJIO.EXAMPLE.MX";
$realistic['product_code'] = 'KT25-024U-01HA';
$maxed = $header;
$maxed['importer_name'] = str_repeat('IMPORTADORA EJEMPLO ', 6);
$maxed['importer_address'] = implode("\n", array_fill(0, 5, substr(str_repeat('AV. PASEO DE LA REFORMA 505 COL. CUAUHTÉMOC ', 3), 0, 100)));
$maxed['product_type'] = substr(str_repeat('TINTAS PARA LITOGRAFÍA ', 5), 0, 100);
$maxed['product_code'] = 'KT25-024U-01HA-SPECIAL';
foreach (['realistic long importer' => $realistic, 'maximum input' => $maxed] as $tag => $hdr) {
    $size = LabelPDFService::spanishHeaderSize($hdr, $W, $Hh, 7.0);
    $doc = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($fixtures['danger'], $ol835, 1, $hdr));
    $hr = array_values(array_filter($doc->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && $r['x'] < $hf['x'] + $hf['w'] + 0.01));
    usort($hr, static fn(array $a, array $b): int => [round($a['y'], 3), $a['x']] <=> [round($b['y'], 3), $b['x']]);
    // The runs of the importer: from IMPORTADOR: to the run before HECHO EN:.
    $iStart = $iEnd = null;
    foreach ($hr as $i => $r) {
        if (trim($r['text']) === 'IMPORTADOR:') {
            $iStart = $i;
        }
        if (trim($r['text']) === 'HECHO EN:') {
            $iEnd = $i - 1;
        }
    }
    $imp = $iStart === null || $iEnd === null ? [] : array_slice($hr, $iStart, $iEnd - $iStart + 1);
    $rest = $iStart === null || $iEnd === null ? $hr : array_merge(array_slice($hr, 0, $iStart), array_slice($hr, $iEnd + 1));
    check($size > 0 && $size < 6.0 && $imp !== [] && max(array_column($imp, 'size')) === min(array_column($imp, 'size')) && abs($imp[0]['size'] - $size) < 1e-6,
        "{$tag}: the importer prints at {$size} pt (spanishHeaderSize()), all of it at that size", array_unique(array_column($imp, 'size')));
    check($rest !== [] && min(array_column($rest, 'size')) >= 6.0 - 1e-9, "{$tag}: the other header lines keep 6 pt or more", array_unique(array_column($rest, 'size')));
    $hdrText = $normal(implode(' ', array_column($hr, 'text')));
    $pos = -1;
    $order = true;
    foreach (['PRODUCTO:', 'IMPORTADOR:', 'HECHO EN: EUA', 'CLAVE DEL PRODUCTO: ' . $hdr['product_code'], 'LOTE: 2412170001', 'FECHA DE FABRICACIÓN: 17/12/2024', 'CONTENIDO EN KGS: 22.68'] as $want) {
        $p = mb_strpos($hdrText, $want);
        $order = $order && $p !== false && $p > $pos;
        $pos = $p === false ? $pos : $p;
    }
    check($order, "{$tag}: the seven header lines in order", $hdrText);
    $outside = [];
    $overlap = [];
    $prev = null;
    foreach ($hr as $r) {
        $top = $r['y'] - 0.931 * $r['size'] / 2.834645669;
        $bottom = $r['y'] + 0.225 * $r['size'] / 2.834645669;
        if ($r['x'] < $hf['x'] - 0.01 || $r['x2'] > $hf['x'] + $hf['w'] + 0.01 || $top < $hf['y'] - 0.05 || $bottom > $hf['y'] + $hf['h'] + 0.05) {
            $outside[] = [$r['text'], round($r['y'], 2), $r['size']];
        }
        if ($prev !== null && abs($r['y'] - $prev['y']) > 1e-3 && $top < $prev['bottom'] - 1e-3) {
            $overlap[] = [$prev['text'], $r['text'], round($top, 3), round($prev['bottom'], 3)];
        }
        if ($prev === null || abs($r['y'] - $prev['y']) > 1e-3) {
            $prev = ['y' => $r['y'], 'bottom' => $bottom, 'text' => $r['text']];
        }
    }
    check($outside === [] && $overlap === [], "{$tag}: every header line inside the header field, none overlapping", ['outside' => $outside, 'overlap' => $overlap]);
}
check(LabelPDFService::spanishHeaderSize($header, $W, $Hh, 7.0) >= 6.0 && LabelPDFService::spanishHeaderSize($longHeader, $W, $Hh, 7.0) >= 6.0,
    'spanishHeaderSize(): the sample and the 4-line importer keep 6 pt or more');

// ── [5] source checks ──────────────────────────────────────────────────
echo "\n[5] Source checks (HTTP layer)\n";
$ctl = (string) file_get_contents($basePath . '/src/Controllers/LabelController.php');
$gen = substr($ctl, (int) strpos($ctl, 'public function generate(): void'));
check(strpos($gen, "\$this->generateSpanish();") !== false && strpos($gen, "\$this->generateSpanish();") < strpos($gen, '$finishedGoodId  = (int)'),
    'generate(): the Mexico / South America box branches off before the English path');
check(strpos($gen, "can_read('labels')") < strpos($gen, 'generateSpanish();'), 'generate(): the same permission check first');
$sp = substr($ctl, (int) strpos($ctl, 'private function generateSpanish(): never'));
$sp = substr($sp, 0, (int) strpos($sp, 'private static function spanishTarget'));
foreach (['SpanishLabel::lotError(', 'SpanishLabel::isTemplate(', 'SpanishLabelLists::available(', 'spanishProductCodes(', 'SpanishLabelLists::productType(',
          'SpanishLabelLists::importer(', 'SpanishLabel::netWeightKg(', 'label_alias_refused', "'Lot number must be 1 to 12 digits.'"] as $needle) {
    check(str_contains($sp, $needle), "generateSpanish() checks {$needle}");
}
$order = array_map(static fn(string $n): int => (int) strpos($sp, $n), ['spanishTarget(', 'lotError(', 'isTemplate(', 'available(', 'spanishProductCodes(', 'productType(', 'importer(', 'netWeightKg(', 'generateSpanishFromTemplate(']);
$sorted = $order;
sort($sorted);
check($order === $sorted, 'generateSpanish(): product, lot, template, migration, code, type, importer, weight, then the PDF', $order);
foreach (['labels print on the \' . SpanishLabel::TEMPLATE_NAME . \' template only', 'need migration 076', 'Pick the product code', 'or one of its aliases', 'Pick a product type (PRODUCTO)', 'Pick an importer (IMPORTADOR)'] as $msg) {
    check(str_contains($sp, $msg), "refusal message: {$msg}");
}
check(str_contains($sp, 'no label template has that name now') && str_contains($sp, "\$spanishTemplates = array_filter(LabelTemplate::all(), [SpanishLabel::class, 'isTemplate']);")
    && str_contains($sp, 'if ($spanishTemplates === []) {') && str_contains($sp, 'template, which is archived. Restore it on Label Templates.'),
    'generateSpanish(): when no template is named OL835 any more, the refusal says so (review 2026-12-18); when it is archived, that (2026-12-24)');
$st = substr($ctl, (int) strpos($ctl, 'private static function spanishTarget('));
$st = substr($st, 0, (int) strpos($st, 'private static function spanishProductCodes('));
$rmBranch = substr($st, (int) strpos($st, "if (!empty(\$resolved['rm_id'])) {"));
$rmBranch = substr($rmBranch, 0, (int) strpos($rmBranch, 'return $resolved;'));
check(str_contains($rmBranch, 'SDSReadinessService::resaleAutoPublishError($rmId, Database::getInstance())')
    && str_contains($rmBranch, "'No label printed for ' . \$resolved['display_code'] . '. ' . \$resaleBlock")
    && str_contains($rmBranch, 'generateForResaleRawMaterial($rmId, SpanishLabel::LANGUAGE)')
    && str_contains($rmBranch, "\$resolved['base']   = AliasResolver::stripPack(trim(\$resaleCode));") && str_contains($rmBranch, "\$resolved['source'] = ['fg' => null, 'rm' => \$rmId];")
    && !str_contains($st, 'is a resale item') && strpos($st, "isset(\$resolved['refused'])") < strpos($st, "\$resolved['rm_id']"),
    'spanishTarget(): a resale item prints (owner 2026-12-18), from its Spanish resale sheet, under the English gate and message, its code list from its base and the raw material');
$enGate = substr($gen, (int) strpos($gen, "if (!empty(\$resolved['rm_id'])) {"), 400);
check(str_contains($enGate, 'resaleAutoPublishError((int) $resolved[\'rm_id\'], Database::getInstance())') && str_contains($enGate, "'No label printed for ' . \$resolved['display_code'] . '. ' . \$resaleBlock"),
    'the English label applies the same resale gate and message (generate())');
check(!str_contains($sp, 'color_code') && !str_contains($sp, '$colorCode') && (new ReflectionMethod(LabelPDFService::class, 'generateSpanishFromTemplate'))->getNumberOfParameters() === 4,
    'generateSpanish(): the Color Block is not read; generateSpanishFromTemplate() takes no colour');
$ltc = (string) file_get_contents($basePath . '/src/Controllers/LabelTemplateController.php');
check(str_contains($ltc, "SpanishLabel::isTemplate(\$template) && !\\SDS\\Services\\SpanishLabel::isTemplate(\$data)") && str_contains($ltc, "\$_SESSION['_flash']['warning'] = 'This template is no longer named "),
    'Label Templates: renaming OL835 warns that the Mexico / South America box needs that name');
$edit = (string) file_get_contents($basePath . '/src/Views/label-templates/edit.php');
check(str_contains($edit, "SpanishLabel::isTemplate(\$template ?? [])") && str_contains($edit, 'finds this template by its name'), 'template edit page: OL835 says to keep its name');
$app = (string) file_get_contents($basePath . '/src/Core/App.php');
foreach (["get('/labels/es-codes'", "get('/labels/es-lists'", "post('/labels/es-lists/importers'", "post('/labels/es-lists/importers/{id}/remove'",
          "post('/labels/es-lists/product-types'", "post('/labels/es-lists/product-types/{id}/remove'"] as $route) {
    check(str_contains($app, $route), "route {$route}");
}
$lc = (string) file_get_contents($basePath . '/src/Controllers/SpanishLabelListsController.php');
$guard = substr($lc, (int) strpos($lc, 'private function guard(): Database'));
check(str_contains($guard, "can_edit('label_templates')") && strpos($guard, 'can_edit(') < strpos($guard, 'CSRF::validateRequest()'), 'lists: full access to Label Templates, then the CSRF token');
check(substr_count($lc, '$this->guard()') === 4, 'lists: every add and remove goes through guard()');
check(str_contains($lc, "can_read('labels')"), 'lists page: read access to GHS Labels');
$apt = substr($lc, (int) strpos($lc, 'public function addProductType(): void'));
$apt = substr($apt, 0, (int) strpos($apt, 'public function removeProductType('));
check(str_contains($apt, 'SpanishLabelLists::headerSize($db, (string) $imp[\'name\'], (string) $imp[\'address\'], (string) $row[\'name\'])') && str_contains($apt, "['warning']"),
    'lists: adding a product type warns which importers then print below 6 pt (review 2026-12-18)');
check(str_contains($lc, 'SpanishLabelLists::hasPhone(') && str_contains($lc, 'No telephone number was found in the address.'), 'lists: adding an importer without a telephone line warns');
$esc = substr($ctl, (int) strpos($ctl, 'public function esCodes(): void'), 800);
check(str_contains($esc, "can_read('labels')") && str_contains($esc, 'http_response_code(403)'), 'es-codes: read access to GHS Labels, else 403');
$view = (string) file_get_contents($basePath . '/src/Views/labels/index.php');
check(preg_match('/id="esBox" style="[^"]*display: none;/', $view) === 1 && preg_match('/<input type="checkbox" name="es_label" id="es_label" value="1" disabled>/', $view) === 1,
    'page: the box is hidden and its checkbox disabled until an OL835 template is picked');
foreach (['es_product_code', 'es_product_type_id', 'es_importer_id'] as $field) {
    check(preg_match('/<select name="' . $field . '" id="' . $field . '" class="input" required disabled>/', $view) === 1, "page: {$field} disabled (not posted) until the box is ticked");
}
check(str_contains($view, 'id="privateLabelGroup"') && str_contains($view, 'id="manufacturerGroup"') && str_contains($view, '/labels/es-lists'), 'page: Private Label Item and Manufacturer hide; Manage lists link');
check(str_contains($view, '<div class="form-group" id="colorBlockGroup"') && preg_match("/plOff = on; enablePl\(\); \}\s+syncColorBlock\(\);/", $view) === 1
    && str_contains($view, 'var off = plOff || !!plMfgSelect.value;') && str_contains($view, "group.style.display = off ? 'none' : '';") && str_contains($view, 'colorSelect.disabled = off;'),
    'page: the Color Block hides and is disabled (not posted) while the box is ticked');
check(str_contains($view, '<?php if (empty($esTemplateIds) && !empty($esArchived)): ?>') && str_contains($view, '<?php elseif (empty($esTemplateIds) && !empty($templates)): ?>') && str_contains($view, 'id="esTemplateMissing"'), 'page: a note when no template is named OL835, another when it is archived');
$mig = (string) file_get_contents($basePath . '/migrations/076_spanish_label_lists.sql');
check(str_contains($mig, 'CREATE TABLE IF NOT EXISTS `label_importers`') && str_contains($mig, 'CREATE TABLE IF NOT EXISTS `label_product_types`')
    && str_contains($mig, "INSERT IGNORE INTO `label_product_types` (`name`) VALUES ('TINTAS PARA LITOGRAFÍA')") && str_contains($mig, "('076_spanish_label_lists')"),
    'migration 076: two tables, the seed, recorded');

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
