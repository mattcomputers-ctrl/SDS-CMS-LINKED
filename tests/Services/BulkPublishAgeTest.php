#!/usr/bin/env php
<?php
/**
 * 2-year republish (owner, 2026-12-15) — DB-free.
 *
 * "Once a sheet that is eligible to be published hits 2yrs old since the last
 * republish, it should be republished." Checks:
 *   a. the period setting (months, 0 = off), the cutoff (UTC, calendar
 *      months clamped to the month's last day, leap day, never going back)
 *      and the due test (25 vs 23 months);
 *   b. the clock is Rule 2's (the current version's FIRST sheet): an
 *      interrupted run, a deleted first sheet, a whole deleted version;
 *   c. the shipped scope (own code, pack size, alias, private label code,
 *      dormant product); which failures hold a due source (only a failed
 *      new version, not a failing completion of a missing language);
 *   d. the report, the run log lines and the 2am email section;
 *   e. work items with 'age_due' keep the worker batches unchanged;
 *   f. wiring (source checks): where the age branch sits, unchanged planner
 *      signatures and pinned shapes, change summaries, audit names, the
 *      blank-phone skip, no new job-row column, deleted sheets missing.
 * The DB-backed cases are in BulkPublishAgeLiveTest.php.
 *
 * Run: php tests/Services/BulkPublishAgeTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\NotificationService as N;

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

/** Body of a function in a source file, from its signature to the next top-level "    }" line. */
function fn_body(string $src, string $signature): string
{
    $at = strpos($src, $signature);
    if ($at === false) {
        return '';
    }
    $end = strpos($src, "\n    }\n", $at);
    return substr($src, $at, $end === false ? null : $end - $at);
}

$languages = ['en', 'es', 'fr', 'de'];
$utc = static fn (string $s): int => (int) strtotime($s . ' UTC');

// ---------------------------------------------------------------------
echo "a. Period, cutoff, due\n";
check(BP::MAX_SHEET_AGE_MONTHS === 24, 'default period: 24 months');
foreach ([['24', 24], [24, 24], ['0', 0], [' 18 ', 18], ['', 24], [null, 24], ['abc', 24], ['12.5', 24], ['-5', 0], ['99999', 1200]] as [$in, $want]) {
    check(BP::parseSheetAgeMonths($in) === $want, 'setting ' . json_encode($in) . " reads as {$want}", BP::parseSheetAgeMonths($in));
}
$now = $utc('2026-12-16 14:07:00');
check(BP::ageCutoff($now, 24) === '2024-12-16 14:07:00', '24 months before 2026-12-16 14:07 UTC', BP::ageCutoff($now, 24));
check(BP::ageCutoff($now, 0) === null && BP::ageCutoff($now, -3) === null, '0 = off: no cutoff');
$tz = date_default_timezone_get();
date_default_timezone_set('America/Chicago');
check(BP::ageCutoff($now, 24) === '2024-12-16 14:07:00', 'the cutoff is UTC whatever the PHP time zone (published_at is UTC)', BP::ageCutoff($now, 24));
date_default_timezone_set($tz);
$cut = BP::ageCutoff($now, 24);
check(BP::isAgeDue('2024-11-16 09:00:00', $cut), '25 months old: due');
check(!BP::isAgeDue('2025-01-16 09:00:00', $cut), '23 months old: not due');
check(BP::isAgeDue('2024-12-16 14:07:00', $cut) && !BP::isAgeDue('2024-12-16 14:07:01', $cut), 'exactly the period: due; a second younger: not');
check(!BP::isAgeDue(null, $cut) && !BP::isAgeDue('', $cut), 'never published: not due (a first publish is not an age republish)');
check(!BP::isAgeDue('2001-01-01 00:00:00', null), 'off: nothing is due');
// Leap day: no 29 February in 2026, so all of February 2026 is 24 calendar months back.
check(BP::ageCutoff($utc('2028-02-29 10:00:00'), 24) === '2026-02-28 23:59:59', 'leap day 2028-02-29: cutoff the end of 2026-02-28 (all of February 2026 is 24 months back)', BP::ageCutoff($utc('2028-02-29 10:00:00'), 24));
check(BP::ageCutoff($utc('2028-02-28 10:00:00'), 24) === '2026-02-28 10:00:00', '... and on 2028-02-28: 2026-02-28');
check(BP::isAgeDue('2026-02-28 20:00:00', BP::ageCutoff($utc('2028-02-29 10:00:00'), 24)) && !BP::isAgeDue('2026-03-01 00:00:00', BP::ageCutoff($utc('2028-02-29 10:00:00'), 24)),
    '... a sheet of 28 Feb 2026 20:00 is due on the leap day (24 months after it was 28 Feb 2028 20:00); one of 1 March 2026 is not (not a day early)');
