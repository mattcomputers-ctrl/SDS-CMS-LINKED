#!/usr/bin/env php
<?php
/**
 * GHS precautionary statements with a blank to fill in (owner, 2026-12-18,
 * asked where the filled-in wording should go: "All 3 SDSs + label"): the
 * Spanish, French and German texts (templates/translations/ghs_{lang}.php
 * p_statements) say what the English text the system prints says
 * (GHSStatements::P_STATEMENTS) instead of the GHS blank ("…", "..."), on
 * the Spanish, French and German SDSs and on the Spanish (Mexico / South
 * America) label. A sheet changes when it is next published. DB-free.
 *
 *   1. No P-statement text of es, fr or de has a blank ('...' or '…') but
 *      P230, whose English text keeps it too ("Keep wetted with..."); no
 *      H-statement text (sub-codes included) has one; in English only P230
 *      has one.
 *   2. The filled texts, word for word: es 14 codes, fr 9, de 10, each a
 *      code the English list has (P503 aside: it has no English text and
 *      is worded as each language's P502 words manufacturer or supplier).
 *   3. A Spanish, French and German SDS (PDFService; Section 2 in the
 *      language as SDSGenerator gives it, GHSStatements::
 *      translateHazardResult()) prints every filled text, and no blank but
 *      P230's.
 *   4. The Spanish label prints the filled P321, P370+P378 and P501, and
 *      no blank.
 *
 * Run (PHP 8.4, production):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/GhsBlanksFilledTest.php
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

use SDS\Services\GHSStatements;
use SDS\Services\LabelPDFService;
use SDS\Services\PDFService;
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
ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'blanks'));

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

/** Whether $text has a GHS blank to fill in. */
function hasBlank(string $text): bool
{
    return str_contains($text, '...') || str_contains($text, '…');
}

/** Number of GHS blanks in $text. */
function blankCount(string $text): int
{
    return substr_count($text, '...') + substr_count($text, '…');
}

/** All visible text of a PDF in drawing order, whitespace removed (lines wrap at spaces). */
function squash(string $pdf): string
{
    $parts = [];
    foreach (PdfText::fromString($pdf)->runs() as $r) {
        if (!$r['invisible']) {
            $parts[] = $r['text'];
        }
    }
    return nospace(implode(' ', $parts));
}

function nospace(string $s): string
{
    return (string) preg_replace('/\s+/u', '', $s);
}

