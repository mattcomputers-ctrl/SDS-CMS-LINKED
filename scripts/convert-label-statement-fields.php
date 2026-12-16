#!/usr/bin/env php
<?php
/**
 * convert-label-statement-fields.php — one "Hazard & Precautionary
 * Statements" field on every label template that can have one (owner,
 * 2026-12-15: "Shouldn't it just be one field?").
 *
 * GHS labels print the hazard and precautionary statements as one area. A
 * template made before then has two fields for them. This script puts one
 * Statements field over both (the rectangle around the two), using
 * LabelTemplate::mergeStatementFields(), the rule labels print with. A
 * template where another field is in the way (it lies between the two, or
 * its line, such as the lot number, would run under the merged field) keeps
 * its two fields; they still print as one area, hazard field first.
 *
 * Usage (from /var/www/sds-system):
 *   sudo -u www-data php scripts/convert-label-statement-fields.php           # dry run: what would change
 *   sudo -u www-data php scripts/convert-label-statement-fields.php --apply   # write label_templates.field_layout
 *
 * One line per template: "converted", "kept two fields: <field> in the
 * way" or "nothing to do". Safe to run again: a converted template has
 * nothing to do. update.sh (Step 8b) and the installers run it with --apply.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\LabelTemplate;

$args = array_slice($argv ?? [], 1);
if (in_array('--help', $args, true) || in_array('-h', $args, true) || array_diff($args, ['--apply']) !== []) {
    $unknown = array_values(array_diff($args, ['--apply', '--help', '-h']));
    foreach ($unknown as $arg) {
        fwrite(STDERR, "Unknown option: {$arg}\n");
    }
    $doc = (string) file_get_contents(__FILE__);
    if (preg_match('#/\*\*(.*?)\*/#s', $doc, $m)) {
        echo preg_replace('/^\s*\* ?/m', '', trim($m[1])) . "\n";
    }
    exit($unknown !== [] ? 2 : 0);
}
$apply = in_array('--apply', $args, true);

try {
    new App();
    $db = Database::getInstance();
    $templates = $db->fetchAll('SELECT id, name, label_width, label_height, field_layout FROM label_templates ORDER BY id');
} catch (\Throwable $e) {
    fwrite(STDERR, 'Label templates could not be read: ' . $e->getMessage() . "\n");
    exit(1);
}

echo $apply ? "Label templates: one Hazard & Precautionary Statements field.\n"
            : "Dry run (nothing is written; run with --apply to write).\n";

$names = LabelTemplate::fieldTypes() + LabelTemplate::legacyFieldTypes();
$counts = ['converted' => 0, 'kept' => 0, 'nothing' => 0];
foreach ($templates as $t) {
    $label = '#' . $t['id'] . ' ' . $t['name'];
    $layout = LabelTemplate::mergeStatementFields($t);
    if ($layout !== null) {
        $s = $layout['statements'];
        $where = sprintf('x %s, y %s, width %s, height %s', $s['x'], $s['y'], $s['width'], $s['height']);
        if ($apply) {
            try {
                $db->update('label_templates', ['field_layout' => json_encode($layout)], 'id = ?', [(int) $t['id']]);
            } catch (\Throwable $e) {
                fwrite(STDERR, "{$label}: not written: " . $e->getMessage() . "\n");
                exit(1);
            }
        }
        echo "{$label}: converted (Statements field at {$where})\n";
        $counts['converted']++;
        continue;
    }
    $between = LabelTemplate::statementFieldsBlockers($t);
    if ($between !== []) {
        $what = implode(', ', array_map(static fn(string $k): string => $names[$k] ?? $k, $between));
        echo "{$label}: kept two fields: {$what} in the way\n";
        $counts['kept']++;
        continue;
    }
    echo "{$label}: nothing to do\n";
    $counts['nothing']++;
}

printf("%s%d converted, %d kept two fields, %d nothing to do.\n",
    $apply ? '' : 'Dry run: ', $counts['converted'], $counts['kept'], $counts['nothing']);
exit(0);
