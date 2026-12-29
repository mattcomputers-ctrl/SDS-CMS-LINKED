<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Services\AuditService;
use SDS\Services\BulkPublishQueue;

/**
 * BulkPublishController — Publish new SDS versions for all finished goods (admin only).
 *
 * Spawns parallel PHP CLI worker processes (getWorkerCount()) to generate
 * SDS data and PDFs across all supported languages with progress tracking.
 * Each worker publishes its English sheets first, then Spanish, German and
 * French (planWorkerBatches(), owner request 2026-10-19).
 */
class BulkPublishController
{
    /** Directory for progress/batch files, relative to project root */
    private const PROGRESS_DIR = '/storage/exports';

    /**
     * Detect the number of available CPU cores.
     */
    public static function getCpuCount(): int
    {
        // Linux: /proc/cpuinfo
        if (is_readable('/proc/cpuinfo')) {
            $cpuinfo = file_get_contents('/proc/cpuinfo');
            if ($cpuinfo !== false) {
                // Only the "processor : N" lines: the old substr_count also
                // matched model names such as "Common KVM processor" and
                // doubled the count (2026-12-14).
                $count = preg_match_all('/^processor\s*:/m', $cpuinfo);
                if ($count > 0) {
                    return $count;
                }
            }
        }

        // macOS / BSD: sysctl
        $result = @shell_exec('sysctl -n hw.ncpu 2>/dev/null');
        if ($result !== null && ($cores = (int) trim($result)) > 0) {
            return $cores;
        }

        // nproc (Linux fallback)
        $result = @shell_exec('nproc 2>/dev/null');
        if ($result !== null && ($cores = (int) trim($result)) > 0) {
            return $cores;
        }

        return 1;
    }

    /** Pure: the automatic worker count for $cpus cores. */
    public static function autoWorkerCount(int $cpus): int
    {
        return max(4, min(16, $cpus));
    }

    /**
     * Determine worker count for bulk publishing.
     *
     * Auto: one worker per CPU core, at least 4 and at most 16 (2026-12-14).
     * It used to be 4x the cores with a floor of 8: 80 (or 160, with the old
     * CPU miscount) workers on a 20-core VM, each a PHP process with its own
     * database connection, which competed with MariaDB's buffer pool for RAM
     * and could exhaust max_connections. Rendering is mostly CPU, so more
     * workers than cores gained little. Override via admin settings or config
     * sds.publish_workers.
     */
    public static function getWorkerCount(int $totalItems): int
    {
        // Check admin settings (DB) first, fall back to config file
        $db = Database::getInstance();
        $row = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'sds.publish_workers'");
        $configured = $row ? (int) $row['value'] : (int) App::config('sds.publish_workers', 0);

        if ($configured > 0) {
            return min($configured, $totalItems);
        }

        $workers = self::autoWorkerCount(self::getCpuCount());

        return min($workers, $totalItems);
    }

    /**
     * Bulk publish language order (owner, 2026-10-19): English first, the
     * sheets needed most often, then Spanish, German and French. Any other
     * configured language follows in config order.
     */
    public const PUBLISH_LANGUAGE_ORDER = ['en', 'es', 'de', 'fr'];

    /**
     * The configured languages in bulk publish order (PUBLISH_LANGUAGE_ORDER
     * first, then the rest in config order). Only bulk publish uses this
     * order; sds.supported_languages keeps its own order everywhere else.
     */
    public static function publishLanguageOrder(array $configured): array
    {
        $configured = array_values(array_unique(array_map('strval', $configured)));
        $first      = array_values(array_intersect(self::PUBLISH_LANGUAGE_ORDER, $configured));
        return array_merge($first, array_values(array_diff($configured, $first)));
    }

    /**
     * Split the work items into at most $workers batches, one per worker, so
     * that English lands first. DB-free.
     *
     *  - All items of one source (FG: base, alias and private-label items;
     *    resale RM: base and alias items; a raw material: the private-label
     *    items made from it, migration 077, with its resale items when it
     *    has any) stay in one batch, so the worker
     *    computes the source's data and gates once and reuses them for every
     *    language. Only a run with fewer sources than workers splits sources
     *    by language, so no worker sits idle.
     *  - Exactly min($workers, sources) batches, balanced by item count
     *    (largest source first onto the least-loaded batch).
     *  - Each batch is then sorted by language in $languageOrder, a stable
     *    sort: every worker does all its English items, then Spanish, and so
     *    on. Within a language a source's base item is still followed by its
     *    alias items, and a private-label item ('all' languages) sorts with
     *    the first language, right after its FG's English items.
     *  - Inside each language pass, items carrying 'hazard_rules' (a global
     *    hazard rule changed their product's hazards, migration 078) come
     *    after the others; the order is otherwise kept.
     *
     * @return array<int, array<int, array>>
     */
    public static function planWorkerBatches(array $items, int $workers, array $languageOrder): array
    {
        if ($items === []) {
            return [];
        }

        $groups = [];
        foreach ($items as $item) {
            // A private-label item made from a raw material (rm_id, migration 077) is keyed by its raw material.
            $key = (($item['type'] ?? '') === 'resale' || !empty($item['rm_id'])) ? 'rm' . (int) $item['rm_id'] : 'fg' . (int) $item['id'];
            $groups[$key][] = $item;
        }

        $workers = max(1, $workers);

        // A small run (fewer sources than workers, e.g. an hourly CMS-sync
        // run) would leave workers idle: split each source by language
        // instead (private-label items with English), as the old split did.
        // The parts then compute the source's data once each.
        if (count($groups) < $workers) {
            $parts = [];
            foreach ($groups as $key => $group) {
                foreach ($group as $item) {
                    $parts[$key . '|' . self::languageRank($item, $languageOrder)][] = $item;
                }
            }
            $groups = $parts;
        }

        // Longest group first onto the least-loaded batch (LPT), so every
        // worker gets work and the batches stay even; then each batch keeps
        // its groups in the original (product code) order.
        $batchCount = min($workers, count($groups));
        $keys       = array_keys($groups);
        $firstSeen  = array_flip($keys);
        usort($keys, static fn (string $a, string $b): int =>
            (count($groups[$b]) <=> count($groups[$a])) ?: ($firstSeen[$a] <=> $firstSeen[$b]));
        $loads  = array_fill(0, $batchCount, 0);
        $assign = array_fill(0, $batchCount, []);
        foreach ($keys as $key) {
            $least = 0;
            for ($b = 1; $b < $batchCount; $b++) {
                if ($loads[$b] < $loads[$least]) {
                    $least = $b;
                }
            }
            $assign[$least][] = $key;
            $loads[$least]   += count($groups[$key]);
        }

        $batches = [];
        foreach ($assign as $keysInBatch) {
            usort($keysInBatch, static fn (string $a, string $b): int => $firstSeen[$a] <=> $firstSeen[$b]);
            $batch = [];
            foreach ($keysInBatch as $key) {
                foreach ($groups[$key] as $item) {
                    $batch[] = $item;
                }
            }
            // Within a language pass, items a global hazard rule brings
            // ('hazard_rules', migration 078) run after the others, so an
            // urgent correction is never stuck behind a large rule change.
            usort($batch, static fn (array $x, array $y): int =>
                (self::languageRank($x, $languageOrder) <=> self::languageRank($y, $languageOrder))
                ?: (!empty($x['wording']) <=> !empty($y['wording']))   // SDS Wording republishes (080) last of all
                ?: (!empty($x['hazard_rules']) <=> !empty($y['hazard_rules'])));
            $batches[] = $batch;
        }

        return $batches;
    }

    /**
     * Per batch, how many of its items belong to each language pass and the
     * passes before it (batches are sorted by language), i.e. how far a
     * worker must get to have finished, say, its English items. DB-free.
     *
     * @return array<int, array<string, int>> batch index => [language => prefix length]
     */
    public static function passEnds(array $batches, array $languageOrder): array
    {
        $ends = [];
        foreach ($batches as $i => $batch) {
            foreach ($languageOrder as $lang) {
                $ends[$i][$lang] = 0;
            }
            foreach ($batch as $pos => $item) {
                $rank = self::languageRank($item, $languageOrder);
                foreach ($languageOrder as $r => $lang) {
                    if ($rank <= $r) {
                        $ends[$i][$lang] = $pos + 1;
                    }
                }
            }
        }
        return $ends;
    }

    /**
     * Items and processed items per language pass, from passEnds() and each
     * worker's processed count (workers process their batch in order).
     * Private-label items count in the first language's pass. DB-free.
     *
     * @param array<int, int> $processedBy batch index => items processed
     * @return array<string, array{items: int, processed: int}>
     */
    public static function passProgress(array $passEnds, array $processedBy, array $languageOrder): array
    {
        $out = [];
        foreach ($languageOrder as $lang) {
            $out[$lang] = ['items' => 0, 'processed' => 0];
        }
        foreach ($passEnds as $i => $ends) {
            $start = 0;
            $done  = (int) ($processedBy[$i] ?? 0);
            foreach ($languageOrder as $lang) {
                $end = (int) ($ends[$lang] ?? $start);
                $out[$lang]['items']     += $end - $start;
                $out[$lang]['processed'] += max(0, min($done, $end) - $start);
                $start = $end;
            }
        }
        return $out;
    }

    /**
     * The language passes of a job for display (queue and publish pages),
     * from bulk_publish_jobs.language_progress (migration 065): in publish
     * order, passes with items only. [] for older jobs or bad JSON. DB-free.
     *
     * @return array<int, array{lang: string, name: string, items: int, processed: int, done_at: ?string}>
     */
    public static function languageProgressRows(?string $json): array
    {
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        if (!is_array($data) || !is_array($data['order'] ?? null) || !is_array($data['passes'] ?? null)) {
            return [];
        }
        $names = ['en' => 'English', 'es' => 'Spanish', 'de' => 'German', 'fr' => 'French'];
        $rows  = [];
        foreach ($data['order'] as $lang) {
            $p = $data['passes'][$lang] ?? null;
            if (!is_array($p) || (int) ($p['items'] ?? 0) <= 0) {
                continue;
            }
            $rows[] = [
                'lang'      => (string) $lang,
                'name'      => $names[$lang] ?? strtoupper((string) $lang),
                'items'     => (int) $p['items'],
                'processed' => (int) ($p['processed'] ?? 0),
                'done_at'   => isset($p['done_at']) && $p['done_at'] !== '' ? (string) $p['done_at'] : null,
            ];
        }
        return $rows;
    }

    /**
     * Position of an item's language in the publish order. Private-label items
     * ('all') rank with the first language; unknown languages go last.
     */
    public static function languageRank(array $item, array $languageOrder): int
    {
        $lang = (string) ($item['language'] ?? '');
        if ($lang === 'all') {
            return 0;
        }
        $pos = array_search($lang, $languageOrder, true);
        return $pos === false ? count($languageOrder) : (int) $pos;
    }

    /**
     * Languages missing from a source's current version. DB-free.
     *
     * A run that is stopped or killed part-way leaves sources whose newest
     * version exists in some languages only; the all-language staleness rule
     * then sees them as current, so nothing would ever publish the rest.
     * Those languages are published at the SAME version by the next run
     * (buildWorkItems), never as a new version, so a language that keeps
     * failing is retried without new versions of the others.
     *
     * @param array<string, array{live: ?int, any: ?int}> $byLanguage per language: the highest
     *        published version that is not deleted (live) and including deleted rows (any).
     *        A sheet deleted on Admin → SDS Versions counts as missing (owner, 2026-12-15:
     *        "We should not be able to retire a language for a product"): the next run
     *        publishes that language again at the current version.
     * @return array{version: int, missing: string[]}|null null when complete or never published
     */
    public static function missingLanguages(array $byLanguage, array $languages): ?array
    {
        $current = self::currentVersion($byLanguage, $languages);
        if ($current === 0) {
            return null;
        }

        $missing = [];
        foreach ($languages as $lang) {
            if ((int) ($byLanguage[$lang]['live'] ?? 0) < $current) {
                $missing[] = $lang;
            }
        }

        return $missing === [] ? null : ['version' => $current, 'missing' => $missing];
    }

    /** A source's current version: its highest live version in the configured languages (0 = none). DB-free. */
    public static function currentVersion(array $byLanguage, array $languages): int
    {
        $current = 0;
        foreach ($languages as $lang) {
            $current = max($current, (int) ($byLanguage[$lang]['live'] ?? 0));
        }
        return $current;
    }

    /**
     * When the source's current version was FIRST published: the earliest
     * sheet time among the configured languages at that version, retired
     * sheets included. Rule 2 compares this, not the latest sheet, with the
     * newest upstream change (2026-10-19): a worker computes a source's data
     * once, at its first (English) sheet, and writes the other languages later
     * in the run, so a change made after the first sheet must still make the
     * source stale (otherwise the later sheets' times would hide it). The same
     * time is where the alias and completion checks start ('since'), so
     * deleting the first sheet moves none of them (nor does publishing it
     * again: completing a version never makes it younger, so the 2-year
     * republish is not reset by it). Languages at an older version (still to
     * be completed) do not count. DB-free.
     *
     * @param array<string, array{live: ?int, any?: ?int, last?: ?string, last_any?: ?string}> $byLanguage
     *        last: newest live sheet; last_any: newest sheet including retired ones
     */
    public static function currentVersionPublishedAt(array $byLanguage, array $languages): ?string
    {
        $current = self::currentVersion($byLanguage, $languages);
        if ($current === 0) {
            return null;
        }
        $first = null;
        foreach ($languages as $lang) {
            $row = $byLanguage[$lang] ?? null;
            if ($row === null) {
                continue;
            }
            // The newest sheet of a language whose highest version (retired
            // included) is the current one IS its current-version sheet.
            $at = (int) ($row['any'] ?? 0) === $current ? ($row['last_any'] ?? $row['last'] ?? null)
                : ((int) ($row['live'] ?? 0) === $current ? ($row['last'] ?? null) : null);
            if ($at !== null && ($first === null || $at < $first)) {
                $first = (string) $at;
            }
        }
        return $first;
    }

    /* ------------------------------------------------------------------
     *  2-year republish (owner, 2026-12-15)
     *
     *  "Once a sheet that is eligible to be published hits 2yrs old since
     *  the last republish, it should be republished." A finished good or
     *  resale item bulk publish can publish, whose current version was
     *  FIRST published (currentVersionPublishedAt(), Rule 2's clock) on or
     *  before ageCutoff(), gets a new version like a stale one ('age_due'),
     *  with its aliases and active, non-frozen private-label items. Only
     *  products shipped in the last AGE_SHIPPED_YEARS years (shippedScope()).
     *  A due source whose republish failed in the last AGE_RETRY_HOURS hours
     *  waits (ageHold()). Any new version resets the clock at its first
     *  sheet, and completing missing languages does not, so a failing
     *  language or an interrupted run never makes a new version every hour.
     * ----------------------------------------------------------------*/

    /** Default period in months (Admin Settings sds.max_sheet_age_months; 0 = off). */
    public const MAX_SHEET_AGE_MONTHS = 24;

    /** Only products shipped in the last this-many years are republished for age. */
    public const AGE_SHIPPED_YEARS = 3;

    /** A due source whose republish failed is tried again after this many hours. */
    public const AGE_RETRY_HOURS = 24;

    /**
     * change_summary of finished-good and alias sheets published only because
     * of their age. Resale sheets keep SDSReadinessService::
     * BULK_RESALE_CHANGE_SUMMARY: any other summary counts as published by hand.
     */
    public const AGE_CHANGE_SUMMARY    = 'Bulk publish (2-year republish)';
    public const AGE_PL_CHANGE_SUMMARY = 'Bulk publish (private label, 2-year republish)';

    /** The period in months: Admin Settings, else config sds.max_sheet_age_months, else 24. 0 = off. */
    public static function maxSheetAgeMonths(Database $db): int
    {
        try {
            $row = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'sds.max_sheet_age_months'");
        } catch (\Throwable $e) {
            $row = null;
        }
        return self::parseSheetAgeMonths($row !== null ? $row['value'] : App::config('sds.max_sheet_age_months', self::MAX_SHEET_AGE_MONTHS));
    }

    /** Pure: a setting value as months. Blank or not a whole number = the default; below 0 = 0 (off). */
    public static function parseSheetAgeMonths(mixed $raw): int
    {
        $s = is_int($raw) ? (string) $raw : trim((string) $raw);
        if (!preg_match('/^-?\d{1,6}$/', $s)) {
            return self::MAX_SHEET_AGE_MONTHS;
        }
        return max(0, min(1200, (int) $s));
    }

    /**
     * Pure, UTC: a source whose current version was first published at or
     * before this time is due. null when $months is 0 (off). Calendar months
     * (monthsBeforeUtc()): from 2026-08-31 10:00, 18 months back is the end of
     * 2025-02-28, and from 2028-02-29, 24 months back is the end of 2026-02-28.
     */
    public static function ageCutoff(int $now, int $months): ?string
    {
        if ($months <= 0) {
            return null;
        }
        return self::monthsBeforeUtc($now, $months);
    }

    /**
     * Pure: $months calendar months before $now, UTC 'Y-m-d H:i:s', the time
     * of day kept. When the target month does not have $now's day (31 August
     * minus 18 months), every moment of that month is already $months months
     * ago, so the result is the end of its last day (2025-02-28 23:59:59, not
     * 3 March as PHP's modify('-18 months') gives). The result never runs
     * ahead of the calendar and never goes back when $now moves forward.
     */
    public static function monthsBeforeUtc(int $now, int $months): string
    {
        $d   = new \DateTimeImmutable('@' . $now);
        $t   = $d->setDate((int) $d->format('Y'), (int) $d->format('n'), 1)->modify('-' . $months . ' months');
        $day = (int) $d->format('j');
        if ($day > (int) $t->format('t')) {
            return $t->format('Y-m-t') . ' 23:59:59';
        }
        return $t->setDate((int) $t->format('Y'), (int) $t->format('n'), $day)->format('Y-m-d H:i:s');
    }

    /** Pure: the current version's first sheet (UTC) is at or before the cutoff. */
    public static function isAgeDue(?string $firstPublishedAt, ?string $cutoff): bool
    {
        return $cutoff !== null && $firstPublishedAt !== null && $firstPublishedAt !== '' && $firstPublishedAt <= $cutoff;
    }

    /** Pure: "2 years", "1 year", "18 months" for page and log text. */
    public static function agePeriodLabel(int $months): string
    {
        if ($months > 0 && $months % 12 === 0) {
            $y = intdiv($months, 12);
            return $y . ($y === 1 ? ' year' : ' years');
        }
        return $months . ($months === 1 ? ' month' : ' months');
    }

    /**
     * Pure: the codes shipments cover, resolved as the send path and the
     * Prop 65 report resolve a shipped code: the code itself and without its
     * pack extension (a finished good's product code, a resale item's base),
     * the internal base of an alias with either code, and the finished good
     * of an active private label item whose custom code it is (also followed
     * by a pack extension: the longest custom code before a '-'), or, for an
     * item made from a raw material (migration 077), that raw material
     * ('rm_ids': its private label documents' 2-year republish; never the
     * raw material's own resale SDS, which goes by its codes).
     *
     * @param iterable<string> $codes shipment item codes and item (alias) names
     * @param iterable<array{customer_code:?string, internal_code_base:?string}> $aliases
     * @param iterable<array{custom_code:?string, finished_good_id:int|string|null, raw_material_id?:int|string|null}> $plItems active private label items
     * @return array{codes: array<string,true>, fg_ids: array<int,true>, rm_ids: array<int,true>}
     */
    public static function shippedScopeFrom(iterable $codes, iterable $aliases, iterable $plItems): array
    {
        $aliasBases = [];
        foreach ($aliases as $a) {
            $k = strtoupper(trim((string) ($a['customer_code'] ?? '')));
            $b = strtoupper(trim((string) ($a['internal_code_base'] ?? '')));
            if ($k !== '' && $b !== '') {
                $aliasBases[$k][$b] = true;
            }
        }
        $plByCode = [];   // custom code => ['fg' => [finished good id => true], 'rm' => [raw material id => true]]
        foreach ($plItems as $p) {
            $k = strtoupper(trim((string) ($p['custom_code'] ?? '')));
            if ($k === '') {
                continue;
            }
            $rmId = (int) ($p['raw_material_id'] ?? 0);   // migration 077: an item made from a raw material
            if ($rmId > 0) {
                $plByCode[$k]['rm'][$rmId] = true;
            } else {
                $plByCode[$k]['fg'][(int) $p['finished_good_id']] = true;
            }
        }

        $out = ['codes' => [], 'fg_ids' => [], 'rm_ids' => []];
        foreach ($codes as $raw) {
            $up = strtoupper(trim((string) $raw));
            if ($up === '') {
                continue;
            }
            foreach (array_unique([$up, strtoupper(trim(strip_pack_extension($up)))]) as $c) {
                if ($c === '') {
                    continue;
                }
                $out['codes'][$c] = true;
                foreach ($aliasBases[$c] ?? [] as $base => $_) {
                    $out['codes'][(string) $base] = true;
                }
            }
            $plHit = $plByCode[$up] ?? null;
            $pos   = strlen($up);
            while ($plHit === null && ($pos = strrpos(substr($up, 0, $pos), '-')) !== false && $pos > 0) {
                $plHit = $plByCode[rtrim(substr($up, 0, $pos))] ?? null;
            }
            foreach ($plHit['fg'] ?? [] as $fgId => $_) {
                $out['fg_ids'][(int) $fgId] = true;
            }
            foreach ($plHit['rm'] ?? [] as $rmId => $_) {
                $out['rm_ids'][(int) $rmId] = true;
            }
        }
        return $out;
    }