check(BP::isAgeDue('2026-03-01 00:00:00', BP::ageCutoff($utc('2028-03-01 00:00:00'), 24)), '... it is due on 1 March 2028');
// Month ends clamp to the last day of the target month (PHP's modify() would run 1-3 days ahead).
check(BP::ageCutoff($utc('2026-08-31 10:00:00'), 18) === '2025-02-28 23:59:59', '18 months before 31 Aug 2026: the end of 28 Feb 2025 (not 3 March)', BP::ageCutoff($utc('2026-08-31 10:00:00'), 18));
check(!BP::isAgeDue('2025-03-02 00:00:00', BP::ageCutoff($utc('2026-08-31 10:00:00'), 18)), '... so a sheet of 2 March 2025 is not due on 31 August 2026 (18 months after it is 2 September)');
check(BP::ageCutoff($utc('2028-03-31 00:00:00'), 1) === '2028-02-29 23:59:59' && BP::ageCutoff($utc('2027-03-31 00:00:00'), 1) === '2027-02-28 23:59:59'
    && BP::ageCutoff($utc('2027-03-28 06:00:00'), 1) === '2027-02-28 06:00:00',
    '1 month before 31 March: the end of 29 February in a leap year, of 28 February otherwise; before 28 March: 28 February, same time', BP::ageCutoff($utc('2027-03-31 00:00:00'), 1));
check(BP::ageCutoff($utc('2027-01-31 23:59:59'), 13) === '2025-12-31 23:59:59' && BP::ageCutoff($utc('2026-05-15 06:30:00'), 30) === '2023-11-15 06:30:00',
    'across years; the time of day is kept');
$prev = null;
$monotonic = true;
for ($t = $utc('2027-12-25 00:00:00'); $t <= $utc('2028-04-05 00:00:00'); $t += 3 * 3600) {
    foreach ([1, 18, 24] as $m) {
        $c = BP::ageCutoff($t, $m);
        if (isset($prev[$m]) && $c < $prev[$m]) {
            $monotonic = false;
        }
        $prev[$m] = $c;
    }
}
check($monotonic, 'the cutoff never goes back as time moves on (every 3 hours over the leap-year month ends, 1, 18 and 24 months)');
check(BP::monthsBeforeUtc($utc('2028-02-29 12:00:00'), 36) === '2025-02-28 23:59:59', 'the 3-year shipment window uses the same calendar (2028-02-29 back 3 years: 2025-02-28)');
check(BP::agePeriodLabel(24) === '2 years' && BP::agePeriodLabel(12) === '1 year' && BP::agePeriodLabel(18) === '18 months' && BP::agePeriodLabel(1) === '1 month',
    'period labels: 2 years, 1 year, 18 months, 1 month');

// ---------------------------------------------------------------------
echo "\nb. The clock: the current version's first sheet (Rule 2)\n";
$row = static fn (?int $live, ?string $last, ?int $any = null, ?string $lastAny = null): array =>
    ['live' => $live, 'any' => $any ?? $live, 'last' => $last, 'last_any' => $lastAny ?? $last];
$old = '2024-10-01 08:00:00';
$all = ['en' => $row(7, $old), 'es' => $row(7, '2024-10-01 10:00:00'), 'de' => $row(7, '2024-10-01 11:00:00'), 'fr' => $row(7, '2024-10-01 12:00:00')];
check(BP::isAgeDue(BP::currentVersionPublishedAt($all, $languages), $cut), 'v7 first published 2024-10-01: due');
// An interrupted 2-year run: v8 English written today, the rest still v7.
$int = $all;
$int['en'] = $row(8, '2026-12-16 13:00:00');
check(BP::currentVersionPublishedAt($int, $languages) === '2026-12-16 13:00:00' && !BP::isAgeDue(BP::currentVersionPublishedAt($int, $languages), $cut),
    'interrupted run (v8 English today, the rest v7): not due, so no new version next hour');
check(BP::missingLanguages($int, $languages) === ['version' => 8, 'missing' => ['es', 'fr', 'de']], '... the next run completes v8 instead');
// Completing the other languages does not make the version younger than its first sheet.
$done = $int;
foreach (['es', 'fr', 'de'] as $l) { $done[$l] = $row(8, '2026-12-16 15:00:00'); }
check(BP::currentVersionPublishedAt($done, $languages) === '2026-12-16 13:00:00', 'completed v8: the clock is its first sheet (13:00)');
// The first sheet deleted on Admin > SDS Versions: the clock does not move.
$del = $all;
$del['en'] = $row(6, '2022-01-01 00:00:00', 7, $old);
check(BP::currentVersionPublishedAt($del, $languages) === $old, 'first sheet deleted: still measured from it (deleting does not make a sheet younger)');
check(BP::missingLanguages($del, $languages) === ['version' => 7, 'missing' => ['en']], '... and English is missing: published again at v7 (owner: no retired languages)');
// A whole version deleted: the version below is current; its age counts.
$whole = [];
foreach ($languages as $l) { $whole[$l] = $row(6, '2023-05-01 00:00:00', 7, '2026-11-01 00:00:00'); }
check(BP::currentVersion($whole, $languages) === 6 && BP::currentVersionPublishedAt($whole, $languages) === '2023-05-01 00:00:00' && BP::missingLanguages($whole, $languages) === null,
    'whole v7 deleted: v6 is current (first published 2023-05-01), complete', BP::currentVersionPublishedAt($whole, $languages));

