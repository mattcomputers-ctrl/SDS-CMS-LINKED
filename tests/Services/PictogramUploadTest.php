#!/usr/bin/env php
<?php
/**
 * Uploaded pictograms (owner, 2026-12-18: "Make sure the labels are using
 * the pictograms that I upload when I have uploaded ones. Found on the
 * /admin/pictograms page"; and "The pictograms on the SDS were already
 * using the uploaded ones": the SDS keeps its own handling, PDFService as
 * it was, PictogramHelper::getPngPath()) — DB-free. The uploads are made
 * here with GD in a temporary upload folder under storage/temp
 * (PictogramHelper::useUploadDir()); public/uploads/pictograms is never
 * read or written, so this runs on the production server as is. Each test
 * upload has a green frame, a colour no default pictogram has, so a
 * rendered image is the upload when it has that green and a default one
 * when it has the red border and black symbol of a GHS pictogram.
 *
 *   [1] PictogramHelper::pdfImage() / cleanPng() for every format the
 *       Pictograms page accepts: PNG truecolour, palette, palette with a
 *       transparent colour, with alpha, 16-bit, interlaced, with an sRGB
 *       chunk, with an iCCP profile (a synthetic one with the length,
 *       intent, adler32 and crc32 libpng reports as "known incorrect sRGB
 *       profile"); JPEG baseline, progressive, CMYK (Adobe) and with EXIF
 *       orientation 6; GIF with a transparent colour: '@' and an 8-bit RGB
 *       PNG (no alpha, no colour profile, not interlaced), a JPEG upload
 *       '@' and a baseline RGB JPEG (no EXIF, no colour profile), square,
 *       the upload's colours (green frame, black centre), transparent areas
 *       white, EXIF orientation applied; no PHP warning escapes; a 1200 x
 *       600 upload is 400 x 400 with white bands above and below; the same
 *       string again for the same file (cached), a new one after a new
 *       upload; a broken upload prints the default on a label, with a
 *       logged warning; getWebPath() / hasCustomUpload() follow the upload;
 *   [2] labels: the upload prints, as a DeviceRGB image whose pixels are the
 *       upload's, and the other pictograms stay the defaults, embedded once
 *       each, on: a template label (OL835 and OL575WR), the legacy big and
 *       small labels, the Spanish (Mexico / South America) label, the Prop
 *       65 warning of a template label (PROP65 upload: pdfImage('PROP65'),
 *       source check; a broken PROP65.png prints the default symbol, logged,
 *       the label renders; an iCCP PNG and an EXIF JPEG print, no warning,
 *       the JPEG turned as EXIF says); every format of [1] on a legacy label
 *       and on the Spanish label;
 *   [3] removing the upload (deleteCustomUpload()) brings the default back
 *       on the label and the SDS;
 *   [4] no uploads: pdfImage() is the default file (getPngPath()) for every
 *       code and pdfImageType() PNG, as Image() was always called (the
 *       labels stay byte for byte the same; the render comparison checks
 *       that); a label and the SDS print the six default pictograms;
 *   [5] without GD (assumeGd(false)): a JPEG or a plain PNG upload is
 *       passed as its file with its real type (JPG, PNG; never PNG for a
 *       JPEG) and a label renders with it; a GIF and an interlaced PNG
 *       print the default pictogram, with a logged warning; never an
 *       exception;
 *   [6] size: a photo-like 800 x 800 JPEG upload is converted to a 400 x
 *       400 baseline JPEG no larger than the upload, and a label sheet
 *       embeds it once, at 300 dpi of its printed size;
 *   [7] pixel size: an 8000 x 8000 upload (a 100 KB file) is not decoded
 *       (more than 25 megapixels): the default prints on the label, logged,
 *       the label renders without the memory a decode takes; one that needs
 *       more memory than the PHP memory limit leaves prints the default,
 *       logged, and the same upload prints once the memory is there;
 *   [8] the SDS as before: PDFService takes every pictogram (Section 2,
 *       the Section 8 PPE row, the Section 15 Prop 65 symbol) from
 *       getPngPath() and passes it to Image() as it always has, never the
 *       labels' pdfImage() / pdfImageType() (source check); getPngPath() is
 *       the upload's own file (.png, else .jpg, else .gif), else the
 *       default, else ''; the SDS prints a PNG, a JPEG and a GIF upload in
 *       Section 2 (TCPDF 7 reads the type from the file) and PPE-hand and
 *       PROP65 uploads in Sections 8 and 15, as the upload's own file (a
 *       1200 x 600 upload is embedded at 1200 x 600, not converted).
 *
 * Run (PHP 8.4, production):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/PictogramUploadTest.php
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
use SDS\Services\PDFService;
use SDS\Services\PdfTextMetrics;
use SDS\Services\PictogramHelper;
use SDS\Services\SpanishLabel;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);
$errorLog = (string) tempnam(sys_get_temp_dir(), 'picto');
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

// The temporary upload folder: under storage/ (TCPDF 7 reads files from
// public/, resources/ and storage/ only, K_ALLOWED_PATHS), removed at the end.
$uploadDir = $basePath . '/storage/temp/pictogram-upload-test-' . getmypid();
@mkdir($uploadDir, 0777, true);
PictogramHelper::useUploadDir($uploadDir);
register_shutdown_function(static function () use ($uploadDir): void {
    PictogramHelper::useUploadDir(null);
    foreach ((array) glob($uploadDir . '/*') as $f) {
        @unlink((string) $f);
    }
    @rmdir($uploadDir);
});

// ---------------------------------------------------------------------
//  Test uploads
// ---------------------------------------------------------------------

const GREEN   = [0, 170, 60];
const MAGENTA = [220, 0, 200];

/**
 * A 120 x 120 test pictogram: a green frame 15 px wide, a black centre
 * square (40-79) and between them white, or transparent when $transparent
 * (truecolour with alpha, or palette with a transparent colour).
 */
function testImage(bool $palette = false, bool $transparent = false): \GdImage
{
    $im = $palette ? imagecreate(120, 120) : imagecreatetruecolor(120, 120);
    if ($transparent && !$palette) {
        imagealphablending($im, false);
        imagesavealpha($im, true);
        $ring = imagecolorallocatealpha($im, 255, 0, 0, 127);   // fully transparent (red if alpha were dropped)
    } else {
        $ring = imagecolorallocate($im, $transparent ? 255 : 255, $transparent ? 0 : 255, $transparent ? 0 : 255);
        if ($transparent) {
            imagecolortransparent($im, $ring);
        }
    }
    imagefilledrectangle($im, 0, 0, 119, 119, imagecolorallocate($im, ...GREEN));
    imagefilledrectangle($im, 15, 15, 104, 104, $ring);
    imagefilledrectangle($im, 40, 40, 79, 79, imagecolorallocate($im, 0, 0, 0));
    return $im;
}

function gdBytes(\GdImage $im, string $type, bool $interlace = false): string
{
    imageinterlace($im, $interlace);
    ob_start();
    match ($type) {
        'png'  => imagepng($im),
        'jpeg' => imagejpeg($im, null, 92),
        'gif'  => imagegif($im),
    };
    return (string) ob_get_clean();
}

function pngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/** $png with $chunk inserted right after IHDR (8-byte signature + 25-byte IHDR chunk). */
function afterIhdr(string $png, string $chunk): string
{
    return substr($png, 0, 33) . $chunk . substr($png, 33);
}

/** testImage() as a 16-bit RGB PNG (GD writes 8-bit only): each sample v as v * 257. */
function png16(): string
{
    $im = testImage();
    $raw = '';
    for ($y = 0; $y < 120; $y++) {
        $raw .= "\0";
        for ($x = 0; $x < 120; $x++) {
            $c = imagecolorat($im, $x, $y);
            $raw .= pack('nnn', (($c >> 16) & 0xFF) * 257, (($c >> 8) & 0xFF) * 257, ($c & 0xFF) * 257);
        }
    }
    return "\x89PNG\r\n\x1A\n" . pngChunk('IHDR', pack('NNCCCCC', 120, 120, 16, 2, 0, 0, 0))
        . pngChunk('IDAT', (string) gzcompress($raw)) . pngChunk('IEND', '');
}

/**
 * A synthetic ICC profile (header, no tags, filler) of 3144 bytes,
 * perceptual intent, with the adler32 (f784f3fb) and crc32 (182ea552) by
 * which libpng recognises the broken HP/Microsoft sRGB v2 profile and warns
 * "iCCP: known incorrect sRGB profile" (png.c, png_sRGB_checks). Made for
 * this test (no bytes of that profile); zlib, base64.
 */
function knownIncorrectSrgbProfile(): string
{
    return (string) gzuncompress(base64_decode(
        'eNpjYODxyMvPS2USYGDIzSspCnJ3UoiIjFJgQAKJycUFDHjBt2sMjCD6si4DGSCFaiA1KRVCQhhwNhpCVoPMQDMK2ZxRQBr4PxjArNF4GAUjF/SMBsEoGAWjYBTQFCQPT2/ZkqIYAPeE8/s='
    ));
}

/**
 * A 48 x 48 CMYK JPEG (Adobe APP14, as Photoshop writes them) made for this
 * test with Pillow: testImage() at 48 px (the green frame 6 px, the black
 * centre 16-31, white between). base64.
 */
function cmykJpeg(): string
{
    return (string) base64_decode(
        '/9j/7gAOQWRvYmUAZAAAAAAA/9sAQwAFAwQEBAMFBAQEBQUFBgcMCAcHBwcPCwsJDBEPEhIRDxERExYcFxMUGhURERghGBodHR8f'
        . 'HxMXIiQiHiQcHh8e/8AAFAgAMAAwBEMRAE0RAFkRAEsRAP/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIB'
        . 'AwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZH'
        . 'SElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV'
        . '1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/aAA4EQwBNAFkASwAAPwD5M8E+Ftd8aeJ7Twz4Zsft+rXm/wCz2/mpHv2Izt8zkKMK'
        . 'rHkjp616Zptjdajex2VlF5s8mdibgM4BJ5PHQGvJvCugav4o1620LQrT7XqNzu8mHzFTdtUu3zOQowqk8ntX2XXpn/DLnx2/6Eb/'
        . 'AMq1l/8AHq2f+EJ8T/8AQM/8jx//ABVd1/woL4tf9Cn/AOVG1/8AjtFH/DLnx2/6Eb/yrWX/AMeo/wCEJ8T/APQM/wDI8f8A8VR/'
        . 'woL4tf8AQp/+VG1/+O0Uf8MufHb/AKEb/wAq1l/8eo/4QnxP/wBAz/yPH/8AFUf8KC+LX/Qp/wDlRtf/AI7RR/wy58dv+hG/8q1l'
        . '/wDHqP8AhCfE/wD0DP8AyPH/APFUf8KC+LX/AEKf/lRtf/jtFeZ+NvC2u+C/E934Z8TWP2DVrPZ9ot/NSTZvRXX5kJU5VlPBPX1r'
        . 'G1KxutOvZLK9i8qePG9NwOMgEcjjoRXC+KtA1fwvr1zoWu2n2TUbbb50PmK+3codfmQlTlWB4PeivTP2Jf8Ak53wj/2+/wDpFPWz'
        . '8Nv+R0sP+2n/AKLau6/ZY/5Lx4c/7ev/AElmor9Mq9mr7qooooooooooooor8zf22v8Ak53xd/25f+kUFeM/En/kdL//ALZ/+i1r'
        . '4V/an/5Lx4j/AO3X/wBJYaKP2Jf+TnfCP/b7/wCkU9Hw2/5HSw/7af8AotqP2WP+S8eHP+3r/wBJZqK/TKvZq+6qK/Gevxnr8Z6K'
        . 'KKKK/Ziv2Yr9mKK/M39tr/k53xd/25f+kUFeM/En/kdL/wD7Z/8Aota+Ff2p/wDkvHiP/t1/9JYaKP2Jf+TnfCP/AG+/+kU9Hw2/'
        . '5HSw/wC2n/otqP2WP+S8eHP+3r/0lmor9Mq9mr7qor8Z6/Gevxnooooor9mK/Ziv2Yor8zf22v8Ak53xd/25f+kUFeM/En/kdL//'
        . 'ALZ/+i1r4V/an/5Lx4j/AO3X/wBJYaKP2Jf+TnfCP/b7/wCkU9Hw2/5HSw/7af8AotqP2WP+S8eHP+3r/wBJZqK/TKvZq+6qKKKK'
        . 'KKKKKKKKK/M39tr/AJOd8Xf9uX/pFBXjPxJ/5HS//wC2f/ota+Ff2p/+S8eI/wDt1/8ASWGivM/BPinXfBfie08TeGb77Bq1nv8A'
        . 's9x5SSbN6MjfK4KnKsw5B6+tY2m311p17He2UvlTx52PtBxkEHg8dCa4Xwrr+r+F9ettd0K7+yajbbvJm8tX27lKN8rgqcqxHI70'
        . 'V6Z/w1H8dv8Aoef/ACk2X/xmtn/hNvE//QT/APIEf/xNd1/wv34tf9DZ/wCU61/+NUUf8NR/Hb/oef8Ayk2X/wAZo/4TbxP/ANBP'
        . '/wAgR/8AxNH/AAv34tf9DZ/5TrX/AONUUf8ADUfx2/6Hn/yk2X/xmj/hNvE//QT/APIEf/xNH/C/fi1/0Nn/AJTrX/41RR/w1H8d'
        . 'v+h5/wDKTZf/ABmj/hNvE/8A0E//ACBH/wDE0f8AC/fi1/0Nn/lOtf8A41RXmfjbxTrvjTxPd+JvE199v1a82faLjykj37EVF+VA'
        . 'FGFVRwB09axtSvrrUb2S9vZfNnkxvfaBnAAHA46AVwvirX9X8Ua9c67rt39r1G52+dN5apu2qEX5UAUYVQOB2or/2Q=='
    );
}

