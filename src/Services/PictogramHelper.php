<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;

/**
 * PictogramHelper — Resolves pictogram images for PDF and preview rendering.
 *
 * Lookup order:
 *   1. Admin-uploaded file:  /public/uploads/pictograms/{CODE}.png (or .jpg/.gif)
 *   2. Default shipped file: /public/assets/pictograms/png/{CODE}.png
 *
 * The SDS (PDFService: Section 2, the Section 8 PPE row, the Section 15
 * Prop 65 symbol) prints getPngPath(), the upload's file as it is, as it
 * always has (owner, 2026-12-18: "The pictograms on the SDS were already
 * using the uploaded ones"). The GHS labels (template, legacy and Spanish)
 * print pdfImage() (owner, 2026-12-18: "Make sure the labels are using the
 * pictograms that I upload"): an upload as a clean PNG (a JPEG upload as a
 * clean JPEG) made with GD, the default file as it always was.
 *
 * Pictogram codes:
 *   - GHS01–GHS09:  GHS hazard pictograms (red diamond)
 *   - PPE-eye, PPE-hand, PPE-respiratory, PPE-skin:  PPE pictograms (blue circle)
 *   - PROP65:       California Proposition 65 warning triangle
 */
class PictogramHelper
{
    /** Admin upload directory relative to base path. */
    private const UPLOAD_DIR = '/public/uploads/pictograms';

    /** Default shipped pictograms directory relative to base path. */
    private const DEFAULT_DIR = '/public/assets/pictograms/png';

    /** The extensions an upload is saved with (AdminController::uploadPictogram()), in lookup order. */
    private const UPLOAD_EXTENSIONS = ['png', 'jpg', 'gif'];

    /**
     * Longest side (px) of an uploaded pictogram as pdfImage() gives it to
     * the labels: 400 px is over 700 dpi at 14 mm, larger than any label
     * prints a pictogram (the labels resample it again, to 300 dpi at their
     * size). A larger upload is scaled down to it; a smaller one is kept as
     * it is. (The default pictograms, 800 x 800, are not converted.)
     */
    public const UPLOAD_MAX_PX = 400;

    /**
     * The most pixels an upload may have: 25 megapixels (5000 x 5000). GD
     * holds the whole picture in memory to convert it (about
     * GD_BYTES_PER_PIXEL bytes a pixel), and the 2 MB file limit does not
     * bound that (a flat 8000 x 8000 PNG is 200 KB). The Pictograms page
     * refuses a larger upload; one put there anyway prints the default
     * pictogram on the labels, logged, instead of stopping the PDF with a
     * memory error.
     */
    public const UPLOAD_MAX_PIXELS = 25_000_000;

    /** Memory (bytes a pixel) GD takes to convert an upload: the truecolour picture (4) and its working copies. */
    private const GD_BYTES_PER_PIXEL = 5;

    /** JPEG quality of a converted JPEG upload (cleanJpeg()). */
    private const JPEG_QUALITY = 90;

    /** All recognized pictogram codes. */
    public const ALL_CODES = [
        'GHS01', 'GHS02', 'GHS03', 'GHS04', 'GHS05',
        'GHS06', 'GHS07', 'GHS08', 'GHS09',
        'PPE-eye', 'PPE-hand', 'PPE-respiratory', 'PPE-skin',
        'PROP65',
    ];

    /** Human-readable names for each code. */
    public const NAMES = [
        'GHS01' => 'Exploding Bomb',
        'GHS02' => 'Flame',
        'GHS03' => 'Flame Over Circle',
        'GHS04' => 'Gas Cylinder',
        'GHS05' => 'Corrosion',
        'GHS06' => 'Skull and Crossbones',
        'GHS07' => 'Exclamation Mark',
        'GHS08' => 'Health Hazard',
        'GHS09' => 'Environment',
        'PPE-eye'         => 'Wear Eye Protection',
        'PPE-hand'        => 'Wear Gloves',
        'PPE-respiratory' => 'Wear Respiratory Protection',
        'PPE-skin'        => 'Wear Protective Clothing',
        'PROP65'          => 'Proposition 65 Warning',
    ];

