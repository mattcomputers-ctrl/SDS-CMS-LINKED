<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * Order History report: the lines the box "Exclude packaging, services,
 * fees, and other items marked No SDS required." leaves out. DB-free.
 *
 * Owner, 2026-12-17: a box, ticked by default, first labelled "Exclude
 * packaging, services, and fees."; then, told that Resale items (Pantone
 * guides, GFI mixing pail cases, MISC) would stay: "Change it so it also
 * removes everything marked no sds required."
 *
 * While the box is ticked a CMS shipment row is left out when
 *  - its inventory item (ShipmentDetails.ItemCode) is in the CMS GL group
 *    Packaging or Services (pails, lids, drums, card and wire fees,
 *    shipping charges), or
 *  - the item is marked No SDS required (NoSdsItems::bases(): the
 *    raw-material flag and the list; never a product with a formula). It is
 *    looked up as auto-send looks up a shipped line
 *    (NoSdsItems::isMarkedItem()): the alias code when there is one, else
 *    the item code, resolved with NoSdsItems::itemBase() (an alias's
 *    product, a product code, else the code before its first hyphen). The
 *    inventory item code is looked up the same way too, so a mark on the
 *    item counts under any customer alias.
 * Unticked, the report is as before. The decision is per CMS row, before
 * the rows are netted per order line, so netting and the reversed-invoice
 * rule are unchanged.
 *
 * The form posts a hidden 0 before the box, so an unticked box sends 0. No
 * field at all (an older form, another client) means exclude.
 */
final class OrderHistoryFilter
{
    /** The form field: a hidden 0, then the box's 1. */
    public const FIELD = 'exclude_no_sds';

    /** The box's label (the empty-report message names it too). */
    public const LABEL = 'Exclude packaging, services, fees, and other items marked No SDS required.';

    /** CMS GL groups (GLGroup.Description of the inventory item) always left out while the box is ticked. */
    public const GL_GROUPS = [CMSImportService::PACKAGING_GL_GROUP, 'Services'];

    /** Is the box ticked? Missing field = yes (the default); only "0" means no. */
    public static function excludeRequested(array $post): bool
    {
        $v = $post[self::FIELD] ?? null;
        return !is_scalar($v) || trim((string) $v) !== '0';
    }

    /** Is this CMS GL group (GLGroup.Description) one that is always left out? */
    public static function isExcludedGlGroup(?string $group): bool
    {
        $group = trim((string) $group);
        foreach (self::GL_GROUPS as $g) {
            if (strcasecmp($group, $g) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The codes a CMS row is looked up under: the code auto-send uses (the
     * alias code ItemName when there is one and it differs, else ItemCode)
     * and the inventory item code. Trimmed, blanks dropped, each once.
     *
     * @return list<string>
     */
    public static function lookupCodes(array $row): array
    {
        $itemCode = trim((string) ($row['ItemCode'] ?? ''));
        $itemName = trim((string) ($row['ItemName'] ?? ''));
        $sent = ($itemName !== '' && $itemName !== $itemCode) ? $itemName : $itemCode;
        return array_values(array_unique(array_filter([$sent, $itemCode], static fn (string $c): bool => $c !== '')));
    }

    /**
     * Every code to resolve for these rows (NoSdsItems::itemBases()).
     *
     * @param list<array> $rows
     * @return list<string>
     */
    public static function codesOf(array $rows): array
    {
        $codes = [];
        foreach ($rows as $r) {
            foreach (self::lookupCodes($r) as $c) {
                $codes[$c] = true;
            }
        }
        return array_map('strval', array_keys($codes));
    }

    /**
     * Is this CMS row left out while the box is ticked?
     *
     * @param array              $row       ItemCode, ItemName, GLGroupName (the inventory item's GL group)
     * @param array<string,true> $bases     NoSdsItems::bases()
     * @param array<string,string> $itemBases code => NoSdsItems::itemBase() (NoSdsItems::itemBases());
     *                                      a code not in it: the code before its first hyphen
     */
    public static function excludes(array $row, array $bases, array $itemBases): bool
    {
        if (self::isExcludedGlGroup($row['GLGroupName'] ?? null)) {
            return true;
        }
        if ($bases === []) {
            return false;
        }
        foreach (self::lookupCodes($row) as $code) {
            $base = $itemBases[$code] ?? AliasResolver::stripPack($code);
            if (isset($bases[NoSdsItems::key($base)])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The rows kept and the rows left out, each in their order.
     *
     * @param list<array>          $rows
     * @param array<string,true>   $bases     NoSdsItems::bases()
     * @param array<string,string> $itemBases NoSdsItems::itemBases()
     * @return array{0: list<array>, 1: list<array>}
     */
    public static function split(array $rows, array $bases, array $itemBases): array
    {
        $kept = [];
        $out = [];
        foreach ($rows as $r) {
            if (self::excludes($r, $bases, $itemBases)) {
                $out[] = $r;
            } else {
                $kept[] = $r;
            }
        }
        return [$kept, $out];
    }

    /**
     * The CSV header line that says whether these items are in the report.
     *
     * @param int $leftOut order lines left out (after netting)
     * @return list<string>
     */
    public static function csvHeaderLine(bool $exclude, int $leftOut): array
    {
        return [
            'Packaging, services, fees, No SDS required items:',
            $exclude ? 'Excluded (' . $leftOut . ($leftOut === 1 ? ' line' : ' lines') . ' left out)' : 'Included',
        ];
    }

    /** The message when every order line was left out. */
    public static function allLeftOutMessage(int $leftOut): string
    {
        return ($leftOut === 1 ? 'The only line is' : 'All ' . $leftOut . ' lines are')
            . ' packaging, services, fees or other items marked No SDS required, so the report would be empty.'
            . ' Untick "' . self::LABEL . '" to include them.';
    }
}
