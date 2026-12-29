#!/usr/bin/env php
<?php
/**
 * 2-year republish (owner, 2026-12-15) — live-DB test (needs config/config.php)
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZBPA*, ZZPL*, ZZBPQ*)
 * and the settings it changes disappear at the end, also on failure, and
 * other sessions never see them. With real SQL it checks:
 *   - 25 months old: a new version ('age_due'); 23 months: nothing;
 *   - scope: shipped in the last 3 years by its own code, a pack size, an
 *     alias or a private label custom code; a dormant product is left alone
 *     until it ships again;
 *   - due with missing languages (or a deleted language): a new version, not
 *     a completion; a deleted language of a young product: completed;
 *   - blocked (Rule 1, Rule 3, resale without composition): listed with the
 *     reason; inactive and No SDS required: nowhere;
 *   - the 2am email says what customers get, as the send path decides it
 *     (sends held for Rule 1, resale and an out-of-date Rule 3 product; the
 *     current SDS for Rule 3 due only by age and for a failed one);
 *   - a failure in the last 24 hours holds it (a private-label failure does
 *     not, nor does a failing completion of a language missing from the
 *     current version: that one runs every hour); one 25 hours old does not;
 *   - work items: base, alias and private-label items at MAX+1 with
 *     age_due; frozen private labels listed, never emitted;
 *   - no loop: after the new version, or an interrupted run, or a failure,
 *     nothing is due the next hour; with a blank company phone a due
 *     product emits nothing at all (a stale one still its private labels);
 *   - 0 = off; the upstream planner mode is the same with the rule on or off;
 *   - a stopped 2-year run is completed as a 2-year republish (age_due);
 *   - the frozen private-label query is one SIMPLE query (EXPLAIN);
 *   - Admin > SDS Versions Restore finds the sheet bulk publish published again.
 *
 * Run:
 *   sudo -u www-data php tests/Services/BulkPublishAgeLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;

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

if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZBPA%'")['n'] ?? 0) > 0) {
    echo "SKIP: products ZZBPA* already exist\n";
    exit(0);
}
foreach (['sds_publish_failures', 'private_label_items', 'shipment_detail'] as $t) {
    if ($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$t]) === null) {
        echo "SKIP: table {$t} missing (migrations not run)\n";
        exit(0);
    }
}
$hasNr     = \SDS\Models\RawMaterial::hasSdsNotRequiredColumn($db);
$hasResale = \SDS\Models\RawMaterial::hasIsResaleColumn($db);

$languages = \SDS\Core\App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
$first = BP::publishLanguageOrder($languages)[0];
$rest  = array_values(array_diff($languages, [$first]));
$lastL = end($rest) ?: $first;

$ago = static fn (string $rel): string => (new \DateTimeImmutable('@' . time()))->modify($rel)->format('Y-m-d H:i:s');
$d25 = $ago('-25 months');
$d23 = $ago('-23 months');
$d26 = $ago('-26 months');
$recent = $ago('-1 month');
$dormant = $ago('-4 years');
$old = '2020-01-01 00:00:00';

$setSetting = static function (string $key, string $value) use ($db): void {
    $db->query("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [$key, $value]);
};
$mine = static fn (array $list, string $key = 'product_code'): array => array_values(array_filter($list, static fn ($x) => preg_match('/^ZZ(BPA|PL|BPQ)/', (string) ($x[$key] ?? ''))));
$codes = static fn (array $list, string $key = 'product_code'): array => array_values(array_map(static fn ($x) => (string) $x[$key], $mine($list, $key)));
$byCode = static function (array $list, string $key = 'product_code'): array {
    $out = [];
    foreach ($list as $x) {
        $out[(string) ($x[$key] ?? '')] = $x;
    }
    return $out;
};

$pdo->beginTransaction();
try {
    $phone = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.emergency_phone'");
    if (trim((string) ($phone['value'] ?? '')) === '') {
        $setSetting('company.emergency_phone', '800-555-0100');
    }
    $setSetting('sds.max_sheet_age_months', '24');

    $uid = (int) $db->insert('users', ['username' => 'zz_bpa_' . bin2hex(random_bytes(3)), 'email' => 'zz_bpa_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'BPA reviewer']);
    $rm = function (string $code, bool $reviewed = true, array $extra = []) use ($db, $uid, $old): int {
        $id = (int) $db->insert('raw_materials', ['internal_code' => $code] + $extra);
        $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $id]);
        if ($reviewed) {
            $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $id, 'action' => 'update']);
        }
        return $id;
    };
    $rmOk  = $rm('ZZBPARM1');
    $rmNew = $rm('ZZBPARM2');
    $rmBad = $rm('ZZBPARMU', false);
    $fg = function (string $code, array $lines, int $active = 1) use ($db, $old): int {
        $id = (int) $db->insert('finished_goods', ['product_code' => $code, 'is_active' => $active]);
        $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $id]);
        $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1, 'created_at' => $old]);
        foreach ($lines as $l) {
            $db->insert('formula_lines', $l + ['formula_id' => $f, 'pct' => 50]);
        }
        return $id;
    };
    $sv = function (array $src, string $lang, int $ver, string $at, int $deleted = 0, ?string $summary = 'Bulk publish') use ($db): void {
        $db->insert('sds_versions', $src + ['language' => $lang, 'version' => $ver, 'status' => 'published', 'change_summary' => $summary,
            'published_at' => $at, 'is_deleted' => $deleted, 'effective_date' => substr($at, 0, 10)]);
    };
    // Every language of one version, the languages a few minutes apart (first language first).
    $sheets = function (array $src, int $ver, string $at, array $deleted = [], ?string $summary = 'Bulk publish') use ($sv, $languages): void {
        $t = strtotime($at . ' UTC');
        foreach (BP::publishLanguageOrder($languages) as $i => $l) {
            $sv($src, $l, $ver, gmdate('Y-m-d H:i:s', $t + 60 * $i), in_array($l, $deleted, true) ? 1 : 0, $summary);
        }
    };
    $cs = 990000000 + random_int(0, 9000000);
    $ship = function (string $itemCode, ?string $itemName, string $date) use ($db, &$cs): void {
        $db->insert('shipment_detail', ['item_code' => $itemCode, 'item_name' => $itemName, 'date_shipped' => $date,
            'ship_to' => 'ZZBPASHIP', 'qty_shipped' => 1, 'cms_changeset' => $cs++]);
    };
    $mfg = (int) $db->insert('manufacturers', ['name' => 'ZZ Private Label Co', 'emergency_phone' => '800-555-0199']);
    $pli = function (int $fgId, ?string $custom, int $auto = 1) use ($db, $mfg): int {
        return (int) $db->insert('private_label_items', ['manufacturer_id' => $mfg, 'finished_good_id' => $fgId, 'custom_code' => $custom, 'is_active' => 1, 'auto_republish' => $auto]);
    };

    // OLD: 25 months, shipped as a pack size; alias, an auto and a frozen private label.
    $oldFg = $fg('ZZBPAOLD', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $oldFg], 3, $d25);
    $sheets(['finished_good_id' => $oldFg], 2, $d26);
    $aOld = (int) $db->insert('aliases', ['customer_code' => 'ZZBPQOLD-5', 'internal_code' => 'ZZBPAOLD', 'internal_code_base' => 'ZZBPAOLD']);
    $sheets(['finished_good_id' => $oldFg, 'alias_id' => $aOld], 6, $d25);
    $plAuto = $pli($oldFg, 'ZZPLAUTO');
    $plFroz = $pli($oldFg, 'ZZPLFROZ', 0);
    foreach ($languages as $l) {
        $db->insert('private_label_sds', ['finished_good_id' => $oldFg, 'manufacturer_id' => $mfg, 'item_id' => $plFroz, 'language' => $l, 'version' => 1,
            'status' => 'published', 'published_at' => $d25, 'product_code' => 'ZZPLFROZ', 'source_fg_version' => 3]);
    }
    $ship('ZZBPAOLD-1G', null, $recent);

    // YNG: 23 months, shipped -> nothing.
    $yng = $fg('ZZBPAYNG', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $yng], 2, $d23);
    $ship('ZZBPAYNG', null, $recent);

    // DRM: 25 months, last shipped 4 years ago (dormant).
    $drm = $fg('ZZBPADRM', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $drm], 2, $d25);
    $ship('ZZBPADRM-5', null, $dormant);

    // ALS: shipped only under a hyphenated alias code; PLC only under a private label custom code with a pack size.
    $als = $fg('ZZBPAALS', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $als], 2, $d25);
    $db->insert('aliases', ['customer_code' => 'ZZBPQ-77', 'internal_code' => 'ZZBPAALS', 'internal_code_base' => 'ZZBPAALS']);
    $ship('ZZBPNOPE-1', 'ZZBPQ-77', $recent);
    $plc = $fg('ZZBPAPLC', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $plc], 2, $d25);
    $pli($plc, 'ZZPLC-77');
    $ship('ZZPLC-77-5', null, $recent);

    // INC: due, and its current version is missing languages; DL2: due, a language deleted.
    $inc = $fg('ZZBPAINC', [['raw_material_id' => $rmOk]]);
    $sv(['finished_good_id' => $inc], $first, 3, $d25);
    foreach ($rest as $l) { $sv(['finished_good_id' => $inc], $l, 2, $d26); }
    $ship('ZZBPAINC', null, $recent);
    $dl2 = $fg('ZZBPADL2', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $dl2], 3, $d25, [$lastL]);
    $ship('ZZBPADL2', null, $recent);
    // DEL: young, one language deleted -> completed at the same version.
    $del = $fg('ZZBPADEL', [['raw_material_id' => $rmOk]]);
    $sheets(['finished_good_id' => $del], 3, $d23, [$lastL]);
    $ship('ZZBPADEL', null, $recent);

    // BLK: Rule 1; INA: inactive; R3: Rule 3 (its component cannot be published).
    $blk = $fg('ZZBPABLK', [['raw_material_id' => $rmBad]]);
    $sheets(['finished_good_id' => $blk], 2, $d25);
    $ship('ZZBPABLK', null, $recent);
    $ina = $fg('ZZBPAINA', [['raw_material_id' => $rmOk]], 0);
    $sheets(['finished_good_id' => $ina], 2, $d25);
    $ship('ZZBPAINA', null, $recent);
    $sub = (int) $db->insert('finished_goods', ['product_code' => 'ZZBPASUB']);   // no formula, never published
    $r3  = $fg('ZZBPAR3', [['raw_material_id' => $rmOk], ['finished_good_component_id' => $sub]]);
    $sheets(['finished_good_id' => $r3], 2, $d25);
    $ship('ZZBPAR3', null, $recent);
    // R3S: the same Rule 3 block, but its sheet is also out of date (product edited after it):
    // the send path holds this one (R3, only due by age, is not held: its current SDS is sent).
    $r3s = $fg('ZZBPAR3S', [['raw_material_id' => $rmOk], ['finished_good_component_id' => $sub]]);
    $sheets(['finished_good_id' => $r3s], 2, $d25);
    $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$recent, $r3s]);
    $ship('ZZBPAR3S', null, $recent);

    // BK1: failed an hour ago -> waits; BK2: only its private label failed -> due; BK3: failed 25 h ago -> due.
    foreach (['ZZBPABK1', 'ZZBPABK2', 'ZZBPABK3'] as $c) {
        $id = $fg($c, [['raw_material_id' => $rmOk]]);
        $sheets(['finished_good_id' => $id], 2, $d25);
        $ship($c, null, $recent);
    }
    $fail = static function (string $code, string $lang, string $at, string $msg = 'Section 14: transport not determined') use ($db): void {
        $db->query("INSERT INTO sds_publish_failures (item_code, language, message, failed_at) VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE message = VALUES(message), failed_at = VALUES(failed_at)", [$code, $lang, $msg, $at]);
    };
    $fail('ZZBPABK1', $first, $ago('-1 hour'));
    $fail('ZZBPABK2', implode(',', $languages), $ago('-1 hour'));
    $fail('ZZBPABK3', $first, $ago('-25 hours'));
    // MDE: due, its last language missing from v2, and that language's completion failed an hour
    // ago (as it does every hour) -> still due. MEN: the same, but the new version failed in the
    // first language an hour ago -> held, listed with that failure.
    foreach (['ZZBPAMDE', 'ZZBPAMEN'] as $c) {
        $id = $fg($c, [['raw_material_id' => $rmOk]]);
        foreach (BP::publishLanguageOrder($languages) as $i => $l) {
            if ($l !== $lastL) {
                $sv(['finished_good_id' => $id], $l, 2, gmdate('Y-m-d H:i:s', strtotime($d25 . ' UTC') + 60 * $i));
            }
        }
        $ship($c, null, $recent);
        $fail($c, $lastL, $ago('-1 hour'), 'Completion failed (' . $lastL . ')');
    }
    $fail('ZZBPAMEN', $first, $ago('-2 hours'), 'New version failed');

    // STL: stale (a raw material changed yesterday), also over the age: an ordinary republish.
    $stl = $fg('ZZBPASTL', [['raw_material_id' => $rmNew]]);
    $sheets(['finished_good_id' => $stl], 1, $d25);
    $pli($stl, 'ZZPLSTL');
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$ago('-1 day'), $rmNew]);
    $ship('ZZBPASTL', null, $recent);

    // Resale: RS published by hand (no composition) with an alias; RN marked No SDS required; RB without composition (blocked).
    $rsExtra = $hasResale ? ['is_resale' => 1] : [];
    $rs = $rm('ZZBPARS-5', true, $rsExtra);
    $db->insert('aliases', ['customer_code' => 'ZZBPQRS', 'internal_code' => 'ZZBPARS-5', 'internal_code_base' => 'ZZBPARS']);
    $sheets(['finished_good_id' => null, 'raw_material_id' => $rs], 1, $d25, [], 'Published by hand');
    $ship('ZZBPARS-55', null, $recent);
    $rn = $hasNr ? $rm('ZZBPARN', true, $rsExtra + ['sds_not_required' => 1]) : 0;
    if ($rn > 0) {
        $sheets(['finished_good_id' => null, 'raw_material_id' => $rn], 1, $d25, [], 'Published by hand');
        $ship('ZZBPARN', null, $recent);
    }
    $rb = $rm('ZZBPARB', true, $rsExtra);
    $db->insert('aliases', ['customer_code' => 'ZZBPQRB', 'internal_code' => 'ZZBPARB', 'internal_code_base' => 'ZZBPARB']);
    $sheets(['finished_good_id' => null, 'raw_material_id' => $rb], 1, $d25, [], \SDS\Services\SDSReadinessService::BULK_RESALE_CHANGE_SUMMARY);
    $ship('ZZBPARB', null, $recent);

    // -----------------------------------------------------------------
    $e  = BP::computeEligibleFinishedGoods($db);
    $re = BP::computeEligibleResaleItems($db);
    $elig = $byCode($mine($e['eligible']));
    $inc_ = [];
    foreach ($mine($e['incomplete']) as $x) {
        $inc_[$x['product_code']] = [$x['version'], $x['missing']];
    }
    $age   = $e['age'] ?? [];
    $ageB  = $byCode($mine($age['blocked'] ?? []));
    $ageR  = $byCode($mine($age['retry'] ?? []));

    echo "Due, not due, scope\n";
    check(!empty($elig['ZZBPAOLD']['age_due']) && $elig['ZZBPAOLD']['current_version'] === 3 && $elig['ZZBPAOLD']['first_published_at'] === $d25,
        '25 months old, shipped as a pack size: due (age_due, v3, first published 25 months ago)', $elig['ZZBPAOLD'] ?? null);
    check(!isset($elig['ZZBPAYNG']) && !isset($inc_['ZZBPAYNG']), '23 months old: nothing');
    check(!isset($elig['ZZBPADRM']) && !isset($inc_['ZZBPADRM']), 'dormant (last shipped 4 years ago): left as it is');
    check((int) ($age['unshipped'] ?? 0) >= 1, '... and counted as not shipped', $age['unshipped'] ?? null);
    check(!empty($elig['ZZBPAALS']['age_due']), 'shipped only under a hyphenated alias code (ZZBPQ-77): due');
    check(!empty($elig['ZZBPAPLC']['age_due']), 'shipped only under a private label custom code with a pack size (ZZPLC-77-5): due');
    check(!empty($elig['ZZBPAINC']['age_due']) && !isset($inc_['ZZBPAINC']), 'due with missing languages: a new version, not a completion');
    check(!empty($elig['ZZBPADL2']['age_due']) && !isset($inc_['ZZBPADL2']), 'due with a deleted language: a new version');
    check(($inc_['ZZBPADEL'] ?? null) === [3, [$lastL]] && !isset($elig['ZZBPADEL']), 'young, a language deleted on Admin > SDS Versions: that language again at v3', $inc_['ZZBPADEL'] ?? null);
    check(isset($elig['ZZBPASTL']) && empty($elig['ZZBPASTL']['age_due']), 'stale and over the age: an ordinary republish (not counted as age)');

    echo "\nBlocked, inactive, retry\n";
    check(in_array('ZZBPABLK', $codes($e['blocked']), true) && str_contains((string) ($ageB['ZZBPABLK']['reason'] ?? ''), 'raw material in its formula has not been reviewed'),
        'Rule 1: blocked, listed over the age with the reason', $ageB['ZZBPABLK'] ?? null);
    check(in_array('ZZBPAR3', $codes($e['blocked']), true) && !isset($elig['ZZBPAR3']) && str_contains((string) ($ageB['ZZBPAR3']['reason'] ?? ''), 'finished good in its formula has no published SDS'),
        'Rule 3 (component cannot be published): blocked, listed with that reason', $ageB['ZZBPAR3'] ?? null);
    check(($ageB['ZZBPABLK']['sends_held'] ?? null) === true && ($ageB['ZZBPAR3']['sends_held'] ?? null) === false
        && in_array('ZZBPAR3S', $codes($e['blocked']), true) && ($ageB['ZZBPAR3S']['sends_held'] ?? null) === true,
        'sends_held: Rule 1 yes; Rule 3 only when the sheet is out of date anyway (R3S), not when only the age is due (R3)',
        [$ageB['ZZBPABLK']['sends_held'] ?? null, $ageB['ZZBPAR3']['sends_held'] ?? null, $ageB['ZZBPAR3S']['sends_held'] ?? null]);
    check(!isset($elig['ZZBPAINA']) && !in_array('ZZBPAINA', $codes($e['blocked']), true) && !isset($ageB['ZZBPAINA']), 'inactive: nowhere');
    check(!isset($elig['ZZBPABK1']) && isset($ageR['ZZBPABK1']) && $ageR['ZZBPABK1']['reason'] === 'Section 14: transport not determined',
        'failed an hour ago: waits (listed with the failure), tried again after 24 hours', $ageR['ZZBPABK1'] ?? null);
    check(!empty($elig['ZZBPABK2']['age_due']), 'only its private label document failed: the product is still due');
    check(!empty($elig['ZZBPABK3']['age_due']), 'failed 25 hours ago: due again');
    check(!empty($elig['ZZBPAMDE']['age_due']) && !isset($inc_['ZZBPAMDE']) && !isset($ageR['ZZBPAMDE']),
        'a language missing from the current version whose completion fails every hour does not hold it: due (a new version in every language)', $ageR['ZZBPAMDE'] ?? null);
    check(!isset($elig['ZZBPAMEN']) && ($ageR['ZZBPAMEN']['reason'] ?? null) === 'New version failed' && ($inc_['ZZBPAMEN'] ?? null) === [2, [$lastL]],
        '... but a failed new version does (listed with its own failure; the missing language is still completed hourly)', $ageR['ZZBPAMEN'] ?? null);
    check($codes($age['due'] ?? []) == $codes(array_filter($e['eligible'], static fn ($x) => !empty($x['age_due']))), "the report's due list is the eligible age_due entries");
    $frozen = $byCode($mine($age['frozen'] ?? [], 'code'), 'code');
    check(isset($frozen['ZZPLFROZ']) && $frozen['ZZPLFROZ']['version'] === 1 && !isset($frozen['ZZPLAUTO']), 'frozen private label document over the age: listed (the auto one is not)', $age['frozen'] ?? null);

    echo "\nResale\n";
    $relig = $byCode($mine($re['eligible'], 'base_code'), 'base_code');
    check(!empty($relig['ZZBPARS']['age_due']) && !empty($relig['ZZBPARS']['alias_representative']), 'resale published by hand, no composition, 25 months, shipped as a pack size: due');
    check(!isset($relig['ZZBPARN']) && !in_array('ZZBPARN', $codes($re['blocked'], 'base_code'), true), 'No SDS required: not a candidate (nowhere)');
    $rAgeB = $byCode($mine($re['age']['blocked'] ?? [], 'base_code'), 'base_code');
    check(!isset($relig['ZZBPARB']) && isset($rAgeB['ZZBPARB']) && str_starts_with((string) $rAgeB['ZZBPARB']['reason'], 'Blocked: ') && ($rAgeB['ZZBPARB']['sends_held'] ?? null) === true,
        'resale without composition: blocked, listed with the reason (its sends held)', $rAgeB['ZZBPARB'] ?? null);

    echo "\nWork items\n";
    $items = BP::buildWorkItems($db, $mine($e['eligible']), $mine($re['eligible'], 'base_code'), $languages, [], []);
    $got = [];
    foreach ($items as $it) {
        if (in_array($it['product_code'], ['ZZBPAOLD', 'ZZBPARS', 'ZZBPASTL'], true)) {
            $got[] = $it['product_code'] . ' ' . ($it['type'] ?? 'fg') . (isset($it['alias_id']) ? ' alias' : '') . ' ' . $it['language']
                . ' v' . $it['version'] . (isset($it['pl_code']) ? ' ' . $it['pl_code'] : '') . (!empty($it['age_due']) ? ' age' : '');
        }
    }
    $want = [];
    foreach ($languages as $l) {
        $want[] = "ZZBPAOLD fg {$l} v4 age";
        $want[] = "ZZBPAOLD fg alias {$l} v7 age";
        $want[] = "ZZBPARS resale {$l} v2 age";
        $want[] = "ZZBPARS resale alias {$l} v1 age";
        $want[] = "ZZBPASTL fg {$l} v2";
    }
    $want[] = 'ZZBPAOLD private_label all v0 ZZPLAUTO age';
    $want[] = 'ZZBPASTL private_label all v0 ZZPLSTL';
    sort($got);
    sort($want);
    check($got === $want, 'base and alias items at MAX+1, the auto private label, all with age_due; the frozen one not emitted; a stale one without age_due', $got);

    echo "\nNo loop\n";
    // The republish of OLD succeeded: v4 in every language, now, with its alias's v7 (2026-12-22:
    // an alias group left on its older v6 would be caught up, BulkPublishController::aliasesBehind()).
    $sheets(['finished_good_id' => $oldFg], 4, $ago('-1 minute'), [], BP::AGE_CHANGE_SUMMARY);
    $sheets(['finished_good_id' => $oldFg, 'alias_id' => $aOld], 7, $ago('-1 minute'), [], BP::AGE_CHANGE_SUMMARY);
    // An interrupted 2-year run of INC: only the first language's v4.
    $sv(['finished_good_id' => $inc], $first, 4, $ago('-1 minute'), 0, BP::AGE_CHANGE_SUMMARY);
    // DRM ships again; ALS's republish failed now.
    $ship('ZZBPADRM-1G', null, $ago('-1 day'));
    $fail('ZZBPAALS', $first, $ago('-1 minute'));
    $e2 = BP::computeEligibleFinishedGoods($db);
    $elig2 = $byCode($mine($e2['eligible']));
    $inc2 = [];
    foreach ($mine($e2['incomplete']) as $x) {
        $inc2[$x['product_code']] = [$x['version'], $x['missing']];
    }
    check(!isset($elig2['ZZBPAOLD']) && !isset($inc2['ZZBPAOLD']), 'after its new version: not due the next hour');
    check(!isset($elig2['ZZBPAINC']) && ($inc2['ZZBPAINC'] ?? null) === [4, $rest], 'interrupted 2-year run: completed at v4 next hour, not another version', $inc2['ZZBPAINC'] ?? null);
    check(!empty($elig2['ZZBPADRM']['age_due']), 'the dormant product ships again: due at once');
    check(!isset($elig2['ZZBPAALS']) && isset($byCode($mine($e2['age']['retry'] ?? []))['ZZBPAALS']), 'its republish failed: not retried the next hour');
    // The stopped 2-year run of INC is completed as a 2-year republish; a plain completion is not.
    $incEntries = array_values(array_filter($mine($e2['incomplete']), static fn ($x) => in_array($x['product_code'], ['ZZBPAINC', 'ZZBPADEL'], true)));
    $citems = BP::buildWorkItems($db, [], [], $languages, $incEntries, []);
    $ageOf = [];
    foreach ($citems as $it) {
        $ageOf[$it['product_code']][] = !empty($it['age_due']) && !empty($it['completion']);
    }
    check(count($ageOf['ZZBPAINC'] ?? []) === count($rest) && !in_array(false, $ageOf['ZZBPAINC'], true),
        'a stopped 2-year run: its remaining languages carry age_due (change summary "Bulk publish (2-year republish)")', $ageOf['ZZBPAINC'] ?? null);
    check(($ageOf['ZZBPADEL'] ?? []) === [false], 'a plain completion (a deleted language of a young product): no age_due', $ageOf['ZZBPADEL'] ?? null);

    echo "\nBlank company phone\n";
    $setSetting('company.emergency_phone', '');
    $items2 = BP::buildWorkItems($db, $mine($e['eligible']), [], $languages, [], []);
    $oldItems = array_filter($items2, static fn ($it) => $it['product_code'] === 'ZZBPAOLD');
    $stlItems = array_values(array_filter($items2, static fn ($it) => $it['product_code'] === 'ZZBPASTL'));
    check($oldItems === [], 'a due product emits nothing, not even its private label documents (no hourly republish of them)');
    check(count($stlItems) === 1 && ($stlItems[0]['type'] ?? '') === 'private_label', 'a stale product still emits its private label documents (audit #68, unchanged)');
    $rep = BP::ageReport($e, $re, \SDS\Services\SDSReadinessService::companyEmergencyPhoneErrorFromDb($db));
    check($rep['phone_waiting'] === $rep['due_fg'] + $rep['due_resale'] && $rep['phone_waiting'] > 0, 'the report counts them as waiting for the phone');
    $setSetting('company.emergency_phone', '800-555-0100');

    echo "\nOff, upstream mode\n";
    $setSetting('sds.max_sheet_age_months', '0');
    $eOff = BP::computeEligibleFinishedGoods($db);
    $rOff = BP::computeEligibleResaleItems($db);
    check(!isset($eOff['age']) && !isset($rOff['age']), '0 = off: no age report');
    check(!in_array('ZZBPADRM', $codes($eOff['eligible']), true) && !in_array('ZZBPARS', $codes($rOff['eligible'], 'base_code'), true), '0 = off: nothing is due');
    check(BP::ageLogLines(BP::ageReport($eOff, $rOff, null), 0) === ['2-year republish: off (Admin Settings, 0 months)'], '0 = off: the log says so');
    $upOff = BP::computeEligibleFinishedGoods($db, true);
    $setSetting('sds.max_sheet_age_months', '24');
    $upOn = BP::computeEligibleFinishedGoods($db, true);
    $ids = static fn (array $l): array => array_map('intval', array_column($l, 'id'));
    check($ids($upOn['blocked']) === $ids($upOff['blocked']) && $ids($upOn['eligible']) === $ids($upOff['eligible']) && !isset($upOn['age']),
        'upstream mode (send holds, TSCA scope, 2am lists): the same with the rule on and off');
    $setSetting('sds.max_sheet_age_months', '18');
    check(in_array('ZZBPAYNG', $codes(BP::computeEligibleFinishedGoods($db)['eligible']), true), 'the period is the setting: at 18 months the 23-month product is due');

    echo "\nFrozen private label query, Restore\n";
    $frozenIds = array_map('intval', array_column($db->fetchAll("SELECT id FROM private_label_items WHERE is_active = 1 AND auto_republish = 0 ORDER BY id LIMIT 500"), 'id'));
    $plan = $db->fetchAll('EXPLAIN ' . BP::frozenFirstSheetsSql(count($frozenIds)), $frozenIds);
    check($plan !== [] && array_unique(array_column($plan, 'select_type')) === ['SIMPLE'],
        'the frozen private-label documents are read with one SIMPLE query (no derived table MariaDB could rebuild per item)', array_column($plan, 'select_type'));
    $tPlan = microtime(true);
    BP::computeEligibleFinishedGoods($db);
    echo '       (full finished-good planner: ' . round(microtime(true) - $tPlan, 2) . " s)\n";
    $delRow = $db->fetch("SELECT id FROM sds_versions WHERE finished_good_id = ? AND language = ? AND version = 3 AND is_deleted = 1", [$del, $lastL]);
    check($delRow !== null && \SDS\Controllers\AdminController::liveTwinOfDeletedSheet($db, (int) $delRow['id']) === null, 'Restore: a deleted sheet not published again can be restored');
    $sv(['finished_good_id' => $del], $lastL, 3, $ago('-1 minute'));
    $twin = \SDS\Controllers\AdminController::liveTwinOfDeletedSheet($db, (int) $delRow['id']);
    check($twin !== null && (int) $twin['version'] === 3 && $twin['language'] === $lastL, 'Restore: once bulk publish has published that language again, the live twin is found (restore refused)', $twin);

    echo "\n2am email section\n";
    $setSetting('sds.max_sheet_age_months', '24');
    $sec = \SDS\Services\NotificationService::ageSection(BP::currentAgeReport($db), 24, 'https://sds.test/bulk-publish');
    check($sec['count'] >= 4 && str_contains($sec['html'], 'ZZBPABLK') && str_contains($sec['html'], 'ZZBPAR3') && str_contains($sec['html'], 'ZZPLFROZ')
        && str_contains($sec['html'], 'ZZBPAALS') && !str_contains($sec['html'], 'ZZBPADRM'), 'blocked, failed and frozen items, with why; due ones are not listed', $sec['count']);
    // The Customers column says what the send path really does (2026-12-17):
    // each blocked and failed row against SDSAutoSendService's own hold check.
    $rowOf = static function (string $html, string $code): string {
        foreach (explode('<tr>', $html) as $tr) {
            if (str_contains($tr, '<strong>' . e($code) . '</strong>')) {
                return $tr;
            }
        }
        return '';
    };
    $report = BP::currentAgeReport($db);
    $holdCache = null;
    $claims = [];
    foreach (['blocked', 'retry'] as $k) {
        foreach ($mine($report[$k], 'code') as $r) {
            $target = \SDS\Services\SDSAutoSendService::sendTargetForCode($db, (string) $r['code']);
            $held   = $target !== null && \SDS\Services\SDSAutoSendService::bulkHoldReasonFor($target, $db, $holdCache) !== null;
            $text   = $held ? \SDS\Services\NotificationService::AGE_CUSTOMERS_HELD : \SDS\Services\NotificationService::AGE_CUSTOMERS_CURRENT;
            $claims[(string) $r['code']] = [$k, $held, $r['sends_held'] === $held && str_contains($rowOf($sec['html'], (string) $r['code']), e($text))];
        }
    }
    $wrong = array_filter($claims, static fn (array $c): bool => !$c[2]);
    check(($claims['ZZBPABLK'][1] ?? null) === true && ($claims['ZZBPAR3S'][1] ?? null) === true && ($claims['ZZBPARB'][1] ?? null) === true
        && ($claims['ZZBPAR3'][1] ?? null) === false && ($claims['ZZBPAALS'][1] ?? null) === false && $wrong === [],
        'Customers column matches the send path: held (Rule 1, stale Rule 3, resale) or the current SDS still sent (Rule 3 due only by age, failed)', $claims);
    check(str_contains($rowOf($sec['html'], 'ZZPLFROZ'), e(\SDS\Services\NotificationService::AGE_CUSTOMERS_PL))
        && !str_contains($sec['intro'], 'still sent the older SDS'), 'Customers column: a frozen private label document is not emailed; no blanket sentence in the intro');
} finally {
    $pdo->rollBack();
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZBPA%'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM shipment_detail WHERE ship_to = 'ZZBPASHIP'")['n'] ?? 0) === 0, 'rolled back: no test rows left');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