/** $jpeg with an APP1 Exif segment (big-endian TIFF, IFD0 with Orientation = $orientation) after SOI. */
function withExifOrientation(string $jpeg, int $orientation): string
{
    $tiff = 'MM' . pack('n', 42) . pack('N', 8) . pack('n', 1)
        . pack('nnN', 0x0112, 3, 1) . pack('n', $orientation) . "\0\0" . pack('N', 0);
    $body = "Exif\0\0" . $tiff;
    return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($body) + 2) . $body . substr($jpeg, 2);
}

/**
 * A 120 x 80 (landscape as stored) JPEG: green frame 10 px, a magenta
 * block at the stored top-left (12-31, 12-31), white elsewhere, tagged
 * EXIF orientation 6 (shown turned 90 degrees clockwise: 80 x 120, the
 * magenta block at the top-right).
 */
function exifJpeg(): string
{
    $im = imagecreatetruecolor(120, 80);
    imagefilledrectangle($im, 0, 0, 119, 79, imagecolorallocate($im, ...GREEN));
    imagefilledrectangle($im, 10, 10, 109, 69, imagecolorallocate($im, 255, 255, 255));
    imagefilledrectangle($im, 12, 12, 31, 31, imagecolorallocate($im, ...MAGENTA));
    return withExifOrientation(gdBytes($im, 'jpeg'), 6);
}

/**
 * An 800 x 800 JPEG like a photo or scan of a pictogram (quality 90): the
 * green frame 100 px wide and grey noise inside it, which compresses as
 * badly as a photo does. Seeded: the same bytes every run.
 */
function photoJpeg(): string
{
    mt_srand(20261218);
    $im = imagecreatetruecolor(800, 800);
    imagefilledrectangle($im, 0, 0, 799, 799, imagecolorallocate($im, ...GREEN));
    for ($y = 100; $y < 700; $y++) {
        for ($x = 100; $x < 700; $x++) {
            $v = mt_rand(0, 255);
            imagesetpixel($im, $x, $y, ($v << 16) | ($v << 8) | $v);
        }
    }
    ob_start();
    imagejpeg($im, null, 90);
    return (string) ob_get_clean();
}

/**
 * A $w x $h palette PNG like testImage() (the green frame an eighth of the
 * width, white, the black centre third), written row by row: GD would hold
 * the whole picture in memory to make it. A few KB to 100 KB.
 */
function bigPng(int $w, int $h): string
{
    $f = intdiv($w, 8);
    $c1 = intdiv($w, 3);
    $c2 = 2 * intdiv($w, 3);
    $frame = "\0" . str_repeat("\1", $w);
    $ring = "\0" . str_repeat("\1", $f) . str_repeat("\0", $w - 2 * $f) . str_repeat("\1", $f);
    $centre = "\0" . str_repeat("\1", $f) . str_repeat("\0", $c1 - $f) . str_repeat("\2", $c2 - $c1) . str_repeat("\0", $w - $f - $c2) . str_repeat("\1", $f);
    $z = deflate_init(ZLIB_ENCODING_DEFLATE);
    $idat = '';
    for ($y = 0; $y < $h; $y++) {
        $row = ($y < $f || $y >= $h - $f) ? $frame : (($y >= intdiv($h, 3) && $y < 2 * intdiv($h, 3)) ? $centre : $ring);
        $idat .= deflate_add($z, $row, ZLIB_NO_FLUSH);
    }
    $idat .= deflate_add($z, '', ZLIB_FINISH);
    return "\x89PNG\r\n\x1A\n" . pngChunk('IHDR', pack('NNCCCCC', $w, $h, 8, 3, 0, 0, 0))
        . pngChunk('PLTE', "\xFF\xFF\xFF" . pack('CCC', ...GREEN) . "\0\0\0")
        . pngChunk('IDAT', $idat) . pngChunk('IEND', '');
}

$truecolourPng = gdBytes(testImage(), 'png');
$variants = [
    'PNG truecolour'                    => ['png', $truecolourPng],
    'PNG palette'                       => ['png', gdBytes(testImage(true), 'png')],
    'PNG palette, transparent colour'   => ['png', gdBytes(testImage(true, true), 'png')],
    'PNG with alpha'                    => ['png', gdBytes(testImage(false, true), 'png')],
    'PNG 16-bit'                        => ['png', png16()],
    'PNG interlaced'                    => ['png', gdBytes(testImage(), 'png', true)],
    'PNG with an sRGB chunk'            => ['png', afterIhdr($truecolourPng, pngChunk('sRGB', "\0") . pngChunk('gAMA', pack('N', 45455)))],
    'PNG iCCP known incorrect sRGB'     => ['png', afterIhdr($truecolourPng, pngChunk('iCCP', "ICC Profile\0\0" . gzcompress(knownIncorrectSrgbProfile())))],
    'JPEG baseline'                     => ['jpg', gdBytes(testImage(), 'jpeg')],
    'JPEG progressive'                  => ['jpg', gdBytes(testImage(), 'jpeg', true)],
    'JPEG CMYK'                         => ['jpg', cmykJpeg()],
    'JPEG EXIF orientation 6'           => ['jpg', exifJpeg()],
    'GIF transparent colour'            => ['gif', gdBytes(testImage(true, true), 'gif')],
];

/** Saves $bytes as the upload of $code, as AdminController::uploadPictogram() does (any other upload of the code removed). */
function upload(string $code, string $ext, string $bytes): void
{
    PictogramHelper::deleteCustomUpload($code);
    file_put_contents(PictogramHelper::getUploadDir() . '/' . $code . '.' . $ext, $bytes);
}

/** RGB of pixel ($x, $y) of $im. */
function rgb(\GdImage $im, int $x, int $y): array
{
    $c = imagecolorat($im, $x, $y);
    if (!imageistruecolor($im)) {
        $p = imagecolorsforindex($im, $c);
        return [$p['red'], $p['green'], $p['blue']];
    }
    return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
}

/**
 * The segments of JPEG $jpeg before its image data, by marker (0xC0 SOF0,
 * 0xC2 progressive SOF2, 0xE1 APP1 Exif, 0xE2 APP2 ICC, 0xEE APP14 Adobe
 * ...): marker => segment body. [] when it is not a JPEG.
 *
 * @return array<int,string>
 */
function jpegMarkers(string $jpeg): array
{
    if (!str_starts_with($jpeg, "\xFF\xD8")) {
        return [];
    }
    $out = [];
    for ($p = 2; $p + 4 <= strlen($jpeg) && $jpeg[$p] === "\xFF";) {
        $m = ord($jpeg[$p + 1]);
        if ($m === 0xDA || $m === 0xD9) {
            break;
        }
        $len = unpack('n', substr($jpeg, $p + 2, 2))[1];
        $out[$m] ??= substr($jpeg, $p + 4, $len - 2);
        $p += 2 + $len;
    }
    return $out;
}

function near(array $c, array $want, int $tol = 60): bool
{
    return abs($c[0] - $want[0]) <= $tol && abs($c[1] - $want[1]) <= $tol && abs($c[2] - $want[2]) <= $tol;
}

