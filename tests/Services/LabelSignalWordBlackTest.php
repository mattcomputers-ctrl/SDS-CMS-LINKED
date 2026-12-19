<?php
/**
 * The signal word prints black on every GHS label (owner, 2026-12-18: "On
 * the labels, DANGER shouldn't be in red. Let's just keep it in black so
 * it's less scary."). DB-free; real label PDFs read back two ways:
 *
 *   - tests/Support/PdfText.php: the fill colour in force when the word's
 *     text is shown (q/Q and every colour operator followed), and its font;
 *   - the raw page content (streams inflated): between the text block
 *     before the word and the word's Tj/TJ no fill colour operator other
 *     than black (no "1 0 0 rg"); on TCPDF 7, which writes the text colour
 *     before every text block, exactly one, "0 0 0 rg".
 *
 *   [1] template labels: the stock OL575WR, OL800WX, OL2097WR and OL835
 *       rows (two old statement fields) and OL835 with one Statements
 *       field; Danger, Warning and a lower-case "danger"; colour block
 *       none, yellow and magenta; private label; a full sheet: DANGER /
 *       WARNING once per label, bold, black;
 *   [2] the legacy big and small labels, with and without private label;
 *   [3] the Mexico / South America label (Spanish, OL835): PELIGRO and
 *       ATENCIÓN bold black, an English "Danger" printed as PELIGRO too;
 *   [4] source: LabelPDFService never sets a red text colour.
 *
 * Mutation-checked: putting SetTextColor(255, 0, 0) back for Danger in
 * renderSignalWord(), the legacy label or renderSpanishLabel() fails [1],
 * [2] or [3].
 *
 * Run (PHP 8.4, production):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/LabelSignalWordBlackTest.php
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

use SDS\Services\LabelPDFService;
use SDS\Services\PdfTextMetrics;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);
ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'lblsw'));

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

$tcpdf7 = PdfTextMetrics::isTcpdf7();
echo 'Engine: ' . ($tcpdf7 ? 'TCPDF 7 (tc-lib-pdf facade)' : 'TCPDF 6') . "\n";

/**
 * Page content streams of $pdf, inflated where they are compressed (TCPDF 7
 * always compresses; TCPDF 6 may not).
 *
 * @return list<string>
 */
function contentStreams(string $pdf): array
{
    $out = [];
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $m);
    foreach ($m[1] as $raw) {
        $s = @gzuncompress($raw);
        if ($s === false) {
            $s = $raw;
        }
        if (str_contains($s, 'BT')) {
            $out[] = $s;
        }
    }
    return $out;
}

/**
 * Every place the content shows $word (a literal string in Tj or TJ; a
 * non-ASCII letter as one WinAnsi byte, raw or octal-escaped) with the fill
 * colour operators written between the text block before it (its ET) and
 * the word: [list of [operator, operands]].
 *
 * @return list<list<array{0:string,1:list<float>}>>
 */
function colourOpsBefore(string $pdf, string $word): array
{
    $bytes = (string) mb_convert_encoding($word, 'Windows-1252', 'UTF-8');
    $pattern = '';
    foreach (str_split($bytes) as $b) {
        $pattern .= ord($b) < 128 ? preg_quote($b, '/') : '(?:' . preg_quote($b, '/') . '|\\\\' . decoct(ord($b)) . ')';
    }
    $found = [];
    foreach (contentStreams($pdf) as $s) {
        preg_match_all('/\[?\(' . $pattern . '\)\]?\s*T[jJ]/', $s, $mm, PREG_OFFSET_CAPTURE);
        foreach ($mm[0] as [, $at]) {
            $before = substr($s, 0, $at);
            $et = strrpos($before, 'ET');
            $window = $et === false ? $before : substr($before, $et + 2);
            preg_match_all('/(?<![\w.\/-])((?:-?\d*\.?\d+\s+){0,3}-?\d*\.?\d+)\s+(rg|g|k|scn|sc)(?![\w*])/', $window, $ops, PREG_SET_ORDER);
            $found[] = array_map(static fn(array $o): array => [$o[2], array_map('floatval', preg_split('/\s+/', trim($o[1])))], $ops);
        }
    }
    return $found;
}

/** A fill colour operator that paints black. */
function isBlackOp(array $op): bool
{
    [$name, $v] = $op;
    return match ($name) {
        'g'          => count($v) === 1 && $v[0] == 0.0,
        'rg'         => count($v) === 3 && $v === [0.0, 0.0, 0.0],
        'k'          => count($v) === 4 && $v === [0.0, 0.0, 0.0, 1.0],
        'sc', 'scn'  => (count($v) === 1 && $v[0] == 0.0) || $v === [0.0, 0.0, 0.0] || $v === [0.0, 0.0, 0.0, 1.0],
        default      => false,
    };
}

