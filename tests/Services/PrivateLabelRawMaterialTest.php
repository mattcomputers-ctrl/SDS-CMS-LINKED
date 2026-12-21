#!/usr/bin/env php
<?php
/**
 * Private label items made from a raw material (migration 077; owner,
 * 2026-12-21: "I also need to be able to select raw materials. Change the
 * label to product" and "I only want to have generated SDSs for raw
 * materials possible for aliases or private label SDSs. I'd never sell it
 * under the base raw material code.") — DB-free (a fake database answers
 * the few queries the gates send).
 *
 *   a. product keys and identity: parseProductKey(), identityKey() (the
 *      same order as the generated column), baseProduct(), joinedBaseKeys(),
 *      resolveIdentity() for raw-material rows (finished-good output as before);
 *   b. aliasBelongsTo(): a finished good as before; a raw material only for
 *      the row its base resolves to;
 *   c. status(): a raw-material item has no base sheet: never / stale when
 *      the raw material's data changed after its current version was first
 *      published (Rule 2's inputs and moment) / the item checks / current,
 *      never 'unknown', source_fg_version null; finished-good wording and
 *      results exactly as before 077;
 *   d. rawMaterialUpstreamTimes(): the four Rule 2 inputs;
 *   e. the gates (R3): No SDS required, shadowed, review — by hand (reviewed)
 *      and by bulk publish (the resale rule, "published before" = this item
 *      published by hand); the wording never asks for a resale SDS;
 *   f. work items (R4): no base sheet version, rm_id; publishOne() stores
 *      source_fg_version NULL for a raw material;
 *   g. the Product list: productOptions();
 *   h. source pins: migration 077 (private_label_sds altered before
 *      private_label_items; the code waits for both columns); LEFT JOIN
 *      finished_goods where rows of both kinds are read; nothing in this
 *      change writes sds_versions; the resale SDS path (SDSController,
 *      SDSReadinessService, the resale candidate SQL) is as before 077; a
 *      raw-material document is stamped with the moment its data was read
 *      and the data is read again when it changed; the item form (a
 *      finished good's publish state at once, Save waits for a raw
 *      material's check).
 * PrivateLabelRawMaterialBulkTest covers the bulk planner's DB-free parts;
 * PrivateLabelRawMaterialLiveTest runs the real thing on a database.
 *
 * Run: php tests/Services/PrivateLabelRawMaterialTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Controllers\PrivateLabelController as PLC;
use SDS\Core\Database;
use SDS\Models\PrivateLabelItem as PLI;
use SDS\Models\RawMaterial;
use SDS\Services\PrivateLabelPublisher as PLP;
use SDS\Services\SDSReadinessService as R;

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
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

/**
 * Answers the queries of the raw-material gates (shadowing finished good,
 * alias ownership, reviewed set, composition, items published by hand) and
 * of rawMaterialUpstreamTimes(). Anything else is a test failure.
 */
final class PlrmFakeDb extends Database
{
    public array $log = [];
    /** @var array<int,array> raw_materials rows by id */
    public array $rms = [];
    /** @var array<int,list<array{cas:string,updated_at:string}>> constituents by rm id */
    public array $constituents = [];
    /** @var array<string,string> active CPD: cas => updated_at */
    public array $cpds = [];
    /** @var array<int,string> resale_sds_text_edits: rm id => edited_at */
    public array $textEdits = [];
    /** @var array<int,true> rm ids with a user's raw_material audit row */
    public array $audited = [];
    /** @var array<string,int> finished goods with a current formula: product_code => id */
    public array $fgWithFormula = [];
    /** @var list<array{item_id:int,status:string,change_summary:?string}> private_label_sds rows */
    public array $pl = [];

    public function __construct()
    {
        // no connection
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $this->log[] = $sql;
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
            return ['x' => 1];                                  // migration 077 applied
        }
        if (str_contains($sql, 'FROM settings')) {
            return null;                                        // PackExtensions: the default list
        }
        if (str_contains($sql, 'FROM finished_goods fg') && str_contains($sql, 'f.is_current = 1') && str_contains($sql, 'fg.product_code = ?')) {
            $id = $this->fgWithFormula[(string) $params[0]] ?? null;
            return $id === null ? null : ['id' => $id, 'product_code' => (string) $params[0]];
        }
        if (str_contains($sql, "FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ?")) {
            $ids = [];
            foreach ($this->rms as $id => $r) {
                if (\SDS\Services\AliasResolver::stripPack((string) $r['internal_code']) === (string) $params[0]) {
                    $ids[] = $id;
                }
            }
            return $ids === [] ? null : ['id' => min($ids)];
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->log[] = $sql;
        $ids = array_map('intval', $params);
        if (str_contains($sql, 'SELECT * FROM raw_materials WHERE id IN')) {
            return array_values(array_intersect_key($this->rms, array_flip($ids)));
        }
        if (str_contains($sql, 'SELECT id, updated_at FROM raw_materials WHERE id IN')) {
            return array_values(array_map(static fn (array $r): array => ['id' => $r['id'], 'updated_at' => $r['updated_at']], array_intersect_key($this->rms, array_flip($ids))));
        }
        if (str_contains($sql, 'MAX(cpd.updated_at)')) {
            $out = [];
            foreach (array_intersect_key($this->constituents, array_flip($ids)) as $rmId => $list) {
                $max = null;
                foreach ($list as $c) {
                    $at = $this->cpds[$c['cas']] ?? null;
                    if ($at !== null && ($max === null || $at > $max)) {
                        $max = $at;
                    }
                }
                if ($max !== null) {
                    $out[] = ['raw_material_id' => $rmId, 'max_upd' => $max];
                }
            }
            return $out;
        }
        if (str_contains($sql, 'FROM raw_material_constituents') && str_contains($sql, 'MAX(updated_at) AS max_upd')) {
            $out = [];
            foreach (array_intersect_key($this->constituents, array_flip($ids)) as $rmId => $list) {
                if ($list !== []) {
                    $out[] = ['raw_material_id' => $rmId, 'max_upd' => max(array_column($list, 'updated_at'))];
                }
            }
            return $out;
        }
        if (str_contains($sql, 'FROM resale_sds_text_edits')) {
            $out = [];
            foreach (array_intersect_key($this->textEdits, array_flip($ids)) as $rmId => $at) {
                $out[] = ['raw_material_id' => $rmId, 'max_upd' => $at];
            }
            return $out;
        }
        if (str_contains($sql, 'FROM audit_log') && str_contains($sql, "entity_type = 'raw_material'")) {
            return array_map(static fn (int $id): array => ['entity_id' => (string) $id], array_keys($this->audited));
        }
        if (str_contains($sql, 'SELECT DISTINCT rmc.raw_material_id') && str_contains($sql, 'competent_person_determinations')) {
            $out = [];
            foreach ($this->constituents as $rmId => $list) {
                foreach ($list as $c) {
                    if (isset($this->cpds[$c['cas']])) {
                        $out[] = ['raw_material_id' => $rmId];
                        break;
                    }
                }
            }
            return $out;
        }
        if (str_contains($sql, 'COUNT(rmc.id) AS n_constituents')) {
            $out = [];
            foreach (array_intersect_key($this->rms, array_flip($ids)) as $rmId => $r) {
                $out[] = ['id' => $rmId, 'internal_code' => $r['internal_code'], 'n_constituents' => count($this->constituents[$rmId] ?? []),
                    'n_blank_cas' => 0, 'n_ts_no_cas' => 0, 'n_no_pct' => 0];
            }
            return $out;
        }
        if (str_contains($sql, 'SELECT DISTINCT item_id FROM private_label_sds')) {
            $excluded = array_slice($params, -2);
            $itemIds  = array_map('intval', array_slice($params, 0, -2));
            $out      = [];
            foreach ($this->pl as $r) {
                if (in_array((int) $r['item_id'], $itemIds, true) && $r['status'] === 'published' && !in_array((string) ($r['change_summary'] ?? ''), $excluded, true)) {
                    $out[(int) $r['item_id']] = ['item_id' => (int) $r['item_id']];
                }
            }
            return array_values($out);
        }
        throw new \RuntimeException('unexpected fetchAll: ' . $sql);
    }
}

