#!/usr/bin/env php
<?php
/**
 * TCPDF 7 layout fixes (2026-12-15), checked on real renders through
 * PDFService, LabelPDFService and ReportPDFService, read back from the PDF
 * with tests/Support/PdfText.php (positions in mm from the top-left corner):
 *
 *   a. PdfTextMetrics::stringHeight() is the height MultiCell() draws: a
 *      Section 3 chemical name that wraps to 4 lines at 8 pt in the 75 mm
 *      column (73 mm inside the cell padding) is drawn as 4 lines of one
 *      8 pt line pitch, its row is sized from it, and on TCPDF 7 it is taller
 *      than the facade's getStringHeight() estimate (3 lines) that rows used
 *      to be sized from (the 4th line printed over the next row).
 *   b. Empty table cells keep their borders (Section 3 without H-codes,
 *      Section 8 without notes): TCPDF 7's MultiCell() draws nothing at all
 *      for '' (PDFService::tableCell()).
 *   c. Page breaks: a label is never left at the foot of a page with its
 *      value overleaf (PDFService::flowText(), labelValue()), on the danger
 *      fixture of the TCPDF 6 / 7 comparison harness and on a sweep of
 *      start positions; on TCPDF 7 no page ends with a heading, section bar
 *      or table header (keepWithNext()).
 *   d. Section 8: a type or unit that wraps in its narrow column under a
 *      one-line chemical name ("ACGIH TLV-STEL") prints in full, in its row.
 *   e. GHS labels (legacy big / small sheets): the combined statement area
 *      (owner 2026-12-15, LabelStatementRulesTest.php) at 6 pt on both
 *      engines (the labels' size and the minimum), never at TCPDF 7's 4 pt
 *      floor, inside the label's inner width and above the supplier line;
 *      each pictogram embedded once at no more than 300 dpi, sheet under
 *      60 KB; the six pictograms print (each image read back from the PDF:
 *      a default pictogram has its red border and black symbol; one
 *      uploaded on /admin/pictograms, as on the production server, is that
 *      upload, PictogramHelper::pdfImage(), which the labels print; a
 *      missing or blank one fails).
 *   f. Reports: footer page numbers read "1 / N" (TCPDF 7's English
 *      defaults print "page 1 / N"); Ross detail rows with wrapped
 *      descriptions stay inside their row.
 *   g. Fonts and files: K_PATH_FONTS is resources/fonts/tcpdf on TCPDF 7, and
 *      a render works with /tmp as the working directory (cron, bulk publish
 *      workers), pictograms included (K_ALLOWED_PATHS), with no PHP
 *      warning; the six Section 2 pictograms print (red border and black
 *      symbol; a missing one fails).
 *
 * Uploaded pictograms: the SDS prints an upload's own file
 * (PictogramHelper::getPngPath(), as it always has; PictogramUploadTest.php
 * checks that), so every check but e. reads the uploads from an empty folder
 * (PictogramHelper::useUploadDir()) and checks the default pictograms,
 * whatever is on /admin/pictograms on the server it runs on; e. checks the
 * labels with the real uploads.
 *
 * TCPDF 7 only checks are listed as "skip" on TCPDF 6 (the fix does not
 * apply there: TCPDF 6 keeps its output); every other check runs on both.
 *
 * Run:
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/Tcpdf7LayoutTest.php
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

use SDS\Services\LabelPDFService;
use SDS\Services\PDFService;
use SDS\Services\PdfTextMetrics;
use SDS\Services\PictogramHelper;
use SDS\Services\ReportPDFService;
use SDS\Services\SDSTcpdf;
use SDS\Services\TranslationService;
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
$skips    = 0;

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

function skip(string $label, string $why): void
{
    global $skips;
    $skips++;
    echo "  skip {$label} ({$why})\n";
}

$tcpdf7 = PdfTextMetrics::isTcpdf7();
echo 'Engine: ' . ($tcpdf7 ? 'TCPDF 7 (tc-lib-pdf facade)' : 'TCPDF 6') . "\n\n";

// No uploaded pictograms but in e.: uploads are read from an empty folder,
// so the SDS checks run against the default pictograms whatever has been
// uploaded on /admin/pictograms (public/uploads/pictograms is not touched).
$noUploads = sys_get_temp_dir() . '/tcpdf7-layout-no-uploads-' . getmypid();
@mkdir($noUploads, 0777, true);
PictogramHelper::useUploadDir($noUploads);
register_shutdown_function(static function () use ($noUploads): void {
    PictogramHelper::useUploadDir(null);
    @rmdir($noUploads);
});

// ---------------------------------------------------------------------
//  Helpers
// ---------------------------------------------------------------------

$svc = new PDFService();
$labelsP = new ReflectionProperty($svc, 'labels');
$labelsP->setAccessible(true);
$labelsP->setValue($svc, (new TranslationService('en'))->all()['labels']);
$method = static function (string $name) use ($svc): ReflectionMethod {
    $m = new ReflectionMethod($svc, $name);
    $m->setAccessible(true);
    return $m;
};

/** A blank page as PDFService::buildPdf() lays out the body: LETTER, 15 mm margins, 20 mm bottom margin. */
$newPage = static function (): SDSTcpdf {
    $pdf = new SDSTcpdf('P', 'mm', 'LETTER', true, 'UTF-8');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 20);
    $pdf->AddPage();
    return $pdf;
};

/** Font metrics of Helvetica (em fractions): glyph box above / below the baseline. */
const ASCENT  = 0.718;
const DESCENT = 0.207;
$top    = static fn(array $r): float => $r['y'] - ASCENT * $r['size'] / PdfText::PT_PER_MM;
$bottom = static fn(array $r): float => $r['y'] + DESCENT * $r['size'] / PdfText::PT_PER_MM;

