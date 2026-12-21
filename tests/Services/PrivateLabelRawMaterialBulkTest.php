#!/usr/bin/env php
<?php
/**
 * Bulk publish of private label items made from a raw material (migration
 * 077; owner, 2026-12-21: "I only want to have generated SDSs for raw
 * materials possible for aliases or private label SDSs. I'd never sell it
 * under the base raw material code.") — DB-free.
 *
 *   a. work items: privateLabelWorkItem() carries rm_id (finished-good shape
 *      unchanged); rawMaterialPrivateLabelWorkItems() flags;
 *   b. planWorkerBatches(): such an item runs with its raw material's
 *      resale items, never with the finished good of the same numeric id;
 *   c. shippedScopeFrom(): a custom code of such an item puts its raw
 *      material in scope ('rm_ids'), never a finished good 0 and never the
 *      resale codes;
 *   d. ageReport() / ageLogLines() / the 2am section with the raw-material
 *      plan; finished-good and resale output unchanged without it;
 *   e. NoSdsItems::classify(): KIND_PRIVATE_LABEL;
 *   f. wiring (source checks): nothing writes sds_versions, the resale
 *      candidate rule and the shared files are untouched, the runner adds
 *      the work items, the worker's private-label branch; the planner holds
 *      an item whose bulk publish failed recently; the worker's
 *      plRawMaterialData() run with a fake database (the data read again
 *      once it changed, the read time the document is stamped with).
 * The DB-backed path (planner, worker, page) was exercised on a scratch
 * MariaDB with migrations 001-077 and 001-076.
 *
 * Run: php tests/Services/PrivateLabelRawMaterialBulkTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\NotificationService as N;
use SDS\Services\NoSdsItems as NS;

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

// ---------------------------------------------------------------------
echo "a. Work items\n";
$rmItem = ['id' => 21, 'manufacturer_id' => 4, 'raw_material_id' => 7, 'rm_internal_code' => 'ZZOIL-20', 'rm_description' => 'Soybean oil', 'custom_code' => 'ACME-OIL', 'alias_id' => null];
$w = BP::privateLabelWorkItem(['id' => 0, 'rm_id' => 7, 'product_code' => 'ZZOIL-20'], $rmItem, 0, null);
check($w['type'] === 'private_label' && $w['id'] === 0 && $w['rm_id'] === 7 && $w['language'] === 'all' && $w['source_fg_version'] === 0
    && $w['pl_item_id'] === 21 && $w['pl_code'] === 'ACME-OIL' && $w['pl_source'] === 'custom', 'an item made from a raw material carries rm_id (id 0, no base version)', $w);
$fgW = BP::privateLabelWorkItem(['id' => 7, 'product_code' => 'BK1080'], ['id' => 11, 'manufacturer_id' => 3, 'fg_product_code' => 'BK1080'], 4, null);
check(!array_key_exists('rm_id', $fgW) && array_keys($fgW) === ['type', 'id', 'product_code', 'language', 'version', 'source_fg_version', 'pl_item_id', 'manufacturer_id', 'pl_code', 'pl_source', 'pl_error'],
    'a finished-good item keeps its shape (no rm_id)', $fgW);
$elig = [
    ['pl_item_id' => 21, 'rm_id' => 7, 'product_code' => 'ZZOIL-20', 'why' => 'never', 'item' => $rmItem],
    ['pl_item_id' => 22, 'rm_id' => 7, 'product_code' => 'ZZOIL-20', 'why' => 'age', 'age_due' => true, 'item' => ['id' => 22] + $rmItem],
    ['pl_item_id' => 23, 'rm_id' => 7, 'product_code' => 'ZZOIL-20', 'why' => 'missing', 'item' => ['id' => 23] + $rmItem],
];
$wi = BP::rawMaterialPrivateLabelWorkItems($elig);
check(count($wi) === 3 && empty($wi[0]['age_due']) && empty($wi[0]['completion']) && !empty($wi[1]['age_due']) && !empty($wi[2]['completion'])
    && array_column($wi, 'pl_item_id') === [21, 22, 23], 'one item each; age_due for the 2-year republish, completion for a missing language', $wi);
check(BP::rawMaterialPrivateLabelWorkItems([]) === [], 'nothing eligible: no items');

// ---------------------------------------------------------------------
echo "\nb. Worker batches\n";
$items = array_merge(
    [['type' => 'resale', 'rm_id' => 7, 'product_code' => 'ZZOIL', 'language' => 'en', 'version' => 2],
     ['type' => 'resale', 'rm_id' => 7, 'product_code' => 'ZZOIL', 'language' => 'es', 'version' => 2]],
    [['id' => 7, 'product_code' => 'R7', 'language' => 'en', 'version' => 3],
     ['id' => 7, 'product_code' => 'R7', 'language' => 'es', 'version' => 3],
     BP::privateLabelWorkItem(['id' => 7, 'product_code' => 'R7'], ['id' => 30, 'manufacturer_id' => 1, 'fg_product_code' => 'R7'], 3, null)],
    $wi
);
$batches = BP::planWorkerBatches($items, 2, ['en', 'es', 'de', 'fr']);
$batchOf = static function (array $batches, callable $match): array {
    $out = [];
    foreach ($batches as $i => $b) {
        foreach ($b as $it) {
            if ($match($it)) {
                $out[$i] = true;
            }
        }
    }
    return array_keys($out);
};
$rmB = $batchOf($batches, static fn (array $it): bool => ($it['type'] ?? '') === 'resale' || !empty($it['rm_id']));
$fgB = $batchOf($batches, static fn (array $it): bool => ($it['type'] ?? '') !== 'resale' && empty($it['rm_id']));
check(count($batches) === 2 && count($rmB) === 1 && count($fgB) === 1 && $rmB !== $fgB, 'raw material 7: its resale and private-label items in one batch; finished good 7 in the other', [$rmB, $fgB]);
$rmBatch = $batches[$rmB[0]];
check(($rmBatch[0]['type'] ?? '') === 'resale' && $rmBatch[0]['language'] === 'en' && count(array_filter($rmBatch, static fn (array $it): bool => $it['language'] === 'all')) === 3
    && end($rmBatch)['language'] === 'es', 'private-label items sort with English, after the resale English item', array_column($rmBatch, 'language'));
$split = BP::planWorkerBatches($wi, 4, ['en', 'es', 'de', 'fr']);
check(count($split) === 1 && count($split[0]) === 3, 'a raw material with only private-label items: one source (one batch)', count($split));

// ---------------------------------------------------------------------
echo "\nc. Shipped scope\n";
$scope = BP::shippedScopeFrom(['ACME-OIL-55', 'FGPL', 'ZZWAX'], [], [
    ['custom_code' => 'ACME-OIL', 'finished_good_id' => null, 'raw_material_id' => 7],
    ['custom_code' => 'FGPL', 'finished_good_id' => 41],
    ['custom_code' => 'OTHER', 'finished_good_id' => null, 'raw_material_id' => 8],
]);
check(isset($scope['rm_ids'][7]) && !isset($scope['rm_ids'][8]) && isset($scope['fg_ids'][41]) && !isset($scope['fg_ids'][0]),
    'a custom code with a pack size: its raw material (rm_ids); finished goods as before; no finished good 0', $scope);
check(BP::inShippedScope($scope, 'NOPE', null, 7) && !BP::inShippedScope($scope, 'NOPE', null, 8) && !BP::inShippedScope($scope, 'ZZOIL')
    && BP::inShippedScope($scope, 'ZZWAX'), 'inShippedScope(): by raw material id; the custom code does not put the raw material code in scope (its resale SDS goes by its codes)');
check(BP::shippedScopeFrom([], [], [])['rm_ids'] === [] && BP::inShippedScope(['codes' => [], 'fg_ids' => [], 'all' => true], 'X', null, 9), 'empty scope; unreadable shipments count as shipped');

// ---------------------------------------------------------------------
echo "\nd. 2-year report\n";
$fgPlan = ['eligible' => [], 'blocked' => [], 'age' => ['cutoff' => '2024-12-21 10:00:00', 'due' => [], 'blocked' => [], 'retry' => [], 'unshipped' => 1,
    'frozen' => [['pl_item_id' => 9, 'code' => 'ACME-1', 'manufacturer' => 'Acme', 'fg_id' => 1, 'product_code' => 'E1001', 'version' => 2, 'first_published_at' => '2024-03-01 00:00:00']]]];
$rsPlan = ['eligible' => [], 'blocked' => []];
$plPlan = ['eligible' => [], 'blocked' => [], 'age' => ['cutoff' => '2024-12-21 10:00:00',
    'due'     => [['pl_item_id' => 22, 'rm_id' => 7, 'code' => 'ACME-OIL', 'manufacturer' => 'Acme', 'product_code' => 'ZZOIL-20', 'why' => 'age', 'age_due' => true, 'first_published_at' => '2024-01-01 00:00:00', 'current_version' => 3]],
    'blocked' => [['pl_item_id' => 24, 'rm_id' => 8, 'code' => 'ACME-DRY', 'manufacturer' => 'Acme', 'product_code' => 'ZZDRY-20', 'first_published_at' => '2024-02-01 00:00:00', 'current_version' => 1, 'reason' => 'Blocked: Raw material ZZDRY-20 has not been reviewed', 'sends_held' => false]],
    'retry'   => [['pl_item_id' => 25, 'rm_id' => 7, 'code' => 'ACME-RT', 'manufacturer' => 'Acme', 'product_code' => 'ZZOIL-20', 'first_published_at' => '2024-02-01 00:00:00', 'current_version' => 1, 'failed_at' => '2026-12-21 09:00:00', 'reason' => 'PDF failed']],
    'unshipped' => 2,
    'frozen'  => [['pl_item_id' => 26, 'code' => 'ACME-FZ', 'manufacturer' => 'Acme', 'fg_id' => 0, 'product_code' => 'ZZOIL-20', 'version' => 1, 'first_published_at' => '2024-01-01 00:00:00', 'rm_id' => 7]],
]];
$base = BP::ageReport($fgPlan, $rsPlan, null);
$r    = BP::ageReport($fgPlan, $rsPlan, null, $plPlan);
check($base['due_pl'] === 0 && $base['frozen'][0]['reason'] === 'Frozen private label document of Acme, made from E1001 ("Automatically republish with the base product" is off): only its Republish button makes a new version.',
    'without the plan: finished-good frozen wording unchanged, due_pl 0', $base['frozen']);
check($r['on'] && $r['due_pl'] === 1 && $r['due_fg'] === 0 && $r['unshipped'] === 3, 'with the plan: due_pl, unshipped added', $r);
check($r['due'][0] === ['type' => 'pl', 'id' => 22, 'code' => 'ACME-OIL', 'version' => 3, 'first_published_at' => '2024-01-01 00:00:00', 'reason' => '', 'failed_at' => null, 'sends_held' => false, 'manufacturer' => 'Acme', 'product_code' => 'ZZOIL-20'],
    'due row: type pl, the item id and the code it prints', $r['due'][0]);
check($r['blocked'][0]['type'] === 'pl' && $r['blocked'][0]['id'] === 24 && $r['retry'][0]['id'] === 25 && $r['retry'][0]['failed_at'] === '2026-12-21 09:00:00', 'blocked and retry rows');
check(count($r['frozen']) === 2 && $r['frozen'][1]['id'] === 26 && str_contains($r['frozen'][1]['reason'], 'made from raw material ZZOIL-20 ("Automatically republish'), 'frozen: the raw material is named', $r['frozen']);
check(BP::ageReport($fgPlan, $rsPlan, 'blank', $plPlan)['phone_waiting'] === 0, 'a blank company phone holds none of them');
$log = implode("\n", BP::ageLogLines($r, 24));
check(str_contains($log, 'Due for 2-year republish: 0 finished goods, 0 resale items, 1 private label documents made from raw materials (current SDS first published')
    && str_contains($log, 'Over 2 years old but blocked: 0 finished goods, 0 resale items, 1 private label documents'), 'log lines count them', $log);
check(!str_contains(implode("\n", BP::ageLogLines($base, 24)), 'private label documents made from raw materials'), 'log: nothing added without them');
$sec = N::ageSection(BP::ageReport($fgPlan, $rsPlan, 'blank', $plPlan), 24, 'x');
check(!str_contains($sec['html'], '<strong>ACME-OIL</strong>') && str_contains($sec['html'], '<strong>ACME-DRY</strong>') && str_contains($sec['html'], '<strong>ACME-RT</strong>'),
    '2am section: a due one is not "waiting for the phone"; blocked and failed ones are listed');
$row = static function (string $html, string $code): string {
    foreach (explode('<tr>', $html) as $tr) {
        if (str_contains($tr, '<strong>' . $code . '</strong>')) {
            return $tr;
        }
    }
    return '';
};
check(str_contains($row($sec['html'], 'ACME-DRY'), e(N::AGE_CUSTOMERS_PL)) && str_contains($row($sec['html'], 'ACME-RT'), e(N::AGE_CUSTOMERS_PL)), '2am section: private label rows are never emailed');

// ---------------------------------------------------------------------
echo "\ne. No SDS required items\n";
$k = NS::classify('ACME-OIL', 'ACME', null, null, [], null, 'ZZOIL-20');
check($k['kind'] === NS::KIND_PRIVATE_LABEL && $k['pl_rm_code'] === 'ZZOIL-20', 'a private label code made from a raw material: refused', $k);
check(NS::classify('R1055', 'R1055', 'R1055', null, [], null, 'ZZOIL-20')['kind'] === NS::KIND_FORMULA, 'a formula still wins');
check(NS::classify('ACME-OIL', 'ACME', null, null, ['ACME' => true], null, 'ZZOIL-20')['kind'] === NS::KIND_PRIVATE_LABEL, 'refused even when the key is marked');
check(NS::classify('5LBPT', '5LBPT', null, null, [])['pl_rm_code'] === null && NS::classify('5LBPT', '5LBPT', null, null, [])['kind'] === NS::KIND_ITEM, 'other codes unchanged');

// ---------------------------------------------------------------------
echo "\nf. Wiring\n";
$bp = $src('src/Controllers/BulkPublishController.php');
$plan = fn_body($bp, 'public static function computeRawMaterialPrivateLabels(');
check($plan !== '' && !str_contains($plan, 'sds_versions') && str_contains($plan, 'PrivateLabelPublisher::rawMaterialAutoBlocks($auto, $db)')
    && str_contains($plan, 'PrivateLabelItem::rawMaterialDataChangedAt(') && str_contains($plan, "self::frozenPrivateLabelsOverAge(\$db, \$ageCtx, \$rmCodes, 'rm')"),
    'planner: no sds_versions, the shared gates, Rule 2 inputs and the frozen list');
check(str_contains($plan, 'if (!\SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db)) {'), 'planner: nothing before migration 077');
// Review finding (publish-gates): a due item whose bulk publish failed in the last AGE_RETRY_HOURS is
// held whatever made it due (never / stale / missing / age), unless its data changed after the failure.
$holdAt = strpos($plan, '$failures ??= self::recentPrivateLabelFailures($db);');
check($holdAt !== false && strpos($plan, "if (\$why === null) {\n                continue;   // current") < $holdAt
    && strpos($plan, "\$plan['eligible'][] = \$entry + ['item' => \$it, 'why' => \$why]") > $holdAt && substr_count($plan, "\$plan['eligible'][] =") === 1
    && str_contains($plan, "if (\$failure !== null && !(\$changed !== null && (string) \$changed >= \$failure['since'])) {")
    && str_contains(fn_body($bp, 'private static function recentPrivateLabelFailures('), 'COALESCE(j.started_at, f.failed_at) AS since')
    && str_contains(fn_body($bp, 'private static function recentPrivateLabelFailures('), 'LEFT JOIN bulk_publish_jobs j ON j.id = f.job_id')
    && str_contains($plan, "\$plan['blocked'][] = \$entry + ['reason' => 'Bulk publish failed at ' . \$failure['failed_at'] . ' UTC: ' . \$failure['message']")
    && str_contains($plan, "\$ageCtx['retry'][] = \$entry + \$ageInfo + ['failed_at' => \$failure['failed_at'], 'reason' => \$failure['message']];"),
    'planner: one eligibility point, after the failure hold (blocked with the failure; an age-due one under retry); a data change at or after the failing run started releases it (failed_at is when the run ended)');
$rs = fn_body($bp, 'public static function computeEligibleResaleItems(');
check(!str_contains($rs, 'private_label') && str_contains($rs, '$rmMaxUpstream = self::rawMaterialUpstreamTimes($db, $rmIds);'), 'resale candidate rule untouched; Rule 2 through the shared helper');
check(!str_contains(fn_body($bp, 'public static function buildWorkItems('), 'forRawMaterial') && !str_contains(fn_body($bp, 'private static function completionItems('), 'forRawMaterial'),
    'resale items never emit private-label items (no cascade from a resale SDS)');
$runner = $src('cron/bulk-publish.php');
check(str_contains($runner, '$rmPlPlan          = BulkPublishController::computeRawMaterialPrivateLabels($db);')
    && str_contains($runner, 'array_push($workItems, ...BulkPublishController::rawMaterialPrivateLabelWorkItems($rmPl));')
    && str_contains($runner, 'BulkPublishController::ageReport($eligibility, $resaleEligibility, $phoneError, $rmPlPlan)'), 'runner: plans, adds the work items, reports their age');
$wk = $src('scripts/publish-worker.php');
$plBranch = substr($wk, (int) strpos($wk, 'if ($isPrivateLabel) {'), (int) strpos($wk, '$plPublisher->publishItemFromBase(') - (int) strpos($wk, 'if ($isPrivateLabel) {'));
check(str_contains($plBranch, '$plRmId > 0 && ($plGate = plRawMaterialGate($plItem, $gateCache, $db)) !== null')
    && str_contains($plBranch, '[$plBase, $plDataAt] = plRawMaterialData($plRmId, $resaleBaseDataCache, $plRmDataCache, $gateCache, $generator, $db);')
    && str_contains($plBranch, "\$gateKey = \$plRmId > 0 ? 'plrm' . \$plRmId : 'plfg' . \$fgId;"), 'worker: gates, the raw material\'s data (plRawMaterialData()), own gate key');
$plCall = substr($wk, (int) strpos($wk, '$plPublisher->publishItemFromBase('), 600);
check(str_contains($plCall, "\$ageDue ? ['age_due' => true] : [],\n                \$plRmId > 0 ? \$plDataAt : null\n            );"),
    'worker: a raw-material document is stamped with the moment its data was read; a finished-good one as before (null)');
check(strlen($plBranch) < 6000, 'worker: the private-label branch stays within the window BulkPublishLanguageOrderTest reads', strlen($plBranch));
$gate = substr($wk, (int) strpos($wk, 'function plRawMaterialGate('), (int) strpos($wk, 'function writeWorkerProgress(') - (int) strpos($wk, 'function plRawMaterialGate('));
check(str_contains($gate, "return 'skip';") && str_contains($gate, 'PrivateLabelPublisher::rawMaterialAutoBlocks([$plItem], $db, $gateCache[\'reviewed\'])'),
    'worker: No SDS required since the list was built is skipped quietly; the bulk gates');
check(substr_count($wk, "insert('sds_versions'") === 1, 'worker: still one sds_versions insert (base, resale and alias sheets only)');

// Review finding (bulk-cascade): plRawMaterialData() run for real (the worker's own function, with a
// fake database and generator): the data is read again once the raw material changed at or after the
// read, into the private-label copy only; the resale items keep the first read.
$fnAt  = strpos($wk, 'function plRawMaterialData(');
$fnSrc = $fnAt === false ? '' : substr($wk, $fnAt, (int) strpos($wk, 'function writeWorkerProgress(') - $fnAt);
check($fnSrc !== '' && str_contains($fnSrc, '\SDS\Models\PrivateLabelItem::rawMaterialDataChangedAt([$rmId], $db)[$rmId] ?? null;')
    && str_contains($fnSrc, '(string) $changed < $plCache[$rmId][1]') && str_contains($fnSrc, "unset(\$gateCache['plrm' . \$rmId]);")
    && strpos($fnSrc, '$at   = \SDS\Services\PublishClock::nowUtc();') < strpos($fnSrc, '$generator->computeBaseForResaleRawMaterial($rmId)'),
    'worker: plRawMaterialData() takes the read time before reading, re-reads when the data changed at or after it, drops the gate result');
// Post-fix review: a raw-material row's published_at is the read time (it can be before the worker
// started for a row a by-hand publish inserted after), so the worker judges it by created_at.
check(str_contains($wk, "\$plRowAt = \$plRmId > 0 ? (string) (\$plRow['created_at'] ?? '') : (string) (\$plRow['published_at'] ?? '');")
    && str_contains($wk, "&& \$plRowAt >= \$workerStartedAt) {"),
    'worker: a raw-material item published by hand since the worker started is skipped by its insert time; finished-good items by published_at as before');
if ($fnSrc !== '' && !function_exists('plRawMaterialData')) {
    eval("use SDS\\Core\\Database; use SDS\\Services\\SDSGenerator;\n" . $fnSrc);
}
$upDb = new class extends \SDS\Core\Database {
    /** @var array<int,string> raw material id => updated_at */
    public array $upd = [];
    public function __construct() {}
    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_starts_with(trim($sql), 'SELECT id, updated_at FROM raw_materials WHERE id IN')) {
            $out = [];
            foreach ($params as $id) {
                if (isset($this->upd[(int) $id])) {
                    $out[] = ['id' => (int) $id, 'updated_at' => $this->upd[(int) $id]];
                }
            }
            return $out;
        }
        return [];   // no constituents, determinations or text edits
    }
};
$gen = new class extends \SDS\Services\SDSGenerator {
    public int $reads = 0;
    public function __construct() {}
    public function computeBaseForResaleRawMaterial(int $rawMaterialId): array
    {
        return ['rm' => $rawMaterialId, 'read' => ++$this->reads];
    }
};
if (function_exists('plRawMaterialData')) {
    $resaleCache = [];
    $plCache     = [];
    $gates       = ['plrm7' => 'old gate result', 'plrm8' => 'other'];
    $upDb->upd   = [7 => '2000-01-01 00:00:00'];
    [$d1, $at1]  = plRawMaterialData(7, $resaleCache, $plCache, $gates, $gen, $upDb);
    check($d1 === ['rm' => 7, 'read' => 1] && $resaleCache[7] === $d1 && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $at1) === 1,
        'first read: the data and when it was read (UTC); shared with the raw material\'s resale items, as before', [$d1, $at1]);
    [$d2, $at2] = plRawMaterialData(7, $resaleCache, $plCache, $gates, $gen, $upDb);
    check($d2 === $d1 && $at2 === $at1 && $gen->reads === 1 && $gates['plrm7'] === 'old gate result', 'nothing changed since: the same read, gates kept');
    $upDb->upd[7] = $at1;   // changed in the same second as the read: may be after it
    [$d3, $at3] = plRawMaterialData(7, $resaleCache, $plCache, $gates, $gen, $upDb);
    check($d3 === ['rm' => 7, 'read' => 2] && $at3 >= $at1 && !array_key_exists('plrm7', $gates) && $gates['plrm8'] === 'other' && $resaleCache[7] === $d1,
        'changed at (or after) the read: read again, its gate result dropped; the resale items keep the first read (one read per resale sheet)', [$d3, $gates]);
    $upDb->upd[7] = '2000-01-01 00:00:00';
    [$d4] = plRawMaterialData(7, $resaleCache, $plCache, $gates, $gen, $upDb);
    check($d4 === $d3 && $gen->reads === 2, '... and that read is used until the next change');
    $resaleCache[9] = ['resale' => 'its own read'];
    [$d5] = plRawMaterialData(9, $resaleCache, $plCache, $gates, $gen, $upDb);
    check($d5 === ['rm' => 9, 'read' => 3] && $resaleCache[9] === ['resale' => 'its own read'],
        'a raw material whose resale items read its data first: read for its documents with a known time (theirs untouched)');
}
foreach (['src/Controllers/SDSController.php', 'src/Services/SDSReadinessService.php', 'src/Services/AliasPublisher.php'] as $f) {
    check(!str_contains($src($f), 'raw_material_id IS NOT NULL AND i.is_active') && !str_contains($src($f), 'computeRawMaterialPrivateLabels'), "{$f}: no private-label raw-material path");
}
$view = $src('src/Views/admin/bulk-publish.php');
check(str_contains($view, "<?php if (\$totalEligible === 0 && (int) (\$incompleteCount ?? 0) === 0 && (int) (\$rmPlCount ?? 0) === 0): ?>")
    && str_contains($view, 'Why the <?= (int) $rmPlBlockedCount ?> private label document(s) made from raw materials are not published'), 'bulk page: Publish All with only these due; the blocked list');
$cl = $src('docs/post-update-checklist.md');
$at = strpos($cl, '### 3.8ab Private label items made from a raw material');
check($at !== false && strpos($cl, '### 3.8aa ') < $at && $at < strpos($cl, '### 3.9 Finish') && str_contains($cl, 'No SDS is ever created under the raw material\'s own code'),
    'post-update checklist: 3.8ab after 3.8aa, before 3.9');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
