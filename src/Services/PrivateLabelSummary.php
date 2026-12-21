<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Controllers\PrivateLabelController;
use SDS\Core\Database;
use SDS\Models\PrivateLabelItem;

/**
 * "Summary Spreadsheet" on a private-label manufacturer page (owner,
 * 2026-12-21): an Excel file listing every active item of the manufacturer
 * with its code, description, H codes and statements, P codes and
 * statements, and Prop 65 information.
 *
 * Each row is read from the item's latest published English document (its
 * snapshot), so it says what that SDS prints: the code and description on
 * the document, Section 2's hazard and precautionary statements, Section
 * 15's Prop 65 block. An item with no published English document is listed
 * with its code and description and "Not published yet". Retired items are
 * left out, as in "Download all SDSs (.zip)".
 */
final class PrivateLabelSummary
{
    public const HEADERS = [
        'Product Code', 'Description',
        'H Codes', 'Hazard Statements',
        'P Codes', 'Precautionary Statements',
        'Prop 65 Warning', 'Prop 65 Warning Text', 'Prop 65 Chemicals',
        'SDS Version',
    ];

    /** Column widths (Excel character units), in HEADERS order. */
    public const WIDTHS = [16, 34, 14, 60, 22, 70, 10, 50, 40, 16];

    public const LANGUAGE = 'en';

    /**
     * One row per active item of the manufacturer (the page's order), each a
     * list of strings in HEADERS order.
     *
     * @return list<list<string>>
     */
    public static function rows(Database $db, int $manufacturerId): array
    {
        $items = PrivateLabelItem::forManufacturer($manufacturerId, false, '');
        if ($items === []) {
            return [];
        }
        $latest = PrivateLabelItem::latestByItem(array_map(static fn(array $i): int => (int) $i['id'], $items));

        $rows = [];
        foreach ($items as $item) {
            $pl = $latest[(int) $item['id']][self::LANGUAGE] ?? null;
            $row = null;
            if ($pl !== null && (string) ($pl['status'] ?? '') === 'published') {
                // One row at a time: snapshot_json is a whole SDS. LEFT JOINs: a
                // raw-material item's rows (migration 077) have no finished good.
                $row = $db->fetch(
                    "SELECT pl.version, pl.published_at, pl.product_code, pl.product_description, pl.snapshot_json,
                            a.customer_code AS alias_code, a.description AS alias_description,
                            fg.product_code AS fg_product_code, fg.description AS fg_description
                     FROM private_label_sds pl
                     LEFT JOIN finished_goods fg ON fg.id = pl.finished_good_id
                     LEFT JOIN aliases a ON a.id = pl.alias_id
                     WHERE pl.id = ?",
                    [(int) $pl['id']]
                );
            }
            if ($row === null) {
                $identity = PrivateLabelPublisher::resolveIdentity($item);
                $rows[]   = self::unpublishedRow((string) $identity['code'], (string) $identity['description']);
                continue;
            }
            $snapshot = null;
            if (!empty($row['snapshot_json'])) {
                $decoded  = json_decode((string) $row['snapshot_json'], true);
                $snapshot = is_array($decoded) ? $decoded : null;
            }
            $rows[] = self::publishedRow(
                PrivateLabelController::frozenCode($row),
                PrivateLabelController::frozenDescription($row),
                $snapshot,
                (int) $row['version'],
                (string) ($row['published_at'] ?? '')
            );
            unset($row, $snapshot);
        }
        return $rows;
    }

    /**
     * DB-free: the row of a published document from its snapshot (null when
     * the document has none stored: code, description and version only).
     *
     * @return list<string>
     */
    public static function publishedRow(string $code, string $description, ?array $snapshot, int $version, string $publishedAtUtc): array
    {
        $date    = PublishClock::display($publishedAtUtc, 'm/d/Y');
        $sdsCell = 'v' . $version . ($date !== '' ? ' (' . $date . ')' : '');
        if ($snapshot === null) {
            return [$code, $description, '', '', '', '', '', '', '', $sdsCell . ' — no stored data'];
        }

        $s2 = is_array($snapshot['sections'][2] ?? null) ? $snapshot['sections'][2] : [];
        [$hCodes, $hLines] = self::hazardLines($s2);
        [$pCodes, $pLines] = self::statements($s2['p_statements'] ?? []);

        $p65      = is_array($snapshot['sections'][15]['prop65'] ?? null) ? $snapshot['sections'][15]['prop65'] : [];
        $warns    = !empty($p65['requires_warning']);
        $p65Text  = $warns ? trim((string) ($p65['warning_text'] ?? '')) : '';
        $p65Chems = $warns ? self::prop65Chemicals($p65) : [];

        return [
            $code,
            $description,
            implode(', ', $hCodes),
            implode("\n", $hLines),
            implode(', ', $pCodes),
            implode("\n", $pLines),
            $warns ? 'Yes' : 'No',
            $p65Text,
            implode("\n", $p65Chems),
            $sdsCell,
        ];
    }

    /** @return list<string> */
    public static function unpublishedRow(string $code, string $description): array
    {
        return [$code, $description, '', '', '', '', '', '', '', 'Not published yet'];
    }

    /**
     * The file's name: {Manufacturer}_Summary_{date}.xlsx (the live name,
     * sds_manufacturer_file_part(), as the .zip).
     */
    public static function fileName(string $manufacturerName, int $manufacturerId, string $date): string
    {
        $part = sds_manufacturer_file_part($manufacturerName);
        if ($part === '') {
            $part = 'Manufacturer_' . $manufacturerId;
        }
        return $part . '_Summary_' . $date . '.xlsx';
    }