// ---------------------------------------------------------------------
echo "\nc. Shipped in the last 3 years (scope)\n";
$aliases = [
    ['customer_code' => '00-600-1G', 'internal_code_base' => 'E6615'],
    ['customer_code' => 'ACMEINK', 'internal_code_base' => 'E7000'],
    ['customer_code' => 'RSALIAS', 'internal_code_base' => 'RS710'],
];
$pl = [
    ['custom_code' => 'ACME-100', 'finished_good_id' => 41],
    ['custom_code' => 'acme-100-x', 'finished_good_id' => 42],
    ['custom_code' => 'SHARED', 'finished_good_id' => 43],
    ['custom_code' => 'SHARED', 'finished_good_id' => 44],
    ['custom_code' => null, 'finished_good_id' => 45],
];
$scope = BP::shippedScopeFrom(['E1001', 'e2002-5G', ' ', '00-600-1G', 'ACMEINK-55', 'ACME-100-5', 'ACME-100-X-1G', 'SHARED', 'RS710-55', 'RSALIAS'], $aliases, $pl);
check(BP::inShippedScope($scope, 'E1001'), 'own code shipped');
check(BP::inShippedScope($scope, 'E2002'), 'a pack size shipped (E2002-5G, any case): the product');
check(BP::inShippedScope($scope, 'E6615'), 'an alias with a hyphenated customer code (00-600-1G): its internal base');
check(BP::inShippedScope($scope, 'E7000'), 'an alias with a pack extension (ACMEINK-55): its internal base');
check(BP::inShippedScope($scope, 'X', 41) && BP::inShippedScope($scope, 'X', 42), 'private label custom codes with a pack extension (longest custom code before a "-"): their finished goods');
check(BP::inShippedScope($scope, 'X', 43) && BP::inShippedScope($scope, 'X', 44), 'a custom code two private label items share: both finished goods');
check(BP::inShippedScope($scope, 'RS710'), 'resale: a pack size or an alias of the base');
check(!BP::inShippedScope($scope, 'E9999') && !BP::inShippedScope($scope, 'E9999', 45), 'never shipped (dormant): out of scope');
check(!isset($scope['codes']['']), 'blank codes are ignored');
check(BP::inShippedScope(['codes' => [], 'fg_ids' => [], 'all' => true], 'E9999'), 'shipments unreadable: everything counts as shipped (nothing due is skipped for it)');

echo "\nc2. Which failures hold a due source for 24 hours\n";
$fl = static fn (string $at, string $m = 'x'): array => ['failed_at' => $at, 'message' => $m];
check(BP::ageRetryFailure(['en' => $fl('2026-12-16 10:00:00', 'gate')], []) === $fl('2026-12-16 10:00:00', 'gate'), 'complete version, its new version failed in English: held');
check(BP::ageRetryFailure(['de' => $fl('2026-12-16 13:00:00')], ['de']) === null,
    'German missing from the current version and its completion fails every hour: not held (the hold would never run out)');
check(BP::ageRetryFailure(['en' => $fl('2026-12-16 10:00:00', 'new version'), 'de' => $fl('2026-12-16 13:00:00', 'completion')], ['de']) === $fl('2026-12-16 10:00:00', 'new version'),
    'German missing, and the new version failed in English too: held, with the new version\'s failure');
check(BP::ageRetryFailure(['en' => $fl('2026-12-16 10:00:00', 'a'), 'es' => $fl('2026-12-16 11:00:00', 'b')], []) === $fl('2026-12-16 11:00:00', 'b'), 'the newest counted failure is shown');
check(BP::ageRetryFailure([], []) === null, 'no failure: not held');

// ---------------------------------------------------------------------
echo "\nd. Report, run log, 2am email\n";
$fgPlan = ['eligible' => [], 'blocked' => [], 'incomplete' => [], 'age' => [
    'cutoff' => '2024-12-16 14:07:00',
    'due' => [['id' => 1, 'product_code' => 'E1001', 'age_due' => true, 'first_published_at' => '2024-10-01 08:00:00', 'current_version' => 7]],
    'blocked' => [['id' => 2, 'product_code' => 'E1002', 'first_published_at' => '2024-01-01 00:00:00', 'current_version' => 3, 'reason' => 'Blocked: a raw material in its formula has not been reviewed.', 'sends_held' => true]],
    'retry' => [['id' => 3, 'product_code' => 'E1003', 'first_published_at' => '2024-02-01 00:00:00', 'current_version' => 2, 'failed_at' => '2026-12-16 10:00:00', 'reason' => 'Section 14 <Not determined>']],
    'unshipped' => 5,
    'frozen' => [['pl_item_id' => 9, 'code' => 'ACME-1', 'manufacturer' => 'Acme', 'fg_id' => 1, 'product_code' => 'E1001', 'version' => 2, 'first_published_at' => '2024-03-01 00:00:00']],
]];
$rsPlan = ['eligible' => [], 'blocked' => [], 'incomplete' => [], 'age' => [
    'cutoff' => '2024-12-16 14:07:00',
    'due' => [['rm_id' => 7, 'base_code' => 'RS710', 'age_due' => true, 'first_published_at' => '2024-11-01 00:00:00', 'current_version' => 4]],
    'blocked' => [], 'retry' => [], 'unshipped' => 2, 'frozen' => [],
]];
$r = BP::ageReport($fgPlan, $rsPlan, null);
// Verifier (r18 hand fixes): a resale row is listed under the code its sheet
// prints (printed_code, sds_pack_code() of its raw-material code), not the
// code before the first hyphen; an entry without it falls back to base_code.
$rsPrinted = $rsPlan;
$rsPrinted['age']['due'][0]['printed_code'] = 'RS710-024U-01HA';
check(BP::ageReport($fgPlan, $rsPrinted, null)['due'][1]['code'] === 'RS710-024U-01HA', 'a resale row shows the code its sheet prints (KT25-024U-01HA, not KT25)');
check($r['on'] && $r['due_fg'] === 1 && $r['due_resale'] === 1 && $r['unshipped'] === 7 && $r['phone_waiting'] === 0, 'report counts: 1 + 1 due, 7 not shipped', $r);
check($r['due'][1]['type'] === 'resale' && $r['due'][1]['code'] === 'RS710' && $r['due'][1]['version'] === 4 && $r['blocked'][0]['code'] === 'E1002'
    && $r['retry'][0]['failed_at'] === '2026-12-16 10:00:00' && $r['frozen'][0]['type'] === 'pl' && $r['frozen'][0]['id'] === 9,
    'one row shape for finished goods, resale items and frozen private labels');
