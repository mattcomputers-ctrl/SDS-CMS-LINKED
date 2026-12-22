#!/usr/bin/env php
<?php
/**
 * backfill-global-hazard-rule-state.php — global hazard rules (2026-12-22,
 * migration 078): record what every published finished good's CURRENT SDS
 * was generated with (global_hazard_rule_state: its H codes before any rule
 * and the rule outcome), read from the published sheets.
 *
 * Bulk SDS Publish compares that record with the rules as they are now and
 * republishes only the products whose hazards a rule changes. Every publish
 * writes the record; this reads it back for sheets published before the
 * feature (their Section 2 codes, exact while no rule existed) or whose
 * record is missing. A sheet that cannot tell (no stored snapshot, no
 * Section 2) is marked "could not be read" once: it is never checked
 * against the rules until it is republished. Bulk publish reads up to 300
 * missing ones per run by itself, so this only makes that immediate.
 *
 * update.sh runs it after the migrations (Step 8d). Safe to run again: a
 * product already recorded for its current version is not read. It then
 * prints every active rule that cannot run: finished-good SDS generation is
 * stopped until such a rule is fixed or deactivated.
 *
 * Usage (from /var/www/sds-system):
 *   sudo -u www-data php scripts/backfill-global-hazard-rule-state.php             # read and record
 *   sudo -u www-data php scripts/backfill-global-hazard-rule-state.php --dry-run   # only count
 *   sudo -u www-data php scripts/backfill-global-hazard-rule-state.php --limit=500 # at most 500 products
 *
 * Exit code: 0 = done (also when migration 078 is not applied), 1 = the
 * sheets could not be read or the records not written, 2 = unknown option.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\GlobalHazardRuleStaleness;
use SDS\Services\GlobalHazardRuleState;
use SDS\Services\GlobalHazardRuleStore;

$args    = array_slice($argv ?? [], 1);
$limit   = null;
$unknown = [];
foreach ($args as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
        $limit = (int) $m[1];
    } elseif (!in_array($arg, ['--dry-run', '--help', '-h'], true)) {
        $unknown[] = $arg;
    }
}
if ($unknown !== [] || in_array('--help', $args, true) || in_array('-h', $args, true)) {
    foreach ($unknown as $arg) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
    }
    $doc = (string) file_get_contents(__FILE__);
    if (preg_match('#/\*\*(.*?)\*/#s', $doc, $m)) {
        echo preg_replace('/^\s*\* ?/m', '', trim($m[1])) . "\n";
    }
    exit($unknown !== [] ? 2 : 0);
}
$dryRun = in_array('--dry-run', $args, true);

try {
    new App();
    $db = Database::getInstance();
    if (!GlobalHazardRuleStore::available($db)) {
        echo "Global hazard rules: migration 078 not applied; nothing to record.\n";
        exit(0);
    }
    $languages = (array) App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
    $candidates = [];
    foreach ($db->fetchAll(
        "SELECT DISTINCT fg.id FROM finished_goods fg
         INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
         WHERE fg.is_active = 1"
    ) as $r) {
        $candidates[(int) $r['id']] = true;
    }
    $current = array_intersect_key(GlobalHazardRuleState::currentBaseVersions($db, $languages), $candidates);
    $need    = GlobalHazardRuleStaleness::needList(GlobalHazardRuleState::loadAll($db), $current);
    $already = count($current) - count($need);
    $never   = count($candidates) - count($current);
    $todo    = $limit === null ? count($need) : min($limit, count($need));

    if ($dryRun) {
        echo "Dry run (nothing is written).\n"
            . 'Would read ' . $todo . ' products from their published sheets (' . $already . ' already recorded, ' . $never . " never published).\n";
    } else {
        $res = GlobalHazardRuleState::refreshFromSnapshots($db, $need, $todo);
        $unreadable = 0;
        $state = GlobalHazardRuleState::loadAll($db);
        foreach ($current as $fgId => $v) {
            $s = $state[$fgId] ?? null;
            if ($s !== null && $s['version'] === $v && $s['pre_codes'] === null) {
                $unreadable++;
            }
        }
        echo 'Recorded ' . $res['recorded'] . ' products from their published sheets (' . $already . ' already recorded, '
            . $never . ' never published, ' . $unreadable . " could not be read).\n";
        $left = count($need) - $res['read'];
        if ($left > 0) {
            echo '  ' . $left . " more not read yet: run the script again (bulk publish also reads them, " . GlobalHazardRuleStaleness::REFRESH_PER_RUN . " per run).\n";
        }
    }

    foreach (GlobalHazardRuleStore::activeProblems($db) as $p) {
        echo 'WARNING: ' . $p['message'] . " Finished-good SDS generation is stopped until it is fixed or deactivated.\n";
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Global hazard rule state not recorded: ' . $e->getMessage() . "\n");
    exit(1);
}
exit(0);
