<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * Global hazard rules (2026-12-22, migration 078), part 2: what each
 * finished good's CURRENT published base version was generated with
 * (global_hazard_rule_state, one row per finished good): the H codes before
 * any rule ('pre_codes') and the rule outcome signature
 * (GlobalHazardRules::signature(): 'add=<keys>' plus ';drop=<codes>' for the
 * less severe codes an upgrade removed, owner decision D4). Bulk publish
 * replays the rules as they are now on 'pre_codes' and compares the
 * signatures (GlobalHazardRuleStaleness): only products whose printed
 * outcome differs are republished.
 *
 * Only a cache of published facts: emptying the table is safe, a missing row
 * is read back from the published snapshot (refreshFromSnapshots(): its
 * meta.global_hazard_rules record, else its Section 2 codes while no rule
 * existed). A version whose snapshot cannot tell (no snapshot, no Section 2,
 * a rule class without the record) is marked 'unreadable' (pre_codes NULL)
 * once and never read again: unknown, never "no codes".
 *
 * Every write is a compare-and-set on the stored version (write()): a writer
 * never replaces a newer LIVE version with an older one, and a row left from
 * versions that no longer exist (Admin > SDS Versions deletes,
 * scripts/wipe-all-sds.php) never blocks a fresh one.
 *
 * Writers: recordPublish() at the three places a base finished-good sheet is
 * inserted (scripts/publish-worker.php, SDSController::publish(),
 * SDSUpdateController::republish()); refreshFromSnapshots() from the planner,
 * the SDS Update Required page and scripts/backfill-global-hazard-rule-state.php.
 * Alias and private-label sheets are copies of the base and are not recorded.
 * Nothing here runs before migration 078 or while the rules are suspended
 * for tests (GlobalHazardRuleStore::suspendForTests()).
 */
final class GlobalHazardRuleState
{
    public const SOURCE_PUBLISH    = 'publish';
    public const SOURCE_SNAPSHOT   = 'snapshot';
    public const SOURCE_UNREADABLE = 'unreadable';

    /** Versions read per snapshot query. */
    public const BATCH = 100;

    /** write() results. */
    public const WROTE_INSERTED = 'inserted';
    public const WROTE_REPLACED = 'replaced';
    public const WROTE_MIXED    = 'mixed';
    public const WROTE_KEPT     = 'kept';

    /**
     * After a base finished-good sheet of $version was inserted: record what
     * it was generated with ($record: the base's 'globalHazardRules',
     * GlobalHazardRules::metaRecord()). Every language may call it (the same
     * record is a no-op); a later language of the same version with another
     * outcome (a completion from a recomputed base) marks the version mixed,
     * keeping the first record. No-op for a null record, before migration 078
     * and while suspended for tests. Callers wrap it: a cache write must
     * never fail a publish.
     */
    public static function recordPublish(Database $db, int $fgId, int $version, ?array $record): void
    {
        if ($record === null || $fgId <= 0 || $version <= 0
            || GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
            return;
        }
        if (!is_array($record['pre_codes'] ?? null)) {
            return;   // a finished good's record always carries its codes (defensive)
        }
        self::write($db, $fgId, $version, GlobalHazardRules::splitCodes($record['pre_codes']),
            (string) ($record['signature'] ?? ''), false, self::SOURCE_PUBLISH);
    }

