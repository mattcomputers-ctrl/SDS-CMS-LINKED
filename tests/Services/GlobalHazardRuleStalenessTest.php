#!/usr/bin/env php
<?php
/**
 * Global hazard rules (owner, 2026-12-22; migration 078), part 2: staleness,
 * bulk publish and cascade — DB-free (a stand-in database).
 *
 * Owner decisions: only finished goods whose printed rule outcome changes are
 * republished, automatically with bulk publish (D3: after the other products,
 * capped per run in Admin Settings, default 500, 0 = no limit); D4 UPGRADE:
 * the outcome signature carries the less severe codes a rule removes
 * ('drop='), so a change in what is removed is a change too.
 *
 *   a. GlobalHazardRuleState::recordPublish() / write(): compare-and-set
 *      (new row, higher version, same version mixed, older version kept while
 *      live and replaced when not, unreadable replaced, concurrent insert),
 *      no-op before 078, with a null record and while suspended;
 *   b. refreshFromSnapshots() / recordFromSnapshotRows(): meta record,
 *      Section 2 codes (combined codes split, class codes), unknown never
 *      "no codes" (no snapshot, no Section 2, rule class without the
 *      record), English first, mixed languages, never over a newer live
 *      version, batches and deadline;
 *   c. GlobalHazardRuleStaleness::decide(): equal, added, removed, D4
 *      upgrade (adds 2A, removes H320), drop-only differences, mixed,
 *      unknown (other version, no state, unreadable, halted), replace
 *      override, exemption by code or description;
 *   d. context(): null (before 078, suspended, no rule and no recorded
 *      outcome), halted (invalid active rule), counts, need ordering and the
 *      starvation case (unreadable products never hold the window);
 *   e. resolveQueueRows(): completes a pending rule row once the state
 *      matches, leaves unknown and other reasons alone, keeps a row whose
 *      product changed since its SDS (with that reason); ruleChangeGone()
 *      (the worker skips a rule change taken back during the run);
 *   f. bulk publish helpers: applyRuleCap(), parseRuleRepublishCap(),
 *      planWorkerBatches() order, hazardRuleReport() / hazardRuleLogLines();
 *   g. wiring (source): planner (full mode only, fresh branch before the age
 *      check, retry hold, cap before Rule 3, candidate columns, result
 *      block), buildWorkItems (phone guard, flag), completion, worker
 *      (change summary, audit, recordPublish for base items only), the two
 *      controllers, SDS Update Required scan / index, cron log, bulk page,
 *      Admin Settings, backfill script, wipe-all-sds.php, update.sh Step 8d;
 *      a rule change never blocks or holds a send.
 *
 * Run:
 *   php tests/Services/GlobalHazardRuleStalenessTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Core\Database;
use SDS\Services\GlobalHazardRules as R;
use SDS\Services\GlobalHazardRuleStaleness as Stale;
use SDS\Services\GlobalHazardRuleState as State;
use SDS\Services\GlobalHazardRuleStore as Store;

// Bootstrap App static properties without a DB connection
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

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
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

/**
 * A stand-in database holding the state table, the live base versions, the
 * snapshot rows, the rules and SDS Update Required rows in memory.
 */
final class GhsFakeDb extends Database
{
    public array $log = [];
    public bool $tables = true;
    /** @var list<array> global_hazard_rules rows (is_active = 1 ones are returned) */
    public array $rules = [];
    /** @var array<int, array> finished good id => state row */
    public array $state = [];
    /** @var array<string, true> "fg:version" of live base sheets */
    public array $live = [];
    /** @var list<array> snapshotSql() rows */
    public array $snapshots = [];
    /** @var list<array> sds_update_queue rows */
    public array $queue = [];
    /** @var array<int, array> finished_goods rows */
    public array $fgs = [];
    /** A row another writer inserts just before ours (concurrent insert). */
    public ?array $raceRow = null;
    /** @var array<int, array> finished good id => ['fg_updated_at', 'last_published'] (otherChangeReason()) */
    public array $since = [];
    /** @var array<int, array> finished good id => current formula row (otherChangeReason()) */
    public array $formulas = [];
    /** @var array<int, array> formula id => newest raw material updated since (otherChangeReason()) */
    public array $rmChanged = [];
    public int $inserts = 0;
    public int $updates = 0;

    public function __construct()
    {
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $this->log[] = [$sql, $params];
        if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES')) {
            return ['n' => $this->tables ? 2 : 1];
        }
        if (str_contains($sql, 'FROM `global_hazard_rule_state` WHERE finished_good_id = ?')) {
            $r = $this->state[(int) $params[0]] ?? null;
            return $r === null ? null : ['version' => $r['version'], 'signature' => $r['signature'], 'mixed' => $r['mixed'], 'source' => $r['source']];
        }
        if (str_contains($sql, 'AS last_published')) {
            return $this->since[(int) $params[0]] ?? null;
        }
        if (str_contains($sql, 'FROM formulas WHERE finished_good_id = ? AND is_current = 1')) {
            return $this->formulas[(int) $params[0]] ?? null;
        }
        if (str_contains($sql, 'JOIN raw_materials rm ON rm.id = fl.raw_material_id')) {
            return $this->rmChanged[(int) $params[0]] ?? null;
        }
        if (str_contains($sql, "WHERE signature <> '' OR mixed = 1")) {
            foreach ($this->state as $r) {
                if ($r['signature'] !== '' || (int) $r['mixed'] === 1) {
                    return ['x' => 1];
                }
            }
            return null;
        }
        if (str_contains($sql, 'FROM sds_versions') && str_contains($sql, 'LIMIT 1')) {
            return isset($this->live[(int) $params[0] . ':' . (int) $params[1]]) ? ['x' => 1] : null;
        }
        return null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->log[] = [$sql, $params];
        if (str_contains($sql, 'WHERE is_active = 1 ORDER BY sort_order, id')) {
            return array_values(array_filter($this->rules, static fn (array $r): bool => (int) ($r['is_active'] ?? 0) === 1));
        }
        if (str_contains($sql, 'SELECT finished_good_id, version, pre_codes, signature, mixed, source FROM')) {
            $out = [];
            foreach ($this->state as $fg => $r) {
                $out[] = ['finished_good_id' => $fg] + $r;
            }
            return $out;
        }
        if (str_contains($sql, 'JSON_EXTRACT(snapshot_json')) {
            $want = [];
            for ($i = 0; $i < count($params); $i += 2) {
                $want[(int) $params[$i] . ':' . (int) $params[$i + 1]] = true;
            }
            return array_values(array_filter($this->snapshots, static fn (array $r): bool => isset($want[(int) $r['finished_good_id'] . ':' . (int) $r['version']])));
        }
        if (str_contains($sql, 'FROM sds_update_queue')) {
            return array_values(array_filter($this->queue, static fn (array $r): bool => $r['status'] === 'pending' && str_starts_with($r['reason'], 'Global hazard rule')));
        }
        if (str_contains($sql, 'MAX(version) AS v FROM sds_versions')) {
            $out = [];
            foreach (array_keys($this->live) as $k) {
                [$fg, $v] = array_map('intval', explode(':', $k));
                $out[$fg] = max($out[$fg] ?? 0, $v);
            }
            $rows = [];
            foreach ($out as $fg => $v) {
                $rows[] = ['finished_good_id' => $fg, 'v' => $v];
            }
            return $rows;
        }
        if (str_contains($sql, 'FROM finished_goods WHERE id IN')) {
            return array_values(array_intersect_key($this->fgs, array_flip(array_map('intval', $params))));
        }
        return [];
    }

    public function insert(string $table, array $data): string
    {
        $this->log[] = ['INSERT ' . $table, $data];
        if ($table !== 'global_hazard_rule_state') {
            throw new \RuntimeException('GhsFakeDb: unexpected insert into ' . $table);
        }
        $fg = (int) $data['finished_good_id'];
        if ($this->raceRow !== null) {
            $this->state[$fg] = $this->raceRow;
            $this->raceRow = null;
        }
        if (isset($this->state[$fg])) {
            throw new \RuntimeException("SQLSTATE[23000]: Duplicate entry '{$fg}' for key 'PRIMARY'");
        }
        $this->inserts++;
        unset($data['finished_good_id']);
        $this->state[$fg] = $data;
        return (string) $fg;
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $this->log[] = ['UPDATE ' . $table . ' WHERE ' . $where, $data, $whereParams];
        if ($table === 'global_hazard_rule_state') {
            [$fg, $v] = [(int) $whereParams[0], (int) $whereParams[1]];
            if ($where !== 'finished_good_id = ? AND version = ?' || !isset($this->state[$fg]) || (int) $this->state[$fg]['version'] !== $v) {
                return 0;
            }
            $this->updates++;
            $this->state[$fg] = array_merge($this->state[$fg], $data);
            return 1;
        }
        if ($table === 'sds_update_queue') {
            $n = 0;
            foreach ($this->queue as $i => $r) {
                if ($r['status'] === 'pending' && in_array((int) $r['id'], array_map('intval', $whereParams), true)) {
                    $this->queue[$i] = array_merge($r, $data);
                    $n++;
                }
            }
            return $n;
        }
        throw new \RuntimeException('GhsFakeDb: unexpected update of ' . $table);
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        throw new \RuntimeException('GhsFakeDb: raw query not expected: ' . $sql);
    }

    public function queried(string $needle): int
    {
        $n = 0;
        foreach ($this->log as $l) {
            if (str_contains((string) $l[0], $needle)) {
                $n++;
            }
        }
        return $n;
    }
}

