<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Controllers\BulkPublishController;
use SDS\Core\Database;

/**
 * Staff notification emails (owner, 2026-12-14; migration 069).
 *
 * 1. SDS Not Sent (users.notify_sds_not_sent): sent by the hourly
 *    auto-send (SDSAutoSendService::processNewShipments) when a shipped
 *    item's SDS could not be sent automatically: product cannot be
 *    published, product not found, or the customer email failed. A table of
 *    the shipments with the specific reason (NotSentExplainer). Each pending
 *    queue row is emailed once, and again when its reason changes
 *    (sds_send_queue.notified_reason). Replaces the old "N shipment(s) need
 *    SDS attention" count email to users.is_regulatory.
 * 2. Daily, 2am America/Chicago (cron/daily-notifications.php):
 *    - users.notify_missing_info: raw materials in current formulas missing
 *      information (they stop a product from being published), products
 *      held by a component, resale items blocked, and, for users who can
 *      read CAS Determinations (as on the dashboard), pending CAS
 *      determinations, TSCA review items and STOT target organs needed;
 *      and SDSs due for the 2-year republish that bulk publish did not
 *      republish, with why (owner, 2026-12-15; ageSection()).
 *    - users.notify_sds_not_sent: every shipment still unsent.
 *    One email per user with the sections of their flags; none when every
 *    section is empty.
 */
final class NotificationService
{
    public const FLAG_NOT_SENT = 'notify_sds_not_sent';
    public const FLAG_MISSING  = 'notify_missing_info';
    public const FLAGS         = [self::FLAG_NOT_SENT, self::FLAG_MISSING];

    /** settings key: America/Chicago date (Y-m-d) of the last 2am email. */
    public const DAILY_KEY  = 'notifications.daily_last_sent';
    public const DAILY_TZ   = 'America/Chicago';
    /** Sent at the first hourly run at or after 2am, until 8am (catch-up after a blackout or outage). */
    public const DAILY_HOUR = 2;
    public const DAILY_UNTIL_HOUR = 8;

    /** Rows per table before "and N more". */
    public const MAX_ROWS = 300;

    private static ?bool $columns = null;

    /* ------------------------------------------------------------------
     *  Recipients
     * ----------------------------------------------------------------*/

