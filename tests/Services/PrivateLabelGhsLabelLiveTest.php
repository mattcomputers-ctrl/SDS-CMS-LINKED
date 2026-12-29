#!/usr/bin/env php
<?php
/**
 * Private label GHS labels and archived label templates (owner, 2026-12-23;
 * migration 079) — live-DB test (needs config/config.php and migration 079).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZPLG*, templates
 * ZZPLG*) disappears at the end, also on failure, and the templates' default
 * and archived marks are as before. With real SQL it checks:
 *   a. migration 079: the column, recorded; its UPDATE run on a stock OL835
 *      row (field added), on one that already has the field, on one with a
 *      field in the bottom strip and on another template (all unchanged),
 *      and a second time (nothing changes);
 *   b. archive / restore: active(), getDefault(), the default moves to a
 *      template in use, restore() keeps the layout and the default;
 *   c. LabelController::privateLabelItemsOf(): a finished good's active
 *      items by manufacturer and code, frozen ones too, not the inactive
 *      one; none for another product, an unknown code or a customer code;
 *      a raw material's items found under any pack size of its code;
 *   d. PrivateLabelPublisher::aliasBlock(): an item named after a shared
 *      alias, and after the alias moved to another product.
 *
 * Run:
 *   sudo -u www-data php tests/Services/PrivateLabelGhsLabelLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\LabelController;
use SDS\Models\LabelTemplate;
use SDS\Services\PrivateLabelPublisher;

if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live-DB test)\n";
    exit(0);
}
new \SDS\Core\App();
\SDS\Services\SdsWordingStore::suspendForTests();   // the built-in texts, whatever the admin changed (080)
$db  = \SDS\Core\Database::getInstance();
$pdo = $db->getPdo();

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
        echo '       actual: ' . (is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
    }
}

if (!LabelTemplate::canArchive()) {
    echo "SKIP: migration 079 is not applied (label_templates.archived_at missing): run update.sh\n";
    exit(0);
}

$mig = str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/migrations/079_label_private_label_archive.sql'));
$from = (int) strpos($mig, 'UPDATE `label_templates`');
$update = substr($mig, $from, (int) strpos($mig, ';', $from) - $from);

$pdo->beginTransaction();
try {
    echo "a. Migration 079\n";
    check($db->fetch("SELECT 1 AS x FROM schema_migrations WHERE version = '079_label_private_label_archive'") !== null, 'recorded in schema_migrations');
    $stock = '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14},"statements":{"x":23,"y":15,"width":77,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}';
    $row = static fn(string $name, string $layout, int $default = 0): array => ['name' => $name, 'description' => 'ZZPLG', 'label_width' => 152.4, 'label_height' => 38.1, 'cols' => 1, 'rows' => 6,
        'margin_left' => 31.75, 'margin_top' => 17.4625, 'h_spacing' => 0, 'v_spacing' => 3.175, 'default_font_size' => 7, 'is_default' => $default, 'field_layout' => $layout];
    $layoutOf = static fn(int $id): array => (array) json_decode((string) $db->fetch('SELECT field_layout FROM label_templates WHERE id = ?', [$id])['field_layout'], true);
    // Real OL835 rows out of the way: the UPDATE below goes by name.
    $db->query("UPDATE label_templates SET name = CONCAT('ZZPLG-was-', id) WHERE name = 'OL835'");
    // label_templates.name may be unique: one OL835 row at a time.
    $cases = [
        'stock'    => [$stock, true],
        'has it'   => [substr($stock, 0, -1) . ',"private_label_item":{"x":5,"y":60,"width":50,"height":10}}', false],
        'occupied' => [str_replace('"height":22', '"height":41', $stock), false],
        'supplier at the bottom' => [substr($stock, 0, -1) . ',"supplier_info":{"x":0,"y":88,"width":100,"height":12}}', false],
    ];
    foreach ($cases as $case => [$layout, $added]) {
        $id = (int) $db->insert('label_templates', $row('OL835', $layout));
        $db->query($update);
        $after = $layoutOf($id);
        $want = (array) json_decode($layout, true) + ($added ? ['private_label_item' => ['x' => 0, 'y' => 82, 'width' => 100, 'height' => 18, 'font_size' => 10]] : []);
        ksort($after);
        ksort($want);
        check($after == $want, "OL835, {$case}: " . ($added ? 'the field is added, the rest unchanged' : 'unchanged'), $after);
        if ($added) {
            $db->query('UPDATE label_templates SET field_layout = JSON_SET(field_layout, \'$.private_label_item.y\', 83) WHERE id = ?', [$id]);
            $db->query($update);
            check((float) $layoutOf($id)['private_label_item']['y'] === 83.0, 'run again: a field moved in the editor stays where it is');
            check(LabelTemplate::hasPrivateLabelField((array) LabelTemplate::findById($id)), 'private labels print on it');
        }
        $db->query('DELETE FROM label_templates WHERE id = ?', [$id]);
    }
    $other = (int) $db->insert('label_templates', $row('ZZPLG-other', $stock));
    $db->query($update);
    check(!isset($layoutOf($other)['private_label_item']), 'another template: unchanged');

    echo "\nb. Archive and restore\n";
    $db->query('UPDATE label_templates SET archived_at = NULL');
    $aId = (int) $db->insert('label_templates', $row('ZZPLG-A', $stock));
    LabelTemplate::setDefault($aId);
    $ids = static fn(array $rows): array => array_map('intval', array_column($rows, 'id'));
    check((int) (LabelTemplate::getDefault()['id'] ?? 0) === $aId, 'the default to start with');
    LabelTemplate::archive($aId);
    $now = (array) LabelTemplate::findById($aId);
    check(LabelTemplate::isArchived($now) && empty($now['is_default']) && !in_array($aId, $ids(LabelTemplate::active()), true) && in_array($aId, $ids(LabelTemplate::all()), true),
        'archived: not offered, not the default, still there', $now);
    $def = LabelTemplate::getDefault();
    check($def !== null && !LabelTemplate::isArchived($def) && (int) $def['id'] !== $aId && (int) $db->fetch('SELECT COUNT(*) AS n FROM label_templates WHERE is_default = 1')['n'] === 1,
        'another template in use is now the one default', $def);
    LabelTemplate::restore($aId);
    $back = (array) LabelTemplate::findById($aId);
    check(!LabelTemplate::isArchived($back) && json_decode((string) $back['field_layout'], true) == json_decode($stock, true) && in_array($aId, $ids(LabelTemplate::active()), true)
        && (int) (LabelTemplate::getDefault()['id'] ?? 0) === (int) $def['id'], 'restored: offered again with its layout; the default stays', $back);
    foreach ($ids(LabelTemplate::all()) as $id) {
        LabelTemplate::archive($id);
    }
    check(LabelTemplate::active() === [] && LabelTemplate::getDefault() === null, 'all archived (the page refuses the last one): no default');
    LabelTemplate::restore($aId);
    check((int) (LabelTemplate::getDefault()['id'] ?? 0) === $aId, 'the first one restored becomes the default');

    echo "\nc. The private label items of a product\n";
    $m = new ReflectionMethod(LabelController::class, 'privateLabelItemsOf');
    $m->setAccessible(true);
    $codes = static fn(int $fgId, string $code = '', bool $rm = false): array => array_map(
        static fn(array $i): string => $i['manufacturer_name'] . '/' . PrivateLabelPublisher::resolveIdentity($i)['code'],
        $m->invoke(null, $fgId, $code, $rm)
    );
    $fg1 = (int) $db->insert('finished_goods', ['product_code' => 'ZZPLG1', 'description' => 'ZZPLG INK', 'family' => 'ZZ', 'is_active' => 1]);
    $fg2 = (int) $db->insert('finished_goods', ['product_code' => 'ZZPLG2', 'description' => 'ZZPLG INK 2', 'family' => 'ZZ', 'is_active' => 1]);
    $mB = (int) $db->insert('manufacturers', ['name' => 'ZZPLG Beta']);
    $mA = (int) $db->insert('manufacturers', ['name' => 'ZZPLG Alpha']);
    $add = static fn(array $d): int => (int) $db->insert('private_label_items', $d);
    $add(['manufacturer_id' => $mB, 'finished_good_id' => $fg1, 'custom_code' => 'B-1']);
    $add(['manufacturer_id' => $mA, 'finished_good_id' => $fg1, 'custom_code' => 'A-10']);
    $add(['manufacturer_id' => $mA, 'finished_good_id' => $fg1, 'custom_code' => 'A-2', 'auto_republish' => 0]);
    $add(['manufacturer_id' => $mA, 'finished_good_id' => $fg1, 'custom_code' => 'A-0', 'is_active' => 0]);
    check($codes($fg1) === ['ZZPLG Alpha/A-2', 'ZZPLG Alpha/A-10', 'ZZPLG Beta/B-1'], 'finished good: by manufacturer, then code; the frozen one too, not the inactive one', $codes($fg1));
    check($codes($fg2) === [] && $codes(0) === [] && $codes(0, 'ZZPLG-UNKNOWN') === [], 'none for another product, no product or an unknown code');
    $rmA = (int) $db->insert('raw_materials', ['internal_code' => 'ZZPLGRM-20', 'supplier' => 'ZZ', 'supplier_product_name' => 'ZZ OIL']);
    $rmB = (int) $db->insert('raw_materials', ['internal_code' => 'ZZPLGRM-55', 'supplier' => 'ZZ', 'supplier_product_name' => 'ZZ OIL']);
    $add(['manufacturer_id' => $mA, 'raw_material_id' => $rmB, 'custom_code' => 'OIL-55']);
    $add(['manufacturer_id' => $mB, 'raw_material_id' => $rmA, 'custom_code' => 'OIL-20']);
    foreach (['ZZPLGRM', 'ZZPLGRM-20', 'ZZPLGRM-55'] as $code) {
        check($codes(0, $code, true) === ['ZZPLG Alpha/OIL-55', 'ZZPLG Beta/OIL-20'], "raw material, asked for as {$code}: the items of both pack sizes", $codes(0, $code, true));
    }
    $db->insert('aliases', ['customer_code' => 'ZZPLGCUST', 'internal_code' => 'ZZPLG1', 'internal_code_base' => 'ZZPLG1']);
    check($codes(0, 'ZZPLGCUST') === [], 'a customer code (alias): none');

    echo "\nd. A shared alias that moves\n";
    $aliasId = (int) $db->fetch("SELECT id FROM aliases WHERE customer_code = 'ZZPLGCUST'")['id'];
    $itemId = $add(['manufacturer_id' => $mB, 'finished_good_id' => $fg1, 'alias_id' => $aliasId]);
    $block = static fn(): ?string => PrivateLabelPublisher::aliasBlock((array) \SDS\Models\PrivateLabelItem::findById($itemId));
    check($block() === null, 'the product\'s own alias: printed', $block());
    $db->query("UPDATE aliases SET internal_code = 'ZZPLG2', internal_code_base = 'ZZPLG2' WHERE id = ?", [$aliasId]);
    check($block() === 'Shared alias ZZPLGCUST no longer belongs to ZZPLG1', 'moved to another product: refused', $block());
    check(PrivateLabelPublisher::aliasBlock(['alias_id' => null, 'finished_good_id' => $fg1]) === null, 'an item with its own code: never');
} catch (\Throwable $e) {
    $failures++;
    echo '  FAIL ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
check((int) $db->fetch("SELECT (SELECT COUNT(*) FROM finished_goods WHERE product_code LIKE 'ZZPLG%') + (SELECT COUNT(*) FROM label_templates WHERE name LIKE 'ZZPLG%') AS n")['n'] === 0, 'rolled back');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