const EYE2B = 'Eye Irritation - Category 2B';
const EYE2A = 'Eye Irritation - Category 2A';
const EYE1  = 'Serious Eye Damage - Category 1';
const STOT3 = 'STOT Single Exposure - Category 3 (RI)';

$fresh = static function (): GhsFakeDb {
    Store::resetCache();
    return new GhsFakeDb();
};
$rec = static fn (array $pre, string $sig): array => ['pre_codes' => $pre, 'signature' => $sig, 'rules' => []];
$dbRule = static fn (int $id, string $key, array $only = [], array $exempt = [], int $active = 1, array $unless = []): array => [
    'id' => $id, 'name' => 'Rule ' . $id, 'classification_key' => $key, 'unless_codes' => json_encode($unless),
    'only_apply_json' => json_encode($only), 'exemptions_json' => json_encode($exempt), 'is_active' => $active,
    'sort_order' => $id * 10, 'revision' => 1,
];
$rule = static fn (int $id, string $key, array $extra = []): array => array_merge([
    'id' => $id, 'name' => 'Rule ' . $id, 'classification_key' => $key, 'unless_codes' => [], 'only_apply' => [],
    'exemptions' => [], 'is_active' => true, 'sort_order' => $id * 10, 'revision' => 1, 'notes' => null, 'corrupt' => false,
], $extra);
$cond = static fn (string $field, string $op, string $value): array => ['field' => $field, 'op' => $op, 'value' => $value];

/* ======================================================================
 *  a. recordPublish / write
 * ====================================================================*/
echo "a. recordPublish() and the compare-and-set write\n";
$db = $fresh();
State::recordPublish($db, 7, 3, $rec(['H319', 'H226'], 'add=' . STOT3));
$s = $db->state[7] ?? null;
check($s !== null && $s['version'] === 3 && $s['pre_codes'] === '["H226","H319"]' && $s['signature'] === 'add=' . STOT3 && $s['mixed'] === 0 && $s['source'] === 'publish',
    'a new row: version, codes (sorted, upper case), signature, publish', $s);
check(array_keys($db->log[count($db->log) - 1][1]) === ['finished_good_id', 'pre_codes', 'signature', 'mixed', 'source', 'recorded_at', 'version'], 'insert columns, version last');
State::recordPublish($db, 7, 3, $rec(['H319', 'H226'], 'add=' . STOT3));
check($db->inserts === 1 && $db->updates === 0, 'the same record again (another language): nothing written');
State::recordPublish($db, 7, 3, $rec(['H319', 'H226'], ''));
check($db->state[7]['mixed'] === 1 && $db->state[7]['signature'] === 'add=' . STOT3, 'same version, another signature: mixed, the first record kept', $db->state[7]);
State::recordPublish($db, 7, 4, $rec(['H315'], ''));
check($db->state[7]['version'] === 4 && $db->state[7]['mixed'] === 0 && $db->state[7]['pre_codes'] === '["H315"]' && $db->state[7]['signature'] === '',
    'a higher version replaces it (mixed reset)', $db->state[7]);
$upd = $db->log[count($db->log) - 1];
check($upd[0] === 'UPDATE global_hazard_rule_state WHERE finished_good_id = ? AND version = ?' && $upd[2] === [7, 3] && array_key_last($upd[1]) === 'version',
    '... guarded on the version read (compare-and-set), version assigned last', $upd);
$db->live['7:4'] = true;
State::recordPublish($db, 7, 2, $rec(['H350'], 'add=' . EYE2B));
check($db->state[7]['version'] === 4 && $db->state[7]['signature'] === '', 'a lower version is ignored while the stored version is live');
unset($db->live['7:4']);
State::recordPublish($db, 7, 2, $rec(['H350'], 'add=' . EYE2B));
check($db->state[7]['version'] === 2 && $db->state[7]['signature'] === 'add=' . EYE2B, 'a stored version that is no longer live (deleted, wiped) is replaced by a lower one', $db->state[7]);
$db->state[8] = ['version' => 5, 'pre_codes' => null, 'signature' => '', 'mixed' => 0, 'source' => 'unreadable', 'recorded_at' => 'x'];
State::recordPublish($db, 8, 5, $rec(['H320'], ''));
check($db->state[8]['source'] === 'publish' && $db->state[8]['pre_codes'] === '["H320"]' && $db->state[8]['mixed'] === 0, 'the same version over an unreadable marker replaces it');
check(State::write($db, 8, 5, null, '', false, State::SOURCE_UNREADABLE) === State::WROTE_KEPT && $db->state[8]['source'] === 'publish', 'a snapshot read never overwrites a row of the same version');
$db->raceRow = ['version' => 9, 'pre_codes' => '[]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'];
$db->live['9:9'] = true;
check(State::write($db, 9, 6, ['H320'], 'add=' . EYE2B, false, State::SOURCE_SNAPSHOT) === State::WROTE_KEPT && $db->state[9]['version'] === 9,
    'a concurrent insert of a newer live version: read back and kept (never overwritten by an older read)');
$off = $fresh();
$off->tables = false;
State::recordPublish($off, 1, 1, $rec(['H320'], ''));
check($off->state === [] && $off->queried('FROM `global_hazard_rule_state`') === 0 && $off->inserts === 0, 'before 078: no-op, no query on the state table');
$n = $fresh();
State::recordPublish($n, 1, 1, null);
check($n->log === [], 'a null record (resale or raw-material bases): no-op, no query');
Store::suspendForTests();
State::recordPublish($n, 1, 1, $rec(['H320'], ''));
check($n->log === [], 'suspended for tests: no-op, no query');
Store::suspendForTests(false);

/* ======================================================================
 *  b. snapshots
 * ====================================================================*/