/** Glyph box of run $r inside rectangle $c (0.05 mm tolerance). */
$insideRect = static fn(array $r, array $c): bool => $r['x'] >= $c['x'] - 0.05 && $r['x2'] <= $c['x'] + $c['w'] + 0.05
    && $top($r) >= $c['y'] - 0.05 && $bottom($r) <= $c['y'] + $c['h'] + 0.05;

/**
 * Bordered table rows of page $page: cell borders (PdfText::borders(): a
 * stroked re, or four stroked sides as TCPDF 7 draws a Cell() border)
 * matched to the columns ($widths from x = $x0; TCPDF 6 draws some borders
 * twice), grouped by their top edge, top to bottom.
 *
 * @return list<array{y: float, cells: array<int, array>}>
 */
$tableRows = static function (PdfText $doc, int $page, array $widths, float $x0 = 15.0): array {
    $xs = [];
    $x = $x0;
    foreach ($widths as $w) {
        $xs[] = $x;
        $x += $w;
    }
    $rows = [];
    foreach ($doc->borders($page) as $r) {
        foreach ($xs as $i => $cx) {
            if (abs($r['x'] - $cx) < 0.05 && abs($r['w'] - $widths[$i]) < 0.05) {
                $key = sprintf('%.2f', $r['y']);
                $rows[$key]['y'] = $r['y'];
                $rows[$key]['cells'][$i] ??= $r;
            }
        }
    }
    usort($rows, static fn(array $a, array $b): int => $a['y'] <=> $b['y']);
    return $rows;
};

/** Text of runs (the lines of one cell or value), each trimmed, joined by a space; no space after a line that ends in a hyphen (TCPDF breaks "TLV-STEL" after its hyphen). */
$joined = static function (array $runs): string {
    $out = '';
    foreach ($runs as $r) {
        $t = trim($r['text']);
        $out .= ($out === '' || str_ends_with($out, '-') ? '' : ' ') . $t;
    }
    return trim((string) preg_replace('/\s+/', ' ', $out));
};

$isBold = static fn(array $r): bool => str_contains($r['font'], 'Bold');

$s3Widths = [25, 75, 30, 40];
$s8Widths = (new ReflectionClassConstant(PDFService::class, 'S8_WIDTHS'))->getValue();

// ---------------------------------------------------------------------
echo "a. PdfTextMetrics::stringHeight() = the height MultiCell() draws\n";
$long = 'Distillates (petroleum), hydrotreated heavy naphthenic, solvent dewaxed reaction products of acrylate oligomer with Phosphine oxide phenylbis trimethylbenzoyl NAMEEND';
$pdf = $newPage();
$method('renderSection3')->invoke($svc, $pdf, ['substance_or_mixture' => 'Mixture', 'mixture_notes' => false, 'components' => [
    ['cas_number' => '64742-52-5', 'chemical_name' => $long, 'concentration_range' => '10 - 30%', 'h_codes' => ['H304']],
    ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene ROWB', 'concentration_range' => '1 - 5%', 'h_codes' => ['H225']],
]]);
$doc  = PdfText::fromString($pdf->Output('', 'S'));
$rows = $tableRows($doc, 1, $s3Widths);
$nameCell = $rows[1]['cells'][1] ?? null;
$nextRow  = array_values(array_filter($doc->runs(1), static fn(array $r): bool => str_contains($r['text'], 'ROWB')))[0] ?? null;
// Every run in the name column from the row's top down (lines that overflow
// the row included), the next row's name excluded.
$nameRuns = $nameCell === null ? [] : array_values(array_filter(
    $doc->runsInBox(1, 40.0, $nameCell['y'], 115.0, $nameCell['y'] + $nameCell['h'] + 20),
    static fn(array $r): bool => !str_contains($r['text'], 'ROWB')
));
$n   = count($nameRuns);
$ys  = array_column($nameRuns, 'y');
$pitch = $n > 1 ? (max($ys) - min($ys)) / ($n - 1) : 0.0;
$m = $newPage();
$m->SetFont('helvetica', '', 8);
$measured = PdfTextMetrics::stringHeight($m, 75, $long);
$estimate = (float) $m->getStringHeight(75, $long);
$lineH    = 8 * $m->getCellHeightRatio() / PdfText::PT_PER_MM;
check($n === 4 && $joined($nameRuns) === $long, 'the 4-line name prints whole, as 4 lines', [$n, $joined($nameRuns)]);
check(abs($pitch - $lineH) < 0.01, 'drawn line pitch = one 8 pt line (font size x cell height ratio)', [$pitch, $lineH]);
check(abs($measured - $n * $pitch) < 0.02, 'stringHeight() = drawn height (lines found x line pitch)', ['stringHeight' => $measured, 'lines' => $n, 'pitch' => $pitch]);
// The row height: the Concentration cell (one line, centred) is drawn at
// exactly the row height (TCPDF 6's MultiCell() draws the border of the
// wrapped name cell 0.1 mm taller than asked).
$concCell = $rows[1]['cells'][2] ?? null;
check($concCell !== null && abs($concCell['h'] - ($measured + 0.1)) < 0.02 && $nameCell['h'] >= $measured + 0.1 - 0.02, 'the row is sized from stringHeight() (+ CELL_SLACK 0.1 mm)', ['row' => $concCell['h'] ?? null, 'name cell' => $nameCell['h'] ?? null, 'stringHeight' => $measured]);
$allIn = $nameCell !== null && $n > 0;
foreach ($nameRuns as $r) {
    $allIn = $allIn && $insideRect($r, $nameCell);
}
check($allIn && $nextRow !== null && $top($nextRow) >= $nameCell['y'] + $nameCell['h'] - 0.05, 'every line inside its row; the next row starts below it', ['cell' => $nameCell, 'lines' => array_map(static fn(array $r): array => [round($r['y'], 2), $r['text']], $nameRuns), 'next' => $nextRow['y'] ?? null]);
if ($tcpdf7) {
    check($measured >= $estimate + $lineH - 0.01, 'TCPDF 7: stringHeight() counts the 4th line the facade getStringHeight() estimate misses', ['stringHeight' => $measured, 'getStringHeight' => $estimate]);
} else {
    check(abs($measured - $estimate) < 0.0001, 'TCPDF 6: stringHeight() is the native getStringHeight()', [$measured, $estimate]);
}