    /**
     * Compare-and-set write of one finished good's row:
     *  - no row: insert (a concurrent insert is read back and decided once more);
     *  - stored version below $version, or above it but no longer a live base
     *    version (deleted, wiped): replaced (mixed reset), guarded on the
     *    version read so a concurrent writer wins;
     *  - same version: a publish replaces an 'unreadable' marker, and marks
     *    the version mixed when its signature differs (the first record is
     *    kept); a snapshot read never touches it;
     *  - stored version above $version and live: kept (an older publish, or a
     *    planner that read the versions before a worker published a newer one).
     *
     * @param string[]|null $preCodes null = unknown (source 'unreadable')
     * @return string one of the WROTE_* constants
     */
    public static function write(Database $db, int $fgId, int $version, ?array $preCodes, string $signature, bool $mixed, string $source): string
    {
        $table = GlobalHazardRuleStore::STATE_TABLE;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $row = self::row($db, $fgId);
            if ($row === null) {
                try {
                    $db->insert($table, ['finished_good_id' => $fgId] + self::values($preCodes, $signature, $mixed, $source) + ['version' => $version]);
                    return self::WROTE_INSERTED;
                } catch (\Throwable $e) {
                    if ($attempt > 0 || self::row($db, $fgId) === null) {
                        throw $e;
                    }
                    continue;   // another writer inserted it first: decide against its row
                }
            }
            $stored = (int) $row['version'];
            if ($stored === $version) {
                if ($source !== self::SOURCE_PUBLISH) {
                    return self::WROTE_KEPT;
                }
                if ((string) $row['source'] === self::SOURCE_UNREADABLE) {
                    $db->update($table, self::values($preCodes, $signature, $mixed, $source) + ['version' => $version],
                        'finished_good_id = ? AND version = ?', [$fgId, $version]);
                    return self::WROTE_REPLACED;
                }
                if ((string) $row['signature'] !== $signature && (int) $row['mixed'] === 0) {
                    $db->update($table, ['mixed' => 1], 'finished_good_id = ? AND version = ?', [$fgId, $version]);
                    return self::WROTE_MIXED;
                }
                return self::WROTE_KEPT;
            }
            if ($stored < $version || !self::isLiveBaseVersion($db, $fgId, $stored)) {
                $n = $db->update($table, self::values($preCodes, $signature, $mixed, $source) + ['version' => $version],
                    'finished_good_id = ? AND version = ?', [$fgId, $stored]);
                return $n > 0 ? self::WROTE_REPLACED : self::WROTE_KEPT;
            }
            return self::WROTE_KEPT;
        }
        return self::WROTE_KEPT;
    }

    /**
     * Read the record of these finished goods' versions back from their
     * published snapshots (the first $limit of $fgIdToVersion, in its order,
     * BATCH versions per query, until $deadline (microtime) if given) and
     * write it (source 'snapshot', or 'unreadable' when no language of the
     * version can tell). Never overwrites a row of the same version.
     *
     * @param array<int,int> $fgIdToVersion finished good id => its current base version
     * @return array{recorded:int, unreadable:int, missing:int, read:int} missing: no live sheet of that version (left alone)
     */
    public static function refreshFromSnapshots(Database $db, array $fgIdToVersion, int $limit, ?float $deadline = null): array
    {
        $out = ['recorded' => 0, 'unreadable' => 0, 'missing' => 0, 'read' => 0];
        if ($limit <= 0 || $fgIdToVersion === []) {
            return $out;
        }
        $todo = array_slice($fgIdToVersion, 0, $limit, true);
        foreach (array_chunk($todo, self::BATCH, true) as $chunk) {
            if ($deadline !== null && microtime(true) > $deadline) {
                break;
            }
            $args = [];
            foreach ($chunk as $fgId => $v) {
                $args[] = (int) $fgId;
                $args[] = (int) $v;
            }
            $byVersion = [];
            foreach ($db->fetchAll(self::snapshotSql(count($chunk)), $args) as $r) {
                $byVersion[(int) $r['finished_good_id'] . ':' . (int) $r['version']][] = $r;
            }
            foreach ($chunk as $fgId => $v) {
                $out['read']++;
                $rows = $byVersion[(int) $fgId . ':' . (int) $v] ?? [];
                if ($rows === []) {
                    $out['missing']++;
                    continue;
                }
                $rec = self::recordFromSnapshotRows($rows);
                self::write($db, (int) $fgId, (int) $v, $rec['pre_codes'], $rec['signature'], $rec['mixed'], $rec['source']);
                $out[$rec['source'] === self::SOURCE_UNREADABLE ? 'unreadable' : 'recorded']++;
            }
        }
        return $out;
    }

    /**
     * The snapshot query for $n (finished good, version) pairs: per live base
     * sheet only the small parts the record needs (JSON_EXTRACT in SQL, so
     * whole snapshots never leave the database).
     */
    public static function snapshotSql(int $n): string
    {
        return "SELECT finished_good_id, version, language,
                       snapshot_json IS NULL AS no_snapshot,
                       JSON_EXTRACT(snapshot_json, '$.meta.global_hazard_rules') AS ghr,
                       JSON_CONTAINS_PATH(snapshot_json, 'one', '$.sections.\"2\"') AS has_s2,
                       JSON_EXTRACT(snapshot_json, '$.sections.\"2\".h_statements') AS hs,
                       JSON_EXTRACT(snapshot_json, '$.sections.\"2\".hazard_classes') AS hc
                FROM sds_versions
                WHERE alias_id IS NULL AND status = 'published' AND is_deleted = 0
                  AND (" . implode(' OR ', array_fill(0, max(1, $n), '(finished_good_id = ? AND version = ?)')) . ")
                ORDER BY finished_good_id, version, id";
    }

    /**
     * Pure: the record of one version from its languages' snapshot rows
     * (snapshotSql() columns). English first, else the first language that
     * can tell: its meta record (codes before the rules and signature), else
     * its Section 2 codes with signature '' (published while no rule
     * existed). A language with no snapshot, no Section 2, or a rule class
     * without the record cannot tell; when none can, the version is
     * 'unreadable' (pre_codes null). Languages that tell different
     * signatures make it mixed.
     *
     * @return array{pre_codes:?array, signature:string, mixed:bool, source:string}
     */
    public static function recordFromSnapshotRows(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => (((string) ($a['language'] ?? '')) === 'en' ? 0 : 1) <=> (((string) ($b['language'] ?? '')) === 'en' ? 0 : 1));
        $chosen = null;
        $sigs   = [];
        foreach ($rows as $r) {
            $rec = self::rowRecord($r);
            if ($rec === null) {
                continue;
            }
            $chosen ??= $rec;
            $sigs[$rec['signature']] = true;
        }
        if ($chosen === null) {
            return ['pre_codes' => null, 'signature' => '', 'mixed' => false, 'source' => self::SOURCE_UNREADABLE];
        }
        return ['pre_codes' => $chosen['pre_codes'], 'signature' => $chosen['signature'], 'mixed' => count($sigs) > 1, 'source' => self::SOURCE_SNAPSHOT];
    }

    /** One language's record, or null when it cannot tell. @return array{pre_codes:string[], signature:string}|null */
    private static function rowRecord(array $r): ?array
    {
        if (!empty($r['no_snapshot'])) {
            return null;
        }
        $ghr = self::decode($r['ghr'] ?? null);
        if (is_array($ghr) && is_array($ghr['pre_codes'] ?? null)) {
            return ['pre_codes' => GlobalHazardRules::splitCodes($ghr['pre_codes']), 'signature' => (string) ($ghr['signature'] ?? '')];
        }
        if (empty($r['has_s2'])) {
            return null;
        }
        $hs  = self::decode($r['hs'] ?? null);
        $hc  = self::decode($r['hc'] ?? null);
        $pre = GlobalHazardRules::preCodesFromSection2([
            'h_statements'   => is_array($hs) ? $hs : [],
            'hazard_classes' => is_array($hc) ? $hc : [],
        ]);
        return $pre === null ? null : ['pre_codes' => $pre, 'signature' => ''];
    }

    /**
     * Every row: finished good id => version, pre_codes (null = unknown),
     * signature, mixed, source.
     *
     * @return array<int, array{version:int, pre_codes:?array, signature:string, mixed:bool, source:string}>
     */
    public static function loadAll(Database $db): array
    {
        $out = [];
        foreach ($db->fetchAll('SELECT finished_good_id, version, pre_codes, signature, mixed, source FROM `' . GlobalHazardRuleStore::STATE_TABLE . '`') as $r) {
            $pre = $r['pre_codes'] === null ? null : self::decode($r['pre_codes']);
            $out[(int) $r['finished_good_id']] = [
                'version'   => (int) $r['version'],
                'pre_codes' => is_array($pre) ? GlobalHazardRules::splitCodes($pre) : null,
                'signature' => (string) $r['signature'],
                'mixed'     => (int) $r['mixed'] === 1,
                'source'    => (string) $r['source'],
            ];
        }
        return $out;
    }

    /**
     * One finished good's row (loadAll() shape), or null (the finished-good
     * page's rules panel, part 3).
     *
     * @return array{version:int, pre_codes:?array, signature:string, mixed:bool, source:string}|null
     */
    public static function loadOne(Database $db, int $fgId): ?array
    {
        $r = $db->fetch('SELECT version, pre_codes, signature, mixed, source FROM `' . GlobalHazardRuleStore::STATE_TABLE . '` WHERE finished_good_id = ?', [$fgId]);
        if ($r === null) {
            return null;
        }
        $pre = $r['pre_codes'] === null ? null : self::decode($r['pre_codes']);
        return [
            'version'   => (int) $r['version'],
            'pre_codes' => is_array($pre) ? GlobalHazardRules::splitCodes($pre) : null,
            'signature' => (string) $r['signature'],
            'mixed'     => (int) $r['mixed'] === 1,
            'source'    => (string) $r['source'],
        ];
    }

    /**
     * Current base version per finished good (the highest live base version
     * in the configured languages, as BulkPublishController::currentVersion()
     * reads it), for the pages and scripts that do not run the planner.
     * $fgIds null = every finished good with one.
     *
     * @param string[] $languages
     * @param int[]|null $fgIds
     * @return array<int,int> finished good id => version (> 0)
     */
    public static function currentBaseVersions(Database $db, array $languages, ?array $fgIds = null): array
    {
        if ($fgIds !== null && $fgIds === []) {
            return [];
        }
        $langs = array_values(array_unique(array_map('strval', $languages)));
        if ($langs === []) {
            return [];
        }
        $sql  = "SELECT finished_good_id, MAX(version) AS v FROM sds_versions
                 WHERE status = 'published' AND alias_id IS NULL AND is_deleted = 0 AND finished_good_id IS NOT NULL
                   AND language IN (" . implode(',', array_fill(0, count($langs), '?')) . ")";
        $args = $langs;
        if ($fgIds !== null) {
            $ids  = array_values(array_unique(array_map('intval', $fgIds)));
            $sql .= ' AND finished_good_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = array_merge($args, $ids);
        }
        $out = [];
        foreach ($db->fetchAll($sql . ' GROUP BY finished_good_id', $args) as $r) {
            if ((int) $r['v'] > 0) {
                $out[(int) $r['finished_good_id']] = (int) $r['v'];
            }
        }
        return $out;
    }

    /** True when $version of the finished good has a live (published, not deleted) base sheet. */
    public static function isLiveBaseVersion(Database $db, int $fgId, int $version): bool
    {
        return $db->fetch(
            "SELECT 1 AS x FROM sds_versions
             WHERE finished_good_id = ? AND version = ? AND alias_id IS NULL AND status = 'published' AND is_deleted = 0 LIMIT 1",
            [$fgId, $version]
        ) !== null;
    }

    /** The stored row of one finished good (version, signature, mixed, source), or null. */
    private static function row(Database $db, int $fgId): ?array
    {
        return $db->fetch(
            'SELECT version, signature, mixed, source FROM `' . GlobalHazardRuleStore::STATE_TABLE . '` WHERE finished_good_id = ?',
            [$fgId]
        );
    }

    /** Column values of a write ('version' is added last by the caller). */
    private static function values(?array $preCodes, string $signature, bool $mixed, string $source): array
    {
        return [
            'pre_codes'   => $preCodes === null ? null : (string) json_encode(array_values(array_map('strval', $preCodes))),
            'signature'   => $signature,
            'mixed'       => $mixed ? 1 : 0,
            'source'      => $source,
            'recorded_at' => PublishClock::nowUtc(),
        ];
    }

    private static function decode(mixed $raw): mixed
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        return json_decode($raw, true);
    }
}
