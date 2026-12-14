<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * Latest bulk publish failure per sheet code and language (migration 069,
 * owner 2026-12-14), so the SDS Not Sent email can say why a product that
 * bulk publish may publish still has no published SDS (Section 14 "Not
 * determined", missing hazard data, a PDF error, ...). The worker's errors
 * otherwise live only in progress files that are deleted when the job ends.
 *
 * Worker error strings: "{code} [{lang}]: {message}" (scripts/publish-worker.php),
 * private label "{code} [en,es,fr,de]: {message}".
 */
final class PublishFailureLog
{
    private static ?bool $tableExists = null;

    /**
     * Pure: split one worker error string.
     *
     * @return array{code:string, language:string, message:string}|null
     */
    public static function parse(string $error): ?array
    {
        if (!preg_match('/^(.+?) \[([a-z]{2}(?:,[a-z]{2})*)\]: (.+)$/s', trim($error), $m)) {
            return null;
        }
        return ['code' => trim($m[1]), 'language' => $m[2], 'message' => trim($m[3])];
    }

    /**
     * Store the job's errors (best effort: never breaks a publish run).
     *
     * @param list<string> $errors worker error strings
     * @return int rows written
     */
    public static function record(Database $db, array $errors, ?int $jobId = null): int
    {
        if ($errors === [] || !self::available($db)) {
            return 0;
        }
        $now = PublishClock::nowUtc();
        $written = 0;
        foreach ($errors as $error) {
            $p = self::parse((string) $error);
            if ($p === null) {
                continue;
            }
            try {
                $db->query(
                    "INSERT INTO sds_publish_failures (item_code, language, message, job_id, failed_at)
                     VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE message = VALUES(message), job_id = VALUES(job_id), failed_at = VALUES(failed_at)",
                    [mb_substr($p['code'], 0, 100), mb_substr($p['language'], 0, 20), mb_substr($p['message'], 0, 4000), $jobId, $now]
                );
                $written++;
            } catch (\Throwable $e) {
                error_log('PublishFailureLog: ' . $e->getMessage());
            }
        }
        return $written;
    }

    /**
     * Failures for a sheet code newer than $since (UTC 'Y-m-d H:i:s'; null =
     * any), newest first, one per distinct message.
     *
     * @return list<array{language:string, message:string, failed_at:string}>
     */
    public static function forCode(Database $db, string $code, ?string $since): array
    {
        if (!self::available($db)) {
            return [];
        }
        $rows = $db->fetchAll(
            "SELECT language, message, failed_at FROM sds_publish_failures
             WHERE item_code = ?" . ($since !== null ? ' AND failed_at > ?' : '') . "
             ORDER BY failed_at DESC",
            $since !== null ? [$code, $since] : [$code]
        );
        $out = [];
        $seen = [];
        foreach ($rows as $r) {
            $key = (string) $r['message'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['language' => (string) $r['language'], 'message' => (string) $r['message'], 'failed_at' => (string) $r['failed_at']];
        }
        return $out;
    }

    /** True once migration 069 has created the table (cached per process). */
    public static function available(Database $db): bool
    {
        if (self::$tableExists === null) {
            try {
                self::$tableExists = $db->fetch(
                    "SELECT 1 AS x FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_publish_failures'"
                ) !== null;
            } catch (\Throwable $e) {
                self::$tableExists = false;
            }
        }
        return self::$tableExists;
    }
}
