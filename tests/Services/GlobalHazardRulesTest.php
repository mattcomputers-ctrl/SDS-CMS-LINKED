#!/usr/bin/env php
<?php
/**
 * Global hazard rules (owner, 2026-12-22; migration 078), part 1: the core,
 * the engine step and the migration — DB-free.
 *
 * Owner: "Give me a way to set up global hazards - add this H code (and
 * associated P codes) if none of these H codes are listed. ... Then allow
 * for an exemption list for each global H code rule." and "Also allow for
 * the ability to only apply a Hazard rule to certain things." Owner
 * decisions: D1 the 12 health classifications only; D2 Section 4 eye first
 * aid unchanged; D4 UPGRADE: a less severe classification of the same kind
 * (eye H314 > H318 > H319 > H320, skin H314 > H315 > H316) is replaced by
 * the rule's (class entries and H code, wherever they came from), P codes,
 * signal word and pictograms recomputed, Section 3 unchanged; equal or more
 * severe = skipped; the rule's own "unless" list wins first.
 *
 *   a. constants: every allowed key exists in GHSHazardData, has its output
 *      notes and translations (es / fr / de: class, category, H, P);
 *   b. matcher: operators on code (listed or pack-stripped) and description,
 *      case-insensitive (multibyte), whitespace folded, AND / OR, first
 *      exemption row;
 *   c. validation: name, classification allow-list, codes, rows, limits,
 *      canonical JSON; built-in blocking and upgradable codes; ruleFromRow
 *      (corrupt columns) and ruleProblem;
 *   d. evaluate(): every result, check order, rule order, ladders (skip and
 *      upgrade), unless over upgrade, superseded rules, sub-codes, pending,
 *      replace override, not a finished good;
 *   e. signature / describeChange / describe texts / metaRecord;
 *   f. applyToHazardResult(): adding (class entry shape, sorted insertion,
 *      statements, pictograms, signal word, PPE, trace, idempotent, nothing
 *      removed, Section 3 / 14 inputs untouched) and upgrading (class and
 *      statement removed, orphan P codes and pictograms removed, Danger for
 *      H318, ingredient attribution kept);
 *   g. section builders (reflection) in en / es / fr / de: Sections 2, 3, 4,
 *      7, 8, 11, 14, 15 for an added class and for an upgrade; Section 7 for
 *      Skin Sens. and STOT SE 3; the PL Summary Spreadsheet row;
 *   h. labels: the English legacy label and the Spanish Mexico / South
 *      America label print the rule's signal word, H and P statements; an
 *      exempt product's labels do not;
 *   i. the no-rules pin: no rule -> the hazard result is returned untouched
 *      (===), no meta key, no trace step;
 *   j. wiring (source): the step in generate() and computeBase() only, after
 *      combustible dust and before translation; never on the resale path;
 *      effectiveOverrideMode() agrees with buildFinishedGoodOverride();
 *      HazardEngine helpers; the eight live tests suspend rules;
 *      migration 078 additive;
 *   k. GlobalHazardRuleStore with a stand-in database: available() (true
 *      cached only), activeRules() fails closed, allRules() carries the
 *      problem, suspendForTests().
 *
 * Run:
 *   php tests/Services/GlobalHazardRulesTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';
require_once $basePath . '/tests/Support/SdsFixture.php';

use SDS\Core\Database;
use SDS\Services\GHSHazardData;
use SDS\Services\GHSStatements;
use SDS\Services\GlobalHazardRuleException;
use SDS\Services\GlobalHazardRules as R;
use SDS\Services\GlobalHazardRuleStore as Store;
use SDS\Services\HazardEngine;
use SDS\Services\SDSGenerator;
use SDS\Services\TranslationService;
use SDS\Services\TransportClassifier;
use SDS\Services\LabelPDFService;
use SDS\Tests\Support\PdfText;
use SDS\Tests\Support\SdsFixture;

// Bootstrap App static properties without a DB connection
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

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
        echo '       actual: ' . var_export($actual, true) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    $src = str_replace("\r\n", "\n", $src);
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

/**
 * A stand-in database: answers by the first rule whose needle is in the SQL;
 * a rule value that is a Throwable is thrown, a callable is called. Every
 * query is logged.
 */
final class GhrFakeDb extends Database
{
    public array $log = [];

    /** @param array<string, mixed> $rules needle => fetch row / fetchAll rows / Throwable / callable */
    public function __construct(public array $rules = [])
    {
    }

    private function answer(string $sql, array $params)
    {
        $this->log[] = [$sql, $params];
        foreach ($this->rules as $needle => $value) {
            if (str_contains($sql, $needle)) {
                if ($value instanceof \Throwable) {
                    throw $value;
                }
                return is_callable($value) ? $value($sql, $params) : $value;
            }
        }
        return null;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $r = $this->answer($sql, $params);
        return is_array($r) ? $r : null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $r = $this->answer($sql, $params);
        return is_array($r) ? $r : [];
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $this->answer($sql, $params);
        throw new \RuntimeException('GhrFakeDb: no writes');
    }

    public function queried(string $needle): int
    {
        $n = 0;
        foreach ($this->log as [$sql]) {
            if (str_contains($sql, $needle)) {
                $n++;
            }
        }
        return $n;
    }
}

/** A normalised rule (ruleFromRow() shape). */
$rule = static function (int $id, string $key, array $extra = []): array {
    return array_merge([
        'id' => $id, 'name' => 'Rule ' . $id, 'classification_key' => $key, 'unless_codes' => [],
        'only_apply' => [], 'exemptions' => [], 'is_active' => true, 'sort_order' => $id * 10, 'revision' => 1,
        'notes' => null, 'corrupt' => false,
    ], $extra);
};
$cond = static fn (string $field, string $op, string $value): array => ['field' => $field, 'op' => $op, 'value' => $value];
$subj = static fn (string $code, string $desc, ?string $printed = null): array => R::subject($code, $printed ?? $code, $desc);

const EYE2A = 'Eye Irritation - Category 2A';
const EYE2B = 'Eye Irritation - Category 2B';
const EYE1  = 'Serious Eye Damage - Category 1';
const SKIN2 = 'Skin Irritation - Category 2';
const SSENS = 'Skin Sensitization - Category 1';
const STOTRI = 'STOT Single Exposure - Category 3 (RI)';

/* ======================================================================
 *  a. Constants
 * ====================================================================*/

echo "a. Constants\n";
check(count(R::ALLOWED_CLASSIFICATIONS) === 12 && count(array_unique(R::ALLOWED_CLASSIFICATIONS)) === 12, 'D1: twelve allowed classifications');
$missing = array_values(array_filter(R::ALLOWED_CLASSIFICATIONS, static fn (string $k): bool => !isset(GHSHazardData::HAZARD_CLASSIFICATIONS[$k])));
check($missing === [], 'every allowed key exists in GHSHazardData (a code change that breaks one fails here)', $missing);
check(array_keys(R::OUTPUT_NOTES) == R::ALLOWED_CLASSIFICATIONS || (array_diff(R::ALLOWED_CLASSIFICATIONS, array_keys(R::OUTPUT_NOTES)) === [] && count(R::OUTPUT_NOTES) === 12),
    'OUTPUT_NOTES: one entry per allowed key');
foreach (R::ALLOWED_CLASSIFICATIONS as $k) {
    $e = GHSHazardData::HAZARD_CLASSIFICATIONS[$k];
    check(count($e['h_codes']) === 1 && in_array($e['signal_word'], ['Warning', 'Danger'], true) && R::canonicalOf($k) !== null,
        "{$k}: one H code, a signal word, a canonical class");
    check(strpbrk($k, ',;=') === false, "{$k}: no ',' ';' '=' (signature)");
    check(str_contains(R::outputSummary($k), $e['h_codes'][0]) && str_contains(R::outputSummary($k), R::OUTPUT_NOTES[$k]), "{$k}: outputSummary() names its code and notes");
}
check(!in_array('Flammable Liquids - Category 2', R::ALLOWED_CLASSIFICATIONS, true) && !in_array('Skin Corrosion - Category 1', R::ALLOWED_CLASSIFICATIONS, true)
    && !in_array('Skin Irritation - Category 3', R::ALLOWED_CLASSIFICATIONS, true), 'physical, corrosive and not-adopted classes are not allowed');
check(R::canonicalOf(EYE2B) === \SDS\Services\GHSHazardClass::EYE_DAMAGE_IRRITATION && R::canonicalOf(SKIN2) === \SDS\Services\GHSHazardClass::SKIN_CORROSION_IRRITATION,
    'eye and skin keys map to the ladder classes');
// Raise-only signal word is exact: every code a rule can remove is a Warning code.
$removable = [];
foreach (R::ALLOWED_CLASSIFICATIONS as $k) {
    $removable = array_merge($removable, R::upgradableCodes($k));
}
$removable = array_values(array_unique($removable));
sort($removable);
check($removable === ['H316', 'H319', 'H320'], 'the codes a rule can remove: H316, H319, H320', $removable);
foreach ($removable as $c) {
    $sws = [];
    foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $e) {
        if (in_array($c, $e['h_codes'], true)) {
            $sws[] = $e['signal_word'];
        }
    }
    check(array_unique($sws) === ['Warning'], "{$c} is a Warning code (removing it never lowers the signal word)", $sws);
}
// Translations: class, category, H and P codes of every allowed key in es / fr / de.
foreach (['es', 'fr', 'de'] as $lang) {
    $bad = [];
    foreach (R::ALLOWED_CLASSIFICATIONS as $k) {
        $e = GHSHazardData::HAZARD_CLASSIFICATIONS[$k];
        if (GHSStatements::hazardClassName($e['class'], $lang) === $e['class']) {
            $bad[] = "class {$e['class']}";
        }
        if (GHSStatements::categoryName($e['category'], $lang) === $e['category']) {
            $bad[] = "category {$e['category']}";
        }
        foreach ($e['h_codes'] as $h) {
            $tx = GHSStatements::hText($h, $lang);
            if ($tx === '' || $tx === GHSStatements::hText($h)) {
                $bad[] = $h;
            }
        }
        foreach ($e['p_codes'] as $p) {
            $tx = GHSStatements::pText($p, $lang);
            if ($tx === '' || $tx === GHSStatements::pText($p)) {
                $bad[] = $p;
            }
        }
    }
    check($bad === [], "{$lang}: every allowed class, category, H and P code is translated", array_values(array_unique($bad)));
}

/* ======================================================================
 *  b. Matcher
 * ====================================================================*/

