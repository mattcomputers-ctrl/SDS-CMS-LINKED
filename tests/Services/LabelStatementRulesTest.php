#!/usr/bin/env php
<?php
/**
 * The combined statement area of GHS container labels, owner's spec
 * (2026-12-15), checked on real label PDFs read back with
 * tests/Support/PdfText.php (positions in mm from the top-left corner):
 *
 *   S1 One statement area per label. Templates: the "Hazard & Precautionary
 *      Statements" field ('statements') is the area; the old hazard and
 *      precautionary fields then print nothing. A template with the two old
 *      fields (the stock templates in the database until
 *      scripts/convert-label-statement-fields.php has run) prints as one
 *      field over the rectangle around both, at the hazard field's size
 *      (owner 2026-12-15: "Shouldn't it just be one field?"; side by side:
 *      one wide block), unless another field overlaps that rectangle: then
 *      the two are linked frames, the text fills the hazard field first and
 *      continues in the precautionary field; overlapping fields, or the
 *      precautionary field above the hazard field: frames top to bottom,
 *      left to right, never drawn outside or over each other. One old field
 *      alone is the whole area. Fields under 1 mm x 1 mm do not count (a
 *      Statements field that small is replaced like a missing one).
 *      Legacy generate(): the shared area below the pictograms. No separate
 *      header lines.
 *   S2 One paragraph: bold "Hazard Statements:", the hazard statements, then
 *      on the same line when it fits bold "Precautionary Statements:" and the
 *      precautionary statements; headings at the size of the statements;
 *      words only, each text once, sentences, a full stop before every note.
 *   S3 Size: the largest from the label's size down to 6 pt in 0.25 pt steps
 *      at which the content fits; never below 6 pt (statements, headings).
 *   S4 Content at 6 pt: a. all hazard statements fit: by H code, then the
 *      precautionary statements (all / the longest priority run + "See SDS
 *      for more precautionary statements." / heading + "See SDS for
 *      precautionary statements and more information." / that note without
 *      heading / none); b. not all fit: most -> least hazardous, the longest
 *      run + "See SDS for more hazard statements, precautionary statements,
 *      and more information.", no precautionary part; c. not even one:
 *      "Hazard Statements: See SDS for hazard statements, precautionary
 *      statements, and more information." (the note alone may shrink below
 *      6 pt); d. no hazard statements: the precautionary rules of a. Code-less
 *      statements (OSHA Combustible Dust) first, so every coded statement is
 *      cut before them; one of them is cut only when not all of them fit.
 *      Severity: signal word, then category number ('Type A'..'Type G' as
 *      1..7), then H code.
 *   S5 A code without words: GHS sub-code texts (H360FD ...), combined codes
 *      from their parts, else the base code; still none: counted as not
 *      printed (the "more" note) and logged.
 *   S6 The paragraph is laid out by the service (greedy, Helvetica widths,
 *      breaks after hyphens between letters and inside words wider than a
 *      line, line pitch size / k x 1.25, 0.05 mm tolerance) and drawn line
 *      by line: every render here is compared run by run (text, style,
 *      size, x, baseline y, end x; 0.01 mm) with an independent oracle that
 *      knows nothing of the engine, so TCPDF 6 and TCPDF 7 print the same.
 *      A character outside WinAnsi prints as '?' and is measured as one
 *      (characters that print nothing are dropped).
 *   S7 Prop 65 block: its font is set before writeHTMLCell().
 *   S8 The help text of the labels page describes the combined area.
 *   S9 (owner, 2026-12-17) No statements at all, and no signal word or
 *      pictogram: rule e. "Hazard Statements: None required. Precautionary
 *      Statements: None required." (headings bold), then "Not classified as
 *      hazardous under OSHA HazCom 2024 (29 CFR 1910.1200)." for a product
 *      that is not classified, or the two "None required." alone for a
 *      classified product whose hazard classes have no label elements
 *      (Type G, under its GHS and OSHA names too: "Self-reactive
 *      chemicals"); content chosen at 6 pt (that, without the OSHA sentence,
 *      "No hazard or precautionary statements required.", nothing), sized
 *      as S3. With a signal word or a pictogram: nothing, as before. Lead
 *      decision, 2026-12-17: nothing either for a classified product whose
 *      classification carries label elements (a hazard override that lists
 *      "Skin Corrosion | Category 1B" with the codes left blank; a class
 *      with H320 and no statement). Legacy labels: the statement area
 *      starts below "No GHS pictograms required." (one 6 pt line and the
 *      pictograms' gap) where that prints (not for Skin Corrosion 1B, nor
 *      for a classification with no hazard class and no H-code: a hazard
 *      override with only a signal word); LabelNoHazardsTest checks that
 *      note.
 *
 *   a. HazardStatementRank orders and the GHS sub-code texts.
 *   b. Every render against the oracle: the four stock templates as the
 *      database holds them (migrations 017-047: two old fields, converted
 *      when they print), user templates (side by side, side by side with the
 *      pictograms between, only the hazard field, only the precautionary
 *      field, precautionary field above, the same with the pictograms
 *      between, overlapping fields, overlapping fields with the pictograms
 *      beside, small and very small with the pictograms between, field font
 *      size, a Statements field with an old field left over, a Statements
 *      field under 1 mm with two old fields, a 60 x 8 mm hazard field alone)
 *      and legacy big / small (and private label), 27 statement fixtures
 *      each (Type A / B / C&D, two code-less statements, texts differing by
 *      a trailing ':', characters outside WinAnsi too).
 *   c. The owner's examples and every content rule, hand-written.
 *   d. Frames (S1): one field (stock templates converted when they print,
 *      no gap where the old fields met, side by side one wide block), flow
 *      through two old fields, single field, order, overlap, inside the
 *      frames, old fields under a Statements field print nothing.
 *   e. Words (S2, S5): codes, duplicates, sentences, sub-codes, logging,
 *      characters outside WinAnsi.
 *   f. Prop 65 font, help text, one layout per sheet.
 *
 * Run on both engines (the second with a copy of the tree holding the
 * TCPDF 6 vendor, on PHP 8.1):
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/LabelStatementRulesTest.php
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
use SDS\Services\HazardStatementRank;
use SDS\Services\LabelPDFService;
use SDS\Services\PdfTextMetrics;
use SDS\Services\PictogramHelper;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);

// "No words" lines go to a scratch log (checked in e.).
$errorLog = tempnam(sys_get_temp_dir(), 'lbl');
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

echo 'Engine: ' . (PdfTextMetrics::isTcpdf7() ? 'TCPDF 7 (tc-lib-pdf facade)' : 'TCPDF 6') . "\n\n";

// ---------------------------------------------------------------------
//  The owner's words
// ---------------------------------------------------------------------
const H_HEAD = 'Hazard Statements:';
const P_HEAD = 'Precautionary Statements:';
const H_MORE = 'See SDS for more hazard statements, precautionary statements, and more information.';
const H_NONE = 'See SDS for hazard statements, precautionary statements, and more information.';
const P_MORE = 'See SDS for more precautionary statements.';
const P_NONE = 'See SDS for precautionary statements and more information.';
// Owner, 2026-12-17 (S9): no statements.
const NONE_REQ = 'None required.';
const NONE_SHORT = 'No hazard or precautionary statements required.';
const NOT_CLASSIFIED = 'Not classified as hazardous under OSHA HazCom 2024 (29 CFR 1910.1200).';
const MIN_PT = 6.0;
const STEP = 0.25;
const NOTE_MIN_PT = 1.0;

// Engine-independent geometry: what the spec's layout is built from.
const K      = 72 / 25.4;   // points per mm
const RATIO  = 1.25;        // cell height ratio
const PAD    = 1.000125;    // TCPDF's default cell padding, left and right (mm)
const EPS    = 0.05;        // the spec's line pitch tolerance (mm)
const ASC_DESC = 0.706;     // Helvetica ascent - descent of the core font files (931 - 225, em)
const GLYPH_ASC = 0.718;    // Helvetica glyph box above / below the baseline (em)
const GLYPH_DESC = 0.207;

// ---------------------------------------------------------------------
//  Fixtures: statements as [code, text]
// ---------------------------------------------------------------------
const H = [
    'H225' => 'Highly flammable liquid and vapor', 'H301' => 'Toxic if swallowed', 'H302' => 'Harmful if swallowed',
    'H304' => 'May be fatal if swallowed and enters airways', 'H314' => 'Causes severe skin burns and eye damage',
    'H315' => 'Causes skin irritation', 'H317' => 'May cause an allergic skin reaction', 'H318' => 'Causes serious eye damage',
    'H319' => 'Causes serious eye irritation', 'H330' => 'Fatal if inhaled', 'H335' => 'May cause respiratory irritation',
    'H336' => 'May cause drowsiness or dizziness', 'H340' => 'May cause genetic defects', 'H350' => 'May cause cancer',
    'H360' => 'May damage fertility or the unborn child', 'H361' => 'Suspected of damaging fertility or the unborn child',
    'H370' => 'Causes damage to organs', 'H372' => 'Causes damage to organs through prolonged or repeated exposure',
    'H373' => 'May cause damage to organs through prolonged or repeated exposure', 'H400' => 'Very toxic to aquatic life',
    'H411' => 'Toxic to aquatic life with long lasting effects', 'H412' => 'Harmful to aquatic life with long lasting effects',
    'H240' => 'Heating may cause an explosion', 'H241' => 'Heating may cause a fire or explosion', 'H242' => 'Heating may cause a fire',
    'H300+H310' => 'Fatal if swallowed or in contact with skin', 'H334' => 'May cause allergy or asthma symptoms or breathing difficulties if inhaled',
    'H410' => 'Very toxic to aquatic life with long lasting effects',
];
$st = static fn(string ...$codes): array => array_map(static fn(string $c): array => ['code' => $c, 'text' => H[$c]], $codes);
$withStatements = static function (array $d, ?array $h, ?array $p = null): array {
    if ($h !== null) {
        $d['sections'][2]['h_statements'] = $h;
    }
    if ($p !== null) {
        $d['sections'][2]['p_statements'] = $p;
    }
    return $d;
};
$withDust = static function (array $d): array {
    $d['sections'][2]['hazard_classes'][] = ['class' => 'Combustible Dust', 'category' => '', 'h_codes' => [], 'statement' => 'May form combustible dust concentrations in air.'];
    return $d;
};
$withAsphyxiant = static function (array $d): array {
    $d['sections'][2]['hazard_classes'][] = ['class' => 'Simple Asphyxiant', 'category' => '', 'h_codes' => [], 'statement' => 'May displace oxygen and cause rapid suffocation.'];
    return $d;
};
$moreP = array_map(static fn(array $p): array => ['code' => $p[0], 'text' => $p[1]], [
    ['P201', 'Obtain special instructions before use'], ['P210', 'Keep away from heat, hot surfaces, sparks, open flames and other ignition sources. No smoking'],
    ['P233', 'Keep container tightly closed'], ['P240', 'Ground and bond container and receiving equipment'], ['P261', 'Avoid breathing dust/fume/gas/mist/vapors/spray'],
    ['P270', 'Do not eat, drink or smoke when using this product'], ['P272', 'Contaminated work clothing should not be allowed out of the workplace'],
    ['P303+P361+P353', 'IF ON SKIN (or hair): Take off immediately all contaminated clothing. Rinse skin with water or shower'],
    ['P308+P313', 'IF exposed or concerned: Get medical advice/attention'], ['P403+P235', 'Store in a well-ventilated place. Keep cool'], ['P405', 'Store locked up'],
]);

/**
 * S9: a product with no signal word, pictograms or statements, Section 2 and the hazard result alike: not classified
 * (is_classified false, as SDSGenerator::section2() stores it), or classified in a class with no label elements
 * (Self-Reactive Substances Type G).
 */
$noHazards = static function (array $d, bool $classified = false): array {
    $classes = $classified ? [['class' => 'Self-Reactive Substances', 'category' => 'Type G', 'h_codes' => []]] : [];
    $d['sections'][2] = ['title' => 'Hazard(s) Identification', 'is_classified' => $classified, 'signal_word' => null, 'pictograms' => [],
        'hazard_classes' => $classes, 'h_statements' => [], 'p_statements' => [], 'other_hazards' => 'None known.'];
    $d['hazard_result'] = ['signal_word' => null, 'pictograms' => [], 'hazard_classes' => $classes, 'h_statements' => [], 'p_statements' => [], 'trace' => []];
    return $d;
};
/** S9: Flammable Liquids Category 4 alone: Warning, H227 and its precautionary statements, no pictogram. */
$h227 = static function (array $d) use ($noHazards): array {
    $d = $noHazards($d, true);
    $d['sections'][2]['signal_word'] = 'Warning';
    $d['sections'][2]['hazard_classes'] = [['class' => 'Flammable Liquids', 'category' => 'Category 4', 'h_codes' => ['H227']]];
    $d['sections'][2]['h_statements'] = [['code' => 'H227', 'text' => 'Combustible liquid']];
    $d['sections'][2]['p_statements'] = [
        ['code' => 'P210', 'text' => 'Keep away from heat, hot surfaces, sparks, open flames and other ignition sources. No smoking'],
        ['code' => 'P280', 'text' => 'Wear protective gloves/protective clothing/eye protection/face protection'],
        ['code' => 'P370+P378', 'text' => 'In case of fire: Use dry sand, dry chemical or alcohol-resistant foam to extinguish'],
        ['code' => 'P403+P235', 'text' => 'Store in a well-ventilated place. Keep cool'],
        ['code' => 'P501', 'text' => 'Dispose of contents/container in accordance with local regulations'],
    ];
    $d['hazard_result'] = array_intersect_key($d['sections'][2], array_flip(['signal_word', 'pictograms', 'hazard_classes', 'h_statements', 'p_statements'])) + ['trace' => []];
    return $d;
};

/** S9: classified in $classes only: no signal word, pictogram or statement, Section 2 and the hazard result alike. */
$classifiedOnly = static function (array $d, array $classes) use ($noHazards): array {
    $d = $noHazards($d, true);
    $d['sections'][2]['hazard_classes'] = $classes;
    $d['hazard_result']['hazard_classes'] = $classes;
    return $d;
};

$base   = SdsFixture::localise(SdsFixture::base(), 'en');
$danger = SdsFixture::danger($base);   // the harness Danger fixture: 6 H (H315 H319 H411 H225 H318 H350), 7 P
$pBase  = $base['sections'][2]['p_statements'];
$long   = $withStatements($danger, $st('H315', 'H319', 'H411', 'H225', 'H318', 'H350', 'H302', 'H317', 'H335', 'H361', 'H373', 'H412'), array_merge($pBase, $moreP));
$crowdedP0 = ['code' => 'P303+P361+P353', 'text' => 'IF ON SKIN (or hair): Take off immediately all contaminated clothing. Rinse skin with water or shower. Wash contaminated clothing before reuse and keep it away from food, drink and animal feeding stuffs'];
$crowded = $withStatements($long, array_merge($long['sections'][2]['h_statements'], $st('H340', 'H360', 'H370', 'H372')), array_merge([$crowdedP0], $long['sections'][2]['p_statements']));
$two = $withStatements($base, $st('H315', 'H319'), array_slice($pBase, 0, 4));
$two['sections'][2]['signal_word'] = 'Warning';

