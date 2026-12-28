<?php
/**
 * Private label GHS labels, no manufacturer by default, the colour list and
 * archived templates (owner, 2026-12-23/24). DB-free: real label PDFs read
 * back with tests/Support/PdfText.php, and the source of the page, the
 * controllers and migration 079.
 *
 *   a. private label: the customer's item code (bold) and description in
 *      their own space, on every label of the sheet; our own code right
 *      after the lot number, as on our own labels (owner, 2026-12-28), and
 *      nowhere else, our description nowhere; inside the field and clear of
 *      the rest of the label;
 *   b. the space: a long description wraps, is cut after a whole word at
 *      6 pt; the code is never cut; too small a field: refused; a long
 *      Prop 65 warning never reaches it;
 *   b2. an OL835 without the field (owner, 2026-12-28: "I need this to fit
 *      on OL835"; "remove the color block and rearrange if needed to make
 *      more space"): whatever its layout, private labels print in their own
 *      arrangement: the item, lot number and net weight on the top line, the
 *      statements and the Prop 65 warning on all the rest, no colour block;
 *      our own label there is as laid out;
 *   c. our own label: the field prints nothing (same PDF text and lines as
 *      without it), the lot line keeps our code;
 *   d. manufacturer: hidden, or the one passed in Section 1;
 *   e. colours: the owner's list and order; each prints its own colour in a
 *      black border; No Color and an unknown code print no block;
 *   f. LabelTemplate: hasPrivateLabelField(), isArchived();
 *   g. source: page, controllers, routes, migration.
 *
 * Run (PHP 8.4, production):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/PrivateLabelGhsLabelTest.php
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

use SDS\Models\LabelTemplate;
use SDS\Services\LabelPDFService;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);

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

// Stock OL835 (one Statements field) with the field migration 079 adds.
const OL835_BASE = '"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}';
$ol835 = static fn(string $extra = ''): array => ['name' => 'OL835', 'label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6,
    'margin_left' => '31.7500', 'margin_top' => '17.4625', 'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{' . OL835_BASE . ($extra !== '' ? ',' . $extra : '') . '}'];
const PL_FIELD = '"private_label_item":{"x":0,"y":82,"width":100,"height":18,"font_size":10}';

$data = SdsFixture::localise(SdsFixture::base(), 'en');
$fg   = ['product_code' => 'ZQ7731', 'description' => 'Our Own Ink Name', 'id' => 1];
$lot  = '261224001';
$item = ['code' => 'NW-CYAN-01', 'description' => 'Northwind Process Cyan'];
$make = static fn(array $tpl, ?array $pl, int $qty = 1, bool $hide = true, string $colour = 'none', ?array $d = null): string
    => (new LabelPDFService())->generateFromTemplate($d ?? $data, $fg, $lot, $tpl, $qty, '5 LBS', $hide, $colour, $pl);
/** The visible text runs of page 1 inside the private label field of label $n (0-based), tolerance 0.05 mm. */
$inField = static function (PdfText $doc, int $n = 0): array {
    $top = 17.4625 + $n * (38.1 + 3.175) + 1 + 0.82 * 36.1;
    return array_values(array_filter($doc->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] > $top && $r['y'] < $top + 0.18 * 36.1 + 0.05));
};
$words = static fn(array $runs): string => trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_map(static fn(array $r): string => trim($r['text']), $runs))));

echo "a. Private label\n";
$tpl = $ol835(PL_FIELD);
$pdf = $make($tpl, $item, 6);
$doc = PdfText::fromString($pdf);
$text = $doc->text(1);
check(substr_count($text, 'NW-CYAN-01') === 6 && substr_count($text, 'Northwind Process Cyan') === 6, 'the item code and description on all 6 labels of the sheet', $text);
$bad = [];
for ($n = 0; $n < 6; $n++) {
    if ($words($inField($doc, $n)) !== "NW-CYAN-01 \u{2014} Northwind Process Cyan") {
        $bad[$n] = $words($inField($doc, $n));
    }
}
check($bad === [], 'they print in their own space at the bottom: "<code> — <description>", no "ITEM:" before it', $bad);
$runs = $inField($doc);
$codeRun = array_values(array_filter($runs, static fn(array $r): bool => str_contains($r['text'], 'NW-CYAN-01')))[0] ?? [];
$descRun = array_values(array_filter($runs, static fn(array $r): bool => str_contains($r['text'], 'Northwind')))[0] ?? [];
check(stripos((string) ($codeRun['font'] ?? ''), 'bold') !== false && stripos((string) ($descRun['font'] ?? ''), 'bold') === false && abs(($codeRun['size'] ?? 0) - 10) < 0.05,
    'the code bold, the description not, at the field\'s 10 pt', [$codeRun, $descRun]);
$left = 31.75 + 1;
$right = 31.75 + 152.4 - 1;
check($runs !== [] && min(array_column($runs, 'x')) >= $left && max(array_column($runs, 'x2')) <= $right, 'inside the label', [min(array_column($runs, 'x')), max(array_column($runs, 'x2')), $left, $right]);
$lotRuns = array_values(array_filter($doc->runs(1), static fn(array $r): bool => str_contains($r['text'], $lot)));
check(count($lotRuns) === 6 && array_filter($lotRuns, static fn(array $r): bool => trim(str_replace('LOT:', '', $r['text'])) !== $lot . 'ZQ7731') === [], 'our own code right after the lot number', array_column($lotRuns, 'text'));
check(substr_count($text, 'ZQ7731') === 6 && !str_contains($text, 'Our Own Ink Name') && !str_contains($pdf, 'Our Own Ink Name'), 'our code nowhere else, our description nowhere');
$ownLot = array_values(array_filter(PdfText::fromString($make($tpl, null, 6))->runs(1), static fn(array $r): bool => str_contains($r['text'], $lot)));
check($ownLot == $lotRuns, 'the lot line as on our own label: same text, size and place');
// The PDF writes its title as UTF-16BE or as plain bytes.
$hasTitle = static fn(string $p, string $t): bool => str_contains($p, $t) || str_contains($p, mb_convert_encoding($t, 'UTF-16BE', 'UTF-8'));
check(!$hasTitle($pdf, 'ZQ7731') && !str_contains($pdf, bin2hex('ZQ7731')) && !str_contains($pdf, mb_convert_encoding('ZQ7731', 'UTF-16BE', 'UTF-8')), 'the PDF title has the customer\'s code, not ours');
check(!str_contains($text, 'Test Co') && !str_contains($text, 'Test Ink'), 'no manufacturer unless picked');