echo "\nb. refreshFromSnapshots() and recordFromSnapshotRows()\n";
$snap = static fn (int $fg, int $v, string $lang, array $o = []): array => $o + [
    'finished_good_id' => $fg, 'version' => $v, 'language' => $lang, 'no_snapshot' => 0, 'ghr' => null, 'has_s2' => 1,
    'hs' => '[]', 'hc' => '[]',
];
$ghr = static fn (array $pre, string $sig): string => json_encode(['pre_codes' => $pre, 'signature' => $sig, 'rules' => [['id' => 1, 'rev' => 1, 'result' => 'applied']]]);
$withMeta = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['ghr' => $ghr(['H319'], 'add=' . EYE2A . ';drop=H320')])]);
check($withMeta === ['pre_codes' => ['H319'], 'signature' => 'add=' . EYE2A . ';drop=H320', 'mixed' => false, 'source' => 'snapshot'], 'with meta: its codes and signature (drop codes included)', $withMeta);
$noMeta = State::recordFromSnapshotRows([$snap(1, 2, 'en', [
    'hs' => json_encode([['code' => 'H315+H320', 'text' => 'x'], ['code' => 'H226', 'text' => 'y']]),
    'hc' => json_encode([['class' => 'Carcinogenicity', 'category' => 'Category 2', 'h_codes' => ['H351']]]),
])]);
check($noMeta === ['pre_codes' => ['H226', 'H315', 'H320', 'H351'], 'signature' => '', 'mixed' => false, 'source' => 'snapshot'],
    'without meta: Section 2 statements and class codes, combined codes split, signature empty', $noMeta);
$ruleClass = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['hc' => json_encode([['class' => 'x', 'h_codes' => ['H320'], 'source' => R::SOURCE]])])]);
check($ruleClass['source'] === 'unreadable' && $ruleClass['pre_codes'] === null, 'without meta but with a rule class: unreadable, never read as codes');
$nulls = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['no_snapshot' => 1, 'has_s2' => null, 'hs' => null, 'hc' => null]), $snap(1, 2, 'es', ['no_snapshot' => 1, 'has_s2' => null, 'hs' => null, 'hc' => null])]);
check($nulls['source'] === 'unreadable' && $nulls['pre_codes'] === null, 'snapshot NULL in every language: unreadable (unknown, never [])');
$noS2 = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['has_s2' => 0, 'hs' => null, 'hc' => null])]);
check($noS2['source'] === 'unreadable' && $noS2['pre_codes'] === null, 'no Section 2: unreadable');
$enFirst = State::recordFromSnapshotRows([$snap(1, 2, 'es', ['hs' => json_encode([['code' => 'H319']])]), $snap(1, 2, 'en', ['hs' => json_encode([['code' => 'H319']])])]);
$esOnly  = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['no_snapshot' => 1, 'has_s2' => null]), $snap(1, 2, 'fr', ['hs' => json_encode([['code' => 'H317']])])]);
check($enFirst['pre_codes'] === ['H319'] && $esOnly['pre_codes'] === ['H317'] && $esOnly['source'] === 'snapshot', 'English first, else the first language that can tell');
$mixed = State::recordFromSnapshotRows([$snap(1, 2, 'en', ['ghr' => $ghr([], 'add=' . EYE2B)]), $snap(1, 2, 'es')]);
check($mixed['mixed'] === true && $mixed['signature'] === 'add=' . EYE2B, 'languages telling different outcomes: mixed (the English record kept)', $mixed);

$db = $fresh();
$db->live = ['1:2' => true, '2:3' => true, '3:1' => true];
$db->snapshots = [
    $snap(1, 2, 'en', ['ghr' => $ghr(['H335'], 'add=' . EYE2B)]),
    $snap(1, 1, 'en', ['hs' => json_encode([['code' => 'H999']])]),          // another version: never used
    $snap(2, 3, 'en', ['no_snapshot' => 1, 'has_s2' => null, 'hs' => null, 'hc' => null]),
];
$res = State::refreshFromSnapshots($db, [1 => 2, 2 => 3, 3 => 1], 10);
check($res === ['recorded' => 1, 'unreadable' => 1, 'missing' => 1, 'read' => 3], 'refresh: one recorded, one unreadable, one with no sheet of that version (left alone)', $res);
check($db->state[1]['pre_codes'] === '["H335"]' && $db->state[1]['source'] === 'snapshot' && $db->state[1]['signature'] === 'add=' . EYE2B
    && $db->state[2]['pre_codes'] === null && $db->state[2]['source'] === 'unreadable' && !isset($db->state[3]), 'rows written from the right version', $db->state);
check(substr_count($db->log[0][0], '(finished_good_id = ? AND version = ?)') === 3 && $db->log[0][1] === [1, 2, 2, 3, 3, 1]
    && str_contains($db->log[0][0], "alias_id IS NULL AND status = 'published' AND is_deleted = 0"), 'one query per batch: (fg, version) pairs, live base sheets only');
$db->state[1] = ['version' => 6, 'pre_codes' => '[]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'];
$db->live['1:6'] = true;
State::refreshFromSnapshots($db, [1 => 2], 10);
check($db->state[1]['version'] === 6 && $db->state[1]['source'] === 'publish', 'a refresh of version 2 never overwrites a live version 6 written by a publish in between (critique 8)');
$big = $fresh();
$map = [];
for ($i = 1; $i <= 250; $i++) {
    $map[$i] = 1;
    $big->snapshots[] = $snap($i, 1, 'en');
}
State::refreshFromSnapshots($big, $map, 250);
check($big->queried('JSON_EXTRACT(snapshot_json') === 3 && count($big->state) === 250, 'batches of ' . State::BATCH . ' versions per query');
$late = $fresh();
$late->snapshots = [$snap(1, 1, 'en')];
$r0 = State::refreshFromSnapshots($late, [1 => 1], 10, microtime(true) - 1);
check($r0['read'] === 0 && $late->state === [], 'a passed deadline reads nothing (the page time budget)');
check(State::refreshFromSnapshots($late, [1 => 1], 0)['read'] === 0 && $late->queried('JSON_EXTRACT') === 0, 'limit 0 reads nothing');

/* ======================================================================
 *  c. decide()
 * ====================================================================*/
echo "\nc. decide()\n";
$fg = static fn (int $id, string $code, string $desc, array $o = []): array => $o + [
    'id' => $id, 'product_code' => $code, 'printed_code' => $code, 'description' => $desc, 'hazard_override_mode' => 'none', 'hazard_override_json' => null,
];
$st = static fn (int $v, ?array $pre, string $sig, bool $mixed = false): array => ['version' => $v, 'pre_codes' => $pre, 'signature' => $sig, 'mixed' => $mixed, 'source' => 'publish'];
$ruleInk = $rule(1, EYE2B, ['name' => 'Eye default', 'only_apply' => [[$cond('description', 'contains', 'ink')]], 'exemptions' => [[$cond('code', 'ends_with', 'uv')]]]);
$ctx = ['rules' => [$ruleInk], 'state' => [
    1 => $st(4, [], ''),
    2 => $st(4, [], 'add=' . EYE2B),
    3 => $st(4, ['H319'], ''),
    4 => $st(3, [], ''),
    5 => $st(4, null, ''),
    6 => $st(4, [], '', true),
]];
$d1 = Stale::decide($ctx, $fg(1, 'E100', 'Black Ink'), 4);
check($d1 !== null && $d1['reason'] === 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)' && $d1['current'] === 'add=' . EYE2B && $d1['published'] === ''
    && $d1['change'] === 'adds Eye Irritation - Category 2B (H320)' && $d1['rules'] === ['Eye default'] && $d1['mixed'] === false, 'a rule now applies: the change and the reason', $d1);