    /** Tests only: the upload directory used instead of public/uploads/pictograms (useUploadDir()). */
    private static ?string $uploadDirOverride = null;

    /** Tests only: GD taken as missing (false) or present (true) instead of as installed (assumeGd()). */
    private static ?bool $gdOverride = null;

    /**
     * printableUpload() results for this request (process), by upload file,
     * its size and its modification time: each upload is read and converted
     * once, and a new upload of the same code is read again.
     *
     * @var array<string,?string>
     */
    private static array $printable = [];

    /**
     * Get the absolute filesystem path to a pictogram PNG.
     *
     * Checks for an admin-uploaded file first, then falls back to the default.
     * Returns empty string if no file exists for the given code.
     */
    public static function getPngPath(string $code): string
    {
        $upload = self::uploadPath($code);
        return $upload !== '' ? $upload : self::defaultPath($code);
    }

    /**
     * The image a GHS label prints for pictogram $code, as TCPDF's Image()
     * takes it (pass the type pdfImageType() gives); the SDS prints
     * getPngPath(), as it always has:
     *   - no upload: the default file's path, exactly as before uploads were
     *     converted (the labels stay byte for byte the same);
     *   - an upload (any format the Pictograms page accepts: PNG of any kind,
     *     JPEG, GIF): '@' and a clean image made with GD (8-bit RGB, no
     *     alpha, transparency white, no colour profile, EXIF orientation
     *     applied, square, at most UPLOAD_MAX_PX): a PNG (cleanPng()), or a
     *     JPEG for a JPEG upload (cleanJpeg(), so the PDF keeps it as a JPEG
     *     and a photo or scan stays small); the same string for the whole
     *     request, so a sheet of labels embeds it once;
     *   - an upload GD cannot read or that is too large to convert
     *     (UPLOAD_MAX_PIXELS, the PHP memory limit), or, without GD, an
     *     upload TCPDF cannot embed by itself (GIF, interlaced PNG): the
     *     default pictogram, with a warning in the PHP error log. Without
     *     GD a JPEG or other PNG upload is passed as its path
     *     (pdfImageType() gives its real type).
     * '' when the code has no image at all.
     */
    public static function pdfImage(string $code): string
    {
        $upload = self::uploadPath($code);
        if ($upload === '') {
            return self::defaultPath($code);
        }
        return self::printableUpload($upload) ?? self::defaultPath($code);
    }

    /**
     * The Image() type of a pdfImage() result: PNG or JPG for converted
     * uploads ('@' data, by its signature) and PNG for PNG files, JPG and
     * GIF for uploads passed as their path without GD (read from the file,
     * not its name), so TCPDF is never told the wrong type.
     */
    public static function pdfImageType(string $source): string
    {
        if ($source === '' || $source[0] === '@') {
            return str_starts_with($source, "@\xFF\xD8\xFF") ? 'JPG' : 'PNG';
        }
        $info = @getimagesize($source);
        return match ($info[2] ?? 0) {
            IMAGETYPE_JPEG => 'JPG',
            IMAGETYPE_GIF  => 'GIF',
            default        => 'PNG',
        };
    }

    /**
     * Get the web-accessible URL path for a pictogram (for preview HTML).
     *
     * Returns empty string if no file exists.
     */
    public static function getWebPath(string $code): string
    {
        // 1. Check admin uploads
        $upload = self::uploadPath($code);
        if ($upload !== '') {
            return '/uploads/pictograms/' . basename($upload);
        }

        // 2. Fall back to default
        if (self::defaultPath($code) !== '') {
            return '/assets/pictograms/png/' . $code . '.png';
        }

        return '';
    }

    /**
     * Check whether a given code has an admin-uploaded custom file.
     */
    public static function hasCustomUpload(string $code): bool
    {
        return self::uploadPath($code) !== '';
    }

