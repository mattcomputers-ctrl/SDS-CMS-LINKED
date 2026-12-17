<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * "SDSs Not Sent" check (owner, 2026-12-14; migration 071): for each pending
 * sds_send_queue row, is its SDS generated and ready to send now, and if not,
 * why. Read-only: it never publishes or sends anything. The result is kept
 * on the row (check_status, check_reasons, checked_at) so the page shows it
 * without redoing the work; the Re-check button and the hourly auto-send
 * refresh it.
 *
 * Statuses:
 *   ready     the customer can receive it, bulk publish does not hold the
 *             product, and its sheet is published with the PDF on disk
 *             (an alias: its own sheet; a resale item: its resale SDS);
 *   held      bulk publish cannot publish the product (the send waits);
 *   customer  the customer is inactive, has no regulatory email, or the
 *             shipment is before its "send from" date (the automatic send
 *             skips it; Send on the page still tries when there is an email);
 *   not_ready no sheet yet, product not found, or another reason.
 */
final class SendQueueCheck
{
    public const READY     = 'ready';
    public const HELD      = 'held';
    public const CUSTOMER  = 'customer';
    public const NOT_READY = 'not_ready';

    private static ?bool $columns = null;

    /** True once migration 071 has added the check columns (cached per process). */
    public static function available(Database $db): bool
    {
        if (self::$columns === null) {
            try {
                self::$columns = $db->fetch(
                    "SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_queue' AND COLUMN_NAME = 'check_status'"
                ) !== null;
            } catch (\Throwable $e) {
                self::$columns = false;
            }
        }
        return self::$columns;
    }