check(str_starts_with($d1['reason'], Stale::QUEUE_REASON_PREFIX), 'the reason starts with the queue prefix');
check(Stale::decide($ctx, $fg(2, 'E101', 'Blue Ink'), 4) === null, 'published with the same outcome: no change');
check(Stale::decide($ctx, $fg(3, 'E102', 'Red Ink'), 4) === null, 'already has H319 (built in, more severe): no change');
$d2 = Stale::decide($ctx, $fg(2, 'E101', 'Blue Varnish'), 4);
check($d2 !== null && $d2['reason'] === 'Global hazard rule change: removes Eye Irritation - Category 2B (H320)' && $d2['current'] === '', 'now outside "Only apply to": removes', $d2);
check(Stale::decide($ctx, $fg(2, 'E101UV', 'Blue Ink'), 4) !== null && Stale::decide($ctx, $fg(1, 'E100UV', 'Black Ink'), 4) === null, 'an exempt code: removes when published with it, nothing when published without');
check(Stale::decide($ctx, $fg(4, 'E103', 'Ink'), 4) === null, 'state for another version: unknown (null)');
check(Stale::decide($ctx, $fg(99, 'E199', 'Ink'), 4) === null, 'no state: unknown (null)');
check(Stale::decide($ctx, $fg(5, 'E104', 'Ink'), 4) === null, 'pre_codes unknown (unreadable): null');
$dm = Stale::decide($ctx, $fg(6, 'E105', 'Ink'), 4);
check($dm !== null && $dm['mixed'] === true && $dm['reason'] === Stale::MIXED_REASON && str_starts_with($dm['reason'], Stale::QUEUE_REASON_PREFIX), 'mixed languages: a change with its reason', $dm);
check(Stale::decide(['halted' => 'x'] + $ctx, $fg(1, 'E100', 'Black Ink'), 4) === null, 'halted: no decision');
$rep = Stale::decide($ctx, $fg(2, 'E101', 'Blue Ink', ['hazard_override_mode' => 'replace', 'hazard_override_json' => json_encode(['h_statements' => ['H315']])]), 4);
check($rep !== null && $rep['current'] === '' && str_contains($rep['reason'], 'removes'), 'Replace hazard override with a published rule outcome: removes', $rep);
check(Stale::decide($ctx, $fg(1, 'E100', 'Black Ink', ['hazard_override_mode' => 'replace', 'hazard_override_json' => '[]']), 4) !== null,
    'a Replace mode with an empty payload is no override (effectiveOverrideMode): the rule applies');
check(Stale::decide($ctx, $fg(1, 'E100-50', 'Black Ink', ['printed_code' => 'E100']), 4) !== null, 'the subject uses the printed code too');
// D4 upgrade: the signature carries the removed codes.
$ctxUp = ['rules' => [$rule(2, EYE2A, ['name' => 'Eye 2A'])], 'state' => [
    1 => $st(2, ['H320'], ''),
    2 => $st(2, ['H320'], 'add=' . EYE2A . ';drop=H320'),
    3 => $st(2, ['H320'], 'add=' . EYE2A),
    4 => $st(2, ['H318'], ''),
]];
$du = Stale::decide($ctxUp, $fg(1, 'E1', 'x'), 2);
check($du !== null && $du['current'] === 'add=' . EYE2A . ';drop=H320' && $du['reason'] === 'Global hazard rule change: adds Eye Irritation - Category 2A (H319); removes H320',
    'D4 upgrade: H320 product, 2A rule: adds 2A and removes H320', $du);
check(Stale::decide($ctxUp, $fg(2, 'E2', 'x'), 2) === null, 'D4: published with the same upgrade: no change');
$dd = Stale::decide($ctxUp, $fg(3, 'E3', 'x'), 2);
check($dd !== null && $dd['reason'] === 'Global hazard rule change: removes H320', 'D4: only what is removed differs: still a change (the signature includes removed codes)', $dd);
check(Stale::decide($ctxUp, $fg(4, 'E4', 'x'), 2) === null, 'D4: a more severe code (H318): skipped, no change');
$ctxRevert = ['rules' => [], 'state' => [1 => $st(2, ['H320'], 'add=' . EYE2A . ';drop=H320')]];
$dr = Stale::decide($ctxRevert, $fg(1, 'E1', 'x'), 2);
check($dr !== null && $dr['reason'] === 'Global hazard rule change: removes Eye Irritation - Category 2A (H319); restores H320', 'the upgrade rule deactivated: removes 2A, restores H320', $dr);
$ctxOrder = ['rules' => [$rule(1, EYE2B), $rule(2, EYE2A)], 'state' => [1 => $st(1, [], 'add=' . EYE2B)]];
$do = Stale::decide($ctxOrder, $fg(1, 'E1', 'x'), 1);
check($do !== null && $do['current'] === 'add=' . EYE2A && $do['reason'] === 'Global hazard rule change: adds Eye Irritation - Category 2A (H319); removes Eye Irritation - Category 2B (H320)',
    'rules in order: a later 2A rule replaces the 2B an earlier rule added (no drop: the product never had H320)', $do);

/* ======================================================================
 *  d. context()
 * ====================================================================*/
echo "\nd. context()\n";
$db = $fresh();
$db->tables = false;
check(Stale::context($db, [1 => 1]) === null && $db->queried('FROM `global_hazard_rule') === 0 && $db->queried('is_active = 1') === 0, 'before 078: null, no query on the rule tables');
$db = $fresh();
check(Stale::context($db, [1 => 1]) === null && $db->queried('JSON_EXTRACT') === 0 && $db->queried('SELECT finished_good_id, version, pre_codes') === 0,
    'no active rule and no recorded rule outcome: null (the plan is as before), no state or snapshot read');
$db->state[1] = $st(1, [], 'add=' . EYE2B) + ['recorded_at' => 'x'];
$db->state[1]['mixed'] = 0;
$c = Stale::context($db, [1 => 1]);
check(is_array($c) && $c['rules'] === [] && isset($c['state'][1]), 'no active rule but a recorded rule outcome: checked (the outcome is removed)');
$db = $fresh();
Store::suspendForTests();
$db->rules = [$dbRule(1, EYE2B)];
check(Stale::context($db, [1 => 1]) === null && $db->log === [], 'suspended for tests: null, no query');
Store::suspendForTests(false);
$db = $fresh();
$db->rules = [$dbRule(1, EYE2B), $dbRule(2, 'Flammable Liquids - Category 2')];
$h = Stale::context($db, [1 => 1]);
check(is_array($h) && isset($h['halted']) && str_contains($h['halted'], "Global hazard rule #2 'Rule 2' cannot run"), 'an invalid active rule: halted, with the store message', $h);
$db = $fresh();
$db->rules = [$dbRule(1, EYE2B), $dbRule(2, EYE2A, [], [], 0)];
$db->live = ['1:2' => true, '2:1' => true, '3:1' => true];
$db->state = [
    2 => ['version' => 1, 'pre_codes' => null, 'signature' => '', 'mixed' => 0, 'source' => 'unreadable', 'recorded_at' => 'x'],
    3 => ['version' => 1, 'pre_codes' => '["H320"]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'],
];
$db->snapshots = [$snap(1, 2, 'en')];
$c = Stale::context($db, [1 => 2, 2 => 1, 3 => 1]);
check(count($c['rules']) === 1 && $c['rules'][0]['id'] === 1 && $c['unchecked'] === 0 && $c['unreadable'] === 1 && $c['state'][1]['pre_codes'] === [] && $c['retry'] === [] && $c['failures'] === null,
    'active rules only; the missing product read from its snapshot; the unreadable one counted, never read again', $c);