check(str_contains($r['frozen'][0]['reason'], '"Automatically republish with the base product" is off'), 'frozen: the reason names the tick box on the private label item');
check(BP::ageReport($fgPlan, $rsPlan, 'Company emergency phone is blank')['phone_waiting'] === 2, 'blank company phone: the due ones wait (counted)');
$off = BP::ageReport(['eligible' => [], 'blocked' => []], ['eligible' => [], 'blocked' => []], null);
check(!$off['on'] && $off['due'] === [] && $off['cutoff'] === null, 'off (no age key): nothing');
$log = BP::ageLogLines($r, 24);
check(count($log) === 5 && str_starts_with($log[0], 'Due for 2-year republish: 1 finished goods, 1 resale items (current SDS first published on or before 2024-12-16 14:07:00 UTC; included above)'),
    'log: the due line', $log);
check(in_array('Over 2 years old but blocked: 1 finished goods, 0 resale items', $log, true)
    && in_array('2-year republish retried later (failed in the last 24 h): 1', $log, true)
    && in_array('Frozen private label documents over 2 years old (not republished): 1', $log, true)
    && in_array('Over 2 years old, not shipped in the last 3 years (not republished): 7', $log, true), 'log: blocked, retried later, frozen, not shipped', $log);
check(str_contains(implode("\n", BP::ageLogLines(BP::ageReport($fgPlan, $rsPlan, 'x'), 24)), 'company emergency phone is blank (2 not published'), 'log: waiting on the company phone');
check(BP::ageLogLines($off, 0) === ['2-year republish: off (Admin Settings, 0 months)'] && BP::ageLogLines($off, 24) === [], 'log: off says so; nothing to say = no line');
check(str_contains(implode("\n", BP::ageLogLines($r, 18)), 'Over 18 months old but blocked'), 'log: another period is named in months');

$sec = N::ageSection($r, 24, 'https://sds.test/bulk-publish');
check($sec['title'] === 'SDSs over 2 years old not republished' && $sec['count'] === 3, '2am section: blocked + retried + frozen (due ones publish by themselves)', $sec['count']);
$tzMail = date_default_timezone_get();
date_default_timezone_set('UTC');
$secUtc = N::ageSection($r, 24, 'https://sds.test/bulk-publish');
date_default_timezone_set($tzMail);
check(str_contains($secUtc['html'], 'Failed 12/16/2026 10:00; next try after 12/17/2026 10:00: Section 14 &lt;Not determined&gt;') && !str_contains($secUtc['html'], 'tried again 24 hours later'),
    '2am section: a failure says when the next try is (it has not happened yet)', $secUtc['html']);
check(str_contains($sec['html'], 'E1002') && str_contains($sec['html'], 'Section 14 &lt;Not determined&gt;') && str_contains($sec['html'], '; next try after ')
    && str_contains($sec['html'], 'ACME-1') && !str_contains($sec['html'], 'RS710'), '2am section: rows with the reason (escaped); due items not listed');
$secPhone = N::ageSection(BP::ageReport($fgPlan, $rsPlan, 'blank'), 24, 'x');
check($secPhone['count'] === 5 && str_contains($secPhone['html'], 'Waiting: the company emergency phone is blank'), '2am section: due items listed while the company phone is blank');
// What customers get, per row type (2026-12-17): not one sentence for all.
$ageRow = static function (string $html, string $code): string {
    foreach (explode('<tr>', $html) as $tr) {
        if (str_contains($tr, '<strong>' . $code . '</strong>')) {
            return $tr;
        }
    }
    return '';
};
check(!str_contains($sec['intro'], 'still sent the older SDS') && str_contains($sec['intro'], 'The Customers column says what a shipment of it gets meanwhile.')
    && str_contains($sec['html'], '>Customers</th>'), '2am section: no blanket "still sent the older SDS"; a Customers column instead', $sec['intro']);
check(str_contains($ageRow($sec['html'], 'E1002'), e(N::AGE_CUSTOMERS_HELD)) && str_contains($ageRow($sec['html'], 'E1003'), e(N::AGE_CUSTOMERS_CURRENT))
    && str_contains($ageRow($sec['html'], 'ACME-1'), e(N::AGE_CUSTOMERS_PL)) && str_contains($ageRow($secPhone['html'], 'RS710'), e(N::AGE_CUSTOMERS_CURRENT)),
    '2am section: blocked = held in SDSs Not Sent, failed and waiting for the phone = the current SDS is still sent, frozen private label = not emailed');