    /**
     * Delete the admin-uploaded file for a given code (reverts to default).
     */
    public static function deleteCustomUpload(string $code): void
    {
        $uploadDir = self::uploadDir();
        foreach (self::UPLOAD_EXTENSIONS as $ext) {
            $path = $uploadDir . '/' . $code . '.' . $ext;
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Get the upload directory absolute path (creates if needed).
     */
    public static function getUploadDir(): string
    {
        $dir = self::uploadDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        return $dir;
    }

    /**
     * Tests only: read uploads from $dir instead of public/uploads/pictograms
     * (null: back to it), so a test never touches the real uploads.
     */
    public static function useUploadDir(?string $dir): void
    {
        self::$uploadDirOverride = $dir === null ? null : rtrim($dir, '/\\');
        self::$printable = [];
    }

    /** Tests only: take GD as missing (false) or present (true); null: as installed. */
    public static function assumeGd(?bool $available): void
    {
        self::$gdOverride = $available;
        self::$printable = [];
    }

    /**
     * $data (the bytes of an image file GD reads: PNG of any colour type,
     * bit depth or interlacing, with or without a colour profile; JPEG
     * baseline, progressive or CMYK; GIF) as the PNG a PDF embeds: 8-bit
     * RGB without alpha (transparent and translucent areas on white, the
     * label stock and the page), without its colour profile, turned as its
     * EXIF orientation says (JPEG), scaled down to UPLOAD_MAX_PX on its
     * longest side when larger, and centred on a white square when it is
     * not square, so it prints in the square a pictogram takes without being
     * stretched. GD's warnings (libpng's "iCCP: known incorrect sRGB
     * profile" and the like) are not passed on. Null when GD is missing or
     * cannot read it, or when it is too large to convert (decodeRefusal()).
     */
    public static function cleanPng(string $data): ?string
    {
        return self::convert($data, false);
    }

    /**
     * $data as cleanPng() makes it, written as a baseline RGB JPEG
     * (JPEG_QUALITY, no EXIF, no colour profile) instead of a PNG: what a
     * JPEG upload (a photo or scan) prints as, so the PDF embeds it as a
     * JPEG (DCTDecode), as a rule no larger than the upload, not as a
     * lossless PNG several times larger.
     */
    public static function cleanJpeg(string $data): ?string
    {
        return self::convert($data, true);
    }

    /**
     * The EXIF orientation (1-8) of JPEG $data: tag 0x0112 of IFD0 in its
     * APP1 Exif segment; 1 (as stored) for anything else. Read here, not
     * with the exif extension, which the servers do not have.
     */
    public static function jpegOrientation(string $data): int
    {
        $len = strlen($data);
        if ($len < 4 || $data[0] !== "\xFF" || $data[1] !== "\xD8") {
            return 1;
        }
        $pos = 2;
        while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            if ($marker === 0xD8 || ($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01 || $marker === 0xFF) {
                $pos += $marker === 0xFF ? 1 : 2;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) {
                break;   // image data or end: no Exif before it
            }
            $segLen = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($segLen < 2) {
                break;
            }
            if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($data, $pos + 10, $segLen - 8));
            }
            $pos += 2 + $segLen;
        }
        return 1;
    }

    /** The upload of $code: its path, or '' when there is none. */
    private static function uploadPath(string $code): string
    {
        $uploadDir = self::uploadDir();
        foreach (self::UPLOAD_EXTENSIONS as $ext) {
            $path = $uploadDir . '/' . $code . '.' . $ext;
            if (file_exists($path)) {
                return $path;
            }
        }
        return '';
    }

    /** The default (shipped) pictogram of $code, or '' when there is none. */
    private static function defaultPath(string $code): string
    {
        $path = App::basePath() . self::DEFAULT_DIR . '/' . $code . '.png';
        return file_exists($path) ? $path : '';
    }

