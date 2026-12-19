#!/usr/bin/env php
<?php
/**
 * GHS labels for products with no hazards (owner, 2026-12-17): "On the
 * label, when an item has no GHS hazard classification, no pictograms, no
 * hazard statements, and no precautionary statements...the majority of the
 * label is blank. ... It will give customers confidence that the label is
 * complete and not blank in error." Checked on real label PDFs read back
 * with tests/Support/PdfText.php (mm, top-left origin, y = baseline):
 *
 *   N1 No pictogram code: "No GHS pictograms required." in the pictogram
 *      field, regular, centred across the field inside the cell padding
 *      and in the middle of its height; legacy sheets: one line where the
 *      pictograms go (below the lot line and signal word), centred across
 *      the label, the statements below it. Size: from the label's statement
 *      size (never larger than the size the statements print at) down to
 *      6 pt in 0.25 pt steps, the largest at which it fits on one line,
 *      else the largest at which it fits wrapped at spaces (never inside a
 *      word); nothing when it does not fit at 6 pt. A classified product
 *      with no pictogram (H227 alone) too. A label with pictograms, or with
 *      a code whose picture is missing: no note. N6 decides when a
 *      classified product gets it.
 *   N2 No statements (LabelStatementRulesTest S9 pins the lines on every
 *      layout): "Hazard Statements: None required. Precautionary
 *      Statements: None required." and, not classified, "Not classified as
 *      hazardous under OSHA 29 CFR 1910.1200." (owner, 2026-12-18: no
 *      "HazCom 2024"); where that does not fit at 6 pt, the same without
 *      the OSHA sentence, then "No hazard or precautionary statements
 *      required.", then nothing (logged).
 *      Not classified: the stored is_classified, else no signal word,
 *      pictogram, hazard class or hazard statement (Section 2, else the
 *      hazard result). A label with a signal word or a pictogram code:
 *      nothing in the area, as before.
 *   N3 Signal word: none printed for a product that is not classified.
 *   N4 Nothing overlaps, nothing spills: the four stock templates (as the
 *      database holds them and converted to one statements field), legacy
 *      big and small, private label, two colours, three net weights: no
 *      text over other text; the note and the statement area inside their
 *      fields, clear of the colour box and of every line; every other text
 *      a known field (lot, net weight, signal word, supplier).
 *   N5 A sheet prints every label the same (laid out once); the help text,
 *      docs/operations.md and the checklist carry the wording.
 *   N6 (lead decision, 2026-12-17) The label never says nothing is
 *      required when the product's classification carries label elements.
 *      A classified product gets "No GHS pictograms required." only when no
 *      Section 2 hazard class carries a pictogram by its GHSHazardData
 *      default and no hazard statement code does (one the table does not
 *      know counts as carrying one), and not when it has neither a hazard
 *      class nor a hazard statement code (an override with only a signal
 *      word: unknown); "None required" only when every hazard class has no
 *      label elements (no H-codes of its own and none by default: Type G
 *      of Self-Reactive Substances, under its GHS and OSHA names too, or
 *      Organic Peroxides). Else nothing prints there, as before: a hazard
 *      override that lists "Skin Corrosion | Category 1B" with the codes
 *      left blank prints neither (the label prints as before the change); a
 *      class with H320 and no statement keeps the note (Eye Irritation 2B
 *      has no pictogram) and prints nothing in the statement area.
 *   N7 GHSHazardData::labelElements() (several entries of one category:
 *      all their codes) and hCodeHasPictogram(), and the operator warning
 *      for a Replace hazard override (SDSReadinessService; SDSGenerator adds
 *      it to the preview Warnings box): class by class, a class whose
 *      H-codes (its own and its default) are not among the hazard
 *      statements is named, not a Flammable Liquids class whose codes the
 *      engine filled in, never Type G; a class the table does not know, or
 *      Combustible Dust, only when there is no hazard statement at all; and
 *      an override with a signal word or pictograms but no class and no
 *      H-code.
 *
 * Run on both engines (the second with the TCPDF 6 vendor, on PHP 8.1):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/LabelNoHazardsTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

// As the other PDF tests: TCPDF errors throw instead of die() (exit 0).
define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);

require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';
require_once $basePath . '/tests/Support/SdsFixture.php';

use SDS\Models\LabelTemplate;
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

// The "nothing fits" log line goes to a scratch log (checked in e.).
$errorLog = tempnam(sys_get_temp_dir(), 'lbl');
ini_set('error_log', $errorLog);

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

echo 'Engine: ' . (PdfTextMetrics::isTcpdf7() ? 'TCPDF 7 (tc-lib-pdf facade)' : 'TCPDF 6') . "\n\n";

// The owner's wording (2026-12-17).
const NOTE = 'No GHS pictograms required.';
const H_HEAD = 'Hazard Statements:';
const P_HEAD = 'Precautionary Statements:';
const NONE_REQ = 'None required.';
const NONE_SHORT = 'No hazard or precautionary statements required.';
const NOT_CLASSIFIED = 'Not classified as hazardous under OSHA 29 CFR 1910.1200.';
const NC_TEXT = H_HEAD . ' ' . NONE_REQ . ' ' . P_HEAD . ' ' . NONE_REQ . ' ' . NOT_CLASSIFIED;
const CLASSIFIED_TEXT = H_HEAD . ' ' . NONE_REQ . ' ' . P_HEAD . ' ' . NONE_REQ;

// Geometry, independent of the engine.
const K     = 72 / 25.4;   // points per mm
const RATIO = 1.25;        // cell height ratio
const PAD   = 1.000125;    // TCPDF's default cell padding, left and right (mm)
const EPS   = 0.05;        // line pitch tolerance (mm)
const MIN_PT = 6.0;
const STEP  = 0.25;
const TOL   = 0.01;

$widthsR = (new ReflectionClassConstant(PdfText::class, 'HELVETICA'))->getValue();
/** Width (mm) of $s in regular Helvetica at $size pt (Adobe core metrics; ASCII only here). */
$width = static function (string $s, float $size) use ($widthsR): float {
    $em = 0;
    foreach (str_split($s) as $c) {
        $em += $widthsR[ord($c) - 32];
    }
    return $em * $size / 1000 / K;
};
$pitch = static fn(float $size): float => $size / K * RATIO;
/** Baseline below the top of a line (mm): where Cell() centres Helvetica (ascent 931, descent 225 / 1000 em). */
$baselineOffset = static fn(float $size): float => ($size / K * RATIO + 0.706 * $size / K) / 2;
/** A run's ink box: its advance, from Helvetica's ascender (0.718 em) to its descender (0.207 em). */
$glyph = static fn(array $r): array => ['x1' => $r['x'], 'y1' => $r['y'] - 0.718 * $r['size'] / K, 'x2' => $r['x2'], 'y2' => $r['y'] + 0.207 * $r['size'] / K];
$isBold = static fn(array $r): bool => str_contains($r['font'], 'Bold');
$visible = static fn(PdfText $doc): array => array_values(array_filter($doc->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== ''));
/** The runs as plain text (one space between runs, as the lines print). */
$plain = static fn(array $runs): string => implode(' ', array_map(static fn(array $r): string => trim($r['text']), $runs));
$inside = static fn(array $g, array $f): bool => $g['x1'] >= $f['x'] - TOL && $g['x2'] <= $f['x'] + $f['w'] + TOL && $g['y1'] >= $f['y'] - TOL && $g['y2'] <= $f['y'] + $f['h'] + TOL;

