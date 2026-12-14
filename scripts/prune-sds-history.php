#!/usr/bin/env php
<?php
/**
 * prune-sds-history.php — prune the generation history of superseded SDS
 * versions (owner, 2026-12-14). See SDS\Services\HistoryPruner.
 *
 * Keeps every SDS version row and every PDF file. For versions published
 * more than --keep-days ago that are not among the newest --keep-versions
 * of their sheet, it clears the stored snapshot (sds_versions.snapshot_json)
 * and deletes the hazard decision trace (sds_generation_trace).
 *
 * Usage (from /var/www/sds-system):
 *   sudo -u www-data php scripts/prune-sds-history.php              # dry run: counts only
 *   sudo -u www-data php scripts/prune-sds-history.php --apply      # prune
 *   sudo -u www-data php scripts/prune-sds-history.php --optimize   # shrink the database files
 *
 * Options:
 *   --keep-days=N       keep everything published in the last N days (default 90, minimum 7)
 *   --keep-versions=N   keep the newest N versions of every sheet, any age (default 2)
 *   --only=snapshots    prune only snapshots; --only=traces: only traces
 *   --optimize          rebuild sds_versions and sds_generation_trace so the
 *                       freed space goes back to the disk (online; run it
 *                       after --apply, outside a bulk publish)
 *   --force             --optimize even when the free-space check fails
 */

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\BulkPublishQueue;
use SDS\Services\HistoryPruner as P;

$o = P::parseOptions($argv);
if ($o['help'] || $o['errors'] !== []) {
    foreach ($o['errors'] as $err) {
        fwrite(STDERR, $err . "\n");
    }
    $doc = file_get_contents(__FILE__);
    if (preg_match('#/\*\*(.*?)\*/#s', (string) $doc, $m)) {
        echo preg_replace('/^\s*\* ?/m', '', trim($m[1])) . "\n";
    }
    exit($o['errors'] !== [] ? 2 : 0);
}

try {
    new App();
    $db = Database::getInstance();
} catch (\Throwable $e) {
    fwrite(STDERR, "Bootstrap failed: " . $e->getMessage() . "\n");
    exit(1);
}

$lock = $db->fetch("SELECT GET_LOCK('sds_history_prune', 0) AS g");
if ((int) ($lock['g'] ?? 0) !== 1) {
    fwrite(STDERR, "Another prune-sds-history run is in progress.\n");
    exit(1);
}

$out = static function (string $line): void {
    echo $line . "\n";
};
$what = $o['what'];
$mode = $o['apply'] ? 'APPLY' : ($o['optimize'] ? 'OPTIMIZE ONLY' : 'DRY RUN (nothing is changed; add --apply to prune)');

echo "=============================================================\n";
echo "  SDS history pruning: {$mode}\n";
echo "=============================================================\n";
echo "Keeps: every version row and PDF; snapshots and traces of anything published\n";
echo "       in the last {$o['keep_days']} days and of the newest {$o['keep_versions']} version(s) of every sheet.\n";
echo "Prunes: " . ($what === 'both' ? 'snapshots and traces' : $what) . " of the other (superseded) versions.\n\n";

$before = P::tableSizes($db);
foreach (['sds_versions', 'sds_generation_trace'] as $t) {
    if (isset($before[$t])) {
        printf("  %-22s %10s on disk, about %s rows\n", $t, P::human($before[$t]['bytes']), number_format($before[$t]['rows']));
    }
}
$snapTotal  = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE snapshot_json IS NOT NULL")['n'] ?? 0);
$traceTotal = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_generation_trace")['n'] ?? 0);
$avgSnap  = P::averageSize($db, 'snapshot');
$avgTrace = P::averageSize($db, 'trace');
printf("  %s snapshots stored (about %s each), %s traces (about %s each)\n\n",
    number_format($snapTotal), P::human($avgSnap), number_format($traceTotal), P::human($avgTrace));

$binlog = (int) ($db->fetch("SELECT @@log_bin AS b")['b'] ?? 0) === 1;
if ($binlog && ($o['apply'] || $o['optimize'])) {
    echo "Note: MariaDB binary logging is on, so the removed data is also written to the\n";
    echo "binary log (about the same size). Purge old binary logs afterwards.\n\n";
}