echo "\nb. Matcher\n";
$ink = $subj('E6391-50', 'Black Process  INK', 'E6391');
foreach ([
    [$cond('code', 'equals', 'e6391'), true, 'code equals the pack-stripped code (E6391-50 prints E6391)'],
    [$cond('code', 'equals', 'E6391-50'), true, 'code equals the listed code'],
    [$cond('code', 'equals', 'E639'), false, 'equals is exact'],
    [$cond('code', 'starts_with', 'e63'), true, 'code starts with'],
    [$cond('code', 'ends_with', '-50'), true, 'code ends with (listed code)'],
    [$cond('code', 'ends_with', '91'), true, 'code ends with (printed code)'],
    [$cond('code', 'contains', '639'), true, 'code contains'],
    [$cond('description', 'contains', 'ink'), true, 'description contains, case-insensitive'],
    [$cond('description', 'contains', 'process ink'), true, 'whitespace runs folded'],
    [$cond('description', 'starts_with', '  black '), true, 'value trimmed'],
    [$cond('description', 'ends_with', 'INK'), true, 'description ends with'],
    [$cond('description', 'equals', 'black process ink'), true, 'description equals (folded)'],
    [$cond('description', 'equals', 'black'), false, 'description equals is exact'],
    [$cond('description', 'contains', ''), false, 'an empty value never matches'],
    [$cond('colour', 'contains', 'ink'), false, 'an unknown field never matches'],
    [$cond('description', 'like', 'ink'), false, 'an unknown operator never matches'],
] as [$c, $want, $label]) {
    check(R::conditionMatches($c, $ink) === $want, $label);
}
check(R::conditionMatches($cond('description', 'contains', 'ÉTIQUETTE'), $subj('X', 'une étiquette noire')), 'multibyte case-insensitive (ÉTIQUETTE / étiquette)');
check(R::normalizeText("  A\t\nB  ") === 'a b', 'normalizeText folds and lowers');
check(R::normalizeText("\xC3\x28 Ink") !== '', 'invalid UTF-8 does not break normalizeText');
$rowAnd = [$cond('description', 'contains', 'ink'), $cond('code', 'starts_with', 'UV')];
check(!R::rowMatches($rowAnd, $ink) && R::rowMatches($rowAnd, $subj('UV49-9800', 'UV Ink')), 'conditions in a row are ANDed');
check(!R::rowMatches([], $ink), 'an empty row never matches');
$rows = [[$cond('code', 'starts_with', 'UV')], [$cond('description', 'contains', 'varnish')], [$cond('description', 'contains', 'ink')]];
check(R::firstMatchingRow($rows, $ink) === 3 && R::firstMatchingRow($rows, $subj('UV1', 'UV ink')) === 1, 'rows are ORed; the first matching row, 1-based');
check(R::firstMatchingRow($rows, $subj('ZZ', 'Toner')) === null, 'no row matches: null');

/* ======================================================================
 *  c. Validation, stored rows
 * ====================================================================*/

echo "\nc. Validation\n";
$valid = static fn (array $in, array $names = []): array => R::validateRule($in + ['name' => 'Eye default', 'classification_key' => EYE2B], $names);
$v = $valid([]);
check($v['errors'] === [] && $v['rule']['name'] === 'Eye default' && $v['rule']['only_apply'] === [] && $v['rule']['exemptions'] === []
    && $v['rule']['unless_codes'] === [] && $v['rule']['sort_order'] === 10 && $v['rule']['notes'] === null, 'a minimal rule is valid', $v);
check(R::validateRule(['name' => '  ', 'classification_key' => EYE2B])['errors'] === ['Enter a name for the rule.'], 'name required');
check(count(R::validateRule(['name' => str_repeat('x', 151), 'classification_key' => EYE2B])['errors']) === 1, 'name at most 150 characters');
check($valid(['name' => ' eye DEFAULT '], ['Eye default'])['errors'] === ['Another rule is already called "eye DEFAULT".'], 'name unique, case-insensitive');
$flam = R::validateRule(['name' => 'X', 'classification_key' => 'Flammable Liquids - Category 2'])['errors'];
check($flam === ["This classification cannot be added by a rule (it depends on test data, ingredient listings or transport); use the product's hazard override."],
    'an existing but not allowed key is refused with the hazard-override message', $flam);
check(count(R::validateRule(['name' => 'X', 'classification_key' => 'Nope'])['errors']) === 1, 'an unknown key is refused');
$v = $valid(['unless_codes' => 'h335, H336 h335;H350i H319']);
check($v['errors'] === [] && $v['rule']['unless_codes'] === ['H335', 'H336', 'H350I'], 'unless codes: upper case, deduped, sorted, sub-code accepted, built-in H319 dropped', $v);
check($valid(['unless_codes' => ['H999']])['errors'] === ['Unknown H code H999.'], 'unknown H code refused');
check(count($valid(['unless_codes' => 'P264'])['errors']) === 1 && count($valid(['unless_codes' => 'H31'])['errors']) === 1, 'not an H code: refused');
check(R::validateRule(['name' => 'X', 'classification_key' => EYE2A, 'unless_codes' => 'H320'])['rule']['unless_codes'] === ['H320'],
    'a less severe code may be listed (it stops the upgrade): kept');
$v = $valid(['only_apply' => json_encode([
    [$cond('description', 'contains', 'Ink'), $cond('description', 'contains', ' ink ')],
    [['field' => 'code', 'op' => 'equals', 'value' => '']],
    [$cond('description', 'contains', 'INK')],
    [$cond('code', 'starts_with', 'UV'), $cond('description', 'contains', 'x')],
    [$cond('description', 'contains', 'x'), $cond('code', 'starts_with', 'uv')],
])]);
check($v['errors'] === [] && $v['rule']['only_apply'] === [[$cond('description', 'contains', 'Ink')], [$cond('code', 'starts_with', 'UV'), $cond('description', 'contains', 'x')]],
    'duplicate conditions and rows removed (case / order ignored), a wholly blank row dropped', $v['rule']['only_apply']);
$e = $valid(['exemptions' => json_encode([[$cond('code', 'equals', 'A'), ['field' => 'code', 'op' => 'equals', 'value' => ' ']]])])['errors'];
check($e === ['Exemptions row 1: enter a value or remove the condition.'], 'a partly blank row is an error (an AND is never dropped)', $e);
check($valid(['exemptions' => json_encode([[['field' => 'colour', 'op' => 'equals', 'value' => 'A']]])])['errors'] === ['Exemptions row 1: unknown field or operator.'], 'field whitelist');
check($valid(['exemptions' => json_encode([[['field' => 'code', 'op' => 'regex', 'value' => 'A']]])])['errors'] === ['Exemptions row 1: unknown field or operator.'], 'operator whitelist');
check(count($valid(['exemptions' => json_encode([[$cond('code', 'equals', str_repeat('A', 101))]])])['errors']) === 1, 'value at most 100 characters');
check(count($valid(['exemptions' => json_encode([[$cond('code', 'equals', "A\x01B")]])])['errors']) === 1, 'no control characters');
check(count($valid(['exemptions' => json_encode([array_map(static fn (int $i): array => ['field' => 'code', 'op' => 'equals', 'value' => 'C' . $i], range(1, 11))])])['errors']) === 1, 'at most 10 conditions in a row');
check(count($valid(['only_apply' => json_encode(array_map(static fn (int $i): array => [['field' => 'code', 'op' => 'equals', 'value' => 'C' . $i]], range(1, 51)))])['errors']) === 1, 'at most 50 rows');
check($valid(['only_apply' => '{"a":1}'])['errors'] === ["'Only apply to': could not be read."], 'conditions that are not a list: refused');
check($valid(['sort_order' => 'abc'])['errors'] === ['Order must be a whole number.'] && $valid(['sort_order' => '-5'])['rule']['sort_order'] === -5, 'order: a whole number');
check(R::validateRule(['name' => 'Y', 'classification_key' => EYE2B], [], 70)['rule']['sort_order'] === 70, 'order defaults to the next one');
check(count($valid(['notes' => str_repeat('n', 5001)])['errors']) === 1, 'notes at most 5000 characters');
$w = $valid(['only_apply' => json_encode([[$cond('description', 'contains', 'ink')]]), 'exemptions' => json_encode([[$cond('description', 'contains', 'INK')]])])['warnings'];
check($w === ["Row 1 of the exemptions removes everything row 1 of 'Only apply to' adds."], 'a row in both lists: warning', $w);
$rowsA = $valid(['only_apply' => json_encode([[$cond('description', 'contains', 'Étiquette')]])])['rule']['only_apply'];
$json1 = R::canonicalRowsJson($rowsA);
$rowsB = $valid(['only_apply' => $json1])['rule']['only_apply'];
check($json1 === R::canonicalRowsJson($rowsB) && $json1 === '[[{"field":"description","op":"contains","value":"Étiquette"}]]', 'canonical JSON is stable (a resave is byte-identical)', $json1);
check(R::canonicalRowsJson([[['value' => 'v', 'op' => 'equals', 'field' => 'code']]]) === '[[{"field":"code","op":"equals","value":"v"}]]', 'canonical key order field / op / value');

echo "\nc2. Built-in and upgradable codes\n";
foreach ([
    [EYE2B, ['H314', 'H318', 'H319', 'H320'], []],
    [EYE2A, ['H314', 'H318', 'H319'], ['H320']],
    [EYE1, ['H314', 'H318'], ['H319', 'H320']],
    [SKIN2, ['H314', 'H315'], ['H316']],
    [STOTRI, ['H335'], []],
    ['STOT Single Exposure - Category 3 (Narcotic)', ['H336'], []],
    [SSENS, ['H317'], []],
    ['Respiratory Sensitization - Category 1B', ['H334'], []],
] as [$k, $block, $up]) {
    check(R::builtInBlockingCodes($k) === $block, "{$k}: built in " . implode(' ', $block), R::builtInBlockingCodes($k));
    check(R::upgradableCodes($k) === $up, "{$k}: replaces " . ($up === [] ? 'nothing' : implode(' ', $up)), R::upgradableCodes($k));
}

echo "\nc3. Stored rows\n";
$dbRow = ['id' => '3', 'name' => 'Eye default', 'classification_key' => EYE2B, 'unless_codes' => '["H335"]',
    'only_apply_json' => '[[{"field":"description","op":"contains","value":"ink"}]]', 'exemptions_json' => '[]',
    'is_active' => '1', 'sort_order' => '10', 'revision' => '2', 'notes' => null];
$r3 = R::ruleFromRow($dbRow);
check($r3['id'] === 3 && $r3['unless_codes'] === ['H335'] && $r3['only_apply'] === [[$cond('description', 'contains', 'ink')]] && $r3['exemptions'] === []
    && $r3['is_active'] === true && $r3['revision'] === 2 && $r3['corrupt'] === false && R::ruleProblem($r3) === null, 'ruleFromRow decodes the JSON columns', $r3);