echo "\nb. The space\n";
$long = ['code' => 'CTS-88120-HS', 'description' => 'Heatset web offset process cyan, high strength, low tack, quick setting series for coated and uncoated stock, supplied in 25 kg pails for the west coast plants only'];
$runs = $inField(PdfText::fromString($make($tpl, $long)));
check(str_contains($words($runs), $long['description']) && count(array_unique(array_map(static fn(array $r): string => (string) round($r['y'], 1), $runs))) >= 2 && min(array_column($runs, 'size')) >= 6 - 0.05,
    'a long description wraps to a second line, all of it, at 6 pt or larger', $words($runs));
$huge = ['code' => 'CTS-88120-HS', 'description' => implode(' ', array_map(static fn(int $i): string => 'word' . $i, range(1, 220)))];
$cut = $words($inField(PdfText::fromString($make($tpl, $huge))));
check(preg_match('/^CTS-88120-HS — word1 word2 .*word(\d+)\.\.\.$/u', $cut, $m) === 1 && (int) $m[1] > 20 && (int) $m[1] < 220, 'one that does not fit at 6 pt is cut after a whole word, with "..."', $cut);
$none = $words($inField(PdfText::fromString($make($tpl, ['code' => 'CTS-1', 'description' => '  ']))));
check($none === 'CTS-1', 'no description: the code alone, no dash', $none);
$small = $ol835('"private_label_item":{"x":60,"y":82,"width":12,"height":9,"font_size":10}');
$t = PdfText::fromString($make($small, ['code' => 'NW-CYAN-01', 'description' => 'Northwind Process Cyan']))->text(1);
check(str_contains($t, 'NW-CYAN-01') && !str_contains($t, 'Northwind'), 'a field with room for the code only: the code, whole', $t);
$refusal = static function (array $tpl, array $pl, ?array $d = null) use ($make): string {
    try {
        $make($tpl, $pl, 1, true, 'none', $d);
        return '';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};
$tiny = $refusal($ol835('"private_label_item":{"x":60,"y":82,"width":3,"height":8}'), $item);
check(str_contains($tiny, 'too small for the item code NW-CYAN-01') && str_contains($tiny, 'Label Templates'), 'a field too small for the code: refused, nothing printed', $tiny);
$noField = $refusal(['label_width' => '63.5', 'label_height' => '39.6875', 'field_layout' => '{"statements":{"x":0,"y":0,"width":100,"height":70},"supplier_info":{"x":0,"y":72,"width":100,"height":28}}'] + $ol835(), $item);
check(str_contains($noField, '"OL835" has no Private Label Item field'), 'a template of another shape with a field in the way: refused', $noField);
check($refusal($tpl, ['code' => ' ', 'description' => 'X']) !== '', 'an item without a code: refused');

// A long Prop 65 warning (review 2026-12-24: it printed over the item).
$chem = ['Ethylbenzene', 'Naphthalene', 'Toluene', 'Methanol', 'Cumene', 'Styrene', 'Benzophenone', 'Vinyl acetate (trace)', 'Formaldehyde (trace)', 'Acetaldehyde (trace)',
    'Titanium dioxide (airborne, unbound particles of respirable size)', 'Carbon black (airborne, unbound particles of respirable size)', 'Di-isodecyl phthalate (DIDP)',
    '1,4-Dioxane (trace)', 'Ethylene oxide (trace)', 'Bisphenol A (BPA)', 'N-Methylpyrrolidone', 'Trimethylolpropane triacrylate, technical grade'];
$p65 = static function (int $n) use ($data, $chem): array {
    $names = [];
    for ($i = 0; $i < $n; $i++) {
        $names[] = $chem[$i % count($chem)] . ($i >= count($chem) ? ' ' . $i : '');
    }
    return ['prop65_result' => ['requires_warning' => true, 'cancer_chemicals' => $names, 'repro_chemicals' => []]] + $data;
};
$bad = [];
$seen = [];
$itemTop = 17.4625 + 1 + 0.82 * 36.1;
foreach ([1, 3, 6, 10, 12, 14, 18] as $n) {
    foreach ([$item, $long] as $it) {
        $x = PdfText::fromString($make($tpl, $it, 1, true, 'none', $p65($n)));
        // The line above the item: the lowest full-width one.
        $line = max(array_map(static fn(array $s): float => abs($s['y1'] - $s['y2']) < 0.001 && abs($s['x2'] - $s['x1']) > 150 ? $s['y1'] : 0.0, $x->segments(1)));
        $above = array_values(array_filter($x->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] <= $line));
        $below = array_values(array_filter($x->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] > $line));
        $url = array_values(array_filter($above, static fn(array $r): bool => str_contains($r['text'], 'P65Warnings.ca.gov')));
        $seen[$n] = round($line - $itemTop, 2);
        // Descenders reach 0.225 em below the baseline.
        $low = max(array_map(static fn(array $r): float => $r['y'] + 0.225 * $r['size'] / PdfText::PT_PER_MM, $above));
        $end = max(array_map(static fn(array $r): float => $r['y'] + 0.225 * $r['size'] / PdfText::PT_PER_MM, $below));
        // The longest warning with the longest description: that one is cut after a word.
        $whole = $it['code'] . " \u{2014} " . $it['description'];
        $printed = $words($below);
        $ok = $printed === $whole || ($n === 18 && $it === $long && str_ends_with($printed, '...') && str_starts_with($whole, substr($printed, 0, -3)));
        if (!$ok || count($url) !== 1 || $low > $line || $end > 17.4625 + 38.1 - 1
            || min(array_column(array_merge($above, $below), 'size')) < 5.99) {
            $bad["{$n} chemicals, {$it['code']}"] = ['line' => $line, 'warning ends' => $low, 'item ends' => $end, 'below the line' => $printed];
        }
    }
}
check($bad === [] && $seen[1] === 0.0 && $seen[10] === 0.0 && $seen[18] > 0.0, 'a Prop 65 warning of 1 to 18 chemicals ends above the item\'s line, all of it, and the item prints whole under it, 6 pt or larger; the line moves down only for a very long one', $bad ?: $seen);
$tooLong = $refusal($tpl, $item, $p65(60));
check(str_contains($tooLong, 'Prop 65 warning') && str_contains($tooLong, '"OL835"'), 'a warning that leaves no room for the item: refused, saying so', $tooLong);