$db = new PlrmFakeDb();
$inst = new ReflectionProperty(Database::class, 'instance');
$inst->setAccessible(true);
$inst->setValue(null, $db);

$langs = ['en', 'es', 'fr', 'de'];

// ---------------------------------------------------------------------
echo "a. Product keys and identity\n";
check(PLI::parseProductKey('fg:12') === ['kind' => 'fg', 'id' => 12] && PLI::parseProductKey(' RM:34 ') === ['kind' => 'rm', 'id' => 34],
    'parseProductKey(): fg:N and rm:N (trimmed, any case)');
check(PLI::parseProductKey('12') === ['kind' => 'fg', 'id' => 12], 'parseProductKey(): bare digits are a finished good (old forms and links)');
$bad = array_map(static fn (string $k): ?array => PLI::parseProductKey($k), ['x:1', 'rm:0', '', 'fg:', 'rm:-1', 'fg:12abc', '0', 'rm 5']);
check(array_filter($bad) === [], 'parseProductKey(): anything else is null (x:1, rm:0, empty, fg:, rm:-1, fg:12abc, 0, "rm 5")', $bad);

check(PLI::identityKey('ACME-1', 5, 1, 2) === 'code:ACME-1' && PLI::identityKey(null, 5, 1, 2) === 'alias:5'
    && PLI::identityKey(null, null, 0, 7) === 'rm:7' && PLI::identityKey(null, null, 5, 7) === 'rm:7', 'identityKey(): custom code > shared alias > raw material > finished good');
check(PLI::identityKey(null, null, 5) === 'fg:5' && PLI::identityKey('', 0, 5, 0) === 'fg:5', 'identityKey(): the 3-argument call (finished goods) is unchanged: fg:N');

$bFg = PLI::baseProduct(['finished_good_id' => 5, 'raw_material_id' => null, 'fg_product_code' => 'R1055-84', 'fg_description' => 'Blue ink',
    'rm_internal_code' => null, 'rm_description' => null]);
check($bFg === ['kind' => 'fg', 'id' => 5, 'code' => 'R1055-84', 'printed_code' => 'R1055', 'match_code' => 'R1055-84', 'description' => 'Blue ink',
    'label' => 'finished good', 'link' => '/sds/5', 'sds_not_required' => false], 'baseProduct(): finished-good row (match code = its product code, as before)', $bFg);
$bRm = PLI::baseProduct(['finished_good_id' => null, 'raw_material_id' => 7, 'rm_internal_code' => ' KT25-024U-01HA-5GR ', 'rm_description' => ' Ink base ',
    'rm_sds_not_required' => 0, 'fg_product_code' => null]);
check($bRm === ['kind' => 'rm', 'id' => 7, 'code' => 'KT25-024U-01HA-5GR', 'printed_code' => 'KT25-024U-01HA', 'match_code' => 'KT25', 'description' => 'Ink base',
    'label' => 'raw material', 'link' => '/raw-materials/7/edit', 'sds_not_required' => false],
    'baseProduct(): raw-material row: full code, printed without its pack size, aliases match the code before the first hyphen, links to the raw material (its data)', $bRm);
check(PLI::baseProduct(['raw_material_id' => 7, 'rm_internal_code' => 'ZZBOX-01', 'rm_sds_not_required' => 1])['sds_not_required'] === true, 'baseProduct(): No SDS required flag of a raw material');
$bare = PLI::baseProduct(['fg_product_code' => 'E6391-50']);
check($bare['kind'] === 'fg' && $bare['id'] === 0 && $bare['printed_code'] === 'E6391' && $bare['link'] === '/sds/0', 'baseProduct(): a bare fg_* array is a finished good', $bare);
check(PLI::baseProduct(['raw_material_id' => 0, 'rm_internal_code' => 'X-1', 'fg_product_code' => 'R1'])['kind'] === 'fg', 'baseProduct(): raw_material_id 0 is a finished good');

$pseudoRm = PLI::joinedBaseKeys(['kind' => 'rm', 'id' => 3, 'internal_code' => 'DSS0100-20', 'supplier_product_name' => 'Soybean oil', 'sds_not_required' => 0, 'is_resale' => 1]);
check($pseudoRm['finished_good_id'] === null && $pseudoRm['raw_material_id'] === 3 && $pseudoRm['fg_product_code'] === null && $pseudoRm['rm_is_resale'] === 1
    && PLI::baseProduct($pseudoRm)['printed_code'] === 'DSS0100' && PLI::baseProduct($pseudoRm)['description'] === 'Soybean oil',
    'joinedBaseKeys(): a raw_materials row reads like a stored raw-material item', $pseudoRm);
$pseudoFg = PLI::joinedBaseKeys(['id' => 5, 'product_code' => 'R1055', 'description' => 'Blue ink', 'is_active' => 1]);
check($pseudoFg['finished_good_id'] === 5 && $pseudoFg['raw_material_id'] === null && PLI::baseProduct($pseudoFg)['code'] === 'R1055' && $pseudoFg['fg_is_active'] === 1,
    'joinedBaseKeys(): a finished_goods row without kind is a finished good', $pseudoFg);

$rmRow = ['raw_material_id' => 7, 'finished_good_id' => null, 'rm_internal_code' => 'KT25-024U-01HA-5GR', 'rm_description' => 'Ink base'];
check(PLP::resolveIdentity($rmRow) === ['code' => 'KT25-024U-01HA', 'description' => 'Ink base', 'source' => 'base'], 'resolveIdentity(): a raw-material base prints its code without the pack size and its supplier product name', PLP::resolveIdentity($rmRow));
check(PLP::resolveIdentity($rmRow + ['alias_id' => 9, 'alias_customer_code' => 'MS1277-20', 'alias_description' => 'Alias oil'])
    === ['code' => 'MS1277', 'description' => 'Alias oil', 'source' => 'shared_alias'], 'resolveIdentity(): a shared alias of a raw material (pack size cut)');