/** Shares of green-frame, red and dark samples in image $png (about 120 x 120 samples); null when GD cannot read it. */
function colourShares(?string $png): ?array
{
    $im = $png === null ? false : @imagecreatefromstring($png);
    if ($im === false) {
        return null;
    }
    $green = $red = $dark = $seen = 0;
    $w = imagesx($im);
    $h = imagesy($im);
    $step = max(1, intdiv(max($w, $h), 120));
    for ($y = 0; $y < $h; $y += $step) {
        for ($x = 0; $x < $w; $x += $step) {
            $seen++;
            [$r, $g, $b] = rgb($im, $x, $y);
            $green += (int) ($g > 120 && $r < 90 && $b < 130 && $g - $r > 70);
            $red   += (int) ($r > 180 && $g < 80 && $b < 80);
            $dark  += (int) ($r < 90 && $g < 90 && $b < 90);
        }
    }
    return ['green' => $green / $seen, 'red' => $red / $seen, 'dark' => $dark / $seen];
}

/**
 * Whether image $png is a test upload (the green frame) / a default GHS
 * pictogram (red border, black symbol, no green; at 3 mm, 35 px, the
 * border is down to about 2% of the samples).
 */
function isUpload(?string $png): bool
{
    $s = colourShares($png);
    return $s !== null && $s['green'] >= 0.05;
}

function isDefaultGhs(?string $png): bool
{
    $s = colourShares($png);
    return $s !== null && $s['green'] < 0.005 && $s['red'] >= 0.015 && $s['dark'] >= 0.01;
}

/**
 * The image objects of $pdf (soft masks left out) as
 * [object => ['upload' => bool, 'default' => bool, 'cs' => colour space, 'filter' => ...]].
 *
 * @return array<int,array{upload:bool,default:bool,cs:string,filter:string,pw:int,ph:int}>
 */
function imageKinds(string $pdf): array
{
    $doc = PdfText::fromString($pdf);
    $out = [];
    foreach ($doc->imageObjects() as $num => $o) {
        if ($o['isMask']) {
            continue;
        }
        $png = $doc->imagePng($num);
        $out[$num] = ['upload' => isUpload($png), 'default' => isDefaultGhs($png), 'cs' => $o['colorspace'], 'filter' => $o['filter'], 'pw' => $o['pw'], 'ph' => $o['ph']];
    }
    return $out;
}

/** [uploads, default GHS pictograms, all images, colour spaces of the uploads] of $pdf. */
function imageCounts(string $pdf): array
{
    $k = imageKinds($pdf);
    $up = array_filter($k, static fn(array $i): bool => $i['upload']);
    return [count($up), count(array_filter($k, static fn(array $i): bool => $i['default'])), count($k), array_values(array_unique(array_column($up, 'cs')))];
}

/** Runs $fn and returns [result, the PHP warnings and notices it raised]. */
function quietly(callable $fn): array
{
    $msgs = [];
    set_error_handler(static function (int $no, string $msg) use (&$msgs): bool {
        $msgs[] = $msg;
        return true;
    });
    try {
        $result = $fn();
    } finally {
        restore_error_handler();
    }
    return [$result, $msgs];
}

function logText(string $file): string
{
    return (string) @file_get_contents($file);
}

// ---------------------------------------------------------------------
//  Fixtures
// ---------------------------------------------------------------------

$en      = SdsFixture::localise(SdsFixture::base(), 'en');
$danger  = SdsFixture::danger($en);   // GHS02, GHS05, GHS06, GHS07, GHS08, GHS09
$esDanger = SdsFixture::ghsInLanguage(SdsFixture::danger(SdsFixture::localise(SdsFixture::base(), 'es')), 'es');
$fg = ['product_code' => 'TEST-001', 'description' => 'Smoke Test Ink', 'id' => 1];
$ol835 = ['name' => 'OL835', 'label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6, 'margin_left' => '31.7500', 'margin_top' => '17.4625',
    'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'];
$ol575 = ['name' => 'OL575WR', 'label_width' => '95.2500', 'label_height' => '61.9125', 'cols' => 2, 'rows' => 4, 'margin_left' => '11.1125', 'margin_top' => '11.1125',
    'h_spacing' => '3.1750', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":100,"height":8},"signal_word":{"x":0,"y":9,"width":100,"height":6},"pictograms":{"x":0,"y":15,"width":100,"height":10},"hazard_statements":{"x":0,"y":25,"width":100,"height":30},"precautionary_statements":{"x":0,"y":56,"width":100,"height":30},"net_weight":{"x":70,"y":0,"width":19,"height":8},"supplier_info":{"x":0,"y":87,"width":100,"height":13},"color_block":{"x":90,"y":1,"width":9,"height":12}}'];
$lot = '2412170001';
$esHeader = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.',
    'importer_address' => "AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO",
    'product_code' => 'R1055', 'lot' => $lot, 'manufacture_date' => (string) SpanishLabel::lotDate($lot), 'net_kg' => '22.68'];

// The labels print pdfImage(); the SDS prints getPngPath(), as it always
// has ([8]).
$renders = [
    'template label OL835'      => static fn(): string => (new LabelPDFService())->generateFromTemplate($danger, $fg, '240002', $ol835, 2, '1 kg', false, 'none'),
    'template label OL575WR'    => static fn(): string => (new LabelPDFService())->generateFromTemplate($danger, $fg, '240002', $ol575, 4, '1 kg', false, 'yellow'),
    'legacy big label'          => static fn(): string => (new LabelPDFService())->generate($danger, $fg, 'LOT-24-0002', 'big', 4, '1 kg'),
    'legacy small label'        => static fn(): string => (new LabelPDFService())->generate($danger, $fg, 'LOT-24-0002', 'small', 6, '1 kg'),
    'Spanish label'             => static fn(): string => (new LabelPDFService())->generateSpanishFromTemplate($esDanger, $ol835, 2, $esHeader),
];
$sds = static fn(): string => (new PDFService())->generateString($danger);

// ---------------------------------------------------------------------
echo "[4] No uploads: the default files, as before\n";
$same = [];
foreach (PictogramHelper::ALL_CODES as $code) {
    if (PictogramHelper::pdfImage($code) !== PictogramHelper::getPngPath($code)
        || PictogramHelper::pdfImage($code) !== $basePath . '/public/assets/pictograms/png/' . $code . '.png'
        || PictogramHelper::pdfImageType(PictogramHelper::pdfImage($code)) !== 'PNG'
        || PictogramHelper::hasCustomUpload($code)) {
        $same[] = $code;
    }
}
check($same === [], 'every code: pdfImage() is the default PNG file (getPngPath()), type PNG, no upload', $same);
[$counts, $warn] = quietly(static fn(): array => [imageCounts($renders['legacy small label']()), imageCounts($sds())]);
check($counts[0][0] === 0 && $counts[0][1] === 6 && $counts[1][0] === 0 && $counts[1][1] >= 6 && $warn === [],
    'legacy label and SDS print the six default pictograms', ['label' => $counts[0], 'sds' => $counts[1], 'warnings' => $warn]);

