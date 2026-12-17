<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;

/**
 * PackExtensions — the pack sizes a product code or alias can end in
 * (owner, 2026-12-17): "If a product was sent to a customer in multiple
 * different packs, they should only get one SDS because the package doesn't
 * change the SDS's content. If the same item was sent under multiple
 * different aliases, each alias should be treated as a different product.
 * Make sure that the pack extensions are not showing up on the SDSs."
 *
 * The list is set on Admin > Settings ("Pack extensions", settings key
 * sds.pack_extensions; migration 074 seeds DEFAULT). A code that ends in an
 * entry of the list has it left off: UV49-9800-50 -> UV49-9800 (-50 is a
 * pack size, -9800 is part of the product code and is never listed). That
 * code is what alias, resale and private-label sheets and their file names
 * print (sds_pack_code() is a thin wrapper), what a resale item's GHS label
 * prints (GHS labels never show an alias; a finished good's label prints
 * its own code), and the key an
 * alias group is made of (aliases.customer_code_base, migration 074: one
 * group per internal product and code without its pack size). Pack sizes of
 * one product share one SDS; two alias codes are two products.
 *
 * Matching a shipped or own code to a finished good, raw material or alias
 * base (strip_pack_extension(), AliasResolver::stripPack(), SQL
 * SUBSTRING_INDEX(code, '-', 1)) keeps the code before the first hyphen.
 *
 * Replaces the 2026-12-15 rule "a final hyphen and 1 to 4 letters or digits
 * is the pack size", which also cut product codes (UV49-9800 -> UV49,
 * 56-330 -> 56, UVBP-2020 -> UVBP, H-CS-500 -> H-CS).
 */
final class PackExtensions
{
    /** Settings key (Admin > Settings, "Pack extensions"). */
    public const SETTING_KEY = 'sds.pack_extensions';

    /** Longest entry, in letters and digits (without the hyphen). */
    public const MAX_ENTRY_LENGTH = 10;

    /**
     * The list migration 074 seeds and the code falls back to (no settings
     * row, no config): the final parts CMS item codes use for pack sizes on
     * 2026-12-17 (suffixes an alias and its inventory item both carry, plus
     * inventory-only pack suffixes). Not pack sizes, never listed: -330,
     * -2020, -500, -600, -PY, -6017, -9500, -9501, -9800 ...
     */
    public const DEFAULT = [
        '-50', '-3G', '-84', '-2G', '-10', '-54', '-82', '-41', '-80', '-1G', '-S52', '-S82', '-5G', '-5GNR', '-S21',
        '-55M', '-S40', '-12', '-20', '-1GT', '-23', '-53', '-85', '-55F', '-S20', '-83', '-40', '-ST', '-5GWR', '-22',
        '-SEM6', '-21', '-5GR', '-30F', '-11', '-13', '-55P', '-5GL', '-5GP', '-30GF', '-55GF', '-51', '-81', '-01QE',
    ];

    /** @var list<string>|null the list in use (cached per process; resetCache()) */
    private static ?array $list = null;

    /** @var array<string,string> list key => compiled PCRE pattern */
    private static array $patterns = [];

    /** @var bool|null aliases.customer_code_base exists (migration 074); cached per process, resetCache() */
    private static ?bool $hasBaseColumn = null;

    /**
     * The list in use: Admin Settings (sds.pack_extensions), else config
     * sds.pack_extensions, else DEFAULT. Cached per process. Never throws:
     * without a database or config (unit tests, scripts) it uses config or
     * DEFAULT. An unreadable settings value falls back the same way.
     *
     * @return list<string> normalised entries ("-50", "-5GR")
     */
    public static function list(?Database $db = null): array
    {
        if (self::$list !== null) {
            return self::$list;
        }
        $list = null;
        try {
            $db ??= Database::getInstance();
            $row = $db->fetch("SELECT `value` FROM settings WHERE `key` = ?", [self::SETTING_KEY]);
            if (is_array($row) && array_key_exists('value', $row) && $row['value'] !== null) {
                $list = self::tryParse((string) $row['value']);
                if ($list === null) {
                    error_log('PackExtensions: settings value ' . self::SETTING_KEY . ' is not a valid list; using the configured or default list.');
                }
            }
        } catch (\Throwable $e) {
            $list = null;
        }
        if ($list === null) {
            try {
                $cfg = App::config('sds.pack_extensions', null);
            } catch (\Throwable $e) {
                $cfg = null;
            }
            if (is_array($cfg)) {
                $cfg = implode("\n", array_map(static fn($v): string => (string) $v, $cfg));
            }
            $list = is_string($cfg) ? self::tryParse($cfg) : null;
        }
        return self::$list = $list ?? self::DEFAULT;
    }