foreach (['unless_codes' => 'not json', 'only_apply_json' => '{"x":1}', 'exemptions_json' => '[[{"field":"x","op":"equals","value":"a"}]]', 'unless_codes ' => '[1]'] as $col => $bad) {
    $col = trim($col);
    $rc = R::ruleFromRow([$col => $bad] + $dbRow);
    check($rc['corrupt'] === true && R::ruleProblem($rc) === 'its conditions could not be read', "corrupt {$col} -> corrupt (never read as an empty list)");
}
$rk = R::ruleFromRow(['classification_key' => 'Flammable Liquids - Category 2'] + $dbRow);
check(R::ruleProblem($rk) === "classification 'Flammable Liquids - Category 2' is no longer available", 'a key outside the allow-list: problem', R::ruleProblem($rk));

/* ======================================================================
 *  d. evaluate()
 * ====================================================================*/

echo "\nd. evaluate()\n";
$ev = static fn (array $rules, ?array $codes, string $mode = 'none', ?array $s = null): array => R::evaluate($s ?? $GLOBALS['ink'], $codes, $mode, $rules);
$GLOBALS['ink'] = $ink;
$only = static fn (array $rows): array => ['only_apply' => $rows];
$exempt = static fn (array $rows): array => ['exemptions' => $rows];
$res = static fn (array $e, int $i = 0): array => $e['rules'][$i];