// ---------------------------------------------------------------------
echo "\n[1] pdfImage() / cleanPng() / cleanJpeg() for each format\n";
foreach ($variants as $name => [$ext, $bytes]) {
    upload('GHS02', $ext, $bytes);
    [$src, $warn] = quietly(static fn(): string => PictogramHelper::pdfImage('GHS02'));
    $img = str_starts_with($src, '@') ? substr($src, 1) : '';
    $im = $img === '' ? false : @imagecreatefromstring($img);
    $square = $im !== false && imagesx($im) === imagesy($im) && imagesx($im) <= PictogramHelper::UPLOAD_MAX_PX;
    if ($ext === 'jpg') {
        // A JPEG upload stays a JPEG: baseline (SOF0), 3 components (RGB), no Exif, ICC or Adobe (CMYK) segment.
        $form = 'baseline RGB JPEG without EXIF or profile';
        $markers = jpegMarkers($img);
        $sof = $markers[0xC0] ?? '';
        $ok = $square && PictogramHelper::pdfImageType($src) === 'JPG' && strlen($sof) >= 6 && ord($sof[5]) === 3
            && array_intersect(array_keys($markers), [0xC2, 0xE1, 0xE2, 0xEE]) === [];
        $parts = ['markers' => array_map(static fn(int $m): string => sprintf('%02X', $m), array_keys($markers))];
    } else {
        $form = '8-bit RGB PNG without alpha or profile';
        $ihdr = strlen($img) > 33 ? unpack('Nw/Nh/Cdepth/Ctype/Ccomp/Cfilter/Cinterlace', substr($img, 16, 13)) : [];
        $chunks = [];
        for ($p = 8; $p + 8 <= strlen($img);) {
            $len = unpack('N', substr($img, $p, 4))[1];
            $chunks[] = substr($img, $p + 4, 4);
            $p += 12 + $len;
        }
        $ok = $square && PictogramHelper::pdfImageType($src) === 'PNG' && ($ihdr['type'] ?? -1) === 2 && ($ihdr['depth'] ?? 0) === 8 && ($ihdr['interlace'] ?? 1) === 0
            && array_intersect($chunks, ['tRNS', 'iCCP', 'sRGB', 'gAMA', 'cHRM', 'PLTE']) === [];
        $parts = ['ihdr' => $ihdr, 'chunks' => $chunks];
    }
    $looks = false;
    $detail = [];
    if ($im !== false) {
        $s = imagesx($im) / 120;
        $at = static fn(int $x, int $y): array => rgb($im, (int) round($x * $s), (int) round($y * $s));
        if ($name === 'JPEG EXIF orientation 6') {
            // Shown 80 x 120, centred on the 120 x 120 square (white bands at x 0-19 and 100-119):
            // the magenta block at the top-right, the frame green at the top-left corner.
            $detail = ['band' => $at(8, 60), 'frame' => $at(24, 60), 'magentaTR' => $at(78, 22), 'topLeft' => $at(36, 22)];
            $looks = near($detail['band'], [255, 255, 255], 20) && near($detail['frame'], GREEN) && near($detail['magentaTR'], MAGENTA) && near($detail['topLeft'], [255, 255, 255], 30);
        } else {
            $detail = ['frame' => $at(7, 60), 'ring' => $at(27, 60), 'centre' => $at(60, 60)];
            $looks = near($detail['frame'], GREEN) && near($detail['ring'], [255, 255, 255], 20) && near($detail['centre'], [0, 0, 0], 40);
        }
    }
    check($ok && $looks && $warn === [], "{$name}: {$form}, square, the upload's colours" . (str_contains($name, 'transparent') || str_contains($name, 'alpha') ? ', transparency white' : '') . ', no warning',
        $parts + ['px' => $detail, 'warnings' => $warn, 'src' => $img === '' ? $src : 'data']);
}
// Cached for the request; a new upload of the code is read again.
upload('GHS02', 'png', $truecolourPng);
$a = PictogramHelper::pdfImage('GHS02');
check($a === PictogramHelper::pdfImage('GHS02'), 'the same upload gives the same image string (one image object per document)');
upload('GHS02', 'jpg', $variants['JPEG baseline'][1]);
check(PictogramHelper::pdfImage('GHS02') !== $a && PictogramHelper::getWebPath('GHS02') === '/uploads/pictograms/GHS02.jpg' && PictogramHelper::hasCustomUpload('GHS02'),
    'a new upload of the code (JPEG) is read again; getWebPath() and hasCustomUpload() follow it', PictogramHelper::getWebPath('GHS02'));
// A large, wide upload: scaled to 400 px, white bands above and below.
$wide = imagecreatetruecolor(1200, 600);
imagefilledrectangle($wide, 0, 0, 1199, 599, imagecolorallocate($wide, ...GREEN));
$widePng = gdBytes($wide, 'png');
upload('GHS02', 'png', $widePng);
$im = imagecreatefromstring(substr(PictogramHelper::pdfImage('GHS02'), 1));
check(PictogramHelper::UPLOAD_MAX_PX === 400 && imagesx($im) === 400 && imagesy($im) === 400 && near(rgb($im, 200, 50), [255, 255, 255], 5) && near(rgb($im, 200, 200), GREEN, 10) && near(rgb($im, 200, 350), [255, 255, 255], 5),
    'a 1200 x 600 upload: 400 x 400, kept in proportion on a white square', [imagesx($im), imagesy($im), rgb($im, 200, 50), rgb($im, 200, 200)]);
// A broken upload: the default prints, with a warning in the error log.
upload('GHS02', 'png', "\x89PNG\r\n\x1A\nthis is not a picture");
[$src, $warn] = quietly(static fn(): string => PictogramHelper::pdfImage('GHS02'));
check($src === $basePath . '/public/assets/pictograms/png/GHS02.png' && $warn === [] && str_contains(logText($errorLog), 'Pictogram upload GHS02.png is not an image the PHP GD extension can read: the default pictogram prints instead.'),
    'a broken upload: the default pictogram, a warning in the PHP error log', ['src' => $src, 'log' => logText($errorLog)]);
[$lblBytes, $warn] = quietly($renders['legacy small label']);
[$n, $def] = imageCounts($lblBytes);
check($n === 0 && $def === 6 && $warn === [], 'a broken upload: the label renders with the default pictograms', [$n, $def, $warn]);