check(str_contains(N::AGE_CUSTOMERS_HELD, 'held in SDSs Not Sent') && str_contains(N::AGE_CUSTOMERS_CURRENT, 'current SDS') && str_contains(N::AGE_CUSTOMERS_PL, 'never sent by email'),
    '2am section: the three customer texts');
// A blocked row the send path does not hold (Rule 3, due only by its age): the current SDS is still sent.
$r3Plan = ['eligible' => [], 'blocked' => [], 'age' => ['cutoff' => '2024-12-16 14:07:00', 'due' => [], 'retry' => [], 'unshipped' => 0, 'frozen' => [],
    'blocked' => [['id' => 4, 'product_code' => 'E1004', 'first_published_at' => '2024-01-01 00:00:00', 'current_version' => 2,
        'reason' => 'Blocked: a finished good in its formula has no published SDS and cannot be published.', 'sends_held' => false]]]];
$r3 = BP::ageReport($r3Plan, ['eligible' => [], 'blocked' => []], null);
$r3Row = $ageRow(N::ageSection($r3, 24, 'x')['html'], 'E1004');
check($r['blocked'][0]['sends_held'] === true && $r3['blocked'][0]['sends_held'] === false && $r['retry'][0]['sends_held'] === false && $r['frozen'][0]['sends_held'] === false,
    'report: sends_held passed through (false on failed and frozen rows)');
check(str_contains($r3Row, e(N::AGE_CUSTOMERS_CURRENT)) && !str_contains($r3Row, e(N::AGE_CUSTOMERS_HELD)),
    '2am section: a blocked row the send path does not hold says the current SDS is still sent', $r3Row);
check(N::ageSection($off, 0, 'x')['count'] === 0, '2am section: off = empty (left out of the email)');

// ---------------------------------------------------------------------
echo "\ne. Work items with age_due\n";
$items = [];
foreach ([1, 2, 3] as $id) {
    foreach ($languages as $l) {
        $items[] = ['id' => $id, 'product_code' => 'P' . $id, 'language' => $l, 'version' => 2] + ($id === 2 ? ['age_due' => true] : []);
    }
}
$order   = BP::publishLanguageOrder($languages);
$plain   = array_map(static function (array $i): array { unset($i['age_due']); return $i; }, $items);
$strip   = static fn (array $batches): array => array_map(static fn (array $b): array => array_map(static function (array $i): array { unset($i['age_due']); return $i; }, $b), $batches);
check($strip(BP::planWorkerBatches($items, 2, $order)) === BP::planWorkerBatches($plain, 2, $order), 'planWorkerBatches: age_due items batch exactly as others');
check(BP::passEnds(BP::planWorkerBatches($items, 2, $order), $order) === BP::passEnds(BP::planWorkerBatches($plain, 2, $order), $order), 'passEnds unchanged');

// ---------------------------------------------------------------------
echo "\nf. Wiring\n";
$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $rel));
$bp  = $src('src/Controllers/BulkPublishController.php');
$fgP = fn_body($bp, 'public static function computeEligibleFinishedGoods(');
$rsP = fn_body($bp, 'public static function computeEligibleResaleItems(');
foreach (['finished goods' => $fgP, 'resale' => $rsP] as $what => $body) {
    $ageAt = strpos($body, 'if (self::isAgeDue($lastPub, $ageCtx[\'cutoff\'])) {');
    $gapAt = strpos($body, '$gap = self::missingLanguages(');
    $freshAt = strpos($body, 'if ($lastPub !== null && $maxTs !== null && $lastPub >= $maxTs) {');
    check($ageAt !== false && $gapAt !== false && $freshAt !== false && $freshAt < $ageAt && $ageAt < $gapAt,
        "{$what}: the age check sits in Rule 2's fresh branch, before the missing-language check (a due source gets a new version, not a completion)");
    check(str_contains($body, "\$eligible[] = \$entry + ['age_due' => true] + \$ageInfo;"), "{$what}: a due source goes to eligible with age_due");
}
check(str_contains($fgP, "'sends_held' => isset(\$rule1[\$bId]) || (empty(\$b['age_due']) && empty(\$b['wording']) && empty(\$b['hazard_rules'])),") && str_contains($rsP, "'sends_held' => true];"),
    'sends_held: Rule 1 and resale blocks always; Rule 3 only on a product not due by age, wording or hazard rule alone (the upstream mode skips a fresh one before Rule 3)');
$sendSrc = $src('src/Services/SDSAutoSendService.php');
check(str_contains($sendSrc, "computeEligibleFinishedGoods(\$db, true)['blocked']") && str_contains($sendSrc, "computeEligibleResaleItems(\$db)['blocked']"),
    'the send hold reads the upstream-mode finished-good blocks and the resale blocks (what sends_held mirrors)');
$upAt = strpos($fgP, "continue;   // TSCA hold mode: 'incomplete' is not used");
check($upAt !== false && $upAt < strpos($fgP, 'if (self::isAgeDue($lastPub'), 'finished goods: the upstream mode leaves before the age check');
check(str_contains($fgP, '$ageCtx = self::ageContext($withUpstreamRms ? null : self::ageCutoff(time(), self::maxSheetAgeMonths($db)));'), 'upstream mode never computes the age (send holds, TSCA, 2am lists unchanged)');
check(substr_count($bp, '$gap = self::missingLanguages(') === 2 && substr_count($bp, "'incomplete' => \$incomplete") === 2
    && substr_count($bp, '$lastPub = self::currentVersionPublishedAt($byLang, $languages);') === 2 && substr_count($bp, 'self::aliasesIncomplete($aliasTimes[') === 2,
    'the shapes BulkPublishLanguageOrderTest counts are unchanged');