$fixtures = [
    'base'    => $base,
    'danger'  => $danger,
    'long'    => $long,
    'crowded' => $crowded,
    'two4'    => $two,
    'twelve'  => $withStatements($danger, $st('H225', 'H302', 'H304', 'H314', 'H317', 'H330', 'H335', 'H340', 'H350', 'H360', 'H372', 'H411'), array_merge($pBase, $moreP)),
    'Honly'   => $withStatements($danger, null, []),
    'Ponly'   => $withStatements($base, [], null),
    'PonlyLong' => $withStatements($base, [], array_merge($long['sections'][2]['p_statements'], $moreP, $moreP)),
    'none'    => $withStatements($base, [], []),
    'dust'    => $withStatements($withDust($base), [], null),
    'dustDanger'  => $withDust($danger),
    'dustCrowded' => $withDust($crowded),
    'missing' => $withStatements($danger, array_merge($st('H225', 'H318'), [['code' => 'H360FD', 'text' => ''], ['code' => 'H999', 'text' => '']]),
        [['code' => 'P264', 'text' => 'Wash hands thoroughly after handling'], ['code' => 'P235+P410', 'text' => ''], ['code' => 'P999', 'text' => ''], ['code' => 'P280+P264', 'text' => '']]),
    'subcodes' => $withStatements($base, [['code' => 'H350i', 'text' => ''], ['code' => 'H360Fd', 'text' => ''], ['code' => 'H361fd', 'text' => ''], ['code' => 'H360Df', 'text' => ''], ['code' => 'H373xyz', 'text' => '']], null),
    'degree'  => $withStatements($danger, null, [['code' => 'P210', 'text' => 'Keep away from heat'], ['code' => 'P410+P412', 'text' => 'Protect from sunlight. Do not expose to temperatures exceeding 50°C/122°F'],
        ['code' => 'P412', 'text' => 'Do not expose to temperatures exceeding 50 °C/122 °F.'], ['code' => 'P501', 'text' => 'Dispose of contents/container [per local rules] — “approved” site; €5 fee ‘sic’']]),
    'longword' => $withStatements($base, [['code' => 'H315', 'text' => 'Causes skin irritation with Pneumonoultramicroscopicsilicovolcanoconiosislikesubstanceextraordinarilylongwordwithoutanybreaks'],
        ['code' => 'H319', 'text' => 'Self-heating in large quantities; may catch fire with an extra-long-hyphenated-compound-word-that-must-break-after-hyphens-somewhere'],
        ['code' => 'H411', 'text' => 'Toxic to aquatic life']], null),
    'punct'   => $withStatements($base, [['code' => 'H315', 'text' => 'Causes skin irritation:'], ['code' => 'H319', 'text' => 'Causes serious eye irritation..'], ['code' => 'H411', 'text' => "Toxic to\n aquatic   life!"]],
        [['code' => 'P264', 'text' => 'Wash hands?'], ['code' => 'P230', 'text' => 'Keep wetted with...'], ['code' => 'P273', 'text' => 'Avoid release;'], ['code' => 'P501', 'text' => 'Dispose,']]),
    'dups'    => $withStatements($danger, array_merge($st('H315', 'H319'), [['code' => 'H315', 'text' => '  causes skin irritation. '], ['code' => 'H318', 'text' => 'Causes serious eye damage'], ['code' => 'H318', 'text' => 'CAUSES SERIOUS EYE DAMAGE']]),
        [['code' => 'P264', 'text' => 'Wash hands thoroughly after handling'], ['code' => 'P264', 'text' => 'Wash hands thoroughly after handling.'], ['code' => 'P273', 'text' => 'Avoid release to the environment']]),
    'pprio'   => $withStatements($danger, null, [['code' => 'P501', 'text' => 'Dispose of contents/container in accordance with local regulations'], ['code' => 'P405', 'text' => 'Store locked up'],
        ['code' => 'P264', 'text' => 'Wash hands thoroughly after handling'], ['code' => 'P280', 'text' => 'Wear protective gloves/protective clothing/eye protection/face protection'],
        ['code' => 'P305+P351+P338', 'text' => 'IF IN EYES: Rinse cautiously with water for several minutes. Remove contact lenses, if present and easy to do. Continue rinsing']]),
    // Self-reactive Type A (H240), B (H241), C&D (H242): ranked as categories 1, 2, 3.
    'typeA'   => $withStatements($danger, $st('H225', 'H240', 'H241', 'H242', 'H300+H310', 'H304', 'H314', 'H318', 'H334', 'H340', 'H350', 'H372', 'H410'), array_slice($pBase, 0, 6)),
    // Two code-less class statements (OSHA HNOC).
    'dust2'   => $withStatements($withAsphyxiant($withDust($base)), $st('H372', 'H334', 'H373'), array_slice($pBase, 0, 4)),
    'dust1'   => $withStatements($withDust($base), $st('H372', 'H334', 'H373'), array_slice($pBase, 0, 4)),
    // Texts that differ only by a trailing ':' / ';' / ',' / '.' print one sentence.
    'dupColon' => $withStatements($base, [['code' => 'H315', 'text' => 'Causes skin irritation'], ['code' => 'H315', 'text' => 'causes skin irritation.'],
        ['code' => 'H319', 'text' => 'Causes serious eye irritation'], ['code' => 'H319', 'text' => 'Causes serious eye irritation:']],
        [['code' => 'P264', 'text' => 'Wash hands thoroughly after handling'], ['code' => 'P264', 'text' => 'Wash hands thoroughly after handling.'],
         ['code' => 'P280', 'text' => 'Wear eye protection:'], ['code' => 'P280', 'text' => 'Wear eye protection'],
         ['code' => 'P273', 'text' => 'Avoid release to the environment;'], ['code' => 'P273', 'text' => 'Avoid release to the environment,']]),
    // White space before the closing punctuation, (narrow) no-break spaces at the ends, mixed closing punctuation:
    // each text once, one full stop, no gap printed twice as wide.
    'spacing' => $withStatements($base, [['code' => 'H315', 'text' => 'Causes skin irritation .'], ['code' => 'H315', 'text' => 'Causes skin irritation'],
        ['code' => 'H319', 'text' => "Causes serious eye irritation\u{202F}"], ['code' => 'H319', 'text' => 'Causes serious eye irritation'],
        ['code' => 'H411', 'text' => "\u{00A0}Toxic to aquatic life with long lasting effects\u{00A0}."], ['code' => 'H317', 'text' => "May cause an \u{00A0} allergic skin reaction.:"]],
        [['code' => 'P264', 'text' => 'Wash hands thoroughly after handling .'], ['code' => 'P264', 'text' => "Wash hands thoroughly after handling\u{00A0}"],
         ['code' => 'P273', 'text' => 'Avoid release to the environment !.'], ['code' => 'P280', 'text' => "Wear\u{00A0}\u{00A0}eye protection ;"], ['code' => 'P280', 'text' => 'Wear eye protection'],
         ['code' => 'P230', 'text' => 'Keep wetted with . . .']]),
    // Texts of only punctuation have no words: the code's words print; code-less ones are left out.
    'punctOnly' => $withStatements($base, [['code' => 'H315', 'text' => '.'], ['code' => 'H319', 'text' => " : \u{00A0}"], ['code' => '', 'text' => '...']],
        [['code' => 'P264', 'text' => '?'], ['code' => 'P273', 'text' => '!'], ['code' => 'P280', 'text' => 'Wear eye protection']]),
    // Characters outside WinAnsi: '?' on both engines; invisible ones dropped.
    'unicode' => $withStatements($base, [['code' => 'H315', 'text' => "Causes\u{2003}skin\u{00AD} irri\u{200B}tation\u{FEFF}\x07"], ['code' => 'H319', 'text' => "Causes serious eye irritation \u{1F600} at \u{2265}\u{202F}2 %"]],
        [['code' => 'P378', 'text' => str_repeat("Use CO\u{2082} \u{2192} extinguish ", 12)], ['code' => 'P412', 'text' => "Do not expose to temperatures \u{2265}\u{00A0}50\u{00B0}C \u{FFFD}"],
         ['code' => 'P235', 'text' => "Keep cool \u{2264}"], ['code' => 'P235', 'text' => "Keep cool \u{2265}"]]),
    // S9 (owner, 2026-12-17): not classified (as SDSGenerator gives it), a class with no label elements, H227 alone (no pictogram).
    'nohaz'   => $noHazards($base),
    'typeG'   => $noHazards($base, true),
    'h227'    => $h227($base),
    // S9 (lead decision, 2026-12-17): a classification that carries label elements but none reached the label: a Replace
    // hazard override as the form saves "Skin Corrosion | Category 1B" with the codes left blank; a class with H-codes
    // (H320) whose statements are missing.
    'ovSkin1B'   => $classifiedOnly($base, [['class' => 'Skin Corrosion', 'category' => 'Category 1B']]),
    'eye2bCodes' => $classifiedOnly($base, [['class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2B', 'h_codes' => ['H320']]]),
    // S9: Type G under the OSHA name (no label elements); a Replace override with only a signal word (no class, no H-code:
    // nothing to tell whether a pictogram is required).
    'typeGOsha'  => $classifiedOnly($base, [['class' => 'Self-reactive chemicals', 'category' => 'Type G']]),
    'swOnly'     => (static function (array $d): array {
        $d['sections'][2]['signal_word'] = 'Danger';
        $d['hazard_result']['signal_word'] = 'Danger';
        return $d;
    })($classifiedOnly($base, [])),
];

// ---------------------------------------------------------------------
//  Templates: the stock label_templates rows (migrations 017-047, the two
//  old statement fields, as the database holds them until
//  scripts/convert-label-statement-fields.php runs) and user templates
// ---------------------------------------------------------------------
$templates = [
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
$user = ['label_width' => '63.5000', 'label_height' => '39.6875', 'cols' => 1, 'rows' => 1, 'margin_left' => '10', 'margin_top' => '10', 'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => '7.0'];
$templates += [
    // side by side, hazard field on the left, nothing between: one wide field
    'SIDE'     => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":49,"height":70},"precautionary_statements":{"x":51,"y":12,"width":49,"height":70},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}'],
    // side by side with the pictograms between: two linked fields, left then right
    'COLUMNS'  => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":40,"height":70},"pictograms":{"x":41,"y":12,"width":18,"height":70},"precautionary_statements":{"x":60,"y":12,"width":40,"height":70},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}'],
    'ONLYH'    => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":100,"height":72},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}'],
    'ONLYP'    => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"precautionary_statements":{"x":0,"y":12,"width":100,"height":72}}'],
    // the precautionary field above the hazard field, nothing between: one field
    'REVERSED' => $user + ['field_layout' => '{"precautionary_statements":{"x":0,"y":12,"width":100,"height":35},"hazard_statements":{"x":0,"y":50,"width":100,"height":35}}'],
    // the same with the pictograms between: two fields, the upper (precautionary) one first
    'REVERSEDGAP' => $user + ['field_layout' => '{"precautionary_statements":{"x":0,"y":12,"width":100,"height":33},"pictograms":{"x":0,"y":46,"width":100,"height":6},"hazard_statements":{"x":0,"y":53,"width":100,"height":33}}'],
    // overlapping, nothing else in the way: one field (10% to 90%)
    'OVERLAP'  => $user + ['field_layout' => '{"hazard_statements":{"x":0,"y":10,"width":100,"height":50},"precautionary_statements":{"x":0,"y":40,"width":100,"height":50}}'],
    // overlapping, the second narrower, the pictograms beside it: two fields, the second keeps only its part below the first
    'OVERLAPGAP' => $user + ['field_layout' => '{"hazard_statements":{"x":0,"y":10,"width":100,"height":50},"precautionary_statements":{"x":0,"y":40,"width":80,"height":50},"pictograms":{"x":82,"y":62,"width":18,"height":28}}'],
    // small fields with the pictograms between them: two fields
    'TINY'     => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":20,"width":60,"height":15},"pictograms":{"x":0,"y":37,"width":60,"height":16},"precautionary_statements":{"x":0,"y":55,"width":60,"height":15}}'],
    'MICRO'    => $user + ['field_layout' => '{"hazard_statements":{"x":0,"y":20,"width":40,"height":7},"pictograms":{"x":0,"y":30,"width":40,"height":17},"precautionary_statements":{"x":0,"y":50,"width":40,"height":7}}'],
    // one field at the hazard field's 9 pt (the precautionary field's 6 pt is not carried)
    'FONT9'    => $user + ['field_layout' => '{"hazard_statements":{"x":0,"y":0,"width":100,"height":45,"font_size":9},"precautionary_statements":{"x":0,"y":50,"width":100,"height":45,"font_size":6}}'],
    // a Statements field at 8 pt and an old hazard field left over below it: the old field prints nothing
    'STMTOLD'  => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"statements":{"x":0,"y":12,"width":100,"height":60,"font_size":8},"hazard_statements":{"x":0,"y":75,"width":100,"height":25}}'],
    // a Statements field under 1 mm (0.6 x 0.75 mm, does not print) inside the box around two old fields: replaced by one field over both
    'STMTTINY' => $user + ['field_layout' => '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"statements":{"x":50,"y":45,"width":1,"height":2},"hazard_statements":{"x":0,"y":12,"width":100,"height":35},"precautionary_statements":{"x":0,"y":50,"width":100,"height":35}}'],
    // a 60 x 8 mm hazard field alone on a 101.6 x 50.8 mm label: two lines at 6 pt
    'EDGE'     => ['label_width' => '101.6000', 'label_height' => '50.8000'] + $user + ['field_layout' => '{"hazard_statements":{"x":26,"y":11,"width":60.25,"height":16.4}}'],
    // Review 2026-12-15: lines that print past their own field, beside the space the two old fields left empty: two fields (merged, the
    // statements printed over them). The lot number (6 pt, 22 mm) runs past its 19.9 mm field into x 20-40 %...
    'LOTCORNER' => ['label_width' => '101.6000', 'label_height' => '50.8000'] + $user + ['field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":20,"height":12},"hazard_statements":{"x":40,"y":0,"width":60,"height":30},"precautionary_statements":{"x":20,"y":40,"width":80,"height":30}}'],
    // ... "NET WT: 1 kg" (6 pt, 13.5 mm) runs left out of its 10 mm field into x 40-80 % ...
    'NWLEFT'    => ['label_width' => '101.6000', 'label_height' => '50.8000'] + $user + ['field_layout' => '{"hazard_statements":{"x":0,"y":0,"width":40,"height":30},"net_weight":{"x":80,"y":0,"width":10,"height":12},"precautionary_statements":{"x":0,"y":40,"width":80,"height":30}}'],
    // ... and "DANGER" (6 pt, 9.2 mm, centred on a 3.7 mm field) runs into the gap between the stacked fields.
    'SIGNALNARROW' => $user + ['field_layout' => '{"signal_word":{"x":14,"y":48,"width":6,"height":8},"hazard_statements":{"x":20,"y":12,"width":30,"height":35},"precautionary_statements":{"x":20,"y":57,"width":30,"height":30}}'],
];

// ---------------------------------------------------------------------
//  Oracle: the spec written out, independent of LabelPDFService and of the engine
// ---------------------------------------------------------------------
$widthsR = (new ReflectionClassConstant(PdfText::class, 'HELVETICA'))->getValue();
$widthsB = (new ReflectionClassConstant(PdfText::class, 'HELVETICA_BOLD'))->getValue();
$winAnsi = array_flip((new ReflectionClassConstant(PdfText::class, 'WIN_ANSI'))->getValue());
/** Width of $s in Helvetica (Bold), 1/1000 em, from the Adobe core metrics. */
$em = static function (string $s, bool $bold) use ($widthsR, $widthsB, $winAnsi): float {
    $sum = 0;
    foreach (mb_str_split($s) as $c) {
        $cp = mb_ord($c);
        $code = ($cp >= 32 && $cp <= 126) || ($cp >= 160 && $cp <= 255) ? $cp : ($winAnsi[$cp] ?? 0x3F);
        $sum += ($bold ? $widthsB : $widthsR)[$code - 32];
    }
    return (float) $sum;
};
/**
 * Words of a paragraph as the core Helvetica prints them on both engines (a
 * character outside WinAnsi as '?'): [bold, piece, space before]; pieces
 * split after a hyphen between letters.
 */
$oWords = static function (array $segments) use ($winAnsi): array {
    $out = [];
    foreach ($segments as [$bold, $text]) {
        $printed = '';
        foreach (mb_str_split($text) as $c) {
            $cp = mb_ord($c);
            $printed .= ($cp >= 0x20 && $cp <= 0x7E) || ($cp >= 0xA0 && $cp <= 0xFF) || isset($winAnsi[$cp]) ? $c : '?';
        }
        foreach (explode(' ', $printed) as $word) {
            if ($word === '') {
                continue;
            }
            foreach (preg_split('/(?<=\p{L}[-\x{058A}\x{2010}\x{2012}\x{2013}])(?=\p{L})/u', $word) as $i => $piece) {
                $out[] = [$bold, $piece, $i === 0 && $out !== []];
            }
        }
    }
    return $out;
};
/**
 * Lines of $segments at $size in $frames (['w','h'], fill order), or null
 * when they do not fit: [frame, line, runs: [bold, text, x (mm from the
 * line start), w]].
 */
