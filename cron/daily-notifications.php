#!/usr/bin/env php
<?php
/**
 * Cron: daily notification email, 2am America/Chicago (owner, 2026-12-14).
 *
 * Runs hourly; the email goes at the first run at or after 2am Central
 * (whatever the server's time zone, DST included), once per date, until 8am
 * (so a run skipped by a blackout window or an outage still sends it):
 *   15 * * * * cd /path/to/sds-system && /usr/bin/php cron/daily-notifications.php >> storage/logs/cron-notifications.log 2>&1
 *
 *   --dry-run   build every user's email and print it; send and record nothing
 *   --force     send now, whatever the time (records today's date)
 *
 * Each hourly run also refreshes the dashboard's CAS Determinations counts
 * (ReviewCounts::refresh), which the dashboard no longer computes itself.
 *
 * Who gets what (Admin > Users > Edit, migration 069):
 *   Missing information notification: raw materials missing information,
 *     products held by a component, resale items blocked, and (with read
 *     access to CAS Determinations) pending CAS determinations, TSCA review
 *     items and STOT target organs needed.
 *   SDS Not Sent Notification: every shipment whose SDS is still unsent.
 * The rules are in SDS\Services\NotificationService.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/cron-helpers.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\NotificationService;

$dryRun = in_array('--dry-run', $argv ?? [], true);
$force  = in_array('--force', $argv ?? [], true);

$stamp = static fn (): string => '[' . date('Y-m-d H:i:s') . ']';

try {
    // App sets error_reporting(0) on production, so failures are caught and
    // echoed here rather than relying on PHP to print them.
    new App();
    $db = Database::getInstance();

    if (!$force && !$dryRun && cron_in_blackout($db)) {
        // The email is due until 8am Central, so it goes after the window. A
        // window covering the whole 2am-8am span would drop the day: the
        // last run before 8am sends anyway.
        $due = NotificationService::dailyDueDate(time(), NotificationService::lastDailyDate($db));
        if ($due === null) {
            exit(0);
        }
        $hour = (int) (new DateTimeImmutable('now', new DateTimeZone(NotificationService::DAILY_TZ)))->format('G');
        if ($hour < NotificationService::DAILY_UNTIL_HOUR - 1) {
            echo $stamp() . " In blackout window — the daily notification for {$due} waits (it is due until 8am America/Chicago).\n";
            exit(0);
        }
        echo $stamp() . " In blackout window, but this is the last run before 8am America/Chicago — sending the daily notification for {$due}.\n";
    }

    // 2026-12-14: the dashboard shows stored CAS Determinations counts
    // (login lands there) and no longer computes them on a page load, so
    // this hourly run keeps them fresh. Quiet unless it fails.
    if (!$dryRun) {
        try {
            \SDS\Services\ReviewCounts::refresh($db);
        } catch (\Throwable $e) {
            echo $stamp() . ' Dashboard counts refresh failed: ' . $e->getMessage() . "\n";
        }
    }

    $lines = NotificationService::runDaily($db, $dryRun, $force);
    // Hourly runs that are not due stay quiet in the log.
    if (count($lines) === 1 && str_starts_with($lines[0], 'Not due')) {
        if ($dryRun) {
            echo $stamp() . ' ' . $lines[0] . " Use --force to build it now.\n";
        }
        exit(0);
    }
    foreach ($lines as $line) {
        echo $stamp() . ' ' . $line . "\n";
    }
} catch (\Throwable $e) {
    echo $stamp() . ' Daily notification FAILED: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    exit(1);
}