// The texts filled in, word for word: what the English text prints, in the
// official wording of the language for the fixed part.
const FILLED = [
    'es' => [
        'P231'      => 'Manipular y almacenar el contenido en atmósfera de gas inerte',
        'P231+P232' => 'Manipular y almacenar el contenido en atmósfera de gas inerte. Proteger de la humedad',
        'P250'      => 'No someter a trituración/choque/fricción',
        'P320'      => 'Se necesita urgentemente un tratamiento específico (ver las instrucciones complementarias de primeros auxilios en esta etiqueta)',
        'P321'      => 'Se necesita un tratamiento específico (ver las instrucciones complementarias de primeros auxilios en esta etiqueta)',
        'P378'      => 'Utilizar arena seca, polvo químico seco o espuma resistente al alcohol para apagarlo',
        'P370+P378' => 'En caso de incendio: Utilizar arena seca, polvo químico seco o espuma resistente al alcohol para apagarlo',
        'P401'      => 'Almacenar conforme a la reglamentación local/regional/nacional/internacional',
        'P406'      => 'Almacenar en un recipiente resistente a la corrosión con revestimiento interior resistente',
        'P411'      => 'Almacenar a temperaturas no superiores al valor especificado',
        'P411+P235' => 'Almacenar a temperaturas no superiores al valor especificado. Mantener en lugar fresco',
        'P413'      => 'Almacenar a granel cantidades superiores al valor especificado a temperaturas no superiores al valor especificado',
        'P501'      => 'Eliminar el contenido/el recipiente conforme a la reglamentación local/regional/nacional/internacional',
        'P503'      => 'Consultar al fabricante o proveedor para obtener información sobre su eliminación, recuperación o reciclado',
    ],
    'fr' => [
        'P231'      => 'Manipuler et stocker le contenu sous gaz inerte.',
        'P320'      => 'Un traitement spécifique est urgent (voir les instructions complémentaires de premiers secours sur cette étiquette).',
        'P321'      => 'Traitement spécifique (voir les instructions complémentaires de premiers secours sur cette étiquette).',
        'P378'      => 'Utiliser du sable sec, de la poudre chimique sèche ou de la mousse résistant à l\'alcool pour l\'extinction.',
        'P370+P378' => 'En cas d\'incendie: utiliser du sable sec, de la poudre chimique sèche ou de la mousse résistant à l\'alcool pour l\'extinction.',
        'P411'      => 'Stocker à une température ne dépassant pas la valeur spécifiée.',
        'P411+P235' => 'Stocker à une température ne dépassant pas la valeur spécifiée. Tenir au frais.',
        'P413'      => 'Stocker les quantités en vrac supérieures à la valeur spécifiée à une température ne dépassant pas la valeur spécifiée.',
        'P503'      => 'Se reporter au fabricant ou au fournisseur pour des informations concernant l\'élimination, la récupération ou le recyclage.',
    ],
    'de' => [
        'P231'      => 'Inhalt unter inertem Gas handhaben und aufbewahren.',
        'P250'      => 'Nicht schleifen/stoßen/reiben.',
        'P320'      => 'Besondere Behandlung dringend erforderlich (siehe ergänzende Erste-Hilfe-Anweisungen auf diesem Kennzeichnungsetikett).',
        'P321'      => 'Besondere Behandlung (siehe ergänzende Erste-Hilfe-Anweisungen auf diesem Kennzeichnungsetikett).',
        'P378'      => 'Trockensand, Trockenlöschmittel oder alkoholbeständigen Schaum zum Löschen verwenden.',
        'P370+P378' => 'Bei Brand: Trockensand, Trockenlöschmittel oder alkoholbeständigen Schaum zum Löschen verwenden.',
        'P411'      => 'Bei Temperaturen von nicht mehr als dem angegebenen Wert aufbewahren.',
        'P411+P235' => 'Bei Temperaturen von nicht mehr als dem angegebenen Wert aufbewahren. Kühl halten.',
        'P413'      => 'Schüttgut in Mengen von mehr als dem angegebenen Wert bei Temperaturen von nicht mehr als dem angegebenen Wert aufbewahren.',
        'P503'      => 'Informationen zur Entsorgung, Wiederverwendung oder Wiederverwertung beim Hersteller oder Lieferanten erfragen.',
    ],
];

// ---------------------------------------------------------------------
echo "1. No blank left but P230's\n";
$english = GHSStatements::allPStatements();
check(array_keys(array_filter($english, 'hasBlank')) === ['P230'], 'English: only P230 has a blank ("Keep wetted with...")', array_keys(array_filter($english, 'hasBlank')));
foreach (['es', 'fr', 'de'] as $lang) {
    $file = require $basePath . '/templates/translations/ghs_' . $lang . '.php';
    $p = (array) ($file['p_statements'] ?? []);
    $pBlank = array_keys(array_filter($p, static fn($t): bool => hasBlank((string) $t)));
    check(count($p) > 100 && $pBlank === ['P230'], "{$lang}: no P-statement text has a blank but P230 (" . count($p) . ' texts)', $pBlank);
    $hBlank = array_keys(array_filter(array_merge((array) ($file['h_statements'] ?? []), (array) ($file['h_sub_statements'] ?? [])), static fn($t): bool => hasBlank((string) $t)));
    check($hBlank === [], "{$lang}: no H-statement text (sub-codes included) has a blank", $hBlank);
}

