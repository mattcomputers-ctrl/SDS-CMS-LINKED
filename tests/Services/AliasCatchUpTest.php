#!/usr/bin/env php
<?php
/**
 * Alias SDSs left behind by their product's current version (owner,
 * 2026-12-22; DB-free).
 *
 * Owner: "It should also apply to all aliases of the items that are
 * impacted." A new version of a product publishes every alias group with
 * it, but a group could get no sheet at all from that version (every
 * language failed in the bulk worker; a hand publish failed or stopped in
 * its alias loop) and its older sheet was then sent for ever. Checks:
 *   a. BulkPublishController::aliasesBehind(): a group with only older
 *      sheets is behind; one with a sheet since the version's first sheet,
 *      one with no sheet (on demand, as before), one with only deleted
 *      sheets (the loaders leave them out) and one aliasRepublishPlan()
 *      names (a re-pointed alias: 'source') are not; a multi-member group
 *      is judged as a group (mergeAliasSheetTimes()).
 *   b. completionItems() publishes such a group in every language at its
 *      next number (aliasMissingLanguages() gives no run version; the
 *      existing branch), and a 'catch_up_only' entry gets just its
 *      left-behind groups, no other group and no private label item.
 *   c. Holds: aliasCatchUpSplit() holds a group whose code failed in bulk
 *      publish in the last AGE_RETRY_HOURS hours; aliasCatchUp() never
 *      brings a product held after a failed new version, and with another
 *      reason to complete it every group goes (no hold, as before).
 *   d. The run log and the Bulk SDS Publish page: aliasCatchUpReport() /
 *      aliasCatchUpLogLines() ("CODE (product PCODE)", "... and N more",
 *      held, waiting for the phone), the cron prints them, the page shows them.
 *   e. Wiring: both planners (finished goods, resale alias representative),
 *      in the fresh branch after the age check, the hold flags, the result
 *      key, the doc comments no longer say "left to on-demand" alone.
 *   f. Hand publishers (SDS page finished good and resale, SDS Update
 *      Required): one group's failure never stops the others; the warning
 *      text (AliasPublisher::notPublishedWarning(), SDSUpdateController::
 *      aliasWarning()); a successful publish is unchanged. These pages have
 *      no review gate: for a product bulk publish cannot complete
 *      (AliasPublisher::withBulkBlock(), BulkPublishController::
 *      aliasCatchUpBlock(): the upstream mode's blocked list and
 *      'components_waiting', the resale 'cleared' list) the warning never
 *      promises a bulk catch-up, and SDS Update Required lists the product
 *      again (aliasReminder()).
 *   g. Docs: operations.md, the post-update checklist 3.8ae, sds-data-sources.md.
 *
 * Run:
 *   php tests/Services/AliasCatchUpTest.php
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

use SDS\Controllers\BulkPublishController as BP;
use SDS\Controllers\SDSUpdateController;
use SDS\Services\AliasPublisher;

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

/** Body of a function in a source file, from its signature to the next top-level "    }" line. */
function fn_body(string $src, string $signature): string
{
    $at = strpos($src, $signature);
    if ($at === false) {
        return '';
    }
    $end = strpos($src, "\n    }\n", $at);
    return substr($src, $at, $end === false ? null : $end - $at);
}

/** Both present and $first before $then. */
function before(string $hay, string $first, string $then): bool
{
    return str_contains($hay, $first) && str_contains($hay, $then) && strpos($hay, $first) < strpos($hay, $then);
}

$src       = static fn(string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));
$languages = ['en', 'es', 'fr', 'de'];
$since     = '2026-12-22 08:00:00';   // the first sheet of the product's current version (v3)
$older     = '2026-10-19 08:01:00';   // the group's sheets of the product's previous version (v2)
$at        = '2026-12-22 08:05:00';
$all = static function (int $v, string $last) use ($languages): array {
    $out = [];
    foreach ($languages as $l) {
        $out[$l] = ['v' => $v, 'last' => $last];
    }
    return $out;
};

// ---------------------------------------------------------------------
echo "a. Which alias groups the current version left behind\n";
$times = [
    10 => $all(2, $older),                 // ACME-CY1: only the previous version's sheets
    20 => $all(3, $at),                    // BETA: the run gave it v3 in every language
    30 => [],                              // GAMMA: no sheet at all (or only deleted ones: the loaders leave them out)
    40 => ['en' => ['v' => 3, 'last' => $at]] + $all(2, $older),   // DELTA: stopped after English (missing languages, not behind)
];
check(BP::aliasesBehind($times, $since) === [10], 'only the group whose sheets are all older than the current version is behind', BP::aliasesBehind($times, $since));
check(BP::aliasMissingLanguages($times[40], $since, $languages) === ['es', 'fr', 'de'] && BP::aliasesIncomplete([40 => $times[40]], $since, $languages)
    && !BP::aliasesIncomplete([10 => $times[10]], $since, $languages),
    'a group stopped part-way is completed at its run version as before (aliasesIncomplete()); a left-behind one was not (the gap)');
