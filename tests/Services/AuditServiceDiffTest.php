#!/usr/bin/env php
<?php
/**
 * AuditService::diff() with arrays and form plumbing — DB-free.
 *
 * Found 2026-12-22: the finished good and raw material controllers pass the
 * whole POST to AuditService::diff(), and diff() did
 * `(string) $oldVal !== (string) $newVal`. POST lists (component_code[],
 * pct[], cas_number[], hazard_selections[] ...) raised "Array to string
 * conversion" warnings on every save: with app.debug = true the warning was
 * printed before the redirect and the user got a blank page ("headers
 * already sent"). Two arrays always compared equal ("Array" === "Array"),
 * and _csrf_token / expected_updated_at were stored in audit_log.diff_json.
 *
 *   a. no warning for finished good and raw material shaped saves (and the
 *      old comparison does warn on the same fixtures);
 *   b. form plumbing (_csrf_token, expected_updated_at, any "_" key) is
 *      never compared or recorded;
 *   c. lists: compared by content (scalars inside as strings), a stored
 *      JSON string decoded first (recorded decoded), null / '' / '[]' equal
 *      an empty list, order and nesting count, invalid UTF-8 compared
 *      exactly, a non-JSON string kept as it is;
 *   d. scalars: unchanged string comparison (null = '', 1 = '1'), JSON
 *      strings on both sides are not decoded (GlobalHazardRuleStore), keys
 *      only in $old ignored, diff([], ...) as the hazard rule create uses it;
 *   e. callers: ProductStaleness::sdsColumnsChanged(), the private label
 *      identity check, the product family diff, the finished good and raw
 *      material diffs.
 *
 * Run:
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/AuditServiceDiffTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

use SDS\Services\AuditService;
use SDS\Services\ProductStaleness;

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

error_reporting(E_ALL);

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
        echo '       ' . (is_string($actual) ? $actual : var_export($actual, true)) . "\n";
    }
}

/** Run $fn and return [result, list of PHP errors / warnings it raised]. */
function capture(callable $fn): array
{
    $errors = [];
    set_error_handler(static function (int $no, string $msg) use (&$errors): bool {
        $errors[] = $msg;
        return true;
    });
    try {
        $result = $fn();
    } finally {
        restore_error_handler();
    }
    return [$result, $errors];
}

/** The comparison diff() used before the fix. */
function oldDiff(array $old, array $new): array
{
    $changes = [];
    foreach ($new as $key => $newVal) {
        $oldVal = $old[$key] ?? null;
        if ((string) $oldVal !== (string) $newVal) {
            $changes[$key] = ['old' => $oldVal, 'new' => $newVal];
        }
    }
    return $changes;
}

/* ------------------------------------------------------------------
 *  Fixtures: a stored row (strings from PDO) and the POST of a save
 * ------------------------------------------------------------------ */

$fgItem = [
    'id'                     => '12',
    'product_code'           => 'FG100',
    'description'            => 'Blue ink',
    'recommended_use'        => 'Printing',
    'transport_product_type' => 'ink',
    'family_id'              => '3',
    'family_source'          => null,
    'is_active'              => '1',
    'updated_at'             => '2026-12-22 10:00:00',
    'created_by_name'        => 'Admin',
];
$fgPost = [
    '_csrf_token'            => '79314500ab0d6c1e2f7a9b3c4d5e6f708192a3b4c5d6e7f8091a2b3c4d5e6f70',
    'product_code'           => 'FG100',
    'description'            => 'Blue ink',
    'recommended_use'        => 'Printing',
    'transport_product_type' => 'ink',
    'is_active'              => '1',
    'updated_at'             => '2026-12-22 10:00:00',
    'component_code'         => ['R100', 'R200'],
    'pct'                    => ['60', '40'],
];

