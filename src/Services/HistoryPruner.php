<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * Prunes the generation history of superseded SDS versions
 * (scripts/prune-sds-history.php; owner, 2026-12-14).
 *
 * sds_versions.snapshot_json (the data a sheet was rendered from) and
 * sds_generation_trace (the hazard decision trace behind the Trace link)
 * were 83 of the server's 84 GB in December 2026, almost all of it for
 * versions that have since been replaced. Nothing in the app reads them
 * for a superseded version: downloads, sends, the Shipped SDS ZIP and
 * alias sheets use the stored PDF files and the current sheet.
 *
 * Pruning keeps every version row (version number, dates, who published,
 * change summary, PDF path) and every PDF file: the record of what was
 * published and sent. It clears snapshot_json and deletes the trace of a
 * version only when it was published more than keepDays ago AND is not
 * one of the newest keepVersions live versions of its sheet (product or
 * resale item, alias, language). Drafts are never touched. Each batch
 * stands alone, so an interrupted run is safe and a re-run resumes.
 */
final class HistoryPruner
{
    public const DEFAULT_KEEP_DAYS     = 90;
    public const DEFAULT_KEEP_VERSIONS = 2;
    public const MIN_KEEP_DAYS         = 7;
    public const BATCH                 = 500;

    /**
     * Pure: the command-line options.
     *
     * @param list<string> $argv
     * @return array{apply:bool, optimize:bool, force:bool, help:bool, keep_days:int, keep_versions:int, what:string, errors:list<string>}
     */
    public static function parseOptions(array $argv): array
    {
        $o = [
            'apply'         => false,
            'optimize'      => false,
            'force'         => false,
            'help'          => false,
            'keep_days'     => self::DEFAULT_KEEP_DAYS,
            'keep_versions' => self::DEFAULT_KEEP_VERSIONS,
            'what'          => 'both',
            'errors'        => [],
        ];
        foreach (array_slice($argv, 1) as $a) {
            if ($a === '--apply') {
                $o['apply'] = true;
            } elseif ($a === '--optimize') {
                $o['optimize'] = true;
            } elseif ($a === '--force') {
                $o['force'] = true;
            } elseif ($a === '--help' || $a === '-h') {
                $o['help'] = true;
            } elseif (preg_match('/^--keep-days=(\d+)$/', $a, $m)) {
                $o['keep_days'] = (int) $m[1];
            } elseif (preg_match('/^--keep-versions=(\d+)$/', $a, $m)) {
                $o['keep_versions'] = (int) $m[1];
            } elseif (preg_match('/^--only=(snapshots|traces)$/', $a, $m)) {
                $o['what'] = $m[1];
            } else {
                $o['errors'][] = "Unknown option: {$a}";
            }
        }
        if ($o['keep_days'] < self::MIN_KEEP_DAYS) {
            $o['errors'][] = '--keep-days must be at least ' . self::MIN_KEEP_DAYS . ' (a bulk publish in progress is never pruned).';
        }
        if ($o['keep_versions'] < 1) {
            $o['errors'][] = '--keep-versions must be at least 1 (the current sheet is always kept).';
        }
        return $o;
    }