$oLines = static function (array $segments, array $frames, float $size) use ($oWords, $em): ?array {
    $pitch = $size / K * RATIO;
    $words = $oWords($segments);
    if ($words === []) {
        return [];
    }
    $mm = $size / 1000 / K;
    // A frame narrower than the widest character of the text at this size is not used.
    $widest = 0.0;
    foreach ($words as [$bold, $text]) {
        preg_match_all('/\X/u', $text, $cs);
        foreach ($cs[0] as $c) {
            $widest = max($widest, $em($c, $bold) * $mm);
        }
    }
    $slots = [];
    foreach ($frames as $i => $f) {
        $n = (int) floor(($f['h'] + EPS) / $pitch);
        if ($n > 0 && $f['w'] - 2 * PAD > 0 && $f['w'] - 2 * PAD + 1e-9 >= $widest) {
            $slots[] = ['frame' => $i, 'n' => $n, 'w' => $f['w'] - 2 * PAD];
        }
    }
    if ($slots === []) {
        return null;
    }
    $lines = [];
    $s = 0;
    $l = 0;
    $items = [];
    $used = 0.0;
    $break = static function () use (&$lines, &$items, &$used, &$s, &$l, $slots): bool {
        $lines[] = ['frame' => $slots[$s]['frame'], 'line' => $l, 'items' => $items];
        $items = [];
        $used = 0.0;
        $l++;
        if ($l === $slots[$s]['n']) {
            $s++;
            $l = 0;
        }
        return $s < count($slots);
    };
    foreach ($words as [$bold, $text, $space]) {
        $w = $em($text, $bold) * $mm;
        $gap = $space && $items !== [] ? 278 * $mm : 0.0;
        if ($items !== [] && $used + $gap + $w <= $slots[$s]['w'] + 1e-9) {
            $items[] = [$bold, $text, $used + $gap, $w, $gap > 0];
            $used += $gap + $w;
            continue;
        }
        if ($items !== [] && !$break()) {
            return null;
        }
        if ($w <= $slots[$s]['w'] + 1e-9) {
            $items[] = [$bold, $text, 0.0, $w, false];
            $used = $w;
            continue;
        }
        preg_match_all('/\X/u', $text, $m);
        foreach ($m[0] as $c) {
            $cw = $em($c, $bold) * $mm;
            if ($items !== [] && $used + $cw > $slots[$s]['w'] + 1e-9 && !$break()) {
                return null;
            }
            if ($cw > $slots[$s]['w'] + 1e-9) {
                return null;   // a character wider than a whole line: a smaller size
            }
            $items[] = [$bold, $c, $used, $cw, false];
            $used += $cw;
        }
    }
    if ($items !== []) {
        $lines[] = ['frame' => $slots[$s]['frame'], 'line' => $l, 'items' => $items];
    }
    // Words of one style next to each other are one run.
    foreach ($lines as &$line) {
        $runs = [];
        foreach ($line['items'] as [$bold, $text, $x, $w, $space]) {
            $k = count($runs) - 1;
            if ($k >= 0 && $runs[$k]['bold'] === $bold) {
                $runs[$k]['text'] .= ($space ? ' ' : '') . $text;
                $runs[$k]['w'] = $x + $w - $runs[$k]['x'];
            } else {
                $runs[] = ['bold' => $bold, 'text' => $text, 'x' => $x, 'w' => $w];
            }
        }
        $line['runs'] = $runs;
        unset($line['items']);
    }
    return $lines;
};
/** English words of a code (GHSStatements; combined: its parts; sub-code: its base). */
$oCodeWords = static function (string $code, string $kind) use (&$oCodeWords): string {
    $t = trim($kind === 'P' ? GHSStatements::pText($code) : (GHSStatements::hText($code) ?: GHSStatements::subCodeHText($code)));
    if ($t !== '') {
        return $t;
    }
    if (str_contains($code, '+')) {
        $parts = [];
        foreach (explode('+', $code) as $c) {
            $w = $oCodeWords(trim($c), $kind);
            if ($w === '') {
                return '';
            }
            $parts[] = rtrim($w, '.');
        }
        return implode('. ', $parts);
    }
    return preg_match('/^([HP]\d{3})\D/i', $code, $m) ? $oCodeWords(strtoupper($m[1]), $kind) : '';
};
/**
 * A statement's text: white space (Unicode spaces too) one space;
 * characters that print nothing (control, format, U+FFFD) dropped; U+2007 /
 * U+202F a no-break space; each gap of spaces and no-break spaces one
 * character (a no-break space only when the whole gap is), none at the ends.
 */
$oTidy = static function (string $t): string {
    $chars = [];
    foreach (mb_str_split($t) as $c) {
        $cp = mb_ord($c);
        if (in_array($cp, [0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x85, 0x1680, 0x2028, 0x2029, 0x205F, 0x3000], true) || ($cp >= 0x2000 && $cp <= 0x200A && $cp !== 0x2007)) {
            $chars[] = ' ';
        } elseif ($cp === 0x2007 || $cp === 0x202F) {
            $chars[] = "\u{00A0}";
        } elseif ($cp !== 0xFFFD && !preg_match('/^[\p{Cc}\p{Cf}]$/u', $c)) {
            $chars[] = $c;
        }
    }
    $out = '';
    $gap = null;   // the gap being read: ' ' once it has a space, else NBSP
    foreach ($chars as $c) {
        if ($c === ' ' || $c === "\u{00A0}") {
            $gap = $gap === ' ' || $c === ' ' ? ' ' : "\u{00A0}";
            continue;
        }
        $out .= ($gap !== null && $out !== '' ? $gap : '') . $c;
        $gap = null;
    }
    return $out;
};
/** Whether a text has words: a letter or a digit somewhere. */
$oHasWords = static fn(string $t): bool => preg_match('/[\p{L}\p{N}]/u', $t) === 1;
/** [statements with words, number without words]; a text of only punctuation has none: the code's words, if any. */
$oResolve = static function (array $stmts, string $kind) use ($oCodeWords, $oTidy, $oHasWords): array {
    $out = [];
    $missing = 0;
    foreach ($stmts as $s) {
        $code = trim((string) ($s['code'] ?? ''));
        $text = $oTidy((string) ($s['text'] ?? ''));
        if (!$oHasWords($text)) {
            $text = $code !== '' && $oHasWords($oCodeWords($code, $kind)) ? $oCodeWords($code, $kind) : '';
        }
        if ($text !== '') {
            $out[] = ['code' => $code, 'text' => $text];
        } elseif ($code !== '') {
            $missing++;
        }
    }
    return [$out, $missing];
};
/**
 * A statement as the sentence it prints as: its closing punctuation without
 * white space; "..." kept, '!' / '?' / '…' kept up to the last of them, any
 * other closing '.', ':', ';', ',' (or none) one full stop.
 */
$oSentence = static function (string $t): string {
    $chars = mb_str_split($t);
    $end = '';
    while ($chars !== [] && preg_match('/^[\s\x{00A0}.:;,!?…]$/u', end($chars))) {
        $c = array_pop($chars);
        $end = (preg_match('/^[\s\x{00A0}]$/u', $c) ? '' : $c) . $end;
    }
    $body = implode('', $chars);
    if ($end === '...') {
        return $body . $end;
    }
    $last = max(mb_strrpos($end, '!') === false ? -1 : mb_strrpos($end, '!'), mb_strrpos($end, '?') === false ? -1 : mb_strrpos($end, '?'),
        mb_strrpos($end, '…') === false ? -1 : mb_strrpos($end, '…'));
    return $body . ($last >= 0 ? mb_substr($end, 0, $last + 1) : '.');
};
/** Each printed sentence once (case, a no-break space for a space and the closing full stop ignored). */
$oOnce = static function (array $stmts) use ($oSentence): array {
    $seen = [];
    return array_values(array_filter($stmts, static function (array $s) use (&$seen, $oSentence): bool {
        $k = mb_strtolower(rtrim(str_replace("\u{00A0}", ' ', $oSentence($s['text'])), '. '));
        return !isset($seen[$k]) && ($seen[$k] = true);
    }));
};
$oSentences = static fn(array $stmts): string => implode(' ', array_map(static fn(array $s): string => $oSentence($s['text']), $stmts));
$oSizes = static function (float $base, float $floor): array {
    $out = [];
    for ($s = max($base, MIN_PT); $s > MIN_PT + 1e-9; $s -= STEP) {
        $out[] = round($s, 4);
    }
    for ($s = MIN_PT; $s >= $floor - 1e-9; $s -= STEP) {
        $out[] = round($s, 4);
    }
    return $out;
};
/** S9: the product is classified (Section 2's is_classified, else any signal word, pictogram, hazard class or hazard statement; each value from Section 2, else the hazard result). */
$oClassified = static function (array $d): bool {
    $get = static fn(string $k) => $d['sections'][2][$k] ?? $d['hazard_result'][$k] ?? null;
    return array_key_exists('is_classified', $d['sections'][2] ?? [])
        ? (bool) $d['sections'][2]['is_classified']
        : !empty($get('signal_word')) || !empty($get('pictograms')) || !empty($get('hazard_classes')) || !empty($get('h_statements'));
};
/**
 * S9 (lead decision, 2026-12-17), hand-written from GHS Rev. 9 / OSHA HazCom 2024 Appendix C for the fixtures' classes:
 * a class with no label elements is Type G of Self-Reactive Substances (GHS: "Self-reactive substances and mixtures",
 * OSHA: "Self-reactive chemicals") or Organic Peroxides with no H-codes of its own (every GHSHazardData category carries
 * an H-code: checked in a.); whether a class or an H-code carries a pictogram (null: not known, counts as carrying one).
 */
$oNoElements = static fn(array $hc): bool => empty($hc['h_codes'])
    && preg_match('/^(self-reactive substances|self-reactive substances and mixtures|self-reactive chemicals|organic peroxides)$/i', trim((string) ($hc['class'] ?? ''))) === 1
    && preg_match('/^type g$/i', trim((string) ($hc['category'] ?? ''))) === 1;
const O_CLASS_PICTOGRAM = ['self-reactive substances|type g' => false, 'self-reactive chemicals|type g' => false, 'flammable liquids|category 4' => false,
    'skin corrosion|category 1b' => true, 'serious eye damage/eye irritation|category 2b' => false];
const O_CODE_PICTOGRAM = ['H227' => false, 'H320' => false, 'H314' => true];
/**
 * S9: whether "No GHS pictograms required." prints (LabelNoHazardsTest checks the note itself): no pictogram code, and
 * the product is not classified, or it has a hazard class or a hazard statement code and none of its classes and codes
 * carries a pictogram (a classification with neither, such as a signal word alone, is unknown: no note).
 */
$oPictogramNote = static function (array $d) use ($oClassified): bool {
    $get = static fn(string $k) => $d['sections'][2][$k] ?? $d['hazard_result'][$k] ?? null;
    if (array_filter((array) ($get('pictograms') ?? []), static fn($c): bool => is_string($c) && trim($c) !== '') !== []) {
        return false;
    }
    if (!$oClassified($d)) {
        return true;
    }
    $any = false;
    foreach ((array) ($get('hazard_classes') ?? []) as $hc) {
        $codes = (array) ($hc['h_codes'] ?? []);
        $known = O_CLASS_PICTOGRAM[mb_strtolower(trim((string) $hc['class']) . '|' . trim((string) ($hc['category'] ?? '')))] ?? null;
        if (($known ?? ($codes === [])) || array_filter($codes, static fn(string $c): bool => O_CODE_PICTOGRAM[$c] ?? true) !== []) {
            return false;
        }
        $any = true;
    }
    foreach ((array) ($get('h_statements') ?? []) as $st) {
        if (trim((string) ($st['code'] ?? '')) !== '' && (O_CODE_PICTOGRAM[trim((string) $st['code'])] ?? true)) {
            return false;
        }
        $any = $any || trim((string) ($st['code'] ?? '')) !== '';
    }
    return $any;
};
/**
 * S9: what follows "Hazard Statements: None required. Precautionary Statements: None required." on a label of $d with no
 * statements: null when the label has a signal word or a pictogram code (nothing prints); NOT_CLASSIFIED when the product
 * is not classified; '' when it is classified and it has hazard classes, none of which carries label elements (Type G);
 * null for any other classified product (lead decision, 2026-12-17: an override class such as "Skin Corrosion | Category
 * 1B" with the codes left blank, a class with H-codes whose statements are missing: nothing prints, as before).
 */
$oNoneTail = static function (array $d) use ($oClassified, $oNoElements): ?string {
    $get = static fn(string $k) => $d['sections'][2][$k] ?? $d['hazard_result'][$k] ?? null;
    $codes = array_filter((array) ($get('pictograms') ?? []), static fn($c): bool => is_string($c) && trim($c) !== '');
    if (trim((string) $get('signal_word')) !== '' || $codes !== []) {
        return null;
    }
    if (!$oClassified($d)) {
        return NOT_CLASSIFIED;
    }
    $classes = (array) ($get('hazard_classes') ?? []);
    return $classes !== [] && array_filter($classes, static fn(array $hc): bool => !$oNoElements($hc)) === [] ? '' : null;
};
/**
 * What the area prints (S4, S9): ['kind', 'segments' ([bold, text]), 'size',
 * 'lines'] for hazard / precautionary statement lists as the label service
 * receives them, frames, the label's size and $noneTail ($oNoneTail()).
 */
$oExpect = static function (array $hIn, array $pIn, array $frames, float $base, ?string $noneTail = null) use ($oResolve, $oOnce, $oSentences, $oLines, $oSizes): array {
    [$h, $hMiss] = $oResolve($hIn, 'H');
    [$p, $pMiss] = $oResolve($pIn, 'P');
    $fits = static fn(array $seg): bool => $oLines($seg, $frames, MIN_PT) !== null;
    $done = static function (string $kind, array $seg, bool $note = false) use ($oLines, $oSizes, $frames, $base): array {
        foreach ($oSizes($base, $note ? NOTE_MIN_PT : MIN_PT) as $size) {
            $lines = $oLines($seg, $frames, $size);
            if ($lines !== null) {
                return ['kind' => $kind, 'segments' => $seg, 'size' => $size, 'lines' => $lines];
            }
        }
        return ['kind' => $kind . ' (nothing fits)', 'segments' => [], 'size' => 0.0, 'lines' => []];
    };
    $pOptions = static function (array $lead) use ($p, $pMiss, $oOnce, $oSentences): array {
        $given = $oOnce($p);
        $prio = array_merge(
            array_values(array_filter($given, static fn(array $s): bool => preg_match('/^P[23]\d\d/i', $s['code']) === 1)),
            array_values(array_filter($given, static fn(array $s): bool => preg_match('/^P[23]\d\d/i', $s['code']) !== 1))
        );
        $opts = [];
        if ($pMiss === 0 && $given !== []) {
            $opts[] = ['P all', array_merge($lead, [[true, P_HEAD], [false, $oSentences($given)]])];
        }
        for ($n = $pMiss > 0 ? count($prio) : count($prio) - 1; $n >= 1; $n--) {
            $opts[] = ["P {$n}", array_merge($lead, [[true, P_HEAD], [false, $oSentences(array_slice($prio, 0, $n)) . ' ' . P_MORE]])];
        }
        $opts[] = ['P heading + none', array_merge($lead, [[true, P_HEAD], [false, P_NONE]])];
        if ($lead !== []) {
            $last = array_pop($lead);
            $opts[] = ['P none, no heading', array_merge($lead, [[$last[0], $last[1] . ' ' . P_NONE]])];
        }
        return $opts;
    };
    if ($h !== [] || $hMiss > 0) {
        $allH = [[true, H_HEAD], [false, $oSentences($oOnce(HazardStatementRank::byCode($h)))]];
        if ($hMiss === 0 && $fits($allH)) {
            if ($p !== [] || $pMiss > 0) {
                foreach ($pOptions($allH) as [$kind, $seg]) {
                    if ($fits($seg)) {
                        return $done("a: all H, {$kind}", $seg);
                    }
                }
            }
            return $done('a: all H only', $allH);
        }
        // Most -> least hazardous, code-less first: as many as fit, down to one.
        $sev = $oOnce(HazardStatementRank::bySeverity($h));
        for ($n = $hMiss > 0 ? count($sev) : count($sev) - 1; $n >= 1; $n--) {
            $seg = [[true, H_HEAD], [false, $oSentences(array_slice($sev, 0, $n)) . ' ' . H_MORE]];
            if ($fits($seg)) {
                return $done("b: {$n} H", $seg);
            }
        }
        $seg = [[true, H_HEAD], [false, H_NONE]];
        return $fits($seg) ? $done('c: heading + note', $seg) : $done('c: note alone', [[false, H_NONE]], true);
    }
    if ($p === [] && $pMiss === 0) {
        if ($noneTail === null) {
            return ['kind' => 'none', 'segments' => [], 'size' => 0.0, 'lines' => []];
        }
        // S9: the first that fits at 6 pt, sized as S3; never below 6 pt.
        $both = [[true, H_HEAD], [false, NONE_REQ], [true, P_HEAD], [false, NONE_REQ]];
        $options = $noneTail === '' ? [] : ['e: none required, not classified' => [[true, H_HEAD], [false, NONE_REQ], [true, P_HEAD], [false, NONE_REQ . ' ' . $noneTail]]];
        $options += ['e: none required' => $both, 'e: none required, short' => [[false, NONE_SHORT]]];
        foreach ($options as $kind => $seg) {
            if ($fits($seg)) {
                return $done($kind, $seg);
            }
        }
        return ['kind' => 'e: nothing fits', 'segments' => [], 'size' => 0.0, 'lines' => []];
    }
    foreach ($pOptions([]) as [$kind, $seg]) {
        if ($fits($seg)) {
            return $done("d: {$kind}", $seg);
        }
    }
    return $done('d: note alone', [[false, P_NONE]], true);
};

