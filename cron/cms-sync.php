#!/usr/bin/env php
<?php
/**
 * CMS Sync — Hourly cron job
 *
 * Imports/syncs items, formulas, aliases, and shipment data from the
 * CMS MSSQL database into the SDS system. The full post-sync chain is:
 *
 *   1. CMS import (this script body).
 *   2. Bulk SDS Publish (cron/bulk-publish.php, gated on
 *      cms_sync.auto_bulk_publish). Uses the Bulk SDS Publish page's
 *      eligibility rules: every RM user-reviewed, not already up to
 *      date. Waits for all workers to finish before continuing.
 *   3. SDS customer auto-send (SDSAutoSendService::processNewShipments).
 *      Emails regulatory contacts for any new shipment whose SDS is
 *      now published, or queues a missing-data review if it isn't.
 *
 * The whole chain is gated on cms_sync.enabled — when unchecked, the
 * cron starts, reads the setting, and exits without touching anything.
 *
 * Usage:
 *   php cron/cms-sync.php
 *
 * Crontab (hourly):
 *   7 * * * * cd /var/www/sds-system && /usr/bin/php cron/cms-sync.php >> storage/logs/cms-sync.log 2>&1
 */

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\CMSDatabase;
use SDS\Services\CMSImportService;
use SDS\Services\SDSAutoSendService;
use SDS\Services\MailService;

$start = microtime(true);
$timestamp = date('Y-m-d H:i:s');

// --manual: run was triggered by a user (Full Sync button), not the
// hourly crontab. Skips the schedule gate (frequency, active hours,
// time-of-day) — the user asked for it NOW. Blackout still applies.
$isManual = in_array('--manual', $argv ?? [], true);

echo "[{$timestamp}] CMS Sync starting" . ($isManual ? ' (manual trigger)' : '') . "...\n";