    /**
     * Pure: of one batch of old published versions, which to prune.
     *
     * @param list<array{id:int|string, has_snapshot:int|string|bool}> $rows
     * @param array<int,true> $keep newest live versions of every sheet
     * @return array{versions:list<int>, snapshots:list<int>}
     */
    public static function selectBatch(array $rows, array $keep): array
    {
        $versions = [];
        $snapshots = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (isset($keep[$id])) {
                continue;
            }
            $versions[] = $id;
            if ((int) $r['has_snapshot'] === 1) {
                $snapshots[] = $id;
            }
        }
        return ['versions' => $versions, 'snapshots' => $snapshots];
    }

    /**
     * The newest $keepVersions live (published, not deleted) versions of
     * every sheet: one sheet per product or resale item, alias and language.
     *
     * @return array<int,true>
     */
    public static function keepIds(Database $db, int $keepVersions): array
    {
        $stmt = $db->getPdo()->prepare(
            "SELECT id FROM (
                 SELECT id, ROW_NUMBER() OVER (
                     PARTITION BY finished_good_id, raw_material_id, alias_id, language
                     ORDER BY version DESC, id DESC
                 ) AS rn
                 FROM sds_versions
                 WHERE status = 'published' AND is_deleted = 0
             ) ranked
             WHERE rn <= ?"
        );
        $stmt->execute([max(1, $keepVersions)]);
        $keep = [];
        while (($id = $stmt->fetchColumn()) !== false) {
            $keep[(int) $id] = true;
        }
        return $keep;
    }

    /**
     * Prune (or, without $apply, count what would be pruned).
     *
     * @param 'both'|'snapshots'|'traces' $what
     * @param null|callable(string):void $out progress lines
     * @return array{versions:int, snapshots:int, traces:int, kept_newest:int}
     */
    public static function run(
        Database $db,
        int $keepDays,
        int $keepVersions,
        string $what,
        bool $apply,
        ?callable $out = null,
        int $pauseMs = 50
    ): array {
        $keepDays = max(self::MIN_KEEP_DAYS, $keepDays);
        $keep = self::keepIds($db, $keepVersions);
        $cutoff = gmdate('Y-m-d H:i:s', time() - $keepDays * 86400);
        $maxId = (int) ($db->fetch('SELECT MAX(id) AS m FROM sds_versions')['m'] ?? 0);
        $pdo = $db->getPdo();

        $pick = $pdo->prepare(
            "SELECT id, (snapshot_json IS NOT NULL) AS has_snapshot
             FROM sds_versions
             WHERE id > ? AND id <= ?
               AND status = 'published'
               AND published_at < ?
             ORDER BY id
             LIMIT " . self::BATCH
        );

        $totals = ['versions' => 0, 'snapshots' => 0, 'traces' => 0, 'kept_newest' => count($keep)];
        $lastId = 0;
        $batches = 0;
        while (true) {
            $pick->execute([$lastId, $maxId, $cutoff]);
            $rows = $pick->fetchAll(\PDO::FETCH_ASSOC);
            if ($rows === []) {
                break;
            }
            $lastId = (int) $rows[count($rows) - 1]['id'];
            $sel = self::selectBatch($rows, $keep);
            if ($sel['versions'] === []) {
                continue;
            }
            $totals['versions'] += count($sel['versions']);

            if ($what !== 'traces' && $sel['snapshots'] !== []) {
                $ph = implode(',', array_fill(0, count($sel['snapshots']), '?'));
                if ($apply) {
                    // updated_at kept: the version did not change.
                    $totals['snapshots'] += $db->query(
                        "UPDATE sds_versions SET snapshot_json = NULL, updated_at = updated_at
                         WHERE id IN ({$ph}) AND snapshot_json IS NOT NULL",
                        $sel['snapshots']
                    )->rowCount();
                } else {
                    $totals['snapshots'] += count($sel['snapshots']);
                }
            }
            if ($what !== 'snapshots') {
                $ph = implode(',', array_fill(0, count($sel['versions']), '?'));
                if ($apply) {
                    $totals['traces'] += $db->query(
                        "DELETE FROM sds_generation_trace WHERE sds_version_id IN ({$ph})",
                        $sel['versions']
                    )->rowCount();
                } else {
                    $totals['traces'] += (int) ($db->fetch(
                        "SELECT COUNT(*) AS n FROM sds_generation_trace WHERE sds_version_id IN ({$ph})",
                        $sel['versions']
                    )['n'] ?? 0);
                }
            }

            $batches++;
            if ($out !== null && $batches % 50 === 0) {
                $out(sprintf(
                    '  ... up to version id %d of %d: %d snapshots, %d traces %s',
                    $lastId, $maxId, $totals['snapshots'], $totals['traces'], $apply ? 'removed' : 'to remove'
                ));
            }
            if ($apply && $pauseMs > 0) {
                usleep($pauseMs * 1000);   // let page loads and the publish workers through
            }
        }
        return $totals;
    }

    /**
     * Table sizes from information_schema (bytes; row counts are estimates).
     *
     * @return array<string,array{bytes:int, rows:int}>
     */
    public static function tableSizes(Database $db): array
    {
        $sizes = [];
        foreach ($db->fetchAll(
            "SELECT TABLE_NAME AS t, DATA_LENGTH + INDEX_LENGTH AS bytes, TABLE_ROWS AS n_rows
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('sds_versions', 'sds_generation_trace')"
        ) as $r) {
            $sizes[(string) $r['t']] = ['bytes' => (int) $r['bytes'], 'rows' => (int) $r['n_rows']];
        }
        return $sizes;
    }

    /**
     * Average stored size (bytes) of a snapshot or trace, sampled from a few
     * places in the table (reads about 200 rows). 0 when there are none.
     *
     * @param 'snapshot'|'trace' $kind
     */
    public static function averageSize(Database $db, string $kind): int
    {
        [$table, $col, $where] = $kind === 'snapshot'
            ? ['sds_versions', 'snapshot_json', 'snapshot_json IS NOT NULL']
            : ['sds_generation_trace', 'trace_json', '1 = 1'];
        $range = $db->fetch("SELECT MIN(id) AS lo, MAX(id) AS hi FROM {$table}");
        $lo = (int) ($range['lo'] ?? 0);
        $hi = (int) ($range['hi'] ?? 0);
        if ($hi === 0) {
            return 0;
        }
        $sum = 0;
        $n = 0;
        foreach ([0.1, 0.35, 0.6, 0.85] as $f) {
            $start = $lo + (int) (($hi - $lo) * $f);
            foreach ($db->fetchAll(
                "SELECT LENGTH({$col}) AS len FROM {$table} WHERE id >= ? AND {$where} ORDER BY id LIMIT 50",
                [$start]
            ) as $r) {
                $sum += (int) $r['len'];
                $n++;
            }
        }
        return $n > 0 ? intdiv($sum, $n) : 0;
    }

    /**
     * Pure: free disk space needed to rebuild a table (ALTER TABLE ... FORCE
     * writes a compact copy before dropping the old file): the rows that
     * stay, with about 30% for pages and indexes.
     */
    public static function rebuildNeeds(int $rows, int $avgRowBytes, int $blobs, int $avgBlobBytes): int
    {
        return (int) (($rows * $avgRowBytes + $blobs * $avgBlobBytes) * 1.3);
    }

    /** Pure: bytes as "12.3 GB". */
    public static function human(int|float $bytes): string
    {
        $bytes = (float) $bytes;
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
            if ($bytes < 1024 || $u === 'TB') {
                return ($u === 'B' ? (string) (int) $bytes : number_format($bytes, 1)) . ' ' . $u;
            }
            $bytes /= 1024;
        }
        return (string) $bytes;
    }
}
