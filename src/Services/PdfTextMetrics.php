<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * PdfTextMetrics — wrapped-text measurement that matches what TCPDF draws,
 * on TCPDF 6 and on TCPDF 7 (2026-12-15).
 *
 * TCPDF 7 (tecnickcom/tcpdf 7.x) is a compatibility facade over tc-lib-pdf.
 * Its getStringHeight() / getNumLines() are only an estimate (ceil(text
 * width / cell width), vendor/tecnickcom/tcpdf/MAPPING.md) that ignores word
 * wrapping, so they under-count: a chemical name that needs 4 lines in the
 * 75 mm Section 3 column at 8 pt measures 3. Table rows sized from that
 * estimate overflow their borders and print over the next row, and
 * keep-together checks pass for blocks that do not fit.
 *
 * - TCPDF 6: the native getStringHeight(), exactly as before, so the
 *   output does not change while production still runs TCPDF 6.
 * - TCPDF 7: the measurement TCPDF 7's own MultiCell() makes before it
 *   draws (a dry run of the engine text cell, tcpdf.php MultiCell()), so the
 *   height is the one MultiCell() will use for the same text, width, font
 *   and border. The facade keeps that code protected; a closure bound to
 *   the TCPDF class calls it. If a later 7.x renames those methods, or the
 *   dry run throws (a changed signature), a greedy word wrap with
 *   GetStringWidth() takes over (close, not exact) and the error is logged.
 *
 * Wrap points can still differ between the versions for hyphenated words:
 * both break only after a hyphen with a letter on each side, but TCPDF 6
 * lets a line that ends in such a hyphen overhang the cell padding and
 * TCPDF 7 does not, so on TCPDF 7 a hyphenated chemical name occasionally
 * moves to the next line and its cell takes one line more. Each version
 * measures its own wrapping, so nothing overflows (review 2026-12-15).
 */
final class PdfTextMetrics
{
    /**
     * A line break opportunity after a hyphen, as tc-lib-pdf finds them
     * (Text::HYPHEN_BREAK_ORD, isHyphenBreak()): hyphen-minus, Armenian
     * hyphen, hyphen, figure dash or en dash, after a letter (combining
     * marks skipped) and before a letter. The break is after the hyphen.
     */
    private const HYPHEN_BREAK = '\p{L}\p{M}*[\x{2D}\x{58A}\x{2010}\x{2012}\x{2013}](?=\p{L})';

    private static ?bool $tcpdf7 = null;

    /** @var (\Closure(\TCPDF, float, string, int): float)|false|null */
    private static \Closure|false|null $engineMeasure = null;

    /**
     * True when \TCPDF is the TCPDF 7 facade (tc-lib-pdf installed), the same
     * test as the TCPDF 7 settings in src/Helpers/functions.php.
     */
    public static function isTcpdf7(): bool
    {
        return self::$tcpdf7 ??= class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled('tecnickcom/tc-lib-pdf');
    }

    /**
     * Height (user units) of $txt in a MultiCell() of width $w (0 = to the
     * right margin from the current X) at the current font, top and bottom
     * cell padding included. $border is the MultiCell() border the text will
     * be drawn with: TCPDF 7 reserves half the line width inside a bordered
     * cell. TCPDF 6 measures as before (getStringHeight($w, $txt), no border).
     */
    public static function stringHeight(\TCPDF $pdf, float $w, string $txt, int $border = 0): float
    {
        if (!self::isTcpdf7()) {
            return (float) $pdf->getStringHeight($w, $txt);
        }
        if ($txt === '') {
            // TCPDF 7's MultiCell() draws nothing for ''; one line, as TCPDF 6.
            return (float) $pdf->getStringHeight($w, $txt);
        }
        $measure = self::engineMeasure();
        // Text that is not UTF-8 is not an engine problem: TCPDF 7 rejects it
        // (its MultiCell() throws as well), so it is not measured by the
        // engine, which stays on for the rest of the run.
        if ($measure !== false && mb_check_encoding($txt, 'UTF-8')) {
            try {
                return $measure($pdf, $w, $txt, $border);
            } catch (\Throwable $e) {
                // The protected facade / engine API changed in a way
                // method_exists() cannot see (a signature or return shape):
                // estimate from here on rather than fail every PDF, and say
                // so once (engineMeasure is false after this).
                self::$engineMeasure = false;
                error_log('PdfTextMetrics: TCPDF 7 text measurement failed, using the estimate from now on: '
                    . get_class($e) . ': ' . $e->getMessage());
            }
        }
        return self::wrapEstimate($pdf, $w, $txt, $border);
    }