check($db->queried('JSON_EXTRACT') === 1 && $db->log[array_key_last(array_filter($db->log, static fn ($l) => str_contains((string) $l[0], 'JSON_EXTRACT')))][1] === [1, 2], '... only the product without a row was read');
check(Stale::needList(['5' => ['version' => 1], 3 => ['version' => 2], 9 => ['version' => 4]], [9 => 4, 7 => 1, 5 => 2, 3 => 2, 2 => 1, 8 => 0]) === [2 => 1, 7 => 1, 5 => 2],
    'needList: never recorded first (by id), then recorded for another version; current-version rows and version 0 never');
// Starvation (critique 4): REFRESH limit 3, four unreadable products ahead of a readable one.
$db = $fresh();
$db->rules = [$dbRule(1, EYE2B)];
$cv = [];
for ($i = 1; $i <= 5; $i++) {
    $cv[$i] = 1;
    $db->live[$i . ':1'] = true;
    $db->snapshots[] = $i < 5 ? $snap($i, 1, 'en', ['no_snapshot' => 1, 'has_s2' => null, 'hs' => null, 'hc' => null]) : $snap($i, 1, 'en');
}
$c1 = Stale::context($db, $cv, 3);
check($c1['unchecked'] === 2 && $c1['unreadable'] === 3 && count($db->state) === 3, 'first call: three unreadable products marked, two left', [$c1['unchecked'], $c1['unreadable'], array_keys($db->state)]);
$c2 = Stale::context($db, $cv, 3);
check($c2['unchecked'] === 0 && $c2['unreadable'] === 4 && ($db->state[5]['source'] ?? '') === 'snapshot', 'second call: the fourth marked and the readable one recorded');
$q = $db->queried('JSON_EXTRACT');
$c3 = Stale::context($db, $cv, 3);
check($db->queried('JSON_EXTRACT') === $q && $c3['unchecked'] === 0, 'third call: nothing read (unreadable products never hold the window)');

/* ======================================================================
 *  e. resolveQueueRows()
 * ====================================================================*/
echo "\ne. resolveQueueRows()\n";
$db = $fresh();
$db->rules = [$dbRule(1, EYE2B, [[$cond('description', 'contains', 'ink')]])];
$db->live = ['1:3' => true, '2:3' => true, '3:2' => true];
$db->fgs = [
    1 => ['id' => 1, 'product_code' => 'E1', 'description' => 'Ink', 'hazard_override_mode' => 'none', 'hazard_override_json' => null],
    2 => ['id' => 2, 'product_code' => 'E2', 'description' => 'Ink', 'hazard_override_mode' => 'none', 'hazard_override_json' => null],
    3 => ['id' => 3, 'product_code' => 'E3', 'description' => 'Ink', 'hazard_override_mode' => 'none', 'hazard_override_json' => null],
];
$db->state = [
    1 => ['version' => 3, 'pre_codes' => '[]', 'signature' => 'add=' . EYE2B, 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'],
    2 => ['version' => 3, 'pre_codes' => '[]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'],
    3 => ['version' => 1, 'pre_codes' => '[]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'],
];
$db->queue = [
    ['id' => 10, 'finished_good_id' => 1, 'status' => 'pending', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)'],
    ['id' => 11, 'finished_good_id' => 2, 'status' => 'pending', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)'],
    ['id' => 12, 'finished_good_id' => 3, 'status' => 'pending', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)'],
    ['id' => 13, 'finished_good_id' => 1, 'status' => 'pending', 'reason' => 'Raw material X updated'],
];
$done = Stale::resolveQueueRows($db);
$status = array_column($db->queue, 'status', 'id');
check($done === 1 && $status === [10 => 'completed', 11 => 'pending', 12 => 'pending', 13 => 'pending'],
    'completed once the state matches (republished); still changing and unknown (another version) stay pending; other reasons untouched', $status);
check($db->queue[0]['resolved_by'] === null && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $db->queue[0]['resolved_at']) === 1, 'resolved by nobody, at a UTC time');
check($db->queried('JSON_EXTRACT') === 0, 'resolving reads no snapshot');
$db->rules = [];
check(Stale::resolveQueueRows($db) === 1 && array_column($db->queue, 'status', 'id')[11] === 'completed', 'the rule deactivated: the remaining known row resolves (checked even with no active rule)');
$none = $fresh();
check(Stale::resolveQueueRows($none) === 0 && $none->queried('FROM `global_hazard_rule') === 0 && $none->queried('is_active = 1') === 0, 'no rule row pending: nothing else is read');
// Review finding: the other writers add no row while one is pending, so a rule row may stand for a later
// change too. Rule change gone but the product changed since its SDS: the row stays, with that reason.
$db = $fresh();
$db->rules = [];
$db->live = ['1:3' => true, '2:3' => true, '3:3' => true, '4:3' => true];
foreach ([1, 2, 3, 4] as $i) {
    $db->fgs[$i] = ['id' => $i, 'product_code' => 'E' . $i, 'description' => 'Ink', 'hazard_override_mode' => 'none', 'hazard_override_json' => null];
    $db->state[$i] = ['version' => 3, 'pre_codes' => '[]', 'signature' => '', 'mixed' => 0, 'source' => 'publish', 'recorded_at' => 'x'];
    $db->queue[] = ['id' => 20 + $i, 'finished_good_id' => $i, 'status' => 'pending', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)'];
    $db->since[$i] = ['fg_updated_at' => '2026-12-01 08:00:00', 'last_published' => '2026-12-10 09:00:00'];
    $db->formulas[$i] = ['id' => 100 + $i, 'version' => 2, 'created_at' => '2026-11-01 00:00:00'];
}
$db->since[2]['fg_updated_at'] = '2026-12-21 15:30:00';                                         // product data edited since
$db->formulas[3]['created_at'] = '2026-12-20 10:00:00';                                         // a newer formula
$db->rmChanged[104] = ['internal_code' => 'RM9', 'updated_at' => '2026-12-19 07:00:00'];       // a raw material updated since
$done = Stale::resolveQueueRows($db);
$q = array_column($db->queue, null, 'id');
check($done === 1 && $q[21]['status'] === 'completed' && $q[22]['status'] === 'pending' && $q[23]['status'] === 'pending' && $q[24]['status'] === 'pending',
    'rule change gone: completed only when the product is otherwise current; edited / new formula / raw material changed since its SDS: stays pending', $q);
check(str_starts_with((string) $q[22]['reason'], 'Product data or SDS text edited on ') && $q[23]['reason'] === 'Formula updated to v2 on 2026-12-20 10:00:00'
    && $q[24]['reason'] === 'Raw material RM9 updated on 2026-12-19 07:00:00' && !str_starts_with((string) $q[22]['reason'], Stale::QUEUE_REASON_PREFIX),
    '... with the reason scan() would give (no longer a rule reason, so it is never auto-completed)', array_column($q, 'reason', 'id'));
check(Stale::resolveQueueRows($db) === 0 && array_column($db->queue, 'status', 'id')[22] === 'pending', 'the kept rows are left alone afterwards');

// Review finding: the worker skips a rule-planned product whose change a rule edited during the run took back.
$item  = ['id' => 7, 'language' => 'en', 'version' => 4, 'hazard_rules' => true, 'rule_from_version' => 3];
$stOk  = ['version' => 3, 'pre_codes' => [], 'signature' => '', 'mixed' => false, 'source' => 'publish'];
check(Stale::ruleChangeGone($item, $stOk, '') === true, 'ruleChangeGone: the fresh outcome equals the planned version\'s (rule taken back): skip');
check(Stale::ruleChangeGone($item, $stOk, 'add=' . EYE2B) === false, '... the outcome still differs: publish');
check(Stale::ruleChangeGone($item, ['mixed' => true] + $stOk, '') === false && Stale::ruleChangeGone($item, ['version' => 4] + $stOk, '') === false
    && Stale::ruleChangeGone($item, ['pre_codes' => null] + $stOk, '') === false && Stale::ruleChangeGone($item, null, '') === false,
    '... mixed languages, another version (a newer publish), unreadable or no state: publish as planned');
