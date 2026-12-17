<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * Names people see for a stored SDS PDF served from its version row: the SDS
 * page and FG Lookup downloads, the private-label download and the preview
 * of a private-label version (owner, 2026-12-15).
 *
 * The name itself is always sds_file_name() (src/Helpers/functions.php):
 * R1234_SDS.pdf for the current version, R1234_v2_SDS.pdf for an older one,
 * R1234_DRAFT_SDS.pdf for a draft, Acme_R1234_ESP_SDS.pdf for private label.
 * This class works out its inputs from the database:
 *   - the code the sheet prints, worked out the way the publishers do (an
 *     alias group's AliasPublisher::printedCode(), else sds_pack_code() of
 *     the product or resale code; both the pack extension list). Never read
 *     from snapshot_json: old snapshots are pruned, and a download must not
 *     load one.
 *   - whether a newer published version of the same sheet exists in the
 *     same language (then the name keeps "_v{n}").
 * Stored file names (PDFService) and SDS Archive entries are not built here.
 */
final class SdsFileName
{
    /**
     * Download name of an sds_versions row. $row needs id, alias_id,
     * finished_good_id, raw_material_id, language, version and status, plus
     * fg_product_code and rm_internal_code joined from finished_goods /
     * raw_materials (either may be null).
     */
    public static function forSheet(Database $db, array $row): string
    {
        $alias = self::aliasRow($db, $row);
        $draft = (string) ($row['status'] ?? 'published') !== 'published';
        $older = !$draft && self::isSuperseded($db, $row, $alias) ? (int) ($row['version'] ?? 0) : 0;

        return sds_file_name(self::sheetCode($db, $row, $alias), (string) ($row['language'] ?? 'en'), '', $older, $draft);
    }

    /**
     * The code an sds_versions row's sheet prints: the alias group's code
     * for an alias sheet (AliasPublisher::printedCode()), else the finished
     * good's code, else the resale raw material's code, each without its
     * pack size (sds_pack_code()). Blank when none is known.
     */
    public static function sheetCode(Database $db, array $row, ?array $alias = null): string
    {
        $alias ??= self::aliasRow($db, $row);
        if ($alias !== null) {
            return AliasPublisher::printedCode($alias, $db);
        }
        foreach (['fg_product_code', 'rm_internal_code'] as $key) {
            $code = trim((string) ($row[$key] ?? ''));
            if ($code !== '') {
                return sds_pack_code($code);
            }
        }
        return '';
    }

    /**
     * True when the same sheet (the finished good's own sheet, the resale
     * raw material's own sheet, or the alias group's sheet) has a newer
     * published, not deleted version in the row's language. Languages are
     * judged one by one: a Spanish v4 is current while Spanish v5 is not
     * published yet, even when English v5 is.
     *
     * "Newer" for an alias sheet is a later row (higher sds_versions.id)
     * with a PDF in the alias group, the row the senders attach
     * (AliasPublisher::latestPerLanguage() of publishedRows()). Not the
     * version number: since 2026-12-17 every publisher numbers an alias
     * group's sheets over the whole group (AliasPublisher::nextWrite()), but
     * sheets written before that were numbered per alias id, so a group can
     * hold a newest v1 under one member next to an older v3 under another.
     * Finished-good, resale and private-label numbers only go up, so those
     * compare version numbers.
     */
    public static function isSuperseded(Database $db, array $row, ?array $alias = null): bool
    {
        $alias ??= self::aliasRow($db, $row);
        if ($alias !== null || !empty($row['alias_id'])) {
            $ids = $alias !== null
                ? array_map(static fn(array $r): int => (int) $r['id'], AliasPublisher::group($alias, $db))
                : [(int) $row['alias_id']];   // the alias row is gone: its own rows
            $args   = $ids;
            $args[] = (string) ($row['language'] ?? '');
            $args[] = (int) ($row['id'] ?? 0);
            return $db->fetch(
                "SELECT 1 AS newer FROM sds_versions
                  WHERE alias_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
                    AND language = ? AND status = 'published' AND is_deleted = 0
                    AND pdf_path IS NOT NULL AND pdf_path <> '' AND id > ?
                  LIMIT 1",
                $args
            ) !== null;
        }
        if (!empty($row['finished_good_id'])) {
            $where = 'finished_good_id = ? AND alias_id IS NULL';
            $args  = [(int) $row['finished_good_id']];
        } elseif (!empty($row['raw_material_id'])) {
            $where = 'raw_material_id = ? AND finished_good_id IS NULL AND alias_id IS NULL';
            $args  = [(int) $row['raw_material_id']];
        } else {
            return false;
        }
        $args[] = (string) ($row['language'] ?? '');
        $args[] = (int) ($row['version'] ?? 0);

        return $db->fetch(
            "SELECT 1 AS newer FROM sds_versions
              WHERE {$where} AND language = ? AND status = 'published' AND is_deleted = 0 AND version > ?
              LIMIT 1",
            $args
        ) !== null;
    }

