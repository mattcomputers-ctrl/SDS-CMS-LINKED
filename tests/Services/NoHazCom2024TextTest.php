<?php
/**
 * No "HazCom 2024" in printed label or SDS text (owner, 2026-12-18: "Remove
 * reference to HazCom 2024 from the labels. ... Just say "Not classified as
 * hazardous under OSHA 29 CFR 1910.1200."", "change the SDS too." and, for
 * the classified sentence, "Yes, both sentences"). DB-free guard:
 *
 *   1. No text a label or an SDS can print says "HazCom 2024": every string
 *      of templates/translations/*.php (SDS, GHS statement and label texts,
 *      every language) and every string literal or inline HTML in src/.
 *      Comments may cite HazCom 2024: they never print.
 *      scripts/data/legacy-override-texts.php keeps the old sentences on
 *      purpose: LegacyOverrideMatcher recognises old automatic text stored
 *      as overrides with them; it is never printed.
 *   2. The label sentence: LabelPDFService::NOT_CLASSIFIED.
 *   3. Rendered: the English GHS label of a product that is not classified
 *      (the four stock templates, converted too, and the legacy big and
 *      small labels, private label too) prints "Not classified as hazardous
 *      under OSHA 29 CFR 1910.1200.". The Mexico / South America label
 *      prints its GHS sentence ("No clasificado como peligroso según el
 *      SGA."; OSHA does not apply there), never an OSHA one. An SDS in en,
 *      es, fr and de, classified and not, prints the Section 15 sentence
 *      SDSGenerator gives, without "HazCom".
 *   4. Section 16 defines "HazCom" only while the sheet prints it: the OSHA
 *      sentence no longer says HazCom, so the Sections 12–15 footnote
 *      (admin setting sds.show_ghs_section_note, on by default) is the only
 *      standard line that does. Footnote on: "HazCom = ..." is listed;
 *      footnote off: it is not (the term prints nowhere on the sheet).
 *
 * Run:
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/NoHazCom2024TextTest.php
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
use SDS\Services\AbbreviationService;
use SDS\Services\LabelPDFService;
use SDS\Services\PDFService;
use SDS\Services\SDSGenerator;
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
ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'hc24'));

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

const OLD = 'HazCom 2024';
const LABEL_SENTENCE = 'Not classified as hazardous under OSHA 29 CFR 1910.1200.';
const ES_SENTENCE = 'No clasificado como peligroso según el SGA.';

/** All visible text of a PDF in drawing order, whitespace removed (lines wrap at spaces). */
function squash(string $pdf): string
{
    $parts = [];
    foreach (PdfText::fromString($pdf)->runs() as $r) {
        if (!$r['invisible']) {
            $parts[] = $r['text'];
        }
    }
    return (string) preg_replace('/\s+/u', '', implode('', $parts));
}

function nospace(string $s): string
{
    return (string) preg_replace('/\s+/u', '', $s);
}

// ---------------------------------------------------------------------
echo "1. No printable text says \"" . OLD . "\"\n";
$trBad = [];
$files = glob($basePath . '/templates/translations/*.php') ?: [];
foreach ($files as $file) {
    $data = require $file;
    $walk = static function ($node, string $path) use (&$walk, &$trBad, $file): void {
        if (is_array($node)) {
            foreach ($node as $k => $v) {
                $walk($v, $path === '' ? (string) $k : $path . '.' . $k);
            }
        } elseif (is_string($node) && str_contains($node, OLD)) {
            $trBad[] = basename($file) . ': ' . $path;
        }
    };
    $walk($data, '');
}
check(count($files) >= 7 && $trBad === [], 'templates/translations (' . count($files) . ' files): no string says "' . OLD . '"', $trBad);

$srcBad = [];
$srcFiles = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    $srcFiles++;
    foreach (token_get_all((string) file_get_contents($f->getPathname())) as $tok) {
        if (is_array($tok) && in_array($tok[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true) && str_contains($tok[1], OLD)) {
            $srcBad[] = substr($f->getPathname(), strlen($basePath) + 1) . ':' . $tok[2];
        }
    }
}
check($srcFiles > 50 && $srcBad === [], "src/ ({$srcFiles} PHP files): no string literal or inline HTML says \"" . OLD . '" (comments may)', $srcBad);

$legacy = (string) @file_get_contents($basePath . '/scripts/data/legacy-override-texts.php');
check(str_contains($legacy, "'This product is not classified as hazardous under OSHA HazCom 2024 (29 CFR 1910.1200).'"),
    'scripts/data/legacy-override-texts.php still holds the old sentence (it recognises old override text; never printed)');

// ---------------------------------------------------------------------
echo "\n2. The label sentence\n";
$nc = (new ReflectionClassConstant(LabelPDFService::class, 'NOT_CLASSIFIED'))->getValue();
check($nc === LABEL_SENTENCE, 'LabelPDFService::NOT_CLASSIFIED is "' . LABEL_SENTENCE . '"', $nc);
$es = (new TranslationService('es'))->get('labels.ghs_label_not_classified');
check($es === ES_SENTENCE, 'the Mexico / South America label keeps "' . ES_SENTENCE . '"', $es);

// ---------------------------------------------------------------------
echo "\n3. What prints\n";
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
    $templates[$name . ' converted'] = ['field_layout' => json_encode(LabelTemplate::mergeStatementFields($tpl))] + $tpl;
}

