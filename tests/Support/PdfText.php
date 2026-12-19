<?php

declare(strict_types=1);

namespace SDS\Tests\Support;

/**
 * PdfText — test helper (2026-12-15): what a PDF prints and where, read back
 * from the PDF bytes, for PDFs written by TCPDF 6 or by TCPDF 7 (the
 * tc-lib-pdf facade). PHP only, no Composer package.
 *
 * The tests used to grep TCPDF 6's raw content stream ("BT x y Td [(...)] TJ"
 * after setCompression(false), or TCPDF::getPageBuffer()). TCPDF 7 always
 * compresses (setCompression(false) is a no-op), writes "(...) Tj" instead of
 * "[(...)] TJ", sets the font in an empty BT/ET block and has no
 * getPageBuffer(). This reader interprets the page content instead:
 *
 *  - objects: every "n g obj" in the file plus object streams (/ObjStm);
 *    streams inflated (FlateDecode, ASCIIHex, ASCII85);
 *  - pages: the page tree from the catalog, inherited /Resources and
 *    /MediaBox, /Contents as one stream or an array;
 *  - text: BT/ET, Tf, Tc, Tw, Tz, TL, Ts, Tr, Tm, Td, TD, T*, Tj, TJ, ' and ",
 *    literal and hex strings, q/Q and cm; Form XObjects are followed (Do);
 *  - encodings: simple fonts with WinAnsiEncoding (TCPDF 6 and 7 core fonts:
 *    one byte per glyph, cp1252) and Type0 fonts with Identity-H (two bytes
 *    per glyph) decoded through their /ToUnicode CMap. Widths from the font's
 *    /Widths or /W array, else the Adobe core metrics (Helvetica built in,
 *    other core fonts from resources/fonts/tcpdf/core when present);
 *  - graphics: rectangles (re) and straight segments (m/l) with the paint
 *    operator that drew them, and image placements (Do of an image XObject).
 *
 * Everything is reported in millimetres with a top-left origin (y grows
 * down the page), the way the renderers place things. A text run's y is its
 * baseline; x where it starts and x2 where its last non-blank glyph ends
 * (glyph advance widths; TCPDF 7 keeps the trailing space of a wrapped line
 * in the run, TCPDF 6 does not); size its font size in points as printed
 * (Tf size scaled by the text and graphics matrices).
 *
 * Usage:
 *   $doc = PdfText::fromString($pdfBytes);
 *   $doc->pageCount();  $doc->text();  $doc->lines(2);  $doc->runs(1);
 *   $doc->rects(1);  $doc->segments(1);  $doc->images(1);  $doc->imageObjects();
 *   $doc->runsInBox(1, $x1, $y1, $x2, $y2);  $doc->boxText(1, $x1, $y1, $x2, $y2);
 * Debug from the command line:
 *   php tests/Support/PdfText.php file.pdf   (prints every line with page / x / y / size)
 */
final class PdfText
{
    /** Points per millimetre. */
    public const PT_PER_MM = 72 / 25.4;

    /** Baselines closer than this (mm) are one line in lines(). */
    public const LINE_TOLERANCE = 0.6;

    /** WinAnsiEncoding bytes 0x80-0x9F that differ from Latin-1. */
    private const WIN_ANSI = [
        0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020,
        0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152,
        0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022,
        0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A,
        0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178,
    ];

