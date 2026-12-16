#!/usr/bin/env php
<?php
/**
 * Republish triggers and history pruning (owner, 2026-12-14): "Stop CMS
 * supplier changes from triggering republishes. Give me a way to prune old
 * snapshots." DB-free checks (the MariaDB runs are in the session notes).
 *
 *   a. The CMS metadata refresh (vendor, description, Their Code) keeps
 *      raw_materials.updated_at, except a description change on a resale
 *      item, whose own sheet prints it.
 *   b. scripts/prune-sds-history.php / HistoryPruner: dry run by default;
 *      keeps every version row and PDF, drafts, the newest N versions of
 *      every sheet and everything recent; clears snapshots and deletes
 *      traces of the rest; --optimize rebuilds online.
 *
 * Run: php tests/Services/HistoryPruningTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\CMSImportService;
use SDS\Services\HistoryPruner as P;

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

echo "a. CMS supplier changes no longer republish\n";
$imp = $src('src/Services/CMSImportService.php');
$ref = $fnBody($imp, 'private function refreshRawMaterialMetadata(');
check(str_contains($ref, "`supplier_product_code` = ?,\n                 `updated_at` = `updated_at`"), 'vendor / description / Their Code writes keep updated_at');
check(str_contains($ref, "`supplier_product_code` = ?,\n                 `updated_at` = UTC_TIMESTAMP()") && str_contains($ref, 'if (isset($printsName[$rmId])) {'),
    'only rows whose own sheet prints the description move updated_at');
check(str_contains($ref, 'self::printedNameChanged($c[3], $c[1])') && str_contains($ref, 'self::resaleSheetRawMaterialIds($this->db, $nameChanged)'),
    'that is: the description changed, on a resale item');
check(str_contains($ref, '$printsName = array_flip($nameChanged);'), 'if the resale lookup fails, description changes still republish (old behaviour, never under-publishes)');
check(CMSImportService::printedNameChanged(['supplier_product_name' => 'Thinner'], 'Lacquer Thinner'), 'a new description counts');
check(!CMSImportService::printedNameChanged(['supplier_product_name' => 'Thinner '], ' Thinner'), 'whitespace does not (the sheet prints it trimmed)');
check(CMSImportService::printedNameChanged(null, 'Thinner') && !CMSImportService::printedNameChanged(['supplier_product_name' => null], ''), 'new row counts; null and empty are the same');
$rs = $fnBody($imp, 'public static function resaleSheetRawMaterialIds(');
check(str_contains($rs, 'rm.is_resale = 1 OR ') && str_contains($rs, 'FROM aliases a WHERE a.internal_code_base = SUBSTRING_INDEX(rm.internal_code')
    && str_contains($rs, 'sv.finished_good_id IS NULL'), 'resale items = the bulk publish resale candidates (Resale GL, alias base, own resale sheet)');
check(str_contains($src('cron/cms-sync.php'), "rm_refreshed_republish"), 'the sync log says how many refreshes republish');
$gen = $src('src/Services/SDSGenerator.php');
check(count(preg_grep('/supplier_product_name/', explode("\n", $gen))) === 1 && str_contains($gen, "'description'                => trim((string) (\$rmModel['supplier_product_name']"),
    'premise: the only generated text from these fields is the resale sheet description');
check(!preg_match("/\['supplier'\]|supplier_product_code/", $src('src/Services/PDFService.php')), 'premise: the PDF prints no vendor or Their Code');
check(str_contains($src('src/Services/FamilyResolver.php'), "'UPDATE raw_materials SET family_id = ?, family_source = ?, updated_at = '"),
    'a description that moves the product family is still bumped by FamilyResolver (run at the end of the import)');

echo "\nb. History pruning\n";
$o = P::parseOptions(['prune']);
check($o['apply'] === false && $o['optimize'] === false && $o['keep_days'] === 90 && $o['keep_versions'] === 2 && $o['what'] === 'both' && $o['errors'] === [],
    'defaults: dry run, keep 90 days and 2 versions, snapshots and traces', $o);
$o = P::parseOptions(['prune', '--apply', '--keep-days=365', '--keep-versions=5', '--only=snapshots', '--optimize', '--force']);
check($o['apply'] && $o['optimize'] && $o['force'] && $o['keep_days'] === 365 && $o['keep_versions'] === 5 && $o['what'] === 'snapshots', 'options parse', $o);
check(P::parseOptions(['p', '--keep-days=6'])['errors'] !== [], 'fewer than 7 days refused (a running bulk publish is never pruned)');
check(P::parseOptions(['p', '--keep-versions=0'])['errors'] !== [], 'keeping 0 versions refused (the current sheet always stays)');
check(P::parseOptions(['p', '--aply'])['errors'] === ['Unknown option: --aply'], 'a typo is refused, not ignored');

$sel = P::selectBatch([
    ['id' => 1, 'has_snapshot' => 1], ['id' => 2, 'has_snapshot' => 0], ['id' => '3', 'has_snapshot' => '1'], ['id' => 4, 'has_snapshot' => 1],
], [4 => true]);
check($sel === ['versions' => [1, 2, 3], 'snapshots' => [1, 3]], 'a batch: kept ids skipped; traces of every pruned version, snapshots where stored', $sel);

$pr = $src('src/Services/HistoryPruner.php');
$keep = $fnBody($pr, 'public static function keepIds(');
check(str_contains($keep, 'PARTITION BY finished_good_id, raw_material_id, alias_id, language') && str_contains($keep, "WHERE status = 'published' AND is_deleted = 0")
    && str_contains($keep, 'WHERE rn <= ?'), 'kept: the newest N live versions of every sheet (product or resale item, alias, language)');
$run = $fnBody($pr, 'public static function run(');
check(str_contains($run, "AND status = 'published'") && str_contains($run, 'AND published_at < ?') && str_contains($run, 'WHERE id > ? AND id <= ?'),
    'candidates: published (never drafts), older than the cut-off, up to the newest id at the start');
check(str_contains($run, 'SET snapshot_json = NULL, updated_at = updated_at') && str_contains($run, 'DELETE FROM sds_generation_trace WHERE sds_version_id IN'),
    'clears the snapshot (version row and updated_at kept) and deletes the trace');
check(!preg_match('/DELETE FROM sds_versions|pdf_path\s*=|unlink\(/', $pr), 'never deletes a version row or a PDF');
check(str_contains($run, 'if ($apply) {') && str_contains($run, 'SELECT COUNT(*) AS n FROM sds_generation_trace'), 'without --apply it only counts');
check(str_contains($run, 'usleep($pauseMs * 1000);'), 'pauses between batches so pages and publish workers get through');
check(P::rebuildNeeds(1000, 1500, 100, 20000) === (int) ((1000 * 1500 + 100 * 20000) * 1.3), 'rebuild space estimate');
check(P::human(1536) === '1.5 KB' && P::human(53 * 1024 ** 3) === '53.0 GB' && P::human(12) === '12 B', 'sizes print readably');

$cli = $src('scripts/prune-sds-history.php');
check(str_contains($cli, "GET_LOCK('sds_history_prune', 0)"), 'one run at a time');
check(str_contains($cli, 'BulkPublishQueue::isRunning()') && strpos($cli, 'BulkPublishQueue::isRunning()') < strpos($cli, 'ALTER TABLE'), '--optimize refuses while a bulk publish runs');
check(str_contains($cli, 'ALTER TABLE `{$table}` FORCE, ALGORITHM=INPLACE, LOCK=NONE'), '--optimize rebuilds online (fails rather than locking the table)');
check(str_contains($cli, "if (\$free < \$need && !\$o['force']) {"), '--optimize checks free disk space first');
check(str_contains($cli, '@@log_bin'), 'warns when the binary log would grow');

echo "\nc. Readers of pruned versions\n";
$tr = $fnBody($src('src/Controllers/SDSController.php'), 'public function trace(');
check(!str_contains($tr, 'SELECT sv.*') && str_contains($tr, 'LEFT JOIN finished_goods fg') && str_contains($tr, 'LEFT JOIN raw_materials rm'),
    'trace page: no snapshot read; resale sheets open too');
check(str_contains($src('src/Views/sds/trace.php'), 'removed by SDS history pruning'), 'trace page explains a pruned trace');
check(str_contains($src('scripts/classify-diff.php'), 'AND sv.snapshot_json IS NOT NULL') && str_contains($src('scripts/physical-hazard-incidence.php'), 'AND sv.snapshot_json IS NOT NULL'),
    'the two diagnostic scripts skip pruned versions');
$sv = $src('src/Views/admin/sds-versions.php');
check(str_contains($sv, 'href="/sds/version/<?= (int) $v[\'id\'] ?>/trace"') && !str_contains($sv, '/sds/trace/'),
    'Admin > SDS Versions: Trace links to the trace route (/sds/trace/{id} never existed)');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
