<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;

/**
 * AliasPublisher — an alias's OWN published SDS (audit #53 / #60, owner decision Q9).
 *
 * An alias sheet is the base product's (or resale raw material's) sheet with
 * the alias's code without its pack size (printedCode(): the pack extension
 * list, PackExtensions) and description in Section 1, the footer and the PDF
 * Title. Pack sizes of one alias (BK1080-2G, BK1080-5G) share ONE sheet,
 * written under one alias id of the group and numbered over the whole
 * group by every publisher (nextWrite()), so every lookup goes by the
 * group. Older sheets may sit under other members. Two
 * alias codes of one product are two groups with their own sheets (owner,
 * 2026-12-17: UV49-8500 and UV49-9800 both point at 2UG0188).
 *
 * Senders (SDS send queue, auto-send, shipped-SDS ZIP report) call
 * ensurePublished(): the group's newest published row per language, after
 * publishing the alias first (current data, same gates and steps as the
 * interactive alias publish) when a wanted language has no row or its PDF is
 * missing on disk, or the sheet prints another code (printsStaleCode()) or has
 * a lower number than an older sheet of the group, or the same number as
 * another member's sheet (newestIsNumberedLower()).
 * Senders never fall back to the base sheet, another alias's
 * sheet or a snapshot re-render.
 *
 * Only sheets published from the product the group resolves to NOW count
 * as its sheets (fromSource(), AliasResolver::sourceForBase(); reviewer,
 * 2026-12-17): the CMS sync can re-point an alias to another product
 * (ReplacedBy), and the old product's sheets keep the alias id. They are
 * never sent, never the group's newest sheet and never its sheet owner, so
 * the group is published from its current product (at send time and by bulk
 * publish's 'source' plan). They still count for the numbers (nextWrite(),
 * newestIsNumberedLower()), so numbers keep rising and a pack size's
 * customers never get a lower number than its old product's. The same
 * guard as PrivateLabelPublisher's R4.
 */
final class AliasPublisher
{
    /** @var array<int,string> alias id => publish error; a failing alias is tried once per process (cron runs). */
    private static array $failed = [];

    /** Configured sheet languages (config sds.supported_languages). */
    public static function languages(): array
    {
        $langs = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        return (is_array($langs) && $langs !== []) ? array_values(array_map(static fn($l): string => strtolower((string) $l), $langs)) : ['en'];
    }

    /**
     * Alias rows that share one sheet with $alias: the same internal_code_base
     * and the same code without its pack size (aliases.customer_code_base,
     * migration 074 = PackExtensions::strip(customer_code)): the pack sizes
     * of one alias code. UV49-8500-2G and UV49-9800-2G are two groups.
     *
     * Keyed on the alias's STORED customer_code_base (the CMS sync and Admin
     * > Settings keep it), not on strip() with the list this process read
     * when it started: a list saved while a cron run is going must not split
     * a group here (wrong representative, a v1 next to the group's v3).
     * strip() only when the stored value is blank or the alias has no id.
     * Before migration 074 (no column) the group is worked out from
     * customer_code with strip() (PackExtensions::hasBaseColumn()).
     */
    public static function group(array $alias, Database $db): array
    {
        $internal = (string) $alias['internal_code_base'];
        $code     = (string) ($alias['customer_code'] ?? '');
        if (!PackExtensions::hasBaseColumn($db)) {
            $key  = mb_strtoupper(PackExtensions::strip($code));
            $rows = array_values(array_filter(
                $db->fetchAll(
                    "SELECT id, customer_code, description, internal_code_base
                       FROM aliases
                      WHERE internal_code_base = ?
                      ORDER BY customer_code ASC, id ASC",
                    [$internal]
                ),
                static fn(array $r): bool => mb_strtoupper(PackExtensions::strip((string) $r['customer_code'])) === $key
            ));
            return $rows !== [] ? $rows : [$alias];
        }
        $rows = $db->fetchAll(
            "SELECT id, customer_code, description, internal_code_base
               FROM aliases
              WHERE internal_code_base = ?
                AND customer_code_base = COALESCE(NULLIF((SELECT own.customer_code_base FROM aliases own WHERE own.id = ?), ''), ?)
              ORDER BY customer_code ASC, id ASC",
            [$internal, (int) ($alias['id'] ?? 0), PackExtensions::strip($code)]
        );
        return $rows !== [] ? $rows : [$alias];
    }

    /**
     * The code printed on the alias group's sheet (and used in its file
     * names): the alias code without its pack size (PackExtensions::strip(),
     * the group's customer_code_base), e.g. UV49-9800 for UV49-9800-2G, R1055
     * for R1055-84, 56-330 for 56-330 (owner, 2026-12-17). Every member of a
     * group gives the same code. $alias needs customer_code; $db is unused
     * (kept for the callers).
     */
    public static function printedCode(array $alias, ?Database $db = null): string
    {
        return PackExtensions::strip((string) ($alias['customer_code'] ?? ''));
    }