check(Stale::ruleChangeGone(['completion' => true] + $item, $stOk, '') === false && Stale::ruleChangeGone(['rule_from_version' => 0] + $item, $stOk, '') === false
    && Stale::ruleChangeGone(['hazard_rules' => false] + $item, $stOk, '') === false,
    '... a completion item, an item without the planned version, or not a rule item: never skipped');

/* ======================================================================
 *  f. bulk publish helpers
 * ====================================================================*/
echo "\nf. Bulk publish helpers\n";
$five = array_map(static fn (int $i): array => ['id' => $i, 'product_code' => 'P' . $i], [1, 2, 3, 4, 5]);
[$now0, $later0] = BP::applyRuleCap($five, 0);
[$now2, $later2] = BP::applyRuleCap($five, 2);
[$now10, $later10] = BP::applyRuleCap($five, 10);
check($now0 === $five && $later0 === [] && array_column($now2, 'id') === [1, 2] && array_column($later2, 'id') === [3, 4, 5] && $now10 === $five && $later10 === [],
    'applyRuleCap: 0 = all now; 2 = the first two, order kept; 10 = all');
check(BP::parseRuleRepublishCap('') === 500 && BP::parseRuleRepublishCap('x') === 500 && BP::parseRuleRepublishCap('-3') === 0
    && BP::parseRuleRepublishCap('0') === 0 && BP::parseRuleRepublishCap('250') === 250 && BP::parseRuleRepublishCap(' 40 ') === 40 && BP::parseRuleRepublishCap(75) === 75,
    'parseRuleRepublishCap: blank or not a number = 500, below 0 = 0, whole numbers as they are');
check(BP::MAX_RULE_REPUBLISH_PER_RUN === 500 && BP::RULE_CHANGE_SUMMARY === 'Bulk publish (global hazard rule)', 'constants: default cap 500, change summary');
// planWorkerBatches: ordinary items before rule-driven ones inside each language pass.
$langs = ['en', 'es', 'de', 'fr'];
$items = [];
foreach ([1 => true, 2 => false, 3 => true, 4 => false] as $id => $isRule) {
    foreach ($langs as $l) {
        $items[] = ['id' => $id, 'product_code' => 'P' . $id, 'language' => $l, 'version' => 2] + ($isRule ? ['hazard_rules' => true] : []);
    }
    $items[] = ['type' => 'private_label', 'id' => $id, 'product_code' => 'P' . $id, 'language' => 'all', 'version' => 0, 'pl_item_id' => $id * 10] + ($isRule ? ['hazard_rules' => true] : []);
}
foreach ([1, 2] as $workers) {
    $okOrder = true;
    foreach (BP::planWorkerBatches($items, $workers, $langs) as $batch) {
        $prev = [-1, false, ''];
        foreach ($batch as $it) {
            $key = [BP::languageRank($it, $langs), !empty($it['hazard_rules'])];
            if ($key[0] < $prev[0] || ($key[0] === $prev[0] && !$key[1] && $prev[1])) {
                $okOrder = false;
            }
            $prev = $key;
        }
        // product-code order otherwise kept (stable)
        $byKey = [];
        foreach ($batch as $it) {
            $byKey[BP::languageRank($it, $langs) . (!empty($it['hazard_rules']) ? 'r' : 'o')][] = $it['product_code'] . ($it['language'] === 'all' ? '*' : '');
        }
        foreach ($byKey as $list) {
            $plain = array_map(static fn (string $c): string => rtrim($c, '*'), $list);
            $sorted = $plain;
            sort($sorted);
            if ($plain !== $sorted) {
                $okOrder = false;
            }
        }
    }
    check($okOrder, "planWorkerBatches ({$workers} worker(s)): in each language pass the other items first, rule-driven ones last, product order kept");
}
$plain = array_map(static function (array $i): array { unset($i['hazard_rules']); return $i; }, $items);
$noRule = BP::planWorkerBatches($plain, 2, $langs);
check($noRule === BP::planWorkerBatches($plain, 2, $langs) && array_column($noRule[0], 'language') !== [], 'without rule items the batches are what they were (no flag, no reorder)');
$p1 = [];
foreach (BP::planWorkerBatches($items, 1, $langs)[0] as $pos => $it) {
    if ($it['product_code'] === 'P1') {
        $p1[($it['type'] ?? 'base') . ':' . $it['language']] = $pos;
    }
}
check(isset($p1['base:en'], $p1['private_label:all'], $p1['base:es']) && $p1['base:en'] < $p1['private_label:all'] && $p1['private_label:all'] < $p1['base:es'],
    'a rule product\'s English base sheet still comes before its private label document (both rule-driven), Spanish after', $p1);
