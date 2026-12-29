#!/usr/bin/env php
<?php
/**
 * Mexico / South America label (owner, 2026-12-17/18; migration 076) —
 * live-DB test (needs config/config.php and migration 076).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZES*, list entries
 * starting ZZES) and every audit entry disappear at the end, also on
 * failure. With real SQL it checks:
 *   - migration 076: both tables, the unique product type name, recorded;
 *   - the lists (SpanishLabelLists): add, the entry listed, audited
 *     (label_importer_added / label_product_type_added with what was
 *     added); a duplicate refused (a product type: case and accents
 *     ignored; an importer: the same name and address, case ignored; the
 *     same name at another address is another importer); an entry that
 *     cannot print or is too long refused, nothing written; remove (gone,
 *     audited with what was removed); remove again: nothing;
 *   - review 2026-12-18: accents typed as separate marks are stored
 *     composed; hasPhone() on a stored address; headerSize() with a long
 *     product type is smaller (the page then warns);
 *   - the Product code (CLAVE DEL PRODUCTO) choices
 *     (SpanishLabel::aliasCodes() + productCodeOptions(), and through
 *     LabelController's spanishTarget() / spanishProductCodes()): a finished
 *     good's own code without its pack size first, then its aliases'
 *     customer_code_base, each once; aliases of another product, of a
 *     finished good without a current formula, or asked for with the wrong
 *     source: none; a resale raw material (owner 2026-12-18: "Allow
 *     them"): refused by spanishTarget() with the English label's message
 *     while its English label would be (not reviewed, no composition:
 *     SDSReadinessService::resaleAutoPublishError()), then, ready, its
 *     printed code and its aliases, from its Spanish resale sheet; a blank
 *     customer_code_base and, before migration 074 (no column), the alias
 *     code without its pack size (PackExtensions::strip()); an alias code
 *     picked at the top of the page is still refused (c0066a3).
 *
 * Run:
 *   sudo -u www-data php tests/Services/SpanishLabelListsLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\LabelController;
use SDS\Services\AliasResolver;
use SDS\Services\PackExtensions as PE;
use SDS\Services\SpanishLabel;
use SDS\Services\SpanishLabelLists as Lists;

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

Lists::resetCache();
if (!Lists::available($db)) {
    echo "SKIP: migration 076 is not applied (label_importers / label_product_types missing): run update.sh\n";
    exit(0);
}

echo "Migration 076\n";
check($db->fetch("SELECT 1 AS x FROM schema_migrations WHERE version = '076_spanish_label_lists'") !== null, 'recorded in schema_migrations');
check($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'label_product_types' AND INDEX_NAME = 'uq_label_product_types_name' AND NON_UNIQUE = 0") !== null,
    'label_product_types.name is unique');
$cols = array_column($db->fetchAll("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'label_importers' ORDER BY ORDINAL_POSITION"), 'COLUMN_NAME');
check($cols === ['id', 'name', 'address', 'created_by', 'created_at'], 'label_importers columns', $cols);

$audit = static fn(string $type, int $id, string $action): ?array => $db->fetch(
    "SELECT * FROM audit_log WHERE entity_type = ? AND entity_id = ? AND action = ? ORDER BY id DESC LIMIT 1", [$type, (string) $id, $action]
);
$ctl = new ReflectionClass(LabelController::class);
$target = $ctl->getMethod('spanishTarget');
$target->setAccessible(true);
$codesOf = $ctl->getMethod('spanishProductCodes');
$codesOf->setAccessible(true);

$pdo->beginTransaction();
try {
    $uid = (int) $db->insert('users', ['username' => 'zz_es_' . bin2hex(random_bytes(3)), 'email' => 'zz_es_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'ES tester']);

    echo "\nProduct types\n";
    $r = Lists::addProductType($db, '  ZZES BARNICES   PARA OFFSET ', $uid);
    check($r['ok'] && $r['id'] > 0 && $r['message'] === 'Added product type ZZES BARNICES PARA OFFSET.', 'added (spaces tidied)', $r);
    $ptId = $r['id'];
    check(in_array('ZZES BARNICES PARA OFFSET', array_column(Lists::productTypes($db), 'name'), true), 'listed');
    $a = $audit('label_product_type', $ptId, 'label_product_type_added');
    check($a !== null && (int) $a['user_id'] === $uid && json_decode((string) $a['diff_json'], true) === ['name' => 'ZZES BARNICES PARA OFFSET'], 'audited label_product_type_added', $a);
    $r2 = Lists::addProductType($db, 'zzes barnices para offset', $uid);
    check(!$r2['ok'] && str_contains($r2['message'], 'already on the list'), 'the same name, other case: refused', $r2);
    $r3 = Lists::addProductType($db, 'ZZES TINTAS ÁCIDAS', $uid);
    $r4 = Lists::addProductType($db, 'zzes tintas acidas', $uid);
    check($r3['ok'] && !$r4['ok'], 'the same name without accents: refused (as the collation compares)', [$r3, $r4]);
    $n = (int) $db->fetch("SELECT COUNT(*) AS n FROM label_product_types")['n'];
    foreach (['', 'CO₂ ZZES', str_repeat('Z', 101)] as $bad) {
        $rb = Lists::addProductType($db, $bad, $uid);
        check(!$rb['ok'] && str_starts_with($rb['message'], 'Nothing was added:'), 'refused: "' . mb_substr($bad, 0, 12) . '"', $rb);
    }
    check((int) $db->fetch("SELECT COUNT(*) AS n FROM label_product_types")['n'] === $n, 'nothing written for a refused entry');
    $row = Lists::removeProductType($db, $ptId, $uid);
    check($row !== null && $row['name'] === 'ZZES BARNICES PARA OFFSET' && Lists::productType($db, $ptId) === null, 'removed');
    $a = $audit('label_product_type', $ptId, 'label_product_type_removed');
    check($a !== null && (json_decode((string) $a['diff_json'], true)['name'] ?? null) === 'ZZES BARNICES PARA OFFSET', 'audited label_product_type_removed with its name', $a);
    check(Lists::removeProductType($db, $ptId, $uid) === null, 'removed again: nothing');

    echo "\nImporters\n";
    $addr = "AV. ZZES 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO\nTEL. +52 55 1234 5678";
    $r = Lists::addImporter($db, 'ZZES IMPORTADORA S.A. DE C.V.', $addr, $uid);
    check($r['ok'] && $r['id'] > 0, 'added (4 address lines)', $r);
    $impId = $r['id'];
    $imp = Lists::importer($db, $impId);
    check($imp !== null && $imp['address'] === $addr && Lists::addressLines((string) $imp['address']) === explode("\n", $addr), 'stored as printed, one line per line', $imp);
    $a = $audit('label_importer', $impId, 'label_importer_added');
    check($a !== null && json_decode((string) $a['diff_json'], true) === ['name' => 'ZZES IMPORTADORA S.A. DE C.V.', 'address' => $addr], 'audited label_importer_added', $a);
    $r2 = Lists::addImporter($db, 'zzes importadora s.a. de c.v.', mb_strtolower($addr), $uid);
    check(!$r2['ok'] && str_contains($r2['message'], 'already on the list'), 'the same name and address (case ignored): refused', $r2);
    $r3 = Lists::addImporter($db, 'ZZES IMPORTADORA S.A. DE C.V.', 'SUCURSAL MONTERREY', $uid);
    check($r3['ok'], 'the same name at another address: added', $r3);
    $rb = Lists::addImporter($db, 'ZZES X', "1\n2\n3\n4\n5\n6", $uid);
    check(!$rb['ok'] && str_contains($rb['message'], 'room for 5'), '6 address lines: refused', $rb);
    $rb = Lists::addImporter($db, 'ZZES → X', 'A', $uid);
    check(!$rb['ok'] && str_contains($rb['message'], '"→"'), 'a character the label cannot print: refused', $rb);
    check(in_array($impId, array_map('intval', array_column(Lists::importers($db), 'id')), true), 'listed');
    $row = Lists::removeImporter($db, $impId, $uid);
    check($row !== null && Lists::importer($db, $impId) === null, 'removed');
    $a = $audit('label_importer', $impId, 'label_importer_removed');
    $d = json_decode((string) ($a['diff_json'] ?? ''), true);
    check(($d['name'] ?? null) === 'ZZES IMPORTADORA S.A. DE C.V.' && ($d['address'] ?? null) === $addr, 'audited label_importer_removed with its name and address', $a);
    check(Lists::removeImporter($db, $impId, $uid) === null, 'removed again: nothing');
    // The lists page warns when an importer makes the header print below 6 pt (the OL835 row's size and font).
    $hs = Lists::headerSize($db, 'IMPORTADORA EJEMPLO S.A. DE C.V.', "AV. PASEO DE LA REFORMA 505, PISO 12\nCOL. CUAUHTÉMOC, 06500 CIUDAD DE MÉXICO\nCDMX, MÉXICO");
    $hl = Lists::headerSize($db, 'ZZES LARGO S.A.', implode("\n", array_fill(0, 5, 'AV. INSURGENTES SUR 1234, COL. DEL VALLE, BENITO JUÁREZ, PISO 7')));
    check($hs >= 6.0 && $hl > 0 && $hl < 6.0, 'headerSize(): the sample importer keeps 6 pt or more; 5 long address lines do not (the page warns)', [$hs, $hl]);
    $mid = implode("\n", array_fill(0, 4, 'AV. INSURGENTES SUR 1234, COL. DEL VALLE, BENITO JUÁREZ'));
    $hShort = Lists::headerSize($db, 'ZZES MEDIO S.A. DE C.V.', $mid, 'TINTAS');
    $hLongType = Lists::headerSize($db, 'ZZES MEDIO S.A. DE C.V.', $mid, substr(str_repeat('TINTAS PARA LITOGRAFÍA OFFSET ', 4), 0, 100));
    check($hShort >= 6.0 && $hLongType > 0 && $hLongType < $hShort, 'headerSize() with a given product type: a long one leaves the importer less room (adding it warns)', [$hShort, $hLongType]);
    // Accents typed as separate marks are stored composed; a telephone line is found (review 2026-12-18).
    $r = Lists::addImporter($db, "ZZES A\u{0301}CME", "CALLE NIN\u{0303}OS HE\u{0301}ROES 1\nTEL. 55 1234 5678", $uid);
    $imp = $r['ok'] ? Lists::importer($db, $r['id']) : null;
    check($imp !== null && $imp['name'] === 'ZZES ÁCME' && $imp['address'] === "CALLE NIÑOS HÉROES 1\nTEL. 55 1234 5678" && Lists::hasPhone((string) $imp['address']), 'stored composed (Á, Ñ, É); its telephone line found', $imp ?? $r);
    $r = Lists::addImporter($db, "ZZES Q\u{0301}", 'A', $uid);
    check(!$r['ok'] && str_contains($r['message'], 'U+0301'), 'an accent the font cannot print on that letter: refused, named U+0301', $r);

    echo "\nProduct code (CLAVE DEL PRODUCTO) choices\n";
    $rmId = (int) $db->insert('raw_materials', ['internal_code' => 'ZZESRM1', 'supplier_product_name' => 'ZZES raw']);
    $fg = static function (string $code, bool $formula) use ($db, $rmId): int {
        $id = (int) $db->insert('finished_goods', ['product_code' => $code, 'description' => 'FG ' . $code]);
        if ($formula) {
            $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1]);
            $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rmId, 'pct' => 100]);
        }
        return $id;
    };
    $alias = static function (string $code, string $base, ?string $codeBase = null) use ($db): int {
        return (int) $db->insert('aliases', ['customer_code' => $code, 'customer_code_base' => $codeBase ?? PE::strip($code), 'description' => 'Alias ' . $code,
            'internal_code' => $base . '-50', 'internal_code_base' => $base]);
    };
    $fg1 = $fg('ZZES1', true);
    $fg2 = $fg('ZZES2', true);
    $fg3 = $fg('ZZES3', false);
    foreach (['ZZESA-9800-50', 'ZZESA-9800-1G', 'zzesa-9800-3G', 'ZZESB-84', 'ZZESC'] as $c) {
        $alias($c, 'ZZES1');
    }
    $alias('ZZESD-10', 'ZZES1', '');            // blank customer_code_base: the code without its pack size
    $alias('ZZESE-50', 'ZZES1', 'ZZESE-OLD');   // the stored base is what prints while the column is there
    $alias('ZZESOTHER-50', 'ZZES2');
    $alias('ZZESNF-50', 'ZZES3');
    $got = SpanishLabel::productCodeOptions('ZZES1-84', SpanishLabel::aliasCodes($db, 'ZZES1', ['fg' => $fg1, 'rm' => null]));
    check($got === ['ZZES1', 'ZZESA-9800', 'ZZESB', 'ZZESC', 'ZZESD', 'ZZESE-OLD'], "our code without its pack size first, then each alias code's customer_code_base once (blank: stripped)", $got);
    check(SpanishLabel::aliasCodes($db, 'ZZES1', ['fg' => null, 'rm' => $rmId]) === [] && SpanishLabel::aliasCodes($db, 'ZZES1', ['fg' => $fg2, 'rm' => null]) === [],
        'asked for with another source: none');
    check(SpanishLabel::aliasCodes($db, 'ZZES3', ['fg' => $fg3, 'rm' => null]) === [], 'a finished good without a current formula: its aliases resolve elsewhere, none');
    PE::assumeBaseColumn(false);
    $pre = SpanishLabel::productCodeOptions('ZZES1', SpanishLabel::aliasCodes($db, 'ZZES1', ['fg' => $fg1, 'rm' => null]));
    PE::assumeBaseColumn(null);
    check($pre === ['ZZES1', 'ZZESA-9800', 'ZZESB', 'ZZESC', 'ZZESD', 'ZZESE'], 'before migration 074 (no customer_code_base): PackExtensions::strip(customer_code)', $pre);

    $t = $target->invoke(null, $fg1, '', false);
    check(($t['base'] ?? null) === 'ZZES1' && ($t['source'] ?? null) === ['fg' => $fg1, 'rm' => null] && !isset($t['error']), 'spanishTarget(): a finished good from the list', $t['source'] ?? $t);
    check($codesOf->invoke(null, $db, $t) === $got, 'spanishProductCodes(): the same list');
    $rmR = (int) $db->insert('raw_materials', ['internal_code' => 'ZZESR-5G', 'supplier_product_name' => 'ZZES resale']);
    $alias('ZZESRA-50', 'ZZESR');
    $alias('ZZESRA-1G', 'ZZESR');
    check(SpanishLabel::productCodeOptions('ZZESR', SpanishLabel::aliasCodes($db, 'ZZESR', ['fg' => null, 'rm' => $rmR])) === ['ZZESR', 'ZZESRA'],
        'aliasCodes(): a raw material\'s aliases when asked for with that raw material');
    // A resale item prints like our own products (owner 2026-12-18), under its English label's gate.
    $gate = \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmR, $db);
    foreach ([[0, 'ZZESR', true], [0, 'ZZESR-5G', false]] as [$id, $code, $rmOnly]) {
        $t = $target->invoke(null, $id, $code, $rmOnly);
        check($gate !== null && ($t['error'] ?? null) === 'No label printed for ZZESR. ' . $gate && !isset($t['sds_builder']),
            "spanishTarget(): a resale raw material not ready for its English label ({$code}" . ($rmOnly ? ', picked from the list' : ', typed') . ') is refused with the English message', $t);
    }
    // Ready: reviewed (a saved edit) and its composition entered.
    $db->insert('raw_material_constituents', ['raw_material_id' => $rmR, 'cas_number' => '7777795-77-5', 'chemical_name' => 'ZZES resale solvent', 'pct_exact' => 100]);
    $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $rmR, 'action' => 'update', 'diff_json' => '{}']);
    check(\SDS\Services\SDSReadinessService::resaleAutoPublishError($rmR, $db) === null, 'the resale raw material is ready for its English label');
    foreach ([[0, 'ZZESR', true], [0, 'ZZESR-5G', false], [0, 'zzesr-1g', false]] as [$id, $code, $rmOnly]) {
        $t = $target->invoke(null, $id, $code, $rmOnly);
        check(!isset($t['error']) && ($t['rm_id'] ?? null) === $rmR && ($t['base'] ?? null) === AliasResolver::stripPack($code) && ($t['source'] ?? null) === ['fg' => null, 'rm' => $rmR]
            && ($t['display_code'] ?? null) === 'ZZESR' && isset($t['sds_builder']),
            "spanishTarget(): the ready resale raw material ({$code}" . ($rmOnly ? ', picked from the list' : ', typed') . ') prints', $t['error'] ?? ($t['source'] ?? $t));
    }
    $t = $target->invoke(null, 0, 'ZZESR', true);
    check($codesOf->invoke(null, $db, $t) === ['ZZESR', 'ZZESRA'], 'spanishProductCodes(): its printed code without the pack size, then its alias codes', $codesOf->invoke(null, $db, $t));
    $es = ($t['sds_builder'])();
    check(($es['meta']['language'] ?? null) === 'es' && isset($es['sections'][2]) && ($es['meta']['product_code'] ?? null) === 'ZZESR',
        'its sheet data: the resale sheet in Spanish (generateForResaleRawMaterial(..., "es"))', $es['meta'] ?? null);
    $t = $target->invoke(null, 0, 'ZZESA-9800-50', false);
    check(isset($t['refused']) && str_contains((string) $t['refused']['message'], 'is a customer code (alias) for ZZES1'), 'an alias code at the top of the page is still refused (c0066a3)', $t);
    $t = $target->invoke(null, 0, 'ZZESNOPE', false);
    check(isset($t['error']) && str_contains((string) $t['error'], 'Could not find'), 'an unknown code: refused', $t);
    $t = $target->invoke(null, 99999999, '', false);
    check(($t['error'] ?? null) === 'Please select a valid product.', 'an unknown finished good id: refused', $t);
} catch (\Throwable $e) {
    $failures++;
    echo '  FAIL exception: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    PE::assumeBaseColumn(null);
    $pdo->rollBack();
}
check($db->fetch("SELECT 1 AS x FROM label_product_types WHERE name LIKE 'ZZES%'") === null && $db->fetch("SELECT 1 AS x FROM aliases WHERE customer_code LIKE 'ZZES%'") === null,
    'rolled back: nothing of the test is left');

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
