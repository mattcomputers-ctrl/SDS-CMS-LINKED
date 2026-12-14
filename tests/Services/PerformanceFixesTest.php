#!/usr/bin/env php
<?php
/**
 * Performance fixes (2026-12-14): "slow to log in, slow pages, slow
 * dashboard, slow to find a finished good SDS", CPU idle. Measured on the
 * server: MariaDB's buffer pool was the 128 MB default against an 84 GB
 * database (sds_versions 53 GB, sds_generation_trace 30 GB). DB-free checks.
 *
 *   a. Bulk publish workers: one per core, 4-16 (was 4x cores, floor 8: 80+
 *      on a 20-core VM); the CPU count no longer matches model names.
 *   b. Dashboard (where login lands): stored counts at any age; computed only
 *      on Refresh or when none are stored, one at a time; refreshed hourly
 *      by cron.
 *   c. session_release(): slow read-only pages stop holding the user's
 *      session lock (their other tabs waited for them).
 *   d. sds_versions: lookup indexes (migration 072); no snapshot_json in
 *      lists and downloads; admin list sorted by id; hold check in upstream
 *      planner mode.
 *
 * Run: php tests/Services/PerformanceFixesTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as B;
use SDS\Services\ReviewCounts;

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
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}
$src = static fn (string $rel): string => (string) file_get_contents($basePath . '/' . $rel);
$fnBody = static function (string $code, string $sig): string {
    $at = strpos($code, $sig);
    if ($at === false) {
        return '';
    }
    $next = preg_match('/\n    (?:public|private|protected)(?: static)? function /', $code, $m, PREG_OFFSET_CAPTURE, $at + strlen($sig))
        ? $m[0][1] : strlen($code);
    return substr($code, $at, $next - $at);
};

echo "a. Bulk publish workers\n";
check(B::autoWorkerCount(20) === 16 && B::autoWorkerCount(8) === 8 && B::autoWorkerCount(2) === 4 && B::autoWorkerCount(64) === 16, 'one per core, at least 4, at most 16', [B::autoWorkerCount(20), B::autoWorkerCount(2)]);
$cpuinfo = "processor\t: 0\nmodel name\t: Common KVM processor\n\nprocessor\t: 1\nmodel name\t: Common KVM processor\n";
check(preg_match_all('/^processor\s*:/m', $cpuinfo) === 2 && substr_count($cpuinfo, 'processor') === 4, 'a KVM model name no longer doubles the CPU count');
check(str_contains($src('src/Controllers/BulkPublishController.php'), "\$count = preg_match_all('/^processor\\s*:/m', \$cpuinfo);"), 'getCpuCount counts processor lines');

echo "\nb. Dashboard counts\n";
$dir = sys_get_temp_dir() . '/sds-perf-' . getmypid();
@mkdir($dir);
ReviewCounts::store(['needs' => 1, 'tsca' => 2, 'stot' => 3], $dir, 1_000_000);
check(ReviewCounts::read($dir, 1_000_000 + 7200) === null, 'read(): older than the TTL is stale by default');
check((ReviewCounts::read($dir, 1_000_000 + 7200, null)['needs'] ?? null) === 1, 'read(..., null): any age');
@unlink($dir . '/dashboard-review-counts.json');
@rmdir($dir);
$dash = $fnBody($src('src/Controllers/DashboardController.php'), 'private static function reviewCounts(');
check(str_contains($dash, '$cached = ReviewCounts::read(null, null, null);') && str_contains($dash, "if (\$cached !== null && !\$refresh) {\n            return \$cached;")
    && str_contains($dash, 'ReviewCounts::refresh(Database::getInstance()) ?? $cached'), 'login no longer runs the planner: stored counts unless Refresh (or none stored)');
$rf = $fnBody($src('src/Services/ReviewCounts.php'), 'public static function refresh(');
check(str_contains($rf, 'flock($lock, LOCK_EX | LOCK_NB)') && str_contains($rf, 'return null;'), 'one computation at a time; a second caller gets the stored counts');
$cron = $src('cron/daily-notifications.php');
check(str_contains($cron, '\SDS\Services\ReviewCounts::refresh($db);') && strpos($cron, 'new App();') < strpos($cron, 'ReviewCounts::refresh('), 'the hourly notification cron refreshes them');

echo "\nc. Session lock\n";
$fn = $src('src/Helpers/functions.php');
$rel = substr($fn, strpos($fn, 'function session_release(): void'), 1200);
check(str_contains($rel, '\SDS\Core\CSRF::generate();') && strpos($rel, 'CSRF::generate()') < strpos($rel, 'session_write_close();'), 'the CSRF token is stored before the session is closed (forms on the page still post)');
check(str_contains($rel, "foreach (['success', 'error', 'warning', 'info', '_old_input', '_old_formula'] as \$k) {") && str_contains($rel, '$_SESSION = $all;'), 'messages this page shows are not kept for the next page, but still render now');
$csrf = $src('src/Core/CSRF.php');
check(str_contains($csrf, "if (!empty(\$_SESSION[self::SESSION_KEY])) {\n                return \$_SESSION[self::SESSION_KEY];")
    && strpos($csrf, 'return $_SESSION[self::SESSION_KEY];') < strpos($csrf, "throw new \\RuntimeException('Session must be active"), 'after an early release the page\'s forms still get the stored CSRF token (found in a browser test)');
$calls = [
    'src/Controllers/DashboardController.php'   => 'public function index(',
    'src/Controllers/LookupController.php'      => 'public function index(',
    'src/Controllers/BulkPublishController.php' => 'public function page(',
    'src/Controllers/AdminController.php'       => 'public function determinations(',
    'src/Controllers/SDSSendQueueController.php' => 'public function index(',
];
foreach ($calls as $file => $sig) {
    check(str_contains($fnBody($src($file), $sig), 'session_release();'), basename($file) . ' ' . $sig . '): releases the session lock');
}
foreach (['src/Controllers/LookupController.php', 'src/Controllers/SDSController.php'] as $file) {
    $d = $fnBody($src($file), 'public function download(');
    check(strpos($d, 'session_release();') > strpos($d, "\$_SESSION['_flash']['error'] = 'PDF file not found"), basename($file) . ' download: released after its last error message, before streaming');
}
$idx = $fnBody($src('src/Controllers/SDSController.php'), 'public function index(');
check(strpos($idx, 'session_release();') > strpos($idx, "'Finished good not found.'"), 'SDS history page: released after its not-found message');

echo "\nd. sds_versions\n";
$mig = $src('migrations/072_sds_versions_lookup_indexes.sql');
foreach (['idx_sv_alias_cur` (`alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`)',
          'idx_sv_fg_cur` (`finished_good_id`, `alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`)',
          'idx_sv_rm_cur` (`raw_material_id`, `alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`)'] as $ix) {
    check(str_contains($mig, $ix), '072 adds ' . strtok($ix, '`'));
}
check(substr_count($mig, ", ALGORITHM=INPLACE, LOCK=NONE'") === 3 && str_contains($mig, "('072_sds_versions_lookup_indexes')"), '072: online builds, recorded');
check(!str_contains($idx, 'SELECT sv.*') && substr_count($idx, "SDSAutoSendService::sheetColumns('sv')") === 2, 'SDS history page lists versions without their snapshots');
check(!str_contains($fnBody($src('src/Controllers/LookupController.php'), 'public function download('), 'SELECT sv.*'), 'lookup download reads no snapshot');
$adm = $src('src/Controllers/AdminController.php');
check(str_contains($adm, '$sql .= " ORDER BY sv.id DESC LIMIT 200";') && !str_contains($adm, 'ORDER BY sv.created_at DESC LIMIT 200'), 'Admin SDS versions: newest 200 by id, not a sort of the whole history');
check(!str_contains(\SDS\Services\SDSAutoSendService::SHEET_COLUMNS, 'snapshot_json') && str_contains(\SDS\Services\SDSAutoSendService::sheetColumns('sv'), 'sv.pdf_path'), 'sheet columns: everything but the snapshot');
check(str_contains($src('src/Services/AliasPublisher.php'), '"SELECT " . SDSAutoSendService::SHEET_COLUMNS . " FROM sds_versions'), 'alias sheet lookups read no snapshots');
check(str_contains($src('src/Services/SDSAutoSendService.php'), 'BulkPublishController::computeEligibleFinishedGoods($db, true)[\'blocked\']'), 'send hold check: upstream planner mode (no alias-history scan)');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