// ---------------------------------------------------------------------
echo "\n2. The filled texts, word for word\n";
foreach (FILLED as $lang => $texts) {
    $wrong = [];
    foreach ($texts as $code => $want) {
        if (GHSStatements::pText($code, $lang) !== $want) {
            $wrong[$code] = GHSStatements::pText($code, $lang);
        }
    }
    check($wrong === [], "{$lang}: the " . count($texts) . ' filled texts (' . implode(', ', array_keys($texts)) . ')', $wrong);
    $noEnglish = array_values(array_filter(array_keys($texts), static fn(string $c): bool => ($english[$c] ?? '') === ''));
    check($noEnglish === ['P503'], "{$lang}: each filled code has an English text, P503 aside (worded as P502)", $noEnglish);
}

// ---------------------------------------------------------------------
echo "\n3. Spanish, French and German SDS: Section 2 prints the filled texts\n";
$codes = ['P230', 'P231', 'P231+P232', 'P250', 'P320', 'P321', 'P378', 'P370+P378', 'P401', 'P406', 'P411', 'P411+P235', 'P413', 'P501', 'P503'];
$svc = new PDFService();
foreach (['es', 'fr', 'de'] as $lang) {
    $sheet = SdsFixture::localise(SdsFixture::base(), $lang);
    $without = SdsFixture::ghsInLanguage($sheet, $lang);
    $sheet['sections'][2]['p_statements'] = array_map(static fn(string $c): array => ['code' => $c, 'text' => ''], $codes);
    $sheet = SdsFixture::ghsInLanguage($sheet, $lang);
    $given = array_column($sheet['sections'][2]['p_statements'], 'text', 'code');
    check(array_intersect_key($given, FILLED[$lang]) === FILLED[$lang], "{$lang}: the sheet data carries the filled texts (translateHazardResult())", array_diff_assoc(array_intersect_key($given, FILLED[$lang]), FILLED[$lang]));
    $text = squash($svc->generateString($sheet));
    $missing = array_keys(array_filter(FILLED[$lang], static fn(string $t): bool => !str_contains($text, nospace($t))));
    check($missing === [], "{$lang}: Section 2 prints the " . count(FILLED[$lang]) . ' filled texts', $missing);
    $before = blankCount(squash($svc->generateString($without)));
    check(str_contains($text, nospace(GHSStatements::pText('P230', $lang))) && blankCount($text) === $before + 1,
        "{$lang}: the only blank Section 2 adds is P230's", ['blanks' => blankCount($text), 'without these codes' => $before]);
}

// ---------------------------------------------------------------------
echo "\n4. The Spanish label prints the filled texts\n";
$ol835 = ['name' => 'OL835', 'label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6, 'margin_left' => '31.7500', 'margin_top' => '17.4625',
    'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'];
$lot = '2412170001';
$header = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.',
    'importer_address' => "AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO",
    'product_code' => 'R1055', 'lot' => $lot, 'manufacture_date' => (string) SpanishLabel::lotDate($lot), 'net_kg' => '22.68'];
$es = SdsFixture::localise(SdsFixture::base(), 'es');
$es['sections'][2]['p_statements'] = array_map(static fn(string $c): array => ['code' => $c, 'text' => ''], ['P264', 'P280', 'P321', 'P370+P378', 'P501']);
$es = SdsFixture::ghsInLanguage($es, 'es');
// The statement column of the first label; a long word broken with a
// hyphen is joined again before comparing.
$doc = PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($es, $ol835, 1, $header));
$box = LabelPDFService::spanishFieldRects(31.75, 17.4625, 152.4, 38.1)['statements'];
$column = $doc->boxText(1, $box['x'] - 0.5, $box['y'] - 0.5, $box['x'] + $box['w'] + 0.5, $box['y'] + $box['h'] + 0.5);
$labelText = nospace((string) preg_replace('/(?<=\p{L})-\s+(?=\p{L})/u', '', $column));
$missing = array_values(array_filter(['P321', 'P370+P378', 'P501'], static fn(string $c): bool => !str_contains($labelText, nospace(FILLED['es'][$c]))));
check($missing === [], 'the label prints the filled P321, P370+P378 and P501', $missing);
check(blankCount($labelText) === 0, 'no blank on the label', $labelText);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
