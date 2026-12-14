#!/usr/bin/env php
<?php
/**
 * SDS notification emails (owner, 2026-12-14; migration 069) — DB-free.
 *
 *   a. PublishFailureLog::parse() splits the bulk publish worker's error lines.
 *   b. NotSentExplainer: the missing-hazard-data gate message gives its CAS
 *      numbers (so the email can name the raw materials holding them); queue
 *      reasons are read without their "Was:" part.
 *   c. The 2am America/Chicago schedule: once per Chicago date, DST-safe,
 *      catch-up until 8am, no send outside that window (first deploy).
 *   d. Email building: subjects, escaping, tables.
 *   e. Wiring (source checks): migration 069, the hourly hook replacing the
 *      old count email, failure recording, the order email reporting items
 *      with no PDF, the retry, the user flags, cron install.
 *
 * Run: php tests/Services/NotificationsTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\NotificationService as N;
use SDS\Services\NotSentExplainer as X;
use SDS\Services\PublishFailureLog as F;

$failures = 0;
$checks   = 0;
function check(bool $ok, string $label, $actual = null): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}

$src = static fn (string $rel): string => (string) file_get_contents($basePath . '/' . $rel);
$fnBody = static function (string $code, string $sig): string {
    $at = strpos($code, $sig);
    if ($at === false) {
        return '';
    }
    $next = preg_match('/\n    (?:public|private|protected)(?: static)? function /', $code, $m, PREG_OFFSET_CAPTURE, $at + strlen($sig))
        ? $m[0][1] : strlen($code);
    return substr($code, $at, $next - $at);
};

echo "a. Bulk publish failure lines\n";
$p = F::parse('R1055 [es]: Publishing blocked: the Section 14 transport classification for R1055 (ES sheet) is "Not determined": ...');
check($p !== null && $p['code'] === 'R1055' && $p['language'] === 'es' && str_starts_with($p['message'], 'Publishing blocked: the Section 14'), 'product, language and message', $p);
$p = F::parse('ACME-PL1 [en,es,fr,de]: Private label publish failed');
check($p !== null && $p['code'] === 'ACME-PL1' && $p['language'] === 'en,es,fr,de', 'private label: every language in one line', $p);
$p = F::parse("Y 1011 [en]: line one\nline two");
check($p !== null && $p['code'] === 'Y 1011' && $p['message'] === "line one\nline two", 'a code with a space; a multi-line message is kept whole', $p);
check(F::parse('Worker crashed') === null && F::parse('R1 [english]: x') === null, 'other text is not a failure line');

echo "\nb. Explainer helpers\n";
$gate = 'Publishing blocked: missing federal hazard data for CAS numbers at or above 1% threshold: 123-45-6 (2.5%), 7732-18-5 (1%). Create a Competent Person Determination for these CAS numbers or disable the threshold in Admin Settings.';
$cas = X::parseMissingHazardCas($gate);
check($cas === ['123-45-6' => '2.5', '7732-18-5' => '1'], 'missing hazard data: each CAS with its share of the product', $cas);
check(X::parseMissingHazardCas('Alias R1: ' . $gate) === $cas, '... also inside an alias publish error');
check(X::parseMissingHazardCas('Publishing blocked: the Section 14 transport classification ...') === [], 'another gate: no CAS');
check(X::stripBlockedPrefix('Publishing blocked: the company emergency phone number is blank.') === 'the company emergency phone number is blank.', 'gate messages lose "Publishing blocked:"');
$r = 'Held: bulk publish cannot publish R1 (a raw material ...). Was: Alias SDS could not be published — Publishing blocked: x';
check(X::currentReason($r) === 'Held: bulk publish cannot publish R1 (a raw material ...).' && X::wasPart($r) === 'Alias SDS could not be published — Publishing blocked: x', 'a held row: current reason and the reason it was queued for');
check(X::currentReason('Email send failed — x') === 'Email send failed — x' && X::wasPart('Email send failed — x') === null, 'a plain reason has no "Was:" part');

$cut = substr('Publishing blocked: missing federal hazard data for CAS numbers at or above 1% threshold: ' . implode(', ', array_map(static fn (int $i): string => sprintf('%03d-00-%d (2.5%%)', $i, $i % 10), range(1, 25))) . '. Create a Competent Person Determination for these CAS numbers or disable the threshold in Admin Settings.', 0, 499) . '…';
$cutCas = X::parseMissingHazardCas($cut);
check(count($cutCas) >= 14 && count($cutCas) < 25 && !in_array('', $cutCas, true), 'a reason cut to 500 characters still gives its complete CAS entries (the cut one is dropped)', count($cutCas));
check(X::customerSkipReason(['customer_name' => 'ACME', 'customer_is_active' => 0, 'regulatory_email' => 'a@b', 'customer_active_since' => '2026-01-01', 'shipment_date' => '2026-12-01']) === 'ACME is inactive, so the hourly retry skips this shipment. Fix it under Customers, or dismiss the row on the SDSs Not Sent page.', 'an inactive customer: the retry skips the row, said plainly');
check(str_starts_with((string) X::customerSkipReason(['customer_name' => 'ACME', 'customer_is_active' => 1, 'regulatory_email' => '', 'customer_active_since' => '2026-01-01']), 'ACME has no regulatory email'), '... no regulatory email');
check(str_starts_with((string) X::customerSkipReason(['customer_name' => 'ACME', 'customer_is_active' => 1, 'regulatory_email' => 'a@b', 'customer_active_since' => '2026-12-05', 'shipment_date' => '2026-12-01 00:00:00']), 'ACME gets SDSs automatically only for shipments from 12/05/2026'), '... a shipment before the send-from date');
check(X::customerSkipReason(['customer_name' => 'ACME', 'customer_is_active' => 1, 'regulatory_email' => 'a@b', 'customer_active_since' => '2026-01-01', 'shipment_date' => '2026-12-01']) === null && X::customerSkipReason(['item_code' => 'R1']) === null, 'a customer the retry reads (or no customer columns): no skip');
$k = N::reasonKeys(['RM1 is missing information.', 'RM2 is missing information.', 'and 3 more raw material(s) missing information (SDS Review lists them all).']);
check(count($k) === 2 && N::reasonKeys(['RM2 is missing information.']) === [$k[1]], 'reason keys: one per reason, the overflow line is not one; a fixed blocker leaves a subset (not news)');
check(N::chicagoDateOfUtc('2026-12-11 03:30:00') === '2026-12-10' && N::chicagoDateOfUtc('') === '', 'queued date: the UTC created_at shown as the Chicago date');

echo "\nc. 2am America/Chicago, once per date\n";
$tz = new DateTimeZone('America/Chicago');
$sends = [];
$last  = '2026-10-29';
for ($t = gmmktime(0, 15, 0, 10, 30, 2026); $t <= gmmktime(23, 15, 0, 3, 20, 2027); $t += 3600) {
    $due = N::dailyDueDate($t, $last);
    if ($due !== null) {
        $sends[] = (new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('Y-m-d H:i');
        $last = $due;
    }
}
$dates = array_map(static fn (string $s): string => substr($s, 0, 10), $sends);
$days  = (int) ((gmmktime(0, 0, 0, 3, 20, 2027) - gmmktime(0, 0, 0, 10, 30, 2026)) / 86400) + 1;
check(count($sends) === $days && count(array_unique($dates)) === $days, "hourly runs (:15 UTC) from 10/30/2026 to 3/20/2027: one email per Chicago date ({$days})", count($sends));
$hours = array_count_values(array_map(static fn (string $s): string => substr($s, 11, 2), $sends));
check(($hours['02'] ?? 0) === $days - 1 && ($hours['03'] ?? 0) === 1, 'at 2am every day; 3am on the spring-forward day (no 2am that day)', $hours);
check(in_array('2027-03-14 03:15', $sends, true) && in_array('2026-11-01 02:15', $sends, true), 'DST days: 3/14/2027 at 3:15 CDT, 11/1/2026 once at 2:15', array_values(array_filter($sends, static fn (string $s): bool => str_starts_with($s, '2027-03-14') || str_starts_with($s, '2026-11-01'))));
$at = static fn (string $local): int => (new DateTimeImmutable($local, $tz))->getTimestamp();
check(N::dailyDueDate($at('2026-12-15 01:59'), null) === null, 'before 2am: not due');
check(N::dailyDueDate($at('2026-12-15 02:00'), null) === '2026-12-15', 'at 2am with nothing sent yet: due for that date');
check(N::dailyDueDate($at('2026-12-15 07:59'), '2026-12-14') === '2026-12-15', 'a missed 2am (blackout, outage) is caught up until 8am');
check(N::dailyDueDate($at('2026-12-15 08:00'), '2026-12-14') === null, 'from 8am it waits for the next day (a first deploy in the afternoon sends nothing)');
check(N::dailyDueDate($at('2026-12-15 03:00'), '2026-12-15') === null, 'already sent that date: not again');
check(N::chicagoDate(gmmktime(5, 0, 0, 12, 15, 2026)) === '2026-12-14', 'Chicago date, not the server or UTC date (05:00 UTC = 11pm the day before)');

echo "\nd. Emails\n";
$items = [
    ['date' => '2026-12-14', 'item' => 'R1055-84', 'description' => 'Black <ink>', 'customer' => 'Acme & Sons', 'reasons' => ['RM1234 (Resin) is missing information: no one has reviewed it.']],
    ['date' => '2026-12-13', 'item' => 'R2000', 'description' => '', 'customer' => 'Beta', 'reasons' => ['A CAS determination is pending for CAS# 123-45-6 (2.5% of the product), which is contained in RM9.', 'Component X has no published SDS.']],
];
$m = N::buildNotSentEmail($items, 'https://sds.example/sds-send-queue');
check($m['subject'] === 'SDS not sent: 2 shipments need attention', 'subject counts the shipments', $m['subject']);
check(str_contains($m['body'], 'Black &lt;ink&gt;') && str_contains($m['body'], 'Acme &amp; Sons') && !str_contains($m['body'], '<ink>'), 'item, description and customer are escaped');
check(str_contains($m['body'], '<th style="border:1px solid #ccc;padding:4px 8px;vertical-align:top;text-align:left;background:#f0f0f0">Why the SDS was not sent</th>'), 'a table with a "Why" column (inline styles for email clients)');
check(str_contains($m['body'], '12/14/2026') && str_contains($m['body'], '<li>A CAS determination is pending for CAS# 123-45-6 (2.5% of the product), which is contained in RM9.</li>'), 'US dates; several reasons as a list');
check(str_contains($m['body'], 'href="https://sds.example/sds-send-queue"'), 'links to the SDS Send Queue');
$m1 = N::buildNotSentEmail([$items[0]], 'u', 4);
check($m1['subject'] === 'SDS not sent: 5 shipments need attention' && str_contains($m1['body'], '... and 4 more'), 'rows past the table limit are counted and pointed to the queue');
$one = N::buildNotSentEmail([$items[0]], 'u');
check($one['subject'] === 'SDS not sent: 1 shipment needs attention', 'one shipment', $one['subject']);
$sec = N::section('CAS determinations pending', 2, 'intro', N::table(['CAS'], [['1'], ['2']]), 0, 'https://x/determinations');
$d = N::buildDailyEmail('2026-12-15', [$sec, N::section('TSCA items needing review', 1, 'i', N::table(['CAS'], [['3']]), 0, 'https://x/t')]);
check($d['subject'] === 'SDS daily notification 12/15/2026: 3 items need attention', 'daily subject: date and total', $d['subject']);
check(str_contains($d['body'], '<li>CAS determinations pending: <strong>2</strong></li>') && str_contains($d['body'], 'TSCA items needing review (1)</h3>'), 'daily email: a summary list, then one section per list');
check(N::section('x', 0, 'i', '<table></table>', 0, 'l')['html'] === '', 'an empty section has no table');
check(N::usDate('2026-01-05 10:00:00') === '01/05/2026' && N::usDate('') === '', 'dates as m/d/Y');

echo "\ne. Wiring\n";
$mig = $src('migrations/069_notifications.sql');
check(str_contains($mig, 'ADD COLUMN `notify_sds_not_sent` TINYINT(1) NOT NULL DEFAULT 0') && str_contains($mig, 'ADD COLUMN `notify_missing_info` TINYINT(1) NOT NULL DEFAULT 0'), '069: the two user flags');
check(str_contains($mig, "'UPDATE `users` SET `notify_sds_not_sent` = 1 WHERE `is_regulatory` = 1'") && str_contains($mig, 'IF(@had = 0 AND @reg = 1'), '069: users of the old hidden regulatory flag get SDS Not Sent, once (when the column is new)');
check(str_contains($mig, "ADD COLUMN `notified_reason` VARCHAR(500) NULL") && str_contains($mig, "SET `notified_reason` = `reason`, `notified_at` = UTC_TIMESTAMP() WHERE `status` = ''pending''"), '069: the queue remembers the reason emailed; the backlog counts as emailed (no flood on deploy)');
check(str_contains($mig, 'CREATE TABLE IF NOT EXISTS `sds_publish_failures`') && str_contains($mig, 'UNIQUE KEY `uq_spf_code_lang` (`item_code`, `language`)'), '069: one failure row per sheet code and language');
check(str_contains($mig, "('069_notifications')") && strlen('069_notifications') <= 50, '069 records itself');

$auto = $src('src/Services/SDSAutoSendService.php');
$pns  = $fnBody($auto, 'public function processNewShipments(');
check(str_contains($pns, "\$results['notified'] = NotificationService::notifyNotSent(\$this->db, \$explainer, \$results['errors']);") && str_contains($pns, '} elseif ($results[\'queued\'] > 0) {'), 'hourly: the SDS Not Sent email replaces the count email (kept only until 069 runs)');
check(strpos($pns, 'NotificationService::notifyNotSent') > strpos($pns, '$this->retryPendingQueue($results);'), '... after the retry, so it reports what is still unsent');
$soe = $fnBody($auto, 'private function sendOrderEmail(');
check(str_contains($soe, 'private function sendOrderEmail(array $customer, array $items, ?string $shipmentDate): array') && str_contains($soe, "if (!\$itemAttached) {") && str_contains($soe, 'return $unsent; // Nothing to send for this order'), 'the order email returns items that got no PDF instead of dropping them');
check(str_contains($soe, "if (isset(\$unsent[(string) \$orderItem['item_identifier']])) {\n                continue;"), '... and does not log them as sent');
$helper = $fnBody($auto, 'private function sendOrderAndQueueFailures(');
check(str_contains($helper, "\$queue(\$orderItem, 'Email send failed — ' . \$e->getMessage());") && str_contains($helper, "\$row = \$orderItem['row'] ?? ["), 'Phase A and catch-up queue failed items with their shipment line');
check(substr_count($auto, '$this->sendOrderAndQueueFailures(') === 2, 'both Phase A and catch-up use it');
$retry = $fnBody($auto, 'private function retryPendingQueue(');
check(str_contains($retry, "\$reason = self::clampReason('Email send failed — ' . \$e->getMessage());") && str_contains($retry, "\$orders[\$orderKey]['ids_by_item'][\$strippedName][] = (int) \$item['id'];"), 'retry: a failed email becomes the row reason; only items that went out are marked sent');
check(str_contains($retry, "AND (reason IS NULL OR reason NOT LIKE 'Email send failed%')"), '... keeping the first error (server replies carry per-attempt IDs)');
check(str_contains($retry, '$now = self::clampReason($this->sdsUnavailableReason());') && str_contains($retry, "if (!\$this->aliasNotRequired && \$now !== (string) (\$item['reason'] ?? '')) {"), 'retry: a row still without a sheet shows today\'s reason (alias gate changed, item resolves since)');
check(str_contains($retry, 'ORDER BY q.shipment_date, q.id'), 'retry: a fixed order (the earliest row of an item sends)');
check(str_contains($soe, "'SDS not published — ' . \$code") && str_contains($soe, "'SDS PDF missing — no published PDF file was found on the server for ' . \$code"), 'no sheet in the customer\'s language and a file missing on disk are told apart');
check(str_contains($auto, 'public static function resolveProductCode(Database $db, string $code): ?string'), 'the explainer resolves items as auto-send does');

$bp = $src('cron/bulk-publish.php');
$cleanups = preg_match_all('/\n(.*)\n\s*foreach \(array_merge\(\$batchFiles, \$progressFiles\) as \$file\)/', $bp, $mm);
check($cleanups === 3 && count(array_filter($mm[1], static fn (string $l): bool => str_contains($l, 'PublishFailureLog::record($db, $errors, $jobId);'))) === 3,
    'bulk publish keeps its failures before every deletion of the progress files (finished, workers died, stalled)', $mm[1] ?? null);
check(str_contains($src('src/Controllers/BulkPublishController.php'), '\SDS\Services\PublishFailureLog::record(Database::getInstance(), $allErrors);'), '... on the web progress path too');
check(str_contains($src('src/Controllers/BulkPublishController.php'), 'public static function rawMaterialsOnClearedSheets(Database $db, ?array $reviewed = null, ?array $plan = null): array'), 'the 2am email runs the bulk publish planner once');

$ns = $src('src/Services/NotificationService.php');
check(str_contains($ns, "WHERE `{\$flag}` = 1 AND is_active = 1 AND email IS NOT NULL AND email <> ''") && str_contains($ns, 'if (!in_array($flag, self::FLAGS, true)'), 'recipients: active users with the flag and an email (flag name whitelisted)');
check(str_contains($ns, "AND (q.notified_reason IS NULL OR q.notified_reason <> COALESCE(q.reason, '') OR q.notified_keys IS NOT NULL)") && str_contains($ns, "q.reason NOT LIKE 'Waiting:%'"), 'hourly email: rows never emailed, with a new queue reason, or already emailed (their explanation is compared); "Waiting" rows are not failures');
check(str_contains($ns, "|| (\$stored !== null && array_diff(\$keys, explode(',', (string) \$stored)) !== []);"), '... emailed again when the explanation names something new (a fixed blocker is not news)');
check(str_contains($ns, "MailService::send(\$addr, \$mail['subject'], \$mail['body']);") && str_contains($ns, 'if ($delivered === 0) {'), '... one email per recipient; reported once delivered to anyone (a dead mailbox does not repeat it hourly)');
check(str_contains($ns, "c.is_active AS customer_is_active, c.sds_send_active_since AS customer_active_since"), 'queue rows carry the customer state (the retry skips inactive / no email / before send-from)');
check(str_contains($ns, "\$canCas = PermissionService::canRead(\$u['id'], 'cas_determinations');"), 'daily: CAS, TSCA and STOT lists only for users who can read CAS Determinations (as the dashboard)');
check(str_contains($ns, "return \$db->update('settings', ['value' => \$date], '`key` = ? AND (`value` IS NULL OR `value` <> ?)', [self::DAILY_KEY, \$date]) === 1;"), 'daily: an atomic claim, so two runs cannot both send');
check(str_contains($ns, 'self::releaseDaily($db, $date, $previous);') && str_contains($ns, 'self::setDailyRetry($db, $date, $failedIds);'), 'daily: every send failed = the claim is given back; some failed = those users are retried hourly until 8am');

$cron = $src('cron/daily-notifications.php');
check(str_contains($cron, 'In blackout window — the daily notification for {$due} waits') && str_contains($cron, 'this is the last run before 8am America/Chicago'), 'a blackout window is logged; one covering 2am-8am does not drop the day');
check(strpos($cron, 'new App();') < strpos($cron, 'NotificationService::runDaily('), 'the cron script boots App first');
foreach (['update.sh', 'install.sh', 'install-ubuntu.sh'] as $f) {
    check(str_contains($src($f), '15 * * * * cd $INSTALL_DIR && /usr/bin/php cron/daily-notifications.php >> storage/logs/cron-notifications.log 2>&1'), "{$f}: hourly crontab line");
}
foreach (['install.sh', 'install-ubuntu.sh'] as $f) {
    check(str_contains($src($f), "grep -v 'daily-notifications' | grep -v 'Daily notifications'"), "{$f}: a re-install does not duplicate it");
}

$user = $src('src/Models/User.php');
check(substr_count($src('src/Controllers/CustomerController.php'), "item(s) not sent. Details: ") === 2, 'send for selected orders: held items and items with no PDF are named, even when other orders went out');
check(str_contains($user, 'A notification needs an email address') && substr_count($user, 'self::notificationColumnsSql()') === 3, 'user model: flags saved (need an email), read by the edit form and the list');
$form = $src('src/Views/admin/user-form.php');
check(str_contains($form, '<input type="hidden" name="notify_sds_not_sent" value="0">') && str_contains($form, 'SDS Not Sent Notification')
    && str_contains($form, '<input type="hidden" name="notify_missing_info" value="0">') && str_contains($form, 'Missing information notification'), 'user form: both checkboxes (unticking saves 0)');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
