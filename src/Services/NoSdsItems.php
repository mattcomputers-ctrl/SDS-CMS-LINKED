<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;
use SDS\Models\PrivateLabelItem;
use SDS\Models\RawMaterial;

/**
 * "No SDS required" for any shipped item (owner, 2026-12-17; migration 075):
 * "Packaging items like 5LBPT and 3.5GP do not have/need SDSs. So, have a
 * way to mark items as SDS not needed items. They should then be ignored in
 * the SDS not sent page and on reports."
 *
 * A raw material keeps its own flag (raw_materials.sds_not_required,
 * migration 064, RawMaterial::sdsNotRequiredBases()). Any other shipped code
 * (pails, lids, drums, fees, shipping charges) goes on the list
 * no_sds_items. bases() is both together: the set every shipped-item
 * consumer reads (auto-send, the SDSs Not Sent page, its checks and emails,
 * every report and the shipped-SDS ZIP). Raw-material-only places (the raw
 * material's edit page, resale SDS refusals, labels, CMS Import pages) keep
 * reading the raw material's flag.
 *
 * A mark covers the code's pack sizes: the key is RawMaterial::baseKey()
 * (the code before its first hyphen, trimmed, upper case), so 5LBPT covers
 * 5LBPT-50 and "3.5GP LID" is its own key. A shipped item is looked up the
 * way auto-send looks it up (itemBase(): an alias's internal_code_base, a
 * finished good's code, else the code before its first hyphen). Our own
 * products are never marked: target() refuses a finished good with a
 * current formula (its code, or its code before the first hyphen: E6391-50
 * has the key E6391) and one without a formula, and listKeys() leaves such
 * keys out when it reads the list (productKeySql()). It also refuses an
 * active private label custom code made from a raw material that needs an
 * SDS (migration 077, KIND_PRIVATE_LABEL): that code ships a private label SDS.
 *
 * Everything here works before migration 075 has run (available()): the
 * list is then empty and nothing fails.
 */
final class NoSdsItems
{
    public const AUDIT_ENTITY  = 'no_sds_item';
    public const AUDIT_ADDED   = 'no_sds_item_added';
    public const AUDIT_REMOVED = 'no_sds_item_removed';

    /** no_sds_items.item_code / note / description widths (migration 075). */
    public const MAX_CODE        = 100;
    public const MAX_NOTE        = 255;
    public const MAX_DESCRIPTION = 500;

    /** Codes one add form takes at once. */
    public const MAX_LINES = 200;

    /** target() kinds: what marking a code does. */
    public const KIND_FORMULA      = 'formula';        // a product with a current formula: refused
    public const KIND_PRIVATE_LABEL = 'private_label'; // a private label code made from a raw material (migration 077): refused
    public const KIND_PRODUCT      = 'product';        // one of our products without a current formula: refused
    public const KIND_MARKED       = 'marked';         // already marked (raw material flag or list)
    public const KIND_RAW_MATERIAL = 'raw_material';   // sets the raw material's own flag
    public const KIND_ITEM         = 'item';           // goes on the list
    public const KIND_INVALID      = 'invalid';        // nothing before the first hyphen

    private static ?bool $available = null;

    /** True once migration 075 has created no_sds_items (cached per process). */
    public static function available(Database $db): bool
    {
        if (self::$available === null) {
            try {
                self::$available = $db->fetch(
                    "SELECT 1 AS x FROM INFORMATION_SCHEMA.TABLES
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'no_sds_items'"
                ) !== null;
            } catch (\Throwable $e) {
                self::$available = false;
            }
        }
        return self::$available;
    }

    /** Forget the cached available() answer (tests). */
    public static function resetCache(): void
    {
        self::$available = null;
    }

    /** DB-free: the key a code is marked under (RawMaterial::baseKey()). */
    public static function key(string $code): string
    {
        return RawMaterial::baseKey($code);
    }

    /**
     * Keys on the list, less any key that is one of our products
     * (productKeySql(): a finished good with a current formula, as
     * RawMaterial::sdsNotRequiredBases() leaves those out, or one without a
     * formula that no raw material shares). [] before migration 075.
     *
     * @return array<string,true>
     */
    public static function listKeys(Database $db): array
    {
        if (!self::available($db)) {
            return [];
        }
        try {
            $rows = $db->fetchAll(
                "SELECT n.item_key
                 FROM no_sds_items n
                 WHERE NOT " . self::productKeySql('n.item_key')
            );
        } catch (\Throwable $e) {
            return [];
        }
        return self::combine([], array_column($rows, 'item_key'));
    }