check(BP::aliasesBehind([10 => $all(2, '2026-12-22 07:59:59')], $since) === [10] && BP::aliasesBehind([10 => $all(2, $since)], $since) === [],
    'a sheet published at the version\'s first sheet counts as from the run (>=), a second earlier does not');
check(BP::aliasesBehind([], $since) === [] && BP::aliasesBehind([30 => []], $since) === [], 'no alias group, or a group with no sheet: nothing (on demand, as before)');
// Multi-member group: ACME-CY1-5 (#11) holds the previous version's sheets, ACME-CY1-2G (#12) the new ones.
$byAlias = [11 => $all(2, $older), 12 => $all(3, $at)];
check(BP::aliasesBehind([11 => BP::mergeAliasSheetTimes([11, 12], $byAlias)], $since) === [] && BP::aliasesBehind([11 => $byAlias[11]], $since) === [11],
    'a multi-member group is judged as a group (mergeAliasSheetTimes()): the new sheets under the other member count');
check(BP::aliasesBehind([11 => BP::mergeAliasSheetTimes([11, 12], [11 => $all(2, $older)])], $since) === [11],
    '... and a group whose members only hold older sheets is behind');
// A re-pointed alias: its newest sheets are another product's (not in 'times'), and the plan says 'source'.
$plan = BP::aliasRepublishPlan([['id' => 50, 'customer_code' => 'ZETA-50'], ['id' => 60, 'customer_code' => 'ETA-50']],
    [50 => 500, 60 => 600], [500 => 'public/generated-pdfs/ZETA_v2.pdf', 600 => 'public/generated-pdfs/ETA_v1.pdf'], [500 => 2, 600 => 1], [50 => 2, 60 => 1], [50 => 900, 60 => 600]);
check($plan === [50 => 'source'], 'a re-pointed alias (its newest sheet from another product) is still the plan\'s \'source\'', $plan);
check(BP::aliasesBehind([50 => $all(2, $older), 60 => $all(1, $older)], $since, $plan) === [60],
    'a group the plan names is left out (published again anyway, as \'source\'); the other one is behind');

// ---------------------------------------------------------------------
echo "\nb. completionItems(): every language at the next number; catch_up_only gets just those groups\n";
$runV = 99;
check(BP::aliasMissingLanguages($times[10], $since, $languages, $runV) === [] && $runV === 0,
    'a left-behind group has no run version (0): completionItems() takes the group\'s next number in every language');
$bpc = $src('src/Controllers/BulkPublishController.php');
$ci  = fn_body($bpc, 'private static function completionItems(');
check(str_contains($ci, "if (\$runVersion === 0 || isset(\$republish[\$aliasId])) {\n                \$runVersion = \$next['version'];\n                \$todo       = \$languages;"),
    'completionItems(): no run version -> the group\'s next number (nextWrite(), above every row), every configured language');
check(str_contains($ci, "\$only   = !empty(\$entry['catch_up_only']);") && str_contains($ci, "\$behind[mb_strtoupper((string) \$printed)] = true;")
    && before($ci, "if (\$only && !isset(\$behind[mb_strtoupper((string) \$alias['customer_code'])])) {", '$next = \SDS\Services\AliasPublisher::nextWrite($alias, $db, null, $source);'),
    'a catch_up_only entry: only its left-behind groups (matched by the code their sheet prints), skipped before any query');
check(str_contains($ci, 'if (!$isResale && !$only) {') && before($ci, 'if (!$isResale && !$only) {', '\SDS\Models\PrivateLabelItem::forFinishedGood($srcId, true)'),
    '... and no private label completion for it (its private labels are as they were)');
check(str_contains($ci, "\$rule = (string) (\$firstSheet['change_summary'] ?? '') === self::RULE_CHANGE_SUMMARY;") && str_contains($ci, "\$items[\$i]['hazard_rules'] = true;"),
    'a version a global hazard rule made: the catch-up items carry hazard_rules (its change summary on the alias sheets)');
check(substr_count($ci, '+ $age;') === 3 && str_contains($ci, "'completion'        => true,"), 'the catch-up items are completion items (no new base version), with age_due as before');

// ---------------------------------------------------------------------
echo "\nc. Holds\n";
$codes = [10 => 'ACME-CY1', 60 => 'ETA', 70 => 'beta-4410'];
$fails = ['ACME-CY1' => ['es' => ['failed_at' => '2026-12-22 06:00:00', 'message' => 'PDF generation failed'], 'en' => ['failed_at' => '2026-12-22 05:00:00', 'message' => 'older']],
          'BETA-4410' => ['fr' => ['failed_at' => '2026-12-22 07:00:00', 'message' => 'Section 14 not determined']]];