echo "\nc. Our own label\n";
$shape = static function (string $pdf): array {
    $d = PdfText::fromString($pdf);
    return [array_map(static fn(array $r): array => [$r['text'], round($r['x'], 3), round($r['y'], 3), round($r['size'], 3)], $d->runs()), $d->rects(), $d->borders(), $d->segments()];
};
// Nothing but the statements and the Prop 65 warning differs from the template without the field.
$rest = static function (string $pdf) use ($shape): array {
    $s = $shape($pdf);
    $s[0] = array_values(array_filter($s[0], static fn(array $r): bool => fmod($r[2] - 17.4625, 41.275) < 1 + 0.145 * 36.1 || ($r[1] < 31.75 + 1 + 0.225 * 150.4 && !str_contains($r[0], 'WARNING:'))));
    return $s;
};
check($rest($make($tpl, null, 6, false, 'yellow')) === $rest($make($ol835(), null, 6, false, 'yellow')) && count($rest($make($tpl, null, 6, false, 'yellow'))[0]) >= 24,
    'the private label field changes nothing else on our own labels: lot, net weight, colour, manufacturer, signal word, lines');
$own = PdfText::fromString($make($tpl, null))->text(1);
check(str_contains($own, $lot . 'ZQ7731') && !str_contains($own, 'NW-CYAN-01'), 'our code still follows the lot number', $own);