// ---------------------------------------------------------------------
echo "\n[2] Labels: the upload prints, the other pictograms stay the defaults\n";
upload('GHS02', 'jpg', $variants['JPEG baseline'][1]);
foreach ($renders as $what => $render) {
    [$pdf, $warn] = quietly($render);
    [$up, $def, $all, $cs] = imageCounts($pdf);
    check($up === 1 && $def === 5 && $all === 6 && $cs === ['DeviceRGB'] && $warn === [],
        "{$what}: the GHS02 upload prints (once, DeviceRGB), the five other pictograms are the defaults", ['upload' => $up, 'default' => $def, 'images' => $all, 'cs' => $cs, 'warnings' => $warn]);
}
// The Spanish label: the uploaded image where the pictograms go (its middle column).
$doc = PdfText::fromString($renders['Spanish label']());
$rects = LabelPDFService::spanishFieldRects(31.75, 17.4625, 152.4, 38.1);
$kinds = imageKinds($renders['Spanish label']());
$inColumn = array_filter($doc->images(1), static fn(array $i): bool => $i['y'] < 17.4625 + 38.1 && $i['x'] >= $rects['pictograms']['x'] - 0.01 && $i['x'] + $i['w'] <= $rects['pictograms']['x'] + $rects['pictograms']['w'] + 0.01);
$upPlaced = array_filter($inColumn, static fn(array $i): bool => $kinds[$i['obj']]['upload'] ?? false);
check(count($inColumn) === 6 && count($upPlaced) === 1, 'Spanish label: six pictograms in the middle column, one of them the upload', ['in column' => count($inColumn), 'upload' => count($upPlaced)]);

// A PROP65 upload on a label's Prop 65 warning.
upload('PROP65', 'gif', $variants['GIF transparent colour'][1]);
$p65Data = $danger;
$p65Data['prop65_result'] = ['requires_warning' => true, 'cancer_chemicals' => ['Carbon black'], 'repro_chemicals' => ['Toluene']];
$lblBytes = (new LabelPDFService())->generateFromTemplate($p65Data, $fg, '240002', $ol835, 1, '1 kg', false, 'none');
[$up, $def] = imageCounts($lblBytes);
check($up === 2 && $def === 5, 'OL835 label with a Prop 65 warning: the PROP65 upload and the GHS02 upload print, the five other GHS pictograms are the defaults', ['upload' => $up, 'default' => $def]);
PictogramHelper::deleteCustomUpload('PROP65');

// The Prop 65 symbol is pdfImage('PROP65') like the GHS pictograms (review 2026-12-18; a valid GIF
// prints either way): a PROP65 upload a label cannot print gives the default symbol, logged, never
// an exception that stops every label with a Prop 65 warning (getPngPath() passed the broken file
// to TCPDF); an iCCP PNG prints without a libpng warning and an EXIF JPEG turned as EXIF says.
$labelSource = (string) file_get_contents($basePath . '/src/Services/LabelPDFService.php');
check(substr_count($labelSource, "\$prop65Png = PictogramHelper::pdfImage('PROP65');") === 1 && !str_contains($labelSource, 'getPngPath('),
    "LabelPDFService.php: the Prop 65 symbol is PictogramHelper::pdfImage('PROP65'); no label prints getPngPath()");
PictogramHelper::deleteCustomUpload('GHS02');
$p65Label = static fn(): string => (new LabelPDFService())->generateFromTemplate($p65Data, $fg, '240002', $ol835, 1, '1 kg', false, 'none');
$imageSig = static function (string $pdf): array {
    $doc = PdfText::fromString($pdf);
    $objs = $doc->imageObjects();
    return array_map(static fn(array $i): array => [round($i['x'], 3), round($i['y'], 3), round($i['w'], 3), round($i['h'], 3), $i['pw'], $i['ph'],
        $objs[$i['obj']]['bytes'] ?? 0, md5((string) $doc->imagePng($i['obj']))], $doc->images(1));
};
$noUpload = $imageSig($p65Label());
$p65Cases = [
    'a broken PROP65.png (PNG signature, header cut short)' => ['png', "\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR\0\0\0"],
    'a broken PROP65.png (PNG signature, no picture)'       => ['png', "\x89PNG\r\n\x1A\nthis is not a picture"],
    'PROP65 as a PNG with an iCCP profile'                  => $variants['PNG iCCP known incorrect sRGB'],
    'PROP65 as a JPEG with EXIF orientation 6'              => $variants['JPEG EXIF orientation 6'],
];
foreach ($p65Cases as $what => [$ext, $bytes]) {
    upload('PROP65', $ext, $bytes);
    $logFrom = strlen(logText($errorLog));
    $error = null;
    try {
        [$pdf, $warn] = quietly($p65Label);
    } catch (\Throwable $e) {
        [$pdf, $warn, $error] = ['', [], get_class($e) . ': ' . $e->getMessage()];
    }
    $logged = substr(logText($errorLog), $logFrom);
    if (str_starts_with($what, 'a broken')) {
        $sig = $pdf === '' ? null : $imageSig($pdf);
        check($error === null && $warn === [] && $sig === $noUpload
            && str_contains($logged, 'Pictogram upload PROP65.png is not an image the PHP GD extension can read: the default pictogram prints instead.'),
            "OL835 label with a Prop 65 warning, {$what}: it renders, the default Prop 65 symbol prints (the images as with no upload), a warning in the PHP error log",
            ['error' => $error, 'warnings' => $warn, 'same images as no upload' => $sig === $noUpload, 'log' => $logged]);
        continue;
    }
    $ups = $pdf === '' ? [] : array_keys(array_filter(imageKinds($pdf), static fn(array $k): bool => $k['upload']));
    $im = count($ups) === 1 ? @imagecreatefromstring((string) PdfText::fromString($pdf)->imagePng($ups[0])) : false;
    $looks = false;
    $px = [];
    if ($im !== false) {
        $s = imagesx($im) / 120;
        $at = static fn(int $x, int $y): array => rgb($im, (int) round($x * $s), (int) round($y * $s));
        if (str_contains($what, 'EXIF')) {
            $px = ['band' => $at(8, 60), 'frame' => $at(24, 60), 'magentaTR' => $at(78, 22), 'topLeft' => $at(36, 22)];
            $looks = near($px['band'], [255, 255, 255], 20) && near($px['frame'], GREEN) && near($px['magentaTR'], MAGENTA) && near($px['topLeft'], [255, 255, 255], 30);
        } else {
            $px = ['frame' => $at(7, 60), 'ring' => $at(27, 60), 'centre' => $at(60, 60)];
            $looks = near($px['frame'], GREEN) && near($px['ring'], [255, 255, 255], 20) && near($px['centre'], [0, 0, 0], 40);
        }
    }
    check($error === null && $warn === [] && $looks && !str_contains($logged, 'PROP65'),
        "OL835 label with a Prop 65 warning, {$what}: the upload prints as the symbol" . (str_contains($what, 'EXIF') ? ', turned as EXIF says' : '') . ', no warning',
        ['error' => $error, 'uploads' => count($ups), 'px' => $px, 'warnings' => $warn, 'log' => $logged]);
}
PictogramHelper::deleteCustomUpload('PROP65');

// Every format on a legacy label and on the Spanish label.
foreach ($variants as $name => [$ext, $bytes]) {
    upload('GHS02', $ext, $bytes);
    [$pdfs, $warn] = quietly(static fn(): array => [$renders['legacy small label'](), $renders['Spanish label']()]);
    [$lUp, $lDef, , $lCs] = imageCounts($pdfs[0]);
    [$eUp, $eDef, , $eCs] = imageCounts($pdfs[1]);
    check($lUp === 1 && $lDef === 5 && $eUp === 1 && $eDef === 5 && $lCs === ['DeviceRGB'] && $eCs === ['DeviceRGB'] && $warn === [],
        "{$name}: prints on the legacy and the Spanish label (DeviceRGB), no warning", ['legacy' => [$lUp, $lDef, $lCs], 'Spanish' => [$eUp, $eDef, $eCs], 'warnings' => $warn]);
}

