<?php

declare(strict_types=1);

namespace SDS\Models;

use SDS\Core\Database;

/**
 * PrivateLabelItem Model — the private label registry.
 *
 * One row = "manufacturer M sells product P under identity I", where P is
 * a finished good (finished_good_id) or, from migration 077, a raw material
 * (raw_material_id): exactly one of the two. A raw-material item's
 * documents are built directly from the raw material's own data (what a
 * resale SDS of it would print); no SDS is ever written under the raw
 * material's own code for it (owner, 2026-12-21: "I'd never sell it under
 * the base raw material code"), so it has no base sheet and its
 * private_label_sds rows carry source_fg_version NULL. It goes stale when
 * the raw material's data changes (rawMaterialDataChangedAt(), status()).
 * Identity precedence (resolved at publish time by PrivateLabelPublisher):
 *   custom_code  ->  shared alias (alias_id)  ->  base product.
 *
 * Every finder returns the same "joined row": all private_label_items
 * columns plus
 *   fg_product_code, fg_description, fg_is_active          (NULL for a raw material),
 *   rm_internal_code, rm_description, rm_sds_not_required,
 *   rm_is_resale                                          (NULL for a finished good),
 *   manufacturer_name, manufacturer_updated_at, manufacturer_logo_path,
 *   alias_customer_code, alias_description, alias_internal_code_base.
 * baseProduct() reads either kind from it.
 *
 * Deploy window: update.sh copies the code before it runs migration 077,
 * so SQL names private_label_items.raw_material_id or
 * private_label_sds.raw_material_id only when hasRawMaterialColumn() (both
 * exist; rawMaterialJoin() for joins).
 *
 * Staleness: private_label_items.updated_at is a staleness input, so
 * update() writes `updated_at = updated_at` whenever none of the identity
 * fields (alias_id / custom_code / custom_description) actually change.
 */
final class PrivateLabelItem
{
    /** Shown by validate() and by callers that catch \PDOException code 23000. */
    public const DUPLICATE_MESSAGE = 'This manufacturer already has an item with that code / alias / base product.';

    /* ------------------------------------------------------------------
     *  Schema (migration 077)
     * ----------------------------------------------------------------*/