echo "\nc2. The whole label (owner, 2026-12-24)\n";
$danger = SdsFixture::danger($data);
$heavy = $danger;
foreach ([['P201', 'Obtain special instructions before use'], ['P202', 'Do not handle until all safety precautions have been read and understood'], ['P233', 'Keep container tightly closed'],
    ['P240', 'Ground and bond container and receiving equipment'], ['P241', 'Use explosion-proof electrical/ventilating/lighting equipment'], ['P242', 'Use non-sparking tools'],
    ['P243', 'Take action to prevent static discharges'], ['P308+P313', 'IF exposed or concerned: Get medical advice/attention'], ['P310', 'Immediately call a POISON CENTER/doctor'],
    ['P370+P378', 'In case of fire: Use dry sand, dry chemical or alcohol-resistant foam to extinguish'], ['P391', 'Collect spillage'], ['P403+P235', 'Store in a well-ventilated place. Keep cool'],
    ['P405', 'Store locked up']] as [$c, $x]) {
    $heavy['sections'][2]['p_statements'][] = ['code' => $c, 'text' => $x];
}
/** Of label 1: statement text and size, where it and the warning end (mm above the label's bottom edge), the warning's top, size and symbol. */
$measure = static function (string $pdf) use ($words): array {
    $x = PdfText::fromString($pdf);
    $low = static fn(array $r): float => 17.4625 + 38.1 - $r['y'] - 0.225 * $r['size'] / PdfText::PT_PER_MM;
    $runs = array_values(array_filter($x->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] > 17.4625 + 1 + 0.15 * 36.1));
    $line = 17.4625 + 38.1;
    foreach ($runs as $r) {
        if (in_array(trim($r['text']), ['NW-CYAN-01', 'CTS-88120-HS'], true)) {
            $line = max(array_map(static fn(array $s): float => abs($s['y1'] - $s['y2']) < 0.001 && abs($s['x2'] - $s['x1']) > 150 ? $s['y1'] : 0.0, $x->segments(1)));
        }
    }
    $runs = array_values(array_filter($runs, static fn(array $r): bool => $r['y'] < $line));
    $head = array_values(array_filter($runs, static fn(array $r): bool => trim($r['text']) === 'WARNING:'))[0] ?? null;
    $warning = $head === null ? [] : array_values(array_filter($runs, static fn(array $r): bool => $r['y'] > $head['y'] - 0.05));
    $st = array_values(array_filter($runs, static fn(array $r): bool => ($head === null || $r['y'] < $head['y'] - 0.05) && $r['x'] > 31.75 + 1 + 0.23 * 150.4));
    return ['text' => $words($st), 'size' => round(min(array_column($st, 'size')), 2), 'end' => min(array_map($low, $st)), 'line' => 17.4625 + 38.1 - $line,
        'warning' => $words($warning), 'warningSize' => $warning === [] ? 0.0 : round(min(array_column($warning, 'size')), 2), 'warningEnd' => $warning === [] ? null : min(array_map($low, $warning)),
        'warningTop' => $head === null ? null : 17.4625 + 38.1 - $head['y'] + 0.8 * $head['size'] / PdfText::PT_PER_MM];
};
$full = static fn(array $d, int $n): array => $n > 0 ? ['prop65_result' => $p65($n)['prop65_result']] + $d : $d;
$bad = [];
$m = [];
foreach (['light' => $data, 'danger' => $danger, 'heavy' => $heavy] as $k => $d) {
    foreach ([0, 1, 4, 10, 18] as $n) {
        $before = $measure($make($ol835(), null, 1, true, 'none', $full($d, $n)));
        foreach (['own' => null, 'pl' => $item] as $v => $pl) {
            $m[$k][$n][$v] = $now = $measure($make($tpl, $pl, 1, true, 'none', $full($d, $n)));
            $why = [];
            // Never fewer statements, nor smaller print for the same ones.
            if (!str_contains($now['text'], 'See SDS') ? false : (!str_contains($before['text'], 'See SDS') || strlen($now['text']) < strlen($before['text']))) {
                $why[] = 'fewer statements than before';
            }
            if ($now['text'] === $before['text'] && $now['size'] < $before['size']) {
                $why[] = 'smaller print than before';
            }
            if ($now['size'] < 5.99 || $now['end'] < $now['line'] + ($v === 'own' ? 1 : 0)) {
                $why[] = 'statements past the end of their space';
            }
            if ($n === 0 ? $now['warning'] !== '' : ($now['warning'] === '' || $now['warning'] !== $before['warning'] || substr_count($now['warning'], 'P65Warnings.ca.gov') !== 1)) {
                $why[] = 'the warning is not all there';
            }
            if ($n > 0 && ($now['warningSize'] < 5.99 || $now['warningEnd'] < $now['line'] + ($v === 'own' ? 1 : 0) || $now['end'] < $now['warningTop'])) {
                $why[] = 'the warning runs off the label, into the item line or over the statements';
            }
            if ($why !== []) {
                $bad["{$k}, {$n} chemicals, {$v}"] = [$why, $now, $before];
            }
        }
    }
}
check($bad === [], 'with 0 to 18 Prop 65 chemicals, our own label and a private label: at least the statements printed before, none smaller; the whole warning, 6 pt or larger, below them and above the item line or the label\'s edge', $bad);
check($m['light'][0]['own']['size'] == 7.0 && $m['light'][1]['own']['size'] == 7.0 && $measure($make($ol835(), null))['size'] < 6.5, 'our own label: the usual statements at the full 7 pt, with or without a warning (6 pt before)', [$m['light'][0]['own']['size'], $m['light'][1]['own']['size']]);
check($m['heavy'][0]['own']['end'] < 0.12 * 36.1 && $m['heavy'][0]['own']['end'] >= 1 && !str_contains($m['heavy'][0]['own']['text'], 'See SDS'), 'our own label, no warning: many statements run to the bottom of the label, all of them', $m['heavy'][0]['own']);
check($m['light'][1]['own']['warningEnd'] < 0.2 * 36.1 && $m['light'][1]['pl']['warning'] === $m['light'][1]['own']['warning'], 'the warning is at the bottom of our own label, and the same warning is on the private label', [$m['light'][1]['own'], $m['light'][1]['pl']]);
check(strlen($m['heavy'][0]['pl']['text']) > strlen($m['heavy'][1]['pl']['text']) && strlen($m['heavy'][0]['own']['text']) > strlen($m['heavy'][0]['pl']['text']), 'without a warning the statements get its space; only a private label gives up the item\'s space');
$symbol = static function (string $pdf): float {   // side of the image left of the warning, mm
    $raw = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $sm);
    foreach ($sm[1] as $s) {
        $raw .= (string) @gzuncompress($s) . "\n";
    }
    preg_match_all('/([\d.]+) 0(?:\.0+)? 0(?:\.0+)? ([\d.]+) ([\d.]+) ([\d.]+) cm\s*\/\w+ Do/', $raw, $im, PREG_SET_ORDER);
    $left = array_filter($im, static fn(array $i): bool => abs((float) $i[3] / PdfText::PT_PER_MM - (31.75 + 1 + 0.8)) < 0.1);
    return $left === [] ? 0.0 : (float) array_values($left)[0][1] / PdfText::PT_PER_MM;
};
$sizes = [$symbol($make($tpl, null, 1, true, 'none', $full($data, 1))), $symbol($make($tpl, $item, 1, true, 'none', $full($danger, 1)))];
check(abs($sizes[0] - 6.3) < 0.02 && abs($sizes[1] - 7 * 1.25 * 25.4 / 72) < 0.02 && !str_contains($m['danger'][1]['pl']['text'], 'See SDS'), 'the Prop 65 symbol keeps its size, except where one line high lets more statements print', $sizes);
$busy = $ol835('"private_label_item":{"x":0,"y":82,"width":100,"height":18,"font_size":10},"extra":{"x":60,"y":60,"width":20,"height":10}');
check($measure($make($busy, null))['end'] > 0.40 * 36.1 + 1, 'the statements do not grow over another field below them');
// Review 2026-12-24: the lot row's line crosses the whole label, so nothing grows into it, wherever the lot field is.
$cross = static function (string $pdf): array {   // text runs a full-width line runs through
    $x = PdfText::fromString($pdf);
    $lines = array_filter($x->segments(1), static fn(array $s): bool => abs($s['y1'] - $s['y2']) < 0.001 && abs($s['x2'] - $s['x1']) > 60);
    $hit = [];
    foreach ($x->runs(1) as $r) {
        foreach ($lines as $l) {
            if (!$r['invisible'] && trim($r['text']) !== '' && $l['y1'] < $r['y'] - 0.05 && $l['y1'] > $r['y'] - 0.6 * $r['size'] / PdfText::PT_PER_MM && $r['x'] < max($l['x1'], $l['x2']) && $r['x2'] > min($l['x1'], $l['x2'])) {
                $hit[] = trim($r['text']);
            }
        }
    }
    return $hit;
};
$lay = static fn(array $f): array => ['field_layout' => json_encode(array_map(static fn(array $a): array => array_combine(['x', 'y', 'width', 'height'], $a), $f) + ['private_label_item' => ['x' => 0, 'y' => 82, 'width' => 100, 'height' => 18, 'font_size' => 10]])] + $ol835();
$lotLow = $lay(['lot_item_code' => [0, 66, 12, 15], 'net_weight' => [0, 0, 40, 14], 'signal_word' => [0, 15, 12, 8], 'pictograms' => [0, 23, 12, 40], 'statements' => [13, 15, 87, 43], 'prop65_warning' => [13, 59, 87, 22]]);
$netLow = $lay(['lot_item_code' => [0, 0, 40, 14], 'net_weight' => [80, 60, 20, 14], 'signal_word' => [0, 15, 22, 8], 'pictograms' => [0, 23, 22, 35], 'statements' => [23, 15, 56, 43], 'prop65_warning' => [0, 59, 79, 22]]);
$hits = [$cross($make($lotLow, null, 1, true, 'none', $heavy)), array_filter($cross($make($netLow, $item, 1, true, 'none', $full($data, 1))), static fn(string $t): bool => !str_contains($t, 'NET') && !str_contains($t, '5 LBS'))];
check($hits === [[], []], 'a lot number or net weight field lower down: its line is not run through by the statements or the warning', $hits);
$between = $ol835('"private_label_item":{"x":0,"y":91,"width":100,"height":9,"font_size":8}');
$between['field_layout'] = str_replace('"supplier_info":{"x":58,"y":0,"width":42,"height":14,', '"supplier_info":{"x":0,"y":81,"width":100,"height":10,', $between['field_layout']);
$sizes = array_map(static fn(int $n): float => round(array_values(array_filter(PdfText::fromString($make($between, null, 1, false, 'none', $full($data, $n)))->runs(1),
    static fn(array $r): bool => trim($r['text']) === 'WARNING:'))[0]['size'], 2), [1, 14]);
check($sizes[0] == 7.0 && $sizes[1] < 7.0 && $sizes[1] >= 5.99, 'a field between the warning and the bottom: a long warning is set smaller to stay above it', $sizes);
$side = $ol835('"private_label_item":{"x":0,"y":60,"width":22,"height":40,"font_size":8}');
check($shape($make($side, null)) === $shape($make($ol835(), null)), 'a private label field that is not under them: the label prints as laid out');