$rmItem = [
    'id'                 => '7',
    'internal_code'      => 'R100',
    'supplier'           => 'Acme',
    'manual_hazard_json' => '["H315","H319"]',
    'hazardous_no_cas'   => '0',
    'updated_at'         => '2026-12-22 09:00:00',
    'constituents'       => [['cas_number' => '64-17-5', 'pct_min' => '10', 'pct_max' => '20']],
];
$rmData = [
    '_csrf_token'         => 'aa11bb22',
    'internal_code'       => 'R100',
    'supplier'            => 'Acme',
    'manual_hazard_json'  => '["H315","H319"]',
    'hazardous_no_cas'    => '0',
    'updated_at'          => '2026-12-22 09:00:00',
    'expected_updated_at' => '2026-12-22 09:00:00',
    'hazard_selections'   => ['H315', 'H319'],
    'cas_number'          => ['64-17-5', '67-63-0'],
    'chemical_name'       => ['Ethanol', 'Isopropanol'],
    'pct_min'             => ['10', '5'],
    'pct_max'             => ['20', '10'],
    'is_trade_secret'     => ['1' => '1'],
    '_skip_lock_check'    => true,
];

/* ------------------------------------------------------------------
 *  a. No warnings
 * ------------------------------------------------------------------ */
echo "a. no warnings\n";

[, $oldErrors] = capture(static fn () => oldDiff($fgItem, $fgPost));
check(count($oldErrors) >= 2 && str_contains($oldErrors[0], 'Array to string conversion'),
    'fixture: the old comparison warns on the finished good save (the bug reproduces)', $oldErrors);
[, $oldErrors] = capture(static fn () => oldDiff($rmItem, $rmData));
check(count($oldErrors) >= 5, 'fixture: ... and on the raw material save', $oldErrors);