$split = BP::aliasCatchUpSplit([10, 60, 70], $codes, $fails);
check($split['due'] === ['ETA'] && $split['held'] === [
        ['code' => 'ACME-CY1', 'failed_at' => '2026-12-22 06:00:00', 'reason' => 'PDF generation failed'],
        ['code' => 'beta-4410', 'failed_at' => '2026-12-22 07:00:00', 'reason' => 'Section 14 not determined'],
    ], 'a group whose code failed in the last 24 hours (any language, the newest failure, code case ignored) waits; the others are due', $split);
check(BP::aliasCatchUpSplit([10], $codes, [])['due'] === ['ACME-CY1'] && BP::aliasCatchUpSplit([99], [], [])['due'] === ['#99'], 'no failure: due (an unknown code is named by its id)');
$cu = fn_body($bpc, 'private static function aliasCatchUp(');
check(before($cu, 'if ($other) {', 'if ($sourceHeld) {') && before($cu, 'if ($sourceHeld) {', "\$ctx['failures'] ??= self::recentPublishFailures(")
    && str_contains($cu, "return self::aliasCatchUpSplit(\$ids, \$codes, [])['due'];") && str_contains($cu, "\$ctx['held'][] = \$entry + \$h;"),
    'aliasCatchUp(): with another reason to complete, every group goes (as before); a held product is not brought by it; failures read once, only when a group is behind');
check(str_contains($cu, 'self::AGE_RETRY_HOURS * 3600') && BP::AGE_RETRY_HOURS === 24, 'the hold is the 2-year / rule republish\'s 24 hours');

// ---------------------------------------------------------------------
echo "\nd. Run log and the Bulk SDS Publish page\n";
$fgPlan = ['incomplete' => [
    ['id' => 1, 'product_code' => 'E6391', 'version' => 3, 'missing' => [], 'aliases_behind' => ['ACME-CY1'], 'catch_up_only' => true],
    ['id' => 2, 'product_code' => 'E1325', 'version' => 2, 'missing' => ['fr']],
], 'alias_catch_up_held' => [['id' => 3, 'product_code' => 'E4216', 'code' => 'BETA-4410', 'failed_at' => '2026-12-22 07:00:00', 'reason' => 'Section 14 not determined']]];
$rsPlan = ['incomplete' => [['rm_id' => 9, 'base_code' => 'R1055', 'printed_code' => 'R1055', 'version' => 1, 'missing' => [], 'aliases_behind' => ['ZZ-77', 'ZZ-78'], 'catch_up_only' => true]]];
$rep = BP::aliasCatchUpReport($fgPlan, $rsPlan, null);
check($rep['due'] === [
        ['type' => 'fg', 'id' => 1, 'product' => 'E6391', 'code' => 'ACME-CY1'],
        ['type' => 'resale', 'id' => 9, 'product' => 'R1055', 'code' => 'ZZ-77'],
        ['type' => 'resale', 'id' => 9, 'product' => 'R1055', 'code' => 'ZZ-78'],
    ] && count($rep['held']) === 1 && $rep['held'][0]['code'] === 'BETA-4410' && $rep['held'][0]['product'] === 'E4216' && $rep['phone_waiting'] === false,
    'aliasCatchUpReport(): every left-behind group with its product (finished goods and resale), the held ones', $rep);
$lines = BP::aliasCatchUpLogLines($rep);
check($lines === [
    "Alias SDSs behind their product's current version: 3 (published again at their next number, every language)",
    '  ACME-CY1 (product E6391)',
    '  ZZ-77 (product R1055)',
    '  ZZ-78 (product R1055)',
    "Alias SDSs behind their product's current version, held after a failed publish (retried 24 hours after the failure): 1",
    '  BETA-4410 (product E4216): Section 14 not determined',
], 'aliasCatchUpLogLines(): the run log names the groups and their products', $lines);
check(str_contains(BP::aliasCatchUpLogLines(BP::aliasCatchUpReport($fgPlan, $rsPlan, 'Emergency phone is blank'))[0], '(waiting for the company emergency phone)'),
    'a blank company phone: the groups are reported waiting');
check(BP::aliasCatchUpLogLines(BP::aliasCatchUpReport(['incomplete' => [], 'eligible' => []], [], null)) === [] && BP::aliasCatchUpReport([], [], null)['due'] === [],
    'nothing behind: no line at all');
$many = ['incomplete' => []];
for ($i = 1; $i <= 23; $i++) {
    $many['incomplete'][] = ['id' => $i, 'product_code' => 'E' . $i, 'version' => 1, 'missing' => [], 'aliases_behind' => ['A' . $i], 'catch_up_only' => true];
}
$ml = BP::aliasCatchUpLogLines(BP::aliasCatchUpReport($many, [], null));
check(count($ml) === 22 && $ml[21] === '  ... and 3 more', 'at most ' . BP::RULE_LOG_LIST . ' lines of the list, then "... and N more"', $ml);
$cron = $src('cron/bulk-publish.php');
check(before($cron, 'BulkPublishController::hazardRuleLogLines(', 'BulkPublishController::aliasCatchUpLogLines(') && before($cron, 'aliasCatchUpLogLines(', '$stats = [')
    && str_contains($cron, 'BulkPublishController::aliasCatchUpReport($eligibility, $resaleEligibility, $phoneError)'),
    'cron: the catch-up lines after the rule lines, before $stats (log only)');