echo "\nd. Manufacturer\n";
$d2 = $data;
$d2['sections'][1] = array_merge($d2['sections'][1] ?? [], ['manufacturer_name' => 'Northwind Private Label Co', 'manufacturer_address' => '1200 Harbor Rd, Duluth, MN 55802', 'manufacturer_phone' => '(555) 010-2000']);
$with = PdfText::fromString($make($tpl, $item, 1, false, 'none', $d2))->text(1);
$without = PdfText::fromString($make($tpl, $item, 1, true, 'none', $d2))->text(1);
check(str_contains($with, 'Northwind Private Label Co') && str_contains($with, '010-2000'), 'picked: its name and phone print', $with);
check(!str_contains($without, 'Northwind Private Label Co') && !str_contains($without, '010-2000'), 'none: nothing of it prints', $without);

echo "\ne. Colours\n";
check(LabelPDFService::colorOptions() === ['none' => 'No Color', 'yellow' => 'Yellow', 'red' => 'Red', 'blue' => 'Blue', 'black' => 'Black', 'green' => 'Green', 'orange' => 'Orange',
    'brown' => 'Brown', 'purple' => 'Purple/Violet', 'white' => 'White', 'silver' => 'Silver', 'gold' => 'Gold'], 'No Color, then the owner\'s eleven colours in the owner\'s order', LabelPDFService::colorOptions());
$hex = LabelPDFService::colorHex();
check(array_keys($hex) === array_slice(array_keys(LabelPDFService::colorOptions()), 1) && count(array_unique($hex)) === 11, 'a colour of its own for each, none for No Color', $hex);
$rgbOf = (new ReflectionClassConstant(LabelPDFService::class, 'COLOR_BLOCK_RGB'))->getValue();
$bx = 31.75 + 1 + 0.50 * 150.4;
$bad = [];
$fills = [];
foreach (array_keys($hex) as $c) {
    $p = $make($tpl, null, 1, true, $c);
    $x = PdfText::fromString($p);
    $at = static fn(array $rs): bool => array_filter($rs, static fn(array $r): bool => abs($r['x'] - $bx) < 0.05) !== [];
    if (!$at($x->rects(1)) || !$at(array_filter($x->rects(1), static fn(array $r): bool => str_contains(strtoupper((string) ($r['op'] ?? 'B')), 'B')))) {
        $bad[$c] = 'no filled and bordered block';
    }
    $raw = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $p, $sm);
    foreach ($sm[1] as $s) {
        $raw .= (string) @gzuncompress($s) . "\n";
    }
    [$r, $g, $b] = $rgbOf[$c];
    $near = static fn(string $v, int $n): bool => abs((float) $v - $n / 255) < 0.004;
    preg_match_all('/([\d.]+) ([\d.]+) ([\d.]+) rg/', $raw, $fm, PREG_SET_ORDER);
    if (array_filter($fm, static fn(array $f): bool => $near($f[1], $r) && $near($f[2], $g) && $near($f[3], $b)) === []) {
        $bad[$c] = 'fill colour not in the page: ' . implode(', ', array_unique(array_column($fm, 0)));
    }
    $fills[$c] = sprintf('#%02X%02X%02X', $r, $g, $b);
}
check($bad === [] && $fills === $hex, 'each prints its block, in the colour the page\'s swatch shows', $bad);
foreach (['none', '', 'magenta', 'cyan'] as $c) {
    $x = PdfText::fromString($make($tpl, null, 1, true, $c));
    check($x->rects(1) === [] && $x->borders(1) === [], 'no block for ' . ($c === '' ? 'a blank code' : $c));
}

echo "\nb2. Private labels on an OL835 without the Private Label Item field\n";
$ol = json_decode('{' . OL835_BASE . '}', true);
$change = static fn(array $changes): array => ['field_layout' => json_encode(array_replace_recursive($ol, $changes))] + $ol835();
$layouts = [
    'OL835 as it ships' => $ol835(),
    'a field with no size' => $ol835('"private_label_item":{"x":0,"y":0,"width":0,"height":0}'),
    'everything down to the bottom' => $change(['statements' => ['height' => 85], 'pictograms' => ['height' => 50], 'prop65_warning' => ['y' => 78]]),
    'the supplier at the bottom' => $change(['supplier_info' => ['x' => 0, 'y' => 82, 'width' => 100, 'height' => 18]]),
];
/** What prints over something else on label 1, or outside it. */
$over = static function (PdfText $doc): array {
    $boxes = [];
    foreach ($doc->runs(1) as $r) {
        if (!$r['invisible'] && trim($r['text']) !== '') {
            $boxes[] = [$r['x'], $r['y'] - 0.72 * $r['size'] * 25.4 / 72, $r['x2'], $r['y'], trim($r['text'])];
        }
    }
    $texts = count($boxes);
    foreach ($doc->images(1) as $i) {
        $boxes[] = [$i['x'], $i['y'], $i['x'] + $i['w'], $i['y'] + $i['h'], 'a picture'];
    }
    $found = [];
    for ($a = 0; $a < $texts; $a++) {
        for ($b = $a + 1; $b < count($boxes); $b++) {
            if (min($boxes[$a][2], $boxes[$b][2]) - max($boxes[$a][0], $boxes[$b][0]) > 0.15 && min($boxes[$a][3], $boxes[$b][3]) - max($boxes[$a][1], $boxes[$b][1]) > 0.15) {
                $found[] = $boxes[$a][4] . ' / ' . $boxes[$b][4];
            }
        }
    }
    foreach ($boxes as $b) {
        if ($b[0] < 31.75 || $b[2] > 31.75 + 152.4 || $b[1] < 17.4625 || $b[3] > 17.4625 + 38.1) {
            $found[] = $b[4] . ' outside the label';
        }
    }
    return $found;
};
$danger = SdsFixture::danger($data);
$withWarning = static fn(array $d, int $n): array => ['prop65_result' => $n === 0 ? ['requires_warning' => false]
    : ['requires_warning' => true, 'cancer_chemicals' => array_map(static fn(int $i): string => 'Chemical name ' . $i, range(1, $n)), 'repro_chemicals' => []]] + $d;