// ---------------------------------------------------------------------
//  Frames (S1), as the spec places them
// ---------------------------------------------------------------------
/**
 * The layout as it prints (S1, owner 2026-12-15), in percent of the label
 * inside its 1 mm padding: a Statements field of 1 mm x 1 mm or more stays;
 * else two old fields of that size become one Statements field over the box
 * around both (the hazard field's font_size), unless another field with a
 * position (printed or not; a Statements field too small to print is
 * replaced) shares some area with that box, or the row of a lot or net
 * weight field (full width, at least 2.6 mm tall), or a signal word's reach
 * (12 mm wide, centred; 1.2 x its height, at least 2.6 mm) shares some area
 * with the part of the box neither old field covers (review 2026-12-15:
 * their lines print past their own fields); else one old field of that
 * size is the Statements field.
 */
$oMerge = static function (array $layout, float $lw, float $lh): array {
    $counts = static fn($f): bool => is_array($f) && isset($f['x'], $f['y'], $f['width'], $f['height'])
        && $f['width'] / 100 * ($lw - 2) >= 1 && $f['height'] / 100 * ($lh - 2) >= 1;
    if ($counts($layout['statements'] ?? null)) {
        return $layout;
    }
    $h = $layout['hazard_statements'] ?? null;
    $p = $layout['precautionary_statements'] ?? null;
    if ($counts($h) && $counts($p)) {
        $box = ['l' => min($h['x'], $p['x']), 't' => min($h['y'], $p['y']), 'r' => max($h['x'] + $h['width'], $p['x'] + $p['width']), 'b' => max($h['y'] + $h['height'], $p['y'] + $p['height'])];
        foreach ($layout as $name => $f) {
            if (in_array($name, ['hazard_statements', 'precautionary_statements', 'statements'], true) || !isset($f['x'], $f['y'], $f['width'], $f['height'])) {
                continue;
            }
            $shareW = min($box['r'], $f['x'] + $f['width']) - max($box['l'], $f['x']);
            $shareH = min($box['b'], $f['y'] + $f['height']) - max($box['t'], $f['y']);
            if ($shareW > 0 && $shareH > 0 && $shareW * $shareH > 1e-9) {
                return $layout;   // something between them: two fields
            }
            // Where its line can print: the lot / net weight row, at least 2.6 mm tall (the 6 pt floor); a signal word
            // 12 mm wide, down to a fifth of its field's height below it (at least 2.6 mm from its top). Never above.
            $floor = 2.6 / ($lh - 2) * 100;
            if ($name === 'lot_item_code' || $name === 'net_weight') {
                $reach = ['l' => 0, 'r' => 100, 't' => $f['y'], 'b' => $f['y'] + max($f['height'], $floor)];
            } elseif ($name === 'signal_word') {
                $half = max($f['width'], 12.0 / ($lw - 2) * 100) / 2;
                $reach = ['l' => $f['x'] + $f['width'] / 2 - $half, 'r' => $f['x'] + $f['width'] / 2 + $half, 't' => $f['y'], 'b' => $f['y'] + max(1.2 * $f['height'], $floor)];
            } else {
                continue;
            }
            // Cut the box into cells at every edge; a cell of the reach that neither old field covers blocks.
            $xs = [$box['l'], $box['r'], $h['x'], $h['x'] + $h['width'], $p['x'], $p['x'] + $p['width'], $reach['l'], $reach['r']];
            $ys = [$box['t'], $box['b'], $h['y'], $h['y'] + $h['height'], $p['y'], $p['y'] + $p['height'], $reach['t'], $reach['b']];
            sort($xs);
            sort($ys);
            $inside = static fn(array $g, float $x, float $y): bool => $x > $g['x'] && $x < $g['x'] + $g['width'] && $y > $g['y'] && $y < $g['y'] + $g['height'];
            for ($i = 0; $i < count($xs) - 1; $i++) {
                for ($j = 0; $j < count($ys) - 1; $j++) {
                    $cw = $xs[$i + 1] - $xs[$i];
                    $ch = $ys[$j + 1] - $ys[$j];
                    $cx = ($xs[$i] + $xs[$i + 1]) / 2;
                    $cy = ($ys[$j] + $ys[$j + 1]) / 2;
                    if ($cw * $ch > 1e-9 && $cx > $box['l'] && $cx < $box['r'] && $cy > $box['t'] && $cy < $box['b']
                        && $cx > $reach['l'] && $cx < $reach['r'] && $cy > $reach['t'] && $cy < $reach['b']
                        && !$inside($h, $cx, $cy) && !$inside($p, $cx, $cy)) {
                        return $layout;   // its line would run under the merged field: two fields
                    }
                }
            }
        }
        $one = ['x' => $box['l'], 'y' => $box['t'], 'width' => $box['r'] - $box['l'], 'height' => $box['b'] - $box['t']] + array_intersect_key($h, ['font_size' => 0]);
    } elseif ($counts($h) || $counts($p)) {
        $one = array_intersect_key($counts($h) ? $h : $p, array_flip(['x', 'y', 'width', 'height', 'font_size']));
    } else {
        return $layout;
    }
    // In place of the old fields, and of a Statements field too small to print.
    unset($layout['hazard_statements'], $layout['precautionary_statements'], $layout['statements']);
    $layout['statements'] = $one;
    return $layout;
};
/** Frames of label $k of a template: the Statements field, else the two old fields (1 mm label padding), ordered and cleared as S1 says; and the label's size. */
$templateFrames = static function (array $tpl, int $k = 0) use ($oMerge): array {
    $lw = (float) $tpl['label_width'];
    $lh = (float) $tpl['label_height'];
    $layout = $oMerge(json_decode($tpl['field_layout'], true), $lw, $lh);
    $lx = (float) $tpl['margin_left'] + ($k % (int) $tpl['cols']) * ($lw + (float) $tpl['h_spacing']);
    $ly = (float) $tpl['margin_top'] + intdiv($k, (int) $tpl['cols']) * ($lh + (float) $tpl['v_spacing']);
    $one = $layout['statements'] ?? null;
    if (isset($one['x'], $one['y'], $one['width'], $one['height']) && $one['width'] / 100 * ($lw - 2) >= 1 && $one['height'] / 100 * ($lh - 2) >= 1) {
        // The old fields print nothing.
        return [[['x' => $lx + 1 + $one['x'] / 100 * ($lw - 2), 'y' => $ly + 1 + $one['y'] / 100 * ($lh - 2), 'w' => $one['width'] / 100 * ($lw - 2), 'h' => $one['height'] / 100 * ($lh - 2)]],
            max(MIN_PT, (float) ($one['font_size'] ?? $tpl['default_font_size']))];
    }
    $frames = [];
    $size = null;
    foreach (['hazard_statements', 'precautionary_statements'] as $f) {
        if (!isset($layout[$f])) {
            continue;
        }
        $pos = $layout[$f];
        $fr = ['x' => $lx + 1 + $pos['x'] / 100 * ($lw - 2), 'y' => $ly + 1 + $pos['y'] / 100 * ($lh - 2), 'w' => $pos['width'] / 100 * ($lw - 2), 'h' => $pos['height'] / 100 * ($lh - 2)];
        if ($fr['w'] >= 1 && $fr['h'] >= 1) {
            $frames[] = $fr;
            $size ??= (float) ($pos['font_size'] ?? $tpl['default_font_size']);
        }
    }
    $overlap = static fn(array $a, array $b): bool => min($a['x'] + $a['w'], $b['x'] + $b['w']) > max($a['x'], $b['x']) + 1e-9 && min($a['y'] + $a['h'], $b['y'] + $b['h']) > max($a['y'], $b['y']) + 1e-9;
    if (count($frames) === 2 && ($overlap($frames[0], $frames[1]) || $frames[1]['y'] < $frames[0]['y'])) {
        usort($frames, static fn(array $a, array $b): int => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        if ($overlap($frames[0], $frames[1])) {
            // The later frame keeps its part below the first (the only clear part in these templates).
            $b = $frames[1];
            $top = $frames[0]['y'] + $frames[0]['h'];
            $frames[1] = ['x' => $b['x'], 'y' => $top, 'w' => $b['w'], 'h' => $b['y'] + $b['h'] - $top];
        }
    }
    return [$frames, max(MIN_PT, (float) $size)];
};
$legacySpecs = [   // LabelPDFService::LABELS + renderLabel() geometry
    'small' => ['w' => 63.5, 'h' => 39.6875, 'cols' => 3, 'ml' => 9.525, 'mt' => 12.7, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.0, 'lot' => 3, 'signal' => 3.5, 'picto' => 5.0, 'gap' => 0.5, 'supplier' => 5],
    'big'   => ['w' => 95.25, 'h' => 61.9125, 'cols' => 2, 'ml' => 11.1125, 'mt' => 11.1125, 'hs' => 3.175, 'vs' => 3.175, 'pad' => 1.5, 'lot' => 4, 'signal' => 5.0, 'picto' => 7.0, 'gap' => 1.0, 'supplier' => 6],
];
/**
 * The legacy statement area of label $k: below the lot line, signal word and pictograms (S9: when "No GHS pictograms
 * required." prints, $oPictogramNote(), below it: one 6 pt line and the pictograms' gap), 1 mm above the supplier line.
 */
$legacyFrames = static function (string $size, array $data, bool $private, int $k = 0) use ($legacySpecs, $oPictogramNote): array {
    $s = $legacySpecs[$size];
    $lx = $s['ml'] + ($k % $s['cols']) * ($s['w'] + $s['hs']);
    $ly = $s['mt'] + intdiv($k, $s['cols']) * ($s['h'] + $s['vs']);
    $innerW = $s['w'] - 2 * $s['pad'];
    $y = $ly + $s['pad'] + $s['lot'] + 0.5;
    $sec2 = $data['sections'][2];
    if (($sec2['signal_word'] ?? $data['hazard_result']['signal_word'] ?? null)) {
        $y += $s['signal'];
    }
    $codes = $sec2['pictograms'] ?? $data['hazard_result']['pictograms'] ?? [];
    $n = count(array_filter($codes, static fn(string $c): bool => PictogramHelper::getPngPath($c) !== ''));
    if ($n > 0) {
        $perRow = max(1, (int) floor(($innerW + $s['gap']) / ($s['picto'] + $s['gap'])));
        $y += (int) ceil($n / $perRow) * ($s['picto'] + $s['gap']);
    } elseif ($oPictogramNote($data)) {
        $y += MIN_PT / K * RATIO + $s['gap'];
    }
    $bottom = $ly + $s['h'] - $s['pad'] - ($private ? 0 : $s['supplier']) - 1;
    return [[['x' => $lx + $s['pad'], 'y' => $y, 'w' => $innerW, 'h' => $bottom - $y]], 6.0];
};

/** The oracle's runs at their places: [bold, text, size, x, y (baseline), x2]. */
$placedRuns = static function (array $expect, array $frames): array {
    $out = [];
    $size = $expect['size'];
    $pitch = $size / K * RATIO;
    foreach ($expect['lines'] as $line) {
        $f = $frames[$line['frame']];
        $baseline = $f['y'] + $line['line'] * $pitch + ($pitch + ASC_DESC * $size / K) / 2;
        foreach ($line['runs'] as $r) {
            // A no-break space prints as a space (same width).
            $out[] = ['bold' => $r['bold'], 'text' => str_replace("\u{00A0}", ' ', $r['text']), 'size' => $size, 'x' => $f['x'] + PAD + $r['x'], 'y' => $baseline, 'x2' => $f['x'] + PAD + $r['x'] + $r['w'],
                      'frame' => $line['frame'], 'line' => $line['line']];
        }
    }
    return $out;
};
$isBold = static fn(array $r): bool => str_contains($r['font'], 'Bold');
/** Runs of page 1 that start inside one of $frames (the statement area of one label). */
$areaRuns = static function (PdfText $doc, array $frames): array {
    return array_values(array_filter($doc->runs(1), static function (array $r) use ($frames): bool {
        if ($r['invisible'] || trim($r['text']) === '') {
            return false;
        }
        foreach ($frames as $f) {
            if ($r['x'] >= $f['x'] - 0.01 && $r['x'] <= $f['x'] + $f['w'] && $r['y'] >= $f['y'] - 0.01 && $r['y'] <= $f['y'] + $f['h'] + EPS) {
                return true;
            }
        }
        return false;
    }));
};
/** The area's runs as plain text (a space between runs on one line and between lines, none after a line ending in a hyphen). */
$plain = static function (array $runs): string {
    $out = '';
    foreach ($runs as $r) {
        $t = trim($r['text']);
        $out .= ($out === '' || str_ends_with($out, '-') ? '' : ' ') . $t;
    }
    return $out;
};
/** Differences (max 3) between PDF runs and the oracle's runs: text, style, size, x, baseline, end. */
$compareRuns = static function (array $pdf, array $want) use ($isBold): array {
    $bad = [];
    if (count($pdf) !== count($want)) {
        $bad[] = sprintf('%d runs printed, %d expected', count($pdf), count($want));
    }
    foreach ($want as $i => $w) {
        $r = $pdf[$i] ?? null;
        if ($r === null || trim($r['text']) !== $w['text'] || $isBold($r) !== $w['bold'] || abs($r['size'] - $w['size']) > 0.001
            || abs($r['x'] - $w['x']) > 0.01 || abs($r['y'] - $w['y']) > 0.01 || abs($r['x2'] - $w['x2']) > 0.01) {
            $bad[] = $r === null ? "missing: {$w['text']}" : sprintf('"%s"%s %.2fpt @%.3f,%.3f-%.3f; expected "%s"%s %.2fpt @%.3f,%.3f-%.3f',
                trim($r['text']), $isBold($r) ? ' (B)' : '', $r['size'], $r['x'], $r['y'], $r['x2'], $w['text'], $w['bold'] ? ' (B)' : '', $w['size'], $w['x'], $w['y'], $w['x2']);
            if (count($bad) >= 3) {
                break;
            }
        }
    }
    return $bad;
};

$fg = ['product_code' => 'TEST-001', 'description' => 'Smoke Test Ink', 'id' => 1];
$hOf = static fn(array $d): array => LabelPDFService::labelHazardStatements($d['sections'][2], $d['hazard_result'] ?? []);
$pOf = static fn(array $d): array => $d['sections'][2]['p_statements'] ?? $d['hazard_result']['p_statements'] ?? [];
/** Render one label (or $qty) and read it: ['doc', 'frames', 'expect', 'runs', 'want']. */
$render = static function (string $layout, array $data, int $qty = 1, bool $private = false) use ($templates, $fg, $templateFrames, $legacyFrames, $oExpect, $oNoneTail, $hOf, $pOf, $placedRuns, $areaRuns): array {
    $svc = new LabelPDFService();
    if (str_starts_with($layout, 'legacy-')) {
        $size = substr($layout, 7);
        $doc = PdfText::fromString($svc->generate($data, $fg, 'LOT-24-0002', $size, $qty, '1 kg', $private));
        [$frames, $base] = $legacyFrames($size, $data, $private);
    } else {
        $doc = PdfText::fromString($svc->generateFromTemplate($data, $fg, '240002', $templates[$layout], $qty, '1 kg', $private, 'none'));
        [$frames, $base] = $templateFrames($templates[$layout]);
    }
    $expect = $oExpect($hOf($data), $pOf($data), $frames, $base, $oNoneTail($data));
    return ['doc' => $doc, 'frames' => $frames, 'expect' => $expect, 'runs' => $areaRuns($doc, $frames), 'want' => $placedRuns($expect, $frames), 'svc' => $svc];
};

// ---------------------------------------------------------------------
echo "a. HazardStatementRank and GHS sub-code texts\n";
$codes = static fn(array $stmts): array => array_column($stmts, 'code');
$mk = static fn(string ...$cs): array => array_map(static fn(string $c): array => ['code' => $c, 'text' => "text {$c}"], $cs);
check($codes(HazardStatementRank::byCode($mk('H411', 'EUH066', 'H350i', 'H300+H310', 'H350', 'H225', '', 'H315', 'EUH208')))
    === ['', 'H225', 'H300+H310', 'H315', 'H350', 'H350i', 'H411', 'EUH066', 'EUH208'],
    'H code order: number, then suffix; combined code by its first; code-less first; EUH after the H codes');
check($codes(HazardStatementRank::bySeverity($mk('H225', 'H315', 'H318', 'H319', 'H350', 'H411'))) === ['H318', 'H350', 'H225', 'H315', 'H319', 'H411'],
    'danger fixture by severity: H318 (Danger 1), H350 (Danger 1A), H225 (Danger 2), H315 (Warning 2), H319 (Warning 2A), H411 (no signal word)');
$mixed = HazardStatementRank::bySeverity($mk('EUH066', 'H412', 'H362', 'H228', 'H242', 'H240', 'H360FD', 'H200', 'H373', 'H300+H373', 'H231', 'H241', 'H341', 'H413', 'H220', 'H350i', 'X999', 'H272'));
check($codes($mixed) === ['H220', 'H228', 'H240', 'H300+H373', 'H350i', 'H360FD', 'H241', 'H272', 'H242', 'H200', 'H341', 'H373', 'H412', 'H413', 'H231', 'H362', 'EUH066', 'X999'],
    "severity: signal word, then category number ('Type A' 1, 'Type B' 2, 'Type C & D' 3; a category without either after the numbered), then H code; sub-code as its base, combined by its most severe part, unknown last", $codes($mixed));
check($codes(HazardStatementRank::bySeverity($mk('H304', 'H300+H310', 'H240', 'H241', 'H242', 'H225'))) === ['H240', 'H300+H310', 'H304', 'H225', 'H241', 'H242'],
    'severity: H240 (Danger, Type A = 1) with the Danger category 1 codes, by H code; H241 (Type B = 2) after H225 (Danger 2); H242 (Type C & D = 3) last');
check(HazardStatementRank::categoryNumber('Category 1A') === 1 && HazardStatementRank::categoryNumber('Division 1.1') === 1
    && HazardStatementRank::categoryNumber('Chronic Category 2') === 2 && HazardStatementRank::categoryNumber('Type A') === 1
    && HazardStatementRank::categoryNumber('Type B') === 2 && HazardStatementRank::categoryNumber('Type C & D') === 3
    && HazardStatementRank::categoryNumber('Type E & F') === 5 && HazardStatementRank::categoryNumber('Type G') === 7
    && HazardStatementRank::categoryNumber('Compressed gas') === null && HazardStatementRank::categoryNumber('Lactation') === null,
    "category numbers: '1A' 1, 'Division 1.1' 1, 'Chronic Category 2' 2, 'Type A'..'Type G' 1..7 ('Type C & D' 3), 'Compressed gas' / 'Lactation' none");
check($codes(HazardStatementRank::bySeverity($mk('H350', '', 'H318', 'H350'))) === ['', 'H318', 'H350', 'H350'], 'code-less first; equal codes keep their order');
$subTexts = [
    'H350i' => 'May cause cancer by inhalation', 'H360F' => 'May damage fertility', 'H360D' => 'May damage the unborn child',
    'H360FD' => 'May damage fertility. May damage the unborn child', 'H360Fd' => 'May damage fertility. Suspected of damaging the unborn child',
    'H360Df' => 'May damage the unborn child. Suspected of damaging fertility', 'H361f' => 'Suspected of damaging fertility',
    'H361d' => 'Suspected of damaging the unborn child', 'H361fd' => 'Suspected of damaging fertility. Suspected of damaging the unborn child',
];
$got = [];
foreach ($subTexts as $c => $t) {
    $got[$c] = GHSStatements::subCodeHText($c);
}
check($got === $subTexts, 'S5: GHSStatements has the GHS texts of the sub-codes (H350i, H360F/D/FD/Fd/Df, H361f/d/fd), the case of the letters kept apart', $got);
check(GHSStatements::subCodeHText('H350I') === $subTexts['H350i'] && GHSStatements::subCodeHText('H361FD') === $subTexts['H361fd'] && GHSStatements::subCodeHText('h360fd') === ''
    && GHSStatements::hText('H362') === 'May cause harm to breast-fed children',
    'upper-cased sub-codes that only one sub-code reads as (H350I, H361FD; not h360fd: H360FD or H360Fd) and H362');
check(GHSStatements::hText('H360FD') === '' && GHSStatements::hText('H360FD', 'de') === '',
    'the SDS is unchanged: hText() does not return the label sub-code texts (Section 4 keeps the base code\'s text, #64)');
check(GHSStatements::pText('P235+P410') === 'Keep cool. Protect from sunlight' && GHSStatements::pText('P411+P235') !== '',
    'S5: combined P codes P235+P410 and P411+P235 have English texts');
$noText = [];
foreach (\SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS as $e) {
    foreach ($e['h_codes'] ?? [] as $c) {
        if (GHSStatements::hText($c) === '') {
            $noText[] = $c;
        }
    }
    foreach ($e['p_codes'] ?? [] as $c) {
        if (GHSStatements::pText($c) === '') {
            $noText[] = $c;
        }
    }
}
check($noText === [], 'every H and P code (combined ones too) of GHSHazardData has words', array_values(array_unique($noText)));
$noH = array_keys(array_filter(\SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS, static fn(array $e): bool => ($e['h_codes'] ?? []) === []));
$oTable = [];
foreach (\SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS as $e) {
    $key = mb_strtolower($e['class'] . '|' . $e['category']);
    foreach (O_CLASS_PICTOGRAM as $k => $want) {
        if ($key === $k && ($e['pictograms'] !== []) !== $want) {
            $oTable[] = $k;
        }
    }
    foreach ($e['h_codes'] as $c) {
        if (isset(O_CODE_PICTOGRAM[$c]) && ($e['pictograms'] !== []) !== O_CODE_PICTOGRAM[$c]) {
            $oTable[] = $c;
        }
    }
}
check($noH === [] && $oTable === [], 'S9 oracle: every GHSHazardData category carries an H-code (only Type G, which it does not list, has no label elements); '
    . 'the hand-written pictogram table agrees with it', ['no H-code' => $noH, 'table' => $oTable]);

// ---------------------------------------------------------------------
echo "\nb. Every render against the oracle (S2-S6: text, order, size, lines, positions)\n";
$layouts = array_merge(array_keys($templates), ['legacy-big', 'legacy-small', 'legacy-small-pl']);
$kinds = [];
$all = [];   // layout => fixture => render
foreach ($layouts as $layout) {
    $bad = [];
    $n = 0;
    foreach ($fixtures as $fname => $data) {
        $private = str_ends_with($layout, '-pl');
        $r = $render($private ? substr($layout, 0, -3) : $layout, $data, 1, $private);
        // Kept for the checks below without the service (its memo caches),
        // and the S9 label-element fixtures as their text only: the test
        // stays inside PHP's default 128 MB.
        unset($r['svc']);
        if (in_array($fname, ['ovSkin1B', 'eye2bCodes', 'typeGOsha', 'swOnly'], true)) {
            $r['text'] = $r['doc']->text(1);
            unset($r['doc']);
        }
        $all[$layout][$fname] = $r;
        $kinds[preg_replace('/\d+/', 'n', $r['expect']['kind'])] = true;
        $diff = $compareRuns($r['runs'], $r['want']);
        if ($diff !== []) {
            $bad["{$fname} ({$r['expect']['kind']})"] = $diff;
        }
        $n++;
    }
    check($bad === [], "{$layout}: {$n} fixtures print exactly the oracle's runs (text, bold, size, x, baseline, end x within 0.01 mm)", array_slice($bad, 0, 2, true));
}
ksort($kinds);
$wantKinds = ['a: all H only', 'a: all H, P all', 'a: all H, P n', 'a: all H, P heading + none', 'a: all H, P none, no heading', 'b: n H', 'c: heading + note', 'c: note alone',
              'd: P all', 'd: P n', 'd: note alone', 'none', 'e: none required, not classified', 'e: none required'];
check(array_diff($wantKinds, array_keys($kinds)) === [], 'the renders cover every content rule of S4 (a. all P / some / heading + note / note / none, b., c. heading + note / note alone, d., no statements) '
    . 'and S9 (not classified, classified with no label elements)',
    ['missing' => array_values(array_diff($wantKinds, array_keys($kinds))), 'seen' => array_keys($kinds)]);

// ---------------------------------------------------------------------
echo "\nc. The owner's examples and every content rule (hand-written)\n";
$text = static fn(array $r): string => $plain($r['runs']);
$dangerByCode = 'Highly flammable liquid and vapor. Causes skin irritation. Causes serious eye damage. Causes serious eye irritation. May cause cancer. Toxic to aquatic life with long lasting effects.';
$pAll = 'Wash hands thoroughly after handling. Wear protective gloves/protective clothing/eye protection/face protection. IF ON SKIN: Wash with plenty of water. '
    . 'IF IN EYES: Rinse cautiously with water for several minutes. Remove contact lenses, if present and easy to do. Continue rinsing. If eye irritation persists: Get medical advice/attention. '
    . 'Avoid release to the environment. Dispose of contents/container in accordance with local regulations.';
$r = $all['OL800WX']['danger'];
check($text($r) === "Hazard Statements: {$dangerByCode} Precautionary Statements: Wash hands thoroughly after handling. Wear protective gloves/protective clothing/eye protection/face protection. IF ON SKIN: Wash with plenty of water. " . P_MORE,
    'S4a OL800WX (small), Danger fixture: all 6 hazard statements by H code, then the first 3 precautionary statements and "See SDS for more precautionary statements."', $text($r));
$lineOf = static function (array $runs, string $needle): ?array {
    foreach ($runs as $run) {
        if (str_contains($run['text'], $needle)) {
            return $run;
        }
    }
    return null;
};
$headRun = $lineOf($r['runs'], 'Precautionary Statements:');
$lastH = $lineOf($r['runs'], 'long lasting effects.');
check($headRun !== null && $lastH !== null && abs($headRun['y'] - $lastH['y']) < 0.001 && $headRun['x'] > $lastH['x2'],
    'S2 OL800WX: "Precautionary Statements:" on the line of the last hazard statement, right after it (no new line, no blank line)');
check($r['runs'] !== [] && count(array_unique(array_map(static fn(array $x): string => sprintf('%.3f', $x['size']), $r['runs']))) === 1
    && $isBold($r['runs'][0]) && trim($r['runs'][0]['text']) === 'Hazard Statements:' && $headRun !== null && $isBold($headRun),
    'S2: headings bold, at the size of the statements (one size in the area)');
$r = $all['OL575WR']['danger'];
check($text($r) === "Hazard Statements: {$dangerByCode} Precautionary Statements: {$pAll}" && $r['runs'][0]['size'] === 7.0,
    'S4a OL575WR (big), Danger fixture: everything at the label size, 7 pt', [$r['runs'][0]['size'] ?? null, $text($r)]);
$r = $all['OL800WX']['long'];
check($text($r) === 'Hazard Statements: Highly flammable liquid and vapor. Harmful if swallowed. Causes skin irritation. May cause an allergic skin reaction. Causes serious eye damage. '
    . 'Causes serious eye irritation. May cause respiratory irritation. May cause cancer. Suspected of damaging fertility or the unborn child. May cause damage to organs through prolonged or repeated exposure. '
    . 'Toxic to aquatic life with long lasting effects. Harmful to aquatic life with long lasting effects.',
    'S4a OL800WX, 12 hazard statements: all fit by H code and leave no room for even the precautionary note: hazard statements only, none dropped', $text($r));
$r = $all['OL2097WR']['crowded'];
check(str_starts_with($text($r), 'Hazard Statements: Highly flammable liquid and vapor. Harmful if swallowed.') && str_ends_with($text($r), 'long lasting effects. Precautionary Statements: ' . P_NONE),
    'S4a OL2097WR (one wide block), 16 hazard statements: all of them, then "Precautionary Statements: See SDS for precautionary statements and more information."', $text($r));
$r = $all['OL2097WR']['dustCrowded'];
check(str_starts_with($text($r), 'Hazard Statements: May form combustible dust concentrations in air. Highly flammable liquid and vapor.') && str_ends_with($text($r), 'long lasting effects. ' . P_NONE)
    && !str_contains($text($r), P_HEAD), 'S4a OL2097WR, 17 hazard statements (Combustible Dust first): all of them, then "See SDS for precautionary statements and more information." without its heading', $text($r));
$r = $all['OL835']['long'];
check(str_ends_with($text($r), 'Harmful to aquatic life with long lasting effects. Precautionary Statements: Wash hands thoroughly after handling. ' . P_MORE),
    'S4a OL835 (one wide block), 12 hazard statements: all of them, then one precautionary statement and "See SDS for more precautionary statements."', $text($r));
$r = $all['OL800WX']['crowded'];
check($text($r) === 'Hazard Statements: Causes serious eye damage. May cause genetic defects. May cause cancer. May damage fertility or the unborn child. Causes damage to organs. '
    . 'Causes damage to organs through prolonged or repeated exposure. Highly flammable liquid and vapor. May cause an allergic skin reaction. Causes skin irritation. Causes serious eye irritation. ' . H_MORE,
    'S4b OL800WX, 16 hazard statements: the 10 most hazardous (Danger by category, then Warning), "See SDS for more hazard statements, ...", no precautionary part', $text($r));
$r = $all['TINY']['danger'];
check($text($r) === 'Hazard Statements: ' . H_NONE && $r['runs'][0]['size'] >= MIN_PT,
    'S4c small user template: "Hazard Statements: See SDS for hazard statements, precautionary statements, and more information." at 6 pt or more', [$text($r), $r['runs'][0]['size'] ?? null]);
$r = $all['MICRO']['danger'];
check($text($r) === H_NONE && $r['runs'] !== [] && $r['runs'][0]['size'] < MIN_PT && !$isBold($r['runs'][0]),
    'S4c fields too small for the heading + note at 6 pt: the note alone, no heading, shrunk below 6 pt to fit', [$text($r), $r['runs'][0]['size'] ?? null]);
$r = $all['OL800WX']['Ponly'];
check(str_starts_with($text($r), 'Precautionary Statements: Wash hands') && !str_contains($text($r), H_HEAD),
    'S4d no hazard statements: no "Hazard Statements:"; the precautionary statements start the paragraph', $text($r));
$r = $all['MICRO']['PonlyLong'];
check($text($r) === P_NONE, 'S4d fields too small: "See SDS for precautionary statements and more information." alone', $text($r));
check($all['OL800WX']['none']['runs'] === [] && $all['legacy-big']['none']['runs'] === [],
    'no statements at all on a label with a signal word and pictograms: nothing printed, no headings (S9: "None required" would contradict them)');
// S9 (owner, 2026-12-17): the owner's wording, hand-written.
$ncText = 'Hazard Statements: None required. Precautionary Statements: None required. Not classified as hazardous under OSHA HazCom 2024 (29 CFR 1910.1200).';
$s9Bad = [];
foreach (['OL575WR', 'OL800WX', 'OL2097WR', 'OL835', 'legacy-big', 'legacy-small', 'legacy-small-pl', 'SIDE', 'COLUMNS', 'ONLYP', 'REVERSEDGAP', 'STMTOLD'] as $layout) {
    $r = $all[$layout]['nohaz'];
    $t = $plain($r['runs']);
    // The bold words (a heading may wrap onto the next line).
    $bold = $plain(array_values(array_filter($r['runs'], $isBold)));
    if ($t !== $ncText || $bold !== H_HEAD . ' ' . P_HEAD || ($r['runs'][0]['size'] ?? 0) < MIN_PT || $compareRuns($r['runs'], $r['want']) !== []) {
        $s9Bad[$layout] = [$t, $bold, $r['runs'][0]['size'] ?? null];
    }
}
check($s9Bad === [], 'S9 not classified (stock templates, legacy big / small / private label, user templates incl. two linked fields): "' . $ncText . '", only the two headings bold, 6 pt or more', $s9Bad);
$r = $all['OL575WR']['nohaz'];
check(($r['runs'][0]['size'] ?? 0) === 7.0 && $all['legacy-small']['nohaz']['runs'][0]['size'] === 6.0, 'S9 at the label size: 7 pt on OL575WR, 6 pt on the legacy sheets');
$r = $all['COLUMNS']['nohaz'];
check(count(array_unique(array_column($r['want'], 'frame'))) === 2 && $compareRuns($r['runs'], $r['want']) === [],
    'S9 two linked fields (COLUMNS): the wording fills the hazard field and continues in the precautionary field, as the oracle places it', array_column($r['want'], 'frame'));
$s9Classified = [];
foreach (['OL575WR', 'OL800WX', 'OL2097WR', 'OL835', 'legacy-big', 'legacy-small'] as $layout) {
    foreach (['typeG', 'typeGOsha'] as $fname) {
        $t = $plain($all[$layout][$fname]['runs']);
        if ($t !== 'Hazard Statements: None required. Precautionary Statements: None required.') {
            $s9Classified["{$layout}/{$fname}"] = $t;
        }
    }
}
check($s9Classified === [], 'S9 classified in a class with no label elements (Self-Reactive Type G; also under the OSHA name "Self-reactive chemicals"): "None required" for both, '
    . 'no OSHA sentence', $s9Classified);
$r = $all['OL800WX']['h227'];
check(str_starts_with($plain($r['runs']), 'Hazard Statements: Combustible liquid. Precautionary Statements: Keep away from heat') && !str_contains($plain($r['runs']), 'None required'),
    'S9 H227 alone (statements, no pictogram): the statements, as before (no "None required")', $plain($r['runs']));
// Lead decision, 2026-12-17: never "None required" where the classification carries label elements.
$s9Elements = [];
foreach ($layouts as $layout) {
    foreach (['ovSkin1B', 'eye2bCodes', 'swOnly'] as $fname) {
        $r = $all[$layout][$fname];
        if ($r['runs'] !== [] || $r['expect']['kind'] !== 'none' || str_contains($r['text'], 'None required') || str_contains($r['text'], 'Not classified')) {
            $s9Elements["{$layout}/{$fname}"] = [$r['expect']['kind'], $plain($r['runs'])];
        }
    }
}
check($s9Elements === [], 'S9 a classification with label elements and no statements (override "Skin Corrosion | Category 1B" with the codes left blank; a class with H320 and no statement; '
    . 'an override with only a signal word): nothing in the statement area, no "None required", no OSHA sentence (every layout)', array_slice($s9Elements, 0, 3, true));
$s9Note = [];
foreach ($layouts as $layout) {
    $typeGNote = str_contains($all[$layout]['typeG']['doc']->text(1), 'No GHS pictograms required.');
    if (str_contains($all[$layout]['swOnly']['text'], 'No GHS pictograms required.')) {
        $s9Note[] = "{$layout}/swOnly";
    }
    if (str_contains($all[$layout]['typeGOsha']['text'], 'No GHS pictograms required.') !== $typeGNote
        || ($typeGNote === false && in_array($layout, ['OL575WR', 'OL800WX', 'OL2097WR', 'OL835', 'legacy-big', 'legacy-small'], true))) {
        $s9Note[] = "{$layout}/typeGOsha";
    }
}
check($s9Note === [], 'S9 "No GHS pictograms required.": not for a classification with no hazard class and no H-code (an override with only a signal word: DANGER alone); '
    . 'Type G under the OSHA name as under its own (on the stock templates and legacy sheets: the note) (every layout)', $s9Note);
$legacyNote = [];
foreach (['legacy-big', 'legacy-small', 'legacy-small-pl'] as $layout) {
    foreach (['ovSkin1B' => false, 'eye2bCodes' => true, 'nohaz' => true, 'h227' => true, 'swOnly' => false, 'typeGOsha' => true] as $fname => $note) {
        if (str_contains($all[$layout][$fname]['text'] ?? $all[$layout][$fname]['doc']->text(1), 'No GHS pictograms required.') !== $note) {
            $legacyNote[] = "{$layout}/{$fname}";
        }
    }
}
check($legacyNote === [], 'S9 legacy statement area: below "No GHS pictograms required." only where it prints (not classified, H227, Eye Irritation 2B, Type G), else where the pictograms go, '
    . 'as before (Skin Corrosion 1B, a signal word alone)', $legacyNote);
$r = $all['OL800WX']['dustCrowded'];
check(str_starts_with($text($r), 'Hazard Statements: May form combustible dust concentrations in air. Causes serious eye damage. ') && str_ends_with($text($r), '. ' . H_MORE),
    'S4 code-less statement (OSHA Combustible Dust) first and kept when the others are cut', $text($r));
$r = $all['OL575WR']['dustDanger'];
check(str_starts_with($text($r), 'Hazard Statements: May form combustible dust concentrations in air. Highly flammable liquid and vapor.'), 'S4a code-less statement first, then by H code', $text($r));
$r = $all['EDGE']['dust2'];
check($text($r) === 'Hazard Statements: May form combustible dust concentrations in air. ' . H_MORE && $r['runs'][0]['size'] >= MIN_PT,
    'S4b two code-less statements (Combustible Dust, Simple Asphyxiant) and a field with room for one: the first and the note (as many as fit; not rule c)', $text($r));
$r = $all['EDGE']['dust1'];
check($text($r) === 'Hazard Statements: May form combustible dust concentrations in air. ' . H_MORE, 'S4b the same field and statements with one code-less statement: it and the note', $text($r));
// Type A / B / C&D (H240 / H241 / H242) ranked as categories 1 / 2 / 3 (hand-written order).
$typeAOrder = ['Heating may cause an explosion.', 'Fatal if swallowed or in contact with skin.', 'May be fatal if swallowed and enters airways.', 'Causes severe skin burns and eye damage.',
    'Causes serious eye damage.', 'May cause allergy or asthma symptoms or breathing difficulties if inhaled.', 'May cause genetic defects.', 'May cause cancer.',
    'Causes damage to organs through prolonged or repeated exposure.', 'Highly flammable liquid and vapor.', 'Heating may cause a fire or explosion.', 'Heating may cause a fire.',
    'Very toxic to aquatic life with long lasting effects.'];
foreach (['OL800WX', 'legacy-small', 'MICRO'] as $layout) {
    $r = $all[$layout]['typeA'];
    $t = $text($r);
    $n = null;
    for ($k = count($typeAOrder) - 1; $k >= 1 && $n === null; $k--) {
        if ($t === 'Hazard Statements: ' . implode(' ', array_slice($typeAOrder, 0, $k)) . ' ' . H_MORE) {
            $n = $k;
        }
    }
    check($n !== null || ($layout === 'MICRO' && in_array($t, ['Hazard Statements: ' . H_NONE, H_NONE], true)),
        "S4b {$layout}, Type A / B / C&D: \"Heating may cause an explosion.\" (H240, Danger, Type A = category 1) first, then the rest most -> least hazardous, cut from the end, the note", $t);
}
$r = $all['OL800WX']['pprio'];
check(str_contains($text($r), 'Precautionary Statements: Wash hands thoroughly after handling. Wear protective gloves/protective clothing/eye protection/face protection. ' . P_MORE),
    'S4a precautionary statements cut: P2xx / P3xx first (P501 and P405, listed first, are the ones cut)', $text($r));
$r = $all['legacy-small']['danger'];
check($text($r) === "Hazard Statements: {$dangerByCode} Precautionary Statements: Wash hands thoroughly after handling. Wear protective gloves/protective clothing/eye protection/face protection. " . P_MORE
    && $r['runs'][0]['size'] === 6.0, 'legacy small, Danger fixture: one paragraph in the shared area at 6 pt', $text($r));
$r = $all['legacy-small']['crowded'];
check(str_starts_with($text($r), 'Hazard Statements: Causes serious eye damage. May cause genetic defects.') && str_ends_with($text($r), H_MORE) && !str_contains($text($r), P_HEAD),
    'legacy small, 16 hazard statements: most hazardous first, the note, no precautionary part', $text($r));
// S3: the largest size; and never below 6 pt (statements and headings).
$tooSmall = [];
$notLargest = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        $kind = $r['expect']['kind'];
        foreach ($r['runs'] as $run) {
            if ($run['size'] < MIN_PT - 0.001 && !str_contains($kind, 'note alone')) {
                $tooSmall["{$layout}/{$fname}"] = $run['size'] . ' pt ' . trim($run['text']);
            }
        }
        $size = $r['expect']['size'];
        [$frames, $base] = str_starts_with($layout, 'legacy-') ? [$r['frames'], 6.0] : $templateFrames($templates[$layout]);
        if ($r['expect']['segments'] !== [] && $size + STEP <= max(MIN_PT, $base) + 1e-9 && $oLines($r['expect']['segments'], $frames, $size + STEP) !== null) {
            $notLargest["{$layout}/{$fname}"] = $size;
        }
    }
}
check($tooSmall === [], 'S3: no statement or heading below 6 pt in any render (only a "See SDS" note printed alone may be)', array_slice($tooSmall, 0, 3, true));
check($notLargest === [], 'S3: every area at the largest size (0.25 pt steps from the label size) its content fits at', array_slice($notLargest, 0, 3, true));
$r = $all['FONT9']['Honly'];
check(($r['runs'][0]['size'] ?? 0) > 7.0 && ($r['runs'][0]['size'] ?? 0) <= 9.0, 'S3: the hazard field\'s font_size (9 pt) is the label size the area starts from', $r['runs'][0]['size'] ?? null);

