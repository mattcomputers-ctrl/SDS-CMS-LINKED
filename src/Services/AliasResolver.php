<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * AliasResolver — "Where does this alias's SDS data come from?"
 *
 * Aliases in the CMS are imported as plain text mappings: a
 * customer-facing code points at the company's own internal code. That
 * internal code may refer to:
 *
 *   - a finished good with a current formula (the normal case), OR
 *   - a raw material we buy and resell as-is.
 *
 * Rule:
 *   1. If the alias's internal_code_base matches a finished_goods.product_code
 *      AND that FG has a current formula, the alias is formula-based. The
 *      SDS / label / readiness check derives from that FG's formula.
 *   2. Otherwise, if a raw_material exists whose base internal_code matches,
 *      the alias is treated as 100 % of that raw material. The SDS derives
 *      from the raw material's hazard data.
 *   3. Otherwise the alias is unresolvable (no FG, no RM — return null).
 *
 * Pack extensions never matter here — pack size doesn't change hazard
 * content. Resolution compares the company's own base codes (the code
 * before the first '-', stripPack()) on both sides: internal_code_base
 * against finished_goods.product_code / raw_materials.internal_code. An
 * alias's own identity (its group and the code it prints) is its code
 * without its pack size from the pack extension list (PackExtensions::strip(),
 * aliases.customer_code_base; owner, 2026-12-17).
 *
 * The same resolver also powers label generation from a raw-material code
 * typed directly by the user (no alias involved): resolveByRawMaterialCode()
 * strips the pack extension and returns the first matching RM. GHS labels
 * never print an alias (owner, 2026-12-17): LabelController refuses a
 * customer code and names our own code.
 *
 * sourceForBase() and sourcesForBases() give the same answer as ids: the
 * finished good or raw material an alias's sheets must come from now. A
 * sheet row counts as its alias group's current sheet only when it was
 * published from that source (the CMS sync can re-point an alias to another
 * product; AliasPublisher::fromSource()).
 */
class AliasResolver
{
    /**
     * Resolve an alias by its id.
     *
     * @return array{alias:array,type:string,fg:?array,rm:?array,display_code:string}|null
     *   Null when the alias doesn't exist or can't be resolved to an FG or RM.
     */
    public static function resolveByAliasId(int $aliasId): ?array
    {
        $db = Database::getInstance();
        $alias = $db->fetch(
            "SELECT id, customer_code, description, internal_code, internal_code_base
             FROM aliases
             WHERE id = ?",
            [$aliasId]
        );
        if ($alias === null) {
            return null;
        }
        return self::resolveAliasRow($alias, $db);
    }

    /**
     * Resolve an alias by its customer_code.
     *
     * Accepts both the full pack-variant code (e.g. MS1277-20) and the code
     * without its pack size (MS1277, UV49-9800; PackExtensions::strip(),
     * aliases.customer_code_base). When that is given we return the first
     * alias of that code — pack size doesn't affect the data.
     */
    public static function resolveByCustomerCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $db = Database::getInstance();
        $base = PackExtensions::strip($code);

        // Prefer an exact customer_code match so a user typing "MS1277-20"
        // gets that specific alias row; fall back to the first alias with the
        // same code without its pack size (UV49-9800 -> UV49-9800-2G, never
        // UV49-8500-2G).
        $alias = $db->fetch(
            "SELECT id, customer_code, description, internal_code, internal_code_base
             FROM aliases
             WHERE customer_code = ?
             LIMIT 1",
            [$code]
        );
        if ($alias === null && PackExtensions::hasBaseColumn($db)) {
            $alias = $db->fetch(
                "SELECT id, customer_code, description, internal_code, internal_code_base
                 FROM aliases
                 WHERE customer_code_base = ?
                 ORDER BY customer_code ASC, id ASC
                 LIMIT 1",
                [$base]
            );
        } elseif ($alias === null) {
            // Before migration 074: the codes that start with it, cut in PHP.
            $key = mb_strtoupper($base);
            foreach ($db->fetchAll(
                "SELECT id, customer_code, description, internal_code, internal_code_base
                 FROM aliases
                 WHERE customer_code LIKE ?
                 ORDER BY customer_code ASC, id ASC",
                [addcslashes($base, '\\%_') . '%']
            ) as $candidate) {
                if (mb_strtoupper(PackExtensions::strip((string) $candidate['customer_code'])) === $key) {
                    $alias = $candidate;
                    break;
                }
            }
        }