check(PLP::resolveIdentity($rmRow + ['alias_id' => 9, 'alias_customer_code' => 'MS1277-20', 'alias_description' => ''])['description'] === 'Ink base',
    'resolveIdentity(): alias without a description: the raw material\'s name');
check(PLP::resolveIdentity($rmRow + ['custom_code' => 'ACME-OIL-20', 'custom_description' => 'Acme oil', 'alias_id' => 9, 'alias_customer_code' => 'MS1277-20'])
    === ['code' => 'ACME-OIL-20', 'description' => 'Acme oil', 'source' => 'custom'], 'resolveIdentity(): a custom code is printed as typed');
check(PLP::resolveIdentity(['raw_material_id' => 7, 'rm_internal_code' => 'ZZOIL', 'rm_description' => null]) === ['code' => 'ZZOIL', 'description' => '', 'source' => 'base'],
    'resolveIdentity(): blank supplier name: no description (the identifier prints the code alone)');
$pl = static fn (array $i): string => PLP::resolveIdentity($i)['code'];
check($pl(['custom_code' => 'ABC-123', 'alias_id' => 5, 'alias_customer_code' => 'UV00-9500-2G', 'fg_product_code' => 'E6391-50']) === 'ABC-123'
    && $pl(['alias_id' => 5, 'alias_customer_code' => 'UV00-9500-2G', 'fg_product_code' => 'E6391-50']) === 'UV00-9500'
    && $pl(['fg_product_code' => 'E6391-50']) === 'E6391' && $pl(['fg_product_code' => 'R1055']) === 'R1055'
    && PLP::resolveIdentity(['fg_product_code' => 'R1055', 'fg_description' => 'Blue ink'])['description'] === 'Blue ink',
    'resolveIdentity(): finished-good items print as before');

// ---------------------------------------------------------------------
echo "\nb. aliasBelongsTo()\n";
$db->rms = [
    7 => ['id' => 7, 'internal_code' => 'ZZOIL-20', 'supplier_product_name' => 'Oil', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],
    8 => ['id' => 8, 'internal_code' => 'ZZOIL-55', 'supplier_product_name' => 'Oil drum', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],
];
$oil   = PLI::baseProduct(['raw_material_id' => 7, 'rm_internal_code' => 'ZZOIL-20']);
$oil55 = PLI::baseProduct(['raw_material_id' => 8, 'rm_internal_code' => 'ZZOIL-55']);
check(PLI::aliasBelongsTo(PLI::baseProduct(['fg_product_code' => 'R1055']), 'r1055') && !PLI::aliasBelongsTo(PLI::baseProduct(['fg_product_code' => 'R1055']), 'R1056'),
    'finished good: the alias base is its product code (any case)');
check(PLI::aliasBelongsTo($oil, 'ZZOIL', $db) && !PLI::aliasBelongsTo($oil55, 'ZZOIL', $db), 'raw material: only the row the base resolves to (lowest id), not a pack sibling');
check(!PLI::aliasBelongsTo($oil, 'ZZOIL-20', $db) && !PLI::aliasBelongsTo($oil, 'ZZOI', $db), 'raw material: the alias base must be its code before the first hyphen');
$db->fgWithFormula['ZZOIL'] = 41;
check(!PLI::aliasBelongsTo($oil, 'ZZOIL', $db), 'raw material: a finished good with a current formula owns the base');
$db->fgWithFormula = [];

// ---------------------------------------------------------------------
echo "\nc. status()\n";
$row = static fn (int $v, string $at, ?string $created = null, ?int $src = null): array
    => ['version' => $v, 'published_at' => $at, 'created_at' => $created ?? $at, 'source_fg_version' => $src];
$rmItem = ['id' => 21, 'is_active' => 1, 'raw_material_id' => 7, 'finished_good_id' => null, 'rm_internal_code' => 'ZZOIL-20', 'auto_republish' => 1,
    'updated_at' => '2026-12-01 00:00:00', 'manufacturer_updated_at' => '2026-12-01 00:00:00'];
// v2: English first (08:00), the other languages later from the same data (10:00)
$v2 = ['en' => $row(2, '2026-12-10 08:00:00'), 'es' => $row(2, '2026-12-10 10:00:00'), 'fr' => $row(2, '2026-12-10 10:00:00'), 'de' => $row(2, '2026-12-10 10:00:00')];
$res = static fn (string $code, string $label, string $reason, ?int $v): array => ['code' => $code, 'label' => $label, 'reason' => $reason, 'version' => $v, 'source_fg_version' => null];

check(PLI::status($rmItem, [], null, $langs, null) === $res('never', 'Never published', 'Bulk publish creates it once ZZOIL-20 clears the checks — use Publish to do it now', null),
    'never published (automatic republish on): bulk publish creates it', PLI::status($rmItem, [], null, $langs, null));
check(PLI::status(['auto_republish' => 0] + $rmItem, [], null, $langs, null) === $res('never', 'Never published', 'Not generated by bulk publish (automatic republish is off) — use Publish', null),
    'never published (frozen): only Publish');
check(PLI::status($rmItem, $v2, null, $langs, '2026-12-10 07:59:59') === $res('current', 'Current', '', 2), 'data changed before the current version: current, no base version (source_fg_version null)');
check(PLI::status($rmItem, $v2, null, $langs, '2026-12-10 08:00:00')['code'] === 'current', 'a change in the same second as the first publish is not newer (as Rule 2)');
// Post-fix review: stored UTC strings are compared as they are (as Rule 2). strtotime() reads them in the
// admin zone, where a UTC 02:xx on the US spring-forward Sunday sorts after 03:xx.
$dstPrev = date_default_timezone_get();
date_default_timezone_set('America/Chicago');
$vDst = ['en' => $row(1, '2027-03-14 02:50:10'), 'es' => $row(1, '2027-03-14 02:50:10'), 'fr' => $row(1, '2027-03-14 02:50:10'), 'de' => $row(1, '2027-03-14 02:50:10')];
check(PLI::status($rmItem, $vDst, null, $langs, '2027-03-14 03:05:00')['code'] === 'stale'
    && PLI::currentVersionFirstPublishedAt(['en' => $row(1, '2027-03-14 03:05:00'), 'es' => $row(1, '2027-03-14 02:50:10')]) === '2027-03-14 02:50:10',
    'UTC times on the US spring-forward Sunday: compared as stored, not in the admin zone (stale; earliest first publish)');
date_default_timezone_set($dstPrev);
check(PLI::status($rmItem, $v2, null, $langs, '2026-12-10 09:00:00') === $res('stale', 'Stale', "ZZOIL-20's data changed since this document was published", 2),
    'data changed after the version was FIRST published (English at 08:00), although later languages are newer: stale', PLI::status($rmItem, $v2, null, $langs, '2026-12-10 09:00:00'));