$visible = static fn(PdfText $doc): array => array_values(array_filter($doc->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== ''));
$first = null;
foreach ($layouts as $name => $t) {
    $drawn = [];
    foreach ([0, 2] as $n) {
        $doc = PdfText::fromString($make($t, $item, 1, false, 'yellow', $withWarning($danger, $n)));
        $drawn[] = [$doc->runs(1), $doc->images(1), $doc->segments(1), $doc->rects(1)];
    }
    $first ??= $drawn;
    check($drawn == $first, "{$name}: the same private label");
}
$longItem = ['code' => 'CTS-88120-HS', 'description' => 'Heatset web offset process cyan, high strength, low tack, quick setting series for coated and uncoated stock'];
$longName = $danger;
$longName['sections'][1] = ['manufacturer_name' => 'Example Holland Ink Corporation of North America', 'manufacturer_address' => '12345 East Industrial Parkway, Building 7, Springfield, IL 62701', 'manufacturer_phone' => '(555) 010-2000'] + $longName['sections'][1];
// Above the line under the item, the lot number and the net weight.
$divider = static fn(PdfText $doc): float => min(array_column(array_filter($doc->segments(1), static fn(array $s): bool => abs($s['y1'] - $s['y2']) < 0.05 && $s['x2'] - $s['x1'] > 145), 'y1'));
$itemRuns = static fn(PdfText $doc): array => array_values(array_filter($visible($doc), static fn(array $r): bool => $r['y'] < $divider($doc) && $r['x'] < 31.75 + 1 + 0.54 * 150.4));
$longest = ['code' => 'CTS-88120-HS', 'description' => 'Heatset web offset process cyan, high strength, low tack, quick setting series for coated and uncoated stock, recycled board and film, with extra wax'];
$bad = [];
$labels = 0;
foreach (['a few statements' => $data, 'many statements' => $danger, 'a long manufacturer' => $longName] as $which => $d) {
    foreach ([0, 1, 2, 5, 12, 20, 30] as $n) {
        foreach ([$item, $longest] as $it) {
            foreach ([true, false] as $hide) {
                foreach (['261224001', '261224001234'] as $lotNo) {
                    $labels++;
                    $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($withWarning($d, $n), $fg, $lotNo, $ol835(), 1, '5 LBS (2.27 KG)', $hide, 'yellow', $it));
                    $runs = $visible($doc);
                    $text = $words($runs);
                    $top = $words($itemRuns($doc));
                    $label = "{$which}, {$n} chemicals, {$it['code']}, lot {$lotNo}, " . ($hide ? 'no manufacturer' : 'manufacturer') . ': ';
                    if ($top !== "{$it['code']} \u{2014} {$it['description']}") {
                        $bad[] = $label . 'top line: ' . $top;
                    }
                    if (!str_contains($text, 'LOT: ' . $lotNo . 'ZQ7731 ') || substr_count($text, 'ZQ7731') !== 1 || !str_contains($text, 'NET WT: 5 LBS (2.27 KG)') || !str_contains($text, 'Hazard Statements:') || !str_contains($text, 'Precautionary Statements:')
                        || str_contains($text, 'P65Warnings') !== ($n > 0) || ($n > 0 && !str_contains($text, "Chemical name {$n}. See"))
                        || str_contains($text, (string) $d['sections'][1]['manufacturer_name']) === $hide || min(array_column($runs, 'size')) < 6 - 0.01) {
                        $bad[] = $label . $text;
                    }
                    if ($doc->rects(1) !== []) {
                        $bad[] = $label . 'a colour block';
                    }
                    foreach ($over($doc) as $o) {
                        $bad[] = $label . $o;
                    }
                }
            }
        }
    }
}
check($bad === [] && $labels === 168, 'all 168 labels: the item in full on the top line with the lot number and net weight, every text at 6 pt or larger, the whole Prop 65 warning, the manufacturer only when picked, no colour block, nothing over anything', array_slice($bad, 0, 4));
// A longer item (owner, 2026-12-28): smaller down to 7 pt, then a second and
// a third line at 7 pt with everything below them lower.
$sentence = 'O/S S/F HIGH STRENGTH MIXING WARM RED RUBBER BASE LOW TACK QUICK SETTING FOR COATED AND UNCOATED STOCK WITH EXTRA WAX AND SLIP ADDITIVE FOR WEB PRESSES';
$bad = [];
$lines = [];
$lastTop = 0.0;
foreach (range(5, 135, 5) as $length) {
    $it = ['code' => 'EX91301', 'description' => trim(substr($sentence, 0, $length))];
    $doc = PdfText::fromString($make($ol835(), $it, 1, false, 'none', $withWarning($danger, 2)));
    $runs = $itemRuns($doc);
    $size = min(array_column($runs, 'size'));
    $count = count(array_unique(array_map(static fn(array $r): string => (string) round($r['y'], 1), $runs)));
    $signal = array_values(array_filter($visible($doc), static fn(array $r): bool => trim($r['text']) === 'DANGER'))[0]['y'] ?? 0.0;
    $lines[$count][] = $length;
    if ($words($runs) !== "EX91301 \u{2014} {$it['description']}" || $size < 7 - 0.01 || ($count > 1 && abs($size - 7) > 0.01) || $signal < $divider($doc) || $signal < $lastTop - 0.01 || $over($doc) !== []) {
        $bad[] = [$length, $size, $count, $signal, $words($runs), $over($doc)];
    }
    $lastTop = $signal;
}
check($bad === [] && array_keys($lines) === [1, 2, 3], 'descriptions of 5 to 135 characters: all of it, at 7 pt or larger, on 1, 2 and then 3 lines, the rest of the label lower and clear of it', [$lines, array_slice($bad, 0, 2)]);
// Nothing on the top line under 7 pt (owner, 2026-12-28), whatever the
// template's own size: a long lot number with code or net weight takes its
// width from the item.
$bad = [];
$smallTop = $change(['lot_item_code' => ['font_size' => 6], 'net_weight' => ['font_size' => 5]]);
foreach (['E1325', 'UV49-9800WR', 'KT25-024U-01HA-5GR'] as $code) {
    foreach (['261224001', '261224001234'] as $lotNo) {
        foreach (['', '5 LBS', '1000 GALLONS (US)'] as $net) {
            foreach ([[$ol835(), $longItem], [$smallTop, $item]] as [$t, $it]) {
                $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($withWarning($danger, 2), ['product_code' => $code] + $fg, $lotNo, $t, 1, $net, true, 'none', $it));
                $line = array_values(array_filter($visible($doc), static fn(array $r): bool => $r['y'] < $divider($doc)));
                if (min(array_column($line, 'size')) < 7 - 0.01 || $over($doc) !== [] || !str_contains($words($line), "LOT: {$lotNo}{$code}") || str_contains($words($line), 'NET WT:') !== ($net !== '') || !str_contains($words($line), $net)
                    || !str_contains($words($line), "{$it['code']} \u{2014} {$it['description']}")) {
                    $bad[] = [$code, $lotNo, $net, min(array_column($line, 'size')), $words($line), $over($doc)];
                }
            }
        }
    }
}
check($bad === [], 'product codes of 5 to 18 characters, 9 and 12 digit lots, no to long net weights: the whole top line at 7 pt or larger, in full, nothing over anything', array_slice($bad, 0, 2));
$cutItem = ['code' => 'EX91301', 'description' => trim(str_repeat($sentence . ' ', 3))];
$cutDoc = PdfText::fromString($make($ol835(), $cutItem, 1, false, 'none', $withWarning($danger, 2)));
check(str_starts_with($words($itemRuns($cutDoc)), "EX91301 \u{2014} O/S S/F HIGH") && str_ends_with($words($itemRuns($cutDoc)), '...') && $over($cutDoc) === [], 'a longer one still (460 characters): cut after a whole word with "..."', $words($itemRuns($cutDoc)));
// Halving: $room chemicals print, $none do not.
[$room, $none] = [20, 100];
while ($none - $room > 1) {
    $n = intdiv($room + $none, 2);
    $refusal($ol835(), $item, $withWarning($danger, $n)) === '' ? $room = $n : $none = $n;
}
$noNote = [];
foreach (range($room - 6, $room) as $n) {
    $text = $words($visible(PdfText::fromString($make($ol835(), $item, 1, true, 'none', $withWarning($danger, $n)))));
    if (!str_contains($text, 'Precautionary Statements:') && !str_contains($text, 'See SDS for')) {
        $noNote[] = $n;
    }
}
check($noNote === [], 'up to that length the label has its precautionary statements or the "See SDS" note', $noNote);
check($room > 20 && $none < 100 && $over(PdfText::fromString($make($ol835(), $longest, 1, true, 'none', $withWarning($danger, $room)))) === [], 'the longest Prop 65 warning that prints with a short description prints with a long one too', [$room]);
$statementText = static function (PdfText $doc) use ($visible, $words): int {
    return strlen($words(array_values(array_filter($visible($doc), static fn(array $r): bool => $r['x'] > 31.75 + 1 + 0.225 * 150.4 && $r['y'] > 17.4625 + 1 + 0.17 * 36.1))));
};
$many = $danger;
foreach (range(1, 30) as $i) {
    $many['sections'][2]['p_statements'][] = ['code' => 'P9' . $i, 'text' => "Precaution number {$i} for the handling of this product"];
}
$roomy = $statementText(PdfText::fromString($make($ol835(), $item, 1, true, 'none', $withWarning($many, 0))));
$strip = $statementText(PdfText::fromString($make($tpl, $item, 1, true, 'none', $withWarning($many, 0))));
check($roomy > 1.3 * $strip, 'over 30% more statement text than with the item in a strip at the bottom', [$roomy, $strip]);
$big = PdfText::fromString($make($change(['lot_item_code' => ['font_size' => 8, 'bold' => false], 'statements' => ['font_size' => 6.5]]), $item, 1, true, 'none', $withWarning($data, 0)));
$size = static fn(string $part): float => (float) (array_values(array_filter($visible($big), static fn(array $r): bool => str_contains($r['text'], $part)))[0]['size'] ?? 0);
check(abs($size($lot) - 8) < 0.01 && abs($size('Hazard Statements:') - 6.5) < 0.01, 'in the text sizes of the template', [$size($lot), $size('Hazard Statements:')]);
$veryLong = $withWarning($data, 60);
foreach ($veryLong['prop65_result']['cancer_chemicals'] as &$chemical) {
    $chemical .= ' (airborne, unbound particles of respirable size)';
}
unset($chemical);
$refused = $refusal($ol835(), $item, $veryLong);
check(str_contains($refused, 'Prop 65 warning of this product is too long') && str_contains($refused, '"OL835"'), 'a Prop 65 warning that leaves no room for the statements: refused, saying so', $refused);
$smaller = $refusal(['label_width' => '76.2', 'label_height' => '25.4'] + $ol835(), $item);
check(str_contains($smaller, 'has no Private Label Item field'), 'a smaller label of the same shape: refused', $smaller);
check(PdfText::fromString($make($tpl, $item, 1, false, 'yellow'))->rects(1) === [], 'a template with the field: no colour block on a private label either');
check($over(PdfText::fromString($make($change(['prop65_warning' => ['y' => 40]]), null, 1, false, 'none', $withWarning($danger, 2)))) !== [], '(the check itself finds text printed over text)');
$own = PdfText::fromString($make($layouts['everything down to the bottom'], null, 1, false, 'yellow', $danger));
$statementRuns = array_filter($own->runs(1), static fn(array $r): bool => $r['x'] > 31.75 + 1 + 0.22 * 150.4 && $r['y'] > 17.4625 + 1 + 0.15 * 36.1);
check(!str_contains($own->text(1), 'NW-CYAN-01') && str_contains($own->text(1), 'ZQ7731') && $statementRuns !== [] && count($own->rects(1)) > 0, 'our own label on it: no item line, our code after the lot number, its colour block');