    /**
     * Split $txt so the first part fits a MultiCell() of width $w no taller
     * than $maxH and the rest can continue on the next page, as TCPDF 6's
     * MultiCell() flows a text line by line across a page break (TCPDF 7
     * moves the whole cell to the next page instead). The split is at the
     * last break opportunity that keeps the first part within $maxH: a
     * space, a line break, or after a hyphen between two letters (the first
     * part keeps the hyphen), as the engine wraps. A text that starts with a
     * line break gets that blank line as its first part (' '), as TCPDF 6
     * writes it. A word wider than the cell (a URL, a CAS list without
     * spaces) is split between characters, as both versions break such a
     * word, when no break fits but a line does or when it is the word after
     * the last break that fits; so a label is never left alone at the foot
     * of a page (labelValue()) and the room left is used.
     * Returns [$txt, ''] when it all fits and ['', $txt] when not even one
     * line does.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitToFit(\TCPDF $pdf, float $w, string $txt, float $maxH): array
    {
        $fits = static fn(string $part): bool => $part !== '' && self::stringHeight($pdf, $w, $part) <= $maxH + 0.0001;
        if ($fits($txt)) {
            return [$txt, ''];
        }
        // Break opportunities in text order: [first part, rest, byte offset
        // of the rest, byte offset where the word before the break ends].
        $splits = [];
        preg_match_all('/[ \n]|' . self::HYPHEN_BREAK . '/u', $txt, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] ?? [] as [$match, $at]) {
            if ($match === ' ' || $match === "\n") {
                $head = rtrim(substr($txt, 0, $at), ' ');
                if ($head === '') {
                    if ($match === ' ') {
                        continue;   // leading spaces: nothing to put on this page
                    }
                    $head = ' ';    // leading line break: a blank first line
                }
                $splits[] = [$head, substr($txt, $at + 1), $at + 1, $at];
            } else {
                $end = $at + strlen($match);   // just after the hyphen
                $splits[] = [substr($txt, 0, $end), substr($txt, $end), $end, $end];
            }
        }
        // Greedy wrapping: a longer prefix never needs fewer lines, so binary
        // search the last break whose first part still fits.
        $lo = 0;
        $hi = count($splits) - 1;
        $best = -1;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($fits($splits[$mid][0])) {
                $best = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        // The word after it (the whole text up to the first break when none
        // fits), broken between characters when it is wider than the cell.
        $from = $best >= 0 ? $splits[$best][2] : 0;
        $to   = $splits[$best + 1][3] ?? strlen($txt);
        $word = substr($txt, $from, $to - $from);
        if ($best >= 0 && $pdf->GetStringWidth($word) <= self::innerWidth($pdf, $w)) {
            return [$splits[$best][0], $splits[$best][1]];
        }
        $lo = 1;
        $hi = mb_strlen($word, 'UTF-8') - 1;
        $chars = 0;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($fits(substr($txt, 0, $from) . mb_substr($word, 0, $mid, 'UTF-8'))) {
                $chars = $mid;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($chars > 0) {
            $head = substr($txt, 0, $from) . mb_substr($word, 0, $chars, 'UTF-8');
            return [$head, substr($txt, strlen($head))];
        }
        return $best >= 0 ? [$splits[$best][0], $splits[$best][1]] : ['', $txt];
    }

    /** Text width inside a MultiCell() of width $w (0 = to the right margin), cell padding excluded. */
    private static function innerWidth(\TCPDF $pdf, float $w): float
    {
        $padding = $pdf->getCellPaddings();
        $width = $w > 0 ? $w : $pdf->getPageWidth() - (float) $pdf->getMargins()['right'] - $pdf->GetX();
        return $width - (float) $padding['L'] - (float) $padding['R'];
    }