    /**
     * Codes and finished goods shipped in the last AGE_SHIPPED_YEARS years
     * (shipment_detail: the item code and the alias code of each line,
     * shippedScopeFrom()). If shipments cannot be read, everything counts as
     * shipped ('all'), so no due sheet is skipped for it.
     *
     * @return array{codes: array<string,true>, fg_ids: array<int,true>, rm_ids: array<int,true>, all?: bool}
     */
    public static function shippedScope(Database $db, ?int $now = null): array
    {
        $since = substr(self::monthsBeforeUtc($now ?? time(), self::AGE_SHIPPED_YEARS * 12), 0, 10);
        try {
            $codes = [];
            foreach ($db->fetchAll("SELECT DISTINCT item_code, item_name FROM shipment_detail WHERE date_shipped >= ?", [$since]) as $r) {
                $codes[] = (string) ($r['item_code'] ?? '');
                $codes[] = (string) ($r['item_name'] ?? '');
            }
            $aliases = $db->fetchAll("SELECT customer_code, internal_code_base FROM aliases");
        } catch (\Throwable $e) {
            error_log('BulkPublishController::shippedScope: ' . $e->getMessage());
            return ['codes' => [], 'fg_ids' => [], 'rm_ids' => [], 'all' => true];
        }
        try {
            // raw_material_id: migration 077 (named only once it exists; update.sh copies the code first)
            $rmCol = \SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db) ? ', raw_material_id' : '';
            $pl = $db->fetchAll("SELECT custom_code, finished_good_id{$rmCol} FROM private_label_items WHERE is_active = 1 AND custom_code IS NOT NULL AND custom_code <> ''");
        } catch (\Throwable $e) {
            $pl = [];   // before migration 051
        }
        return self::shippedScopeFrom($codes, $aliases, $pl);
    }

    /**
     * Pure: a product code (or resale base), finished good or (the private
     * label documents made from it, migration 077) raw material is in
     * shippedScope().
     */
    public static function inShippedScope(array $scope, string $code, ?int $fgId = null, ?int $rmId = null): bool
    {
        return !empty($scope['all'])
            || isset($scope['codes'][strtoupper(trim($code))])
            || ($fgId !== null && isset($scope['fg_ids'][$fgId]))
            || ($rmId !== null && isset($scope['rm_ids'][$rmId]));
    }

    /**
     * The bulk publish failures after $sinceUtc per sheet code and language
     * (sds_publish_failures, migration 069: one row per code and language,
     * the latest; [] before the migration). Base sheets only: a private-label
     * document's failure is recorded with every language ("en,es,fr,de") and
     * never holds its finished good.
     *
     * failed_at is when the job ended and wrote its errors; 'since' is when that
     * job started (the item was tried between the two).
     *
     * @return array<string, array<string, array{failed_at: string, message: string, since: string}>> upper-case code => language => failure
     */
    public static function recentPublishFailures(Database $db, string $sinceUtc): array
    {
        if (!\SDS\Services\PublishFailureLog::available($db)) {
            return [];
        }
        $out = [];
        try {
            foreach ($db->fetchAll(
                "SELECT f.item_code, f.language, f.message, f.failed_at, COALESCE(j.started_at, f.failed_at) AS since
                   FROM sds_publish_failures f LEFT JOIN bulk_publish_jobs j ON j.id = f.job_id
                  WHERE f.failed_at > ? ORDER BY f.failed_at DESC",
                [$sinceUtc]
            ) as $r) {
                if (str_contains((string) $r['language'], ',')) {
                    continue;
                }
                $out[strtoupper(trim((string) $r['item_code']))][strtolower(trim((string) $r['language']))]
                    ??= ['failed_at' => (string) $r['failed_at'], 'message' => (string) $r['message'], 'since' => (string) ($r['since'] ?? $r['failed_at'])];
            }
        } catch (\Throwable $e) {
            error_log('BulkPublishController::recentPublishFailures: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Pure: the failure that holds a due source for AGE_RETRY_HOURS hours, or
     * null. Only a failed new version counts: a failure in a language that is
     * at the source's current version. A language missing from the current
     * version is only ever tried by a completion, which runs every hour and
     * would otherwise keep the hold from running out (2026-12-16), so its
     * failures do not count. The newest counted failure is returned.
     *
     * @param array<string, array{failed_at: string, message: string}> $failures language => failure (recentPublishFailures())
     * @param string[] $missing the current version's missing languages (missingLanguages())
     */
    public static function ageRetryFailure(array $failures, array $missing): ?array
    {
        $newest = null;
        foreach ($failures as $lang => $f) {
            if (in_array((string) $lang, $missing, true)) {
                continue;
            }
            if ($newest === null || $f['failed_at'] > $newest['failed_at']) {
                $newest = $f;
            }
        }
        return $newest;
    }

    /**
     * Why a due source is not republished now, or null when it is: 'unshipped'
     * (not shipped in the last AGE_SHIPPED_YEARS years) or 'retry' (a new
     * version of it failed in the last AGE_RETRY_HOURS hours,
     * ageRetryFailure(); $failure is set). The scope and the failures are
     * loaded once per planner call, the first time a source is due, so a
     * planner with nothing due reads neither.
     */
    private static function ageHold(Database $db, array &$ctx, string $code, ?int $fgId, array $byLang, array $languages, ?array &$failure = null): ?string
    {
        $failure = null;
        $ctx['scope'] ??= self::shippedScope($db);
        if (!self::inShippedScope($ctx['scope'], $code, $fgId)) {
            return 'unshipped';
        }
        $ctx['failures'] ??= self::recentPublishFailures($db, \SDS\Services\PublishClock::nowUtc(time() - self::AGE_RETRY_HOURS * 3600));
        $mine = $ctx['failures'][strtoupper(trim($code))] ?? [];
        if ($mine === []) {
            return null;
        }
        $failure = self::ageRetryFailure($mine, self::missingLanguages($byLang, $languages)['missing'] ?? []);
        return $failure !== null ? 'retry' : null;
    }

    /** Planner state for the 2-year republish ($cutoff null = off). */
    private static function ageContext(?string $cutoff): array
    {
        return ['cutoff' => $cutoff, 'scope' => null, 'failures' => null, 'blocked' => [], 'retry' => [], 'unshipped' => 0, 'frozen' => []];
    }

    /** Record a due source that is held (ageHold()): listed when retried later, counted when not shipped. */
    private static function noteAgeHold(array &$ctx, string $hold, array $entry, ?array $failure): void
    {
        if ($hold === 'retry') {
            $ctx['retry'][] = $entry + ['failed_at' => $failure['failed_at'] ?? null, 'reason' => $failure['message'] ?? ''];
        } else {
            $ctx['unshipped']++;
        }
    }

    /** The planner's 'age' result from its state and final eligible list. */
    private static function ageResult(array $ctx, array $eligible): array
    {
        return [
            'cutoff'    => $ctx['cutoff'],
            'due'       => array_values(array_filter($eligible, static fn (array $e): bool => !empty($e['age_due']))),
            'blocked'   => $ctx['blocked'],
            'retry'     => $ctx['retry'],
            'unshipped' => $ctx['unshipped'],
            'frozen'    => $ctx['frozen'],
        ];
    }

    /**
     * Active private label items with "Automatically republish with the base
     * product" off (frozen) whose latest document was first published on or
     * before the cutoff, made from one of $candidates (the finished goods
     * bulk publish considers: id => product code) that shipped in the last
     * AGE_SHIPPED_YEARS years. Listed, never republished (owner, 2026-12-15:
     * "Respect the freeze, list it").
     *
     * Flat queries only (2026-12-16): the first version nested two grouped
     * derived tables, which MariaDB 10.11 planned as LATERAL DERIVED and
     * rebuilt once per frozen item (30 s with about 440 frozen items, on every
     * planner call). Now: the frozen items; with any, their documents' first
     * sheet per version (frozenFirstSheetsSql(), the highest version kept
     * here); with any over the age, the shipments and the items' details.
     *
     * $kind 'rm' (migration 077): items made from a raw material instead,
     * $candidates raw material id => its code before the first hyphen (in
     * scope when that code, a pack size or an alias of it, or the custom
     * code of a private label item made from it shipped); 'rm_id' is added
     * and product_code is the raw material's code.
     *
     * @param array<int,string> $candidates finished good id => product code ($kind 'rm': raw material id => base code)
     * @return list<array{pl_item_id:int, code:string, manufacturer:string, fg_id:int, product_code:string, version:int, first_published_at:string, rm_id?:int}>
     */
    private static function frozenPrivateLabelsOverAge(Database $db, array &$ctx, array $candidates, string $kind = 'fg'): array
    {
        $isRm = $kind === 'rm';
        try {
            $frozen = [];   // item id => finished good id (raw material id for $kind 'rm')
            $rmCol  = \SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db) ? 'raw_material_id' : 'NULL AS raw_material_id';
            foreach ($db->fetchAll("SELECT id, finished_good_id, {$rmCol} FROM private_label_items WHERE is_active = 1 AND auto_republish = 0") as $r) {
                $baseId = (int) ($isRm ? $r['raw_material_id'] : $r['finished_good_id']);
                if ($baseId > 0 && isset($candidates[$baseId])) {
                    $frozen[(int) $r['id']] = $baseId;
                }
            }
            if ($frozen === []) {
                return [];
            }
            $latest = [];   // item id => [version, first_at]
            foreach (array_chunk(array_keys($frozen), 500) as $ids) {
                foreach ($db->fetchAll(self::frozenFirstSheetsSql(count($ids)), $ids) as $r) {
                    $id = (int) $r['item_id'];
                    if (!isset($latest[$id]) || (int) $r['version'] > $latest[$id]['version']) {
                        $latest[$id] = ['version' => (int) $r['version'], 'first_at' => (string) $r['first_at']];
                    }
                }
            }
            $over = [];
            foreach ($latest as $id => $l) {
                if (!self::isAgeDue($l['first_at'], $ctx['cutoff'])) {
                    continue;
                }
                $ctx['scope'] ??= self::shippedScope($db);
                if ($isRm ? self::inShippedScope($ctx['scope'], (string) $candidates[$frozen[$id]], null, $frozen[$id])
                          : self::inShippedScope($ctx['scope'], (string) $candidates[$frozen[$id]], $frozen[$id])) {
                    $over[$id] = $l;
                }
            }
            if ($over === []) {
                return [];
            }
            $rows = [];
            foreach (array_chunk(array_keys($over), 500) as $ids) {
                // LEFT JOIN finished_goods + raw materials (migration 077): one row shape for both kinds.
                array_push($rows, ...$db->fetchAll(
                    "SELECT i.*, fg.product_code AS fg_product_code, fg.description AS fg_description,
                            rm.internal_code AS rm_internal_code, rm.supplier_product_name AS rm_description,
                            m.name AS manufacturer_name, a.customer_code AS alias_customer_code,
                            a.description AS alias_description, a.internal_code_base AS alias_internal_code_base
                     FROM private_label_items i
                     LEFT JOIN finished_goods fg ON fg.id = i.finished_good_id
                     " . \SDS\Models\PrivateLabelItem::rawMaterialJoin('i', $db) . "
                     INNER JOIN manufacturers m ON m.id = i.manufacturer_id
                     LEFT JOIN aliases a ON a.id = i.alias_id
                     WHERE i.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")",
                    $ids
                ));
            }
        } catch (\Throwable $e) {
            return [];   // before migration 051
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $out[] = [
                'pl_item_id'         => $id,
                'code'               => \SDS\Services\PrivateLabelPublisher::resolveIdentity($r)['code'],
                'manufacturer'       => (string) $r['manufacturer_name'],
                'fg_id'              => (int) $r['finished_good_id'],
                'product_code'       => $isRm ? trim((string) $r['rm_internal_code']) : (string) $r['fg_product_code'],
                'version'            => $over[$id]['version'],
                'first_published_at' => $over[$id]['first_at'],
            ] + ($isRm ? ['rm_id' => (int) $r['raw_material_id']] : []);
        }
        usort($out, static fn (array $a, array $b): int => [$a['product_code'], $a['pl_item_id']] <=> [$b['product_code'], $b['pl_item_id']]);
        return $out;
    }

    /**
     * The first sheet of every published version of $n private label items
     * (placeholders for their ids): one flat grouped query, no derived table,
     * so the optimizer cannot split it per item (frozenPrivateLabelsOverAge()).
     */
    public static function frozenFirstSheetsSql(int $n): string
    {
        return "SELECT item_id, version, MIN(published_at) AS first_at FROM private_label_sds
                WHERE status = 'published' AND item_id IN (" . implode(',', array_fill(0, max(1, $n), '?')) . ")
                GROUP BY item_id, version";
    }

    /**
     * Pure: the 2-year republish of one bulk publish plan, for the Bulk SDS
     * Publish page, the run log and the 2am email, from the two planners'
     * 'age' results. One list shape for finished goods, resale items and
     * private label documents: type, id, code, version, first_published_at,
     * reason (and failed_at for a retry), sends_held (a blocked row whose
     * shipments the send path holds in SDSs Not Sent; false: its current SDS
     * is still sent). 'phone_waiting': due sources a blank
     * company emergency phone keeps from publishing (buildWorkItems() skips them).
     *
     * $rmPlPlan (migration 077): computeRawMaterialPrivateLabels(), the
     * private label documents made from a raw material. Their rows have type
     * 'pl' and the item id ('due_pl' counts the due ones); a blank company
     * phone does not hold them (they print the manufacturer's number), so
     * they are not in 'phone_waiting'.
     *
     * @return array{on: bool, cutoff: ?string, due_fg: int, due_resale: int, due_pl: int, due: list<array>, blocked: list<array>,
     *               retry: list<array>, frozen: list<array>, unshipped: int, phone_waiting: int}
     */
    public static function ageReport(array $fgPlan, array $resalePlan, ?string $companyPhoneError, array $rmPlPlan = []): array
    {
        $fa  = $fgPlan['age'] ?? null;
        $ra  = $resalePlan['age'] ?? null;
        $pa  = $rmPlPlan['age'] ?? null;
        $row = static function (array $e, string $type, array $extra = []): array {
            $isResale = $type === 'resale';
            $isPl     = $type === 'pl';   // a private label document made from a raw material
            return [
                'type'               => $type,
                'id'                 => (int) ($isResale ? $e['rm_id'] : ($isPl ? $e['pl_item_id'] : $e['id'])),
                // A resale item is listed under the code its sheet prints
                // (sds_pack_code() of its raw-material code, owner 2026-12-15),
                // not its matching key, the code before the first hyphen.
                'code'               => (string) ($isResale ? ($e['printed_code'] ?? $e['base_code']) : ($isPl ? $e['code'] : $e['product_code'])),
                'version'            => (int) ($e['current_version'] ?? 0),
                'first_published_at' => (string) ($e['first_published_at'] ?? ''),
                'reason'             => (string) ($e['reason'] ?? ''),
                'failed_at'          => $e['failed_at'] ?? null,
                'sends_held'         => !empty($e['sends_held']),
            ] + $extra;
        };
        $out = ['on' => $fa !== null || $ra !== null || $pa !== null, 'cutoff' => $fa['cutoff'] ?? $ra['cutoff'] ?? $pa['cutoff'] ?? null,
                'due_fg' => count($fa['due'] ?? []), 'due_resale' => count($ra['due'] ?? []), 'due_pl' => count($pa['due'] ?? []),
                'due' => [], 'blocked' => [], 'retry' => [], 'frozen' => [],
                'unshipped' => (int) ($fa['unshipped'] ?? 0) + (int) ($ra['unshipped'] ?? 0) + (int) ($pa['unshipped'] ?? 0), 'phone_waiting' => 0];
        foreach (['due', 'blocked', 'retry'] as $k) {
            foreach ($fa[$k] ?? [] as $e) {
                $out[$k][] = $row($e, 'fg');
            }
            foreach ($ra[$k] ?? [] as $e) {
                $out[$k][] = $row($e, 'resale');
            }
            foreach ($pa[$k] ?? [] as $e) {
                $out[$k][] = $row($e, 'pl', ['manufacturer' => (string) $e['manufacturer'], 'product_code' => (string) $e['product_code']]);
            }
        }
        foreach (array_merge($fa['frozen'] ?? [], $pa['frozen'] ?? []) as $p) {
            $out['frozen'][] = [
                'type' => 'pl', 'id' => (int) $p['pl_item_id'], 'code' => (string) $p['code'], 'version' => (int) $p['version'],
                'first_published_at' => (string) $p['first_published_at'], 'failed_at' => null, 'sends_held' => false,
                'reason' => 'Frozen private label document of ' . $p['manufacturer'] . ', made from ' . (!empty($p['rm_id']) ? 'raw material ' : '') . $p['product_code']
                    . ' ("Automatically republish with the base product" is off): only its Republish button makes a new version.',
                'manufacturer' => (string) $p['manufacturer'], 'product_code' => (string) $p['product_code'],
            ];
        }
        if ($companyPhoneError !== null) {
            $out['phone_waiting'] = $out['due_fg'] + $out['due_resale'];
        }
        return $out;
    }

    /**
     * The 2-year republish of the current state (both planners in full mode,
     * and the private label documents made from a raw material), for the
     * 2am email: ageReport().
     */
    public static function currentAgeReport(Database $db): array
    {
        return self::ageReport(
            self::computeEligibleFinishedGoods($db),
            self::computeEligibleResaleItems($db),
            \SDS\Services\SDSReadinessService::companyEmergencyPhoneErrorFromDb($db),
            self::computeRawMaterialPrivateLabels($db)
        );
    }

    /**
     * Pure: the run log lines (without indent) of an ageReport(); [] when
     * there is nothing to say. $months: the period (maxSheetAgeMonths()).
     *
     * @return list<string>
     */
    public static function ageLogLines(array $report, int $months): array
    {
        if (empty($report['on'])) {
            return $months <= 0 ? ['2-year republish: off (Admin Settings, 0 months)'] : [];
        }
        $period = self::agePeriodLabel($months);
        $lines  = [];
        $count  = static function (array $list, string $type): int {
            return count(array_filter($list, static fn (array $r): bool => $r['type'] === $type));
        };
        $duePl = (int) ($report['due_pl'] ?? 0);   // private label documents made from a raw material (migration 077)
        if ($report['due_fg'] + $report['due_resale'] + $duePl > 0) {
            $lines[] = 'Due for 2-year republish: ' . $report['due_fg'] . ' finished goods, ' . $report['due_resale']
                . ' resale items' . ($duePl > 0 ? ', ' . $duePl . ' private label documents made from raw materials' : '')
                . ' (current SDS first published on or before ' . $report['cutoff'] . ' UTC; included above)';
        }
        if ($report['phone_waiting'] > 0) {
            $lines[] = '2-year republish waiting: the company emergency phone is blank (' . $report['phone_waiting'] . ' not published, private label documents included)';
        }
        if ($report['blocked'] !== []) {
            $blockedPl = $count($report['blocked'], 'pl');
            $lines[] = 'Over ' . $period . ' old but blocked: ' . $count($report['blocked'], 'fg') . ' finished goods, '
                . $count($report['blocked'], 'resale') . ' resale items' . ($blockedPl > 0 ? ', ' . $blockedPl . ' private label documents' : '');
        }
        if ($report['retry'] !== []) {
            $lines[] = '2-year republish retried later (failed in the last ' . self::AGE_RETRY_HOURS . ' h): ' . count($report['retry']);
        }
        if ($report['frozen'] !== []) {
            $lines[] = 'Frozen private label documents over ' . $period . ' old (not republished): ' . count($report['frozen']);
        }
        if ($report['unshipped'] > 0) {
            $lines[] = 'Over ' . $period . ' old, not shipped in the last ' . self::AGE_SHIPPED_YEARS . ' years (not republished): ' . $report['unshipped'];
        }
        return $lines;
    }

    /* ------------------------------------------------------------------
     *  Global hazard rules (2026-12-22, migration 078)
     *
     *  A fresh finished good whose current version carries a different rule
     *  outcome than the active rules give it now (GlobalHazardRuleStaleness::
     *  decide(): classes added, and less severe codes an upgrade removes)
     *  gets a new version with its aliases and private labels. Only those:
     *  outcomes are compared, never timestamps. They run after the other
     *  products of a run, at most maxRuleRepublishPerRun() finished goods per
     *  run (Admin Settings, 0 = no limit), and wait AGE_RETRY_HOURS after a
     *  failed new version, like the 2-year republish. Full planner mode only.
     * ----------------------------------------------------------------*/

    /** change_summary of finished-good and alias sheets published because a global hazard rule changed their hazards. */
    public const RULE_CHANGE_SUMMARY = 'Bulk publish (global hazard rule)';

    /**
     * SDS Wording (owner, 2026-12-28; migration 080): change_summary of
     * finished-good and alias sheets published because their product was sent
     * for republishing on the SDS Wording page. Resale and private label sheets
     * keep their own summary.
     */
    public const WORDING_CHANGE_SUMMARY = 'Bulk publish (wording change)';

    /** Default per-run cap (Admin Settings sds.max_rule_republish_per_run; 0 = no limit). */
    public const MAX_RULE_REPUBLISH_PER_RUN = 500;

    /** Lines of each list the run log prints (then "... and N more"). */
    public const RULE_LOG_LIST = 20;

    /** The per-run cap: Admin Settings, else config sds.max_rule_republish_per_run, else 500. 0 = no limit. */
    public static function maxRuleRepublishPerRun(Database $db): int
    {
        try {
            $row = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'sds.max_rule_republish_per_run'");
        } catch (\Throwable $e) {
            $row = null;
        }
        return self::parseRuleRepublishCap($row !== null ? $row['value'] : App::config('sds.max_rule_republish_per_run', self::MAX_RULE_REPUBLISH_PER_RUN));
    }

    /** Pure: a setting value as the cap. Blank or not a whole number = the default; below 0 = 0 (no limit). */
    public static function parseRuleRepublishCap(mixed $raw): int
    {
        $s = is_int($raw) ? (string) $raw : trim((string) $raw);
        if (!preg_match('/^-?\d{1,6}$/', $s)) {
            return self::MAX_RULE_REPUBLISH_PER_RUN;
        }
        return max(0, (int) $s);
    }

    /**
     * Pure: split the rule-driven entries (product-code order) into this
     * run's and the deferred ones, keeping their order. $cap <= 0 = all now.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    public static function applyRuleCap(array $entries, int $cap): array
    {
        $entries = array_values($entries);
        if ($cap <= 0) {
            return [$entries, []];
        }
        return [array_slice($entries, 0, $cap), array_slice($entries, $cap)];
    }

    /**
     * Pure: the global hazard rule part of a finished-good plan (full mode),
     * for the Bulk SDS Publish page and the run log. 'on' false when the
     * planner had nothing to check (before migration 078, no rule and no
     * recorded rule outcome). 'due': eligible products a rule change brings
     * (after Rule 3 and the cap); 'phone_waiting': those a blank company
     * phone keeps from publishing (buildWorkItems() emits nothing for them).
     *
     * @return array{on: bool, halted: ?string, due: list<array>, deferred: int, cap: int, retry: list<array>,
     *               unchecked: int, unreadable: int, phone_waiting: int}
     */
    public static function hazardRuleReport(array $fgPlan, ?string $companyPhoneError): array
    {
        $block = $fgPlan['hazard_rules'] ?? null;
        $due = [];
        foreach ($fgPlan['eligible'] ?? [] as $e) {
            if (!empty($e['hazard_rules'])) {
                $due[] = [
                    'id' => (int) $e['id'], 'code' => (string) $e['product_code'], 'version' => (int) ($e['current_version'] ?? 0),
                    'change' => (string) ($e['hazard_rules']['change'] ?? ''), 'reason' => (string) ($e['hazard_rules']['reason'] ?? ''),
                ];
            }
        }
        $retry = [];
        foreach ((array) ($block['retry'] ?? []) as $e) {
            $retry[] = [
                'id' => (int) $e['id'], 'code' => (string) $e['product_code'], 'version' => (int) ($e['current_version'] ?? 0),
                'change' => (string) ($e['change'] ?? ''), 'reason' => (string) ($e['reason'] ?? ''), 'failed_at' => $e['failed_at'] ?? null,
            ];
        }
        return [
            'on'            => is_array($block),
            'halted'        => isset($block['halted']) ? (string) $block['halted'] : null,
            'due'           => $due,
            'deferred'      => (int) ($block['deferred'] ?? 0),
            'cap'           => (int) ($block['cap'] ?? 0),
            'retry'         => $retry,
            'unchecked'     => (int) ($block['unchecked'] ?? 0),
            'unreadable'    => (int) ($block['unreadable'] ?? 0),
            'phone_waiting' => $companyPhoneError !== null ? count($due) : 0,
        ];
    }

    /**
     * SDS Wording (080), in the three planners: whether a fresh product gets a
     * new version because it was sent for republishing while the version it has
     * now was current (SdsWordingRepublish::pending()). A new version that
     * failed in the last AGE_RETRY_HOURS hours is held, like the 2-year
     * republish; a failure of a run that started before it was sent does not
     * count (sending it again tries it again).
     *
     * @param array{pending:array<int,array{version:int,reason:string,queued_at:string}>, failures:?array, retry:list<array>} $ctx failures filled as read
     * @return ?array the keys to add to the plan entry; null = nothing to do
     */
    private static function wordingDue(Database $db, array &$ctx, int $id, string $code, array $byLang, array $languages, string $lastPub, bool &$held): ?array
    {
        $row     = $ctx['pending'][$id] ?? null;
        $version = $row === null ? 0 : self::currentVersion($byLang, $languages);
        if ($row === null || $row['version'] !== $version) {
            return null;   // not sent for republishing, or published again since
        }
        $ctx['failures'] ??= self::recentPublishFailures($db, \SDS\Services\PublishClock::nowUtc(time() - self::AGE_RETRY_HOURS * 3600));
        $failure = self::ageRetryFailure($ctx['failures'][strtoupper(trim($code))] ?? [], self::missingLanguages($byLang, $languages)['missing'] ?? []);
        if ($failure !== null && ($failure['since'] ?? $failure['failed_at']) >= $row['queued_at']) {
            $ctx['retry'][] = ['code' => $code, 'failed_at' => $failure['failed_at'], 'reason' => $failure['message']];
            $held = true;
            return null;
        }
        return ['wording' => ['reason' => $row['reason']], 'first_published_at' => $lastPub, 'current_version' => $version];
    }

    /** What wordingReport() reads from a plan; nothing when nothing is held. */
    private static function wordingPlan(array $ctx): array
    {
        return ($ctx['retry'] !== [] ? ['wording_retry' => $ctx['retry']] : [])
            + ($ctx['blocked'] !== [] ? ['wording_blocked' => $ctx['blocked']] : []);
    }

    /** The products sent for republishing that this run cannot publish: listed with the reason (wordingReport()). */
    private static function noteWordingBlock(array &$ctx, int $id, string $code, int $currentVersion, string $reason): void
    {
        if (($ctx['pending'][$id]['version'] ?? 0) === $currentVersion && $currentVersion > 0) {
            $ctx['blocked'][] = ['code' => $code, 'reason' => $reason];
        }
    }

    /**
     * Pure: the SDS Wording part of the three plans, for the Bulk SDS Publish
     * page and the run log: products a wording change republishes now, those
     * held after a failed publish, and those that cannot be published.
     *
     * @return array{due: list<array{code:string, reason:string}>, retry: list<array{code:string, failed_at:?string, reason:string}>, blocked: list<array{code:string, reason:string}>, phone_waiting:int}
     */
    public static function wordingReport(array $fgPlan, array $resalePlan, array $plPlan, ?string $companyPhoneError): array
    {
        $out = ['due' => [], 'retry' => [], 'blocked' => [], 'phone_waiting' => 0];
        foreach ([[$fgPlan, 'product_code', true], [$resalePlan, 'base_code', true], [$plPlan, 'code', false]] as [$plan, $codeKey, $needsPhone]) {
            foreach ($plan['eligible'] ?? [] as $e) {
                if (!empty($e['wording'])) {
                    $out['due'][] = ['code' => (string) $e[$codeKey], 'reason' => (string) ($e['wording']['reason'] ?? '')];
                    $out['phone_waiting'] += $needsPhone && $companyPhoneError !== null ? 1 : 0;
                }
            }
            array_push($out['retry'], ...($plan['wording_retry'] ?? []));
            array_push($out['blocked'], ...($plan['wording_blocked'] ?? []));
        }
        return $out;
    }

    /** Pure: the run log lines of a wordingReport(); [] when there is nothing to say. */
    public static function wordingLogLines(array $report): array
    {
        $lines = [];
        if ($report['due'] !== []) {
            $lines[] = 'SDS wording changes: ' . count($report['due']) . ' products republished with the new wording'
                . ($report['phone_waiting'] > 0 ? ' (' . $report['phone_waiting'] . ' wait for the company emergency phone)' : '') . '.';
        }
        foreach ([
            'retry'   => 'SDS wording changes held ' . self::AGE_RETRY_HOURS . ' hours after a failed publish: ',
            'blocked' => 'SDS wording changes waiting, the product cannot be published now: ',
        ] as $list => $title) {
            if ($report[$list] === []) {
                continue;
            }
            $lines[] = $title . count($report[$list]);
            foreach (array_slice($report[$list], 0, self::RULE_LOG_LIST) as $r) {
                $lines[] = '  ' . $r['code'] . ': ' . $r['reason'];
            }
            if (count($report[$list]) > self::RULE_LOG_LIST) {
                $lines[] = '  ... and ' . (count($report[$list]) - self::RULE_LOG_LIST) . ' more';
            }
        }
        return $lines;
    }

    /**
     * Pure: the run log lines of a hazardRuleReport() (sub-lines indented two
     * spaces); [] when there is nothing to say (always so with no rule).
     *
     * @return list<string>
     */
    public static function hazardRuleLogLines(array $report): array
    {
        if (empty($report['on'])) {
            return [];
        }
        $lines = [];
        $list  = static function (array $rows, string $field) use (&$lines): void {
            foreach (array_slice($rows, 0, self::RULE_LOG_LIST) as $r) {
                $lines[] = '  ' . $r['code'] . ': ' . $r[$field];
            }
            if (count($rows) > self::RULE_LOG_LIST) {
                $lines[] = '  ... and ' . (count($rows) - self::RULE_LOG_LIST) . ' more';
            }
        };
        if ($report['halted'] !== null) {
            $lines[] = 'Global hazard rules: STOPPED: ' . $report['halted'];
        }
        $due = $report['due'];
        if ($due !== [] && $report['phone_waiting'] > 0) {
            $lines[] = 'Global hazard rules: ' . $report['phone_waiting'] . ' waiting for the company emergency phone (a rule changes their hazards; nothing is published for them until it is entered)';
            $list($due, 'change');
        } elseif ($due !== []) {
            $lines[] = 'Global hazard rules: ' . count($due) . ' finished goods get a new version because a rule changes their hazards';
            $list($due, 'change');
        }
        if ($report['deferred'] > 0) {
            $lines[] = 'Global hazard rules: ' . $report['deferred'] . ' more wait for the next run (at most ' . $report['cap'] . ' per run, Admin Settings)';
        }
        if ($report['retry'] !== []) {
            $lines[] = 'Global hazard rules: ' . count($report['retry']) . ' held after a failed republish (retried ' . self::AGE_RETRY_HOURS . ' hours after the failure)';
            $list($report['retry'], 'reason');
        }
        if ($report['unchecked'] > 0) {
            $lines[] = 'Global hazard rules: ' . $report['unchecked'] . ' published products not checked yet (their sheet is being read; run scripts/backfill-global-hazard-rule-state.php)';
        }
        if ($report['unreadable'] > 0) {
            $lines[] = 'Global hazard rules: ' . $report['unreadable'] . ' published products could not be checked (their current sheet has no stored Section 2; a republish records them)';
        }
        return $lines;
    }

    /**
     * True when one of a source's aliases got a sheet from the source's
     * current-version run (published at or after $since) but is not at that
     * alias version in every configured language: a run stopped part-way
     * through an alias's languages, e.g. during the last (French) pass.
     * Judged by version, as the worker's superseded check is: a language whose
     * newest sheet that is not deleted is at or above the alias's run version
     * is done, whenever it was written, so nothing is flagged that the worker
     * would then skip (both leave deleted sheets out, 2026-12-15). An alias group with no sheet from that run is not
     * counted here: one whose sheets are all older than the run is left behind and published again at its next
     * number (aliasesBehind(), owner 2026-12-22); one with no sheet at all (added later) is left to on-demand alias
     * publishing, as before, unless aliasRepublishPlan() names it (2026-12-17: an alias code
     * that shared another's sheet, a sheet that prints another code, a newest sheet numbered below an older one or
     * level with another member's, or a newest sheet from another product: the per-language maxima here cannot see
     * that). Only sheets published from the product the group resolves to now count (aliasSheetData()). DB-free.
     *
     * @param array<int, array<string, array{v: int, last: string}>> $aliasSheets
     *        alias group (its first member's id) => [language => highest
     *        version, newest sheet time over every member: mergeAliasSheetTimes()]
     */
    public static function aliasesIncomplete(array $aliasSheets, string $since, array $languages): bool
    {
        foreach ($aliasSheets as $langs) {
            if (self::aliasMissingLanguages($langs, $since, $languages) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The languages one alias still needs at its run version (aliasesIncomplete),
     * with that version; [] when it is complete or has no sheet from the run
     * ($runVersion 0: completionItems() then publishes it in every language
     * at its next number, aliasesBehind()). DB-free.
     *
     * @param array<string, array{v: int, last: string}> $langs
     * @return string[]
     */
    public static function aliasMissingLanguages(array $langs, string $since, array $languages, ?int &$runVersion = null): array
    {
        $runVersion = 0;
        foreach ($langs as $p) {
            if ((string) $p['last'] >= $since) {
                $runVersion = max($runVersion, (int) $p['v']);
            }
        }
        if ($runVersion === 0) {
            return [];
        }
        $missing = [];
        foreach ($languages as $lang) {
            if ((int) ($langs[$lang]['v'] ?? 0) < $runVersion) {
                $missing[] = $lang;
            }
        }
        return $missing;
    }

    /* ------------------------------------------------------------------
     *  Alias SDSs left behind (owner, 2026-12-22)
     *
     *  "It should also apply to all aliases of the items that are
     *  impacted." A new version of a product publishes every alias group
     *  with it, but a group can get no sheet at all from that version: all
     *  its languages failed in the bulk worker, or a hand publish (the SDS
     *  page, SDS Update Required) failed or stopped in its alias loop. Its
     *  older sheet was then sent, zipped and downloaded for ever (the
     *  senders publish only a missing language). Now such a group (sheets
     *  from its current product, none since the product's current version
     *  was first published) brings its product to 'incomplete', whatever
     *  the new version was for, and completionItems() publishes it in every
     *  language at its next number. Only fresh products the planner may
     *  complete (every gate as for a missing language); a product held
     *  after a failed new version (rule or 2-year) is not brought by it; a
     *  group whose own publish failed in the last AGE_RETRY_HOURS hours
     *  waits (listed as held), so a failing group is tried once a day and
     *  never makes a new version every hour (nothing is written when it
     *  fails; its next number stays the same). A group with no sheet at all
     *  stays on demand, as before.
     * ----------------------------------------------------------------*/

    /**
     * Pure: the alias groups of one source its current version left behind:
     * groups with sheets from the source (aliasSheetData() 'times': only
     * published, not deleted sheets of the product the group resolves to
     * now, merged over every member) but none published at or after $since
     * (when the source's current version was first published). Groups
     * aliasRepublishPlan() names ($republish) are left out: they are
     * published again anyway ('source', 'new', 'code', 'number'). A group
     * with no sheet is left out (on demand, as before).
     *
     * @param array<int, array<string, array{v: int, last: string}>> $aliasSheets group (first member's id) => language => highest version, newest sheet time
     * @param array<int, string> $republish aliasRepublishPlan() of the same base
     * @return list<int> group ids
     */
    public static function aliasesBehind(array $aliasSheets, string $since, array $republish = []): array
    {
        $out = [];
        foreach ($aliasSheets as $id => $langs) {
            if ($langs === [] || isset($republish[(int) $id])) {
                continue;
            }
            $newest = '';
            foreach ($langs as $p) {
                $newest = max($newest, (string) $p['last']);
            }
            if ($newest < $since) {
                $out[] = (int) $id;
            }
        }
        return $out;
    }

    /**
     * Pure: aliasesBehind() groups split into 'due' (their printed codes)
     * and 'held': a group whose code failed in bulk publish in the last
     * AGE_RETRY_HOURS hours, in any language ($failures:
     * recentPublishFailures(); the worker records an alias item's failure
     * under the code its sheet prints), with the newest failure.
     *
     * @param list<int> $ids
     * @param array<int, string> $codes group id => printed code (aliasSheetData() 'codes')
     * @param array<string, array<string, array{failed_at: string, message: string}>> $failures
     * @return array{due: list<string>, held: list<array{code: string, failed_at: string, reason: string}>}
     */
    public static function aliasCatchUpSplit(array $ids, array $codes, array $failures): array
    {
        $out = ['due' => [], 'held' => []];
        foreach ($ids as $id) {
            $code    = (string) ($codes[(int) $id] ?? ('#' . (int) $id));
            $failure = self::ageRetryFailure($failures[strtoupper(trim($code))] ?? [], []);
            if ($failure === null) {
                $out['due'][] = $code;
            } else {
                $out['held'][] = ['code' => $code, 'failed_at' => (string) $failure['failed_at'], 'reason' => (string) $failure['message']];
            }
        }
        return $out;
    }

    /**
     * The printed codes of the alias groups one fresh source (an
     * 'incomplete' candidate) brings to completionItems() because its
     * current version left them behind (aliasesBehind()). $other: the
     * source is completed anyway (a missing base language, an alias stopped
     * part-way, aliasRepublishPlan()): every such group is published with
     * it, as before (completionItems() publishes each group with no sheet
     * since $since). Else these groups alone bring it ('catch_up_only'),
     * unless $sourceHeld (its new version failed in the last
     * AGE_RETRY_HOURS hours: listed under the rule or 2-year retry; its
     * next new version publishes every group), and without the groups whose
     * own publish failed in that time (aliasCatchUpSplit(), listed in
     * $ctx['held'] with the source). Failures are read once per planner
     * call, the first time a group is behind.
     *
     * @param array{failures: ?array, held: list<array>} $ctx
     * @param array{times: array, codes: array, republish: array} $aliasData aliasSheetData()
     * @param array<string, mixed> $entry the source's planner entry (its codes, for the held list)
     * @return list<string>
     */
    private static function aliasCatchUp(Database $db, array &$ctx, array $aliasData, string $base, string $since, bool $other, bool $sourceHeld, array $entry): array
    {
        $ids = self::aliasesBehind($aliasData['times'][$base] ?? [], $since, $aliasData['republish'][$base] ?? []);
        if ($ids === []) {
            return [];
        }
        $codes = $aliasData['codes'][$base] ?? [];
        if ($other) {
            return self::aliasCatchUpSplit($ids, $codes, [])['due'];
        }
        if ($sourceHeld) {
            return [];
        }
        $ctx['failures'] ??= self::recentPublishFailures($db, \SDS\Services\PublishClock::nowUtc(time() - self::AGE_RETRY_HOURS * 3600));
        $split = self::aliasCatchUpSplit($ids, $codes, $ctx['failures']);
        foreach ($split['held'] as $h) {
            $ctx['held'][] = $entry + $h;
        }
        return $split['due'];
    }

    /**
     * Pure: the alias catch-up of one bulk publish plan, for the Bulk SDS
     * Publish page and the run log. 'due': every alias group the run
     * publishes again because its product's current version left it behind
     * (the 'aliases_behind' of both planners' 'incomplete' entries), with
     * its product; 'held': those waiting after a failed publish
     * ('alias_catch_up_held'); 'phone_waiting': a blank company phone keeps
     * every completion back (buildWorkItems()).
     *
     * @return array{due: list<array{type: string, id: int, code: string, product: string}>,
     *               held: list<array{type: string, id: int, code: string, product: string, failed_at: ?string, reason: string}>,
     *               phone_waiting: bool}
     */
    public static function aliasCatchUpReport(array $fgPlan, array $resalePlan, ?string $companyPhoneError): array
    {
        $out = ['due' => [], 'held' => [], 'phone_waiting' => $companyPhoneError !== null];
        $who = static fn (array $e, string $type): array => [
            'type'    => $type,
            'id'      => (int) ($type === 'resale' ? ($e['rm_id'] ?? 0) : ($e['id'] ?? 0)),
            'product' => (string) ($type === 'resale' ? ($e['printed_code'] ?? $e['base_code'] ?? '') : ($e['product_code'] ?? '')),
        ];
        foreach (['fg' => $fgPlan, 'resale' => $resalePlan] as $type => $plan) {
            foreach ((array) ($plan['incomplete'] ?? []) as $e) {
                foreach ((array) ($e['aliases_behind'] ?? []) as $code) {
                    $out['due'][] = $who($e, $type) + ['code' => (string) $code];
                }
            }
            foreach ((array) ($plan['alias_catch_up_held'] ?? []) as $e) {
                $out['held'][] = $who($e, $type) + ['code' => (string) ($e['code'] ?? ''), 'failed_at' => $e['failed_at'] ?? null, 'reason' => (string) ($e['reason'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * Pure: the run log lines of an aliasCatchUpReport() ("CODE (product
     * PCODE)", at most RULE_LOG_LIST of a list, then "... and N more");
     * [] when nothing is behind.
     *
     * @return list<string>
     */
    public static function aliasCatchUpLogLines(array $report): array
    {
        $lines = [];
        $list  = static function (array $rows, bool $why) use (&$lines): void {
            foreach (array_slice($rows, 0, self::RULE_LOG_LIST) as $r) {
                $lines[] = '  ' . $r['code'] . ' (product ' . $r['product'] . ')' . ($why ? ': ' . $r['reason'] : '');
            }
            if (count($rows) > self::RULE_LOG_LIST) {
                $lines[] = '  ... and ' . (count($rows) - self::RULE_LOG_LIST) . ' more';
            }
        };
        if ($report['due'] !== []) {
            $lines[] = "Alias SDSs behind their product's current version: " . count($report['due'])
                . (!empty($report['phone_waiting']) ? ' (waiting for the company emergency phone)' : ' (published again at their next number, every language)');
            $list($report['due'], false);
        }
        if ($report['held'] !== []) {
            $lines[] = "Alias SDSs behind their product's current version, held after a failed publish (retried " . self::AGE_RETRY_HOURS
                . ' hours after the failure): ' . count($report['held']);
            $list($report['held'], true);
        }
        return $lines;
    }

    /** aliasCatchUpBlock() for a finished good the planner may not complete. */
    public const ALIAS_CATCH_UP_BLOCK_FG = 'a raw material in its formula is not reviewed, or a finished good in its formula has no published SDS';

    /** aliasCatchUpBlock() for a resale raw material the resale rules block. */
    public const ALIAS_CATCH_UP_BLOCK_RESALE = 'a raw material is not reviewed, or it has no composition';

    /**
     * Why bulk publish cannot catch up the alias groups a hand publish of
     * one source did not write (aliasesBehind(), aliasesIncomplete()); null
     * when it may (owner, 2026-12-22). The SDS page and SDS Update Required
     * have no review gate, so they can publish a product the planner never
     * completes: a finished good that is inactive or has no current formula,
     * one the upstream mode blocks (Rule 1, as SDSAutoSendService::
     * bulkHoldReasonFor() holds its sends), or a fresh one whose
     * finished-good component is neither published nor publishable (Rule 3:
     * 'components_waiting'); a resale raw material the resale rules block or
     * that is no candidate (computeEligibleResaleItems() 'cleared'). Runs the
     * planner in those modes: call it only when an alias group was not written.
     * $cache keeps each list for the request (SDS Update Required asks once
     * per product; publishing those published products changes neither list).
     *
     * @param array{fg:?int, rm:?int} $source
     * @param array{fg?: array<int,true>, resale?: array<int,true>}|null $cache
     */
    public static function aliasCatchUpBlock(Database $db, array $source, ?array &$cache = null): ?string
    {
        $cache ??= [];
        if (!empty($source['rm'])) {
            $cache['resale'] ??= array_flip(array_map('intval', self::computeEligibleResaleItems($db, true)['cleared'] ?? []));
            return isset($cache['resale'][(int) $source['rm']]) ? null : self::ALIAS_CATCH_UP_BLOCK_RESALE;
        }
        $fgId = (int) ($source['fg'] ?? 0);
        if ($db->fetch(
            'SELECT fg.id FROM finished_goods fg
              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.id = ? AND fg.is_active = 1 LIMIT 1',
            [$fgId]
        ) === null) {
            return 'it is inactive or has no current formula';
        }
        if (!isset($cache['fg'])) {
            $plan = self::computeEligibleFinishedGoods($db, true);
            $ids  = [];   // kept only once the planner has run (an error leaves the cache unset)
            foreach (array_merge($plan['blocked'], $plan['components_waiting'] ?? []) as $b) {
                $ids[(int) $b['id']] = true;
            }
            $cache['fg'] = $ids;
        }
        return isset($cache['fg'][$fgId]) ? self::ALIAS_CATCH_UP_BLOCK_FG : null;
    }

    /**
     * Per alias base code (aliases.internal_code_base):
     *  'times': the alias groups bulk publish uses (deduplicateAliasesByBaseCode,
     *    in buildWorkItems' order, keyed by the first member by code), each
     *    with, per language, the highest version and newest sheet time over
     *    all its members (mergeAliasSheetTimes()). Deleted sheets do not
     *    count (owner, 2026-12-15): a deleted alias sheet of the run is
     *    missing and is published again.
     *  'codes': the same groups' printed codes (the code their sheet prints,
     *    dedupeRows(); 2026-12-22, for aliasCatchUp() and its run log lines).
     *  'republish': the alias groups to publish again although the run gave
     *    them nothing to complete (aliasRepublishPlan(): a group of its own
     *    since 2026-12-17 with no sheet yet, sheets that print another code,
     *    a newest sheet with a lower number than an older one or the same as
     *    another member's, or a newest sheet from another product).
     * Only sheets published from the product the base resolves to now
     * (AliasResolver::sourcesForBases(), AliasPublisher::fromSource()) are
     * the group's: the CMS sync can re-point an alias to another product, and
     * the old product's sheets keep the alias id (reviewer, 2026-12-17). A
     * base that resolves to nothing is left out of 'republish' (bulk publish
     * cannot publish it; its shipments go to SDSs Not Sent with the reason).
     * Two scans of the alias sheets (by the finished good and the raw
     * material indexes), the sources in two queries, and one read of the
     * newest sheet's file name and version per alias group.
     *
     * @return array{times: array<string, array<int, array<string, array{v: int, last: string}>>>, codes: array<string, array<int, string>>, republish: array<string, array<int, string>>}
     */
    private static function aliasSheetData(Database $db): array
    {
        $groups  = [];
        $srcOf   = [];   // alias id => the source its base resolves to (null: nothing)
        $sources = \SDS\Services\AliasResolver::sourcesForBases($db);
        foreach ($db->fetchAll("SELECT id, customer_code, description, internal_code_base FROM aliases ORDER BY customer_code") as $a) {
            $groups[(string) $a['internal_code_base']][] = $a;
            $srcOf[(int) $a['id']] = $sources[\SDS\Services\AliasResolver::sourceKey((string) $a['internal_code_base'])] ?? null;
        }

        $byAlias   = [];
        $newest    = [];
        $highest   = [];   // alias id => highest published, not deleted version (any language), current product
        $newestAny = [];   // alias id => newest published, not deleted sheet id, any product
        $otherHigh = [];   // alias id => highest published, not deleted version from ANOTHER product (a re-pointed alias)
        foreach ([
            "SELECT alias_id, language, finished_good_id, NULL AS raw_material_id, MAX(version) AS v, MAX(published_at) AS last, MAX(id) AS newest_id
               FROM sds_versions
              WHERE finished_good_id IS NOT NULL AND alias_id IS NOT NULL AND status = 'published' AND is_deleted = 0
              GROUP BY finished_good_id, alias_id, language",
            "SELECT alias_id, language, NULL AS finished_good_id, raw_material_id, MAX(version) AS v, MAX(published_at) AS last, MAX(id) AS newest_id
               FROM sds_versions
              WHERE raw_material_id IS NOT NULL AND finished_good_id IS NULL AND alias_id IS NOT NULL AND status = 'published' AND is_deleted = 0
              GROUP BY raw_material_id, alias_id, language",
        ] as $sql) {
            foreach ($db->fetchAll($sql) as $r) {
                $aid = (int) $r['alias_id'];
                $newestAny[$aid] = max($newestAny[$aid] ?? 0, (int) $r['newest_id']);
                if (!\SDS\Services\AliasPublisher::fromSource($r, $srcOf[$aid] ?? null)) {
                    $otherHigh[$aid] = max($otherHigh[$aid] ?? 0, (int) $r['v']);
                    continue;   // published from another product than the alias's now
                }
                $newest[$aid]  = max($newest[$aid] ?? 0, (int) $r['newest_id']);
                $highest[$aid] = max($highest[$aid] ?? 0, (int) $r['v']);
                if ($r['last'] !== null) {
                    $lang = (string) $r['language'];
                    $byAlias[$aid][$lang] = isset($byAlias[$aid][$lang])
                        ? ['v' => max($byAlias[$aid][$lang]['v'], (int) $r['v']), 'last' => max($byAlias[$aid][$lang]['last'], (string) $r['last'])]
                        : ['v' => (int) $r['v'], 'last' => (string) $r['last']];
                }
            }
        }

        $out   = [];
        $codes = [];
        foreach ($groups as $base => $rows) {
            foreach (self::deduplicateAliasesByBaseCode($rows) as $rep) {
                $out[$base][(int) $rep['id']]   = self::mergeAliasSheetTimes($rep['member_ids'], $byAlias);
                $codes[$base][(int) $rep['id']] = (string) $rep['customer_code'];
            }
        }
        $resolvable = array_filter($groups, static fn(array $rows): bool => isset($srcOf[(int) $rows[0]['id']]));
        return ['times' => $out, 'codes' => $codes, 'republish' => self::aliasRepublishByBase($db, $resolvable, $newest, $highest, $newestAny, $otherHigh)];
    }

    /**
     * Pure: an alias group's sheets per language over ALL its members (the
     * highest version and the newest sheet time of any member), so a group
     * whose sheets sit under several alias ids is judged by its newest sheet
     * (aliasMissingLanguages()), as the worker's superseded check
     * (AliasPublisher::groupPublishedVersion()) and the senders
     * (AliasPublisher::latestPerLanguage()) judge it (2026-12-17).
     *
     * @param list<int> $memberIds
     * @param array<int, array<string, array{v: int, last: string}>> $byAlias alias id => language => highest version, newest sheet time
     * @return array<string, array{v: int, last: string}>
     */
    public static function mergeAliasSheetTimes(array $memberIds, array $byAlias): array
    {
        $out = [];
        foreach ($memberIds as $id) {
            foreach ($byAlias[(int) $id] ?? [] as $lang => $p) {
                $out[$lang] = isset($out[$lang])
                    ? ['v' => max($out[$lang]['v'], (int) $p['v']), 'last' => max($out[$lang]['last'], (string) $p['last'])]
                    : ['v' => (int) $p['v'], 'last' => (string) $p['last']];
            }
        }
        return $out;
    }

    /**
     * Every alias group the next run publishes again when its product can be
     * published (aliasRepublishPlan(), all internal bases that resolve to a
     * product): scripts/alias-sheets-to-republish.php lists them.
     *
     * @return array<string, array<int, string>> base => first member's alias id => 'source' | 'new' | 'code' | 'number'
     */
    public static function aliasRepublishAll(Database $db): array
    {
        return self::aliasSheetData($db)['republish'];
    }

    /**
     * aliasRepublishPlan() for every internal base in $groups (alias rows per
     * internal_code_base, in customer_code order), with the newest sheet id
     * and the highest version per alias ($newest, $highest: sheets of the
     * product the base resolves to now) and the newest sheet id from any
     * product ($newestAny). Reads the file name and version of the newest
     * sheet of each alias group (by primary key, 1,000 at a time).
     *
     * @param array<string, list<array<string,mixed>>> $groups
     * @param array<int,int> $newest    alias id => newest published, not deleted sheet id (current product)
     * @param array<int,int> $highest   alias id => highest published, not deleted version (current product)
     * @param array<int,int> $newestAny alias id => newest published, not deleted sheet id (any product)
     * @param array<int,int> $otherHigh alias id => highest published, not deleted version from another product
     * @return array<string, array<int, string>> base => first member's alias id => 'source' | 'new' | 'code' | 'number'
     */
    private static function aliasRepublishByBase(Database $db, array $groups, array $newest, array $highest, array $newestAny, array $otherHigh): array
    {
        $want = [];
        foreach ($groups as $rows) {
            foreach (self::aliasGroupNewest($rows, $newest) as $id) {
                $want[$id] = true;
            }
        }
        $paths    = [];
        $versions = [];
        foreach (array_chunk(array_keys($want), 1000) as $chunk) {
            foreach ($db->fetchAll(
                'SELECT id, pdf_path, version FROM sds_versions WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')',
                $chunk
            ) as $r) {
                $paths[(int) $r['id']]    = (string) ($r['pdf_path'] ?? '');
                $versions[(int) $r['id']] = (int) $r['version'];
            }
        }
        $out = [];
        foreach ($groups as $base => $rows) {
            $plan = self::aliasRepublishPlan($rows, $newest, $paths, $versions, $highest, $newestAny, $otherHigh);
            if ($plan !== []) {
                $out[$base] = $plan;
            }
        }
        return $out;
    }

    /**
     * aliasRepublishPlan() for the aliases of one internal base (completionItems()),
     * whose sheets come from $source now (the finished good or resale raw material being completed).
     *
     * @param array{fg:?int, rm:?int} $source
     * @return array<int, string> first member's alias id => 'source' | 'new' | 'code' | 'number'
     */
    private static function aliasRepublishFor(Database $db, string $base, array $source): array
    {
        $rows = $db->fetchAll(
            "SELECT id, customer_code, description, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code",
            [$base]
        );
        if ($rows === []) {
            return [];
        }
        $ids       = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $newest    = [];
        $highest   = [];
        $newestAny = [];
        $otherHigh = [];
        [$srcSql, $srcArgs] = \SDS\Services\AliasPublisher::sourceSql($source);
        foreach ($db->fetchAll(
            // ov: the highest number from another product. THEN NULL ELSE, not NOT (...):
            // a resale row's finished_good_id IS NULL would make NOT (...) NULL.
            "SELECT alias_id, MAX(CASE WHEN {$srcSql} THEN id END) AS newest_id, MAX(CASE WHEN {$srcSql} THEN version END) AS v, MAX(id) AS any_id,
                    MAX(CASE WHEN {$srcSql} THEN NULL ELSE version END) AS ov
               FROM sds_versions
              WHERE alias_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND status = 'published' AND is_deleted = 0
              GROUP BY alias_id",
            array_merge($srcArgs, $srcArgs, $srcArgs, $ids)
        ) as $r) {
            $newestAny[(int) $r['alias_id']] = (int) $r['any_id'];
            if ($r['ov'] !== null) {
                $otherHigh[(int) $r['alias_id']] = (int) $r['ov'];
            }
            if ($r['newest_id'] !== null) {
                $newest[(int) $r['alias_id']]  = (int) $r['newest_id'];
                $highest[(int) $r['alias_id']] = (int) $r['v'];
            }
        }
        $want     = self::aliasGroupNewest($rows, $newest);
        $paths    = [];
        $versions = [];
        if ($want !== []) {
            foreach ($db->fetchAll('SELECT id, pdf_path, version FROM sds_versions WHERE id IN (' . implode(',', array_fill(0, count($want), '?')) . ')', $want) as $r) {
                $paths[(int) $r['id']]    = (string) ($r['pdf_path'] ?? '');
                $versions[(int) $r['id']] = (int) $r['version'];
            }
        }
        return self::aliasRepublishPlan($rows, $newest, $paths, $versions, $highest, $newestAny, $otherHigh);
    }

    /**
     * Pure: the newest sheet id of each alias group among $rows (the aliases
     * of one internal base; groups as AliasPublisher::dedupeRows()).
     *
     * @param array<int,int> $newest alias id => newest sheet id
     * @return list<int>
     */
    private static function aliasGroupNewest(array $rows, array $newest): array
    {
        $byGroup = [];
        foreach ($rows as $r) {
            $key = mb_strtoupper(\SDS\Services\PackExtensions::strip((string) $r['customer_code']));
            $id  = $newest[(int) $r['id']] ?? 0;
            if ($id > 0) {
                $byGroup[$key] = max($byGroup[$key] ?? 0, $id);
            }
        }
        return array_values($byGroup);
    }

    /**
     * Pure (owner, 2026-12-17): the alias groups of one internal base that a
     * run of a source with nothing else to do publishes again, keyed by the
     * group's first member by code (deduplicateAliasesByBaseCode(), the
     * key completionItems() looks up; the sheet is written under
     * AliasPublisher::nextWrite()'s member, at the group's next number):
     *  'new'  the group has no sheet yet, but an alias of the same product
     *         whose code has the same part before the first hyphen has one:
     *         until 2026-12-17 they shared that sheet (UV49-9800-* shared the
     *         UV49 sheet of UV49-8500-*), or the pack extension list changed;
     *  'code' the group's newest sheet is stored under another code than the
     *         group prints now (AliasPublisher::fileStemPrintsOtherCode():
     *         UV49_v3.pdf for UV49-8500, R1055-84_v2.pdf for R1055), so it
     *         prints that code. A file name in another form says nothing.
     *  'number' the group's newest sheet has a lower version than another of
     *         its sheets, or another member holds a sheet with the same
     *         number or higher (AliasPublisher::newestIsNumberedLower()):
     *         sheets numbered per alias before 2026-12-17 (a newest v1 under
     *         Y1711UV-3G next to an older v3 under Y1711UV-50, or next to an
     *         older v1 of the previous product version under Y1711UV-50), or
     *         two groups a pack extension list change merged whose newer
     *         sheets carry the lower number. The senders send the newest
     *         sheet per language, so a customer would get a lower number than
     *         before, and a language missing or deleted under the newest
     *         sheet's member (a run that stopped part-way, Admin > SDS
     *         Versions) is sent the other member's older sheet. Published
     *         again at the group's next number in every language, that sheet
     *         is then the newest and the highest, held by one member (no loop).
     *         Sheets of a product the alias pointed at before count here as
     *         another member's ($otherHigh): a pack size the CMS re-pointed
     *         into this group may hold v5 of its old product next to the
     *         group's v2, and the worker skips a completion at v2 (its check,
     *         groupPublishedVersion(), counts every product), so the group is
     *         published again above them, once (reviewer, 2026-12-17).
     *  'source' the group's newest sheet was published from another product
     *         than the one its alias code points at now ($newestAny above
     *         $newest: the CMS re-pointed the alias; reviewer, 2026-12-17).
     *         Those sheets are never sent; the group is published again
     *         from its product, at the group's next number (above them).
     * An alias group that never had a sheet and shares nothing is left to
     * on-demand publishing, as before (one whose sheets are all older than
     * its product's current version: aliasesBehind(), 2026-12-22). Deleted
     * sheets do not count.
     *
     * @param list<array{id:int|string, customer_code:string}> $rows aliases of ONE internal base, customer_code order
     * @param array<int,int>    $newest    alias id => newest published, not deleted sheet id (of the product the base resolves to)
     * @param array<int,string> $paths     sheet id => pdf_path
     * @param array<int,int>    $versions  sheet id => version (of the $newest sheets)
     * @param array<int,int>    $highest   alias id => highest published, not deleted version (of that product)
     * @param array<int,int>    $newestAny alias id => newest published, not deleted sheet id of any product ([]: not checked)
     * @param array<int,int>    $otherHigh alias id => highest published, not deleted version from another product ([]: none)
     * @return array<int, string> first member's alias id => 'source' | 'new' | 'code' | 'number'
     */
    public static function aliasRepublishPlan(array $rows, array $newest, array $paths, array $versions, array $highest, array $newestAny = [], array $otherHigh = []): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $code = (string) $r['customer_code'];
            $key  = mb_strtoupper(\SDS\Services\PackExtensions::strip($code));
            $id   = (int) $r['id'];
            $groups[$key] ??= ['rep' => $id, 'printed' => \SDS\Services\PackExtensions::strip($code),
                               'stem' => mb_strtoupper(trim(strip_pack_extension(trim($code)))), 'newest' => 0, 'any' => 0, 'owner' => 0, 'members' => [], 'other' => 0];
            if (($newest[$id] ?? 0) > $groups[$key]['newest']) {
                $groups[$key]['newest'] = $newest[$id];
                $groups[$key]['owner']  = $id;
            }
            $groups[$key]['any']          = max($groups[$key]['any'], $newestAny[$id] ?? 0);
            $groups[$key]['members'][$id] = $highest[$id] ?? 0;
            $groups[$key]['other']        = max($groups[$key]['other'], $otherHigh[$id] ?? 0);
        }
        $stemHasSheet = [];
        foreach ($groups as $g) {
            if ($g['newest'] > 0 || $g['any'] > 0) {
                $stemHasSheet[$g['stem']] = true;
            }
        }
        $plan = [];
        foreach ($groups as $g) {
            if ($g['any'] > $g['newest']) {
                $plan[$g['rep']] = 'source';   // its newest sheet is another product's (a re-pointed alias)
                continue;
            }
            if ($g['newest'] === 0) {
                if (isset($stemHasSheet[$g['stem']])) {
                    $plan[$g['rep']] = 'new';
                }
                continue;
            }
            if (\SDS\Services\AliasPublisher::fileStemPrintsOtherCode($paths[$g['newest']] ?? '', $g['printed'])) {
                $plan[$g['rep']] = 'code';
            } elseif (isset($versions[$g['newest']]) && \SDS\Services\AliasPublisher::numberedLower($versions[$g['newest']], $g['owner'],
                $g['other'] > 0 ? $g['members'] + [\SDS\Services\AliasPublisher::OTHER_SOURCE => $g['other']] : $g['members'])) {
                // numbered below an older sheet, level with another member's, or at or below another product's (AliasPublisher::newestIsNumberedLower())
                $plan[$g['rep']] = 'number';
            }
        }
        return $plan;
    }

    /**
     * GET /admin/bulk-publish — Show the bulk publish page.
     */
    public function page(): void
    {
        if (!can_read('bulk_publish')) {
            http_response_code(403);
            include dirname(__DIR__) . '/Views/errors/403.php';
            exit;
        }
        session_release();   // 2026-12-14: the planner runs here; other tabs need not wait

        $db = Database::getInstance();

        // Compute eligible FGs with full recursion through FG sub-components.
        // Rule 1: every upstream raw material (through any depth of FG nesting)
        //         must have been reviewed by a user OR covered by an active CAS
        //         determination on one of its constituents.
        // Rule 2: the FG's most recent non-alias published SDS must be older
        //         than the newest upstream change (formula, raw material,
        //         constituent, or CAS determination) — otherwise skipped,
        //         unless the current SDS is 2+ years old and the product
        //         shipped in the last 3 years (2-year republish, 'age_due').
        $eligibility = self::computeEligibleFinishedGoods($db);
        $eligibleFgs = $eligibility['eligible'];
        $blockedFgs  = $eligibility['blocked'];

        // Count alias groups (one per alias code without its pack size,
        // aliases.customer_code_base) across eligible FGs only.
        $aliasCount = 0;
        if (!empty($eligibleFgs)) {
            $eligibleIds = array_column($eligibleFgs, 'id');
            $placeholders = implode(',', array_fill(0, count($eligibleIds), '?'));
            $cb = \SDS\Services\PackExtensions::baseColumnSql($db, 'a');   // customer_code before migration 074
            $aliasStats = $db->fetch(
                "SELECT COALESCE(SUM(sub.alias_cnt), 0) AS alias_count
                 FROM (
                     SELECT fg.id,
                            COUNT(DISTINCT {$cb}) AS alias_cnt
                     FROM aliases a
                     INNER JOIN finished_goods fg ON fg.product_code = a.internal_code_base
                     WHERE fg.id IN ({$placeholders})
                     GROUP BY fg.id
                 ) sub",
                $eligibleIds
            );
            $aliasCount = (int) ($aliasStats['alias_count'] ?? 0);
        }

        // Resale items — purchased raw materials sold as-is under an
        // alias (the alias's internal_code_base points at an RM, not an
        // FG with a formula). Same review-ready rule as FGs: the RM
        // must be reviewed.
        $resaleEligibility = self::computeEligibleResaleItems($db);
        $eligibleResale    = $resaleEligibility['eligible'];
        $blockedResale     = $resaleEligibility['blocked'];

        $resaleAliasCount = 0;
        $eligibleResaleBases = array_values(array_unique(array_column(array_filter(
            $eligibleResale,
            static fn(array $r): bool => !empty($r['alias_representative'])
        ), 'base_code')));
        if (!empty($eligibleResaleBases)) {
            $placeholders = implode(',', array_fill(0, count($eligibleResaleBases), '?'));
            $cb = \SDS\Services\PackExtensions::baseColumnSql($db);
            $resaleAliasStats = $db->fetch(
                "SELECT COUNT(DISTINCT internal_code_base, {$cb}) AS cnt
                 FROM aliases
                 WHERE internal_code_base IN ({$placeholders})",
                $eligibleResaleBases
            );
            $resaleAliasCount = (int) ($resaleAliasStats['cnt'] ?? 0);
        }

        $languages = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        // A blank company phone blocks completing missing languages too (buildWorkItems).
        $companyPhoneError = \SDS\Services\SDSReadinessService::companyEmergencyPhoneErrorFromDb($db);

        // Private label items (active + auto_republish) the worker will
        // regenerate for the eligible FGs — one PDF per item per language.
        // With a blank company phone a product due only for the 2-year
        // republish emits nothing, its private labels included (buildWorkItems).
        $plItemCount = 0;
        // The same for a product a global hazard rule brings (migration 078).
        $plFgIds     = array_column(array_filter(
            $eligibleFgs,
            static fn (array $fg): bool => $companyPhoneError === null || empty($fg['age_due']) && empty($fg['hazard_rules']) && empty($fg['wording'])
        ), 'id');
        if (!empty($plFgIds)) {
            $placeholders = implode(',', array_fill(0, count($plFgIds), '?'));
            $plStats = $db->fetch(
                "SELECT COUNT(*) AS cnt
                 FROM private_label_items
                 WHERE finished_good_id IN ({$placeholders}) AND is_active = 1 AND auto_republish = 1",
                $plFgIds
            );
            $plItemCount = (int) ($plStats['cnt'] ?? 0);
        }
        // Private label documents made from a raw material (migration 077):
        // their own planner, one document per item; a blank company phone
        // does not hold them (they print the manufacturer's number).
        $rmPlPlan     = self::computeRawMaterialPrivateLabels($db);
        $plItemCount += count($rmPlPlan['eligible']);

        $incompleteCount   = $companyPhoneError !== null ? 0
            : count($eligibility['incomplete'] ?? []) + count($resaleEligibility['incomplete'] ?? []);

        // 2-year republish (owner, 2026-12-15): what is due, and what is over
        // the age but not republished, with why. The hourly run only publishes
        // with "Auto-run Bulk SDS Publish after every CMS sync" ticked.
        $ageMonths = self::maxSheetAgeMonths($db);
        $age       = self::ageReport($eligibility, $resaleEligibility, $companyPhoneError, $rmPlPlan);
        // Global hazard rules (migration 078): what a rule change brings, holds or defers.
        $hazardRules = self::hazardRuleReport($eligibility, $companyPhoneError);
        // Alias SDSs left behind by their product's current version (2026-12-22): aliasCatchUpReport().
        $aliasCatchUp = self::aliasCatchUpReport($eligibility, $resaleEligibility, $companyPhoneError);
        // SDS Wording (080): products sent for republishing on that page.
        $wordingChanges = self::wordingReport($eligibility, $resaleEligibility, $rmPlPlan, $companyPhoneError);
        $autoRow   = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.auto_bulk_publish'");
        $cmsRow    = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.enabled'");

        view('admin/bulk-publish', [
            'pageTitle'           => 'Bulk SDS Publish',
            'companyPhoneError'   => $companyPhoneError,
            'fgCount'             => count($eligibleFgs),
            'blockedCount'        => count($blockedFgs),
            'aliasCount'          => $aliasCount,
            'plItemCount'         => $plItemCount,
            'rmPlCount'           => count($rmPlPlan['eligible']),
            'rmPlBlockedCount'    => count($rmPlPlan['blocked']),
            'rmPlBlocked'         => array_slice($rmPlPlan['blocked'], 0, 200),
            'resaleCount'         => count($eligibleResale),
            'resaleBlockedCount'  => count($blockedResale),
            'resaleBlocked'       => array_slice($blockedResale, 0, 200),
            'resaleAliasCount'    => $resaleAliasCount,
            'langCount'           => count($languages),
            'languages'           => $languages,
            'publishOrder'        => self::publishLanguageOrder($languages),
            'incompleteCount'     => $incompleteCount,
            'ageMonths'           => $ageMonths,
            'agePeriod'           => self::agePeriodLabel($ageMonths),
            'age'                 => $age,
            'hazardRules'         => $hazardRules,
            'hazardRuleCount'     => count($hazardRules['due']),
            'hazardRuleList'      => array_slice($hazardRules['due'], 0, 200),
            'hazardRulesAvailable' => \SDS\Services\GlobalHazardRuleStore::available($db),
            'ruleCap'             => self::maxRuleRepublishPerRun($db),
            'aliasCatchUp'        => $aliasCatchUp,
            'wordingChanges'      => $wordingChanges,
            'autoBulkPublish'     => $autoRow === null || (string) $autoRow['value'] !== '0',
            'cmsSyncEnabled'      => $cmsRow === null || (string) $cmsRow['value'] !== '0',   // as cron/cms-sync.php reads it
        ]);
    }

    /**
     * Compute the set of finished goods that bulk-publish should process.
     *
     * Walks the formula tree recursively through FG sub-components so that
     * nested intermediates are checked, not just top-level raw materials.
     * A finished good is eligible only when:
     *
     *   1. EVERY raw material in the transitive closure of its formula tree
     *      is user-reviewed. An RM counts as reviewed if either:
     *        (a) it has an audit_log entry with a real user_id, OR
     *        (b) an active competent_person_determinations row exists for
     *            any of its constituent CAS numbers.
     *   2. The FG's latest non-alias published SDS is older than the most
     *      recent upstream change (formula created_at, raw material
     *      updated_at, constituent updated_at, or active CPD updated_at)
     *      —  plus finished_goods.updated_at for product-level edits (SDS text,
     *      hazard override, printed columns; audit #58)
     *      — OR the FG has no published SDS yet.
     *
     * All data is batch-loaded up front; recursion runs in memory with
     * cycle detection and per-formula memoization.
     *
     * 'incomplete' lists FGs that pass both rules' gates and are fresh, but
     * whose current version is missing languages (missingLanguages()); the
     * run publishes just those languages at that version.
     *
     * Alias SDSs left behind (owner, 2026-12-22; not in upstream mode): a
     * fresh FG with an alias group that has sheets of it but none from its
     * current version (aliasesBehind()) is 'incomplete' too; its entry names
     * those groups ('aliases_behind', printed codes) and, when nothing else
     * made it incomplete, carries 'catch_up_only' (completionItems() then
     * publishes just those groups). Not for an FG held after a failed new
     * version; a group whose own publish failed in the last AGE_RETRY_HOURS
     * hours waits ('alias_catch_up_held', aliasCatchUp()).
     *
     * 2-year republish (owner, 2026-12-15; not in upstream mode): a fresh FG
     * whose current version was first published on or before ageCutoff(),
     * shipped in the last AGE_SHIPPED_YEARS years and not failed in the last
     * AGE_RETRY_HOURS hours, is 'eligible' with 'age_due' => true,
     * 'first_published_at' and 'current_version'. 'age' (only while the
     * period is not 0) reports it: due, blocked (over the age, Rule 1 or 3,
     * with the reason), retry (failed recently), unshipped (count) and frozen
     * private-label documents (ageReport()).
     *
     * Global hazard rules (2026-12-22, migration 078; not in upstream mode): a
     * fresh FG whose current version carries another rule outcome than the
     * active rules give it now (GlobalHazardRuleStaleness::decide()) is
     * 'eligible' with 'hazard_rules' => the change, 'first_published_at' and
     * 'current_version', after the other eligible FGs, at most
     * maxRuleRepublishPerRun() per run; one whose new version failed in the
     * last AGE_RETRY_HOURS hours is held. 'hazard_rules' (only when there was
     * something to check) reports halted, unchecked, unreadable, retry,
     * deferred and cap (hazardRuleReport()).
     *
     * $withUpstreamRms (TSCA Review, 2026-10-21) adds 'upstream_rms': for
     * every candidate finished good, the raw material ids whose data its
     * sheet carries — Rule 1's set plus raw-material lines the walker
     * re-routes into a finished good (Section 15 still reads those lines as
     * raw materials). That mode skips the missing-language / alias-sheet
     * work, so its 'incomplete' is empty; it adds 'components_waiting'
     * (2026-12-22, aliasCatchUpBlock()): the fresh finished goods the full
     * mode would not complete because a finished-good component is neither
     * published nor eligible (Rule 3 on 'incomplete'). $reviewedRms: the
     * loadReviewedRmIds() set when the caller already has it.
     *
     * @return array{eligible:   array<int,array{id:int,product_code:string,age_due?:bool}>,
     *               blocked:    array<int,array{id:int,product_code:string}>,
     *               incomplete: array<int,array{id:int,product_code:string,version:int,missing:string[],aliases_behind?:string[],catch_up_only?:bool}>,
     *               upstream_rms?: array<int,int[]>,
     *               components_waiting?: list<array{id:int,product_code:string}>,
     *               age?: array{cutoff:string, due:array, blocked:array, retry:array, unshipped:int, frozen:array},
     *               hazard_rules?: array{halted:?string, unchecked:int, unreadable:int, retry:array, deferred:int, cap:int},
     *               alias_catch_up_held?: list<array{id:int,product_code:string,code:string,failed_at:string,reason:string}>}
     */
    public static function computeEligibleFinishedGoods(Database $db, bool $withUpstreamRms = false, ?array $reviewedRms = null): array
    {
        // All active FGs with a current formula — the candidate set. The
        // description and hazard override columns are what the global hazard
        // rules are replayed on (GlobalHazardRuleStaleness::decide()).
        $fgs = $db->fetchAll(
            "SELECT fg.id, fg.product_code, fg.updated_at AS fg_updated_at, f.id AS formula_id, f.created_at,
                    fg.description, fg.hazard_override_mode, fg.hazard_override_json
             FROM finished_goods fg
             INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
             WHERE fg.is_active = 1
             ORDER BY fg.product_code ASC"
        );

        if (empty($fgs)) {
            return ['eligible' => [], 'blocked' => []] + ($withUpstreamRms ? ['upstream_rms' => [], 'components_waiting' => []] : []);
        }

        // ── Batch-load every table needed for the recursion & rule checks ──

        // formula_id → list of lines (raw_material_id OR finished_good_component_id)
        $linesByFormula = [];
        foreach ($db->fetchAll(
            "SELECT formula_id, raw_material_id, finished_good_component_id FROM formula_lines"
        ) as $r) {
            $linesByFormula[(int) $r['formula_id']][] = [
                'rm' => $r['raw_material_id'] !== null ? (int) $r['raw_material_id'] : null,
                'fg' => $r['finished_good_component_id'] !== null ? (int) $r['finished_good_component_id'] : null,
            ];
        }

        // finished_good_id → current formula_id (for recursion into sub-components)
        $fgToFormulaId       = [];
        $formulaCreatedAt    = [];
        foreach ($db->fetchAll("SELECT id, finished_good_id, created_at FROM formulas WHERE is_current = 1") as $r) {
            $fgToFormulaId[(int) $r['finished_good_id']] = (int) $r['id'];
            $formulaCreatedAt[(int) $r['id']]            = $r['created_at'];
        }

        // Reviewed RM ids (Rule 1) — shared with the per-FG SDS Review page
        // so both views agree on what "reviewed" means.
        $reviewedRms ??= \SDS\Services\SDSReadinessService::loadReviewedRmIds($db);

        // Per-RM max upstream timestamp = MAX(rm.updated_at, constituents.updated_at, CPDs.updated_at)
        $rmMaxUpstream = [];
        foreach ($db->fetchAll("SELECT id, updated_at FROM raw_materials") as $r) {
            $rmMaxUpstream[(int) $r['id']] = $r['updated_at'];
        }
        foreach ($db->fetchAll(
            "SELECT raw_material_id, MAX(updated_at) AS max_upd
             FROM raw_material_constituents GROUP BY raw_material_id"
        ) as $r) {
            $rmId = (int) $r['raw_material_id'];
            if (!isset($rmMaxUpstream[$rmId]) || $r['max_upd'] > $rmMaxUpstream[$rmId]) {
                $rmMaxUpstream[$rmId] = $r['max_upd'];
            }
        }
        $cpdByCas = [];
        foreach ($db->fetchAll(
            "SELECT cas_number, MAX(updated_at) AS max_upd
             FROM competent_person_determinations WHERE is_active = 1
             GROUP BY cas_number"
        ) as $r) {
            $cpdByCas[$r['cas_number']] = $r['max_upd'];
        }
        if (!empty($cpdByCas)) {
            foreach ($db->fetchAll("SELECT raw_material_id, cas_number FROM raw_material_constituents") as $r) {
                $cpdTs = $cpdByCas[$r['cas_number']] ?? null;
                if ($cpdTs === null) {
                    continue;
                }
                $rmId = (int) $r['raw_material_id'];
                if (!isset($rmMaxUpstream[$rmId]) || $cpdTs > $rmMaxUpstream[$rmId]) {
                    $rmMaxUpstream[$rmId] = $cpdTs;
                }
            }
        }

        // Last published SDS timestamp per FG (non-alias, published, not
        // deleted), and per language the highest version (not deleted /
        // including retired rows) for the missing-language check (2026-10-19).
        $lastPublishedByFg = [];
        $versionsByFg      = [];
        foreach ($db->fetchAll(
            "SELECT finished_good_id, language,
                    MAX(CASE WHEN is_deleted = 0 THEN published_at END) AS last,
                    MAX(published_at)                                   AS last_any,
                    MAX(CASE WHEN is_deleted = 0 THEN version END)      AS live_ver,
                    MAX(version)                                        AS any_ver
             FROM sds_versions
             WHERE status = 'published' AND alias_id IS NULL AND finished_good_id IS NOT NULL
             GROUP BY finished_good_id, language"
        ) as $r) {
            $fgId = (int) $r['finished_good_id'];
            if ($r['last'] !== null && (!isset($lastPublishedByFg[$fgId]) || $r['last'] > $lastPublishedByFg[$fgId])) {
                $lastPublishedByFg[$fgId] = $r['last'];
            }
            $versionsByFg[$fgId][(string) $r['language']] = [
                'live' => $r['live_ver'] !== null ? (int) $r['live_ver'] : null,
                'any'  => $r['any_ver'] !== null ? (int) $r['any_ver'] : null,
                'last' => $r['last'],
                'last_any' => $r['last_any'],
            ];
        }
        $languages  = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        $aliasData  = $withUpstreamRms ? ['times' => [], 'codes' => [], 'republish' => []] : self::aliasSheetData($db);
        $aliasTimes = $aliasData['times'];
        $catchUp    = ['failures' => null, 'held' => []];   // alias groups left behind (2026-12-22): aliasCatchUp()
        // 2-year republish (owner, 2026-12-15): full mode only, so the upstream
        // mode (send holds, TSCA scope, the 2am lists) stays as it was.
        $ageCtx = self::ageContext($withUpstreamRms ? null : self::ageCutoff(time(), self::maxSheetAgeMonths($db)));
        $rule1  = [];   // finished good id => true: blocked by Rule 1 (the age list's reason)

        // Global hazard rules (2026-12-22, migration 078): full mode only, so
        // the upstream mode (send holds, TSCA scope, the 2am lists) never
        // sees a rule. null = nothing to check (no rule and no recorded rule
        // outcome, or before 078): the plan is exactly what it was before.
        $ruleCtx     = null;
        $ruleEntries = [];   // fresh products a rule change brings, in product-code order
        // SDS Wording (080): products sent for republishing on that page; full mode only.
        $wordingCtx     = ['pending' => $withUpstreamRms ? [] : \SDS\Services\SdsWordingRepublish::pending($db)['fg'], 'failures' => null, 'retry' => [], 'blocked' => []];
        $wordingEntries = [];
        if (!$withUpstreamRms) {
            $curVer = [];
            foreach ($fgs as $c) {
                $v = self::currentVersion($versionsByFg[(int) $c['id']] ?? [], $languages);
                if ($v > 0) {
                    $curVer[(int) $c['id']] = $v;
                }
            }
            $ruleCtx = \SDS\Services\GlobalHazardRuleStaleness::context(
                $db,
                $curVer,
                \SDS\Services\GlobalHazardRuleStaleness::REFRESH_PER_RUN,
                \SDS\Services\GlobalHazardRuleStaleness::refreshDeadline()
            );
        }

        // RM code lookup — re-check ingredients that were stored as raw
        // materials but actually match a finished good (with pack extension).
        $rmCodeById = [];
        foreach ($db->fetchAll("SELECT id, internal_code FROM raw_materials") as $r) {
            $rmCodeById[(int) $r['id']] = $r['internal_code'];
        }
        $fgIdByCode = [];
        foreach ($db->fetchAll("SELECT id, product_code FROM finished_goods WHERE is_active = 1") as $r) {
            $fgIdByCode[$r['product_code']] = (int) $r['id'];
        }

        // ── Recursive walker (memoized) ──
        // Returns upstream RM set, FG component dependencies, and max
        // formula timestamp. RM lines whose code matches a finished good
        // (with pack extension stripping) are re-routed as FG deps.
        $cache = [];
        $walk = function (int $formulaId, array $visited) use (
            &$walk, $linesByFormula, $fgToFormulaId, $formulaCreatedAt,
            $rmCodeById, $fgIdByCode, &$cache
        ) {
            if (isset($cache[$formulaId])) {
                return $cache[$formulaId];
            }
            if (isset($visited[$formulaId])) {
                return ['rms' => [], 'fg_deps' => [], 'max_ts' => null, 'rerouted' => []];
            }
            $visited[$formulaId] = true;

            $rms      = [];
            $fgDeps   = [];
            $rerouted = [];   // RM lines sent into an FG (not checked by Rule 1)
            $maxTs    = $formulaCreatedAt[$formulaId] ?? null;

            foreach ($linesByFormula[$formulaId] ?? [] as $line) {
                $targetFgId = null;

                if ($line['rm'] !== null) {
                    $rmCode  = $rmCodeById[$line['rm']] ?? '';
                    $baseCode = strip_pack_extension($rmCode);
                    $targetFgId = $fgIdByCode[$rmCode] ?? $fgIdByCode[$baseCode] ?? null;

                    if ($targetFgId === null) {
                        $rms[$line['rm']] = true;
                        continue;
                    }
                    $rerouted[$line['rm']] = true;
                } elseif ($line['fg'] !== null) {
                    $targetFgId = $line['fg'];
                }

                if ($targetFgId !== null) {
                    $fgDeps[$targetFgId] = true;
                    $subFormulaId = $fgToFormulaId[$targetFgId] ?? null;
                    if ($subFormulaId !== null) {
                        $sub = $walk($subFormulaId, $visited);
                        foreach ($sub['rms'] as $rmId => $_) {
                            $rms[$rmId] = true;
                        }
                        foreach ($sub['fg_deps'] as $depId => $_) {
                            $fgDeps[$depId] = true;
                        }
                        foreach ($sub['rerouted'] as $rmId => $_) {
                            $rerouted[$rmId] = true;
                        }
                        if ($sub['max_ts'] !== null && ($maxTs === null || $sub['max_ts'] > $maxTs)) {
                            $maxTs = $sub['max_ts'];
                        }
                    }
                }
            }

            $cache[$formulaId] = ['rms' => $rms, 'fg_deps' => $fgDeps, 'max_ts' => $maxTs, 'rerouted' => $rerouted];
            return $cache[$formulaId];
        };

        // ── Evaluate each FG against the two rules ──
        $eligible   = [];
        $blocked    = [];
        $incomplete = [];
        $upstreamByFg = [];
        $freshUpstream = [];   // upstream mode: the fresh FGs, for 'components_waiting' (2026-12-22)

        foreach ($fgs as $fg) {
            $result      = $walk((int) $fg['formula_id'], []);
            $upstreamRms = $result['rms'];
            $maxTs       = $result['max_ts'];
            if ($withUpstreamRms) {
                $upstreamByFg[(int) $fg['id']] = array_keys($upstreamRms + $result['rerouted']);
            }

            // Rule 1: every upstream RM must be reviewed
            $allReviewed = true;
            foreach ($upstreamRms as $rmId => $_) {
                if (!isset($reviewedRms[$rmId])) {
                    $allReviewed = false;
                    break;
                }
                if (isset($rmMaxUpstream[$rmId]) && ($maxTs === null || $rmMaxUpstream[$rmId] > $maxTs)) {
                    $maxTs = $rmMaxUpstream[$rmId];
                }
            }

            // Audit #58 — product-level content edits move finished_goods.updated_at.
            if (!empty($fg['fg_updated_at']) && ($maxTs === null || $fg['fg_updated_at'] > $maxTs)) {
                $maxTs = $fg['fg_updated_at'];
            }

            $entry = ['id' => (int) $fg['id'], 'product_code' => $fg['product_code']];

            if (!$allReviewed) {
                $blocked[] = $entry;
                $rule1[(int) $fg['id']] = true;
                continue;
            }

            // Rule 2: skip FGs whose SDS is still fresh — judged by when the
            // current version was FIRST published (currentVersionPublishedAt)
            // — unless the current version is missing languages or alias
            // sheets (a stopped or killed run), which the next run completes
            // at the same version.
            $byLang  = $versionsByFg[(int) $fg['id']] ?? [];
            $lastPub = self::currentVersionPublishedAt($byLang, $languages);
            if ($lastPub !== null && $maxTs !== null && $lastPub >= $maxTs) {
                if ($withUpstreamRms) {
                    $freshUpstream[] = $entry;
                    continue;   // TSCA hold mode: 'incomplete' is not used
                }
                // Global hazard rules (migration 078): a fresh product whose
                // current version carries another rule outcome than the active
                // rules give it now gets a new version (before the completion
                // check, so a version is never completed with another outcome;
                // before the age check: one new version, with the rule change
                // summary). Its new version failed in the last 24 hours: held
                // (as the 2-year republish), then the checks below as before.
                $held = false;   // its new version failed in the last 24 hours (rule or 2-year): no alias catch-up alone (2026-12-22)
                if ($ruleCtx !== null) {
                    $curV   = self::currentVersion($byLang, $languages);
                    $change = \SDS\Services\GlobalHazardRuleStaleness::decide(
                        $ruleCtx,
                        $fg + ['printed_code' => sds_pack_code((string) $fg['product_code'])],
                        $curV
                    );
                    if ($change !== null) {
                        $ruleInfo = ['hazard_rules' => $change, 'first_published_at' => $lastPub, 'current_version' => $curV];
                        $ruleCtx['failures'] ??= self::recentPublishFailures($db, \SDS\Services\PublishClock::nowUtc(time() - self::AGE_RETRY_HOURS * 3600));
                        $failure = self::ageRetryFailure(
                            $ruleCtx['failures'][strtoupper(trim((string) $fg['product_code']))] ?? [],
                            self::missingLanguages($byLang, $languages)['missing'] ?? []
                        );
                        if ($failure === null) {
                            $ruleEntries[] = $entry + $ruleInfo;
                            continue;
                        }
                        $ruleCtx['retry'][] = $entry + $ruleInfo + ['change' => $change['change'], 'failed_at' => $failure['failed_at'], 'reason' => $failure['message']];
                        $held = true;
                    }
                }
                // SDS Wording (080): sent for republishing at this version. One
                // new version, whatever else is due (after a rule change, which
                // also prints the new wording; before the age check).
                $wording = $held ? null : self::wordingDue($db, $wordingCtx, (int) $fg['id'], (string) $fg['product_code'], $byLang, $languages, $lastPub, $held);
                if ($wording !== null) {
                    $wordingEntries[] = $entry + $wording;
                    continue;
                }
                // 2-year republish: a fresh product whose current version was
                // first published on or before the cutoff gets a new version
                // (not a completion: that would leave its first sheet, and so
                // its age, as it is). Held (not shipped, or failed in the last
                // 24 hours): as before, only its missing languages.
                if (self::isAgeDue($lastPub, $ageCtx['cutoff'])) {
                    $ageInfo = ['first_published_at' => $lastPub, 'current_version' => self::currentVersion($byLang, $languages)];
                    $hold    = self::ageHold($db, $ageCtx, (string) $fg['product_code'], (int) $fg['id'], $byLang, $languages, $failure);
                    if ($hold === null) {
                        $eligible[] = $entry + ['age_due' => true] + $ageInfo;
                        continue;
                    }
                    self::noteAgeHold($ageCtx, $hold, $entry + $ageInfo, $failure);
                    $held = $held || $hold === 'retry';
                }
                $gap = self::missingLanguages($byLang, $languages);
                $code  = (string) $fg['product_code'];
                $other = $gap !== null || self::aliasesIncomplete($aliasTimes[$code] ?? [], $lastPub, $languages)
                    || !empty($aliasData['republish'][(string) $fg['product_code']]);
                // Alias groups this version left behind (owner, 2026-12-22): completed with it,
                // or alone bring it here ('catch_up_only'), aliasCatchUp().
                $behind = self::aliasCatchUp($db, $catchUp, $aliasData, $code, $lastPub, $other, $held, $entry);
                if ($gap === null && ($other || $behind !== [])) {
                    $gap = ['version' => self::currentVersion($byLang, $languages), 'missing' => []];
                }
                if ($gap !== null) {
                    if ($behind !== []) {
                        $entry += ['aliases_behind' => $behind] + ($other ? [] : ['catch_up_only' => true]);
                    }
                    $incomplete[] = $entry + $gap + ['since' => $lastPub];
                }
                continue;
            }

            $eligible[] = $entry;
        }

        // Global hazard rules: the products a rule change brings go after the
        // others, at most maxRuleRepublishPerRun() per run (Admin Settings,
        // 0 = no limit); the rest wait for the next runs (those republished
        // no longer differ, so each run takes the next ones). Rule 3 below
        // applies to them as to any other.
        $ruleDeferred = 0;
        $ruleCap      = 0;
        if ($ruleEntries !== []) {
            $ruleCap = self::maxRuleRepublishPerRun($db);
            [$ruleNow, $ruleLater] = self::applyRuleCap($ruleEntries, $ruleCap);
            $eligible     = array_merge($eligible, $ruleNow);
            $ruleDeferred = count($ruleLater);
        }

        $eligible = array_merge($eligible, $wordingEntries);   // SDS Wording (080): after everything else, no cap

        // ── Rule 3: upstream FG components must be published or eligible ──
        // A downstream FG is blocked if any FG it depends on (directly or
        // transitively) is neither already published nor in the eligible set.
        // Iterate until stable — removing one FG may cascade to others.
        $maxPropPasses = 10;
        for ($propPass = 0; $propPass < $maxPropPasses; $propPass++) {
            $eligibleIds = array_flip(array_column($eligible, 'id'));
            $changed = false;
            $stillEligible = [];

            foreach ($eligible as $entry) {
                $formulaId = $fgToFormulaId[$entry['id']] ?? null;
                if ($formulaId === null) {
                    $blocked[] = $entry;
                    $changed = true;
                    continue;
                }

                $result = $walk($formulaId, []);
                $allDepsReady = true;
                foreach ($result['fg_deps'] as $depFgId => $_) {
                    $isPublished = isset($lastPublishedByFg[$depFgId]);
                    $isEligible  = isset($eligibleIds[$depFgId]);
                    if (!$isPublished && !$isEligible) {
                        $allDepsReady = false;
                        break;
                    }
                }

                if ($allDepsReady) {
                    $stillEligible[] = $entry;
                } else {
                    $blocked[] = $entry;
                    $changed = true;
                }
            }

            $eligible = $stillEligible;
            if (!$changed) {
                break;
            }
        }

        foreach ($wordingCtx['pending'] === [] ? [] : $blocked as $b) {
            self::noteWordingBlock($wordingCtx, (int) $b['id'], (string) $b['product_code'], self::currentVersion($versionsByFg[(int) $b['id']] ?? [], $languages),
                isset($rule1[(int) $b['id']]) ? 'a raw material in its formula has not been reviewed.' : 'a finished good in its formula has no published SDS and cannot be published.');
        }

        // Missing languages are completed under the same Rule 3: every
        // upstream FG component must be published or eligible. One that is
        // not waits for a later run (it is already published, so not blocked).
        $eligibleIds = array_flip(array_column($eligible, 'id'));
        $componentsReady = function (array $entry) use ($fgToFormulaId, $walk, $lastPublishedByFg, $eligibleIds): bool {
            $formulaId = $fgToFormulaId[$entry['id']] ?? null;
            if ($formulaId === null) {
                return false;
            }
            foreach ($walk($formulaId, [])['fg_deps'] as $depFgId => $_) {
                if (!isset($lastPublishedByFg[$depFgId]) && !isset($eligibleIds[$depFgId])) {
                    return false;
                }
            }
            return true;
        };
        $incomplete  = array_values(array_filter($incomplete, $componentsReady));
        // Upstream mode (2026-12-22, aliasCatchUpBlock()): the fresh products
        // this check would keep waiting. Fresh components are published, so
        // the upstream mode's eligible set gives the same answer as the full one.
        $componentsWaiting = $withUpstreamRms
            ? array_values(array_filter($freshUpstream, static fn (array $e): bool => !$componentsReady($e)))
            : [];

        // 2-year republish: blocked products (Rule 1 or 3) over the age and in
        // scope are listed with the reason, never republished; frozen
        // private-label documents of products in scope too.
        if ($ageCtx['cutoff'] !== null) {
            foreach ($blocked as $b) {
                $bId     = (int) $b['id'];
                $firstAt = self::currentVersionPublishedAt($versionsByFg[$bId] ?? [], $languages);
                if (!self::isAgeDue($firstAt, $ageCtx['cutoff'])) {
                    continue;
                }
                $ageCtx['scope'] ??= self::shippedScope($db);
                if (!self::inShippedScope($ageCtx['scope'], (string) $b['product_code'], $bId)) {
                    $ageCtx['unshipped']++;
                    continue;
                }
                $ageCtx['blocked'][] = [
                    'id' => $bId, 'product_code' => (string) $b['product_code'], 'first_published_at' => $firstAt,
                    'current_version' => self::currentVersion($versionsByFg[$bId] ?? [], $languages),
                    'reason' => isset($rule1[$bId])
                        ? 'Blocked: a raw material in its formula has not been reviewed.'
                        : 'Blocked: a finished good in its formula has no published SDS and cannot be published.',
                    // What the send path does (the 2am email says it): it holds a
                    // product its upstream mode blocks. Rule 1 always; Rule 3 only
                    // a product that is out of date anyway, as the upstream mode
                    // skips a fresh one before Rule 3. A fresh product (here only
                    // because it is due: 'age_due', a wording change or a hazard
                    // rule change) still has its current SDS sent.
                    'sends_held' => isset($rule1[$bId]) || (empty($b['age_due']) && empty($b['wording']) && empty($b['hazard_rules'])),
                ];
            }
            $ageCtx['frozen'] = self::frozenPrivateLabelsOverAge($db, $ageCtx, array_column($fgs, 'product_code', 'id'));
        }

        return ['eligible' => $eligible, 'blocked' => $blocked, 'incomplete' => $incomplete]
            + ($withUpstreamRms ? ['upstream_rms' => $upstreamByFg, 'components_waiting' => $componentsWaiting] : ['alias_catch_up_held' => $catchUp['held']])
            + ($ageCtx['cutoff'] !== null ? ['age' => self::ageResult($ageCtx, $eligible)] : [])
            + self::wordingPlan($wordingCtx)
            // Global hazard rules (hazardRuleReport()): only when there was something to check.
            + ($ruleCtx !== null ? ['hazard_rules' => [
                'halted'     => $ruleCtx['halted'] ?? null,
                'unchecked'  => (int) ($ruleCtx['unchecked'] ?? 0),
                'unreadable' => (int) ($ruleCtx['unreadable'] ?? 0),
                'retry'      => $ruleCtx['retry'] ?? [],
                'deferred'   => $ruleDeferred,
                'cap'        => $ruleCap,
            ]] : []);
    }

    /**
     * TSCA Review scope (2026-10-21): raw materials whose data a sheet Bulk
     * SDS Publish is cleared to publish carries. The TSCA Review lists only
     * those, so what it shows is what publishes; a sheet bulk publish is not
     * cleared to publish (a product it skips, an inactive product, a resale
     * item it blocks) waits until it is.
     *   - Finished goods: every candidate (active, current formula) the
     *     planner does not put in 'blocked' (eligible, fresh or completing),
     *     with the raw materials its sheet carries, raw-material lines the
     *     walker re-routes into a finished good included (Section 15 still
     *     reads them). Its alias and private-label sheets carry the same.
     *   - Resale: every resale candidate the resale planner does not block
     *     (its own sheet and its alias sheets).
     * A sheet bulk publish is cleared for can still fail a publish gate
     * (missing hazard data, Section 14) when the worker renders it.
     *
     * @param array<int,true>|null $reviewed  loadReviewedRmIds(), when already loaded
     * @return array<int,true> raw material id => true
     */
    public static function rawMaterialsOnClearedSheets(Database $db, ?array $reviewed = null, ?array $plan = null): array
    {
        $reviewed ??= \SDS\Services\SDSReadinessService::loadReviewedRmIds($db);
        // $plan: a computeEligibleFinishedGoods($db, true, $reviewed) result
        // the caller already has (the 2am notification), so the planner runs once.
        $plan   ??= self::computeEligibleFinishedGoods($db, true, $reviewed);
        $blocked  = array_flip(array_column($plan['blocked'], 'id'));
        $out      = [];
        foreach ($plan['upstream_rms'] ?? [] as $fgId => $rmIds) {
            if (isset($blocked[$fgId])) {
                continue;
            }
            foreach ($rmIds as $rmId) {
                $out[(int) $rmId] = true;
            }
        }
        foreach (self::computeEligibleResaleItems($db, true, $reviewed)['cleared'] ?? [] as $rmId) {
            $out[(int) $rmId] = true;
        }
        return $out;
    }

    /**
     * Compute the set of resale raw materials bulk-publish should process.
     *
     * A resale RM is a raw material whose base internal_code has at least
     * one alias pointing at it AND no matching finished_goods.product_code
     * with a current formula (otherwise the formula path wins). Eligibility
     * rules mirror computeEligibleFinishedGoods:
     *
     *   1. The RM itself must be reviewed (audit_log entry with a real
     *      user_id OR active CPD on one of its constituents).
     *   2. The RM's latest non-alias published SDS (sds_versions.raw_material_id
     *      = rmId, alias_id IS NULL) must be older than the most recent
     *      upstream change (RM updated_at, constituent updated_at, or CPD
     *      updated_at) — or no SDS exists yet.
     *
     * A raw material marked "No SDS required" (migration 064, a non-chemical)
     * is not a candidate at all, so it is neither eligible nor blocked. The
     * filter sits in the outer WHERE, not in the alias-representative
     * subquery: a flagged representative keeps the whole base's alias sheets
     * suppressed, and no unflagged sibling inherits them (AliasResolver still
     * resolves the base to the lowest id). RawMaterial::sqlNeedsSds() keeps
     * this cron-path query working before migration 064 runs.
     *
     * 'incomplete': fresh RMs whose current version is missing languages, as
     * in computeEligibleFinishedGoods(); alias groups its current version
     * left behind too (2026-12-22, the alias representative only:
     * 'aliases_behind', 'catch_up_only', 'alias_catch_up_held', as there).
     *
     * 2-year republish (owner, 2026-12-15): as in computeEligibleFinishedGoods()
     * ('age_due' entries, 'age' report without frozen private labels). In
     * scope when the base code shipped (its own code, a pack size or an alias).
     *
     * $clearedOnly (TSCA Review, 2026-10-21) returns just 'cleared': every
     * candidate the resale rule does not block, fresh or not, without the
     * freshness work. $reviewed: loadReviewedRmIds(), when already loaded.
     *
     * @return array{eligible:   array<int,array{rm_id:int,base_code:string,description:string}>,
     *               blocked:    array<int,array{rm_id:int,base_code:string,description:string}>,
     *               incomplete: array<int,array{rm_id:int,base_code:string,description:string,version:int,missing:string[],aliases_behind?:string[],catch_up_only?:bool}>,
     *               alias_catch_up_held?: list<array>}
     */
    public static function computeEligibleResaleItems(Database $db, bool $clearedOnly = false, ?array $reviewed = null): array
    {
        // Candidate RMs: those whose base internal_code matches at least
        // one alias's internal_code_base AND whose base does NOT match
        // any finished_goods.product_code with a current formula. One
        // row per RM (we want to publish per RM, not per alias).
        //
        // Resale import (2026-10-13): a raw material that already has a
        // resale SDS of its own is a candidate too, alias or not, so a sheet
        // first published by hand is kept current. Owner, 2026-12-14
        // (migration 071): so is every CMS Resale GL item (raw_materials.
        // is_resale, kept in step by the CMS sync), so its first resale SDS
        // is created once the resale rules let it publish. Only the alias
        // representative (lowest id for the base, the row AliasResolver
        // resolves aliases to) carries the alias sheets.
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

        if (empty($candidates)) {
            return ['eligible' => [], 'blocked' => []] + ($clearedOnly ? ['cleared' => []] : []);
        }

        // Per-RM upstream timestamps for Rule 2.
        $rmIds = array_map(fn($c) => (int) $c['rm_id'], $candidates);

        // Rule 1: the reviewed-RM rule shared with FG eligibility, plus the
        // resale composition rule (no constituents and never published by
        // hand = blocked; resale import 2026-10-13).
        $resaleBlocks = \SDS\Services\SDSReadinessService::resaleAutoPublishBlocks($rmIds, $db, $reviewed);
        if ($clearedOnly) {
            return ['eligible' => [], 'blocked' => [], 'cleared' => array_values(array_filter(
                $rmIds,
                static fn (int $id): bool => !isset($resaleBlocks[$id])
            ))];
        }
        $placeholders = implode(',', array_fill(0, count($rmIds), '?'));

        $rmMaxUpstream = self::rawMaterialUpstreamTimes($db, $rmIds);

        // Per RM and language (raw_material_id set, alias_id NULL): the last
        // published time and the highest version, for Rule 2 and the
        // missing-language check (2026-10-19), as for finished goods.
        $versionsByRm = [];
        foreach ($db->fetchAll(
            "SELECT raw_material_id, language,
                    MAX(CASE WHEN is_deleted = 0 THEN published_at END) AS last,
                    MAX(published_at)                                   AS last_any,
                    MAX(CASE WHEN is_deleted = 0 THEN version END)      AS live_ver,
                    MAX(version)                                        AS any_ver
             FROM sds_versions
             WHERE status = 'published'
               AND alias_id IS NULL
               AND raw_material_id IN ({$placeholders})
             GROUP BY raw_material_id, language",
            $rmIds
        ) as $r) {
            $rmId = (int) $r['raw_material_id'];
            $versionsByRm[$rmId][(string) $r['language']] = [
                'live' => $r['live_ver'] !== null ? (int) $r['live_ver'] : null,
                'any'  => $r['any_ver'] !== null ? (int) $r['any_ver'] : null,
                'last' => $r['last'],
                'last_any' => $r['last_any'],
            ];
        }
        $languages  = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        $aliasData  = self::aliasSheetData($db);
        $aliasTimes = $aliasData['times'];
        $catchUp    = ['failures' => null, 'held' => []];   // alias groups left behind (2026-12-22): aliasCatchUp()
        // 2-year republish (owner, 2026-12-15), as for finished goods. The
        // send-hold checks call this mode too: with nothing over the age it
        // reads one setting; the shipments and failures only when needed.
        $ageCtx = self::ageContext(self::ageCutoff(time(), self::maxSheetAgeMonths($db)));
        $wordingCtx = ['pending' => \SDS\Services\SdsWordingRepublish::pending($db)['rm'], 'failures' => null, 'retry' => [], 'blocked' => []];   // SDS Wording (080)

        $eligible   = [];
        $blocked    = [];
        $incomplete = [];

        foreach ($candidates as $c) {
            $rmId = (int) $c['rm_id'];
            $entry = [
                'rm_id'                => $rmId,
                'base_code'            => $c['base_code'],                              // matching key
                'printed_code'         => sds_pack_code((string) $c['internal_code']),  // what its resale sheet prints (lists)
                'description'          => (string) ($c['supplier_product_name'] ?? $c['base_code']),
                'alias_representative' => (bool) $c['alias_representative'],
            ];

            if (isset($resaleBlocks[$rmId])) {
                $blocked[] = $entry + ['reason' => $resaleBlocks[$rmId]];
                self::noteWordingBlock($wordingCtx, $rmId, (string) $c['base_code'], self::currentVersion($versionsByRm[$rmId] ?? [], $languages), $resaleBlocks[$rmId]);
                // Over the age and shipped: listed with the reason, not republished.
                $firstAt = self::currentVersionPublishedAt($versionsByRm[$rmId] ?? [], $languages);
                if (self::isAgeDue($firstAt, $ageCtx['cutoff'])) {
                    $ageCtx['scope'] ??= self::shippedScope($db);
                    if (self::inShippedScope($ageCtx['scope'], (string) $c['base_code'])) {
                        $ageCtx['blocked'][] = $entry + ['first_published_at' => $firstAt,
                            'current_version' => self::currentVersion($versionsByRm[$rmId] ?? [], $languages),
                            'reason' => 'Blocked: ' . $resaleBlocks[$rmId],
                            'sends_held' => true];   // the send path holds a blocked resale item (bulkHoldReasonFor())
                    } else {
                        $ageCtx['unshipped']++;
                    }
                }
                continue;
            }

            // Rule 2 freshness check, by when the current version was first
            // published (as for finished goods).
            $maxTs   = $rmMaxUpstream[$rmId] ?? null;
            $byLang  = $versionsByRm[$rmId] ?? [];
            $lastPub = self::currentVersionPublishedAt($byLang, $languages);
            if ($lastPub !== null && $maxTs !== null && $lastPub >= $maxTs) {
                // 2-year republish: a new version, as for finished goods (the
                // worker keeps the resale change summary, so a sheet published
                // by hand still lets an item without a composition publish).
                $held = false;   // its 2-year republish failed in the last 24 hours: no alias catch-up alone (2026-12-22)
                // SDS Wording (080), as for finished goods.
                $wording = self::wordingDue($db, $wordingCtx, $rmId, (string) $c['base_code'], $byLang, $languages, $lastPub, $held);
                if ($wording !== null) {
                    $eligible[] = $entry + $wording;
                    continue;
                }
                if (self::isAgeDue($lastPub, $ageCtx['cutoff'])) {
                    $ageInfo = ['first_published_at' => $lastPub, 'current_version' => self::currentVersion($byLang, $languages)];
                    $hold    = self::ageHold($db, $ageCtx, (string) $c['base_code'], null, $byLang, $languages, $failure);
                    if ($hold === null) {
                        $eligible[] = $entry + ['age_due' => true] + $ageInfo;
                        continue;
                    }
                    self::noteAgeHold($ageCtx, $hold, $entry + $ageInfo, $failure);
                    $held = $held || $hold === 'retry';
                }
                // Up to date — skip, not blocked — unless its current version
                // is missing languages or alias sheets (completed at that version),
                // or left alias groups behind (2026-12-22, aliasCatchUp(): the alias
                // representative carries the alias sheets).
                $gap = self::missingLanguages($byLang, $languages);
                $code  = (string) $c['base_code'];
                $other = $gap !== null || $entry['alias_representative'] && (self::aliasesIncomplete($aliasTimes[$code] ?? [], $lastPub, $languages)
                    || !empty($aliasData['republish'][(string) $c['base_code']]));
                $behind = $entry['alias_representative'] ? self::aliasCatchUp($db, $catchUp, $aliasData, $code, $lastPub, $other, $held, $entry) : [];
                if ($gap === null && ($other || $behind !== [])) {
                    $gap = ['version' => self::currentVersion($byLang, $languages), 'missing' => []];
                }
                if ($gap !== null) {
                    if ($behind !== []) {
                        $entry += ['aliases_behind' => $behind] + ($other ? [] : ['catch_up_only' => true]);
                    }
                    $incomplete[] = $entry + $gap + ['since' => $lastPub];
                }
                continue;
            }

            $eligible[] = $entry;
        }

        return ['eligible' => $eligible, 'blocked' => $blocked, 'incomplete' => $incomplete]
            + ['alias_catch_up_held' => $catchUp['held']]
            + self::wordingPlan($wordingCtx)
            + ($ageCtx['cutoff'] !== null ? ['age' => self::ageResult($ageCtx, $eligible)] : []);
    }

    /**
     * Rule 2's upstream time per raw material: the latest of its own
     * updated_at, its constituents' updated_at, the updated_at of the active
     * CAS determinations (competent_person_determinations) on its
     * constituents' CAS numbers, and its resale SDS text edit (#45 / #58:
     * resale_sds_text_edits.edited_at, migration 059). All UTC (PublishClock).
     * Shared by computeEligibleResaleItems() (a resale sheet older than this
     * is stale) and private-label items made from a raw material
     * (PrivateLabelItem::rawMaterialDataChangedAt(), migration 077).
     *
     * @param  int[] $rmIds
     * @return array<int,?string>  rm id => 'Y-m-d H:i:s' (ids with no raw_materials row are absent)
     */
    public static function rawMaterialUpstreamTimes(Database $db, array $rmIds): array
    {
        $rmIds = array_values(array_unique(array_filter(array_map('intval', $rmIds), static fn (int $i): bool => $i > 0)));
        if ($rmIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($rmIds), '?'));

        $rmMaxUpstream = [];
        foreach ($db->fetchAll("SELECT id, updated_at FROM raw_materials WHERE id IN ({$placeholders})", $rmIds) as $r) {
            $rmMaxUpstream[(int) $r['id']] = $r['updated_at'];
        }
        foreach ($db->fetchAll(
            "SELECT raw_material_id, MAX(updated_at) AS max_upd
             FROM raw_material_constituents
             WHERE raw_material_id IN ({$placeholders})
             GROUP BY raw_material_id",
            $rmIds
        ) as $r) {
            $rmId = (int) $r['raw_material_id'];
            if (!isset($rmMaxUpstream[$rmId]) || $r['max_upd'] > $rmMaxUpstream[$rmId]) {
                $rmMaxUpstream[$rmId] = $r['max_upd'];
            }
        }
        // Pull CPDs active on constituents of these RMs and compare.
        foreach ($db->fetchAll(
            "SELECT rmc.raw_material_id, MAX(cpd.updated_at) AS max_upd
             FROM raw_material_constituents rmc
             INNER JOIN competent_person_determinations cpd
                 ON cpd.cas_number = rmc.cas_number AND cpd.is_active = 1
             WHERE rmc.raw_material_id IN ({$placeholders})
             GROUP BY rmc.raw_material_id",
            $rmIds
        ) as $r) {
            $rmId = (int) $r['raw_material_id'];
            if (!isset($rmMaxUpstream[$rmId]) || $r['max_upd'] > $rmMaxUpstream[$rmId]) {
                $rmMaxUpstream[$rmId] = $r['max_upd'];
            }
        }

        // #45 / #58: resale SDS text edits (migration 059; UTC) make the resale
        // sheet stale without touching raw_materials.updated_at.
        foreach ($db->fetchAll(
            "SELECT raw_material_id, edited_at AS max_upd
             FROM resale_sds_text_edits
             WHERE raw_material_id IN ({$placeholders})",
            $rmIds
        ) as $r) {
            $rmId = (int) $r['raw_material_id'];
            if (!isset($rmMaxUpstream[$rmId]) || $r['max_upd'] > $rmMaxUpstream[$rmId]) {
                $rmMaxUpstream[$rmId] = $r['max_upd'];
            }
        }

        return $rmMaxUpstream;
    }

    /**
     * Private label documents made from a raw material (migration 077; owner,
     * 2026-12-21: "I only want to have generated SDSs for raw materials
     * possible for aliases or private label SDSs. I'd never sell it under the
     * base raw material code."). A planner of its own, not the resale
     * candidates: such a document is built from the raw material's data
     * (computeBaseForResaleRawMaterial(), what a resale SDS of it would print)
     * and never needs, writes or follows an SDS under the raw material's code.
     *
     * Candidates: active private label items with raw_material_id set and
     * "Automatically republish with the base product" on. Each is:
     *   - blocked, listed with the reason and never tried (so nothing fails
     *     every hour): PrivateLabelPublisher::rawMaterialAutoBlocks() (No SDS
     *     required, the code of a finished good with a current formula, not
     *     reviewed, no composition and never published by hand), then the
     *     manufacturer's emergency phone and name and a shared alias that no
     *     longer belongs to the raw material (publishOne() refuses those);
     *   - due ('why'): 'never' published; 'stale': the raw material's
     *     data changed after its current version was first published (Rule 2's
     *     inputs and moment, rawMaterialUpstreamTimes(), compared as
     *     PrivateLabelItem::status() does, so this page and the manufacturer
     *     page agree); 'age': its current version was first published on or
     *     before the 2-year cutoff and the raw material shipped in the last
     *     AGE_SHIPPED_YEARS years (its code, a pack size, an alias or a private
     *     label code made from it); 'missing': a configured language is
     *     missing from its current version. A due item whose code failed in
     *     bulk publish in the last AGE_RETRY_HOURS hours (the render gates
     *     only the worker meets: trade-secret Prop 65, missing hazard data,
     *     transport; a PDF) is held: 'blocked' with the failure ('age':
     *     listed under 'retry'), tried again after that or as soon as the raw
     *     material's data changes after the failure. Else 'eligible';
     *   - else skipped (current).
     * Every eligible item is published as a new version in every language
     * (rawMaterialPrivateLabelWorkItems()). Frozen items (the box off) are
     * never published; those over the age are listed ('age' 'frozen'), as
     * for finished goods. A blank company emergency phone holds none of them:
     * they print the manufacturer's number.
     *
     * @return array{eligible: list<array{pl_item_id:int, rm_id:int, code:string, manufacturer:string, product_code:string, why:string, item:array}>,
     *               blocked: list<array{pl_item_id:int, rm_id:int, code:string, manufacturer:string, product_code:string, reason:string}>,
     *               age?: array{cutoff:string, due:array, blocked:array, retry:array, unshipped:int, frozen:array}}
     */
    public static function computeRawMaterialPrivateLabels(Database $db): array
    {
        $plan = ['eligible' => [], 'blocked' => []];
        if (!\SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db)) {
            return $plan;   // before migration 077
        }
        $ageCtx = self::ageContext(self::ageCutoff(time(), self::maxSheetAgeMonths($db)));
        $items  = \SDS\Models\PrivateLabelItem::activeRawMaterialItems();
        $auto   = array_values(array_filter($items, static fn (array $i): bool => (int) $i['auto_republish'] === 1));

        $languages = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        $blocks    = $auto === [] ? [] : \SDS\Services\PrivateLabelPublisher::rawMaterialAutoBlocks($auto, $db);
        $latest    = $auto === [] ? [] : \SDS\Models\PrivateLabelItem::latestByItem(array_column($auto, 'id'));
        $upstream  = $auto === [] ? [] : \SDS\Models\PrivateLabelItem::rawMaterialDataChangedAt(array_column($auto, 'raw_material_id'), $db);
        $mfgErrors = [];
        $failures  = null;
        $wording   = \SDS\Services\SdsWordingRepublish::pending($db)['pl'];   // SDS Wording (080): sent for republishing
        $wordingCtx = ['pending' => $wording, 'retry' => [], 'blocked' => []];

        foreach ($auto as $it) {
            $itemId = (int) $it['id'];
            $base   = \SDS\Models\PrivateLabelItem::baseProduct($it);
            $entry  = [
                'pl_item_id'   => $itemId,
                'rm_id'        => $base['id'],
                'code'         => \SDS\Services\PrivateLabelPublisher::resolveIdentity($it)['code'],
                'manufacturer' => (string) ($it['manufacturer_name'] ?? ''),
                'product_code' => $base['code'],
            ];
            $byLang  = array_intersect_key($latest[$itemId] ?? [], array_flip($languages));
            $version = $byLang === [] ? 0 : max(array_map(static fn (array $r): int => (int) $r['version'], $byLang));
            $firstAt = \SDS\Models\PrivateLabelItem::currentVersionFirstPublishedAt($byLang);
            $ageInfo = ['first_published_at' => $firstAt, 'current_version' => $version];
            $inScope = static function () use ($db, &$ageCtx, $base): bool {
                $ageCtx['scope'] ??= self::shippedScope($db);
                return self::inShippedScope($ageCtx['scope'], $base['match_code'], null, $base['id']);
            };

            $block = $blocks[$itemId] ?? self::rawMaterialPrivateLabelBlock($db, $it, $base, $mfgErrors);
            if ($block !== null) {
                $plan['blocked'][] = $entry + ['reason' => $block];
                self::noteWordingBlock($wordingCtx, $itemId, $entry['code'], $version, $block);
                // Over the age and shipped: listed with the reason, not republished.
                if (self::isAgeDue($firstAt, $ageCtx['cutoff'])) {
                    if ($inScope()) {
                        $ageCtx['blocked'][] = $entry + $ageInfo + ['reason' => 'Blocked: ' . $block, 'sends_held' => false];
                    } else {
                        $ageCtx['unshipped']++;
                    }
                }
                continue;
            }
            $changed = $upstream[$base['id']] ?? null;
            $why     = null;
            if ($byLang === []) {
                $why = 'never';
            } elseif ($changed !== null && $firstAt !== null && (string) $changed > $firstAt) {   // UTC strings compared as stored (as Rule 2)
                $why = 'stale';
            } elseif (isset($wording[$itemId]) && $wording[$itemId]['version'] === $version) {
                $why = 'wording';
            } elseif (self::isAgeDue($firstAt, $ageCtx['cutoff']) && $inScope()) {
                $why = 'age';
            } else {
                if (self::isAgeDue($firstAt, $ageCtx['cutoff'])) {
                    $ageCtx['unshipped']++;
                }
                foreach ($languages as $lang) {
                    if ((int) ($byLang[$lang]['version'] ?? 0) !== $version) {
                        $why = 'missing';
                        break;
                    }
                }
            }
            if ($why === null) {
                continue;   // current
            }
            // A bulk publish of this code failed in the last AGE_RETRY_HOURS
            // hours (a render gate: trade-secret Prop 65, missing hazard data,
            // transport; or a PDF): held with the reason, tried again after
            // that, or at once when the raw material's data changed since the
            // failure (the fix may be in it). Never every hour.
            $failures ??= self::recentPrivateLabelFailures($db);
            $failure    = $failures[strtoupper(trim($entry['code']))] ?? null;
            if ($why === 'wording' && $failure !== null && $failure['since'] < $wording[$itemId]['queued_at']) {
                $failure = null;   // SDS Wording (080): sent for republishing after that run started
            }
            // failed_at is when the job ended and wrote its errors; the item may
            // have failed hours before, so a change counts from the job's start.
            if ($failure !== null && !($changed !== null && (string) $changed >= $failure['since'])) {
                if ($why === 'wording') {
                    $wordingCtx['retry'][] = ['code' => $entry['code'], 'failed_at' => $failure['failed_at'], 'reason' => $failure['message']];
                }
                if ($why === 'age') {
                    $ageCtx['retry'][] = $entry + $ageInfo + ['failed_at' => $failure['failed_at'], 'reason' => $failure['message']];
                } else {
                    $plan['blocked'][] = $entry + ['reason' => 'Bulk publish failed at ' . $failure['failed_at'] . ' UTC: ' . $failure['message']
                        . ' (tried again ' . self::AGE_RETRY_HOURS . ' h after that, or sooner once ' . $base['code'] . '\'s data changes; Publish on the manufacturer page tries it now)'];
                }
                continue;
            }
            $plan['eligible'][] = $entry + ['item' => $it, 'why' => $why] + ($why === 'age' ? ['age_due' => true] + $ageInfo : [])
                + ($why === 'wording' ? ['wording' => ['reason' => $wording[$itemId]['reason']], 'current_version' => $version] : []);
        }
        $plan += self::wordingPlan($wordingCtx);

        if ($ageCtx['cutoff'] !== null) {
            // Frozen items over the age, of raw materials that can have a document (not No SDS required).
            $rmCodes = [];
            foreach ($items as $it) {
                if ((int) $it['auto_republish'] !== 1 && (int) ($it['rm_sds_not_required'] ?? 0) !== 1) {
                    $rmCodes[(int) $it['raw_material_id']] = \SDS\Services\AliasResolver::stripPack(trim((string) $it['rm_internal_code']));
                }
            }
            if ($rmCodes !== []) {
                $ageCtx['frozen'] = self::frozenPrivateLabelsOverAge($db, $ageCtx, $rmCodes, 'rm');
            }
            $plan['age'] = self::ageResult($ageCtx, $plan['eligible']);
            $plan['age']['due'] = array_map(static fn (array $e): array => array_diff_key($e, ['item' => true]), $plan['age']['due']);
        }
        return $plan;
    }

    /**
     * computeRawMaterialPrivateLabels(): the gates publishOne() applies to
     * every private label document, checked before bulk publish tries one
     * (a failure there would repeat every hour): the manufacturer's emergency
     * phone and name, and a shared alias that still belongs to the raw
     * material (PrivateLabelItem::aliasBelongsTo()). null when none refuses.
     *
     * @param array<int,?string> $mfgErrors manufacturer id => refusal, filled as read
     */
    private static function rawMaterialPrivateLabelBlock(Database $db, array $item, array $base, array &$mfgErrors): ?string
    {
        $mfgId = (int) ($item['manufacturer_id'] ?? 0);
        if (!array_key_exists($mfgId, $mfgErrors)) {
            $mfg = \SDS\Models\Manufacturer::findById($mfgId);
            if ($mfg === null) {
                $mfgErrors[$mfgId] = 'Manufacturer not found';
            } else {
                $info = \SDS\Models\Manufacturer::toCompanyInfo($mfg);
                $mfgErrors[$mfgId] = \SDS\Services\SDSReadinessService::manufacturerEmergencyPhoneError($info)
                    ?? \SDS\Services\SDSReadinessService::manufacturerNameError($info + ['id' => $mfgId]);
            }
        }
        if ($mfgErrors[$mfgId] !== null) {
            return $mfgErrors[$mfgId];
        }
        $aliasId = (int) ($item['alias_id'] ?? 0);
        if ($aliasId > 0) {
            $aliasBase = $item['alias_internal_code_base'] ?? null;
            if ($aliasBase === null) {
                return 'Shared alias #' . $aliasId . ' not found';
            }
            if (!\SDS\Models\PrivateLabelItem::aliasBelongsTo($base, (string) $aliasBase, $db)) {
                return 'Shared alias ' . \SDS\Services\PackExtensions::strip((string) ($item['alias_customer_code'] ?? ''))
                    . ' no longer belongs to ' . $base['code'];
            }
        }
        return null;
    }

    /**
     * Bulk publish failures of private label documents (recorded with every
     * language, "en,es,fr,de": PublishFailureLog) in the last AGE_RETRY_HOURS
     * hours, the newest per upper-case code. [] before migration 069. Holds a
     * due document made from a raw material, whatever made it due
     * (computeRawMaterialPrivateLabels()), as a failed new version holds a
     * due base sheet (ageHold()).
     *
     * @return array<string, array{failed_at: string, message: string}>
     */
    private static function recentPrivateLabelFailures(Database $db): array
    {
        if (!\SDS\Services\PublishFailureLog::available($db)) {
            return [];
        }
        $out = [];
        try {
            foreach ($db->fetchAll(
                "SELECT f.item_code, f.message, f.failed_at, COALESCE(j.started_at, f.failed_at) AS since
                   FROM sds_publish_failures f LEFT JOIN bulk_publish_jobs j ON j.id = f.job_id
                  WHERE f.failed_at > ? AND f.language LIKE '%,%' ORDER BY f.failed_at DESC",
                [\SDS\Services\PublishClock::nowUtc(time() - self::AGE_RETRY_HOURS * 3600)]
            ) as $r) {
                $out[strtoupper(trim((string) $r['item_code']))] ??= ['failed_at' => (string) $r['failed_at'], 'since' => (string) ($r['since'] ?? $r['failed_at']), 'message' => (string) $r['message']];
            }
        } catch (\Throwable $e) {
            error_log('BulkPublishController::recentPrivateLabelFailures: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * The work items of computeRawMaterialPrivateLabels()['eligible'] (the
     * runner adds them to buildWorkItems()'s list): one private label item
     * each, every language, a new version (privateLabelWorkItem() with rm_id,
     * id 0 and no base sheet version), 'age_due' for the 2-year republish and
     * 'completion' for a missing language. planWorkerBatches() puts each with
     * its raw material's items. DB-free.
     *
     * @return list<array>
     */
    public static function rawMaterialPrivateLabelWorkItems(array $eligible): array
    {
        $out = [];
        foreach ($eligible as $e) {
            $out[] = self::privateLabelWorkItem(['id' => 0, 'rm_id' => (int) $e['rm_id'], 'product_code' => (string) $e['product_code']], $e['item'], 0, null)
                + (!empty($e['age_due']) ? ['age_due' => true] : [])
                + (!empty($e['wording']) ? ['wording' => true, 'wording_from_version' => (int) ($e['current_version'] ?? 0)] : [])
                + (($e['why'] ?? '') === 'missing' ? ['completion' => true] : []);
        }
        return $out;
    }

    /**
     * Build the flat work-items list the parallel workers consume.
     *
     * For each eligible FG: one base work item per language plus one
     * alias-branded work item per deduplicated alias per language, and
     * one work item per private label item (all languages; audit #54);
     * with a blank company emergency phone only private-label items
     * (audit #68).
     * For each eligible resale RM: one base work item under the RM's
     * own code plus one alias-branded work item per alias that points
     * at it via the resale path. Private label items made from a raw
     * material (migration 077) are not emitted here: they have a planner of
     * their own (computeRawMaterialPrivateLabels(),
     * rawMaterialPrivateLabelWorkItems()) and never follow a resale sheet.
     *
     * Version numbers are pre-computed per item so concurrent workers
     * don't race on MAX(version) lookups.
     *
     * Kept public + static so the CMS sync cron can reuse the same
     * item shape without duplicating the build logic — both callers
     * feed the output straight into publish-worker.php.
     *
     * $incompleteFgs / $incompleteResale (computeEligible*()['incomplete'])
     * add the items that complete a current version in its missing
     * languages (completionItems()). The list is built once per job; the
     * order of items here does not matter, planWorkerBatches() sets it.
     *
     * 2-year republish (owner, 2026-12-15): the items of an 'age_due' source
     * carry 'age_due' => true (the worker's change summary and audit data).
     * With a blank company phone an age_due finished good emits nothing, not
     * even its private-label items: its base sheet is not written, so it would
     * still be due next hour and its private labels would be republished
     * every hour.
     *
     * Global hazard rules (2026-12-22, migration 078): the items of a
     * finished good a rule change brings ('hazard_rules' entry) carry
     * 'hazard_rules' => true (RULE_CHANGE_SUMMARY on its base and alias
     * sheets, and after the other products in each language pass). With a
     * blank company phone it emits nothing either, for the same reason.
     */
    public static function buildWorkItems(
        Database $db,
        array $eligibleFgs,
        array $eligibleResaleItems,
        array $languages,
        array $incompleteFgs = [],
        array $incompleteResale = []
    ): array {
        $workItems = [];
        // Audit #68 — a blank company emergency phone blocks every standard,
        // alias and resale sheet (they print it) but not private-label sheets,
        // which print the manufacturer's own number. With it blank only the
        // private-label items are emitted, against the latest PUBLISHED base
        // version (this run publishes no new base version).
        $companyPhoneError = \SDS\Services\SDSReadinessService::companyEmergencyPhoneErrorFromDb($db);
        $baseLanguages     = $companyPhoneError === null ? $languages : [];

        foreach ($eligibleFgs as $fg) {
            if ($companyPhoneError !== null && !empty($fg['age_due'])) {
                continue;   // 2-year republish waits for the company phone (no hourly private-label loop)
            }
            if ($companyPhoneError !== null && !empty($fg['hazard_rules'])) {
                continue;   // so does a global hazard rule change (migration 078): same loop otherwise
            }
            if ($companyPhoneError !== null && !empty($fg['wording'])) {
                continue;   // and an SDS Wording republish (080)
            }
            $firstItem = count($workItems);
            $age     = !empty($fg['age_due']) ? ['age_due' => true] : [];
            $aliases = $companyPhoneError !== null ? [] : self::deduplicateAliasesByBaseCode($db->fetchAll(
                "SELECT id, customer_code, description, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code",
                [$fg['product_code']]
            ));

            $lastVersion = $db->fetch(
                "SELECT MAX(version) AS max_ver FROM sds_versions WHERE finished_good_id = ? AND alias_id IS NULL",
                [$fg['id']]
            );
            $nextVersion = ((int) ($lastVersion['max_ver'] ?? 0)) + 1;

            foreach ($baseLanguages as $lang) {
                $workItems[] = [
                    'id'           => $fg['id'],
                    'product_code' => $fg['product_code'],
                    'language'     => $lang,
                    'version'      => $nextVersion,
                ] + $age;
            }

            foreach ($aliases as $alias) {
                // The group's next number, under the group's sheet owner (AliasPublisher::nextWrite():
                // numbered over every member, so a pack size that sorts first never restarts at v1).
                // The sheet prints the first member's description (dedupe row). Its source is this
                // finished good (the aliases of its code resolve to it).
                $next = \SDS\Services\AliasPublisher::nextWrite($alias, $db, null, ['fg' => (int) $fg['id'], 'rm' => null]);

                foreach ($languages as $lang) {
                    $workItems[] = [
                        'id'                => $fg['id'],
                        'product_code'      => $fg['product_code'],
                        'language'          => $lang,
                        'version'           => $next['version'],
                        'alias_id'          => $next['alias_id'],
                        'alias_code'        => $alias['customer_code'],
                        'alias_description' => $alias['description'],
                    ] + $age;
                }
            }

            // Private label items (active + auto_republish) of this FG: ONE work
            // item per item, covering every language (audit #54). The worker
            // publishes it through PrivateLabelPublisher::publishItemFromBase(),
            // which re-checks the shared-alias owner and the manufacturer gates
            // (emergency phone, name), assigns the version inside a transaction
            // and inserts all languages or none, so no version is pre-computed here.
            $plSourceVersion = $companyPhoneError === null
                ? $nextVersion
                : (int) (\SDS\Models\PrivateLabelItem::fgLatestBaseVersions([(int) $fg['id']])[(int) $fg['id']] ?? 0);
            $plError = $plSourceVersion > 0 ? null
                : 'Publish the base SDS for ' . $fg['product_code'] . ' first: it has no published version and the blank company emergency phone stops this run from publishing one';
            foreach (\SDS\Models\PrivateLabelItem::forFinishedGood((int) $fg['id'], true) as $pli) {
                $workItems[] = self::privateLabelWorkItem($fg, $pli, $plSourceVersion, $plError) + $age;
            }

            // Global hazard rules (migration 078): every item of a product a
            // rule change brings says so: the base and alias sheets' change
            // summary and audit data (the worker), and the order inside each
            // language pass (planWorkerBatches(): after the other products).
            // Private label documents keep their change summary. Each also
            // carries the current version the planner saw ('rule_from_version'):
            // the worker skips them all when a rule edited during the run gives
            // the product that version's outcome again (ruleChangeGone()).
            if (!empty($fg['hazard_rules'])) {
                for ($i = $firstItem, $n = count($workItems); $i < $n; $i++) {
                    $workItems[$i]['hazard_rules'] = true;
                    $workItems[$i]['rule_from_version'] = (int) ($fg['current_version'] ?? 0);
                }
            }
            // SDS Wording (080): change summary, audit data, order and the version
            // it was found on, as for a rule change (the worker's wordingChangeGone()).
            if (!empty($fg['wording'])) {
                for ($i = $firstItem, $n = count($workItems); $i < $n; $i++) {
                    $workItems[$i] += ['wording' => true, 'wording_from_version' => (int) ($fg['current_version'] ?? 0)];
                }
            }
        }

        foreach ($companyPhoneError === null ? $eligibleResaleItems : [] as $resale) {   // audit #68
            $rmId     = (int) $resale['rm_id'];
            $baseCode = (string) $resale['base_code'];
            $age      = (!empty($resale['age_due']) ? ['age_due' => true] : []) + (!empty($resale['wording']) ? ['wording' => true, 'wording_from_version' => (int) ($resale['current_version'] ?? 0)] : []);

            $lastVersion = $db->fetch(
                "SELECT MAX(version) AS max_ver FROM sds_versions
                 WHERE raw_material_id = ? AND alias_id IS NULL",
                [$rmId]
            );
            $nextVersion = ((int) ($lastVersion['max_ver'] ?? 0)) + 1;

            foreach ($languages as $lang) {
                $workItems[] = [
                    'type'         => 'resale',
                    'rm_id'        => $rmId,
                    'product_code' => $baseCode,
                    'language'     => $lang,
                    'version'      => $nextVersion,
                ] + $age;
            }

            // Aliases resolve to the base's lowest-id raw material only
            // (AliasResolver::findRawMaterialByBase); a sibling that is a
            // candidate for its own published sheet carries no alias items.
            $resaleAliases = ($resale['alias_representative'] ?? true) ? self::deduplicateAliasesByBaseCode($db->fetchAll(
                "SELECT id, customer_code, description, internal_code_base FROM aliases
                 WHERE internal_code_base = ?
                 ORDER BY customer_code",
                [$baseCode]
            )) : [];

            foreach ($resaleAliases as $alias) {
                $next = \SDS\Services\AliasPublisher::nextWrite($alias, $db, null, ['fg' => null, 'rm' => $rmId]);   // as for finished goods

                foreach ($languages as $lang) {
                    $workItems[] = [
                        'type'              => 'resale',
                        'rm_id'             => $rmId,
                        'product_code'      => $baseCode,
                        'language'          => $lang,
                        'version'           => $next['version'],
                        'alias_id'          => $next['alias_id'],
                        'alias_code'        => $alias['customer_code'],
                        'alias_description' => $alias['description'],
                    ] + $age;
                }
            }
        }

        // Missing languages of current versions (a stopped or killed run).
        // A blank company phone blocks these sheets like every other base sheet.
        if ($companyPhoneError === null) {
            foreach ($incompleteFgs as $fg) {
                array_push($workItems, ...self::completionItems($db, $fg, false, $languages));
            }
            foreach ($incompleteResale as $resale) {
                array_push($workItems, ...self::completionItems($db, $resale, true, $languages));
            }
        }

        return $workItems;
    }

    /**
     * Work items that complete one source's current version (an 'incomplete'
     * entry: version + missing languages):
     *  - base items for the missing languages, at that version;
     *  - alias items for every language in which the alias group has no
     *    sheet from that version's run (published since the version's first
     *    sheet), at the version that run gave the group, or the group's next
     *    one if it gave none (AliasPublisher::nextWrite(): every member's
     *    sheets count, written under the group's sheet owner); every
     *    language at the group's next one when aliasRepublishPlan() names
     *    the group ('source', 'new', 'code', 'number'). Only the alias
     *    sheets published from this source count (AliasPublisher::fromSource());
     *    a group with sheets but none from that run (left behind, aliasesBehind())
     *    is so published at its next number in every language;
     *  - for an FG, its active auto-republish private-label items that are
     *    not yet derived from this version in every configured language
     *    (including items never published, as a normal run would emit them).
     * An entry only left-behind alias groups brought ('catch_up_only',
     * 2026-12-22) gets just those groups ('aliases_behind'): its other alias
     * groups (one never published stays on demand) and its private label
     * items are left as they were.
     * Items carry 'completion' => true (counted in the runner's log), and
     * 'age_due' => true when the version is a 2-year republish (a finished
     * good whose version's first sheet has AGE_CHANGE_SUMMARY), and
     * 'hazard_rules' => true when it is a global hazard rule republish
     * (RULE_CHANGE_SUMMARY, migration 078).
     */
    private static function completionItems(Database $db, array $entry, bool $isResale, array $languages): array
    {
        $version = (int) $entry['version'];
        if ($isResale) {
            $srcId  = (int) $entry['rm_id'];
            $code   = (string) $entry['base_code'];
            $srcSql = 'raw_material_id = ? AND alias_id IS NULL';
            $base   = ['type' => 'resale', 'rm_id' => $srcId, 'product_code' => $code];
            $source = ['fg' => null, 'rm' => $srcId];
        } else {
            $srcId  = (int) $entry['id'];
            $code   = (string) $entry['product_code'];
            $srcSql = 'finished_good_id = ? AND alias_id IS NULL';
            $base   = ['id' => $srcId, 'product_code' => $code];
            $source = ['fg' => $srcId, 'rm' => null];
        }
        // The alias sheets published from this source (a re-pointed alias's older sheets of another product do not count).
        [$aliasSrcSql, $aliasSrcArgs] = \SDS\Services\AliasPublisher::sourceSql($source);

        // A 2-year republish stopped part-way (2026-12-16): the rest of that
        // version says so too ('age_due': change summary and audit data), read
        // from the version's first sheet. Resale sheets all carry the resale
        // change summary, so a resale completion stays plain.
        $age  = [];
        $rule = false;   // the same for a stopped global hazard rule run (RULE_CHANGE_SUMMARY, migration 078)
        if (!$isResale) {
            $firstSheet = $db->fetch(
                "SELECT change_summary FROM sds_versions WHERE {$srcSql} AND version = ? AND status = 'published' ORDER BY published_at ASC, id ASC LIMIT 1",
                [$srcId, $version]
            );
            if ((string) ($firstSheet['change_summary'] ?? '') === self::AGE_CHANGE_SUMMARY) {
                $age = ['age_due' => true];
            }
            $rule = (string) ($firstSheet['change_summary'] ?? '') === self::RULE_CHANGE_SUMMARY;
            if ((string) ($firstSheet['change_summary'] ?? '') === self::WORDING_CHANGE_SUMMARY) {
                $age = ['wording' => true];   // the same for a stopped SDS Wording republish (080)
            }
        }

        $items = [];
        foreach ($entry['missing'] as $lang) {
            $items[] = $base + ['language' => $lang, 'version' => $version, 'completion' => true] + $age;
        }

        // When this version's run began (currentVersionPublishedAt), the same
        // time the eligibility checks used.
        $since = $entry['since'] ?? $db->fetch(
            "SELECT MIN(published_at) AS t FROM sds_versions WHERE {$srcSql} AND version = ? AND status = 'published'",
            [$srcId, $version]
        )['t'] ?? null;

        $aliases = ($isResale && !($entry['alias_representative'] ?? true)) ? [] : self::deduplicateAliasesByBaseCode($db->fetchAll(
            "SELECT id, customer_code, description, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code",
            [$code]
        ));
        // Alias groups to publish again at their next version in every language (aliasRepublishPlan()):
        // no sheet yet since the group split, sheets that print another code, a newest sheet
        // numbered below an older one or level with another member's (then the group's per-language
        // maxima below mix two members' sheets and say nothing about this run), or a newest sheet
        // from another product (a re-pointed alias).
        $republish = $aliases === [] ? [] : self::aliasRepublishFor($db, $code, $source);
        // Only left-behind groups brought this source (2026-12-22): just those, matched by the
        // code their sheet prints (the planner's group keys are dedupeRows()'s, as here).
        $only   = !empty($entry['catch_up_only']);
        $behind = [];
        foreach ((array) ($entry['aliases_behind'] ?? []) as $printed) {
            $behind[mb_strtoupper((string) $printed)] = true;
        }
        foreach ($aliases as $alias) {
            if ($only && !isset($behind[mb_strtoupper((string) $alias['customer_code'])])) {
                continue;
            }
            $aliasId = (int) $alias['id'];   // the group's first member by code (the plan's key)
            // The group's sheet owner, its next number and its members (AliasPublisher::nextWrite()):
            // the group is judged and written as one, whichever member its sheets sit under.
            $next = \SDS\Services\AliasPublisher::nextWrite($alias, $db, null, $source);
            // Per language over every member: highest version and newest sheet, of this source,
            // deleted sheets left out (a deleted sheet is missing, as in aliasSheetData()).
            $langs = [];
            foreach ($db->fetchAll(
                "SELECT language, MAX(version) AS v, MAX(published_at) AS last FROM sds_versions
                 WHERE alias_id IN (" . implode(',', array_fill(0, count($next['ids']), '?')) . ") AND status = 'published' AND is_deleted = 0
                   AND {$aliasSrcSql}
                 GROUP BY language",
                array_merge($next['ids'], $aliasSrcArgs)
            ) as $r) {
                if ($r['last'] !== null) {
                    $langs[(string) $r['language']] = ['v' => (int) $r['v'], 'last' => (string) $r['last']];
                }
            }
            // By version, as the worker's superseded check: languages below the
            // version the run gave this alias group; if it gave none, the group's next one.
            $runVersion = 0;
            $todo = $since !== null ? self::aliasMissingLanguages($langs, (string) $since, $languages, $runVersion) : [];
            if ($runVersion === 0 || isset($republish[$aliasId])) {
                $runVersion = $next['version'];
                $todo       = $languages;
            }
            foreach ($todo as $lang) {
                $items[] = $base + [
                    'language'          => $lang,
                    'version'           => $runVersion,
                    'alias_id'          => $next['alias_id'],
                    'alias_code'        => $alias['customer_code'],
                    'alias_description' => $alias['description'],
                    'completion'        => true,
                ] + $age;
            }
        }

        if (!$isResale && !$only) {
            $plItems = \SDS\Models\PrivateLabelItem::forFinishedGood($srcId, true);
            $latest  = $plItems === [] ? [] : \SDS\Models\PrivateLabelItem::latestByItem(array_column($plItems, 'id'));
            foreach ($plItems as $pli) {
                // Only configured languages count; an item with none yet (the
                // stopped run never reached it) is published too, as a normal
                // run would have.
                $sources = [];
                foreach (array_intersect_key($latest[(int) $pli['id']] ?? [], array_flip($languages)) as $row) {
                    $sources[] = $row['source_fg_version'] ?? 0;
                }
                if ($sources === [] || min($sources) < $version) {
                    $items[] = self::privateLabelWorkItem(['id' => $srcId, 'product_code' => $code], $pli, $version, null)
                        + ['completion' => true] + $age;
                }
            }
        }

        if ($rule) {
            foreach ($items as $i => $item) {
                $items[$i]['hazard_rules'] = true;
            }
        }

        return $items;
    }

    /**
     * The highest version already published (not deleted) of the sheet a
     * base, resale or alias work item writes, in the item's language:
     * scripts/publish-worker.php skips the item when this is at or above the
     * item's version (a manual publish, or another run, wrote a newer sheet
     * since the work list was built; never write an older one). A deleted
     * sheet does not count (owner, 2026-12-15): that language is published
     * again. An alias item is judged over its whole group
     * (AliasPublisher::groupPublishedVersion(), 2026-12-17), as its version
     * was numbered (AliasPublisher::nextWrite()). Not for private label items.
     */
    public static function publishedVersionFor(array $item, Database $db): int
    {
        $lang = (string) $item['language'];
        if (isset($item['alias_id'])) {
            return \SDS\Services\AliasPublisher::groupPublishedVersion((int) $item['alias_id'], $lang, $db);
        }
        $row = (($item['type'] ?? null) === 'resale')
            ? $db->fetch("SELECT MAX(version) AS v FROM sds_versions WHERE raw_material_id = ? AND alias_id IS NULL AND language = ? AND status = 'published' AND is_deleted = 0", [(int) $item['rm_id'], $lang])
            : $db->fetch("SELECT MAX(version) AS v FROM sds_versions WHERE finished_good_id = ? AND alias_id IS NULL AND language = ? AND status = 'published' AND is_deleted = 0", [(int) $item['id'], $lang]);
        return (int) ($row['v'] ?? 0);
    }

    /**
     * One bulk work item for a private label item (audit #54), covering every
     * language. DB-free. The identity is resolved only for the worker's error
     * strings: PrivateLabelPublisher re-resolves it at publish time.
     * $fg: the source, a finished good (id, product_code) or, for an item made
     * from a raw material (migration 077), ['id' => 0, 'rm_id', 'product_code']:
     * the item then carries rm_id (source_fg_version 0, no base sheet).
     */
    public static function privateLabelWorkItem(array $fg, array $pli, int $sourceFgVersion, ?string $plError): array
    {
        $identity = \SDS\Services\PrivateLabelPublisher::resolveIdentity($pli);
        return [
            'type'              => 'private_label',
            'id'                => (int) $fg['id'],
            'product_code'      => (string) $fg['product_code'],
            'language'          => 'all',
            'version'           => 0,   // assigned by PrivateLabelPublisher inside its transaction
            'source_fg_version' => $sourceFgVersion,
            'pl_item_id'        => (int) $pli['id'],
            'manufacturer_id'   => (int) $pli['manufacturer_id'],
            'pl_code'           => $identity['code'],
            'pl_source'         => $identity['source'],
            'pl_error'          => $plError,
        ] + (!empty($fg['rm_id']) ? ['rm_id' => (int) $fg['rm_id']] : []);
    }

    /**
     * POST /admin/bulk-publish/start — Begin bulk publish with parallel workers.
     *
     * The work list has one item per (source, language) PDF; planWorkerBatches()
     * keeps each source on one worker and orders every worker's batch by
     * language, English first.
     */
    public function start(): void
    {
        if (!can_edit('bulk_publish')) {
            $this->jsonResponse(['error' => 'Forbidden'], 403);
            return;
        }
        CSRF::validateRequest();

        $userId  = current_user_id();
        $jobId   = BulkPublishQueue::enqueue('manual', $userId);

        // Flush JSON response before spawning the background runner so
        // the admin UI doesn't block on FPM until the orchestrator exits.
        $this->jsonResponse(['job_id' => $jobId]);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        // Spawn cron/bulk-publish.php as a detached background process.
        // The script enqueue+drain logic handles everything from here:
        //   - If no runner is active, it acquires the lock and runs our job.
        //   - If a runner is active (cron mid-flight, or another manual
        //     click), it exits cleanly and the active runner picks up our
        //     pending row when it finishes the current job.
        //
        // setsid + </dev/null detaches from the FPM child so the process
        // survives request teardown, same pattern the worker spawn uses.
        $basePath = App::basePath();
        $logFile  = $basePath . '/storage/logs/cms-sync.log';
        $cmd = sprintf(
            'setsid %s %s --triggered-by=manual --user-id=%s < /dev/null >> %s 2>&1 &',
            escapeshellarg(php_cli_binary()),
            escapeshellarg($basePath . '/cron/bulk-publish.php'),
            escapeshellarg((string) (int) $userId),
            escapeshellarg($logFile)
        );
        exec($cmd);
    }

    /**
     * GET /bulk-publish/queue — admin view of the publish-job queue.
     */
    public function queue(): void
    {
        if (!can_read('bulk_publish')) {
            redirect('/');
            return;
        }

        $db = Database::getInstance();
        $jobs = $db->fetchAll(
            "SELECT bpj.*, u.display_name AS user_name
             FROM bulk_publish_jobs bpj
             LEFT JOIN users u ON u.id = bpj.triggered_by_user_id
             ORDER BY bpj.queued_at DESC
             LIMIT 50"
        );

        // Active worker count — helps the admin confirm a dead runner
        // if a 'running' job has been sitting idle with no workers.
        $activeWorkers = 0;
        $psOutput = @shell_exec("pgrep -af 'scripts/publish-worker\\.php' 2>/dev/null");
        if (is_string($psOutput) && $psOutput !== '') {
            $activeWorkers = count(array_filter(explode("\n", trim($psOutput))));
        }

        view('admin/bulk-publish-queue', [
            'pageTitle'     => 'Bulk Publish Queue',
            'jobs'          => $jobs,
            'activeWorkers' => $activeWorkers,
        ]);
    }

    /**
     * GET /bulk-publish/queue/{id}/status — JSON status for live polling.
     */
    public function queueStatus(string $id): void
    {
        if (!can_edit('bulk_publish')) {
            $this->jsonResponse(['error' => 'Forbidden'], 403);
            return;
        }

        $db  = Database::getInstance();
        $job = $db->fetch(
            "SELECT * FROM bulk_publish_jobs WHERE id = ?",
            [(int) $id]
        );
        if (!$job) {
            $this->jsonResponse(['error' => 'Job not found'], 404);
            return;
        }
        $this->jsonResponse(['job' => $job]);
    }

    /**
     * POST /bulk-publish/queue/{id}/dismiss — cancel a pending job.
     *
     * Safe: just marks the row failed so the drainer skips it. No
     * processes to kill because pending jobs aren't running yet.
     */
    public function dismissQueued(string $id): void
    {
        if (!can_edit('bulk_publish')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/bulk-publish/queue');
            return;
        }
        CSRF::validateRequest();

        $db  = Database::getInstance();
        $job = $db->fetch("SELECT id, status FROM bulk_publish_jobs WHERE id = ?", [(int) $id]);
        if (!$job) {
            $_SESSION['_flash']['error'] = 'Job not found.';
            redirect('/bulk-publish/queue');
            return;
        }
        if ($job['status'] !== 'pending') {
            $_SESSION['_flash']['error'] = 'Only pending jobs can be dismissed. Use "Force fail" for running jobs.';
            redirect('/bulk-publish/queue');
            return;
        }

        $db->update('bulk_publish_jobs', [
            'status'        => 'failed',
            'completed_at'  => \SDS\Services\PublishClock::nowUtc(),
            'error_message' => 'Dismissed from queue by admin (' . (current_user_id() ?? '?') . ')',
        ], 'id = ?', [(int) $id]);

        AuditService::log('bulk_publish_job', $id, 'dismiss');
        $_SESSION['_flash']['success'] = "Job #{$id} dismissed from the queue.";
        redirect('/bulk-publish/queue');
    }

    /**
     * POST /bulk-publish/queue/{id}/force-fail — force-fail a stuck
     * running job and kill any orphaned worker processes.
     *
     * Use when a 'running' row has been sitting with no active workers
     * (runner crashed) or when workers are hung and should be stopped.
     */
    public function forceFailQueued(string $id): void
    {
        if (!can_edit('bulk_publish')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/bulk-publish/queue');
            return;
        }
        CSRF::validateRequest();

        $db  = Database::getInstance();
        $job = $db->fetch("SELECT id, status FROM bulk_publish_jobs WHERE id = ?", [(int) $id]);
        if (!$job) {
            $_SESSION['_flash']['error'] = 'Job not found.';
            redirect('/bulk-publish/queue');
            return;
        }
        if ($job['status'] !== 'running') {
            $_SESSION['_flash']['error'] = 'Only running jobs can be force-failed.';
            redirect('/bulk-publish/queue');
            return;
        }

        // Kill any surviving worker processes. SIGTERM gives each worker
        // a chance to finish its current item cleanly before exiting.
        @shell_exec("pkill -SIGTERM -f 'scripts/publish-worker\\.php' 2>/dev/null");

        $db->update('bulk_publish_jobs', [
            'status'        => 'failed',
            'completed_at'  => \SDS\Services\PublishClock::nowUtc(),
            'error_message' => 'Force-failed from queue by admin (' . (current_user_id() ?? '?') . '); workers sent SIGTERM',
        ], 'id = ?', [(int) $id]);

        AuditService::log('bulk_publish_job', $id, 'force_fail');
        $_SESSION['_flash']['warning'] = "Job #{$id} force-failed. Any orphaned worker processes were sent SIGTERM — verify with `pgrep -af publish-worker`.";
        redirect('/bulk-publish/queue');
    }

    /**
     * POST /admin/bulk-publish/stop/{token} — signal all in-flight workers
     * to stop after their current item. Writes a stop-flag file that every
     * worker polls at the top of each iteration; on observing it the
     * worker writes its final progress and exits cleanly.
     *
     * Already-completed items stay — this is a soft cancel, not a rollback.
     */
    public function stop(string $token): void
    {
        if (!can_edit('bulk_publish')) {
            $this->jsonResponse(['error' => 'Forbidden'], 403);
            return;
        }
        CSRF::validateRequest();

        $token = preg_replace('/[^a-f0-9]/', '', $token);
        if ($token === '') {
            $this->jsonResponse(['error' => 'Invalid token.'], 400);
            return;
        }

        $flagPath = App::basePath() . self::PROGRESS_DIR . '/publish_stop_' . $token . '.flag';
        if (!is_dir(dirname($flagPath))) {
            @mkdir(dirname($flagPath), 0755, true);
        }
        @file_put_contents($flagPath, date('c') . ' stop requested by user ' . (int) current_user_id() . "\n");

        AuditService::log('sds_bulk_publish', $token, 'stop_requested', [
            'user_id' => current_user_id(),
        ]);

        $this->jsonResponse(['stopped' => true]);
    }

    /** Seconds without progress before we declare workers crashed. */
    private const STALL_TIMEOUT = 60;

    /**
     * GET /admin/bulk-publish/progress/{token} — Aggregate worker progress.
     */
    public function progress(string $token): void
    {
        if (!can_edit('bulk_publish')) {
            $this->jsonResponse(['error' => 'Forbidden'], 403);
            return;
        }

        $token       = preg_replace('/[^a-f0-9]/', '', $token);
        $progressDir = App::basePath() . self::PROGRESS_DIR;
        $manifestFile = $progressDir . '/publish_manifest_' . $token . '.json';

        if (!file_exists($manifestFile)) {
            // Fall back to master file for initial poll before manifest is written
            $masterFile = $progressDir . '/publish_progress_' . $token . '.json';
            if (file_exists($masterFile)) {
                $data = json_decode(file_get_contents($masterFile), true);
                $this->jsonResponse($data ?: ['error' => 'Invalid progress data.']);
                return;
            }
            $this->jsonResponse(['error' => 'Progress not found.'], 404);
            return;
        }

        $manifest = json_decode(file_get_contents($manifestFile), true);
        if (!$manifest) {
            $this->jsonResponse(['error' => 'Invalid manifest.']);
            return;
        }

        $totalItems     = (int) $manifest['total'];
        $totalProcessed = 0;
        $totalPublished = 0;
        $totalFailed    = 0;
        $allErrors      = [];
        $allComplete    = true;
        $workerFiles    = $manifest['worker_files'] ?? [];
        $logFiles       = $manifest['log_files'] ?? [];
        $stalledWorkers = 0;
        $now            = time();

        foreach ($workerFiles as $idx => $workerFile) {
            if (!file_exists($workerFile)) {
                $allComplete = false;
                // Worker never wrote progress — check if its log exists (crashed on startup)
                if (isset($logFiles[$idx]) && file_exists($logFiles[$idx])
                    && filesize($logFiles[$idx]) > 0
                    && $now - filemtime($logFiles[$idx]) > self::STALL_TIMEOUT) {
                    $stalledWorkers++;
                }
                continue;
            }
            $wData = json_decode(file_get_contents($workerFile), true);
            if (!$wData) {
                $allComplete = false;
                continue;
            }

            $totalProcessed += (int) ($wData['processed'] ?? 0);
            $totalPublished += (int) ($wData['published'] ?? 0);
            $totalFailed    += (int) ($wData['failed'] ?? 0);
            $allErrors       = array_merge($allErrors, $wData['errors'] ?? []);

            if (empty($wData['complete'])) {
                $allComplete = false;
                // Detect stalled worker: progress file not updated recently
                if ($now - filemtime($workerFile) > self::STALL_TIMEOUT) {
                    $stalledWorkers++;
                }
            }
        }

        $percent = $totalItems > 0 ? round(($totalProcessed / $totalItems) * 100, 1) : 0;

        // Workers crashed — treat as finished with errors
        $crashed = !$allComplete && $stalledWorkers > 0
            && $stalledWorkers >= count(array_filter($workerFiles, function ($f) {
                if (!file_exists($f)) return true;
                $d = json_decode(file_get_contents($f), true);
                return !$d || empty($d['complete']);
            }));

        if ($allComplete || $crashed) {
            // Collect worker log output for display
            $workerLogs = self::collectWorkerLogs($logFiles);

            $summary = $totalPublished . ' PDFs published';
            if ($totalFailed > 0) {
                $summary .= ', ' . $totalFailed . ' failed';
            }
            if ($crashed) {
                $summary .= ' (' . $stalledWorkers . ' worker(s) crashed)';
            }

            $response = [
                'current'     => $allComplete ? $totalItems : $totalProcessed,
                'total'       => $totalItems,
                'percent'     => $allComplete ? 100 : $percent,
                'message'     => ($crashed ? 'Bulk publish stopped — ' : 'Bulk publish complete! ') . $summary . '.',
                'complete'    => true,
                'error'       => $crashed,
                'published'   => $totalPublished,
                'failed'      => $totalFailed,
                'errors'      => $allErrors,
                'worker_logs' => $workerLogs,
            ];

            // Kept for the SDS Not Sent email (migration 069).
            \SDS\Services\PublishFailureLog::record(Database::getInstance(), $allErrors);

            // Clean up progress/manifest/stop-flag files (keep logs when
            // there were problems so operators can diagnose).
            foreach ($workerFiles as $wf) {
                @unlink($wf);
            }
            @unlink($manifestFile);
            @unlink($manifest['master_file'] ?? '');
            @unlink(App::basePath() . self::PROGRESS_DIR . '/publish_stop_' . $token . '.flag');

            // Clean up log files only if everything succeeded
            if (!$crashed && $totalFailed === 0) {
                foreach ($logFiles as $lf) {
                    @unlink($lf);
                }
            }

            AuditService::log('sds_bulk_publish', '0', $crashed ? 'crashed' : 'complete', [
                'published' => $totalPublished,
                'failed'    => $totalFailed,
                'crashed'   => $stalledWorkers,
            ]);

            $this->jsonResponse($response);
            return;
        }

        $this->jsonResponse([
            'current'  => $totalProcessed,
            'total'    => $totalItems,
            'percent'  => $percent,
            'message'  => 'Publishing... ' . $totalProcessed . '/' . $totalItems
                . ' (' . count($workerFiles) . ' workers)',
            'complete' => false,
            'error'    => false,
        ]);
    }

    /**
     * Read non-empty worker log files and return their contents keyed by worker index.
     */
    private static function collectWorkerLogs(array $logFiles): array
    {
        $logs = [];
        foreach ($logFiles as $idx => $logFile) {
            if (!file_exists($logFile)) {
                continue;
            }
            $content = file_get_contents($logFile);
            if ($content !== false && trim($content) !== '') {
                // Cap per-worker log at 4 KB to keep the JSON response reasonable
                if (strlen($content) > 4096) {
                    $content = '...(truncated)...' . "\n" . substr($content, -4096);
                }
                $logs['Worker ' . $idx] = $content;
            }
        }
        return $logs;
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /**
     * Deduplicate alias rows (of one internal base) to one per alias group:
     * the alias code without its pack size (pack extension list, owner
     * 2026-12-17; it was the code before the first hyphen).
     *
     * Returns one row per group, using the first occurrence's id and
     * description, with customer_code set to the code the group's sheet
     * prints (AliasPublisher::dedupeRows()).
     */
    public static function deduplicateAliasesByBaseCode(array $rows): array
    {
        return \SDS\Services\AliasPublisher::dedupeRows($rows);
    }

    private function jsonResponse(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($data);
    }
}