// ---------------------------------------------------------------------
echo "\nd. Frames (S1)\n";
$inFrame = static function (array $run, array $f): bool {
    $top = $run['y'] - GLYPH_ASC * $run['size'] / K;
    $bottom = $run['y'] + GLYPH_DESC * $run['size'] / K;
    return $run['x'] >= $f['x'] - 0.01 && $run['x2'] <= $f['x'] + $f['w'] + 0.01 && $top >= $f['y'] - 0.01 && $bottom <= $f['y'] + $f['h'] + 0.01;
};
$outside = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        foreach ($r['runs'] as $run) {
            $ok = false;
            foreach ($r['frames'] as $f) {
                $ok = $ok || $inFrame($run, $f);
            }
            if (!$ok) {
                $outside["{$layout}/{$fname}"] = sprintf('%s @%.2f,%.2f-%.2f', trim($run['text']), $run['x'], $run['y'], $run['x2']);
            }
        }
    }
}
check($outside === [], 'every statement glyph inside a frame of the area, every render (x, x2, ascender, descender)', array_slice($outside, 0, 3, true));
// A 4 mm wide, tall hazard field at 12 pt: one character to a line, and a
// character wider than the line (2 mm less the padding) means a smaller size,
// never a glyph past the field's right edge.
$thinTpl = ['label_width' => '40.0000', 'label_height' => '120.0000', 'cols' => 1, 'rows' => 1, 'margin_left' => '10', 'margin_top' => '10',
    'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => '12.0',
    'field_layout' => '{"hazard_statements":{"x":0,"y":5,"width":10.526,"height":90}}'];