    /** True once migration 069 has added the user flags and queue columns (cached per process). */
    public static function hasColumns(Database $db): bool
    {
        if (self::$columns === null) {
            try {
                $n = $db->fetch(
                    "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND ((TABLE_NAME = 'users' AND COLUMN_NAME IN ('notify_sds_not_sent', 'notify_missing_info'))
                         OR (TABLE_NAME = 'sds_send_queue' AND COLUMN_NAME IN ('notified_reason', 'notified_keys')))"
                );
                self::$columns = (int) ($n['n'] ?? 0) === 4;
            } catch (\Throwable $e) {
                self::$columns = false;
            }
        }
        return self::$columns;
    }

    /**
     * Active users with the flag ticked and an email address.
     *
     * @return list<array{id:int, email:string, name:string}>
     */
    public static function recipients(Database $db, string $flag): array
    {
        if (!in_array($flag, self::FLAGS, true) || !self::hasColumns($db)) {
            return [];
        }
        $out = [];
        foreach ($db->fetchAll(
            "SELECT id, email, display_name, username FROM users
             WHERE `{$flag}` = 1 AND is_active = 1 AND email IS NOT NULL AND email <> ''
             ORDER BY id"
        ) as $u) {
            $out[] = [
                'id'    => (int) $u['id'],
                'email' => trim((string) $u['email']),
                'name'  => (string) (($u['display_name'] ?? '') !== '' ? $u['display_name'] : $u['username']),
            ];
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     *  1. SDS Not Sent (hourly)
     * ----------------------------------------------------------------*/

    /** Pending queue rows with the customer columns the explainer reads. */
    private const QUEUE_SQL = "SELECT q.*, c.ship_to_name AS customer_name, c.regulatory_email,
                c.is_active AS customer_is_active, c.sds_send_active_since AS customer_active_since
         FROM sds_send_queue q
         LEFT JOIN customers c ON c.id = q.customer_id
         WHERE q.status = 'pending'";

    /**
     * Email the shipments whose SDS could not be sent automatically and that
     * have not been reported with their current reason: never emailed, the
     * queue reason changed, or the explanation names something it did not
     * name before (a new raw material, CAS, component or rule; a blocker
     * being fixed is not news). One email per recipient; the rows count as
     * reported when at least one was delivered, so a dead mailbox does not
     * repeat the email every hour. Best effort: the caller catches.
     *
     * @param list<string>|null $errors failed recipients are added here
     * @return int shipments reported
     */
    public static function notifyNotSent(Database $db, ?NotSentExplainer $explainer = null, ?array &$errors = null): int
    {
        if (!self::hasColumns($db) || !MailService::isConfigured()) {
            return 0;
        }
        $rows = self::notSentRows($db);
        if ($rows === []) {
            return 0;
        }

        $explainer ??= new NotSentExplainer($db);
        $items = self::explainRows($rows, $explainer);
        $due = [];
        foreach ($rows as $i => $r) {
            $keys = self::reasonKeys($items[$i]['reasons']);
            $stored = $r['notified_keys'] ?? null;
            $news = $r['notified_reason'] === null
                || (string) $r['notified_reason'] !== (string) ($r['reason'] ?? '')
                || ($stored !== null && array_diff($keys, explode(',', (string) $stored)) !== []);
            if ($news) {
                $due[] = ['row' => $r, 'item' => $items[$i], 'keys' => $keys];
            }
        }
        if ($due === []) {
            return 0;
        }

        $to = array_column(self::recipients($db, self::FLAG_NOT_SENT), 'email');
        if ($to !== []) {
            $list = array_column($due, 'item');
            $mail = self::buildNotSentEmail(array_slice($list, 0, self::MAX_ROWS), url('/sds-send-queue'), max(0, count($list) - self::MAX_ROWS));
            $delivered = 0;
            foreach ($to as $addr) {
                try {
                    MailService::send($addr, $mail['subject'], $mail['body']);
                    $delivered++;
                } catch (\Throwable $e) {
                    $errors[] = "SDS Not Sent email to {$addr}: " . $e->getMessage();
                }
            }
            if ($delivered === 0) {
                return 0;   // nobody got it: report again next run
            }
        }

        // Reported (or nobody to tell): remember what was reported.
        $now = PublishClock::nowUtc();
        foreach ($due as $d) {
            $db->query(
                "UPDATE sds_send_queue SET notified_reason = ?, notified_keys = ?, notified_at = ? WHERE id = ? AND status = 'pending'",
                [(string) ($d['row']['reason'] ?? ''), mb_substr(implode(',', $d['keys']), 0, 500), $now, (int) $d['row']['id']]
            );
        }
        return $to !== [] ? count($due) : 0;
    }

    /**
     * The pending rows notifyNotSent() looks at: not waiting, and not yet
     * reported with their current reason (or with news in their reasons).
     * Items marked No SDS required are left out (owner, 2026-12-17;
     * NoSdsItems::withoutMarked()), also a row queued before the mark that
     * is not cleared yet. Needs migration 069 (hasColumns()).
     *
     * @return list<array>
     */
    public static function notSentRows(Database $db): array
    {
        $rows = $db->fetchAll(self::QUEUE_SQL . "
               AND (q.reason IS NULL OR q.reason NOT LIKE 'Waiting:%')
               AND (q.notified_reason IS NULL OR q.notified_reason <> COALESCE(q.reason, '') OR q.notified_keys IS NOT NULL)
             ORDER BY q.shipment_date, q.id"
        );
        return NoSdsItems::withoutMarked($db, $rows);
    }

    /**
     * Pure: short keys of the reasons reported for a row (one per sentence;
     * an "and N more" overflow line is not a reason of its own).
     *
     * @param list<string> $reasons
     * @return list<string>
     */
    public static function reasonKeys(array $reasons): array
    {
        $keys = [];
        foreach ($reasons as $r) {
            $r = trim((string) $r);
            if ($r === '' || str_starts_with($r, 'and ')) {
                continue;
            }
            $keys[substr(sha1($r), 0, 10)] = true;
        }
        return array_keys($keys);
    }

    /**
     * Table items for queue rows (same order); one explanation per item,
     * reason and customer state.
     *
     * @return list<array{date:string, item:string, description:string, customer:string, reasons:list<string>, since:string}>
     */
    public static function explainRows(array $rows, NotSentExplainer $explainer): array
    {
        $cache = [];
        $out = [];
        foreach ($rows as $r) {
            $item = (!empty($r['item_name']) && $r['item_name'] !== $r['item_code']) ? (string) $r['item_name'] : (string) ($r['item_code'] ?? '');
            $key  = implode("\n", [$item, (string) ($r['reason'] ?? ''), (string) ($r['regulatory_email'] ?? ''),
                (string) ($r['customer_is_active'] ?? ''), (string) ($r['customer_active_since'] ?? ''), substr((string) ($r['shipment_date'] ?? ''), 0, 10)]);
            if (!isset($cache[$key])) {
                try {
                    $cache[$key] = $explainer->explainQueueRow($r);
                } catch (\Throwable $e) {
                    error_log('NotSentExplainer: ' . $e->getMessage());
                    $cache[$key] = [NotSentExplainer::currentReason((string) ($r['reason'] ?? ''))];
                }
            }
            $out[] = [
                'date'        => substr((string) ($r['shipment_date'] ?? ''), 0, 10),
                'item'        => $item,
                'description' => (string) ($r['item_description'] ?? ''),
                'customer'    => (string) (($r['customer_name'] ?? '') !== '' ? $r['customer_name'] : ($r['ship_to_name'] ?? $r['ship_to'] ?? '')),
                'reasons'     => $cache[$key],
                'since'       => self::chicagoDateOfUtc((string) ($r['created_at'] ?? '')),
            ];
        }
        return $out;
    }

    /** Pure: the America/Chicago date of a UTC 'Y-m-d H:i:s' (queue created_at is UTC), '' when blank. */
    public static function chicagoDateOfUtc(string $utc): string
    {
        if (trim($utc) === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone(self::DAILY_TZ))->format('Y-m-d');
        } catch (\Throwable $e) {
            return substr($utc, 0, 10);
        }
    }

    /**
     * Pure: the SDS Not Sent email.
     *
     * @param list<array{date:string, item:string, description:string, customer:string, reasons:list<string>}> $items
     * @return array{subject:string, body:string}
     */
    public static function buildNotSentEmail(array $items, string $queueUrl, int $more = 0): array
    {
        $n = count($items) + $more;
        $subject = 'SDS not sent: ' . $n . ($n === 1 ? ' shipment needs' : ' shipments need') . ' attention';
        $body = '<p>The SDS for ' . ($n === 1 ? 'this shipped item' : 'these shipped items') . ' could not be sent to the customer automatically. '
            . 'Each shipment is reported once, and again if its reason changes. Fix the cause and the hourly auto-send sends it; '
            . 'every unsent shipment is on the <a href="' . e($queueUrl) . '">SDSs Not Sent</a> page.</p>'
            . self::notSentTable($items, false);
        if ($more > 0) {
            $body .= '<p>... and ' . $more . ' more on the <a href="' . e($queueUrl) . '">SDSs Not Sent</a> page.</p>';
        }
        return ['subject' => $subject, 'body' => self::wrap($body)];
    }

    /** Pure: the shipments table (Shipped | Item | Customer | Why it was not sent [| Queued]). */
    public static function notSentTable(array $items, bool $withSince): string
    {
        $headers = ['Shipped', 'Item', 'Customer', 'Why the SDS was not sent'];
        if ($withSince) {
            $headers[] = 'Unsent since';
        }
        $rows = [];
        foreach ($items as $it) {
            $item = '<strong>' . e($it['item']) . '</strong>' . ($it['description'] !== '' ? '<br><span style="color:#666">' . e($it['description']) . '</span>' : '');
            $why  = count($it['reasons']) === 1
                ? e($it['reasons'][0])
                : '<ul style="margin:0;padding-left:18px">' . implode('', array_map(static fn (string $r): string => '<li>' . e($r) . '</li>', $it['reasons'])) . '</ul>';
            $row = [e(self::usDate($it['date'])), $item, e($it['customer']), $why];
            if ($withSince) {
                $row[] = e(self::usDate($it['since'] ?? ''));
            }
            $rows[] = $row;
        }
        return self::table($headers, $rows);
    }

    /* ------------------------------------------------------------------
     *  2. Daily 2am email
     * ----------------------------------------------------------------*/

    /**
     * Pure: the America/Chicago date the daily email is due for at $now, or
     * null. Due from the first run at or after 2am until 8am, once per date:
     * DST-safe (spring-forward has no 2am; that day it goes at 3am) and a run
     * skipped by a blackout window or an outage catches up.
     */
    public static function dailyDueDate(int $now, ?string $lastSent): ?string
    {
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::DAILY_TZ));
        $hour  = (int) $local->format('G');
        $date  = $local->format('Y-m-d');
        if ($hour < self::DAILY_HOUR || $hour >= self::DAILY_UNTIL_HOUR || $lastSent === $date) {
            return null;
        }
        return $date;
    }

    /** Today's America/Chicago date. */
    public static function chicagoDate(int $now): string
    {
        return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::DAILY_TZ))->format('Y-m-d');
    }

    public static function lastDailyDate(Database $db): ?string
    {
        $r = $db->fetch("SELECT `value` FROM settings WHERE `key` = ?", [self::DAILY_KEY]);
        return $r !== null && (string) $r['value'] !== '' ? (string) $r['value'] : null;
    }

    /** Claims the daily email for $date: true for exactly one caller (atomic UPDATE). */
    public static function claimDaily(Database $db, string $date): bool
    {
        $db->query("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, '')", [self::DAILY_KEY]);
        return $db->update('settings', ['value' => $date], '`key` = ? AND (`value` IS NULL OR `value` <> ?)', [self::DAILY_KEY, $date]) === 1;
    }

    /** settings key: "{date}|{user ids}" whose 2am send failed, retried hourly until 8am. */
    public const DAILY_RETRY_KEY = 'notifications.daily_retry';

    public static function setDailyRetry(Database $db, string $date, array $ids): void
    {
        $db->query(
            "INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            [self::DAILY_RETRY_KEY, $date . '|' . implode(',', array_map('intval', $ids))]
        );
    }

    /**
     * The users whose send failed for today's date, while the 2am-8am window
     * is open: [date, ids] or null.
     *
     * @return array{0:string, 1:list<int>}|null
     */
    public static function dailyRetry(Database $db, int $now): ?array
    {
        $r = $db->fetch("SELECT `value` FROM settings WHERE `key` = ?", [self::DAILY_RETRY_KEY]);
        $v = (string) ($r['value'] ?? '');
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})\|([\d,]+)$/', $v, $m)) {
            return null;
        }
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone(self::DAILY_TZ));
        $hour  = (int) $local->format('G');
        if ($m[1] !== $local->format('Y-m-d') || $hour < self::DAILY_HOUR || $hour >= self::DAILY_UNTIL_HOUR) {
            return null;
        }
        return [$m[1], array_values(array_map('intval', array_filter(explode(',', $m[2]), 'strlen')))];
    }

    /** Takes the retry list (atomic): true for exactly one caller. */
    public static function claimDailyRetry(Database $db, string $date, array $ids): bool
    {
        return $db->update('settings', ['value' => ''], '`key` = ? AND `value` = ?',
            [self::DAILY_RETRY_KEY, $date . '|' . implode(',', array_map('intval', $ids))]) === 1;
    }

    /** Gives a claim back (every send failed), so the next hourly run retries. */
    public static function releaseDaily(Database $db, string $date, ?string $previous): void
    {
        $db->update('settings', ['value' => (string) ($previous ?? '')], '`key` = ? AND `value` = ?', [self::DAILY_KEY, $date]);
    }

    /**
     * Build and send the daily email. Returns log lines.
     *
     * @param bool $dryRun build and print, send nothing, claim nothing
     * @param bool $force  send now whatever the time (claims today's date)
     * @return list<string>
     */
    public static function runDaily(Database $db, bool $dryRun = false, bool $force = false, ?int $now = null): array
    {
        $now ??= time();
        $log = [];
        if (!self::hasColumns($db)) {
            return ['Migration 069 has not been applied yet (users notification flags) — skipping.'];
        }
        if (!$dryRun && !MailService::isConfigured()) {
            return ['Mail is not configured (Admin > Settings) — skipping.'];
        }
        $previous = self::lastDailyDate($db);
        $date = $force ? self::chicagoDate($now) : self::dailyDueDate($now, $previous);
        // Sent today, but some users' sends failed: those users only, until 8am.
        $retryIds = null;
        if ($date === null) {
            $retry = $dryRun ? null : self::dailyRetry($db, $now);
            if ($retry === null) {
                return ['Not due (sent for ' . ($previous ?? 'no date yet') . '; it goes at 2am America/Chicago).'];
            }
            [$date, $retryIds] = $retry;
            if (!self::claimDailyRetry($db, $date, $retryIds)) {
                return ["The retry for {$date} was taken by another run."];
            }
            $log[] = 'Retrying the users whose send failed earlier: ' . implode(', ', $retryIds) . '.';
        }

        $users = [];
        foreach (self::FLAGS as $flag) {
            foreach (self::recipients($db, $flag) as $u) {
                if ($retryIds !== null && !in_array($u['id'], $retryIds, true)) {
                    continue;
                }
                $users[$u['id']] ??= $u + ['flags' => []];
                $users[$u['id']]['flags'][$flag] = true;
            }
        }
        if ($users === []) {
            if (!$dryRun && $retryIds === null) {
                self::claimDaily($db, $date);
            }
            return array_merge($log, ["No user has a notification flag ticked (Admin > Users) — nothing to send for {$date}."]);
        }
        if (!$dryRun && $retryIds === null && !self::claimDaily($db, $date) && !$force) {
            return ["Already sent for {$date} by another run."];
        }

        $wantMissing = $wantNotSent = false;
        foreach ($users as $u) {
            $wantMissing = $wantMissing || isset($u['flags'][self::FLAG_MISSING]);
            $wantNotSent = $wantNotSent || isset($u['flags'][self::FLAG_NOT_SENT]);
        }

        try {
            $x = new NotSentExplainer($db);
            $sections = self::dailySections($db, $x, $wantMissing, $wantNotSent);
        } catch (\Throwable $e) {
            if (!$dryRun) {
                $retryIds === null
                    ? self::releaseDaily($db, $date, $previous)
                    : self::setDailyRetry($db, $date, $retryIds);
            }
            throw $e;
        }

        $sent = $failed = $skipped = 0;
        $failedIds = [];
        foreach ($users as $u) {
            $mine = [];
            if (isset($u['flags'][self::FLAG_MISSING])) {
                $canCas = PermissionService::canRead($u['id'], 'cas_determinations');
                foreach (['rms', 'components', 'resale', 'age', 'needs', 'tsca', 'stot'] as $k) {
                    if (!isset($sections[$k]) || (!$canCas && in_array($k, ['needs', 'tsca', 'stot'], true))) {
                        continue;
                    }
                    $mine[] = $sections[$k];
                }
            }
            if (isset($u['flags'][self::FLAG_NOT_SENT]) && isset($sections['unsent'])) {
                $mine[] = $sections['unsent'];
            }
            $mine = array_values(array_filter($mine, static fn (array $s): bool => $s['count'] > 0));
            if ($mine === []) {
                $skipped++;
                $log[] = "{$u['email']}: nothing needs attention, no email.";
                continue;
            }
            $mail = self::buildDailyEmail($date, $mine);
            if ($dryRun) {
                $log[] = "--- {$u['email']}: {$mail['subject']}";
                $log[] = $mail['body'];
                continue;
            }
            try {
                MailService::send($u['email'], $mail['subject'], $mail['body']);
                $sent++;
                $log[] = "{$u['email']}: sent ({$mail['subject']}).";
            } catch (\Throwable $e) {
                $failed++;
                $failedIds[] = $u['id'];
                $log[] = "{$u['email']}: FAILED: " . $e->getMessage();
            }
        }
        if (!$dryRun && $failed > 0) {
            if ($sent === 0 && $retryIds === null) {
                self::releaseDaily($db, $date, $previous);
                $log[] = 'Every send failed; the next hourly run tries again (until 8am Central).';
            } else {
                self::setDailyRetry($db, $date, $failedIds);
                $log[] = 'The next hourly run retries the failed users (until 8am Central).';
            }
        }
        $log[] = "Daily notification for {$date}: {$sent} sent, {$failed} failed, {$skipped} with nothing to report" . ($dryRun ? ' (dry run: nothing sent)' : '') . '.';
        return $log;
    }

    /**
     * The daily sections, each built once and shared by every user.
     *
     * @return array<string,array{title:string, count:int, intro:string, html:string}>
     */
    public static function dailySections(Database $db, NotSentExplainer $x, bool $missing, bool $notSent): array
    {
        $s = [];
        if ($missing) {
            $rms = $x->missingInfoRawMaterials();
            $rows = [];
            foreach (array_slice($rms, 0, self::MAX_ROWS) as $r) {
                $products = array_slice($r['products'], 0, 8);
                $rows[] = [
                    '<a href="' . e(url('/raw-materials/' . $r['id'] . '/edit')) . '"><strong>' . e($r['code']) . '</strong></a>'
                        . ($r['name'] !== '' ? '<br><span style="color:#666">' . e($r['name']) . '</span>' : ''),
                    e($r['supplier']),
                    e(ucfirst($r['missing'])),
                    count($r['products']) . ': ' . e(implode(', ', $products)) . (count($r['products']) > 8 ? ', ...' : ''),
                ];
            }
            $s['rms'] = self::section(
                'Raw materials missing information',
                count($rms),
                'These raw materials are in current formulas and stop the products listed from being published (and their SDSs from being sent).',
                self::table(['Raw material', 'Supplier', 'What is missing', 'Products held'], $rows),
                count($rms) - count($rows),
                url('/bulk-publish')
            );

            $comp = $x->componentBlockedProducts();
            $rows = [];
            foreach (array_slice($comp, 0, self::MAX_ROWS) as $r) {
                $rows[] = ['<strong>' . e($r['code']) . '</strong>', e($r['reason'])];
            }
            $s['components'] = self::section(
                'Products held by a component',
                count($comp),
                'These products have no raw material missing information, but a finished-good component in their formula has no published SDS and cannot be published.',
                self::table(['Product', 'Why'], $rows),
                count($comp) - count($rows),
                url('/bulk-publish')
            );

            $resale = $x->blockedResaleItems();
            $rows = [];
            foreach (array_slice($resale, 0, self::MAX_ROWS) as $r) {
                $rows[] = ['<strong>' . e($r['code']) . '</strong>', e($r['reason'])];
            }
            $s['resale'] = self::section(
                'Resale items that cannot be published',
                count($resale),
                'Raw materials sold as-is (their own or an alias SDS) that bulk publish does not publish.',
                self::table(['Resale item', 'Why'], $rows),
                count($resale) - count($rows),
                url('/bulk-publish')
            );

            // 2-year republish (owner, 2026-12-15): over the age, shipped, and
            // not republished. Never stops the rest of the email.
            try {
                $s['age'] = self::ageSection(
                    BulkPublishController::currentAgeReport($db),
                    BulkPublishController::maxSheetAgeMonths($db),
                    url('/bulk-publish')
                );
            } catch (\Throwable $e) {
                error_log('NotificationService: 2-year republish section: ' . $e->getMessage());
            }

            $needs = ReviewCounts::needsDeterminationRows($db);
            $tsca  = TSCAService::reviewCandidates(BulkPublishController::rawMaterialsOnClearedSheets($db, $x->reviewed(), $x->plan()));
            $stotAll = StotTargetOrgans::adminRows($db);
            $stot  = array_values(array_filter($stotAll, [StotTargetOrgans::class, 'needsOrgans']));
            // The dashboard tiles show the same numbers until they next refresh.
            ReviewCounts::store(ReviewCounts::fromLists($needs, $tsca, $stotAll));

            $rows = [];
            foreach (array_slice($needs, 0, self::MAX_ROWS) as $r) {
                $rows[] = [
                    '<a href="' . e(url('/determinations/create?cas=' . rawurlencode((string) $r['cas_number']))) . '">' . e((string) $r['cas_number']) . '</a>',
                    e((string) ($r['chemical_name'] ?? '')),
                    e((string) ($r['raw_material_codes'] ?? '')),
                    !empty($r['in_formula']) ? 'Yes' : 'No',
                    !empty($r['has_federal_data']) ? 'Available' : '<strong>None</strong>',
                ];
            }
            $s['needs'] = self::section(
                'CAS determinations pending',
                count($needs),
                'CAS numbers in raw materials with no active CAS determination (the "CAS determinations pending" count on the dashboard). One with no federal data at or above the threshold stops its products from being published.',
                self::table(['CAS', 'Chemical', 'Raw materials', 'In a formula', 'Federal data'], $rows),
                count($needs) - count($rows),
                url('/determinations')
            );

            $rows = [];
            foreach (array_slice($tsca, 0, self::MAX_ROWS) as $r) {
                $rows[] = [
                    e((string) $r['cas_number']),
                    e((string) ($r['chemical_name'] ?? '')),
                    e((string) ($r['raw_material_codes'] ?? '')),
                    !empty($r['invalid']) ? 'Not a valid CAS number: correct it on the raw material.' : 'Not on the TSCA inventory and no status set.',
                ];
            }
            $s['tsca'] = self::section(
                'TSCA items needing review',
                count($tsca),
                'Their products print "TSCA inventory status has not been verified for all components" until a status is set.',
                self::table(['CAS', 'Chemical', 'Raw materials', 'Note'], $rows),
                count($tsca) - count($rows),
                url('/determinations?tab=tsca')
            );

            $rows = [];
            foreach (array_slice($stot, 0, self::MAX_ROWS) as $r) {
                $need = [];
                foreach (['se' => 'single exposure (H370/H371)', 're' => 'repeated exposure (H372/H373)'] as $k => $label) {
                    if (!empty($r['has_' . $k]) && StotTargetOrgans::parseOrgans($r['stot_' . $k . '_organs'] ?? null) === [] && empty($r['stot_' . $k . '_not_specified'])) {
                        $need[] = $label;
                    }
                }
                $rows[] = [e((string) $r['cas_number']), e((string) ($r['chemical_name'] ?? '')), e(implode('; ', $need)), (string) (int) ($r['rm_count'] ?? 0)];
            }
            $s['stot'] = self::section(
                'STOT target organs needing review',
                count($stot),
                'Substances classified for specific target organ toxicity with no target organs entered; their sheets print the generic "Causes damage to organs".',
                self::table(['CAS', 'Chemical', 'Organs needed for', 'Raw materials'], $rows),
                count($stot) - count($rows),
                url('/determinations?tab=stot')
            );
        }

        if ($notSent) {
            // Owner, 2026-12-17: items marked No SDS required are left out.
            $all = NoSdsItems::withoutMarked($db, $db->fetchAll(self::QUEUE_SQL . " ORDER BY q.shipment_date, q.id"));
            $items = self::explainRows(array_slice($all, 0, self::MAX_ROWS), $x);
            $s['unsent'] = self::section(
                'Shipments whose SDS has still not been sent',
                count($all),
                'Every shipment on the SDSs Not Sent page, with why it has not gone out.',
                self::notSentTable($items, true),
                count($all) - count($items),
                url('/sds-send-queue')
            );
        }
        return $s;
    }

    /** ageSection(): a product the send path does not hold (failed, phone waiting, some blocked): its current sheet is emailed. */
    public const AGE_CUSTOMERS_CURRENT = 'Still sent the current SDS.';
    /** ageSection(): a blocked product whose sends SDSAutoSendService::bulkHoldReasonFor() holds ('sends_held'). */
    public const AGE_CUSTOMERS_HELD = 'Not sent: its SDS emails are held in SDSs Not Sent until it can be published.';
    /** ageSection(): a frozen private label document (private label SDSs are never emailed). */
    public const AGE_CUSTOMERS_PL = 'Not emailed: private label documents are never sent by email.';

    /**
     * Pure: the daily section of SDSs due for the 2-year republish that bulk
     * publish does not republish (BulkPublishController::ageReport()):
     * blocked, failed in the last 24 hours (tried again 24 hours after the
     * failure: "next try after"), frozen
     * private-label documents, and due ones a blank company emergency phone
     * holds. Count 0 (left out) when the republish is off or nothing waits.
     *
     * What customers get differs by row (2026-12-17), so each row says it in
     * its own column: failed or waiting for the phone = the current SDS is
     * still sent; blocked = held in SDSs Not Sent when the send path holds it
     * ('sends_held': SDSAutoSendService::bulkHoldReasonFor() holds a raw
     * material not reviewed, a resale item without its composition, and a
     * component that cannot be published only on a product that is out of
     * date anyway), else the current SDS is still sent; frozen private label
     * = never emailed.
     *
     * @return array{title:string, count:int, intro:string, html:string}
     */
    public static function ageSection(array $report, int $months, string $link): array
    {
        $period = BulkPublishController::agePeriodLabel($months);
        $types  = ['fg' => 'Finished good', 'resale' => 'Resale', 'pl' => 'Private label'];
        $all    = [];
        if (!empty($report['on'])) {
            // 'pl' rows other than frozen (migration 077): private label documents made from a raw
            // material. A blank company phone does not hold them, and they are never emailed.
            if ((int) ($report['phone_waiting'] ?? 0) > 0) {
                foreach ($report['due'] ?? [] as $r) {
                    if (($r['type'] ?? '') === 'pl') {
                        continue;
                    }
                    $all[] = $r + ['why' => 'Waiting: the company emergency phone is blank (Admin Settings).', 'customers' => self::AGE_CUSTOMERS_CURRENT];
                }
            }
            foreach ($report['blocked'] ?? [] as $r) {
                $all[] = $r + ['why' => (string) $r['reason'], 'customers' => ($r['type'] ?? '') === 'pl' ? self::AGE_CUSTOMERS_PL
                    : (empty($r['sends_held']) ? self::AGE_CUSTOMERS_CURRENT : self::AGE_CUSTOMERS_HELD)];
            }
            foreach ($report['retry'] ?? [] as $r) {
                $failedTs = PublishClock::parseUtc((string) ($r['failed_at'] ?? ''));
                $all[] = $r + ['why' => $failedTs === null
                    ? 'Failed; tried again ' . BulkPublishController::AGE_RETRY_HOURS . ' hours after the failure: ' . $r['reason']
                    : 'Failed ' . date('m/d/Y H:i', $failedTs) . '; next try after '
                        . date('m/d/Y H:i', $failedTs + BulkPublishController::AGE_RETRY_HOURS * 3600) . ': ' . $r['reason'],
                    'customers' => ($r['type'] ?? '') === 'pl' ? self::AGE_CUSTOMERS_PL : self::AGE_CUSTOMERS_CURRENT];
            }
            foreach ($report['frozen'] ?? [] as $r) {
                $all[] = $r + ['why' => (string) $r['reason'], 'customers' => self::AGE_CUSTOMERS_PL];
            }
        }
        $rows = [];
        foreach (array_slice($all, 0, self::MAX_ROWS) as $r) {
            $rows[] = [
                '<strong>' . e((string) $r['code']) . '</strong>',
                e($types[$r['type']] ?? (string) $r['type']),
                e(PublishClock::display((string) ($r['first_published_at'] ?? ''), 'm/d/Y')) . ' (v' . (int) ($r['version'] ?? 0) . ')',
                e((string) $r['why']),
                e((string) $r['customers']),
            ];
        }
        return self::section(
            'SDSs over ' . $period . ' old not republished',
            count($all),
            'Products shipped in the last ' . BulkPublishController::AGE_SHIPPED_YEARS . ' years whose current SDS was first published '
                . $period . ' ago or more, which bulk publish did not republish. The Customers column says what a shipment of it gets meanwhile.',
            self::table(['Item', 'Type', 'First published', 'Why', 'Customers'], $rows),
            count($all) - count($rows),
            $link
        );
    }

    /**
     * Pure: the daily email from its sections.
     *
     * @param list<array{title:string, count:int, intro:string, html:string}> $sections
     * @return array{subject:string, body:string}
     */
    public static function buildDailyEmail(string $date, array $sections): array
    {
        $total = array_sum(array_column($sections, 'count'));
        $subject = 'SDS daily notification ' . self::usDate($date) . ': ' . $total . ($total === 1 ? ' item needs' : ' items need') . ' attention';
        $toc = [];
        foreach ($sections as $sec) {
            $toc[] = '<li>' . e($sec['title']) . ': <strong>' . $sec['count'] . '</strong></li>';
        }
        $body = '<p>Daily SDS notification for ' . e(self::usDate($date)) . '.</p><ul>' . implode('', $toc) . '</ul>';
        foreach ($sections as $sec) {
            $body .= '<h3 style="margin:22px 0 6px">' . e($sec['title']) . ' (' . $sec['count'] . ')</h3>'
                . '<p style="margin:0 0 8px">' . e($sec['intro']) . '</p>' . $sec['html'];
        }
        return ['subject' => $subject, 'body' => self::wrap($body)];
    }

    /* ------------------------------------------------------------------
     *  HTML helpers (pure)
     * ----------------------------------------------------------------*/

    /**
     * @return array{title:string, count:int, intro:string, html:string}
     */
    public static function section(string $title, int $count, string $intro, string $table, int $more, string $link): array
    {
        $html = $count > 0 ? $table : '';
        $html .= $more > 0
            ? '<p>... and ' . $more . ' more: <a href="' . e($link) . '">' . e($link) . '</a></p>'
            : ($count > 0 ? '<p style="font-size:12px"><a href="' . e($link) . '">' . e($link) . '</a></p>' : '');
        return ['title' => $title, 'count' => $count, 'intro' => $intro, 'html' => $html];
    }

    /**
     * Pure: an HTML table with inline styles (email clients drop <style>).
     * Cells are already-escaped HTML.
     *
     * @param list<string> $headers
     * @param list<list<string>> $rows
     */
    public static function table(array $headers, array $rows): string
    {
        $cell = 'border:1px solid #ccc;padding:4px 8px;vertical-align:top;text-align:left';
        $html = '<table style="border-collapse:collapse;font-size:13px" cellpadding="0" cellspacing="0"><tr>';
        foreach ($headers as $h) {
            $html .= '<th style="' . $cell . ';background:#f0f0f0">' . e($h) . '</th>';
        }
        $html .= '</tr>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $c) {
                $html .= '<td style="' . $cell . '">' . $c . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</table>';
    }

    /** Pure: Y-m-d as m/d/Y ('' stays ''). */
    public static function usDate(string $ymd): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) ? "{$m[2]}/{$m[3]}/{$m[1]}" : $ymd;
    }

    private static function wrap(string $body): string
    {
        return '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#222">' . $body
            . '<p style="color:#666;font-size:12px;margin-top:24px">SDS System. You receive this because a notification is ticked on your user (Admin &gt; Users).</p></div>';
    }
}