// ---------------------------------------------------------------------
//  Templates: the four stock label_templates rows (migrations 017-047, two
//  old statement fields, as the database holds them) and, converted, with
//  one statements field (scripts/convert-label-statement-fields.php).
// ---------------------------------------------------------------------
$stock = [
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
$templates = $stock;
foreach ($stock as $name => $tpl) {
    $templates[$name . '-converted'] = ['field_layout' => json_encode(LabelTemplate::mergeStatementFields($tpl))] + $tpl;
}
$legacy = [   // LabelPDFService::LABELS + renderLabel() geometry
    'small' => ['w' => 63.5, 'h' => 39.6875, 'cols' => 3, 'ml' => 9.525, 'mt' => 12.7, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.0, 'lot' => 3, 'signal' => 3.5, 'gap' => 0.5, 'supplier' => 5],
    'big'   => ['w' => 95.25, 'h' => 61.9125, 'cols' => 2, 'ml' => 11.1125, 'mt' => 11.1125, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.5, 'lot' => 4, 'signal' => 5.0, 'gap' => 1.0, 'supplier' => 6],
];

/** A field of label $k of a template in mm (1 mm label padding), or null. */
$fieldRect = static function (array $tpl, string $field, int $k = 0): ?array {
    $layout = LabelTemplate::mergeStatementFields($tpl) ?? LabelTemplate::decodeLayout($tpl);
    $pos = $layout[$field] ?? null;
    if ($pos === null) {
        return null;
    }
    $lw = (float) $tpl['label_width'];
    $lh = (float) $tpl['label_height'];
    $lx = (float) $tpl['margin_left'] + ($k % (int) $tpl['cols']) * ($lw + (float) $tpl['h_spacing']);
    $ly = (float) $tpl['margin_top'] + intdiv($k, (int) $tpl['cols']) * ($lh + (float) $tpl['v_spacing']);
    return ['x' => $lx + 1 + $pos['x'] / 100 * ($lw - 2), 'y' => $ly + 1 + $pos['y'] / 100 * ($lh - 2), 'w' => $pos['width'] / 100 * ($lw - 2), 'h' => $pos['height'] / 100 * ($lh - 2)];
};
/** Label $k's box in mm. */
$labelRect = static function (string $layout, int $k = 0) use (&$templates, $legacy): array {
    if (str_starts_with($layout, 'legacy-')) {
        $s = $legacy[explode('-', $layout)[1]];
        return ['x' => $s['ml'] + ($k % $s['cols']) * ($s['w'] + $s['hs']), 'y' => $s['mt'] + intdiv($k, $s['cols']) * ($s['h'] + $s['vs']), 'w' => $s['w'], 'h' => $s['h']];
    }
    $t = $templates[$layout];
    return ['x' => (float) $t['margin_left'] + ($k % (int) $t['cols']) * ((float) $t['label_width'] + (float) $t['h_spacing']),
            'y' => (float) $t['margin_top'] + intdiv($k, (int) $t['cols']) * ((float) $t['label_height'] + (float) $t['v_spacing']),
            'w' => (float) $t['label_width'], 'h' => (float) $t['label_height']];
};

// ---------------------------------------------------------------------
//  Fixtures
// ---------------------------------------------------------------------
$base = SdsFixture::localise(SdsFixture::base(), 'en');   // Warning, GHS07 + GHS09, statements
$noHazards = static function (array $d, bool $classified = false): array {
    $classes = $classified ? [['class' => 'Self-Reactive Substances', 'category' => 'Type G', 'h_codes' => []]] : [];
    $d['sections'][2] = ['title' => 'Hazard(s) Identification', 'is_classified' => $classified, 'signal_word' => null, 'pictograms' => [],
        'hazard_classes' => $classes, 'h_statements' => [], 'p_statements' => [], 'other_hazards' => 'None known.'];
    $d['hazard_result'] = ['signal_word' => null, 'pictograms' => [], 'hazard_classes' => $classes, 'h_statements' => [], 'p_statements' => [], 'trace' => []];
    return $d;
};
$h227 = $noHazards($base, true);
$h227['sections'][2]['signal_word'] = 'Warning';
$h227['sections'][2]['hazard_classes'] = [['class' => 'Flammable Liquids', 'category' => 'Category 4', 'h_codes' => ['H227']]];
$h227['sections'][2]['h_statements'] = [['code' => 'H227', 'text' => 'Combustible liquid']];
$h227['sections'][2]['p_statements'] = [
    ['code' => 'P210', 'text' => 'Keep away from heat, hot surfaces, sparks, open flames and other ignition sources. No smoking'],
    ['code' => 'P280', 'text' => 'Wear protective gloves/protective clothing/eye protection/face protection'],
    ['code' => 'P370+P378', 'text' => 'In case of fire: Use dry sand, dry chemical or alcohol-resistant foam to extinguish'],
    ['code' => 'P403+P235', 'text' => 'Store in a well-ventilated place. Keep cool'],
    ['code' => 'P501', 'text' => 'Dispose of contents/container in accordance with local regulations'],
];
$h227['hazard_result'] = array_intersect_key($h227['sections'][2], array_flip(['signal_word', 'pictograms', 'hazard_classes', 'h_statements', 'p_statements'])) + ['trace' => []];
$fixtures = ['nohaz' => $noHazards($base), 'typeG' => $noHazards($base, true), 'h227' => $h227];

$fg = ['product_code' => 'TEST-001', 'description' => 'Test Ink', 'id' => 1];
const LOT = '261215053';
/** Render label(s) of $layout ('OL575WR', 'OL575WR-converted', 'legacy-big', ...) and read page 1. */
$render = static function (string $layout, array $data, string $net = '1 kg', string $colour = 'yellow', bool $private = false, int $qty = 1, ?LabelPDFService $svc = null) use (&$templates, $fg): PdfText {
    $svc ??= new LabelPDFService();
    if (str_starts_with($layout, 'legacy-')) {
        return PdfText::fromString($svc->generate($data, $fg, LOT, explode('-', $layout)[1], $qty, $net, $private));
    }
    return PdfText::fromString($svc->generateFromTemplate($data, $fg, LOT, $templates[$layout], $qty, $net, $private, $colour));
};
/** Runs of the pictogram note: in the template's pictogram field; legacy, the line that reads it. */
$noteRuns = static function (PdfText $doc, string $layout, int $k = 0) use (&$templates, $fieldRect, $visible, $labelRect): array {
    $runs = $visible($doc);
    if (str_starts_with($layout, 'legacy-')) {
        $lr = $labelRect($layout, $k);
        return array_values(array_filter($runs, static fn(array $r): bool => trim($r['text']) === NOTE && $r['x'] >= $lr['x'] && $r['x'] < $lr['x'] + $lr['w'] && $r['y'] >= $lr['y'] && $r['y'] < $lr['y'] + $lr['h']));
    }
    $f = $fieldRect($templates[$layout], 'pictograms', $k);
    return array_values(array_filter($runs, static fn(array $r): bool => $r['x'] >= $f['x'] - TOL && $r['x'] <= $f['x'] + $f['w'] && $r['y'] >= $f['y'] - TOL && $r['y'] <= $f['y'] + $f['h'] + EPS));
};
/** Runs of the statement area of label 0: in the (converted) statements field; legacy, below the note to the supplier line. */
$areaRuns = static function (PdfText $doc, string $layout) use (&$templates, $fieldRect, $visible, $labelRect, $legacy): array {
    $runs = $visible($doc);
    if (str_starts_with($layout, 'legacy-')) {
        $s = $legacy[explode('-', $layout)[1]];
        $lr = $labelRect($layout);
        $top = $lr['y'] + $s['pad'] + $s['lot'] + 0.5;
        return array_values(array_filter($runs, static fn(array $r): bool => $r['y'] > $top && $r['y'] < $lr['y'] + $lr['h'] - $s['pad'] - $s['supplier'] - 0.5
            && $r['x'] < $lr['x'] + $lr['w'] && trim($r['text']) !== NOTE && !in_array(trim($r['text']), ['WARNING', 'DANGER'], true)));
    }
    $f = $fieldRect($templates[$layout], 'statements');
    return array_values(array_filter($runs, static fn(array $r): bool => $r['x'] >= $f['x'] - TOL && $r['x'] <= $f['x'] + $f['w'] && $r['y'] >= $f['y'] - TOL && $r['y'] <= $f['y'] + $f['h'] + EPS));
};

// ---------------------------------------------------------------------
echo "a. No pictograms: the note in the pictogram field (N1)\n";
$layouts = array_keys($templates);
$noteBad = [];
$sizes = [];
foreach ($layouts as $layout) {
    $f = $fieldRect($templates[$layout], 'pictograms');
    foreach ($fixtures as $fname => $d) {
        $doc = $render($layout, $d);
        $note = $noteRuns($doc, $layout);
        $area = $areaRuns($doc, $layout);
        $areaSize = $area === [] ? 7.0 : $area[0]['size'];
        $size = $note[0]['size'] ?? 0.0;
        $sizes[$layout][$fname] = $size;
        $why = [];
        if ($plain($note) !== NOTE) {
            $why[] = 'text "' . $plain($note) . '"';
        }
        if ($note === [] || count(array_unique(array_map(static fn(array $r): string => sprintf('%.3f', $r['size']), $note))) !== 1 || array_filter($note, $isBold) !== []) {
            $why[] = 'not one regular size';
        }
        if ($size < MIN_PT - 1e-6 || $size > 7.0 + 1e-6 || $size > $areaSize + 1e-6) {
            $why[] = "size {$size} (statements {$areaSize})";
        }
        // One line at the largest size it fits on one line (from the cap down).
        $cap = min(7.0, $areaSize);
        $fitsOne = static fn(float $s): bool => $width(NOTE, $s) <= $f['w'] - 2 * PAD + 1e-9 && $pitch($s) <= $f['h'] + EPS;
        if (count($note) === 1 && ($size + STEP <= $cap + 1e-9 && $fitsOne($size + STEP))) {
            $why[] = "a larger one-line size fits ({$size})";
        }
        foreach ($note as $r) {
            if (abs(($r['x'] + $r['x2']) / 2 - ($f['x'] + $f['w'] / 2)) > TOL) {
                $why[] = sprintf('line "%s" centre %.3f, field centre %.3f', trim($r['text']), ($r['x'] + $r['x2']) / 2, $f['x'] + $f['w'] / 2);
            }
            if (!$inside($glyph($r), ['x' => $f['x'] + PAD, 'y' => $f['y'], 'w' => $f['w'] - 2 * PAD, 'h' => $f['h']])) {
                $why[] = 'outside the field (padding)';
            }
        }
        if ($note !== []) {
            $top = $note[0]['y'] - $baselineOffset($size);
            $bottom = $note[count($note) - 1]['y'] - $baselineOffset($size) + $pitch($size);
            if (abs(($top + $bottom) / 2 - ($f['y'] + $f['h'] / 2)) > TOL) {
                $why[] = sprintf('block middle %.3f, field middle %.3f', ($top + $bottom) / 2, $f['y'] + $f['h'] / 2);
            }
        }
        if ($why !== []) {
            $noteBad["{$layout}/{$fname}"] = $why;
        }
    }
}
check($noteBad === [], 'every stock template (as stored and converted), not classified / Type G / H227: "' . NOTE . '", regular, one line at the largest size that fits on one line, '
    . 'never larger than the statements (7 pt) nor below 6 pt, centred across the field (0.01 mm) and in the middle of its height, inside the field', $noteBad);
check(($sizes['OL575WR']['nohaz'] ?? 0) === 7.0 && ($sizes['OL800WX']['nohaz'] ?? 0) === 7.0 && ($sizes['OL2097WR']['nohaz'] ?? 0) === 7.0 && ($sizes['OL835']['nohaz'] ?? 0) === 6.5,
    'note sizes, not classified: 7 pt on OL575WR, OL800WX and OL2097WR; 6.5 pt on OL835 (its 31.1 mm column holds the 32.4 mm line at 7 pt only wrapped)', $sizes);
$h227Smaller = [];
foreach ($layouts as $layout) {
    $doc = $render($layout, $h227);
    $area = $areaRuns($doc, $layout);
    $note = $noteRuns($doc, $layout);
    if ($area === [] || $note === [] || $note[0]['size'] > $area[0]['size'] + 1e-6) {
        $h227Smaller[$layout] = ['note' => $note[0]['size'] ?? null, 'statements' => $area[0]['size'] ?? null];
    }
}
check($h227Smaller === [], 'H227 alone: the note is never larger than the statements beside it (they shrink to fit on OL800WX)', $h227Smaller);

echo "\nb. Legacy sheets: where the pictograms go (N1)\n";
$legacyBad = [];
foreach (['legacy-big', 'legacy-small'] as $layout) {
    $s = $legacy[explode('-', $layout)[1]];
    foreach ($fixtures as $fname => $d) {
        foreach ([false, true] as $private) {
            $doc = $render($layout, $d, '1 kg', 'none', $private);
            $lr = $labelRect($layout);
            $note = $noteRuns($doc, $layout);
            $area = $areaRuns($doc, $layout);
            $key = "{$layout}/{$fname}" . ($private ? '/private' : '');
            $innerX = $lr['x'] + $s['pad'];
            $innerW = $s['w'] - 2 * $s['pad'];
            // Below the lot line (and the signal word), one 6 pt line, the statements below it.
            $lineTop = $lr['y'] + $s['pad'] + $s['lot'] + 0.5 + ($fname === 'h227' ? $s['signal'] : 0.0);
            $why = [];
            if (count($note) !== 1 || $isBold($note[0]) || abs($note[0]['size'] - MIN_PT) > 1e-6) {
                $why[] = 'not one regular 6 pt line';
            } else {
                $n = $note[0];
                if (abs(($n['x'] + $n['x2']) / 2 - ($innerX + $innerW / 2)) > TOL) {
                    $why[] = sprintf('centre %.3f, label centre %.3f', ($n['x'] + $n['x2']) / 2, $innerX + $innerW / 2);
                }
                if (abs($n['y'] - ($lineTop + $baselineOffset(MIN_PT))) > TOL) {
                    $why[] = sprintf('baseline %.3f, expected %.3f', $n['y'], $lineTop + $baselineOffset(MIN_PT));
                }
                $firstTop = $area === [] ? INF : min(array_map(static fn(array $r): float => $r['y'] - 0.718 * $r['size'] / K, $area));
                if ($area === [] || $firstTop < $glyph($n)['y2'] - TOL || abs($area[0]['y'] - $baselineOffset($area[0]['size']) - ($lineTop + $pitch(MIN_PT) + $s['gap'])) > TOL) {
                    $why[] = 'statement area not right below the note and the gap';
                }
            }
            if ($why !== []) {
                $legacyBad[$key] = $why;
            }
        }
    }
}
check($legacyBad === [], 'legacy big and small (and private label): one regular 6 pt line "' . NOTE . '" centred across the label, right below the lot line (and the signal word); '
    . 'the statement area starts one line and the pictograms\' gap below its top', $legacyBad);

echo "\nc. Labels with pictograms: no note (N1)\n";
$withPictos = [];
foreach (array_merge($layouts, ['legacy-big', 'legacy-small']) as $layout) {
    foreach (['base' => $base, 'danger' => SdsFixture::danger($base)] as $fname => $d) {
        $doc = $render($layout, $d);
        if (str_contains($doc->text(1), 'No GHS pictograms') || str_contains($doc->text(1), 'None required') || $doc->images(1) === []) {
            $withPictos[] = "{$layout}/{$fname}";
        }
    }
}
check($withPictos === [], 'a label with pictograms (base, Danger): the pictograms, no "No GHS pictograms required." and no "None required" (every stock template, legacy)', $withPictos);
$missingPicture = $noHazards($base);
$missingPicture['sections'][2]['pictograms'] = ['GHS99'];
$mp = [];
foreach (['OL575WR', 'OL835', 'legacy-big'] as $layout) {
    $t = $render($layout, $missingPicture)->text(1);
    if (str_contains($t, 'No GHS pictograms') || str_contains($t, 'None required') || str_contains($t, 'Not classified')) {
        $mp[] = $layout;
    }
}
check($mp === [], 'a pictogram code whose picture is missing (GHS99): no note and nothing in the statement area (as before: "none" would not be true)', $mp);

echo "\nd. The note wraps, never inside a word, or is left out (N1)\n";
$user = ['label_width' => '63.5000', 'label_height' => '39.6875', 'cols' => 1, 'rows' => 1, 'margin_left' => '10', 'margin_top' => '10', 'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => '7.0'];
$narrow = $user + ['field_layout' => '{"pictograms":{"x":0,"y":10,"width":26,"height":40},"statements":{"x":30,"y":10,"width":70,"height":80}}'];   // 15.99 mm wide
$templates['NARROW'] = $narrow;
$doc = $render('NARROW', $fixtures['nohaz']);
$note = $noteRuns($doc, 'NARROW');
$f = $fieldRect($narrow, 'pictograms');
$centred = $note !== [] && array_filter($note, static fn(array $r): bool => abs(($r['x'] + $r['x2']) / 2 - ($f['x'] + $f['w'] / 2)) > TOL) === [];
$words = array_merge(...array_map(static fn(array $r): array => explode(' ', trim($r['text'])), $note === [] ? [[ 'text' => '']] : $note));
$noneOneLine = true;
for ($s = 7.0; $s >= MIN_PT - 1e-9; $s -= STEP) {
    $noneOneLine = $noneOneLine && $width(NOTE, $s) > $f['w'] - 2 * PAD;
}
check(count($note) >= 2 && $plain($note) === NOTE && $words === explode(' ', NOTE) && $centred && $noneOneLine
    && abs($note[0]['size'] - 7.0) < 1e-6 && abs($note[1]['y'] - $note[0]['y'] - $pitch(7.0)) < TOL,
    'a 16 mm wide pictogram field (one line does not fit even at 6 pt): wrapped at spaces at 7 pt, each line centred, whole words', array_map(static fn(array $r): string => sprintf('%s %.2fpt', trim($r['text']), $r['size']), $note));
$tiny = [];
foreach (['THIN' => '{"pictograms":{"x":0,"y":10,"width":16,"height":40},"statements":{"x":30,"y":10,"width":70,"height":80}}',     // 9.84 mm: "pictograms" is 10.35 mm at 6 pt
          'FLAT' => '{"pictograms":{"x":0,"y":10,"width":100,"height":6},"statements":{"x":0,"y":20,"width":100,"height":70}}'] as $name => $fl) {   // 2.26 mm: a 6 pt line is 2.65 mm
    $templates[$name] = $user + ['field_layout' => $fl];
    $doc = $render($name, $fixtures['nohaz']);
    if ($noteRuns($doc, $name) !== [] || str_contains($doc->text(1), 'pictograms')) {
        $tiny[] = $name;
    }
    if (!str_contains(implode(' ', array_map(static fn(array $l): string => $l['text'], $doc->lines(1))), 'None required')) {
        $tiny[] = $name . ' (statement area missing)';
    }
}
check($tiny === [], 'a pictogram field too narrow for "pictograms" at 6 pt, or too short for a 6 pt line: no note (never below 6 pt); the statement area still prints', $tiny);

echo "\ne. Statement area fall-backs and the classification test (N2, N3)\n";
$svc = new LabelPDFService();
$layoutOf = new ReflectionMethod($svc, 'statementLayout');
$layoutOf->setAccessible(true);
$tc = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
$tc->AddPage();
$nc = (new ReflectionClassConstant(LabelPDFService::class, 'NOT_CLASSIFIED'))->getValue();
file_put_contents($errorLog, '');
$order = ['e: none required, not classified' => 0, 'e: none required' => 1, 'e: none required, short' => 2, 'e: none required (does not fit)' => 3];
$texts = ['e: none required, not classified' => NC_TEXT, 'e: none required' => CLASSIFIED_TEXT, 'e: none required, short' => NONE_SHORT, 'e: none required (does not fit)' => ''];
$seen = [];
$nothing = 0;
$fallBad = [];
$last = 0;
for ($h = 20.0; $h >= 1.0 - 1e-9; $h -= 0.25) {
    $l = $layoutOf->invoke($svc, $tc, [], [], [[40.0, $h]], 7.0, $nc);
    $rule = $l['rule'];
    $seen[$rule] = true;
    $nothing += $l['lines'] === [] ? 1 : 0;
    if (!isset($order[$rule]) || $order[$rule] < $last || $l['text'] !== $texts[$rule] || ($l['lines'] !== [] && $l['size'] < MIN_PT) || ($rule === 'e: none required (does not fit)') !== ($l['lines'] === [])) {
        $fallBad[sprintf('%.2f mm', $h)] = [$rule, $l['size'], $l['text']];
    }
    $last = $order[$rule] ?? $last;
}
check($fallBad === [] && count($seen) === 4, 'a 40 mm wide area from 20 mm down to 1 mm high: the full wording, then without the OSHA sentence, then "' . NONE_SHORT . '", then nothing; never below 6 pt',
    ['bad' => $fallBad, 'seen' => array_keys($seen)]);
$logged = substr_count((string) file_get_contents($errorLog), 'too small for "' . NONE_SHORT . '" at 6 pt; nothing printed.');
$layoutOf->invoke($svc, $tc, [], [], [[40.0, 1.0]], 7.0, $nc);
check($logged === $nothing && $nothing > 0 && substr_count((string) file_get_contents($errorLog), 'too small for') === $logged,
    'nothing fits: one log line per area size (the layout is memoised: the same area again logs nothing)', [$logged, $nothing]);
$l = $layoutOf->invoke($svc, $tc, [], [], [[40.0, 20.0]], 7.0, '');
check($l['rule'] === 'e: none required' && $l['text'] === CLASSIFIED_TEXT, 'classified (no OSHA sentence): the two "None required." only', $l['rule']);
$l = $layoutOf->invoke($svc, $tc, [], [], [[40.0, 20.0]], 7.0, null);
check($l['lines'] === [] && $l['rule'] === 'no statements', 'a label with a signal word or a pictogram: nothing (as before)', $l['rule']);
$l = $layoutOf->invoke($svc, $tc, [], [['code' => 'P999', 'text' => '']], [[40.0, 20.0]], 7.0, $nc);
check(!str_contains($l['text'], 'None required'), 'a precautionary code without words is a statement: the "See SDS" rules, not "None required"', $l['text']);

$area = static fn(array $d): string => $plain($areaRuns($render('OL575WR', $d), 'OL575WR'));
$snapshot = $fixtures['nohaz'];
unset($snapshot['sections'][2]['is_classified']);
$snapshotClassified = $fixtures['typeG'];
unset($snapshotClassified['sections'][2]['is_classified']);
$fallback = $fixtures['nohaz'];
$fallback['sections'][2] = ['title' => 'Hazard(s) Identification'];   // every value from the hazard result
$signalOnly = $fixtures['nohaz'];
$signalOnly['sections'][2]['signal_word'] = 'Warning';
$signalFromResult = $fixtures['nohaz'];
$signalFromResult['hazard_result']['signal_word'] = 'Warning';   // Section 2's null falls back to it, as the label prints it
$pictoOnly = $fixtures['nohaz'];
$pictoOnly['sections'][2]['pictograms'] = ['GHS07'];
$cases = [
    'stored is_classified false' => [$fixtures['nohaz'], NC_TEXT],
    'stored is_classified true (Type G)' => [$fixtures['typeG'], CLASSIFIED_TEXT],
    'no is_classified, nothing' => [$snapshot, NC_TEXT],
    'no is_classified, a hazard class' => [$snapshotClassified, CLASSIFIED_TEXT],
    'Section 2 empty, the hazard result empty' => [$fallback, NC_TEXT],
    'a signal word' => [$signalOnly, ''],
    'a signal word from the hazard result' => [$signalFromResult, ''],
    'a pictogram' => [$pictoOnly, ''],
];
$caseBad = [];
foreach ($cases as $name => [$d, $want]) {
    if ($area($d) !== $want) {
        $caseBad[$name] = $area($d);
    }
}
check($caseBad === [], 'not classified as the SDS decides it (stored is_classified, else the values; Section 2, else the hazard result); a signal word or pictogram: nothing in the area', $caseBad);
$signal = [];
foreach (array_merge($layouts, ['legacy-big', 'legacy-small']) as $layout) {
    $t = $render($layout, $fixtures['nohaz'])->text(1);
    $t227 = $render($layout, $h227)->text(1);
    if (str_contains($t, 'WARNING') || str_contains($t, 'DANGER') || substr_count($t227, 'WARNING') !== 1) {
        $signal[] = $layout;
    }
}
check($signal === [], 'N3: no signal word for a product that is not classified; WARNING once for H227 (every stock template, legacy)', $signal);

echo "\nf. Nothing overlaps, nothing spills (N4)\n";
$known = '/^(LOT:.*|' . LOT . 'TEST-001|NET WT:|1 kg|400 lbs|WARNING)$|Test Co|Testville|\(555\)/';
$overlap = $spill = $strays = [];
$renders = 0;
foreach (array_merge($layouts, ['legacy-big', 'legacy-small']) as $layout) {
    $legacyLayout = str_starts_with($layout, 'legacy-');
    $lr = $labelRect($layout);
    foreach ($fixtures as $fname => $d) {
        foreach (['yellow', 'none'] as $colour) {
            foreach (['1 kg', '400 lbs', ''] as $net) {
                foreach ([false, true] as $private) {
                    if ($legacyLayout && $colour === 'none') {
                        continue;   // legacy sheets have no colour box
                    }
                    $doc = $render($layout, $d, $net, $colour, $private);
                    $renders++;
                    $key = "{$layout}/{$fname}/{$colour}/" . ($net === '' ? 'no net weight' : $net) . ($private ? '/private' : '');
                    $runs = $visible($doc);
                    // Text over text.
                    for ($i = 0; $i < count($runs); $i++) {
                        for ($j = $i + 1; $j < count($runs); $j++) {
                            $a = $glyph($runs[$i]);
                            $b = $glyph($runs[$j]);
                            if (min($a['x2'], $b['x2']) - max($a['x1'], $b['x1']) > 0.05 && min($a['y2'], $b['y2']) - max($a['y1'], $b['y1']) > 0.05) {
                                $overlap[$key][] = trim($runs[$i]['text']) . ' / ' . trim($runs[$j]['text']);
                            }
                        }
                    }
                    // The new texts: inside their field and the label, clear of the colour box and of every line.
                    $new = array_merge($noteRuns($doc, $layout), $fname === 'h227' ? [] : $areaRuns($doc, $layout));
                    $fields = $legacyLayout ? [['x' => $lr['x'] + $legacy[explode('-', $layout)[1]]['pad'], 'y' => $lr['y'], 'w' => $lr['w'] - 2 * $legacy[explode('-', $layout)[1]]['pad'], 'h' => $lr['h']]]
                        : [$fieldRect($templates[$layout], 'pictograms'), $fieldRect($templates[$layout], 'statements')];
                    foreach ($new as $r) {
                        $g = $glyph($r);
                        if (array_filter($fields, static fn(array $f): bool => $inside($g, $f)) === [] || !$inside($g, $lr)) {
                            $spill[$key][] = sprintf('"%s" @%.2f,%.2f-%.2f', trim($r['text']), $r['x'], $r['y'], $r['x2']);
                        }
                        foreach ($doc->rects(1) as $box) {
                            if (min($g['x2'], $box['x'] + $box['w']) - max($g['x1'], $box['x']) > TOL && min($g['y2'], $box['y'] + $box['h']) - max($g['y1'], $box['y']) > TOL) {
                                $spill[$key][] = sprintf('"%s" over the colour box', trim($r['text']));
                            }
                        }
                        foreach ($doc->segments(1) as $sg) {
                            $sx1 = min($sg['x1'], $sg['x2']);
                            $sx2 = max($sg['x1'], $sg['x2']);
                            $sy1 = min($sg['y1'], $sg['y2']);
                            $sy2 = max($sg['y1'], $sg['y2']);
                            if (min($g['x2'], $sx2) - max($g['x1'], $sx1) > -TOL && min($g['y2'], $sy2) - max($g['y1'], $sy1) > -TOL) {
                                $spill[$key][] = sprintf('"%s" across a line at y %.2f', trim($r['text']), $sy1);
                            }
                        }
                    }
                    // Every other text is a known field.
                    foreach ($runs as $r) {
                        if (!in_array($r, $new, true) && !preg_match($known, trim($r['text'])) && !($fname === 'h227' && in_array($r, $areaRuns($doc, $layout), true))) {
                            $strays[$key][] = trim($r['text']);
                        }
                    }
                }
            }
        }
    }
}
check($overlap === [], "no text over other text ({$renders} renders: stock templates as stored and converted, legacy big and small; not classified, Type G, H227; yellow and no colour; "
    . 'net weights 1 kg, 400 lbs and none; private label)', array_slice($overlap, 0, 3, true));
check($spill === [], 'the note and the statement area: inside their field and the label, clear of the colour box and of every divider line', array_slice($spill, 0, 3, true));
check($strays === [], 'every other text is a known field (lot, net weight, signal word, supplier)', array_slice($strays, 0, 3, true));

echo "\ng. A sheet, the help text and the docs (N5)\n";
$svc = new LabelPDFService();
$doc = $render('OL800WX', $fixtures['nohaz'], '1 kg', 'yellow', false, 18, $svc);
$rel = static function (array $runs, array $lr): array {
    return array_map(static fn(array $r): string => sprintf('%s|%.3f|%.3f|%.3f|%.2f', trim($r['text']), $r['x'] - $lr['x'], $r['y'] - $lr['y'], $r['x2'] - $lr['x'], $r['size']), $runs);
};
$sheetSame = true;
$first = null;
for ($k = 0; $k < 18; $k++) {
    $lr = $labelRect('OL800WX', $k);
    $mine = $rel(array_values(array_filter($visible($doc), static fn(array $r): bool => $r['x'] >= $lr['x'] && $r['x'] < $lr['x'] + $lr['w'] && $r['y'] >= $lr['y'] && $r['y'] < $lr['y'] + $lr['h'])), $lr);
    $first ??= $mine;
    $sheetSame = $sheetSame && $mine === $first;
}
$notes = new ReflectionProperty($svc, 'pictogramNotes');
$notes->setAccessible(true);
check($sheetSame && str_contains(implode("\n", $first), NOTE . '|') && count($notes->getValue($svc)) === 1,
    'OL800WX sheet of 18, not classified: every label prints the note and the statements at the same places; the note laid out once (memoised)', count($notes->getValue($svc)));
$const = static fn(string $n) => (new ReflectionClassConstant(LabelPDFService::class, $n))->getValue();
check($const('NO_PICTOGRAMS') === NOTE && $const('NONE_REQUIRED') === NONE_REQ && $const('NONE_SHORT') === NONE_SHORT && $const('NOT_CLASSIFIED') === NOT_CLASSIFIED,
    'the wording: "' . NOTE . '", "' . NONE_REQ . '", "' . NONE_SHORT . '", "' . NOT_CLASSIFIED . '"');
$view = (string) file_get_contents($basePath . '/src/Views/labels/index.php');
$ops = preg_replace('/\s+/', ' ', (string) file_get_contents($basePath . '/docs/operations.md'));
$list = (string) file_get_contents($basePath . '/docs/post-update-checklist.md');
check(str_contains($view, '"' . NOTE . '"') && str_contains($view, '"' . CLASSIFIED_TEXT . '"') && str_contains($view, '"' . NOT_CLASSIFIED . '"'),
    'the labels page help text gives the wording');
check(str_contains($ops, 'GHS labels for products with no hazards') && str_contains($ops, '"' . NOTE . '"') && str_contains($ops, '"' . CLASSIFIED_TEXT . '"')
    && str_contains($ops, '"' . NOT_CLASSIFIED . '"') && str_contains($list, '### 3.8v Labels for products with no hazards (2026-12-17)')
    && strpos($list, '### 3.8r ') < strpos($list, '### 3.8v ') && strpos($list, '### 3.8v ') < strpos($list, '### 3.9 Finish'),
    'docs/operations.md describes it; the checklist has 3.8v after 3.8r, before 3.9');
$v38 = substr($list, (int) strpos($list, '### 3.8v '), (int) strpos($list, '### 3.9 Finish') - (int) strpos($list, '### 3.8v '));
check(str_contains($view, 'in their place. A classified product does not when its classification calls for a pictogram') && str_contains($view, 'Not when its classification calls for statements')
    && str_contains($view, 'or uses a hazard class the system does not know, or when its hazard override has only a Signal Word (no Hazard Class and no H-Code).')
    && str_contains($ops, 'The label never says nothing is required when the classification carries label elements.') && str_contains($ops, '"Skin Corrosion | Category 1B"')
    && str_contains($ops, 'Type G of Self-Reactive Substances or Organic Peroxides') && str_contains($ops, '"Self-reactive chemicals"') && str_contains($ops, '"Hazard override warning: ..."')
    && str_contains($ops, 'For example, H227 alone or Eye Irritation 2B alone keeps the note.') && !str_contains($ops, 'Only H227')
    && str_contains($ops, 'No note either when there is no hazard class and no H-code (a hazard override with only a Signal Word).')
    && str_contains($ops, 'Not for a Flammable Liquids class: the system fills in its H-code, P-codes, pictogram and signal word. That needs its category')
    && str_contains($ops, 'The warning also shows when the override has a Signal Word or Pictograms but no Hazard Classes and no H-Codes.')
    && str_contains($v38, 'Hazard override warning: the Hazard Classification Override is in Replace mode and lists Hazard Classes without their H-Codes (...)')
    && str_contains($v38, 'So a product whose only classes are Flammable Liquids (Category 1 to 4) or Type G shows no warning, and neither does one with such a class next to a Flammable Liquids class with its category.')
    && str_contains($v38, 'That needs its category (Category 1 to 4): with no category, or Category 5, it gets no H-code and is named unless one of H224-H227 is among the hazard statements (entered in H-Codes, or filled in for another Flammable Liquids class with Category 1 to 4).')
    && str_contains($ops, 'That needs its category (Category 1 to 4): Flammable Liquids with no category, or Category 5, gets no H-code and is named unless one of H224-H227 is among the hazard statements (entered in H-Codes, or filled in for another Flammable Liquids class with Category 1 to 4). Not for a Type G.')
    && str_contains($v38, 'is named only when Section 2 shows no H-code at all, so next to a Flammable Liquids class with its category (1 to 4) it is not named.')
    && str_contains($v38, 'It prints "None required" only when its only classes are Type G.')
    && str_contains($v38, 'It prints "No GHS pictograms required." only when none of its classes has a pictogram by default')
    && str_contains($v38, 'JSON_LENGTH(hazard_override_json, "$.hazard_classes") > 0 OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(hazard_override_json, "$.signal_word")), "") <> "" OR COALESCE(JSON_UNQUOTE(JSON_EXTRACT(hazard_override_json, "$.pictograms")), "") <> ""')
    && str_contains($v38, 'only those whose Warnings box shows "Hazard override warning" need the steps below') && !str_contains($v38, 'Usually none.'),
    'N6 / N7 (lead decision): the help text, docs/operations.md and checklist 3.8v step 5 say when the texts do not print and describe the override warning');

echo "\nh. A classification that carries label elements (N6)\n";
/** Classified in $classes, with hazard statements $h and signal word $signal; no pictogram or precautionary statement. */
$classifiedAs = static function (array $classes, array $h = [], ?string $signal = null) use ($noHazards, $base): array {
    $d = $noHazards($base, true);
    $d['sections'][2]['hazard_classes'] = $classes;
    $d['sections'][2]['h_statements'] = $h;
    $d['sections'][2]['signal_word'] = $signal;
    $d['hazard_result'] = array_intersect_key($d['sections'][2], array_flip(['signal_word', 'pictograms', 'hazard_classes', 'h_statements', 'p_statements'])) + ['trace' => []];
    return $d;
};
$skin1B = ['class' => 'Skin Corrosion', 'category' => 'Category 1B'];   // as the hazard override form saves it
$typeG = ['class' => 'Self-Reactive Substances', 'category' => 'Type G', 'h_codes' => []];
$dust = ['class' => 'Combustible Dust', 'category' => '', 'canonical' => 'osha_combustible_dust', 'h_codes' => [], 'statement' => 'May form combustible dust concentrations in air.'];
// name => [data, the note prints, what the statement area prints ('' nothing; null: not checked here)]
$n6 = [
    'override Skin Corrosion | Category 1B, codes blank' => [$classifiedAs([$skin1B]), false, ''],
    'the same as the engine stores it (canonical, category_canonical)' => [$classifiedAs([$skin1B + ['canonical' => 'skin_corrosion_irritation', 'category_canonical' => 'Cat 1B', 'source' => 'fg_override']]), false, ''],
    'Skin Corrosion/Irritation | Category 1 (1A/1B/1C)' => [$classifiedAs([['class' => 'Skin Corrosion/Irritation', 'category' => 'Category 1 (1A/1B/1C)']]), false, ''],
    'Eye Irritation 2B with h_codes H320, no statement' => [$classifiedAs([['class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2B', 'h_codes' => ['H320']]]), true, ''],
    'Type G and Skin Corrosion 1B' => [$classifiedAs([$typeG, $skin1B]), false, ''],
    'Organic Peroxides | Type G' => [$classifiedAs([['class' => 'Organic Peroxides', 'category' => 'Type G']]), true, CLASSIFIED_TEXT],
    'Type G twice' => [$classifiedAs([$typeG, $typeG]), true, CLASSIFIED_TEXT],
    'a class the table does not know' => [$classifiedAs([['class' => 'Mystery Hazard', 'category' => 'Category 1']]), false, ''],
    'a category the table does not list (Self-Reactive Type C)' => [$classifiedAs([['class' => 'Self-Reactive Substances', 'category' => 'Type C']]), false, ''],
    'no class, H314 (Danger)' => [$classifiedAs([], [['code' => 'H314', 'text' => 'Causes severe skin burns and eye damage']], 'Danger'), false, null],
    'no class, H227 (Warning)' => [$classifiedAs([], [['code' => 'H227', 'text' => 'Combustible liquid']], 'Warning'), true, null],
    'H227 class, a code the table does not know (H999)' => [$classifiedAs([['class' => 'Flammable Liquids', 'category' => 'Category 4', 'h_codes' => ['H227']]],
        [['code' => 'H227', 'text' => 'Combustible liquid'], ['code' => 'H999', 'text' => 'Unknown hazard']], 'Warning'), false, null],
    'a sub-code (H350i)' => [$classifiedAs([], [['code' => 'H350i', 'text' => 'May cause cancer by inhalation']], 'Danger'), false, null],
    'Acute Toxicity Oral 5 and Dermal 5 (H303+H313)' => [$classifiedAs([['class' => 'Acute Toxicity (Oral)', 'category' => 'Category 5', 'h_codes' => ['H303']], ['class' => 'Acute Toxicity (Dermal)', 'category' => 'Category 5', 'h_codes' => ['H313']]],
        [['code' => 'H303+H313', 'text' => 'May be harmful if swallowed or in contact with skin']], 'Warning'), true, null],
    'OSHA Combustible Dust alone (Warning, its statement)' => [$classifiedAs([$dust], [], 'Warning'), true, null],
    'override with only a signal word (Danger): no class, no H-code' => [$classifiedAs([], [], 'Danger'), false, ''],
    'classified, nothing else (stored is_classified)' => [$classifiedAs([]), false, ''],
    'Self-reactive chemicals | Type G (OSHA name)' => [$classifiedAs([['class' => 'Self-reactive chemicals', 'category' => 'Type G']]), true, CLASSIFIED_TEXT],
    'self-reactive substances and mixtures | type g (GHS name)' => [$classifiedAs([['class' => 'self-reactive substances and mixtures', 'category' => 'type g']]), true, CLASSIFIED_TEXT],
    'Self-reactive chemicals | Type B, codes blank' => [$classifiedAs([['class' => 'Self-reactive chemicals', 'category' => 'Type B']]), false, ''],
    'STOT Single Exposure | Category 3, codes blank' => [$classifiedAs([['class' => 'STOT Single Exposure', 'category' => 'Category 3']]), false, ''],
];
$n6Bad = [];
foreach (array_merge($layouts, ['legacy-big', 'legacy-small']) as $layout) {
    foreach ($n6 as $name => [$d, $wantNote, $wantArea]) {
        $doc = $render($layout, $d);
        $t = $doc->text(1);
        $why = [];
        if (str_contains($t, NOTE) !== $wantNote) {
            $why[] = $wantNote ? 'no note' : 'the note';
        }
        if ($wantArea !== null && $plain($areaRuns($doc, $layout)) !== $wantArea) {
            $why[] = 'area "' . $plain($areaRuns($doc, $layout)) . '"';
        }
        if ($wantArea === '' && (str_contains($t, 'None required') || str_contains($t, 'Not classified') || str_contains($t, NONE_SHORT))) {
            $why[] = '"None required" or the OSHA sentence';
        }
        if ($why !== []) {
            $n6Bad["{$layout}/{$name}"] = $why;
        }
    }
}
check($n6Bad === [], 'N6 every stock template (as stored and converted) and legacy sheet: "' . NOTE . '" only where nothing in the classification carries a pictogram '
    . '(and it has a class or an H-code); "None required" only where every class has no label elements (Type G, any spelling); else nothing there', array_slice($n6Bad, 0, 4, true));
// The incomplete override prints what it printed before the change: the lot, net weight and supplier lines, no picture, nothing else.
$asBefore = [];
foreach (array_merge($layouts, ['legacy-big', 'legacy-small']) as $layout) {
    foreach ([false, true] as $private) {
        $doc = $render($layout, $n6['override Skin Corrosion | Category 1B, codes blank'][0], '1 kg', 'yellow', $private);
        $other = array_values(array_filter($visible($doc), static fn(array $r): bool => !preg_match($known, trim($r['text']))));
        if ($other !== [] || $doc->images(1) !== []) {
            $asBefore["{$layout}" . ($private ? '/private' : '')] = array_map(static fn(array $r): string => trim($r['text']), $other);
        }
    }
}
check($asBefore === [], 'N6 the incomplete override (Skin Corrosion 1B, codes blank): only the lot, net weight and supplier lines, no picture, no note and nothing in the statement area '
    . '(as before the change; private label too)', array_slice($asBefore, 0, 3, true));
// Legacy: without the note the statement area starts where the pictograms go, as before.
$legacyStart = [];
foreach (['legacy-big', 'legacy-small'] as $layout) {
    $s = $legacy[explode('-', $layout)[1]];
    $lr = $labelRect($layout);
    $d = $classifiedAs([$skin1B], [['code' => 'H314', 'text' => 'Causes severe skin burns and eye damage']], 'Danger');
    $area = $areaRuns($render($layout, $d, '1 kg', 'none'), $layout);
    $top = $lr['y'] + $s['pad'] + $s['lot'] + 0.5 + $s['signal'];
    if ($area === [] || abs($area[0]['y'] - $baselineOffset($area[0]['size']) - $top) > TOL || str_contains($plain($area), NOTE)) {
        $legacyStart[$layout] = $area === [] ? 'nothing' : sprintf('%s at %.3f, expected %.3f', trim($area[0]['text']), $area[0]['y'] - $baselineOffset($area[0]['size']), $top);
    }
}
check($legacyStart === [], 'N6 legacy big and small, Skin Corrosion 1B with H314 and Danger but no pictogram: no note; the statements start right below the signal word, as before', $legacyStart);

echo "\ni. The lookup and the override warning (N7)\n";
$le = static fn(string $c, string $k, ?string $canon = null): ?array => \SDS\Services\GHSHazardData::labelElements($c, $k, $canon);
$roundTrip = [];
foreach (\SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS as $key => $e) {
    $got = $le($e['class'], $e['category']);
    if ($got !== ['h_codes' => $e['h_codes'], 'pictograms' => $e['pictograms'], 'signal_word' => $e['signal_word']]) {
        $roundTrip[$key] = $got;
    }
}
check($roundTrip === [], 'labelElements(): every GHSHazardData entry finds itself by its own class and category', array_slice($roundTrip, 0, 3, true));
$lookups = [
    'Skin Corrosion | Category 1B' => [$le('Skin Corrosion', 'Category 1B'), ['GHS05'], 'Danger'],
    'Skin Corr. | 1C' => [$le('Skin Corr.', '1C'), ['GHS05'], 'Danger'],
    'Eye Irritation | 2B' => [$le('Eye Irritation', '2B'), [], 'Warning'],
    'Flammable liquids | Cat. 4' => [$le('Flammable liquids', 'Cat. 4'), [], 'Warning'],
    'Self-Reactive Substances | Type G' => [$le('Self-Reactive Substances', 'Type G'), [], null],
    'Organic Peroxides | type G' => [$le('Organic Peroxides', 'type G'), [], null],
    'Combustible Dust (canonical)' => [$le('Staub', '', 'osha_combustible_dust'), [], 'Warning'],
    'Self-reactive chemicals | Type G (OSHA name)' => [$le('Self-reactive chemicals', 'Type G'), [], null],
    'Self-reactive substances and mixtures | type g (GHS name)' => [$le('Self-reactive substances and mixtures', 'type g'), [], null],
    'Self-reactive chemicals | Type B' => [$le('Self-reactive chemicals', 'Type B'), ['GHS01', 'GHS02'], 'Danger'],
];
$lookBad = [];
foreach ($lookups as $name => [$got, $pict, $sw]) {
    if ($got === null || $got['pictograms'] !== $pict || $got['signal_word'] !== $sw) {
        $lookBad[$name] = $got;
    }
}
foreach (['Mystery Hazard | Category 1' => $le('Mystery Hazard', 'Category 1'), 'Self-Reactive Substances | Type C' => $le('Self-Reactive Substances', 'Type C'),
          'Skin Corrosion (no category)' => $le('Skin Corrosion', ''), 'Organic Peroxides | Type A' => $le('Organic Peroxides', 'Type A')] as $name => $got) {
    if ($got !== null) {
        $lookBad[$name] = $got;
    }
}
check($lookBad === [], 'labelElements(): a sub-category takes its category (Skin Corrosion 1B / 1C: GHS05, Danger); aliases and short categories read; Type G (Self-Reactive, Organic Peroxides) '
    . 'has no label elements, under the GHS and OSHA names of self-reactive too; Combustible Dust: Warning, no pictogram; null for a class, category or blank category the table does not have', $lookBad);
$stot3 = $le('STOT Single Exposure', 'Category 3');
$stot3Narcotic = $le('STOT Single Exposure', 'Category 3 (Narcotic Effects)');
check($stot3 === ['h_codes' => ['H335', 'H336'], 'pictograms' => ['GHS07'], 'signal_word' => 'Warning'] && $stot3Narcotic === ['h_codes' => ['H336'], 'pictograms' => ['GHS07'], 'signal_word' => 'Warning'],
    'labelElements(): "Category 3" of STOT Single Exposure matches both its entries (H335 and H336); the full category text, its own entry only', [$stot3, $stot3Narcotic]);
$hp = static fn(string $c): ?bool => \SDS\Services\GHSHazardData::hCodeHasPictogram($c);
check($hp('H227') === false && $hp('H320') === false && $hp('H314') === true && $hp('h314') === true && $hp('H350i') === true && $hp('H360Fd') === true
    && $hp('H303+H313') === false && $hp('H999') === null && $hp('H227+H999') === null && $hp('H999+H314') === true,
    'hCodeHasPictogram(): H227 / H320 none, H314 GHS05; sub-codes read as their code; combined codes: one part with a pictogram, true; an unknown part, else null',
    [$hp('H227'), $hp('H314'), $hp('H350i'), $hp('H303+H313'), $hp('H999'), $hp('H227+H999'), $hp('H999+H314')]);
$warn = static fn(?array $ov, array $classes, array $h = [], array $more = []): ?string
    => \SDS\Services\SDSReadinessService::hazardOverrideWithoutHCodesWarning($ov, ['hazard_classes' => $classes, 'h_statements' => $h] + $more);
$st = static fn(string ...$codes): array => array_map(static fn(string $c): array => ['code' => $c, 'text' => 'x'], $codes);
$rep = ['mode' => 'replace'];
$fl4 = ['class' => 'Flammable Liquids', 'category' => 'Category 4', 'h_codes' => ['H227']];   // as the engine leaves it: H227 filled in
$w = $warn($rep, [$skin1B]);
check(is_string($w) && str_contains($w, 'Replace mode') && str_contains($w, 'lists Hazard Classes without their H-Codes (Skin Corrosion | Category 1B)')
    && str_contains($w, 'Enter their H-Codes, P-Codes, Pictograms and Signal Word') && str_contains($w, 'Publishing is not blocked.'),
    'N7 warning: a Replace override with "Skin Corrosion | Category 1B" and no H-Codes names the class and the fields to fill in', $w);
check($warn(['mode' => 'additive'], [$skin1B]) === null && $warn(null, [$skin1B]) === null && $warn($rep, [$skin1B], $st('H314')) === null
    && $warn($rep, [$typeG]) === null && $warn($rep, [['class' => 'Self-reactive chemicals', 'category' => 'Type G']]) === null && $warn($rep, []) === null
    && $warn($rep, [$fl4], $st('H227')) === null
    && $warn($rep, [['class' => 'STOT Single Exposure', 'category' => 'Category 3']], $st('H336')) === null
    && $warn($rep, [['class' => 'Reproductive Toxicity', 'category' => 'Category 1A']], $st('H360Fd')) === null
    && $warn($rep, [['class' => 'Acute Toxicity - Oral', 'category' => 'Category 4'], ['class' => 'Acute Toxicity - Dermal', 'category' => 'Category 4']], $st('H302+H312')) === null
    && $warn($rep, [['class' => 'Mystery Hazard', 'category' => '1']], $st('H314')) === null && $warn($rep, [$dust, $fl4], $st('H227')) === null
    && $warn($rep, [['class' => 'Flammable Liquids', 'category' => ''], $skin1B], $st('H314', 'H226')) === null
    && $warn($rep, [['class' => 'Flam. Liq.', 'category' => 'Category 5']], $st('H227')) === null,
    'N7 no warning in Additive mode, without an override, when each class has an H-code of its class and category (a Flammable Liquids class the engine filled in; '
    . 'STOT SE 3 by H336; a sub-code H360Fd; a combined H302+H312 for two classes), for Type G (any spelling), without classes; a class the table does not know, or Combustible Dust, '
    . 'when there are H-codes');
$named = static function (?string $w): ?string {
    return $w !== null && preg_match('/without their H-Codes \((.*)\), so/', $w, $m) === 1 ? $m[1] : null;
};
$perClass = [
    'Flammable Liquids 4 (filled in) + Skin Corrosion 1B' => [$named($warn($rep, [$fl4, $skin1B], $st('H227'))), 'Skin Corrosion | Category 1B'],
    'Type G + Skin Corrosion 1B' => [$named($warn($rep, [$typeG, $skin1B])), 'Skin Corrosion | Category 1B'],
    'Eye Irritation 2B with h_codes H320, no statement' => [$named($warn($rep, [['class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2B', 'h_codes' => ['H320']]])),
        'Serious Eye Damage/Eye Irritation | Category 2B'],
    'Eye Irritation 2B (H320) + Skin Corrosion 1B' => [$named($warn($rep, [['class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2B'], $skin1B], $st('H320'))), 'Skin Corrosion | Category 1B'],
    'Skin Corrosion 1B with H315 (another category\'s code)' => [$named($warn($rep, [$skin1B], $st('H315'))), 'Skin Corrosion | Category 1B'],
    'two classes, both without codes' => [$named($warn($rep, [$skin1B, ['class' => 'Carcinogenicity', 'category' => 'Category 1B']])), 'Skin Corrosion | Category 1B; Carcinogenicity | Category 1B'],
    'a class the table does not know, no H-code' => [$named($warn($rep, [['class' => 'Mystery Hazard', 'category' => '1']])), 'Mystery Hazard | 1'],
    'Combustible Dust alone, no H-code' => [$named($warn($rep, [$dust])), 'Combustible Dust'],
    // Reviewers (2026-12-17): Flammable Liquids without a category the system knows gets no H-code filled in; it is
    // named unless one of H224-H227 is entered, also next to another class's H-code.
    'Flammable Liquids, no category, + Skin Corrosion 1B with H314' => [$named($warn($rep, [['class' => 'Flammable Liquids', 'category' => ''], $skin1B], $st('H314'))),
        'Flammable Liquids'],
    'Flammable Liquids Category 5 + Acute Toxicity - Oral 4 with H302' => [$named($warn($rep, [['class' => 'Flammable Liquids', 'category' => 'Category 5'],
        ['class' => 'Acute Toxicity - Oral', 'category' => 'Category 4']], $st('H302'))), 'Flammable Liquids | Category 5'],
];
$perBad = array_filter($perClass, static fn(array $c): bool => $c[0] !== $c[1]);
check($perBad === [], 'N7 class by class: only the classes whose H-codes are missing are named (not a Flammable Liquids class the engine filled in, never Type G)', $perBad);
$b = $warn($rep, [], [], ['signal_word' => 'Danger']);
check(is_string($b) && str_contains($b, 'Replace mode and has a Signal Word or Pictograms but no Hazard Classes and no H-Codes')
    && str_contains($b, 'Enter the Hazard Classes, H-Codes and P-Codes') && str_contains($b, 'Publishing is not blocked.')
    && is_string($warn($rep, [], [], ['pictograms' => ['GHS05']]))
    && $warn($rep, [], $st('H314'), ['signal_word' => 'Danger']) === null && $warn($rep, [], [], ['signal_word' => '', 'pictograms' => []]) === null
    && $warn(['mode' => 'additive'], [], [], ['signal_word' => 'Danger']) === null,
    'N7 a Replace override with only a signal word or pictograms (no class, no H-code) warns; not with an H-code, not when it is blank, not in Additive mode', $b);
$gen = (string) file_get_contents($basePath . '/src/Services/SDSGenerator.php');
check(substr_count($gen, 'SDSReadinessService::hazardOverrideWithoutHCodesWarning(') === 2 && str_contains($gen, 'SDSReadinessService::hazardOverrideWithoutHCodesWarning($fgOverride, $hazardResult)')
    && str_contains($gen, 'SDSReadinessService::hazardOverrideWithoutHCodesWarning($this->buildFinishedGoodOverride($fg), $hazardResult)'),
    'N7 generate() and generateFromBase() both add the warning to the preview Warnings box');

echo "\n{$checks} checks, {$failures} failures\n";
@unlink($errorLog);
exit($failures === 0 ? 0 : 1);
