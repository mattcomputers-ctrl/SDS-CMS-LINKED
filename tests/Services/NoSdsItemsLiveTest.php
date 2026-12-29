#!/usr/bin/env php
<?php
/**
 * "No SDS required" for any shipped item (owner, 2026-12-17; migration 075)
 * — live-DB test (needs config/config.php)
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZNS*, customer
 * ZZNSCUST) and every change it makes disappear at the end, also on
 * failure, and other sessions never see them. Shipments not yet examined by
 * auto-send are set aside inside the transaction, so only the test's own
 * shipments are examined and nothing is emailed. With real SQL it checks:
 *   - target(): packaging -> the list; a raw material's code -> its flag; a
 *     product with a formula (its code, a pack code, an alias of it, a
 *     private label custom code of it, the code before the first hyphen of
 *     a product code with a hyphen: ZZNSHF for ZZNSHF-50) -> refused; one
 *     of our products without a formula -> refused, unless a raw material
 *     shares its base; targets() and resolveProductCodes() (the page's
 *     batch) give what target() and resolveProductCode() give one by one;
 *   - marking from an SDSs Not Sent row: packaging goes on the list (key =
 *     code before the first hyphen, audited), its pending rows (pack codes
 *     and an alias of it) are dismissed at once with "Dismissed: no SDS
 *     required. Was: ...", other rows stay; marking again changes nothing;
 *     a raw material gets its own flag (audited sds_not_required_set) and
 *     goes nowhere else; a formula product is refused and a list row for it
 *     is ignored when read;
 *   - the explanations say "No SDS required"; the Re-check leaves marked
 *     rows out; the SDS Not Sent email's rows (notSentRows()) and the 2am
 *     email's unsent section do not count them; Send all on SDSs Not Sent
 *     (sendRows()) dismisses a marked row and sends nothing;
 *   - auto-send queues nothing for a marked item (pack code, alias, raw
 *     material) and still queues an unknown unmarked item; every line is
 *     marked examined;
 *   - the HAP/VOC report, the shipped-SDS ZIP plan (_MISSING_ITEMS.csv),
 *     the Ross report's consumption and the Prop 65 report leave the marked
 *     items out and keep the unknown one; Prop 65 Lookup says an alias of a
 *     marked item is No SDS required;
 *   - a list row for a product (ZZNSHF, whose ZZNSHF-50 has a formula; a
 *     product without a formula) is ignored when read: its rows stay, its
 *     report lines stay;
 *   - the Order History box (OrderHistoryFilter with the real marks and
 *     itemBases()): the marked pack code, alias and raw material and a
 *     Packaging line are left out; an unmarked raw material, a product and
 *     a list row for a product are kept;
 *   - unmarking: a new shipment is queued again; past lines are not;
 *   - removing a raw material's mark from the list page
 *     (RawMaterialController::clearNoSdsRequired(), owner 2026-12-17): the
 *     page lists flagged raw materials with list entries (note and date of
 *     the mark, resale, the first raw material of the base); admins have
 *     the permission, a user without it does not; the flag is cleared and
 *     audited sds_not_required_cleared; clearing again changes nothing; a
 *     new shipment is queued again, past lines are not; a raw material
 *     whose base is still marked by the first raw material says so; a
 *     resale raw material with no composition and no review (ZZNSRM1) is
 *     not said to be "published and sent as normal" (confirm box and
 *     message), and its new shipment is held ("Held: ..."); one that is
 *     reviewed with a composition (ZZNSRM4, an alias representative) is,
 *     and bulk publish agrees.
 *
 * Run:
 *   sudo -u www-data php tests/Services/NoSdsItemsLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\NoSdsItemsController;
use SDS\Controllers\RawMaterialController;
use SDS\Services\NoSdsItems;
use SDS\Services\OrderHistoryFilter;
use SDS\Services\PermissionService;

if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live-DB test)\n";
    exit(0);
}
new \SDS\Core\App();
\SDS\Services\GlobalHazardRuleStore::suspendForTests(); // global hazard rules (078): rules active in production never change these fixtures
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
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}

NoSdsItems::resetCache();
if (!NoSdsItems::available($db)) {
    echo "SKIP: table no_sds_items missing (migration 075 not run)\n";
    exit(0);
}
foreach (['shipment_detail', 'sds_send_queue', 'customers'] as $t) {
    if ($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?", [$t]) === null) {
        echo "SKIP: table {$t} missing (migrations not run)\n";
        exit(0);
    }
}
if (!\SDS\Models\RawMaterial::hasSdsNotRequiredColumn($db) || !\SDS\Services\SendQueueCheck::available($db)) {
    echo "SKIP: migrations 064 / 071 not run\n";
    exit(0);
}
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM customers WHERE ship_to = 'ZZNSCUST'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM no_sds_items WHERE item_key LIKE 'ZZNS%'")['n'] ?? 0) > 0) {
    echo "SKIP: ZZNS test rows already exist\n";
    exit(0);
}

$ago = static fn (string $rel): string => (new \DateTimeImmutable('@' . time()))->modify($rel)->format('Y-m-d H:i:s');
$d1 = $ago('-20 days');
$d2 = $ago('-10 days');
$d3 = $ago('-2 days');

/** Run auto-send's Phase A (processUnsentShipments) on a fresh service: what the hourly run does, without the retry. */
$examine = static function (): array {
    $results = ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'errors' => [], 'retried' => 0, 'held' => 0, 'deferred' => null, 'notified' => 0];
    $m = new ReflectionMethod(\SDS\Services\SDSAutoSendService::class, 'processUnsentShipments');
    $m->setAccessible(true);
    $args = [&$results];
    $m->invokeArgs(new \SDS\Services\SDSAutoSendService(), $args);
    return $results;
};
$report = static function (string $method, array $args = []) {
    $m = new ReflectionMethod(\SDS\Controllers\ReportController::class, $method);
    $m->setAccessible(true);
    return $m->invokeArgs(new \SDS\Controllers\ReportController(), $args);
};