// hazardRuleReport / hazardRuleLogLines
$plan = [
    'eligible' => [
        ['id' => 1, 'product_code' => 'E1'],
        ['id' => 2, 'product_code' => 'E2', 'current_version' => 3, 'hazard_rules' => ['change' => 'adds Eye Irritation - Category 2B (H320)', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)']],
    ],
    'hazard_rules' => ['halted' => null, 'unchecked' => 4, 'unreadable' => 2, 'deferred' => 7, 'cap' => 1,
        'retry' => [['id' => 5, 'product_code' => 'E5', 'current_version' => 1, 'change' => 'adds X', 'failed_at' => '2026-12-22 01:00:00', 'reason' => 'Section 14 not determined']]],
];
$rep = BP::hazardRuleReport($plan, null);
check($rep['on'] && count($rep['due']) === 1 && $rep['due'][0] === ['id' => 2, 'code' => 'E2', 'version' => 3, 'change' => 'adds Eye Irritation - Category 2B (H320)', 'reason' => 'Global hazard rule change: adds Eye Irritation - Category 2B (H320)']
    && $rep['deferred'] === 7 && $rep['cap'] === 1 && $rep['retry'][0]['code'] === 'E5' && $rep['retry'][0]['reason'] === 'Section 14 not determined' && $rep['phone_waiting'] === 0,
    'hazardRuleReport: due (eligible with hazard_rules), deferred, cap, held, counts', $rep);
$lines = BP::hazardRuleLogLines($rep);
check($lines === [
    'Global hazard rules: 1 finished goods get a new version because a rule changes their hazards',
    '  E2: adds Eye Irritation - Category 2B (H320)',
    'Global hazard rules: 7 more wait for the next run (at most 1 per run, Admin Settings)',
    'Global hazard rules: 1 held after a failed republish (retried 24 hours after the failure)',
    '  E5: Section 14 not determined',
    'Global hazard rules: 4 published products not checked yet (their sheet is being read; run scripts/backfill-global-hazard-rule-state.php)',
    'Global hazard rules: 2 published products could not be checked (their current sheet has no stored Section 2; a republish records them)',
], 'hazardRuleLogLines: the run log', $lines);
$phone = BP::hazardRuleLogLines(BP::hazardRuleReport($plan, 'Emergency phone is blank'));
check(str_starts_with($phone[0], 'Global hazard rules: 1 waiting for the company emergency phone'), 'with a blank company phone the due ones are reported waiting', $phone);
check(BP::hazardRuleLogLines(BP::hazardRuleReport(['hazard_rules' => ['halted' => 'Global hazard rule #3 \'X\' cannot run: ...'], 'eligible' => []], null))
    === ["Global hazard rules: STOPPED: Global hazard rule #3 'X' cannot run: ..."], 'halted: one STOPPED line');
check(BP::hazardRuleLogLines(BP::hazardRuleReport(['eligible' => [['id' => 1, 'product_code' => 'E1']]], null)) === [] && BP::hazardRuleReport(['eligible' => []], null)['on'] === false,
    'no rule block (nothing to check): no line at all');
$many = ['eligible' => [], 'hazard_rules' => ['retry' => []]];
for ($i = 1; $i <= 23; $i++) {
    $many['eligible'][] = ['id' => $i, 'product_code' => 'E' . $i, 'hazard_rules' => ['change' => 'adds X', 'reason' => 'r']];
}
$ml = BP::hazardRuleLogLines(BP::hazardRuleReport($many, null));
check(count($ml) === 22 && $ml[21] === '  ... and 3 more', 'at most ' . BP::RULE_LOG_LIST . ' lines of a list, then "... and N more"');
check(Stale::refreshDeadline(0) === null && abs((float) Stale::refreshDeadline(30) - (microtime(true) + 20)) < 1 && abs((float) Stale::refreshDeadline(12) - (microtime(true) + 5)) < 1,
    'refreshDeadline: none on the CLI; min(20, max(5, max_execution_time - 10)) seconds on a page');

/* ======================================================================
 *  g. wiring
 * ====================================================================*/
echo "\ng. Wiring\n";
$bpc = $src('src/Controllers/BulkPublishController.php');
$fgP = fn_body($bpc, 'public static function computeEligibleFinishedGoods(');
$ctxAt    = strpos($fgP, '$ruleCtx = \\SDS\\Services\\GlobalHazardRuleStaleness::context(');
$upAt     = strpos($fgP, "continue;   // TSCA hold mode: 'incomplete' is not used");
$decideAt = strpos($fgP, '\\SDS\\Services\\GlobalHazardRuleStaleness::decide(');
$retryAt  = strpos($fgP, 'self::ageRetryFailure(');
$entryAt  = strpos($fgP, '$ruleEntries[] = $entry + $ruleInfo;');
$ageAt    = strpos($fgP, 'if (self::isAgeDue($lastPub, $ageCtx[\'cutoff\'])) {');
$gapAt    = strpos($fgP, '$gap = self::missingLanguages(');
check($ctxAt !== false && strpos($fgP, 'if (!$withUpstreamRms) {') < $ctxAt, 'planner: the rule context is built in full mode only (send holds, TSCA and the 2am lists never see rules)');
check($decideAt !== false && $upAt < $decideAt && $decideAt < $retryAt && $retryAt < $entryAt && $entryAt < $ageAt && $ageAt < $gapAt,
    'planner: decide() in the fresh branch after the upstream exit, the retry hold before the entry, all before the age and completion checks');
check(str_contains($fgP, "\$ruleCtx['failures'] ??= self::recentPublishFailures(") && str_contains($fgP, "\$ruleCtx['retry'][] = \$entry + \$ruleInfo + ["),
    'planner: failures read once, only when a rule changes something; a held product is listed under retry');
$capAt = strpos($fgP, 'self::applyRuleCap($ruleEntries, $ruleCap)');
check($capAt !== false && $capAt < strpos($fgP, '// ── Rule 3: upstream FG components must be published or eligible ──') && str_contains($fgP, '$eligible     = array_merge($eligible, $ruleNow);'),
    'planner: the cap is applied before Rule 3, rule entries appended after the others');
check(str_contains($fgP, 'fg.description, fg.hazard_override_mode, fg.hazard_override_json') && str_contains($fgP, "+ (\$ruleCtx !== null ? ['hazard_rules' => ["),
    'planner: candidate columns for the replay; the result block only when there was something to check');
check(str_contains($fgP, "\$fg + ['printed_code' => sds_pack_code((string) \$fg['product_code'])]"), 'planner: the subject gets the printed code, as generation');
$bwi = fn_body($bpc, 'public static function buildWorkItems(');
$phoneAt = strpos($bwi, "if (\$companyPhoneError !== null && !empty(\$fg['hazard_rules'])) {");
check($phoneAt !== false && $phoneAt < strpos($bwi, 'PrivateLabelItem::forFinishedGood((int) $fg[\'id\'], true)') && str_contains($bwi, "\$workItems[\$i]['hazard_rules'] = true;"),
    'buildWorkItems: a blank company phone emits nothing for a rule product (no hourly private-label loop); its items carry hazard_rules');
$ci = fn_body($bpc, 'private static function completionItems(');
check(str_contains($ci, "=== self::RULE_CHANGE_SUMMARY;") && str_contains($ci, "\$items[\$i]['hazard_rules'] = true;"), 'completion of a stopped rule run carries hazard_rules');
check(str_contains(fn_body($bpc, 'public static function planWorkerBatches('), "?: (!empty(\$x['hazard_rules']) <=> !empty(\$y['hazard_rules'])));"), 'planWorkerBatches: rule items after the others in a pass');
$pg = fn_body($bpc, 'public function page(');
check(str_contains($pg, "empty(\$fg['age_due']) && empty(\$fg['hazard_rules'])") && str_contains($pg, "'hazardRules'         => \$hazardRules,"),
    'page: a rule product\'s private labels are not counted with a blank phone; the report reaches the view');
$wk = $src('scripts/publish-worker.php');
check(str_contains($wk, "\$ruleDriven = !empty(\$item['hazard_rules']);") && str_contains($wk, "if (\$ruleDriven && !\$isResale) {\n            \$versionData['change_summary'] = \\SDS\\Controllers\\BulkPublishController::RULE_CHANGE_SUMMARY;")
    && str_contains($wk, "\$auditData['hazard_rules'] = true;"), 'worker: RULE_CHANGE_SUMMARY on base and alias sheets, hazard_rules in the audit data');
$recAt = strpos($wk, 'GlobalHazardRuleState::recordPublish($db, (int) $fgId, $version, $baseDataCache[$fgId][\'globalHazardRules\'] ?? null);');
check($recAt !== false && $recAt > strpos($wk, "\$versionId = \$db->insert('sds_versions', \$versionData);")
    && str_contains($wk, 'if (!$isResale && !$isPrivateLabel && $aliasId === null) {') && substr_count($wk, 'recordPublish(') === 1,
    'worker: recordPublish after the insert, for base finished-good items only (not resale, private label or alias)');
check(!str_contains(substr($wk, 0, (int) strpos($wk, 'if ($isPrivateLabel) {') + 4000), 'RULE_CHANGE_SUMMARY : \'Bulk publish (private label)\''),
    'worker: private label documents keep their change summary');
// Review finding: a rule change taken back during the run (deactivated, an exemption) is not published.
check(str_contains($bwi, "\$workItems[\$i]['rule_from_version'] = (int) (\$fg['current_version'] ?? 0);"), 'buildWorkItems: every item of a rule product carries the version the planner saw');
$skipCall = 'ruleChangeGone($item, (int) $fgId, $baseDataCache, $gateCache, $generator, $db)';
$supAt    = strpos($wk, "if ((int) (\$supRow['v'] ?? 0) >= \$version) {");
$baseSkip = strpos($wk, 'if (!$isResale && ' . $skipCall . ') {');
$plSkip   = strpos($wk, 'if ($plRmId === 0 && ' . $skipCall . ') {');
check($baseSkip !== false && $baseSkip > $supAt && $baseSkip < strrpos($wk, '$baseDataCache[$fgId] = $generator->computeBase($fgId);')
    && $plSkip !== false && $plSkip > strpos($wk, '$plCurrent = $plFresh === count($languages);') && $plSkip < strpos($wk, '$plPublisher->publishItemFromBase(')
    && substr_count($wk, $skipCall) === 2,
    'worker: base and alias items (after the superseded check, before the base is computed) and private label items skip a rule change taken back');
foreach ([$baseSkip, $plSkip] as $at) {
    $blk = $at === false ? '' : substr($wk, $at, 260);
    check(str_contains($blk, 'writeWorkerProgress(') && str_contains($blk, 'continue;') && !str_contains($blk, '$failed++'), 'worker: ... quietly (progress advances, not failed)');
}
$goneFn = substr($wk, (int) strpos($wk, 'function ruleChangeGone('), (int) strpos($wk, 'function writeWorkerProgress(') - (int) strpos($wk, 'function ruleChangeGone('));
check(str_contains($goneFn, "\$key = 'ghr' . \$fgId;") && str_contains($goneFn, 'if (!array_key_exists($key, $gateCache)) {') && str_contains($goneFn, 'GlobalHazardRuleState::loadOne($db, $fgId)')
    && str_contains($goneFn, '$baseDataCache[$fgId] ??= $generator->computeBase($fgId);') && str_contains($goneFn, 'GlobalHazardRuleStaleness::ruleChangeGone(')
    && str_contains($goneFn, "(string) (\$baseDataCache[\$fgId]['globalHazardRules']['signature'] ?? '')"),
    'worker: decided once per finished good (cached with the gates), from its state row and the base it publishes from');
$sc = $src('src/Controllers/SDSController.php');
$pub = fn_body($sc, 'public function publish(string $finished_good_id');
check(substr_count($sc, 'GlobalHazardRuleState::recordPublish(') === 1 && strpos($pub, 'GlobalHazardRuleState::recordPublish(') > strpos($pub, "\$publishedVersions[] = strtoupper(\$lang);")
    && str_contains($pub, "recordPublish(\$db, (int) \$finished_good_id, \$nextVersion, \$baseData['globalHazardRules'] ?? null);"), 'SDSController::publish records once, after the base inserts');
$suc = $src('src/Controllers/SDSUpdateController.php');
$rp = fn_body($suc, 'public function republish(');
check(substr_count($suc, 'GlobalHazardRuleState::recordPublish(') === 1 && strpos($rp, 'recordPublish(') > strpos($rp, "\$db->insert('sds_versions', [")
    && strpos($rp, 'recordPublish(') < strpos($rp, '$this->publishAliasSDSs('), 'SDSUpdateController::republish records once, after the base inserts');
$idx = fn_body($suc, 'public function index(');
check(strpos($idx, 'session_release();') > strpos($idx, "redirect('/');") && strpos($idx, 'GlobalHazardRuleStaleness::resolveQueueRows($db);') > strpos($idx, 'session_release();')
    && strpos($idx, 'GlobalHazardRuleStaleness::resolveQueueRows($db);') < strpos($idx, 'FROM sds_update_queue q'), 'SDS Update Required: the session is released, then rule rows resolved before listing');
$scan = fn_body($suc, 'public function scan(');
check(str_contains($scan, '$queuedBefore  = $queued;') && str_contains($scan, 'if ($ruleCtx !== null && $queued === $queuedBefore && isset($ruleFgs[$fgId])) {')
    && strpos($scan, 'GlobalHazardRuleStaleness::decide(') > strpos($scan, 'hasUpstreamChanges(') && str_contains($scan, "'source_type'      => 'finished_good',\n                        'source_id'        => \$fgId,"),
    'scan: the rule check is the last one, only for a product nothing else queued (source finished_good, itself)');
check(str_contains($scan, "mb_substr(\$change['reason'], 0, 500)"), 'scan: the reason fits sds_update_queue.reason (VARCHAR(500))');
$cron = $src('cron/bulk-publish.php');
check(str_contains($cron, 'BulkPublishController::hazardRuleLogLines(') && strpos($cron, 'hazardRuleLogLines(') > strpos($cron, 'BulkPublishController::ageLogLines(')
    && strpos($cron, 'hazardRuleLogLines(') < strpos($cron, '$stats = ['), 'cron: the rule lines after the age lines (log only, nothing new in $stats)');
$view = $src('src/Views/admin/bulk-publish.php');
check(str_contains($view, 'Or a <strong>global hazard rule</strong> now gives a finished good different hazards than its current SDS') && str_contains($view, '<strong>Global hazard rules are stopped:</strong>')
    && str_contains($view, 'Global hazard rule changes (finished goods, included above; published after the others):') && str_contains($view, 'waiting for the next runs (at most'),
    'bulk page: eligibility bullet, halted alert, summary rows');
$set = $src('src/Views/admin/settings.php');
check(str_contains($set, 'name="sds__max_rule_republish_per_run" min="0"') && str_contains($set, 'Global hazard rule republishes per bulk run') && str_contains($set, '0 = no limit. Default 500.')
    && strpos($set, 'sds__max_rule_republish_per_run') > strpos($set, 'sds__max_sheet_age_months'), 'Admin Settings: the cap after the 2-year period');
check(str_contains($src('config/config.example.php'), "'max_rule_republish_per_run' => 500,"), 'config example: fallback key');
$bf = $src('scripts/backfill-global-hazard-rule-state.php');
check(str_contains($bf, "--dry-run") && str_contains($bf, '--limit=') && str_contains($bf, 'migration 078 not applied') && str_contains($bf, 'GlobalHazardRuleState::refreshFromSnapshots(')
    && str_contains($bf, 'GlobalHazardRuleStore::activeProblems($db)') && str_contains($bf, "'Recorded ' . \$res['recorded'] . ' products from their published sheets ('"),
    'backfill script: dry run, limit, 078 guard (exit 0), reads snapshots, warns about invalid active rules');
$wipe = $src('scripts/wipe-all-sds.php');
check(str_contains($wipe, 'DELETE FROM global_hazard_rule_state') && strpos($wipe, 'DELETE FROM global_hazard_rule_state') > strpos($wipe, 'DELETE FROM sds_versions')
    && str_contains($wipe, "TABLE_NAME = 'global_hazard_rule_state'"), 'wipe-all-sds.php: empties the state table when it exists');
$upd = $src('update.sh');
$s8d = strpos($upd, '# Step 8d: Global hazard rules');
check($s8d !== false && $s8d > strpos($upd, '# Step 8c:') && $s8d < strpos($upd, '# Step 9:') && str_contains($upd, 'php "$INSTALL_DIR/scripts/backfill-global-hazard-rule-state.php" 2>&1')
    && str_contains($upd, 'Global hazard rule records not read (the update continues).'), 'update.sh: Step 8d after 8c, warn and continue');
// A rule change never blocks or holds a send (PublishGatesTest extension): it adds only to eligible.
check(!preg_match('/\$blocked\[\] = \$entry \+ \$ruleInfo/', $fgP) && !str_contains($fgP, "\$blocked[] = \$entry + ['hazard_rules'"),
    'a rule-changed product is never put in blocked (send holds read the upstream mode, which has no rule context)');
check(str_contains($src('src/Services/SDSAutoSendService.php'), "computeEligibleFinishedGoods(\$db, true)['blocked']"), '... and the send hold reads the upstream mode');
$state = $src('src/Services/GlobalHazardRuleState.php');
check(str_contains(fn_body($state, 'public static function recordPublish('), 'GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)')
    && str_contains(fn_body($src('src/Services/GlobalHazardRuleStaleness.php'), 'public static function context('), 'GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)'),
    'deploy window and tests: every write and check is guarded by available() and the test switch');

Store::resetCache();
echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