    /**
     * Download and preview name of a private_label_sds row:
     * {Manufacturer}_{code}[_v{n} | _DRAFT][_{lang}]_SDS.pdf (_DRAFT for a
     * row whose status is not published). $code is the code
     * frozen on the row (never cut again: a custom code is a customer
     * code). The manufacturer is the name printed on that document
     * (printedManufacturer() of its snapshot), else $liveManufacturer.
     * Older versions of the item keep "_v{n}".
     */
    public static function forPrivateLabel(Database $db, array $pl, string $code, string $liveManufacturer): string
    {
        $snapshot = null;
        if (!empty($pl['snapshot_json'])) {
            $decoded  = json_decode((string) $pl['snapshot_json'], true);
            $snapshot = is_array($decoded) ? $decoded : null;
        }
        $draft = (string) ($pl['status'] ?? 'published') !== 'published';
        $older = !$draft && self::privateLabelSuperseded($db, $pl) ? (int) ($pl['version'] ?? 0) : 0;

        return sds_file_name(
            $code,
            (string) ($pl['language'] ?? 'en'),
            self::printedManufacturer($snapshot, $liveManufacturer),
            $older,
            $draft
        );
    }

    /**
     * The manufacturer name printed on a private-label document: Section 1
     * manufacturer_name of its data or snapshot, else $fallback (the live
     * name, for a row stored without a snapshot).
     */
    public static function printedManufacturer(?array $sdsData, string $fallback = ''): string
    {
        $printed = $sdsData['sections'][1]['manufacturer_name'] ?? ($sdsData['sections']['1']['manufacturer_name'] ?? '');
        $printed = is_string($printed) ? trim($printed) : '';
        return $printed !== '' ? $printed : trim($fallback);
    }

    /**
     * True when the private-label item has a newer published version in
     * the row's language (an unlinked legacy row: the same finished good,
     * manufacturer and alias).
     */
    public static function privateLabelSuperseded(Database $db, array $pl): bool
    {
        $lang    = (string) ($pl['language'] ?? '');
        $version = (int) ($pl['version'] ?? 0);
        if (!empty($pl['item_id'])) {
            $sql  = "SELECT 1 AS newer FROM private_label_sds
                      WHERE item_id = ? AND language = ? AND status = 'published' AND version > ? LIMIT 1";
            $args = [(int) $pl['item_id'], $lang, $version];
        } else {
            $sql  = "SELECT 1 AS newer FROM private_label_sds
                      WHERE item_id IS NULL AND finished_good_id = ? AND manufacturer_id = ? AND alias_id <=> ?
                        AND language = ? AND status = 'published' AND version > ? LIMIT 1";
            $args = [
                (int) ($pl['finished_good_id'] ?? 0),
                (int) ($pl['manufacturer_id'] ?? 0),
                !empty($pl['alias_id']) ? (int) $pl['alias_id'] : null,
                $lang,
                $version,
            ];
        }
        return $db->fetch($sql, $args) !== null;
    }

    /** The alias row (id, customer_code, internal_code_base) of an alias sheet, or null. */
    private static function aliasRow(Database $db, array $row): ?array
    {
        if (empty($row['alias_id'])) {
            return null;
        }
        return $db->fetch(
            'SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?',
            [(int) $row['alias_id']]
        );
    }
}