check(str_contains($cron, "\$completingFgs    = count(array_filter(\$incompleteFgs, static fn (array \$e): bool => empty(\$e['catch_up_only'])));")
    && str_contains($cron, '"  Missing languages to complete: " . $completingFgs'), 'cron: "Missing languages to complete" does not count a product only a left-behind alias brought');
$pg = fn_body($bpc, 'public function page(');
check(str_contains($pg, '$aliasCatchUp = self::aliasCatchUpReport($eligibility, $resaleEligibility, $companyPhoneError);') && str_contains($pg, "'aliasCatchUp'        => \$aliasCatchUp,"),
    'page: the report reaches the view');
$view = $src('src/Views/admin/bulk-publish.php');
check(str_contains($view, "Alias SDSs behind their product's current version (<?= !empty(\$aliasCatchUp['phone_waiting'])")
    && str_contains($view, "held after a failed publish (tried again after <?= (int) \\SDS\\Controllers\\BulkPublishController::AGE_RETRY_HOURS ?> hours)")
    && str_contains($view, '<tr><th>Alias SDS</th><th>Product</th><th>Note</th></tr>') && str_contains($view, 'An alias SDS older than its product\'s current SDS'),
    'page: the summary rows, the list (alias SDS, product, note) and the sentence under the rules');

// ---------------------------------------------------------------------
echo "\ne. Planner wiring\n";
$fgP = fn_body($bpc, 'public static function computeEligibleFinishedGoods(');
$rsP = fn_body($bpc, 'public static function computeEligibleResaleItems(');
foreach (['finished goods' => $fgP, 'resale' => $rsP] as $what => $body) {
    check(before($body, "if (self::isAgeDue(\$lastPub, \$ageCtx['cutoff'])) {", '$gap = self::missingLanguages(') && before($body, '$gap = self::missingLanguages(', 'self::aliasCatchUp($db, $catchUp, $aliasData, $code, $lastPub, $other, $held, $entry)')
        && str_contains($body, "if (\$gap === null && (\$other || \$behind !== [])) {") && str_contains($body, "\$entry += ['aliases_behind' => \$behind] + (\$other ? [] : ['catch_up_only' => true]);")
        && str_contains($body, "\$incomplete[] = \$entry + \$gap + ['since' => \$lastPub];") && str_contains($body, "'alias_catch_up_held' => \$catchUp['held']"),
        "{$what}: in the fresh branch after the age check, the left-behind groups make it incomplete (catch_up_only when nothing else does); held groups listed");
}
check(str_contains($fgP, "\$held = true;\n") && str_contains($fgP, "\$held = \$held || \$hold === 'retry';") && str_contains($rsP, "\$held = \$held || \$hold === 'retry';"),
    'a product held after a failed new version (rule retry, SDS Wording retry, 2-year retry) is not brought by its aliases alone');
check(str_contains($rsP, "\$behind = \$entry['alias_representative'] ? self::aliasCatchUp(") && str_contains($fgP, "continue;   // TSCA hold mode: 'incomplete' is not used")
    && before($fgP, "continue;   // TSCA hold mode: 'incomplete' is not used", 'self::aliasCatchUp('),
    'resale: only the alias representative carries the alias sheets; finished goods: never in the upstream mode (send holds, TSCA)');
check(before($fgP, '$ruleEntries[] = $entry + $ruleInfo;', 'self::aliasCatchUp(') && before($fgP, "\$eligible[] = \$entry + ['age_due' => true] + \$ageInfo;", 'self::aliasCatchUp('),
    'rule-driven and 2-year products leave before it (their new version publishes every alias group; a capped rule product waits, as before)');
$sd = fn_body($bpc, 'private static function aliasSheetData(');
check(str_contains($sd, "\$codes[\$base][(int) \$rep['id']] = (string) \$rep['customer_code'];") && str_contains($sd, "return ['times' => \$out, 'codes' => \$codes, 'republish' =>")
    && str_contains($sd, "AND status = 'published' AND is_deleted = 0") && str_contains($sd, 'AliasPublisher::fromSource($r, $srcOf[$aid] ?? null)'),
    'aliasSheetData(): the printed code per group; only published, not deleted sheets of the product the group resolves to now');
check(str_contains($fgP, "['times' => [], 'codes' => [], 'republish' => []]"), 'upstream mode: no alias data at all, as before');
$inc = fn_body($bpc, 'public static function aliasesIncomplete(');
$docAt = strpos($bpc, '* True when one of a source\'s aliases got a sheet');
$doc = $docAt === false ? '' : substr($bpc, $docAt, (int) strpos($bpc, 'public static function aliasesIncomplete(') - $docAt);
check(str_contains($doc, 'aliasesBehind(), owner 2026-12-22') && str_contains($doc, 'one with no sheet at all (added later) is left to on-demand alias'),
    'the doc comment: a group with older sheets is caught up; one with no sheet at all stays on demand');