    /**
     * The hazard lines Section 2 of the PDF prints (PDFService), as
     * "CODE: statement": the not-classified sentence when the product is not
     * classified (SDSGenerator::section2IsClassified(), older snapshots
     * included); one line per classification (physical, health, environmental,
     * each by its first H code), with the statement of its H code(s), or the
     * OSHA hazard's own statement when it has no H code (combustible dust:
     * "Combustible Dust: May form combustible dust concentrations in air");
     * then the H statements no classification line carries
     * (GHSStatements::uncoveredHStatements()). The codes column lists every
     * H code printed, once, in that order.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function hazardLines(array $s2): array
    {
        $codes = [];
        $lines = [];
        $addCode = static function (string $code) use (&$codes): void {
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        };
        $addLine = static function (string $line) use (&$lines): void {
            if ($line !== '' && !in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        };

        if (!SDSGenerator::section2IsClassified($s2)) {
            $text = trim((string) ($s2['not_classified_text'] ?? ''));
            $addLine($text !== '' ? $text : 'Not classified as a hazardous substance or mixture under GHS.');
        }

        $hStatements = is_array($s2['h_statements'] ?? null) ? $s2['h_statements'] : [];
        $byCode = [];
        foreach ($hStatements as $stmt) {
            $code = is_array($stmt) ? trim((string) ($stmt['code'] ?? '')) : '';
            if ($code !== '') {
                $byCode[$code] = trim((string) ($stmt['text'] ?? ''));
            }
        }
        $classes = array_values(array_filter(is_array($s2['hazard_classes'] ?? null) ? $s2['hazard_classes'] : [], 'is_array'));
        $firstNum = static fn(array $hc): int => preg_match('/H(\d+)/', (string) (((array) ($hc['h_codes'] ?? []))[0] ?? ''), $m) ? (int) $m[1] : 9999;
        foreach (HazardEngine::groupByHazardType($classes) as $group) {
            usort($group, static fn(array $a, array $b): int => $firstNum($a) <=> $firstNum($b));
            foreach ($group as $hc) {
                $hCodes = array_values(array_filter(array_map(static fn($c): string => trim((string) $c), (array) ($hc['h_codes'] ?? [])), static fn(string $c): bool => $c !== ''));
                $text   = '';
                foreach ($hCodes as $code) {   // as the PDF: the code as given, else its parts
                    if (($byCode[$code] ?? '') !== '') {
                        $text = $byCode[$code];
                        break;
                    }
                    foreach (explode('+', $code) as $part) {
                        if (($byCode[trim($part)] ?? '') !== '') {
                            $text = $byCode[trim($part)];
                            break 2;
                        }
                    }
                }
                if ($text === '' && trim((string) ($hc['statement'] ?? '')) !== '') {
                    $text = trim((string) $hc['statement']);
                }
                if ($hCodes !== []) {
                    array_map($addCode, $hCodes);
                    $addLine(implode(', ', $hCodes) . ($text !== '' ? ': ' . $text : ''));
                } elseif ($text !== '') {
                    $class = trim((string) ($hc['class_translated'] ?? $hc['class'] ?? ''));
                    $addLine(($class !== '' ? $class . ': ' : '') . $text);
                }
            }
        }
        foreach (GHSStatements::uncoveredHStatements($classes, $hStatements) as $stmt) {
            $code = trim((string) ($stmt['code'] ?? ''));
            $text = trim((string) ($stmt['text'] ?? ''));
            $addCode($code);
            $addLine($text !== '' ? $code . ': ' . $text : $code);
        }
        return [$codes, $lines];
    }

    /**
     * Codes and "CODE: text" lines of a Section 2 statement list, in the
     * document's order, each code once.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function statements(mixed $list): array
    {
        $codes = [];
        $lines = [];
        foreach (is_array($list) ? $list : [] as $stmt) {
            if (!is_array($stmt)) {
                continue;
            }
            $code = trim((string) ($stmt['code'] ?? ''));
            $text = trim((string) ($stmt['text'] ?? ''));
            if ($code === '' && $text === '') {
                continue;
            }
            if ($code !== '' && in_array($code, $codes, true)) {
                continue;
            }
            if ($code !== '') {
                $codes[] = $code;
            }
            $lines[] = $code !== '' && $text !== '' ? $code . ': ' . $text : ($code !== '' ? $code : $text);
        }
        return [$codes, $lines];
    }

    /**
     * Section 15's listed chemicals (name, CAS, listing types), as printed.
     * Documents from before those lines were stored: the cancer and
     * reproductive chemical names.
     *
     * @return list<string>
     */
    private static function prop65Chemicals(array $p65): array
    {
        $out = [];
        if (!empty($p65['listed_lines']) && is_array($p65['listed_lines'])) {
            foreach ($p65['listed_lines'] as $line) {
                $line = trim((string) $line);
                if ($line !== '') {
                    $out[] = $line;
                }
            }
            return $out;
        }
        foreach (['cancer_chemicals' => 'cancer', 'repro_chemicals' => 'reproductive toxicity'] as $key => $type) {
            foreach (is_array($p65[$key] ?? null) ? $p65[$key] : [] as $name) {
                $name = trim(is_array($name) ? (string) ($name['chemical_name'] ?? $name['name'] ?? '') : (string) $name);
                if ($name !== '') {
                    $out[] = $name . ' (' . $type . ')';
                }
            }
        }
        return $out;
    }
}