try {
    // Initialize the application (loads config, database, session)
    $app = new App();

    $db = Database::getInstance();

    // Admin toggle — off means "do nothing at all." Checked by default
    // (when the row is missing, treat as enabled). Leaving this exit
    // high up in the script keeps the behaviour obvious from logs.
    $enabledRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.enabled'");
    $enabled = $enabledRow === null || ((string) $enabledRow['value']) !== '0';
    if (!$enabled) {
        echo "[{$timestamp}] CMS sync disabled via admin settings — exiting.\n";
        exit(0);
    }

    // Blackout window check
    require_once __DIR__ . '/cron-helpers.php';
    if (cron_in_blackout($db)) {
        echo "[{$timestamp}] In blackout window — skipping.\n";
        exit(0);
    }

    // Check if CMS database is configured
    if (!CMSDatabase::isConfigured()) {
        echo "[{$timestamp}] CMS database not configured. Skipping sync.\n";
        exit(0);
    }

    // ── Schedule gate ──────────────────────────────────────────────
    // The system crontab fires this script every hour. These settings
    // control whether it actually runs: frequency, active hours,
    // day-of-week, and time-of-day. Manual runs skip this entirely —
    // a user clicking "Run Full Sync" expects it to run right now.
    $schedRows = $db->fetchAll("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'cms_sync.%'");
    $sched = [];
    foreach ($schedRows as $r) {
        $sched[$r['key']] = $r['value'];
    }

    $frequency   = $sched['cms_sync.frequency'] ?? 'hourly';
    $currentHour = (int) date('H');
    $currentDay  = (int) date('w'); // 0=Sun, 6=Sat

    if ($isManual) {
        // No schedule checks — fall through to the sync itself.
    } elseif ($frequency === 'hourly') {
        // Active hours check
        $activeHoursRaw = $sched['cms_sync.active_hours'] ?? '';
        if ($activeHoursRaw !== '') {
            $activeHours = array_map('intval', explode(',', $activeHoursRaw));
            if (!in_array($currentHour, $activeHours, true)) {
                echo "[{$timestamp}] Hour {$currentHour} is not in active hours — skipping.\n";
                exit(0);
            }
        }
    } elseif ($frequency === 'daily' || $frequency === 'weekly') {
        // Weekly: check day of week
        if ($frequency === 'weekly') {
            $runDay = (int) ($sched['cms_sync.run_day'] ?? 1);
            if ($currentDay !== $runDay) {
                echo "[{$timestamp}] Not the scheduled day (current: {$currentDay}, scheduled: {$runDay}) — skipping.\n";
                exit(0);
            }
        }

        // Daily/weekly: check time of day (30-minute window)
        $runTime = $sched['cms_sync.run_time'] ?? '06:00';
        $parts = explode(':', $runTime);
        $schedMinutes = ((int) ($parts[0] ?? 6)) * 60 + (int) ($parts[1] ?? 0);
        $currentMinutes = (int) date('H') * 60 + (int) date('i');
        if (abs($currentMinutes - $schedMinutes) > 30) {
            echo "[{$timestamp}] Not within run window (scheduled: {$runTime}, current: " . date('H:i') . ") — skipping.\n";
            exit(0);
        }
    }

    $lastRunRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.last_run_at'");
    $lastRunAt = $lastRunRow['value'] ?? null;

    // Record this run time
    if ($lastRunRow) {
        $db->update('settings', ['value' => $timestamp], '`key` = ?', ['cms_sync.last_run_at']);
    } else {
        $db->insert('settings', ['key' => 'cms_sync.last_run_at', 'value' => $timestamp]);
    }

    $service = new CMSImportService();
    $results = $service->import(null); // null = system/cron user

    $elapsed = round(microtime(true) - $start, 2);

    // Log summary
    echo "[{$timestamp}] CMS Sync complete in {$elapsed}s:\n";
    echo "  Finished goods:  " . count($results['fg_created']) . " created, " . count($results['fg_skipped']) . " skipped\n";
    echo "  Raw materials:   " . count($results['rm_created']) . " created, " . count($results['rm_skipped']) . " skipped\n";
    if (($results['rm_gl_group_created'] ?? 0) > 0) {
        $byGroup = [];
        foreach ($results['rm_gl_group_created_by_group'] ?? [] as $group => $n) {
            $byGroup[] = "{$n} {$group}";
        }
        echo "  RM (GL group):   " . $results['rm_gl_group_created'] . " new from CMS GL groups"
            . ($byGroup ? ' (' . implode(', ', $byGroup) . ')' : '') . "\n";
    }
    if (isset($results['rm_resale_total'])) {
        // Owner, 2026-12-14 (migration 071): Resale GL items get their first
        // resale SDS from bulk publish once they can publish.
        echo "  Resale items:    " . $results['rm_resale_total'] . " marked"
            . (($results['rm_resale_marked'] ?? 0) + ($results['rm_resale_unmarked'] ?? 0) > 0
                ? ' (' . (int) ($results['rm_resale_marked'] ?? 0) . ' newly, ' . (int) ($results['rm_resale_unmarked'] ?? 0) . ' left the Resale group)' : '') . "\n";
    }
    if (($results['rm_gl_group_skipped_siblings'] ?? 0) > 0) {
        echo "  RM (GL group):   " . $results['rm_gl_group_skipped_siblings'] . " resale pack size(s) share an existing raw material\n";
    }
    echo "  RM metadata:     " . ($results['rm_refreshed'] ?? 0) . " refreshed ("
        . ($results['rm_refreshed_republish'] ?? 0) . " resale descriptions that republish; vendor and code changes do not)\n";
    echo "  Formulas:        " . $results['formulas_created'] . " created, " . $results['formulas_updated'] . " updated, " . $results['formulas_skipped'] . " skipped\n";
    echo "  Aliases:         " . ($results['aliases_created'] ?? 0) . " created, " . ($results['aliases_updated'] ?? 0) . " updated\n";
    echo "  Families:        " . ($results['families_changed'] ?? 0) . " changed, " . ($results['families_bumped_rms'] ?? 0) . " RM(s) bumped, " . ($results['families_queued'] ?? 0) . " queued\n";
    echo "  Shipments:       " . ($results['shipments_imported'] ?? 0) . " imported\n";
    echo "  Customers:       " . ($results['customers_created'] ?? 0) . " created\n";

    if (!empty($results['errors'])) {
        echo "  Errors (" . count($results['errors']) . "):\n";
        foreach ($results['errors'] as $err) {
            echo "    - {$err}\n";
        }
    }

    if (!empty($results['incomplete_materials'])) {
        echo "  Incomplete RMs:  " . count($results['incomplete_materials']) . " need details\n";
    }

    // Migration 064: recipe ingredients marked "No SDS required" (formulas
    // still use their data; check they belong in the recipe).
    if (!empty($results['rm_flagged_in_formula'])) {
        $nrCodes = $results['rm_flagged_in_formula'];
        echo "  No-SDS in recipes: " . count($nrCodes) . " ingredient(s) marked No SDS required: "
            . implode(', ', array_slice($nrCodes, 0, 20)) . (count($nrCodes) > 20 ? ', ...' : '') . "\n";
    }

    // ── Bulk SDS Publish ───────────────────────────────────────────
    // Replaces the old loose auto-publish inside SDSAutoSendService.
    // Uses the Bulk SDS Publish admin page's eligibility rules, so
    // the cron never publishes anything a user wouldn't get if they
    // clicked the button manually. Gated by cms_sync.auto_bulk_publish;
    // the script itself reads the setting and returns silently when off.
    // Shares this scope: sets $bp_publishIncomplete = true when the
    // publish could not be confirmed finished (another runner busy past
    // the wait timeout) so auto-send below is deferred to the next run.
    $bp_publishIncomplete = false;
    require __DIR__ . '/bulk-publish.php';

    // ── SDS customer auto-send ─────────────────────────────────────
    // Runs AFTER the bulk publish so shipments whose SDS was just
    // published in this run can be emailed in the same tick. Requires
    // mail to be configured; without it there's no outbound channel.
    if (!empty($bp_publishIncomplete)) {
        echo "\n  Bulk publish still running — auto-send deferred to the next run.\n";
    } elseif (MailService::isConfigured()) {
        echo "\n[" . date('Y-m-d H:i:s') . "] SDS customer auto-send starting...\n";
        $autoSend = new SDSAutoSendService();
        // Pass the session start so auto-send only considers shipments
        // imported in THIS sync run — no emails for shipments that
        // arrived in an earlier run but weren't already handled.
        $sendResults = $autoSend->processNewShipments($timestamp);
        if (!empty($sendResults['deferred'])) {
            // Owner, 2026-12-14: another bulk publish runner is active (an
            // admin run, or one draining after this sync's job), or another
            // auto-send is; nothing was sent or stamped by this one.
            echo "  Auto-send deferred: " . $sendResults['deferred'] . ".\n";
        }
        echo "  Emails sent:     " . ($sendResults['emails_sent'] ?? 0) . "\n";
        echo "  Queued:          " . ($sendResults['queued'] ?? 0) . "\n";
        echo "  Skipped:         " . ($sendResults['skipped'] ?? 0) . "\n";
        if (($sendResults['held'] ?? 0) > 0) {
            // Product still missing the customer's language at its new
            // version (a stopped bulk publish); sent once completed, or after a day.
            echo "  Waiting for languages: " . $sendResults['held'] . "\n";
        }
        if (($sendResults['retried'] ?? 0) > 0) {
            echo "  Queue retried:   " . $sendResults['retried'] . "\n";
        }
        if (($sendResults['notified'] ?? 0) > 0) {
            // Owner, 2026-12-14: SDS Not Sent email (users with the flag ticked).
            echo "  Not-sent email:  " . $sendResults['notified'] . " shipment(s) reported\n";
        }
        if (!empty($sendResults['errors'])) {
            echo "  Send errors (" . count($sendResults['errors']) . "):\n";
            foreach ($sendResults['errors'] as $err) {
                echo "    - {$err}\n";
            }
        }
    } else {
        echo "\n  Mail not configured — skipping customer auto-send.\n";
    }

} catch (\Throwable $e) {
    $elapsed = round(microtime(true) - $start, 2);
    echo "[{$timestamp}] CMS Sync FAILED after {$elapsed}s: " . $e->getMessage() . "\n";
    exit(1);
}