    /**
     * Check every pending row (one customer's when $customerId is given) and
     * store the result. A row whose item is marked No SDS required (owner,
     * 2026-12-17: a raw material's flag or the "No SDS required items" list,
     * NoSdsItems) is left out: dismissed as the SDSs Not Sent page does it,
     * not checked and not counted as checked ('not_required').
     *
     * @return array{checked:int, ready:int, held:int, customer:int, not_ready:int, not_required:int}
     */
    public static function checkAll(Database $db, ?int $customerId = null, ?NotSentExplainer $explainer = null): array
    {
        $out = ['checked' => 0, self::READY => 0, self::HELD => 0, self::CUSTOMER => 0, self::NOT_READY => 0, 'not_required' => 0];
        if (!self::available($db)) {
            return $out;
        }
        $rows = $db->fetchAll(
            "SELECT q.*, c.ship_to_name AS customer_name, c.regulatory_email, c.sds_languages,
                    c.is_active AS customer_is_active, c.sds_send_active_since AS customer_active_since
             FROM sds_send_queue q
             LEFT JOIN customers c ON c.id = q.customer_id
             WHERE q.status = 'pending'" . ($customerId !== null ? ' AND q.customer_id = ?' : '') . "
             ORDER BY q.shipment_date, q.id",
            $customerId !== null ? [$customerId] : []
        );
        $explainer ??= new NotSentExplainer($db);
        $blocked = null;
        $cache = [];
        $now = PublishClock::nowUtc();
        $noSds = NoSdsItems::bases($db);
        $marked = [];
        foreach ($rows as $row) {
            if ($noSds !== []) {
                $item = self::item($row);
                if (!array_key_exists($item, $marked)) {
                    $marked[$item] = NoSdsItems::isMarkedItem($db, $item, $noSds);
                }
                if ($marked[$item]) {
                    SDSAutoSendService::dismissQueueItemNoSds($db, (int) $row['id'], (string) ($row['reason'] ?? ''));
                    $out['not_required']++;
                    continue;
                }
            }
            // The customer part is per row (it names the customer); the rest
            // depends only on the item, its queue reason and the languages.
            $skip = NotSentExplainer::customerSkipReason($row);
            if ($skip !== null) {
                $r = ['status' => self::CUSTOMER, 'reasons' => [$skip]];
            } else {
                $key = implode("\n", [self::item($row), (string) ($row['reason'] ?? ''), strtolower((string) ($row['sds_languages'] ?? 'en'))]);
                try {
                    $cache[$key] ??= self::checkRow($db, $row, $explainer, $blocked);
                } catch (\Throwable $e) {
                    $cache[$key] = ['status' => self::NOT_READY, 'reasons' => ['The check failed: ' . $e->getMessage()]];
                }
                $r = $cache[$key];
            }
            $db->query(
                "UPDATE sds_send_queue SET check_status = ?, check_reasons = ?, checked_at = ? WHERE id = ? AND status = 'pending'",
                [$r['status'], json_encode(array_values($r['reasons']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now, (int) $row['id']]
            );
            $out['checked']++;
            $out[$r['status']]++;
        }
        return $out;
    }

    /**
     * One row (q.* plus customer_name, regulatory_email, sds_languages,
     * customer_is_active, customer_active_since).
     *
     * @param array<string,mixed>|null $blocked bulkHoldReasonFor() cache
     * @return array{status:string, reasons:list<string>}
     */
    public static function checkRow(Database $db, array $row, NotSentExplainer $explainer, ?array &$blocked): array
    {
        $skip = NotSentExplainer::customerSkipReason($row);
        if ($skip !== null) {
            return ['status' => self::CUSTOMER, 'reasons' => [$skip]];
        }
        $item = self::item($row);
        $fg = SDSAutoSendService::resolveSendTarget($db, $item);
        if ($fg === null) {
            return ['status' => self::NOT_READY, 'reasons' => $explainer->explainQueueRow($row)];
        }
        if (SDSAutoSendService::bulkHoldReasonFor($fg, $db, $blocked) !== null) {
            return ['status' => self::HELD, 'reasons' => $explainer->explainQueueRow($row)];
        }

        $langs = \SDS\Models\Customer::getLanguages($row);
        $langs = $langs !== [] ? array_values(array_unique(array_map('strtolower', $langs))) : ['en'];
        $have = self::publishedOnDisk($db, $fg, $item, array_values(array_unique(array_merge(['en'], $langs))));
        $sendable = array_intersect_key($have, array_flip($langs));
        $missing = array_values(array_diff($langs, array_keys($have)));
        $code = PackExtensions::strip($item);   // the code the sheet prints (pack extension list)
        $upper = static fn (array $l): string => implode(', ', array_map('strtoupper', $l));
        $isAlias = $db->fetch("SELECT id FROM aliases WHERE customer_code = ? LIMIT 1", [$item]) !== null;

        if ($isAlias) {
            // Send and the hourly retry publish an alias's sheet (and its
            // missing languages) on demand, from current data, through the
            // publish gates: ready when its product's own sheet is published
            // and no alias publish has failed.
            $failed = (bool) preg_match('/Alias SDS could not be published/', (string) ($row['reason'] ?? ''));
            $baseOk = isset($have['en']) || SDSAutoSendService::publishedBaseSheet($db, $fg, 'en') !== null;
            if (!$failed && ($sendable !== [] || $baseOk)) {
                $reasons = [$sendable !== []
                    ? 'Ready to send: ' . $code . ' v' . (int) reset($sendable)['version'] . ' (' . $upper(array_keys($sendable)) . ').'
                    : 'Ready to send: the ' . $code . ' sheet is published from ' . (string) $fg['product_code'] . ' when sent (' . $upper($langs) . ').'];
                if ($sendable !== [] && $missing !== []) {
                    $reasons[] = 'Not published yet in ' . $upper($missing) . ': the alias sheet is published in them when sent (if that fails, they are left out of the email).';
                }
                return ['status' => self::READY, 'reasons' => $reasons];
            }
            $reasons = $explainer->explainQueueRow($row);
            return ['status' => self::NOT_READY, 'reasons' => $reasons !== [] ? $reasons : ['The alias sheet is not published yet.']];
        }

        // A finished good or resale item: the English sheet is the send's
        // gate, and only the customer's languages are attached.
        if (!isset($have['en'])) {
            $reasons = $explainer->explainQueueRow($row);
            return ['status' => self::NOT_READY, 'reasons' => $reasons !== [] ? $reasons : ['No published English SDS with its PDF on the server yet.']];
        }
        if ($sendable === []) {
            return ['status' => self::NOT_READY, 'reasons' => ['No published SDS PDF in the customer\'s language(s) (' . $upper($langs) . ') yet; bulk publish completes missing languages on its next run.']];
        }
        $reasons = ['Ready to send: ' . $code . ' v' . (int) reset($sendable)['version'] . ' (' . $upper(array_keys($sendable)) . ').'];
        if ($missing !== []) {
            $reasons[] = 'Not published yet in ' . $upper($missing) . ': left out of the email; bulk publish completes them on its next run.';
        }
        return ['status' => self::READY, 'reasons' => $reasons];
    }

    /**
     * Newest published row per language with its PDF on disk: the alias's own
     * sheets for an alias item, else the finished good's or resale item's.
     *
     * @param list<string> $langs
     * @return array<string,array> lang => sds_versions row
     */
    public static function publishedOnDisk(Database $db, array $fg, string $item, array $langs): array
    {
        $alias = $db->fetch("SELECT id, customer_code, internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$item]);
        if ($alias !== null) {
            return AliasPublisher::onDisk(AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($alias, $db), $langs));
        }
        $base = \SDS\Core\App::basePath() . '/';
        $out = [];
        foreach ($langs as $lang) {
            $row = SDSAutoSendService::publishedBaseSheet($db, $fg, $lang);
            $path = $row !== null ? ltrim((string) ($row['pdf_path'] ?? ''), '/') : '';
            if ($path !== '' && is_file($base . $path)) {
                $out[$lang] = $row;
            }
        }
        return $out;
    }

    /** The item code a queue row ships (alias code when it has one). */
    public static function item(array $row): string
    {
        return (!empty($row['item_name']) && $row['item_name'] !== $row['item_code'])
            ? (string) $row['item_name'] : (string) ($row['item_code'] ?? '');
    }

    /**
     * Pure: the stored reasons of a checked row.
     *
     * @return list<string>
     */
    public static function reasonsOf(array $row): array
    {
        $r = json_decode((string) ($row['check_reasons'] ?? ''), true);
        return is_array($r) ? array_values(array_map('strval', $r)) : [];
    }
}