    /** Adobe core metrics, WinAnsi codes 32-255 (resources/fonts/tcpdf/core/helvetica.json "cw"). */
    private const HELVETICA = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 278,
        556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278,
        278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 667,
        278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
    ];

    /** Helvetica-Bold, as HELVETICA (helveticab.json). */
    private const HELVETICA_BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 278,
        556, 278, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278,
        278, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 278, 500, 667,
        278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
        611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
    ];

    /** Core font BaseFont => metrics file in resources/fonts/tcpdf/core. */
    private const CORE_FILES = [
        'Helvetica' => 'helvetica', 'Helvetica-Bold' => 'helveticab', 'Helvetica-Oblique' => 'helveticai',
        'Helvetica-BoldOblique' => 'helveticabi', 'Times-Roman' => 'times', 'Times-Bold' => 'timesb',
        'Times-Italic' => 'timesi', 'Times-BoldItalic' => 'timesbi', 'Courier' => 'courier',
        'Courier-Bold' => 'courierb', 'Courier-Oblique' => 'courieri', 'Courier-BoldOblique' => 'courierbi',
        'Symbol' => 'symbol', 'ZapfDingbats' => 'zapfdingbats',
    ];

    private const DELIMS = "()<>[]{}/%";
    private const WS     = " \t\r\n\f\0";

    private string $data;

    /** @var array<int,int> object number => offset just after "n g obj" */
    private array $offsets = [];

    /** @var array<int,array{0:int,1:int}> object number => [object stream number, index] */
    private array $inObjStm = [];

    /** @var array<int,mixed> parsed objects */
    private array $objects = [];

    /** @var array<int,array{0:int,1:int}> object number => [stream data offset, end offset] (before /Length is applied) */
    private array $streamSpans = [];

    /** @var array<string,array> font info by font key */
    private array $fonts = [];

    /** @var list<array{w:float,h:float,box:array}> */
    private array $pages = [];

    /** @var list<array> */
    private array $runs = [];

    /** @var list<array> */
    private array $rects = [];

    /** @var list<array> */
    private array $segments = [];

    /** @var list<array> */
    private array $images = [];

    /** @var array<int,true> object numbers of form XObjects in use (recursion guard) */
    private array $formStack = [];

    private function __construct(string $data)
    {
        $this->data = $data;
    }

    /** Parse a whole PDF (bytes as returned by TCPDF Output('', 'S')). */
    public static function fromString(string $pdf): self
    {
        if (!str_starts_with($pdf, '%PDF-')) {
            throw new \InvalidArgumentException('not a PDF (no %PDF- header)');
        }
        $doc = new self($pdf);
        $doc->indexObjects();
        $doc->readPages();
        return $doc;
    }

    /** Parse a PDF file. */
    public static function fromFile(string $path): self
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes)) {
            throw new \RuntimeException("cannot read {$path}");
        }
        return self::fromString($bytes);
    }

    // ------------------------------------------------------------------
    //  Public queries (millimetres, top-left origin, pages from 1)
    // ------------------------------------------------------------------

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** @return array{0:float,1:float} page width and height in mm */
    public function pageSize(int $page): array
    {
        $p = $this->pages[$page - 1] ?? throw new \OutOfRangeException("no page {$page}");
        return [$p['w'], $p['h']];
    }

    /**
     * Text runs in drawing order: one per string shown (Tj, each string of a
     * TJ array that is not moved by a kerning number, ' and ").
     *
     * @return list<array{page:int,x:float,y:float,x2:float,size:float,font:string,text:string,color:array{0:float,1:float,2:float},invisible:bool}>
     */
    public function runs(?int $page = null): array
    {
        return $page === null ? $this->runs : array_values(array_filter($this->runs, static fn(array $r): bool => $r['page'] === $page));
    }

    /**
     * Visible text joined into lines: runs whose baselines are within
     * $tolerance mm, left to right, a space where the runs are apart by
     * more than a fifth of the font size. Lines top to bottom per page.
     *
     * @return list<array{page:int,x:float,x2:float,y:float,size:float,text:string,runs:list<array>}>
     */
    public function lines(?int $page = null, float $tolerance = self::LINE_TOLERANCE): array
    {
        $byPage = [];
        foreach ($this->runs($page) as $r) {
            if ($r['invisible'] || trim($r['text']) === '') {
                continue;
            }
            $byPage[$r['page']][] = $r;
        }
        ksort($byPage);
        $out = [];
        foreach ($byPage as $p => $runs) {
            foreach (self::groupLines($runs, $tolerance) as $line) {
                $line['page'] = $p;
                $out[] = $line;
            }
        }
        return $out;
    }

    /** All visible text: lines separated by "\n", pages by "\f". */
    public function text(?int $page = null): string
    {
        $pages = [];
        foreach ($this->lines($page) as $l) {
            $pages[$l['page']][] = $l['text'];
        }
        return implode("\f", array_map(static fn(array $ls): string => implode("\n", $ls), $pages));
    }

    /**
     * Visible runs whose start (x) and baseline (y) lie in the box, in
     * drawing order.
     *
     * @return list<array>
     */
    public function runsInBox(int $page, float $x1, float $y1, float $x2, float $y2): array
    {
        return array_values(array_filter(
            $this->runs($page),
            static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== ''
                && $r['x'] >= $x1 && $r['x'] <= $x2 && $r['y'] >= $y1 && $r['y'] <= $y2
        ));
    }

    /** Text of runsInBox() as lines (top to bottom) joined by "\n". */
    public function boxText(int $page, float $x1, float $y1, float $x2, float $y2): string
    {
        $lines = self::groupLines($this->runsInBox($page, $x1, $y1, $x2, $y2), self::LINE_TOLERANCE);
        return implode("\n", array_column($lines, 'text'));
    }

    /**
     * Painted rectangles (re): x, y = top-left corner, w, h > 0, op = the
     * paint operator (S or s stroke; f, F or f* fill; B, B*, b or b* fill
     * and stroke),
     * stroke / fill colours as RGB 0-1, lw = line width in mm.
     *
     * @return list<array{page:int,x:float,y:float,w:float,h:float,op:string,stroke:array,fill:array,lw:float}>
     */
    public function rects(?int $page = null): array
    {
        return $page === null ? $this->rects : array_values(array_filter($this->rects, static fn(array $r): bool => $r['page'] === $page));
    }

    /**
     * Rectangles with a border: stroked rects() (op S, s, B, B*, b or b*)
     * and rectangles drawn as four stroked sides one after the other (TCPDF
     * 7 draws a Cell() border that way; TCPDF 6 and TCPDF 7's MultiCell()
     * use re). Same keys as rects(); op 'S' and sides => true for the latter.
     *
     * @return list<array>
     */
    public function borders(?int $page = null): array
    {
        $out = array_values(array_filter($this->rects($page), static fn(array $r): bool => preg_match('/^[SsBb]/', $r['op']) === 1));
        $segs = array_values(array_filter($this->segments($page), static fn(array $s): bool => preg_match('/^[SsBb]/', $s['op']) === 1));
        $near = static fn(float $a, float $b): bool => abs($a - $b) < 0.01;
        $count = count($segs);
        for ($i = 0; $i + 3 < $count; $i++) {
            $four = array_slice($segs, $i, 4);
            $ok = count(array_unique(array_column($four, 'page'))) === 1;
            foreach ($four as $k => $s) {
                $next = $four[($k + 1) % 4];
                $axis = ($near($s['x1'], $s['x2']) xor $near($s['y1'], $s['y2']));   // ("xor" binds looser than "=")
                $ok = $ok && $axis && $near($s['x2'], $next['x1']) && $near($s['y2'], $next['y1']);
            }
            if (!$ok) {
                continue;
            }
            $xs = array_merge(array_column($four, 'x1'), array_column($four, 'x2'));
            $ys = array_merge(array_column($four, 'y1'), array_column($four, 'y2'));
            if (max($xs) - min($xs) < 0.01 || max($ys) - min($ys) < 0.01) {
                continue;
            }
            $out[] = [
                'page' => $four[0]['page'], 'x' => min($xs), 'y' => min($ys), 'w' => max($xs) - min($xs), 'h' => max($ys) - min($ys),
                'op' => 'S', 'stroke' => $four[0]['stroke'], 'fill' => [0.0, 0.0, 0.0], 'lw' => $four[0]['lw'], 'sides' => true,
            ];
            $i += 3;
        }
        return $out;
    }

    /**
     * Painted straight segments (m ... l): x1, y1 -> x2, y2, op as rects().
     *
     * @return list<array{page:int,x1:float,y1:float,x2:float,y2:float,op:string,stroke:array,lw:float}>
     */
    public function segments(?int $page = null): array
    {
        return $page === null ? $this->segments : array_values(array_filter($this->segments, static fn(array $s): bool => $s['page'] === $page));
    }

    /**
     * Image placements (Do of an image XObject): position and size on the
     * page, the image object number and its pixel size.
     *
     * @return list<array{page:int,x:float,y:float,w:float,h:float,obj:int,pw:int,ph:int}>
     */
    public function images(?int $page = null): array
    {
        return $page === null ? $this->images : array_values(array_filter($this->images, static fn(array $i): bool => $i['page'] === $page));
    }

    /**
     * Every image XObject in the file (soft masks included, flagged), by
     * object number: pixel size, filter, raw stream length, colour space
     * (its name, or the family of an array colour space: ICCBased,
     * Indexed ...).
     *
     * @return array<int,array{pw:int,ph:int,filter:string,bytes:int,smask:bool,isMask:bool,colorspace:string}>
     */
    public function imageObjects(): array
    {
        $masks = [];
        $images = [];
        foreach ($this->allObjectNumbers() as $num) {
            $obj = $this->object($num);
            if (!is_array($obj) || !isset($obj['__stream']) || ($obj['Subtype'] ?? null) !== 'Image') {
                continue;
            }
            if (($ref = $obj['SMask'] ?? null) instanceof PdfRef) {
                $masks[$ref->num] = true;
            }
            $filter = $this->resolve($obj['Filter'] ?? '');
            $cs = $this->resolve($obj['ColorSpace'] ?? '');
            $images[$num] = [
                'pw'     => (int) $this->resolve($obj['Width'] ?? 0),
                'ph'     => (int) $this->resolve($obj['Height'] ?? 0),
                'filter' => is_array($filter) ? implode(',', $filter) : (string) $filter,
                'bytes'  => strlen($this->rawStream($num)),
                'smask'  => isset($obj['SMask']),
                'isMask' => false,
                'colorspace' => is_array($cs) ? (string) $this->resolve($cs[0] ?? '') : (string) $cs,
            ];
        }
        foreach ($masks as $num => $_) {
            if (isset($images[$num])) {
                $images[$num]['isMask'] = true;
            }
        }
        ksort($images);
        return $images;
    }

    /**
     * Image XObject $obj as a PNG file, for GD (imagecreatefromstring) to
     * read its pixels: 8-bit DeviceRGB or DeviceGray, FlateDecode, with PNG
     * predictors (what TCPDF 6 and 7 embed for PNG sources) or without.
     * A JPEG (DCTDecode alone) is given as the JPEG file it is, which GD
     * reads the same way. A soft mask is not applied. Null for any other
     * image.
     */
    public function imagePng(int $obj): ?string
    {
        $img = $this->object($obj);
        if (!is_array($img) || ($img['Subtype'] ?? null) !== 'Image' || !isset($img['__stream'])) {
            return null;
        }
        $filters = (array) $this->resolve($img['Filter'] ?? []);
        if ($filters === ['DCTDecode']) {
            return $this->rawStream($obj);
        }
        $cs = $this->resolve($img['ColorSpace'] ?? '');
        $colors = match ($cs) {
            'DeviceRGB'  => 3,
            'DeviceGray' => 1,
            default      => 0,
        };
        $w = (int) $this->resolve($img['Width'] ?? 0);
        $h = (int) $this->resolve($img['Height'] ?? 0);
        if ($filters !== ['FlateDecode'] || $colors === 0 || (int) $this->resolve($img['BitsPerComponent'] ?? 8) !== 8 || $w < 1 || $h < 1) {
            return null;
        }
        $parms = $this->resolve($img['DecodeParms'] ?? []);
        $predictor = is_array($parms) ? (int) $this->resolve($parms['Predictor'] ?? 1) : 1;
        if ($predictor >= 10) {
            $idat = $this->rawStream($obj);   // zlib data of filtered scanlines: a PNG IDAT as is
        } else {
            $raw = self::inflate($this->rawStream($obj));
            $row = $w * $colors;
            if (strlen($raw) < $row * $h) {
                return null;
            }
            $lines = '';
            for ($y = 0; $y < $h; $y++) {
                $lines .= "\0" . substr($raw, $y * $row, $row);
            }
            $idat = (string) gzcompress($lines);
        }
        $chunk = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        return "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, $colors === 3 ? 2 : 0, 0, 0, 0))
            . $chunk('IDAT', $idat)
            . $chunk('IEND', '');
    }

    // ------------------------------------------------------------------
    //  Lines
    // ------------------------------------------------------------------

    /**
     * @param list<array> $runs
     * @return list<array{x:float,x2:float,y:float,size:float,text:string,runs:list<array>}>
     */
    private static function groupLines(array $runs, float $tolerance): array
    {
        usort($runs, static fn(array $a, array $b): int => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        $groups = [];
        foreach ($runs as $r) {
            $last = count($groups) - 1;
            if ($last >= 0 && abs($r['y'] - $groups[$last][0]['y']) <= $tolerance) {
                $groups[$last][] = $r;
            } else {
                $groups[] = [$r];
            }
        }
        $lines = [];
        foreach ($groups as $g) {
            usort($g, static fn(array $a, array $b): int => $a['x'] <=> $b['x']);
            $text = '';
            $prev = null;
            foreach ($g as $r) {
                if ($prev !== null) {
                    $gap = $r['x'] - $prev['x2'];
                    if ($gap > 0.2 * $prev['size'] / self::PT_PER_MM
                        && !str_ends_with($text, ' ') && !str_starts_with($r['text'], ' ')) {
                        $text .= ' ';
                    }
                }
                $text .= $r['text'];
                $prev = $r;
            }
            $lines[] = [
                'x'    => min(array_column($g, 'x')),
                'x2'   => max(array_column($g, 'x2')),
                'y'    => $g[0]['y'],
                'size' => max(array_column($g, 'size')),
                'text' => trim((string) preg_replace('/ {2,}/', ' ', $text)),
                'runs' => $g,
            ];
        }
        return $lines;
    }

    // ------------------------------------------------------------------
    //  Objects
    // ------------------------------------------------------------------

    private function indexObjects(): void
    {
        $d = $this->data;
        preg_match_all('/(?<![0-9])(\d+)[ \t\r\n\f\0]+(\d+)[ \t\r\n\f\0]+obj(?![A-Za-z0-9])/', $d, $m, PREG_OFFSET_CAPTURE);
        $skipUntil = 0;
        foreach ($m[0] as $k => [$whole, $at]) {
            if ($at < $skipUntil) {
                continue;   // inside the previous object's stream
            }
            $num = (int) $m[1][$k][0];
            $pos = $at + strlen($whole);
            $this->offsets[$num] = $pos;
            unset($this->objects[$num]);
            // Skip the stream body of this object, if any, so binary data is
            // never taken for an object header.
            $end = strpos($d, 'endobj', $pos);
            $streamAt = strpos($d, 'stream', $pos);
            if ($streamAt !== false && ($end === false || $streamAt < $end) && !str_starts_with(substr($d, $streamAt - 3, 9), 'endstream')) {
                $dataAt = $streamAt + 6;
                if (($d[$dataAt] ?? '') === "\r") {
                    $dataAt++;
                }
                if (($d[$dataAt] ?? '') === "\n") {
                    $dataAt++;
                }
                $endStream = strpos($d, 'endstream', $dataAt);
                $endStream = $endStream === false ? strlen($d) : $endStream;
                $this->streamSpans[$num] = [$dataAt, $endStream];
                $skipUntil = $endStream;
            }
        }
        // Objects stored in object streams (/Type /ObjStm).
        foreach (array_keys($this->offsets) as $num) {
            $obj = $this->object($num);
            if (is_array($obj) && ($obj['Type'] ?? null) === 'ObjStm' && isset($obj['__stream'])) {
                $this->indexObjStm($num, $obj);
            }
        }
    }

    private function indexObjStm(int $stmNum, array $obj): void
    {
        $body = $this->stream($stmNum);
        $n = (int) $this->resolve($obj['N'] ?? 0);
        $first = (int) $this->resolve($obj['First'] ?? 0);
        $i = 0;
        $len = strlen($body);
        $pairs = [];
        for ($k = 0; $k < $n; $k++) {
            $t1 = self::token($body, $i, $len);
            $t2 = self::token($body, $i, $len);
            if ($t1 === null || $t2 === null) {
                break;
            }
            $pairs[] = [(int) $t1[1], (int) $t2[1]];
        }
        foreach ($pairs as [$objNum, $off]) {
            if (!isset($this->offsets[$objNum]) && !isset($this->inObjStm[$objNum])) {
                $i = $first + $off;
                $this->objects[$objNum] = $this->parseValue($body, $i, $len);
                $this->inObjStm[$objNum] = [$stmNum, $off];
            }
        }
    }

    /** @return list<int> */
    private function allObjectNumbers(): array
    {
        $nums = array_unique(array_merge(array_keys($this->offsets), array_keys($this->inObjStm)));
        sort($nums);
        return $nums;
    }

    /** Parsed object $num (dict arrays carry '__stream' => $num when they own a stream). */
    private function object(int $num): mixed
    {
        if (array_key_exists($num, $this->objects)) {
            return $this->objects[$num];
        }
        if (!isset($this->offsets[$num])) {
            return null;
        }
        $this->objects[$num] = null;   // recursion guard
        $i = $this->offsets[$num];
        $val = $this->parseValue($this->data, $i, strlen($this->data));
        if (is_array($val) && isset($this->streamSpans[$num])) {
            $val['__stream'] = $num;
        }
        return $this->objects[$num] = $val;
    }

    private function resolve(mixed $v): mixed
    {
        $guard = 0;
        while ($v instanceof PdfRef && $guard++ < 32) {
            $v = $this->object($v->num);
        }
        return $v;
    }

    /** Stream bytes of object $num as stored (filters not applied). */
    private function rawStream(int $num): string
    {
        if (!isset($this->streamSpans[$num])) {
            return '';
        }
        [$start, $end] = $this->streamSpans[$num];
        $obj = $this->objects[$num] ?? $this->object($num);
        $len = is_array($obj) ? $this->resolve($obj['Length'] ?? null) : null;
        if (is_int($len) && $len >= 0 && $start + $len <= $end) {
            return substr($this->data, $start, $len);
        }
        // No usable /Length: up to "endstream", without the EOL before it.
        $raw = substr($this->data, $start, $end - $start);
        return (string) preg_replace('/\r?\n$/', '', $raw);
    }

    /** Stream bytes of object $num with its filters applied. */
    private function stream(int $num): string
    {
        $raw = $this->rawStream($num);
        $obj = $this->object($num);
        $filters = is_array($obj) ? $this->resolve($obj['Filter'] ?? []) : [];
        foreach ((array) $filters as $f) {
            $f = $this->resolve($f);
            $raw = match ($f) {
                'FlateDecode', 'Fl'     => self::inflate($raw),
                'ASCIIHexDecode', 'AHx' => self::asciiHex($raw),
                'ASCII85Decode', 'A85'  => self::ascii85($raw),
                default                 => $raw,   // image filters: left as stored
            };
        }
        return $raw;
    }

    private static function inflate(string $raw): string
    {
        $out = @gzuncompress($raw);
        if ($out === false) {
            $out = @gzinflate(substr($raw, 2));
        }
        return $out === false ? '' : $out;
    }

    private static function asciiHex(string $raw): string
    {
        $hex = (string) preg_replace('/[^0-9A-Fa-f]/', '', (string) strstr($raw . '>', '>', true));
        return (string) hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
    }

    private static function ascii85(string $raw): string
    {
        $raw = (string) preg_replace('/\s+/', '', $raw);
        if (str_starts_with($raw, '<~')) {
            $raw = substr($raw, 2);
        }
        $end = strpos($raw, '~>');
        if ($end !== false) {
            $raw = substr($raw, 0, $end);
        }
        $out = '';
        $tuple = [];
        $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($c === 'z' && $tuple === []) {
                $out .= "\0\0\0\0";
                continue;
            }
            $tuple[] = ord($c) - 33;
            if (count($tuple) === 5) {
                $v = 0;
                foreach ($tuple as $t) {
                    $v = $v * 85 + $t;
                }
                $out .= pack('N', $v);
                $tuple = [];
            }
        }
        if ($tuple !== []) {
            $pad = 5 - count($tuple);
            $tuple = array_pad($tuple, 5, 84);
            $v = 0;
            foreach ($tuple as $t) {
                $v = $v * 85 + $t;
            }
            $out .= substr(pack('N', $v), 0, 4 - $pad);
        }
        return $out;
    }

    // ------------------------------------------------------------------
    //  Lexer / parser (shared by objects and content streams)
    // ------------------------------------------------------------------

    /**
     * Next token at $i: [type, value] with type num | name | str | kw | <<
     * | >> | [ | ] | { | }, or null at the end.
     *
     * @return array{0:string,1:mixed}|null
     */
    private static function token(string $s, int &$i, int $n): ?array
    {
        while ($i < $n) {
            $c = $s[$i];
            if (str_contains(self::WS, $c)) {
                $i++;
                continue;
            }
            if ($c === '%') {
                $i += strcspn($s, "\r\n", $i);
                continue;
            }
            break;
        }
        if ($i >= $n) {
            return null;
        }
        $c = $s[$i];
        if ($c === '(') {
            return ['str', self::literal($s, $i, $n)];
        }
        if ($c === '<') {
            if (($s[$i + 1] ?? '') === '<') {
                $i += 2;
                return ['<<', null];
            }
            $end = strpos($s, '>', $i);
            $end = $end === false ? $n : $end;
            $hex = (string) preg_replace('/[^0-9A-Fa-f]/', '', substr($s, $i + 1, $end - $i - 1));
            if (strlen($hex) % 2) {
                $hex .= '0';
            }
            $i = $end + 1;
            return ['str', (string) hex2bin($hex)];
        }
        if ($c === '>') {
            $i += ($s[$i + 1] ?? '') === '>' ? 2 : 1;
            return ['>>', null];
        }
        if ($c === '[' || $c === ']' || $c === '{' || $c === '}') {
            $i++;
            return [$c, null];
        }
        if ($c === '/') {
            $i++;
            $len = strcspn($s, self::WS . self::DELIMS, $i);
            $name = substr($s, $i, $len);
            $i += $len;
            if (str_contains($name, '#')) {
                $name = (string) preg_replace_callback('/#([0-9A-Fa-f]{2})/', static fn(array $m): string => chr((int) hexdec($m[1])), $name);
            }
            return ['name', $name];
        }
        $len = strcspn($s, self::WS . self::DELIMS, $i);
        if ($len === 0) {
            $i++;   // stray delimiter (')' or '}')
            return ['kw', $c];
        }
        $word = substr($s, $i, $len);
        $i += $len;
        if (is_numeric($word)) {
            return ['num', str_contains($word, '.') || stripos($word, 'e') !== false ? (float) $word : (int) $word];
        }
        if (preg_match('/^[+-]?\.?\d/', $word)) {
            return ['num', (float) $word];   // "-.5", "4."
        }
        return ['kw', $word];
    }

    /** Literal string at $i (which is '('), escapes and balanced parentheses resolved. */
    private static function literal(string $s, int &$i, int $n): string
    {
        $i++;
        $depth = 1;
        $out = '';
        while ($i < $n) {
            $len = strcspn($s, '\\()', $i);
            $out .= substr($s, $i, $len);
            $i += $len;
            if ($i >= $n) {
                break;
            }
            $c = $s[$i++];
            if ($c === '(') {
                $depth++;
                $out .= '(';
            } elseif ($c === ')') {
                if (--$depth === 0) {
                    break;
                }
                $out .= ')';
            } else {   // backslash
                $e = $s[$i++] ?? '';
                switch ($e) {
                    case 'n': $out .= "\n"; break;
                    case 'r': $out .= "\r"; break;
                    case 't': $out .= "\t"; break;
                    case 'b': $out .= "\x08"; break;
                    case 'f': $out .= "\x0C"; break;
                    case "\r":
                        if (($s[$i] ?? '') === "\n") {
                            $i++;
                        }
                        break;
                    case "\n":
                        break;
                    default:
                        if ($e !== '' && $e >= '0' && $e <= '7') {
                            $oct = $e;
                            for ($k = 0; $k < 2 && $i < $n && $s[$i] >= '0' && $s[$i] <= '7'; $k++) {
                                $oct .= $s[$i++];
                            }
                            $out .= chr(octdec($oct) & 0xFF);
                        } else {
                            $out .= $e;   // \( \) \\ and unknown escapes
                        }
                }
            }
        }
        return $out;
    }

    /** One object value at $i: dicts as arrays (name => value), arrays as lists, refs as PdfRef, strings as PdfString. */
    private function parseValue(string $s, int &$i, int $n, ?array $tok = null): mixed
    {
        $tok ??= self::token($s, $i, $n);
        if ($tok === null) {
            return null;
        }
        [$type, $val] = $tok;
        switch ($type) {
            case 'num':
                // "n g R"?
                if (is_int($val)) {
                    $save = $i;
                    $t2 = self::token($s, $i, $n);
                    if ($t2 !== null && $t2[0] === 'num' && is_int($t2[1])) {
                        $t3 = self::token($s, $i, $n);
                        if ($t3 !== null && $t3[0] === 'kw' && $t3[1] === 'R') {
                            return new PdfRef($val);
                        }
                    }
                    $i = $save;
                }
                return $val;
            case 'str':
                return new PdfString((string) $val);
            case 'name':
                return $val;
            case '[':
                $arr = [];
                while (($t = self::token($s, $i, $n)) !== null && $t[0] !== ']') {
                    $arr[] = $this->parseValue($s, $i, $n, $t);
                }
                return $arr;
            case '<<':
                $dict = [];
                while (($t = self::token($s, $i, $n)) !== null && $t[0] !== '>>') {
                    if ($t[0] !== 'name') {
                        continue;
                    }
                    $dict[$t[1]] = $this->parseValue($s, $i, $n);
                }
                return $dict;
            case 'kw':
                return match ($val) {
                    'true'  => true,
                    'false' => false,
                    default => null,   // null, endobj, stream, ...
                };
            default:
                return null;
        }
    }

    // ------------------------------------------------------------------
    //  Pages and content
    // ------------------------------------------------------------------

    private function readPages(): void
    {
        $root = null;
        foreach ($this->allObjectNumbers() as $num) {
            $obj = $this->object($num);
            if (is_array($obj) && ($obj['Type'] ?? null) === 'Catalog') {
                $root = $obj;   // the last catalog wins (incremental updates)
            }
        }
        $pagesNode = $root !== null ? $this->resolve($root['Pages'] ?? null) : null;
        if (!is_array($pagesNode)) {
            // No catalog found: a Pages node without a parent.
            foreach ($this->allObjectNumbers() as $num) {
                $obj = $this->object($num);
                if (is_array($obj) && ($obj['Type'] ?? null) === 'Pages' && !isset($obj['Parent'])) {
                    $pagesNode = $obj;
                }
            }
        }
        if (!is_array($pagesNode)) {
            throw new \RuntimeException('PDF page tree not found');
        }
        $this->walkPages($pagesNode, [], 0);
    }

    private function walkPages(array $node, array $inherited, int $depth): void
    {
        if ($depth > 64) {
            return;
        }
        foreach (['Resources', 'MediaBox', 'CropBox'] as $k) {
            if (isset($node[$k])) {
                $inherited[$k] = $node[$k];
            }
        }
        if (($node['Type'] ?? null) === 'Pages' || isset($node['Kids'])) {
            foreach ((array) $this->resolve($node['Kids'] ?? []) as $kid) {
                $kid = $this->resolve($kid);
                if (is_array($kid)) {
                    $this->walkPages($kid, $inherited, $depth + 1);
                }
            }
            return;
        }
        $box = array_map(fn($v): float => (float) $this->resolve($v), (array) $this->resolve($inherited['MediaBox'] ?? [0, 0, 612, 792]));
        $box = array_pad($box, 4, 0.0);
        $this->pages[] = [
            'w'   => ($box[2] - $box[0]) / self::PT_PER_MM,
            'h'   => ($box[3] - $box[1]) / self::PT_PER_MM,
            'box' => $box,
        ];
        $pageNo = count($this->pages);
        $content = '';
        foreach ($this->contentRefs($node['Contents'] ?? null) as $num) {
            $content .= $this->stream($num) . "\n";
        }
        $resources = $this->resolve($inherited['Resources'] ?? []);
        $this->interpret($content, is_array($resources) ? $resources : [], $pageNo, self::identity(), 0);
    }

    /** @return list<int> stream object numbers of a page's /Contents */
    private function contentRefs(mixed $contents): array
    {
        if ($contents instanceof PdfRef) {
            $obj = $this->object($contents->num);
            if (is_array($obj) && isset($obj['__stream'])) {
                return [$contents->num];
            }
            $contents = $obj;   // a reference to an array of streams
        }
        $out = [];
        foreach ((array) $contents as $c) {
            if ($c instanceof PdfRef) {
                $out[] = $c->num;
            }
        }
        return $out;
    }

    /** @return array{0:float,1:float,2:float,3:float,4:float,5:float} */
    private static function identity(): array
    {
        return [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];
    }

    /** $m then $n (PDF row-vector convention: point x M x N). */
    private static function mul(array $m, array $n): array
    {
        return [
            $m[0] * $n[0] + $m[1] * $n[2],
            $m[0] * $n[1] + $m[1] * $n[3],
            $m[2] * $n[0] + $m[3] * $n[2],
            $m[2] * $n[1] + $m[3] * $n[3],
            $m[4] * $n[0] + $m[5] * $n[2] + $n[4],
            $m[4] * $n[1] + $m[5] * $n[3] + $n[5],
        ];
    }

    /** @return array{0:float,1:float} */
    private static function apply(array $m, float $x, float $y): array
    {
        return [$x * $m[0] + $y * $m[2] + $m[4], $x * $m[1] + $y * $m[3] + $m[5]];
    }

    /** Page point (user space, pt) => [mm from left, mm from top]. */
    private function toMm(int $page, float $x, float $y): array
    {
        $box = $this->pages[$page - 1]['box'];
        return [($x - $box[0]) / self::PT_PER_MM, ($box[3] - $y) / self::PT_PER_MM];
    }

    /**
     * Run one content stream.
     *
     * @param array<string,mixed> $resources
     */
    private function interpret(string $content, array $resources, int $page, array $ctm, int $depth): void
    {
        $gs = [
            'ctm' => $ctm, 'font' => null, 'size' => 0.0, 'tc' => 0.0, 'tw' => 0.0, 'th' => 1.0,
            'tl' => 0.0, 'rise' => 0.0, 'tr' => 0, 'fill' => [0.0, 0.0, 0.0], 'stroke' => [0.0, 0.0, 0.0], 'lw' => 1.0,
        ];
        $stack = [];
        $tm = $tlm = self::identity();
        $path = [];          // ['re', x, y, w, h] | ['seg', x1, y1, x2, y2]
        $cur = null;         // current point (user space)
        $start = null;       // subpath start
        $ops = [];
        $n = strlen($content);
        $i = 0;
        $fontRes = $this->resolve($resources['Font'] ?? []);
        $xobjRes = $this->resolve($resources['XObject'] ?? []);

        while (($tok = self::token($content, $i, $n)) !== null) {
            if ($tok[0] !== 'kw') {
                $ops[] = $this->operand($content, $i, $n, $tok);
                continue;
            }
            $op = $tok[1];
            switch ($op) {
                case 'q':
                    $stack[] = $gs;
                    break;
                case 'Q':
                    if ($stack !== []) {
                        $gs = array_pop($stack);
                    }
                    break;
                case 'cm':
                    if (count($ops) >= 6) {
                        $gs['ctm'] = self::mul(array_map('floatval', array_slice($ops, -6)), $gs['ctm']);
                    }
                    break;
                case 'w':
                    $gs['lw'] = (float) ($ops[0] ?? 1);
                    break;
                case 'g':
                    $gs['fill'] = array_fill(0, 3, (float) ($ops[0] ?? 0));
                    break;
                case 'G':
                    $gs['stroke'] = array_fill(0, 3, (float) ($ops[0] ?? 0));
                    break;
                case 'rg':
                    $gs['fill'] = array_map('floatval', array_pad(array_slice($ops, -3), 3, 0));
                    break;
                case 'RG':
                    $gs['stroke'] = array_map('floatval', array_pad(array_slice($ops, -3), 3, 0));
                    break;
                case 'k':
                case 'K':
                    $cmyk = array_map('floatval', array_pad(array_slice($ops, -4), 4, 0));
                    $rgb = array_map(static fn(float $c): float => (1 - min(1.0, $c + $cmyk[3])), array_slice($cmyk, 0, 3));
                    $gs[$op === 'k' ? 'fill' : 'stroke'] = $rgb;
                    break;
                case 'sc':
                case 'scn':
                case 'SC':
                case 'SCN':
                    $nums = array_values(array_filter($ops, 'is_numeric'));
                    $rgb = match (count($nums)) {
                        1       => array_fill(0, 3, (float) $nums[0]),
                        3       => array_map('floatval', $nums),
                        4       => array_map(static fn($c): float => 1 - min(1.0, (float) $c + (float) $nums[3]), array_slice($nums, 0, 3)),
                        default => null,
                    };
                    if ($rgb !== null) {
                        $gs[ctype_lower($op[0]) ? 'fill' : 'stroke'] = $rgb;
                    }
                    break;
                case 'BT':
                    $tm = $tlm = self::identity();
                    break;
                case 'ET':
                    break;
                case 'Tf':
                    $gs['font'] = is_string($ops[0] ?? null) ? $ops[0] : null;
                    $gs['size'] = (float) ($ops[1] ?? 0);
                    break;
                case 'Tc':
                    $gs['tc'] = (float) ($ops[0] ?? 0);
                    break;
                case 'Tw':
                    $gs['tw'] = (float) ($ops[0] ?? 0);
                    break;
                case 'Tz':
                    $gs['th'] = (float) ($ops[0] ?? 100) / 100;
                    break;
                case 'TL':
                    $gs['tl'] = (float) ($ops[0] ?? 0);
                    break;
                case 'Ts':
                    $gs['rise'] = (float) ($ops[0] ?? 0);
                    break;
                case 'Tr':
                    $gs['tr'] = (int) ($ops[0] ?? 0);
                    break;
                case 'Td':
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, (float) ($ops[0] ?? 0), (float) ($ops[1] ?? 0)], $tlm);
                    $tm = $tlm;
                    break;
                case 'TD':
                    $gs['tl'] = -(float) ($ops[1] ?? 0);
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, (float) ($ops[0] ?? 0), (float) ($ops[1] ?? 0)], $tlm);
                    $tm = $tlm;
                    break;
                case 'Tm':
                    if (count($ops) >= 6) {
                        $tm = $tlm = array_map('floatval', array_slice($ops, -6));
                    }
                    break;
                case 'T*':
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $tm = $tlm;
                    break;
                case 'Tj':
                    if (($ops[0] ?? null) instanceof PdfString) {
                        $this->show($ops[0]->bytes, $gs, $tm, $fontRes, $page);
                    }
                    break;
                case "'":
                case '"':
                    if ($op === '"' && count($ops) >= 3) {
                        $gs['tw'] = (float) $ops[0];
                        $gs['tc'] = (float) $ops[1];
                    }
                    $tlm = self::mul([1.0, 0.0, 0.0, 1.0, 0.0, -$gs['tl']], $tlm);
                    $tm = $tlm;
                    $str = end($ops);
                    if ($str instanceof PdfString) {
                        $this->show($str->bytes, $gs, $tm, $fontRes, $page);
                    }
                    break;
                case 'TJ':
                    foreach ((array) ($ops[0] ?? []) as $el) {
                        if ($el instanceof PdfString) {
                            $this->show($el->bytes, $gs, $tm, $fontRes, $page);
                        } elseif (is_int($el) || is_float($el)) {
                            $tx = -$el / 1000 * $gs['size'] * $gs['th'];
                            $tm = self::mul([1.0, 0.0, 0.0, 1.0, $tx, 0.0], $tm);
                        }
                    }
                    break;
                case 'm':
                    $cur = $start = [(float) ($ops[0] ?? 0), (float) ($ops[1] ?? 0)];
                    break;
                case 'l':
                    $to = [(float) ($ops[0] ?? 0), (float) ($ops[1] ?? 0)];
                    if ($cur !== null) {
                        $path[] = ['seg', $cur[0], $cur[1], $to[0], $to[1], $gs['ctm']];
                    }
                    $cur = $to;
                    break;
                case 'c':
                case 'v':
                case 'y':
                    $cur = [(float) ($ops[count($ops) - 2] ?? 0), (float) ($ops[count($ops) - 1] ?? 0)];
                    break;
                case 'h':
                    if ($cur !== null && $start !== null && $cur !== $start) {
                        $path[] = ['seg', $cur[0], $cur[1], $start[0], $start[1], $gs['ctm']];
                    }
                    $cur = $start;
                    break;
                case 're':
                    if (count($ops) >= 4) {
                        [$rx, $ry, $rw, $rh] = array_map('floatval', array_slice($ops, -4));
                        $path[] = ['re', $rx, $ry, $rw, $rh, $gs['ctm']];
                        $cur = $start = [$rx, $ry];
                    }
                    break;
                case 'S': case 's': case 'f': case 'F': case 'f*':
                case 'B': case 'B*': case 'b': case 'b*':
                    if ($op === 's' || $op === 'b' || $op === 'b*') {
                        if ($cur !== null && $start !== null && $cur !== $start) {
                            $path[] = ['seg', $cur[0], $cur[1], $start[0], $start[1], $gs['ctm']];
                        }
                    }
                    $this->paint($path, $op, $gs, $page);
                    $path = [];
                    $cur = $start = null;
                    break;
                case 'n':
                    $path = [];
                    $cur = $start = null;
                    break;
                case 'Do':
                    $name = $ops[0] ?? null;
                    if (is_string($name) && is_array($xobjRes) && isset($xobjRes[$name])) {
                        $this->doXObject($xobjRes[$name], $gs, $resources, $page, $depth);
                    }
                    break;
                case 'BI':
                    // Inline image: skip its data up to "EI".
                    $id = strpos($content, 'ID', $i);
                    $ei = $id === false ? false : strpos($content, 'EI', $id + 3);
                    $i = $ei === false ? $n : $ei + 2;
                    break;
                default:
                    break;   // BDC, EMC, gs, d, J, j, M, i, ri, W, W*, sh, ...
            }
            $ops = [];
        }
    }

    /** An operand in a content stream (arrays and dicts parsed whole). */
    private function operand(string $s, int &$i, int $n, array $tok): mixed
    {
        return match ($tok[0]) {
            'num'  => $tok[1],
            'str'  => new PdfString((string) $tok[1]),
            'name' => $tok[1],
            '['    => $this->parseValue($s, $i, $n, $tok),
            '<<'   => $this->parseValue($s, $i, $n, $tok),
            default => null,
        };
    }

    private function paint(array $path, string $op, array $gs, int $page): void
    {
        $lw = $gs['lw'] * sqrt(abs($gs['ctm'][0] * $gs['ctm'][3] - $gs['ctm'][1] * $gs['ctm'][2])) / self::PT_PER_MM;
        foreach ($path as $p) {
            if ($p[0] === 're') {
                [, $x, $y, $w, $h, $ctm] = $p;
                $pts = [self::apply($ctm, $x, $y), self::apply($ctm, $x + $w, $y), self::apply($ctm, $x, $y + $h), self::apply($ctm, $x + $w, $y + $h)];
                $mm = array_map(fn(array $pt): array => $this->toMm($page, $pt[0], $pt[1]), $pts);
                $xs = array_column($mm, 0);
                $ys = array_column($mm, 1);
                $this->rects[] = [
                    'page' => $page, 'x' => min($xs), 'y' => min($ys), 'w' => max($xs) - min($xs), 'h' => max($ys) - min($ys),
                    'op' => $op, 'stroke' => $gs['stroke'], 'fill' => $gs['fill'], 'lw' => $lw,
                ];
            } else {
                [, $x1, $y1, $x2, $y2, $ctm] = $p;
                [$ax, $ay] = $this->toMm($page, ...self::apply($ctm, $x1, $y1));
                [$bx, $by] = $this->toMm($page, ...self::apply($ctm, $x2, $y2));
                $this->segments[] = ['page' => $page, 'x1' => $ax, 'y1' => $ay, 'x2' => $bx, 'y2' => $by, 'op' => $op, 'stroke' => $gs['stroke'], 'lw' => $lw];
            }
        }
    }

    private function doXObject(mixed $ref, array $gs, array $resources, int $page, int $depth): void
    {
        $num = $ref instanceof PdfRef ? $ref->num : 0;
        $obj = $this->resolve($ref);
        if (!is_array($obj)) {
            return;
        }
        $subtype = $obj['Subtype'] ?? null;
        if ($subtype === 'Image') {
            $pts = [self::apply($gs['ctm'], 0, 0), self::apply($gs['ctm'], 1, 0), self::apply($gs['ctm'], 0, 1), self::apply($gs['ctm'], 1, 1)];
            $mm = array_map(fn(array $pt): array => $this->toMm($page, $pt[0], $pt[1]), $pts);
            $xs = array_column($mm, 0);
            $ys = array_column($mm, 1);
            $this->images[] = [
                'page' => $page, 'x' => min($xs), 'y' => min($ys), 'w' => max($xs) - min($xs), 'h' => max($ys) - min($ys),
                'obj' => $num, 'pw' => (int) $this->resolve($obj['Width'] ?? 0), 'ph' => (int) $this->resolve($obj['Height'] ?? 0),
            ];
            return;
        }
        if ($subtype === 'Form' && isset($obj['__stream']) && $depth < 16 && !isset($this->formStack[$num])) {
            $this->formStack[$num] = true;
            $matrix = $this->resolve($obj['Matrix'] ?? null);
            $ctm = is_array($matrix) && count($matrix) === 6
                ? self::mul(array_map(fn($v): float => (float) $this->resolve($v), $matrix), $gs['ctm'])
                : $gs['ctm'];
            $res = $this->resolve($obj['Resources'] ?? null);
            $this->interpret($this->stream($obj['__stream']), is_array($res) ? $res : $resources, $page, $ctm, $depth + 1);
            unset($this->formStack[$num]);
        }
    }

    // ------------------------------------------------------------------
    //  Text
    // ------------------------------------------------------------------

    /** Show $bytes at the text matrix $tm (advanced in place) and record the run. */
    private function show(string $bytes, array $gs, array &$tm, mixed $fontRes, int $page): void
    {
        if ($bytes === '') {
            return;
        }
        $font = $this->font($gs['font'], $fontRes);
        $codes = [];
        if ($font['twoByte']) {
            $len = strlen($bytes);
            for ($k = 0; $k + 1 < $len; $k += 2) {
                $codes[] = (ord($bytes[$k]) << 8) | ord($bytes[$k + 1]);
            }
        } else {
            foreach (str_split($bytes) as $ch) {
                $codes[] = ord($ch);
            }
        }
        $size = $gs['size'];
        $trm = self::mul([$size * $gs['th'], 0.0, 0.0, $size, 0.0, $gs['rise']], self::mul($tm, $gs['ctm']));
        [$sx, $sy] = self::apply($trm, 0, 0);
        $text = '';
        $adv = 0.0;
        $ink = 0.0;   // advance up to the last non-blank glyph
        foreach ($codes as $code) {
            $w = $font['widths'][$code] ?? $font['dw'];
            $tx = ($w / 1000 * $size + $gs['tc'] + (!$font['twoByte'] && $code === 32 ? $gs['tw'] : 0.0)) * $gs['th'];
            $adv += $tx;
            $char = $this->unicode($font, $code);
            $text .= $char;
            if (trim($char) !== '') {
                $ink = $adv;
            }
        }
        $inkEnd = self::apply(self::mul(self::mul([1.0, 0.0, 0.0, 1.0, $ink, 0.0], $tm), $gs['ctm']), 0, $gs['rise']);
        $tm = self::mul([1.0, 0.0, 0.0, 1.0, $adv, 0.0], $tm);
        $end = $inkEnd;
        // Printed size: the font size scaled by the vertical axis of Tm x CTM.
        $m = self::mul($tm, $gs['ctm']);
        $printed = $size * sqrt($m[2] * $m[2] + $m[3] * $m[3]);
        [$x, $y] = $this->toMm($page, $sx, $sy);
        [$x2] = $this->toMm($page, $end[0], $end[1]);
        $this->runs[] = [
            'page'      => $page,
            'x'         => min($x, $x2),
            'y'         => $y,
            'x2'        => max($x, $x2),
            'size'      => round($printed, 4),
            'font'      => $font['base'],
            'text'      => $text,
            'color'     => $gs['fill'],
            'invisible' => in_array($gs['tr'], [3, 7], true),
        ];
    }

    private function unicode(array $font, int $code): string
    {
        if (isset($font['toUnicode'][$code])) {
            return $font['toUnicode'][$code];
        }
        if ($font['twoByte']) {
            return self::utf8($code);   // Identity-H without a ToUnicode entry
        }
        if ($font['winAnsi'] && isset(self::WIN_ANSI[$code])) {
            return self::utf8(self::WIN_ANSI[$code]);
        }
        if ($code >= 0x80 && $code <= 0x9F) {
            return "\u{FFFD}";
        }
        return self::utf8($code);   // Latin-1 range of WinAnsiEncoding
    }

    /** UTF-8 for a code point ("\u{FFFD}" when invalid; note mb_chr(48) is the falsy "0"). */
    private static function utf8(int $cp): string
    {
        $c = mb_chr($cp, 'UTF-8');
        return $c === false ? "\u{FFFD}" : $c;
    }

    /**
     * Font info for resource name $name: base font, one or two bytes per
     * code, widths (code => 1/1000 em), default width, ToUnicode map.
     *
     * @return array{base:string,twoByte:bool,widths:array<int,float>,dw:float,toUnicode:?array<int,string>,winAnsi:bool}
     */
    private function font(?string $name, mixed $fontRes): array
    {
        $ref = is_array($fontRes) && $name !== null ? ($fontRes[$name] ?? null) : null;
        $key = $ref instanceof PdfRef ? 'obj' . $ref->num : 'name:' . ($name ?? '');
        if (isset($this->fonts[$key])) {
            return $this->fonts[$key];
        }
        $dict = $this->resolve($ref);
        $dict = is_array($dict) ? $dict : [];
        $base = (string) ($this->resolve($dict['BaseFont'] ?? '') ?? '');
        $subtype = $this->resolve($dict['Subtype'] ?? '');
        $info = ['base' => $base, 'twoByte' => false, 'widths' => [], 'dw' => 500.0, 'toUnicode' => null, 'winAnsi' => false];

        if ($subtype === 'Type0') {
            $info['twoByte'] = true;
            $desc = $this->resolve(((array) $this->resolve($dict['DescendantFonts'] ?? []))[0] ?? null);
            if (is_array($desc)) {
                $info['dw'] = (float) ($this->resolve($desc['DW'] ?? 1000) ?? 1000);
                $w = (array) $this->resolve($desc['W'] ?? []);
                for ($k = 0, $c = count($w); $k < $c; $k++) {
                    $first = (int) $this->resolve($w[$k]);
                    $next = $this->resolve($w[$k + 1] ?? null);
                    if (is_array($next)) {
                        foreach ($next as $j => $wv) {
                            $info['widths'][$first + $j] = (float) $this->resolve($wv);
                        }
                        $k++;
                    } else {
                        $last = (int) $next;
                        $wv = (float) $this->resolve($w[$k + 2] ?? 0);
                        for ($cid = $first; $cid <= $last && $cid - $first < 65536; $cid++) {
                            $info['widths'][$cid] = $wv;
                        }
                        $k += 2;
                    }
                }
            }
        } else {
            $enc = $this->resolve($dict['Encoding'] ?? null);
            $encName = is_array($enc) ? $this->resolve($enc['BaseEncoding'] ?? '') : $enc;
            // TCPDF writes WinAnsiEncoding for core fonts (6 and 7); a core
            // font without an encoding is read the same way.
            $info['winAnsi'] = $encName === 'WinAnsiEncoding' || $encName === null || $encName === '';
            $widths = $this->resolve($dict['Widths'] ?? null);
            if (is_array($widths)) {
                $first = (int) $this->resolve($dict['FirstChar'] ?? 0);
                foreach ($widths as $j => $wv) {
                    $info['widths'][$first + $j] = (float) $this->resolve($wv);
                }
                $fd = $this->resolve($dict['FontDescriptor'] ?? null);
                $info['dw'] = is_array($fd) ? (float) ($this->resolve($fd['MissingWidth'] ?? 0) ?? 0) : 0.0;
            } else {
                [$info['widths'], $info['dw']] = self::coreWidths($base);
            }
        }
        $tu = $dict['ToUnicode'] ?? null;
        if ($tu instanceof PdfRef) {
            $info['toUnicode'] = self::parseCMap($this->stream($tu->num));
        }
        return $this->fonts[$key] = $info;
    }

    /** @return array{0:array<int,float>,1:float} */
    private static function coreWidths(string $base): array
    {
        $base = (string) preg_replace('/^[A-Z]{6}\+/', '', $base);   // subset prefix
        $table = match ($base) {
            'Helvetica', 'Helvetica-Oblique'          => self::HELVETICA,
            'Helvetica-Bold', 'Helvetica-BoldOblique' => self::HELVETICA_BOLD,
            default                                   => null,
        };
        if ($table !== null) {
            $w = [];
            foreach ($table as $k => $v) {
                $w[32 + $k] = (float) $v;
            }
            return [$w, 278.0];
        }
        $file = self::CORE_FILES[$base] ?? null;
        $path = $file === null ? '' : dirname(__DIR__, 2) . '/resources/fonts/tcpdf/core/' . $file . '.json';
        if ($path !== '' && is_file($path)) {
            $json = json_decode((string) file_get_contents($path), true);
            if (is_array($json) && is_array($json['cw'] ?? null)) {
                $w = [];
                foreach ($json['cw'] as $code => $v) {
                    $w[(int) $code] = (float) $v;
                }
                return [$w, (float) ($json['dw'] ?? 500)];
            }
        }
        return [[], str_starts_with($base, 'Courier') ? 600.0 : 500.0];
    }

    /**
     * ToUnicode CMap: bfchar and bfrange entries, destinations UTF-16BE.
     *
     * @return array<int,string>
     */
    private static function parseCMap(string $cmap): array
    {
        $map = [];
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>/', $b, $m, PREG_SET_ORDER);
                foreach ($m as [, $src, $dst]) {
                    $map[(int) hexdec($src)] = self::utf16be((string) hex2bin(strlen($dst) % 2 ? $dst . '0' : $dst));
                }
            }
        }
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocks)) {
            foreach ($blocks[1] as $b) {
                preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]+>|\[[^\]]*\])/', $b, $m, PREG_SET_ORDER);
                foreach ($m as [, $lo, $hi, $dst]) {
                    $lo = (int) hexdec($lo);
                    $hi = (int) hexdec($hi);
                    if ($dst[0] === '[') {
                        preg_match_all('/<([0-9A-Fa-f]*)>/', $dst, $d);
                        foreach ($d[1] as $j => $hex) {
                            $map[$lo + $j] = self::utf16be((string) hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex));
                        }
                        continue;
                    }
                    $hex = trim($dst, '<>');
                    $bytes = (string) hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
                    for ($c = $lo; $c <= $hi && $c - $lo < 65536; $c++) {
                        $map[$c] = self::utf16be($bytes);
                        // Increment the last byte(s) of the destination.
                        $bytes = self::incrementBytes($bytes);
                    }
                }
            }
        }
        return $map;
    }

    private static function incrementBytes(string $b): string
    {
        for ($k = strlen($b) - 1; $k >= 0; $k--) {
            $v = ord($b[$k]) + 1;
            $b[$k] = chr($v & 0xFF);
            if ($v <= 0xFF) {
                break;
            }
        }
        return $b;
    }

    private static function utf16be(string $bytes): string
    {
        $out = '';
        $len = strlen($bytes);
        for ($k = 0; $k + 1 < $len; $k += 2) {
            $u = (ord($bytes[$k]) << 8) | ord($bytes[$k + 1]);
            if ($u >= 0xD800 && $u <= 0xDBFF && $k + 3 < $len) {
                $lo = (ord($bytes[$k + 2]) << 8) | ord($bytes[$k + 3]);
                $u = 0x10000 + (($u - 0xD800) << 10) + ($lo - 0xDC00);
                $k += 2;
            }
            $out .= self::utf8($u);
        }
        return $out;
    }
}

/** An indirect reference in a parsed PDF object. */
final class PdfRef
{
    public function __construct(public readonly int $num)
    {
    }
}

/** A PDF string (bytes, not decoded). */
final class PdfString
{
    public function __construct(public readonly string $bytes)
    {
    }
}

// Debug: php tests/Support/PdfText.php file.pdf
if (PHP_SAPI === 'cli' && isset($argv[0], $argv[1]) && realpath($argv[0]) === __FILE__) {
    $doc = PdfText::fromFile($argv[1]);
    foreach ($doc->lines() as $l) {
        printf("p%d  y=%6.2f  x=%6.2f-%6.2f  %5.2fpt  %s\n", $l['page'], $l['y'], $l['x'], $l['x2'], $l['size'], $l['text']);
    }
    printf("%d pages, %d runs, %d rects, %d segments, %d image placements\n", $doc->pageCount(), count($doc->runs()), count($doc->rects()), count($doc->segments()), count($doc->images()));
}