// ---------------------------------------------------------------------
echo "\n[3] Removing the upload brings the default back\n";
upload('GHS02', 'jpg', $variants['JPEG CMYK'][1]);
PictogramHelper::deleteCustomUpload('GHS02');
check(!PictogramHelper::hasCustomUpload('GHS02') && PictogramHelper::pdfImage('GHS02') === $basePath . '/public/assets/pictograms/png/GHS02.png'
    && PictogramHelper::getPngPath('GHS02') === $basePath . '/public/assets/pictograms/png/GHS02.png'
    && PictogramHelper::getWebPath('GHS02') === '/assets/pictograms/png/GHS02.png', 'after deleteCustomUpload(): pdfImage(), getPngPath() and getWebPath() are the default again');
[$up1, $def1, $all1] = imageCounts($renders['legacy big label']());
[$up2, $def2] = imageCounts($sds());
check($up1 === 0 && $def1 === 6 && $all1 === 6 && $up2 === 0 && $def2 === 6, 'label and SDS print the six default pictograms again', [[$up1, $def1, $all1], [$up2, $def2]]);

// ---------------------------------------------------------------------
echo "\n[5] Without GD: the real type, or the default with a warning\n";
PictogramHelper::assumeGd(false);
upload('GHS02', 'jpg', $variants['JPEG baseline'][1]);
$src = PictogramHelper::pdfImage('GHS02');
check($src === $uploadDir . '/GHS02.jpg' && PictogramHelper::pdfImageType($src) === 'JPG', 'JPEG upload: passed as its file, type JPG', [$src, PictogramHelper::pdfImageType($src)]);
try {
    [$up, $def] = imageCounts($renders['legacy small label']());
    check($up === 1 && $def === 5, 'JPEG upload: the label renders with it', [$up, $def]);
} catch (\Throwable $e) {
    check(false, 'JPEG upload without GD: the label renders', get_class($e) . ': ' . $e->getMessage());
}
upload('GHS02', 'png', $truecolourPng);
// An upload named .png that is a JPEG (the page names it by its content, but a file put there by hand) still gets its real type.
check(PictogramHelper::pdfImageType(PictogramHelper::pdfImage('GHS02')) === 'PNG', 'plain PNG upload: passed as its file, type PNG');
file_put_contents($uploadDir . '/GHS02.png', $variants['JPEG baseline'][1]);
check(PictogramHelper::pdfImageType(PictogramHelper::pdfImage('GHS02')) === 'JPG', 'a JPEG saved as GHS02.png: type JPG, read from the file, not its name');
foreach (['GIF transparent colour' => 'gif', 'PNG interlaced' => 'png'] as $name => $ext) {
    upload('GHS02', $ext, $variants[$name][1]);
    $src = PictogramHelper::pdfImage('GHS02');
    try {
        [$up, $def] = imageCounts($renders['legacy small label']());
        $rendered = $up === 0 && $def === 6;
    } catch (\Throwable $e) {
        $rendered = false;
    }
    check($src === $basePath . '/public/assets/pictograms/png/GHS02.png' && $rendered
        && str_contains(logText($errorLog), 'Pictogram upload GHS02.' . $ext . ' needs the PHP GD extension to print (a GIF or an interlaced PNG): the default pictogram prints instead.'),
        "{$name}: the default pictogram prints, a warning in the PHP error log, the label renders", $src);
}
PictogramHelper::assumeGd(null);
PictogramHelper::deleteCustomUpload('GHS02');

// ---------------------------------------------------------------------
echo "\n[6] Size: a JPEG upload stays a JPEG, at most 400 px; a label embeds it at 300 dpi\n";
$photo = photoJpeg();
upload('GHS02', 'jpg', $photo);
$src = PictogramHelper::pdfImage('GHS02');
$img = str_starts_with($src, '@') ? substr($src, 1) : '';
$info = $img === '' ? false : @getimagesizefromstring($img);
$markers = jpegMarkers($img);
check(is_array($info) && $info[0] === 400 && $info[1] === 400 && $info[2] === IMAGETYPE_JPEG && isset($markers[0xC0]) && strlen($img) <= strlen($photo),
    'a photo-like 800 x 800 JPEG upload: a 400 x 400 baseline JPEG, no larger than the upload', ['size' => is_array($info) ? [$info[0], $info[1]] : null, 'bytes' => strlen($img), 'upload' => strlen($photo)]);
[$lblBytes, $warn] = quietly($renders['legacy small label']);
$up = array_values(array_filter(imageKinds($lblBytes), static fn(array $k): bool => $k['upload']));
check(count($up) === 1 && $up[0]['pw'] === $up[0]['ph'] && $up[0]['pw'] <= 60 && $warn === [],
    'the legacy small label sheet (6 labels) embeds it once, at no more than 300 dpi of its 5 mm (60 px)', ['images' => $up, 'warnings' => $warn]);
PictogramHelper::deleteCustomUpload('GHS02');

// ---------------------------------------------------------------------
echo "\n[7] Pixel size: an upload too large to decode prints the default\n";
$shown = static fn(string $src): string => str_starts_with($src, '@') ? 'the converted upload' : $src;
$huge = bigPng(8000, 8000);
upload('GHS02', 'png', $huge);
gc_collect_cycles();
$before = memory_get_usage();
memory_reset_peak_usage();
[$src, $warn] = quietly(static fn(): string => PictogramHelper::pdfImage('GHS02'));
[$lblBytes, $warnLbl] = quietly($renders['legacy small label']);
$rise = memory_get_peak_usage() - $before;
[$n, $def] = imageCounts($lblBytes);
check($src === $basePath . '/public/assets/pictograms/png/GHS02.png' && $warn === [] && $warnLbl === [] && $n === 0 && $def === 6
    && str_contains(logText($errorLog), 'Pictogram upload GHS02.png is 8000 x 8000 px (64.0 megapixels), more than the 25 megapixels a pictogram may have: the default pictogram prints instead.'),
    'an 8000 x 8000 PNG (' . round(strlen($huge) / 1024) . ' KB): not decoded, the default pictogram prints on the label, a warning in the PHP error log', ['src' => $shown($src), 'label' => [$n, $def], 'warnings' => [$warn, $warnLbl]]);
