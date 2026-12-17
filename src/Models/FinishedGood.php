<?php

declare(strict_types=1);

namespace SDS\Models;

use SDS\Core\Database;

/**
 * FinishedGood Model — products for which SDS documents are authored.
 *
 * Each finished good has a product_code, description, and family (ink type).
 * The search() method powers the SDS Lookup page with latest published SDS info.
 */
class FinishedGood
{
    /* ------------------------------------------------------------------
     *  Finders
     * ----------------------------------------------------------------*/

    /**
     * Find a finished good by primary key.
     */
    public static function findById(int $id): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT fg.*, u.display_name AS created_by_name
             FROM finished_goods fg
             LEFT JOIN users u ON u.id = fg.created_by
             WHERE fg.id = ?",
            [$id]
        );
    }

    /**
     * Find a finished good by its unique product code.
     */
    public static function findByProductCode(string $code): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT * FROM finished_goods WHERE product_code = ?",
            [$code]
        );
    }

    /* ------------------------------------------------------------------
     *  Listing & Pagination
     * ----------------------------------------------------------------*/

    /**
     * Return a paginated list of finished goods.
     *
     * Supported $filters:
     *   - search           (string)  partial match on product_code, description
     *   - family           (string)  exact match on family
     *   - is_active        (int)     0 or 1
     *   - page             (int)     default 1 (offset-based, ignored when keyset is used)
     *   - per_page         (int)     default 25, max 100
     *   - sort             (string)  column name, default 'product_code'
     *   - dir              (string)  'asc' or 'desc', default 'asc'
     *   - after_id         (int)     keyset pagination: last row's id
     *   - after_sort_value (string)  keyset pagination: last row's sort column value
     */
    public static function all(array $filters = []): array
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[]  = '(fg.product_code LIKE ? OR fg.description LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
        }

        if (!empty($filters['family'])) {
            $where[]  = 'fg.family = ?';
            $params[] = $filters['family'];
        }

        if (isset($filters['is_active'])) {
            $where[]  = 'fg.is_active = ?';
            $params[] = (int) $filters['is_active'];
        }

        $allowedSorts = ['id', 'product_code', 'description', 'family', 'created_at', 'updated_at'];
        $sort = in_array($filters['sort'] ?? '', $allowedSorts, true)
            ? $filters['sort']
            : 'product_code';
        $dir = strtolower($filters['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));

        // Keyset pagination: use (sort_col, id) cursor when provided
        $afterId        = isset($filters['after_id']) ? (int) $filters['after_id'] : null;
        $afterSortValue = $filters['after_sort_value'] ?? null;

        if ($afterId !== null && $afterSortValue !== null) {
            $cmp = $dir === 'ASC' ? '>' : '<';
            $where[]  = "(fg.`{$sort}`, fg.id) {$cmp} (?, ?)";
            $params[] = $afterSortValue;
            $params[] = $afterId;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // When using keyset pagination, no OFFSET is needed
        if ($afterId !== null && $afterSortValue !== null) {
            $sql = "SELECT fg.*, u.display_name AS created_by_name
                    FROM finished_goods fg
                    LEFT JOIN users u ON u.id = fg.created_by
                    {$whereSQL}
                    ORDER BY fg.`{$sort}` {$dir}, fg.id {$dir}
                    LIMIT {$perPage}";
        } else {
            $page   = max(1, (int) ($filters['page'] ?? 1));
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT fg.*, u.display_name AS created_by_name
                    FROM finished_goods fg
                    LEFT JOIN users u ON u.id = fg.created_by
                    {$whereSQL}
                    ORDER BY fg.`{$sort}` {$dir}, fg.id {$dir}
                    LIMIT {$perPage} OFFSET {$offset}";
        }

        return $db->fetchAll($sql, $params);
    }

    /**
     * Count finished goods matching the given filters.
     */
    public static function count(array $filters = []): int
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[]  = '(product_code LIKE ? OR description LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
        }

        if (!empty($filters['family'])) {
            $where[]  = 'family = ?';
            $params[] = $filters['family'];
        }

        if (isset($filters['is_active'])) {
            $where[]  = 'is_active = ?';
            $params[] = (int) $filters['is_active'];
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $row = $db->fetch("SELECT COUNT(*) AS cnt FROM finished_goods {$whereSQL}", $params);
        return (int) ($row['cnt'] ?? 0);
    }

    /* ------------------------------------------------------------------
     *  SDS Lookup Search
     * ----------------------------------------------------------------*/

    /**
     * Search finished goods for the SDS Lookup page.
     *
     * Priority ordering:
     *   1. Exact product_code match first
     *   2. Partial product_code match (LIKE)
     *   3. Full-text description match
     *
     * Each result includes the latest published SDS info per language.
     *
     * @return array  Rows with: product_code, description, family,
     *                latest_version, latest_date, has_en, has_es, has_fr, has_de
     */
    public static function search(string $term, int $limit = 50): array
    {
        $db   = Database::getInstance();
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $like = '%' . $term . '%';

        // Build a combined query using UNION to prioritize exact match,
        // then partial code match, then fulltext description match.
        // We use a relevance score to order the results.
        $sql = "
            SELECT fg.id, fg.product_code, fg.description, fg.family, fg.is_active,
                   sv_en.version AS latest_version_en,
                   sv_en.published_at AS latest_date_en,
                   sv_es.version AS latest_version_es,
                   sv_es.published_at AS latest_date_es,
                   sv_fr.version AS latest_version_fr,
                   sv_fr.published_at AS latest_date_fr,
                   sv_de.version AS latest_version_de,
                   sv_de.published_at AS latest_date_de,
                   CASE
                       WHEN fg.product_code = ? THEN 3
                       WHEN fg.product_code LIKE ? THEN 2
                       ELSE 1
                   END AS relevance
            FROM finished_goods fg
            LEFT JOIN (
                SELECT sv1.finished_good_id, sv1.version, sv1.published_at
                FROM sds_versions sv1
                INNER JOIN (
                    SELECT finished_good_id, MAX(version) AS max_ver
                    FROM sds_versions
                    WHERE status = 'published' AND language = 'en' AND is_deleted = 0
                    GROUP BY finished_good_id
                ) sv1_max ON sv1.finished_good_id = sv1_max.finished_good_id
                         AND sv1.version = sv1_max.max_ver
                         AND sv1.language = 'en'
                         AND sv1.status = 'published'
                         AND sv1.is_deleted = 0
            ) sv_en ON sv_en.finished_good_id = fg.id
            LEFT JOIN (
                SELECT sv2.finished_good_id, sv2.version, sv2.published_at
                FROM sds_versions sv2
                INNER JOIN (
                    SELECT finished_good_id, MAX(version) AS max_ver
                    FROM sds_versions
                    WHERE status = 'published' AND language = 'es' AND is_deleted = 0
                    GROUP BY finished_good_id
                ) sv2_max ON sv2.finished_good_id = sv2_max.finished_good_id
                         AND sv2.version = sv2_max.max_ver
                         AND sv2.language = 'es'
                         AND sv2.status = 'published'
                         AND sv2.is_deleted = 0
            ) sv_es ON sv_es.finished_good_id = fg.id
            LEFT JOIN (
                SELECT sv3.finished_good_id, sv3.version, sv3.published_at
                FROM sds_versions sv3
                INNER JOIN (
                    SELECT finished_good_id, MAX(version) AS max_ver
                    FROM sds_versions
                    WHERE status = 'published' AND language = 'fr' AND is_deleted = 0
                    GROUP BY finished_good_id
                ) sv3_max ON sv3.finished_good_id = sv3_max.finished_good_id
                         AND sv3.version = sv3_max.max_ver
                         AND sv3.language = 'fr'
                         AND sv3.status = 'published'
                         AND sv3.is_deleted = 0
            ) sv_fr ON sv_fr.finished_good_id = fg.id
            LEFT JOIN (
                SELECT sv4.finished_good_id, sv4.version, sv4.published_at
                FROM sds_versions sv4
                INNER JOIN (
                    SELECT finished_good_id, MAX(version) AS max_ver
                    FROM sds_versions
                    WHERE status = 'published' AND language = 'de' AND is_deleted = 0
                    GROUP BY finished_good_id
                ) sv4_max ON sv4.finished_good_id = sv4_max.finished_good_id
                         AND sv4.version = sv4_max.max_ver
                         AND sv4.language = 'de'
                         AND sv4.status = 'published'
                         AND sv4.is_deleted = 0
            ) sv_de ON sv_de.finished_good_id = fg.id
            WHERE fg.product_code = ?
               OR fg.product_code LIKE ?
               OR MATCH(fg.description) AGAINST(? IN BOOLEAN MODE)
            ORDER BY relevance DESC, fg.product_code ASC
            LIMIT ?
        ";

        // For BOOLEAN MODE, append * for prefix matching
        $ftTerm = $term . '*';

        $rows = $db->fetchAll($sql, [$term, $like, $term, $like, $ftTerm, $limit]);

        // Post-process: add convenience booleans
        foreach ($rows as &$row) {
            $row['has_en'] = $row['latest_version_en'] !== null;
            $row['has_es'] = $row['latest_version_es'] !== null;
            $row['has_fr'] = $row['latest_version_fr'] !== null;
            $row['has_de'] = $row['latest_version_de'] !== null;
            $row['latest_version'] = $row['latest_version_en'];
            $row['latest_date']    = $row['latest_date_en'];
            unset($row['relevance']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Return paginated finished goods with their latest published SDS info per language.
     *
     * If $searchTerm is provided, filters by product_code or description.
     * Results ordered by product_code ASC.
     *
     * @return array{rows: array, total: int}
     */
    public static function lookupAll(string $searchTerm = '', int $page = 1, int $perPage = 250): array
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if ($searchTerm !== '') {
            $where[]  = '(fg.product_code LIKE ? OR fg.description LIKE ?)';
            $like     = '%' . $searchTerm . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // Count total
        $countRow = $db->fetch(
            "SELECT COUNT(*) AS cnt FROM finished_goods fg {$whereSQL}",
            $params
        );
        $total = (int) ($countRow['cnt'] ?? 0);

        // Build paginated query with latest SDS version per language
        $offset = ($page - 1) * $perPage;

        // Latest version subquery (reusable for each language)
        $latestVersionJoin = function (string $alias, string $lang) {
            return "LEFT JOIN (
                SELECT sv.finished_good_id, sv.id AS sds_id, sv.version, sv.published_at
                FROM sds_versions sv
                INNER JOIN (
                    SELECT finished_good_id, MAX(version) AS max_ver
                    FROM sds_versions
                    WHERE status = 'published' AND language = '{$lang}' AND is_deleted = 0
                    GROUP BY finished_good_id
                ) mx ON sv.finished_good_id = mx.finished_good_id
                     AND sv.version = mx.max_ver
                     AND sv.language = '{$lang}'
                     AND sv.status = 'published'
                     AND sv.is_deleted = 0
            ) {$alias} ON {$alias}.finished_good_id = fg.id";
        };

        $sql = "SELECT fg.id, fg.product_code, fg.description, fg.family, fg.is_active,
                       sv_en.version AS ver_en, sv_en.published_at AS date_en, sv_en.sds_id AS sds_id_en,
                       sv_es.version AS ver_es, sv_es.published_at AS date_es, sv_es.sds_id AS sds_id_es,
                       sv_fr.version AS ver_fr, sv_fr.published_at AS date_fr, sv_fr.sds_id AS sds_id_fr,
                       sv_de.version AS ver_de, sv_de.published_at AS date_de, sv_de.sds_id AS sds_id_de
                FROM finished_goods fg
                {$latestVersionJoin('sv_en', 'en')}
                {$latestVersionJoin('sv_es', 'es')}
                {$latestVersionJoin('sv_fr', 'fr')}
                {$latestVersionJoin('sv_de', 'de')}
                {$whereSQL}
                ORDER BY fg.product_code ASC
                LIMIT {$perPage} OFFSET {$offset}";

        $rows = $db->fetchAll($sql, $params);

        // Post-process
        foreach ($rows as &$row) {
            $row['has_en'] = $row['ver_en'] !== null;
            $row['has_es'] = $row['ver_es'] !== null;
            $row['has_fr'] = $row['ver_fr'] !== null;
            $row['has_de'] = $row['ver_de'] !== null;
            // Overall latest version (English takes priority)
            $row['latest_version'] = $row['ver_en'] ?? $row['ver_es'] ?? $row['ver_fr'] ?? $row['ver_de'];
            $row['latest_date']    = $row['date_en'] ?? $row['date_es'] ?? $row['date_fr'] ?? $row['date_de'];
        }
        unset($row);

        return ['rows' => $rows, 'total' => $total];
    }

    /* ------------------------------------------------------------------
     *  Alias-based SDS Lookup
     * ----------------------------------------------------------------*/

    /**
     * The alias group of each alias row in $rows (keyed by alias_id), worked
     * out with one query instead of one per row: the code its sheet prints
     * (AliasPublisher::printedCode()), the description it prints (the first
     * member by code: AliasPublisher::printedDescription()) and the ids of
     * its members. A group is
     * the aliases with the same internal_code_base and the same stored code
     * without the pack size (customer_code_base, as the Lookup query groups
     * them and AliasPublisher::group() finds them; compared without case, as
     * MySQL does; aliasGroupKey()). An alias whose base matches no row is a
     * group of its own.
     *
     * @param  list<array<string,mixed>> $rows rows with alias_id, customer_code, internal_code_base
     * @return array<int,array{code:string, description:string, ids:list<int>, base:string}>
     */
    private static function aliasGroups(array $rows, Database $db): array
    {
        $bases = [];
        foreach ($rows as $row) {
            $bases[(string) $row['internal_code_base']] = true;
        }
        if ($bases === []) {
            return [];
        }
        $cols    = \SDS\Services\PackExtensions::hasBaseColumn($db) ? 'id, customer_code, customer_code_base, description, internal_code_base' : 'id, customer_code, description, internal_code_base';
        $members = [];
        $keyOf   = [];   // alias id => its group key
        foreach (array_chunk(array_keys($bases), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            // By code, as AliasPublisher::group(): the first member's description is the one printed.
            foreach ($db->fetchAll("SELECT {$cols} FROM aliases WHERE internal_code_base IN ({$marks}) ORDER BY customer_code ASC, id ASC", $chunk) as $a) {
                $key = self::aliasGroupKey($a);
                $keyOf[(int) $a['id']] = $key;
                $members[$key][] = ['id' => (int) $a['id'], 'code' => (string) $a['customer_code'], 'description' => (string) ($a['description'] ?? '')];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $code  = (string) $row['customer_code'];
            $key   = $keyOf[(int) $row['alias_id']] ?? self::aliasGroupKey($row);
            $group = $members[$key] ?? [['id' => (int) $row['alias_id'], 'code' => $code, 'description' => (string) ($row['alias_description'] ?? '')]];
            $out[(int) $row['alias_id']] = [
                'code'        => \SDS\Services\AliasPublisher::printedCode(['customer_code' => $code]),
                'description' => $group[0]['description'],
                'ids'         => array_column($group, 'id'),
                'base'        => (string) $row['internal_code_base'],
            ];
        }
        return $out;
    }

    /**
     * Pure: the key of an alias's group (aliasGroups()): its internal base
     * and its stored code without the pack size (customer_code_base), upper
     * case; PackExtensions::strip(customer_code) when the row has no stored
     * value (blank, or before migration 074).
     *
     * @param array<string,mixed> $alias customer_code, internal_code_base, customer_code_base (optional)
     */
    public static function aliasGroupKey(array $alias): string
    {
        $stored = trim((string) ($alias['customer_code_base'] ?? ''));
        $code   = $stored !== '' ? $stored : \SDS\Services\PackExtensions::strip((string) ($alias['customer_code'] ?? ''));
        return mb_strtoupper(trim((string) ($alias['internal_code_base'] ?? ''))) . "\0" . mb_strtoupper($code);
    }

    /**
     * The sheet of each alias group per language, with one query: the
     * group's newest published row with a PDF (highest sds_versions.id,
     * AliasPublisher::latestPerLanguage() over publishedRows()), the row
     * shipment emails, the Shipped SDS ZIP and the SDS page use. Not the
     * highest version of one member: sheets written before 2026-12-17 were
     * numbered per alias, so a group can hold a newest v1 under one member
     * next to an older v2 under another (since then every publisher numbers
     * over the group: AliasPublisher::nextWrite()). Only sheets published
     * from the product the group's code points at now count, as for the
     * senders (AliasPublisher::publishedRows()): a re-pointed alias does not
     * offer the old product's sheet. Sources in two queries for the page.
     *
     * @param  array<int,array{code:string, ids:list<int>, base:string}> $groups aliasGroups()
     * @return array<int,array<string,array<string,mixed>>> alias_id => lang => row (id, version, language, published_at)
     */
    private static function aliasGroupSheets(array $groups, Database $db): array
    {
        $ids = [];
        foreach ($groups as $g) {
            foreach ($g['ids'] as $id) {
                $ids[$id] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        $byAlias = [];
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($db->fetchAll(
                "SELECT id, alias_id, finished_good_id, raw_material_id, language, version, published_at
                   FROM sds_versions
                  WHERE alias_id IN ({$marks}) AND status = 'published' AND is_deleted = 0
                    AND pdf_path IS NOT NULL AND pdf_path <> ''",
                $chunk
            ) as $r) {
                $byAlias[(int) $r['alias_id']][] = $r;
            }
        }
        $sources = \SDS\Services\AliasResolver::sourcesForBases($db, array_values(array_unique(array_column($groups, 'base'))));
        $out = [];
        foreach ($groups as $aliasId => $g) {
            $sheets = [];
            foreach ($g['ids'] as $id) {
                foreach ($byAlias[$id] ?? [] as $r) {
                    $sheets[] = $r;
                }
            }
            $source        = $sources[\SDS\Services\AliasResolver::sourceKey((string) ($g['base'] ?? ''))] ?? null;
            $out[$aliasId] = \SDS\Services\AliasPublisher::latestPerLanguage(\SDS\Services\AliasPublisher::fromSourceRows($sheets, $source));
        }
        return $out;
    }

    /**
     * Return paginated alias groups and finished goods with their published
     * SDSs per language (FG SDS Lookup).
     *
     * Alias rows: one per alias group, the same internal product and the
     * same alias code without its pack size (customer_code_base; the lowest
     * alias id with a published sheet), showing the code and description its
     * sheet prints (aliasGroups()), and linking the alias
     * group's newest sheet per language (aliasGroupSheets()). Finished-good
     * rows: the product's own sheets, under its code without its pack size.
     *
     * @return array{rows: array, total: int}
     */
    public static function lookupAllAliases(string $searchTerm = '', int $page = 1, int $perPage = 250): array
    {
        $db = Database::getInstance();

        $like = $searchTerm !== '' ? '%' . $searchTerm . '%' : '';

        // ── 1. Alias-based results (alias-branded SDSs) ────────────

        $publishedExists = 'EXISTS (
                SELECT 1 FROM sds_versions sv_ex
                 WHERE sv_ex.alias_id = %s.id
                   AND sv_ex.status = \'published\'
                   AND sv_ex.is_deleted = 0
            )';

        $where  = [sprintf($publishedExists, 'a')];
        $params = [];
        // aliases.customer_code_base (migration 074; customer_code before it).
        $cb  = \SDS\Services\PackExtensions::baseColumnSql($db, 'a');
        $cb2 = \SDS\Services\PackExtensions::baseColumnSql($db, 'a2');

        if ($searchTerm !== '') {
            $where[]  = "(a.customer_code LIKE ? OR a.description LIKE ? OR {$cb} LIKE ? OR a.internal_code_base LIKE ? OR fg.description LIKE ?)";
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $where2 = [sprintf($publishedExists, 'a2')];
        $params2 = [];
        if ($searchTerm !== '') {
            $where2[] = "(a2.customer_code LIKE ? OR a2.description LIKE ? OR {$cb2} LIKE ? OR a2.internal_code_base LIKE ? OR fg2.description LIKE ?)";
            $params2[] = $like;
            $params2[] = $like;
            $params2[] = $like;
            $params2[] = $like;
            $params2[] = $like;
        }
        $whereSQL2 = $where2 ? 'WHERE ' . implode(' AND ', $where2) : '';

        $countRow = $db->fetch(
            "SELECT COUNT(DISTINCT a.internal_code_base, {$cb}) AS cnt
             FROM aliases a
             LEFT JOIN finished_goods fg ON fg.product_code = a.internal_code_base
             {$whereSQL}",
            $params
        );
        $aliasTotal = (int) ($countRow['cnt'] ?? 0);

        // ── 2. FG-direct results (base SDSs, alias_id IS NULL) ─────

        $fgPublished = "EXISTS (
                SELECT 1 FROM sds_versions sv_ex
                 WHERE sv_ex.finished_good_id = fg_d.id
                   AND sv_ex.alias_id IS NULL
                   AND sv_ex.status = 'published'
                   AND sv_ex.is_deleted = 0
            )";
        $fgWhere  = [$fgPublished];
        $fgParams = [];
        if ($searchTerm !== '') {
            $fgWhere[]  = '(fg_d.product_code LIKE ? OR fg_d.description LIKE ?)';
            $fgParams[] = $like;
            $fgParams[] = $like;
        }
        $fgWhereSQL = 'WHERE ' . implode(' AND ', $fgWhere);

        $fgCountRow = $db->fetch(
            "SELECT COUNT(*) AS cnt FROM finished_goods fg_d {$fgWhereSQL}",
            $fgParams
        );
        $fgTotal = (int) ($fgCountRow['cnt'] ?? 0);

        $total  = $aliasTotal + $fgTotal;
        $offset = ($page - 1) * $perPage;

        // ── 3. Fetch alias rows ────────────────────────────────────

        $representativeAlias = "INNER JOIN (
                SELECT MIN(a2.id) AS rep_id
                FROM aliases a2
                LEFT JOIN finished_goods fg2 ON fg2.product_code = a2.internal_code_base
                {$whereSQL2}
                GROUP BY a2.internal_code_base, {$cb2}
                ORDER BY {$cb2} ASC, a2.internal_code_base ASC
                LIMIT {$perPage} OFFSET {$offset}
            ) rep ON rep.rep_id = a.id";

        // Each row's sheets are its alias group's (aliasGroupSheets()), not
        // the representative alias's own rows.
        $sql = "SELECT a.id AS alias_id, a.customer_code, a.description AS alias_description,
                       a.internal_code_base,
                       fg.id AS fg_id, fg.family, fg.is_active
                FROM aliases a
                LEFT JOIN finished_goods fg ON fg.product_code = a.internal_code_base
                {$representativeAlias}
                ORDER BY a.customer_code ASC";

        $rows = $db->fetchAll($sql, $params2);

        // Migration 064: alias bases that resolve to a raw material marked
        // "No SDS required". Their sheets (published before the mark) stay
        // downloadable as history; the view badges them.
        $noSdsBases = RawMaterial::sdsNotRequiredBases($db);
        $groups     = self::aliasGroups($rows, $db);
        $sheets     = self::aliasGroupSheets($groups, $db);

        foreach ($rows as &$row) {
            $aliasId = (int) $row['alias_id'];
            // The code the row's sheet prints and its PDF links download
            // under (AliasPublisher::printedCode(), the pack extension list),
            // e.g. UV00-9500 for UV00-9500-2G: one row per alias group.
            $row['product_code'] = $groups[$aliasId]['code'] ?? sds_pack_code((string) $row['customer_code']);
            // The group's newest sheet per language: the one emails attach,
            // downloaded under the name the list shows (no "_v{n}").
            foreach (['en', 'es', 'fr', 'de'] as $l) {
                $sheet = $sheets[$aliasId][$l] ?? null;
                $row['ver_' . $l]    = $sheet['version'] ?? null;
                $row['date_' . $l]   = $sheet['published_at'] ?? null;
                $row['sds_id_' . $l] = $sheet['id'] ?? null;
            }
            $row['description']  = $groups[$aliasId]['description'] ?? $row['alias_description'];   // what the group's sheet prints
            $row['is_resale']    = $row['fg_id'] === null;
            if ($row['is_resale']) {
                $row['is_active'] = 1;
            }
            $row['sds_not_required'] = isset($noSdsBases[RawMaterial::baseKey((string) ($row['internal_code_base'] ?? ''))]);
            $row['has_en'] = $row['ver_en'] !== null;
            $row['has_es'] = $row['ver_es'] !== null;
            $row['has_fr'] = $row['ver_fr'] !== null;
            $row['has_de'] = $row['ver_de'] !== null;
            $row['latest_version'] = $row['ver_en'] ?? $row['ver_es'] ?? $row['ver_fr'] ?? $row['ver_de'];
            $row['latest_date']    = $row['date_en'] ?? $row['date_es'] ?? $row['date_fr'] ?? $row['date_de'];
        }
        unset($row);

        // ── 4. Fetch FG-direct rows (base SDSs) ───────────────────

        $fgRemaining = $perPage - count($rows);
        $fgOffset    = max(0, $offset - $aliasTotal);

        if ($fgRemaining > 0 && ($offset + $perPage) > $aliasTotal) {
            $fgLatestJoin = function (string $alias, string $lang) {
                return "LEFT JOIN (
                    SELECT sv.finished_good_id, sv.id AS sds_id, sv.version, sv.published_at
                    FROM sds_versions sv
                    INNER JOIN (
                        SELECT finished_good_id, MAX(version) AS max_ver
                        FROM sds_versions
                        WHERE status = 'published' AND language = '{$lang}' AND is_deleted = 0 AND alias_id IS NULL
                        GROUP BY finished_good_id
                    ) mx ON sv.finished_good_id = mx.finished_good_id
                         AND sv.version = mx.max_ver
                         AND sv.language = '{$lang}'
                         AND sv.status = 'published'
                         AND sv.is_deleted = 0
                         AND sv.alias_id IS NULL
                ) {$alias} ON {$alias}.finished_good_id = fg_d.id";
            };

            $fgSql = "SELECT fg_d.id AS fg_id, fg_d.product_code, fg_d.description,
                             fg_d.family, fg_d.is_active,
                             sv_en.version AS ver_en, sv_en.published_at AS date_en, sv_en.sds_id AS sds_id_en,
                             sv_es.version AS ver_es, sv_es.published_at AS date_es, sv_es.sds_id AS sds_id_es,
                             sv_fr.version AS ver_fr, sv_fr.published_at AS date_fr, sv_fr.sds_id AS sds_id_fr,
                             sv_de.version AS ver_de, sv_de.published_at AS date_de, sv_de.sds_id AS sds_id_de
                      FROM finished_goods fg_d
                      {$fgLatestJoin('sv_en', 'en')}
                      {$fgLatestJoin('sv_es', 'es')}
                      {$fgLatestJoin('sv_fr', 'fr')}
                      {$fgLatestJoin('sv_de', 'de')}
                      {$fgWhereSQL}
                      ORDER BY fg_d.product_code ASC
                      LIMIT {$fgRemaining} OFFSET {$fgOffset}";

            $fgRows = $db->fetchAll($fgSql, $fgParams);

            foreach ($fgRows as &$row) {
                // The code the sheet prints and downloads under, without its
                // pack size (sds_pack_code(), the pack extension list: VX200
                // for VX200-50); searched by the full product code as before.
                $row['product_code']    = sds_pack_code((string) $row['product_code']);
                $row['is_resale']       = false;
                $row['sds_not_required'] = false;
                $row['has_en']          = $row['ver_en'] !== null;
                $row['has_es']          = $row['ver_es'] !== null;
                $row['has_fr']          = $row['ver_fr'] !== null;
                $row['has_de']          = $row['ver_de'] !== null;
                $row['latest_version']  = $row['ver_en'] ?? $row['ver_es'] ?? $row['ver_fr'] ?? $row['ver_de'];
                $row['latest_date']     = $row['date_en'] ?? $row['date_es'] ?? $row['date_fr'] ?? $row['date_de'];
            }
            unset($row);

            $rows = array_merge($rows, $fgRows);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /* ------------------------------------------------------------------
     *  Create / Update
     * ----------------------------------------------------------------*/

    /**
     * Create a new finished good.
     *
     * @return int  New finished good ID.
     * @throws \InvalidArgumentException on validation failure.
     * @throws \RuntimeException on duplicate product_code.
     */
    public static function create(array $data): int
    {
        $db = Database::getInstance();

        $code = trim($data['product_code'] ?? '');
        if ($code === '') {
            throw new \InvalidArgumentException('Product code is required.');
        }

        $existing = $db->fetch("SELECT id FROM finished_goods WHERE product_code = ?", [$code]);
        if ($existing) {
            throw new \RuntimeException("A finished good with code '{$code}' already exists.");
        }

        $strOrNull = static fn($key) => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        $insertData = [
            'product_code'       => $code,
            'description'        => trim($data['description'] ?? ''),
            'family'             => $data['family'] ?? null,   // legacy name; FamilyResolver keeps it in sync
            'family_id'          => (int) ($data['family_id'] ?? 0) > 0 ? (int) $data['family_id'] : null,
            'family_source'      => (int) ($data['family_id'] ?? 0) > 0 ? 'manual' : null,
            'recommended_use'    => $strOrNull('recommended_use'),
            'restrictions_on_use' => $strOrNull('restrictions_on_use'),
            'physical_state'     => $strOrNull('physical_state'),
            'color'              => $strOrNull('color'),
            'transport_product_type' => self::transportTypeOrNull($data['transport_product_type'] ?? null),   // audit #27
            // Audit #6: Section 3 Type line. Validated here because this
            // feeds an ENUM; blank/absent = 'auto'.
            'substance_mixture'  => self::validatedSubstanceMixture($data['substance_mixture'] ?? null),
            'is_active'          => isset($data['is_active']) ? (int) $data['is_active'] : 1,
            'created_by'         => $data['created_by'] ?? null,
        ];

        $id = $db->insert('finished_goods', $insertData);
        return (int) $id;
    }

    /**
     * Update a finished good with optimistic locking.
     *
     * If $data contains 'expected_updated_at', the update will only proceed
     * if the record's updated_at matches, preventing silent overwrites.
     *
     * @return int  Affected rows.
     * @throws \RuntimeException on concurrent modification.
     */
    public static function update(int $id, array $data): int
    {
        $db = Database::getInstance();

        // Optimistic locking: check updated_at matches
        $expectedUpdatedAt = $data['expected_updated_at'] ?? null;
        if ($expectedUpdatedAt !== null) {
            $current = $db->fetch("SELECT updated_at FROM finished_goods WHERE id = ?", [$id]);
            if (!$current) {
                throw new \RuntimeException("Finished good #{$id} not found.");
            }
            if ($current['updated_at'] !== $expectedUpdatedAt) {
                throw new \RuntimeException(
                    'This record has been modified by another user. Please reload and try again.'
                );
            }
        }

        // If renaming code, check uniqueness
        if (isset($data['product_code']) && trim($data['product_code']) !== '') {
            $dup = $db->fetch(
                "SELECT id FROM finished_goods WHERE product_code = ? AND id != ?",
                [trim($data['product_code']), $id]
            );
            if ($dup) {
                throw new \RuntimeException("Product code '{$data['product_code']}' is already in use.");
            }
        }

        // Audit #6: substance_mixture is sheet content, not metadata. It goes
        // through the normal UPDATE (no `updated_at = updated_at`), and every
        // FG form save also creates a new formula version (Formula::create via
        // FinishedGoodController::saveFormulaLines), which is the FG-side
        // staleness signal bulk publish / the update scan / auto-send use.
        if (array_key_exists('substance_mixture', $data)) {
            $data['substance_mixture'] = self::validatedSubstanceMixture($data['substance_mixture']);
        }
        $allowed = ['product_code', 'description', 'family', 'family_id', 'family_source', 'is_active', 'recommended_use', 'restrictions_on_use', 'physical_state', 'color', 'substance_mixture', 'transport_product_type'];
        $updateData = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $val = $data[$col];
                $updateData[$col] = is_string($val) ? trim($val) : $val;
            }
        }

        if (array_key_exists('transport_product_type', $updateData)) {
            $updateData['transport_product_type'] = self::transportTypeOrNull($updateData['transport_product_type']);   // audit #27: '' → NULL (ENUM)
        }

        if (empty($updateData)) {
            return 0;
        }

        return $db->update('finished_goods', $updateData, 'id = ?', [$id]);
    }

    /** Audit #27: finished_goods.transport_product_type — a known value or NULL (= automatic). */
    private static function transportTypeOrNull($value): ?string
    {
        $value = strtolower(trim((string) $value));
        return ($value !== '' && isset(\SDS\Services\TransportClassifier::PRODUCT_TYPE_LABELS[$value])) ? $value : null;
    }

    /**
     * Set the Phase-5 finished-good hazard override.
     *
     * Writes only the five hazard_override_* columns plus a timestamp and
     * the setting user — keeping the override change path separate from
     * the regular FG update so regular edits can't accidentally clobber
     * override state, and so permission gating can be scoped more tightly.
     *
     * @param int    $id        Finished-good id
     * @param string $mode      'none' | 'additive' | 'replace'
     * @param array  $payload   Override payload (hazard_classes, h_statements,
     *                          p_statements, pictograms, signal_word, …) —
     *                          stored as JSON on hazard_override_json.
     *                          Ignored when mode === 'none'.
     * @param string $rationale Free-text justification.
     * @param int|null $userId  Authenticated user id.
     */
    public static function setHazardOverride(
        int $id,
        string $mode,
        array $payload,
        string $rationale,
        ?int $userId
    ): int {
        if (!in_array($mode, ['none', 'additive', 'replace'], true)) {
            throw new \InvalidArgumentException("Invalid hazard_override_mode '{$mode}'.");
        }
        if ($mode !== 'none' && trim($rationale) === '') {
            throw new \InvalidArgumentException('Rationale is required when mode is additive or replace.');
        }

        $db = Database::getInstance();
        return $db->update('finished_goods', [
            'hazard_override_json'      => ($mode === 'none' || empty($payload))
                                            ? null : json_encode($payload, JSON_UNESCAPED_UNICODE),
            'hazard_override_mode'      => $mode,
            'hazard_override_set_by'    => $userId,
            'hazard_override_set_at'    => date('Y-m-d H:i:s'),
            'hazard_override_rationale' => $mode === 'none' ? null : trim($rationale),
        ], 'id = ?', [$id]);
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /**
     * Return all distinct family values currently in use.
     */
    public static function getFamilies(): array
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll(
            "SELECT DISTINCT family FROM finished_goods WHERE family IS NOT NULL AND family != '' ORDER BY family"
        );
        return array_column($rows, 'family');
    }

    /**
     * Audit #6: validate a posted Substance / Mixture value for the ENUM
     * column. Blank or missing = 'auto'; anything else outside
     * SubstanceMixtureResolver::VALUES is rejected with a user-facing error.
     *
     * @throws \InvalidArgumentException
     */
    private static function validatedSubstanceMixture($value): string
    {
        if (!\SDS\Services\SubstanceMixtureResolver::isValid($value)) {
            throw new \InvalidArgumentException('Substance / Mixture must be Auto, Substance or Mixture.');
        }
        return \SDS\Services\SubstanceMixtureResolver::normalize($value);
    }
}