$t0 = microtime(true);
$r = ['versions' => 0, 'snapshots' => 0, 'traces' => 0, 'kept_newest' => 0];
if (!$o['optimize'] || $o['apply']) {
    echo ($o['apply'] ? 'Pruning' : 'Counting') . " in batches of " . P::BATCH . "...\n";
    try {
        $r = P::run($db, $o['keep_days'], $o['keep_versions'], $what, $o['apply'], $out);
    } catch (\Throwable $e) {
        fwrite(STDERR, "Stopped: " . $e->getMessage() . "\n(Everything pruned so far is kept; run it again to carry on.)\n");
        exit(1);
    }
    $freed = $r['snapshots'] * $avgSnap + $r['traces'] * $avgTrace;
    echo "\n";
    printf("Superseded versions affected: %s (newest versions kept: %s)\n", number_format($r['versions']), number_format($r['kept_newest']));
    printf("Snapshots %s: %s of %s\n", $o['apply'] ? 'cleared' : 'to clear', number_format($r['snapshots']), number_format($snapTotal));
    printf("Traces %s:    %s of %s\n", $o['apply'] ? 'deleted' : 'to delete', number_format($r['traces']), number_format($traceTotal));
    printf("Data %s:  about %s  (%s)\n", $o['apply'] ? 'removed' : 'to remove', P::human($freed), gmdate('H:i:s', (int) (microtime(true) - $t0)) . ' elapsed');
    if (!$o['apply']) {
        echo "\nNothing was changed. Run again with --apply to prune.\n";
    } elseif (!$o['optimize']) {
        echo "\nDone. Pruned data is no longer read, and new versions reuse its space. The\n";
        echo "database files keep their size until you run this again with --optimize\n";
        echo "(outside a bulk publish).\n";
    }
}

if ($o['optimize']) {
    echo "\nRebuilding the tables so the freed space goes back to the disk...\n";
    if (BulkPublishQueue::isRunning()) {
        fwrite(STDERR, "A bulk publish is running. Run --optimize after it finishes.\n");
        exit(1);
    }

    // Free space needed for the compact copies (the old files are dropped after).
    $svRows    = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_versions")['n'] ?? 0);
    $snapsLeft = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE snapshot_json IS NOT NULL")['n'] ?? 0);
    $traceLeft = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_generation_trace")['n'] ?? 0);
    $avgSnapNow  = P::averageSize($db, 'snapshot');
    $avgTraceNow = P::averageSize($db, 'trace');
    $needs = [
        'sds_generation_trace' => P::rebuildNeeds($traceLeft, 200, $traceLeft, $avgTraceNow),
        'sds_versions'         => P::rebuildNeeds($svRows, 1500, $snapsLeft, $avgSnapNow),
    ];
    $host = (string) (App::config('db')['host'] ?? 'localhost');
    $datadir = (string) ($db->fetch("SELECT @@datadir AS d")['d'] ?? '');
    $free = in_array($host, ['localhost', '127.0.0.1', '::1'], true) && $datadir !== ''
        ? @disk_free_space($datadir) : false;
    $need = max($needs);   // one table at a time
    if ($free === false) {
        echo "  (Could not read the free space on the database disk; it needs about " . P::human($need) . " free.)\n";
    } else {
        printf("  Needs about %s free on the database disk; %s free.\n", P::human($need), P::human($free));
        if ($free < $need && !$o['force']) {
            fwrite(STDERR, "Not enough free disk space for the rebuild. Free some space, or add --force.\n");
            exit(1);
        }
    }

    foreach (array_keys($needs) as $table) {
        $ts = microtime(true);
        echo "  {$table}: rebuilding (online; the site stays usable)...\n";
        try {
            $db->query("ALTER TABLE `{$table}` FORCE, ALGORITHM=INPLACE, LOCK=NONE");
            $db->query("ANALYZE TABLE `{$table}`")->fetchAll();
        } catch (\Throwable $e) {
            fwrite(STDERR, "  {$table}: rebuild failed: " . $e->getMessage() . "\n");
            if (stripos($e->getMessage(), 'online') !== false || stripos($e->getMessage(), 'log') !== false) {
                fwrite(STDERR, "  Too much changed while it ran (innodb_online_alter_log_max_size). Run it again at a quiet time.\n");
            }
            exit(1);
        }
        echo "  {$table}: done in " . gmdate('H:i:s', (int) (microtime(true) - $ts)) . "\n";
    }
    $after = P::tableSizes($db);
    foreach (['sds_versions', 'sds_generation_trace'] as $t) {
        if (isset($before[$t], $after[$t])) {
            printf("  %-22s %10s -> %s\n", $t, P::human($before[$t]['bytes']), P::human($after[$t]['bytes']));
        }
    }
}

$db->query("SELECT RELEASE_LOCK('sds_history_prune')")->fetchAll();
exit(0);
