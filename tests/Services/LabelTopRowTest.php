<?php
/**
 * DB-free checks for the top row of template labels (owner, 2026-12-15):
 *
 * a. Net weight (LabelPDFService::renderNetWeight()):
 *   - The "NET WT: <value>" text is right-aligned so it ends one cell
 *     padding (1 mm) inside the net_weight field's right edge. Before, the
 *     cells' own left padding pushed it 1 mm past the field, into the colour
 *     block on OL835 (field ends where the block starts).
 *   - When it is wider than the field even at the 6 pt floor (OL800WX's
 *     11.7 mm field), it runs on to the left, never right into the colour
 *     block, and never left of the label's content edge.
 *   - It starts at least 1 mm after the lot text (9-digit CMS lots) and ends
 *     0.5 mm before a colour block in its row (placed or the default one);
 *     where it does not fit between them at 6 pt it is set smaller, down to
 *     4 pt (review 2026-12-15: it printed over the lot number).
 * b. Colour block (LabelPDFService::colorBlockSpan()): "The bottom of the
 *    color box should align with the horizontal divider line". A divider
 *    line under the lot / net weight row never crosses the block: it keeps
 *    its larger part, normally the part above (the bottom moves up to the
 *    line: OL800WX, OL575WR); a block mostly below the line keeps the part
 *    below (the top moves down to it). x and width stay. One that ends at
 *    the line (OL835, OL2097WR) or lies wholly above or below it is
 *    unchanged; the default top-right block follows the same rule.
 *
 * Same on both TCPDF engines (positions to 0.01 mm). Templates are the stock
 * label_templates rows (migrations 017-047). Run on both engines (the second
 * with the TCPDF 6 vendor):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/LabelTopRowTest.php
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

$data = SdsFixture::localise(SdsFixture::base(), 'en');
$fg = ['product_code' => 'R1234', 'description' => 'Test Ink', 'id' => 1];
$weights = ['1 kg', '5 lb', '55 lbs', '4.5 kg', '1 gal', '19.5 kg', '400 lbs'];
$lotNo = '261215053';   // CMS lot numbers are 9 digits

echo "a. Net weight on the stock templates\n";
$wrongEnd = $intoBlock = $leftOfLabel = $overLot = $missing = [];
$grows = [];
foreach ($templates as $name => $tpl) {
    $layout = json_decode($tpl['field_layout'], true);
    $lw = (float) $tpl['label_width'];
    $lh = (float) $tpl['label_height'];
    $lx = (float) $tpl['margin_left'];
    $ly = (float) $tpl['margin_top'];
    // Fields as generateFromTemplate() places them: 1 mm label padding.
    $field = static fn(array $p): array => ['x' => $lx + 1 + $p['x'] / 100 * ($lw - 2), 'w' => $p['width'] / 100 * ($lw - 2)];
    $nwField = $field($layout['net_weight']);
    $block = $field($layout['color_block']);
    foreach ($weights as $nw) {
        $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($data, $fg, $lotNo, $tpl, 1, $nw, false, 'red'));
        $top = array_values(array_filter($doc->runs(1), static fn(array $r): bool
            => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] < $ly + 1 + ($layout['net_weight']['height'] / 100) * ($lh - 2)));
        $nwRuns = array_values(array_filter($top, static fn(array $r): bool => trim($r['text']) === 'NET WT:' || trim($r['text']) === $nw));
        $lotRuns = array_values(array_filter($top, static fn(array $r): bool => str_starts_with(trim($r['text']), 'LOT:') || str_starts_with(trim($r['text']), $lotNo)));
        $key = "{$name} '{$nw}'";
        if (count($nwRuns) !== 2 || $lotRuns === []) {
            $missing[$key] = array_map(static fn(array $r): string => trim($r['text']), $top);
            continue;
        }
        $start = min(array_column($nwRuns, 'x'));
        $end = max(array_column($nwRuns, 'x2'));
        if (abs($end - ($nwField['x'] + $nwField['w'] - 1.0)) > 0.01) {
            $wrongEnd[$key] = sprintf('ends %.3f, field ends %.3f', $end, $nwField['x'] + $nwField['w']);
        }
        if ($end > $block['x'] - 0.5) {
            $intoBlock[$key] = sprintf('ends %.3f, colour block starts %.3f', $end, $block['x']);
        }
        if ($start < $lx + 1 - 0.01) {
            $leftOfLabel[$key] = sprintf('starts %.3f, label content %.3f', $start, $lx + 1);
        }
        if ($start < max(array_column($lotRuns, 'x2')) + 1.0 - 0.01) {
            $overLot[$key] = sprintf('starts %.3f, lot ends %.3f', $start, max(array_column($lotRuns, 'x2')));
        }
        if ($start < $nwField['x'] - 0.01) {
            $grows[$name] = true;
        }
    }
}
check($missing === [], 'every label prints "NET WT:", the value and the lot number', $missing);
check($wrongEnd === [], 'the net weight ends 1 mm (one cell padding) inside its field\'s right edge', $wrongEnd);
check($intoBlock === [], 'the net weight ends at least 0.5 mm before the colour block (OL835: the field ends where the block starts)', $intoBlock);
check($leftOfLabel === [] && $overLot === [], 'the net weight stays right of the label\'s content edge and at least 1 mm right of the lot number (9-digit lot)', $leftOfLabel + $overLot);
check(array_keys($grows) === ['OL800WX'], 'only on OL800WX (11.7 mm field) is "NET WT: <value>" wider than the field at 6 pt; it runs on to the left', array_keys($grows));

// Crowded rows (review 2026-12-15): the net weight never prints over the lot
// text or under the colour block; it shrinks (not below 4 pt) when it has to.
$rowCases = [
    // a narrow net weight field right beside the lot field, 2" x 1" label
    'side 50x25' => [['label_width' => '50.8000', 'label_height' => '25.4000', 'cols' => 1, 'rows' => 1, 'margin_left' => '10', 'margin_top' => '10', 'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => '7.0',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":50,"height":12},"net_weight":{"x":50,"y":0,"width":25,"height":12},"color_block":{"x":91,"y":0,"width":8,"height":12}}'], 'R1055', ['5 LBS', '55 LBS', '1000 LBS'], 'yellow'],
    'OL800 lot 45%' => [['field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":45,"height":10},"net_weight":{"x":45,"y":0,"width":25,"height":10},"color_block":{"x":90,"y":1,"width":9,"height":15}}'] + $templates['OL800WX'], 'R1055', ['55 LBS', '1000 LBS'], 'yellow'],
    // stock OL800WX, long item codes and weights
    'OL800WX long' => [$templates['OL800WX'], 'UV16765X', ['1,000.00 LBS', '1000.00 LBS', '128 FL OZ'], 'yellow'],
    'OL800WX pack' => [$templates['OL800WX'], '2UB02106-50', ['1000 LBS', '128 FL OZ'], 'yellow'],
    // no placed colour block: the default top-right block, net weight field to the right edge
    'default block' => [['field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":60,"height":10},"net_weight":{"x":60,"y":0,"width":40,"height":10}}'] + $templates['OL800WX'], 'R1055', ['55 LBS', '5 gal'], 'yellow'],
];
$rowBad = [];
$shrank = [];
foreach ($rowCases as $case => [$tpl, $code, $nws, $colour]) {
    $layout = json_decode($tpl['field_layout'], true);
    $lw = (float) $tpl['label_width'];
    $lh = (float) $tpl['label_height'];
    $lx = (float) $tpl['margin_left'];
    $ly = (float) $tpl['margin_top'];
    $nwPos = $layout['net_weight'];
    $fieldEnd = $lx + 1 + ($nwPos['x'] + $nwPos['width']) / 100 * ($lw - 2) - 1.000125;
    if (isset($layout['color_block'])) {
        $blockX = $lx + 1 + $layout['color_block']['x'] / 100 * ($lw - 2);
    } else {
        $blockX = $lx + $lw - 1 - max(3.0, min(min($lw - 2, $lh - 2) * 0.16, 8.0));
    }
    foreach ($nws as $nw) {
        $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($data, ['product_code' => $code] + $fg, $lotNo, $tpl, 1, $nw, false, $colour));
        $top = array_values(array_filter($doc->runs(1), static fn(array $r): bool
            => !$r['invisible'] && trim($r['text']) !== '' && $r['y'] < $ly + 1 + ($nwPos['height'] / 100) * ($lh - 2)));
        $nwRuns = array_values(array_filter($top, static fn(array $r): bool => trim($r['text']) === 'NET WT:' || trim($r['text']) === $nw));
        $lotRuns = array_values(array_filter($top, static fn(array $r): bool => str_starts_with(trim($r['text']), 'LOT:') || str_starts_with(trim($r['text']), $lotNo)));
        $key = "{$case} {$code} '{$nw}'";
        if (count($nwRuns) !== 2 || $lotRuns === []) {
            $rowBad[$key] = array_map(static fn(array $r): string => trim($r['text']), $top);
            continue;
        }
        $start = min(array_column($nwRuns, 'x'));
        $end = max(array_column($nwRuns, 'x2'));
        $lotEnd = max(array_column($lotRuns, 'x2'));
        $size = $nwRuns[0]['size'];
        if ($start < $lotEnd + 1.0 - 0.01 || $end > $blockX - 0.5 + 0.01 || $size < 4.0 - 1e-6) {
            $rowBad[$key] = sprintf('net weight %.3f-%.3f at %.2f pt; lot ends %.3f; field ends %.3f; block %.3f', $start, $end, $size, $lotEnd, $fieldEnd, $blockX);
        }
        $shrank[$key] = sprintf('%.2f pt, %s', $size, $end > $fieldEnd + 0.01 ? sprintf('runs %.2f mm past its field', $end - $fieldEnd) : 'within its field');
    }
}
check($rowBad === [], 'crowded rows (a net weight field beside the lot field, long item codes and weights, the default colour block): the net weight starts at least 1 mm after the lot text and ends 0.5 mm before the colour block, at 4 pt or more', $rowBad);
echo '       ' . json_encode($shrank) . "\n";
check(str_starts_with($shrank["side 50x25 R1055 '5 LBS'"], '6.00 pt, runs') && str_contains($shrank["side 50x25 R1055 '1000 LBS'"], 'runs')
    && (float) $shrank["side 50x25 R1055 '1000 LBS'"] < 6.0,
    'with no room between the lot text and its field\'s end (the 2" x 1" label) it runs on past its field into the free space before the colour block at 6 pt, and is set smaller only when that is not enough', $shrank);

echo "\nb. Colour block and the divider line\n";
/** The block of page 1: the rectangle at x $x, $w wide (filled, with a black border). */
$blockOf = static function (PdfText $doc, float $x, float $y, float $w): ?array {
    foreach (array_merge($doc->rects(1), $doc->borders(1)) as $r) {
        if (abs($r['x'] - $x) < 0.01 && abs($r['w'] - $w) < 0.01) {
            return $r;
        }
    }
    return null;
};
/** y of the horizontal divider lines of page 1 that span the label's content width. */
$dividersOf = static function (PdfText $doc, float $x1, float $x2): array {
    $ys = [];
    foreach ($doc->segments(1) as $s) {
        if (abs($s['y1'] - $s['y2']) < 0.001 && abs(min($s['x1'], $s['x2']) - $x1) < 0.01 && abs(max($s['x1'], $s['x2']) - $x2) < 0.01) {
            $ys[] = round($s['y1'], 4);
        }
    }
    sort($ys);
    return array_values(array_unique($ys));
};
$bad = [];
$shrunk = [];
foreach ($templates as $name => $tpl) {
    $layout = json_decode($tpl['field_layout'], true);
    $lw = (float) $tpl['label_width'];
    $lh = (float) $tpl['label_height'];
    $lx = (float) $tpl['margin_left'];
    $ly = (float) $tpl['margin_top'];
    $cb = $layout['color_block'];
    $bx = $lx + 1 + $cb['x'] / 100 * ($lw - 2);
    $by = $ly + 1 + $cb['y'] / 100 * ($lh - 2);
    $bw = $cb['width'] / 100 * ($lw - 2);
    $bh = $cb['height'] / 100 * ($lh - 2);
    $lotLine = $ly + 1 + ($layout['lot_item_code']['y'] + $layout['lot_item_code']['height']) / 100 * ($lh - 2);
    // No Color prints no block at all (2026-12-24; an empty box would read as White).
    $none = PdfText::fromString((new LabelPDFService())->generateFromTemplate($data, $fg, $lotNo, $tpl, 1, '1 kg', false, 'none'));
    if ($none->rects(1) !== [] || $none->borders(1) !== []) {
        $bad["{$name} none"] = ['rects' => $none->rects(1), 'borders' => $none->borders(1)];
    }
    foreach (['yellow' => '1 kg', 'white' => '1 kg', 'blue' => ''] as $colour => $nw) {
        $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($data, $fg, $lotNo, $tpl, 1, $nw, false, $colour));
        $key = "{$name} {$colour}" . ($nw === '' ? ' (no net weight)' : '');
        $block = $blockOf($doc, $bx, $by, $bw);
        $lines = $dividersOf($doc, $lx + 1, $lx + $lw - 1);
        $lineDrawn = array_filter($lines, static fn(float $y): bool => abs($y - $lotLine) < 0.01) !== [];
        if ($block === null || !$lineDrawn) {
            $bad[$key] = ['block' => $block === null ? 'not found' : 'found', 'dividers' => $lines, 'lot line' => round($lotLine, 3)];
            continue;
        }
        $want = $lotLine > $by && $lotLine < $by + $bh ? $lotLine - $by : $bh;
        if (abs($block['y'] - $by) > 0.01 || abs($block['h'] - $want) > 0.01 || abs($block['y'] + $block['h'] - $lotLine) > 0.01) {
            $bad[$key] = sprintf('block %.3f-%.3f (%.3f high), divider %.3f, layout height %.3f', $block['y'], $block['y'] + $block['h'], $block['h'], $lotLine, $bh);
        }
        if ($block['h'] < $bh - 0.01) {
            $shrunk[$name] = true;
        }
    }
}
check($bad === [], 'on every stock template, with a colour, white and without a net weight, the block keeps its top, x and width and its bottom is on the divider line; "none" draws no block', $bad);
check(array_keys($shrunk) === ['OL575WR', 'OL800WX'], 'OL575WR and OL800WX blocks shrink (they ran 2-3 mm below the line); OL2097WR and OL835 already ended on it', array_keys($shrunk));