[$fgDiff, $errors] = capture(static fn () => AuditService::diff($fgItem, $fgPost));
check($errors === [], 'finished good save: no warning', $errors);
[$rmDiff, $errors] = capture(static fn () => AuditService::diff($rmItem, $rmData));
check($errors === [], 'raw material save: no warning', $errors);
[, $errors] = capture(static fn () => AuditService::diff(
    ['a' => '{"x":', 'b' => "[\"\xff\"]", 'c' => ['k' => [null, true, false, 1.5]]],
    ['a' => ['x'], 'b' => ["\xfe"], 'c' => '[1,2]', 'd' => [[[]]]]
));
check($errors === [], 'broken JSON, invalid UTF-8, nested and mixed values: no warning', $errors);
[, $errors] = capture(static fn () => json_encode(AuditService::diff($rmItem, $rmData), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
check($errors === [], 'the raw material diff encodes as diff_json', $errors);

/* ------------------------------------------------------------------
 *  b. Form plumbing
 * ------------------------------------------------------------------ */
echo "b. form plumbing\n";

check(!array_key_exists('_csrf_token', $fgDiff) && !array_key_exists('_csrf_token', $rmDiff), '_csrf_token is not recorded');
check(!array_key_exists('expected_updated_at', $rmDiff), 'expected_updated_at is not recorded');
check(!array_key_exists('_skip_lock_check', $rmDiff), '_skip_lock_check (any "_" key) is not recorded');
$json = (string) json_encode(AuditService::diff($rmItem, $rmData));
check(!str_contains($json, '_csrf_token') && !str_contains($json, 'aa11bb22') && !str_contains($json, 'expected_updated_at'),
    'diff_json holds neither the token nor the lock stamp', $json);
$d = AuditService::diff(
    ['_old' => 'a', 'expected_updated_at' => 'x'],
    ['_old' => 'b', '_flash' => ['x'], '__x' => '1', 'expected_updated_at' => 'y', 'notes_' => 'n', 'a_b' => 'v', 0 => 'zero']
);
check(array_keys($d) === ['notes_', 'a_b', 0], 'only a leading "_" (or expected_updated_at) skips a key; int keys still compare', array_keys($d));

/* ------------------------------------------------------------------
 *  c. Lists
 * ------------------------------------------------------------------ */
echo "c. lists\n";

check(AuditService::diff(['h' => '["H315","H319"]'], ['h' => ['H315', 'H319']]) === [],
    'stored JSON list = the same POST list: no change');
$d = AuditService::diff(['h' => '["H315","H319"]'], ['h' => ['H315', 'H319', 'H335']]);
check(($d['h'] ?? null) === ['old' => ['H315', 'H319'], 'new' => ['H315', 'H319', 'H335']],
    'stored JSON list != POST list: a change, the stored side recorded decoded', $d);
check(AuditService::diff(['h' => ['H315']], ['h' => '["H315"]']) === [], '... symmetric: array old, JSON string new');
check(AuditService::diff(['n' => '[1, 2.5, true, null]'], ['n' => ['1', '2.5', '1', '']]) === [],
    'scalars inside a list compare as strings (1 = "1", true = "1", null = "")');
check(AuditService::diff(['n' => [1, 2]], ['n' => ['1', '2']]) === [], 'two arrays: int and string items equal');
$d = AuditService::diff(['n' => ['a', 'b']], ['n' => ['b', 'a']]);
check(isset($d['n']), 'two arrays: a reorder is a change ("Array" === "Array" before)', $d);
$d = AuditService::diff(['n' => ['a']], ['n' => ['a', 'b']]);
check(($d['n'] ?? null) === ['old' => ['a'], 'new' => ['a', 'b']], 'two arrays: an added item is a change', $d);
check(AuditService::diff(['t' => '{"en":"Ink","es":"Tinta"}'], ['t' => ['en' => 'Ink', 'es' => 'Tinta']]) === [],
    'stored JSON object = the same keyed array: no change');
$d = AuditService::diff(['t' => '{"en":"Ink"}'], ['t' => ['es' => 'Ink']]);
check(isset($d['t']), 'same values under other keys: a change', $d);

$rows = [['cas_number' => '64-17-5', 'pct_min' => 10, 'pct_max' => null]];
check(AuditService::diff(['c' => $rows], ['c' => [['cas_number' => '64-17-5', 'pct_min' => '10', 'pct_max' => '']]]) === [],
    'nested rows: equal by string value');
$d = AuditService::diff(['c' => $rows], ['c' => [['cas_number' => '64-17-5', 'pct_min' => '11', 'pct_max' => '']]]);
check(isset($d['c']), 'nested rows: a changed cell is a change', $d);

$d = AuditService::diff([], ['component_code' => ['R100']]);
check(($d['component_code'] ?? null) === ['old' => null, 'new' => ['R100']], 'no stored value + a list: a change from null (as before)', $d);
check(AuditService::diff([], ['x' => []]) === [], 'no stored value + an empty list: no change');
check(AuditService::diff(['x' => null], ['x' => []]) === [], 'null = empty list');
check(AuditService::diff(['x' => ''], ['x' => []]) === [], '"" = empty list');
check(AuditService::diff(['x' => '[]'], ['x' => []]) === [] && AuditService::diff(['x' => '{}'], ['x' => []]) === [],
    '"[]" / "{}" = empty list');
$d = AuditService::diff(['x' => []], ['x' => '0']);
check(($d['x'] ?? null) === ['old' => [], 'new' => '0'], '"0" is not an empty list', $d);

$d = AuditService::diff(['h' => 'H315'], ['h' => ['H315']]);
check(($d['h'] ?? null) === ['old' => 'H315', 'new' => ['H315']], 'a non-JSON string vs a list: a change, the string kept as it is', $d);
$d = AuditService::diff(['h' => '["H315"'], ['h' => ['H315']]);
check(($d['h'] ?? null) === ['old' => '["H315"', 'new' => ['H315']], 'broken JSON vs a list: a change, the string kept as it is', $d);
$d = AuditService::diff(['h' => '"H315"'], ['h' => ['H315']]);
check(($d['h'] ?? null) === ['old' => '"H315"', 'new' => ['H315']], 'JSON of a scalar is not decoded', $d);
$d = AuditService::diff(['b' => ["\xff"]], ['b' => ["\xfe"]]);
check(isset($d['b']), 'invalid UTF-8 items: compared exactly (different bytes = a change)', $d);
check(AuditService::diff(['b' => ["\xff"]], ['b' => ["\xff"]]) === [], '... and equal bytes = no change');
check(AuditService::diff(['u' => '["Ñandú ✓"]'], ['u' => ['Ñandú ✓']]) === [], 'unicode items: no change');

/* ------------------------------------------------------------------
 *  d. Scalars: the comparison callers have relied on
 * ------------------------------------------------------------------ */
echo "d. scalars\n";

check(AuditService::diff(['a' => null], ['a' => '']) === [], 'null = ""');
check(AuditService::diff(['a' => '1'], ['a' => 1]) === [], '"1" = 1');
check(AuditService::diff(['a' => '0'], ['a' => 0]) === [], '"0" = 0');
check(AuditService::diff(['a' => '1'], ['a' => true]) === [] && AuditService::diff(['a' => ''], ['a' => false]) === [],
    'true = "1", false = ""');
$d = AuditService::diff(['a' => '1.0'], ['a' => '1']);
check(($d['a'] ?? null) === ['old' => '1.0', 'new' => '1'], '"1.0" != "1"', $d);
$d = AuditService::diff(['a' => null], ['a' => '0']);
check(($d['a'] ?? null) === ['old' => null, 'new' => '0'], 'null != "0"', $d);
check(AuditService::diff(['a' => 'x', 'only_old' => 'y'], ['a' => 'x']) === [], 'keys only in $old are not reported');
$d = AuditService::diff(['u' => '["H315"]'], ['u' => '["H315","H319"]']);
check(($d['u'] ?? null) === ['old' => '["H315"]', 'new' => '["H315","H319"]'],
    'JSON strings on both sides: compared and recorded as strings (GlobalHazardRuleStore)', $d);
check(AuditService::diff(['u' => '["H315"]'], ['u' => '["H315"]']) === [], '... equal JSON strings: no change (no audit row, same revision)');
$d = AuditService::diff([], ['name' => 'Rule', 'unless_codes' => '["H318"]', 'sort_order' => 10, 'notes' => null, 'is_active' => 0]);
check(array_keys($d) === ['name', 'unless_codes', 'sort_order', 'is_active'] && $d['unless_codes']['new'] === '["H318"]',
    'diff([], $cols) (hazard rule create): every set column, notes = null left out', $d);

/* ------------------------------------------------------------------
 *  e. Callers
 * ------------------------------------------------------------------ */
echo "e. callers\n";

check(array_keys($fgDiff) === ['component_code', 'pct'],
    'finished good save, nothing edited: only the formula lists (no stored column; recorded before the fix too)', array_keys($fgDiff));
check(ProductStaleness::sdsColumnsChanged($fgDiff) === [], '... no printed column changed: no SDS Updates row');
$post = $fgPost;
$post['description'] = 'Blue ink (new)';
check(ProductStaleness::sdsColumnsChanged(AuditService::diff($fgItem, $post)) === ['description'],
    '... description edited: sdsColumnsChanged() = [description]');

check(array_keys($rmDiff) === ['hazard_selections', 'cas_number', 'chemical_name', 'pct_min', 'pct_max', 'is_trade_secret'],
    'raw material save, nothing edited: only the posted lists, no plumbing', array_keys($rmDiff));
$data = $rmData;
$data['manual_hazard_json'] = '["H315"]';
$d = AuditService::diff($rmItem, $data);
check(($d['manual_hazard_json'] ?? null) === ['old' => '["H315","H319"]', 'new' => '["H315"]'],
    '... manual_hazard_json edited: recorded as stored', $d['manual_hazard_json'] ?? null);

$before = ['alias_id' => '5', 'custom_code' => null, 'custom_description' => null, 'auto_republish' => '1', 'notes' => null];
$update = ['alias_id' => 5, 'custom_code' => null, 'custom_description' => null, 'auto_republish' => 1, 'notes' => null];
$d = AuditService::diff($before, $update);
check($d === [] && !isset($d['alias_id']), 'private label item: an unchanged save is no identity change');
$update['alias_id'] = 6;
$d = AuditService::diff($before, $update);
check(isset($d['alias_id']) && !isset($d['custom_code']), 'private label item: a new alias is an identity change');

$family = ['name' => 'UV inks', 'is_uv' => '1', 'recommended_use_json' => '{"en":"Printing"}', 'ph_min' => null];
check(AuditService::diff($family, ['name' => 'UV inks', 'is_uv' => 1, 'recommended_use_json' => '{"en":"Printing"}', 'ph_min' => null]) === [],
    'product family: an unchanged save is no change');
$d = AuditService::diff($family, ['name' => 'UV inks', 'is_uv' => 1, 'recommended_use_json' => '{"en":"Coating"}', 'ph_min' => '4']);
check(array_keys($d) === ['recommended_use_json', 'ph_min'], 'product family: the edited columns only', $d);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