// ---------------------------------------------------------------------
echo "\nf. Hand publishers: the failure is collected and named\n";
$g = static fn(string $code, array $langs, bool $bulk): array => ['code' => $code, 'languages' => $langs, 'bulk' => $bulk];
check(AliasPublisher::notPublishedWarning([$g('ACME-CY1', ['es', 'fr'], true), $g('BETA-4410', ['en', 'es', 'fr', 'de'], true)], $languages)
    === 'These alias SDSs were not published and the next bulk publish will publish them: ACME-CY1 (Spanish, French), BETA-4410 (all languages).',
    'the warning: the codes, their languages by name (every language = "all languages")');
check(AliasPublisher::notPublishedWarning([$g('GAMMA-1', ['de', 'en', 'es', 'fr'], false), $g('ACME-CY1', ['fr', 'es'], true)], $languages)
    === 'These alias SDSs were not published and the next bulk publish will publish them: ACME-CY1 (Spanish, French). These alias SDSs were not published and will be published when they are first sent: GAMMA-1.',
    'a group never published from the product: published when first sent (bulk publish leaves it on demand); languages in the configured order');
check(AliasPublisher::notPublishedWarning([], $languages) === null && AliasPublisher::notPublishedWarning([$g('X', ['pt'], true)], $languages) === 'These alias SDSs were not published and the next bulk publish will publish them: X (all languages).',
    'nothing failed: no warning; an unknown language reads "all languages"');
check(AliasPublisher::notPublishedWarning([$g('X', ['de'], true)], ['en', 'de', 'it']) === 'These alias SDSs were not published and the next bulk publish will publish them: X (German).'
    && AliasPublisher::notPublishedWarning([$g('X', ['it'], true)], ['en', 'de', 'it']) === 'These alias SDSs were not published and the next bulk publish will publish them: X (IT).',
    'other configured languages: by name, else the code in capitals');
$upd = SDSUpdateController::aliasWarning([$g('ACME-CY1', ['es'], true)], [], $languages);
check($upd === 'These alias SDSs were not published and the next bulk publish will publish them: ACME-CY1 (Spanish). Their products were still marked done here: their base SDS is published.',
    'SDS Update Required: the same warning, and that the queue rows were completed', $upd);
check(SDSUpdateController::aliasWarning([], [], $languages) === null
    && SDSUpdateController::aliasWarning([], ['E6391: Lost connection'], $languages) === 'Alias SDSs were not published for E6391: Lost connection. Republish the product to write them. Their products were still marked done here: their base SDS is published.',
    'SDS Update Required: nothing failed, no warning; aliases that could not be read at all are named by product');
$aps = $src('src/Services/AliasPublisher.php');
$ug  = fn_body($aps, 'public static function unwrittenGroup(');
check(str_contains($ug, '$bulk = $wroteSome;') && str_contains($ug, "AND status = 'published' AND is_deleted = 0 AND {\$srcSql}") && str_contains($ug, 'catch (\Throwable $e) {')
    && str_contains($ug, "\$code = isset(\$alias['member_code']) ? (string) \$alias['customer_code'] : self::printedCode(\$alias);")
    && str_contains($ug, "return ['code' => \$code, 'languages' => array_values(array_map('strval', \$missing)), 'bulk' => \$bulk];"),
    'unwrittenGroup(): "bulk" when some languages were written, or the group has a published sheet of this product (the catch-up finds it); never throws');
$sc = $src('src/Controllers/SDSController.php');
foreach (['publishAliases' => "['fg' => (int) \$fg['id'], 'rm' => null]", 'publishResaleAliases' => "['fg' => null, 'rm' => \$rmId]"] as $fn => $source) {
    $body = fn_body($sc, 'private function ' . $fn . '(');
    check(str_contains($body, '?array &$failed = null') && (str_contains($body, '$failed = [];') || str_contains($body, '$failed  = [];')), "SDS page {$fn}(): collects the failures for its caller");
    check(before($body, 'try {', '\SDS\Services\AliasPublisher::nextWrite($alias, $db);') && str_contains($body, '} catch (\Throwable $e) {')
        && before($body, "\$written[\$lang] = true;", "\$db->insert('sds_generation_trace', [") && str_contains($body, 'self::unlinkUnwrittenPdfs($pdfResults, $written);')
        && str_contains($body, '$missing = array_values(array_diff(array_keys($langData), array_keys($written)));')
        && str_contains($body, '\SDS\Services\AliasPublisher::unwrittenGroup($alias, $missing, $written !== [], $next[\'ids\'] ?? null, $db, ' . $source . ');'),
        "SDS page {$fn}(): each group in its own try (one group's error never stops the others); the languages not written are collected; its unwritten PDFs removed");
    check(str_contains($body, "continue;   // not written: in \$failed below") && str_contains($body, '$count++;'), "SDS page {$fn}(): a language whose PDF failed is skipped as before, and counted as not written");
}
$pub = fn_body($sc, 'public function publish(string $finished_good_id');
check(str_contains($pub, '$this->publishAliases(') && str_contains($pub, '$aliasWarning = \SDS\Services\AliasPublisher::notPublishedWarning($aliasFailed, $languages);')
    && before($pub, "\$_SESSION['_flash']['warning'] = 'Private label SDS not regenerated: ' . \$plEx->getMessage();", "' ' . \$aliasWarning);")
    && before($pub, "' ' . \$aliasWarning);", "\$_SESSION['_flash']['success'] = \$msg;") && str_contains($pub, "\$aliasWarning = 'Alias SDSs were not published: ' . rtrim(\$aliasEx->getMessage(), '. ')"),
    'SDS page publish(): the warning is appended after the private label warning (never overwritten); the success message stays; an alias error is never "Publish failed"');
