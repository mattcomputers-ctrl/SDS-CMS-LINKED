#!/usr/bin/env php
<?php
/**
 * Pack extension list and alias groups (owner, 2026-12-17) — live-DB test
 * (needs config/config.php and migration 074).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZPK*) and the alias
 * codes it recomputes disappear at the end, also on failure, and other
 * sessions never see them. With real SQL it checks:
 *   - migration 074: aliases.customer_code_base and its index, the settings
 *     row; its backfill SQL gives what PackExtensions::strip() gives, also
 *     for awkward codes (lower case, repeated pack sizes, nothing left);
 *   - Admin Settings saving another list: only the aliases that differ are
 *     written, and groups follow (refreshAliasBases());
 *   - alias groups: ZZPK-8500-2G / -84 one group, ZZPK-9800-2G / -50
 *     another (both the same product), a code on another product a third;
 *     printedCode(), AliasResolver, publishedRows(), printsStaleCode();
 *   - bulk publish: the old shared sheet (prints ZZPK) is published again
 *     as ZZPK-8500 at its next version, the split group ZZPK-9800 gets its
 *     first sheet (v1), a current group nothing (computeEligibleFinishedGoods
 *     -> buildWorkItems); the FG SDS Lookup lists one row per alias group
 *     and links each row to its own group's sheets;
 *   - at send time (AliasPublisher::ensurePublished()) the old sheet is
 *     published again as ZZPK-8500 (a real publish: PDFs are written to
 *     public/generated-pdfs and deleted at the end), once;
 *   - alias groups follow the STORED code without the pack size (a list
 *     saved while a process runs) and work before migration 074;
 *   - sendOnceKey(): pack sizes of one alias one key, two aliases two; the
 *     send log (shouldSend()) finds another pack size's send of the sheet;
 *   - GHS labels never show an alias (owner, 2026-12-17): a code is our own
 *     finished good, then our own raw material; an alias code is refused,
 *     naming our own code (LabelController::resolveLabelTarget()).
 *
 * Run:
 *   sudo -u www-data php tests/Services/PackExtensionsLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\AliasPublisher;
use SDS\Services\PackExtensions as PE;
use SDS\Services\SDSAutoSendService;

if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live-DB test)\n";
    exit(0);
}
new \SDS\Core\App();
\SDS\Services\GlobalHazardRuleStore::suspendForTests(); // global hazard rules (078): rules active in production never change these fixtures
\SDS\Services\SdsWordingStore::suspendForTests();   // the built-in texts, whatever the admin changed (080)
$db  = \SDS\Core\Database::getInstance();
$pdo = $db->getPdo();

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

if ($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND COLUMN_NAME = 'customer_code_base'") === null) {
    echo "SKIP: aliases.customer_code_base missing (run migration 074)\n";
    exit(0);
}
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM aliases WHERE customer_code LIKE 'ZZPK%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZPK%'")['n'] ?? 0) > 0) {
    echo "SKIP: codes ZZPK* already exist\n";
    exit(0);
}
PE::resetCache();
$list = PE::list($db);
if (array_diff(['-2G', '-84', '-50'], $list) !== []) {
    echo "SKIP: the pack extension list on Admin Settings does not have -2G, -84 and -50\n";
    exit(0);
}
$languages = \SDS\Core\App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);

echo "Migration 074\n";
check($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND INDEX_NAME = 'idx_alias_group' AND COLUMN_NAME = 'customer_code_base'") !== null,
    'index idx_alias_group (internal_code_base, customer_code_base)');
check($db->fetch("SELECT 1 AS x FROM settings WHERE `key` = 'sds.pack_extensions'") !== null, 'settings row sds.pack_extensions (seeded)');
check($db->fetch("SELECT 1 AS x FROM schema_migrations WHERE version = '074_alias_code_base'") !== null, 'recorded in schema_migrations');
$stale = (int) ($db->fetch("SELECT COUNT(*) AS n FROM aliases WHERE customer_code_base = ''")['n'] ?? 0);
check($stale === 0, 'every alias has its code without the pack size (backfilled)', $stale);

$tmpFiles = [];   // PDFs this test writes (placeholders and the send-time publish), deleted at the end
$pdo->beginTransaction();
try {
    $db->query("INSERT INTO settings (`key`, `value`) VALUES ('company.emergency_phone', '800-555-0100')
                ON DUPLICATE KEY UPDATE `value` = IF(`value` = '' OR `value` IS NULL, VALUES(`value`), `value`)");

    // The migration's backfill SQL, run on awkward codes, equals PackExtensions::strip() with DEFAULT.
    $odd = ['ZZPKQ-50-3G', 'zzpkq-5gnr', 'ZZPKQ-50-50X', 'ZZPKQ-S52-S82', 'ZZPKQ-500', 'ZZPKQ-9800-01QE', 'ZZPKQ-5GN', 'ZZPKQ', 'ZZPKQ-1GT-1G', 'ZZPKQ-ST-st'];
    $oddIds = [];
    foreach ($odd as $c) {
        $oddIds[] = (int) $db->insert('aliases', ['customer_code' => $c, 'customer_code_base' => '', 'internal_code' => 'ZZPKODD', 'internal_code_base' => 'ZZPKODD']);
    }
    $mig = str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/migrations/074_alias_code_base.sql'));
    preg_match('/^SET @pack_re = .*?;$/m', $mig, $setRe);
    preg_match('/^UPDATE `aliases`\n.*?;$/ms', $mig, $upd);
    $db->getPdo()->exec($setRe[0]);
    $db->getPdo()->exec(rtrim($upd[0], ';') . ' AND id IN (' . implode(',', $oddIds) . ')');   // the file's UPDATE ends "WHERE customer_code_base = ''"
    $sqlGot = [];
    $phpGot = [];
    foreach ($db->fetchAll('SELECT customer_code, customer_code_base FROM aliases WHERE id IN (' . implode(',', $oddIds) . ') ORDER BY id') as $r) {
        $sqlGot[$r['customer_code']] = $r['customer_code_base'];
        $phpGot[$r['customer_code']] = PE::strip($r['customer_code'], PE::DEFAULT);
    }
    check($sqlGot === $phpGot && $sqlGot['ZZPKQ-50-3G'] === 'ZZPKQ' && $sqlGot['zzpkq-5gnr'] === 'zzpkq' && $sqlGot['ZZPKQ-500'] === 'ZZPKQ-500' && $sqlGot['ZZPKQ-ST-st'] === 'ZZPKQ',
        'migration 074 backfill SQL = PackExtensions::strip() (repeated endings, case, nothing cut, whole code kept)', [$sqlGot, $phpGot]);

    // One product with two alias codes in two pack sizes each; an alias code on another product.
    $uid = (int) $db->insert('users', ['username' => 'zz_pk_' . bin2hex(random_bytes(3)), 'email' => 'zz_pk_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'PK reviewer']);
    $old = '2026-01-01 00:00:00';
    $rmId = (int) $db->insert('raw_materials', ['internal_code' => 'ZZPKRM1']);
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $rmId]);
    $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $rmId, 'action' => 'update']);
    $fg = function (string $code) use ($db, $old, $rmId): int {
        $id = (int) $db->insert('finished_goods', ['product_code' => $code]);
        $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $id]);
        $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1, 'created_at' => $old]);
        $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rmId, 'pct' => 100]);
        return $id;
    };
    $fgId  = $fg('ZZPKFG');
    $fg2Id = $fg('ZZPKFG2');
    $alias = function (string $code, string $base) use ($db): int {
        return (int) $db->insert('aliases', ['customer_code' => $code, 'customer_code_base' => PE::strip($code), 'description' => 'Desc ' . $code,
            'internal_code' => $base, 'internal_code_base' => $base]);
    };
    $a1 = $alias('ZZPK-8500-2G', 'ZZPKFG');
    $a2 = $alias('ZZPK-8500-84', 'ZZPKFG');
    $a3 = $alias('ZZPK-9800-2G', 'ZZPKFG');
    $a4 = $alias('ZZPK-9800-50', 'ZZPKFG');
    $aOk = $alias('ZZPKOK-50', 'ZZPKFG');
    $b50 = $alias('ZZPKB-50', 'ZZPKFG');
    $b80 = $alias('ZZPKB-80', 'ZZPKFG2');
    $sv = function (array $src, string $lang, int $ver, string $at, ?string $pdf = null, ?string $printed = null) use ($db): int {
        return (int) $db->insert('sds_versions', $src + ['language' => $lang, 'version' => $ver, 'status' => 'published', 'change_summary' => 'Bulk publish',
            'published_at' => $at, 'is_deleted' => 0, 'effective_date' => substr($at, 0, 10), 'pdf_path' => $pdf,
            'snapshot_json' => $printed !== null ? json_encode(['meta' => ['product_code' => $printed]]) : null]);
    };
    foreach ([$fgId, $fg2Id] as $f) {
        foreach ($languages as $l) {
            $sv(['finished_good_id' => $f], $l, 2, '2026-10-19 08:00:00', 'public/generated-pdfs/ZZPKFG_v2' . sds_language_suffix($l) . '.pdf');
        }
    }
    // The old shared sheet of ZZPK-8500 and ZZPK-9800, under ZZPK-8500-2G, prints ZZPK (the code before the first hyphen).
    $oldSheets = [];
    foreach ($languages as $i => $l) {
        $oldSheets[$l] = $sv(['finished_good_id' => $fgId, 'alias_id' => $a1], $l, 3, '2026-10-19 08:01:00',
            'public/generated-pdfs/ZZPK_v3' . sds_language_suffix($l) . '.pdf', $i === 0 ? 'ZZPK' : null);
        $sv(['finished_good_id' => $fgId, 'alias_id' => $aOk], $l, 1, '2026-10-19 08:02:00', 'public/generated-pdfs/ZZPKOK_v1' . sds_language_suffix($l) . '.pdf', 'ZZPKOK');
    }

    echo "\nAlias groups\n";
    $ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $row = static fn(int $id): array => $db->fetch('SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?', [$id]);
    check($ids(AliasPublisher::group($row($a2), $db)) === [$a1, $a2] && $ids(AliasPublisher::group($row($a3), $db)) === [$a3, $a4],
        'ZZPK-8500-2G / -84 are one group, ZZPK-9800-2G / -50 another (same product, two alias codes)');
    check($ids(AliasPublisher::group($row($b50), $db)) === [$b50] && $ids(AliasPublisher::group($row($b80), $db)) === [$b80],
        'the same alias code on two products (ZZPKB-50, ZZPKB-80): two groups');
    check(AliasPublisher::printedCode($row($a2), $db) === 'ZZPK-8500' && AliasPublisher::printedCode($row($a4), $db) === 'ZZPK-9800' && AliasPublisher::printedCode($row($b80), $db) === 'ZZPKB',
        'printedCode(): the alias code without its pack size');
    $res = \SDS\Services\AliasResolver::resolveByCustomerCode('ZZPK-9800');
    check($res !== null && (int) $res['alias']['id'] === $a3 && $res['display_code'] === 'ZZPK-9800' && $res['type'] === 'formula',
        'AliasResolver: ZZPK-9800 typed without its pack size finds ZZPK-9800-2G (never ZZPK-8500-*), shown as ZZPK-9800', $res['alias'] ?? null);
    check(\SDS\Services\AliasResolver::resolveByCustomerCode('ZZPK') === null, 'ZZPK alone is no alias code any more');
    $have8500 = AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($row($a2), $db), $languages);
    check(count($have8500) === count($languages) && AliasPublisher::publishedRows($row($a4), $db) === [],
        'ZZPK-8500 keeps the old shared sheets (under ZZPK-8500-2G); ZZPK-9800 has none yet');
    check(AliasPublisher::printsStaleCode($row($a2), $have8500, $db) && AliasPublisher::printsStaleCode($row($a2), [$languages[0] => $have8500[$languages[0]]], $db)
        && (count($languages) < 2 || AliasPublisher::printsStaleCode($row($a2), [$languages[1] => $have8500[$languages[1]]], $db)),
        'the old sheet prints another code: from its snapshot (ZZPK), and from its file name when the snapshot has none');
    $okRows = AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($row($aOk), $db), $languages);
    check(!AliasPublisher::printsStaleCode($row($aOk), $okRows, $db), 'a sheet that prints its group\'s code is not stale');

    echo "\nSends\n";
    $sheet8500 = $have8500[$languages[0]];
    check(SDSAutoSendService::sendOnceKey('ZZPK-8500-2G', $sheet8500) === SDSAutoSendService::sendOnceKey('ZZPK-8500-84', $sheet8500),
        'pack sizes of one alias code: one key, the sheet is sent once');
    check(SDSAutoSendService::sendOnceKey('ZZPK-8500-2G', $sheet8500) !== SDSAutoSendService::sendOnceKey('ZZPK-9800-2G', $sheet8500)
        && SDSAutoSendService::sendOnceKey('ZZPKB-50', ['id' => 1]) !== SDSAutoSendService::sendOnceKey('ZZPKB-80', ['id' => 2]),
        'two alias codes, or one code on two products: two keys, both sent');

    echo "\nBulk publish\n";
    $e    = BP::computeEligibleFinishedGoods($db);
    $mine = static fn(array $l): array => array_values(array_filter($l, static fn($x) => str_starts_with((string) $x['product_code'], 'ZZPK')));
    $inc  = [];
    foreach ($mine($e['incomplete']) as $x) {
        $inc[$x['product_code']] = [$x['version'], $x['missing']];
    }
    check(($inc['ZZPKFG'] ?? null) === [2, []] && !in_array('ZZPKFG', array_column($mine($e['eligible']), 'product_code'), true),
        'the product is completed at its version (not a new version) because two alias groups need a sheet', $inc);
    check(!isset($inc['ZZPKFG2']), 'a product whose alias group has nothing to publish is left alone');
    $plan = BP::aliasRepublishAll($db)['ZZPKFG'] ?? [];
    check($plan === [$a1 => 'code', $a3 => 'new'], 'scripts/alias-sheets-to-republish.php: ZZPK-8500 prints another code, ZZPK-9800 is new', $plan);
    $items = BP::buildWorkItems($db, [], [], $languages, $mine($e['incomplete']), []);
    $got = [];
    foreach ($items as $it) {
        if (($it['product_code'] ?? '') === 'ZZPKFG') {
            $got[] = (isset($it['alias_id']) ? $it['alias_code'] . ' #' . $it['alias_id'] : 'base') . ' ' . $it['language'] . ' v' . $it['version'];
        }
    }
    $want = [];
    foreach ($languages as $l) {
        $want[] = "ZZPK-8500 #{$a1} {$l} v4";
        $want[] = "ZZPK-9800 #{$a3} {$l} v1";
        $want[] = "ZZPKB #{$b50} {$l} v1";   // a completion publishes every alias group with no sheet from the run (as before)
    }
    sort($got);
    sort($want);
    check($got === $want, 'work items: ZZPK-8500 again at its next version (v4), ZZPK-9800 its first sheet (v1), every language; the current ZZPKOK nothing', $got);

    echo "\nFG SDS Lookup\n";
    $lk = \SDS\Models\FinishedGood::lookupAllAliases('ZZPK', 1, 50);
    $codes = array_values(array_map(static fn(array $r): string => (string) $r['product_code'], array_filter($lk['rows'], static fn(array $r): bool => isset($r['alias_id']))));
    sort($codes);
    check($codes === ['ZZPK-8500', 'ZZPKOK'], 'one row per alias group with a sheet, under the code it prints (ZZPK-8500, not ZZPK)', $codes);
    // ZZPK-9800 gets its own sheet, newer (higher id) than ZZPK-8500's: each row still links its own group's sheet.
    $new9800 = [];
    foreach ($languages as $l) {
        $new9800[$l] = $sv(['finished_good_id' => $fgId, 'alias_id' => $a3], $l, 1, '2026-12-17 09:00:00', 'public/generated-pdfs/ZZPK-9800_v1' . sds_language_suffix($l) . '.pdf', 'ZZPK-9800');
    }
    $byCode = [];
    foreach (\SDS\Models\FinishedGood::lookupAllAliases('ZZPK', 1, 50)['rows'] as $r) {
        if (isset($r['alias_id'])) {
            $byCode[(string) $r['product_code']] = [(int) $r['sds_id_en'], (int) $r['sds_id_' . $languages[count($languages) - 1]]];
        }
    }
    $last = $languages[count($languages) - 1];
    check(($byCode['ZZPK-8500'] ?? null) === [$oldSheets[$languages[0]], $oldSheets[$last]] && ($byCode['ZZPK-9800'] ?? null) === [$new9800[$languages[0]], $new9800[$last]],
        'each alias row links its own group\'s newest sheet (ZZPK-8500 is not given the newer ZZPK-9800 sheet)', $byCode);
    foreach ($new9800 as $id) {
        $db->query('DELETE FROM sds_versions WHERE id = ?', [$id]);
    }

    echo "\nSend time: the old sheet is published again\n";
    // A real publish (AliasPublisher::publish(): PDFs on disk). The old sheets' PDFs must exist (onDisk()).
    $pdfDir = \SDS\Core\App::basePath() . '/public/generated-pdfs';
    if (!is_dir($pdfDir)) {
        @mkdir($pdfDir, 0775, true);
    }
    foreach ($languages as $l) {
        $f = \SDS\Core\App::basePath() . '/public/generated-pdfs/ZZPK_v3' . sds_language_suffix($l) . '.pdf';
        if (!is_file($f) && file_put_contents($f, "%PDF-1.4\n% ZZPK test placeholder\n") !== false) {
            $tmpFiles[] = $f;
        }
    }
    $groupIds = implode(',', [$a1, $a2, $a3, $a4]);
    $before   = (int) $db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$groupIds})")['n'];
    $err      = null;
    try {
        $sent = AliasPublisher::ensurePublished($a2, null, 'Auto-published for shipment SDS send', $db);
    } catch (\Throwable $e) {
        $sent = [];
        $err  = $e->getMessage();
    }
    $printed = [];
    foreach ($sent as $l => $r) {
        $x = $db->fetch("SELECT alias_id, version, JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.product_code')) AS code FROM sds_versions WHERE id = ?", [(int) $r['id']]);
        $printed[$l] = (int) $x['alias_id'] . ' v' . (int) $x['version'] . ' ' . $x['code'];
    }
    $want = [];
    foreach ($languages as $l) {
        $want[$l] = $a1 . ' v4 ZZPK-8500';
    }
    check($err === null && $printed === $want, 'ensurePublished(ZZPK-8500-84): the sheet that prints ZZPK is published again as ZZPK-8500, v4, every language, under the group\'s sheet owner', $err ?? $printed);
    $after = (int) $db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$groupIds})")['n'];
    AliasPublisher::ensurePublished($a1, null, 'Auto-published for shipment SDS send', $db);
    AliasPublisher::ensurePublished($a2, null, 'Auto-published for shipment SDS send', $db);
    check($after === $before + count($languages) && (int) $db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$groupIds})")['n'] === $after,
        'published once: the next sends of either pack size publish nothing', [$before, $after]);
    check(!isset((BP::aliasRepublishAll($db)['ZZPKFG'] ?? [])[$a1]), 'bulk publish no longer lists ZZPK-8500', BP::aliasRepublishAll($db)['ZZPKFG'] ?? []);
    check(!AliasPublisher::printsStaleCode($row($a2), AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($row($a2), $db), $languages), $db),
        'its newest sheets print its own code');

    echo "\nAdmin Settings: another list\n";
    $testIds = [$a1, $a2, $a3, $a4, $aOk, $b50, $b80];
    $dry = PE::refreshAliasBases($db, ['-2G'], true, $testIds);
    check($dry['checked'] === 7 && $dry['changed'] === 5, 'dry run with only -2G listed: the 5 codes not ending in -2G change', $dry);
    $done = PE::refreshAliasBases($db, ['-2G'], false, $testIds);
    $after = $db->fetch('SELECT customer_code_base FROM aliases WHERE id = ?', [$a2])['customer_code_base'] ?? null;
    check($done['changed'] === 5 && $after === 'ZZPK-8500-84' && $ids(AliasPublisher::group($row($a1), $db)) === [$a1],
        'saved: ZZPK-8500-84 is its own code now and ZZPK-8500-2G its own group (the PHP rule is written to the table)');
    $back = PE::refreshAliasBases($db, PE::list($db), false, $testIds);
    check($back['changed'] === 5 && $ids(AliasPublisher::group($row($a2), $db)) === [$a1, $a2] && PE::refreshAliasBases($db, PE::list($db), true, $testIds)['changed'] === 0,
        'back to the saved list: the groups return, and a second run changes nothing');

    echo "\nGroups follow the stored code without the pack size\n";
    // Another list saved (here: -9800 added) while this process still holds the old one: the table decides.
    PE::refreshAliasBases($db, array_merge(PE::list($db), ['-9800', '-8500']), false, $testIds);
    check($ids(AliasPublisher::group($row($a3), $db)) === [$a1, $a2, $a3, $a4] && $ids(AliasPublisher::group($row($a1), $db)) === [$a1, $a2, $a3, $a4],
        'a list saved during a run: group() reads the stored base (ZZPK for all four), not strip() with the list this process read', $ids(AliasPublisher::group($row($a3), $db)));
    $db->query("UPDATE aliases SET customer_code_base = '' WHERE id = ?", [$a3]);
    check($ids(AliasPublisher::group($row($a3), $db)) === [$a3], 'a blank stored value: strip() of the code (ZZPK-9800, a group of its own until the sync fills it)');
    PE::assumeBaseColumn(false);   // as before migration 074: the column is not read (here it holds nonsense)
    $db->query("UPDATE aliases SET customer_code_base = 'ZZPKNONE' WHERE id IN ({$groupIds})");
    try {
        $res9800 = \SDS\Services\AliasResolver::resolveByCustomerCode('ZZPK-9800');
        check($ids(AliasPublisher::group($row($a2), $db)) === [$a1, $a2] && $ids(AliasPublisher::group($row($a4), $db)) === [$a3, $a4]
            && $ids(AliasPublisher::group($row($b80), $db)) === [$b80] && $res9800 !== null && (int) $res9800['alias']['id'] === $a3,
            'before migration 074: the same groups from the alias codes, and ZZPK-9800 still finds ZZPK-9800-2G');
        $lk74 = array_values(array_map(static fn(array $r): string => (string) $r['product_code'],
            array_filter(\SDS\Models\FinishedGood::lookupAllAliases('ZZPK', 1, 50)['rows'], static fn(array $r): bool => isset($r['alias_id']))));
        check($lk74 !== [] && in_array('ZZPK-8500', $lk74, true), 'before migration 074 the FG SDS Lookup still loads (one row per code)', $lk74);
    } finally {
        PE::assumeBaseColumn(null);
        PE::refreshAliasBases($db, PE::list($db), false, $testIds);
    }

    echo "\nSend log: another pack size of a product already sent\n";
    $custs = [];
    foreach (['osha' => 'ZZPKC1', 'osha_6mo' => 'ZZPKC2', 'every_order' => 'ZZPKC3'] as $mode => $st) {
        $cid = (int) $db->insert('customers', ['ship_to' => $st, 'ship_to_name' => 'ZZPK ' . $mode, 'regulatory_email' => strtolower($st) . '@example.test',
            'sds_send_mode' => $mode, 'sds_send_active_since' => '2026-12-01', 'sds_languages' => 'en', 'is_active' => 1]);
        $custs[$mode] = ['id' => $cid, 'sds_send_mode' => $mode, 'ship_to' => $st];
    }
    $sheet = (int) $have8500[$languages[0]]['id'];
    $log = function (string $mode, string $item, int $sheetId, string $sentAt, string $shipDate) use ($db, $custs, $fgId): void {
        $db->insert('sds_send_log', SDSAutoSendService::sendLogProduct($db, ['id' => $fgId]) + ['customer_id' => $custs[$mode]['id'], 'item_identifier' => $item,
            'sds_version_id' => $sheetId, 'language' => 'en', 'sent_at' => $sentAt, 'shipment_date' => $shipDate]);
    };
    $now = \SDS\Services\PublishClock::nowUtc();
    $log('osha', 'ZZPK-8500-2G', $sheet, $now, '2026-12-10 00:00:00');
    $log('osha_6mo', 'ZZPK-8500-2G', $sheet, \SDS\Services\PublishClock::nowUtc(strtotime('-7 months')), '2026-05-10 00:00:00');
    $log('every_order', 'ZZPK-8500-2G', $sheet, $now, '2026-12-10 00:00:00');
    $svc = new SDSAutoSendService();
    $should = new \ReflectionMethod(SDSAutoSendService::class, 'shouldSend');
    $should->setAccessible(true);
    $s = static fn(string $mode, string $item, string $date, int $sheetId): bool => $should->invoke($svc, $custs[$mode], $fgId, $item, $date, $sheetId);
    check(!$s('osha', 'ZZPK-8500-84', '2026-12-12 00:00:00', $sheet) && !$s('osha', 'ZZPK-8500-2G', '2026-12-12 00:00:00', $sheet),
        'OSHA: ZZPK-8500-84 never shipped before, but its sheet went out with ZZPK-8500-2G: not sent again');
    check($s('osha', 'ZZPK-9800-2G', '2026-12-12 00:00:00', $sheet + 100000) && $s('osha', 'ZZPK-8500-2G', '2026-12-12 00:00:00', $sheet + 100001),
        'OSHA: another alias code (its own sheet) is sent; a new version of the sheet is sent');
    check($s('osha_6mo', 'ZZPK-8500-84', '2026-12-12 00:00:00', $sheet), 'OSHA + 6 months: sent 7 months ago under another pack size: sent again');
    check(!$s('every_order', 'ZZPK-8500-84', '2026-12-10 00:00:00', $sheet) && $s('every_order', 'ZZPK-8500-84', '2026-12-11 00:00:00', $sheet),
        'every order: the same sheet on the same shipment date is not sent twice; the next shipment gets it');

    echo "\nLabels and Admin Settings\n";
    $db->insert('raw_materials', ['internal_code' => 'ZZPKR-024U-5GR', 'supplier_product_name' => 'ZZPK resale kit']);
    $rmRes = \SDS\Services\AliasResolver::resolveByRawMaterialCode('ZZPKR-024U-5GR');
    check(($rmRes['display_code'] ?? null) === 'ZZPKR-024U' && \SDS\Services\AliasResolver::resolveByRawMaterialCode('ZZPKR')['display_code'] === 'ZZPKR-024U',
        'a resale raw material label under its own code prints ZZPKR-024U (its SDS\'s code), not ZZPKR', $rmRes['display_code'] ?? null);
    // GHS (manufacturing) labels never show an alias: our own codes only.
    $target = new ReflectionMethod(\SDS\Controllers\LabelController::class, 'resolveLabelTarget');
    $target->setAccessible(true);
    $lt = static fn(string $code, bool $rmOnly = false): ?array => $target->invoke(null, $code, $rmOnly);
    $tFg = $lt('ZZPKFG');
    $tPk = $lt('zzpkfg-84');
    check((int) ($tFg['fg']['id'] ?? 0) === $fgId && ($tFg['display_code'] ?? null) === 'ZZPKFG' && !isset($tFg['rm_id']) && !isset($tFg['refused'])
        && (int) ($tPk['fg']['id'] ?? 0) === $fgId,
        'labels: our own finished good by its code, also with a pack size (the code before the first hyphen); its own code prints', [$tFg['display_code'] ?? null, $tPk['display_code'] ?? null]);
    $tRm = $lt('ZZPKR-024U-5GR');
    check(($tRm['display_code'] ?? null) === 'ZZPKR-024U' && !empty($tRm['rm_id']) && ($tRm['fg']['product_code'] ?? null) === 'ZZPKR-024U' && ($tRm['fg']['description'] ?? null) === 'ZZPK resale kit',
        'labels: our own raw material prints its code and its own name', $tRm['fg'] ?? null);
    $want9800 = ['message' => 'ZZPK-9800 is a customer code (alias) for ZZPKFG. Manufacturing labels print our own code.', 'own_code' => 'ZZPKFG', 'link' => '/labels?code=ZZPKFG'];
    check(($lt('ZZPK-9800')['refused'] ?? null) === $want9800 && ($lt('ZZPK-9800-2G')['refused']['own_code'] ?? null) === 'ZZPKFG' && !isset($lt('ZZPK-9800-2G')['fg']),
        'labels: an alias code (with or without its pack size) prints nothing; the page names our own code and links its label', $lt('ZZPK-9800'));
    $alias('ZZPKRA-50', 'ZZPKR');
    check(($lt('ZZPKRA-50')['refused']['message'] ?? null) === 'ZZPKRA-50 is a customer code (alias) for ZZPKR-024U. Manufacturing labels print our own code.',
        'labels: a resale alias is refused too, naming the code its raw material\'s label prints', $lt('ZZPKRA-50'));
    $lbFg = $fg('ZZPKLB');
    $lbRm = (int) $db->insert('raw_materials', ['internal_code' => 'ZZPKLB-1', 'supplier_product_name' => 'ZZPK LB raw']);
    check((int) ($lt('ZZPKLB')['fg']['id'] ?? 0) === $lbFg && (int) ($lt('ZZPKLB', true)['rm_id'] ?? 0) === $lbRm && $lt('ZZPKNOPE') === null,
        'labels: a typed code that is a finished good and a raw material prints the finished good; picked from the list as a raw material it stays that raw material; an unknown code is not found');
    $db->insert('shipment_detail', ['ship_to' => 'ZZPKC1', 'date_shipped' => '2026-12-10 00:00:00', 'item_code' => 'ZZPKFG-99', 'item_name' => 'ZZPKFG-99',
        'qty_shipped' => 1, 'order_number' => 'ZZPKO1', 'cms_changeset' => random_int(1, 2000000000)]);
    $db->insert('shipment_detail', ['ship_to' => 'ZZPKC1', 'date_shipped' => '2026-12-10 00:00:00', 'item_code' => 'ZZPKBOX-99', 'item_name' => 'ZZPKBOX-99',
        'qty_shipped' => 1, 'order_number' => 'ZZPKO1', 'cms_changeset' => random_int(1, 2000000000)]);
    $u99 = array_values(array_filter(PE::unlistedSuffixesInUse($db, PE::list($db)), static fn(array $u): bool => $u['suffix'] === '-99'));
    check($u99 !== [] && in_array('ZZPKFG-99', $u99[0]['examples'], true) && !in_array('ZZPKBOX-99', $u99[0]['examples'], true),
        'Admin Settings: a pack size only our shipped inventory code uses (ZZPKFG-99 of ZZPKFG) shows as not on the list; a shipped item that is not a product does not', $u99);
} finally {
    try {
        foreach ($db->fetchAll("SELECT s.pdf_path FROM sds_versions s JOIN aliases a ON a.id = s.alias_id WHERE a.customer_code LIKE 'ZZPK%' AND s.pdf_path IS NOT NULL") as $r) {
            $f = \SDS\Core\App::basePath() . '/' . ltrim((string) $r['pdf_path'], '/');
            if (str_contains(basename($f), 'ZZPK') && is_file($f) && filemtime($f) >= ($_SERVER['REQUEST_TIME'] ?? time()) - 5) {
                $tmpFiles[] = $f;
            }
        }
    } catch (\Throwable $e) {
        echo '  (could not list the test PDFs: ' . $e->getMessage() . ")\n";
    }
    $pdo->rollBack();
    foreach (array_unique($tmpFiles) as $f) {
        @unlink($f);
    }
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM aliases WHERE customer_code LIKE 'ZZPK%' OR customer_code LIKE 'zzpk%'")['n'] ?? 0) === 0, 'rolled back: no test rows left');
check(glob(\SDS\Core\App::basePath() . '/public/generated-pdfs/ZZPK*') === [], 'no test PDF left on disk', glob(\SDS\Core\App::basePath() . '/public/generated-pdfs/ZZPK*'));
PE::resetCache();

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