$thinData = $withStatements(SdsFixture::localise(SdsFixture::base(), 'en'), [['code' => 'H315', 'text' => 'Wow']], []);
[$thinFrames, $thinBase] = $templateFrames($thinTpl);
$thinDoc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($thinData, $fg, '240002', $thinTpl, 1, '1 kg', false, 'none'));
$thinRuns = $areaRuns($thinDoc, $thinFrames);
$thinExpect = $oExpect($hOf($thinData), $pOf($thinData), $thinFrames, $thinBase);
$thinOut = array_values(array_filter($thinRuns, static fn(array $run): bool => !$inFrame($run, $thinFrames[0])));
check($thinRuns !== [] && $thinOut === [] && $compareRuns($thinRuns, $placedRuns($thinExpect, $thinFrames)) === [],
    'a 4 mm wide field: no character wider than the line, every glyph inside the field, as the oracle places it',
    ['kind' => $thinExpect['kind'], 'size' => $thinExpect['size'], 'outside' => array_map(static fn(array $r): string => sprintf('%s %.2fpt @%.3f-%.3f', trim($r['text']), $r['size'], $r['x'], $r['x2']), $thinOut)]);
// A hazard field too narrow for one character (2.2 mm and 3.1 mm wide, the
// editor's 5 % minimum) beside a wide precautionary field: the narrow field
// is skipped and every statement prints in the wide one, at the size it fits
// (review 2026-12-15: the area printed nothing, or only the note).
$narrowBad = [];
foreach (['W220' => '{"hazard_statements":{"x":0,"y":28,"width":3.5772,"height":28},"precautionary_statements":{"x":6,"y":28,"width":94,"height":57}}',
          'NARROWSHORT' => '{"hazard_statements":{"x":0,"y":28,"width":5,"height":7},"precautionary_statements":{"x":6,"y":28,"width":94,"height":57}}',
          'NARROWTALL' => '{"hazard_statements":{"x":0,"y":28,"width":5,"height":28},"precautionary_statements":{"x":6,"y":28,"width":94,"height":57}}'] as $name => $fl) {
    $tpl = $user + ['field_layout' => $fl];
    foreach (['danger', 'Honly', 'base'] as $fname) {
        $d = $fixtures[$fname];
        [$nf, $nb] = $templateFrames($tpl);
        $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($d, $fg, '240002', $tpl, 1, '1 kg', false, 'none'));
        $runs = $areaRuns($doc, $nf);
        $exp = $oExpect($hOf($d), $pOf($d), $nf, $nb);
        $inNarrow = array_filter($runs, static fn(array $r): bool => $r['x'] < $nf[1]['x'] - 0.01);
        if (!str_starts_with($exp['kind'], 'a:') || $inNarrow !== [] || $compareRuns($runs, $placedRuns($exp, $nf)) !== []
            || ($fname === 'Honly' && abs($exp['size'] - 7.0) > 1e-9)) {
            $narrowBad["{$name}/{$fname}"] = ['kind' => $exp['kind'], 'size' => $exp['size'], 'in narrow field' => count($inNarrow)];
        }
    }
}
check($narrowBad === [], 'a hazard field narrower than one character beside a wide field: skipped; every hazard statement prints in the wide field (hazard statements alone at the full 7 pt), as the oracle places it', $narrowBad);
// Nothing of the statements printed outside the area: every other text on the label is a known field.
$strays = [];
foreach (['OL575WR', 'OL800WX', 'OL2097WR', 'OL835', 'SIDE', 'COLUMNS', 'ONLYH', 'ONLYP', 'REVERSED', 'REVERSEDGAP', 'OVERLAP', 'OVERLAPGAP', 'STMTOLD', 'STMTTINY'] as $layout) {
    foreach (['danger', 'crowded', 'Ponly'] as $fname) {
        $r = $all[$layout][$fname];
        foreach ($r['doc']->runs(1) as $run) {
            $t = trim($run['text']);
            if ($run['invisible'] || $t === '' || str_starts_with($t, 'Powered by TCPDF') || in_array($run, $r['runs'], true)
                || preg_match('/^(LOT:|240002TEST-001|NET WT:|1 kg|DANGER|WARNING|Test Co \|)/', $t)) {
                continue;
            }
            $strays["{$layout}/{$fname}"] = sprintf('%s @%.2f,%.2f', $t, $run['x'], $run['y']);
        }
    }
}
check($strays === [], 'no statement text outside the area (stock and user templates)', array_slice($strays, 0, 3, true));
// One field (S1): the service's frames are the oracle's, for every template.
$svcFrames = new ReflectionMethod(LabelPDFService::class, 'templateStatementFrames');
$svcFrames->setAccessible(true);
$frameDiff = [];
foreach ($templates as $name => $tpl) {
    $layout = \SDS\Models\LabelTemplate::mergeStatementFields($tpl) ?? \SDS\Models\LabelTemplate::decodeLayout($tpl);
    [$sf, $ss, $single] = $svcFrames->invoke(null, $layout, (float) $tpl['margin_left'], (float) $tpl['margin_top'], (float) $tpl['label_width'], (float) $tpl['label_height'], 1.0, (float) $tpl['default_font_size']);
    [$of, $os] = $templateFrames($tpl);
    $same = count($sf) === count($of) && abs(max(MIN_PT, $ss) - $os) < 1e-9 && $single === (count($of) === 1 && isset($layout['statements']));
    foreach ($of as $i => $f) {
        foreach (['x', 'y', 'w', 'h'] as $c) {
            $same = $same && isset($sf[$i][$c]) && abs($sf[$i][$c] - $f[$c]) < 0.001;
        }
    }
    if (!$same) {
        $frameDiff[$name] = ['service' => $sf, 'oracle' => $of];
    }
}
check($frameDiff === [], 'S1: the service\'s statement frames and size are the oracle\'s for every template (one field, or the two old fields when another field is in the way)', array_slice($frameDiff, 0, 2, true));
$frameCount = [];
foreach (['OL575WR' => 1, 'OL800WX' => 1, 'OL2097WR' => 1, 'OL835' => 1, 'SIDE' => 1, 'REVERSED' => 1, 'OVERLAP' => 1, 'FONT9' => 1, 'ONLYH' => 1, 'ONLYP' => 1, 'EDGE' => 1, 'STMTOLD' => 1, 'STMTTINY' => 1,
          'COLUMNS' => 2, 'REVERSEDGAP' => 2, 'OVERLAPGAP' => 2, 'TINY' => 2, 'MICRO' => 2, 'LOTCORNER' => 2, 'NWLEFT' => 2, 'SIGNALNARROW' => 2] as $layout => $n) {
    if (count($all[$layout]['danger']['frames']) !== $n) {
        $frameCount[$layout] = count($all[$layout]['danger']['frames']);
    }
}
check($frameCount === [], 'S1: one frame for the stock templates (two old fields in the database), side by side, the precautionary field above, overlapping fields, one old field, a Statements field, a Statements field under 1 mm with two old fields; '
    . 'two where another field lies between the old fields (COLUMNS, REVERSEDGAP, OVERLAPGAP, TINY, MICRO) or a line printing past its field reaches the space they left (LOTCORNER, NWLEFT, SIGNALNARROW)', $frameCount);