check(str_contains($bp, 'public static function computeEligibleFinishedGoods(Database $db, bool $withUpstreamRms = false, ?array $reviewedRms = null): array')
    && str_contains($bp, 'public static function computeEligibleResaleItems(Database $db, bool $clearedOnly = false, ?array $reviewed = null): array'), 'planner signatures unchanged');
check(strpos($rsP, "return ['eligible' => [], 'blocked' => [], 'cleared' => array_values(array_filter(") < strpos($rsP, '$ageCtx = self::ageContext('), 'resale: the TSCA scope mode returns before any age work');
check(str_contains($bp, "\$ageCtx['scope'] ??= self::shippedScope(\$db);") && str_contains(fn_body($bp, 'private static function ageHold('), "\$ctx['failures'] ??= self::recentPublishFailures("),
    'shipments and failures are read once per planner call, only when something is over the age');
$ah = fn_body($bp, 'private static function ageHold(');
check(str_contains($ah, "self::ageRetryFailure(\$mine, self::missingLanguages(\$byLang, \$languages)['missing'] ?? [])"),
    'the hold counts only failures of languages at the current version (a failing completion never holds)');
$fz = fn_body($bp, 'private static function frozenPrivateLabelsOverAge(');
$fzSql = BP::frozenFirstSheetsSql(3);
check(substr_count($fzSql, 'SELECT') === 1 && !str_contains($fzSql, 'JOIN') && substr_count($fzSql, '?') === 3 && str_contains($fzSql, 'GROUP BY item_id, version'),
    'frozen private labels: one flat grouped query per chunk of items (no derived table MariaDB could split per item)');
check(substr_count($fz, 'SELECT') === 2 && !str_contains($fz, 'FROM (SELECT') && strpos($fz, 'if ($frozen === []) {') < strpos($fz, 'self::frozenFirstSheetsSql(')
    && strpos($fz, 'if ($over === []) {') < strpos($fz, 'FROM private_label_items i'), '... the documents are read only when an item is frozen, the details only when one is over the age');
check(strpos($fz, "\$ctx['scope'] ??= self::shippedScope(\$db);") > strpos($fz, 'self::isAgeDue($l[\'first_at\']'), '... and the shipments only then (nothing over the age: no shipment query)');
check(str_contains(fn_body($bp, 'public static function recentPublishFailures('), 'PublishFailureLog::available($db)'), 'the 24-hour retry is guarded (before migration 069: hourly, as stale products)');
check(str_contains(fn_body($bp, 'public static function recentPublishFailures('), "str_contains((string) \$r['language'], ',')"), 'a private-label failure never holds its finished good');
$bwi = fn_body($bp, 'public static function buildWorkItems(');
$skipAt = strpos($bwi, "if (\$companyPhoneError !== null && !empty(\$fg['age_due'])) {");
check($skipAt !== false && $skipAt < strpos($bwi, 'PrivateLabelItem::forFinishedGood((int) $fg[\'id\'], true)'), 'blank company phone: a due finished good emits nothing, not even private-label items (no hourly loop)');
check(substr_count($bwi, '] + $age;') === 4 && str_contains($bwi, 'self::privateLabelWorkItem($fg, $pli, $plSourceVersion, $plError) + $age;'),
    'age_due travels on base, alias and private-label items (finished goods and resale)');
$ci = fn_body($bp, 'private static function completionItems(');
check(str_contains($ci, "=== self::AGE_CHANGE_SUMMARY) {") && substr_count($ci, '+ $age;') === 3 && str_contains($ci, 'if (!$isResale) {'),
    'a stopped 2-year republish is completed as one (base, alias and private-label items carry age_due)');
$pg = fn_body($bp, 'public function page(');
check(str_contains($pg, "static fn (array \$fg): bool => \$companyPhoneError === null || empty(\$fg['age_due'])")
    && strpos($pg, '$companyPhoneError = ') < strpos($pg, '$plFgIds'), 'page: with a blank company phone, due products\' private labels are not counted (nothing is emitted for them)');
check(str_contains($bwi, "(\$resale['alias_representative'] ?? true) ? self::deduplicateAliasesByBaseCode("), 'resale alias items: only the alias representative (unchanged)');
check(str_contains($bp, "WHERE finished_good_id IS NOT NULL AND alias_id IS NOT NULL AND status = 'published' AND is_deleted = 0")
    && str_contains($bp, "WHERE raw_material_id IS NOT NULL AND finished_good_id IS NULL AND alias_id IS NOT NULL AND status = 'published' AND is_deleted = 0")
    && str_contains($ci, "WHERE alias_id IN (\" . implode(',', array_fill(0, count(\$next['ids']), '?')) . \") AND status = 'published' AND is_deleted = 0"),
    'alias completion leaves deleted sheets out (a deleted alias sheet is missing), over every member of the alias group');
check(str_contains(fn_body($bp, 'public static function missingLanguages('), "if ((int) (\$byLanguage[\$lang]['live'] ?? 0) < \$current) {"), 'a base language is missing unless a sheet that is not deleted is at the current version');