    /**
     * The description printed on the alias group's sheet: that of the
     * group's first member by code (group()[0], the row dedupeRows() keeps),
     * whichever member the sheet is stored under or whose send triggers the
     * publish. Every publisher prints it (publish(), bulk publish, the SDS
     * page, SDS Update Required) and the SDS page heads each alias with it.
     * $alias needs id, customer_code and internal_code_base; $group when the
     * caller has it.
     */
    public static function printedDescription(array $alias, Database $db, ?array $group = null): string
    {
        $group ??= self::group($alias, $db);
        return (string) ($group[0]['description'] ?? $alias['description'] ?? '');
    }

    /**
     * Pure: one row per alias group of $rows (rows of ONE internal_code_base,
     * in the publishers' order), keyed by the code without its pack size
     * (PackExtensions::strip(), case ignored as MySQL compares
     * customer_code_base). Each kept row is the group's first row, with
     * customer_code set to the code its sheet prints and its own code kept in
     * member_code. Shared by the publishers' deduplicateAliasesByBaseCode().
     *
     * @param  list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function dedupeRows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[mb_strtoupper(PackExtensions::strip((string) $row['customer_code']))][] = $row;
        }
        $result = [];
        foreach ($groups as $members) {
            $first = $members[0];
            $first['member_code']   = (string) $first['customer_code'];
            $first['customer_code'] = PackExtensions::strip((string) $first['customer_code']);
            $first['member_ids']    = array_map(static fn(array $m): int => (int) ($m['id'] ?? 0), $members);   // every member of the group, in $rows' order
            $result[] = $first;
        }
        return $result;
    }

    /**
     * Pure: the version number of an alias group's next sheet: one above the
     * highest version written under ANY member of the group, 1 when the group
     * has none (owner, 2026-12-17). Every row counts (drafts and deleted
     * sheets too), as the publishers always counted per alias id. A pack
     * size that joins a group, or two groups that one pack extension list
     * change merges, continue the group's numbers, so the sheet written last
     * is always the highest version (latestPerLanguage() picks it). A group
     * may skip numbers it never published itself.
     *
     * @param list<int>      $groupIds   the group's alias ids (group())
     * @param array<int,int> $maxByAlias alias id => highest version under it
     */
    public static function nextGroupVersionFrom(array $groupIds, array $maxByAlias): int
    {
        $max = 0;
        foreach ($groupIds as $id) {
            $max = max($max, (int) ($maxByAlias[(int) $id] ?? 0));
        }
        return $max + 1;
    }

    /**
     * Pure: whether the alias group's newest sheet (highest sds_versions.id,
     * the one latestPerLanguage() sends) has a lower version than another of
     * its sheets, so a customer who had the higher number is now sent a lower
     * one (owner, 2026-12-17). Two ways this happens: sheets written before
     * 2026-12-17 were numbered per alias (a newest v1 under Y1711UV-3G next
     * to an older v3 under Y1711UV-50), or a pack extension list change
     * merged two groups whose newer sheets carry the lower number (v2 next
     * to v5). Also true when another member (not the newest sheet's) holds
     * a sheet with the same number or higher: two members' v1 (one from an
     * older product version) mix by language, so a language that is missing
     * or deleted under the newest sheet's member is sent the other member's
     * older sheet (reviewers, 2026-12-17). Such a group is published again at
     * its next number: bulk publish's plan ('number',
     * BulkPublishController::aliasRepublishPlan()) and before a send
     * (ensurePublished()). Once that sheet is written it is the newest and
     * the highest, and only its member holds that number, so nothing is due
     * again. Rows without alias_id count as one member. $otherMax: the
     * group's highest number from a product the alias pointed at before
     * (otherSourceHighest()); it counts as another member's, so a pack size
     * the CMS re-pointed into the group with v5 of its old product next to
     * the group's v2 makes the group publish again above it (reviewer,
     * 2026-12-17: else that pack size's customers got v2 after v5).
     *
     * @param list<array{id:int|string, version:int|string, alias_id?:int|string}> $rows the group's published, not deleted sheets (every language)
     */
    public static function newestIsNumberedLower(array $rows, int $otherMax = 0): bool
    {
        $newestId = 0;
        $newestV  = 0;
        $owner    = 0;
        $byMember = $otherMax > 0 ? [self::OTHER_SOURCE => $otherMax] : [];   // alias id => its highest version
        foreach ($rows as $r) {
            $v   = (int) ($r['version'] ?? 0);
            $aid = (int) ($r['alias_id'] ?? 0);
            $byMember[$aid] = max($byMember[$aid] ?? 0, $v);
            if ((int) ($r['id'] ?? 0) > $newestId) {
                $newestId = (int) $r['id'];
                $newestV  = $v;
                $owner    = $aid;
            }
        }
        return $newestId > 0 && self::numberedLower($newestV, $owner, $byMember);
    }

    /** numberedLower() member key for the sheets of another product (never an alias id). */
    public const OTHER_SOURCE = -1;