$pr = fn_body($sc, 'public function publishResale(');
check(str_contains($pr, '$aliasWarning = \SDS\Services\AliasPublisher::notPublishedWarning($aliasFailed, $languages);') && str_contains($pr, "' ' . \$aliasWarning);"),
    'SDS page publishResale(): the same warning');
check(!str_contains($sc, 'customer_code_base') && substr_count($sc, 'GlobalHazardRuleState::recordPublish(') === 1, 'SDSController: no customer_code_base (migration 074 guard), recordPublish once');
$suc = $src('src/Controllers/SDSUpdateController.php');
$pa  = fn_body($suc, 'private function publishAliasSDSs(');
check(str_contains($pa, '?array &$failed = null') && before($pa, 'try {', '$next        = \SDS\Services\AliasPublisher::nextWrite($alias, $db);') && str_contains($pa, '} catch (\Throwable $e) {')
    && str_contains($pa, "\$written[\$lang] = true;") && str_contains($pa, "AliasPublisher::unwrittenGroup(\$alias, \$missing, \$written !== [], \$next['ids'] ?? null, \$db, ['fg' => (int) \$fg['id'], 'rm' => null]);"),
    'SDS Update Required publishAliasSDSs(): each group in its own try; the languages not written collected');
$rp = fn_body($suc, 'public function republish(');
check(before($rp, '$this->publishAliasSDSs($fg, $langData, $now, $db, $userId, $aliasFailedOne);', "UPDATE sds_update_queue SET status = 'completed'")
    && str_contains($rp, '$aliasWarning = self::aliasWarning($aliasFailed, $aliasErrors, $languages, $relisted);') && str_contains($rp, "\$warnings[] = 'Private label SDS not regenerated: ' . implode('; ', \$plWarnings);")
    && str_contains($rp, "\$_SESSION['_flash']['warning'] = implode(' ', \$warnings);"),
    'SDS Update Required republish(): the queue row is still completed (the base is published, the catch-up publishes the alias); private label and alias warnings both shown');

// A product bulk publish cannot complete (owner, 2026-12-22): these pages have no review gate.
echo "\nf2. Hand publish of a product bulk publish cannot complete\n";
$why = BP::ALIAS_CATCH_UP_BLOCK_FG;
$gb  = static fn(string $code, array $langs, string $reason): array => ['code' => $code, 'languages' => $langs, 'bulk' => true, 'blocked' => $reason];
check(AliasPublisher::notPublishedWarning([$g('ACME-CY1', ['es'], true), $gb('DELTA-1', $languages, $why), $g('GAMMA-1', ['en'], false)], $languages)
    === 'These alias SDSs were not published and the next bulk publish will publish them: ACME-CY1 (Spanish).'
        . ' These alias SDSs were not published and bulk publish cannot publish them yet (a raw material in its formula is not reviewed, or a finished good in its formula has no published SDS):'
        . ' DELTA-1 (all languages). Publish the product again once that is fixed.'
        . ' These alias SDSs were not published and will be published when they are first sent: GAMMA-1.',
    'blocked: never "the next bulk publish will publish them"; the reason and what to do');
check(AliasPublisher::notPublishedWarning([$gb('DELTA-1', ['fr'], ''), $gb('DELTA-2', $languages, '')], $languages)
    === 'These alias SDSs were not published: DELTA-1 (French), DELTA-2 (all languages). Publish the product again to write them.',
    'not known whether bulk publish may complete it: publish the product again');
check(AliasPublisher::notPublishedWarning([$gb('DELTA-1', ['fr'], $why), $gb('R-1', ['de'], BP::ALIAS_CATCH_UP_BLOCK_RESALE)], $languages)
    === 'These alias SDSs were not published and bulk publish cannot publish them yet (' . $why . '): DELTA-1 (French). Publish the product again once that is fixed.'
        . ' These alias SDSs were not published and bulk publish cannot publish them yet (a raw material is not reviewed, or it has no composition): R-1 (German). Publish the product again once that is fixed.',
    'one sentence per reason (SDS Update Required collects several products)');

