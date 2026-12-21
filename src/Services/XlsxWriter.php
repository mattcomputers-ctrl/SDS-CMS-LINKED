<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * A minimal .xlsx writer (one sheet of text cells), for downloads meant for
 * Excel: a bold header row that stays in view (frozen) with a filter on it,
 * set column widths, text wrapped in every cell. No library: the workbook is
 * a ZIP of a few XML parts (ZipArchive, the PHP zip extension, which the
 * server has for the .zip downloads).
 *
 * Every value is written as a text cell (inline string), so a value that
 * starts with "=" is never read as a formula. Characters XML cannot hold are
 * dropped and a cell is cut at Excel's 32,767-character limit.
 */
final class XlsxWriter
{
    public const MAX_CELL_CHARS = 32767;

    /**
     * Write the workbook to $path (replaced if it exists).
     *
     * @param list<string>        $headers column titles (row 1)
     * @param list<list<string>>  $rows    data rows, one value per column
     * @param list<int|float>     $widths  column widths in Excel character units (missing ones: 15)
     * @throws \RuntimeException when the file cannot be written
     */
    public static function write(string $path, string $sheetName, array $headers, array $rows, array $widths = []): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('the PHP zip extension is not installed on the server');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('could not create the spreadsheet file');
        }
        $sheetName = self::sheetName($sheetName);
        $parts = [
            '[Content_Types].xml'        => self::contentTypes(),
            '_rels/.rels'                => self::rootRels(),
            'xl/workbook.xml'            => self::workbook($sheetName, count($headers), count($rows)),
            'xl/_rels/workbook.xml.rels' => self::workbookRels(),
            'xl/styles.xml'              => self::styles(),
            'xl/worksheets/sheet1.xml'   => self::sheet($headers, $rows, $widths),
        ];
        foreach ($parts as $name => $xml) {
            if (!$zip->addFromString($name, $xml)) {
                $zip->close();
                throw new \RuntimeException('could not write ' . $name);
            }
        }
        if (!$zip->close()) {
            throw new \RuntimeException('could not finish the spreadsheet file');
        }
    }

    /** Column letters of a 1-based column number: 1 => A, 27 => AA. */
    public static function columnLetter(int $n): string
    {
        $s = '';
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $s = chr(65 + $m) . $s;
            $n = intdiv($n - 1, 26);
        }
        return $s;
    }

    /** A cell's text as XML: invalid characters dropped, cut at the cell limit, escaped. */
    public static function cellText(string $value): string
    {
        $value = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value);
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        if (mb_strlen($value, 'UTF-8') > self::MAX_CELL_CHARS) {
            $value = mb_substr($value, 0, self::MAX_CELL_CHARS, 'UTF-8');
        }
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Excel sheet names: at most 31 characters, none of \ / ? * [ ] : */
    private static function sheetName(string $name): string
    {
        $name = trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $name), " '");
        $name = mb_substr($name, 0, 31, 'UTF-8');
        return $name === '' ? 'Sheet1' : $name;
    }

    private static function sheet(array $headers, array $rows, array $widths): string
    {
        $cols   = max(1, count($headers));
        $last   = self::columnLetter($cols);
        $nRows  = count($rows) + 1;
        $x  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $x .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
        $x .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';   // printed: all columns on the page width
        $x .= '<dimension ref="A1:' . $last . $nRows . '"/>';
        $x .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '<selection pane="bottomLeft" activeCell="A2" sqref="A2"/></sheetView></sheetViews>';
        $x .= '<sheetFormatPr defaultRowHeight="15"/>';
        $x .= '<cols>';
        for ($i = 1; $i <= $cols; $i++) {
            $w  = isset($widths[$i - 1]) ? (float) $widths[$i - 1] : 15.0;
            $x .= '<col min="' . $i . '" max="' . $i . '" width="' . rtrim(rtrim(sprintf('%.2F', max(1.0, min(255.0, $w))), '0'), '.') . '" customWidth="1"/>';
        }
        $x .= '</cols><sheetData>';
        $x .= self::row(1, $headers, $cols, 1);
        $r = 2;
        foreach ($rows as $row) {
            $x .= self::row($r++, array_values($row), $cols, 2);
        }
        $x .= '</sheetData>';
        $x .= '<autoFilter ref="A1:' . $last . $nRows . '"/>';
        $x .= '<pageMargins left="0.5" right="0.5" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>';
        $x .= '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>';
        $x .= '</worksheet>';
        return $x;
    }

    private static function row(int $r, array $values, int $cols, int $style): string
    {
        $x = '<row r="' . $r . '">';
        for ($i = 0; $i < $cols; $i++) {
            $ref = self::columnLetter($i + 1) . $r;
            $v   = (string) ($values[$i] ?? '');
            if ($v === '') {
                $x .= '<c r="' . $ref . '" s="' . $style . '"/>';
                continue;
            }
            $x .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::cellText($v) . '</t></is></c>';
        }
        return $x . '</row>';
    }

    private static function workbook(string $sheetName, int $cols, int $rows): string
    {
        $ref = "'" . str_replace("'", "''", $sheetName) . "'!\$A\$1:\$" . self::columnLetter(max(1, $cols)) . '$' . ($rows + 1);
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . htmlspecialchars($sheetName, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="1" r:id="rId1"/></sheets>'
            . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">' . htmlspecialchars($ref, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</definedName></definedNames>'
            . '</workbook>';
    }

    private static function styles(): string
    {
        // cellXfs: 0 default; 1 header (bold, blue-grey fill, wrapped, top); 2 body (wrapped, top, a light line under each row)
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9E1F2"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="3"><border><left/><right/><top/><bottom/><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FF8EA9DB"/></bottom><diagonal/></border>'
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FFD9D9D9"/></bottom><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="2" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private static function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }
}