$wk = $src('scripts/publish-worker.php');
$pvf = fn_body($bp, 'public static function publishedVersionFor(');
check(str_contains($wk, "\$supRow = ['v' => \\SDS\\Controllers\\BulkPublishController::publishedVersionFor(\$item, \$db)];") && !str_contains($wk, 'FROM sds_versions')
    && substr_count($pvf, "AND status = 'published' AND is_deleted = 0\", [") === 2 && str_contains($pvf, "return \\SDS\\Services\\AliasPublisher::groupPublishedVersion((int) \$item['alias_id'], \$lang, \$db);")
    && str_contains(fn_body($src('src/Services/AliasPublisher.php'), 'public static function groupPublishedVersion('), "AND language = ? AND status = 'published' AND is_deleted = 0\","),
    'worker: a deleted sheet does not supersede (base, resale; alias over its group)');
check(str_contains($wk, "'change_summary'   => \$isResale ? \\SDS\\Services\\SDSReadinessService::BULK_RESALE_CHANGE_SUMMARY\n                : (\$ageDue ? \\SDS\\Controllers\\BulkPublishController::AGE_CHANGE_SUMMARY : 'Bulk publish'),"),
    'worker: resale keeps its change summary; finished goods and aliases say 2-year republish');
check(str_contains($wk, "\$ageDue ? \\SDS\\Controllers\\BulkPublishController::AGE_PL_CHANGE_SUMMARY : 'Bulk publish (private label)',") && str_contains($wk, "\$ageDue ? ['age_due' => true] : []"),
    'worker: private label change summary and audit data');
check(str_contains($wk, "\$auditAction = \$aliasId !== null ? 'bulk_publish_resale_alias' : 'bulk_publish_resale';") && str_contains($wk, "\$auditAction = \$aliasId !== null ? 'bulk_publish_alias' : 'bulk_publish';")
    && str_contains($wk, "\$auditData['age_due'] = true;"), 'worker: audit action names unchanged (purged by housekeeping), age_due in the data');
check(BP::AGE_CHANGE_SUMMARY === 'Bulk publish (2-year republish)' && BP::AGE_PL_CHANGE_SUMMARY === 'Bulk publish (private label, 2-year republish)'
    && \SDS\Services\SDSReadinessService::BULK_RESALE_CHANGE_SUMMARY === 'Bulk publish (resale)', 'change summaries');
check(\SDS\Services\HousekeepingService::AUDIT_PURGEABLE['sds_version'] === ['bulk_publish', 'bulk_publish_alias', 'bulk_publish_resale', 'bulk_publish_resale_alias', 'download'],
    'housekeeping still purges the bulk publish audit rows (2-year republishes included)');
$pub = $src('src/Services/PrivateLabelPublisher.php');
// Migration 077 (review fix, 2026-12-21): one more optional parameter after it, the read time of a raw material's data.
check(substr_count($pub, "string \$trigger,\n        array \$auditExtra = [],\n        ?string \$dataReadAt = null\n    ): array {") === 2 && str_contains($pub, "] + \$auditExtra, \$userId);"), 'private label publisher: optional audit data (no other caller changes)');

$runner = $src('cron/bulk-publish.php');
check(str_contains($runner, 'BulkPublishController::ageLogLines(') && str_contains($runner, '", {$ageItems} for the 2-year republish"'), 'runner: age log lines and the work-item count');
check(!str_contains($runner, 'age_due_count') && !str_contains($src('src/Services/BulkPublishQueue.php'), 'age_due'), 'no new job-row column: nothing new reaches markCompleted() (it has no allowlist)');
$statsAt    = (int) strpos($runner, '$stats = [');
$statsBlock = substr($runner, $statsAt, (int) strpos($runner, '];', $statsAt) - $statsAt);
preg_match_all("/'([a-z_]+)'\s*=>/", $statsBlock, $statsKeys);
check($statsKeys[1] === ['eligible_fg_count', 'eligible_resale_count', 'work_items_count', 'published_count', 'failed_count'], '... and $stats keeps its five keys', $statsKeys[1]);
check(array_map('basename', glob($basePath . '/migrations/07[4-9]_*.sql') ?: []) === ['074_alias_code_base.sql', '075_no_sds_items.sql', '076_spanish_label_lists.sql', '077_private_label_raw_materials.sql', '078_global_hazard_rules.sql', '079_label_private_label_archive.sql'], 'no migration of its own (074 is the pack extension list, 075 the No SDS required items, 2026-12-17; 076 the Mexico / South America label lists, 2026-12-18; 077 private label items made from a raw material, 2026-12-21; 078 global hazard rules, 2026-12-22; 079 private label GHS labels and archived templates, 2026-12-24)');

$ns = $src('src/Services/NotificationService.php');
check(str_contains($ns, "foreach (['rms', 'components', 'resale', 'age', 'needs', 'tsca', 'stot'] as \$k) {") && str_contains($ns, '$s[\'age\'] = self::ageSection(')
    && str_contains($ns, 'BulkPublishController::currentAgeReport($db),'), '2am email: the section goes to "Missing information" users');
$ageTry = substr($ns, (int) strpos($ns, '$s[\'age\'] = self::ageSection(') - 200, 600);
check(str_contains($ageTry, 'try {') && str_contains($ageTry, 'catch (\Throwable $e)'), '... and an error in it never stops the rest of the email');