check(PLI::status($rmItem, $v2, null, $langs, null)['code'] === 'current', 'an explicit null data time skips the check');
check(PLI::status($rmItem, array_map(static fn (array $r): array => ['source_fg_version' => 3] + $r, $v2), 9, $langs, '2026-01-01 00:00:00') === $res('current', 'Current', '', 2),
    'no base sheet: a base version (fgLatest, source_fg_version) is never read; never "unknown"');
check(PLI::status(['rm_internal_code' => ''] + $rmItem, $v2, null, $langs, '2026-12-11 00:00:00')['reason'] === "the raw material's data changed since this document was published", 'blank code: "the raw material"');
check(PLI::status(['updated_at' => '2026-12-11 00:00:00'] + $rmItem, $v2, null, $langs, null) === $res('stale', 'Stale', 'Identity changed since last publish', 2), 'identity edited after the last publish: stale (as a finished good)');
check(PLI::status(['manufacturer_updated_at' => '2026-12-11 00:00:00'] + $rmItem, $v2, null, $langs, null) === $res('stale', 'Stale', 'Manufacturer details changed since last publish', 2), 'manufacturer edited: stale');
check(PLI::status($rmItem, ['de' => $row(1, '2026-11-01 00:00:00')] + $v2, null, $langs, null) === $res('stale', 'Stale', 'Missing DE at v2', 2), 'a language missing at the current version: stale');
check(PLI::status(['updated_at' => '2026-12-11 00:00:00'] + $rmItem, $v2, null, $langs, '2026-12-10 09:00:00')['reason'] === "ZZOIL-20's data changed since this document was published", 'the data change is reported first');
check(PLI::status(['is_active' => 0] + $rmItem, $v2, null, $langs, '2026-12-11 00:00:00') === $res('retired', 'Retired', '', null), 'retired');
check(PLI::currentVersionFirstPublishedAt($v2) === '2026-12-10 08:00:00' && PLI::currentVersionFirstPublishedAt([]) === null
    && PLI::currentVersionFirstPublishedAt(['en' => $row(3, '2026-12-12 09:00:00'), 'es' => $row(2, '2026-12-01 09:00:00')]) === '2026-12-12 09:00:00'
    && PLI::currentVersionFirstPublishedAt(['en' => ['version' => 1, 'published_at' => null, 'created_at' => '2026-12-02 00:00:00']]) === '2026-12-02 00:00:00',
    'currentVersionFirstPublishedAt(): the earliest publish at the highest version (created_at when published_at is empty)');
// Without the 5th argument status() reads the raw material's data time itself (one item).
$db->constituents[7] = [['cas' => '7777701-77-1', 'updated_at' => '2026-12-10 09:30:00']];
$n = count($db->log);
check(PLI::status($rmItem, $v2, null, $langs)['code'] === 'stale' && count($db->log) > $n, '4-argument call on a raw-material item: the data time is looked up (its constituents changed at 09:30)');
$n = count($db->log);
check(PLI::status($rmItem, [], null, $langs)['code'] === 'never' && count($db->log) === $n, '... and not looked up for an item never published');
$db->constituents = [];

// Finished-good items: exactly the results before migration 077.
$fgItem = ['id' => 11, 'is_active' => 1, 'finished_good_id' => 5, 'raw_material_id' => null, 'updated_at' => '2026-12-01 00:00:00', 'manufacturer_updated_at' => '2026-12-01 00:00:00'];
$fgV = array_map(static fn (array $r): array => ['source_fg_version' => 3] + $r, $v2);
$fgRes = static fn (string $code, string $label, string $reason, ?int $v, ?int $s): array => ['code' => $code, 'label' => $label, 'reason' => $reason, 'version' => $v, 'source_fg_version' => $s];
$fgCases = [
    'never'           => [PLI::status($fgItem, [], 3, $langs), $fgRes('never', 'Never published', 'Not generated by bulk publish until the base SDS is republished — use Publish', null, null)],
    'base gone'       => [PLI::status($fgItem, $fgV, null, $langs), $fgRes('stale', 'Stale', 'Derived from base v3, but the finished good has no published base SDS', 2, 3)],
    'base not live'   => [PLI::status($fgItem, $fgV, 2, $langs), $fgRes('stale', 'Stale', 'Derived from base v3, which is not published (latest is v2)', 2, 3)],
    'base newer'      => [PLI::status($fgItem, $fgV, 4, $langs), $fgRes('stale', 'Stale', 'Base SDS v4 is newer than v3', 2, 3)],
    'identity'        => [PLI::status(['updated_at' => '2026-12-11 00:00:00'] + $fgItem, $fgV, 3, $langs), $fgRes('stale', 'Stale', 'Identity changed since last publish', 2, 3)],
    'manufacturer'    => [PLI::status(['manufacturer_updated_at' => '2026-12-11 00:00:00'] + $fgItem, $fgV, 3, $langs), $fgRes('stale', 'Stale', 'Manufacturer details changed since last publish', 2, 3)],
    'missing'         => [PLI::status($fgItem, ['fr' => ['source_fg_version' => 3] + $row(1, '2026-11-01 00:00:00')] + $fgV, 3, $langs), $fgRes('stale', 'Stale', 'Missing FR at v2', 2, 3)],
    'legacy'          => [PLI::status($fgItem, $v2, 3, $langs), $fgRes('unknown', 'Unknown', 'Legacy version — base SDS version unknown', 2, null)],
    'current'         => [PLI::status($fgItem, $fgV, 3, $langs), $fgRes('current', 'Current', '', 2, 3)],
    'retired'         => [PLI::status(['is_active' => 0] + $fgItem, $fgV, 3, $langs), $fgRes('retired', 'Retired', '', null, null)],
    'data time given' => [PLI::status($fgItem, $fgV, 3, $langs, '2026-12-31 00:00:00'), $fgRes('current', 'Current', '', 2, 3)],
];
foreach ($fgCases as $name => [$got, $want]) {
    check($got === $want, "finished-good item, {$name}: as before migration 077", $got);
}

// ---------------------------------------------------------------------
echo "\nd. rawMaterialUpstreamTimes() (Rule 2's inputs)\n";
$db->rms = [
    3 => ['id' => 3, 'internal_code' => 'ZZDRY-20', 'updated_at' => '2026-01-01 00:00:00'],
    4 => ['id' => 4, 'internal_code' => 'ZZWAX-20', 'updated_at' => '2026-05-01 00:00:00'],
    5 => ['id' => 5, 'internal_code' => 'ZZOIL-20', 'updated_at' => '2026-01-01 00:00:00'],
];
$db->constituents = [5 => [['cas' => '7777702-77-2', 'updated_at' => '2026-02-01 00:00:00'], ['cas' => '7777703-77-3', 'updated_at' => '2026-01-20 00:00:00']], 3 => [['cas' => '7777704-77-4', 'updated_at' => '2025-12-01 00:00:00']]];
$db->cpds = ['7777703-77-3' => '2026-03-01 00:00:00'];
$db->textEdits = [5 => '2026-01-15 00:00:00', 3 => '2026-06-01 12:00:00'];
$up = BP::rawMaterialUpstreamTimes($db, [5, '4', 0, -1, 5, 3, 99]);
ksort($up);
check($up === [3 => '2026-06-01 12:00:00', 4 => '2026-05-01 00:00:00', 5 => '2026-03-01 00:00:00'],
    'the latest of the raw material, its constituents, active CAS determinations on them and its resale SDS text edit; ids cleaned; unknown ids absent', $up);