    private static function uploadDir(): string
    {
        return self::$uploadDirOverride ?? App::basePath() . self::UPLOAD_DIR;
    }

    private static function gdAvailable(): bool
    {
        return self::$gdOverride ?? function_exists('imagecreatefromstring');
    }

    /**
     * What pdfImage() prints for the upload at $path (cached for the
     * request, printable): '@' and its cleanJpeg() (a JPEG upload) or
     * cleanPng() (any other); without GD, the path of a JPEG or a PNG that
     * is not interlaced (TCPDF embeds those itself); null (the default
     * pictogram prints) when it cannot be printed, with a warning in the PHP
     * error log once per file.
     */
    private static function printableUpload(string $path): ?string
    {
        clearstatcache(true, $path);
        $key = $path . '|' . (int) @filesize($path) . '|' . (int) @filemtime($path);
        if (array_key_exists($key, self::$printable)) {
            return self::$printable[$key];
        }
        $data = @file_get_contents($path);
        $data = is_string($data) ? $data : '';
        $result = null;
        $why = '';
        if ($data === '') {
            $why = 'could not be read';
        } elseif (self::gdAvailable()) {
            $refusal = self::decodeRefusal($data);
            $clean = $refusal !== null ? null : (self::isJpeg($data) ? self::cleanJpeg($data) : self::cleanPng($data));
            if ($clean !== null) {
                $result = '@' . $clean;
            } else {
                $why = $refusal ?? 'is not an image the PHP GD extension can read';
            }
        } else {
            $info = @getimagesizefromstring($data);
            $type = is_array($info) ? (int) $info[2] : 0;
            if ($type === IMAGETYPE_JPEG || ($type === IMAGETYPE_PNG && !self::pngInterlaced($data))) {
                $result = $path;
            } else {
                $why = 'needs the PHP GD extension to print (a GIF or an interlaced PNG)';
            }
        }
        if ($result === null) {
            error_log('Pictogram upload ' . basename($path) . ' ' . $why . ': the default pictogram prints instead.');
        }
        return self::$printable[$key] = $result;
    }

