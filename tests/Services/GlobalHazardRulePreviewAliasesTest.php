#!/usr/bin/env php
<?php
/**
 * Global hazard rules and aliases (owner, 2026-12-22; DB-free).
 *
 * Owner: "It should also apply to all aliases of the items that are
 * impacted." A rule is decided on the product's own code and description;
 * every alias (customer code) gets the product's result. Checks:
 *   a. GlobalHazardRulePreview::aliasCodesByProduct(): the codes a
 *      product's alias SDSs print, one per alias group, grouped as bulk
 *      publish groups them (AliasPublisher::dedupeRows() over the aliases
 *      whose internal base is the product code), from ONE list of every
 *      alias; withAliases(); aliasText() (6 on the page, then "and N more").
 *   b. "Republished with them: N alias SDSs": aliasGroupsRepublished()
 *      counts the alias groups of the products the next runs republish
 *      ('next'), not those waiting for a review, held after a failed
 *      republish, without a change (exempt, replaced, already has it).
 *   c. The Excel download: an "Aliases" column (every code, comma-separated)
 *      after the description; headers, widths and cells agree in every mode.
 *   d. Wiring: build() reads the aliases in one query (no per-product
 *      query, no COUNT(DISTINCT ..., customer_code_base)); the preview table
 *      has the Aliases column; the finished-good panel lists the product's
 *      alias codes (10, then "and N more"); the rule form says conditions
 *      check our product code and description only.
 *
 * Run:
 *   php tests/Services/GlobalHazardRulePreviewAliasesTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

// Bootstrap App static properties without a DB connection
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);

$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

use SDS\Services\AliasPublisher;
use SDS\Services\GlobalHazardRulePreview as P;
use SDS\Services\GlobalHazardRules as R;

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
        echo '       actual: ' . substr(var_export($actual, true), 0, 2500) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

// ---------------------------------------------------------------------------
echo "a. The codes a product's alias SDSs print\n";
// As one query returns them: ORDER BY internal_code_base, customer_code.
$aliasRows = [
    ['id' => 7, 'customer_code' => '', 'internal_code_base' => 'E1'],                  // blank code: no sheet
    ['id' => 3, 'customer_code' => 'ACME-CY1-2G', 'internal_code_base' => 'E1'],
    ['id' => 1, 'customer_code' => 'ACME-CY1-50', 'internal_code_base' => 'E1'],
    ['id' => 4, 'customer_code' => 'BETA-4410-50', 'internal_code_base' => 'E1'],
    ['id' => 5, 'customer_code' => 'UV49-8500-2G', 'internal_code_base' => 'e2 '],     // case and spaces as the database compares
    ['id' => 6, 'customer_code' => 'UV49-9800-2G', 'internal_code_base' => 'E2'],
    ['id' => 8, 'customer_code' => 'ORPHAN', 'internal_code_base' => null],
];
$map = P::aliasCodesByProduct($aliasRows);
check($map === ['E1' => ['ACME-CY1', 'BETA-4410'], 'E2' => ['UV49-8500', 'UV49-9800']],
    'one code per alias group (pack sizes share one SDS; UV49-8500 and UV49-9800 are two), keyed by the product code; blank codes and bases left out', $map);
$e1Rows = array_values(array_filter($aliasRows, static fn (array $r): bool => $r['internal_code_base'] === 'E1'));
check(array_column(AliasPublisher::dedupeRows($e1Rows), 'customer_code') === array_merge([''], $map['E1']),
    'the same groups and printed codes as bulk publish\'s alias items (dedupeRows(), alias_code), the blank code aside');
$preview = ['rows' => [['code' => 'E1'], ['code' => 'e2'], ['code' => 'E9']]];
check(array_column(P::withAliases($preview, $map)['rows'], 'aliases') === [['ACME-CY1', 'BETA-4410'], ['UV49-8500', 'UV49-9800'], []],
    'withAliases(): each row gets its product\'s codes (case ignored); none for a product without aliases');
$eight = ['A1', 'A2', 'A3', 'A4', 'A5', 'A6', 'A7', 'A8'];
check(P::aliasText($eight, P::ALIAS_LIMIT) === 'A1, A2, A3, A4, A5, A6 and 2 more' && P::aliasText(array_slice($eight, 0, 6), 6) === 'A1, A2, A3, A4, A5, A6'
    && P::aliasText([], 6) === '' && P::aliasText($eight, 10) === implode(', ', $eight) && P::ALIAS_LIMIT === 6,
    'aliasText(): at most 6 on the page, then "and N more"; all of them when they fit');

// ---------------------------------------------------------------------------
echo "\nb. Republished with them\n";
$rule = static function (int $id, string $key, array $only, array $exempt, int $sort): array {
    return R::ruleFromRow(['id' => $id, 'name' => 'Eye irritation default', 'classification_key' => $key, 'unless_codes' => '[]',
        'only_apply_json' => R::canonicalRowsJson($only), 'exemptions_json' => R::canonicalRowsJson($exempt), 'is_active' => 1, 'sort_order' => $sort, 'revision' => 1]);
};
$st  = static fn (int $v, ?array $pre, string $sig = ''): array => ['version' => $v, 'pre_codes' => $pre, 'signature' => $sig, 'mixed' => false, 'source' => 'publish'];
$fgs = [
    ['id' => 1, 'product_code' => 'E1', 'description' => 'BLACK INK', 'printed_code' => 'E1'],   // changes, republished next
    ['id' => 2, 'product_code' => 'E2', 'description' => 'BLUE INK', 'printed_code' => 'E2'],    // changes, waiting for a review
    ['id' => 3, 'product_code' => 'E3', 'description' => 'RED INK', 'printed_code' => 'E3'],     // changes, held after a failed republish
    ['id' => 4, 'product_code' => 'E4', 'description' => 'GREEN INK', 'printed_code' => 'E4'],   // exempt: no change
    ['id' => 5, 'product_code' => 'E5', 'description' => 'GREY INK', 'printed_code' => 'E5'],    // already has H319: no change
];
$draft = $rule(0, 'Eye Irritation - Category 2B', [], [[['field' => 'code', 'op' => 'equals', 'value' => 'E4']]], 10);
$draft['id'] = 0;
$versions = [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1];
$state    = [1 => $st(1, []), 2 => $st(1, []), 3 => $st(1, []), 4 => $st(1, []), 5 => $st(1, ['H319'])];
$p = P::compute($fgs, $versions, $state, [], $draft, P::MODE_SAVE);
check(array_column($p['rows'], 'aliases') === [[], [], [], [], []], 'compute(): every row has an (empty) alias list until withAliases()');
$p = P::withStatuses($p, [2 => true], ['E3' => ['en' => ['failed_at' => '2026-12-22 06:00:00', 'message' => 'PDF failed']]], 0);
$p = P::withAliases($p, P::aliasCodesByProduct([
    ['id' => 11, 'customer_code' => 'ACME-CY1-50', 'internal_code_base' => 'E1'], ['id' => 12, 'customer_code' => 'ACME-CY1-2G', 'internal_code_base' => 'E1'],
    ['id' => 13, 'customer_code' => 'BETA-4410-50', 'internal_code_base' => 'E1'],
    ['id' => 21, 'customer_code' => 'CHI-50', 'internal_code_base' => 'E2'],
    ['id' => 31, 'customer_code' => 'DEL-50', 'internal_code_base' => 'E3'], ['id' => 32, 'customer_code' => 'EPS-50', 'internal_code_base' => 'E3'],
    ['id' => 41, 'customer_code' => 'FOX-50', 'internal_code_base' => 'E4'],
    ['id' => 51, 'customer_code' => 'GAM-50', 'internal_code_base' => 'E5'],
]));
$status = array_column($p['rows'], 'status', 'code');
check($status === ['E1' => 'next', 'E2' => 'waiting', 'E3' => 'held', 'E4' => '', 'E5' => ''] && $p['counts']['change'] === 3,
    'the fixture: E1 republished next, E2 waiting, E3 held; E4 exempt and E5 already has H319 do not change', $status);
check(P::aliasGroupsRepublished($p['rows']) === 2,
    'Republished with them: the 2 alias groups of E1 only (not E2 waiting, E3 held, E4 exempt, E5 unchanged; was every changing product\'s, by customer_code_base)', P::aliasGroupsRepublished($p['rows']));
$p2 = P::withStatuses($p, [], [], 0);
check(P::aliasGroupsRepublished($p2['rows']) === 2 + 1 + 2, 'nothing waiting or held: the alias groups of every changing product (E1 2, E2 1, E3 2)');
$pvSrc = $src('src/Services/GlobalHazardRulePreview.php');
$also  = fn_body($pvSrc, 'private static function alsoRepublished(');
check(str_contains($also, "\$out = ['alias_groups' => self::aliasGroupsRepublished(\$rows),") && !str_contains($also, 'FROM aliases')
    && str_contains($also, "array_filter(\$chunk, static fn (array \$r): bool => (\$r['status'] ?? '') === 'next')") && str_contains($also, 'auto_republish = 0'),
    'alsoRepublished(): alias groups and private label items of the products republished next; frozen items of every changing product listed');
check(!str_contains($pvSrc, 'customer_code_base'), 'no COUNT(DISTINCT internal_code_base, customer_code_base) left (it skipped NULL bases and grouped differently from bulk publish)');

// ---------------------------------------------------------------------------
echo "\nc. Excel: the Aliases column\n";
foreach ([P::MODE_SAVE, P::MODE_ACTIVATE, P::MODE_DEACTIVATE] as $mode) {
    $pm = P::withAliases(P::compute($fgs, $versions, $state, $mode === P::MODE_DEACTIVATE ? [$rule(9, 'Eye Irritation - Category 2B', [], [], 10)] : [],
        $mode === P::MODE_DEACTIVATE ? $rule(9, 'Eye Irritation - Category 2B', [], [], 10) : $draft, $mode), ['E1' => $eight]);
    $h = P::exportHeaders($mode);
    $w = P::exportWidths($mode);
    $x = P::exportRows($pm);
    $e1 = $x[array_search('E1', array_column($x, 0), true)];
    check(count($h) === count($w) && count($x[0]) === count($h) && $h[2] === 'Aliases' && $e1[2] === implode(', ', $eight) && $x[1][2] === ''
        && $h[count($h) - 1] === 'Note',
        "{$mode}: headers, widths and cells line up; Aliases after the description with every code (not cut at 6)", [$h, $w, $e1]);
}
check(P::exportHeaders(P::MODE_DEACTIVATE)[5] === 'Change if you deactivate it' && P::exportHeaders(P::MODE_DEACTIVATE)[6] === P::NOW_HEADER
    && P::exportHeaders(P::MODE_SAVE)[5] === 'Change at the next bulk publish' && P::EXPORT_WIDTHS[2] === 30,
    'the change columns keep their names after the new column');

// ---------------------------------------------------------------------------
echo "\nd. Wiring\n";
$bld = fn_body($pvSrc, 'public static function build(');
check(substr_count($bld, 'FROM aliases') === 1 && str_contains($bld, "'SELECT id, customer_code, internal_code_base FROM aliases ORDER BY internal_code_base, customer_code'")
    && strpos($bld, 'self::withAliases(') > strpos($bld, 'self::withStatuses(') && strpos($bld, 'self::alsoRepublished($db, $preview[\'rows\']') > strpos($bld, 'self::withAliases('),
    'build(): every alias in ONE query (about 7,100 rows), after the statuses, before the count');
$ffg = fn_body($pvSrc, 'public static function forFinishedGood(');
check(str_contains($ffg, "'SELECT id, customer_code, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code'")
    && str_contains($ffg, "+ ['aliases' => \$aliases];"), 'forFinishedGood(): the product\'s alias codes for the panel');
$prev = $src('src/Views/global-hazard-rules/preview.php');
check(str_contains($prev, "<th>Description</th><th title=\"Every alias (customer code) of a product gets the product's result\">Aliases</th><th>Outcome</th>")
    && str_contains($prev, 'GhrPreview::aliasText($ghrAliases, GhrPreview::ALIAS_LIMIT)') && str_contains($prev, 'Every alias (customer code) of a product gets the product\'s result (the Aliases column).'),
    'preview table: an Aliases column (6, then "and N more"); the "Republished with them" card says aliases get the product\'s result');
$fgv = $src('src/Views/finished-goods/form.php');
check(str_contains($fgv, "\$ghrAliases = (array) (\$globalRules['aliases'] ?? []);") && str_contains($fgv, '\SDS\Services\GlobalHazardRulePreview::aliasText($ghrAliases, 10)')
    && str_contains($fgv, 'its alias SDSs<?= $ghrAliases !== []'), 'finished good page: the panel names its alias codes (10, then "and N more") in the sentence that says alias SDSs follow');
$form = $src('src/Views/global-hazard-rules/form.php');
check(str_contains($form, 'Conditions check our product code and description only. Every alias (customer code) of a product gets the product\'s result.'), 'rule form: conditions check our code and description only');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
