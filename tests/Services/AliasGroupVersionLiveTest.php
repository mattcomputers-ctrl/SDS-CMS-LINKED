#!/usr/bin/env php
<?php
/**
 * Alias group version numbers (owner, 2026-12-17) — live-DB test (needs
 * config/config.php and migration 074).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZAG*) and the
 * settings it changes disappear at the end, also on failure, and other
 * sessions never see them. An alias group (one product, one alias code
 * without its pack size) can hold sheets under several alias ids; every
 * publisher must number its next sheet over the whole group and write it
 * under the group's sheet owner (AliasPublisher::nextWrite()), so the sheet
 * customers are sent (AliasPublisher::latestPerLanguage(): the newest row)
 * is always the highest number. With real SQL, through the real code:
 *   A  ZZAGA-50 holds v3, ZZAGA-3G (sorts first) joins, the product
 *      changes: bulk publish gives v4 under ZZAGA-50 (was v1 under -3G),
 *      printing the first member's description.
 *   B  ZZAGB-50's v3 prints ZZAGB-50 and ZZAGB-3G joins: the completion
 *      publishes the group again at v4 (was v1).
 *   C  ZZAGC-50 (v5) and ZZAGC-330 (v2, newer) merge when -330 is added to
 *      the pack extension list: v6 under ZZAGC-330 (was v3).
 *   D  the worker's steps (its superseded check,
 *      BulkPublishController::publishedVersionFor(): over the group, then
 *      the row) write those items: the senders' sheet is the new one in
 *      every language, the same items run again are skipped, and nothing is
 *      due the next hour. The SDS page and FG SDS Lookup show the
 *      description the sheet prints (the first member's), not the owner's.
 *   E  a run stopped after English, its sheets under the second member:
 *      the next run completes the other languages at the same number under
 *      the same member; then nothing is due.
 *   R  resale: bulk work items and the SDS page (publishResaleAliases()):
 *      the group's next number under the sheet owner, the first member by
 *      code's description (was the lowest id's, numbered per alias id;
 *      bulk publish wrote v1 under the first member by code).
 *   P  the SDS page publish of a finished good (publishAliases()) and
 *   U  SDS Update Required (publishAliasSDSs()): real PDFs (written to
 *      public/generated-pdfs and deleted at the end), v4 under the owner.
 *   M  C's mirror: the NEWER group holds the lower number (ZZAGM-330 v5,
 *      ZZAGM-50 v2 printing ZZAGM): the plan says 'number' and the
 *      completion writes v6 (was: nothing; -330's customers got v2 after v5).
 *   L  groups numbered per alias before this fix (a newest v1 next to an
 *      older v3): L1 a base run stopped after the first language: the
 *      group at v4 in every language (was: the other languages kept the
 *      older member's sheets of the previous product version); L2 the
 *      newest sheet of one language deleted; L3 a send first
 *      (AliasPublisher::ensurePublished(), a real publish): v4, once.
 *   X  a soft-deleted v5 still counts (v6 next); the sheet owner is the
 *      member with the newest sheet that has a PDF.
 *   Q  the newest sheet LEVEL with another member's (reviewers,
 *      2026-12-17): Q1 a run stopped after English wrote v1 under -3G next
 *      to -50's v1 of the previous product version; Q2 both members
 *      complete at v1 and one language of -3G deleted. Both: 'number', v2
 *      in every language under -3G, then nothing due (was: the other
 *      languages sent -50's older v1).
 *   V  an alias the CMS re-points to another product (ReplacedBy): its old
 *      product's v3 is not sent and not its sheet; bulk publish ('source')
 *      and a send publish it from the new product at v4; FG SDS Lookup
 *      shows only the new product's sheets; an alias that points at
 *      nothing has no sheet (its send is refused with the reason).
 *   T  a pack size the CMS re-points into a group that already has sheets
 *      of the new product (reviewer, 2026-12-17): its old product's v5 is
 *      older than the group's v2 (T2: its customers got v2 after v5; T3:
 *      one language of the group deleted, the completion at v2 was skipped
 *      every hour), or both v1 and the group's run stopped after English
 *      (T4): 'number', v6 (T4: v2) in every language, then nothing due.
 *   W  sends with the old product's PDFs on disk (ensurePublished(), real
 *      publishes): a plain re-point, a re-point with the new product's
 *      sheet in one language only, a re-point and back (A, B, A), T2 at
 *      send time, and a newest sheet of another product with a lower number
 *      (numbered per alias before 2026-12-17): every language from the
 *      current product at the next number; the next send publishes nothing.
 *   H  a finished good with a formula whose code is also a raw material's
 *      base: its alias sheets are its own (the formula path wins in
 *      AliasResolver::sourcesForBases(), as in sourceForBase()).
 *
 * Run:
 *   sudo -u www-data php tests/Services/AliasGroupVersionLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\AliasPublisher;
use SDS\Services\PackExtensions as PE;
use SDS\Services\PublishClock;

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
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM aliases WHERE customer_code LIKE 'ZZAG%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZAG%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM raw_materials WHERE internal_code LIKE 'ZZAG%'")['n'] ?? 0) > 0) {
    echo "SKIP: codes ZZAG* already exist\n";
    exit(0);
}
PE::resetCache();
if (array_diff(['-50', '-3G', '-80'], PE::list($db)) !== [] || in_array('-330', PE::list($db), true)) {
    echo "SKIP: the pack extension list on Admin Settings needs -50, -3G and -80, and not -330\n";
    exit(0);
}
$languages = AliasPublisher::languages();
$first     = BP::publishLanguageOrder($languages)[0];

$tmpFiles = [];   // PDFs this test writes (SDS page and SDS Update Required publishes), deleted at the end
$started  = time();
$pdo->beginTransaction();
try {
    $db->query("INSERT INTO settings (`key`, `value`) VALUES ('company.emergency_phone', '800-555-0100')
                ON DUPLICATE KEY UPDATE `value` = IF(`value` = '' OR `value` IS NULL, VALUES(`value`), `value`)");
    $uid = (int) $db->insert('users', ['username' => 'zz_ag_' . bin2hex(random_bytes(3)), 'email' => 'zz_ag_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'AG reviewer']);
    $old    = '2026-01-01 00:00:00';
    $runAt  = '2026-10-19 08:00:00';   // the products' current base version (v2)
    $rm = function (string $code, string $updatedAt) use ($db, $uid): int {
        $id = (int) $db->insert('raw_materials', ['internal_code' => $code, 'supplier_product_name' => 'ZZAG ' . $code]);
        $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$updatedAt, $id]);
        $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $id, 'action' => 'update']);   // reviewed
        return $id;
    };
    $fg = function (string $code, string $rmUpdated) use ($db, $old, $runAt, $rm, $languages): int {
        $rmId = $rm($code . 'RM', $rmUpdated);
        $id   = (int) $db->insert('finished_goods', ['product_code' => $code, 'description' => 'FG ' . $code]);
        $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $id]);
        $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1, 'created_at' => $old]);
        $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rmId, 'pct' => 100]);
        foreach ($languages as $l) {
            $db->insert('sds_versions', ['finished_good_id' => $id, 'language' => $l, 'version' => 2, 'status' => 'published', 'change_summary' => 'Bulk publish',
                'published_at' => $runAt, 'is_deleted' => 0, 'effective_date' => '2026-10-19', 'pdf_path' => "public/generated-pdfs/{$code}_v2" . sds_language_suffix($l) . '.pdf']);
        }
        return $id;
    };
    $alias = function (string $code, string $base) use ($db): int {
        return (int) $db->insert('aliases', ['customer_code' => $code, 'customer_code_base' => PE::strip($code), 'description' => 'Desc ' . $code,
            'internal_code' => $base, 'internal_code_base' => $base]);
    };
    // Published alias sheets (one per language, or $langs) under $aliasId, printing $printed (snapshot and file name).
    $sheets = function (array $src, int $aliasId, int $ver, string $printed, string $at, ?array $langs = null) use ($db, $languages): array {
        $ids = [];
        foreach ($langs ?? $languages as $l) {
            $ids[$l] = (int) $db->insert('sds_versions', $src + ['alias_id' => $aliasId, 'language' => $l, 'version' => $ver, 'status' => 'published',
                'change_summary' => 'Bulk publish', 'published_at' => $at, 'is_deleted' => 0, 'effective_date' => substr($at, 0, 10),
                'pdf_path' => "public/generated-pdfs/{$printed}_v{$ver}" . sds_language_suffix($l) . '.pdf',
                'snapshot_json' => json_encode(['meta' => ['product_code' => $printed]])]);
        }
        return $ids;
    };
    $row = static fn(int $id): array => $db->fetch('SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?', [$id]);
    // Alias work items of one source: "printed code #alias id language vN description", sorted.
    $aliasItems = static function (array $items, string $code): array {
        $got = [];
        foreach ($items as $it) {
            if (($it['product_code'] ?? '') === $code && isset($it['alias_id'])) {
                $got[] = $it['alias_code'] . ' #' . $it['alias_id'] . ' ' . $it['language'] . ' v' . $it['version'] . ' ' . $it['alias_description'];
            }
        }
        sort($got);
        return $got;
    };
    $want = static function (string $printed, int $aliasId, int $v, string $desc, array $langs): array {
        $out = [];
        foreach ($langs as $l) {
            $out[] = "{$printed} #{$aliasId} {$l} v{$v} {$desc}";
        }
        sort($out);
        return $out;
    };
    // The worker's steps for one source's items (scripts/publish-worker.php): skip an item whose
    // sheet already has that number or higher (BP::publishedVersionFor(), the worker's own check:
    // an alias over its group), else write the row.
    $work = function (array $items, string $code, ?string $onlyLang = null) use ($db): array {
        $written = [];
        $skipped = 0;
        foreach ($items as $it) {
            if (($it['product_code'] ?? '') !== $code || ($onlyLang !== null && $it['language'] !== $onlyLang)) {
                continue;
            }
            $lang = (string) $it['language'];
            $v    = (int) $it['version'];
            $src  = ($it['type'] ?? '') === 'resale' ? ['raw_material_id' => (int) $it['rm_id']] : ['finished_good_id' => (int) $it['id']];
            $have = BP::publishedVersionFor($it, $db);
            $printed = $code;
            if (isset($it['alias_id'])) {
                $printed = (string) $it['alias_code'];
                $src['alias_id'] = (int) $it['alias_id'];
            }
            if ($have >= $v) {
                $skipped++;
                continue;
            }
            $now = PublishClock::nowUtc();
            $written[$lang . (isset($it['alias_id']) ? '' : ' base')] = (int) $db->insert('sds_versions', $src + ['language' => $lang, 'version' => $v, 'status' => 'published',
                'change_summary' => 'Bulk publish', 'published_at' => $now, 'is_deleted' => 0, 'effective_date' => substr($now, 0, 10),
                'pdf_path' => "public/generated-pdfs/{$printed}_v{$v}" . sds_language_suffix($lang) . '.pdf',
                'snapshot_json' => json_encode(['meta' => ['product_code' => $printed, 'description' => (string) ($it['alias_description'] ?? '')]])]);
        }
        return ['written' => $written, 'skipped' => $skipped];
    };
    // The senders' sheet per language (newest row of the group): language => [alias id, version, row id].
    $sent = static function (int $aliasId) use ($db, $row, $languages): array {
        $out = [];
        foreach (AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($row($aliasId), $db), $languages) as $l => $r) {
            $out[$l] = [(int) $r['alias_id'], (int) $r['version'], (int) $r['id']];
        }
        return $out;
    };
    $mine = static fn(array $l, string $code): array => array_values(array_filter($l, static fn($x) => (string) ($x['product_code'] ?? '') === $code));

    echo "A. A pack size that sorts first joins; the product changes\n";
    $fa  = $fg('ZZAGA', PublishClock::nowUtc(time() - 120));
    $a50 = $alias('ZZAGA-50', 'ZZAGA');
    $sheets(['finished_good_id' => $fa], $a50, 3, 'ZZAGA', '2026-10-19 08:01:00');
    $a3g = $alias('ZZAGA-3G', 'ZZAGA');
    $e     = BP::computeEligibleFinishedGoods($db);
    $eligA = $mine($e['eligible'], 'ZZAGA');
    check(count($eligA) === 1, 'the product is due a new version', $eligA);
    $itemsA = BP::buildWorkItems($db, $eligA, [], $languages);
    check($aliasItems($itemsA, 'ZZAGA') === $want('ZZAGA', $a50, 4, 'Desc ZZAGA-3G', $languages),
        'bulk publish: v4 (one above the group\'s v3), under ZZAGA-50 (the group\'s sheet owner), with the first member\'s description', $aliasItems($itemsA, 'ZZAGA'));

    echo "\nB. A sheet that prints a pack size; a pack size that sorts first joins\n";
    $fb  = $fg('ZZAGB', $old);
    $b50 = $alias('ZZAGB-50', 'ZZAGB');
    $sheets(['finished_good_id' => $fb], $b50, 3, 'ZZAGB-50', '2026-10-19 08:01:00');
    $b3g = $alias('ZZAGB-3G', 'ZZAGB');
    check((BP::aliasRepublishAll($db)['ZZAGB'] ?? null) === [$b3g => 'code'], 'the plan: the group prints another code now', BP::aliasRepublishAll($db)['ZZAGB'] ?? null);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incB = $mine($e['incomplete'], 'ZZAGB');
    check(count($incB) === 1 && (int) $incB[0]['version'] === 2 && $incB[0]['missing'] === [], 'completed at its version (not a new version)', $incB);
    $itemsB = BP::buildWorkItems($db, [], [], $languages, $incB, []);
    check($aliasItems($itemsB, 'ZZAGB') === $want('ZZAGB', $b50, 4, 'Desc ZZAGB-3G', $languages),
        'the completion: v4 under ZZAGB-50 (was v1 under ZZAGB-3G), every language', $aliasItems($itemsB, 'ZZAGB'));

    echo "\nC. Two groups merged by a pack extension list change\n";
    $fc   = $fg('ZZAGC', $old);
    $c50  = $alias('ZZAGC-50', 'ZZAGC');
    $c330 = $alias('ZZAGC-330', 'ZZAGC');
    $sheets(['finished_good_id' => $fc], $c50, 5, 'ZZAGC', '2026-10-19 08:01:00');
    $sheets(['finished_good_id' => $fc], $c330, 2, 'ZZAGC-330', '2026-10-19 08:02:00');
    $list = array_merge(PE::list($db), ['-330']);
    $db->query("UPDATE settings SET `value` = ? WHERE `key` = 'sds.pack_extensions'", [PE::toText($list)]);
    PE::resetCache();
    PE::refreshAliasBases($db, $list, false, [$c50, $c330]);
    $groupC = array_map(static fn(array $r): int => (int) $r['id'], AliasPublisher::group($row($c50), $db));
    check($groupC === [$c330, $c50], 'ZZAGC-330 and ZZAGC-50 are one group now', $groupC);
    check((BP::aliasRepublishAll($db)['ZZAGC'] ?? null) === [$c330 => 'code'], 'the plan: the group prints another code (ZZAGC-330 prints ZZAGC now)', BP::aliasRepublishAll($db)['ZZAGC'] ?? null);
    $e      = BP::computeEligibleFinishedGoods($db);
    $incC   = $mine($e['incomplete'], 'ZZAGC');
    $itemsC = BP::buildWorkItems($db, [], [], $languages, $incC, []);
    check($aliasItems($itemsC, 'ZZAGC') === $want('ZZAGC', $c330, 6, 'Desc ZZAGC-330', $languages),
        'v6 (one above the merged group\'s v5), under ZZAGC-330 (its sheets are the newest); was v3', $aliasItems($itemsC, 'ZZAGC'));

    echo "\nD. The worker writes them; what customers are sent; the next hour\n";
    foreach ([['ZZAGA', $itemsA, $a3g, 4], ['ZZAGB', $itemsB, $b3g, 4], ['ZZAGC', $itemsC, $c50, 6]] as [$code, $items, $other, $v]) {
        $run  = $work($items, $code);
        $sent1 = $sent($other);
        $okSent = count($sent1) === count($languages);
        foreach ($languages as $l) {
            $okSent = $okSent && ($sent1[$l][1] ?? 0) === $v && ($sent1[$l][2] ?? 0) === ($run['written'][$l] ?? -1);
        }
        check($run['skipped'] === 0 && $okSent, "{$code}: the worker writes every language; customers are sent the new v{$v} (the newest row is the highest number)", [$run, $sent1]);
        check(AliasPublisher::groupPublishedVersion($other, $first, $db) === $v && AliasPublisher::nextGroupVersion($row($other), $db) === $v + 1,
            "{$code}: asked through another member, the group is at v{$v}; its next sheet is v" . ($v + 1));
        $again = $work($items, $code);
        check($again['written'] === [] && $again['skipped'] === count($mine($items, $code)),
            "{$code}: the same work items run again are all skipped (superseded over the group)", $again);
    }
    $e = BP::computeEligibleFinishedGoods($db);
    $due = [];
    foreach (['eligible', 'incomplete'] as $k) {
        foreach ($e[$k] as $x) {
            if (in_array((string) $x['product_code'], ['ZZAGA', 'ZZAGB', 'ZZAGC'], true)) {
                $due[] = $k . ' ' . $x['product_code'];
            }
        }
    }
    $plans = array_intersect_key(BP::aliasRepublishAll($db), array_flip(['ZZAGA', 'ZZAGB', 'ZZAGC']));
    check($due === [] && $plans === [], 'the next hour: nothing due for A, B or C (no loop)', [$due, $plans]);
    // A's sheets sit under ZZAGA-50 but print ZZAGA-3G's description: the SDS page heads the card
    // and FG SDS Lookup shows the row with that description, not ZZAGA-50's.
    $lookA = array_values(array_filter(\SDS\Models\FinishedGood::lookupAllAliases('ZZAGA')['rows'] ?? [],
        static fn(array $r): bool => isset($r['alias_id']) && str_starts_with((string) ($r['customer_code'] ?? ''), 'ZZAGA')));
    check(AliasPublisher::printedDescription($row($a50), $db) === 'Desc ZZAGA-3G' && AliasPublisher::printedDescription($row($a3g), $db) === 'Desc ZZAGA-3G'
        && count($lookA) === 1 && ($lookA[0]['description'] ?? null) === 'Desc ZZAGA-3G' && (int) ($lookA[0]['ver_' . $first] ?? 0) === 4,
        'the SDS page and FG SDS Lookup show the description the sheet prints (the first member\'s), not the sheet owner\'s', $lookA);

    echo "\nE. A run stopped after the first language\n";
    $fe  = $fg('ZZAGE', $old);
    $e50 = $alias('ZZAGE-50', 'ZZAGE');
    $sheets(['finished_good_id' => $fe], $e50, 3, 'ZZAGE-50', '2026-10-19 08:01:00');
    $e3g = $alias('ZZAGE-3G', 'ZZAGE');
    $e      = BP::computeEligibleFinishedGoods($db);
    $itemsE = BP::buildWorkItems($db, [], [], $languages, $mine($e['incomplete'], 'ZZAGE'), []);
    check($aliasItems($itemsE, 'ZZAGE') === $want('ZZAGE', $e50, 4, 'Desc ZZAGE-3G', $languages), 'the run: v4 under ZZAGE-50', $aliasItems($itemsE, 'ZZAGE'));
    $work($itemsE, 'ZZAGE', $first);   // stopped after the first language
    $rest = array_values(array_diff($languages, [$first]));
    check(!isset(BP::aliasRepublishAll($db)['ZZAGE']), 'its newest sheet prints the group\'s code now: no longer in the plan');
    $e    = BP::computeEligibleFinishedGoods($db);
    $incE = $mine($e['incomplete'], 'ZZAGE');
    $itemsE2 = BP::buildWorkItems($db, [], [], $languages, $incE, []);
    check(count($incE) === 1 && $aliasItems($itemsE2, 'ZZAGE') === $want('ZZAGE', $e50, 4, 'Desc ZZAGE-3G', $rest),
        'the next run completes the other languages at v4 under ZZAGE-50 (the group is judged over every member)', [$incE, $aliasItems($itemsE2, 'ZZAGE')]);
    $work($itemsE2, 'ZZAGE');
    $sentE = $sent($e3g);
    check(array_map(static fn(array $s): string => $s[0] . ' v' . $s[1], $sentE) === array_fill_keys($languages, $e50 . ' v4'), 'every language is sent at v4', $sentE);
    $e = BP::computeEligibleFinishedGoods($db);
    check($mine($e['incomplete'], 'ZZAGE') === [] && $mine($e['eligible'], 'ZZAGE') === [], 'then nothing is due (no loop)');

    echo "\nR. Resale: bulk publish and the SDS page\n";
    $rmR = $rm('ZZAGR', $old);
    $r50 = $alias('ZZAGR-50', 'ZZAGR');   // the lowest id
    $r3g = $alias('ZZAGR-3G', 'ZZAGR');   // the first by code
    $r80 = $alias('ZZAGR-80', 'ZZAGR');
    // Sheets written before this fix: v3 under ZZAGR-50, then v2 (newer rows) under ZZAGR-80.
    $sheets(['raw_material_id' => $rmR], $r50, 3, 'ZZAGR', '2026-10-19 08:01:00');
    $sheets(['raw_material_id' => $rmR], $r80, 2, 'ZZAGR', '2026-10-19 08:02:00');
    $itemsR = BP::buildWorkItems($db, [], [['rm_id' => $rmR, 'base_code' => 'ZZAGR', 'alias_representative' => true]], $languages);
    check($aliasItems($itemsR, 'ZZAGR') === $want('ZZAGR', $r80, 4, 'Desc ZZAGR-3G', $languages),
        'bulk publish: v4 (one above the group\'s v3), under ZZAGR-80 (the newest sheet\'s member), the first member\'s description (was v1 under ZZAGR-3G)', $aliasItems($itemsR, 'ZZAGR'));
    $gen   = new \SDS\Services\SDSGenerator();
    $baseR = $gen->computeBaseForResaleRawMaterial($rmR);
    $ldR   = [];
    foreach ($languages as $l) {
        $ldR[$l] = $gen->generateFromBase($baseR, $l);
    }
    $pub = new ReflectionMethod(\SDS\Controllers\SDSController::class, 'publishResaleAliases');
    $pub->setAccessible(true);
    $nR = (int) $pub->invoke(new \SDS\Controllers\SDSController(), $rmR, 'ZZAGR', $ldR, 'ZZAG test publish', PublishClock::nowUtc(), $db);
    $rowsR = $db->fetchAll("SELECT alias_id, version, JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.product_code')) AS code,
                                   JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.description')) AS descr
                              FROM sds_versions WHERE alias_id IN (?, ?, ?) AND change_summary = 'ZZAG test publish'", [$r50, $r3g, $r80]);
    $gotR = array_values(array_unique(array_map(static fn(array $r): string => $r['alias_id'] . ' v' . $r['version'] . ' ' . $r['code'] . ' ' . $r['descr'], $rowsR)));
    check($nR === count($languages) && count($rowsR) === count($languages) && $gotR === ["{$r80} v4 ZZAGR Desc ZZAGR-3G"],
        'SDS page (resale): v4 under ZZAGR-80, printing the first member\'s description (was under ZZAGR-50, the lowest id, with its description)', [$nR, $gotR]);
    $sentR = $sent($r3g);
    check(array_map(static fn(array $s): string => $s[0] . ' v' . $s[1], $sentR) === array_fill_keys($languages, $r80 . ' v4'), 'customers are sent the new v4', $sentR);

    echo "\nP, U. The SDS page and SDS Update Required (finished goods)\n";
    foreach (['P' => ['ZZAGP', 'publishAliases', \SDS\Controllers\SDSController::class], 'U' => ['ZZAGU', 'publishAliasSDSs', \SDS\Controllers\SDSUpdateController::class]] as $tag => [$code, $method, $class]) {
        $fId = $fg($code, $old);
        $m50 = $alias($code . '-50', $code);
        $sheets(['finished_good_id' => $fId], $m50, 3, $code, '2026-10-19 08:01:00');
        $m3g  = $alias($code . '-3G', $code);
        $base = $gen->computeBase($fId);
        $ld   = [];
        foreach ($languages as $l) {
            $ld[$l] = $gen->generateFromBase($base, $l);
        }
        $call = new ReflectionMethod($class, $method);
        $call->setAccessible(true);
        $now = PublishClock::nowUtc();
        if ($tag === 'P') {
            $call->invoke(new $class(), ['id' => $fId, 'product_code' => $code], $ld, 'ZZAG test publish', $now, $db);
        } else {
            $call->invoke(new $class(), ['id' => $fId, 'product_code' => $code], $ld, $now, $db, null);
        }
        $rows = $db->fetchAll("SELECT alias_id, version, JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.product_code')) AS code,
                                      JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.description')) AS descr
                                 FROM sds_versions WHERE alias_id IN (?, ?) AND version <> 3", [$m50, $m3g]);
        $got = array_values(array_unique(array_map(static fn(array $r): string => $r['alias_id'] . ' v' . $r['version'] . ' ' . $r['code'] . ' ' . $r['descr'], $rows)));
        check(count($rows) === count($languages) && $got === ["{$m50} v4 {$code} Desc {$code}-3G"],
            ($tag === 'P' ? 'SDS page' : 'SDS Update Required') . ": v4 under {$code}-50 (was v1 under {$code}-3G), every language", $got);
        $sentM = $sent($m3g);
        check(array_map(static fn(array $s): string => $s[0] . ' v' . $s[1], $sentM) === array_fill_keys($languages, $m50 . ' v4'), "{$code}: customers are sent the new v4", $sentM);
    }

    // What the senders send, as "alias id vN" per language.
    $sentV = static fn(int $aliasId): array => array_map(static fn(array $s): string => $s[0] . ' v' . $s[1], $sent($aliasId));
    // Nothing due for $code the next hour, and no plan for it.
    $quiet = static function (string $code) use ($db, $mine): array {
        $e   = BP::computeEligibleFinishedGoods($db);
        $due = array_merge($mine($e['eligible'], $code), $mine($e['incomplete'], $code));
        return [$due, BP::aliasRepublishAll($db)[$code] ?? null];
    };

    echo "\nM. Two groups merged by a list change; the newer group's sheets carry the lower number (C's mirror)\n";
    $fm   = $fg('ZZAGM', $old);
    $g50  = $alias('ZZAGM-50', 'ZZAGM');
    $g330 = $alias('ZZAGM-330', 'ZZAGM');
    $db->query("UPDATE aliases SET customer_code_base = 'ZZAGM-330' WHERE id = ?", [$g330]);   // its own group before -330 was listed
    $sheets(['finished_good_id' => $fm], $g330, 5, 'ZZAGM-330', '2026-10-19 08:01:00');
    $sheets(['finished_good_id' => $fm], $g50, 2, 'ZZAGM', '2026-10-19 08:02:00');
    check($sentV($g330) === array_fill_keys($languages, $g330 . ' v5'), 'before the merge, ZZAGM-330\'s customers get v5', $sentV($g330));
    PE::refreshAliasBases($db, PE::list($db), false, [$g50, $g330]);
    check(array_map(static fn(array $r): int => (int) $r['id'], AliasPublisher::group($row($g50), $db)) === [$g330, $g50]
        && (BP::aliasRepublishAll($db)['ZZAGM'] ?? null) === [$g330 => 'number'],
        'merged: the newest sheet (ZZAGM-50\'s v2) is below the group\'s v5, so the plan publishes the group again (it prints the right code)', BP::aliasRepublishAll($db)['ZZAGM'] ?? null);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incM = $mine($e['incomplete'], 'ZZAGM');
    $itemsM = BP::buildWorkItems($db, [], [], $languages, $incM, []);
    check(count($incM) === 1 && $incM[0]['missing'] === [] && $aliasItems($itemsM, 'ZZAGM') === $want('ZZAGM', $g50, 6, 'Desc ZZAGM-330', $languages),
        'the completion: v6 in every language, under ZZAGM-50 (its sheets are the newest), with the first member\'s description', [$incM, $aliasItems($itemsM, 'ZZAGM')]);
    $work($itemsM, 'ZZAGM');
    check($sentV($g330) === array_fill_keys($languages, $g50 . ' v6') && $quiet('ZZAGM') === [[], null],
        'ZZAGM-330\'s customers get v6 (not v2 after v5); then nothing is due (no loop)', [$sentV($g330), $quiet('ZZAGM')]);

    echo "\nL. Groups numbered per alias before this fix (a newest v1 next to an older v3)\n";
    // L1: the base's run (v2) stopped after the first language; before this fix it wrote v1 under
    // ZZAGL-3G (sorts first) next to ZZAGL-50's v3 from the previous product version.
    $fl  = $fg('ZZAGL', $old);
    $db->query("UPDATE sds_versions SET version = 1, published_at = '2026-06-01 00:00:00' WHERE finished_good_id = ? AND alias_id IS NULL AND language <> ?", [$fl, $first]);
    $l50 = $alias('ZZAGL-50', 'ZZAGL');
    $sheets(['finished_good_id' => $fl], $l50, 3, 'ZZAGL', '2026-06-01 08:00:00');
    $l3g = $alias('ZZAGL-3G', 'ZZAGL');
    $sheets(['finished_good_id' => $fl], $l3g, 1, 'ZZAGL', '2026-10-19 08:01:00', [$first]);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incL = $mine($e['incomplete'], 'ZZAGL');
    $rest = array_values(array_diff($languages, [$first]));
    $itemsL = BP::buildWorkItems($db, [], [], $languages, $incL, []);
    $baseL  = array_values(array_map(static fn(array $it): string => $it['language'] . ' v' . $it['version'],
        array_filter($itemsL, static fn(array $it): bool => ($it['product_code'] ?? '') === 'ZZAGL' && !isset($it['alias_id']))));
    sort($baseL);
    $wantBaseL = array_map(static fn(string $l): string => $l . ' v2', $rest);
    sort($wantBaseL);
    check((BP::aliasRepublishAll($db)['ZZAGL'] ?? null) === [$l3g => 'number'] && count($incL) === 1 && $incL[0]['missing'] === $rest
        && $baseL === $wantBaseL
        && $aliasItems($itemsL, 'ZZAGL') === $want('ZZAGL', $l3g, 4, 'Desc ZZAGL-3G', $languages),
        'L1 run stopped after the first language: the base\'s other languages at v2, and the alias group at v4 in EVERY language (was: nothing, so the other languages kept ZZAGL-50\'s sheets of the previous product version)',
        [$incL, $baseL, $aliasItems($itemsL, 'ZZAGL')]);
    $work($itemsL, 'ZZAGL');
    check($sentV($l50) === array_fill_keys($languages, $l3g . ' v4') && $quiet('ZZAGL') === [[], null],
        'L1: every language is sent v4 from the current product version; then nothing is due', [$sentV($l50), $quiet('ZZAGL')]);
    // L2: such a group complete, and the admin deleted the newest (v1) sheet of one language.
    $fn  = $fg('ZZAGN', $old);
    $n50 = $alias('ZZAGN-50', 'ZZAGN');
    $sheets(['finished_good_id' => $fn], $n50, 3, 'ZZAGN', '2026-06-01 08:00:00');
    $n3g = $alias('ZZAGN-3G', 'ZZAGN');
    $nIds = $sheets(['finished_good_id' => $fn], $n3g, 1, 'ZZAGN', '2026-10-19 08:01:00');
    $db->query('UPDATE sds_versions SET is_deleted = 1 WHERE id = ?', [$nIds[$rest[0]]]);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incN = $mine($e['incomplete'], 'ZZAGN');
    $itemsN = BP::buildWorkItems($db, [], [], $languages, $incN, []);
    check((BP::aliasRepublishAll($db)['ZZAGN'] ?? null) === [$n3g => 'number'] && count($incN) === 1
        && $aliasItems($itemsN, 'ZZAGN') === $want('ZZAGN', $n3g, 4, 'Desc ZZAGN-3G', $languages),
        'L2 a deleted newest sheet: the group is published again at v4 in every language (was: nothing; that language sent ZZAGN-50\'s older sheet)', [$incN, $aliasItems($itemsN, 'ZZAGN')]);
    // L3: such a group complete; a send comes before the next bulk run (AliasPublisher::ensurePublished()).
    $fs  = $fg('ZZAGS', $old);
    $s50 = $alias('ZZAGS-50', 'ZZAGS');
    $sheets(['finished_good_id' => $fs], $s50, 3, 'ZZAGS', '2026-06-01 08:00:00');
    $s3g = $alias('ZZAGS-3G', 'ZZAGS');
    $sheets(['finished_good_id' => $fs], $s3g, 1, 'ZZAGS', '2026-10-19 08:01:00');
    check((BP::aliasRepublishAll($db)['ZZAGS'] ?? null) === [$s3g => 'number'], 'L3 the plan names it (the next run publishes it again)');
    $pdfDir = \SDS\Core\App::basePath() . '/public/generated-pdfs';
    if (!is_dir($pdfDir)) {
        @mkdir($pdfDir, 0775, true);
    }
    foreach ($languages as $l) {   // the v1 sheets' PDFs (ensurePublished() sends only what is on disk)
        $f = $pdfDir . '/ZZAGS_v1' . sds_language_suffix($l) . '.pdf';
        if (!is_file($f) && file_put_contents($f, "%PDF-1.4\n% ZZAG test placeholder\n") !== false) {
            $tmpFiles[] = $f;
        }
    }
    $groupS = "SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$s50}, {$s3g})";
    $beforeS = (int) $db->fetch($groupS)['n'];
    $errS = null;
    try {
        $gotS = AliasPublisher::ensurePublished($s50, null, 'ZZAG test send', $db);
    } catch (\Throwable $ex) {
        $gotS = [];
        $errS = $ex->getMessage();
    }
    check($errS === null && array_map(static fn(array $r): string => $r['alias_id'] . ' v' . $r['version'], $gotS) === array_fill_keys($languages, $s3g . ' v4'),
        'L3 a send publishes the group again first: v4 under ZZAGS-3G in every language, and sends it (was: v1)', $errS ?? $gotS);
    $afterS = (int) $db->fetch($groupS)['n'];
    AliasPublisher::ensurePublished($s3g, null, 'ZZAG test send', $db);
    AliasPublisher::ensurePublished($s50, null, 'ZZAG test send', $db);
    check($afterS === $beforeS + count($languages) && (int) $db->fetch($groupS)['n'] === $afterS && !isset(BP::aliasRepublishAll($db)['ZZAGS']),
        'L3 published once: the next sends publish nothing and the plan is empty', [$beforeS, $afterS]);

    echo "\nX. The next number and the sheet owner, edge cases\n";
    $fx  = $fg('ZZAGX', $old);
    $x50 = $alias('ZZAGX-50', 'ZZAGX');
    $sheets(['finished_good_id' => $fx], $x50, 4, 'ZZAGX', '2026-10-19 08:01:00');
    $xDel = $sheets(['finished_good_id' => $fx], $x50, 5, 'ZZAGX', '2026-10-19 08:02:00');
    $db->query('UPDATE sds_versions SET is_deleted = 1 WHERE id IN (' . implode(',', $xDel) . ')');   // Admin > SDS Versions
    $x3g = $alias('ZZAGX-3G', 'ZZAGX');
    $nx  = AliasPublisher::nextWrite($row($x3g), $db);
    check($nx['version'] === 6 && $nx['alias_id'] === $x50 && !isset(BP::aliasRepublishAll($db)['ZZAGX']),
        'a soft-deleted v5 still counts: the next sheet is v6 (never a second v5); the deleted sheets do not make the plan republish', $nx['version']);
    $fy  = $fg('ZZAGY', $old);
    $y50 = $alias('ZZAGY-50', 'ZZAGY');
    $sheets(['finished_good_id' => $fy], $y50, 3, 'ZZAGY', '2026-10-19 08:01:00');
    $y3g = $alias('ZZAGY-3G', 'ZZAGY');
    $yIds = $sheets(['finished_good_id' => $fy], $y3g, 4, 'ZZAGY', '2026-10-19 08:02:00');
    $db->query('UPDATE sds_versions SET pdf_path = NULL WHERE id IN (' . implode(',', $yIds) . ')');   // no PDF (the senders skip them)
    $ny = AliasPublisher::nextWrite($row($y3g), $db);
    check($ny['alias_id'] === $y50 && $ny['version'] === 5,
        'the sheet owner is the member holding the newest sheet WITH a PDF (ZZAGY-50), not a newer row without one; the number still counts it (v5)', [$ny['alias_id'], $ny['version']]);

    echo "\nQ. The newest sheet level with another member's (reviewers, 2026-12-17)\n";
    // Q1: the base's run (v2) stopped after the first language; before the fix it wrote v1 under
    // ZZAGQ-3G (sorts first) next to ZZAGQ-50's v1 of the previous product version (June).
    $fq  = $fg('ZZAGQ', $old);
    $db->query("UPDATE sds_versions SET version = 1, published_at = '2026-06-01 00:00:00' WHERE finished_good_id = ? AND alias_id IS NULL AND language <> ?", [$fq, $first]);
    $q50 = $alias('ZZAGQ-50', 'ZZAGQ');
    $sheets(['finished_good_id' => $fq], $q50, 1, 'ZZAGQ', '2026-06-01 08:01:00');
    $q3g = $alias('ZZAGQ-3G', 'ZZAGQ');
    $sheets(['finished_good_id' => $fq], $q3g, 1, 'ZZAGQ', '2026-10-19 08:01:00', [$first]);
    $rest  = array_values(array_diff($languages, [$first]));
    $sentQ = $sentV($q50);
    check(($sentQ[$first] ?? null) === $q3g . ' v1' && ($sentQ[$rest[0]] ?? null) === $q50 . ' v1' && AliasPublisher::newestIsNumberedLower(AliasPublisher::publishedRows($row($q50), $db)),
        'Q1 before: the other languages send ZZAGQ-50\'s v1 of the previous product version; the send-time check sees it', $sentQ);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incQ = $mine($e['incomplete'], 'ZZAGQ');
    $itemsQ = BP::buildWorkItems($db, [], [], $languages, $incQ, []);
    check((BP::aliasRepublishAll($db)['ZZAGQ'] ?? null) === [$q3g => 'number'] && count($incQ) === 1 && $incQ[0]['missing'] === $rest
        && $aliasItems($itemsQ, 'ZZAGQ') === $want('ZZAGQ', $q3g, 2, 'Desc ZZAGQ-3G', $languages),
        'Q1: \'number\'; the alias group at v2 in EVERY language under ZZAGQ-3G (was: nothing; the plan was empty)', [BP::aliasRepublishAll($db)['ZZAGQ'] ?? null, $incQ, $aliasItems($itemsQ, 'ZZAGQ')]);
    $work($itemsQ, 'ZZAGQ');
    check($sentV($q50) === array_fill_keys($languages, $q3g . ' v2') && $quiet('ZZAGQ') === [[], null] && !AliasPublisher::newestIsNumberedLower(AliasPublisher::publishedRows($row($q50), $db)),
        'Q1: every language is sent v2 of the current product version; then nothing is due (no loop)', [$sentV($q50), $quiet('ZZAGQ')]);
    // Q2: both members complete at v1 (ZZAGK-50 in June, ZZAGK-3G with the current version); the admin deletes one language of ZZAGK-3G.
    $fk  = $fg('ZZAGK', $old);
    $k50 = $alias('ZZAGK-50', 'ZZAGK');
    $sheets(['finished_good_id' => $fk], $k50, 1, 'ZZAGK', '2026-06-01 08:01:00');
    $k3g = $alias('ZZAGK-3G', 'ZZAGK');
    $kIds = $sheets(['finished_good_id' => $fk], $k3g, 1, 'ZZAGK', '2026-10-19 08:01:00');
    check((BP::aliasRepublishAll($db)['ZZAGK'] ?? null) === [$k3g => 'number'],
        'Q2: two members at v1 is flagged once already (a deleted or missing language would send the other member\'s v1)', BP::aliasRepublishAll($db)['ZZAGK'] ?? null);
    $db->query('UPDATE sds_versions SET is_deleted = 1 WHERE id = ?', [$kIds[$rest[0]]]);   // Admin > SDS Versions
    check(($sentV($k50)[$rest[0]] ?? null) === $k50 . ' v1' && AliasPublisher::newestIsNumberedLower(AliasPublisher::publishedRows($row($k50), $db)),
        'Q2 after the delete: that language would send ZZAGK-50\'s June v1; the send-time check sees it', $sentV($k50));
    $e    = BP::computeEligibleFinishedGoods($db);
    $incK = $mine($e['incomplete'], 'ZZAGK');
    $itemsK = BP::buildWorkItems($db, [], [], $languages, $incK, []);
    check((BP::aliasRepublishAll($db)['ZZAGK'] ?? null) === [$k3g => 'number'] && count($incK) === 1 && $incK[0]['missing'] === []
        && $aliasItems($itemsK, 'ZZAGK') === $want('ZZAGK', $k3g, 2, 'Desc ZZAGK-3G', $languages),
        'Q2: the group at v2 in every language under ZZAGK-3G (was: nothing due; the deleted language sent the June v1)', [$incK, $aliasItems($itemsK, 'ZZAGK')]);
    $work($itemsK, 'ZZAGK');
    check($sentV($k50) === array_fill_keys($languages, $k3g . ' v2') && $quiet('ZZAGK') === [[], null],
        'Q2: every language is sent v2, the deleted language published again; then nothing is due (no loop)', [$sentV($k50), $quiet('ZZAGK')]);

    echo "\nV. An alias the CMS re-points to another product\n";
    $fv  = $fg('ZZAGV', $old);
    $fw  = $fg('ZZAGW', $old);
    $z50 = $alias('ZZAGZ-50', 'ZZAGV');
    $sheets(['finished_good_id' => $fv], $z50, 3, 'ZZAGZ', '2026-10-19 08:01:00');
    check($sentV($z50) === array_fill_keys($languages, $z50 . ' v3') && $quiet('ZZAGV') === [[], null], 'before: ZZAGZ-50 is sent v3 of ZZAGV; nothing due');
    // The CMS sync upserts the alias by its code: ReplacedBy now points at ZZAGW.
    $db->query("UPDATE aliases SET internal_code = 'ZZAGW', internal_code_base = 'ZZAGW' WHERE id = ?", [$z50]);
    $lookZ = static function () use ($first): array {
        $rows = array_values(array_filter(\SDS\Models\FinishedGood::lookupAllAliases('ZZAGZ')['rows'] ?? [],
            static fn(array $r): bool => isset($r['alias_id']) && str_starts_with((string) ($r['customer_code'] ?? ''), 'ZZAGZ')));
        return array_map(static fn(array $r): ?int => isset($r['ver_' . $first]) ? (int) $r['ver_' . $first] : null, $rows);
    };
    check(AliasPublisher::currentSource($row($z50), $db) === ['fg' => $fw, 'rm' => null] && $sentV($z50) === [] && $lookZ() === [null],
        're-pointed: ZZAGV\'s v3 is not ZZAGZ-50\'s sheet any more (not sent, FG SDS Lookup offers none); was: sent ZZAGV\'s v3', [$sentV($z50), $lookZ()]);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incW = $mine($e['incomplete'], 'ZZAGW');
    $itemsW = BP::buildWorkItems($db, [], [], $languages, $incW, []);
    check((BP::aliasRepublishAll($db)['ZZAGW'] ?? null) === [$z50 => 'source'] && count($incW) === 1 && $incW[0]['missing'] === []
        && $aliasItems($itemsW, 'ZZAGW') === $want('ZZAGZ', $z50, 4, 'Desc ZZAGZ-50', $languages) && $quiet('ZZAGV') === [[], null],
        'bulk publish: \'source\'; ZZAGW is completed with ZZAGZ at v4 (above the old v3) in every language (was: nothing due)', [BP::aliasRepublishAll($db)['ZZAGW'] ?? null, $incW, $aliasItems($itemsW, 'ZZAGW')]);
    $work($itemsW, 'ZZAGW');
    $srcZ = $db->fetchAll("SELECT DISTINCT finished_good_id FROM sds_versions WHERE alias_id = ? AND version = 4", [$z50]);
    check($sentV($z50) === array_fill_keys($languages, $z50 . ' v4') && array_map('intval', array_column($srcZ, 'finished_good_id')) === [$fw]
        && $quiet('ZZAGW') === [[], null] && $lookZ() === [4],
        'customers get v4 made from ZZAGW; FG SDS Lookup shows it; then nothing is due (no loop)', [$sentV($z50), $quiet('ZZAGW'), $lookZ()]);
    // A send first (AliasPublisher::ensurePublished(), a real publish from the new product).
    $t50 = $alias('ZZAGT-50', 'ZZAGV');
    $sheets(['finished_good_id' => $fv], $t50, 2, 'ZZAGT', '2026-10-19 08:01:00');
    $db->query("UPDATE aliases SET internal_code = 'ZZAGW', internal_code_base = 'ZZAGW' WHERE id = ?", [$t50]);
    $errT = null;
    try {
        $gotT = AliasPublisher::ensurePublished($t50, null, 'ZZAG test send', $db);
    } catch (\Throwable $ex) {
        $gotT = [];
        $errT = $ex->getMessage();
    }
    $gotTs = array_map(static fn(array $r): string => $r['alias_id'] . ' v' . $r['version'] . ' fg' . $r['finished_good_id'], $gotT);
    $countT = "SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id = {$t50}";
    $beforeT = (int) $db->fetch($countT)['n'];
    AliasPublisher::ensurePublished($t50, null, 'ZZAG test send', $db);
    check($errT === null && $gotTs === array_fill_keys($languages, $t50 . ' v3 fg' . $fw) && (int) $db->fetch($countT)['n'] === $beforeT,
        'a send publishes the re-pointed alias from ZZAGW first (v3, above ZZAGV\'s v2) and sends it; the next send publishes nothing', $errT ?? $gotTs);
    // Re-pointed to a code with no product: no sheet to send; the send says why.
    $o50 = $alias('ZZAGO-50', 'ZZAGV');
    $sheets(['finished_good_id' => $fv], $o50, 1, 'ZZAGO', '2026-10-19 08:01:00');
    $db->query("UPDATE aliases SET internal_code = 'ZZAGNONE', internal_code_base = 'ZZAGNONE' WHERE id = ?", [$o50]);
    $errO = null;
    try {
        AliasPublisher::ensurePublished($o50, null, 'ZZAG test send', $db);
    } catch (\Throwable $ex) {
        $errO = $ex->getMessage();
    }
    check(AliasPublisher::publishedRows($row($o50), $db) === [] && $errO !== null && str_contains($errO, 'does not resolve')
        && !isset(BP::aliasRepublishAll($db)['ZZAGNONE']),
        'pointing at nothing: ZZAGV\'s sheet is not sent; the send is refused with the reason; the plan does not list it (bulk publish cannot publish it)', $errO);

    echo "\nT. A pack size re-pointed into a group that has sheets of the new product (reviewer, 2026-12-17)\n";
    // Numbers at send time: the newest current-product sheet, judged with another product's numbers.
    $lowerNow = static fn(int $aliasId): bool => AliasPublisher::newestIsNumberedLower(AliasPublisher::publishedRows($row($aliasId), $db),
        AliasPublisher::otherSourceHighest(AliasPublisher::groupSheets($row($aliasId), $db), AliasPublisher::currentSource($row($aliasId), $db)));
    // T2: ZZAGDT-3G had v5 of ZZAGD1 (June); ZZAGDT-50 has v2 of ZZAGD2 (October); the CMS re-points -3G to ZZAGD2.
    $fd1 = $fg('ZZAGD1', $old);
    $fd2 = $fg('ZZAGD2', $old);
    $d3g = $alias('ZZAGDT-3G', 'ZZAGD1');
    $sheets(['finished_good_id' => $fd1], $d3g, 5, 'ZZAGDT', '2026-06-01 08:01:00');
    $d50 = $alias('ZZAGDT-50', 'ZZAGD2');
    $sheets(['finished_good_id' => $fd2], $d50, 2, 'ZZAGDT', '2026-10-19 08:01:00');
    check($sentV($d3g) === array_fill_keys($languages, $d3g . ' v5'), 'T2 before: ZZAGDT-3G\'s customers get v5 of ZZAGD1', $sentV($d3g));
    $db->query("UPDATE aliases SET internal_code = 'ZZAGD2', internal_code_base = 'ZZAGD2' WHERE id = ?", [$d3g]);
    check($sentV($d3g) === array_fill_keys($languages, $d50 . ' v2') && $lowerNow($d3g) && (BP::aliasRepublishAll($db)['ZZAGD2'] ?? null) === [$d3g => 'number'],
        'T2 re-pointed: the group\'s v2 is below the old product\'s v5: the send-time check and the plan see it (\'number\'; was: nothing, v2 after v5)', [$sentV($d3g), BP::aliasRepublishAll($db)['ZZAGD2'] ?? null]);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incD = $mine($e['incomplete'], 'ZZAGD2');
    $itemsD = BP::buildWorkItems($db, [], [], $languages, $incD, []);
    check(count($incD) === 1 && $aliasItems($itemsD, 'ZZAGD2') === $want('ZZAGDT', $d50, 6, 'Desc ZZAGDT-3G', $languages),
        'T2: the group at v6 (above every product\'s numbers) in every language under ZZAGDT-50', [$incD, $aliasItems($itemsD, 'ZZAGD2')]);
    $wD = $work($itemsD, 'ZZAGD2');
    check(count($wD['written']) === count($languages) && $wD['skipped'] === 0 && $sentV($d3g) === array_fill_keys($languages, $d50 . ' v6')
        && $quiet('ZZAGD2') === [[], null] && !$lowerNow($d3g) && !$lowerNow($d50),
        'T2: written (the worker does not skip it); every language is sent v6; then nothing is due (no loop)', [$wD, $sentV($d3g), $quiet('ZZAGD2')]);
    // T3: as T2, and the admin deleted one language of the group's current v2.
    $ff1 = $fg('ZZAGF1', $old);
    $ff2 = $fg('ZZAGF2', $old);
    $f3g = $alias('ZZAGFT-3G', 'ZZAGF1');
    $sheets(['finished_good_id' => $ff1], $f3g, 5, 'ZZAGFT', '2026-06-01 08:01:00');
    $f50 = $alias('ZZAGFT-50', 'ZZAGF2');
    $fIds = $sheets(['finished_good_id' => $ff2], $f50, 2, 'ZZAGFT', '2026-10-19 08:01:00');
    $db->query("UPDATE aliases SET internal_code = 'ZZAGF2', internal_code_base = 'ZZAGF2' WHERE id = ?", [$f3g]);
    $db->query('UPDATE sds_versions SET is_deleted = 1 WHERE id = ?', [$fIds[$rest[0]]]);   // Admin > SDS Versions
    $e    = BP::computeEligibleFinishedGoods($db);
    $incF = $mine($e['incomplete'], 'ZZAGF2');
    $itemsF = BP::buildWorkItems($db, [], [], $languages, $incF, []);
    check((BP::aliasRepublishAll($db)['ZZAGF2'] ?? null) === [$f3g => 'number'] && count($incF) === 1
        && $aliasItems($itemsF, 'ZZAGF2') === $want('ZZAGFT', $f50, 6, 'Desc ZZAGFT-3G', $languages),
        'T3: \'number\'; v6 in every language (was: v2 in the deleted language, skipped by the worker every hour)', [$incF, $aliasItems($itemsF, 'ZZAGF2')]);
    $wF = $work($itemsF, 'ZZAGF2');
    check(count($wF['written']) === count($languages) && $sentV($f50) === array_fill_keys($languages, $f50 . ' v6') && $quiet('ZZAGF2') === [[], null],
        'T3: written; every language is sent v6, the deleted one too; then nothing is due (no loop)', [$wF, $sentV($f50), $quiet('ZZAGF2')]);
    // T4: ZZAGGT-50 had v1 of ZZAGG1 in every language (June); ZZAGGT-3G has v1 of ZZAGG2 in English only (a stopped run); -50 is re-pointed.
    $fg1 = $fg('ZZAGG1', $old);
    $fg2 = $fg('ZZAGG2', $old);
    $g50t = $alias('ZZAGGT-50', 'ZZAGG1');
    $sheets(['finished_good_id' => $fg1], $g50t, 1, 'ZZAGGT', '2026-06-01 08:01:00');
    $g3gt = $alias('ZZAGGT-3G', 'ZZAGG2');
    $sheets(['finished_good_id' => $fg2], $g3gt, 1, 'ZZAGGT', '2026-10-19 08:01:00', [$first]);
    $db->query("UPDATE aliases SET internal_code = 'ZZAGG2', internal_code_base = 'ZZAGG2' WHERE id = ?", [$g50t]);
    $e    = BP::computeEligibleFinishedGoods($db);
    $incG = $mine($e['incomplete'], 'ZZAGG2');
    $itemsG = BP::buildWorkItems($db, [], [], $languages, $incG, []);
    check((BP::aliasRepublishAll($db)['ZZAGG2'] ?? null) === [$g3gt => 'number'] && count($incG) === 1 && $lowerNow($g50t)
        && $aliasItems($itemsG, 'ZZAGG2') === $want('ZZAGGT', $g3gt, 2, 'Desc ZZAGGT-3G', $languages),
        'T4: \'number\'; v2 in every language under ZZAGGT-3G (was: v1 completions, skipped by the worker every hour)', [$incG, $aliasItems($itemsG, 'ZZAGG2')]);
    $wG = $work($itemsG, 'ZZAGG2');
    check(count($wG['written']) === count($languages) && $sentV($g50t) === array_fill_keys($languages, $g3gt . ' v2') && $quiet('ZZAGG2') === [[], null] && !$lowerNow($g50t),
        'T4: written; every language is sent v2 of ZZAGG2; then nothing is due (no loop)', [$wG, $sentV($g50t), $quiet('ZZAGG2')]);

    echo "\nW. Sends with the old product's PDFs on disk (AliasPublisher::ensurePublished())\n";
    // Placeholder PDFs for sheets written by the test (ensurePublished() sends only what is on disk).
    $onDisk = static function (array $ids) use ($db, &$tmpFiles): void {
        foreach ($ids as $id) {
            $f = \SDS\Core\App::basePath() . '/' . ltrim((string) $db->fetch('SELECT pdf_path FROM sds_versions WHERE id = ?', [$id])['pdf_path'], '/');
            if (!is_dir(dirname($f))) {
                @mkdir(dirname($f), 0775, true);
            }
            if (!is_file($f) && file_put_contents($f, "%PDF-1.4\n% ZZAG test placeholder\n") !== false) {
                $tmpFiles[] = $f;
            }
        }
    };
    $send = static function (int $aliasId) use ($db): array {
        try {
            return array_map(static fn(array $r): string => $r['alias_id'] . ' v' . $r['version'] . ' fg' . $r['finished_good_id'],
                AliasPublisher::ensurePublished($aliasId, null, 'ZZAG test send', $db));
        } catch (\Throwable $ex) {
            return ['error' => $ex->getMessage()];
        }
    };
    $rowsOf = static fn(int $aliasId): int => (int) $db->fetch('SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id = ?', [$aliasId])['n'];
    // (a) a plain re-point: ZZAGHT-50 had v3 of ZZAGH1 (on disk); now ZZAGH2.
    $fh1 = $fg('ZZAGH1', $old);
    $fh2 = $fg('ZZAGH2', $old);
    $h50 = $alias('ZZAGHT-50', 'ZZAGH1');
    $onDisk($sheets(['finished_good_id' => $fh1], $h50, 3, 'ZZAGHT', '2026-10-19 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAGH2', internal_code_base = 'ZZAGH2' WHERE id = ?", [$h50]);
    $gotH = $send($h50);
    $nH   = $rowsOf($h50);
    check($gotH === array_fill_keys($languages, $h50 . ' v4 fg' . $fh2) && $send($h50) === $gotH && $rowsOf($h50) === $nH,
        'W(a) re-pointed: the send publishes from ZZAGH2 at v4 and sends it (not ZZAGH1\'s v3 on disk); the next send publishes nothing', [$gotH, $nH, $rowsOf($h50)]);
    // (b) re-pointed, and the new product's v4 is there in one language only (a stopped run or a deleted language).
    $fi1 = $fg('ZZAGI1', $old);
    $fi2 = $fg('ZZAGI2', $old);
    $i50 = $alias('ZZAGIT-50', 'ZZAGI1');
    $onDisk($sheets(['finished_good_id' => $fi1], $i50, 3, 'ZZAGIT', '2026-10-19 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAGI2', internal_code_base = 'ZZAGI2' WHERE id = ?", [$i50]);
    $onDisk($sheets(['finished_good_id' => $fi2], $i50, 4, 'ZZAGIT', '2026-10-20 08:01:00', [$first]));
    $gotI = $send($i50);
    $nI   = $rowsOf($i50);
    check($gotI === array_fill_keys($languages, $i50 . ' v5 fg' . $fi2) && $send($i50) === $gotI && $rowsOf($i50) === $nI,
        'W(b) the other languages are never sent ZZAGI1\'s v3: every language from ZZAGI2 at v5; the next send publishes nothing', [$gotI, $nI, $rowsOf($i50)]);
    // (c) re-pointed and back (A, B, A): ZZAGJ1's v3, then ZZAGJ2's v4 (both on disk), then ZZAGJ1 again.
    $fj1 = $fg('ZZAGJ1', $old);
    $fj2 = $fg('ZZAGJ2', $old);
    $j50 = $alias('ZZAGJT-50', 'ZZAGJ1');
    $onDisk($sheets(['finished_good_id' => $fj1], $j50, 3, 'ZZAGJT', '2026-10-19 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAGJ2', internal_code_base = 'ZZAGJ2' WHERE id = ?", [$j50]);
    $onDisk($sheets(['finished_good_id' => $fj2], $j50, 4, 'ZZAGJT', '2026-10-20 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAGJ1', internal_code_base = 'ZZAGJ1' WHERE id = ?", [$j50]);
    check(AliasPublisher::newestFromOtherSource(AliasPublisher::groupSheets($row($j50), $db), ['fg' => $fj1, 'rm' => null]), 'W(c) the newest sheet is ZZAGJ2\'s');
    $gotJ = $send($j50);
    $nJ   = $rowsOf($j50);
    check($gotJ === array_fill_keys($languages, $j50 . ' v5 fg' . $fj1) && $send($j50) === $gotJ && $rowsOf($j50) === $nJ,
        'W(c) back to ZZAGJ1: published again from ZZAGJ1 at v5, above ZZAGJ2\'s v4 (not its own older v3); the next send publishes nothing', [$gotJ, $nJ, $rowsOf($j50)]);
    // (d) T2 at send time: ZZAG8T-3G's v5 of ZZAG81 (June) and the group's v2 of ZZAG82 under ZZAG8T-50 (October), all on disk.
    $f81 = $fg('ZZAG81', $old);
    $f82 = $fg('ZZAG82', $old);
    $k3g = $alias('ZZAG8T-3G', 'ZZAG81');
    $onDisk($sheets(['finished_good_id' => $f81], $k3g, 5, 'ZZAG8T', '2026-06-01 08:01:00'));
    $k50 = $alias('ZZAG8T-50', 'ZZAG82');
    $onDisk($sheets(['finished_good_id' => $f82], $k50, 2, 'ZZAG8T', '2026-10-19 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAG82', internal_code_base = 'ZZAG82' WHERE id = ?", [$k3g]);
    $gotK = $send($k3g);
    $nK   = $rowsOf($k50);
    check($gotK === array_fill_keys($languages, $k50 . ' v6 fg' . $f82) && $send($k3g) === $gotK && $send($k50) === $gotK && $rowsOf($k50) === $nK,
        'W(d) a send for the re-pointed ZZAG8T-3G publishes the group again at v6 first (was: v2, after its customers had v5); the next sends publish nothing', [$gotK, $nK, $rowsOf($k50)]);
    // (e) ZZAG9T-3G pointed at ZZAG92 and got v1 (numbered per alias before 2026-12-17), newer than the
    // group's v3 of ZZAG91 under ZZAG9T-50; the CMS points it at ZZAG91 again.
    $f91 = $fg('ZZAG91', $old);
    $f92 = $fg('ZZAG92', $old);
    $n50 = $alias('ZZAG9T-50', 'ZZAG91');
    $onDisk($sheets(['finished_good_id' => $f91], $n50, 3, 'ZZAG9T', '2026-10-19 08:01:00'));
    $n3g = $alias('ZZAG9T-3G', 'ZZAG92');
    $onDisk($sheets(['finished_good_id' => $f92], $n3g, 1, 'ZZAG9T', '2026-10-20 08:01:00'));
    $db->query("UPDATE aliases SET internal_code = 'ZZAG91', internal_code_base = 'ZZAG91' WHERE id = ?", [$n3g]);
    $gotN = $send($n50);
    $nN   = (int) $db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$n50}, {$n3g})")['n'];
    check($gotN === array_fill_keys($languages, $n50 . ' v4 fg' . $f91) && $send($n3g) === $gotN
        && (int) $db->fetch("SELECT COUNT(*) AS n FROM sds_versions WHERE alias_id IN ({$n50}, {$n3g})")['n'] === $nN,
        'W(e) the group\'s newest sheet is ZZAG92\'s v1: published again from ZZAG91 at v4 (newestFromOtherSource()), not its older v3; the next send publishes nothing', [$gotN, $nN]);

    echo "\nH. A finished good with a formula whose code is also a raw material's base\n";
    $f7  = $fg('ZZAG7', $old);
    $rm7 = $rm('ZZAG7-1', $old);   // a raw material whose code before the first hyphen is the finished good's code
    $a7  = $alias('ZZAG7A-50', 'ZZAG7');
    $sheets(['finished_good_id' => $f7], $a7, 3, 'ZZAG7A', '2026-10-19 08:01:00');
    $look7 = array_values(array_filter(\SDS\Models\FinishedGood::lookupAllAliases('ZZAG7A')['rows'] ?? [],
        static fn(array $r): bool => isset($r['alias_id']) && (int) $r['alias_id'] === $a7));
    check(\SDS\Services\AliasResolver::sourcesForBases($db, ['ZZAG7']) === ['ZZAG7' => ['fg' => $f7, 'rm' => null]]
        && AliasPublisher::currentSource($row($a7), $db) === ['fg' => $f7, 'rm' => null],
        'the formula path wins over the raw material ZZAG7-1, in the bulk and the single lookup', \SDS\Services\AliasResolver::sourcesForBases($db, ['ZZAG7']));
    check(!isset(BP::aliasRepublishAll($db)['ZZAG7']) && count(AliasPublisher::publishedRows($row($a7), $db)) === count($languages)
        && count($look7) === 1 && (int) ($look7[0]['ver_' . $first] ?? 0) === 3,
        'its alias sheets are its own: nothing planned, sent as they are, FG SDS Lookup shows v3', [BP::aliasRepublishAll($db)['ZZAG7'] ?? null, $look7]);
} finally {
    try {
        foreach ($db->fetchAll("SELECT s.pdf_path FROM sds_versions s JOIN aliases a ON a.id = s.alias_id WHERE a.customer_code LIKE 'ZZAG%' AND s.pdf_path IS NOT NULL") as $r) {
            $f = \SDS\Core\App::basePath() . '/' . ltrim((string) $r['pdf_path'], '/');
            if (str_contains(basename($f), 'ZZAG') && is_file($f) && filemtime($f) >= $started - 5) {
                $tmpFiles[] = $f;
            }
        }
    } catch (\Throwable $e) {
        echo '  (could not list the test PDFs: ' . $e->getMessage() . ")\n";
    }
    $pdo->rollBack();
    PE::resetCache();
    foreach (array_unique($tmpFiles) as $f) {
        @unlink($f);
    }
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM aliases WHERE customer_code LIKE 'ZZAG%'")['n'] ?? 0) === 0
    && !in_array('-330', PE::list($db), true), 'rolled back: no test rows left, the list as it was');
$left = array_values(array_filter(glob(\SDS\Core\App::basePath() . '/public/generated-pdfs/ZZAG*') ?: [], static fn(string $f): bool => filemtime($f) >= $started - 5));
check($left === [], 'no test PDF left on disk', $left);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