/**
 * Checks the signal word on one label PDF: $count runs of $word, each bold
 * Helvetica in black (PdfText), and in the raw content no fill colour other
 * than black written before it (TCPDF 7: exactly one, black).
 */
function checkSignal(string $tag, string $pdf, string $word, int $count): void
{
    global $tcpdf7;
    $runs = array_values(array_filter(PdfText::fromString($pdf)->runs(), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) === $word));
    $notBlack = array_values(array_filter($runs, static fn(array $r): bool => $r['color'] !== [0.0, 0.0, 0.0] || $r['font'] !== 'Helvetica-Bold'));
    check(count($runs) === $count && $notBlack === [], "{$tag}: {$word} x{$count}, bold, black", $notBlack !== [] ? $notBlack[0] : count($runs));

    $windows = colourOpsBefore($pdf, $word);
    $bad = [];
    foreach ($windows as $i => $ops) {
        foreach ($ops as $op) {
            if (!isBlackOp($op)) {
                $bad[] = "#{$i}: " . implode(' ', $op[1]) . ' ' . $op[0];
            }
        }
        if ($tcpdf7 && (count($ops) !== 1 || $ops[0][0] !== 'rg')) {
            $bad[] = "#{$i}: expected one \"0 0 0 rg\", found " . json_encode($ops);
        }
    }
    check(count($windows) === $count && $bad === [], "{$tag}: content stream, the text colour before {$word} is black (no \"1 0 0 rg\")", $bad !== [] ? $bad : count($windows));
}

$fg   = ['product_code' => 'R1055', 'description' => 'Test Ink', 'id' => 1];
$warn = SdsFixture::localise(SdsFixture::base(), 'en');
$dang = SdsFixture::danger($warn);
$lower = $dang;
$lower['sections'][2]['signal_word'] = 'danger';
$lower['hazard_result']['signal_word'] = 'danger';
check(($warn['sections'][2]['signal_word'] ?? null) === 'Warning' && ($dang['sections'][2]['signal_word'] ?? null) === 'Danger', 'fixtures: base is Warning, danger() is Danger');

