#!/usr/bin/env php
<?php
/**
 * SDS Wording (owner, 2026-12-28; migration 080) on the live database (needs
 * config/config.php).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on the
 * production database: every row it inserts (codes ZZSWT*) and every wording
 * it saves disappears at the end, also on failure, and other sessions never
 * see them. It writes no PDF and publishes nothing.
 *
 *   - saving, resetting, the history, the audit rows; one language only; an
 *     unchanged save writes nothing; two texts saved together;
 *   - a running worker notices a wording saved since (refresh());
 *   - the search for published SDSs with the old wording: finished goods,
 *     resale raw materials, raw-material private labels; not the alias SDS,
 *     an older version, an up-to-date sheet or a private label that never
 *     republishes; sheets without a stored text are counted;
 *   - sending them for republishing: only those get a new version, in every
 *     language, after the other products, marked "wording"; not while a
 *     failure since then holds them, but a failure from before does not;
 *     done once a newer version exists; taken back.
 *
 * Usage:
 *   docker compose exec -T app php tests/Services/SdsWordingLiveTest.php
 *   sudo -u www-data php tests/Services/SdsWordingLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live test)\n";
    exit(0);
}
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\PublishClock;
use SDS\Services\SdsWording as W;
use SDS\Services\SdsWordingRepublish as R;
use SDS\Services\SdsWordingStore as Store;

new \SDS\Core\App();
\SDS\Services\GlobalHazardRuleStore::suspendForTests();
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
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }
}

if (!Store::available($db)) {
    echo "SKIP: migration 080 is not applied: run update.sh\n";
    exit(0);
}
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZSWT%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM raw_materials WHERE internal_code LIKE 'ZZSWT%'")['n'] ?? 0) > 0) {
    echo "SKIP: ZZSWT test rows already exist\n";
    exit(0);
}
$languages = array_map('strval', array_keys(W::languageNames()));
if (!in_array('en', $languages, true) || !in_array('es', $languages, true)) {
    echo "SKIP: needs English and Spanish\n";
    exit(0);
}

$key   = 'section4.eyes';
$other = 'section4.ingestion';
$pdo->beginTransaction();
try {
    // The admin's own wording is out of the way (inside the transaction).
    $db->query('DELETE FROM sds_wording');
    $db->query('DELETE FROM sds_wording_republish');
    $db->query('DELETE FROM sds_wording_history WHERE text_key IN (?, ?)', [$key, $other]);
    $db->query("INSERT INTO settings (`key`, `value`) VALUES ('company.emergency_phone', '800-555-0100')
                ON DUPLICATE KEY UPDATE `value` = IF(`value` = '' OR `value` IS NULL, VALUES(`value`), `value`)");
    Store::resetCache();
    $uid = (int) $db->insert('users', ['username' => 'zz_swt_' . bin2hex(random_bytes(3)), 'email' => 'zz_swt_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'SWT admin']);
    $audits = static fn (): int => (int) ($db->fetch("SELECT COUNT(*) AS n FROM audit_log WHERE user_id = ? AND entity_type = 'sds_wording'", [$uid])['n'] ?? 0);

    // ------------------------------------------------------------------
    echo "Saving\n";
    // ------------------------------------------------------------------
    $original = (string) W::original($key, 'en');
    $spanish  = (string) W::current($key, 'es');
    $r = Store::save($db, [$key => ['en' => 'ZZSWT rinse the eyes.', 'es' => $spanish]], $uid);
    check($r === [$key => ['en']], 'only the changed language is saved', $r);
    check(W::current($key, 'en') === 'ZZSWT rinse the eyes.' && W::current($key, 'es') === $spanish, 'the new text prints at once, the other language as before');
    $row = Store::stored($db, $key)[$key]['en'] ?? [];
    check(($row['original_text'] ?? null) === $original && (int) ($row['updated_by'] ?? 0) === $uid, 'stored with the original and who changed it');
    $h = Store::history($db, $key);
    check(count($h) === 1 && $h[0]['old_text'] === $original && $h[0]['new_text'] === 'ZZSWT rinse the eyes.' && $h[0]['changed_by_name'] === 'SWT admin', 'history: before, after, who');
    check($audits() === 1, 'one audit row', $audits());
    check(Store::save($db, [$key => ['en' => 'ZZSWT rinse the eyes.']], $uid) === [] && count(Store::history($db, $key)) === 1 && $audits() === 1, 'the same text again writes nothing');
    $print = W::fingerprint($key);
    Store::save($db, [$key => ['en' => 'ZZSWT second.']], $uid);
    check(W::fingerprint($key) !== $print, 'the fingerprint of an open page no longer matches');

    // A worker that read the texts before another process saved.
    W::current($key, 'en');
    $db->query('UPDATE sds_wording SET text = ? WHERE text_key = ? AND language = ?', ['ZZSWT third.', $key, 'en']);
    Store::refresh();
    check(W::current($key, 'en') === 'ZZSWT second.', 'refresh() reads nothing while the history is the same');
    $db->insert('sds_wording_history', ['text_key' => $key, 'language' => 'en', 'old_text' => 'ZZSWT second.', 'new_text' => 'ZZSWT third.', 'changed_by' => $uid, 'changed_at' => PublishClock::nowUtc()]);
    Store::refresh();
    check(W::current($key, 'en') === 'ZZSWT third.', '... and uses a wording saved since');

    $r = Store::save($db, [$key => ['en' => $original]], $uid);
    $h = Store::history($db, $key);
    check($r === [$key => ['en']] && Store::stored($db, $key) === [] && W::current($key, 'en') === $original && $h[0]['new_text'] === null,
        'saving the original is a reset: no row left, the history says so');
    $r = Store::save($db, [$key => ['en' => 'ZZSWT both.'], $other => ['en' => 'ZZSWT both.']], $uid);
    check(count($r) === 2 && W::twins($key) === (W::currentTexts($key) == W::currentTexts($other) ? [$other] : []), 'two places saved together', $r);
    Store::save($db, [$other => ['en' => (string) W::original($other, 'en')]], $uid);
    Store::save($db, [$key => ['en' => 'ZZSWT flush the eyes well.']], $uid);

    // ------------------------------------------------------------------
    echo "\nPublished SDSs with the old wording\n";
    // ------------------------------------------------------------------
    $old = '2026-01-01 00:00:00';
    $at  = '2026-10-19 08:00:00';
    $rm  = function (string $code, array $extra = []) use ($db, $uid, $old): int {
        $id = (int) $db->insert('raw_materials', ['internal_code' => $code] + $extra);
        $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $id]);
        $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $id, 'action' => 'update']);
        return $id;
    };
    $rm1 = $rm('ZZSWTRM1');
    $fg  = function (string $code) use ($db, $old, $rm1): int {
        $id = (int) $db->insert('finished_goods', ['product_code' => $code]);
        $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $id]);
        $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1, 'created_at' => $old]);
        $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rm1, 'pct' => 100]);
        return $id;
    };
    $sheet = static fn (string $eyes): string => (string) json_encode(['meta' => ['labels' => []], 'sections' => [4 => ['title' => 'x', 'eyes' => $eyes]]], JSON_UNESCAPED_UNICODE);
    $sv = function (array $src, int $version, string $en, string $es, ?int $alias = null, bool $stored = true) use ($db, $languages, $at, $sheet): void {
        foreach ($languages as $l) {
            $db->insert('sds_versions', $src + ($alias !== null ? ['alias_id' => $alias] : []) + ['language' => $l, 'version' => $version, 'status' => 'published',
                'published_at' => $at, 'effective_date' => '2026-10-19', 'snapshot_json' => $stored ? $sheet($l === 'en' ? $en : ($l === 'es' ? $es : 'y')) : null]);
        }
    };
    $new   = 'ZZSWT flush the eyes well.';
    $a = $fg('ZZSWTA');                                       // old English
    $sv(['finished_good_id' => $a], 3, "First. {$original} Last.", $spanish);
    $b = $fg('ZZSWTB');                                       // up to date; its older version and its alias are not looked at
    $sv(['finished_good_id' => $b], 1, $original, $spanish);
    $sv(['finished_good_id' => $b], 2, $new, $spanish);
    $alias = (int) $db->insert('aliases', ['customer_code' => 'ZZSWTX', 'internal_code' => 'ZZSWTB', 'internal_code_base' => 'ZZSWTB']);
    $sv(['finished_good_id' => $b], 2, $original, $spanish, $alias);
    $c = $fg('ZZSWTC');                                       // an old wording of the admin's own
    $sv(['finished_good_id' => $c], 1, 'ZZSWT second.', $spanish);
    $d = $fg('ZZSWTD');                                       // no stored text
    $sv(['finished_good_id' => $d], 1, '', '', null, false);
    $e = $fg('ZZSWTE');                                       // its own typed-in text
    $sv(['finished_good_id' => $e], 1, 'Its own text.', $spanish);

    $from  = min($a, $b, $c, $d, $e) - 1;
    $found = R::search($db, [$key], ['type' => 'fg', 'id' => $from], 60.0);
    $mine  = static fn (array $list, string $type, array $ids): array => array_values(array_filter($list, static fn (array $f): bool => $f[0] === $type && in_array($f[1], $ids, true)));
    $hits  = $mine($found['found'], 'fg', [$a, $b, $c, $d, $e]);
    check($hits === [['fg', $a, 3], ['fg', $c, 1]], 'the built-in text and the admin\'s own older one are found, at their current version; the others are not', $hits);
    check($found['unread'] >= count(W::languages($key)) && $found['cursor'] === null, 'sheets without a stored text are counted, and the search finished', [$found['unread'], $found['cursor']]);
    check(R::codes($db, $hits) === ['ZZSWTA', 'ZZSWTC'], 'their codes', R::codes($db, $hits));
    $part = R::search($db, [$key], ['type' => 'fg', 'id' => $from], 60.0, 1);
    check($part['cursor'] !== null && $part['found'] !== [], 'it can stop at the first hit and says where to go on', $part['cursor']);
    $none = R::search($db, ['section5.does_not_exist'], [], 60.0);
    check($none['found'] === [] && $none['checked'] === 0, 'nothing to look for: nothing read');

    // Resale raw materials and private label items made from one.
    $hasRm = \SDS\Models\RawMaterial::hasIsResaleColumn($db) && \SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db);
    if ($hasRm) {
        $res = $rm('ZZSWTRES-20', ['is_resale' => 1]);
        $sv(['raw_material_id' => $res], 1, $original, $spanish);
        $mfg  = (int) $db->insert('manufacturers', ['name' => 'ZZSWT Acme', 'emergency_phone' => '800-555-0101', 'address' => '1 Test Way']);
        $item = [];
        foreach ([1, 0] as $auto) {
            $item[$auto] = \SDS\Models\PrivateLabelItem::create(['manufacturer_id' => $mfg, 'raw_material_id' => $res, 'custom_code' => 'ZZSWTPL' . $auto, 'auto_republish' => $auto, 'created_by' => null]);
            foreach ($languages as $l) {
                $db->insert('private_label_sds', ['item_id' => $item[$auto], 'manufacturer_id' => $mfg, 'raw_material_id' => $res, 'language' => $l, 'version' => 1,
                    'product_code' => 'ZZSWTPL' . $auto, 'pdf_path' => '', 'published_at' => $at, 'snapshot_json' => $sheet($l === 'en' ? $original : $spanish)]);
            }
        }
        $r1 = R::search($db, [$key], ['type' => 'rm', 'id' => $res - 1], 60.0);
        check($mine($r1['found'], 'rm', [$res]) === [['rm', $res, 1]], 'a resale raw material is found', $r1['found']);
        $r2 = R::search($db, [$key], ['type' => 'pl', 'id' => $item[1] - 1], 60.0);
        check($mine($r2['found'], 'pl', $item) === [['pl', $item[1], 1]] && $mine($r2['frozen'], 'pl', $item) === [['pl', $item[0], 1]], 'a raw-material private label too, but not one that never republishes (listed apart)', [$r2['found'], $r2['frozen']]);
        check(R::labelNames([['pl', $item[0], 1]]) === ['ZZSWTPL0 (ZZSWT Acme)'], '... with its code and manufacturer', R::labelNames([['pl', $item[0], 1]]));
    }

    // ------------------------------------------------------------------
    echo "\nRepublishing\n";
    // ------------------------------------------------------------------
    $plan = static function () use ($db): array {
        $e = BP::computeEligibleFinishedGoods($db);
        $out = ['eligible' => [], 'retry' => [], 'plan' => $e];
        foreach ($e['eligible'] as $x) {
            if (str_starts_with((string) $x['product_code'], 'ZZSWT')) {
                $out['eligible'][(string) $x['product_code']] = $x['wording']['reason'] ?? 'other';
            }
        }
        foreach ($e['wording_retry'] ?? [] as $x) {
            if (str_starts_with((string) $x['code'], 'ZZSWT')) {
                $out['retry'][] = (string) $x['code'];
            }
        }
        return $out;
    };
    $before = $plan();
    check($before['eligible'] === [], 'a wording change alone republishes nothing', $before['eligible']);
    check(R::queue($db, [$key], [['fg', $a, 3], ['fg', $b, 1], ['xx', $b, 2], ['fg', 0, 1], 'junk'], $uid) === 1, 'a product published again since it was found is left out');
    check(R::queue($db, [$key], [['fg', $c, 99]], $uid) === 1 && (R::pending($db)['fg'][$c]['version'] ?? null) === 1, '... unless that sheet has the old text too: taken at the version it has now', R::pending($db)['fg'][$c] ?? null);
    $db->delete('sds_wording_republish', "source_type = 'fg' AND source_id = ?", [$c]);
    $now = $plan();
    check(array_keys($now['eligible']) === ['ZZSWTA'] && str_starts_with($now['eligible']['ZZSWTA'] ?? '', 'Wording changed: '), 'only that product gets a new version, with the reason', $now['eligible']);
    $entry = array_values(array_filter($now['plan']['eligible'], static fn (array $x): bool => $x['product_code'] === 'ZZSWTA'))[0] ?? [];
    $items = array_values(array_filter(BP::buildWorkItems($db, [$entry], [], $languages, [], []), static fn (array $i): bool => ($i['product_code'] ?? '') === 'ZZSWTA'));
    check(count($items) === count($languages) && array_unique(array_column($items, 'version')) === [4] && array_unique(array_column($items, 'wording')) === [true],
        'work items: the next version, every language, marked as a wording change', array_map(static fn (array $i): array => [$i['language'], $i['version'], $i['wording'] ?? null], $items));

    if (\SDS\Services\PublishFailureLog::available($db)) {
        $fail = static function (int $secondsFromNow) use ($db): void {   // one row per product and language
            $db->query("DELETE FROM sds_publish_failures WHERE item_code = 'ZZSWTA'");
            $db->insert('sds_publish_failures', ['item_code' => 'ZZSWTA', 'language' => 'en', 'message' => 'boom', 'failed_at' => PublishClock::nowUtc(time() + $secondsFromNow)]);
        };
        $fail(-3600);
        check(isset($plan()['eligible']['ZZSWTA']), 'a failure from before it was sent does not hold it');
        $fail(5);
        $held = $plan();
        check(!isset($held['eligible']['ZZSWTA']) && $held['retry'] === ['ZZSWTA'], 'a failure since then holds it for a day', [$held['eligible'], $held['retry']]);
        $job = (int) $db->insert('bulk_publish_jobs', ['status' => 'completed', 'triggered_by' => 'manual', 'started_at' => PublishClock::nowUtc(time() - 7200)]);
        $db->query("UPDATE sds_publish_failures SET job_id = ? WHERE item_code = 'ZZSWTA'", [$job]);
        check(isset($plan()['eligible']['ZZSWTA']), 'sent while a run was going on that failed on it: tried again, not held for a day');
        $db->query("DELETE FROM sds_publish_failures WHERE item_code = 'ZZSWTA'");
    }
    check(R::queue($db, [$other], [['fg', $a, 3]], $uid) === 1 && substr_count((string) (R::pending($db)['fg'][$a]['reason'] ?? ''), 'Wording changed') === 2, 'a second text sent for the same product: both reasons', R::pending($db)['fg'][$a] ?? null);
    check((R::pending($db)['fg'][$a]['keys'] ?? null) === [$key, $other], '... and both texts', R::pending($db)['fg'][$a] ?? null);
    R::queue($db, [$key], [['fg', $c, 1]], $uid);
    check(R::waiting($db) === 2, 'two waiting', R::waiting($db));
    $sv(['finished_good_id' => $a], 4, $new, $spanish);       // published again
    check(array_keys($plan()['eligible']) === ['ZZSWTC'], 'done once a newer version exists', $plan()['eligible']);
    check(R::waiting($db) === 1 && !isset(R::pending($db)['fg'][$a]), '... and off the list');
    check(R::cancel($db, $uid) === 1 && $plan()['eligible'] === [], 'taken back: nothing is republished');
    if ($hasRm) {
        R::queue($db, [$key], [['rm', $res, 1], ['pl', $item[1], 1]], $uid);
        check(R::waiting($db) === 2, 'a resale raw material and a private label item can be sent too', R::waiting($db));
        $db->query('UPDATE private_label_items SET auto_republish = 0 WHERE id = ?', [$item[1]]);
        check(R::waiting($db) === 1 && R::pending($db)['pl'] === [], 'an item whose republish box was switched off since does not wait for ever', R::pending($db)['pl']);
        $db->query('UPDATE private_label_items SET auto_republish = 1 WHERE id = ?', [$item[1]]);
        R::cancel($db, $uid);
    }

    // ------------------------------------------------------------------
    echo "\nAsked again before a product's first sheet\n";
    // ------------------------------------------------------------------
    R::queue($db, [$key], [['fg', $c, 1]], $uid);
    $entry = array_values(array_filter($plan()['plan']['eligible'], static fn (array $x): bool => $x['product_code'] === 'ZZSWTC'))[0] ?? [];
    $items = BP::buildWorkItems($db, [$entry], [], $languages, [], []);
    check($items !== [] && array_unique(array_column($items, 'wording_from_version')) === [1], 'the work items know the version it was found on', $items[0] ?? null);
    check(!R::gone($db, 'fg', $c, 1), 'still the old wording: published');
    check(!R::gone($db, 'fg', $a, 3), 'a newer version is there already (another worker): the rest is finished');
    $was = (string) W::current($key, 'en');
    Store::save($db, [$key => ['en' => 'ZZSWT second.']], $uid);   // what its SDS says
    check(R::gone($db, 'fg', $c, 1) && R::waiting($db) === 0, 'the old text was put back: skipped and off the list');
    Store::save($db, [$key => ['en' => $was]], $uid);
    check(R::gone($db, 'fg', $c, 1), 'not on the list (cancelled): skipped');

    R::queue($db, [$key, $other], [['fg', $c, 1]], $uid);
    R::queue($db, [$other], [['fg', $e, 1]], $uid);
    check(R::waiting($db, $key) === 1 && R::waiting($db, $other) === 2, 'counted per text');
    check(R::cancel($db, $uid, $key) === 1 && R::waiting($db) === 2 && (R::pending($db)['fg'][$c]['keys'] ?? null) === [$other], 'taken back for one text, still waiting for the other', R::pending($db)['fg']);
    $db->query('UPDATE finished_goods SET is_active = 0 WHERE id = ?', [$e]);
    check(R::waiting($db) === 1 && !isset(R::pending($db)['fg'][$e]), 'a product that can no longer be published does not wait for ever');
    $rmX = (int) $db->insert('raw_materials', ['internal_code' => 'ZZSWTNEW']);      // not reviewed
    $f   = (int) ($db->fetch('SELECT id FROM formulas WHERE finished_good_id = ? AND is_current = 1', [$c])['id'] ?? 0);
    $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rmX, 'pct' => 1]);
    $blocked = array_values(array_filter($plan()['plan']['wording_blocked'] ?? [], static fn (array $x): bool => $x['code'] === 'ZZSWTC'));
    check(count($blocked) === 1 && str_contains($blocked[0]['reason'], 'not been reviewed'), 'a product that cannot be published now is named with the reason', $blocked);
    R::cancel($db, $uid);

    // ------------------------------------------------------------------
    echo "\nTexts typed for a product, and its private labels\n";
    // ------------------------------------------------------------------
    $o = $fg('ZZSWTO');
    $db->insert('text_overrides', ['finished_good_id' => $o, 'section_number' => 4, 'field_key' => 'eyes', 'language' => 'en', 'override_text' => "Its own. {$original}"]);
    $sv(['finished_good_id' => $o], 1, "Its own. {$original}", $spanish);
    $w = $fg('ZZSWTW');                                       // "Water" typed for another field
    preg_match('/\p{L}{4,}/u', $original, $word);
    $db->insert('text_overrides', ['finished_good_id' => $w, 'section_number' => 9, 'field_key' => 'odor', 'language' => 'en', 'override_text' => $word[0]]);
    $sv(['finished_good_id' => $w], 1, $original, $spanish);
    $p = $fg('ZZSWTP');                                       // up to date, one private label left behind
    $sv(['finished_good_id' => $p], 2, $new, $spanish);
    $mfg2  = (int) $db->insert('manufacturers', ['name' => 'ZZSWT Bcme', 'emergency_phone' => '800-555-0102', 'address' => '2 Test Way']);
    $copy  = [];
    foreach ([1, 0] as $auto) {
        $copy[$auto] = \SDS\Models\PrivateLabelItem::create(['manufacturer_id' => $mfg2, 'finished_good_id' => $p, 'custom_code' => 'ZZSWTFG' . $auto, 'auto_republish' => $auto, 'created_by' => null]);
        foreach ($languages as $l) {
            $db->insert('private_label_sds', ['item_id' => $copy[$auto], 'manufacturer_id' => $mfg2, 'finished_good_id' => $p, 'language' => $l, 'version' => 1,
                'product_code' => 'ZZSWTFG' . $auto, 'pdf_path' => '', 'published_at' => $at, 'snapshot_json' => $sheet($l === 'en' ? $original : $spanish)]);
        }
    }
    $r = R::search($db, [$key], ['type' => 'fg', 'id' => $o - 1], 60.0);
    check($mine($r['own'], 'fg', [$o]) === [['fg', $o, 1]] && $mine($r['found'], 'fg', [$o]) === [], 'the old sentence in a product\'s own typed text: named, not republished', [$r['own'], $r['found']]);
    check($mine($r['found'], 'fg', [$w]) === [['fg', $w, 1]] && $mine($r['own'], 'fg', [$w]) === [], 'one word typed for another field is no sign of the old sentence', [$word[0], $r['found'], $r['own']]);
    $r = R::search($db, [$key], ['type' => 'plf', 'id' => $copy[1] - 1], 60.0);
    check($mine($r['found'], 'fg', [$p]) === [['fg', $p, 2]] && $mine($r['frozen'], 'pl', $copy) === [['pl', $copy[0], 1]], 'a private label left behind brings its product; one that never republishes is listed apart', [$r['found'], $r['frozen']]);
    R::queue($db, [$key], [['fg', $p, 2]], $uid);
    check(!R::gone($db, 'fg', $p, 2), '... and the publish run does not skip that product');
    R::cancel($db, $uid);

    // ------------------------------------------------------------------
    echo "\nRestoring a backup\n";
    // ------------------------------------------------------------------
    $all    = $db->fetchAll('SELECT text_key, language, old_text, new_text FROM sds_wording_history ORDER BY id');
    $state  = Store::beforeRestore($db);
    $db->query('DELETE FROM sds_wording');                    // the backup: no wording, no history
    $db->query('DELETE FROM sds_wording_history');
    $r      = Store::afterRestore($db, $state, $uid);
    $after  = $db->fetchAll('SELECT text_key, language, old_text, new_text FROM sds_wording_history ORDER BY id');
    check($r === ['rows' => count($all), 'changed' => 1] && array_slice($after, 0, count($all)) === $all, 'the history made since the backup stays', $r);
    $last   = end($after) ?: [];
    check(($last['text_key'] ?? '') === $key && $last['old_text'] === $new && $last['new_text'] === null && W::current($key, 'en') === $original, '... and says what the restore changed', $last);
    check(Store::afterRestore($db, Store::beforeRestore($db) ?? [], $uid) === ['rows' => 0, 'changed' => 0], 'a restore that changes no wording adds nothing');
} finally {
    $pdo->rollBack();
    Store::resetCache();
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZSWT%'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_wording WHERE text LIKE 'ZZSWT%'")['n'] ?? 0) === 0, 'rolled back: no test rows left');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