    /**
     * Forget the cached list and column check (after Admin Settings saves a
     * new list; at the start of each auto-send pass, bulk publish job and
     * CMS alias import, so a long-running process follows a list saved while
     * it ran; tests).
     */
    public static function resetCache(): void
    {
        self::$list          = null;
        self::$hasBaseColumn = null;
    }

    /**
     * Whether aliases.customer_code_base exists (migration 074). update.sh
     * copies the code before it applies the migrations, and goes on when one
     * fails: until 074 is in, the CMS sync writes aliases without the column
     * and alias groups are worked out from customer_code (strip()), so alias
     * imports and sends keep working (RawMaterial::hasIsResaleColumn() does
     * the same for migration 071). Cached per process; a failed check is not
     * cached.
     */
    public static function hasBaseColumn(?Database $db = null): bool
    {
        if (self::$hasBaseColumn !== null) {
            return self::$hasBaseColumn;
        }
        try {
            $db ??= Database::getInstance();
            $row = $db->fetch(
                "SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND COLUMN_NAME = 'customer_code_base'"
            );
        } catch (\Throwable $e) {
            return false;
        }
        return self::$hasBaseColumn = ($row !== null);
    }

    /**
     * Tests only: answer hasBaseColumn() with $has without asking the
     * database (false = as before migration 074); null asks again.
     */
    public static function assumeBaseColumn(?bool $has): void
    {
        self::$hasBaseColumn = $has;
    }

    /**
     * SQL for an alias's code without its pack size, for counting and
     * grouping alias groups: `{$tableAlias}.customer_code_base`, or
     * customer_code before migration 074 (each code its own group: counts
     * run high until it is applied, nothing fails).
     */
    public static function baseColumnSql(?Database $db = null, string $tableAlias = ''): string
    {
        return ($tableAlias !== '' ? $tableAlias . '.' : '') . (self::hasBaseColumn($db) ? 'customer_code_base' : 'customer_code');
    }