// withBulkBlock() / aliasCatchUpBlock() without a database: a stand-in whose fetch() finds no active product with a current formula.
$fake = static fn (?array $row): \SDS\Core\Database => new class ($row) extends \SDS\Core\Database {
    public int $calls = 0;
    public function __construct(private ?array $row)
    {
    }
    public function fetch(string $sql, array $params = []): ?array
    {
        $this->calls++;
        return $this->row;
    }
};
$db0 = $fake(null);
check(BP::aliasCatchUpBlock($db0, ['fg' => 5, 'rm' => null]) === 'it is inactive or has no current formula' && $db0->calls === 1,
    'aliasCatchUpBlock(): a finished good that is inactive or has no current formula is never completed by bulk publish');
$db0 = $fake(null);
$only = [$g('GAMMA-1', ['en'], false)];
check(AliasPublisher::withBulkBlock($only, $db0, ['fg' => 5, 'rm' => null]) === $only && $db0->calls === 0, 'withBulkBlock(): no "bulk" group: nothing asked');
check(AliasPublisher::withBulkBlock([$g('ACME-CY1', ['es'], true), $only[0]], $db0, ['fg' => 5, 'rm' => null])
    === [$gb('ACME-CY1', ['es'], 'it is inactive or has no current formula'), $only[0]],
    'withBulkBlock(): the "bulk" groups of a product bulk publish cannot complete carry the reason; the others are unchanged');
$noDb   = (new ReflectionClass(\SDS\Core\Database::class))->newInstanceWithoutConstructor();   // every query fails
$logWas = ini_set('error_log', (string) tempnam(sys_get_temp_dir(), 'acu'));
check(AliasPublisher::withBulkBlock([$g('ACME-CY1', ['es'], true)], $noDb, ['fg' => 5, 'rm' => null]) === [$gb('ACME-CY1', ['es'], '')],
    'withBulkBlock(): the check fails: "not known" (publish the product again), never thrown');
ini_set('error_log', (string) $logWas);
// The lists are read once per request ($cache); an error leaves them unread.
$c = ['fg' => [5 => true], 'resale' => [9 => true]];
check(BP::aliasCatchUpBlock($fake(['id' => 5]), ['fg' => 5, 'rm' => null], $c) === BP::ALIAS_CATCH_UP_BLOCK_FG && BP::aliasCatchUpBlock($fake(['id' => 6]), ['fg' => 6, 'rm' => null], $c) === null
    && BP::aliasCatchUpBlock($fake(null), ['fg' => null, 'rm' => 9], $c) === null && BP::aliasCatchUpBlock($fake(null), ['fg' => null, 'rm' => 8], $c) === BP::ALIAS_CATCH_UP_BLOCK_RESALE,
    'aliasCatchUpBlock(): with the lists already read, no planner run: blocked or not by them');
$c2 = null;
try {
    BP::aliasCatchUpBlock($fake(['id' => 5]), ['fg' => 5, 'rm' => null], $c2);   // the planner cannot read the stand-in
    check(false, 'aliasCatchUpBlock(): a planner error is thrown (withBulkBlock() catches it)');
} catch (\Throwable $e) {
    check(is_array($c2) && !isset($c2['fg']), 'aliasCatchUpBlock(): a planner error leaves the list unread (never an empty "nothing blocked" list)', $c2);
}
$cb = fn_body($bpc, 'public static function aliasCatchUpBlock(');
check(str_contains($cb, "\$plan = self::computeEligibleFinishedGoods(\$db, true);") && str_contains($cb, "array_merge(\$plan['blocked'], \$plan['components_waiting'] ?? [])")
    && str_contains($cb, "self::computeEligibleResaleItems(\$db, true)['cleared']") && str_contains($cb, 'WHERE fg.id = ? AND fg.is_active = 1'),
    'aliasCatchUpBlock(): the upstream mode\'s blocked list (as the send holds) and its components_waiting (Rule 3), the resale cleared list');
check(before($fgP, "\$freshUpstream[] = \$entry;\n", "continue;   // TSCA hold mode: 'incomplete' is not used")
    && str_contains($fgP, "array_filter(\$freshUpstream, static fn (array \$e): bool => !\$componentsReady(\$e))")
    && str_contains($fgP, "\$incomplete  = array_values(array_filter(\$incomplete, \$componentsReady));")
    && str_contains($fgP, "['upstream_rms' => \$upstreamByFg, 'components_waiting' => \$componentsWaiting]"),
    'upstream mode: components_waiting = the fresh products the full mode\'s Rule 3 keeps out of incomplete (same check)');