$n = count($db->log);
check(BP::rawMaterialUpstreamTimes($db, []) === [] && BP::rawMaterialUpstreamTimes($db, [0, -3]) === [] && count($db->log) === $n, 'no ids: no query');
$viaItem = PLI::rawMaterialDataChangedAt([3, 4, 5], $db);
ksort($viaItem);
check($viaItem === $up, 'PrivateLabelItem::rawMaterialDataChangedAt() is the same helper');
$db->constituents = [];
$db->cpds = [];
$db->textEdits = [];

// ---------------------------------------------------------------------
echo "\ne. Gates (R3)\n";
$db->rms = [
    1  => ['id' => 1, 'internal_code' => 'ZZFG-01', 'sds_not_required' => 1, 'updated_at' => '2026-01-01 00:00:00'],    // No SDS required AND shadowed AND unreviewed
    2  => ['id' => 2, 'internal_code' => 'ZZFG-20', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],    // shadowed, unreviewed
    3  => ['id' => 3, 'internal_code' => 'ZZDRY-20', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],   // unreviewed, composition
    4  => ['id' => 4, 'internal_code' => 'ZZWAX-20', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],   // reviewed, no composition
    5  => ['id' => 5, 'internal_code' => 'ZZOIL-20', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],   // reviewed (CAS determination), composition
    6  => ['id' => 6, 'internal_code' => '', 'sds_not_required' => 0, 'updated_at' => '2026-01-01 00:00:00'],           // no code, unreviewed
];
$db->fgWithFormula = ['ZZFG' => 41];
$db->constituents  = [3 => [['cas' => '7777705-77-5', 'updated_at' => '2026-01-01 00:00:00']], 5 => [['cas' => '7777706-77-6', 'updated_at' => '2026-01-01 00:00:00']]];
$db->cpds          = ['7777706-77-6' => '2026-01-01 00:00:00'];
$db->audited       = [4 => true];
$unreviewed = static fn (string $c): string => "Raw material {$c} has not been reviewed: no one has saved its data or entered a CAS determination for it. "
    . 'Enter its composition under Raw Materials, then publish this private label SDS.';
$noComp = 'Raw material ZZWAX-20 has no composition entered, so its private label SDS would say it is not hazardous. '
    . 'Enter its constituents from the vendor SDS, or, if it really has no hazardous ingredients, publish this private label SDS by hand (Publish); bulk publish then keeps it current.';
$shadowMsg = 'Raw material ZZFG-20 has the code of finished good ZZFG, which has a current formula, so its SDS comes from that finished good. Add the item on finished good ZZFG instead.';
check(PLI::shadowedMessage('ZZFG-20', 'ZZFG') === $shadowMsg, 'the shadowed message');
foreach ([false, true] as $auto) {
    $w = $auto ? 'bulk' : 'by hand';
    check(PLP::rawMaterialBlock($db->rms[1], $db, $auto) === RawMaterial::sdsNotRequiredMessage('ZZFG-01'), "{$w}: No SDS required is checked first");
    check(PLP::rawMaterialBlock($db->rms[2], $db, $auto) === $shadowMsg, "{$w}: then the code of a finished good with a current formula");
    check(PLP::rawMaterialBlock($db->rms[3], $db, $auto) === $unreviewed('ZZDRY-20'), "{$w}: then reviewed");
    check(PLP::rawMaterialBlock($db->rms[6], $db, $auto) === $unreviewed('#6'), "{$w}: a raw material without a code is named by its id");
    check(PLP::rawMaterialBlock($db->rms[5], $db, $auto) === null, "{$w}: reviewed (a CAS determination on a constituent) with a composition passes");
}
check(PLP::rawMaterialBlock($db->rms[4], $db) === null, 'by hand: reviewed without a composition passes (as a resale SDS published by hand)');
check(PLP::rawMaterialBlock($db->rms[4], $db, true) === $noComp, 'bulk: no composition is refused ...', PLP::rawMaterialBlock($db->rms[4], $db, true));
check(PLP::rawMaterialBlock($db->rms[4], $db, true, true) === null, '... unless this item was published by hand before');
check(PLP::rawMaterialBlock($db->rms[3], $db, false, false, [3 => true]) === null, 'a reviewed set given by the caller is used');
$review = new ReflectionMethod(PLP::class, 'reviewBlock');
$review->setAccessible(true);
$same = true;
foreach ([false, true] as $rv) {
    foreach ([false, true] as $nc) {
        foreach ([false, true] as $pb) {
            $same = $same && (($review->invoke(null, 'X', $rv, $nc, $pb) === null) === (R::resaleAutoPublishBlock('X', $rv, $nc, $pb) === null));
        }
    }
}
check($same, 'the review decision is the resale rule itself (SDSReadinessService::resaleAutoPublishBlock()) in every case');
$all = implode(' ', [$unreviewed('X'), $noComp]);
check(!str_contains($all, 'resale') && !str_contains($all, 'Readiness Check'), 'the wording never asks for a resale SDS under the raw material\'s own code');
check(R::resaleAutoPublishBlock('ZZR', false, false, false) === 'Resale raw material ZZR has not been reviewed: no one has saved its data or entered a CAS determination for it. Enter its composition under Raw Materials, then publish it from the SDS Creation Readiness Check.'
    && R::resaleAutoPublishBlock('ZZR', true, true, false) === 'Resale raw material ZZR has no composition entered, so its sheet would say it is not hazardous. Enter its constituents from the vendor SDS, or, if it really has no hazardous ingredients, publish its first resale SDS by hand from the SDS Creation Readiness Check.',
    'the resale messages are unchanged');

check(PLP::BULK_CHANGE_SUMMARIES === ['Bulk publish (private label)', 'Bulk publish (private label, 2-year republish)'] && BP::AGE_PL_CHANGE_SUMMARY === PLP::BULK_CHANGE_SUMMARIES[1],
    'rows bulk publish writes (its two change summaries) are not "published by hand"');