// User templates: a block wholly below or above the line is unchanged; one
// crossed near its top keeps its larger part, below the line (top on the
// line); the default top-right block (no color_block field) across a 5% lot
// row likewise.
$user = ['label_width' => '63.5000', 'label_height' => '39.6875', 'cols' => 1, 'rows' => 1, 'margin_left' => '10', 'margin_top' => '10', 'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => '7.0'];
$cases = [
    'below'   => ['{"lot_item_code":{"x":0,"y":0,"width":80,"height":10},"color_block":{"x":90,"y":15,"width":9,"height":15}}', 15, 15],
    'above'   => ['{"lot_item_code":{"x":0,"y":0,"width":80,"height":20},"color_block":{"x":90,"y":1,"width":9,"height":15}}', 1, 15],
    'mostly below' => ['{"lot_item_code":{"x":0,"y":0,"width":80,"height":10},"color_block":{"x":90,"y":8,"width":9,"height":15}}', 10, 13],
    'default' => ['{"lot_item_code":{"x":0,"y":0,"width":80,"height":5}}', null, null],
];
$userBad = [];
foreach ($cases as $case => [$fl, $y, $h]) {
    $tpl = $user + ['field_layout' => $fl];
    $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($data, $fg, $lotNo, $tpl, 1, '', false, 'yellow'));
    $inner = 39.6875 - 2;
    if ($y === null) {
        // Default block: min(61.5, 37.6875) * 0.16 = 6.03 mm square at the top right; the lot line is at 5% (1.88 mm):
        // 1.88 mm above it, 4.15 mm below, so the part below stays.
        $size = max(3.0, min(min(61.5, $inner) * 0.16, 8.0));
        $block = $blockOf($doc, 10 + 63.5 - 1 - $size, 11, $size);
        $wantY = 11 + 0.05 * $inner;
        $want = $size - 0.05 * $inner;
    } else {
        $block = $blockOf($doc, 11 + 0.90 * 61.5, 0.0, 0.09 * 61.5);
        $wantY = 11 + $y / 100 * $inner;
        $want = $h / 100 * $inner;
    }
    if ($block === null || abs($block['h'] - $want) > 0.01 || abs($block['y'] - $wantY) > 0.01) {
        $userBad[$case] = $block === null ? 'block not found' : sprintf('%.3f-%.3f, expected %.3f-%.3f', $block['y'], $block['y'] + $block['h'], $wantY, $wantY + $want);
    }
}
check($userBad === [], 'user templates: a block wholly below or above the line is unchanged; one crossed near its top, and the default block across a 5% lot row, keep their larger part, below the line', $userBad);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