// The stock label_templates rows (migrations 017-047) and OL835 as it is
// after scripts/convert-label-statement-fields.php (one Statements field).
$templates = [
    'OL575WR' => ['label_width' => '95.2500', 'label_height' => '61.9125', 'cols' => 2, 'rows' => 4, 'margin_left' => '11.1125', 'margin_top' => '11.1125',
        'h_spacing' => '3.1750', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":100,"height":8},"signal_word":{"x":0,"y":9,"width":100,"height":6},"pictograms":{"x":0,"y":15,"width":100,"height":10},"hazard_statements":{"x":0,"y":25,"width":100,"height":30},"precautionary_statements":{"x":0,"y":56,"width":100,"height":30},"net_weight":{"x":70,"y":0,"width":19,"height":8},"supplier_info":{"x":0,"y":87,"width":100,"height":13},"color_block":{"x":90,"y":1,"width":9,"height":12}}'],
    'OL800WX' => ['label_width' => '63.5000', 'label_height' => '39.6875', 'cols' => 3, 'rows' => 6, 'margin_left' => '9.5250', 'margin_top' => '12.7000',
        'h_spacing' => '3.1750', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":100,"height":10},"signal_word":{"x":0,"y":11,"width":100,"height":6},"pictograms":{"x":0,"y":17,"width":100,"height":11},"hazard_statements":{"x":0,"y":28,"width":100,"height":28},"precautionary_statements":{"x":0,"y":57,"width":100,"height":28},"net_weight":{"x":70,"y":0,"width":19,"height":10},"supplier_info":{"x":0,"y":86,"width":100,"height":14},"color_block":{"x":90,"y":1,"width":9,"height":15}}'],
    'OL2097WR' => ['label_width' => '152.4000', 'label_height' => '50.8000', 'cols' => 1, 'rows' => 5, 'margin_left' => '31.7500', 'margin_top' => '12.7000',
        'h_spacing' => '0.0000', 'v_spacing' => '2.5400', 'default_font_size' => '7.0',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":58,"height":12,"font_size":11},"net_weight":{"x":58,"y":0,"width":33,"height":12,"font_size":11},"signal_word":{"x":0,"y":13,"width":30,"height":7},"pictograms":{"x":0,"y":20,"width":30,"height":33},"hazard_statements":{"x":31,"y":13,"width":34,"height":40},"precautionary_statements":{"x":66,"y":13,"width":34,"height":40},"prop65_warning":{"x":0,"y":54,"width":100,"height":24},"supplier_info":{"x":0,"y":79,"width":100,"height":12},"color_block":{"x":92,"y":0,"width":7,"height":12}}'],
    'OL835' => ['label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6, 'margin_left' => '31.7500', 'margin_top' => '17.4625',
        'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"hazard_statements":{"x":23,"y":15,"width":38,"height":43},"precautionary_statements":{"x":62,"y":15,"width":38,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'],
];
$templates['OL835 (Statements field)'] = ['name' => 'OL835', 'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'] + $templates['OL835'];

// ── [1] template labels ───────────────────────────────────────────────
echo "\n[1] Template labels\n";
$fixtures = ['Danger' => [$dang, 'DANGER'], 'Warning' => [$warn, 'WARNING'], 'danger (lower case)' => [$lower, 'DANGER']];
foreach ($templates as $tn => $tpl) {
    $sheet = (int) $tpl['cols'] * (int) $tpl['rows'];
    foreach ($fixtures as $fn => [$data, $word]) {
        foreach (['none', 'yellow', 'magenta'] as $colour) {
            $pdf = (new LabelPDFService())->generateFromTemplate($data, $fg, '261218014', $tpl, $sheet, '50 LBS', false, $colour);
            checkSignal("{$tn}, {$fn}, colour {$colour}, {$sheet} labels", $pdf, $word, $sheet);
        }
        $pdf = (new LabelPDFService())->generateFromTemplate($data, $fg, '261218014', $tpl, 2, '50 LBS', true, 'none');
        checkSignal("{$tn}, {$fn}, private label", $pdf, $word, 2);
    }
}

// ── [2] legacy big / small labels ─────────────────────────────────────
echo "\n[2] Legacy big and small labels\n";
foreach (['big' => 8, 'small' => 18] as $size => $sheet) {
    foreach ($fixtures as $fn => [$data, $word]) {
        foreach ([false, true] as $pl) {
            $pdf = (new LabelPDFService())->generate($data, $fg, 'LOT-24-0002', $size, $sheet, '1 kg', $pl);
            checkSignal("legacy {$size}" . ($pl ? ' private label' : '') . ", {$fn}, {$sheet} labels", $pdf, $word, $sheet);
        }
    }
}

// ── [3] the Mexico / South America label (Spanish) ────────────────────
echo "\n[3] Mexico / South America label (Spanish, OL835)\n";
$header = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.',
    'importer_address' => "AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO",
    'product_code' => 'R1055', 'lot' => '261218014', 'manufacture_date' => '18/12/2026', 'net_kg' => '22.68'];
$esWarn = SdsFixture::ghsInLanguage(SdsFixture::localise(SdsFixture::base(), 'es'), 'es');
$esDang = SdsFixture::ghsInLanguage(SdsFixture::danger(SdsFixture::localise(SdsFixture::base(), 'es')), 'es');
$enWord = $esDang;
$enWord['sections'][2]['signal_word'] = 'Danger';   // a sheet not generated in Spanish
$enWord['hazard_result']['signal_word'] = 'Danger';
$ol835 = $templates['OL835 (Statements field)'];
foreach (['Peligro' => [$esDang, 'PELIGRO'], 'Atención' => [$esWarn, 'ATENCIÓN'], 'English "Danger"' => [$enWord, 'PELIGRO']] as $fn => [$data, $word]) {
    $pdf = (new LabelPDFService())->generateSpanishFromTemplate($data, $ol835, 6, $header);
    checkSignal("Spanish OL835, {$fn}, 6 labels", $pdf, $word, 6);
}

// ── [4] source ─────────────────────────────────────────────────────────
echo "\n[4] Source\n";
$src = (string) file_get_contents($basePath . '/src/Services/LabelPDFService.php');
preg_match_all('/SetTextColor\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/i', $src, $tc, PREG_SET_ORDER);
$reddish = array_values(array_filter($tc, static fn(array $m): bool => (int) $m[1] > (int) $m[2] || (int) $m[1] > (int) $m[3]));
check($tc !== [] && $reddish === [], 'LabelPDFService sets no red text colour (every SetTextColor() is black or neutral)', array_column($reddish, 0));
check(!preg_match("/'DANGER'\s*\)\s*\{\s*\\\$pdf->SetTextColor/", $src) && !str_contains($src, 'bool $danger'), 'no colour branch on the signal word any more');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