foreach (['publish(string $finished_good_id' => "['fg' => (int) \$fg['id'], 'rm' => null]", 'publishResale(' => "['fg' => null, 'rm' => \$rmId]"] as $fn => $source) {
    $body = fn_body($sc, 'public function ' . $fn);
    check(before($body, '$aliasFailed  = \SDS\Services\AliasPublisher::withBulkBlock($aliasFailed, $db, ' . $source . ');', '$aliasWarning = \SDS\Services\AliasPublisher::notPublishedWarning($aliasFailed, $languages);'),
        "SDS page {$fn}): withBulkBlock() before the warning");
}
check(before($rp, '$this->publishAliasSDSs($fg, $langData, $now, $db, $userId, $aliasFailedOne);', "\$aliasFailedOne = \\SDS\\Services\\AliasPublisher::withBulkBlock(\$aliasFailedOne, \$db, ['fg' => \$fgId, 'rm' => null], \$blockCache);")
    && before($rp, '$blockCache  = null;', 'foreach ($fgIds as $fgId) {')
    && before($rp, 'AliasPublisher::withBulkBlock($aliasFailedOne', 'array_push($aliasFailed, ...$aliasFailedOne);')
    && before($rp, "UPDATE sds_update_queue SET status = 'completed'", '$reminder = self::aliasReminder($aliasFailedOne, $aliasErrorOne, $languages);')
    && str_contains($rp, "'reason'           => mb_substr(\$reminder, 0, 500),") && str_contains($rp, "\$relisted[] = (string) \$fg['product_code'];")
    && before($rp, '$reminder = self::aliasReminder(', '} catch (\Throwable $qEx) {'),
    'SDS Update Required republish(): withBulkBlock() per product; after the rows are completed, a reminder row for alias SDSs nothing else publishes (its own failure never fails the product)');
check(SDSUpdateController::aliasReminder([$g('ACME-CY1', ['es'], true), $g('GAMMA-1', ['en'], false)], null, $languages) === null,
    'aliasReminder(): bulk publish catches the groups up, or they are published when first sent: not listed again');
check(SDSUpdateController::aliasReminder([$gb('DELTA-1', $languages, $why), $g('GAMMA-1', ['en'], false)], null, $languages)
    === 'These alias SDSs were not published and bulk publish cannot publish them yet (' . $why . '): DELTA-1 (all languages). Publish the product again once that is fixed.',
    'aliasReminder(): a group bulk publish cannot catch up yet: listed again, with the reason (not a global hazard rule row: index() never completes it)');
check(SDSUpdateController::aliasReminder([], 'Lost connection.', $languages) === 'Alias SDSs were not published: Lost connection. Republish the product to write them.'
    && !str_starts_with((string) SDSUpdateController::aliasReminder([$gb('D', ['en'], '')], null, $languages), \SDS\Services\GlobalHazardRuleStaleness::QUEUE_REASON_PREFIX),
    'aliasReminder(): aliases not read at all: listed again');
$updB = SDSUpdateController::aliasWarning([$gb('DELTA-1', $languages, $why)], [], $languages, ['E6391']);
check($updB === 'These alias SDSs were not published and bulk publish cannot publish them yet (' . $why . '): DELTA-1 (all languages). Publish the product again once that is fixed.'
    . ' Their base SDS is published. Listed here again until their alias SDSs are published: E6391.',
    'SDS Update Required: the products listed again are named (not "marked done")', $updB);

// ---------------------------------------------------------------------
echo "\ng. Docs\n";
$ops = (string) preg_replace('/\s+/', ' ', $src('docs/operations.md'));
check(str_contains($ops, "Alias SDSs behind their product's current version") && str_contains($ops, 'These alias SDSs were not published and the next bulk publish will publish them'),
    'operations.md: the catch-up and the hand publish warning');
check(str_contains($ops, 'These alias SDSs were not published and bulk publish cannot publish them yet') && str_contains($ops, 'BulkPublishController::aliasCatchUpBlock()')
    && str_contains($ops, 'Listed here again until their alias SDSs are published'),
    'operations.md: a product bulk publish cannot complete yet: the warning, and SDS Update Required lists it again');
$chk = $src('docs/post-update-checklist.md');
check(before($chk, '### 3.8ad ', '### 3.8ae Alias SDSs behind their product (2026-12-22, no migration)') && before($chk, '### 3.8ae ', '### 3.9 Finish'), 'checklist: 3.8ae between 3.8ad and 3.9');
$sec = (string) preg_replace('/\s+/', ' ', substr($chk, (int) strpos($chk, '### 3.8ae '), (int) strpos($chk, '### 3.9 Finish') - (int) strpos($chk, '### 3.8ae ')));
foreach (['Do this after 3.8ad and before 3.9.' => 'its place', "Alias SDSs behind their product's current version" => 'the run log line', 'AliasCatchUpTest.php' => 'this test',
          'GlobalHazardRulePreviewAliasesTest.php' => 'the preview test', 'GlobalHazardRulesLiveTest.php' => 'the live test',
          'The first bulk run after the update' => 'the first run catch-up',
          'SDS Update Required lists that product again with that reason' => 'a product bulk publish cannot publish yet'] as $needle => $what) {
    check(str_contains($sec, $needle), "checklist 3.8ae: {$what}");
}
$dsrc = $src('docs/sds-data-sources.md');
check(!str_contains($dsrc, 'skip a failed language silently') && str_contains($dsrc, 'These alias SDSs were not published'), 'sds-data-sources.md: the PDF render failure row says what happens now');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