$db->pl = [
    ['item_id' => 33, 'status' => 'published', 'change_summary' => 'Item created'],
    ['item_id' => 34, 'status' => 'published', 'change_summary' => 'Bulk publish (private label)'],
    ['item_id' => 35, 'status' => 'published', 'change_summary' => 'Bulk publish (private label, 2-year republish)'],
    ['item_id' => 41, 'status' => 'draft', 'change_summary' => 'Item created'],
    ['item_id' => 42, 'status' => 'published', 'change_summary' => null],
];
$byHand = PLP::itemsPublishedByHand([33, 34, 35, 41, 42, 0], $db);
ksort($byHand);
check($byHand === [33 => true, 42 => true], 'itemsPublishedByHand(): published rows bulk publish did not write', $byHand);
check(PLP::itemsPublishedByHand([], $db) === [], 'itemsPublishedByHand(): no items');
$it = static fn (int $id, ?int $rm, ?int $fg = null): array => ['id' => $id, 'raw_material_id' => $rm, 'finished_good_id' => $fg];
$blocks = PLP::rawMaterialAutoBlocks([$it(31, 3), $it(32, 4), $it(33, 4), $it(34, 4), $it(35, 4), $it(36, 5), $it(37, null, 5), $it(38, 99), $it(39, 1), $it(40, 2), $it(42, 4)], $db);
ksort($blocks);
check($blocks === [31 => $unreviewed('ZZDRY-20'), 32 => $noComp, 34 => $noComp, 35 => $noComp, 38 => 'Raw material #99 not found', 39 => RawMaterial::sdsNotRequiredMessage('ZZFG-01'), 40 => $shadowMsg],
    'rawMaterialAutoBlocks(): per item; published by hand passes (33, 42), bulk-written rows do not (34, 35); finished-good items and good raw materials are absent', $blocks);
check(PLP::rawMaterialAutoBlocks([$it(37, null, 5)], $db) === [], 'rawMaterialAutoBlocks(): only finished-good items: nothing');
$db->audited = [];
$db->pl = [];

// ---------------------------------------------------------------------
echo "\nf. Work items and publishing (R4)\n";
$w = BP::privateLabelWorkItem(['id' => 0, 'rm_id' => 5, 'product_code' => 'ZZOIL-20'], ['id' => 36, 'manufacturer_id' => 4, 'raw_material_id' => 5, 'rm_internal_code' => 'ZZOIL-20'], 0, null);
check($w['rm_id'] === 5 && $w['id'] === 0 && $w['source_fg_version'] === 0 && $w['pl_code'] === 'ZZOIL' && $w['pl_source'] === 'base' && $w['language'] === 'all',
    'work item: rm_id, no finished good, no base sheet version, prints the raw material\'s code without its pack size', $w);
$wi = BP::rawMaterialPrivateLabelWorkItems([['pl_item_id' => 36, 'rm_id' => 5, 'product_code' => 'ZZOIL-20', 'why' => 'stale', 'item' => ['id' => 36, 'manufacturer_id' => 4, 'raw_material_id' => 5, 'rm_internal_code' => 'ZZOIL-20']]]);
check(count($wi) === 1 && $wi[0]['rm_id'] === 5 && empty($wi[0]['age_due']) && empty($wi[0]['completion']), 'a stale item: one plain work item');
$batches = BP::planWorkerBatches(array_merge($wi, [['id' => 5, 'product_code' => 'R5', 'language' => 'en', 'version' => 2]]), 2, $langs);
check(count($batches) === 2 && count(array_filter($batches, static fn (array $b): bool => count($b) === 1 && isset($b[0]['rm_id']))) === 1,
    'it runs apart from finished good 5 (same number, other kind)', $batches);
$p = (new ReflectionMethod(PLP::class, 'publishItemFromBase'))->getParameters()[2];
check($p->getName() === 'sourceFgVersion' && $p->getType() !== null && $p->getType()->allowsNull(), 'publishItemFromBase(): the base sheet version may be null');
$pub = $src('src/Services/PrivateLabelPublisher.php');
$one = fn_body($pub, 'private function publishOne(');
check(str_contains($one, "if (\$rmId !== null) {\n            \$sourceFgVersion = null;\n        }") && str_contains($one, "\$row['raw_material_id'] = \$rmId;")
    && str_contains($one, "'finished_good_id'    => \$fgId,"), 'publishOne(): a raw-material row stores raw_material_id, finished_good_id NULL and source_fg_version NULL');
$grp = fn_body($pub, 'private function republishRawMaterialGroup(');
$rld = fn_body($pub, 'private static function rawMaterialLangData(');
check(str_contains($rld, '$base          = $generator->computeBaseForResaleRawMaterial($rmId);') && str_contains($grp, '[$baseLangData, $skipReason] = self::rawMaterialLangData($rmId, $languages, $db);')
    && str_contains($grp, '$this->publishOne($item, $baseLangData, null, $userId, $changeSummary, $trigger, [], $readAt)')
    && str_contains($grp, 'self::rawMaterialBlock($rm, $db)') && !str_contains($grp . $rld, 'LatestBaseVersions'),
    'by hand: built from the raw material\'s data with the by-hand gates; no base sheet is looked for');
check(str_contains($rld, 'tradeSecretProp65Error') && str_contains($rld, 'self::gatedLangData($generator, $base, $languages, $db)')
    && str_contains(fn_body($pub, 'private static function gatedLangData('), 'missingHazardDataError') && str_contains(fn_body($pub, 'private static function gatedLangData('), 'transportNotDeterminedError'),
    'the render gates of finished goods: trade-secret Prop 65, missing hazard data, transport');
// Review finding (bulk-cascade): a change to the raw material while its items publish is never lost.
$readAt = strpos($grp, '$readAt = PublishClock::nowUtc();');
check(str_contains($grp, '$changed = PrivateLabelItem::rawMaterialDataChangedAt([$rmId], $db)[$rmId] ?? null;')
    && str_contains($grp, '(string) $changed >= $readAt') && $readAt !== false
    && $readAt < strpos($grp, 'self::rawMaterialLangData($rmId, $languages, $db)'),
    'by hand: the read time is taken before the data is read, and the data is read (and gated) again before an item when it changed at or after that');
check(str_contains($one, "\$readTs = \$dataReadAt !== null ? PublishClock::parseUtc(\$dataReadAt) : null;\n        if (\$rmId !== null && \$readTs !== null && PublishClock::nowUtc(\$readTs - 1) < \$now) {\n            \$now = PublishClock::nowUtc(\$readTs - 1);")
    && str_contains($one, "'published_at'        => \$now,")
    && str_contains(fn_body($pub, 'public function publishItemFromBase('), '$this->publishOne($item, $baseLangData, $sourceFgVersion, $userId, $changeSummary, $trigger, $auditExtra, $dataReadAt);'),
    'publishOne(): a raw-material document is stamped one second before its data was read (a change in the read\'s second is newer; never later than now); a finished-good one with the insert time, as before');
$pi = (new ReflectionMethod(PLP::class, 'publishItemFromBase'))->getParameters();
check(count($pi) === 8 && $pi[7]->getName() === 'dataReadAt' && $pi[7]->isOptional() && $pi[7]->getDefaultValue() === null && $pi[6]->getName() === 'auditExtra',
    'publishItemFromBase(): $dataReadAt is a new last, optional parameter (existing calls unchanged)');