    /**
     * Do private_label_items.raw_material_id AND private_label_sds.raw_material_id
     * both exist yet (migration 077)? Cached per process, as
     * RawMaterial::hasIsResaleColumn(). update.sh copies the code before it
     * runs migrations, so every query that names either column checks this
     * first. Both, not only the items column: the answer also decides joins,
     * filters and inserts on private_label_sds (rawMaterialJoin('pl'),
     * PrivateLabelPublisher::publishOne()), and 077 rebuilds that table first
     * and adds the items column last, so a run that stops part-way (or is
     * still rebuilding private_label_sds) keeps every page on its pre-077
     * queries. The row comes back only when the count is 2.
     */
    public static function hasRawMaterialColumn(?Database $db = null): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = ($db ?? Database::getInstance())->fetch(
                    "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('private_label_items', 'private_label_sds') AND COLUMN_NAME = 'raw_material_id'
                     HAVING COUNT(*) = 2"
                ) !== null;
            } catch (\Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /**
     * "LEFT JOIN raw_materials rm" on the raw_material_id of $alias (a
     * private_label_items or private_label_sds alias). Before migration 077
     * (either table without the column: hasRawMaterialColumn()) the join
     * matches nothing (ON 1 = 0), so rm.* reads NULL and every item is a
     * finished-good item.
     */
    public static function rawMaterialJoin(string $alias, ?Database $db = null): string
    {
        return self::hasRawMaterialColumn($db)
            ? "LEFT JOIN raw_materials rm ON rm.id = {$alias}.raw_material_id"
            : 'LEFT JOIN raw_materials rm ON 1 = 0';
    }

    /* ------------------------------------------------------------------
     *  Shared select fragment
     * ----------------------------------------------------------------*/

    private static function selectFragment(): string
    {
        return "SELECT i.*,
                       fg.product_code        AS fg_product_code,
                       fg.description         AS fg_description,
                       fg.is_active           AS fg_is_active,
                       rm.internal_code       AS rm_internal_code,
                       rm.supplier_product_name AS rm_description,
                       rm.sds_not_required    AS rm_sds_not_required,
                       rm.is_resale           AS rm_is_resale,
                       m.name                 AS manufacturer_name,
                       m.updated_at           AS manufacturer_updated_at,
                       m.logo_path            AS manufacturer_logo_path,
                       a.customer_code        AS alias_customer_code,
                       a.description          AS alias_description,
                       a.internal_code_base   AS alias_internal_code_base
                FROM private_label_items i
                LEFT JOIN finished_goods fg ON fg.id = i.finished_good_id
                " . self::rawMaterialJoin('i') . "
                JOIN manufacturers  m  ON m.id  = i.manufacturer_id
                LEFT JOIN aliases   a  ON a.id  = i.alias_id";
    }

    /**
     * ORDER BY custom code -> shared alias code without its pack size
     * (customer_code_base, the pack extension list: UV00-9500-2G ->
     * UV00-9500, what the next publish prints) -> FG code -> raw material code.
     */
    private static function orderFragment(): string
    {
        $cb = \SDS\Services\PackExtensions::baseColumnSql(null, 'a');   // customer_code before migration 074
        return "ORDER BY COALESCE(i.custom_code, NULLIF({$cb}, ''), fg.product_code, rm.internal_code) ASC, i.id ASC";
    }

    /* ------------------------------------------------------------------
     *  Finders
     * ----------------------------------------------------------------*/

    /**
     * Find one item (joined row) by primary key.
     */
    public static function findById(int $id): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(self::selectFragment() . " WHERE i.id = ?", [$id]);
    }

    /**
     * Items of one manufacturer (joined rows), ordered by resolved code.
     *
     * @param bool   $includeRetired  false = active items only
     * @param string $search          matches custom_code, alias customer_code,
     *                                FG product_code, raw material internal_code and the
     *                                custom / alias / FG / raw material (supplier product name) descriptions
     */
    public static function forManufacturer(int $mfgId, bool $includeRetired = false, string $search = ''): array
    {
        $db = Database::getInstance();

        $where  = ['i.manufacturer_id = ?'];
        $params = [$mfgId];

        if (!$includeRetired) {
            $where[] = 'i.is_active = 1';
        }

        $search = trim($search);
        if ($search !== '') {
            $like    = '%' . $search . '%';
            $where[] = '(i.custom_code LIKE ? OR a.customer_code LIKE ? OR fg.product_code LIKE ? OR rm.internal_code LIKE ?
                         OR i.custom_description LIKE ? OR a.description LIKE ? OR fg.description LIKE ? OR rm.supplier_product_name LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like, $like, $like, $like);
        }

        return $db->fetchAll(
            self::selectFragment() . ' WHERE ' . implode(' AND ', $where) . ' ' . self::orderFragment(),
            $params
        );
    }

    /**
     * Active items of one finished good (joined rows) — the cascade lookup.
     *
     * @param bool $autoOnly  true = only items with auto_republish = 1
     */
    public static function forFinishedGood(int $fgId, bool $autoOnly = true): array
    {
        $db = Database::getInstance();

        $sql = self::selectFragment() . ' WHERE i.finished_good_id = ? AND i.is_active = 1';
        if ($autoOnly) {
            $sql .= ' AND i.auto_republish = 1';
        }
        $sql .= ' ' . self::orderFragment();

        return $db->fetchAll($sql, [$fgId]);
    }

    /**
     * Active items of one raw material (joined rows), as forFinishedGood().
     * [] before migration 077.
     *
     * @param bool $autoOnly  true = only items with auto_republish = 1
     */
    public static function forRawMaterial(int $rmId, bool $autoOnly = true): array
    {
        $db = Database::getInstance();
        if ($rmId <= 0 || !self::hasRawMaterialColumn($db)) {
            return [];
        }

        $sql = self::selectFragment() . ' WHERE i.raw_material_id = ? AND i.is_active = 1';
        if ($autoOnly) {
            $sql .= ' AND i.auto_republish = 1';
        }
        $sql .= ' ' . self::orderFragment();

        return $db->fetchAll($sql, [$rmId]);
    }

    /**
     * Every active item made from a raw material (joined rows, frozen ones
     * included), for bulk publish (BulkPublishController::
     * computeRawMaterialPrivateLabels()). [] before migration 077.
     */
    public static function activeRawMaterialItems(): array
    {
        $db = Database::getInstance();
        if (!self::hasRawMaterialColumn($db)) {
            return [];
        }
        return $db->fetchAll(
            self::selectFragment() . ' WHERE i.raw_material_id IS NOT NULL AND i.is_active = 1 ' . self::orderFragment()
        );
    }

    /* ------------------------------------------------------------------
     *  Base product (finished good or raw material), DB-free
     * ----------------------------------------------------------------*/

    /**
     * Parse a product key from a form or link: "fg:N" or "rm:N" (trimmed,
     * case-insensitive), or bare digits N (= "fg:N": old forms and links).
     *
     * @return array{kind:string,id:int}|null  null for anything else (or N = 0)
     */
    public static function parseProductKey(string $key): ?array
    {
        $key = trim($key);
        if (preg_match('/^(fg|rm):(\d{1,10})$/i', $key, $m)) {
            $kind = strtolower($m[1]);
            $id   = (int) $m[2];
        } elseif (preg_match('/^\d{1,10}$/', $key)) {
            $kind = 'fg';
            $id   = (int) $key;
        } else {
            return null;
        }
        return $id > 0 ? ['kind' => $kind, 'id' => $id] : null;
    }

    /**
     * The base product of a joined row (or of a pseudo-row with the same
     * keys; a bare fg_* array is a finished good).
     *
     *   kind              'fg' | 'rm'
     *   id                finished_good_id | raw_material_id (0 when unknown)
     *   code              FG product_code | raw material internal_code (full, with its pack size)
     *   printed_code      what a sheet of it prints: sds_pack_code(code)
     *   match_code        what a shared alias's internal_code_base must equal:
     *                     the FG code | the raw material code before the first hyphen
     *   description       FG description | trim(supplier_product_name) ('' = the identifier prints the code alone)
     *   label             'finished good' | 'raw material'
     *   link              /sds/N | /raw-materials/N/edit (the data its documents are built from)
     *   sds_not_required  raw material marked No SDS required (always false for a finished good)
     *
     * @return array{kind:string,id:int,code:string,printed_code:string,match_code:string,description:string,label:string,link:string,sds_not_required:bool}
     */
    public static function baseProduct(array $row): array
    {
        $rmId = (int) ($row['raw_material_id'] ?? 0);
        if ($rmId > 0) {
            $code = trim((string) ($row['rm_internal_code'] ?? ''));
            return [
                'kind'             => 'rm',
                'id'               => $rmId,
                'code'             => $code,
                'printed_code'     => sds_pack_code($code),
                'match_code'       => \SDS\Services\AliasResolver::stripPack($code),
                'description'      => trim((string) ($row['rm_description'] ?? '')),
                'label'            => 'raw material',
                'link'             => '/raw-materials/' . $rmId . '/edit',
                'sds_not_required' => (int) ($row['rm_sds_not_required'] ?? 0) === 1,
            ];
        }

        $fgId = (int) ($row['finished_good_id'] ?? 0);
        $code = (string) ($row['fg_product_code'] ?? '');
        return [
            'kind'             => 'fg',
            'id'               => $fgId,
            'code'             => $code,
            'printed_code'     => sds_pack_code($code),
            'match_code'       => $code,
            'description'      => (string) ($row['fg_description'] ?? ''),
            'label'            => 'finished good',
            'link'             => '/sds/' . $fgId,
            'sds_not_required' => false,
        ];
    }

    /**
     * The product row of a key: FinishedGood::findById() or
     * RawMaterial::findById(), plus 'kind' => 'fg' | 'rm'. null when the
     * row does not exist (or the kind is unknown).
     */
    public static function productRow(string $kind, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $row = match ($kind) {
            'fg'    => FinishedGood::findById($id),
            'rm'    => RawMaterial::findById($id),
            default => null,
        };
        return $row !== null ? $row + ['kind' => $kind] : null;
    }

    /**
     * DB-free: the base-product keys of a joined row (finished_good_id,
     * raw_material_id, fg_*, rm_*) for a productRow() result, so a pseudo
     * item (a live preview of an unsaved item) reads like a stored one.
     */
    public static function joinedBaseKeys(array $product): array
    {
        $isRm = ($product['kind'] ?? 'fg') === 'rm';
        $id   = (int) ($product['id'] ?? 0);
        return [
            'finished_good_id'    => $isRm ? null : $id,
            'raw_material_id'     => $isRm ? $id : null,
            'fg_product_code'     => $isRm ? null : ($product['product_code'] ?? null),
            'fg_description'      => $isRm ? null : ($product['description'] ?? null),
            'fg_is_active'        => $isRm ? null : ($product['is_active'] ?? null),
            'rm_internal_code'    => $isRm ? ($product['internal_code'] ?? null) : null,
            'rm_description'      => $isRm ? ($product['supplier_product_name'] ?? null) : null,
            'rm_sds_not_required' => $isRm ? (int) ($product['sds_not_required'] ?? 0) : null,
            'rm_is_resale'        => $isRm ? (int) ($product['is_resale'] ?? 0) : null,
        ];
    }

    /**
     * May an alias with this internal_code_base be printed for this base
     * product (a baseProduct() result)? Validation, the live preview and the
     * publish-time re-check (R4) share this rule.
     *   Finished good: internal_code_base is its product code (as before 077).
     *   Raw material:  internal_code_base is its code before the first hyphen
     *                  AND the alias resolves to this very row
     *                  (AliasResolver::sourceForBase(): no finished good with a
     *                  current formula has that code, and this is the lowest id
     *                  for the base) — the rule SDSController::
     *                  publishResaleAliases() applies, so a pack sibling never
     *                  prints an alias that resolves to another row.
     */
    public static function aliasBelongsTo(array $base, string $aliasInternalBase, ?Database $db = null): bool
    {
        if (strcasecmp($aliasInternalBase, (string) ($base['match_code'] ?? '')) !== 0) {
            return false;
        }
        if (($base['kind'] ?? 'fg') !== 'rm') {
            return true;
        }
        $src = \SDS\Services\AliasResolver::sourceForBase($aliasInternalBase, $db ?? Database::getInstance());
        return $src !== null && $src['fg'] === null && (int) $src['rm'] === (int) ($base['id'] ?? 0);
    }

    /**
     * The finished good (with a current formula) whose product code is this
     * raw material's code before the first hyphen, else null. Such a raw
     * material's SDS comes from the finished good everywhere (bulk publish
     * never treats it as a resale candidate, its aliases and shipments
     * resolve to the finished good), so it cannot be a private label base:
     * the item belongs on the finished good.
     */
    public static function shadowingFinishedGood(string $internalCode, ?Database $db = null): ?string
    {
        $base = \SDS\Services\AliasResolver::stripPack(trim($internalCode));
        if ($base === '') {
            return null;
        }
        $fg = ($db ?? Database::getInstance())->fetch(
            "SELECT fg.product_code
               FROM finished_goods fg
              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.product_code = ?
              LIMIT 1",
            [$base]
        );
        return $fg !== null ? (string) $fg['product_code'] : null;
    }

    /** DB-free: the refusal for a raw material shadowed by a finished good (shadowingFinishedGood()). */
    public static function shadowedMessage(string $rmCode, string $fgCode): string
    {
        return "Raw material {$rmCode} has the code of finished good {$fgCode}, which has a current formula, "
            . "so its SDS comes from that finished good. Add the item on finished good {$fgCode} instead.";
    }

    /* ------------------------------------------------------------------
     *  Create / Update
     * ----------------------------------------------------------------*/

    /**
     * Insert a registry row and return its id.
     *
     * Keys: manufacturer_id, finished_good_id OR raw_material_id (exactly
     * one), alias_id, custom_code, custom_description, is_active,
     * auto_republish, notes, created_by.
     * Optional identity_mode ('base' | 'shared_alias' | 'custom') forces the
     * identity fields the same way validate() interprets it.
     * '' is normalised to NULL for alias_id / custom_code / custom_description / notes.
     * raw_material_id is only written when set, so a finished-good create
     * also works before migration 077.
     *
     * @throws \InvalidArgumentException when manufacturer_id / the product are missing, or both products are given
     * @throws \PDOException             (code 23000) on a uq_pli_mfg_identity collision
     */
    public static function create(array $data): int
    {
        $db = Database::getInstance();

        $mfgId = (int) ($data['manufacturer_id'] ?? 0);
        $fgId  = (int) ($data['finished_good_id'] ?? 0);
        $rmId  = (int) ($data['raw_material_id'] ?? 0);
        if ($mfgId <= 0) {
            throw new \InvalidArgumentException('Manufacturer is required.');
        }
        if ($fgId <= 0 && $rmId <= 0) {
            throw new \InvalidArgumentException('Product is required.');
        }
        if ($fgId > 0 && $rmId > 0) {
            throw new \InvalidArgumentException('Choose a finished good or a raw material, not both.');
        }

        $identity = array_merge(
            ['alias_id' => null, 'custom_code' => null, 'custom_description' => null],
            self::normaliseIdentity($data)
        );

        $createdBy = (int) ($data['created_by'] ?? 0);

        $row = [
            'manufacturer_id'    => $mfgId,
            'finished_good_id'   => $fgId > 0 ? $fgId : null,
            'alias_id'           => $identity['alias_id'],
            'custom_code'        => $identity['custom_code'],
            'custom_description' => $identity['custom_description'],
            'is_active'          => array_key_exists('is_active', $data) ? self::toFlag($data['is_active']) : 1,
            'auto_republish'     => array_key_exists('auto_republish', $data) ? self::toFlag($data['auto_republish']) : 1,
            'notes'              => self::nullIfBlank($data['notes'] ?? null),
            'created_by'         => $createdBy > 0 ? $createdBy : null,
        ];
        if ($rmId > 0) {
            $row['raw_material_id'] = $rmId;
        }

        return (int) $db->insert('private_label_items', $row);
    }

    /**
     * Update a registry row.
     *
     * Only alias_id, custom_code, custom_description, is_active,
     * auto_republish and notes may change (manufacturer_id / finished_good_id /
     * raw_material_id never do). Keys absent from $data are left untouched. '' -> NULL.
     * Optional identity_mode is applied exactly as in create().
     *
     * When none of alias_id / custom_code / custom_description differ from
     * the stored row the statement carries `updated_at = updated_at`, so a
     * metadata-only edit (notes, retire, freeze) never flags the item stale.
     *
     * @throws \RuntimeException when the item does not exist
     * @throws \PDOException     (code 23000) on a uq_pli_mfg_identity collision
     */
    public static function update(int $id, array $data): void
    {
        $db = Database::getInstance();

        $current = $db->fetch(
            "SELECT id, alias_id, custom_code, custom_description FROM private_label_items WHERE id = ?",
            [$id]
        );
        if ($current === null) {
            throw new \RuntimeException('Private label item #' . $id . ' not found.');
        }

        $set    = [];
        $params = [];

        // Identity fields — compare against the stored row
        $identityChanged = false;
        foreach (self::normaliseIdentity($data) as $col => $newVal) {
            $oldVal = $current[$col];
            if ($col === 'alias_id') {
                $oldVal = $oldVal !== null ? (int) $oldVal : null;
            }
            if ($newVal !== $oldVal) {
                $identityChanged = true;
            }
            $set[]    = "`{$col}` = ?";
            $params[] = $newVal;
        }

        // Metadata fields
        if (array_key_exists('is_active', $data)) {
            $set[]    = '`is_active` = ?';
            $params[] = self::toFlag($data['is_active']);
        }
        if (array_key_exists('auto_republish', $data)) {
            $set[]    = '`auto_republish` = ?';
            $params[] = self::toFlag($data['auto_republish']);
        }
        if (array_key_exists('notes', $data)) {
            $set[]    = '`notes` = ?';
            $params[] = self::nullIfBlank($data['notes']);
        }

        if (empty($set)) {
            return;
        }

        if (!$identityChanged) {
            // Suppress ON UPDATE CURRENT_TIMESTAMP — nothing the SDS prints changed.
            $set[] = '`updated_at` = `updated_at`';
        }

        $params[] = $id;
        $db->query(
            'UPDATE `private_label_items` SET ' . implode(', ', $set) . ' WHERE `id` = ?',
            $params
        );
    }

    /* ------------------------------------------------------------------
     *  Identity key / validation
     * ----------------------------------------------------------------*/

    /**
     * Same CASE as the DB generated column identity_key (migration 077):
     *   "code:X" | "alias:N" | "rm:N" (raw material, $rmId > 0) | "fg:N"
     */
    public static function identityKey(?string $customCode, ?int $aliasId, int $fgId, int $rmId = 0): string
    {
        if ($customCode !== null && $customCode !== '') {
            return 'code:' . $customCode;
        }
        if ($aliasId !== null && $aliasId > 0) {
            return 'alias:' . $aliasId;
        }
        if ($rmId > 0) {
            return 'rm:' . $rmId;
        }
        return 'fg:' . $fgId;
    }

    /**
     * Validate item data before create()/update().
     *
     * @param array    $data       Form data (manufacturer_id, finished_good_id or raw_material_id,
     *                             identity_mode, alias_id, custom_code, custom_description, notes, ...)
     * @param array    $product    productRow() of the chosen product (the stored item's product on
     *                             edit): a finished_goods or raw_materials row plus 'kind' ('fg' | 'rm';
     *                             a row without 'kind' is a finished good). Pass [] when the lookup failed.
     * @param int|null $excludeId  The item being edited (excluded from the uniqueness check)
     * @return string|null         User-facing error, or null when valid
     */
    public static function validate(array $data, array $product, ?int $excludeId = null): ?string
    {
        $db = Database::getInstance();

        // --- Product: a finished good, or (migration 077) a raw material ---
        $isRm   = ($product['kind'] ?? 'fg') === 'rm';
        $baseId = (int) ($product['id'] ?? 0);
        if ($baseId <= 0) {
            return 'Please select a valid product.';
        }
        $col   = $isRm ? 'raw_material_id' : 'finished_good_id';
        $other = $isRm ? 'finished_good_id' : 'raw_material_id';
        if ((isset($data[$col]) && (int) $data[$col] !== $baseId) || (int) ($data[$other] ?? 0) > 0) {
            if ($excludeId !== null) {
                return 'The base product of an existing item cannot be changed. Create a new item instead.';
            }
            return 'Please select a valid product.';
        }
        if ($isRm && !self::hasRawMaterialColumn($db)) {
            return 'Raw materials can be chosen once the database update (migration 077) has been applied.';
        }

        $fgId   = $isRm ? 0 : $baseId;
        $rmId   = $isRm ? $baseId : 0;
        $fgCode = (string) ($product['product_code'] ?? ('#' . $fgId));
        $rmCode = trim((string) ($product['internal_code'] ?? ''));
        if ($rmCode === '') {
            $rmCode = '#' . $rmId;
        }

        $stored = null;
        if ($excludeId !== null) {
            $rmCol  = self::hasRawMaterialColumn($db) ? 'raw_material_id' : 'NULL AS raw_material_id';
            $stored = $db->fetch(
                "SELECT id, manufacturer_id, finished_good_id, {$rmCol}, alias_id, custom_code, custom_description
                 FROM private_label_items WHERE id = ?",
                [$excludeId]
            );
            if ($stored === null) {
                return 'Private label item not found.';
            }
            if ((int) ($stored['finished_good_id'] ?? 0) !== $fgId || (int) ($stored['raw_material_id'] ?? 0) !== $rmId) {
                return 'The base product of an existing item cannot be changed. Create a new item instead.';
            }
        }

        if (!$isRm) {
            if ((int) ($product['is_active'] ?? 0) !== 1) {
                return "Finished good {$fgCode} is inactive and cannot have private label items.";
            }

            $formula = $db->fetch(
                "SELECT id FROM formulas WHERE finished_good_id = ? AND is_current = 1 LIMIT 1",
                [$fgId]
            );
            if ($formula === null) {
                return "Finished good {$fgCode} has no current formula, so an SDS cannot be generated for it.";
            }
        } else {
            // Every raw material may be a base (owner, 2026-12-21), except one
            // that gets no SDS at all, and one whose SDS comes from a finished
            // good. Review state and composition are publish-time gates
            // (PrivateLabelPublisher::rawMaterialBlock()), shown on the form.
            if (RawMaterial::isSdsNotRequired($product)) {
                return RawMaterial::sdsNotRequiredMessage($rmCode);
            }
            $shadow = self::shadowingFinishedGood($rmCode, $db);
            if ($shadow !== null) {
                return self::shadowedMessage($rmCode, $shadow);
            }
        }

        // --- Manufacturer ---
        $mfgId = $stored !== null ? (int) $stored['manufacturer_id'] : (int) ($data['manufacturer_id'] ?? 0);
        if ($mfgId <= 0) {
            return 'Please select a manufacturer.';
        }
        $mfg = $db->fetch("SELECT id FROM manufacturers WHERE id = ?", [$mfgId]);
        if ($mfg === null) {
            return 'Manufacturer not found.';
        }

        // --- Effective identity (stored values + submitted changes + identity_mode) ---
        $effective = [
            'alias_id'           => $stored !== null && $stored['alias_id'] !== null ? (int) $stored['alias_id'] : null,
            'custom_code'        => $stored['custom_code'] ?? null,
            'custom_description' => $stored['custom_description'] ?? null,
        ];
        foreach (self::normaliseIdentity($data) as $col => $val) {
            $effective[$col] = $val;
        }

        $aliasId    = $effective['alias_id'];
        $customCode = $effective['custom_code'];
        $customDesc = $effective['custom_description'];

        $mode = isset($data['identity_mode']) ? trim((string) $data['identity_mode']) : null;
        if ($mode !== null && $mode !== '') {
            switch ($mode) {
                case 'base':
                    // normaliseIdentity() already forced alias_id / custom_code to NULL
                    break;
                case 'shared_alias':
                    if ($aliasId === null) {
                        return 'Please select a shared alias from the main alias list.';
                    }
                    break;
                case 'custom':
                    if ($customCode === null) {
                        return 'Enter the manufacturer-specific product code.';
                    }
                    break;
                default:
                    return 'Invalid identity mode.';
            }
        }

        // --- Lengths ---
        if ($customCode !== null && mb_strlen($customCode) > 100) {
            return 'Product code must be 100 characters or fewer.';
        }
        if ($customDesc !== null && mb_strlen($customDesc) > 500) {
            return 'Description must be 500 characters or fewer.';
        }
        $notes = self::nullIfBlank($data['notes'] ?? null);
        if ($notes !== null && mb_strlen($notes) > 500) {
            return 'Notes must be 500 characters or fewer.';
        }

        // --- Shared alias must belong to this product (aliasBelongsTo()) ---
        if ($aliasId !== null) {
            $alias = $db->fetch(
                "SELECT id, customer_code, internal_code_base FROM aliases WHERE id = ?",
                [$aliasId]
            );
            if ($alias === null) {
                return 'Selected alias not found.';
            }
            $base = self::baseProduct(self::joinedBaseKeys($product));
            if (!self::aliasBelongsTo($base, (string) $alias['internal_code_base'], $db)) {
                return 'Alias ' . \SDS\Services\PackExtensions::strip((string) $alias['customer_code'])
                    . ($isRm ? " does not belong to raw material {$rmCode}." : " does not belong to finished good {$fgCode}.");
            }
        }

        // --- Uniqueness pre-check (DB UNIQUE uq_pli_mfg_identity is the real guard) ---
        $key    = self::identityKey($customCode, $aliasId, $fgId, $rmId);
        $sql    = "SELECT id FROM private_label_items WHERE manufacturer_id = ? AND identity_key = ?";
        $params = [$mfgId, $key];
        if ($excludeId !== null) {
            $sql     .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        if ($db->fetch($sql . ' LIMIT 1', $params) !== null) {
            return self::DUPLICATE_MESSAGE;
        }

        return null;
    }

    /* ------------------------------------------------------------------
     *  Published versions / staleness
     * ----------------------------------------------------------------*/

    /**
     * Latest private_label_sds row per (item, language).
     *
     * @return array  [item_id][language] => row (id, item_id, language, version, published_at,
     *                created_at, source_fg_version, product_code, product_description, pdf_path, status, published_by)
     */
    public static function latestByItem(array $itemIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), fn (int $v): bool => $v > 0)));
        if (empty($ids)) {
            return [];
        }

        $db           = Database::getInstance();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = $db->fetchAll(
            "SELECT pl.id, pl.item_id, pl.language, pl.version, pl.published_at, pl.created_at,
                    pl.source_fg_version, pl.product_code, pl.product_description, pl.pdf_path,
                    pl.status, pl.published_by
             FROM private_label_sds pl
             INNER JOIN (
                 SELECT item_id, language, MAX(version) AS max_ver
                 FROM private_label_sds
                 WHERE item_id IN ({$placeholders})
                 GROUP BY item_id, language
             ) mx ON mx.item_id = pl.item_id AND mx.language = pl.language AND mx.max_ver = pl.version
             ORDER BY pl.item_id ASC, pl.language ASC, pl.id DESC",
            $ids
        );

        $out = [];
        foreach ($rows as $row) {
            $itemId = (int) $row['item_id'];
            $lang   = (string) $row['language'];
            if (isset($out[$itemId][$lang])) {
                continue; // duplicate version rows (pre-052): keep the most recent insert
            }
            $row['version']           = (int) $row['version'];
            $row['source_fg_version'] = $row['source_fg_version'] !== null ? (int) $row['source_fg_version'] : null;
            $out[$itemId][$lang]      = $row;
        }

        return $out;
    }

    /**
     * Latest published base (alias_id IS NULL) SDS version per finished good.
     *
     * @return array  fg_id => int version (FGs with no published base SDS are absent)
     */
    public static function fgLatestBaseVersions(array $fgIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $fgIds), fn (int $v): bool => $v > 0)));
        if (empty($ids)) {
            return [];
        }

        $db           = Database::getInstance();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $rows = $db->fetchAll(
            "SELECT finished_good_id, MAX(version) AS max_ver
             FROM sds_versions
             WHERE finished_good_id IN ({$placeholders})
               AND alias_id IS NULL
               AND status = 'published'
               AND is_deleted = 0
             GROUP BY finished_good_id",
            $ids
        );

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['finished_good_id']] = (int) $row['max_ver'];
        }
        return $out;
    }

    /**
     * When the data of each raw material last changed (owner, 2026-12-21:
     * the staleness input of a raw-material item, which has no base sheet).
     * The same four inputs bulk publish's resale Rule 2 reads, through the
     * same helper (BulkPublishController::rawMaterialUpstreamTimes()): the
     * raw material row, its constituents, active CAS determinations on
     * them, and its resale SDS text edits. Stored UTC, like
     * private_label_sds.published_at (PublishClock), so they compare directly.
     *
     * @param  int[] $rmIds
     * @return array<int,?string>  rm_id => 'Y-m-d H:i:s' (missing raw materials are absent)
     */
    public static function rawMaterialDataChangedAt(array $rmIds, ?Database $db = null): array
    {
        return \SDS\Controllers\BulkPublishController::rawMaterialUpstreamTimes($db ?? Database::getInstance(), $rmIds);
    }

    /**
     * DB-free: when the item's current version (the highest version across
     * languages) was first published — the earliest published_at (else
     * created_at) among its rows at that version, as bulk publish judges a
     * sheet (BulkPublishController::currentVersionPublishedAt()). null when
     * nothing is published.
     *
     * @param array $latestLangs  latestByItem()[item_id] ?? []  (language => row)
     */
    public static function currentVersionFirstPublishedAt(array $latestLangs): ?string
    {
        $v = 0;
        foreach ($latestLangs as $row) {
            $v = max($v, (int) ($row['version'] ?? 0));
        }
        $first = null;
        foreach ($latestLangs as $row) {
            if ((int) ($row['version'] ?? 0) !== $v) {
                continue;
            }
            $at = (string) ($row['published_at'] ?? '');
            if ($at === '') {
                $at = (string) ($row['created_at'] ?? '');
            }
            if ($at !== '' && ($first === null || $at < $first)) {   // UTC strings compared as stored
                $first = $at;
            }
        }
        return $first;
    }

    /**
     * Staleness of one item.
     *
     * A raw-material item (raw_material_id set, migration 077) has no base
     * sheet: instead of the base-version checks (a0)/(a) it is stale when the
     * raw material's data changed after its current version was first
     * published ($rmDataChangedAt later than currentVersionFirstPublishedAt());
     * checks (b)-(d) apply to it unchanged, and it is never 'unknown'.
     * Finished-good items: exactly as before migration 077.
     *
     * @param array       $item             Joined row (is_active, updated_at, manufacturer_updated_at;
     *                                      raw_material_id, rm_internal_code, auto_republish for a raw material)
     * @param array       $latestLangs      latestByItem()[item_id] ?? []  (language => row)
     * @param int|null    $fgLatest         fgLatestBaseVersions()[fg_id] ?? null (finished goods only)
     * @param array       $languages        App::config('sds.supported_languages')
     * @param string|null $rmDataChangedAt  rawMaterialDataChangedAt()[rm_id] ?? null (raw materials only;
     *                                      batch callers pass it — when the argument is left out for a
     *                                      raw-material item it is read here, one item at a time)
     * @return array{code:string,label:string,reason:string,version:?int,source_fg_version:?int}
     *         code: current | stale | never | unknown | retired
     */
    public static function status(array $item, array $latestLangs, ?int $fgLatest, array $languages, ?string $rmDataChangedAt = null): array
    {
        if ((int) ($item['is_active'] ?? 1) === 0) {
            return self::statusResult('retired', 'Retired', '', null, null);
        }

        $rmId = (int) ($item['raw_material_id'] ?? 0);
        if ($rmId > 0) {
            if ($rmDataChangedAt === null && func_num_args() < 5 && !empty($latestLangs)) {
                $rmDataChangedAt = self::rawMaterialDataChangedAt([$rmId])[$rmId] ?? null;
            }
            return self::rawMaterialStatus($item, $latestLangs, $languages, $rmDataChangedAt);
        }

        if (empty($latestLangs)) {
            return self::statusResult(
                'never',
                'Never published',
                'Not generated by bulk publish until the base SDS is republished — use Publish',
                null,
                null
            );
        }

        // V = max version across languages
        $v = 0;
        foreach ($latestLangs as $row) {
            $v = max($v, (int) ($row['version'] ?? 0));
        }

        // C = max created_at among rows at V; S = source_fg_version of a row at V
        $c = null;
        $s = null;
        foreach ($latestLangs as $row) {
            if ((int) ($row['version'] ?? 0) !== $v) {
                continue;
            }
            $created = (string) ($row['created_at'] ?? '');
            if ($created !== '' && ($c === null || strtotime($created) > strtotime($c))) {
                $c = $created;
            }
            if ($s === null && isset($row['source_fg_version']) && $row['source_fg_version'] !== null) {
                $s = (int) $row['source_fg_version'];
            }
        }

        // (a0) the base version this PL was derived from is not (or no longer)
        //      published. Bulk-path PL rows are stamped with the FG's *planned*
        //      next version, which may never have landed (base PDF failure, stop
        //      flag, crashed worker in another batch) or may since have been
        //      soft-deleted by an admin. Evaluated from live sds_versions state
        //      so "Republish stale" picks the item up.
        if ($s !== null && ($fgLatest === null || $fgLatest < $s)) {
            return self::statusResult(
                'stale',
                'Stale',
                $fgLatest === null
                    ? "Derived from base v{$s}, but the finished good has no published base SDS"
                    : "Derived from base v{$s}, which is not published (latest is v{$fgLatest})",
                $v,
                $s
            );
        }

        // (a) base SDS moved on
        if ($s !== null && $fgLatest !== null && $fgLatest > $s) {
            return self::statusResult('stale', 'Stale', "Base SDS v{$fgLatest} is newer than v{$s}", $v, $s);
        }

        $changed = self::itemChangedSince($item, $latestLangs, $languages, $v, $c, $s);
        if ($changed !== null) {
            return $changed;
        }

        if ($s === null) {
            return self::statusResult('unknown', 'Unknown', 'Legacy version — base SDS version unknown', $v, null);
        }

        return self::statusResult('current', 'Current', '', $v, $s);
    }

    /**
     * status() of an active raw-material item (migration 077; owner,
     * 2026-12-21). No base sheet: never published -> 'never'; the raw
     * material's data changed after the current version was first
     * published -> 'stale'; then checks (b)-(d) as for a finished good;
     * otherwise 'current'. source_fg_version is always null.
     */
    private static function rawMaterialStatus(array $item, array $latestLangs, array $languages, ?string $rmDataChangedAt): array
    {
        $code = self::baseProduct($item)['code'];
        $code = $code !== '' ? $code : 'the raw material';

        if (empty($latestLangs)) {
            return self::statusResult(
                'never',
                'Never published',
                (int) ($item['auto_republish'] ?? 1) === 1
                    ? "Bulk publish creates it once {$code} clears the checks — use Publish to do it now"
                    : 'Not generated by bulk publish (automatic republish is off) — use Publish',
                null,
                null
            );
        }

        // V = max version across languages; C = max created_at among rows at V
        $v = 0;
        foreach ($latestLangs as $row) {
            $v = max($v, (int) ($row['version'] ?? 0));
        }
        $c = null;
        foreach ($latestLangs as $row) {
            $created = (string) ($row['created_at'] ?? '');
            if ((int) ($row['version'] ?? 0) === $v && $created !== '' && ($c === null || strtotime($created) > strtotime($c))) {
                $c = $created;
            }
        }

        // (r) the raw material's data changed after V was first published
        //     (bulk publish's resale Rule 2 inputs and comparison: a change
        //     at the same second as the publish is not newer).
        $firstAt = self::currentVersionFirstPublishedAt($latestLangs);
        if ($rmDataChangedAt !== null && $firstAt !== null
            && $rmDataChangedAt > $firstAt) {   // UTC strings compared as stored (as Rule 2)
            return self::statusResult('stale', 'Stale', "{$code}'s data changed since this document was published", $v, null);
        }

        return self::itemChangedSince($item, $latestLangs, $languages, $v, $c, null)
            ?? self::statusResult('current', 'Current', '', $v, null);
    }

    /**
     * status() checks (b)-(d), shared by both kinds of item: identity or
     * manufacturer edited after the last publish (C), or a configured
     * language without a row at V. null when none applies.
     */
    private static function itemChangedSince(array $item, array $latestLangs, array $languages, int $v, ?string $c, ?int $s): ?array
    {
        $cTs = $c !== null ? strtotime($c) : false;

        // (b) identity edited after the last publish
        $itemUpdated = (string) ($item['updated_at'] ?? '');
        if ($cTs !== false && $itemUpdated !== '' && strtotime($itemUpdated) > $cTs) {
            return self::statusResult('stale', 'Stale', 'Identity changed since last publish', $v, $s);
        }

        // (c) manufacturer edited after the last publish
        $mfgUpdated = (string) ($item['manufacturer_updated_at'] ?? '');
        if ($cTs !== false && $mfgUpdated !== '' && strtotime($mfgUpdated) > $cTs) {
            return self::statusResult('stale', 'Stale', 'Manufacturer details changed since last publish', $v, $s);
        }

        // (d) a configured language has no row at V
        foreach ($languages as $lang) {
            $row = $latestLangs[$lang] ?? null;
            if ($row === null || (int) ($row['version'] ?? 0) !== $v) {
                return self::statusResult('stale', 'Stale', 'Missing ' . strtoupper((string) $lang) . " at v{$v}", $v, $s);
            }
        }

        return null;
    }

    /**
     * Every manufacturer (even with 0 items) with private label counts.
     *
     * @param  string $search  matches manufacturer name
     * @return array  manufacturers rows + item_count, active_count, published_count, last_published
     */
    public static function manufacturerSummaries(string $search = ''): array
    {
        $db = Database::getInstance();

        $where  = '';
        $params = [];
        $search = trim($search);
        if ($search !== '') {
            $where    = 'WHERE m.name LIKE ?';
            $params[] = '%' . $search . '%';
        }

        $rows = $db->fetchAll(
            "SELECT m.*,
                    COALESCE(s.item_count, 0)      AS item_count,
                    COALESCE(s.active_count, 0)    AS active_count,
                    COALESCE(s.published_count, 0) AS published_count,
                    s.last_published               AS last_published
             FROM manufacturers m
             LEFT JOIN (
                 SELECT i.manufacturer_id,
                        COUNT(*)                       AS item_count,
                        SUM(CASE WHEN i.is_active = 1 THEN 1 ELSE 0 END) AS active_count,
                        COUNT(pls.item_id)             AS published_count,
                        MAX(pls.last_pub)              AS last_published
                 FROM private_label_items i
                 LEFT JOIN (
                     SELECT item_id, MAX(published_at) AS last_pub
                     FROM private_label_sds
                     WHERE item_id IS NOT NULL
                     GROUP BY item_id
                 ) pls ON pls.item_id = i.id
                 GROUP BY i.manufacturer_id
             ) s ON s.manufacturer_id = m.id
             {$where}
             ORDER BY m.name ASC",
            $params
        );

        foreach ($rows as &$row) {
            $row['item_count']      = (int) $row['item_count'];
            $row['active_count']    = (int) $row['active_count'];
            $row['published_count'] = (int) $row['published_count'];
        }
        unset($row);

        return $rows;
    }

    /* ------------------------------------------------------------------
     *  Private helpers
     * ----------------------------------------------------------------*/

    private static function statusResult(string $code, string $label, string $reason, ?int $version, ?int $sourceFgVersion): array
    {
        return [
            'code'              => $code,
            'label'             => $label,
            'reason'            => $reason,
            'version'           => $version,
            'source_fg_version' => $sourceFgVersion,
        ];
    }

    /**
     * Normalise the identity fields present in $data ('' -> NULL, ints) and
     * apply identity_mode when given:
     *   base         -> alias_id NULL, custom_code NULL
     *   shared_alias -> custom_code NULL
     *   custom       -> (nothing forced)
     *
     * Only keys that should be written are returned.
     *
     * @return array{alias_id?:?int,custom_code?:?string,custom_description?:?string}
     */
    private static function normaliseIdentity(array $data): array
    {
        $out = [];

        if (array_key_exists('alias_id', $data)) {
            $aliasId         = (int) ($data['alias_id'] ?? 0);
            $out['alias_id'] = $aliasId > 0 ? $aliasId : null;
        }
        if (array_key_exists('custom_code', $data)) {
            $out['custom_code'] = self::nullIfBlank($data['custom_code']);
        }
        if (array_key_exists('custom_description', $data)) {
            $out['custom_description'] = self::nullIfBlank($data['custom_description']);
        }

        $mode = isset($data['identity_mode']) ? trim((string) $data['identity_mode']) : '';
        if ($mode === 'base') {
            $out['alias_id']    = null;
            $out['custom_code'] = null;
        } elseif ($mode === 'shared_alias') {
            $out['custom_code'] = null;
        }

        return $out;
    }

    /** trim(); '' -> NULL */
    private static function nullIfBlank(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    /** Checkbox / "0" / "1" / bool -> 0|1 */
    private static function toFlag(mixed $value): int
    {
        if (is_string($value)) {
            $value = trim($value);
            return ($value === '' || $value === '0' || strtolower($value) === 'false' || strtolower($value) === 'off') ? 0 : 1;
        }
        return $value ? 1 : 0;
    }
}