// No text prints over other text (review 2026-12-15: merged, LOTCORNER's statements printed over the lot number, NWLEFT's over
// "NET WT:"). A run's box: its advance, from the ascender (0.718 em) to the descender (0.207 em) of Helvetica.
$glyphBox = static fn(array $r): array => [$r['x'], $r['y'] - 0.718 * $r['size'] * 25.4 / 72, $r['x2'], $r['y'] + 0.207 * $r['size'] * 25.4 / 72];
$overprints = [];
foreach (array_keys($templates) as $layout) {
    foreach (['danger', 'crowded', 'nohaz', 'h227'] as $fname) {
        $runs = array_values(array_filter($all[$layout][$fname]['doc']->runs(1), static fn(array $r): bool => !$r['invisible'] && trim($r['text']) !== ''));
        for ($i = 0; $i < count($runs); $i++) {
            for ($j = $i + 1; $j < count($runs); $j++) {
                [$a1, $b1, $c1, $d1] = $glyphBox($runs[$i]);
                [$a2, $b2, $c2, $d2] = $glyphBox($runs[$j]);
                if (min($c1, $c2) - max($a1, $a2) > 0.05 && min($d1, $d2) - max($b1, $b2) > 0.05) {
                    $overprints["{$layout}/{$fname}"][] = sprintf('"%s" @%.2f,%.2f over "%s" @%.2f,%.2f', mb_strimwidth(trim($runs[$i]['text']), 0, 30, '...'), $runs[$i]['x'], $runs[$i]['y'],
                        mb_strimwidth(trim($runs[$j]['text']), 0, 30, '...'), $runs[$j]['x'], $runs[$j]['y']);
                }
            }
        }
    }
}
check($overprints === [], 'no text prints over other text, on every template (stock and user; danger, crowded, and S9 not classified and H227 alone with "No GHS pictograms required.")', array_slice($overprints, 0, 3, true));
// The reach LabelTemplate::printReach() gives the lines that print past their field (the merge keeps clear of it), against
// where they print: lot number, net weight and signal word fields 1-12 mm high, template fonts 6-18 pt, Danger and Warning.
// Ink (ascender to descender) never above the field's top; at most max(height, LINE_FLOOR_MM) below it, the signal word
// max(1.2 x height, LINE_FLOOR_MM). Their x reach (the lot / net weight row: the whole width) is checked by the overprint check.
$warnData = $fixtures['danger'];
$warnData['sections'][2]['signal_word'] = 'Warning';
$warnData['hazard_result']['signal_word'] = 'Warning';
$reachBad = [];
foreach ([1.0, 1.5, 2.0, 2.34, 2.5, 2.7, 3.0, 3.24, 3.6, 4.0, 4.5, 5.04, 6.0, 8.0, 12.0] as $hmm) {   // 2.34, 2.7, 3.24, 4.5, 5.04: a signal word size of exactly height / 0.36
    foreach (['6.0', '7.0', '9.0', '11.0', '14.0', '18.0'] as $font) {
        $hp = $hmm / 98 * 100;
        $tpl = ['label_width' => '100', 'label_height' => '100', 'cols' => 1, 'rows' => 1, 'margin_left' => '0', 'margin_top' => '0', 'h_spacing' => '0', 'v_spacing' => '0', 'default_font_size' => $font,
            'field_layout' => json_encode(['lot_item_code' => ['x' => 0, 'y' => 40, 'width' => 30, 'height' => $hp], 'signal_word' => ['x' => 35, 'y' => 40, 'width' => 20, 'height' => $hp],
                'net_weight' => ['x' => 60, 'y' => 40, 'width' => 30, 'height' => $hp]])];
        foreach ([$fixtures['danger'], $warnData] as $d) {
            $doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($d, $fg, '261215053', $tpl, 1, '125.5 kg', false, 'none'));
            $top = 1 + 0.40 * 98;
            foreach ($doc->runs(1) as $run) {
                $t = trim($run['text']);
                if ($run['invisible'] || $t === '' || str_starts_with($t, 'Powered by')) {
                    continue;
                }
                [, $inkTop, , $inkBottom] = $glyphBox($run);
                $signal = in_array($t, ['DANGER', 'WARNING'], true);
                $limit = max(($signal ? 1.2 : 1.0) * $hmm, \SDS\Models\LabelTemplate::LINE_FLOOR_MM);
                if ($inkTop < $top - 1e-6 || $inkBottom > $top + $limit + 1e-6) {
                    $reachBad[] = sprintf('%s in a %.1f mm field at %s pt: ink %.2f..%.2f mm from the field top (reach 0..%.2f)', $t, $hmm, $font, $inkTop - $top, $inkBottom - $top, $limit);
                }
            }
        }
    }
}
check($reachBad === [], 'lot, net weight and signal word lines print inside the reach the merge keeps clear of (never above their field; below it at most LINE_FLOOR_MM, or 1.2 x the height)', array_slice($reachBad, 0, 3));
/** An old statement field of label 0 in mm, as the template in the database places it. */
$oldField = static function (array $tpl, string $field): array {
    $pos = json_decode($tpl['field_layout'], true)[$field];
    $lw = (float) $tpl['label_width'] - 2;
    $lh = (float) $tpl['label_height'] - 2;
    return ['x' => (float) $tpl['margin_left'] + 1 + $pos['x'] / 100 * $lw, 'y' => (float) $tpl['margin_top'] + 1 + $pos['y'] / 100 * $lh, 'w' => $pos['width'] / 100 * $lw, 'h' => $pos['height'] / 100 * $lh];
};
/** Lines of a render: baseline y (mm, 4 decimals) => [left x, right x2], top to bottom. */
$linesOf = static function (array $runs): array {
    $out = [];
    foreach ($runs as $run) {
        $k = sprintf('%.4f', $run['y']);
        $out[$k] = isset($out[$k]) ? [min($out[$k][0], $run['x']), max($out[$k][1], $run['x2'])] : [$run['x'], $run['x2']];
    }
    ksort($out, SORT_NUMERIC);
    return $out;
};
// OL575WR / OL800WX (owner: a line break after "IF IN EYES:" where the text jumped fields): one field, lines one pitch apart top to bottom.
foreach (['OL575WR', 'OL800WX'] as $layout) {
    $tpl = $templates[$layout];
    $r = $all[$layout]['danger'];
    $hf = $oldField($tpl, 'hazard_statements');
    $pf = $oldField($tpl, 'precautionary_statements');
    $ys = array_map('floatval', array_keys($linesOf($r['runs'])));
    $pitch = ($r['runs'][0]['size'] ?? 6.0) / K * RATIO;
    $even = count($ys) > 1;
    for ($i = 1; $i < count($ys); $i++) {
        $even = $even && abs($ys[$i] - $ys[$i - 1] - $pitch) < 0.001;
    }
    $f = $r['frames'][0];
    $oldHLines = (int) floor(($hf['h'] + EPS) / $pitch);
    check(count($r['frames']) === 1 && abs($f['x'] - $hf['x']) < 0.001 && abs($f['w'] - $hf['w']) < 0.001 && abs($f['y'] - $hf['y']) < 0.001 && abs($f['y'] + $f['h'] - ($pf['y'] + $pf['h'])) < 0.001
        && $even && count($ys) > $oldHLines && $compareRuns($r['runs'], $r['want']) === [],
        "{$layout}, two old fields in the database: printed as one field from the top of the hazard field to the bottom of the precautionary field; " . count($ys)
        . " lines one pitch apart, past the {$oldHLines} the hazard field held (no gap where the fields met)", ['frames' => $r['frames'], 'lines' => $ys]);
}
// OL2097WR / OL835 (owner: "One wide block"), and the side-by-side user template: one field across both columns, lines the full width.
foreach (['OL2097WR', 'OL835', 'SIDE'] as $layout) {
    $tpl = $templates[$layout];
    $r = $all[$layout]['danger'];
    $hf = $oldField($tpl, 'hazard_statements');
    $pf = $oldField($tpl, 'precautionary_statements');
    $f = $r['frames'][0];
    // Lines with a run of words printed across the gap between the old columns.
    $across = count(array_unique(array_map(static fn(array $x): string => sprintf('%.4f', $x['y']),
        array_filter($r['runs'], static fn(array $x): bool => $x['x'] < $hf['x'] + $hf['w'] && $x['x2'] > $pf['x']))));
    check(count($r['frames']) === 1 && abs($f['x'] - $hf['x']) < 0.001 && abs($f['x'] + $f['w'] - ($pf['x'] + $pf['w'])) < 0.001 && abs($f['y'] - $hf['y']) < 0.001 && abs($f['h'] - $hf['h']) < 0.001
        && $across > 0 && abs($r['runs'][0]['x'] - ($hf['x'] + PAD)) < 0.01 && trim($r['runs'][0]['text']) === 'Hazard Statements:' && $compareRuns($r['runs'], $r['want']) === [],
        "{$layout}, side by side: one wide block from the left of the hazard column to the right of the precautionary column; {$across} lines run across where the columns met", $r['frames']);
}
// Two old fields with the pictograms between them: linked, left then right.
$r = $all['COLUMNS']['danger'];
$left = array_values(array_filter($r['want'], static fn(array $w): bool => $w['frame'] === 0));
$right = array_values(array_filter($r['want'], static fn(array $w): bool => $w['frame'] === 1));
$pitchMm = $r['expect']['size'] / K * RATIO;
check(count($r['frames']) === 2 && $left !== [] && $right !== [] && $r['frames'][1]['x'] > $r['frames'][0]['x'] + $r['frames'][0]['w']
    && max(array_column($left, 'line')) + 1 === (int) floor(($r['frames'][0]['h'] + EPS) / $pitchMm) && $compareRuns($r['runs'], $r['want']) === [],
    'side by side with the pictograms between (two old fields kept): the text fills the hazard field (left) to its last line and continues in the precautionary field (right)');
check(abs($r['runs'][0]['x'] - ($r['frames'][0]['x'] + PAD)) < 0.01 && trim($r['runs'][0]['text']) === 'Hazard Statements:',
    'two old fields side by side: the paragraph starts at the left of the hazard field, inside the cell padding');
foreach (['ONLYH' => 'hazard', 'ONLYP' => 'precautionary'] as $layout => $field) {
    $r = $all[$layout]['danger'];
    check(count($r['frames']) === 1 && $r['runs'] !== [] && str_starts_with($plain($r['runs']), 'Hazard Statements: ') && $compareRuns($r['runs'], $r['want']) === [],
        "a template with only the old {$field} statements field: the whole paragraph (hazard and precautionary statements) in that field", $plain($r['runs']));
}
$r = $all['REVERSED']['danger'];
check($r['runs'] !== [] && trim($r['runs'][0]['text']) === 'Hazard Statements:' && count($r['frames']) === 1 && abs($r['runs'][0]['y'] - $r['frames'][0]['y']) < 3.0
    && abs($r['frames'][0]['y'] - (10 + 1 + 0.12 * 37.6875)) < 0.001 && abs($r['frames'][0]['y'] + $r['frames'][0]['h'] - (10 + 1 + 0.85 * 37.6875)) < 0.001,
    'precautionary field above the hazard field, nothing between: one field from the top of the upper to the bottom of the lower; the paragraph starts at its top');
$r = $all['REVERSEDGAP']['danger'];
check($r['runs'] !== [] && trim($r['runs'][0]['text']) === 'Hazard Statements:' && abs($r['runs'][0]['y'] - $r['frames'][0]['y']) < 3.0 && count($r['frames']) === 2 && $r['frames'][0]['y'] < $r['frames'][1]['y']
    && abs($r['frames'][0]['y'] - (10 + 1 + 0.12 * 37.6875)) < 0.001,
    'precautionary field above the hazard field, pictograms between: the frames are taken top to bottom, the paragraph starts in the upper (precautionary) field');
$r = $all['OVERLAP']['danger'];
check(count($r['frames']) === 1 && abs($r['frames'][0]['y'] - (10 + 1 + 0.10 * 37.6875)) < 0.001 && abs($r['frames'][0]['h'] - 0.80 * 37.6875) < 0.001 && $compareRuns($r['runs'], $r['want']) === [],
    'overlapping fields, nothing else in the way: one field over both (10% to 90%)', $r['frames']);
$r = $all['STMTOLD']['danger'];
$oldH = $oldField($templates['STMTOLD'], 'hazard_statements');
$inOld = array_values(array_filter($r['doc']->runs(1), static fn(array $x): bool => !$x['invisible'] && trim($x['text']) !== '' && $x['y'] >= $oldH['y'] - 0.01 && $x['y'] <= $oldH['y'] + $oldH['h'] + EPS));
$sizes = array_map(static fn(array $x): float => (float) ($x['runs'][0]['size'] ?? 0), $all['STMTOLD']);
check(count($r['frames']) === 1 && $r['runs'] !== [] && $inOld === [] && $compareRuns($r['runs'], $r['want']) === [] && max($sizes) === 8.0 && $sizes['Honly'] === 8.0,
    'a Statements field (8 pt) and an old hazard field left over: the area is the Statements field, from its 8 pt (none larger); the old field prints nothing', ['old field' => $inOld, 'sizes' => $sizes]);
$r = $all['STMTTINY']['danger'];
check(count($r['frames']) === 1 && abs($r['frames'][0]['y'] - (10 + 1 + 0.12 * 37.6875)) < 0.001 && abs($r['frames'][0]['h'] - 0.73 * 37.6875) < 0.001 && abs($r['frames'][0]['w'] - 61.5) < 0.001
    && $r['runs'] !== [] && $compareRuns($r['runs'], $r['want']) === [],
    'a Statements field under 1 mm inside the box around two old fields: replaced; one field over both (12% to 85%), as the oracle places it', $r['frames']);