// ---------------------------------------------------------------------
echo "\ng. Product list\n";
$opts = PLC::productOptions(
    [['id' => 5, 'product_code' => 'R1055', 'description' => 'Blue ink'], ['id' => 6, 'product_code' => '100', 'description' => '']],
    [['id' => 3, 'internal_code' => 'DSS0100-20', 'supplier_product_name' => 'Soybean oil', 'is_resale' => 0],
     ['id' => 4, 'internal_code' => 'OIL7', 'supplier_product_name' => 'Castor oil', 'is_resale' => 1],
     ['id' => 2, 'internal_code' => 'r1055', 'supplier_product_name' => '  ', 'is_resale' => 0],
     ['id' => 9, 'internal_code' => '20', 'supplier_product_name' => 'Twenty', 'is_resale' => 0]]
);
check(array_column($opts, 'text') === ['100 (finished good)', '20 — Twenty (raw material)', 'DSS0100-20 — Soybean oil (raw material)', 'OIL7 — Castor oil (raw material, resale)',
    'R1055 — Blue ink (finished good)', 'r1055 (raw material)'],
    'option text says the kind; resale raw materials say so; no " — " without a description; sorted by code as text (case-insensitive), a finished good first on equal codes', array_column($opts, 'text'));
check(array_column($opts, 'key') === ['fg:6', 'rm:9', 'rm:3', 'rm:4', 'fg:5', 'rm:2'], 'option values fg:N / rm:N', array_column($opts, 'key'));
check($opts[2]['code'] === 'DSS0100-20' && $opts[2]['printed_code'] === 'DSS0100' && $opts[2]['kind'] === 'rm' && $opts[2]['id'] === 3, 'the full code is shown; the printed code is cut');
check(PLC::productOptions([], []) === [], 'nothing to list');

// ---------------------------------------------------------------------
echo "\nh. Source pins\n";
$mig = $src('migrations/077_private_label_raw_materials.sql');
check($mig !== '' && substr_count($mig, 'INFORMATION_SCHEMA') >= 8 && substr_count($mig, 'PREPARE stmt FROM @sql;') === substr_count($mig, 'DEALLOCATE PREPARE stmt;'),
    'migration 077: every ALTER guarded (INFORMATION_SCHEMA + PREPARE/EXECUTE)');
$keyDef = substr($mig, (int) strpos($mig, "SET @identity_key_def"), 900);
$pos = static fn (string $s): int => (int) strpos($keyDef, $s);
check($pos("CONCAT(''code:''") < $pos("CONCAT(''alias:''") && $pos("CONCAT(''alias:''") < $pos("CONCAT(''rm:''") && $pos("CONCAT(''rm:''") < $pos("CONCAT(''fg:''")
    && $pos("CONCAT(''code:''") > 0, 'migration 077: identity_key code: > alias: > rm: > fg: (identityKey())');
check(str_contains($mig, 'ADD CONSTRAINT `chk_pli_one_base` CHECK ((`finished_good_id` IS NULL) <> (`raw_material_id` IS NULL))')
    && str_contains($mig, 'CONSTRAINT `fk_pli_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`) ON DELETE RESTRICT')
    && str_contains($mig, 'CONSTRAINT `fk_plsds_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`)')
    && str_contains($mig, "INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('077_private_label_raw_materials');"),
    'migration 077: one base per item (CHECK), RESTRICT keys on both tables, recorded in schema_migrations');
check(!preg_match('/(ALTER TABLE|INSERT INTO|UPDATE)\s+`?sds_versions/i', $mig), 'migration 077 never touches sds_versions');
// Review finding (schema-deploy): private_label_sds is altered before private_label_items, and the
// code names raw_material_id only once both tables have it.
$firstSds   = strpos($mig, 'ALTER TABLE `private_label_sds`');
$firstItems = strpos($mig, 'ALTER TABLE `private_label_items`');
check($firstSds !== false && $firstItems !== false && $firstSds < $firstItems
    && strrpos($mig, 'ALTER TABLE `private_label_sds`') < $firstItems && strpos($mig, 'SET SESSION foreign_key_checks = @fkc_saved;') < $firstItems,
    'migration 077: every private_label_sds step (column, index, key) runs before the first private_label_items step');
$hasCol = fn_body($src('src/Models/PrivateLabelItem.php'), 'public static function hasRawMaterialColumn(');
check(str_contains($hasCol, "TABLE_NAME IN ('private_label_items', 'private_label_sds') AND COLUMN_NAME = 'raw_material_id'")
    && str_contains($hasCol, 'HAVING COUNT(*) = 2') && str_contains($hasCol, 'static $has = null;') && str_contains($hasCol, 'catch (\Throwable $e)'),
    'hasRawMaterialColumn(): true only when BOTH tables have raw_material_id (cached; false on error)');
$plcSrc = str_replace("\r\n", "\n", $src('src/Controllers/PrivateLabelController.php'));
check(substr_count($plcSrc, "PrivateLabelItem::rawMaterialJoin('pl', \$db)") === 3
    && str_contains($plcSrc, "if (PrivateLabelItem::hasRawMaterialColumn(\$db)) {\n                \$where[]  = 'pl.raw_material_id = ?';"),
    'documents, download and preview name private_label_sds.raw_material_id only through that check (rawMaterialJoin(), the rm_id filter)');
check(str_contains(fn_body($src('src/Models/PrivateLabelItem.php'), 'private static function selectFragment('), 'LEFT JOIN finished_goods fg ON fg.id = i.finished_good_id')
    && str_contains($src('src/Services/PrivateLabelZip.php'), 'LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id')
    && substr_count($src('src/Controllers/PrivateLabelController.php'), 'LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id') === 3
    && !preg_match('/\n\s+(INNER )?JOIN finished_goods fg ON fg\.id = (pl|i)\.finished_good_id/', $src('src/Controllers/PrivateLabelController.php')),
    'registry, ZIP, documents, download and preview read both kinds (LEFT JOIN finished_goods)');
foreach (['src/Services/PrivateLabelPublisher.php', 'src/Models/PrivateLabelItem.php', 'src/Controllers/PrivateLabelController.php', 'src/Services/PrivateLabelZip.php', 'scripts/check-pl-duplicates.php'] as $f) {
    $s = $src($f);
    check($s !== '' && !preg_match("/insert\\(\\s*'sds_versions'|INTO\\s+`?sds_versions|UPDATE\\s+`?sds_versions/i", $s), "{$f}: never writes sds_versions");
}
check(!is_file($basePath . '/src/Services/ResaleSheetPublisher.php'), 'no ResaleSheetPublisher: no SDS is published under the raw material\'s own code');
$sc = $src('src/Controllers/SDSController.php');
$pr = fn_body($sc, 'public function publishResale(');
check($pr !== '' && !str_contains($pr, 'PrivateLabel') && !str_contains($sc, 'publishForRawMaterial') && !str_contains($pr, 'resaleAutoPublishError')
    && substr_count($sc, 'PrivateLabelPublisher())->publishForFinishedGood(') === 1 && substr_count($sc, 'PrivateLabelPublisher())->') === 1,
    'SDSController: the resale publish has no private-label cascade; only the finished-good publish cascades (as before 077)');