// ---------------------------------------------------------------------
echo "\nb. Empty table cells keep their borders\n";
$pdf = $newPage();
$method('renderSection3')->invoke($svc, $pdf, ['substance_or_mixture' => 'Mixture', 'mixture_notes' => false, 'components' => [
    ['cas_number' => '7732-18-5', 'chemical_name' => 'Water NOHCODES', 'concentration_range' => '30 - 60%', 'h_codes' => []],
    ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'concentration_range' => '1 - 5%', 'h_codes' => ['H225', 'H304']],
]]);
$doc  = PdfText::fromString($pdf->Output('', 'S'));
$rows = $tableRows($doc, 1, $s3Widths);
$cellCounts = array_map(static fn(array $r): int => count($r['cells']), $rows);
$emptyRow   = $rows[1]['cells'] ?? [];
$sameRow    = isset($emptyRow[3], $emptyRow[1]) && abs($emptyRow[3]['y'] - $emptyRow[1]['y']) < 0.01 && abs($emptyRow[3]['h'] - $emptyRow[1]['h']) < 0.01;
check($cellCounts === [4, 4, 4] && $sameRow, 'Section 3: the row without H-codes has its H-Codes cell border (header + 2 rows x 4 cells)', $cellCounts);
check(isset($emptyRow[3]) && preg_match('/^[SsBb]/', $emptyRow[3]['op']) === 1, 'Section 3: that border is stroked', $emptyRow[3]['op'] ?? null);

$pdf = $newPage();
$method('renderSection8')->invoke($svc, $pdf, ['exposure_limits' => [
    ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'limit_type' => 'OSHA PEL-TWA', 'value' => '200', 'units' => 'ppm', 'concentration_range' => '1 - 5%', 'notes' => ''],
    ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'limit_type' => 'NIOSH REL-TWA', 'value' => '100', 'units' => 'ppm', 'concentration_range' => '1 - 5%', 'notes' => 'skin'],
]]);
$doc  = PdfText::fromString($pdf->Output('', 'S'));
$rows = $tableRows($doc, 1, $s8Widths);
$cellCounts = array_map(static fn(array $r): int => count($r['cells']), $rows);
check($cellCounts === [7, 7, 7], 'Section 8: the row without notes has its Notes cell border (header + 2 rows x 7 cells)', $cellCounts);

// ---------------------------------------------------------------------
echo "\nc. Page breaks: labels stay with their values, headings with what follows\n";
$render = static fn(array $data): PdfText => PdfText::fromString((new PDFService())->generateString($data));
$base   = SdsFixture::localise(SdsFixture::base(), 'en');
$danger = SdsFixture::danger($base);
$dDoc   = $render($danger);

// c1. The comparison-harness danger sheet: Section 2 reaches the foot of
// page 1 at "Hand Protection:". Its value starts on the label's line there
// and continues on page 2 at the value column (TCPDF 6 output; TCPDF 7
// without flowText() moved the whole value to page 2, the label alone).
$hand = array_values(array_filter($dDoc->runs(), static fn(array $r): bool => trim($r['text']) === 'Hand Protection:'))[0] ?? null;
$handValue = '';
$handPages = [];
if ($hand !== null) {
    // In drawing order: the value's first line beside the label, then its
    // other lines at the same x, up to the next (bold) label.
    $valueX = null;
    foreach ($dDoc->runs() as $r) {
        if ($valueX === null) {
            if ($isBold($r) || $r['page'] !== $hand['page'] || abs($r['y'] - $hand['y']) >= 0.6 || $r['x'] <= $hand['x2']) {
                continue;
            }
            $valueX = $r['x'];
        } elseif ($isBold($r)) {
            break;
        }
        if (abs($r['x'] - $valueX) < 0.05) {
            $handValue .= ' ' . trim($r['text']);
            $handPages[$r['page']] = true;
        }
    }
}
$handExpected = $danger['sections'][2]['ppe_recommendations']['hand_protection'];
check($hand !== null && $hand['page'] === 1 && isset($handPages[1]), 'danger sheet: "Hand Protection:" at the foot of page 1 prints the first line of its value beside it', $hand);
check(trim($handValue) === $handExpected && array_keys($handPages) === [1, 2], 'danger sheet: the value continues on page 2 at the value column, all of it (the fixture straddles the break)', ['pages' => array_keys($handPages), 'value' => trim($handValue)]);

// c2 / c3. labelValue() started at every height near the foot of a page.
$lv = $method('labelValue');
$sweep = static function (string $label, string $value, bool $sameLine) use ($newPage, $lv, $svc, $isBold, $joined): array {
    $bad = [];
    for ($y0 = 240.0; $y0 <= 258.0; $y0 += 1.0) {
        $pdf = $newPage();
        $pdf->SetY($y0);
        $lv->invoke($svc, $pdf, $label, $value);
        $runs   = PdfText::fromString($pdf->Output('', 'S'))->runs();
        $labels = array_values(array_filter($runs, $isBold));
        $values = array_values(array_filter($runs, static fn(array $r): bool => !$isBold($r) && trim($r['text']) !== ''));
        $lastLabel = end($labels);
        $first = $values[0] ?? null;
        $ok = $lastLabel !== false && $first !== null
            && $joined($labels) === $label . ':' && $joined($values) === $value
            && $first['page'] === $lastLabel['page']
            && ($sameLine ? abs($first['y'] - $lastLabel['y']) < 0.6 : $first['y'] > $lastLabel['y'] + 0.6 && $first['y'] < $lastLabel['y'] + 6.0);
        if (!$ok) {
            $bad[] = ['y0' => $y0, 'label' => $lastLabel === false ? null : [$lastLabel['page'], round($lastLabel['y'], 1)], 'value' => $first === null ? null : [$first['page'], round($first['y'], 1)]];
        }
    }
    return $bad;
};
$value3 = 'Chemical splash goggles or safety glasses with side shields. Face shield if a splash hazard exists. '
        . 'Wear protective clothing to prevent skin contact; launder contaminated clothing before reuse, and discard '
        . 'contaminated leather articles such as shoes and belts. VALUEEND';
