#!/usr/bin/env php
<?php
/**
 * Cron / CLI: keep the Prop 65 Lookup cache warm (migration 073, 2026-12-16).
 *
 * The Prop 65 Lookup page and the Prop 65 shipping report run every item
 * whose raw materials list a Prop 65 chemical through the SDS rules
 * (SDSGenerator::computeBase). A result is stored with a signature of every
 * input and computed again as soon as any input changes, so the page is
 * always right; this script does that work ahead of time so the page is
 * fast. Hourly, after the CMS sync (:07):
 *   40 * * * * cd /path/to/sds-system && /usr/bin/php cron/prop65-lookup-warm.php >> storage/logs/prop65-lookup-warm.log 2>&1
 *
 *   --stats            count items and stale results; compute nothing
 *   --force            empty the cache and compute everything again
 *   --ignore-blackout  run inside a cron blackout window (the cache is kept;
 *                      update.sh's post-deploy warm-up uses it)
 *   --limit=N          stop after N computations (testing)
 *
 * Quiet when nothing was stale. One run at a time (lock file); respects the
 * cron blackout windows unless run with --ignore-blackout or --force.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/cron-helpers.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\Prop65TraceService;

$args  = $argv ?? [];
$stats = in_array('--stats', $args, true);
$force = in_array('--force', $args, true);
// Skips only the blackout check (update.sh's warm-up after a deploy, which
// makes every stored result stale, must not wait for the next :40 outside
// the window). Unlike --force it keeps the cache: stale entries only.
$ignoreBlackout = in_array('--ignore-blackout', $args, true);
$limit = null;
foreach ($args as $a) {
    if (preg_match('/^--limit=(\d+)$/', $a, $m)) {
        $limit = (int) $m[1];
    }
}
$stamp = static fn (): string => '[' . date('Y-m-d H:i:s') . ']';

try {
    new App();
    $db = Database::getInstance();

    if (!$force && !$stats && !$ignoreBlackout && cron_in_blackout($db)) {
        exit(0);
    }

    @set_time_limit(0);
    Prop65TraceService::ensureMemory();
    $svc = new Prop65TraceService($db);

    // Without the table nothing computed is kept: computing every item each hour would be
    // wasted work that looks like a warm-up in the log (verifier, 2026-12-16).
    if (!$svc->cacheAvailable()) {
        fwrite(STDERR, $stamp() . " The Prop 65 Lookup result cache (migration 073) is missing: run update.sh. Nothing computed.\n");
        exit(1);
    }

    // --stats computes and writes nothing, so it needs no lock: it answers
    // while a warm-up runs (the post-deploy one takes minutes).
    if ($stats) {
        $sources = [];
        foreach ($svc->items() as $item) {
            $sources[$item['source']] = true;
        }
        $t0 = microtime(true);
        $st = $svc->cacheStatus(array_keys($sources));   // computes nothing
        echo $stamp() . ' Items: ' . count($svc->items()) . ', chemistry sources: ' . count($sources)
            . ', with a Prop 65 listing: ' . ($st['fresh'] + $st['stale']) . ', fresh in the cache: ' . $st['fresh']
            . ', stale or missing: ' . $st['stale'] . sprintf(' (%.1f s)', microtime(true) - $t0) . "\n";
        exit(0);
    }

    $lockPath = App::basePath() . '/storage/cache/prop65-lookup-warm.lock';
    $lock     = @fopen($lockPath, 'c');
    if ($lock === false) {
        // Not "another run": the lock file cannot be opened (e.g. left owned by root after a
        // plain `sudo php ...`), so no hourly run would ever warm the cache (verifier, 2026-12-16).
        fwrite(STDERR, $stamp() . " Cannot open the lock file {$lockPath}: check its owner (it must be writable by www-data, e.g. sudo chown www-data:www-data {$lockPath}).\n");
        exit(1);
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        echo $stamp() . " Another warm-up is running; skipped.\n";
        exit(0);
    }

    $r = $svc->warm($force, null, $limit);
    if ($r['computed'] > 0 || $r['deleted'] > 0 || $r['errors'] !== [] || $force) {
        echo $stamp() . " Prop 65 Lookup cache: {$r['sources']} item(s) with a Prop 65 listing, {$r['cached']} fresh, "
            . "{$r['computed']} computed, {$r['deleted']} old entries removed, {$r['seconds']} s.\n";
        foreach ($r['errors'] as $err) {
            echo $stamp() . '   could not be evaluated: ' . $err . "\n";
        }
    }
} catch (\Throwable $e) {
    echo $stamp() . ' Prop 65 Lookup warm-up failed: ' . $e->getMessage() . "\n";
    exit(1);
}