$rd = $src('src/Services/SDSReadinessService.php');
check(!str_contains($rd, 'PL_RESALE_CHANGE_SUMMARY') && str_contains($rd, "AND COALESCE(change_summary, '') <> ?\",") && !str_contains($rd, "NOT IN (?, ?)")
    && !str_contains($rd, 'private_label'), 'SDSReadinessService: the "published by hand" rule of resale SDSs is unchanged');
$bp = $src('src/Controllers/BulkPublishController.php');
$rs = fn_body($bp, 'public static function computeEligibleResaleItems(');
$candidateSql = <<<'SQL'
        $candidates = $db->fetchAll(
            "SELECT rm.id AS rm_id,
                    SUBSTRING_INDEX(rm.internal_code, '-', 1) AS base_code,
                    rm.internal_code,
                    rm.updated_at,
                    rm.supplier_product_name,
                    (rep.rep_id IS NOT NULL) AS alias_representative
             FROM raw_materials rm
             LEFT JOIN (
                 SELECT MIN(r2.id) AS rep_id
                 FROM raw_materials r2
                 INNER JOIN (
                     SELECT DISTINCT internal_code_base
                     FROM aliases
                 ) al ON al.internal_code_base = SUBSTRING_INDEX(r2.internal_code, '-', 1)
                 GROUP BY SUBSTRING_INDEX(r2.internal_code, '-', 1)
             ) rep ON rep.rep_id = rm.id
             WHERE " . \SDS\Models\RawMaterial::sqlNeedsSds('rm') . "
               AND (rep.rep_id IS NOT NULL" . (\SDS\Models\RawMaterial::hasIsResaleColumn($db) ? "
                    OR rm.is_resale = 1" : '') . "
                    OR EXISTS (
                        SELECT 1 FROM sds_versions sv
                        WHERE sv.raw_material_id = rm.id
                          AND sv.alias_id IS NULL
                          AND sv.finished_good_id IS NULL
                          AND sv.status = 'published'
                          AND sv.is_deleted = 0
                    ))
               AND NOT EXISTS (
                 SELECT 1 FROM finished_goods fg
                 INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                 WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, '-', 1)
             )
             ORDER BY rm.id"
        );
SQL;
check($rs !== '' && str_contains($rs, $candidateSql) && !str_contains($rs, 'private_label'),
    'the resale candidate SQL is exactly as before 077 (private-label items never make a raw material a resale candidate)');
$up = fn_body($bp, 'public static function rawMaterialUpstreamTimes(');
check(str_contains($rs, '$rmMaxUpstream = self::rawMaterialUpstreamTimes($db, $rmIds);') && !str_contains($rs, 'FROM resale_sds_text_edits')
    && str_contains($up, 'SELECT id, updated_at FROM raw_materials WHERE id IN') && str_contains($up, 'FROM raw_material_constituents')
    && str_contains($up, 'INNER JOIN competent_person_determinations cpd') && str_contains($up, 'FROM resale_sds_text_edits'),
    'Rule 2\'s four inputs live in rawMaterialUpstreamTimes(), shared by resale items and raw-material private labels');
check(str_contains(fn_body($src('src/Models/PrivateLabelItem.php'), 'public static function rawMaterialDataChangedAt('), 'BulkPublishController::rawMaterialUpstreamTimes('),
    'staleness of a raw-material item reads the same helper');
$wk = $src('scripts/publish-worker.php');
check(str_contains($wk, "'Bulk publish (private label)'") && str_contains($wk, '\SDS\Controllers\BulkPublishController::AGE_PL_CHANGE_SUMMARY : \'Bulk publish (private label)\''),
    'the worker writes the two change summaries BULK_CHANGE_SUMMARIES lists');
$plc = $src('src/Controllers/PrivateLabelController.php');
$info = fn_body($plc, 'private static function productInfoFor(');
check(str_contains($info, "'base_version' => null,") && str_contains($info, 'PrivateLabelPublisher::rawMaterialBlock($rm, $db)')
    && str_contains($info, "Publishing it makes no SDS under the raw material\\'s own code.") && !str_contains($plc, 'resale SDS is published first'),
    'the item form: a raw material has no base version, its by-hand gates decide "Publish SDS now", no "resale SDS first" text');
// Review findings (publish-gates, ui-views): on the create form a finished good's "Publish SDS now"
// is set the moment it is picked, from its option (as before 077); Save waits for a raw material's check.
$fgHelp = new ReflectionMethod(PLC::class, 'fgPublishHelp');
$fgHelp->setAccessible(true);
check($fgHelp->invoke(null) === 'Generates a PDF for each language (EN, ES, FR, DE) from the latest published base SDS.'
    && str_contains($info, "'help'         => \$latest !== null ? self::fgPublishHelp() : self::PUBLISH_HELP_NONE,"),
    'finished good: the help text under "Publish SDS now" as before 077 (one source for the form and productInfo)');
$ci = fn_body($plc, 'public function createItem(');
check(str_contains($ci, '$fgLatestVersions = $fgIds !== [] ? PrivateLabelItem::fgLatestBaseVersions($fgIds) : [];')
    && str_contains($ci, "'fgLatestVersions' => \$fgLatestVersions,") && str_contains($ci, "'publishHelpFg'   => self::fgPublishHelp(),"),
    'create form: every listed finished good\'s latest base SDS version goes to the page (one query, as before 077)');
$form = str_replace("\r\n", "\n", $src('src/Views/private-label/item-form.php'));
check(str_contains($form, "<?php if (\$p['kind'] === 'fg'): ?>data-base-version=\"<?= (int) ((\$fgLatestVersions ?? [])[\$p['id']] ?? 0) ?>\"<?php endif; ?>")
    && str_contains($form, "if (!p || p.kind !== 'fg' || p.baseVersion === null || isNaN(p.baseVersion)) return null;")
    && str_contains($form, "var known = knownPublishInfo(selectedProduct());\n        if (known) {\n            setPublish(known);\n        } else {\n            setPublish(null, 'Checking this product…');"),
    'item form: a finished good\'s publish state is set at once from its option; only a raw material shows "Checking this product…"');
$submit = substr($form, (int) strpos($form, "form.addEventListener('submit'"), 1600);
check(str_contains($submit, "if (infoPending && publishNowWanted && !knownPublishInfo(p)) {\n                e.preventDefault();\n                submitWhenReady = true;")
    && str_contains($form, "if (publishNow && !publishNow.disabled && publishNow.checked) {\n            if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();")
    && substr_count($form, 'infoDone(') === 3 && str_contains($form, 'infoPending = true;'),
    'item form: Save while a raw material is still being checked (publish wanted) waits for the answer, then sends the form, or says why it cannot publish; never a silent save without the publish');

$cl = $src('docs/post-update-checklist.md');
$at = (int) strpos($cl, '### 3.8ab ');
check($at > 0 && str_contains(substr($cl, $at, (int) strpos($cl, '### 3.9 ', $at) - $at), 'tests/Services/PrivateLabelRawMaterialLiveTest.php')
    && is_file($basePath . '/tests/Services/PrivateLabelRawMaterialLiveTest.php'), 'the live-DB test is in the server checklist (3.8ab)');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
