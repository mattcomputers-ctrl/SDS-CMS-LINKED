#!/usr/bin/env php
<?php
/**
 * alias-sheets-to-republish.php — the alias SDSs Bulk SDS Publish will
 * publish again because of the pack extension list, their version numbers
 * or a changed product (owner, 2026-12-17).
 * Read only: nothing is published or written.
 *
 * Each alias code is its own product, and its pack sizes share one SDS that
 * prints the code without the pack size (UV49-9800 for UV49-9800-50). Four
 * kinds of alias SDS are published again by the next Bulk SDS Publish run,
 * when the product can be published:
 *   source the alias code now points at another product in CMS: its newest
 *          SDS was made from the old product. That SDS is never sent; the
 *          alias gets an SDS of the product it points at now;
 *   new    an alias code that has no SDS of its own yet: until 2026-12-17 it
 *          shared the SDS of another alias of the same product (UV49-9800
 *          shared the UV49 SDS of UV49-8500), or the list changed;
 *   code   the alias's newest SDS prints another code than it should now
 *          (UV49 instead of UV49-8500, R1055-84 instead of R1055), judged by
 *          the name of the stored file;
 *   number the alias's newest SDS has a lower version number than an older
 *          SDS of the same alias code, or the same number as an SDS of
 *          another pack size of it (Y1711UV-3G v1 next to Y1711UV-50 v3 or
 *          v1: before 2026-12-17 each pack size was numbered on its own), or
 *          a number at or below that of an SDS of a product a pack size
 *          pointed at before (ZZ-3G v5 of the old product next to ZZ-50 v2),
 *          so a customer could get a lower number than before, or an older
 *          SDS in a language. It is published again at a number above all.
 * An alias that is sent before then is published again just before it is
 * sent (AliasPublisher::ensurePublished()). An alias whose code points at
 * nothing that can have an SDS is not listed: its shipments go to SDSs Not
 * Sent with the reason.
 *
 * Usage (from /var/www/sds-system):
 *   sudo -u www-data php scripts/alias-sheets-to-republish.php          # the list
 *   sudo -u www-data php scripts/alias-sheets-to-republish.php --count  # only the numbers
 *
 * Exit code: 0 = done, 1 = the database could not be read, 2 = unknown option.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SDS\Controllers\BulkPublishController;
use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\PackExtensions;

$args = array_slice($argv ?? [], 1);
$unknown = array_values(array_diff($args, ['--count', '--help', '-h']));
if ($unknown !== [] || in_array('--help', $args, true) || in_array('-h', $args, true)) {
    foreach ($unknown as $arg) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
    }
    $doc = (string) file_get_contents(__FILE__);
    if (preg_match('#/\*\*(.*?)\*/#s', $doc, $m)) {
        echo preg_replace('/^\s*\* ?/m', '', trim($m[1])) . "\n";
    }
    exit($unknown !== [] ? 2 : 0);
}
$countOnly = in_array('--count', $args, true);

try {
    new App();
    $db   = Database::getInstance();
    $plan = BulkPublishController::aliasRepublishAll($db);
    $ids  = [];
    foreach ($plan as $reps) {
        foreach ($reps as $id => $_) {
            $ids[] = (int) $id;
        }
    }
    $aliases = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
        foreach ($db->fetchAll('SELECT id, customer_code, description FROM aliases WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk) as $a) {
            $aliases[(int) $a['id']] = $a;
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Not listed: ' . $e->getMessage() . "\n");
    exit(1);
}

$counts = ['source' => 0, 'new' => 0, 'code' => 0, 'number' => 0];
$lines  = [];
foreach ($plan as $base => $reps) {
    foreach ($reps as $id => $why) {
        $counts[$why] = ($counts[$why] ?? 0) + 1;
        $a = $aliases[(int) $id] ?? ['customer_code' => '#' . $id, 'description' => ''];
        $lines[] = sprintf('  %-6s %-20s prints %-16s product %-12s %s', $why, (string) $a['customer_code'],
            PackExtensions::strip((string) $a['customer_code']), (string) $base, (string) $a['description']);
    }
}
sort($lines);
echo 'Alias SDSs to publish again: ' . count($lines) . ' (' . $counts['source'] . ' pointing at another product, ' . $counts['new'] . ' new, '
    . $counts['code'] . ' printing another code, ' . $counts['number'] . " numbered below or level with another SDS)\n";
if (!$countOnly) {
    echo implode("\n", $lines) . ($lines !== [] ? "\n" : '');
}
exit(0);