$view = $src('src/Views/admin/bulk-publish.php');
check(str_contains($view, '<div class="card" id="age-republish"') && str_contains($view, 'Due for the 2-year republish (included above):')
    && str_contains($view, '"Auto-run Bulk SDS Publish after every CMS sync" is off') && str_contains($view, 'Until then a shipment of such an item is sent its current SDS.'),
    'Bulk SDS Publish page: due row, 2-year republish card, auto-publish-off note');
check(str_contains($view, 'Shipments are not imported or emailed automatically until it is turned back on.')
    && strpos($view, 'Shipments are not imported or emailed automatically') < strpos($view, 'Until then a shipment of such an item is sent its current SDS.'),
    '... with CMS sync off the box says nothing is emailed (cms-sync.php exits before auto-send), not that the current SDS is sent');
check(str_contains($view, "'Waiting for the company emergency phone (Admin Settings): these are not published until it is entered.")
    && str_contains($view, '<strong><?= e($agePeriod) ?> old or more</strong>'),
    '... the due list note says the rows wait for a blank company phone; the intro says "or more"');
check(str_contains($src('src/Views/admin/sds-versions.php'), 'When the deleted sheet is the English one, a customer who already had that version is sent it again with their next shipment. A Spanish, French or German sheet that bulk publish publishes again is not sent again. An alias sheet still missing a language when it ships is published again by the send itself, as a new version in every language, and is sent.'),
    'SDS Versions note: a deleted English sheet published again is re-sent at the same version; another language is not (sends compare the English sheet)');
check(str_contains($src('docs/operations.md'), 'When the deleted sheet is') && str_contains($src('docs/operations.md'), 'run. Count them first:') && str_contains($src('docs/operations.md'), 'publishes again is not sent again. An alias sheet still missing a language'), 'operations.md "Deleted sheets come back": the resend is for the English sheet only');
$bpc = $src('src/Controllers/BulkPublishController.php');
check(str_contains(fn_body($bpc, 'public static function computeEligibleResaleItems('), "'printed_code'         => sds_pack_code((string) \$c['internal_code']),")
    && str_contains(fn_body($bpc, 'public static function ageReport('), "(\$e['printed_code'] ?? \$e['base_code'])")
    && substr_count($view, "(\$b['printed_code'] ?? \$b['base_code'])") === 2,
    'resale entries carry the printed code: the 2-year card, the 2am email and the blocked resale list show it (base_code stays the key)');
check(str_contains($view, "e((string) (\$b['reason'] ?? ''))") && str_contains($view, 'unreviewed, or no composition') && str_contains($view, 'marked <strong>No SDS required</strong>'),
    'Bulk SDS Publish page: the existing texts other tests pin are kept');
$settings = $src('src/Views/admin/settings.php');
check(str_contains($settings, 'name="sds__max_sheet_age_months" min="0" max="1200" step="1" required') && str_contains($settings, 'Republish SDSs older than (months)') && str_contains($settings, '0 = off. Default 24.'),
    'Admin Settings: the period field (months, 0 = off)');
check(str_contains($src('config/config.example.php'), "'max_sheet_age_months'   => 24,"), 'config example: fallback key');
check(str_contains($src('src/Views/sds-review/index.php'), '(provided the current SDS is out of date or 2+ years old)'), 'SDS review: "or 2+ years old"');
check(str_contains($src('src/Views/admin/sds-versions.php'), 'treats a deleted sheet of a product\'s current version as missing')
    && str_contains($src('src/Views/admin/sds-versions.php'), 'Restore is refused for the deleted sheet'), 'Admin > SDS Versions: Delete says the language comes back, and Restore is then refused');
$adm = $src('src/Controllers/AdminController.php');
$rs  = fn_body($adm, 'public function restoreSdsVersion(');
check(strpos($rs, 'self::liveTwinOfDeletedSheet($db, (int) $id)') < strpos($rs, "\$db->update('sds_versions'") && str_contains($rs, "redirect('/admin/sds-versions');\n        }"),
    'Restore refuses a deleted sheet that bulk publish has published again (no two live sheets of one version)');
check(str_contains(fn_body($adm, 'public static function liveTwinOfDeletedSheet('), "l.finished_good_id <=> d.finished_good_id AND l.raw_material_id <=> d.raw_material_id AND l.alias_id <=> d.alias_id"),
    '... matched on product or resale item, alias, language and version');
check(str_contains($view, "are still published, except for products due only for the 2-year republish: those wait for the phone."), 'Bulk SDS Publish page: the blank-phone alert names the 2-year exception');
check(str_contains($view, "(!empty(\$companyPhoneError) ? \$totalPlItems : \$totalEligible + \$totalAliases + \$totalPlItems) * (int) \$langCount"),
    '... and with a blank phone the PDF total counts only the private label documents that are generated');
$ops = $src('docs/operations.md');
check(str_contains($ops, '## 2-year republish') && !str_contains($ops, 'A language retired on Admin → SDS Versions is not brought'), 'operations.md: the rule, and the retired-language sentence corrected');
$cl = $src('docs/post-update-checklist.md');
$r16 = strpos($cl, '### 3.8t Republish every 2 years (2026-12-17)');
check($r16 !== false && strpos($cl, '### 3.8r ') < $r16 && $r16 < strpos($cl, '### 3.9 Finish'), 'post-update checklist: 3.8t after 3.8r, before 3.9');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
