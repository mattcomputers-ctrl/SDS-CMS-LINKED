#!/usr/bin/env php
<?php
/**
 * Section title bars print the whole title (owner, 2026-12-15: "Fix cut-off
 * German Section 8 SDS heading"). The German Section 8 bar, "ABSCHNITT 8:
 * BEGRENZUNG UND ÜBERWACHUNG DER EXPOSITION / PERSÖNLICHE
 * SCHUTZAUSRÜSTUNG", is 207 mm at 11 pt in a 184 mm bar and printed
 * "...PERSÖNLICHE SCHUTZAU". PDFService::titleBar() sets a too-wide title
 * smaller until it fits on the line (down to 8 pt) and wraps only beyond
 * that; a title that fits prints at 11 pt as before. Runs on TCPDF 6 and 7.
 *
 * Run: php tests/Services/SectionTitleBarTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);
require_once $basePath . '/vendor/autoload.php';

use SDS\Core\App;
use SDS\Services\PDFService;
use SDS\Services\SDSDocumentStrings;
use SDS\Services\SDSTcpdf;
use SDS\Services\TranslationService;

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
        echo '       got: ' . (is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE)) . "\n";
    }
}

$ref = new ReflectionClass(App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);

$svc = new PDFService();
$call = static function (string $method, ...$args) use ($svc) {
    $m = new ReflectionMethod(PDFService::class, $method);
    $m->setAccessible(true);
    return $m->invoke($svc, ...$args);
};
// A page set up like PDFService::buildPdf(): Letter, 15 mm side margins.
$page = static function (): SDSTcpdf {
    $pdf = new SDSTcpdf('P', 'mm', 'LETTER', true, 'UTF-8');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 20);
    $pdf->AddPage();
    return $pdf;
};
$barText = static function (string $lang, int $n): string {
    $prefix = SDSDocumentStrings::resolve(SDSDocumentStrings::forLanguage([], $lang), 'section_prefix');
    return mb_strtoupper($prefix, 'UTF-8') . " {$n}: " . mb_strtoupper((new TranslationService($lang))->get("section{$n}.title"), 'UTF-8');
};

echo "a. Every translated section title fits its bar\n";
$pdf = $page();
$avail = $call('titleBarWidth', $pdf) - 2.0; // 1 mm cell padding each side
check(abs($avail - 183.9) < 0.2, 'bar text width on Letter with 15 mm margins is about 184 mm', $avail);
$de8 = $barText('de', 8);
check(str_ends_with($de8, 'PERSÖNLICHE SCHUTZAUSRÜSTUNG'), 'German Section 8 title is the long one', $de8);
[$size, $wraps] = $call('titleBarFit', $pdf, $de8, 11.0);
$pdf->SetFont('helvetica', 'B', 11);
$at11 = $pdf->GetStringWidth($de8);
$pdf->SetFont('helvetica', 'B', $size);
check($at11 > $avail, 'German Section 8 is wider than the bar at 11 pt (the bug)', round($at11, 1));
check(!$wraps && $size < 11.0 && $size >= 9.5 && $pdf->GetStringWidth($de8) <= $avail, 'German Section 8 is set smaller (about 9.7 pt) and fits on one line', [$size, round($pdf->GetStringWidth($de8), 1)]);
$tooWide = [];
foreach (['en', 'es', 'fr', 'de'] as $lang) {
    for ($n = 1; $n <= 16; $n++) {
        $t = $barText($lang, $n);
        [$sz, $wr] = $call('titleBarFit', $pdf, $t, 11.0);
        $pdf->SetFont('helvetica', 'B', $sz);
        if ($wr || $pdf->GetStringWidth($t) > $avail) {
            $tooWide[] = "{$lang} {$n}";
        }
        if (!($lang === 'de' && $n === 8) && $sz !== 11.0) {
            $tooWide[] = "{$lang} {$n} not at 11 pt";
        }
    }
}
check($tooWide === [], 'all 64 section titles (EN/ES/FR/DE) print in full on one line; only German Section 8 is smaller', $tooWide);
$disc = (new TranslationService('de'))->all()['labels']['disclaimer'] ?? 'HAFTUNGSAUSSCHLUSS';
[$dsz, $dwr] = $call('titleBarFit', $pdf, (string) $disc, 10.0);
check($dsz === 10.0 && !$dwr, 'disclaimer bar unchanged at 10 pt', [$dsz, $dwr]);

echo "\nb. Rendering\n";
foreach ([['German Section 8', $de8, false], ['an extreme title', str_repeat('SEHR LANGER ABSCHNITTSTITEL ', 12), true]] as [$what, $text, $expectWrap]) {
    $pdf = $page();
    $y0 = $pdf->GetY();
    try {
        $call('titleBar', $pdf, $text, 11.0);
        $h = $pdf->GetY() - $y0;
        $bytes = $pdf->Output('', 'S');
        $expected = $call('titleBarHeight', $page(), $text, 11.0);
        if ($expectWrap) {
            check($h > 7.5 && abs($h - $expected) < 0.6, "{$what}: wraps at 8 pt into a taller bar, as titleBarHeight() predicts", [round($h, 2), round($expected, 2)]);
        } else {
            check(abs($h - 7.0) < 0.01 && $expected === 7.0, "{$what}: one 7 mm bar", round($h, 2));
        }
        check(str_starts_with($bytes, '%PDF'), "{$what}: renders");
    } catch (\Throwable $e) {
        check(false, "{$what}: renders", get_class($e) . ': ' . $e->getMessage());
    }
}

echo "\nc. Source\n";
$src = (string) file_get_contents($basePath . '/src/Services/PDFService.php');
check(substr_count($src, '$this->titleBar($pdf, $barText,') === 2 && !str_contains($src, "Cell(0, 7, mb_strtoupper(\$sectionPrefix"), 'section bars and the disclaimer bar go through titleBar()');
check(str_contains($src, "SetFont('helvetica', 'B', \$size, '', 'default', false)"), 'measuring sets fonts without output (TCPDF 6 content unchanged)');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