    /**
     * cleanPng() / cleanJpeg(): $data decoded with GD, flattened onto white,
     * turned upright, scaled to UPLOAD_MAX_PX on a white square and written
     * as a PNG or ($jpeg) a JPEG. Null when GD is missing, cannot read it,
     * or it is too large to convert (decodeRefusal()).
     */
    private static function convert(string $data, bool $jpeg): ?string
    {
        if (!self::gdAvailable() || $data === '' || self::decodeRefusal($data) !== null) {
            return null;
        }
        set_error_handler(static fn(): bool => true);
        try {
            $src = imagecreatefromstring($data);
            if ($src === false) {
                return null;
            }
            if (!imageistruecolor($src)) {
                imagepalettetotruecolor($src);
            }
            $src = self::orient($src, self::jpegOrientation($data));
            $w = imagesx($src);
            $h = imagesy($src);
            $scale = min(1.0, self::UPLOAD_MAX_PX / max($w, $h));
            $dw = max(1, (int) round($w * $scale));
            $dh = max(1, (int) round($h * $scale));
            $side = max($dw, $dh);
            $dst = imagecreatetruecolor($side, $side);
            imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
            imagealphablending($dst, true);
            imagecopyresampled($dst, $src, intdiv($side - $dw, 2), intdiv($side - $dh, 2), 0, 0, $dw, $dh, $w, $h);
            unset($src);
            ob_start();
            try {
                $ok = $jpeg ? imagejpeg($dst, null, self::JPEG_QUALITY) : imagepng($dst);
            } finally {
                $out = (string) ob_get_clean();
            }
            return $ok && $out !== '' ? $out : null;
        } catch (\Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Why upload $data is not converted, before GD decodes it (a memory
     * error would stop the PDF, and cannot be caught): it is not a picture
     * getimagesize() reads, it has more than UPLOAD_MAX_PIXELS, or
     * converting it needs more memory than the PHP memory limit leaves
     * (GD_BYTES_PER_PIXEL a pixel, twice that when its EXIF orientation
     * turns it). Null when it can be converted.
     */
    private static function decodeRefusal(string $data): ?string
    {
        $info = @getimagesizefromstring($data);
        // getimagesize() takes a PNG's size from bytes 16-23 without looking
        // for its IHDR chunk: a damaged PNG would otherwise read as huge.
        if (!is_array($info) || (int) $info[0] < 1 || (int) $info[1] < 1
            || ($info[2] === IMAGETYPE_PNG && substr($data, 12, 4) !== 'IHDR')) {
            return 'is not an image the PHP GD extension can read';
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        $size = sprintf('is %d x %d px (%.1f megapixels)', $w, $h, $w * $h / 1e6);
        if ($w * $h > self::UPLOAD_MAX_PIXELS) {
            return $size . ', more than the ' . (self::UPLOAD_MAX_PIXELS / 1e6) . ' megapixels a pictogram may have';
        }
        $limit = self::memoryLimit();
        $need = $w * $h * self::GD_BYTES_PER_PIXEL * (in_array(self::jpegOrientation($data), [3, 5, 6, 7, 8], true) ? 2 : 1);
        if ($limit > 0 && memory_get_usage(true) + $need > $limit) {
            return $size . ', too large to convert within the PHP memory limit (' . ini_get('memory_limit') . ')';
        }
        return null;
    }

    /** The PHP memory limit in bytes; -1 when there is none. */
    private static function memoryLimit(): int
    {
        $value = trim((string) ini_get('memory_limit'));
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $bytes = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g'     => $bytes * 1024 * 1024 * 1024,
            'm'     => $bytes * 1024 * 1024,
            'k'     => $bytes * 1024,
            default => $bytes,
        };
    }

    /** Whether $data is a JPEG file (its SOI marker). */
    private static function isJpeg(string $data): bool
    {
        return str_starts_with($data, "\xFF\xD8\xFF");
    }

    /** Whether PNG $data is interlaced (Adam7): the IHDR interlace method byte. */
    private static function pngInterlaced(string $data): bool
    {
        return strlen($data) > 28 && substr($data, 12, 4) === 'IHDR' && ord($data[28]) !== 0;
    }

    /** The Orientation (tag 0x0112) of IFD0 in TIFF data $tiff (an Exif segment's body); 1 when absent. */
    private static function tiffOrientation(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return 1;
        }
        $u16 = static fn(int $at): int => unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1];
        $u32 = static fn(int $at): int => unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1];
        $ifd = $u32(4);
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = $u16($ifd);
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + 12 * $i;
            if ($entry + 12 > strlen($tiff)) {
                break;
            }
            if ($u16($entry) === 0x0112) {
                $value = $u16($entry + 8);
                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }

    /**
     * $im turned as EXIF orientation $orientation says it is shown: 2 mirror,
     * 3 rotate 180, 4 flip, 5 transpose, 6 rotate 90 clockwise, 7 transverse,
     * 8 rotate 90 anticlockwise (imagerotate() turns anticlockwise).
     */
    private static function orient(\GdImage $im, int $orientation): \GdImage
    {
        $white = 0xFFFFFF;
        switch ($orientation) {
            case 2:
                imageflip($im, IMG_FLIP_HORIZONTAL);
                return $im;
            case 3:
                return imagerotate($im, 180, $white) ?: $im;
            case 4:
                imageflip($im, IMG_FLIP_VERTICAL);
                return $im;
            case 5:
                imageflip($im, IMG_FLIP_VERTICAL);
                return imagerotate($im, -90, $white) ?: $im;
            case 6:
                return imagerotate($im, -90, $white) ?: $im;
            case 7:
                imageflip($im, IMG_FLIP_VERTICAL);
                return imagerotate($im, 90, $white) ?: $im;
            case 8:
                return imagerotate($im, 90, $white) ?: $im;
            default:
                return $im;
        }
    }
}