check($rise < 64 * 1024 * 1024, 'the label renders without decoding it (memory peak rose by less than 64 MB; a decode takes over 300 MB)', round($rise / 1048576, 1) . ' MB');
// Within the pixel limit, but more than the memory limit leaves: refused; with the memory there, it prints.
$mid = bigPng(2000, 2000);
upload('GHS02', 'png', $mid);
$limit = (string) ini_get('memory_limit');
ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
[$src, $warn] = quietly(static fn(): string => PictogramHelper::pdfImage('GHS02'));
ini_set('memory_limit', $limit);
check($src === $basePath . '/public/assets/pictograms/png/GHS02.png' && $warn === []
    && str_contains(logText($errorLog), 'Pictogram upload GHS02.png is 2000 x 2000 px (4.0 megapixels), too large to convert within the PHP memory limit ('),
    'a 2000 x 2000 PNG with 16 MB of memory left (it needs 20 MB): the default pictogram, a warning in the PHP error log', ['src' => $shown($src), 'warnings' => $warn]);
PictogramHelper::useUploadDir($uploadDir);   // a new request: nothing cached
[$src, $warn] = quietly(static fn(): string => PictogramHelper::pdfImage('GHS02'));
check(str_starts_with($src, "@\x89PNG") && $warn === [] && isUpload(substr($src, 1)), 'the same upload with the memory there: it prints (400 x 400)', ['src' => substr($src, 0, 5), 'warnings' => $warn]);
PictogramHelper::deleteCustomUpload('GHS02');

// ---------------------------------------------------------------------
echo "\n[8] The SDS: getPngPath(), the upload's own file, as it always has\n";
// Source: PDFService prints every pictogram from getPngPath() (Section 2,
// the PPE row of Section 8, the Prop 65 symbol of Section 15), and passes
// it to Image() with type PNG, as it always has; never the labels'
// pdfImage() / pdfImageType().
$pdfService = (string) file_get_contents($basePath . '/src/Services/PDFService.php');
$imageArgs = preg_match_all('/->Image\((.*)\);/', $pdfService, $m) ? $m[1] : [];
$pictoImages = array_values(array_filter($imageArgs, static fn(string $a): bool => preg_match('/^\$(pngPath|item\[\'png\'\]|prop65Png),/', $a) === 1));
check(!str_contains($pdfService, 'pdfImage') && substr_count($pdfService, 'PictogramHelper::getPngPath(') === 4
    && count($pictoImages) === 3 && array_filter($pictoImages, static fn(string $a): bool => !str_ends_with($a, ", 'PNG'")) === [],
    'PDFService.php: every pictogram from getPngPath() (4 calls), Image() with type PNG (3 calls), no pdfImage() / pdfImageType()',
    ['getPngPath' => substr_count($pdfService, 'PictogramHelper::getPngPath('), 'Image' => $pictoImages]);

// getPngPath(): the upload's own file (.png, else .jpg, else .gif), else the default, else ''.
$default = $basePath . '/public/assets/pictograms/png/GHS02.png';
upload('GHS02', 'gif', $variants['GIF transparent colour'][1]);
$asGif = PictogramHelper::getPngPath('GHS02');
file_put_contents($uploadDir . '/GHS02.jpg', $variants['JPEG baseline'][1]);   // two uploads, put there by hand
$asJpg = PictogramHelper::getPngPath('GHS02');
file_put_contents($uploadDir . '/GHS02.png', $truecolourPng);
$asPng = PictogramHelper::getPngPath('GHS02');
PictogramHelper::deleteCustomUpload('GHS02');
check($asGif === $uploadDir . '/GHS02.gif' && $asJpg === $uploadDir . '/GHS02.jpg' && $asPng === $uploadDir . '/GHS02.png'
    && PictogramHelper::getPngPath('GHS02') === $default && PictogramHelper::getPngPath('GHS99') === '',
    'getPngPath(): the upload file as it is (.png, else .jpg, else .gif), else the default, else \'\'', [$asGif, $asJpg, $asPng, PictogramHelper::getPngPath('GHS02'), PictogramHelper::getPngPath('GHS99')]);

// The SDS prints the upload in Section 2 (TCPDF 7 reads its type from the file).
$sdsRow = static function (string $pdf): array {
    $kinds = imageKinds($pdf);
    $row = array_values(array_filter(PdfText::fromString($pdf)->images(1), static fn(array $i): bool => abs($i['w'] - 14) < 0.01 && abs($i['h'] - 14) < 0.01));
    return array_map(static fn(array $i): string => ($kinds[$i['obj']]['upload'] ?? false) ? 'upload' : (($kinds[$i['obj']]['default'] ?? false) ? 'default' : 'other'), $row);
};
$formats = PdfTextMetrics::isTcpdf7() ? ['PNG truecolour', 'JPEG baseline', 'GIF transparent colour'] : ['PNG truecolour'];
foreach ($formats as $name) {
    upload('GHS02', $variants[$name][0], $variants[$name][1]);
    [$pdf, $warn] = quietly($sds);
    $row = $sdsRow($pdf);
    check($row === ['upload', 'default', 'default', 'default', 'default', 'default'] && $warn === [],
        "SDS, GHS02 uploaded as {$name}: Section 2 prints the upload in its place and the five defaults, no warning", ['row' => $row, 'warnings' => $warn]);
}
// The upload's own file, not the labels' converted copy.
$wide = imagecreatetruecolor(1200, 600);
imagefilledrectangle($wide, 0, 0, 1199, 599, imagecolorallocate($wide, ...GREEN));
upload('GHS02', 'png', gdBytes($wide, 'png'));
$up = array_values(array_filter(imageKinds($sds()), static fn(array $k): bool => $k['upload']));
check(count($up) === 1 && $up[0]['pw'] === 1200 && $up[0]['ph'] === 600,
    'a 1200 x 600 PNG upload: the SDS embeds the upload\'s own file (1200 x 600), not the labels\' converted copy (400 x 400)', $up);
PictogramHelper::deleteCustomUpload('GHS02');

// PPE and Prop 65 uploads: the Section 8 PPE row and the Section 15 symbol.
upload('PPE-hand', 'png', $variants['PNG with alpha'][1]);
upload('PROP65', 'png', $truecolourPng);
$bySize = static function (PdfText $d, array $kinds, float $mm): array {
    $out = [];
    foreach ($d->images() as $i) {
        if (abs($i['w'] - $mm) < 0.01 && abs($i['h'] - $mm) < 0.01) {
            $out[] = $kinds[$i['obj']]['upload'] ?? false;
        }
    }
    return $out;
};
[$sdsBytes, $warn] = quietly($sds);
$sdsKinds = imageKinds($sdsBytes);
$sdsDoc = PdfText::fromString($sdsBytes);
$ppe = $bySize($sdsDoc, $sdsKinds, 12.0);
$p65 = $bySize($sdsDoc, $sdsKinds, 10.0);
check(count($ppe) === 3 && count(array_filter($ppe)) === 1 && $p65 === [true] && $warn === [],
    'SDS: the PPE-hand upload in the Section 8 PPE row (1 of 3), the PROP65 upload as the Section 15 symbol', ['ppe' => $ppe, 'prop65' => $p65, 'warnings' => $warn]);
PictogramHelper::deleteCustomUpload('PPE-hand');
PictogramHelper::deleteCustomUpload('PROP65');

echo "\n{$checks} checks, {$failures} failures\n";
@unlink($errorLog);
exit($failures === 0 ? 0 : 1);
