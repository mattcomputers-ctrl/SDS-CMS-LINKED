<?php

declare(strict_types=1);

namespace SDS\Models;

use SDS\Core\Database;

/**
 * RawMaterial Model — CRUD, constituent management, formula-usage checks.
 *
 * Each raw material has an internal_code, supplier info, physical properties,
 * and a set of CAS constituents stored in raw_material_constituents.
 */
class RawMaterial
{
    /* ------------------------------------------------------------------
     *  Finders
     * ----------------------------------------------------------------*/

    /**
     * Find a raw material by ID, including its constituents.
     */
    public static function findById(int $id): ?array
    {
        $db = Database::getInstance();

        $rm = $db->fetch(
            "SELECT rm.*, u.display_name AS created_by_name
             FROM raw_materials rm
             LEFT JOIN users u ON u.id = rm.created_by
             WHERE rm.id = ?",
            [$id]
        );

        if (!$rm) {
            return null;
        }

        $rm['constituents'] = self::getConstituents($id);

        return $rm;
    }

    /**
     * Find by internal_code (unique).
     */
    public static function findByCode(string $code): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT * FROM raw_materials WHERE internal_code = ?",
            [$code]
        );
    }

    /* ------------------------------------------------------------------
     *  Listing & Pagination
     * ----------------------------------------------------------------*/

    /**
     * Return a paginated list of raw materials.
     *
     * Supported $filters:
     *   - search           (string)  partial match on internal_code, supplier, supplier_product_name
     *   - supplier         (string)  exact supplier match
     *   - page             (int)     default 1 (offset-based, ignored when keyset is used)
     *   - per_page         (int)     default 25, max 100
     *   - sort             (string)  column name, default 'internal_code'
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
            $where[]  = '(rm.internal_code LIKE ? OR rm.supplier LIKE ? OR rm.supplier_product_name LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        if (!empty($filters['supplier'])) {
            $where[]  = 'rm.supplier = ?';
            $params[] = $filters['supplier'];
        }

        // Migration 064: 'not_required' = marked No SDS required, 'required' = the rest.
        if (($filters['sds'] ?? '') === 'not_required') {
            $where[] = 'rm.sds_not_required = 1';
        } elseif (($filters['sds'] ?? '') === 'required') {
            $where[] = 'rm.sds_not_required = 0';
        }

        $allowedSorts = [
            'id', 'internal_code', 'supplier', 'supplier_product_name',
            'created_at', 'updated_at',
        ];
        $sort = in_array($filters['sort'] ?? '', $allowedSorts, true)
            ? $filters['sort']
            : 'internal_code';
        $dir = strtolower($filters['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));

        // Keyset pagination: use (sort_col, id) cursor when provided
        $afterId        = isset($filters['after_id']) ? (int) $filters['after_id'] : null;
        $afterSortValue = $filters['after_sort_value'] ?? null;

        if ($afterId !== null && $afterSortValue !== null) {
            $cmp = $dir === 'ASC' ? '>' : '<';
            $where[]  = "(rm.`{$sort}`, rm.id) {$cmp} (?, ?)";
            $params[] = $afterSortValue;
            $params[] = $afterId;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        if ($afterId !== null && $afterSortValue !== null) {
            $sql = "SELECT rm.*, u.display_name AS created_by_name
                    FROM raw_materials rm
                    LEFT JOIN users u ON u.id = rm.created_by
                    {$whereSQL}
                    ORDER BY rm.`{$sort}` {$dir}, rm.id {$dir}
                    LIMIT {$perPage}";
        } else {
            $page   = max(1, (int) ($filters['page'] ?? 1));
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT rm.*, u.display_name AS created_by_name
                    FROM raw_materials rm
                    LEFT JOIN users u ON u.id = rm.created_by
                    {$whereSQL}
                    ORDER BY rm.`{$sort}` {$dir}, rm.id {$dir}
                    LIMIT {$perPage} OFFSET {$offset}";
        }

        return $db->fetchAll($sql, $params);
    }

    /**
     * Count raw materials matching filters.
     */
    public static function count(array $filters = []): int
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[]  = '(internal_code LIKE ? OR supplier LIKE ? OR supplier_product_name LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        if (!empty($filters['supplier'])) {
            $where[]  = 'supplier = ?';
            $params[] = $filters['supplier'];
        }

        if (($filters['sds'] ?? '') === 'not_required') {
            $where[] = 'sds_not_required = 1';
        } elseif (($filters['sds'] ?? '') === 'required') {
            $where[] = 'sds_not_required = 0';
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $row = $db->fetch("SELECT COUNT(*) AS cnt FROM raw_materials {$whereSQL}", $params);
        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * Search raw materials by internal code or supplier product name.
     * Returns a lightweight result set for autocomplete / selectors.
     */
    public static function search(string $term, int $limit = 50): array
    {
        $db   = Database::getInstance();
        $like = '%' . $term . '%';

        return $db->fetchAll(
            "SELECT id, internal_code, supplier, supplier_product_name
             FROM raw_materials
             WHERE internal_code LIKE ? OR supplier_product_name LIKE ?
             ORDER BY internal_code ASC
             LIMIT ?",
            [$like, $like, $limit]
        );
    }

    /* ------------------------------------------------------------------
     *  Create / Update / Delete
     * ----------------------------------------------------------------*/

    /**
     * Create a new raw material.
     *
     * @return int  New raw material ID.
     * @throws \InvalidArgumentException on validation failure.
     * @throws \RuntimeException on duplicate code.
     */
    public static function create(array $data): int
    {
        $db = Database::getInstance();

        $code = trim($data['internal_code'] ?? '');
        if ($code === '') {
            throw new \InvalidArgumentException('Internal code is required.');
        }

        $existing = $db->fetch("SELECT id FROM raw_materials WHERE internal_code = ?", [$code]);
        if ($existing) {
            throw new \RuntimeException("A raw material with code '{$code}' already exists.");
        }

        // Helper: convert empty strings to null for numeric columns
        $numOrNull = static fn($key) => isset($data[$key]) && $data[$key] !== '' ? $data[$key] : null;
        $strOrNull = static fn($key) => isset($data[$key]) && trim((string) $data[$key]) !== '' ? trim((string) $data[$key]) : null;

        $insertData = [
            'internal_code'         => $code,
            'supplier'              => trim($data['supplier'] ?? ''),
            'supplier_product_name' => trim($data['supplier_product_name'] ?? ''),
            'supplier_product_code' => $strOrNull('supplier_product_code'),
            'supplier_sds_path'     => $data['supplier_sds_path'] ?? null,
            'voc_wt'                => $numOrNull('voc_wt'),
            'voc_less_than_one'     => !empty($data['voc_less_than_one']) ? 1 : 0,
            'exempt_voc_wt'         => $numOrNull('exempt_voc_wt'),
            'water_wt'              => $numOrNull('water_wt'),
            'specific_gravity'      => $numOrNull('specific_gravity'),
            'density'               => $numOrNull('density'),
            'density_units'         => $data['density_units'] ?? 'g/mL',
            'temp_ref_c'            => $numOrNull('temp_ref_c'),
            'solids_wt'             => $numOrNull('solids_wt'),
            'solids_vol'            => $numOrNull('solids_vol'),
            'flash_point_c'         => $numOrNull('flash_point_c'),
            'flash_point_greater_than' => !empty($data['flash_point_greater_than']) ? 1 : 0,
            'boiling_point_c'       => $numOrNull('boiling_point_c'),
            'physical_state'        => $strOrNull('physical_state'),
            'solubility'            => $strOrNull('solubility'),
            'appearance'            => $strOrNull('appearance'),
            'odor'                  => $strOrNull('odor'),
            'notes'                 => $strOrNull('notes'),
            'is_prop65'             => !empty($data['is_prop65']) ? 1 : 0,
            'prop65_chemical_name'  => $strOrNull('prop65_chemical_name'),
            'prop65_toxicity_types' => $strOrNull('prop65_toxicity_types'),
            'prop65_data'           => $strOrNull('prop65_data'),
            'haps_data'             => $strOrNull('haps_data'),
            'is_snur'               => !empty($data['is_snur']) ? 1 : 0,
            'snur_description'      => $strOrNull('snur_description'),
            'hazardous_no_cas'      => !empty($data['hazardous_no_cas']) ? 1 : 0,
            'manual_hazard_json'    => $data['manual_hazard_json'] ?? null,
            'family_id'             => (int) ($data['family_id'] ?? 0) > 0 ? (int) $data['family_id'] : null,   // audit #3 manual override
            'family_source'         => (int) ($data['family_id'] ?? 0) > 0 ? 'manual' : null,
            // Audit #6: resale SDS / single-line formulas print Substance only when this says so.
            'substance_mixture'     => self::validatedSubstanceMixture($data['substance_mixture'] ?? null),
            // A12(c): vendor SDS Section 2 combustible-dust determination (migration 062).
            'combustible_dust'      => self::normalizeCombustibleDust($data['combustible_dust'] ?? null),
            'created_by'            => $data['created_by'] ?? null,
        ];
        // Migration 064: only written when set, so the CMS import's inserts
        // (which never set it) keep working before the migration runs.
        if (!empty($data['sds_not_required'])) {
            $insertData['sds_not_required'] = 1;
        }

        $id = $db->insert('raw_materials', $insertData);
        return (int) $id;
    }

    /**
     * Update a raw material with optimistic locking.
     *
     * @param int   $id
     * @param array $data  Must include 'updated_at' for concurrency check.
     * @return int  Affected rows (0 means conflict or not found).
     * @throws \RuntimeException on concurrency conflict.
     */
    /**
     * Optimistic-locking helper: compare the DB's current updated_at for
     * this RM against the value the edit form was rendered with. Throws
     * on mismatch. Extracted so callers can run the check ONCE up front
     * before any of their own mutations touch updated_at (e.g. addSds,
     * which bumps the timestamp via ON UPDATE CURRENT_TIMESTAMP).
     *
     * @throws \RuntimeException on missing record or genuine concurrent edit.
     */
    public static function checkOptimisticLock(int $id, ?string $expectedUpdatedAt): void
    {
        if ($expectedUpdatedAt === null || $expectedUpdatedAt === '') {
            return;
        }
        $db = Database::getInstance();
        $current = $db->fetch("SELECT updated_at FROM raw_materials WHERE id = ?", [$id]);
        if (!$current) {
            throw new \RuntimeException("Raw material #{$id} not found.");
        }
        if ($current['updated_at'] !== $expectedUpdatedAt) {
            throw new \RuntimeException(
                'This record has been modified by another user. Please reload and try again.'
            );
        }
    }

    public static function update(int $id, array $data): int
    {
        $db = Database::getInstance();

        // Optimistic locking: by default compare form's expected_updated_at
        // against the DB. Callers that have already done this check (and
        // since then performed mutations that bump updated_at, like
        // addSds) pass _skip_lock_check=true to avoid a false conflict.
        if (empty($data['_skip_lock_check'])) {
            $expectedUpdatedAt = $data['expected_updated_at'] ?? ($data['updated_at'] ?? null);
            self::checkOptimisticLock($id, $expectedUpdatedAt);
        }

        // If renaming code, check uniqueness
        if (isset($data['internal_code']) && trim($data['internal_code']) !== '') {
            $dup = $db->fetch(
                "SELECT id FROM raw_materials WHERE internal_code = ? AND id != ?",
                [trim($data['internal_code']), $id]
            );
            if ($dup) {
                throw new \RuntimeException("Code '{$data['internal_code']}' is already in use.");
            }
        }

        // Audit #6: a changed substance_mixture is sheet content. It rides the
        // normal Database::update() (no `updated_at = updated_at`), so MySQL's
        // ON UPDATE CURRENT_TIMESTAMP bumps raw_materials.updated_at only when
        // the stored value really changes — exactly the bulk-publish signal
        // for every FG using this RM and for its own resale SDS.
        if (array_key_exists('substance_mixture', $data)) {
            $data['substance_mixture'] = self::validatedSubstanceMixture($data['substance_mixture']);
        }
        // A12(c): normalised like substance_mixture; whether a change bumps updated_at is
        // decided by the controller (combustibleDustChangeIsMetadataOnly()).
        if (array_key_exists('combustible_dust', $data)) {
            $data['combustible_dust'] = self::normalizeCombustibleDust($data['combustible_dust']);
        }
        $allowed = [
            'internal_code', 'supplier', 'supplier_product_name', 'supplier_product_code', 'supplier_sds_path',
            'voc_wt', 'voc_less_than_one', 'exempt_voc_wt', 'water_wt',
            'specific_gravity', 'density', 'density_units', 'temp_ref_c',
            'solids_wt', 'solids_vol', 'flash_point_c', 'flash_point_greater_than', 'boiling_point_c',
            'physical_state', 'solubility', 'appearance', 'odor', 'notes',
            'is_prop65', 'prop65_chemical_name', 'prop65_toxicity_types', 'prop65_data', 'haps_data',
            'is_snur', 'snur_description',
            'hazardous_no_cas', 'manual_hazard_json',
            'sds_last_confirmed_at',
            'substance_mixture',
            'combustible_dust',   // A12(c)
            'family_id', 'family_source',
            // sds_not_required (migration 064) is deliberately absent: it is
            // metadata, written only by setSdsNotRequired() with updated_at = updated_at.
        ];

        // Numeric columns that must be null instead of empty string
        $numericCols = [
            'voc_wt', 'exempt_voc_wt', 'water_wt', 'specific_gravity', 'density',
            'temp_ref_c', 'solids_wt', 'solids_vol', 'flash_point_c', 'boiling_point_c',
        ];

        $updateData = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $data)) {
                $val = is_string($data[$col]) ? trim($data[$col]) : $data[$col];
                // Convert empty strings to null for numeric columns
                if (in_array($col, $numericCols, true) && $val === '') {
                    $val = null;
                }
                $updateData[$col] = $val;
            }
        }

        if (empty($updateData)) {
            return 0;
        }

        return $db->update('raw_materials', $updateData, 'id = ?', [$id]);
    }

    /**
     * Delete a raw material, but only if it is not used in any formula or
     * by any private label item (migration 077).
     *
     * @throws \RuntimeException if raw material is referenced by a formula line
     *                           or a private label item.
     */
    public static function delete(int $id): int
    {
        $db = Database::getInstance();

        $usage = self::getUsedInFormulas($id);
        if (!empty($usage)) {
            $codes = array_column($usage, 'product_code');
            throw new \RuntimeException(
                'Cannot delete: raw material is used in formula(s) for: ' . implode(', ', $codes)
            );
        }

        // Migration 077: a private label item made from this raw material
        // (retired ones too: their documents keep it). fk_pli_rm /
        // fk_plsds_rm (RESTRICT) are the backstop; this is the readable message.
        if (PrivateLabelItem::hasRawMaterialColumn($db)) {
            $plItems = $db->fetchAll(
                "SELECT i.id, i.raw_material_id, i.custom_code, i.alias_id,
                        a.customer_code AS alias_customer_code,
                        rm.internal_code AS rm_internal_code,
                        m.name AS manufacturer_name
                 FROM private_label_items i
                 JOIN manufacturers m ON m.id = i.manufacturer_id
                 JOIN raw_materials rm ON rm.id = i.raw_material_id
                 LEFT JOIN aliases a ON a.id = i.alias_id
                 WHERE i.raw_material_id = ?
                 ORDER BY m.name ASC, i.id ASC",
                [$id]
            );
            if (!empty($plItems)) {
                $names = [];
                foreach ($plItems as $pl) {
                    $names[] = $pl['manufacturer_name'] . ' (' . \SDS\Services\PrivateLabelPublisher::resolveIdentity($pl)['code'] . ')';
                }
                throw new \RuntimeException(
                    'Cannot delete: raw material is used by private label items of: ' . implode(', ', $names)
                );
            }
        }

        // Constituents are deleted via ON DELETE CASCADE
        return $db->delete('raw_materials', 'id = ?', [$id]);
    }

    /* ------------------------------------------------------------------
     *  Constituents
     * ----------------------------------------------------------------*/

    /**
     * Get all constituents for a raw material, ordered by sort_order.
     */
    public static function getConstituents(int $rmId): array
    {
        $db = Database::getInstance();
        return $db->fetchAll(
            "SELECT rmc.*, cm.preferred_name AS cas_preferred_name,
                    cm.is_acrylate AS is_acrylate,
                    COALESCE(cm.has_nitrogen, 0) AS has_nitrogen,
                    COALESCE(cm.has_sulfur, 0)   AS has_sulfur,
                    COALESCE(cm.has_halogen, 0)  AS has_halogen
             FROM raw_material_constituents rmc
             LEFT JOIN cas_master cm ON cm.cas_number = rmc.cas_number
             WHERE rmc.raw_material_id = ?
             ORDER BY rmc.sort_order ASC, rmc.id ASC",
            [$rmId]
        );
    }

    /**
     * Replace all constituents for a raw material (delete + insert).
     *
     * Each constituent array should contain:
     *   cas_number, chemical_name, pct_min, pct_max, pct_exact,
     *   is_trade_secret, sort_order
     *
     * Runs in a transaction to keep data consistent.
     */
    public static function saveConstituents(int $rmId, array $constituents): void
    {
        $db = Database::getInstance();

        $db->beginTransaction();
        try {
            // Delete existing
            $db->delete('raw_material_constituents', 'raw_material_id = ?', [$rmId]);

            // Insert new — the canonical description (Prop 65 name, then
            // cas_master registry) overrides whatever was typed so every
            // appearance of a CAS shares one description. A CAS not yet in
            // the registry keeps the typed name, which the auto-learn step
            // below then makes canonical.
            foreach ($constituents as $i => $c) {
                $cas  = trim($c['cas_number'] ?? '');
                $name = trim($c['chemical_name'] ?? '');
                if ($cas !== '') {
                    $canonical = self::canonicalCasName($cas);
                    if ($canonical !== null) {
                        $name = $canonical;
                    }
                }
                $db->insert('raw_material_constituents', [
                    'raw_material_id'        => $rmId,
                    'cas_number'             => $cas,
                    'chemical_name'          => $name,
                    'pct_min'                => $c['pct_min'] ?? null,
                    'pct_max'                => $c['pct_max'] ?? null,
                    'pct_exact'              => $c['pct_exact'] ?? null,
                    'is_trade_secret'        => (int) ($c['is_trade_secret'] ?? 0),
                    'trade_secret_description' => !empty($c['trade_secret_description']) ? trim($c['trade_secret_description']) : null,
                    'trade_secret_h_codes'   => !empty($c['trade_secret_h_codes']) ? trim($c['trade_secret_h_codes']) : null,
                    'sort_order'             => (int) ($c['sort_order'] ?? $i + 1),
                ]);
            }

            // Auto-learn: add new CAS/name pairs to cas_master for future lookups
            foreach ($constituents as $c) {
                $cas  = trim($c['cas_number'] ?? '');
                $name = trim($c['chemical_name'] ?? '');
                if ($cas !== '' && $name !== '') {
                    try {
                        $existing = $db->fetch("SELECT cas_number, preferred_name FROM cas_master WHERE cas_number = ?", [$cas]);
                        if (!$existing) {
                            // Audit #19: first sight of a CAS — seed its element flags from the name
                            $flags = \SDS\Services\CasElementFlagger::fromNames([$name]);
                            $db->insert('cas_master', [
                                'cas_number'           => $cas,
                                'preferred_name'       => $name,
                                'has_nitrogen'         => (int) $flags['has_nitrogen'],
                                'has_sulfur'           => (int) $flags['has_sulfur'],
                                'has_halogen'          => (int) $flags['has_halogen'],
                                'element_flags_source' => 'seed',
                                // Audit #12: RCRA TC metals from the name (migration 057)
                                'tc_metals'            => implode(',', \SDS\Services\CasElementFlagger::tcMetalsFromNames([$name])),
                                'tc_metals_source'     => 'seed',
                            ]);
                        } elseif (empty($existing['preferred_name'])) {
                            $db->update('cas_master', ['preferred_name' => $name], 'cas_number = ?', [$cas]);
                        }
                    } catch (\Throwable $e) {
                        // Non-fatal — skip if duplicate or other issue
                    }
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    /**
     * Resolve the canonical description for a CAS number.
     * Prop 65 listing name wins, then the cas_master registry.
     * Returns null when the CAS is not known to either source.
     */
    public static function canonicalCasName(string $cas): ?string
    {
        $db = Database::getInstance();

        $p65 = $db->fetch(
            "SELECT chemical_name FROM prop65_list WHERE cas_number = ? AND chemical_name != '' LIMIT 1",
            [$cas]
        );
        if ($p65) {
            return $p65['chemical_name'];
        }

        $master = $db->fetch(
            "SELECT preferred_name FROM cas_master
             WHERE cas_number = ? AND preferred_name IS NOT NULL AND preferred_name != ''",
            [$cas]
        );
        return $master['preferred_name'] ?? null;
    }

    /**
     * Audit #6: validate a posted Substance / Mixture value for the ENUM
     * column. Blank or missing = 'auto'; other unknown values are rejected.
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

    /** A12(c): stored values of raw_materials.combustible_dust (migration 062). */
    public const COMBUSTIBLE_DUST_VALUES = ['not_assessed', 'yes', 'no'];

    /**
     * A12(c) Pure: a posted / stored combustible-dust value. Blank or missing = 'not_assessed';
     * other unknown values are rejected (same contract as validatedSubstanceMixture()).
     *
     * @throws \InvalidArgumentException
     */
    public static function normalizeCombustibleDust($value): string
    {
        $v = strtolower(trim((string) ($value ?? '')));
        if ($v === '') {
            return 'not_assessed';
        }
        if (!in_array($v, self::COMBUSTIBLE_DUST_VALUES, true)) {
            throw new \InvalidArgumentException('Combustible Dust must be Not assessed, Yes or No.');
        }
        return $v;
    }

    /**
     * A12(c) Pure: true when a combustible-dust change prints nothing, i.e. a change
     * between not_assessed and no. Only 'yes' classifies a sheet; the other two values
     * only drive operator warnings. Such a change is written with
     * `updated_at = updated_at` (setCombustibleDustMetadataOnly()) so marking a pigment
     * "No" does not republish every ink that uses it. Any change to or from 'yes' is
     * sheet content and bumps updated_at (ON UPDATE, UTC session) like substance_mixture.
     * False when nothing was posted ($new null) or nothing changed.
     */
    public static function combustibleDustChangeIsMetadataOnly($old, $new): bool
    {
        if ($new === null) {
            return false;
        }
        $o = self::normalizeCombustibleDust($old);
        $n = self::normalizeCombustibleDust($new);
        return $o !== $n && $o !== 'yes' && $n !== 'yes';
    }

    /** A12(c): metadata-only write (no staleness bump), see combustibleDustChangeIsMetadataOnly(). */
    public static function setCombustibleDustMetadataOnly(int $id, string $value): void
    {
        Database::getInstance()->query(
            'UPDATE raw_materials SET combustible_dust = ?, updated_at = updated_at WHERE id = ?',
            [self::normalizeCombustibleDust($value), $id]
        );
    }

    /* ------------------------------------------------------------------
     *  No SDS required (migration 064)
     *
     *  A flag for non-chemicals (pails, lids, colour guides, tools) that the
     *  CMS sync imports from the Resale GL group. A flagged item gets no
     *  resale SDS, alias sheet or GHS label, is not a bulk-publish resale
     *  candidate, is not queued for SDS review when shipped, and drops out
     *  of the resale / vendor-SDS / inventory / needs-details worklists.
     *  Formula behaviour is unchanged: a recipe that uses it still reads
     *  its data. Aliases, labels and sends resolve a pack-stripped base to
     *  its lowest-id raw material (AliasResolver::findRawMaterialByBase),
     *  so that row's flag governs the base (sdsNotRequiredBases()).
     * ----------------------------------------------------------------*/

    /** audit_log actions written by the flag; they are NOT a data review (SDSReadinessService::loadReviewedRmIds). */
    public const SDS_NOT_REQUIRED_AUDIT_ACTIONS = ['sds_not_required_set', 'sds_not_required_cleared'];

    /**
     * Metadata-only write (updated_at = updated_at): the flag changes no
     * printed content, so it never makes an SDS stale.
     *
     * @return bool true when the stored value changed
     */
    public static function setSdsNotRequired(int $id, bool $notRequired): bool
    {
        $v = $notRequired ? 1 : 0;
        return Database::getInstance()->query(
            'UPDATE raw_materials SET sds_not_required = ?, updated_at = updated_at WHERE id = ? AND sds_not_required <> ?',
            [$v, $id, $v]
        )->rowCount() > 0;
    }

    /**
     * Does raw_materials.sds_not_required exist yet (migration 064)? Cached
     * per request. update.sh copies code before it runs migrations, so
     * cron-path SQL (CMS sync, bulk publish, auto-send) must not name the
     * column until it exists: use sqlNeedsSds() / sqlNoSdsRequired().
     */
    public static function hasSdsNotRequiredColumn(?Database $db = null): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = ($db ?? Database::getInstance())->fetch(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_materials' AND COLUMN_NAME = 'sds_not_required'"
                ) !== null;
            } catch (\Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /** True once migration 071 has added raw_materials.is_resale (cached per process). */
    public static function hasIsResaleColumn(?Database $db = null): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = ($db ?? Database::getInstance())->fetch(
                    "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_materials' AND COLUMN_NAME = 'is_resale'"
                ) !== null;
            } catch (\Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * Pure: the raw materials that are CMS Resale GL items (owner,
     * 2026-12-14): for each pack-stripped base of a Resale GL item code, the
     * raw material row the import keeps for that product (lowest id for the
     * base, the row AliasResolver resolves to). Bases that are the code of a
     * finished good with a current formula are left out (the formula
     * product wins, as in AliasResolver and bulk publish).
     *
     * @param list<array{ItemCode:?string,GLGroupName:?string}> $cmsRows glGroupRawMaterialSql() rows
     * @param list<array{id:int|string,internal_code:string}>   $rmRows  raw_materials id + internal_code
     * @param array<string,true>                                 $fgCodes codes of finished goods with a current formula
     * @return list<int>
     */
    public static function resaleRawMaterialIds(array $cmsRows, array $rmRows, array $fgCodes): array
    {
        $bases = [];
        foreach ($cmsRows as $r) {
            if ((string) ($r['GLGroupName'] ?? '') !== 'Resale') {
                continue;
            }
            $code = trim((string) ($r['ItemCode'] ?? ''));
            if ($code === '') {
                continue;
            }
            $base = strip_pack_extension($code);
            if (!isset($fgCodes[$code]) && !isset($fgCodes[$base])) {
                $bases[$base] = true;
            }
        }
        $rep = [];
        foreach ($rmRows as $r) {
            $base = strip_pack_extension((string) $r['internal_code']);
            if (!isset($bases[$base])) {
                continue;
            }
            $id = (int) $r['id'];
            if (!isset($rep[$base]) || $id < $rep[$base]) {
                $rep[$base] = $id;
            }
        }
        $ids = array_values($rep);
        sort($ids);
        return $ids;
    }

    /** SQL condition "needs an SDS" (not flagged) for a raw_materials alias; '1=1' before migration 064. */
    public static function sqlNeedsSds(string $alias = 'rm'): string
    {
        return self::hasSdsNotRequiredColumn() ? "{$alias}.sds_not_required = 0" : '1=1';
    }

    /** SQL condition "marked No SDS required" for a raw_materials alias; '1=0' before migration 064. */
    public static function sqlNoSdsRequired(string $alias = 'rm'): string
    {
        return self::hasSdsNotRequiredColumn() ? "{$alias}.sds_not_required = 1" : '1=0';
    }

    /** DB-free: is this raw material row marked No SDS required? Missing column (pre-064) = no. */
    public static function isSdsNotRequired(array $rm): bool
    {
        return (int) ($rm['sds_not_required'] ?? 0) === 1;
    }

    /** DB-free: the one message every refusal uses. */
    public static function sdsNotRequiredMessage(string $code): string
    {
        $who = trim($code) !== '' ? 'Raw material ' . trim($code) : 'This raw material';
        return $who . ' is marked "No SDS required" (not a chemical), so no resale SDS, alias SDS or GHS label is made for it'
            . ' or for an alias that points at it, and its shipments are not queued for SDS review.'
            . ' If it does need an SDS, clear "No SDS required" under Raw Materials > Edit.';
    }

    /** DB-free: normalised key for sdsNotRequiredBases() lookups (MySQL compares case- and trailing-space-insensitively). */
    public static function baseKey(string $code): string
    {
        $code = trim($code);
        $dash = strpos($code, '-');
        return strtoupper(trim($dash === false ? $code : substr($code, 0, $dash)));
    }

    /**
     * Pack-stripped bases (keys from baseKey()) whose representative raw
     * material (lowest id for the base, the row aliases and labels resolve
     * to) is marked No SDS required. A base that is a finished good with a
     * current formula, as its code or its code before the first hyphen
     * (E6391-50 has the base E6391; reviewer, 2026-12-17), is never
     * included, so the flag can never hide a formula product. [] before
     * migration 064.
     *
     * @return array<string,true>
     */
    public static function sdsNotRequiredBases(?Database $db = null): array
    {
        $db = $db ?? Database::getInstance();
        try {
            $rows = $db->fetchAll(
                "SELECT rm.internal_code
                 FROM raw_materials rm
                 JOIN (
                     SELECT MIN(id) AS rep_id
                     FROM raw_materials
                     GROUP BY SUBSTRING_INDEX(internal_code, '-', 1)
                 ) rep ON rep.rep_id = rm.id
                 WHERE rm.sds_not_required = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM finished_goods fg
                       JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                       WHERE SUBSTRING_INDEX(fg.product_code, '-', 1) = SUBSTRING_INDEX(rm.internal_code, '-', 1)
                   )"
            );
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $out[self::baseKey((string) $r['internal_code'])] = true;
        }
        return $out;
    }

    /**
     * Finished goods whose CURRENT formula uses this raw material directly.
     *
     * @return list<array{id:int,product_code:string}>
     */
    public static function getCurrentFormulaProducts(int $id): array
    {
        return array_map(
            static fn(array $r): array => ['id' => (int) $r['id'], 'product_code' => (string) $r['product_code']],
            Database::getInstance()->fetchAll(
                "SELECT DISTINCT fg.id, fg.product_code
                 FROM formula_lines fl
                 JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1
                 JOIN finished_goods fg ON fg.id = f.finished_good_id
                 WHERE fl.raw_material_id = ?
                 ORDER BY fg.product_code",
                [$id]
            )
        );
    }

    /**
     * Other raw materials with the same pack-stripped base, plus the id of
     * the base's representative (lowest id), for the flag card.
     *
     * @return array{base:string, representative_id:int, siblings:list<array{id:int,internal_code:string,sds_not_required:int}>}
     */
    public static function packSiblings(int $id): array
    {
        $db = Database::getInstance();
        $row = $db->fetch('SELECT internal_code FROM raw_materials WHERE id = ?', [$id]);
        $base = strip_pack_extension((string) ($row['internal_code'] ?? ''));
        // SELECT *: also works before migration 064 (no sds_not_required column).
        $rows = $db->fetchAll(
            "SELECT * FROM raw_materials
             WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id",
            [$base]
        );
        $repId = $rows !== [] ? (int) $rows[0]['id'] : $id;
        $siblings = [];
        foreach ($rows as $r) {
            if ((int) $r['id'] !== $id) {
                $siblings[] = ['id' => (int) $r['id'], 'internal_code' => (string) $r['internal_code'], 'sds_not_required' => self::isSdsNotRequired($r) ? 1 : 0];
            }
        }
        return ['base' => $base, 'representative_id' => $repId, 'siblings' => $siblings];
    }

    /* ------------------------------------------------------------------
     *  SDS History
     * ----------------------------------------------------------------*/

    /**
     * Get all SDS uploads for a raw material, newest first.
     */
    public static function getSdsHistory(int $rmId): array
    {
        $db = Database::getInstance();
        return $db->fetchAll(
            "SELECT rms.*, u.display_name AS uploaded_by_name
             FROM raw_material_sds rms
             LEFT JOIN users u ON u.id = rms.uploaded_by
             WHERE rms.raw_material_id = ?
             ORDER BY rms.uploaded_at DESC",
            [$rmId]
        );
    }

    /**
     * Get the newest (current) SDS for a raw material, across suppliers.
     */
    public static function getCurrentSds(int $rmId): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT rms.*, u.display_name AS uploaded_by_name
             FROM raw_material_sds rms
             LEFT JOIN users u ON u.id = rms.uploaded_by
             WHERE rms.raw_material_id = ?
             ORDER BY rms.uploaded_at DESC
             LIMIT 1",
            [$rmId]
        );
    }

    /**
     * Current SDS per supplier: the newest upload for each distinct
     * supplier string on this RM. Rows uploaded before the supplier
     * column existed (NULL / '') group under the empty-string key.
     *
     * @return array<string, array>  supplier => raw_material_sds row (+ uploaded_by_name)
     */
    public static function getCurrentSdsBySupplier(int $rmId): array
    {
        $db   = Database::getInstance();
        $rows = $db->fetchAll(
            "SELECT rms.*, u.display_name AS uploaded_by_name
             FROM raw_material_sds rms
             LEFT JOIN users u ON u.id = rms.uploaded_by
             WHERE rms.raw_material_id = ?
             ORDER BY rms.uploaded_at DESC, rms.id DESC",
            [$rmId]
        );
        $out = [];
        foreach ($rows as $r) {
            $key = trim((string) ($r['supplier'] ?? ''));
            if (!isset($out[$key])) {
                $out[$key] = $r;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * "Supplier Confirmed Current" for ONE SDS row: stamp that row's
     * sds_last_confirmed_at, then re-sync the RM-level date to the max
     * across the RM's rows. updated_at is explicitly preserved — a
     * confirmation is metadata, not a content change, so downstream
     * SDSs must not be flagged stale (same rationale as addSds()).
     *
     * @return int|null  The owning raw_material_id, or null if no such row.
     */
    public static function markSdsRowConfirmed(int $sdsId, string $dateYmd): ?int
    {
        $db  = Database::getInstance();
        $row = $db->fetch("SELECT raw_material_id FROM raw_material_sds WHERE id = ?", [$sdsId]);
        if (!$row) {
            return null;
        }
        $db->query(
            "UPDATE raw_material_sds SET sds_last_confirmed_at = ? WHERE id = ?",
            [$dateYmd, $sdsId]
        );
        $rmId = (int) $row['raw_material_id'];
        self::syncRmConfirmedDate($rmId);
        return $rmId;
    }

    /**
     * RM-level "confirmed current": confirms the current SDS of EVERY
     * supplier on this RM at once. Kept for callers that predate
     * per-supplier SDSs (legacy route, Stale RM SDS summary action).
     */
    public static function markSdsConfirmed(int $id, string $dateYmd): void
    {
        $db = Database::getInstance();
        foreach (self::getCurrentSdsBySupplier($id) as $cur) {
            $db->query(
                "UPDATE raw_material_sds SET sds_last_confirmed_at = ? WHERE id = ?",
                [$dateYmd, (int) $cur['id']]
            );
        }
        self::syncRmConfirmedDate($id, $dateYmd);
    }

    /**
     * raw_materials.sds_last_confirmed_at := MAX over the RM's SDS rows
     * (raised to $atLeast if given), with updated_at explicitly
     * preserved so bulk publish doesn't see a content change.
     */
    private static function syncRmConfirmedDate(int $rmId, ?string $atLeast = null): void
    {
        $db  = Database::getInstance();
        $row = $db->fetch(
            "SELECT MAX(sds_last_confirmed_at) AS mx FROM raw_material_sds WHERE raw_material_id = ?",
            [$rmId]
        );
        $mx = $row['mx'] ?? null;
        if ($atLeast !== null && $atLeast !== '' && ($mx === null || $atLeast > $mx)) {
            $mx = $atLeast;   // ISO dates compare correctly as strings
        }
        $db->query(
            "UPDATE raw_materials SET sds_last_confirmed_at = ?, updated_at = updated_at WHERE id = ?",
            [$mx, $rmId]
        );
    }

    /**
     * Add a new SDS file to the history (never overwrites previous entries).
     *
     * @return int  New raw_material_sds ID.
     */
    public static function addSds(
        int $rmId,
        string $filePath,
        string $originalFilename,
        ?int $fileSize,
        ?string $notes,
        ?int $userId,
        ?string $dateReceived = null,
        ?string $supplier = null
    ): int {
        $db = Database::getInstance();

        $supplier     = ($supplier !== null && trim($supplier) !== '') ? trim($supplier) : null;
        $dateReceived = ($dateReceived !== null && $dateReceived !== '') ? $dateReceived : null;

        $id = (int) $db->insert('raw_material_sds', [
            'raw_material_id'       => $rmId,
            'supplier'              => $supplier,
            'file_path'             => $filePath,
            'original_filename'     => $originalFilename,
            'file_size'             => $fileSize,
            'notes'                 => $notes,
            'uploaded_by'           => $userId,
            'sds_date_received'     => $dateReceived,
            // A fresh upload is, by definition, confirmed current as of
            // its received date. This is the per-supplier date the RM
            // edit page and Stale RM SDS page use.
            'sds_last_confirmed_at' => $dateReceived,
        ]);

        // Keep the legacy "latest SDS overall" pointer for consumers that
        // still want a single file (RM list, SDS Book), and re-sync the
        // RM-level confirmed date to the max across all suppliers. Both
        // EXPLICITLY preserve updated_at:
        //
        //   Bulk publish's staleness check compares sds_versions.
        //   published_at against MAX(raw_materials.updated_at, …) across
        //   the formula tree. Uploading a vendor SDS PDF is metadata — it
        //   doesn't change any hazard/composition field that would require
        //   regenerating downstream SDSs — so it must not look "newer" to
        //   the publisher. `updated_at = updated_at` suppresses MySQL's ON
        //   UPDATE CURRENT_TIMESTAMP for the statement. Any genuine content
        //   change goes through RawMaterial::update() in the same request
        //   and bumps updated_at there, correctly.
        $db->query(
            "UPDATE raw_materials SET supplier_sds_path = ?, updated_at = updated_at WHERE id = ?",
            [$filePath, $rmId]
        );
        self::syncRmConfirmedDate($rmId, $dateReceived);

        return $id;
    }

    /**
     * Look up a CAS number in cas_master and regulatory tables to find its chemical name.
     */
    public static function lookupCas(string $cas): ?array
    {
        $db = Database::getInstance();

        // Try cas_master first (includes all seeded exposure limit chemicals)
        $row = $db->fetch(
            "SELECT cas_number, preferred_name AS chemical_name FROM cas_master WHERE cas_number = ?",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        // Try prop65_list
        $row = $db->fetch(
            "SELECT cas_number, chemical_name FROM prop65_list WHERE cas_number = ?",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        // Try sara313_list
        $row = $db->fetch(
            "SELECT cas_number, chemical_name FROM sara313_list WHERE cas_number = ?",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        // Try carcinogen_list
        $row = $db->fetch(
            "SELECT cas_number, chemical_name FROM carcinogen_list WHERE cas_number = ? LIMIT 1",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        // Try hap_list
        $row = $db->fetch(
            "SELECT cas_number, chemical_name FROM hap_list WHERE cas_number = ?",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        // Try exposure limits (hazard_source_records) as final fallback
        $row = $db->fetch(
            "SELECT cas_number, JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.chemical_name')) AS chemical_name
             FROM hazard_source_records
             WHERE cas_number = ? AND is_current = 1
             LIMIT 1",
            [$cas]
        );
        if ($row && !empty($row['chemical_name'])) {
            return $row;
        }

        return null;
    }

    /**
     * Get all exposure limits for a CAS number from the exposure_limits table.
     *
     * Returns an array of limit rows grouped by source.
     */
    public static function getExposureLimits(string $cas): array
    {
        $db = Database::getInstance();
        return $db->fetchAll(
            "SELECT el.limit_type, el.value, el.units, el.notes,
                    hsr.source_name, hsr.source_ref
             FROM exposure_limits el
             JOIN hazard_source_records hsr ON hsr.id = el.hazard_source_record_id AND hsr.is_current = 1
             WHERE el.cas_number = ?
             ORDER BY hsr.source_name, el.limit_type, el.units",
            [$cas]
        );
    }

    /**
     * Get regulatory list membership for a CAS number.
     *
     * Returns an array of list names the CAS appears in.
     */
    public static function getRegulatoryLists(string $cas): array
    {
        $db    = Database::getInstance();
        $lists = [];

        // Exposure limit sources
        $sources = $db->fetchAll(
            "SELECT DISTINCT source_name FROM hazard_source_records WHERE cas_number = ? AND is_current = 1",
            [$cas]
        );
        $sourceMap = [
            'OSHA'      => 'OSHA PEL',
            'osha_pel'  => 'OSHA PEL',
            'NIOSH'     => 'NIOSH REL',
            'niosh'     => 'NIOSH REL',
            'ACGIH'     => 'ACGIH TLV',
            'acgih_tlv' => 'ACGIH TLV',
        ];
        foreach ($sources as $s) {
            $key = $s['source_name'];
            if (isset($sourceMap[$key])) {
                $lists[] = $sourceMap[$key];
            }
        }

        // Regulatory chemical lists
        if ($db->fetch("SELECT 1 FROM prop65_list WHERE cas_number = ?", [$cas])) {
            $lists[] = 'CA Prop 65';
        }
        if ($db->fetch("SELECT 1 FROM sara313_list WHERE cas_number = ?", [$cas])) {
            $lists[] = 'SARA 313';
        }
        if ($db->fetch("SELECT 1 FROM carcinogen_list WHERE cas_number = ? AND NOT (UPPER(agency) = 'IARC' AND UPPER(TRIM(classification)) IN ('GROUP 3', '3')) LIMIT 1", [$cas])) { // #21
            $lists[] = 'Carcinogen';
        }
        if ($db->fetch("SELECT 1 FROM hap_list WHERE cas_number = ?", [$cas])) {
            $lists[] = 'HAP';
        }

        return $lists;
    }

    /* ------------------------------------------------------------------
     *  Formula usage check
     * ----------------------------------------------------------------*/

    /**
     * Return formula/finished-good info for every formula that uses this raw material.
     *
     * @return array  List of rows with formula_id, finished_good_id, product_code, version.
     */
    public static function getUsedInFormulas(int $id): array
    {
        $db = Database::getInstance();
        return $db->fetchAll(
            "SELECT DISTINCT f.id AS formula_id, f.finished_good_id,
                    fg.product_code, f.version, f.is_current
             FROM formula_lines fl
             JOIN formulas f ON f.id = fl.formula_id
             JOIN finished_goods fg ON fg.id = f.finished_good_id
             WHERE fl.raw_material_id = ?
             ORDER BY fg.product_code, f.version DESC",
            [$id]
        );
    }
}