echo "\nf. LabelTemplate\n";
check(LabelTemplate::hasPrivateLabelField($tpl) && !LabelTemplate::hasPrivateLabelField($ol835()) && !LabelTemplate::hasPrivateLabelField($ol835('"private_label_item":{"x":0,"y":0,"width":0,"height":0}')),
    'hasPrivateLabelField(): placed with a size, not when missing or zero-sized');
check(!LabelTemplate::isArchived(['id' => 1]) && !LabelTemplate::isArchived(['archived_at' => null]) && LabelTemplate::isArchived(['archived_at' => '2026-12-24 10:00:00']), 'isArchived(): only with a date; not before migration 079 (no column)');

echo "\ng. Source\n";
$src = static fn(string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $f));
$view = $src('src/Views/labels/index.php');
check(!str_contains($view, 'name="private_label"') && !str_contains($view, 'Private Label?'), 'page: the old Private Label? tick box is gone');
check(str_contains($view, 'name="private_label_item_id"') && strpos($view, 'id="product_search"') < strpos($view, 'id="private_label_manufacturer_id"')
    && strpos($view, 'id="private_label_manufacturer_id"') < strpos($view, 'id="private_label_item_id"') && strpos($view, 'id="private_label_item_id"') < strpos($view, 'id="lot_number"'),
    'page: Product, then Private Label Manufacturer, then Private Label Item (owner, 2026-12-24)');