$bad = $sweep('Eye Protection', $value3, true);
check($bad === [], 'short label: the first line of a 3-line value is beside the label, same page, from every start height 240-258 mm', $bad);
if ($tcpdf7) {
    $bad = $sweep(rtrim(str_repeat('Extremely long label ', 7)), 'Not determined VALUEEND', false);
    check($bad === [], 'TCPDF 7: long label (value on the next line): the label is never the last line of a page, 240-258 mm', $bad);
} else {
    skip('long label (value on the next line) never the last line of a page', 'TCPDF 7 only: labelValue() keeps TCPDF 6 output, which can split within 10 mm of the bottom margin');
}

// c4. No page but the last ends with a heading / label (":"), a section
// bar or a table header row.
if ($tcpdf7) {
    $navy = [0.0, 51 / 255, 102 / 255];
    $grey = [230 / 255, 230 / 255, 230 / 255];
    $filledAt = static function (PdfText $doc, int $page, array $line, array $rgb): bool {
        foreach ($doc->rects($page) as $r) {
            if ($r['op'] !== 'S' && $r['op'] !== 's' && abs($r['fill'][0] - $rgb[0]) < 0.01 && abs($r['fill'][1] - $rgb[1]) < 0.01 && abs($r['fill'][2] - $rgb[2]) < 0.01
                && $line['y'] > $r['y'] && $line['y'] < $r['y'] + $r['h']) {
                return true;
            }
        }
        return false;
    };
    $endings = [];
    $pagesSeen = 0;
    $docs = ['danger en' => $dDoc];
    foreach (['de', 'es'] as $lang) {
        $docs["danger {$lang}"] = $render(SdsFixture::danger(SdsFixture::localise(SdsFixture::base(), $lang)));
    }
    foreach (['en', 'fr'] as $lang) {
        $docs["stress {$lang}"] = $render(SdsFixture::stress(SdsFixture::localise(SdsFixture::base(), $lang)));
    }
    foreach ($docs as $name => $doc) {
        for ($p = 1; $p < $doc->pageCount(); $p++) {
            $pagesSeen++;
            [, $ph] = $doc->pageSize($p);
            $body = array_values(array_filter($doc->lines($p), static fn(array $l): bool => $l['y'] < $ph - 17));   // footer excluded
            $last = end($body);
            if ($last === false || array_filter($doc->images($p), static fn(array $i): bool => $i['y'] > $last['y']) !== []) {
                continue;   // a picture row below the last line
            }
            $what = str_ends_with($last['text'], ':') ? 'heading/label' : ($filledAt($doc, $p, $last, $navy) ? 'section bar' : ($filledAt($doc, $p, $last, $grey) ? 'table header' : null));
            if ($what !== null) {
                $endings[] = "{$name} p{$p} ends with a {$what}: {$last['text']}";
            }
        }
    }
    check($pagesSeen >= 20 && $endings === [], "TCPDF 7: no page ends with a heading, label, section bar or table header (danger en/de/es, stress en/fr: {$pagesSeen} page breaks)", $endings);
} else {
    skip('no page ends with a heading, section bar or table header', 'TCPDF 7 only: keepWithNext() leaves TCPDF 6 output unchanged (its known gaps: Section 8 bar + header, Section 15 "Listed chemicals:")');
}

// ---------------------------------------------------------------------
echo "\nd. Section 8: a wrapped type / unit under a one-line chemical name prints in full\n";
foreach ([
    'type ACGIH TLV-STEL'   => [2, ['limit_type' => 'ACGIH TLV-STEL', 'units' => 'ppm'], 'ACGIH TLV-STEL', 'TLV-STEL'],
    'units (inhalable ...)' => [4, ['limit_type' => 'TWA', 'units' => 'mg/m3 (inhalable fraction)'], 'mg/m3 (inhalable fraction)', 'fraction)'],
] as $what => [$col, $row, $expect, $tail]) {
    $pdf = $newPage();
    $method('renderSection8')->invoke($svc, $pdf, ['exposure_limits' => [
        ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'value' => '20', 'concentration_range' => '1 - 5%', 'notes' => ''] + $row,
    ]]);
    $doc  = PdfText::fromString($pdf->Output('', 'S'));
    $rows = $tableRows($doc, 1, $s8Widths);
    $cell = $rows[1]['cells'][$col] ?? null;
    $nameRuns = $cell === null ? [] : $doc->runsInBox(1, 37.0, $cell['y'], 79.0, $cell['y'] + $cell['h'] + 10);
    $colRuns  = $cell === null ? [] : $doc->runsInBox(1, $cell['x'], $cell['y'], $cell['x'] + $cell['w'], $cell['y'] + $cell['h'] + 10);
    $in = $cell !== null && $colRuns !== [];
    foreach ($colRuns as $r) {
        $in = $in && $insideRect($r, $cell);
    }
    check(count($nameRuns) === 1 && count($colRuns) >= 2 && $joined($colRuns) === $expect && str_contains($joined($colRuns), $tail) && $in,
        "{$what}: wraps under the one-line name 'Toluene' and prints in full ('{$tail}' present) inside the row", ['cell' => $cell, 'name lines' => count($nameRuns), 'printed' => array_map(static fn(array $r): array => [round($r['y'], 2), $r['text']], $colRuns)]);
}

