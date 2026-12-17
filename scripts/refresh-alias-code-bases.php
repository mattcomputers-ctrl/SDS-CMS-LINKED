#!/usr/bin/env php
<?php
/**
 * refresh-alias-code-bases.php — every alias's code without its pack size
 * (aliases.customer_code_base, migration 074), worked out again with the
 * pack extension list on Admin > Settings (PackExtensions::strip()).
 *
 * An alias group, the aliases that share one SDS, is one internal product
 * and one customer_code_base: the pack sizes of one alias code (owner,
 * 2026-12-17). The CMS sync and Admin > Settings keep the column current;
 * migration 074 fills it with the same rule in SQL. update.sh runs this
 * script after the migrations so the PHP rule is the one that counts. Safe
 * to run again: an alias that is already right is not written.
 *
 * Usage (from /var/www/sds-system):
 *   sudo -u www-data php scripts/refresh-alias-code-bases.php             # write the changes
 *   sudo -u www-data php scripts/refresh-alias-code-bases.php --dry-run   # only show what would change
 *
 * Prints how many aliases were checked and changed, and up to 20 changes.
 * Exit code: 0 = done, 1 = the aliases could not be read or written, 2 = unknown option.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\PackExtensions;

$args = array_slice($argv ?? [], 1);
$unknown = array_values(array_diff($args, ['--dry-run', '--help', '-h']));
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
$dryRun = in_array('--dry-run', $args, true);

try {
    new App();
    $db = Database::getInstance();
    if ($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND COLUMN_NAME = 'customer_code_base'") === null) {
        fwrite(STDERR, "aliases.customer_code_base is missing: run the migrations first (migration 074).\n");
        exit(1);
    }
    $list   = PackExtensions::list($db);
    $result = PackExtensions::refreshAliasBases($db, $list, $dryRun);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Alias codes not refreshed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo ($dryRun ? "Dry run (nothing is written).\n" : '')
    . 'Pack extensions: ' . ($list === [] ? '(none)' : implode(' ', $list)) . "\n"
    . 'Aliases checked: ' . $result['checked'] . ', ' . ($dryRun ? 'would change: ' : 'changed: ') . $result['changed'] . "\n";
foreach ($result['examples'] as $c) {
    echo '  ' . $c['code'] . ': ' . ($c['from'] === '' ? '(blank)' : $c['from']) . ' -> ' . $c['to'] . "\n";
}
if ($result['changed'] > count($result['examples'])) {
    echo '  ... and ' . ($result['changed'] - count($result['examples'])) . " more\n";
}
exit(0);