check(str_contains($view, 'plSelect.required = !plSelect.disabled;') && str_contains($view, "return String(it.manufacturer_id) === own;"), 'page: the items of the manufacturer picked, and one must be picked');
$mfgAt = (int) strpos($view, 'id="manufacturer_id"');
check(preg_match('/id="manufacturer_id" class="input" autocomplete="off">\s*<option value="">None<\/option>\s*<option value="company"><\?= e\(\$companyName\) \?><\/option>\s*<\?php foreach \(\$manufacturers/', $view) === 1, 'page: manufacturer None (first, so the default), our company, then the private label manufacturers', substr($view, $mfgAt, 300));
check(preg_match("/if \(plMfg !== own\) \{\s+if \(own\) \{[^}]*?mfgSelect\.value = own;/", $view) === 1, 'page: picking the private label manufacturer selects it under Manufacturer on Label (owner, 2026-12-28)');
$ctl = $src('src/Controllers/LabelController.php');
$gen = substr($ctl, (int) strpos($ctl, 'public function generate(): void'), (int) strpos($ctl, 'private function generateSpanish(') - (int) strpos($ctl, 'public function generate(): void'));
check(str_contains($gen, 'self::privateLabelItemsOf($finishedGoodId, $resaleCode, $rawMaterialOnly)') && str_contains($gen, 'rawMaterialAutoBlocks([$privateLabelItem]')
    && str_contains($gen, "(int) \$manufacturer['id'] !== (int) \$privateLabelItem['manufacturer_id']") && str_contains($gen, "\$manufacturerPick === '', \$colorCode, \$identity)"),
    'generate(): the item must be one of the product\'s; raw-material items gated as their SDS; no other customer\'s manufacturer; none by default');
check(!str_contains($ctl, 'hasPrivateLabelField'), 'generate(): OL835 is not refused for want of the field (2026-12-28)');
check(str_contains($view, 'var off = plOff || !!plMfgSelect.value;') && str_contains($view, 'colorSelect.disabled = off;'), 'page: the Color Block hides for a private label');
check(!str_contains($ctl, "\$_POST['private_label']"), 'generate(): the old tick box is not read');
$noItem = strpos($gen, 'if ($privateLabelMfgId > 0 && $privateLabelId <= 0) {');
check($noItem !== false && $noItem < strpos($gen, 'if ($privateLabelId > 0) {') && str_contains($gen, "(int) \$item['manufacturer_id'] === \$privateLabelMfgId"),
    'generate(): a private label manufacturer without an item, or with another one\'s item, prints nothing');
check(str_contains($gen, "if (\$privateLabelItem !== null && (int) \$manufacturer['id'] !== (int) \$privateLabelItem['manufacturer_id']) {")
    && str_contains($gen, 'if ($template !== null && LabelTemplate::isArchived($template)) {') && str_contains($gen, "(\$identity !== null ? sds_file_code(\$identity['code']) : \$productCode) . '_label_'"),
    'generate(): refuses another customer\'s manufacturer and an archived template; the file is named after the customer\'s code');
$aliasAt = strpos($gen, 'PrivateLabelPublisher::aliasBlock($privateLabelItem)');
$gateAt = strpos($gen, 'SDSReadinessService::missingHazardDataError($sdsData');
check($aliasAt !== false && $gateAt !== false && $aliasAt < $gateAt && $gateAt < strpos($gen, 'new LabelPDFService()'), 'generate(): no private label for an alias that moved to another product, or while hazard data is missing');
check(str_contains($gen, "self::refusePrivateLabel(\$privateLabelItem, can_read('sds') ? \$block"), 'generate(): the missing CAS numbers and percentages only for users who can open the SDS');
$idx = substr($ctl, (int) strpos($ctl, 'public function index(): void'), (int) strpos($ctl, 'public function esCodes(') - (int) strpos($ctl, 'public function index(): void'));
check(str_contains($idx, 'static fn(array $t): bool => !LabelTemplate::isArchived($t)'), 'index(): offers no archived template');
check(preg_match("/\} else if \(mfgSelect\.value === plMfg\) \{[^}]*?mfgSelect\.value = '';/", $view) === 1, 'page: the customer\'s name goes when its item is dropped');
check(!str_contains($src('src/Views/label-templates/edit.php'), 'step="0.001"'), 'template editor: OL835\'s 0.6875 in margin is a valid value, so it can be saved');
$spanish = substr($ctl, (int) strpos($ctl, 'private function generateSpanish('));
check(!str_contains($spanish, 'private_label_item_id') && !str_contains($spanish, 'manufacturerPick'), 'the Mexico / South America label reads neither');
$tc = $src('src/Controllers/LabelTemplateController.php');
foreach (['archive', 'restore'] as $fn) {
    $body = substr($tc, (int) strpos($tc, "public function {$fn}("), 420);
    check(str_contains($body, "if (!can_edit('label_templates')) {") && str_contains($src('src/Core/App.php'), "\$router->post('/label-templates/{id}/{$fn}', 'LabelTemplateController@{$fn}');"), "{$fn}(): POST only, needs edit access to Label Templates");
}
foreach (['store', 'update', 'delete', 'setDefault', 'archive', 'restore'] as $fn) {
    $at = (int) strpos($tc, "public function {$fn}(");
    $body = substr($tc, $at, (int) strpos($tc, "\n    }\n", $at) - $at);
    check(strpos($body, "can_edit('label_templates')") < strpos($body, 'CSRF::validateRequest();') && !str_contains(substr($body, 0, (int) strpos($body, 'CSRF::validateRequest();')), 'LabelTemplate::'),
        "{$fn}(): checks the form token before anything changes");
}
check(substr_count($tc, 'count(LabelTemplate::active()) <= 1') === 2, 'the last template in use is not archived, nor deleted while others are archived');
$mig = $src('migrations/079_label_private_label_archive.sql');
check(str_contains($mig, "ADD COLUMN `archived_at` DATETIME NULL DEFAULT NULL") && !preg_match('/SET\s+`?archived_at`?\s*=/i', $mig), 'migration 079 adds archived_at and archives nothing');
check(preg_match("/'(\\{\"private_label_item\".*\\})'/", $mig, $mm) === 1 && json_decode($mm[1], true) === json_decode('{' . PL_FIELD . '}', true) && str_contains($mig, "WHERE `name` = 'OL835'") && str_contains($mig, ') <= 82;'),
    'migration 079 adds the field tested here to OL835, only where the strip is free', $mm[1] ?? '');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