$pdo->beginTransaction();
try {
    // Only the test's shipments are examined (the rest set aside inside the transaction).
    $db->query("UPDATE shipment_detail SET sds_processed_at = ? WHERE sds_processed_at IS NULL", [date('Y-m-d H:i:s')]);

    $cust = (int) $db->insert('customers', ['ship_to' => 'ZZNSCUST', 'ship_to_name' => 'ZZNS Test Customer', 'regulatory_email' => 'zzns@example.test',
        'is_active' => 1, 'sds_send_mode' => 'osha', 'sds_languages' => 'en', 'sds_send_active_since' => '2020-01-01']);
    $rmId = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRM1', 'supplier_product_name' => 'ZZNS colour guide']);
    $rmChem = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRMC', 'supplier_product_name' => 'ZZNS resin']);
    $fgId = (int) $db->insert('finished_goods', ['product_code' => 'ZZNSFG1', 'is_active' => 1]);
    $fId  = (int) $db->insert('formulas', ['finished_good_id' => $fgId, 'is_current' => 1]);
    $db->insert('formula_lines', ['formula_id' => $fId, 'raw_material_id' => $rmChem, 'pct' => 100]);
    $db->insert('aliases', ['customer_code' => 'ZZNSALIAS-5', 'internal_code' => 'ZZNSPAIL-1', 'internal_code_base' => 'ZZNSPAIL']);
    $db->insert('aliases', ['customer_code' => 'ZZNSCFG-5', 'internal_code' => 'ZZNSFG1-5', 'internal_code_base' => 'ZZNSFG1']);

    $queue = static function (string $itemCode, ?string $itemName, string $date, string $reason) use ($db, $cust): int {
        return (int) $db->insert('sds_send_queue', ['customer_id' => $cust, 'ship_to' => 'ZZNSCUST', 'ship_to_name' => 'ZZNS Test Customer',
            'shipment_date' => $date, 'item_code' => $itemCode, 'item_name' => $itemName, 'item_description' => 'ZZNS item', 'reason' => $reason]);
    };
    $row = static fn (int $id): array => $db->fetch("SELECT status, reason FROM sds_send_queue WHERE id = ?", [$id]) ?? [];
    $notFound = "Product not found in system — 'X' could not be resolved to a finished good";
    $qPail1 = $queue('ZZNSPAIL-50', null, $d1, $notFound);
    $qPail2 = $queue('ZZNSPAIL', null, $d2, $notFound);
    $qAlias = $queue('ZZNSPAIL-1', 'ZZNSALIAS-5', $d2, $notFound);
    $qRm    = $queue('ZZNSRM1-5', null, $d1, 'SDS not published for ZZNSRM1');
    $qUnk   = $queue('ZZNSUNK-1', null, $d1, $notFound);
    $qFg    = $queue('ZZNSFG1-50', null, $d1, 'SDS not published');

    $cs = 980000000 + random_int(0, 9000000);
    $ship = static function (string $itemCode, ?string $itemName, string $date, float $qty) use ($db, &$cs): int {
        return (int) $db->insert('shipment_detail', ['item_code' => $itemCode, 'item_name' => $itemName, 'date_shipped' => $date,
            'ship_to' => 'ZZNSCUST', 'ship_to_name' => 'ZZNS Test Customer', 'bill_to' => 'ZZNSCUST',
            'item_description' => 'ZZNS ' . $itemCode, 'qty_shipped' => $qty, 'cms_changeset' => $cs++]);
    };

    echo "target(): what the button does\n";
    $t = NoSdsItems::target($db, 'ZZNSPAIL-50');
    check($t['kind'] === NoSdsItems::KIND_ITEM && $t['key'] === 'ZZNSPAIL', 'packaging: the list, key ZZNSPAIL', $t);
    $t = NoSdsItems::target($db, 'ZZNSALIAS-5');
    check($t['kind'] === NoSdsItems::KIND_ITEM && $t['key'] === 'ZZNSPAIL', 'an alias of it: the same key', $t);
    $t = NoSdsItems::target($db, 'ZZNSRM1-5');
    check($t['kind'] === NoSdsItems::KIND_RAW_MATERIAL && $t['rm_id'] === $rmId, 'a raw material pack code: the raw material\'s own flag', $t);
    $mfg = (int) $db->insert('manufacturers', ['name' => 'ZZNS Private Label Co', 'emergency_phone' => '800-555-0199']);
    $db->insert('private_label_items', ['manufacturer_id' => $mfg, 'finished_good_id' => $fgId, 'custom_code' => 'ZZNSPLC', 'is_active' => 1, 'auto_republish' => 1]);
    foreach (['ZZNSFG1', 'ZZNSFG1-50', 'ZZNSCFG-5', 'ZZNSPLC-5'] as $c) {
        $t = NoSdsItems::target($db, $c);
        check($t['kind'] === NoSdsItems::KIND_FORMULA && $t['formula'] === 'ZZNSFG1', "{$c}: a product with a formula is refused (its code, a pack code, an alias, a private label code)", $t);
    }
    // A product whose own code has a hyphen (CMS E6391-50, recipe E6391-50.01): its key is ZZNSHF.
    $hfId = (int) $db->insert('finished_goods', ['product_code' => 'ZZNSHF-50', 'is_active' => 1]);
    $hfF  = (int) $db->insert('formulas', ['finished_good_id' => $hfId, 'is_current' => 1]);
    $db->insert('formula_lines', ['formula_id' => $hfF, 'raw_material_id' => $rmChem, 'pct' => 100]);
    foreach (['ZZNSHF-50', 'ZZNSHF', 'ZZNSHF-50-10'] as $c) {
        $t = NoSdsItems::target($db, $c);
        check($t['kind'] === NoSdsItems::KIND_FORMULA && $t['formula'] === 'ZZNSHF-50', "{$c}: refused, ZZNSHF-50 has a formula (was: the list under ZZNSHF, which hid ZZNSHF-50)", $t);
    }
    // One of our products without a formula: its shipments are held for bulk publish, so it is refused.
    $db->insert('finished_goods', ['product_code' => 'ZZNSNF', 'is_active' => 1]);
    $t = NoSdsItems::target($db, 'ZZNSNF-5');
    check($t['kind'] === NoSdsItems::KIND_PRODUCT && $t['product'] === 'ZZNSNF', 'ZZNSNF-5: one of our products without a formula is refused', $t);
    $mNf = NoSdsItemsController::mark($db, 'ZZNSNF-5');
    check(!$mNf['ok'] && $mNf['message'] === 'ZZNSNF-5 was not marked: ZZNSNF is one of our products, so it needs an SDS.'
        && $db->fetch("SELECT id FROM no_sds_items WHERE item_key = 'ZZNSNF'") === null, 'mark(): refused with the reason, nothing written', $mNf);
    // ... unless a raw material shares its base: the senders send that raw material (resale), so its flag is set.
    $db->insert('finished_goods', ['product_code' => 'ZZNSNR', 'is_active' => 1]);
    $nrRm = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSNR-1', 'supplier_product_name' => 'ZZNS resale lid']);
    $t = NoSdsItems::target($db, 'ZZNSNR-5');
    check($t['kind'] === NoSdsItems::KIND_RAW_MATERIAL && $t['rm_id'] === $nrRm, 'ZZNSNR-5: a product without a formula that a raw material shares: that raw material\'s flag', $t);
    // The page's batch: the same answers, the same resolution, as one by one.
    $db->insert('aliases', ['customer_code' => 'ZZNSSTRIP', 'internal_code' => 'ZZNSPAIL-1', 'internal_code_base' => 'ZZNSPAIL']);
    $codesB = ['ZZNSPAIL-50', 'zznsalias-5', 'ZZNSALIAS-5', 'ZZNSRM1-5', 'ZZNSFG1-50', 'ZZNSCFG-5', 'ZZNSPLC-5', 'ZZNSHF-50-10', 'ZZNSNF-5', 'ZZNSNR-5',
               'ZZNSUNK-1', 'ZZNSSTRIP-9', 'ZZNSSTRIP', '3.5GP LID', '', '-5'];
    $batch = NoSdsItems::targets($db, $codesB);
    $one = [];
    foreach ($codesB as $c) {
        $one[$c] = NoSdsItems::target($db, $c);
    }
    check($batch === $one, 'targets() gives every code what target() gives it alone', array_keys(array_filter($codesB, static fn ($c) => ($batch[$c] ?? null) !== $one[$c])));
    $resB = \SDS\Services\SDSAutoSendService::resolveProductCodes($db, $codesB);
    $resOne = [];
    foreach ($codesB as $c) {
        $resOne[$c] = \SDS\Services\SDSAutoSendService::resolveProductCode($db, $c);
    }
    check($resB === $resOne && $resB['ZZNSSTRIP-9'] === 'ZZNSPAIL' && $resB['zznsalias-5'] === 'ZZNSPAIL' && $resB['ZZNSFG1-50'] === 'ZZNSFG1' && $resB['ZZNSUNK-1'] === null,
        'resolveProductCodes() gives what resolveProductCode() gives (an alias, any case; a product; the stripped code as an alias; nothing)', [$resB, $resOne]);

    echo "\nBefore marking\n";
    $x0 = new \SDS\Services\NotSentExplainer($db);
    $r0 = $x0->explainQueueRow(['item_code' => 'ZZNSPAIL-50', 'item_name' => null, 'reason' => $notFound]);
    check(!str_contains(implode(' ', $r0), 'No SDS required'), 'the explanation is the usual "not found"', $r0);

    echo "\nMark from an SDSs Not Sent row: packaging -> the list\n";
    $auditBefore = (int) ($db->fetch("SELECT COUNT(*) AS n FROM audit_log WHERE entity_type = 'no_sds_item' AND entity_id = 'ZZNSPAIL'")['n'] ?? 0);
    $m = NoSdsItemsController::mark($db, 'ZZNSPAIL-50', '', 'ZZNS 5 lb pail');
    check($m['ok'] && $m['kind'] === NoSdsItems::KIND_ITEM && $m['cleared'] === 3, 'marked; 3 rows cleared (two pack codes and the alias)', $m);
    check($m['message'] === 'Marked ZZNSPAIL-50 No SDS required (it covers ZZNSPAIL and its pack sizes); 3 rows cleared.', 'flash: "Marked ... No SDS required; N rows cleared."', $m['message']);
    $list = $db->fetch("SELECT * FROM no_sds_items WHERE item_key = 'ZZNSPAIL'");
    check($list !== null && $list['item_code'] === 'ZZNSPAIL-50' && $list['description'] === 'ZZNS 5 lb pail' && $list['note'] === null, 'list row: code as shipped, key, description', $list);
    check((int) ($db->fetch("SELECT COUNT(*) AS n FROM audit_log WHERE entity_type = 'no_sds_item' AND entity_id = 'ZZNSPAIL' AND action = 'no_sds_item_added'")['n'] ?? 0) === $auditBefore + 1, 'audited: no_sds_item_added');
    foreach (['pack code -50' => $qPail1, 'bare code' => $qPail2, 'alias' => $qAlias] as $how => $id) {
        $r = $row($id);
        check(($r['status'] ?? '') === 'dismissed' && str_starts_with((string) $r['reason'], 'Dismissed: no SDS required. Was: Product not found'), "row of the {$how}: dismissed with the old reason kept", $r);
    }
    foreach (['raw material' => $qRm, 'unknown item' => $qUnk, 'formula product' => $qFg] as $how => $id) {
        check(($row($id)['status'] ?? '') === 'pending', "row of the {$how}: still pending");
    }
    check(isset(NoSdsItems::bases($db)['ZZNSPAIL']) && !isset(NoSdsItems::bases($db)['ZZNSUNK']), 'bases(): ZZNSPAIL in, the unknown item not');

    $m2 = NoSdsItemsController::mark($db, 'ZZNSPAIL', 'again');
    check($m2['ok'] && $m2['kind'] === NoSdsItems::KIND_MARKED && $m2['cleared'] === 0 && str_contains($m2['message'], 'is already marked No SDS required'), 'marking again: already marked, nothing cleared', $m2);
    check((int) ($db->fetch("SELECT COUNT(*) AS n FROM no_sds_items WHERE item_key = 'ZZNSPAIL'")['n'] ?? 0) === 1
        && (int) ($db->fetch("SELECT COUNT(*) AS n FROM audit_log WHERE entity_type = 'no_sds_item' AND entity_id = 'ZZNSPAIL' AND action = 'no_sds_item_added'")['n'] ?? 0) === $auditBefore + 1,
        'one list row, one audit entry');

    echo "\nMark from a row: a raw material -> its own flag\n";
    $m3 = NoSdsItemsController::mark($db, 'ZZNSRM1-5');
    $rm = $db->fetch("SELECT sds_not_required FROM raw_materials WHERE id = ?", [$rmId]);
    check($m3['ok'] && $m3['kind'] === NoSdsItems::KIND_RAW_MATERIAL && (int) ($rm['sds_not_required'] ?? 0) === 1, 'the raw material is flagged', [$m3, $rm]);
    check(str_starts_with($m3['message'], 'Marked raw material ZZNSRM1 No SDS required (it covers ZZNSRM1 and its pack sizes); ') && $m3['cleared'] >= 1, 'flash names the raw material', $m3['message']);
    check($db->fetch("SELECT id FROM audit_log WHERE entity_type = 'raw_material' AND entity_id = ? AND action = 'sds_not_required_set'", [(string) $rmId]) !== null, 'audited with the flag\'s own action (sds_not_required_set)');
    check($db->fetch("SELECT id FROM no_sds_items WHERE item_key = 'ZZNSRM1'") === null, 'not on the list');
    check(($row($qRm)['status'] ?? '') === 'dismissed' && ($row($qUnk)['status'] ?? '') === 'pending', 'its row dismissed; the unknown item\'s row still pending');

    echo "\nA product with a formula cannot be marked\n";
    $m4 = NoSdsItemsController::mark($db, 'ZZNSFG1-50');
    check(!$m4['ok'] && $m4['kind'] === NoSdsItems::KIND_FORMULA && $m4['message'] === 'ZZNSFG1-50 was not marked: ZZNSFG1 is a product with a formula, so it needs an SDS.', 'refused with the reason', $m4);
    check($db->fetch("SELECT id FROM no_sds_items WHERE item_key = 'ZZNSFG1'") === null && ($row($qFg)['status'] ?? '') === 'pending', 'nothing written; its row still pending');
    $db->insert('no_sds_items', ['item_code' => 'ZZNSFG1', 'item_key' => 'ZZNSFG1', 'created_at' => date('Y-m-d H:i:s')]);   // e.g. a key that got a formula later
    check(!isset(NoSdsItems::listKeys($db)['ZZNSFG1']) && !isset(NoSdsItems::bases($db)['ZZNSFG1']), 'a list row for a formula product is ignored when read');
    check(\SDS\Services\SDSAutoSendService::dismissNotRequiredPending($db) >= 0 && ($row($qFg)['status'] ?? '') === 'pending', 'its rows are never dismissed');
    // List rows written before these refusals (or a product made later): ZZNSHF (ZZNSHF-50 has a formula), ZZNSNF (a product without one).
    $qHf = $queue('ZZNSHF-50', null, $d1, 'SDS not published for ZZNSHF-50');
    $qNf = $queue('ZZNSNF-5', null, $d1, 'Held: bulk publish cannot publish ZZNSNF (it has no current formula)');
    foreach (['ZZNSHF-50-10' => 'ZZNSHF', 'ZZNSNF' => 'ZZNSNF'] as $ic => $ik) {   // IGNORE: a wrong mark above may have added it
        $db->query("INSERT IGNORE INTO no_sds_items (item_code, item_key, created_at) VALUES (?, ?, ?)", [$ic, $ik, date('Y-m-d H:i:s')]);
    }
    $keysNow = NoSdsItems::listKeys($db);
    check(!isset($keysNow['ZZNSHF']) && !isset($keysNow['ZZNSNF']) && isset($keysNow['ZZNSPAIL']), 'list rows for ZZNSHF and ZZNSNF are ignored when read; ZZNSPAIL is not', array_keys($keysNow));
    $allNow = [];
    foreach (NoSdsItems::all($db) as $it) {
        $allNow[$it['item_key']] = [$it['formula_product'], $it['own_product']];
    }
    check(($allNow['ZZNSHF'] ?? null) === ['ZZNSHF-50', null] && ($allNow['ZZNSNF'] ?? null) === [null, 'ZZNSNF'] && ($allNow['ZZNSPAIL'] ?? null) === [null, null],
        'the list page marks them "Ignored" with the product', $allNow);
    $db->query("UPDATE raw_materials SET sds_not_required = 1 WHERE id = ?", [(int) $db->insert('raw_materials', ['internal_code' => 'ZZNSHF-9', 'supplier_product_name' => 'ZZNS same base'])]);
    check(!isset(\SDS\Models\RawMaterial::sdsNotRequiredBases($db)['ZZNSHF']), 'a raw material flag on base ZZNSHF is ignored too (ZZNSHF-50 has a formula)');
    \SDS\Services\SDSAutoSendService::dismissNotRequiredPending($db);
    check(($row($qHf)['status'] ?? '') === 'pending' && ($row($qNf)['status'] ?? '') === 'pending', 'their rows are never dismissed', [$row($qHf), $row($qNf)]);
    $hfShip = (int) $db->insert('shipment_detail', ['item_code' => 'ZZNSHF-50', 'item_name' => null, 'date_shipped' => $d1, 'ship_to' => 'ZZNSCUST', 'ship_to_name' => 'ZZNS Test Customer',
        'bill_to' => 'ZZNSCUST', 'item_description' => 'ZZNS ZZNSHF-50', 'qty_shipped' => 200, 'cms_changeset' => 970000000 + random_int(0, 9000000), 'sds_processed_at' => date('Y-m-d H:i:s')]);
    [, , , $ignoredHf] = $report('planShippedItems', [$db->fetchAll("SELECT * FROM shipment_detail WHERE id = ?", [$hfShip]), $db]);
    check(!isset($ignoredHf['ZZNSHF-50']), 'the shipped-SDS ZIP does not skip ZZNSHF-50 as No SDS required', array_keys($ignoredHf));
    $db->query("DELETE FROM shipment_detail WHERE id = ?", [$hfShip]);
    $db->query("UPDATE sds_send_queue SET status = 'dismissed' WHERE id IN (?, ?)", [$qHf, $qNf]);

    echo "\nExplanations, Re-check and emails\n";
    $x = new \SDS\Services\NotSentExplainer($db);
    $r1 = $x->explainQueueRow(['item_code' => 'ZZNSPAIL-1', 'item_name' => 'ZZNSALIAS-5', 'reason' => $notFound, 'customer_is_active' => 0]);
    check($r1 === [NoSdsItems::explanation('ZZNSALIAS-5')], 'NotSentExplainer: "No SDS required" (before any customer reason)', $r1);
    $sec0 = \SDS\Services\NotificationService::dailySections($db, new \SDS\Services\NotSentExplainer($db), false, true)['unsent']['count'];
    $late = $queue('ZZNSPAIL-77', null, $d3, $notFound);   // a row queued before the mark took effect
    $sec1 = \SDS\Services\NotificationService::dailySections($db, new \SDS\Services\NotSentExplainer($db), false, true)['unsent']['count'];
    $unk2 = $queue('ZZNSUNK-2', null, $d3, $notFound);
    $sec2 = \SDS\Services\NotificationService::dailySections($db, new \SDS\Services\NotSentExplainer($db), false, true)['unsent']['count'];
    check($sec1 === $sec0 && $sec2 === $sec0 + 1, '2am email: a pending row of a marked item is not counted; an unmarked one is', [$sec0, $sec1, $sec2]);
    $kept = NoSdsItems::withoutMarked($db, $db->fetchAll("SELECT * FROM sds_send_queue WHERE customer_id = ? AND status = 'pending' ORDER BY id", [$cust]));
    check(array_column($kept, 'id') === [$qUnk, $qFg, $unk2], 'SDS Not Sent email rows: the marked item is left out', array_column($kept, 'item_code'));
    $mailRows = array_values(array_filter(\SDS\Services\NotificationService::notSentRows($db), static fn (array $r): bool => (int) $r['customer_id'] === $cust));
    check(array_map('intval', array_column($mailRows, 'id')) === [$qUnk, $qFg, $unk2], 'notSentRows() (the SDS Not Sent email): the marked item\'s pending row is left out', array_column($mailRows, 'item_code'));
    $ck = \SDS\Services\SendQueueCheck::checkAll($db, $cust);
    check($ck['not_required'] === 1 && $ck['checked'] === 3 && ($row($late)['status'] ?? '') === 'dismissed', 'Re-check: the marked row is dismissed, not checked; the other three are', $ck);
    $st = $db->fetch("SELECT check_status FROM sds_send_queue WHERE id = ?", [$unk2]);
    check(($st['check_status'] ?? null) === \SDS\Services\SendQueueCheck::NOT_READY, 'the unknown item is checked: not ready', $st);

    echo "\nSend all on SDSs Not Sent\n";
    $q88  = $queue('ZZNSPAIL-88', null, $d3, $notFound);
    $unk3 = $queue('ZZNSUNK-3', null, $d3, $notFound);
    $sendRows = new ReflectionMethod(\SDS\Controllers\SDSSendQueueController::class, 'sendRows');
    $sendRows->setAccessible(true);
    $sr = $sendRows->invoke(new \SDS\Controllers\SDSSendQueueController(), \SDS\Models\Customer::findById($cust),
        $db->fetchAll("SELECT * FROM sds_send_queue WHERE id IN (?, ?) ORDER BY id", [$q88, $unk3]), $db);
    check($sr['not_required'] === 1 && $sr['failed'] === 1 && $sr['sent'] === 0 && $sr['held'] === 0, 'sendRows(): the marked row is dismissed (not failed, nothing sent); the unknown one fails', $sr);
    check(str_starts_with((string) ($row($q88)['reason'] ?? ''), 'Dismissed: no SDS required. Was: ') && ($row($q88)['status'] ?? '') === 'dismissed' && ($row($unk3)['status'] ?? '') === 'pending',
        'the marked row: "Dismissed: no SDS required"; the unknown row stays pending', [$row($q88), $row($unk3)]);

    echo "\nAuto-send: nothing queued for a marked item\n";
    $s1 = $ship('ZZNSPAIL-50', null, $d2, 40);
    $s2 = $ship('ZZNSPAIL-1', 'ZZNSALIAS-5', $d2, 10);
    $s3 = $ship('ZZNSRM1-5', null, $d2, 5);
    $s4 = $ship('ZZNSUNK2-1', null, $d2, 100);
    $before = (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_send_queue WHERE customer_id = ?", [$cust])['n'] ?? 0);
    $maxId = (int) ($db->fetch("SELECT COALESCE(MAX(id), 0) AS m FROM sds_send_queue")['m'] ?? 0);
    $res = $examine();
    $new = $db->fetchAll("SELECT item_code, item_name, reason, status FROM sds_send_queue WHERE customer_id = ? AND id > ? ORDER BY id", [$cust, $maxId]);
    $newCodes = array_column($new, 'item_code');
    check(in_array('ZZNSUNK2-1', $newCodes, true) && str_starts_with((string) ($new[array_search('ZZNSUNK2-1', $newCodes, true)]['reason'] ?? ''), 'Product not found in system'), 'an unknown unmarked item is still queued', $new);
    check(count($new) === 1 && (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_send_queue WHERE customer_id = ?", [$cust])['n'] ?? 0) === $before + 1,
        'nothing queued for the marked pack code, the alias or the raw material', $new);
    check($res['queued'] === 1 && $res['skipped'] >= 3 && $res['emails_sent'] === 0, 'run counts: 1 queued, the 3 marked skipped, nothing emailed', $res);
    check((int) ($db->fetch("SELECT COUNT(*) AS n FROM shipment_detail WHERE id IN (?, ?, ?, ?) AND sds_processed_at IS NOT NULL", [$s1, $s2, $s3, $s4])['n'] ?? 0) === 4, 'every line is marked examined');

    echo "\nReports and the ZIP leave the marked items out\n";
    $_POST = ['customer_field' => 'ship_to', 'customer_value' => 'ZZNSCUST', 'date_from' => substr($d2, 0, 10), 'date_to' => substr($d2, 0, 10)];
    $hap = $report('buildReportData');
    $lineCodes = array_column($hap['lines'] ?? [], 'item_code');
    check($lineCodes === ['ZZNSUNK2-1'], 'HAP/VOC: only the unknown item has a line', $lineCodes);
    check(abs((float) ($hap['total_shipped_lbs'] ?? 0) - 100.0) < 0.001, 'HAP/VOC: total shipped is the unknown item\'s 100 lbs only', $hap['total_shipped_lbs'] ?? null);
    $filtered = $db->fetchAll("SELECT * FROM shipment_detail WHERE ship_to = 'ZZNSCUST' ORDER BY id");
    [$products, , $unresolved, $ignored] = $report('planShippedItems', [$filtered, $db]);
    check(array_keys($unresolved) === ['ZZNSUNK2-1'], 'ZIP: _MISSING_ITEMS.csv lists only the unknown item', array_keys($unresolved));
    check(isset($ignored['ZZNSPAIL-50'], $ignored['ZZNSALIAS-5'], $ignored['ZZNSRM1-5']) && count($ignored) === 3 && $products === [], 'ZIP: the marked pack code, alias and raw material are skipped', [array_keys($ignored), array_keys($products)]);
    $consumed = [['ItemCode' => 'ZZNSPAIL-50', 'Description' => 'pail', 'lbs' => 12.0], ['ItemCode' => 'ZZNSUNK2-1', 'Description' => 'unknown', 'lbs' => 5.0],
                 ['ItemCode' => 'ZZNSRM1', 'Description' => 'guide', 'lbs' => 1.0], ['ItemCode' => 'zznspail', 'Description' => 'pail', 'lbs' => 2.0]];
    $kept = $report('withoutNoSdsConsumption', [$db, $consumed]);
    check(array_column($kept, 'ItemCode') === ['ZZNSUNK2-1'], 'Ross: the consumption of the marked pail (any case) and raw material is left out; the unknown item is kept', array_column($kept, 'ItemCode'));
    \SDS\Services\Prop65TraceService::ensureMemory();
    $trace = new \SDS\Services\Prop65TraceService($db);
    $hows = [];
    foreach ($trace->exactCodeTargets('ZZNSALIAS-5') as $tgt) {
        $hows = array_merge($hows, (array) ($tgt['how'] ?? []));
    }
    check(in_array('alias ZZNSALIAS-5 of ZZNSPAIL (No SDS required)', $hows, true) && $trace->resolveShipment('ZZNSPAIL-50')['item'] === null,
        'Prop 65 Lookup: an alias of the marked pail says No SDS required; the pail has nothing to evaluate', $hows);
    $p65 = $report('buildProp65Data');
    $unev = array_map('strval', array_keys($p65['unevaluated'] ?? []));
    check(in_array('ZZNSUNK2', $unev, true) && array_filter($unev, static fn (string $c): bool => str_starts_with($c, 'ZZNSPAIL') || str_starts_with($c, 'ZZNSALIAS') || str_starts_with($c, 'ZZNSRM1')) === [],
        'Prop 65: the unknown item is "could not be evaluated"; the marked ones are not listed', $unev);
    $_POST = [];

    echo "\nOrder History: the box leaves the marked items out (rows as CMS gives them)\n";
    $cmsRow = static fn (string $code, ?string $name, ?string $group): array => ['ItemCode' => $code, 'ItemName' => $name, 'GLGroupName' => $group];
    $ohRows = [
        'pack code of the marked pail'     => [$cmsRow('ZZNSPAIL-50', null, null), true],
        'alias of the marked pail'         => [$cmsRow('ZZNSPAIL-1', 'ZZNSALIAS-5', null), true],
        'flagged raw material (Resale)'    => [$cmsRow('ZZNSRM1-5', 'ZZNSRM1-5', 'Resale'), true],
        'a Packaging item, not marked'     => [$cmsRow('ZZNSLID', null, 'Packaging'), true],
        'raw material without a mark'      => [$cmsRow('ZZNSRMC', null, 'Resale'), false],
        'product under a customer alias'   => [$cmsRow('ZZNSFG1-50', 'ZZNSCFG-5', 'Finished Good'), false],
        'list row for a product (ignored)' => [$cmsRow('ZZNSHF-50', null, 'Finished Good'), false],
        'an unknown item'                  => [$cmsRow('ZZNSUNK-1', null, null), false],
    ];
    $ohCodes = OrderHistoryFilter::codesOf(array_column($ohRows, 0));
    $ohBases = NoSdsItems::itemBases($db, $ohCodes);
    $oneByOne = [];
    foreach ($ohCodes as $c) {
        $oneByOne[$c] = NoSdsItems::itemBase($db, $c);
    }
    check($ohBases === $oneByOne && $ohBases['ZZNSALIAS-5'] === 'ZZNSPAIL' && $ohBases['ZZNSCFG-5'] === 'ZZNSFG1', 'itemBases() gives what itemBase() gives one by one', [$ohBases, $oneByOne]);
    $marks = NoSdsItems::bases($db);
    foreach ($ohRows as $label => [$r, $out]) {
        check(OrderHistoryFilter::excludes($r, $marks, $ohBases) === $out, 'Order History: ' . $label . ($out ? ' is left out' : ' is kept'));
    }

    echo "\nUnmark: new shipments are queued again, past lines are not\n";
    $listId = (int) $db->fetch("SELECT id FROM no_sds_items WHERE item_key = 'ZZNSPAIL'")['id'];
    $removed = NoSdsItems::remove($db, $listId);
    check($removed !== null && $removed['item_key'] === 'ZZNSPAIL' && !isset(NoSdsItems::bases($db)['ZZNSPAIL']), 'removed from the list');
    check($db->fetch("SELECT id FROM audit_log WHERE entity_type = 'no_sds_item' AND entity_id = 'ZZNSPAIL' AND action = 'no_sds_item_removed'") !== null, 'audited: no_sds_item_removed');
    check(NoSdsItems::remove($db, $listId) === null, 'removing again: nothing');
    $s5 = $ship('ZZNSPAIL-50', null, $d3, 40);
    $examine();
    $q5 = $db->fetchAll("SELECT item_code, reason FROM sds_send_queue WHERE customer_id = ? AND status = 'pending' AND item_code = 'ZZNSPAIL-50'", [$cust]);
    check(count($q5) === 1 && str_starts_with((string) $q5[0]['reason'], 'Product not found in system'), 'the new shipment is queued again', $q5);
    check((int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_send_queue WHERE customer_id = ? AND status = 'pending' AND shipment_date = ? AND item_code IN ('ZZNSPAIL-50', 'ZZNSPAIL-1')", [$cust, $d2])['n'] ?? 0) === 0
        && ($row($qPail1)['status'] ?? '') === 'dismissed', 'past lines are not queued again; dismissed rows stay dismissed');
    check($db->fetch("SELECT sds_processed_at FROM shipment_detail WHERE id = ?", [$s5])['sds_processed_at'] !== null, 'the new line is marked examined');

    echo "\nRemove a raw material's mark on the list page\n";
    // ZZNSRM1 has its own flag (marked above). ZZNSRM2 is marked with a note; base ZZNSRM3 has two raw materials, both flagged.
    $rm2 = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRM2', 'supplier_product_name' => 'ZZNS case of mixing pails']);
    $m6 = NoSdsItemsController::mark($db, 'ZZNSRM2', 'ZZNS not a chemical');
    check($m6['ok'] && $m6['kind'] === NoSdsItems::KIND_RAW_MATERIAL, 'ZZNSRM2 marked with a note', $m6);
    $rm3 = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRM3', 'supplier_product_name' => 'ZZNS tool']);
    $rm3b = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRM3-9', 'supplier_product_name' => 'ZZNS tool, other pack']);
    $db->query("UPDATE raw_materials SET sds_not_required = 1 WHERE id IN (?, ?)", [$rm3, $rm3b]);
    $hasResale = \SDS\Models\RawMaterial::hasIsResaleColumn($db);
    if ($hasResale) {
        $db->query("UPDATE raw_materials SET is_resale = 1 WHERE id = ?", [$rmId]);   // a CMS Resale GL item, like the Pantone guides
    }
    $flagged = [];
    foreach (NoSdsItems::flaggedRawMaterials($db) as $f) {
        $flagged[(string) $f['internal_code']] = $f;
    }
    check(isset($flagged['ZZNSRM1'], $flagged['ZZNSRM2'], $flagged['ZZNSRM3'], $flagged['ZZNSRM3-9']), 'the page lists every flagged raw material', array_keys($flagged));
    check((int) $flagged['ZZNSRM1']['rep_id'] === $rmId && (int) $flagged['ZZNSRM3-9']['rep_id'] === $rm3 && $flagged['ZZNSRM3-9']['rep_code'] === 'ZZNSRM3',
        'each knows the first raw material of its base (ZZNSRM3-9 follows ZZNSRM3)', [$flagged['ZZNSRM1'], $flagged['ZZNSRM3-9']]);
    check($flagged['ZZNSRM2']['note'] === 'ZZNS not a chemical' && \SDS\Services\PublishClock::parseUtc((string) $flagged['ZZNSRM2']['created_at']) !== null && $flagged['ZZNSRM3']['created_at'] === null,
        'note and date of the mark from its audit entry (none for a flag set without one)', [$flagged['ZZNSRM2'], $flagged['ZZNSRM3']]);
    check($flagged['ZZNSRM1']['is_resale'] === $hasResale && $flagged['ZZNSRM2']['is_resale'] === false
        && NoSdsItems::isResaleRawMaterial($db, $rmId) === $hasResale && NoSdsItems::isResaleRawMaterial($db, $rm2) === false, 'resale: a CMS Resale GL item');
    check($flagged['ZZNSRM1']['resale_blocked'] === $hasResale && $flagged['ZZNSRM2']['resale_blocked'] === false
        && \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, $db) === \SDS\Models\RawMaterial::sdsNotRequiredMessage('ZZNSRM1'),
        'ZZNSRM1 (no composition, never reviewed): its resale SDS could not be published once the flag is off; publishing itself still refuses it while flagged',
        [$flagged['ZZNSRM1'], \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, $db)]);
    check(NoSdsItems::removeConfirmText(NoSdsItems::KIND_RAW_MATERIAL, 'ZZNSRM1', $flagged['ZZNSRM1']['is_resale'], $flagged['ZZNSRM1']['resale_blocked'])
        === 'Remove raw material ZZNSRM1 from the list? Its "No SDS required" flag is cleared, as on its edit page. '
            . ($hasResale ? 'Its resale SDS cannot be published yet. Enter its composition, then publish it from the SDS Creation Readiness Check. Until then new shipments of it are held on SDSs Not Sent. Shipments already checked are not.'
                          : 'New shipments of it are queued for an SDS again. Shipments already checked are not.'),
        'ZZNSRM1\'s confirm box: not "published and sent as normal"');
    $page = [];
    foreach (NoSdsItems::pageRows(NoSdsItems::all($db), NoSdsItems::flaggedRawMaterials($db)) as $pr) {
        $page[$pr['kind'] . ':' . $pr['code']] = $pr['key'];
    }
    check(($page['raw_material:ZZNSRM1'] ?? null) === 'ZZNSRM1' && ($page['raw_material:ZZNSRM3-9'] ?? null) === 'ZZNSRM3' && ($page['item:ZZNSFG1'] ?? null) === 'ZZNSFG1',
        'one table: list entries and raw materials', $page);

    // Who may remove: admins; a user who can open the page but lacks the permission cannot (no Remove; a direct POST is refused).
    $sfx = (string) random_int(100000, 999999);
    $uA = (int) $db->insert('users', ['username' => 'zzns_a' . $sfx, 'email' => 'zzns_a' . $sfx . '@example.test', 'password_hash' => 'x', 'display_name' => 'ZZNS Admin', 'is_active' => 1]);
    $uU = (int) $db->insert('users', ['username' => 'zzns_u' . $sfx, 'email' => 'zzns_u' . $sfx . '@example.test', 'password_hash' => 'x', 'display_name' => 'ZZNS User', 'is_active' => 1]);
    $gA = (int) $db->insert('permission_groups', ['name' => 'ZZNS Admins ' . $sfx, 'description' => '', 'is_admin' => 1]);
    $gU = (int) $db->insert('permission_groups', ['name' => 'ZZNS Users ' . $sfx, 'description' => '', 'is_admin' => 0]);
    $db->insert('user_group_members', ['user_id' => $uA, 'group_id' => $gA]);
    $db->insert('user_group_members', ['user_id' => $uU, 'group_id' => $gU]);
    $db->insert('group_permissions', ['group_id' => $gU, 'page_key' => 'sds_send_queue', 'access_level' => 'full']);
    check(PermissionService::canEdit($uA, 'rm_sds_not_required') && PermissionService::canRead($uU, 'sds_send_queue')
        && !PermissionService::canEdit($uU, 'rm_sds_not_required') && !PermissionService::canEdit(null, 'rm_sds_not_required'),
        'admins may remove by default; a user without the permission (or no user) may not');

    $auditCleared = static fn (int $id): int => (int) ($db->fetch("SELECT COUNT(*) AS n FROM audit_log WHERE entity_type = 'raw_material' AND entity_id = ? AND action = 'sds_not_required_cleared'", [(string) $id])['n'] ?? 0);
    $a0 = $auditCleared($rmId);
    $c1 = (new RawMaterialController())->clearNoSdsRequired(\SDS\Models\RawMaterial::findById($rmId));
    check($c1['changed'] === true && (int) ($db->fetch("SELECT sds_not_required FROM raw_materials WHERE id = ?", [$rmId])['sds_not_required'] ?? 1) === 0, 'Remove clears the raw material\'s flag', $c1);
    $aRow = $db->fetch("SELECT diff_json FROM audit_log WHERE entity_type = 'raw_material' AND entity_id = ? AND action = 'sds_not_required_cleared' ORDER BY id DESC LIMIT 1", [(string) $rmId]);
    $aDiff = json_decode((string) ($aRow['diff_json'] ?? ''), true);
    check($auditCleared($rmId) === $a0 + 1 && ($aDiff['internal_code'] ?? null) === 'ZZNSRM1' && ($aDiff['sds_not_required'] ?? null) === ['old' => 1, 'new' => 0],
        'audited as on the edit page: sds_not_required_cleared', $aDiff);
    $flaggedNow = array_column(NoSdsItems::flaggedRawMaterials($db), 'internal_code');
    check(!isset(NoSdsItems::bases($db)['ZZNSRM1']) && !in_array('ZZNSRM1', $flaggedNow, true) && in_array('ZZNSRM2', $flaggedNow, true), 'no longer marked or listed; the others stay', $flaggedNow);
    $resale1  = NoSdsItems::isResaleRawMaterial($db, $rmId);
    $blocked1 = isset(NoSdsItems::resaleBlocks($db, [$rmId])[$rmId]);
    check($resale1 === $hasResale && $blocked1 && str_starts_with((string) \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, $db), 'Resale raw material ZZNSRM1 has not been reviewed'),
        'after the clear: the resale publish gate blocks ZZNSRM1 (not reviewed)', \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, $db));
    check(NoSdsItems::rawMaterialRemovedMessage('ZZNSRM1', $resale1, isset(NoSdsItems::bases($db)['ZZNSRM1']) ? 'ZZNSRM1' : null, $resale1 && $blocked1)
        === 'Removed raw material ZZNSRM1 from the list. It needs an SDS again. '
            . ($hasResale ? 'Its resale SDS cannot be published yet. Enter its composition, then publish it from the SDS Creation Readiness Check. Until then new shipments of it are held on SDSs Not Sent. Shipments already checked are not queued again.'
                          : 'New shipments of it are queued for an SDS again. Shipments already checked are not queued again.'),
        'the message: not "published and sent as normal"; it says what to do and that its shipments are held on SDSs Not Sent');
    $c2 = (new RawMaterialController())->clearNoSdsRequired(\SDS\Models\RawMaterial::findById($rmId));
    check($c2['changed'] === false && $auditCleared($rmId) === $a0 + 1, 'Remove again: nothing changes ("already needs an SDS"), nothing audited', $c2);

    $maxQ = (int) ($db->fetch("SELECT COALESCE(MAX(id), 0) AS m FROM sds_send_queue")['m'] ?? 0);
    $s6 = $ship('ZZNSRM1-5', null, $d3, 7);
    $examine();
    $q6 = $db->fetchAll("SELECT item_code, reason, status FROM sds_send_queue WHERE customer_id = ? AND id > ? AND item_code = 'ZZNSRM1-5'", [$cust, $maxQ]);
    check(count($q6) === 1 && $q6[0]['status'] === 'pending' && !str_starts_with((string) $q6[0]['reason'], 'Dismissed'), 'a new shipment of it is queued for an SDS again', $q6);
    check(!$hasResale || str_starts_with((string) ($q6[0]['reason'] ?? ''), 'Held: bulk publish cannot publish ZZNSRM1 (resale:'),
        'held on SDSs Not Sent, as the message says (its resale SDS cannot be published yet)', $q6);
    check((int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_send_queue WHERE customer_id = ? AND id > ? AND item_code = 'ZZNSRM1-5' AND shipment_date <> ?", [$cust, $maxQ, $d3])['n'] ?? 0) === 0
        && ($row($qRm)['status'] ?? '') === 'dismissed', 'past lines are not queued again; its dismissed row stays dismissed');
    check($db->fetch("SELECT sds_processed_at FROM shipment_detail WHERE id = ?", [$s6])['sds_processed_at'] !== null, 'the new line is marked examined');

    // Not the first raw material of its base: its base stays marked by ZZNSRM3, and the message says so.
    $c3 = (new RawMaterialController())->clearNoSdsRequired(\SDS\Models\RawMaterial::findById($rm3b));
    $still = isset(NoSdsItems::bases($db)[NoSdsItems::key('ZZNSRM3-9')]);
    check($c3['changed'] === true && $still && NoSdsItems::rawMaterialRemovedMessage('ZZNSRM3-9', false, $still ? 'ZZNSRM3' : null)
        === 'Removed raw material ZZNSRM3-9 from the list. It needs an SDS again. ZZNSRM3 is still marked No SDS required by another entry on this page, so its shipments are still not sent an SDS.',
        'ZZNSRM3-9: cleared; ZZNSRM3 still marks the base, and the message says so');

    // A resale item whose resale SDS can be published: ZZNSRM4 is the first raw material of a base with a customer
    // alias (a bulk-publish resale candidate without migration 071's is_resale), reviewed, with a composition.
    $rm4 = (int) $db->insert('raw_materials', ['internal_code' => 'ZZNSRM4', 'supplier_product_name' => 'ZZNS resale ink']);
    $db->insert('aliases', ['customer_code' => 'ZZNSRM4ALIAS', 'internal_code' => 'ZZNSRM4', 'internal_code_base' => 'ZZNSRM4']);
    $db->insert('raw_material_constituents', ['raw_material_id' => $rm4, 'cas_number' => '7777790-77-0', 'chemical_name' => 'ZZNS solvent', 'pct_exact' => 100]);
    $db->insert('audit_log', ['user_id' => $uA, 'entity_type' => 'raw_material', 'entity_id' => (string) $rm4, 'action' => 'update']);   // reviewed
    $db->query("UPDATE raw_materials SET sds_not_required = 1 WHERE id = ?", [$rm4]);
    $f4 = null;
    foreach (NoSdsItems::flaggedRawMaterials($db) as $f) {
        if ((int) $f['id'] === $rm4) {
            $f4 = $f;
        }
    }
    check($f4 !== null && $f4['is_resale'] === true && $f4['resale_blocked'] === false, 'ZZNSRM4: resale (the alias representative), and its resale SDS can be published', $f4);
    check(NoSdsItems::removeConfirmText(NoSdsItems::KIND_RAW_MATERIAL, 'ZZNSRM4', $f4['is_resale'] ?? false, $f4['resale_blocked'] ?? true)
        === 'Remove raw material ZZNSRM4 from the list? Its "No SDS required" flag is cleared, as on its edit page. Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.',
        'ZZNSRM4\'s confirm box: published and sent as normal');
    $c4 = (new RawMaterialController())->clearNoSdsRequired(\SDS\Models\RawMaterial::findById($rm4));
    $resale4 = NoSdsItems::isResaleRawMaterial($db, $rm4);
    $blocked4 = isset(NoSdsItems::resaleBlocks($db, [$rm4])[$rm4]);
    check($c4['changed'] === true && $resale4 && !$blocked4
        && NoSdsItems::rawMaterialRemovedMessage('ZZNSRM4', $resale4, isset(NoSdsItems::bases($db)['ZZNSRM4']) ? 'ZZNSRM4' : null, $resale4 && $blocked4)
            === 'Removed raw material ZZNSRM4 from the list. It needs an SDS again. Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.',
        'ZZNSRM4 cleared: the message says its resale SDS will be published and sent as normal');
    $elig = \SDS\Controllers\BulkPublishController::computeEligibleResaleItems($db);
    check(in_array($rm4, array_map('intval', array_column($elig['eligible'], 'rm_id')), true) && !in_array($rm4, array_map('intval', array_column($elig['blocked'], 'rm_id')), true)
        && in_array($rmId, array_map('intval', array_column($elig['blocked'], 'rm_id')), true) === $hasResale,
        'bulk publish agrees: it will publish ZZNSRM4; ZZNSRM1 is blocked');
} finally {
    $pdo->rollBack();
    $_POST = [];
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM customers WHERE ship_to = 'ZZNSCUST'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM no_sds_items WHERE item_key LIKE 'ZZNS%'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM raw_materials WHERE internal_code LIKE 'ZZNS%'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM users WHERE username LIKE 'zzns!_%' ESCAPE '!'")['n'] ?? 0) === 0, 'rolled back: no test rows left');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