    /**
     * SQL condition: the key $keyExpr is one of our products, so a list entry
     * for it is ignored when read (target() refuses to add one):
     *  - a finished good with a current formula has it as its code, or as
     *    its code before the first hyphen (E6391-50 has the key E6391;
     *    reviewer, 2026-12-17: else marking E6391 hid E6391-50);
     *  - or a finished good without a current formula has it as its code,
     *    and no raw material has it as its base (the senders hold such a
     *    product's shipments; with a raw material they send that one).
     */
    public static function productKeySql(string $keyExpr): string
    {
        return "(EXISTS (
                     SELECT 1 FROM finished_goods fg
                     JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                     WHERE SUBSTRING_INDEX(fg.product_code, '-', 1) = {$keyExpr}
                 )
                 OR EXISTS (
                     SELECT 1 FROM finished_goods fg
                     WHERE fg.product_code = {$keyExpr}
                       AND NOT EXISTS (SELECT 1 FROM raw_materials rm WHERE SUBSTRING_INDEX(rm.internal_code, '-', 1) = {$keyExpr})
                 ))";
    }

    /**
     * Every key marked No SDS required, for shipped items: raw materials
     * marked with their own flag (RawMaterial::sdsNotRequiredBases()) and the
     * list. Never a finished good with a current formula (its code or its
     * code before the first hyphen).
     *
     * @return array<string,true>
     */
    public static function bases(?Database $db = null): array
    {
        $db ??= Database::getInstance();
        return RawMaterial::sdsNotRequiredBases($db) + self::listKeys($db);
    }

    /**
     * DB-free: raw-material keys plus list item_key values, normalised with
     * key(); blank keys are dropped.
     *
     * @param array<string,true> $rmBases  RawMaterial::sdsNotRequiredBases()
     * @param list<string>       $listKeys no_sds_items.item_key values
     * @return array<string,true>
     */
    public static function combine(array $rmBases, array $listKeys): array
    {
        $out = $rmBases;
        foreach ($listKeys as $k) {
            $k = self::key((string) $k);
            if ($k !== '') {
                $out[$k] = true;
            }
        }
        return $out;
    }

    /**
     * The code a shipped item is looked up under, as auto-send and the SDSs
     * Not Sent page do it (SDSAutoSendService::dismissNotRequiredPending()):
     * an alias's internal_code_base, a finished good's code, else the code
     * before its first hyphen.
     */
    public static function itemBase(Database $db, string $item): string
    {
        return SDSAutoSendService::resolveProductCode($db, $item) ?? AliasResolver::stripPack(trim($item));
    }

    /**
     * itemBase() for many codes at once (the Order History report): a few
     * queries per 1,000 codes (SDSAutoSendService::resolveProductCodes(),
     * the same order and answer as resolveProductCode()).
     *
     * @param list<string> $codes
     * @return array<string,string> code as given => itemBase()
     */
    public static function itemBases(Database $db, array $codes): array
    {
        $codes = array_values(array_unique(array_map('strval', $codes)));
        $resolved = $codes === [] ? [] : SDSAutoSendService::resolveProductCodes($db, $codes);
        $out = [];
        foreach ($codes as $c) {
            $out[$c] = $resolved[$c] ?? AliasResolver::stripPack(trim($c));
        }
        return $out;
    }

    /**
     * Is this shipped item (a queue row's or a shipment line's code: the
     * alias code when there is one) marked No SDS required?
     *
     * @param array<string,true>|null $bases bases(), when the caller has it
     */
    public static function isMarkedItem(Database $db, string $item, ?array $bases = null): bool
    {
        $bases ??= self::bases($db);
        if ($bases === [] || trim($item) === '') {
            return false;
        }
        return isset($bases[self::key(self::itemBase($db, $item))]);
    }

    /**
     * sds_send_queue rows whose item is not marked (the SDS Not Sent emails
     * leave the others out).
     *
     * @param list<array> $rows
     * @return list<array>
     */
    public static function withoutMarked(Database $db, array $rows): array
    {
        $bases = self::bases($db);
        if ($bases === []) {
            return $rows;
        }
        $marked = [];
        $out = [];
        foreach ($rows as $r) {
            $item = SendQueueCheck::item($r);
            if (!array_key_exists($item, $marked)) {
                $marked[$item] = self::isMarkedItem($db, $item, $bases);
            }
            if (!$marked[$item]) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /**
     * What marking this code does (the "No SDS required" button on SDSs Not
     * Sent, the add form): see classify(). The code is looked up as a
     * shipped item (itemBase()). targets() for one code.
     *
     * @param array<string,true>|null $bases bases(), when the caller has it
     * @return array{kind:string, code:string, base:string, key:string, formula:?string, product:?string, rm_id:?int, rm_code:?string}
     */
    public static function target(Database $db, string $code, ?array $bases = null): array
    {
        return self::targets($db, [$code], $bases)[$code];
    }

    /**
     * target() for many codes at once (the SDSs Not Sent page works out the
     * button of every pending item): the same answer per code from seven
     * queries per 1,000 codes or so (reviewer, 2026-12-17: one target() per
     * item was up to six queries, one of them a scan of every raw
     * material). Rows are matched to the codes as MySQL compares them (case
     * and trailing spaces ignored). For each code:
     *  - its base: itemBase() (SDSAutoSendService::resolveProductCodes(),
     *    else the code before the first hyphen);
     *  - formula: a finished good with a current formula whose code is the
     *    code, its code before the first hyphen or its base, or whose own
     *    code before its first hyphen is one of those (E6391-50's is E6391,
     *    reviewer 2026-12-17: marking E6391 would hide E6391-50); else an
     *    active private label custom code of one;
     *  - product: a finished good without a current formula with the base as
     *    its code (the senders hold its shipments as one of our products);
     *  - the raw material the base follows (lowest id, as aliases, labels,
     *    shipments and RawMaterial::sdsNotRequiredBases() take it).
     *
     * @param list<string>            $codes
     * @param array<string,true>|null $bases bases(), when the caller has it
     * @return array<string, array{kind:string, code:string, base:string, key:string, formula:?string, product:?string, rm_id:?int, rm_code:?string}> code as given => classify()
     */
    public static function targets(Database $db, array $codes, ?array $bases = null): array
    {
        $bases ??= self::bases($db);
        $codes = array_values(array_unique(array_map('strval', $codes)));
        $toResolve = array_values(array_unique(array_filter(array_map('trim', $codes), static fn (string $c): bool => $c !== '')));
        $resolved = $toResolve === [] ? [] : SDSAutoSendService::resolveProductCodes($db, $toResolve);

        $items = [];   // code as given => [code, base, stripped, cands, keys]
        $allCands = [];
        $allKeys = [];
        $allBases = [];
        $allStripped = [];
        foreach ($codes as $given) {
            $code = trim($given);
            $base = $code !== '' ? trim($resolved[$code] ?? AliasResolver::stripPack($code)) : '';
            $stripped = trim(AliasResolver::stripPack($base));
            $cands = array_values(array_unique(array_filter(
                [$code, trim(AliasResolver::stripPack($code)), $base, $stripped],
                static fn (string $c): bool => $c !== ''
            )));
            $keys = array_values(array_unique(array_filter(array_map([self::class, 'key'], $cands), static fn (string $k): bool => $k !== '')));
            $items[$given] = [$code, $base, $stripped, $cands, $keys];
            foreach ($cands as $c) {
                $allCands[self::norm($c)] = $c;
            }
            foreach ($keys as $k) {
                $allKeys[$k] = $k;
            }
            if ($base !== '') {
                $allBases[self::norm($base)] = $base;
            }
            if ($stripped !== '') {
                $allStripped[self::norm($stripped)] = $stripped;
            }
        }

        // Finished goods with a current formula: by code, and by code before the first hyphen.
        $formulaByCode = [];   // norm(product_code) => product_code
        $formulaByKey  = [];   // key(product_code) => list of product codes
        foreach (array_chunk(array_values($allCands), 1000, true) as $i => $chunk) {
            $keyChunk = $i === 0 ? array_values($allKeys) : [];
            $where = 'fg.product_code IN (' . self::marks($chunk) . ')'
                . ($keyChunk !== [] ? " OR SUBSTRING_INDEX(fg.product_code, '-', 1) IN (" . self::marks($keyChunk) . ')' : '');
            foreach ($db->fetchAll(
                "SELECT fg.product_code
                 FROM finished_goods fg
                 JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                 WHERE {$where}",
                array_merge(array_values($chunk), $keyChunk)
            ) as $r) {
                $pc = (string) $r['product_code'];
                $formulaByCode[self::norm($pc)] = $pc;
                $formulaByKey[self::key($pc)][] = $pc;
            }
        }
        // Active private label custom codes of such products (none before migration 051), and
        // (migration 077) of raw materials that need an SDS: such a code ships a private label
        // SDS made from the raw material, so it is refused too.
        $plByCode   = [];   // norm(custom_code) => list of product codes
        $plRmByCode = [];   // norm(custom_code) => list of raw material codes
        try {
            $hasPlRm = PrivateLabelItem::hasRawMaterialColumn($db);
            foreach (array_chunk(array_values($allCands), 1000) as $chunk) {
                foreach ($db->fetchAll(
                    "SELECT i.custom_code, fg.product_code, rm.internal_code AS rm_code
                     FROM private_label_items i
                     LEFT JOIN finished_goods fg ON fg.id = i.finished_good_id
                     LEFT JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                     " . PrivateLabelItem::rawMaterialJoin('i', $db) . "
                     WHERE i.is_active = 1 AND i.custom_code IN (" . self::marks($chunk) . ")
                       AND (f.id IS NOT NULL" . ($hasPlRm ? ' OR (rm.id IS NOT NULL AND ' . RawMaterial::sqlNeedsSds('rm') . ')' : '') . ")",
                    $chunk
                ) as $r) {
                    if ((string) ($r['product_code'] ?? '') !== '') {
                        $plByCode[self::norm((string) $r['custom_code'])][] = (string) $r['product_code'];
                    } elseif ((string) ($r['rm_code'] ?? '') !== '') {
                        $plRmByCode[self::norm((string) $r['custom_code'])][] = (string) $r['rm_code'];
                    }
                }
            }
        } catch (\Throwable $e) {
            // before migration 051: no private label items
        }
        // Our own products by base (with or without a formula; those with one were found above).
        $productByBase = [];   // norm(product_code) => product_code
        foreach (array_chunk(array_values($allBases), 1000) as $chunk) {
            foreach ($db->fetchAll(
                "SELECT product_code FROM finished_goods WHERE product_code IN (" . self::marks($chunk) . ")",
                $chunk
            ) as $r) {
                $productByBase[self::norm((string) $r['product_code'])] = (string) $r['product_code'];
            }
        }
        // The first raw material (lowest id) of each base.
        $rmByBase = [];   // norm(code before the first hyphen) => ['id', 'internal_code']
        foreach (array_chunk(array_values($allStripped), 1000) as $chunk) {
            foreach ($db->fetchAll(
                "SELECT rm.id, rm.internal_code
                 FROM raw_materials rm
                 JOIN (
                     SELECT MIN(id) AS id FROM raw_materials
                     WHERE SUBSTRING_INDEX(internal_code, '-', 1) IN (" . self::marks($chunk) . ")
                     GROUP BY SUBSTRING_INDEX(internal_code, '-', 1)
                 ) first_rm ON first_rm.id = rm.id",
                $chunk
            ) as $r) {
                $k = self::norm(AliasResolver::stripPack((string) $r['internal_code']));
                if (!isset($rmByBase[$k]) || (int) $r['id'] < (int) $rmByBase[$k]['id']) {
                    $rmByBase[$k] = ['id' => (int) $r['id'], 'internal_code' => (string) $r['internal_code']];
                }
            }
        }

        $out = [];
        foreach ($items as $given => [$code, $base, $stripped, $cands, $keys]) {
            $found = [];
            foreach ($cands as $c) {
                if (isset($formulaByCode[self::norm($c)])) {
                    $found[] = $formulaByCode[self::norm($c)];
                }
            }
            foreach ($keys as $k) {
                foreach ($formulaByKey[$k] ?? [] as $pc) {
                    $found[] = $pc;
                }
            }
            if ($found === []) {
                foreach ($cands as $c) {
                    foreach ($plByCode[self::norm($c)] ?? [] as $pc) {
                        $found[] = $pc;
                    }
                }
            }
            usort($found, 'strcasecmp');
            $plRm = [];
            foreach ($cands as $c) {
                foreach ($plRmByCode[self::norm($c)] ?? [] as $rc) {
                    $plRm[] = $rc;
                }
            }
            usort($plRm, 'strcasecmp');
            $product = $base !== '' ? ($productByBase[self::norm($base)] ?? null) : null;
            $rm = $stripped !== '' ? ($rmByBase[self::norm($stripped)] ?? null) : null;
            $out[$given] = self::classify($code, $base, $found[0] ?? null, $rm, $bases, $product, $plRm[0] ?? null);
        }
        return $out;
    }

    /**
     * DB-free: what marking a code does, in this order:
     *   invalid       nothing before its first hyphen;
     *   formula       refused: it is, or resolves to, a finished good with a
     *                 current formula (its code or its code before the first
     *                 hyphen), or it is an active private label custom code
     *                 of one ($formula: that product's code);
     *   private_label refused: it is an active private label custom code of
     *                 a raw material that needs an SDS (migration 077;
     *                 $plRawMaterial: that raw material's code): it ships a
     *                 private label SDS made from the raw material;
     *   product       refused: its base is one of our products without a
     *                 current formula ($product) and no raw material shares
     *                 the base: the senders hold its shipments until bulk
     *                 publish can publish it, so a mark would not stop them
     *                 (reviewer, 2026-12-17);
     *   marked        already marked (its key is in $bases);
     *   raw_material  its base is a raw material's ($rm, the first one of the
     *                 base): that raw material's own flag is set;
     *   item          anything else: it goes on the list.
     *
     * @param array{id:int|string, internal_code:string}|null $rm
     * @param array<string,true>                              $bases bases()
     * @return array{kind:string, code:string, base:string, key:string, formula:?string, product:?string, rm_id:?int, rm_code:?string, pl_rm_code:?string}
     */
    public static function classify(string $code, string $base, ?string $formula, ?array $rm, array $bases, ?string $product = null, ?string $plRawMaterial = null): array
    {
        $key = self::key($base);
        $kind = match (true) {
            $key === ''                       => self::KIND_INVALID,
            $formula !== null                 => self::KIND_FORMULA,
            $plRawMaterial !== null           => self::KIND_PRIVATE_LABEL,
            $product !== null && $rm === null => self::KIND_PRODUCT,
            isset($bases[$key])               => self::KIND_MARKED,
            $rm !== null                      => self::KIND_RAW_MATERIAL,
            default                           => self::KIND_ITEM,
        };
        return [
            'kind'    => $kind,
            'code'    => trim($code),
            'base'    => trim($base),
            'key'     => $key,
            'formula' => $formula,
            'product' => $product,
            'rm_id'   => $rm !== null ? (int) $rm['id'] : null,
            'rm_code' => $rm !== null ? (string) $rm['internal_code'] : null,
            'pl_rm_code' => $plRawMaterial,
        ];
    }

    /** DB-free: a code as MySQL compares it (case and trailing spaces ignored), for matching rows to codes. */
    private static function norm(string $code): string
    {
        return mb_strtoupper(rtrim($code, ' '), 'UTF-8');
    }

    /** DB-free: "?,?,?" for $values. */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }

    /**
     * DB-free: the codes of the add form, one per line. Blank lines are
     * skipped and a code given twice counts once. A code longer than
     * MAX_CODE, one with a tab or another control character, and one with
     * nothing before its first hyphen are refused with a reason.
     *
     * @return array{codes:list<string>, errors:list<string>}
     */
    public static function parseCodes(string $text): array
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return ['codes' => [], 'errors' => ['The codes could not be read (not UTF-8 text). Type them again.']];
        }
        $codes = [];
        $errors = [];
        $seen = [];
        $read = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $c = trim($line);
            if ($c === '') {
                continue;
            }
            if ($read >= self::MAX_LINES) {
                $errors[] = 'Only the first ' . self::MAX_LINES . ' codes were read. Add the rest in another go.';
                break;
            }
            $read++;
            if (preg_match('/[\x00-\x1F\x7F]/', $c)) {
                $errors[] = '"' . preg_replace('/[\x00-\x1F\x7F]+/', ' ', $c) . '" was not marked: it has a tab or another control character.';
                continue;
            }
            if (mb_strlen($c, 'UTF-8') > self::MAX_CODE) {
                $errors[] = '"' . mb_substr($c, 0, 40, 'UTF-8') . '..." was not marked: it is longer than ' . self::MAX_CODE . ' characters.';
                continue;
            }
            if (self::key($c) === '') {
                $errors[] = '"' . $c . '" was not marked: there is no code before its first hyphen.';
                continue;
            }
            $u = mb_strtoupper($c, 'UTF-8');
            if (isset($seen[$u])) {
                continue;
            }
            $seen[$u] = true;
            $codes[] = $c;
        }
        return ['codes' => $codes, 'errors' => $errors];
    }

    /**
     * Put a code on the list under $key (target()'s key; the caller has
     * checked the permission and that target() said 'item'). Audited as
     * no_sds_item_added. A key already on the list is left as it is.
     *
     * @return array{added:bool, id:int, key:string}
     */
    public static function add(Database $db, string $code, string $key, string $note = '', string $description = '', ?int $userId = null): array
    {
        $key = self::key($key);
        $code = mb_substr(trim($code), 0, self::MAX_CODE, 'UTF-8');
        if ($key === '' || $code === '') {
            throw new \InvalidArgumentException('No item code.');
        }
        $note = mb_substr(trim($note), 0, self::MAX_NOTE, 'UTF-8');
        $description = mb_substr(trim($description), 0, self::MAX_DESCRIPTION, 'UTF-8');
        $added = $db->query(
            "INSERT IGNORE INTO no_sds_items (item_code, item_key, description, note, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?)",
            [$code, $key, $description !== '' ? $description : null, $note !== '' ? $note : null, $userId, PublishClock::nowUtc()]
        )->rowCount() > 0;
        $row = $db->fetch("SELECT id FROM no_sds_items WHERE item_key = ?", [$key]);
        if ($added) {
            AuditService::log(self::AUDIT_ENTITY, $key, self::AUDIT_ADDED, [
                'item_code'   => $code,
                'item_key'    => $key,
                'description' => $description !== '' ? $description : null,
                'note'        => $note !== '' ? $note : null,
            ], $userId);
        }
        return ['added' => $added, 'id' => (int) ($row['id'] ?? 0), 'key' => $key];
    }

    /**
     * Take an entry off the list. Audited as no_sds_item_removed. New
     * shipments of the item are queued for an SDS again; shipments already
     * examined are not.
     *
     * @return array|null the removed row, null when there was none
     */
    public static function remove(Database $db, int $id, ?int $userId = null): ?array
    {
        if (!self::available($db)) {
            return null;
        }
        $row = $db->fetch("SELECT * FROM no_sds_items WHERE id = ?", [$id]);
        if ($row === null || $db->delete('no_sds_items', 'id = ?', [$id]) === 0) {
            return null;
        }
        AuditService::log(self::AUDIT_ENTITY, (string) $row['item_key'], self::AUDIT_REMOVED, [
            'item_code' => (string) $row['item_code'],
            'item_key'  => (string) $row['item_key'],
            'note'      => $row['note'],
            'added_at'  => $row['created_at'],
        ], $userId);
        return $row;
    }

    /**
     * The list for its page, by key, with who added each entry and, for a
     * key that is now one of our products (ignored, productKeySql()), that
     * product's code: formula_product (a finished good with a current
     * formula), own_product (one without). [] before migration 075.
     *
     * @return list<array>
     */
    public static function all(Database $db): array
    {
        if (!self::available($db)) {
            return [];
        }
        return $db->fetchAll(
            "SELECT n.*, u.display_name AS created_by_name,
                    (SELECT fg.product_code FROM finished_goods fg
                       JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                      WHERE SUBSTRING_INDEX(fg.product_code, '-', 1) = n.item_key
                      ORDER BY fg.product_code LIMIT 1) AS formula_product,
                    (SELECT fg.product_code FROM finished_goods fg
                      WHERE fg.product_code = n.item_key
                        AND NOT EXISTS (SELECT 1 FROM raw_materials rm WHERE SUBSTRING_INDEX(rm.internal_code, '-', 1) = n.item_key)
                      LIMIT 1) AS own_product
             FROM no_sds_items n
             LEFT JOIN users u ON u.id = n.created_by
             ORDER BY n.item_key"
        );
    }

    /**
     * Raw materials marked with their own flag, for the list page (owner,
     * 2026-12-17: "Make it so an admin can go and remove things from the no
     * sds required list if we need to do that.": each has a Remove that
     * clears the flag as its edit page does). Per raw material: rep_id and
     * rep_code, the first raw material of its base (aliases, labels and
     * shipments follow it, so only its flag covers the base's shipments);
     * is_resale (resaleSql()); resale_blocked: a resale one whose resale SDS
     * could not be published yet once the flag is off (resaleBlocks()); and
     * from its latest sds_not_required_set audit entry note, created_at (UTC)
     * and created_by_name, as list rows have them (null when there is none).
     * [] before migration 064.
     *
     * @return list<array{id:int|string, internal_code:string, supplier_product_name:?string, rep_id:int|string|null, rep_code:?string, is_resale:bool, resale_blocked:bool, note:?string, created_at:?string, created_by_name:?string}>
     */
    public static function flaggedRawMaterials(Database $db): array
    {
        if (!RawMaterial::hasSdsNotRequiredColumn($db)) {
            return [];
        }
        $rows = $db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier_product_name,
                    (SELECT r2.id FROM raw_materials r2
                      WHERE SUBSTRING_INDEX(r2.internal_code, '-', 1) = SUBSTRING_INDEX(rm.internal_code, '-', 1)
                      ORDER BY r2.id LIMIT 1) AS rep_id,
                    (SELECT r2.internal_code FROM raw_materials r2
                      WHERE SUBSTRING_INDEX(r2.internal_code, '-', 1) = SUBSTRING_INDEX(rm.internal_code, '-', 1)
                      ORDER BY r2.id LIMIT 1) AS rep_code,
                    " . self::resaleSql($db, 'rm') . " AS is_resale
             FROM raw_materials rm
             WHERE " . RawMaterial::sqlNoSdsRequired('rm') . "
             ORDER BY rm.internal_code"
        );
        $marks = [];   // raw material id => its latest sds_not_required_set entry
        try {
            foreach (array_chunk(array_map(static fn (array $r): string => (string) $r['id'], $rows), 1000) as $ids) {
                foreach ($db->fetchAll(
                    "SELECT a.entity_id, a.timestamp, a.diff_json, u.display_name
                     FROM audit_log a
                     LEFT JOIN users u ON u.id = a.user_id
                     WHERE a.entity_type = 'raw_material' AND a.action = 'sds_not_required_set'
                       AND a.entity_id IN (" . self::marks($ids) . ")
                     ORDER BY a.id",
                    $ids
                ) as $a) {
                    $marks[(string) $a['entity_id']] = $a;
                }
            }
        } catch (\Throwable $e) {
            // display only
        }
        $blocked = self::resaleBlocks($db, array_map(
            static fn (array $r): int => (int) $r['id'],
            array_values(array_filter($rows, static fn (array $r): bool => (int) $r['is_resale'] === 1))
        ));
        foreach ($rows as &$r) {
            $a = $marks[(string) $r['id']] ?? null;
            $diff = $a !== null ? json_decode((string) ($a['diff_json'] ?? ''), true) : null;
            $r['is_resale']       = (int) $r['is_resale'] === 1;
            $r['resale_blocked']  = $r['is_resale'] && isset($blocked[(int) $r['id']]);
            $r['note']            = is_array($diff) && is_string($diff['note'] ?? null) ? $diff['note'] : null;
            $r['created_at']      = $a['timestamp'] ?? null;
            $r['created_by_name'] = $a['display_name'] ?? null;
        }
        unset($r);
        return $rows;
    }

    /**
     * SQL condition: raw material $alias is a resale item, one bulk publish
     * makes a resale SDS for once it needs an SDS: the resale candidates of
     * BulkPublishController::computeEligibleResaleItems() without its "No
     * SDS required" filter. That is a CMS Resale GL item (is_resale,
     * migration 071), one with a published resale SDS, or the first raw
     * material of a base that has customer aliases (the alias
     * representative), and never one whose base is a product with a current
     * formula. For wording only (the Kind column and Remove's texts).
     * Whether its resale SDS can be published yet is resaleBlocks().
     */
    public static function resaleSql(Database $db, string $alias = 'rm'): string
    {
        $base = "SUBSTRING_INDEX({$alias}.internal_code, '-', 1)";
        return '((' . (RawMaterial::hasIsResaleColumn($db) ? "{$alias}.is_resale = 1 OR " : '')
            . "EXISTS (SELECT 1 FROM sds_versions sv
                       WHERE sv.raw_material_id = {$alias}.id AND sv.alias_id IS NULL AND sv.finished_good_id IS NULL
                         AND sv.status = 'published' AND sv.is_deleted = 0)
               OR (EXISTS (SELECT 1 FROM aliases al WHERE al.internal_code_base = {$base})
                   AND {$alias}.id = (SELECT MIN(r2.id) FROM raw_materials r2 WHERE SUBSTRING_INDEX(r2.internal_code, '-', 1) = {$base})))
              AND NOT EXISTS (SELECT 1 FROM finished_goods fg
                              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                              WHERE fg.product_code = {$base}))";
    }

    /**
     * Resale raw materials whose resale SDS cannot be published by bulk
     * publish or auto-send yet, judged as if their "No SDS required" flag
     * were off: SDSReadinessService::resaleAutoPublishBlocks() (not
     * reviewed, or no composition and never published by hand). After a
     * Remove, bulk publish skips such an item and
     * SDSAutoSendService::bulkHoldReasonFor() holds its new shipments on
     * SDSs Not Sent ("Held: ..."), so Remove must not say its SDS goes out by
     * itself. When it cannot be told, every id counts as blocked.
     *
     * @param list<int> $rmIds resale raw materials (resaleSql())
     * @return array<int,true>
     */
    public static function resaleBlocks(Database $db, array $rmIds): array
    {
        $rmIds = array_values(array_unique(array_filter(array_map('intval', $rmIds), static fn (int $i): bool => $i > 0)));
        if ($rmIds === []) {
            return [];
        }
        try {
            return array_fill_keys(array_keys(SDSReadinessService::resaleAutoPublishBlocks($rmIds, $db, null, true)), true);
        } catch (\Throwable $e) {
            return array_fill_keys($rmIds, true);
        }
    }

    /** Is this raw material a resale one (resaleSql())? False when it cannot be told. */
    public static function isResaleRawMaterial(Database $db, int $rmId): bool
    {
        try {
            return (int) ($db->fetch(
                "SELECT " . self::resaleSql($db, 'rm') . " AS r FROM raw_materials rm WHERE rm.id = ?",
                [$rmId]
            )['r'] ?? 0) === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * DB-free: the list page's one table: list entries (kind item) and raw
     * materials marked with their own flag (kind raw_material), by key, then
     * code. Each row gets 'kind', 'key' and 'code'.
     *
     * @param list<array> $items        all()
     * @param list<array> $rawMaterials flaggedRawMaterials()
     * @return list<array>
     */
    public static function pageRows(array $items, array $rawMaterials): array
    {
        $rows = [];
        foreach ($items as $it) {
            $rows[] = ['kind' => self::KIND_ITEM, 'key' => self::key((string) ($it['item_key'] ?? '')), 'code' => (string) ($it['item_code'] ?? '')] + $it;
        }
        foreach ($rawMaterials as $rm) {
            $rows[] = ['kind' => self::KIND_RAW_MATERIAL, 'key' => self::key((string) ($rm['internal_code'] ?? '')), 'code' => (string) ($rm['internal_code'] ?? '')] + $rm;
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']) ?: strcasecmp($a['code'], $b['code']) ?: strcmp($a['kind'], $b['kind']));
        return $rows;
    }

    /**
     * What Remove says about a resale raw material whose resale SDS cannot
     * be published yet (resaleBlocks()): the edit page's step, then where
     * its shipments wait.
     */
    public const RESALE_BLOCKED_TEXT = 'Its resale SDS cannot be published yet. Enter its composition, then publish it from the SDS Creation Readiness Check. Until then new shipments of it are held on SDSs Not Sent.';

    /**
     * DB-free: the confirm box of a Remove button on the list page.
     * $resale: resaleSql(); $resaleBlocked: resaleBlocks(), judged with the
     * flag off (only counts for a resale raw material). $followsRep: the
     * first raw material of the base when this raw material is not it; the
     * base's shipments follow that one, so removing this flag changes none.
     */
    public static function removeConfirmText(string $kind, string $code, bool $resale = false, bool $resaleBlocked = false, ?string $followsRep = null): string
    {
        $code = trim($code);
        if ($kind === self::KIND_RAW_MATERIAL) {
            $start = 'Remove raw material ' . $code . ' from the list? Its "No SDS required" flag is cleared, as on its edit page. ';
            if ($followsRep !== null && trim($followsRep) !== '') {
                return $start . 'Shipments of ' . self::key($code) . ' follow raw material ' . trim($followsRep) . ', so no shipments change.';
            }
            if ($resale && $resaleBlocked) {
                return $start . self::RESALE_BLOCKED_TEXT . ' Shipments already checked are not.';
            }
            return $start . ($resale
                ? 'Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.'
                : 'New shipments of it are queued for an SDS again. Shipments already checked are not.');
        }
        return 'Remove ' . $code . ' from the list? New shipments of it are queued for an SDS again. Shipments already checked are not.';
    }

    /**
     * DB-free: the message after a raw material's mark is removed on the
     * list page. $stillKey: its key when it is still marked No SDS required
     * (another raw material of the base, or a list entry). $resaleBlocked:
     * resaleBlocks() after the clear (only counts when $resale).
     */
    public static function rawMaterialRemovedMessage(string $code, bool $resale, ?string $stillKey = null, bool $resaleBlocked = false): string
    {
        $msg = 'Removed raw material ' . trim($code) . ' from the list. It needs an SDS again.';
        if ($stillKey !== null) {
            return $msg . ' ' . $stillKey . ' is still marked No SDS required by another entry on this page, so its shipments are still not sent an SDS.';
        }
        if ($resale && $resaleBlocked) {
            return $msg . ' ' . self::RESALE_BLOCKED_TEXT . ' Shipments already checked are not queued again.';
        }
        return $msg . ($resale
            ? ' Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.'
            : ' New shipments of it are queued for an SDS again. Shipments already checked are not queued again.');
    }

    /**
     * What each key covers, for the list page: our own item codes shipped
     * under it (shipment lines whose code before the first hyphen is the
     * key) and the customer aliases that point at it.
     *
     * @param list<string> $keys
     * @return array<string, array{shipped:list<string>, aliases:list<string>}>
     */
    public static function coverage(Database $db, array $keys): array
    {
        $out = [];
        $keys = array_values(array_unique(array_filter(array_map([self::class, 'key'], array_map('strval', $keys)), static fn (string $k): bool => $k !== '')));
        foreach ($keys as $k) {
            $out[$k] = ['shipped' => [], 'aliases' => []];
        }
        if ($keys === []) {
            return $out;
        }
        $ph = implode(',', array_fill(0, count($keys), '?'));
        try {
            foreach ($db->fetchAll(
                "SELECT DISTINCT TRIM(item_code) AS code FROM shipment_detail
                 WHERE SUBSTRING_INDEX(item_code, '-', 1) IN ({$ph}) ORDER BY code",
                $keys
            ) as $r) {
                $k = self::key((string) $r['code']);
                if (isset($out[$k])) {
                    $out[$k]['shipped'][] = (string) $r['code'];
                }
            }
            foreach ($db->fetchAll(
                "SELECT customer_code, internal_code_base FROM aliases
                 WHERE SUBSTRING_INDEX(internal_code_base, '-', 1) IN ({$ph}) ORDER BY customer_code",
                $keys
            ) as $r) {
                $k = self::key((string) $r['internal_code_base']);
                if (isset($out[$k])) {
                    $out[$k]['aliases'][] = (string) $r['customer_code'];
                }
            }
        } catch (\Throwable $e) {
            // display only
        }
        return $out;
    }

    /**
     * A description for a code from its shipments (the item's CMS
     * description), '' when none is known.
     */
    public static function shippedDescription(Database $db, string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }
        try {
            $r = $db->fetch(
                "SELECT item_description AS d FROM shipment_detail
                  WHERE item_code = ? AND item_description IS NOT NULL AND item_description <> '' LIMIT 1",
                [$code]
            ) ?? $db->fetch(
                "SELECT item_name_description AS d FROM shipment_detail
                  WHERE item_name = ? AND item_name_description IS NOT NULL AND item_name_description <> '' LIMIT 1",
                [$code]
            );
        } catch (\Throwable $e) {
            return '';
        }
        return trim((string) ($r['d'] ?? ''));
    }

    /** DB-free: what the SDSs Not Sent explanations say for a marked item. */
    public static function explanation(string $item): string
    {
        return trim($item) . ' is marked No SDS required, so no SDS is sent for it. Its rows on SDSs Not Sent are cleared.';
    }
}