$e = $ev([$rule(1, EYE2B)], []);
check($res($e)['result'] === 'applied' && $e['added'] === [EYE2B] && $e['removed'] === [] && $e['final_codes'] === ['H320'] && $e['skipped'] === null, 'applied to an unclassified product', $e);
$e = $ev([$rule(1, EYE2B, $only([[$cond('description', 'contains', 'varnish')]]))], []);
check($res($e)['result'] === 'outside_scope' && $e['added'] === [], 'outside Only apply to');
$e = $ev([$rule(1, EYE2B, $exempt([[$cond('code', 'equals', 'X')], [$cond('description', 'contains', 'ink')]]))], []);
check($res($e)['result'] === 'exempt' && $res($e)['row'] === 2, 'exempt: the first matching exemption row (2)', $res($e));
$e = $ev([$rule(1, EYE2B)], ['H320']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H320' && $res($e)['via'] === 'own' && $res($e)['from_rule'] === null, 'own code: has_code via own');
$e = $ev([$rule(1, EYE2B, ['unless_codes' => ['H335']])], ['H226', 'H335']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H335' && $res($e)['via'] === 'unless', 'unless list: has_code via unless');
$e = $ev([$rule(1, EYE2B)], ['H319']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H319' && $res($e)['via'] === 'same_kind', 'H319 blocks Eye 2B (built in)');
$e = $ev([$rule(1, EYE2B)], ['H314']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H314' && $res($e)['via'] === 'same_kind', 'H314 blocks Eye 2B (Skin Corr. 1 implies eye damage)');
$e = $ev([$rule(1, EYE1)], ['H314']);
check($res($e)['result'] === 'has_code' && $res($e)['via'] === 'same_kind', 'H314 blocks Eye Dam. 1');
$e = $ev([$rule(1, SKIN2)], ['H314']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H314', 'H314 blocks Skin Irrit. 2');
$e = $ev([$rule(1, STOTRI)], ['H336']);
check($res($e)['result'] === 'applied' && $e['final_codes'] === ['H335', 'H336'], 'H336 does not block a STOT SE 3 (RI) rule (independent effects)');
$e = $ev([$rule(1, 'Skin Sensitization - Category 1B')], ['H317']);
check($res($e)['result'] === 'has_code' && $res($e)['via'] === 'own', 'H317 blocks Skin Sens. 1B (same H code)');
$e = $ev([$rule(1, EYE2B)], null);
check($res($e)['result'] === 'pending_codes' && $e['added'] === [] && $e['final_codes'] === null, 'codes unknown: pending_codes');
$e = $ev([$rule(1, EYE2B, $exempt([[$cond('description', 'contains', 'ink')]]))], null);
check($res($e)['result'] === 'exempt', 'codes unknown: an exemption is still certain');
$e = $ev([$rule(1, EYE2B)], ['H226'], 'replace');
check($res($e)['result'] === 'replace_override' && $e['skipped'] === 'replace' && $e['added'] === [], 'replace override: skipped');
$e = $ev([$rule(1, EYE2B)], ['H226'], 'additive');
check($res($e)['result'] === 'applied' && $e['skipped'] === null, 'additive override: applied');
$e = $ev([$rule(1, EYE2B)], ['H226'], 'something');
check($res($e)['result'] === 'applied', 'an unknown override mode counts as none');
$e = $ev([], ['H226'], 'replace');
check($e['skipped'] === null && $e['rules'] === [] && $e['added'] === [], 'no rules: nothing, not even the replace skip');
$e = R::evaluate($ink, ['H226'], 'none', [$rule(1, EYE2B)], false);
check($e['skipped'] === 'not_finished_good' && $e['rules'] === [] && $e['added'] === [], 'not a finished good: no rule decided');

echo "\nd2. Check order: replace, scope, exemptions, codes\n";
$e = $ev([$rule(1, EYE2B, $only([[$cond('code', 'equals', 'NOPE')]]))], ['H320'], 'replace');
check($res($e)['result'] === 'replace_override', 'replace before scope');
$e = $ev([$rule(1, EYE2B, $only([[$cond('code', 'equals', 'NOPE')]]) + $exempt([[$cond('description', 'contains', 'ink')]]))], ['H320']);
check($res($e)['result'] === 'outside_scope', 'scope before exemptions');
$e = $ev([$rule(1, EYE2B, $exempt([[$cond('description', 'contains', 'ink')]]))], ['H320']);
check($res($e)['result'] === 'exempt', 'exemptions before codes');
$e = $ev([$rule(1, EYE2B, ['only_apply' => [[$cond('description', 'contains', 'ink')]], 'exemptions' => [[$cond('code', 'ends_with', 'uv')]]])], []);
check($res($e)['result'] === 'applied', 'only apply + exemption not matching: applied');

echo "\nd3. Rule order and ladders (D4)\n";
$e = $ev([$rule(1, EYE2B), $rule(2, EYE2B, ['name' => 'Second'])], []);
check($res($e, 1)['result'] === 'has_code' && $res($e, 1)['code'] === 'H320' && $res($e, 1)['from_rule'] === 1, 'rule 2 sees the H320 rule 1 added (from_rule 1)');
check(R::describeResult($res($e, 1), [1 => $rule(1, EYE2B, ['name' => 'Eye default'])]) === "Already has H320 (added by rule 'Eye default')", 'reason names the earlier rule');
$e = $ev([$rule(1, EYE2A)], ['H226', 'H320']);
check($res($e)['result'] === 'applied' && $res($e)['removes'] === ['H320'] && $e['added'] === [EYE2A] && $e['removed'] === ['H320']
    && $e['final_codes'] === ['H226', 'H319'], 'UPGRADE: a 2A rule on an H320 product replaces H320 with H319', $e);
$e = $ev([$rule(1, EYE1)], ['H319', 'H320']);
check($res($e)['removes'] === ['H319', 'H320'] && $e['removed'] === ['H319', 'H320'] && $e['final_codes'] === ['H318'], 'Eye Dam. 1 replaces H319 and H320');
$e = $ev([$rule(1, EYE2A)], ['H319', 'H320']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H319' && $res($e)['via'] === 'own' && $e['removed'] === [], 'equal severity: skipped, nothing removed');
$e = $ev([$rule(1, EYE2A)], ['H318']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H318' && $res($e)['via'] === 'same_kind', 'more severe (H318) blocks a 2A rule');
$e = $ev([$rule(1, SKIN2)], ['H316']);
check($res($e)['result'] === 'applied' && $res($e)['removes'] === ['H316'] && $e['final_codes'] === ['H315'], 'Skin Irrit. 2 replaces H316');
$e = $ev([$rule(1, EYE2A, ['unless_codes' => ['H320']])], ['H320']);
check($res($e)['result'] === 'has_code' && $res($e)['via'] === 'unless' && $e['removed'] === [], 'the rule\'s unless list wins over the upgrade');
$e = $ev([$rule(1, EYE2B), $rule(2, EYE2A)], []);
check($res($e)['superseded_by'] === 2 && $res($e, 1)['removes'] === ['H320'] && $e['added'] === [EYE2A] && $e['removed'] === [] && $e['final_codes'] === ['H319'],
    'rule 1 adds H320, rule 2 (2A) replaces it: net adds 2A only, nothing of the product removed', $e);
$e = $ev([$rule(1, EYE2A), $rule(2, EYE1)], ['H320']);
check($e['added'] === [EYE1] && $e['removed'] === ['H320'] && $res($e)['superseded_by'] === 2 && $e['final_codes'] === ['H318'], 'a chain of upgrades: the last class stands, the product\'s H320 removed', $e);
check(R::describeResult($res($e), [2 => $rule(2, EYE1, ['name' => 'Corrosive'])]) === "Applied: replaced H320 with H319 (then replaced by rule 'Corrosive')", 'superseded reason', R::describeResult($res($e), [2 => $rule(2, EYE1, ['name' => 'Corrosive'])]));
$e = $ev([$rule(1, 'Respiratory Sensitization - Category 1A'), $rule(2, 'Respiratory Sensitization - Category 1B')], []);
check($res($e, 1)['result'] === 'has_code' && $res($e, 1)['from_rule'] === 1, 'Resp. Sens. 1B sees the H334 of a 1A rule');

echo "\nd4. Sub-codes, invalid rules\n";
$e = $ev([$rule(1, EYE2B, ['unless_codes' => ['H350']])], ['H350I']);
check($res($e)['result'] === 'has_code' && $res($e)['code'] === 'H350I', 'unless H350 matches H350I');
$e = $ev([$rule(1, EYE2B, ['unless_codes' => ['H350I']])], ['H350']);
check($res($e)['result'] === 'applied', 'unless H350I does not match H350');
check(R::hasCode(['H360D', 'H360FD'], 'H360') === 'H360D' && R::hasCode(['H360'], 'H360FD') === null, 'hasCode: sub-codes one way only');
$s2plain = ['h_statements' => [['code' => 'H226'], ['code' => 'H315+H319']], 'hazard_classes' => [['class' => 'Carcinogenicity', 'h_codes' => ['H351']], ['class' => 'Combustible Dust', 'h_codes' => []]]];
check(R::preCodesFromSection2($s2plain) === ['H226', 'H315', 'H319', 'H351'], 'preCodesFromSection2: statements and class codes, combined codes split');
check(R::preCodesFromSection2(['h_statements' => [['code' => 'H320']], 'hazard_classes' => [['class' => 'Serious Eye Damage/Eye Irritation', 'h_codes' => ['H320'], 'source' => R::SOURCE]]]) === null,
    'preCodesFromSection2: a sheet with a rule class cannot tell the codes before the rules: null');
check(R::canonicalCodesJson(['H335', 'H350I']) === '["H335","H350I"]', 'canonicalCodesJson');
check(R::splitCodes(['h315+H320 ', 'H350i', 'EUH066', '', 7, 'H3']) === ['H315', 'H320', 'H350I'], 'splitCodes: parts, upper case, H codes only', R::splitCodes(['h315+H320 ', 'H350i', 'EUH066', '', 7, 'H3']));
$corrupt = R::ruleFromRow(['only_apply_json' => 'oops'] + $dbRow);
$e = $ev([$corrupt, $rule(4, 'Flammable Liquids - Category 2')], []);
check($res($e)['result'] === 'invalid' && $res($e, 1)['result'] === 'invalid' && $e['added'] === [], 'corrupt rule and disallowed key: invalid, nothing added');
check(R::describeResult($res($e), [3 => $corrupt]) === 'Rule ignored: its conditions could not be read'
    && R::describeResult($res($e, 1), []) === 'Rule ignored: classification no longer available', 'invalid reasons');

/* ======================================================================
 *  e. Signature, texts, meta
 * ====================================================================*/

echo "\ne. Signature and texts\n";
check(R::signature(['added' => [], 'removed' => []]) === '', 'nothing changes: empty signature');
check(R::signature(['added' => [EYE2B, SKIN2]]) === R::signature(['added' => [SKIN2, EYE2B, EYE2B]]) && R::signature(['added' => [EYE2B, SKIN2]]) === 'add=' . EYE2B . ',' . SKIN2,
    'deterministic and order-independent');
$sigUp = R::signature($ev([$rule(1, EYE2A)], ['H320']));
check($sigUp === 'add=' . EYE2A . ';drop=H320', 'an upgrade signature carries the removed code', $sigUp);
check(R::parseSignature($sigUp) === ['add' => [EYE2A], 'drop' => ['H320']] && R::parseSignature('') === ['add' => [], 'drop' => []], 'parseSignature round-trip');
check(R::describeChange('', 'add=' . EYE2B) === 'adds Eye Irritation - Category 2B (H320)', 'describeChange: adds');
check(R::describeChange('add=' . EYE2B, '') === 'removes Eye Irritation - Category 2B (H320)', 'describeChange: removes');
check(R::describeChange('add=' . EYE2B, 'add=' . EYE2A) === 'adds Eye Irritation - Category 2A (H319); removes Eye Irritation - Category 2B (H320)', 'describeChange: one key for another');
check(R::describeChange('', $sigUp) === 'adds Eye Irritation - Category 2A (H319); removes H320', 'describeChange: upgrade', R::describeChange('', $sigUp));
check(R::describeChange($sigUp, '') === 'removes Eye Irritation - Category 2A (H319); restores H320', 'describeChange: upgrade reverted', R::describeChange($sigUp, ''));
check(R::describeChange('add=Old Gone Key', '') === 'removes Old Gone Key' && R::describeChange($sigUp, $sigUp) === '', 'a key no longer in GHSHazardData prints alone; same = empty');
check(R::upgradeText($res($ev([$rule(1, EYE1)], ['H319', 'H320']))) === 'removes H319, H320, adds H318' && R::upgradeText(['removes' => []]) === '', 'upgradeText for the preview bucket');
check(R::describeRows([], 'every finished good') === 'every finished good' && R::describeRows([]) === 'none', 'describeRows: empty texts');
check(R::describeRows([[$cond('code', 'starts_with', 'UV')]]) === 'code starts with "UV"', 'describeRows: one row');
check(R::describeRows([[$cond('code', 'starts_with', 'UV')], [$cond('description', 'contains', 'varnish'), $cond('code', 'ends_with', 'X')]])
    === '(code starts with "UV") or (description contains "varnish" and code ends with "X")', 'describeRows: rows ORed, conditions ANDed');
$byId = [1 => $rule(1, EYE2B, ['name' => 'Eye default', 'exemptions' => [[$cond('code', 'equals', 'X')], [$cond('description', 'contains', 'varnish')]]])];
foreach ([
    [['result' => 'applied', 'key' => EYE2B, 'removes' => []], 'Applied'],
    [['result' => 'applied', 'key' => EYE2A, 'removes' => ['H320']], 'Applied: replaced H320 with H319'],
    [['result' => 'outside_scope'], "Outside 'Only apply to'"],
    [['id' => 1, 'result' => 'exempt', 'row' => 2], 'Exempt: row 2 (description contains "varnish")'],
    [['result' => 'has_code', 'code' => 'H320', 'via' => 'own'], "Already has H320 (the rule's own code)"],
    [['result' => 'has_code', 'code' => 'H335', 'via' => 'unless'], 'Already has H335 (listed)'],
    [['result' => 'has_code', 'code' => 'H319', 'via' => 'same_kind'], 'Already has H319 (built in: already classified for this kind of hazard)'],
    [['result' => 'replace_override'], 'Skipped: hazard override in Replace mode'],
    [['result' => 'pending_codes'], 'Decided when first published'],
] as [$r, $want]) {
    check(R::describeResult($r, $byId) === $want, "describeResult: {$want}", R::describeResult($r, $byId));
}
$meta = R::metaRecord($ev([$rule(1, EYE2A, ['revision' => 3]), $rule(2, STOTRI, ['exemptions' => [[$cond('description', 'contains', 'ink')]]])], ['H320']));
check($meta === ['pre_codes' => ['H320'], 'signature' => 'add=' . EYE2A . ';drop=H320',
    'rules' => [['id' => 1, 'rev' => 3, 'result' => 'applied', 'removes' => ['H320']], ['id' => 2, 'rev' => 1, 'result' => 'exempt', 'row' => 1]]], 'metaRecord: compact, language-free', $meta);
check(json_decode((string) json_encode($meta), true) === $meta, 'metaRecord is JSON-safe');
check(R::metaRecord(R::evaluate($ink, ['H226'], 'none', [])) === ['pre_codes' => ['H226'], 'signature' => '', 'rules' => []], 'metaRecord with no rule: rules []');

/* ======================================================================
 *  f. applyToHazardResult()
 * ====================================================================*/

echo "\nf. applyToHazardResult(): adding\n";
$st = static fn (string $kind, array $codes): array => array_map(
    static fn (string $c): array => ['code' => $c, 'text' => $kind === 'h' ? GHSStatements::hText($c) : GHSStatements::pText($c)], $codes);
$hrBase = static function (array $classes, array $h, array $p, array $pict, ?string $sw, array $extra = []) use ($st): array {
    return array_merge([
        'hazard_classes'      => $classes,
        'h_statements'        => $st('h', $h),
        'p_statements'        => $st('p', $p),
        'pictograms'          => $pict,
        'signal_word'         => $sw,
        'exposure_limits'     => [['cas_number' => '108-88-3', 'limit_type' => 'PEL-TWA', 'value' => '200', 'units' => 'ppm', 'notes' => '']],
        'hazardous_cas'       => ['108-88-3'],
        'cas_h_codes'         => ['108-88-3' => ['H226', 'H315']],
        'stot_details'        => [],
        'stot_incomplete'     => [],
        'ppe_recommendations' => HazardEngine::derivePPE($st('h', $h)),
        'aquatic_components'  => [],
        'aquatic_basis'       => [],
        'ate_results'         => [],
        'flammability'        => ['basis' => 'flash_point', 'flash_point_c' => 15.0, 'flash_point_greater_than' => false, 'boiling_point_c' => null, 'category' => 2],
        'flammable_ingredients' => [],
        'trace'               => [['step' => 'complete', 'description' => 'Hazard classification complete', 'data' => []]],
    ], $extra);
};
$cls = static fn (string $class, string $cat, string $canon, string $catCanon, array $codes, string $cas = 'MIXTURE', array $extra = []): array => array_merge([
    'class' => $class, 'category' => $cat, 'canonical' => $canon, 'category_canonical' => $catCanon, 'cas' => $cas,
    'chemical' => $cas === 'MIXTURE' ? 'Multiple components (summation)' : 'Toluene', 'concentration_pct' => 5.0, 'cutoff_pct' => 1.0, 'h_codes' => $codes,
], $extra);
$G = \SDS\Services\GHSHazardClass::class;
// Fixture B: flammable 3 + skin irrit 2 (toluene) + carcinogen registry (appended) + aquatic chronic 2.
$hrB = $hrBase([
    $cls('Flammable Liquids', 'Category 3', $G::FLAMMABLE_LIQUIDS, 'Cat 3', ['H226']),
    $cls('Skin Corrosion/Irritation', 'Category 2', $G::SKIN_CORROSION_IRRITATION, 'Cat 2', ['H315'], '108-88-3'),
    $cls('Hazardous to the Aquatic Environment (Chronic)', 'Category 2', $G::AQUATIC_CHRONIC, 'Cat 2', ['H411']),
    ['class' => 'Carcinogenicity', 'category' => 'Category 2', 'category_canonical' => 'Cat 2', 'h_codes' => ['H351'], 'cas' => '1333-86-4', 'chemical' => 'Carbon black',
     'concentration_pct' => 2.0, 'cutoff_pct' => 0.1, 'source' => 'Carcinogen registry'],
], ['H226', 'H315', 'H351', 'H411'], ['P210', 'P264', 'P273', 'P280', 'P302+P352', 'P501'], ['GHS02', 'GHS07', 'GHS09', 'GHS08'], 'Warning');
$rB = [1 => $rule(1, EYE2B, ['name' => 'Eye default'])];
$evB = R::evaluate($ink, R::preCodesFromHazardResult($hrB), 'none', array_values($rB));
$outB = R::applyToHazardResult($hrB, $evB, $rB);
$added = array_values(array_filter($outB['hazard_classes'], static fn (array $hc): bool => ($hc['source'] ?? '') === R::SOURCE));
check($added === [[
    'class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2B', 'canonical' => $G::EYE_DAMAGE_IRRITATION, 'category_canonical' => 'Cat 2B',
    'h_codes' => ['H320'], 'cas' => 'MIXTURE', 'chemical' => '', 'concentration_pct' => null, 'cutoff_pct' => null, 'source' => 'global_rule', 'global_rule_id' => 1,
]], 'class entry: MIXTURE, no contributors, source global_rule, global_rule_id, canonical codes', $added);
check(array_column($outB['hazard_classes'], 'class') === ['Flammable Liquids', 'Skin Corrosion/Irritation', 'Serious Eye Damage/Eye Irritation', 'Hazardous to the Aquatic Environment (Chronic)', 'Carcinogenicity'],
    'inserted among the health classes by group and severity, before the environmental class; existing order kept', array_column($outB['hazard_classes'], 'class'));
check(array_column($outB['h_statements'], 'code') === ['H226', 'H315', 'H320', 'H351', 'H411'], 'H320 inserted at its code order', array_column($outB['h_statements'], 'code'));
check(array_column($outB['p_statements'], 'code') === ['P210', 'P264', 'P273', 'P280', 'P302+P352', 'P305+P351+P338', 'P337+P313', 'P501'],
    'P codes inserted at their code order; P264 not duplicated', array_column($outB['p_statements'], 'code'));
check($outB['pictograms'] === ['GHS02', 'GHS07', 'GHS09', 'GHS08'], 'no new pictogram (Eye 2B): list untouched, carcinogen GHS08 keeps its place');
check($outB['signal_word'] === 'Warning', 'signal word Warning kept');
check($outB['ppe_recommendations']['eye_protection']['tier'] === 'glasses' && $hrB['ppe_recommendations']['eye_protection']['tier'] === 'general', 'PPE re-derived: eye glasses');
foreach (['hazardous_cas', 'cas_h_codes', 'exposure_limits', 'stot_details', 'aquatic_components', 'aquatic_basis', 'ate_results', 'flammability', 'flammable_ingredients'] as $k) {
    check($outB[$k] === $hrB[$k], "{$k} untouched");
}
check(TransportClassifier::casHCodeMap($outB) === TransportClassifier::casHCodeMap($hrB), 'TransportClassifier::casHCodeMap identical (Sections 3 and 14 attribute nothing to the rule)');
foreach ($hrB['hazard_classes'] as $old) {
    check(in_array($old, $outB['hazard_classes'], true), 'nothing removed: ' . $old['class']);
}
check(array_values(array_filter($outB['h_statements'], static fn (array $s): bool => $s['code'] !== 'H320')) === $hrB['h_statements'], 'every H statement kept, in order');
check(!isset($outB[R::REMOVED_CLASSES_KEY]), 'nothing replaced: no removed-classes key');
$traces = array_values(array_filter($outB['trace'], static fn (array $t): bool => $t['step'] === 'global_hazard_rules'));
check(count($traces) === 1 && $traces[0]['description'] === "Global hazard rule 'Eye default' added Eye Irritation - Category 2B (H320)"
    && $traces[0]['data']['rules'][0]['reason'] === 'Applied' && $traces[0]['data']['signature'] === 'add=' . EYE2B, 'one trace step with the reason', $traces);
check(R::applyToHazardResult($outB, $evB, $rB) === $outB, 'idempotent: applied twice gives the same result');
$hr0 = $hrBase([], [], [], [], null, ['hazardous_cas' => [], 'cas_h_codes' => [], 'exposure_limits' => []]);
$out0 = R::applyToHazardResult($hr0, R::evaluate($ink, [], 'none', array_values($rB)), $rB);
check($out0['signal_word'] === 'Warning' && $out0['pictograms'] === [] && array_column($out0['h_statements'], 'code') === ['H320']
    && array_column($out0['p_statements'], 'code') === ['P264', 'P305+P351+P338', 'P337+P313'], 'unclassified product: Warning, H320, three P codes, no pictogram');
$hrC = $hrBase([$cls('Skin Corrosion/Irritation', 'Category 1', $G::SKIN_CORROSION_IRRITATION, 'Cat 1', ['H314'], '7664-93-9')], ['H314'], ['P260', 'P280'], ['GHS05'], 'Danger');
$rS = [5 => $rule(5, STOTRI)];
$outC = R::applyToHazardResult($hrC, R::evaluate($ink, ['H314'], 'none', array_values($rS)), $rS);
check($outC['pictograms'] === ['GHS05'] && $outC['signal_word'] === 'Danger', 'GHS07 not added next to GHS05; Danger stays (raise-only)', [$outC['pictograms'], $outC['signal_word']]);
$hrI = $hrBase([$cls('Skin Corrosion/Irritation', 'Category 2', $G::SKIN_CORROSION_IRRITATION, 'Cat 2', ['H315'], '108-88-3')], ['H315'], ['P264', 'P280', 'P302+P352'], ['GHS07'], 'Warning');
$rD = [6 => $rule(6, EYE1)];
$outI = R::applyToHazardResult($hrI, R::evaluate($ink, ['H315'], 'none', array_values($rD)), $rD);
check($outI['pictograms'] === ['GHS05'] && $outI['signal_word'] === 'Danger', 'an Eye Dam. 1 rule: GHS05 replaces GHS07, signal word rises to Danger', [$outI['pictograms'], $outI['signal_word']]);
check(array_column($outI['p_statements'], 'code') === ['P264', 'P280', 'P302+P352', 'P305+P351+P338', 'P310'], 'H315 keeps its P codes, Eye Dam. 1 adds its own', array_column($outI['p_statements'], 'code'));

echo "\nf2. applyToHazardResult(): upgrading (D4)\n";
// Fixture U: flammable 2 (MIXTURE flash point) + ethanol's Eye Irrit. 2B (H320) + override-typed P337+P313.
$hrU = $hrBase([
    $cls('Flammable Liquids', 'Category 2', $G::FLAMMABLE_LIQUIDS, 'Cat 2', ['H225'], 'MIXTURE', ['source' => 'flash_point']),
    $cls('Serious Eye Damage/Eye Irritation', 'Category 2B', $G::EYE_DAMAGE_IRRITATION, 'Cat 2B', ['H320'], '64-17-5', ['chemical' => 'Ethanol']),
], ['H225', 'H320'], ['P210', 'P233', 'P240', 'P264', 'P280', 'P305+P351+P338', 'P337+P313', 'P403+P235', 'P501'], ['GHS02'], 'Danger',
    ['hazardous_cas' => ['64-17-5'], 'cas_h_codes' => ['64-17-5' => ['H225', 'H320']], 'exposure_limits' => []]);
$rUp = [7 => $rule(7, EYE2A, ['name' => 'Eye 2A default'])];
$evU = R::evaluate($ink, R::preCodesFromHazardResult($hrU), 'none', array_values($rUp));
$outU = R::applyToHazardResult($hrU, $evU, $rUp);
check(array_column($outU['h_statements'], 'code') === ['H225', 'H319'], 'H320 replaced by H319', array_column($outU['h_statements'], 'code'));
check(array_map(static fn (array $hc): string => $hc['class'] . ' ' . $hc['category'], $outU['hazard_classes']) === ['Flammable Liquids Category 2', 'Serious Eye Damage/Eye Irritation Category 2A'],
    'the 2B class entry is gone, the 2A class is there (one eye line)', array_column($outU['hazard_classes'], 'category'));
check(($outU[R::REMOVED_CLASSES_KEY][0]['cas'] ?? null) === '64-17-5' && count($outU[R::REMOVED_CLASSES_KEY]) === 1, 'the removed class is kept for Section 3 attribution');
check(array_column($outU['p_statements'], 'code') === array_column($hrU['p_statements'], 'code'), 'H319 needs every P code H320 had: P statements unchanged', array_column($outU['p_statements'], 'code'));
check($outU['pictograms'] === ['GHS02', 'GHS07'] && $outU['signal_word'] === 'Danger', 'GHS07 added after GHS02; Danger stays', $outU['pictograms']);
check($outU['ppe_recommendations']['eye_protection']['tier'] === 'goggles', 'PPE follows: goggles for H319');
check($outU['cas_h_codes'] === $hrU['cas_h_codes'] && $outU['hazardous_cas'] === $hrU['hazardous_cas'], 'ingredient data untouched (Section 3 keeps H320 on ethanol)');
$tr = array_values(array_filter($outU['trace'], static fn (array $t): bool => $t['step'] === 'global_hazard_rules'));
check(($tr[0]['description'] ?? '') === "Global hazard rule 'Eye 2A default' replaced H320 with H319", 'trace: "Global hazard rule \'<name>\' replaced H320 with H319"', $tr[0]['description'] ?? null);
check(($tr[0]['data']['rules'][0]['reason'] ?? '') === 'Applied: replaced H320 with H319' && ($tr[0]['data']['signature'] ?? '') === 'add=' . EYE2A . ';drop=H320', 'trace reason and signature');
check(R::applyToHazardResult($outU, $evU, $rUp) === $outU, 'upgrade idempotent');
$rUp1 = [8 => $rule(8, EYE1, ['name' => 'Eye damage'])];
$outU1 = R::applyToHazardResult($hrU, R::evaluate($ink, R::preCodesFromHazardResult($hrU), 'none', array_values($rUp1)), $rUp1);
check(array_column($outU1['p_statements'], 'code') === ['P210', 'P233', 'P240', 'P280', 'P305+P351+P338', 'P310', 'P403+P235', 'P501'],
    'Eye Dam. 1 over H320: P264 and P337+P313 (needed by nothing left) removed, P310 added (no orphan P codes)', array_column($outU1['p_statements'], 'code'));
check($outU1['pictograms'] === ['GHS05', 'GHS02'] && $outU1['signal_word'] === 'Danger', 'GHS05 first, Danger');
check(array_column($outU1['h_statements'], 'code') === ['H225', 'H318'], 'H318 replaces H320');
// Fixture W: Warning product whose only eye class is an additive override (H319, typed P337+P313).
$hrW = $hrBase([
    ['class' => 'Serious Eye Damage/Eye Irritation', 'category' => 'Category 2A', 'canonical' => $G::EYE_DAMAGE_IRRITATION, 'category_canonical' => 'Cat 2A',
     'cas' => 'FG_OVERRIDE', 'chemical' => 'Finished-good override', 'concentration_pct' => null, 'cutoff_pct' => null, 'source' => 'fg_override', 'h_codes' => ['H319']],
], ['H319'], ['P264', 'P280', 'P305+P351+P338', 'P337+P313'], ['GHS07'], 'Warning', ['hazardous_cas' => [], 'cas_h_codes' => [], 'exposure_limits' => []]);
$evW = R::evaluate($ink, R::preCodesFromHazardResult($hrW), 'additive', array_values($rUp1));
$outW = R::applyToHazardResult($hrW, $evW, $rUp1);
check(array_column($outW['h_statements'], 'code') === ['H318'] && count($outW['hazard_classes']) === 1 && $outW['hazard_classes'][0]['category'] === 'Category 1',
    'an additive override\'s H319 is replaced too (wherever it came from)', $outW['hazard_classes']);
check(array_column($outW['p_statements'], 'code') === ['P280', 'P305+P351+P338', 'P310'] && $outW['pictograms'] === ['GHS05'] && $outW['signal_word'] === 'Danger',
    'recomputed as if H319 had never been there: P264 / P337+P313 / GHS07 gone, Danger', [array_column($outW['p_statements'], 'code'), $outW['pictograms'], $outW['signal_word']]);
// GHS07 still needed by another code stays (then precedence drops it next to GHS05 anyway).
$hrX = $hrBase([], ['H302', 'H319'], ['P264', 'P270', 'P280', 'P305+P351+P338', 'P337+P313'], ['GHS07'], 'Warning');
$outX = R::applyToHazardResult($hrX, R::evaluate($ink, ['H302', 'H319'], 'none', array_values($rUp1)), $rUp1);
check(array_column($outX['p_statements'], 'code') === ['P264', 'P270', 'P280', 'P305+P351+P338', 'P310'], 'P264 still needed by H302 stays; P337+P313 goes', array_column($outX['p_statements'], 'code'));
// Skin: H316 replaced by H315.
$hrS = $hrBase([$cls('Skin Corrosion/Irritation', 'Category 3', $G::SKIN_CORROSION_IRRITATION, 'Cat 3', ['H316'], '108-88-3')], ['H316'], ['P332+P313'], [], 'Warning');
$rSk = [9 => $rule(9, SKIN2)];
$outS = R::applyToHazardResult($hrS, R::evaluate($ink, ['H316'], 'none', array_values($rSk)), $rSk);
check(array_column($outS['h_statements'], 'code') === ['H315'] && $outS['hazard_classes'][0]['category'] === 'Category 2' && count($outS['hazard_classes']) === 1
    && $outS['pictograms'] === ['GHS07'] && array_column($outS['p_statements'], 'code') === ['P264', 'P280', 'P302+P352', 'P321', 'P332+P313', 'P362+P364'],
    'Skin Irrit. 2 replaces H316: one skin class, GHS07, P332+P313 kept', [$outS['hazard_classes'], array_column($outS['p_statements'], 'code')]);
// A combined statement keeps its other part.
$hrK = $hrBase([], ['H315+H320'], ['P264'], [], 'Warning');
$outK = R::applyToHazardResult($hrK, R::evaluate($ink, ['H315+H320'], 'none', array_values($rUp)), $rUp);
check(array_column($outK['h_statements'], 'code') === ['H315', 'H319'], 'a combined H315+H320 statement: H320 replaced, H315 kept on its own', array_column($outK['h_statements'], 'code'));
// A superseded rule is not applied: the last class stands.
$rChain = [1 => $rule(1, EYE2B), 2 => $rule(2, EYE2A, ['name' => 'Two'])];
$outChain = R::applyToHazardResult($hr0, R::evaluate($ink, [], 'none', array_values($rChain)), $rChain);
check(array_column($outChain['h_statements'], 'code') === ['H319'] && count($outChain['hazard_classes']) === 1 && ($outChain['hazard_classes'][0]['global_rule_id'] ?? 0) === 2,
    'rule 1 (2B) replaced by rule 2 (2A): only the 2A class prints', $outChain['hazard_classes']);

/* ======================================================================
 *  g. Section builders (reflection) and the PL Summary Spreadsheet row
 * ====================================================================*/

echo "\ng. Section builders\n";
$inh = new ReflectionProperty(SDSGenerator::class, 'inhalationOnlyCas');
$inh->setAccessible(true);
$inh->setValue(null, ['1333-86-4' => 'Carbon Black', '13463-67-7' => 'Titanium Dioxide']);   // keeps section3() DB-free
$gens = [];
$sec = static function (string $lang, string $name, array $args) use (&$gens) {
    $gens[$lang] ??= new SDSGenerator(new TranslationService($lang));
    $m = new ReflectionMethod($gens[$lang], $name);
    $m->setAccessible(true);
    return $m->invoke($gens[$lang], ...$args);
};
$composition = [['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => 100.0]];
$carc0 = ['has_carcinogens' => false, 'findings' => []];
foreach (['en', 'es', 'fr', 'de'] as $lang) {
    $t = new TranslationService($lang);
    $tr0 = GHSStatements::translateHazardResult($hr0, $lang);
    $tr1 = GHSStatements::translateHazardResult($out0, $lang);
    $s2 = $sec($lang, 'section2', [$tr1, []]);
    $s2n = $sec($lang, 'section2', [$tr0, []]);
    $cl = $s2['hazard_classes'][0] ?? [];
    check($s2['is_classified'] === true && $s2n['is_classified'] === false, "{$lang}: S2 is_classified flips");
    check(($cl['h_codes'] ?? null) === ['H320'] && ($lang === 'en' || (($cl['class_translated'] ?? '') !== $cl['class'] && ($cl['category_translated'] ?? '') !== '')),
        "{$lang}: S2 class line (translated)", $cl);
    check(array_column($s2['p_statements'], 'code') === ['P264', 'P305+P351+P338', 'P337+P313'] && ($s2['p_statements'][0]['text'] ?? '') === GHSStatements::pText('P264', $lang),
        "{$lang}: S2 three P statements in the sheet language");
    check($s2['signal_word'] === GHSStatements::signalWord('Warning', $lang) && ($s2['signal_word_en'] ?? null) === 'Warning', "{$lang}: S2 signal word");
    check($s2['ppe_recommendations']['eye_protection'] !== null && $s2n['ppe_recommendations']['eye_protection'] === null, "{$lang}: S2 eye-protection PPE line (critique 6)");
    $s3 = $sec($lang, 'section3', [$composition, $tr1, []]);
    check($s3['components'] === [] && $s3['empty_note'] === $t->get('section3.classified_no_ingredients_note'), "{$lang}: S3 lists nothing, classified note");
    $s4 = $sec($lang, 'section4', [$tr1, []]);
    $s4n = $sec($lang, 'section4', [$tr0, []]);
    $s4h = $sec($lang, 'section4', [GHSStatements::translateHazardResult(['h_statements' => $st('h', ['H320'])], $lang), []]);
    check($s4['symptoms'] !== $s4n['symptoms'] && $s4['symptoms'] === $s4h['symptoms'] && $s4['eyes'] === $s4n['eyes'], "{$lang}: S4 symptoms gain the H320 text; eye first aid unchanged (D2)");
    $s7 = $sec($lang, 'section7', [$tr1, []]);
    $s7n = $sec($lang, 'section7', [$tr0, []]);
    check($s7['handling'] === $s7n['handling'] && $s7['storage'] === $s7n['storage'], "{$lang}: S7 unchanged for Eye 2B");
    $s8 = $sec($lang, 'section8', [$tr1, $composition, []]);
    check($s8['eye_protection'] === $t->get('section8.ppe.eye_protection.glasses'), "{$lang}: S8 eye protection = glasses", $s8['eye_protection']);
    $s11 = $sec($lang, 'section11', [$tr1, $composition, $carc0, []]);
    check($s11['symptoms'] === $s4['symptoms'], "{$lang}: S11 symptoms as S4");
    check($sec($lang, 'resolveOshaStatus', [$tr1, []]) === $t->get('section15.osha_status'), "{$lang}: S15 OSHA status classified");
}
// Upgrade: Section 3 is what it was without the rule (ingredient rows keep their own codes), Section 14 too.
$compU = [['cas_number' => '64-17-5', 'chemical_name' => 'Ethanol', 'concentration_pct' => 30.0], ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => 70.0]];
foreach (['en', 'es'] as $lang) {
    $before = $sec($lang, 'section3', [$compU, GHSStatements::translateHazardResult($hrU, $lang), []]);
    $after  = $sec($lang, 'section3', [$compU, GHSStatements::translateHazardResult($outU, $lang), []]);
    check($after === $before && ($after['components'][0]['h_codes'] ?? null) === ['H225', 'H320'], "{$lang}: upgrade: S3 identical, ethanol keeps H225 + H320", $after['components']);
    $s2u = $sec($lang, 'section2', [GHSStatements::translateHazardResult($outU1, $lang), []]);
    check($s2u['signal_word_en'] === 'Danger' && in_array('GHS05', $s2u['pictograms'], true) && array_column($s2u['h_statements'], 'code') === ['H225', 'H318'], "{$lang}: S2 after Eye Dam. 1 upgrade");
}
$tsComp = [['cas_number' => 'TRADE_SECRET', 'chemical_name' => 'Trade Secret', 'concentration_pct' => 4.0, 'is_trade_secret' => true, 'trade_secret_description' => 'Proprietary resin']];
$hrTs = $hrBase([$cls('Serious Eye Damage/Eye Irritation', 'Category 2B', $G::EYE_DAMAGE_IRRITATION, 'Cat 2B', ['H320'], 'TRADE_SECRET')], ['H320'], ['P264'], [], 'Warning',
    ['hazardous_cas' => ['TRADE_SECRET'], 'cas_h_codes' => [], 'exposure_limits' => []]);
$outTs = R::applyToHazardResult($hrTs, R::evaluate($ink, ['H320'], 'none', array_values($rUp)), $rUp);
$ts3 = $sec('en', 'section3', [$tsComp, $outTs, []]);
check($ts3 === $sec('en', 'section3', [$tsComp, $hrTs, []]) && ($ts3['components'][0]['h_codes'] ?? null) === ['H320'], 'a trade-secret row keeps its H320 after the upgrade (Section 3 never changes)', $ts3['components']);
$ls = new ReflectionMethod(SDSGenerator::class, 'section3ListedCas');
$ls->setAccessible(true);
check($ls->invoke(null, $tsComp, $outTs) === $ls->invoke(null, $tsComp, $hrTs), 'section3ListedCas (Section 12) agrees');
$fg14 = ['description' => 'SOLVENT INK', 'family' => 'Solvent', 'physical_state' => 'Liquid', 'transport_product_type' => null];
$calc14 = ['formula' => ['lines' => []], 'formula_props' => ['flash_point_c' => 15.0, 'flash_point_greater_than' => false, 'boiling_point_c' => null, 'enriched_lines' => []],
    'voc' => ['total_voc_wt_pct' => 0, 'mixture_sg' => 1.0, 'voc_lb_per_gal' => 0, 'voc_lb_per_gal_less_water_exempt' => 0, 'solids_wt_pct' => 0, 'solids_vol_pct' => null],
    'composition' => $compU, 'warnings' => []];
check($sec('en', 'section14', [$fg14, $calc14, $outU1, []]) === $sec('en', 'section14', [$fg14, $calc14, $hrU, []]), 'Section 14 identical with and without the rule (whole array)');
check($sec('en', 'section14', [$fg14, $calc14, $outB, []]) === $sec('en', 'section14', [$fg14, $calc14, $hrB, []]), 'Section 14 identical for an added class');
// Section 7 for the classes that change it (critique 6), en and es.
foreach (['en', 'es'] as $lang) {
    $t = new TranslationService($lang);
    $rSens = [10 => $rule(10, SSENS)];
    $hrSens = GHSStatements::translateHazardResult(R::applyToHazardResult($hr0, R::evaluate($ink, [], 'none', array_values($rSens)), $rSens), $lang);
    $s7s = $sec($lang, 'section7', [$hrSens, []]);
    check(str_contains($s7s['handling'], $t->get('section7.handling_sensitizer')) || str_contains($s7s['handling'], $t->get('section7.handling_sensitizer_clothing')),
        "{$lang}: Skin Sens. 1 rule adds the sensitizer handling sentence");
    $rStot = [11 => $rule(11, STOTRI)];
    $hrStot = GHSStatements::translateHazardResult(R::applyToHazardResult($hr0, R::evaluate($ink, [], 'none', array_values($rStot)), $rStot), $lang);
    $s7t = $sec($lang, 'section7', [$hrStot, []]);
    check(str_contains($s7t['storage'], $t->get('section7.storage_locked')), "{$lang}: STOT SE 3 (RI) rule adds \"Store locked up\" (P405)");
}
// PL Summary Spreadsheet (critique 18): a snapshot whose Section 2 carries the rule class.
$snap = ['sections' => [2 => $sec('en', 'section2', [$out0, []]), 15 => ['prop65' => ['requires_warning' => false]]]];
$plRow = \SDS\Services\PrivateLabelSummary::publishedRow('ZZ1', 'ZZ INK', $snap, 2, '2026-12-22 12:00:00');
check(str_contains($plRow[2], 'H320') && str_contains($plRow[4], 'P264') && str_contains($plRow[4], 'P305+P351+P338') && str_contains($plRow[4], 'P337+P313'),
    'PL Summary Spreadsheet row: H320 and its three P codes', array_slice($plRow, 2, 3));
// Alias and manufacturer variants copy Section 2 and the meta record.
$sdsLike = ['meta' => ['product_code' => 'E1', 'description' => 'INK', 'global_hazard_rules' => R::metaRecord($evB)], 'sections' => [1 => ['product_identifier' => 'E1 — INK'], 2 => $sec('en', 'section2', [$outB, []])]];
$alias = SDSGenerator::createAliasVariant($sdsLike, 'CUST-1', 'Customer ink');
check($alias['sections'][2] === $sdsLike['sections'][2] && $alias['meta']['global_hazard_rules'] === $sdsLike['meta']['global_hazard_rules'], 'createAliasVariant keeps Section 2 and the record');
$mv = SDSGenerator::createManufacturerVariant($sdsLike, ['name' => 'Acme', 'address' => '1 Road', 'city' => 'X', 'state' => 'OH', 'zip' => '1', 'country' => 'US', 'phone' => '1', 'email' => 'a@b.c', 'website' => '']);
check($mv['sections'][2] === $sdsLike['sections'][2], 'createManufacturerVariant keeps Section 2');

/* ======================================================================
 *  h. Labels (English legacy and Spanish Mexico / South America)
 * ====================================================================*/

echo "\nh. Labels\n";
$labelData = static function (array $hr, string $lang) use ($sec): array {
    $d = SdsFixture::localise(SdsFixture::base(), $lang);
    $tr = GHSStatements::translateHazardResult($hr, $lang);
    $d['sections'][2] = $sec($lang, 'section2', [$tr, []]);
    $d['hazard_result'] = $tr;
    $d['prop65_result'] = ['requires_warning' => false];
    return $d;
};
$fgL = ['product_code' => 'ZZGHR1', 'description' => 'ZZ Test Ink'];
$squash = static fn (string $s): string => preg_replace('/\s+/u', ' ', $s);
$enRule = $squash(PdfText::fromString((new LabelPDFService())->generate($labelData($out0, 'en'), $fgL, 'LOT-1', 'big', 1))->text(1));
$enNone = $squash(PdfText::fromString((new LabelPDFService())->generate($labelData($hr0, 'en'), $fgL, 'LOT-1', 'big', 1))->text(1));
check(str_contains($enRule, 'WARNING') && str_contains($enRule, GHSStatements::hText('H320')) && str_contains($enRule, GHSStatements::pText('P337+P313')),
    'English label: WARNING, the H320 and P statements of the rule', $enRule);
check(!str_contains($enNone, GHSStatements::hText('H320')) && !str_contains($enNone, 'WARNING'), 'exempt / not reached: the English label has neither', $enNone);
$enUp = $squash(PdfText::fromString((new LabelPDFService())->generate($labelData($outU1, 'en'), $fgL, 'LOT-1', 'big', 1))->text(1));
check(str_contains($enUp, 'DANGER') && str_contains($enUp, GHSStatements::hText('H318')) && !str_contains($enUp, GHSStatements::hText('H320'))
    && !str_contains($enUp, GHSStatements::pText('P337+P313')), 'English label after an upgrade: DANGER, H318, no H320, no orphan P337+P313', $enUp);
$ol835 = ['id' => 1, 'name' => 'OL835', 'label_width' => '152.4000', 'label_height' => '38.1000', 'cols' => 1, 'rows' => 6, 'margin_left' => '31.7500',
    'margin_top' => '17.4625', 'h_spacing' => '0.0000', 'v_spacing' => '3.1750', 'default_font_size' => '7.0',
    'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'];
$hdr = ['product_type' => 'TINTAS PARA LITOGRAFÍA', 'importer_name' => 'IMPORTADORA EJEMPLO S.A. DE C.V.', 'importer_address' => "AV. REFORMA 505\nCDMX, MÉXICO",
    'product_code' => 'ZZGHR1', 'lot' => '2412170001', 'manufacture_date' => '17/12/2024', 'net_kg' => '22.68'];
$esRule = $squash(PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($labelData($out0, 'es'), $ol835, 1, $hdr))->text(1));
$esNone = $squash(PdfText::fromString((new LabelPDFService())->generateSpanishFromTemplate($labelData($hr0, 'es'), $ol835, 1, $hdr))->text(1));
$esH = GHSStatements::hText('H320', 'es');
check(str_contains($esRule, mb_strtoupper(GHSStatements::signalWord('Warning', 'es'))) || str_contains($esRule, GHSStatements::signalWord('Warning', 'es')), 'Spanish label: the Spanish signal word', $esRule);
$lead = static fn (string $text): string => implode(' ', array_slice(explode(' ', $text), 0, 4));   // statements wrap beside other fields
check(str_contains($esRule, $esH) && str_contains($esRule, $lead(GHSStatements::pText('P264', 'es'))) && str_contains($esRule, $lead(GHSStatements::pText('P337+P313', 'es'))),
    'Spanish label: the Spanish H320 and P statements', $esRule);
check(!str_contains($esNone, $esH), 'Spanish label of a product the rule does not reach: no H320', $esNone);

/* ======================================================================
 *  i. No-rules pin
 * ====================================================================*/

echo "\ni. No rules: byte-identical\n";
foreach (['B' => $hrB, 'U' => $hrU, '0' => $hr0, 'W' => $hrW] as $n => $h) {
    foreach (['none', 'additive', 'replace'] as $mode) {
        $e = R::evaluate($ink, R::preCodesFromHazardResult($h), $mode, []);
        check(R::applyToHazardResult($h, $e, []) === $h, "fixture {$n}, {$mode}: no rule -> the hazard result is returned untouched (===)");
    }
}
$rep = R::evaluate($ink, ['H226'], 'replace', array_values($rB));
$repOut = R::applyToHazardResult($hrB, $rep, $rB);
check(array_diff_key($repOut, ['trace' => 1]) === array_diff_key($hrB, ['trace' => 1]) && count($repOut['trace']) === count($hrB['trace']) + 1,
    'replace override: only the trace step is added');
$exOut = R::applyToHazardResult($hrB, R::evaluate($subj('E1UV', 'UV ink'), ['H226'], 'none', [$rule(1, EYE2B, $exempt([[$cond('code', 'ends_with', 'uv')]]))]), $rB);
check(array_diff_key($exOut, ['trace' => 1]) === array_diff_key($hrB, ['trace' => 1]), 'exempt product: hazards untouched');
$gsrc = $src('src/Services/SDSGenerator.php');
$gfb = fn_body($gsrc, 'public function generateFromBase(array $base');
check(str_contains($gfb, "if (!empty(\$base['globalHazardRules']['rules'])) {\n            \$sds['meta']['global_hazard_rules'] = \$base['globalHazardRules'];"),
    'generateFromBase: the meta key only while a rule is active (none for rules [] or a resale base)');
$gen = fn_body($gsrc, 'public function generate(int $finishedGoodId');
check(str_contains($gen, "if (\$ghrRecord !== null && \$ghrRecord['rules'] !== []) {\n            \$sds['meta']['global_hazard_rules'] = \$ghrRecord;"), 'generate(): the same gate');
$stepM = new ReflectionMethod(SDSGenerator::class, 'applyGlobalHazardRulesStep');
$stepM->setAccessible(true);
$fgRow = ['id' => 5, 'product_code' => 'E6391-50', 'description' => 'Black Process Ink', 'hazard_override_mode' => 'none'];
[$hrS0, $recS0] = $stepM->invoke((new SDSGenerator())->withGlobalHazardRules([]), $hrB, $fgRow, null);
check($hrS0 === $hrB && $recS0 === ['pre_codes' => ['H226', 'H315', 'H351', 'H411'], 'signature' => '', 'rules' => []], 'the step with no rule: result === input, record with rules []', $recS0);
[$hrS1, $recS1] = $stepM->invoke((new SDSGenerator())->withGlobalHazardRules(array_values($rB)), $hrB, $fgRow, null);
check($hrS1 === $outB && $recS1['signature'] === 'add=' . EYE2B, 'the step with a rule: the applied result and its record');
[$hrS2, $recS2] = $stepM->invoke((new SDSGenerator())->withGlobalHazardRules(array_values($rB)), $hrB, ['id' => null, 'is_resale' => true] + $fgRow, null);
check($hrS2 === $hrB && $recS2 === null, 'a resale row: nothing, no record');
[$hrS3, $recS3] = $stepM->invoke((new SDSGenerator())->withGlobalHazardRules(array_values($rB)), $hrB, $fgRow, ['mode' => 'replace']);
check(array_diff_key($hrS3, ['trace' => 1]) === array_diff_key($hrB, ['trace' => 1]) && $recS3['rules'][0]['result'] === 'replace_override', 'the step: a replace override is skipped');
$onlyInk = [$rule(1, EYE2B, ['only_apply' => [[$cond('code', 'equals', 'E6391')]]])];
[, $recS4] = $stepM->invoke((new SDSGenerator())->withGlobalHazardRules($onlyInk), $hrB, $fgRow, null);
check($recS4['rules'][0]['result'] === 'applied', 'the step matches the code without its pack size (E6391-50 -> E6391)');

/* ======================================================================
 *  j. Wiring
 * ====================================================================*/

echo "\nj. Wiring\n";
check(substr_count($gsrc, '$this->applyGlobalHazardRulesStep(') === 2, 'the step is called exactly twice');
$a = strpos($gen, 'self::applyCombustibleDust(');
$b = strpos($gen, '$this->applyGlobalHazardRulesStep(');
$c = strpos($gen, 'GHSStatements::translateHazardResult(');
check($a !== false && $b !== false && $c !== false && $a < $b && $b < $c, 'generate(): after combustible dust, before translation');
$cb = fn_body($gsrc, 'public function computeBase(int $finishedGoodId');
check(strpos($cb, 'self::applyCombustibleDust(') !== false && strpos($cb, 'self::applyCombustibleDust(') < (int) strpos($cb, '$this->applyGlobalHazardRulesStep(')
    && str_contains($cb, "'globalHazardRules' => \$ghrRecord,"), 'computeBase(): after combustible dust; the base carries globalHazardRules');
$rs = fn_body($gsrc, 'public function computeBaseForResaleRawMaterial(int $rawMaterialId');
check($rs !== '' && !str_contains($rs, 'GlobalHazard') && !str_contains($rs, 'applyGlobalHazardRulesStep'), 'never on the resale / raw-material private label path');
check(str_contains(fn_body($gsrc, 'private function applyGlobalHazardRulesStep('), 'GlobalHazardRuleStore::activeRules(Database::getInstance())'), 'the step reads the active rules (fail closed) unless preset');
$bfo = new ReflectionMethod(SDSGenerator::class, 'buildFinishedGoodOverride');
$bfo->setAccessible(true);
$g0 = new SDSGenerator();
foreach ([
    'none'                => ['hazard_override_mode' => 'none', 'hazard_override_json' => '{"h_statements":["H319"]}'],
    'blank mode'          => ['hazard_override_mode' => '', 'hazard_override_json' => '{"h_statements":["H319"]}'],
    'additive + json'     => ['hazard_override_mode' => 'additive', 'hazard_override_json' => '{"h_statements":["H319"]}'],
    'replace + json'      => ['hazard_override_mode' => 'replace', 'hazard_override_json' => '{"h_statements":["H319"]}'],
    'replace + empty'     => ['hazard_override_mode' => 'replace', 'hazard_override_json' => ''],
    'replace + []'        => ['hazard_override_mode' => 'replace', 'hazard_override_json' => '[]'],
    'replace + invalid'   => ['hazard_override_mode' => 'replace', 'hazard_override_json' => '{oops'],
    'unknown mode + json' => ['hazard_override_mode' => 'weird', 'hazard_override_json' => '{"h_statements":["H319"]}'],
] as $label => $row) {
    $built = $bfo->invoke($g0, $row);
    $mode = SDSGenerator::effectiveOverrideMode($row);
    check(($mode === 'none') === ($built === null) && ($built === null || $built['mode'] === $mode), "effectiveOverrideMode agrees with buildFinishedGoodOverride: {$label} -> {$mode}");
}
$hsrc = $src('src/Services/HazardEngine.php');
check(str_contains($hsrc, 'public const SIGNAL_HIERARCHY') && str_contains($hsrc, 'public const HAZARD_GROUP_ORDER')
    && str_contains($hsrc, 'public static function categoryToSeverity(') && str_contains($hsrc, "return self::orderPictograms(\$pictograms);")
    && str_contains($hsrc, "usort(\$consolidated, [self::class, 'hazardClassSortCompare']);"), 'HazardEngine helpers public, the engine uses them');
check(HazardEngine::orderPictograms(['GHS07', 'GHS02', 'GHS05', 'GHS08']) === ['GHS05', 'GHS02', 'GHS08'] && HazardEngine::orderPictograms(['GHS07', 'GHS06']) === ['GHS06'],
    'orderPictograms: precedence and order');
check(HazardEngine::categoryToSeverity('Category 2B') === 21 && HazardEngine::categoryToSeverity('Cat 1') === 10, 'categoryToSeverity static');
foreach (['AliasGroupVersion', 'BulkPublishAge', 'BulkPublishCompletion', 'NoSdsItems', 'PackExtensions', 'PrivateLabelRawMaterial', 'ReviewCounts', 'TscaOverride'] as $lt) {
    $ls = $src("tests/Services/{$lt}LiveTest.php");
    $boot = strpos($ls, 'new \\SDS\\Core\\App();');
    check($boot !== false && strpos($ls, "\\SDS\\Services\\GlobalHazardRuleStore::suspendForTests();") === strpos($ls, "\n", $boot) + 1,
        "{$lt}LiveTest suspends rules right after the bootstrap");
}
$mig = $src('migrations/078_global_hazard_rules.sql');
$stmts = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', preg_replace('/^--.*$/m', '', $mig))), static fn (string $s): bool => $s !== ''));
check(count($stmts) === 4 && $stmts[0] === 'SET NAMES utf8mb4' && str_starts_with($stmts[1], 'CREATE TABLE IF NOT EXISTS `global_hazard_rules`')
    && str_starts_with($stmts[2], 'CREATE TABLE IF NOT EXISTS `global_hazard_rule_state`')
    && $stmts[3] === "INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('078_global_hazard_rules')", 'migration 078: additive, re-runnable, records itself', $stmts);
check(!preg_match('/\b(ALTER\s+TABLE|DROP\s+|DELETE\s+FROM|TRUNCATE|UPDATE\s+`)/i', implode("\n", $stmts)), 'migration 078 alters, drops, updates and deletes nothing');

/* ======================================================================
 *  k. GlobalHazardRuleStore
 * ====================================================================*/

echo "\nk. GlobalHazardRuleStore\n";
Store::resetCache();
$before078 = new GhrFakeDb(['INFORMATION_SCHEMA.TABLES' => ['n' => 1]]);
check(Store::available($before078) === false && Store::activeRules($before078) === [] && Store::allRules($before078) === [] && Store::activeProblems($before078) === []
    && Store::find($before078, 1) === null, 'before 078: not available, no rules');
check($before078->queried('global_hazard_rules`') === 0 && $before078->queried('INFORMATION_SCHEMA') === 5, 'before 078: no query on the rule tables; false is asked again each time', $before078->log);
$boom = new GhrFakeDb(['INFORMATION_SCHEMA.TABLES' => new \RuntimeException('gone away')]);
check(Store::available($boom) === false && Store::available($boom) === false && $boom->queried('INFORMATION_SCHEMA') === 2, 'an error is not cached either');
$rowsOk = [$dbRow, ['id' => 4, 'name' => 'Skin', 'classification_key' => SKIN2, 'unless_codes' => '[]', 'only_apply_json' => '[]', 'exemptions_json' => '[]', 'is_active' => 1, 'sort_order' => 20, 'revision' => 1]];
$after = new GhrFakeDb(['INFORMATION_SCHEMA.TABLES' => ['n' => 2], 'WHERE is_active = 1' => $rowsOk, 'ORDER BY sort_order, id' => $rowsOk]);
$act = Store::activeRules($after);
check(count($act) === 2 && $act[0]['id'] === 3 && $act[1]['classification_key'] === SKIN2, 'after 078: active rules read in order');
check(Store::available($after) && $after->queried('INFORMATION_SCHEMA') === 1, 'true is cached');
check(str_contains($after->log[1][0], 'WHERE is_active = 1 ORDER BY sort_order, id'), 'active rules: is_active = 1, sort_order then id');
$failing = new GhrFakeDb(['WHERE is_active = 1' => new \RuntimeException('table crashed')]);
try {
    Store::activeRules($failing);
    check(false, 'a failing query after 078 throws (fail closed)');
} catch (GlobalHazardRuleException $ex) {
    check(str_contains($ex->getMessage(), 'could not be read') && str_contains($ex->getMessage(), 'stopped'), 'a failing query after 078 throws GlobalHazardRuleException (fail closed)', $ex->getMessage());
}
$badKey = ['id' => 9, 'name' => 'Old flam', 'classification_key' => 'Flammable Liquids - Category 2'] + $dbRow;
$badJson = ['id' => 11, 'name' => 'Broken', 'exemptions_json' => 'not json'] + $dbRow;
foreach (['key outside the allow-list' => [$badKey, "Global hazard rule #9 'Old flam' cannot run: classification 'Flammable Liquids - Category 2' is no longer available. Fix or deactivate it on Regulatory Data > Global Hazard Rules."],
          'corrupt JSON' => [$badJson, "Global hazard rule #11 'Broken' cannot run: its conditions could not be read. Fix or deactivate it on Regulatory Data > Global Hazard Rules."]] as $label => [$bad, $msg]) {
    $db = new GhrFakeDb(['WHERE is_active = 1' => [$dbRow, $bad], 'ORDER BY sort_order, id' => [$dbRow, $bad]]);
    try {
        Store::activeRules($db);
        check(false, "an active rule with a {$label} stops generation");
    } catch (GlobalHazardRuleException $ex) {
        check($ex->getMessage() === $msg, "an active rule with a {$label} throws, naming the rule", $ex->getMessage());
    }
    $all = Store::allRules($db);
    check(count($all) === 2 && $all[0]['problem'] === null && $all[1]['problem'] !== null, "allRules() never throws; the {$label} rule carries its problem");
    $probs = Store::activeProblems($db);
    check(count($probs) === 1 && $probs[0]['id'] === $bad['id'] && $probs[0]['message'] === $msg, "activeProblems() lists it");
    // Review finding (fix in place): the preview of corrected edits reads the other active rules without it.
    $others = Store::activeRulesExcept($db, (int) $bad['id']);
    check(count($others) === 1 && $others[0]['id'] === (int) $dbRow['id'], "activeRulesExcept(): the other active rules, without the {$label} rule", $others);
}
try {
    Store::activeRulesExcept(new GhrFakeDb(['WHERE is_active = 1' => [$dbRow, $badKey, $badJson]]), (int) $badKey['id']);
    check(false, 'activeRulesExcept(): another rule that cannot run still throws');
} catch (GlobalHazardRuleException $ex) {
    check(str_contains($ex->getMessage(), "#11 'Broken'"), 'activeRulesExcept(): another rule that cannot run still throws (fail closed)', $ex->getMessage());
}
Store::suspendForTests();
$sus = new GhrFakeDb(['WHERE is_active = 1' => $rowsOk]);
check(Store::activeRules($sus) === [] && $sus->log === [] && Store::suspendedForTests(), 'suspendForTests(): no rule, no query');
Store::suspendForTests(false);
check(count(Store::activeRules($sus)) === 2, 'suspendForTests(false): rules again');
Store::resetCache();

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
