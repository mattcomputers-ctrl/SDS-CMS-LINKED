<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Controllers\PrivateLabelController;
use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\PrivateLabelItem;

/**
 * "Download all (.zip)" on a private-label manufacturer page (owner,
 * 2026-12-21): one ZIP with the latest published PDF of every active item
 * of the manufacturer in every language, i.e. the PDFs the language columns
 * of that page link to. Retired items are left out. The dropdown next to the
 * button picks one language instead of all of them (owner, 2026-12-30).
 *
 * Each PDF is named as its own download is (SdsFileName::forPrivateLabel():
 * the manufacturer printed on the document, the code frozen on the row, the
 * language tag): Acme_R1234_SDS.pdf, Acme_R1234_ESP_SDS.pdf. Two different
 * sheets with one name get _2 (sds_unique_file_name()). The ZIP itself is
 * {Manufacturer}_SDS_{date}.zip, or {Manufacturer}_ESP_SDS_{date}.zip for one
 * language.
 */
final class PrivateLabelZip
{
    /**
     * The PDFs of the ZIP, item by item (the page's order), then language by
     * language ($languages order). A PDF missing on disk is left out.
     *
     * @param  list<string> $languages the languages wanted: every configured one, or just one
     * @return list<array{id:int, path:string, name:string}>  id = private_label_sds.id
     */
    public static function entries(Database $db, int $manufacturerId, string $liveName, array $languages): array
    {
        $items = PrivateLabelItem::forManufacturer($manufacturerId, false, '');
        if ($items === []) {
            return [];
        }
        $latest = PrivateLabelItem::latestByItem(array_map(static fn(array $i): int => (int) $i['id'], $items));

        $used    = [];
        $entries = [];
        foreach ($items as $item) {
            foreach ($languages as $lang) {
                $pl = $latest[(int) $item['id']][$lang] ?? null;
                if ($pl === null || (string) ($pl['status'] ?? '') !== 'published' || (string) ($pl['pdf_path'] ?? '') === '') {
                    continue;
                }
                // The same path as the single download (PrivateLabelController::download()).
                $path = App::basePath() . '/' . (string) $pl['pdf_path'];
                if (!is_file($path)) {
                    continue;
                }

                // One row at a time: snapshot_json is a whole SDS. LEFT JOIN: a
                // raw-material item's rows (migration 077) have no finished good.
                $row = $db->fetch(
                    "SELECT pl.product_code, pl.snapshot_json,
                            a.customer_code AS alias_code, fg.product_code AS fg_product_code
                     FROM private_label_sds pl
                     LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id
                     LEFT JOIN aliases a ON a.id = pl.alias_id
                     WHERE pl.id = ?",
                    [(int) $pl['id']]
                );
                if ($row === null) {
                    continue;
                }
                $snapshot = null;
                if (!empty($row['snapshot_json'])) {
                    $decoded  = json_decode((string) $row['snapshot_json'], true);
                    $snapshot = is_array($decoded) ? $decoded : null;
                }

                // The latest version of its language: no "_v{n}", as on the page's PDF link.
                $entries[] = [
                    'id'   => (int) $pl['id'],
                    'path' => $path,
                    'name' => sds_unique_file_name(
                        $used,
                        PrivateLabelController::frozenCode($row),
                        $lang,
                        SdsFileName::printedManufacturer($snapshot, $liveName)
                    ),
                ];
                unset($row, $snapshot);
            }
        }

        return $entries;
    }

    /**
     * The ZIP's name: {Manufacturer}_SDS_{date}.zip (the live name,
     * sds_manufacturer_file_part()), e.g. Acme_Inks_Inc_SDS_2026-12-21.zip.
     * With one language, its tag comes before "_SDS" as in the PDFs' names:
     * Acme_Inks_Inc_ESP_SDS_2026-12-21.zip. English is tagged EN here (the PDFs
     * carry no English tag), so that it is told apart from the ZIP with every
     * language, as the other ZIP downloads do.
     *
     * @param string $language '' = every language
     */
    public static function zipName(string $manufacturerName, int $manufacturerId, string $date, string $language = ''): string
    {
        $part = sds_manufacturer_file_part($manufacturerName);
        if ($part === '') {
            $part = 'Manufacturer_' . $manufacturerId;
        }
        $tag = $language === '' ? '' : '_' . (sds_language_tag($language) ?: 'EN');
        return $part . $tag . '_SDS_' . $date . '.zip';
    }

    /**
     * Write the entries into a new ZIP at $zipPath (replaced if it exists).
     *
     * @param  list<array{path:string, name:string}> $entries
     * @return int the number of PDFs written
     * @throws \RuntimeException when the ZIP cannot be written
     */
    public static function write(array $entries, string $zipPath): int
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('the PHP zip extension is not installed on the server');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('could not create the ZIP file');
        }
        $added = 0;
        foreach ($entries as $e) {
            if (!is_file($e['path']) || !$zip->addFile($e['path'], $e['name'])) {
                $zip->close();
                throw new \RuntimeException('could not add ' . $e['name'] . ' to the ZIP');
            }
            $added++;
        }
        if (!$zip->close()) {
            throw new \RuntimeException('could not finish the ZIP file');
        }
        return $added;
    }
}