    /**
     * Pure: the rule of newestIsNumberedLower() for one group: its newest
     * sheet has version $newestV under member $owner; $highestByMember is
     * each member's highest version. True when the newest sheet's number is
     * below the group's highest, or another member reaches it.
     *
     * @param array<int,int> $highestByMember alias id => highest version
     */
    public static function numberedLower(int $newestV, int $owner, array $highestByMember): bool
    {
        foreach ($highestByMember as $aid => $v) {
            if ((int) $v > $newestV || ((int) $aid !== $owner && (int) $v >= $newestV)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Where and at which number the next sheet of $alias's group is written,
     * for every publisher of alias sheets (bulk publish work items and
     * completions, the SDS page, SDS Update Required, publish()):
     *  - alias_id: representativeId(), the member owning the group's newest
     *    published sheet from its current product (fromSource()), else the
     *    first member by code;
     *  - version:  nextGroupVersionFrom(), over every member's rows (from
     *    any product: numbers keep rising after a re-point);
     *  - ids:      the group's alias ids; group: its rows (group()).
     * $alias needs id, customer_code (a dedupeRows() row: member_code is
     * used) and internal_code_base. $source: the product the sheet is
     * published from, when the caller knows it (bulk publish), else
     * currentSource(). One query on top of group() ($group when the caller
     * has it) and the source.
     *
     * @param array{fg:?int, rm:?int}|false|null $source
     * @return array{alias_id:int, version:int, ids:list<int>, group:list<array<string,mixed>>}
     */
    public static function nextWrite(array $alias, Database $db, ?array $group = null, array|false|null $source = false): array
    {
        if (isset($alias['member_code'])) {
            $alias['customer_code'] = $alias['member_code'];
        }
        $group ??= self::group($alias, $db);
        $ids    = array_map(static fn(array $r): int => (int) $r['id'], $group);
        [$srcSql, $srcArgs] = self::sourceSql($source === false ? self::currentSource($alias, $db) : $source);
        $max    = [];   // alias id => highest version (every row)
        $newest = [];   // per member: its newest published row with a PDF from the current product (publishedRows())
        foreach ($db->fetchAll(
            "SELECT alias_id, MAX(version) AS v,
                    MAX(CASE WHEN status = 'published' AND is_deleted = 0 AND pdf_path IS NOT NULL AND pdf_path <> '' AND {$srcSql} THEN id END) AS newest_id
               FROM sds_versions
              WHERE alias_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
              GROUP BY alias_id",
            array_merge($srcArgs, $ids)
        ) as $r) {
            $max[(int) $r['alias_id']] = (int) $r['v'];
            if ($r['newest_id'] !== null) {
                $newest[] = ['id' => (int) $r['newest_id'], 'alias_id' => (int) $r['alias_id']];
            }
        }
        return [
            'alias_id' => self::representativeId($group, $newest),
            'version'  => self::nextGroupVersionFrom($ids, $max),
            'ids'      => $ids,
            'group'    => $group,
        ];
    }

    /** The version number of $alias's group's next sheet (nextWrite()). */
    public static function nextGroupVersion(array $alias, Database $db): int
    {
        return self::nextWrite($alias, $db)['version'];
    }

    /**
     * The highest version of the alias group of alias $aliasId published
     * (not deleted) in $language, over every member: bulk publish's worker
     * skips an alias item at or below it (a newer sheet of the group was
     * written since the work list was built). An alias row that is gone
     * counts its own rows.
     */
    public static function groupPublishedVersion(int $aliasId, string $language, Database $db): int
    {
        $alias = $db->fetch('SELECT id, customer_code, internal_code_base FROM aliases WHERE id = ?', [$aliasId]);
        $ids   = $alias !== null ? array_map(static fn(array $r): int => (int) $r['id'], self::group($alias, $db)) : [$aliasId];
        $args  = $ids;
        $args[] = $language;
        return (int) ($db->fetch(
            "SELECT MAX(version) AS v FROM sds_versions
              WHERE alias_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND language = ? AND status = 'published' AND is_deleted = 0",
            $args
        )['v'] ?? 0);
    }

    /**
     * Published sds_versions rows (PDF path set) of the alias group that
     * were published from the product the group resolves to now
     * (fromSource(); $source when the caller has it, else currentSource()).
     * Sheets of a product the alias pointed at before are left out.
     */
    public static function publishedRows(array $alias, Database $db, array|false|null $source = false): array
    {
        return self::fromSourceRows(self::groupSheets($alias, $db), $source === false ? self::currentSource($alias, $db) : $source);
    }

    /** Published sds_versions rows (PDF path set) of the alias group, from any source (publishedRows() keeps the current one's). */
    public static function groupSheets(array $alias, Database $db): array
    {
        $ids = array_map(static fn(array $r): int => (int) $r['id'], self::group($alias, $db));
        $ph  = implode(',', array_fill(0, count($ids), '?'));
        // Not snapshot_json: callers need the row's version, language and
        // PDF, and the snapshot is tens of KB per row (2026-12-14).
        return $db->fetchAll(
            "SELECT " . SDSAutoSendService::SHEET_COLUMNS . " FROM sds_versions
              WHERE alias_id IN ({$ph}) AND status = 'published' AND is_deleted = 0
                AND pdf_path IS NOT NULL AND pdf_path <> ''",
            $ids
        );
    }

    /**
     * Where $alias's group's sheets must come from now: the finished good or
     * resale raw material its internal_code_base resolves to
     * (AliasResolver::sourceForBase()); null when it resolves to nothing.
     *
     * @return array{fg:?int, rm:?int}|null
     */
    public static function currentSource(array $alias, Database $db): ?array
    {
        return AliasResolver::sourceForBase((string) ($alias['internal_code_base'] ?? ''), $db);
    }

    /**
     * Pure: sheet $row (finished_good_id, raw_material_id) was published from
     * $source: a formula alias's rows carry the finished good's id, a resale
     * alias's rows the raw material's id and no finished good. False for a
     * null source (the alias resolves to nothing: no sheet is its own).
     *
     * @param array{fg:?int, rm:?int}|null $source
     */
    public static function fromSource(array $row, ?array $source): bool
    {
        if ($source === null) {
            return false;
        }
        if ($source['fg'] !== null) {
            return (int) ($row['finished_good_id'] ?? 0) === (int) $source['fg'];
        }
        return ($row['finished_good_id'] ?? null) === null && (int) ($row['raw_material_id'] ?? 0) === (int) $source['rm'];
    }

    /**
     * Pure: fromSource() as an SQL condition on sds_versions ($prefix: a
     * table alias with its dot) and its parameters.
     *
     * @param array{fg:?int, rm:?int}|null $source
     * @return array{0:string, 1:list<int>}
     */
    public static function sourceSql(?array $source, string $prefix = ''): array
    {
        if ($source === null) {
            return ['0 = 1', []];
        }
        if ($source['fg'] !== null) {
            return ["{$prefix}finished_good_id = ?", [(int) $source['fg']]];
        }
        return ["({$prefix}finished_good_id IS NULL AND {$prefix}raw_material_id = ?)", [(int) $source['rm']]];
    }

    /**
     * Pure: the rows of $rows published from $source (fromSource()).
     *
     * @param array{fg:?int, rm:?int}|null $source
     */
    public static function fromSourceRows(array $rows, ?array $source): array
    {
        return array_values(array_filter($rows, static fn(array $r): bool => self::fromSource($r, $source)));
    }

    /**
     * Pure: the group's newest sheet (highest sds_versions.id) of $all was
     * published from another product than $source: the alias was re-pointed
     * (and maybe back again) since. Its current product's sheets, if any,
     * are older than what was last written for the code, so it is published
     * again from the current product (ensurePublished(); bulk publish's
     * 'source').
     *
     * @param array{fg:?int, rm:?int}|null $source
     */
    public static function newestFromOtherSource(array $all, ?array $source): bool
    {
        $newestAll = 0;
        $newestCur = 0;
        foreach ($all as $r) {
            $id        = (int) ($r['id'] ?? 0);
            $newestAll = max($newestAll, $id);
            if (self::fromSource($r, $source)) {
                $newestCur = max($newestCur, $id);
            }
        }
        return $newestAll > $newestCur;
    }

    /**
     * Pure: the highest version among the rows of $all published from another
     * product than $source (0: none): newestIsNumberedLower()'s $otherMax.
     *
     * @param array{fg:?int, rm:?int}|null $source
     */
    public static function otherSourceHighest(array $all, ?array $source): int
    {
        $max = 0;
        foreach ($all as $r) {
            if (!self::fromSource($r, $source)) {
                $max = max($max, (int) ($r['version'] ?? 0));
            }
        }
        return $max;
    }

    /**
     * Pure: newest row per language (highest sds_versions.id = last inserted;
     * published_at mixed clocks across publishers before audit #59, so it is
     * not used). Restricted to and ordered by $languages when given.
     *
     * @return array<string,array> lang => row
     */
    public static function latestPerLanguage(array $rows, ?array $languages = null): array
    {
        usort($rows, static fn(array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
        $out = [];
        foreach ($rows as $r) {
            $lang = strtolower((string) ($r['language'] ?? ''));
            if ($lang !== '' && !isset($out[$lang])) {
                $out[$lang] = $r;
            }
        }
        if ($languages === null) {
            return $out;
        }
        $ordered = [];
        foreach ($languages as $l) {
            $l = strtolower((string) $l);
            if (isset($out[$l])) {
                $ordered[$l] = $out[$l];
            }
        }
        return $ordered;
    }

    /** Pure: the alias id every alias publish writes under (nextWrite()) — the member owning the newest published row (of the current product: the caller passes those), else the first by customer code (publishers' dedupe order). */
    public static function representativeId(array $groupRows, array $publishedRows): int
    {
        if ($publishedRows !== []) {
            usort($publishedRows, static fn(array $a, array $b): int => (int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
            return (int) $publishedRows[0]['alias_id'];
        }
        return (int) $groupRows[0]['id'];
    }

    /**
     * The alias's own published rows for $languages (null = all configured;
     * unconfigured codes are dropped), publishing it first when any wanted
     * language is missing or its PDF is gone from disk, or the group's sheet
     * prints another code or has a lower number than an older one, or the
     * group's newest sheet was published from another product (the alias
     * was re-pointed). Only sheets of the product the alias resolves to now
     * are sent (fromSource()); an alias that resolves to nothing has none,
     * so its publish is tried and refused with the reason (the senders queue
     * the shipment on SDSs Not Sent with it).
     *
     * @return array<string,array> lang => sds_versions row (PDF exists)
     * @throws SdsNotRequiredException the alias resolves to a resale raw material marked No SDS required (migration 064)
     * @throws \RuntimeException alias unknown / unresolvable / publish refused (message says why)
     */
    public static function ensurePublished(int $aliasId, ?int $userId, string $reason, Database $db, ?array $languages = null): array
    {
        $alias = $db->fetch('SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?', [$aliasId]);
        if ($alias === null) {
            throw new \RuntimeException('Alias #' . $aliasId . ' not found.');
        }
        // Migration 064: an alias that resolves to a resale raw material marked
        // "No SDS required" is never sent or zipped, not even a sheet published
        // before the flag was set, so this runs before the existing rows are
        // returned. A formula alias is never affected (the formula path wins).
        $res = AliasResolver::resolveByAliasId($aliasId);
        if ($res !== null && $res['type'] === 'resale' && \SDS\Models\RawMaterial::isSdsNotRequired((array) $res['rm'])) {
            throw new SdsNotRequiredException('Alias ' . PackExtensions::strip((string) $alias['customer_code']) . ': '
                . \SDS\Models\RawMaterial::sdsNotRequiredMessage((string) $res['rm']['internal_code']));
        }
        $configured = self::languages();
        $wanted = $languages === null
            ? $configured
            : array_values(array_intersect($configured, array_map(static fn($l): string => strtolower((string) $l), $languages)));
        if ($wanted === []) {
            return [];
        }

        // Sheets of the product the alias resolves to now; another product's are never sent (re-pointed alias).
        $source = AliasResolver::sourceOf($res);
        $all    = self::groupSheets($alias, $db);
        $rows   = self::fromSourceRows($all, $source);
        $have   = self::onDisk(self::latestPerLanguage($rows, $wanted));
        if (count($have) === count($wanted)) {
            // The sheet prints another code than the group prints now
            // (printsStaleCode()): a sheet of the old shared group (UV49-8500
            // and UV49-9800 shared one sheet that prints UV49 until 2026-12-17),
            // an old sheet that prints a pack size, or a pack extension list
            // changed on Admin > Settings. Or the group's newest sheet has a
            // lower number than an older one, or one at or below another
            // product's (newestIsNumberedLower(), as bulk publish's 'number'
            // plan): a customer would get a lower number than before. Publish it again under the group's code, at the
            // group's next number. When that is refused (a publish gate), the
            // existing sheet is sent as before: its chemistry is the group's.
            // Or the group's newest sheet came from another product (re-pointed
            // and back): this product's sheets are older than the code's last.
            if ($have === [] || (!self::newestIsNumberedLower($rows, self::otherSourceHighest($all, $source)) && !self::newestFromOtherSource($all, $source)
                && !self::printsStaleCode($alias, $have, $db))) {
                return $have;
            }
            if (isset(self::$failed[$aliasId])) {
                return $have;
            }
            try {
                self::publish($alias, $userId, $reason, $db);
            } catch (\Throwable $e) {
                self::$failed[$aliasId] = $e->getMessage();
                error_log('AliasPublisher: alias ' . (string) $alias['customer_code'] . ' sheet prints another code than ' . self::printedCode($alias)
                    . ', or a lower number than an older sheet, or another product came after it; republish refused: ' . $e->getMessage());
                return $have;
            }
            $fresh = self::onDisk(self::latestPerLanguage(self::publishedRows($alias, $db, $source), $wanted));
            return count($fresh) === count($wanted) ? $fresh : $have;
        }

        if (isset(self::$failed[$aliasId])) {
            throw new \RuntimeException(self::$failed[$aliasId]);
        }
        try {
            self::publish($alias, $userId, $reason, $db);
        } catch (\Throwable $e) {
            self::$failed[$aliasId] = $e->getMessage();
            throw new \RuntimeException($e->getMessage(), 0, $e);
        }

        $have = self::onDisk(self::latestPerLanguage(self::publishedRows($alias, $db, $source), $wanted));
        if (count($have) !== count($wanted)) {
            throw new \RuntimeException('Alias ' . PackExtensions::strip((string) $alias['customer_code'])
                . ' SDS still missing for: ' . implode(', ', array_map('strtoupper', array_diff($wanted, array_keys($have)))) . '.');
        }
        return $have;
    }

    /**
     * Publish the alias sheet in every configured language from CURRENT data —
     * the steps of SDSController::publishAliases / publishResaleAliases:
     * computeBase | computeBaseForResaleRawMaterial -> generateFromBase ->
     * publish gates -> createAliasVariant(printedCode()) -> stampPublishedVersion
     * -> PDFService::generate -> sds_versions + sds_generation_trace + audit.
     * Every language renders before any row is written.
     *
     * Gates (same as SDSController::publish and scripts/publish-worker.php):
     * inactive finished good (#69), company emergency phone (#2), trade-secret
     * Prop 65 constituent (#13 / Q4), missing federal hazard data (Q11) and
     * Section 14 "Not determined" (#27 / Q2 / Q3).
     *
     * @return int version number written
     */
    public static function publish(array $alias, ?int $userId, string $reason, Database $db): int
    {
        $code = self::printedCode($alias, $db);   // the alias code without its pack size (pack extension list)
        $res  = AliasResolver::resolveByAliasId((int) $alias['id']);
        if ($res === null) {
            throw new \RuntimeException("Alias {$code} does not resolve to a finished good with a current formula or to a resale raw material.");
        }
        if ($res['type'] === 'formula') {
            $inactiveError = SDSReadinessService::inactiveFinishedGoodError($res['fg']);
            if ($inactiveError !== null) {
                throw new \RuntimeException($inactiveError);
            }
        } else {
            // Resale import (2026-10-13): this path runs unattended (shipped-SDS
            // export, send queue), so a resale alias needs a reviewed raw
            // material with data, or one already published by hand.
            $resaleBlock = SDSReadinessService::resaleAutoPublishError((int) $res['rm']['id'], $db);
            if ($resaleBlock !== null) {
                throw new \RuntimeException("Alias {$code}: {$resaleBlock}");
            }
        }
        $phoneError = SDSReadinessService::companyEmergencyPhoneErrorFromDb($db);
        if ($phoneError !== null) {
            throw new \RuntimeException($phoneError);
        }

        $gen = new SDSGenerator();
        if ($res['type'] === 'formula') {
            $fgId = (int) $res['fg']['id'];
            $rmId = null;
            $base = $gen->computeBase($fgId);
        } else {
            $fgId = null;
            $rmId = (int) $res['rm']['id'];
            $base = $gen->computeBaseForResaleRawMaterial($rmId);
        }

        // The description of the group's first member by code, as bulk publish and the SDS page print it
        // (dedupeRows() keeps the first row): which member's send triggers the publish does not change
        // what the group's sheet says (reviewers, 2026-12-17: a later member's description reached the
        // earlier member's customers).
        $group       = self::group($alias, $db);
        $description = self::printedDescription($alias, $db, $group);

        $langData = [];
        foreach (self::languages() as $i => $lang) {
            $data = $gen->generateFromBase($base, $lang);
            if ($i === 0) {
                // Same gates, same order as scripts/publish-worker.php.
                $block = SDSReadinessService::tradeSecretProp65Error($data['prop65_result'] ?? ($base['prop65Result'] ?? []))
                    ?? SDSReadinessService::missingHazardDataError($data, $db);
                if ($block !== null) {
                    throw new \RuntimeException($block);
                }
            }
            // Finding #6: Section 14 overrides are stored per language → every language.
            $transportBlock = SDSReadinessService::transportNotDeterminedError($data);
            if ($transportBlock !== null) {
                throw new \RuntimeException($transportBlock);
            }
            $langData[$lang] = SDSGenerator::createAliasVariant($data, $code, $description);
        }

        // The group's next number, under the group's sheet owner (nextWrite(), as every alias publisher),
        // judged by the sheets of the product published here.
        $next      = self::nextWrite($alias, $db, $group, AliasResolver::sourceOf($res));
        $targetId  = $next['alias_id'];
        $version   = $next['version'];
        // Audit #59 clocks: printed effective date = today in the admin time
        // zone; published_at = UTC (same clock as raw_materials.updated_at).
        $effective = PublishClock::todayLocal();
        $now       = PublishClock::nowUtc();

        $pdf   = new PDFService();
        $paths = [];
        try {
            foreach ($langData as $lang => $d) {
                $langData[$lang] = SDSGenerator::stampPublishedVersion($d, $version, $effective);
                $paths[$lang]    = $pdf->generate($langData[$lang]);
            }
        } catch (\Throwable $e) {
            foreach ($paths as $p) {
                @unlink($p);
            }
            throw new \RuntimeException('Alias ' . $code . ' PDF generation failed: ' . $e->getMessage(), 0, $e);
        }

        $basePrefix = App::basePath() . '/';
        foreach ($langData as $lang => $d) {
            $versionId = $db->insert('sds_versions', [
                'finished_good_id' => $fgId,
                'raw_material_id'  => $rmId,
                'alias_id'         => $targetId,
                'language'         => $lang,
                'version'          => $version,
                'status'           => 'published',
                'effective_date'   => $effective,
                'published_by'     => $userId,
                'published_at'     => $now,
                'snapshot_json'    => SDSGenerator::snapshotJson($d),   // finding #70
                'pdf_path'         => str_replace($basePrefix, '', $paths[$lang]),
                'change_summary'   => $reason, // TEXT column
                'created_by'       => $userId,
            ]);
            $db->insert('sds_generation_trace', [
                'sds_version_id' => $versionId,
                'engine_version' => HazardEngine::ENGINE_VERSION,
                'trace_json'     => json_encode(array_merge($d['hazard_result']['trace'] ?? [], $d['voc_result']['trace'] ?? []), JSON_UNESCAPED_UNICODE),
            ]);
            AuditService::log('sds_version', $versionId, $fgId !== null ? 'publish_alias' : 'publish_resale_alias', [
                'finished_good_id' => $fgId,
                'raw_material_id'  => $rmId,
                'alias_id'         => $targetId,
                'alias_code'       => $alias['customer_code'],
                'language'         => $lang,
                'version'          => $version,
                'source'           => $reason,
            ]);
        }
        return $version;
    }

    /**
     * Whether any sheet among $rows (one per language) prints another code
     * than the group prints now (isStalePrintedCode()): UV49 on a sheet of
     * UV49-8500 (the old shared group), R1055-84 on an old sheet of R1055,
     * or a code the pack extension list no longer gives. Every row counts: a
     * bulk run stopped after English can leave the other languages at the
     * older code. Reads meta.product_code of those rows' snapshots (one query
     * over at most one row per language); a row without it (snapshot pruned)
     * is judged by its stored file name (fileStem()), else left alone.
     *
     * @param array<string,array> $rows lang => sds_versions row (ensurePublished())
     */
    public static function printsStaleCode(array $alias, array $rows, Database $db): bool
    {
        $ids = array_values(array_filter(array_map(static fn($r): int => (int) ($r['id'] ?? 0), $rows), static fn(int $id): bool => $id > 0));
        if ($ids === []) {
            return false;
        }
        $current = self::printedCode($alias, $db);
        $ph      = implode(',', array_fill(0, count($ids), '?'));
        foreach ($db->fetchAll("SELECT id, pdf_path, JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.product_code')) AS code FROM sds_versions WHERE id IN ({$ph})", $ids) as $row) {
            $printed = trim((string) ($row['code'] ?? ''));
            if ($printed === '' || strcasecmp($printed, 'null') === 0) {
                if (self::fileStemPrintsOtherCode((string) ($row['pdf_path'] ?? ''), $current)) {
                    return true;
                }
                continue;
            }
            if (self::isStalePrintedCode($printed, $current)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pure: $printed (the code a sheet prints) is not the group's current
     * code $current, compared without case after trimming (UV49 for
     * UV49-8500, R1055-84 for R1055). Unknown (blank) is not stale.
     */
    public static function isStalePrintedCode(string $printed, string $current): bool
    {
        $printed = trim($printed);
        $current = trim($current);
        return $printed !== '' && $current !== '' && strcasecmp($printed, $current) !== 0;
    }

    /**
     * Pure: the code part of a stored SDS file name (PDFService:
     * "{code}_v{n}[_{LANG}][_{k}].pdf", where {code} is sanitize_filename() of
     * the printed code), e.g. UV49 for .../UV49_v3_ESP.pdf. Null when the
     * name has another form (ad hoc previews, files stored before versioned
     * names): unknown.
     */
    public static function fileStem(string $pdfPath): ?string
    {
        $name = basename(str_replace('\\', '/', trim($pdfPath)));
        if (preg_match('/^(.+?)_v\d+(?:_[A-Za-z]{2,3})?(?:_\d+)?\.pdf$/i', $name, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    /**
     * Pure: the stored file of a sheet is named after another code than
     * $printedCode (fileStem() against sanitize_filename() of the code, case
     * ignored): the sheet prints that other code. False when the file name
     * says nothing (fileStem() null). Lets bulk publish find alias sheets
     * that print another code without reading snapshots.
     */
    public static function fileStemPrintsOtherCode(string $pdfPath, string $printedCode): bool
    {
        $stem = self::fileStem($pdfPath);
        return $stem !== null && trim($printedCode) !== ''
            && strcasecmp($stem, sanitize_filename(trim($printedCode))) !== 0;
    }

    /** Keep rows whose PDF exists on disk. */
    public static function onDisk(array $rows): array
    {
        $base = App::basePath() . '/';
        return array_filter($rows, static fn(array $r): bool => is_file($base . ltrim((string) $r['pdf_path'], '/')));
    }

    /* ------------------------------------------------------------------
     *  Alias SDSs a hand publish did not write (owner, 2026-12-22)
     *
     *  The SDS page and SDS Update Required publish the base SDS first and
     *  then each alias group. A group that fails (its PDF, an error) no
     *  longer stops the others or hides: the publish says which alias SDSs
     *  were not written, and what publishes them.
     * ----------------------------------------------------------------*/

    /** Names of the sheet languages in messages; another code is shown upper case. */
    public const LANGUAGE_NAMES = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];

    /**
     * One alias group a hand publish did not fully write: the code its sheet
     * prints, the languages not written ($missing) and 'bulk': bulk publish
     * catches them up once it may complete the product (withBulkBlock()
     * says when it cannot yet). True when it wrote some languages (the rest
     * are completed at that version: BulkPublishController::
     * aliasesIncomplete()) or the group already has a published sheet from
     * $source (its older sheet is left behind and published again at its
     * next number: BulkPublishController::aliasesBehind()). False for a
     * group never published from this product: it is published when it is
     * first sent (ensurePublished()). $groupIds: the group's alias ids when
     * the caller has them (nextWrite()['ids']). One query; never throws.
     *
     * @param list<string> $missing
     * @param list<int>|null $groupIds
     * @param array{fg:?int, rm:?int}|null $source
     * @return array{code: string, languages: list<string>, bulk: bool}
     */
    public static function unwrittenGroup(array $alias, array $missing, bool $wroteSome, ?array $groupIds, Database $db, ?array $source): array
    {
        $bulk = $wroteSome;
        if (!$bulk) {
            try {
                $ids = $groupIds ?? array_map(static fn(array $r): int => (int) $r['id'], self::group($alias, $db));
                [$srcSql, $srcArgs] = self::sourceSql($source);
                $bulk = $ids !== [] && $db->fetch(
                    "SELECT 1 AS x FROM sds_versions
                      WHERE alias_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") AND status = 'published' AND is_deleted = 0 AND {$srcSql}
                      LIMIT 1",
                    array_merge($ids, $srcArgs)
                ) !== null;
            } catch (\Throwable $e) {
                $bulk = true;   // not known: listed with the others
            }
        }
        // A dedupeRows() row already carries the printed code (its customer_code).
        $code = isset($alias['member_code']) ? (string) $alias['customer_code'] : self::printedCode($alias);
        return ['code' => $code, 'languages' => array_values(array_map('strval', $missing)), 'bulk' => $bulk];
    }

    /**
     * Owner, 2026-12-22: the unwrittenGroup() entries of one source's hand
     * publish, each 'bulk' entry with 'blocked' set when bulk publish cannot
     * catch it up yet: the reason (BulkPublishController::
     * aliasCatchUpBlock(): the hand publishers have no review gate, so the
     * product may be one bulk publish never completes), '' when that could
     * not be checked. Unchanged when bulk publish may complete the source.
     * Asks only when an entry has 'bulk'; $cache: aliasCatchUpBlock()'s, for
     * a caller with several products. Never throws.
     *
     * @param list<array{code: string, languages: list<string>, bulk: bool}> $groups
     * @param array{fg:?int, rm:?int} $source
     * @return list<array{code: string, languages: list<string>, bulk: bool, blocked?: string}>
     */
    public static function withBulkBlock(array $groups, Database $db, array $source, ?array &$cache = null): array
    {
        if (array_filter($groups, static fn (array $g): bool => !empty($g['bulk'])) === []) {
            return $groups;
        }
        try {
            $why = \SDS\Controllers\BulkPublishController::aliasCatchUpBlock($db, $source, $cache);
        } catch (\Throwable $e) {
            error_log('AliasPublisher::withBulkBlock: ' . $e->getMessage());
            $why = '';   // not known: the product is to be published again
        }
        if ($why === null) {
            return $groups;
        }
        foreach ($groups as $i => $g) {
            if (!empty($g['bulk'])) {
                $groups[$i]['blocked'] = $why;
            }
        }
        return $groups;
    }

    /**
     * Pure: the warning a hand publish shows for its unwrittenGroup()
     * entries, null when there are none: "These alias SDSs were not
     * published and the next bulk publish will publish them: ACME-CY1
     * (Spanish, French), BETA-4410 (all languages)."; for entries
     * withBulkBlock() marked 'blocked' (2026-12-22), "These alias SDSs were
     * not published and bulk publish cannot publish them yet (REASON):
     * DELTA-1 (all languages). Publish the product again once that is
     * fixed." (reason not known: "These alias SDSs were not published: ...
     * Publish the product again to write them."); and, for groups never
     * published from the product, "These alias SDSs were not published and
     * will be published when they are first sent: GAMMA-1." Languages in
     * the configured order ($languages), by name.
     *
     * @param list<array{code: string, languages: list<string>, bulk: bool, blocked?: string}> $groups
     * @param list<string> $languages the configured languages
     */
    public static function notPublishedWarning(array $groups, array $languages): ?string
    {
        $bulk    = [];
        $blocked = [];   // reason ('' = not known) => entries
        $first   = [];
        foreach ($groups as $g) {
            $missing = array_map(static fn($l): string => strtolower((string) $l), (array) ($g['languages'] ?? []));
            $named   = [];
            foreach ($languages as $l) {
                if (in_array(strtolower((string) $l), $missing, true)) {
                    $named[] = self::LANGUAGE_NAMES[strtolower((string) $l)] ?? strtoupper((string) $l);
                }
            }
            $which = ($named === [] || count($named) >= count($languages)) ? 'all languages' : implode(', ', $named);
            if (!empty($g['bulk']) && isset($g['blocked'])) {
                $blocked[(string) $g['blocked']][] = (string) $g['code'] . ' (' . $which . ')';
            } elseif (!empty($g['bulk'])) {
                $bulk[] = (string) $g['code'] . ' (' . $which . ')';
            } else {
                $first[] = (string) $g['code'];
            }
        }
        $out = [];
        if ($bulk !== []) {
            $out[] = 'These alias SDSs were not published and the next bulk publish will publish them: ' . implode(', ', $bulk) . '.';
        }
        foreach ($blocked as $why => $list) {
            $out[] = (string) $why === ''
                ? 'These alias SDSs were not published: ' . implode(', ', $list) . '. Publish the product again to write them.'
                : 'These alias SDSs were not published and bulk publish cannot publish them yet (' . $why . '): ' . implode(', ', $list)
                    . '. Publish the product again once that is fixed.';
        }
        if ($first !== []) {
            $out[] = 'These alias SDSs were not published and will be published when they are first sent: ' . implode(', ', $first) . '.';
        }
        return $out === [] ? null : implode(' ', $out);
    }
}
