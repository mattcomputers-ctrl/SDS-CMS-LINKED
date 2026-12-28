#!/usr/bin/env php
<?php
/**
 * The logo in the page 1 header of an SDS (owner, 2026-12-28: "For Private
 * Label SDSs, please resize the private label manufacturer's logo to fit in
 * the spot where the logo goes on the SDS"). Every logo printed 51 mm wide,
 * so a nearly square one was 34 mm tall and ran over the separator line and
 * the Section 1 bar.
 *
 * Checked on real renders, read back with tests/Support/PdfText.php:
 *   a. private label sheets with logos of every shape, PNG, JPG and GIF, in
 *      the four languages: the whole logo is above the separator line, no
 *      wider than 51 mm, its shape kept, at the left margin, clear of the
 *      title;
 *   b. a logo that already fitted prints exactly where and as large as
 *      before (51 mm wide, 6 mm from the top), on our own sheets too;
 *   c. no logo, or a file that is not an image: nothing breaks;
 *   d. Manufacturer::update() marks the items stale when a logo is replaced
 *      by one with the same file name (source check; needs a database).
 *
 * Run:
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/SdsHeaderLogoTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = str_replace('\\', '/', dirname(__DIR__, 2));
$tmp = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/sdslogo' . getmypid();

define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);
define('K_ALLOWED_PATHS', [$basePath . '/public/', $basePath . '/resources/', $basePath . '/storage/', $tmp . '/']);

require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';
require_once $basePath . '/tests/Support/SdsFixture.php';

use SDS\Services\PDFService;
use SDS\Services\SDSGenerator;
use SDS\Services\SDSTcpdf;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

if (!extension_loaded('gd')) {
    echo "SKIP: needs the gd extension\n";
    exit(0);
}

$ref = new ReflectionClass(\SDS\Core\App::class);
foreach (['basePath' => $basePath, 'config' => ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $tmp]]] as $k => $v) {
    $p = $ref->getProperty($k);
    $p->setAccessible(true);
    $p->setValue(null, $v);
}

$checks = 0;
$failures = 0;
function check(bool $ok, string $label, mixed $actual = null): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

mkdir($tmp);
register_shutdown_function(static function () use ($tmp): void {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
});
$logo = static function (int $w, int $h, string $type = 'png') use ($tmp): string {
    $file = "{$tmp}/{$w}x{$h}.{$type}";
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, (int) imagecolorallocate($im, 200, 30, 30));
    ['png' => 'imagepng', 'jpg' => 'imagejpeg', 'gif' => 'imagegif'][$type]($im, $file);
    return $file;
};
// PDFService looks for the logo under public/: a path from there to $tmp.
$web = static fn(string $file): string => str_repeat('/..', substr_count(rtrim($basePath, '/'), '/') + 1) . preg_replace('/^[A-Z]:/i', '', $file);
$privateLabel = static fn(string $file, string $lang = 'en'): array => SDSGenerator::createManufacturerVariant(SdsFixture::localise(SdsFixture::base(), $lang),
    ['name' => 'Example Ink Corp', 'emergency_phone' => '(555) 010-2000', 'logo_path' => $file === '' ? '' : $web($file)]);
$render = static fn(array $data): PdfText => PdfText::fromString((new PDFService())->generateString($data));
/** The header logo of page 1 (null: none) and the separator line's y. */
$header = static function (PdfText $doc): array {
    $line = min(array_map(static fn(array $s): float => $s['y1'], array_filter($doc->segments(1), static fn(array $s): bool => abs($s['y1'] - $s['y2']) < 0.01 && abs($s['x2'] - $s['x1']) > 150)));
    $logos = array_values(array_filter($doc->images(1), static fn(array $i): bool => $i['y'] < 20));
    return [$logos[0] ?? null, $line, count($logos)];
};

echo "a. A private label manufacturer's logo of any shape\n";
$cases = [[209, 139, 'png', 'en'], [400, 400, 'png', 'es'], [150, 600, 'jpg', 'fr'], [600, 200, 'gif', 'de'], [320, 106, 'png', 'en'], [800, 266, 'jpg', 'en'], [1, 1, 'png', 'en']];
foreach ($cases as [$w, $h, $type, $lang]) {
    $doc = $render($privateLabel($logo($w, $h, $type), $lang));
    [$i, $line, $n] = $header($doc);
    $title = array_values(array_filter($doc->runs(1), static fn(array $r): bool => $r['y'] < $line && trim($r['text']) !== ''));
    $ok = $n === 1 && abs($i['x'] - 15) < 0.02 && $i['y'] >= 4.99 && $i['y'] + $i['h'] <= $line - 0.9 && $i['w'] <= 51.02 && abs($i['h'] - 16) < 0.02
        && abs($i['w'] / $i['h'] - $w / $h) < 0.01 && $title !== [] && min(array_column($title, 'x')) > $i['x'] + $i['w'] + 5;
    check($ok, "{$w} x {$h} {$type}, {$lang}: as tall as the header band, its shape kept, above the line, clear of the title", [$i, $line, array_column($title, 'text')]);
}
[$i, $line] = $header($render($privateLabel($logo(209, 139))));
check(abs($i['w'] - 24.06) < 0.02 && abs($i['y'] - 5) < 0.02 && abs($line - 23) < 0.02, 'the owner\'s case (209 x 139 px): 24.1 x 16 mm at 5 mm, the line at 23 mm (it was 51 x 33.9 mm, down to 39.9 mm)', [$i, $line]);

echo "\nb. A logo that already fitted\n";
foreach ([[1000, 250], [2000, 200], [510, 160], [320, 101], [1000, 330]] as [$w, $h]) {
    foreach (['private label' => $privateLabel($logo($w, $h)), 'our own' => array_replace_recursive(SdsFixture::localise(SdsFixture::base(), 'en'), ['meta' => ['company_logo_path' => $web($logo($w, $h))]])] as $who => $data) {
        [$i] = $header($render($data));
        check($i !== null && abs($i['x'] - 15) < 0.01 && abs($i['y'] - 6) < 0.01 && abs($i['w'] - 51) < 0.01 && abs($i['h'] - 51 * $h / $w) < 0.01, "{$w} x {$h}, {$who}: 51 mm wide, 6 mm from the top, as before", $i);
    }
}

echo "\nc. No logo\n";
[$i] = $header($render($privateLabel('')));
check($i === null, 'none set: none printed');
file_put_contents($tmp . '/broken.png', 'not an image');
check(SDSTcpdf::logoBox($tmp . '/broken.png') === [51, 0.0, 1.0] || SDSTcpdf::logoBox($tmp . '/broken.png') === [51.0, 0.0, 1.0], 'a file whose size cannot be read: left to TCPDF, as before', SDSTcpdf::logoBox($tmp . '/broken.png'));

echo "\nd. A replaced logo\n";
$model = str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/src/Models/Manufacturer.php'));
$update = substr($model, (int) strpos($model, 'public static function update('), 2200);
check(preg_match("/if \(!empty\(\\\$updateData\['logo_path'\]\)\) \{.*?SET updated_at = CURRENT_TIMESTAMP WHERE id = \?/s", $update) === 1, 'Manufacturer::update(): a new logo moves updated_at even when its file name stays the same, so the items read as stale');

$controller = (string) file_get_contents($basePath . '/src/Controllers/ManufacturerController.php');
check(str_contains($controller, "if (!is_string(\$logoPath) && !empty(\$_POST['remove_logo'])"), 'ManufacturerController::update(): Remove logo ticked with a new file picked keeps the new file');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