// ---------------------------------------------------------------------
echo "\ne. GHS labels (legacy big / small sheets)\n";
PictogramHelper::useUploadDir(null);   // the labels with the real uploads, if any
$specs = [   // LabelPDFService::LABELS + renderLabel() padding and pictogram size
    'small' => ['w' => 63.5, 'h' => 39.6875, 'cols' => 3, 'rows' => 6, 'ml' => 9.525, 'mt' => 12.7, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.0, 'picto' => 5.0],
    'big'   => ['w' => 95.25, 'h' => 61.9125, 'cols' => 2, 'rows' => 4, 'ml' => 11.1125, 'mt' => 11.1125, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.5, 'picto' => 7.0],
];
// Statement sizes on both engines (TCPDF 7 before the fix: 4 pt and
// 4.17-5.01 pt). The small Danger label's P-statements were shrunk to
// 5.375 pt to fit, by TCPDF 6 too, until the owner's 6 pt minimum
// (2026-12-15). Since then one statement area holds both, headings
// inline, laid out by the label service on both engines alike.
$variants = [
    'small'        => ['small', $base,   'LOT-24-0001', '5 gal (18.9 L)', 6.0],
    'small danger' => ['small', $danger, 'LOT-24-0002', '1 kg',           6.0],
    'big'          => ['big',   $base,   'LOT-24-0001', '5 gal (18.9 L)', 6.0],
    'big danger'   => ['big',   $danger, 'LOT-24-0002', '1 kg',           6.0],
];
$fg = ['product_code' => 'TEST-001', 'description' => 'Smoke Test Ink', 'id' => 1];
$redAndBlack = static function (?string $png): bool {
    $im = $png === null ? false : @imagecreatefromstring($png);
    if ($im === false) {
        return false;
    }
    $red = $dark = $seen = 0;
    $w = imagesx($im);
    $h = imagesy($im);
    $step = max(1, intdiv(max($w, $h), 120));   // about 120 x 120 samples
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $seen++;
            $c = imagecolorat($im, $x, $y);
            [$r, $g, $b] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
            $red  += (int) ($r > 180 && $g < 80 && $b < 80);
            $dark += (int) ($r < 90 && $g < 90 && $b < 90);
        }
    }
    // The red diamond border and the black symbol of a GHS pictogram.
    return $red >= 0.03 * $seen && $dark >= 0.01 * $seen;
};
// RGB of an image (GD-readable bytes) shrunk to 16 x 16 on white.
$thumb = static function (string $data): ?array {
    $im = @imagecreatefromstring($data);
    if ($im === false) {
        return null;
    }
    $t = imagecreatetruecolor(16, 16);
    imagefill($t, 0, 0, (int) imagecolorallocate($t, 255, 255, 255));
    imagecopyresampled($t, $im, 0, 0, 0, 0, 16, 16, imagesx($im), imagesy($im));
    $v = [];
    for ($y = 0; $y < 16; $y++) {
        for ($x = 0; $x < 16; $x++) {
            $c = imagecolorat($t, $x, $y);
            array_push($v, ($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF);
        }
    }
    return $v;
};
/**
 * Whether the image object $png (PdfText::imagePng()) printed as pictogram
 * $code: the upload the labels print for it when one is on
 * /admin/pictograms (PictogramHelper::pdfImage(); the same picture, within
 * the resampling: mean difference under 16 of 255 at 16 x 16, and not
 * blank), else the default GHS pictogram (red border, black symbol; also
 * for an upload pdfImage() cannot print, too large or damaged, for which it
 * gives the default and logs why). An upload is never taken for a GHS
 * pictogram: it may be any picture.
 */
$printsAs = static function (?string $png, string $code) use ($redAndBlack, $thumb): bool {
    $src = PictogramHelper::pdfImage($code);
    if (!PictogramHelper::hasCustomUpload($code) || (!str_starts_with($src, '@') && $src !== PictogramHelper::getPngPath($code))) {
        return $redAndBlack($png);
    }
    $want = $thumb(str_starts_with($src, '@') ? substr($src, 1) : (string) @file_get_contents($src));
    $got = $png === null ? null : $thumb($png);
    if ($want === null || $got === null || min($got) > 235) {
        return false;
    }
    $diff = 0;
    foreach ($got as $i => $v) {
        $diff += abs($v - $want[$i]);
    }
    return $diff / count($got) < 16;
};
/**
 * The pictograms printed of $codes on placements $row (one label's images
 * in drawing order, one per code that has an image): the number of
 * placements whose image prints as their code ($printsAs).
 * Counted per placement, not per image object: codes with the same upload
 * (the same picture uploaded twice) share one image object, and each of
 * them prints.
 *
 * @param list<array{obj:int}> $row
 */
$printedCount = static function (PdfText $doc, array $row, array $codes) use ($printsAs): int {
    $codes = array_values(array_filter($codes, static fn(string $c): bool => PictogramHelper::pdfImage($c) !== ''));
    $seen = [];
    $n = 0;
    foreach ($row as $i => $im) {
        $code = $codes[$i] ?? '';
        if ($code !== '') {
            $n += (int) ($seen[$im['obj'] . '|' . $code] ??= $printsAs($doc->imagePng($im['obj']), $code));
        }
    }
    return $n;
};
/**
 * The number of image objects $codes print with: one per different image
 * (PictogramHelper::pdfImage()); codes with the same upload share one.
 */
$imageCount = static fn(array $codes): int => count(array_unique(array_filter(array_map(
    static fn(string $c): string => PictogramHelper::pdfImage($c),
    $codes
), static fn(string $src): bool => $src !== '')));
foreach ($variants as $name => [$size, $data, $lot, $net, $sizeExpect]) {
    $s     = $specs[$size];
    $qty   = $s['cols'] * $s['rows'];
    $bytes = (new LabelPDFService())->generate($data, $fg, $lot, $size, $qty, $net);
    $doc   = PdfText::fromString($bytes);
    $pictos = count($data['sections'][2]['pictograms']);
    $areaSizes = $allSizes = [];
    $outside = [];
    $placed  = [];
    $complete = 0;
    for ($k = 0; $k < $qty; $k++) {
        $lx = $s['ml'] + ($k % $s['cols']) * ($s['w'] + $s['hs']);
        $ly = $s['mt'] + intdiv($k, $s['cols']) * ($s['h'] + $s['vs']);
        $ix1 = $lx + $s['pad'];
        $ix2 = $lx + $s['w'] - $s['pad'];
        $runs = $doc->runsInBox(1, $lx, $ly, $lx + $s['w'], $ly + $s['h']);
        $hHead = array_values(array_filter($runs, static fn(array $r): bool => trim($r['text']) === 'Hazard Statements:'))[0] ?? null;
        $pHead = array_values(array_filter($runs, static fn(array $r): bool => trim($r['text']) === 'Precautionary Statements:'))[0] ?? null;
        $supplier = array_values(array_filter($runs, static fn(array $r): bool => str_starts_with(trim($r['text']), 'Test Co |')))[0] ?? null;
        $divider = null;
        foreach ($doc->segments(1) as $sg) {
            if ($supplier !== null && $hHead !== null && abs($sg['y1'] - $sg['y2']) < 0.01 && $sg['y1'] > $hHead['y'] && $sg['y1'] < $supplier['y'] && $sg['x1'] >= $lx && $sg['x2'] <= $lx + $s['w']) {
                $divider = $sg['y1'];
            }
        }
        if ($hHead === null || $pHead === null || $supplier === null || $divider === null) {
            continue;
        }
        $complete++;
        foreach ($runs as $r) {
            $allSizes[] = $r['size'];
            if ($r === $supplier || $r['y'] < $hHead['y'] - 0.01) {
                continue;
            }
            // The statement area: headings and statements at one size,
            // inside the inner box, from the first line down to the
            // supplier divider.
            $areaSizes[] = round($r['size'], 3);
            if ($r['x'] < $ix1 - 0.05 || $r['x2'] > $ix2 + 0.05 || $top($r) < $top($hHead) - 0.01 || $bottom($r) > $divider + 0.02) {
                $outside[] = sprintf('label %d: %s @ y=%.2f x=%.2f-%.2f', $k + 1, $r['text'], $r['y'], $r['x'], $r['x2']);
            }
        }
        foreach ($doc->images(1) as $im) {
            if ($im['x'] >= $lx && $im['x'] + $im['w'] <= $lx + $s['w'] + 0.01 && $im['y'] >= $ly && $im['y'] + $im['h'] <= $ly + $s['h'] + 0.01) {
                $placed[$k][] = $im;
            }
        }
    }
    check($complete === $qty, "{$name}: {$qty} labels, each with the statement area (both headings) and supplier line", $complete);
    $areaSizes = array_values(array_unique($areaSizes));
    check(count($areaSizes) === 1 && abs($areaSizes[0] - $sizeExpect) < 0.001,
        "{$name}: statements and headings at the same size on both engines ({$sizeExpect} pt)", $areaSizes);
    check($allSizes !== [] && min($allSizes) > 4.0 + 0.001, "{$name}: no text at or below TCPDF 7's 4 pt fitcell floor", $allSizes === [] ? null : min($allSizes));
    check($outside === [], "{$name}: every statement line inside the area (inner width, from its first line to the supplier divider)", array_slice($outside, 0, 5));
    // Pictograms: one image object per pictogram, every placement at the
    // printed size and resampled to no more than 300 dpi (TCPDF 7 before the
    // fix embedded the 800 x 800 px sources with alpha masks: 270 KB).
    $objects = array_filter($doc->imageObjects(), static fn(array $o): bool => !$o['isMask']);
    $maxPx = (int) round($s['picto'] * 300 / 25.4) + 1;
    $perLabel = array_map('count', $placed);
    $dpiOk = $placed !== [];
    foreach ($placed as $ims) {
        foreach ($ims as $im) {
            $dpiOk = $dpiOk && abs($im['w'] - $s['picto']) < 0.01 && abs($im['h'] - $s['picto']) < 0.01 && $im['pw'] <= $maxPx && $im['ph'] <= $maxPx && isset($objects[$im['obj']]);
        }
    }
    $images = $imageCount($data['sections'][2]['pictograms']);
    check(count($perLabel) === $qty && array_unique($perLabel) === [$pictos] && count($objects) === $images,
        "{$name}: {$pictos} pictograms on every label, each embedded once ({$images} image objects)", ['per label' => array_unique($perLabel), 'objects' => count($objects)]);
    check($dpiOk, "{$name}: pictograms {$s['picto']} mm at <= 300 dpi (<= {$maxPx} px)", array_map(static fn(array $o): string => "{$o['pw']}x{$o['ph']}", $objects));
    check(strlen($bytes) < 60000, "{$name}: label sheet under 60 KB", strlen($bytes));
    $printed = $printedCount($doc, $placed[0] ?? [], $data['sections'][2]['pictograms']);
    check($printed === $pictos, "{$name}: the {$pictos} pictograms print (each image the default pictogram, red border and black symbol, or the upload)", $printed);
}
PictogramHelper::useUploadDir($noUploads);

// ---------------------------------------------------------------------
echo "\nf. Reports\n";
$rep = new ReportPDFService();
$hap = [];
$sara = [];
for ($i = 1; $i <= 14; $i++) {
    $hap["108-88-{$i}"] = ['name' => "HAP chemical {$i} with a long name for truncation tests", 'lbs' => 12.345 * $i];
    $sara["7439-92-{$i}"] = ['name' => "SARA chemical {$i}", 'lbs' => 3.21 * $i];
}
$lines = [];
for ($i = 1; $i <= 60; $i++) {
    $lines[] = ['date_shipped' => sprintf('2026-11-%02d', ($i % 28) + 1), 'item_code' => "R10{$i}-84", 'description' => "Process ink number {$i} with a long description that is truncated",
                'qty_shipped' => 100.5 * $i, 'voc_wt_pct' => $i % 5 ? 4.25 : null, 'hap_wt_pct' => $i % 4 ? 1.5 : null, 'voc_lbs' => $i % 5 ? 4.27 * $i : null, 'hap_lbs' => $i % 4 ? 1.51 * $i : null];
}
// Every 6th description wraps: the harness one (2 lines) and two that the
// TCPDF 7 facade's getStringHeight() estimates at 2 lines but word wrapping
// puts on 3 (the rows that printed over the next one).
$longDescs = [
    'Ink with a much longer description that wraps in the detail table cell',
    'Magenta ink with a much longer description that wraps across three lines of the detail table cell easily',
    'Ink with a much longer description: dipropylene-glycol-diacrylate/trimethylolpropane-triacrylate blend',
];
$detail = [];
for ($i = 1; $i <= 40; $i++) {
    $detail[] = ['code' => "R20{$i}", 'desc' => $i % 6 ? "Ink {$i}" : $longDescs[intdiv($i, 6) % 3],
                 'lbs' => 55.5 * $i, 'voc_pct' => 3.3, 'hap_pct' => 1.1, 'voc_lbs' => 1.83 * $i, 'hap_lbs' => 0.61 * $i];
}
$p65rows = [];
for ($i = 1; $i <= 45; $i++) {
    $p65rows[] = ['item_code' => "R30{$i}-1G", 'description' => "Prop 65 ink {$i}", 'qty_shipped' => 12.5 * $i, 'chem_name' => $i % 2 ? 'Toluene' : 'Carbon black (airborne, unbound particles of respirable size)',
                  'cas' => $i % 2 ? '108-88-3' : '1333-86-4', 'toxicity' => $i % 2 ? 'Developmental' : 'Cancer', 'pct_display' => '1 - 5%'];
}
$reports = [
    'regulatory' => $rep->generate(['customer_value' => 'Acme Packaging Co.', 'customer_field' => 'name', 'date_from' => '2026-01-01', 'date_to' => '2026-11-30',
        'lines' => $lines, 'total_shipped_lbs' => 123456.78, 'total_voc_lbs' => 4321.5, 'total_hap_lbs' => 987.25, 'hap_breakdown' => $hap, 'sara_breakdown' => $sara], 'Report disclaimer text.'),
    'ross' => $rep->generateRoss(['date_from' => '2026-01-01', 'date_to' => '2026-11-30', 'total_lbs' => 2220.0, 'voc_lbs' => 73.26, 'hap_lbs' => 24.42,
        'mixing_ops' => 2, 'mixing_factor' => 0.0015, 'milling_ops' => 1, 'milling_factor' => 0.002, 'factor' => 0.005, 'voc_emissions' => 0.37, 'hap_emissions' => 0.12,
        'detail' => $detail, 'missing' => ['R999' => 'No formula found', 'R998' => 'No VOC data']], 'Ross disclaimer.'),
    'prop65' => $rep->generateProp65(['customer_value' => 'Acme Packaging Co.', 'date_from' => '2026-01-01', 'date_to' => '2026-11-30', 'rows' => $p65rows,
        'chem_summary' => ['108-88-3' => ['name' => 'Toluene', 'toxicity' => 'Developmental', 'items' => ['a', 'b']], '1333-86-4' => ['name' => 'Carbon black', 'toxicity' => 'Cancer', 'items' => ['c']]],
        'unevaluated' => ['R777' => 'No formula']], 'Prop 65 disclaimer.'),
];
$repDocs = [];
foreach ($reports as $name => $bytes) {
    $doc = $repDocs[$name] = PdfText::fromString($bytes);
    $n = $doc->pageCount();
    $footers = [];
    for ($p = 1; $p <= $n; $p++) {
        [, $ph] = $doc->pageSize($p);
        $foot = array_values(array_filter($doc->lines($p), static fn(array $l): bool => $l['y'] > $ph - 16 && preg_match('/\d+ \/ \d+$/', $l['text']) === 1));
        $footers[$p] = $foot === [] ? null : $foot[0]['text'];
    }
    $expected = array_combine(range(1, $n), array_map(static fn(int $p): string => "{$p} / {$n}", range(1, $n)));
    check($n >= 2 && $footers === $expected, "{$name} report: footer page numbers read '1 / {$n}' ... (no 'page' word)", $footers);
}
// Ross consumption detail: description column 58 mm wide (ReportPDFService::generateRoss() $dw[1]).
$doc = $repDocs['ross'];
$noSpace = static fn(string $t): string => str_replace(' ', '', $t);
$wrapped = 0;
$threeLines = 0;
$problems = [];
for ($p = 1; $p <= $doc->pageCount(); $p++) {
    $cells = [];
    foreach ($doc->borders($p) as $r) {
        $isHeader = array_filter($doc->runsInBox($p, $r['x'], $r['y'], $r['x'] + $r['w'], $r['y'] + $r['h']), static fn(array $t): bool => trim($t['text']) === 'Description') !== [];
        if (abs($r['w'] - 58) < 0.05 && !$isHeader) {   // body rows of the description column
            $cells[sprintf('%.2f', $r['y'])] = $r;
        }
    }
    ksort($cells, SORT_NUMERIC);
    $cells = array_values($cells);
    // Borders: TCPDF 6's MultiCell() draws a wrapped cell's border 0.2 mm
    // below the row height it was given (6.37 for 6.17 mm), over the next
    // row's top border; anything more is a row printed over the next one.
    for ($i = 1; $i < count($cells); $i++) {
        if ($cells[$i - 1]['y'] + $cells[$i - 1]['h'] > $cells[$i]['y'] + 0.25) {
            $problems[] = sprintf('p%d row at y=%.2f (%.2f mm) runs %.2f mm into the next row', $p, $cells[$i - 1]['y'], $cells[$i - 1]['h'], $cells[$i - 1]['y'] + $cells[$i - 1]['h'] - $cells[$i]['y']);
        }
    }
    foreach ($cells as $ci => $c) {
        $nextTop = isset($cells[$ci + 1]) ? $cells[$ci + 1]['y'] : INF;
        $inCol  = $doc->runsInBox($p, $c['x'], $c['y'] - 10, $c['x'] + $c['w'], $c['y'] + $c['h'] + 10);
        $inCell = array_values(array_filter($inCol, static fn(array $r): bool => $r['y'] > $c['y'] && $r['y'] < $c['y'] + $c['h']));
        $text = $joined($inCell);
        if (!str_contains($text, 'much longer description')) {
            continue;
        }
        $wrapped++;
        $threeLines += (int) (count($inCell) === 3);
        if (count($inCell) < 2 || !in_array($noSpace($text), array_map($noSpace, $longDescs), true)) {
            $problems[] = sprintf('p%d y=%.2f: %s', $p, $c['y'], $text);
        }
        foreach ($inCell as $r) {
            if (!$insideRect($r, $c) || $bottom($r) > $nextTop + 0.05) {
                $problems[] = sprintf('p%d "%s" outside its row or over the next (y=%.2f, row %.2f-%.2f, next %.2f)', $p, $r['text'], $r['y'], $c['y'], $c['y'] + $c['h'], $nextTop);
            }
        }
    }
}
check($wrapped === 6 && $threeLines === 4 && $problems === [], "ross report: the {$wrapped} wrapped descriptions ({$threeLines} on 3 lines) print whole inside their rows, not over the next row", array_slice($problems, 0, 6));

// ---------------------------------------------------------------------
echo "\ng. Fonts and files from another working directory\n";
if ($tcpdf7) {
    check(defined('K_PATH_FONTS') && realpath((string) K_PATH_FONTS) === realpath($basePath . '/resources/fonts/tcpdf'), 'K_PATH_FONTS is resources/fonts/tcpdf', defined('K_PATH_FONTS') ? K_PATH_FONTS : null);
    check(is_file(K_PATH_FONTS . 'core/helvetica.json') && is_file(K_PATH_FONTS . 'core/helveticab.json'), 'the core font metrics are there (helvetica, helveticab)');
} else {
    skip('K_PATH_FONTS is resources/fonts/tcpdf', 'TCPDF 7 only: TCPDF 6 uses its own fonts folder');
}
$cwd = (string) getcwd();
$tmp = is_dir('/tmp') ? '/tmp' : sys_get_temp_dir();
$sdsBytes = $lblBytes = '';
$renderCwd = '';
$renderWarnings = [];
set_error_handler(static function (int $no, string $msg) use (&$renderWarnings): bool {
    $renderWarnings[] = $msg;
    return true;
});
try {
    chdir($tmp);
    $renderCwd = (string) getcwd();
    $sdsBytes = (new PDFService())->generateString($danger);
    $lblBytes = (new LabelPDFService())->generate($danger, $fg, 'LOT-24-0002', 'small', 3, '1 kg');
} catch (\Throwable $e) {
    check(false, "render with the working directory {$tmp} threw " . get_class($e) . ': ' . $e->getMessage());
} finally {
    chdir($cwd);
    restore_error_handler();
}
check($renderWarnings === [], 'the SDS and the label render without a PHP warning (libpng, GD, TCPDF)', array_slice($renderWarnings, 0, 3));
check(realpath($renderCwd) === realpath($tmp) && realpath($tmp) !== realpath($basePath . '/public'), "rendered with {$tmp} as the working directory", $renderCwd);
if ($sdsBytes !== '' && $lblBytes !== '') {
    $sDoc = PdfText::fromString($sdsBytes);
    $fonts = array_unique(array_column($sDoc->runs(), 'font'));
    sort($fonts);
    check(str_contains($sDoc->text(1), 'SAFETY DATA SHEET') && str_contains($sDoc->text(1), 'Hand Protection:') && $fonts === ['Helvetica', 'Helvetica-Bold', 'Helvetica-Oblique'],
        'SDS text set in the core Helvetica fonts', $fonts);
    // Section 2 pictogram row: six 14 mm images on one line of page 1, each
    // the default pictogram (no uploads read here); one missing is a row of
    // five.
    $row = array_values(array_filter($sDoc->images(1), static fn(array $i): bool => abs($i['w'] - 14) < 0.01 && abs($i['h'] - 14) < 0.01));
    $printed = 0;
    foreach (array_unique(array_column($row, 'obj')) as $num) {
        $printed += (int) $redAndBlack($sDoc->imagePng($num));
    }
    check(count($row) === 6 && count(array_unique(array_map(static fn(array $i): string => sprintf('%.2f', $i['y']), $row))) === 1 && $printed === 6,
        'SDS: the six Section 2 pictograms print (files under public/, K_ALLOWED_PATHS)', ['placed' => count($row), 'printed' => $printed]);
    $lDoc = PdfText::fromString($lblBytes);
    $lImgs = $lDoc->images(1);
    check(count($lImgs) === 18 && str_contains($lDoc->text(), 'Hazard Statements:'), 'label sheet: 3 labels x 6 pictograms and the statements print', count($lImgs));
}

echo "\n{$checks} checks, {$failures} failures" . ($skips > 0 ? ", {$skips} skipped (TCPDF 7 only)" : '') . "\n";
exit($failures === 0 ? 0 : 1);