    /**
     * The TCPDF 7 facade's own MultiCell() measurement (tcpdf.php, MultiCell():
     * "Measure the natural height first"), or false when this facade version
     * does not have the protected methods it uses, or its engine (tc-lib-pdf)
     * the text cell methods.
     *
     * @return (\Closure(\TCPDF, float, string, int): float)|false
     */
    private static function engineMeasure(): \Closure|false
    {
        if (self::$engineMeasure !== null) {
            return self::$engineMeasure;
        }
        foreach (['engine', 'legacyRowPitch', 'preserveBlankLines', 'stylesFromLegacyBorder', 'getCellHeight'] as $method) {
            if (!method_exists(\TCPDF::class, $method)) {
                return self::$engineMeasure = false;
            }
        }
        foreach (['getTextCell', 'getLastCellBBox'] as $method) {
            if (!method_exists(\Com\Tecnick\Pdf\Tcpdf::class, $method)) {
                return self::$engineMeasure = false;
            }
        }
        $measure = \Closure::bind(static function (\TCPDF $pdf, float $w, string $txt, int $border): float {
            $margins = $pdf->getMargins();
            $width = $w > 0 ? $w : $pdf->getPageWidth() - (float) $margins['right'] - $pdf->GetX();
            // MultiCell() resets the row height (reseth = true) to one font line.
            $pitch = (float) $pdf->getCellHeight($pdf->getFontSize(), false);
            $row = $pdf->legacyRowPitch($pitch, true);
            $eng = $pdf->engine();
            // Dry run: nothing is added to the page (the return value is dropped).
            $eng->getTextCell(
                $pdf->preserveBlankLines($txt),
                $pdf->GetX(),
                $pdf->GetY(),
                $width,
                0,
                0,
                $row['linespace'],
                'T',
                'L',
                $row['cell'],
                $pdf->stylesFromLegacyBorder($border, false),
                0,
                0,
                0,
                0,
                false,
                true,
                false,
                false,
                false,
                false,
                false,
                false,
            );
            return (float) $eng->getLastCellBBox()['h'] + ($row['linespace'] / 2.0);
        }, null, \TCPDF::class);

        return self::$engineMeasure = $measure instanceof \Closure ? $measure : false;
    }

    /**
     * Fallback for a TCPDF 7 facade without the methods above: greedy word
     * wrap at spaces with GetStringWidth(), one font line per wrapped line.
     * A word wider than the cell starts a new line and is broken between
     * characters, as the engine does (counting it by its total width under-
     * counted by a line).
     */
    private static function wrapEstimate(\TCPDF $pdf, float $w, string $txt, int $border): float
    {
        $padding = $pdf->getCellPaddings();
        $inner = self::innerWidth($pdf, $w);
        $space = (float) $pdf->GetStringWidth(' ');
        $lines = 0;
        foreach (explode("\n", $txt) as $para) {
            $lineW = 0.0;
            $lines++;
            // Spaces at the end of a line take no room (the engine drops them).
            foreach (explode(' ', rtrim($para, ' ')) as $word) {
                $wordW = (float) $pdf->GetStringWidth($word);
                if ($lineW > 0 && $lineW + $space + $wordW > $inner) {
                    $lines++;
                    $lineW = 0.0;
                }
                if ($wordW > $inner && $inner > 0) {
                    // Wider than the cell: on a line of its own (above), then
                    // character by character.
                    foreach (mb_str_split($word, 1, 'UTF-8') as $char) {
                        $charW = (float) $pdf->GetStringWidth($char);
                        if ($lineW > 0 && $lineW + $charW > $inner) {
                            $lines++;
                            $lineW = 0.0;
                        }
                        $lineW += $charW;
                    }
                    continue;
                }
                $lineW += ($lineW > 0 ? $space : 0.0) + $wordW;
            }
        }
        // A border keeps half its line width clear of the text (top + bottom).
        $height = $lines * (float) $pdf->getCellHeight($pdf->getFontSize(), false);
        return $height + (float) $padding['T'] + (float) $padding['B'] + ($border !== 0 ? $pdf->GetLineWidth() / 2 : 0.0);
    }
}