        if ($alias === null) {
            return null;
        }
        return self::resolveAliasRow($alias, $db);
    }

    /**
     * Resolve a raw-material code typed directly (no alias involved).
     *
     * Used by LabelController when the operator wants to print a label
     * for the resale item under its own code (e.g. DSS0100 or DSS0100-20),
     * not under an alias. Found by the code before the first hyphen
     * (findRawMaterialByBase(): any variant with the same base code shares
     * the same hazard data). The code shown and printed is the one that raw
     * material's resale SDS prints (rawMaterialPrintCode(): its code without
     * the pack size from the pack extension list), so KT25-024U-01HA-5GR
     * prints KT25-024U-01HA on the label as on its SDS, not KT25.
     *
     * @return array{alias:null,type:'resale',fg:null,rm:array,display_code:string}|null
     */
    public static function resolveByRawMaterialCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $db = Database::getInstance();
        $base = self::stripPack($code);

        $rm = self::findRawMaterialByBase($base, $db);
        if ($rm === null) {
            return null;
        }

        return [
            'alias'        => null,
            'type'         => 'resale',
            'fg'           => null,
            'rm'           => $rm,
            'display_code' => self::rawMaterialPrintCode($rm, $base),
        ];
    }

    /**
     * The code a raw material's own resale SDS prints and its label shows:
     * its internal code without the pack size (sds_pack_code(), as
     * SDSGenerator::computeBaseForResaleRawMaterial() prints it); $fallback
     * when the row has no code.
     */
    public static function rawMaterialPrintCode(array $rm, string $fallback = ''): string
    {
        $code = trim((string) ($rm['internal_code'] ?? ''));
        return $code !== '' ? sds_pack_code($code) : $fallback;
    }

    /**
     * Given an alias row, decide whether its SDS is formula- or resale-derived.
     */
    private static function resolveAliasRow(array $alias, Database $db): ?array
    {
        $base        = (string) $alias['internal_code_base'];
        // The code the alias sheet and label print (AliasPublisher::printedCode()).
        $displayCode = PackExtensions::strip((string) $alias['customer_code']);

        // Formula path: FG with a current formula takes precedence. An
        // FG row without a current formula falls through to the resale
        // check so a half-set-up item doesn't break label/SDS generation.
        $fg = $db->fetch(
            "SELECT fg.id, fg.product_code, fg.description, fg.family, fg.is_active,
                    fg.hazard_override_json, fg.hazard_override_mode,
                    fg.hazard_override_set_by, fg.hazard_override_set_at,
                    fg.hazard_override_rationale,
                    f.id AS formula_id, f.version AS formula_version
             FROM finished_goods fg
             INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
             WHERE fg.product_code = ?
             LIMIT 1",
            [$base]
        );

        if ($fg !== null) {
            return [
                'alias'        => $alias,
                'type'         => 'formula',
                'fg'           => $fg,
                'rm'           => null,
                'display_code' => $displayCode,
            ];
        }

        // Resale path: match on the base of the RM's internal_code.
        $rm = self::findRawMaterialByBase($base, $db);
        if ($rm !== null) {
            return [
                'alias'        => $alias,
                'type'         => 'resale',
                'fg'           => null,
                'rm'           => $rm,
                'display_code' => $displayCode,
            ];
        }

        return null;
    }

    /**
     * Find a raw material whose internal_code (pack-extension stripped)
     * matches the given base code. Returns the first match — pack
     * variants of the same base share hazard data.
     */
    private static function findRawMaterialByBase(string $base, Database $db): ?array
    {
        // SELECT * so we pick up whatever columns the schema actually
        // has — earlier attempts spelled out the column list and hit
        // a missing-column fatal because `color` lives on finished_goods,
        // not raw_materials. Callers use array access with defaulted
        // keys so a wider row here is harmless.
        return $db->fetch(
            "SELECT *
             FROM raw_materials
             WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ?
             ORDER BY id ASC
             LIMIT 1",
            [$base]
        );
    }

    /**
     * Where the sheets of an alias with internal_code_base $base come from
     * now, by resolveAliasRow()'s rule: the finished good with that code and
     * a current formula (['fg' => id, 'rm' => null]), else the first raw
     * material by id with that code before the first hyphen (['fg' => null,
     * 'rm' => id], resale); null when neither (the alias resolves to
     * nothing). The CMS sync upserts aliases by customer code, so a changed
     * ReplacedBy re-points an alias (and its group) to another product while
     * the sheets published from the old one keep its alias id.
     *
     * @return array{fg:?int, rm:?int}|null
     */
    public static function sourceForBase(string $base, Database $db): ?array
    {
        $fg = $db->fetch(
            "SELECT fg.id
               FROM finished_goods fg
              INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.product_code = ?
              LIMIT 1",
            [$base]
        );
        if ($fg !== null) {
            return ['fg' => (int) $fg['id'], 'rm' => null];
        }
        $rm = $db->fetch(
            "SELECT id FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1",
            [$base]
        );
        return $rm !== null ? ['fg' => null, 'rm' => (int) $rm['id']] : null;
    }

    /**
     * sourceForBase() for many bases with two queries (never one per base),
     * keyed by sourceKey(); a base with no key resolves to nothing.
     * $bases null: every base (bulk publish's alias data).
     *
     * @param list<string>|null $bases
     * @return array<string, array{fg:?int, rm:?int}>
     */
    public static function sourcesForBases(Database $db, ?array $bases = null): array
    {
        $chunks = $bases === null ? [null] : array_chunk(array_values(array_unique(array_map('strval', $bases))), 500);
        $fgs = [];
        $rms = [];
        foreach ($chunks as $chunk) {
            $in = $chunk === null ? '' : ' IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';
            foreach ($db->fetchAll(
                "SELECT fg.product_code AS code, MIN(fg.id) AS id
                   FROM finished_goods fg
                  INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1"
                . ($chunk === null ? '' : " WHERE fg.product_code{$in}") . "
                  GROUP BY fg.product_code",
                $chunk ?? []
            ) as $r) {
                $fgs[self::sourceKey((string) $r['code'])] = (int) $r['id'];
            }
            foreach ($db->fetchAll(
                "SELECT SUBSTRING_INDEX(internal_code, '-', 1) AS code, MIN(id) AS id
                   FROM raw_materials"
                . ($chunk === null ? '' : " WHERE SUBSTRING_INDEX(internal_code, '-', 1){$in}") . "
                  GROUP BY SUBSTRING_INDEX(internal_code, '-', 1)",
                $chunk ?? []
            ) as $r) {
                $k = self::sourceKey((string) $r['code']);
                $rms[$k] = min($rms[$k] ?? PHP_INT_MAX, (int) $r['id']);
            }
        }
        $out = [];
        foreach ($rms as $k => $id) {
            $out[$k] = ['fg' => null, 'rm' => $id];
        }
        foreach ($fgs as $k => $id) {
            $out[$k] = ['fg' => $id, 'rm' => null];   // the formula path wins
        }
        return $out;
    }

    /** Pure: the key of sourcesForBases() for a base code (case and outer spaces ignored, as MySQL compares them). */
    public static function sourceKey(string $base): string
    {
        return mb_strtoupper(trim($base));
    }

    /**
     * Pure: the source of a resolution (resolveByAliasId(), resolveByCustomerCode()),
     * as sourceForBase() gives it; null for no resolution.
     *
     * @return array{fg:?int, rm:?int}|null
     */
    public static function sourceOf(?array $resolution): ?array
    {
        if ($resolution === null) {
            return null;
        }
        return $resolution['type'] === 'formula'
            ? ['fg' => (int) $resolution['fg']['id'], 'rm' => null]
            : ['fg' => null, 'rm' => (int) $resolution['rm']['id']];
    }

    /**
     * Return the base code (everything before the first '-'). If the
     * input has no dash, it's returned unchanged. The matching key for the
     * company's own codes (raw materials, finished goods, alias internal
     * bases); not an alias's identity (PackExtensions::strip()).
     */
    public static function stripPack(string $code): string
    {
        $dash = strpos($code, '-');
        return $dash === false ? $code : substr($code, 0, $dash);
    }
}