$notClassified = static function (array $d): array {
    $d['sections'][2] = ['title' => $d['sections'][2]['title'] ?? 'Hazard(s) Identification', 'is_classified' => false, 'signal_word' => null, 'signal_word_en' => null,
        'pictograms' => [], 'hazard_classes' => [], 'h_statements' => [], 'p_statements' => [], 'other_hazards' => 'None known.'];
    $d['hazard_result'] = ['signal_word' => null, 'pictograms' => [], 'hazard_classes' => [], 'h_statements' => [], 'p_statements' => [], 'trace' => []];
    return $d;
};
$enBase = SdsFixture::localise(SdsFixture::base(), 'en');
$enNc   = $notClassified($enBase);
$fg     = ['product_code' => 'TEST-001', 'description' => 'Test Ink', 'id' => 1];

$labelBad = [];
foreach ($templates as $name => $tpl) {
    foreach ([false, true] as $private) {
        $t = squash((new LabelPDFService())->generateFromTemplate($enNc, $fg, '261218014', $tpl, 1, '1 kg', $private, 'yellow'));
        if (!str_contains($t, nospace(LABEL_SENTENCE)) || str_contains($t, 'HazCom')) {
            $labelBad[] = $name . ($private ? ' (private label)' : '');
        }
    }
}
foreach (['big', 'small'] as $size) {
    foreach ([false, true] as $private) {
        $t = squash((new LabelPDFService())->generate($enNc, $fg, '261218014', $size, 1, '1 kg', $private));
        if (!str_contains($t, nospace(LABEL_SENTENCE)) || str_contains($t, 'HazCom')) {
            $labelBad[] = "legacy {$size}" . ($private ? ' (private label)' : '');
        }
    }
}
check($labelBad === [], 'English labels, not classified (' . (count($templates) * 2 + 4) . ' renders): "' . LABEL_SENTENCE . '", no "HazCom"', $labelBad);

$classifiedBad = [];
foreach (['OL835', 'OL575WR converted'] as $name) {
    $t = squash((new LabelPDFService())->generateFromTemplate($enBase, $fg, '261218014', $templates[$name], 1, '1 kg', false, 'yellow'));
    if (str_contains($t, nospace(LABEL_SENTENCE)) || str_contains($t, 'HazCom')) {
        $classifiedBad[] = $name;
    }
}
check($classifiedBad === [], 'a classified product\'s label prints no OSHA sentence', $classifiedBad);

$esNc = SdsFixture::ghsInLanguage($notClassified(SdsFixture::localise(SdsFixture::base(), 'es')), 'es');
$hdr  = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.',
    'importer_address' => "AV. PASEO DE LA REFORMA 505\nCDMX, MÉXICO", 'product_code' => 'R1055', 'lot' => '261218014',
    'manufacture_date' => '18/12/2026', 'net_kg' => '22.68'];
$t = squash((new LabelPDFService())->generateSpanishFromTemplate($esNc, $stock['OL835'], 1, $hdr));
check(str_contains($t, nospace(ES_SENTENCE)) && !str_contains($t, 'OSHA') && !str_contains($t, 'HazCom') && !str_contains($t, '1910.1200'),
    'Mexico / South America label, not classified: "' . ES_SENTENCE . '", no OSHA sentence', $t);

$osha = new ReflectionMethod(SDSGenerator::class, 'resolveOshaStatus');
$osha->setAccessible(true);
$hz0 = ['signal_word' => null, 'pictograms' => [], 'hazard_classes' => [], 'h_statements' => [], 'p_statements' => [], 'exposure_limits' => []];
$hzF = ['signal_word' => 'Warning', 'pictograms' => ['GHS07'], 'hazard_classes' => [['class' => 'Skin Irritation', 'category' => 'Category 2']],
    'h_statements' => [['code' => 'H315', 'text' => 'Causes skin irritation']], 'p_statements' => [], 'exposure_limits' => []];
$svc = new PDFService();
foreach (['en', 'es', 'fr', 'de'] as $lang) {
    $gen = new SDSGenerator(new TranslationService($lang));
    $d   = SdsFixture::localise(SdsFixture::base(), $lang);
    foreach (['classified' => [$d, $hzF], 'not classified' => [$notClassified($d), $hz0]] as $kind => [$sheet, $hz]) {
        $sentence = (string) $osha->invoke($gen, $hz, []);
        $sheet['sections'][15]['osha_status'] = $sentence;
        $t = squash($svc->generateString($sheet));
        check($sentence !== '' && str_contains($sentence, 'OSHA 29 CFR 1910.1200') && !str_contains($sentence, 'HazCom')
            && str_contains($t, nospace($sentence)) && !str_contains($t, nospace(OLD)),
            "{$lang} SDS, {$kind}: Section 15 prints \"{$sentence}\", no \"" . OLD . '"', $sentence);
    }
}

// ---------------------------------------------------------------------
echo "\n4. Section 16 defines HazCom only while the sheet prints it\n";
foreach (['en', 'es', 'fr', 'de'] as $lang) {
    $tr  = new TranslationService($lang);
    $gen = new SDSGenerator($tr);
    $d   = SdsFixture::localise(SdsFixture::base(), $lang);
    $bad = [];
    foreach (['classified' => [$d, $hzF], 'not classified' => [$notClassified($d), $hz0]] as $kind => [$sheet, $hz]) {
        $sheet['sections'][15]['osha_status'] = (string) $osha->invoke($gen, $hz, []);
        foreach (['on' => $tr->get('document.ghs_section_note'), 'off' => ''] as $state => $note) {
            $sheet['sections'][15]['ghs_note'] = $note;
            $listed = preg_match('/(^|; )HazCom = /u', AbbreviationService::build($sheet, $tr)) === 1;
            if ($listed !== ($state === 'on') || ($state === 'on' && !str_contains($note, 'HazCom'))) {
                $bad[] = "{$kind}, footnote {$state}: HazCom " . ($listed ? 'listed' : 'not listed');
            }
        }
    }
    check($bad === [], "{$lang}: Section 16 lists \"HazCom = ...\" with the Sections 12-15 footnote on, not with it off", $bad);
}

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