    /**
     * Admin input -> normalised list. Entries are separated by new lines,
     * commas or spaces; a leading hyphen is optional; case is ignored. Each
     * entry is 1 to 10 letters or digits. An empty input is an empty list
     * (nothing is cut).
     *
     * @return list<string> upper case, leading hyphen, de-duplicated, in the order typed
     * @throws \InvalidArgumentException naming every entry that is not a pack size (nothing is saved)
     */
    public static function parse(string $input): array
    {
        $bad     = [];
        $entries = [];
        foreach (preg_split('/[\s,]+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $raw) {
            $entry = str_starts_with($raw, '-') ? substr($raw, 1) : $raw;
            if (preg_match('/^[A-Za-z0-9]{1,' . self::MAX_ENTRY_LENGTH . '}$/', $entry) !== 1) {
                $bad[] = $raw;
                continue;
            }
            $entries[] = $entry;
        }
        if ($bad !== []) {
            $bad = array_values(array_unique($bad));
            throw new \InvalidArgumentException(
                (count($bad) === 1 ? 'This pack extension is' : 'These pack extensions are') . ' not valid: '
                . implode(', ', array_map(static fn(string $b): string => '"' . $b . '"', $bad))
                . '. Each one is 1 to ' . self::MAX_ENTRY_LENGTH . ' letters or digits, with or without a hyphen in front'
                . ' (for example -50 or -5GR). Put each one on its own line, or separate them with commas or spaces.'
            );
        }
        return self::normalize($entries);
    }

    /**
     * Entries -> upper case with one leading hyphen, de-duplicated, in the
     * given order. Blank entries are dropped. Does not validate (parse() does).
     *
     * @param iterable<string> $entries
     * @return list<string>
     */
    public static function normalize(iterable $entries): array
    {
        $out  = [];
        $seen = [];   // keyed "k-50": a key such as "-50" would become the integer -50
        foreach ($entries as $e) {
            $e = strtoupper(trim((string) $e));
            if (str_starts_with($e, '-')) {
                $e = substr($e, 1);
            }
            if ($e === '' || isset($seen['k' . $e])) {
                continue;
            }
            $seen['k' . $e] = true;
            $out[] = '-' . $e;
        }
        return $out;
    }

    /** The list as stored and shown on Admin Settings: one entry per line. */
    public static function toText(array $list): string
    {
        return implode("\n", $list);
    }

    /**
     * The code without its pack size: every list entry it ends in is cut,
     * again and again (E6391-50-10 -> E6391), case ignored. The code is
     * trimmed. Kept whole when nothing would be left ("-50" stays "-50").
     * Idempotent. Examples with DEFAULT:
     *   UV49-9800-50 -> UV49-9800    56-330-50 -> 56-330     H-CS-500 -> H-CS-500
     *   UVBP-2020-22 -> UVBP-2020    00-600-1G -> 00-600     B1876-80 -> B1876
     *   KT25-024U-01HA-5GR -> KT25-024U-01HA                 KP50-007U-01QE -> KP50-007U
     * migrations/074 and sqlPattern() do the same in SQL.
     *
     * @param list<string>|null $list normalised entries; null = list()
     */
    public static function strip(string $code, ?array $list = null): string
    {
        $code    = trim($code);
        $pattern = self::pattern($list ?? self::list());
        if ($code === '' || $pattern === null) {
            return $code;
        }
        $cut = preg_replace($pattern, '', $code);
        return (is_string($cut) && $cut !== '') ? $cut : $code;
    }

    /**
     * PCRE pattern strip() removes: one or more list entries at the end.
     * Longest entries first; null for an empty list.
     *
     * @param list<string> $list normalised entries
     */
    public static function pattern(array $list): ?string
    {
        $key = 'k' . implode("\n", $list);
        if (!array_key_exists($key, self::$patterns)) {
            $alt = self::alternation($list);
            self::$patterns[$key] = $alt === '' ? '' : '/(?:-(?:' . $alt . '))+$/i';
        }
        return self::$patterns[$key] !== '' ? self::$patterns[$key] : null;
    }

    /**
     * The MariaDB REGEXP_REPLACE() pattern equal to strip()'s (migration 074
     * backfill): '(?i)(?:-(?:5GNR|...|50))+$'. '' for an empty list.
     *
     * @param list<string> $list normalised entries
     */
    public static function sqlPattern(array $list): string
    {
        $alt = self::alternation($list);
        return $alt === '' ? '' : '(?i)(?:-(?:' . $alt . '))+$';
    }

    /** Entries without the hyphen, longest first (then as listed), quoted, joined with "|". */
    private static function alternation(array $list): string
    {
        $parts = [];
        foreach (self::normalize($list) as $i => $e) {
            $parts[] = [strlen($e), $i, preg_quote(substr($e, 1), '/')];
        }
        usort($parts, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        return implode('|', array_column($parts, 2));
    }

    /** parse() without the exception: null when the input is not a valid list. */
    public static function tryParse(string $input): ?array
    {
        try {
            return self::parse($input);
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }

    /**
     * Recompute aliases.customer_code_base (strip() of customer_code) for
     * every alias, writing only rows that differ, in one transaction (or
     * inside the caller's). Used when Admin Settings saves another list and
     * by scripts/refresh-alias-code-bases.php (update.sh). With $dryRun
     * nothing is written.
     *
     * @param list<string>|null $list normalised entries; null = list($db)
     * @param list<int>|null    $ids  only these aliases (tests); null = all
     * @return array{checked:int, changed:int, examples:list<array{code:string, from:string, to:string}>}
     */
    public static function refreshAliasBases(Database $db, ?array $list = null, bool $dryRun = false, ?array $ids = null): array
    {
        $list ??= self::list($db);
        if ($ids !== null) {
            $ids  = array_values(array_unique(array_map('intval', $ids)));
            $rows = $ids === [] ? [] : $db->fetchAll(
                'SELECT id, customer_code, customer_code_base FROM aliases WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY customer_code, id',
                $ids
            );
        } else {
            $rows = $db->fetchAll('SELECT id, customer_code, customer_code_base FROM aliases ORDER BY customer_code, id');
        }
        $changes = [];
        foreach ($rows as $r) {
            $base = self::strip((string) $r['customer_code'], $list);
            if ($base !== (string) $r['customer_code_base']) {
                $changes[] = ['id' => (int) $r['id'], 'code' => (string) $r['customer_code'], 'from' => (string) $r['customer_code_base'], 'to' => $base];
            }
        }
        if (!$dryRun && $changes !== []) {
            $pdo = $db->getPdo();
            $own = !$pdo->inTransaction();
            if ($own) {
                $db->beginTransaction();
            }
            try {
                foreach ($changes as $c) {
                    $db->update('aliases', ['customer_code_base' => $c['to']], 'id = ?', [$c['id']]);
                }
                if ($own) {
                    $db->commit();
                }
            } catch (\Throwable $e) {
                if ($own && $pdo->inTransaction()) {
                    $db->rollback();
                }
                throw $e;
            }
        }
        return [
            'checked'  => count($rows),
            'changed'  => count($changes),
            'examples' => array_map(static fn(array $c): array => ['code' => $c['code'], 'from' => $c['from'], 'to' => $c['to']], array_slice($changes, 0, 20)),
        ];
    }

    /**
     * Pure: the final hyphen part of each code ("-330" of 56-330) that is not
     * on the list, with how many codes end in it and up to 3 of them, most
     * codes first (Admin Settings: a pack size missing from the list shows
     * up here). Codes without a hyphen, or whose final part is not letters
     * and digits, are left out.
     *
     * @param iterable<string> $codes
     * @param list<string>     $list normalised entries
     * @return list<array{suffix:string, count:int, examples:list<string>}>
     */
    public static function unlistedSuffixes(iterable $codes, array $list): array
    {
        $listed = [];
        foreach (self::normalize($list) as $e) {
            $listed['k' . $e] = true;   // a key "-50" would become the integer -50
        }
        $found = [];
        foreach ($codes as $code) {
            $code = trim((string) $code);
            $pos  = strrpos($code, '-');
            if ($pos === false || $pos === 0) {
                continue;
            }
            $part = substr($code, $pos + 1);
            if (preg_match('/^[A-Za-z0-9]+$/', $part) !== 1) {
                continue;
            }
            $suffix = '-' . strtoupper($part);
            $k      = 'k' . $suffix;
            if (isset($listed[$k])) {
                continue;
            }
            $found[$k] ??= ['suffix' => $suffix, 'count' => 0, 'examples' => []];
            $found[$k]['count']++;
            if (count($found[$k]['examples']) < 3 && !in_array($code, $found[$k]['examples'], true)) {
                $found[$k]['examples'][] = $code;
            }
        }
        $out = array_values($found);
        usort($out, static fn(array $a, array $b): int => [$b['count'], $a['suffix']] <=> [$a['count'], $b['suffix']]);
        return $out;
    }

    /**
     * unlistedSuffixes() over the codes the list applies to: alias customer
     * codes, finished-good codes, resale raw-material codes (CMS Resale GL
     * items, migration 071), and the item codes shipped under the company's
     * own code whose part before the first hyphen is a finished good or a
     * resale raw material (R1055-84, KT25-024U-01HA-5GR): a pack size CMS
     * only uses on its own inventory items shows up too (the finished good
     * table holds the code without the pack). Plain queries, the shipped
     * codes from their index; [] when they fail.
     *
     * @param list<string> $list normalised entries
     */
    public static function unlistedSuffixesInUse(Database $db, array $list): array
    {
        try {
            $codes = array_column($db->fetchAll("SELECT customer_code AS c FROM aliases WHERE customer_code LIKE '%-%'"), 'c');
            $own   = [];   // upper-case code before the first hyphen of the company's products
            foreach ($db->fetchAll("SELECT product_code AS c FROM finished_goods") as $r) {
                $c = trim((string) $r['c']);
                if (str_contains($c, '-')) {
                    $codes[] = $c;
                }
                $own[mb_strtoupper(strip_pack_extension($c))] = true;
            }
            if (\SDS\Models\RawMaterial::hasIsResaleColumn($db)) {
                foreach ($db->fetchAll("SELECT internal_code AS c FROM raw_materials WHERE is_resale = 1") as $r) {
                    $c = trim((string) $r['c']);
                    if (str_contains($c, '-')) {
                        $codes[] = $c;
                    }
                    $own[mb_strtoupper(strip_pack_extension($c))] = true;
                }
            }
            $codes = array_merge($codes, self::ownShippedCodes(
                array_column($db->fetchAll("SELECT DISTINCT item_code AS c FROM shipment_detail WHERE item_code LIKE '%-%'"), 'c'),
                $own,
                $codes
            ));
        } catch (\Throwable $e) {
            error_log('PackExtensions::unlistedSuffixesInUse: ' . $e->getMessage());
            return [];
        }
        return self::unlistedSuffixes($codes, $list);
    }

    /**
     * Pure: the shipped item codes (with a hyphen) whose part before the
     * first hyphen is one of the company's products ($own, upper case keys)
     * and that are not already among $known (case ignored): R1055-84 of
     * R1055. Packaging and other items that are not products are left out.
     *
     * @param iterable<string>  $shipped distinct shipment_detail.item_code values
     * @param array<string,true> $own    upper-case product codes before the first hyphen
     * @param iterable<string>  $known   codes already counted (alias, finished good, resale codes)
     * @return list<string>
     */
    public static function ownShippedCodes(iterable $shipped, array $own, iterable $known = []): array
    {
        $seen = [];
        foreach ($known as $k) {
            $seen['k' . mb_strtoupper(trim((string) $k))] = true;
        }
        $out = [];
        foreach ($shipped as $code) {
            $code = trim((string) $code);
            $key  = 'k' . mb_strtoupper($code);
            if ($code === '' || !str_contains($code, '-') || isset($seen[$key])
                || !isset($own[mb_strtoupper(strip_pack_extension($code))])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $code;
        }
        return $out;
    }
}