$r = $all['OVERLAPGAP']['danger'];
$ys = array_map(static fn(array $x): string => sprintf('%.2f', $x['y']), $r['runs']);
$lines = [];
foreach ($r['runs'] as $run) {
    $lines[sprintf('%.2f', $run['y'])][] = $run;
}
$overprint = false;
$prevBottom = null;
ksort($lines);
foreach ($lines as $y => $runs) {
    $top = (float) $y - GLYPH_ASC * $runs[0]['size'] / K;
    $overprint = $overprint || ($prevBottom !== null && $top < $prevBottom - 0.01);
    $prevBottom = (float) $y + GLYPH_DESC * $runs[0]['size'] / K;
}
check(!$overprint && count($r['frames']) === 2 && $r['frames'][1]['y'] >= $r['frames'][0]['y'] + $r['frames'][0]['h'] - 1e-6 && $compareRuns($r['runs'], $r['want']) === [],
    'overlapping old fields with the pictograms beside them (kept): the second frame keeps only its part below the first; no line printed over another');
// Lines: one pitch apart in a frame (no blank lines), every line full before the next starts in another frame.
$pitchBad = [];
foreach (['OL575WR', 'OL800WX', 'OL2097WR', 'OL835', 'legacy-big', 'legacy-small'] as $layout) {
    foreach (['danger', 'long', 'twelve'] as $fname) {
        $r = $all[$layout][$fname];
        $byFrame = [];
        foreach ($r['runs'] as $run) {
            foreach ($r['frames'] as $i => $f) {
                if ($run['y'] >= $f['y'] && $run['y'] <= $f['y'] + $f['h'] + EPS) {
                    $byFrame[$i][sprintf('%.4f', $run['y'])] = $run['y'];
                    break;
                }
            }
        }
        $pitch = ($r['runs'][0]['size'] ?? 6.0) / K * RATIO;
        foreach ($byFrame as $ys) {
            $ys = array_values($ys);
            sort($ys);
            for ($i = 1; $i < count($ys); $i++) {
                if (abs($ys[$i] - $ys[$i - 1] - $pitch) > 0.001) {
                    $pitchBad["{$layout}/{$fname}"] = round($ys[$i] - $ys[$i - 1], 4) . ' mm, pitch ' . round($pitch, 4);
                }
            }
        }
    }
}
check($pitchBad === [], 'S2/S6: consecutive lines exactly one line pitch apart (size / k x 1.25: 0.441 mm per pt), no blank lines', $pitchBad);

// ---------------------------------------------------------------------
echo "\ne. Words (S2, S5)\n";
$codeHits = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        if (preg_match_all('/\b(?:EUH|H|P)\d{3}[A-Za-z]*\b/', $plain($r['runs']), $m)) {
            $codeHits["{$layout}/{$fname}"] = array_values(array_unique($m[0]));
        }
    }
}
check($codeHits === [], 'words only: no H / P / EUH code printed in any render', $codeHits);
$r = $all['OL575WR']['dups'];
check($plain($r['runs']) === 'Hazard Statements: Causes skin irritation. Causes serious eye damage. Causes serious eye irritation. Precautionary Statements: Wash hands thoroughly after handling. Avoid release to the environment.',
    'each text once (case, spaces and a trailing full stop ignored)', $plain($r['runs']));
$r = $all['OL575WR']['dupColon'];
check($plain($r['runs']) === 'Hazard Statements: Causes skin irritation. Causes serious eye irritation. Precautionary Statements: Wash hands thoroughly after handling. Wear eye protection. Avoid release to the environment.',
    'each printed sentence once: texts that differ by a trailing ":", ";", "," or "." (and case) print one sentence', $plain($r['runs']));
$dupSentences = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        $body = str_replace([H_HEAD, P_HEAD], '', $plain($r['runs']));
        // S9's "None required." follows each heading.
        $sentences = array_filter(array_map(static fn(string $s): string => mb_strtolower(trim($s)), preg_split('/(?<=[.!?])\s+/', $body)), static fn(string $s): bool => $s !== '' && !str_starts_with($s, 'see sds') && $s !== 'none required.');
        $twice = array_keys(array_filter(array_count_values($sentences), static fn(int $c): bool => $c > 1));
        // The sub-code fixture prints two sub-codes whose GHS texts share a
        // sentence; the unicode fixture repeats words in one statement and
        // prints '?' (which ends a sentence here) for "CO₂ →".
        if ($twice !== [] && !in_array($fname, ['subcodes', 'unicode'], true)) {
            $dupSentences["{$layout}/{$fname}"] = $twice;
        }
    }
}
check($dupSentences === [], 'no sentence printed twice in any render', array_slice($dupSentences, 0, 3, true));
$r = $all['OL575WR']['punct'];
check($plain($r['runs']) === 'Hazard Statements: Causes skin irritation. Causes serious eye irritation. Toxic to aquatic life! Precautionary Statements: Wash hands? Keep wetted with... Avoid release. Dispose.',
    'sentences: one full stop each, "!" and "?" kept, a trailing ":" (";", ",") becomes the full stop, ".." one, line breaks and runs of spaces one space', $plain($r['runs']));
$nbspAsSpace = static fn(string $t): string => str_replace("\u{00A0}", ' ', $t);
$r = $all['OL575WR']['spacing'];
check($nbspAsSpace($plain($r['runs'])) === 'Hazard Statements: Causes skin irritation. May cause an allergic skin reaction. Causes serious eye irritation. Toxic to aquatic life with long lasting effects. '
    . 'Precautionary Statements: Wash hands thoroughly after handling. Avoid release to the environment! Wear eye protection. Keep wetted with...',
    'each text once and one full stop, ignoring white space before the closing punctuation ("X ." = "X") and (narrow) no-break spaces at either end; '
    . '".:" / ";" one full stop, "!." "!", ". . ." "..."; a no-break space in a gap of spaces prints one gap', $nbspAsSpace($plain($r['runs'])));
$sentenceOf = new ReflectionMethod(LabelPDFService::class, 'sentence');
$sentenceOf->setAccessible(true);
$sentenceCases = ['Keep cool .' => 'Keep cool.', "Keep cool\u{00A0}." => 'Keep cool.', "Keep cool \u{00A0}:" => 'Keep cool.', 'Keep cool.:' => 'Keep cool.', 'Keep cool;.' => 'Keep cool.',
    'Keep cool..' => 'Keep cool.', 'Keep cool....' => 'Keep cool.', 'Keep cool' => 'Keep cool.', 'Danger !.' => 'Danger!', 'Is it ?' => 'Is it?', 'Wait ...' => 'Wait...',
    'Wait…' => 'Wait…', 'Use (nitrile)' => 'Use (nitrile).', 'Keep cool. Protect from sunlight' => 'Keep cool. Protect from sunlight.'];
$sentenceGot = [];
foreach ($sentenceCases as $in => $want) {
    $sentenceGot[$in] = $sentenceOf->invoke(null, $in);
}
check($sentenceGot === $sentenceCases, 'sentence(): exactly one full stop, no white space before it ("X ." "X." ; "X.:" "X."; "X !." "X!"; "X ..." "X...")', array_diff_assoc($sentenceGot, $sentenceCases));
$gapBad = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        $t = $nbspAsSpace(implode("\n", array_map(static fn(array $x): string => trim($x['text']), $r['runs'])));
        if (preg_match('/ [.,;:]| {2,}/', $t, $m)) {
            $gapBad["{$layout}/{$fname}"] = $m[0];
        }
    }
}
check($gapBad === [], 'no white space before a ".", ",", ";" or ":" and no double gap in any render (spaces and no-break spaces)', array_slice($gapBad, 0, 3, true));
$r = $all['OL575WR']['punctOnly'];
check($plain($r['runs']) === 'Hazard Statements: Causes skin irritation. Causes serious eye irritation. Precautionary Statements: Wash hands thoroughly after handling. Avoid release to the environment. Wear eye protection.',
    'S5: a text of only punctuation (".", " : ", "?", "!") has no words: its code\'s words print; a code-less one ("...") is left out', $plain($r['runs']));
$noStop = [];
foreach ($all as $layout => $byFixture) {
    foreach ($byFixture as $fname => $r) {
        $t = $plain($r['runs']);
        if ($t !== '' && (preg_match('/[^.!?:] See SDS/', $t) || !preg_match('/[.!?]$/', $t))) {
            $noStop["{$layout}/{$fname}"] = $t;
        }
    }
}
check($noStop === [], 'a full stop (or "!" / "?", or a heading) before every "See SDS" note; every area ends with one', array_slice($noStop, 0, 2, true));
$r = $all['OL575WR']['subcodes'];
check(str_starts_with($plain($r['runs']), 'Hazard Statements: May cause cancer by inhalation. May damage the unborn child. Suspected of damaging fertility. May damage fertility. Suspected of damaging the unborn child. '
    . 'Suspected of damaging fertility. Suspected of damaging the unborn child. May cause damage to organs through prolonged or repeated exposure.'),
    'S5: sub-codes without text print their GHS words (H350i, H360Df, H360Fd, H361fd); another sub-code (H373xyz) its base code\'s', $plain($r['runs']));
file_put_contents($errorLog, '');
$r = $render('OL575WR', $fixtures['missing']);
$log = (string) file_get_contents($errorLog);
check($plain($r['runs']) === 'Hazard Statements: Causes serious eye damage. May damage fertility. May damage the unborn child. Highly flammable liquid and vapor. ' . H_MORE,
    'S5: H360FD without text prints its words; H999 has none, so not every hazard statement printed: most hazardous first, "See SDS for more hazard statements, ...", no precautionary part', $plain($r['runs']));
check(str_contains($log, 'H999') && str_contains($log, 'P999') && !str_contains($log, 'H360FD') && !str_contains($log, 'P235+P410') && !str_contains($log, 'P280+P264') && substr_count($log, 'no words') === 1,
    'S5: the codes without words are logged once (H999, P999); P235+P410 and P280+P264 (from its parts) have words', $log);
$r = $render('ONLYP', $withStatements($danger, $st('H225'), [['code' => 'P264', 'text' => ''], ['code' => 'P998', 'text' => ''], ['code' => 'P235+P410', 'text' => '']]));
check($plain($r['runs']) === 'Hazard Statements: Highly flammable liquid and vapor. Precautionary Statements: Wash hands thoroughly after handling. Keep cool. Protect from sunlight. ' . P_MORE,
    'S5: a precautionary code without words: the others print with "See SDS for more precautionary statements."', $plain($r['runs']));
file_put_contents($errorLog, '');
$r = $render('OL575WR', $withStatements($danger, [['code' => 'H315', 'text' => 'Causes skin irritation'], ['code' => 'H998', 'text' => ' . ']], [['code' => 'P264', 'text' => ':'], ['code' => 'P997', 'text' => ':']]));
$log = (string) file_get_contents($errorLog);
check($plain($r['runs']) === 'Hazard Statements: Causes skin irritation. ' . H_MORE && !str_contains($plain($r['runs']), ' .') && str_contains($log, 'H998') && str_contains($log, 'P997') && !str_contains($log, 'P264'),
    'S5: a punctuation-only text of a code without words counts as not printed (logged, "See SDS for more hazard statements, ..."), never a bare "."', [$plain($r['runs']), $log]);
$r = $all['SIDE']['longword'];
check(str_contains($plain($r['runs']), 'Pneumonoultramicroscopic silicovolcanoconiosislikesu bstanceextraordinarilylong wordwithoutanybreaks.') || $compareRuns($r['runs'], $r['want']) === [],
    'S6: a word wider than the line breaks between characters; hyphenated words break after their hyphens');
$r = $all['SIDE']['degree'];
check(str_contains($plain($r['runs']), '50°C/122°F') && $compareRuns($r['runs'], $r['want']) === [],
    'S6: "°", "—", "“”", "€" and "‘’" measured as they print (TCPDF 6 and 7 GetStringWidth() differ on "°")');
$co2 = implode(' ', array_fill(0, 12, 'Use CO? ? extinguish')) . '.';
$r = $all['ONLYH']['unicode'];
check($plain($r['runs']) === "Hazard Statements: Causes skin irritation. Causes serious eye irritation ? at ? 2 %. Precautionary Statements: {$co2} Do not expose to temperatures ? 50°C. Keep cool ?. Keep cool ?."
    && $compareRuns($r['runs'], $r['want']) === [],
    'S6: characters outside WinAnsi ("₂", "→", "≥", an emoji) print as "?" and are measured as "?" (TCPDF 7 GetStringWidth() gives 278 / 549 for them, TCPDF 6 556); '
    . 'soft hyphen, zero-width space, BOM, U+FFFD and control characters dropped; an em space is a space; a (narrow) no-break space keeps its words on one line and prints as a space; '
    . 'a statement ending in such a character still ends with a full stop, and "≤" / "≥" texts are different statements', $plain($r['runs']));
$overflow = [];
foreach ($all as $layout => $byFixture) {
    $r = $byFixture['unicode'];
    foreach ($r['runs'] as $run) {
        $right = max(array_map(static fn(array $f): float => $f['x'] + $f['w'] - PAD, $r['frames']));
        if ($run['x2'] > $right + 0.01) {
            $overflow[$layout] = sprintf('%s ends at %.2f mm, frame text edge %.2f mm', trim($run['text']), $run['x2'], $right);
        }
    }
    if ($compareRuns($r['runs'], $r['want']) !== []) {
        $overflow[$layout . ' (lines)'] = $compareRuns($r['runs'], $r['want']);
    }
}
check($overflow === [], 'S6: with "CO₂ → ..." every line of every layout ends inside its frame\'s padding, exactly where the oracle puts it', array_slice($overflow, 0, 3, true));

// ---------------------------------------------------------------------
echo "\nf. Prop 65 font, help text, one layout per sheet\n";
$p65 = $danger;
$p65['prop65_result'] = ['requires_warning' => true, 'cancer_chemicals' => ['Carbon black'], 'repro_chemicals' => []];
$doc = PdfText::fromString((new LabelPDFService())->generateFromTemplate($p65, $fg, '240002', $templates['OL2097WR'], 1, '1 kg', false, 'none'));
$warn = array_values(array_filter($doc->runs(1), static fn(array $x): bool => str_contains($x['text'], 'WARNING')));
$body = array_values(array_filter($doc->runs(1), static fn(array $x): bool => str_contains($x['text'], 'Carbon black') || str_contains($x['text'], 'www.P65Warnings')));
check($warn !== [] && $isBold($warn[0]) && abs($warn[0]['size'] - 7.0) < 0.01 && $body !== [] && !$isBold($body[0]) && abs($body[0]['size'] - 7.0) < 0.01 && str_contains($body[0]['font'], 'Helvetica'),
    'S7: Prop 65 block printed as before: bold "WARNING:", the body in regular Helvetica at its size (font set before writeHTMLCell())',
    [$warn[0]['font'] ?? null, $warn[0]['size'] ?? null, $body[0]['font'] ?? null, $body[0]['size'] ?? null]);
$src = (string) file_get_contents($basePath . '/src/Services/LabelPDFService.php');
check((bool) preg_match("/SetFont\\('helvetica', '', \\\$bodyFontSize\\);\\s*(?:\\/\\/[^\\n]*\\n\\s*)*\\\$pdf->SetXY\\(\\\$textX, \\\$iy\\);\\s*\\\$pdf->writeHTMLCell/", $src),
    'S7: renderProp65Warning() sets the font right before writeHTMLCell()');
$view = (string) file_get_contents($basePath . '/src/Views/labels/index.php');
check(!str_contains($view, '(H-codes)') && !str_contains($view, '(P-codes)') && str_contains($view, 'Hazard Statements:') && str_contains($view, 'Precautionary Statements:')
    && str_contains($view, 'one Hazard &amp; Precautionary Statements field'),
    'S8: the labels page describes the combined statement area (no "(H-codes)" / "(P-codes)") and the one Hazard & Precautionary Statements field');
$r = $render('OL800WX', $danger, 18);
$same = true;
for ($k = 0; $k < 18; $k++) {
    [$fk] = $templateFrames($templates['OL800WX'], $k);
    $same = $same && $compareRuns($areaRuns($r['doc'], $fk), $placedRuns($r['expect'], $fk)) === [];
}
$memo = new ReflectionProperty($r['svc'], 'statementLayouts');
$memo->setAccessible(true);
check($same && count($memo->getValue($r['svc'])) === 1, 'OL800WX sheet of 18: every label prints the same area, laid out once (memoised)', count($memo->getValue($r['svc'])));

echo "\n{$checks} checks, {$failures} failures\n";
@unlink($errorLog);
exit($failures === 0 ? 0 : 1);
