#!/usr/bin/env php
<?php
/**
 * Private label items made from a raw material (migration 077; owner,
 * 2026-12-21: "I only want to have generated SDSs for raw materials possible
 * for aliases or private label SDSs. I'd never sell it under the base raw
 * material code.") — live-DB test (needs config/config.php and migration 077).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes and names ZZPLRM*)
 * disappears at the end, also on failure, and other sessions never see
 * them. The publishes are real: the PDFs it writes to public/generated-pdfs
 * (names ZZPLRM...) are deleted at the end, and its last check says none is
 * left. With real SQL it checks:
 *   - migration 077: both base columns nullable, fk_pli_rm / fk_plsds_rm,
 *     the CHECK (both NULL or both set refused), identity_key rm:N (a second
 *     base item of the raw material refused, a finished-good item with the
 *     same number accepted), deleting a raw material in use refused (the
 *     readable message, the foreign key behind it);
 *   - the model: create, finders, baseProduct(), validate() refusals (No SDS
 *     required, the code of a finished good, an alias of a pack sibling);
 *   - the item form: the Product list (eligibleProducts()) and productInfo;
 *   - publishing by hand (republishItems()): an unreviewed raw material is
 *     refused; a reviewed one gets private_label_sds rows with
 *     raw_material_id set, finished_good_id and source_fg_version NULL, and
 *     NO sds_versions row is written (counted before and after); only the
 *     item asked for is published (no cascade);
 *   - staleness (R2): touching raw_materials.updated_at (or a constituent)
 *     after the publish makes the item stale; the same second does not;
 *   - bulk publish (R4): the raw-material planner lists the stale and the
 *     never-published items and blocks the rest with the reason; the resale
 *     candidates do NOT list the raw material (no SDS of its own); a resale
 *     raw material's resale items are as before and carry no private-label
 *     item; the work items carry rm_id and run with their raw material's
 *     batch; publishing them writes no sds_versions row and a second plan
 *     finds nothing to do;
 *   - "published by hand" (R3, bulk): a raw material without a composition
 *     is blocked until its item is published by hand;
 *   - a bulk failure (a render gate only the worker meets) holds the item,
 *     listed with the reason, until 24 h pass or its raw material's data
 *     changes after the failure (never tried every hour);
 *   - the manufacturer's ZIP holds the raw-material documents;
 *   - a raw-material document is stamped with the moment its data was read
 *     (a change after it leaves the document stale); by hand the data is
 *     read again for the next item when it changed.
 * Nested transactions: publishOne() sees the outer transaction and does not
 * commit (the final "rolled back" check proves it).
 *
 * Run:
 *   sudo -u www-data php tests/Services/PrivateLabelRawMaterialLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Controllers\PrivateLabelController as PLC;
use SDS\Models\PrivateLabelItem as PLI;
use SDS\Models\RawMaterial;
use SDS\Services\PrivateLabelPublisher as PLP;
use SDS\Services\PrivateLabelZip;
use SDS\Services\PublishClock;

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
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
}

/** SQLSTATE and driver error number of what $fn throws, or null when it does not throw. */
function pdoError(callable $fn): ?array
{
    try {
        $fn();
    } catch (\PDOException $e) {
        return [(string) ($e->errorInfo[0] ?? $e->getCode()), (int) ($e->errorInfo[1] ?? 0)];
    }
    return null;
}

if (!PLI::hasRawMaterialColumn($db)
    || $db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_sds' AND COLUMN_NAME = 'raw_material_id'") === null) {
    echo "SKIP: migration 077 is not applied (private_label_items / private_label_sds.raw_material_id missing): run update.sh\n";
    exit(0);
}
if (!RawMaterial::hasSdsNotRequiredColumn($db) || !RawMaterial::hasIsResaleColumn($db)) {
    echo "SKIP: migrations 064 / 071 not run\n";
    exit(0);
}
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM raw_materials WHERE internal_code LIKE 'ZZPLRM%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM manufacturers WHERE name LIKE 'ZZPLRM%'")['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZPLRM%'")['n'] ?? 0) > 0) {
    echo "SKIP: ZZPLRM test rows already exist\n";
    exit(0);
}
$languages = \SDS\Core\App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
$pdfDir    = \SDS\Core\App::basePath() . '/public/generated-pdfs';
if (!is_dir($pdfDir)) {
    @mkdir($pdfDir, 0775, true);
}

echo "Migration 077\n";
$col = static fn (string $t, string $c): ?array => $db->fetch(
    "SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?", [$t, $c]);
check(($col('private_label_items', 'finished_good_id')['IS_NULLABLE'] ?? '') === 'YES' && ($col('private_label_items', 'raw_material_id')['IS_NULLABLE'] ?? '') === 'YES'
    && ($col('private_label_sds', 'finished_good_id')['IS_NULLABLE'] ?? '') === 'YES' && ($col('private_label_sds', 'raw_material_id')['IS_NULLABLE'] ?? '') === 'YES',
    'finished_good_id and raw_material_id are nullable on both tables');
$fk = static fn (string $t, string $n): ?array => $db->fetch(
    "SELECT REFERENCED_TABLE_NAME, DELETE_RULE FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?", [$t, $n]);
$fkI = $fk('private_label_items', 'fk_pli_rm');
$fkS = $fk('private_label_sds', 'fk_plsds_rm');
check(($fkI['REFERENCED_TABLE_NAME'] ?? '') === 'raw_materials' && in_array($fkI['DELETE_RULE'] ?? '', ['RESTRICT', 'NO ACTION'], true)
    && ($fkS['REFERENCED_TABLE_NAME'] ?? '') === 'raw_materials' && in_array($fkS['DELETE_RULE'] ?? '', ['RESTRICT', 'NO ACTION'], true),
    'fk_pli_rm and fk_plsds_rm reference raw_materials and never delete or null documents', [$fkI, $fkS]);
check($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND CONSTRAINT_NAME = 'chk_pli_one_base'") !== null
    && $db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'identity_key' AND GENERATION_EXPRESSION LIKE '%rm:%'") !== null
    && $db->fetch("SELECT 1 AS x FROM schema_migrations WHERE version = '077_private_label_raw_materials'") !== null,
    'CHECK chk_pli_one_base, identity_key with its rm: branch, recorded in schema_migrations');

$started  = time();
$tmpFiles = [];   // PDFs this test writes, deleted at the end
$itemIds  = [];   // every private label item it creates
$pdo->beginTransaction();
try {
    $db->query("INSERT INTO settings (`key`, `value`) VALUES ('company.emergency_phone', '800-555-0100')
                ON DUPLICATE KEY UPDATE `value` = IF(`value` = '' OR `value` IS NULL, VALUES(`value`), `value`)");
    $uid = (int) $db->insert('users', ['username' => 'zz_plrm_' . bin2hex(random_bytes(3)), 'email' => 'zz_plrm_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'PLRM reviewer']);
    $old    = '2026-01-01 00:00:00';
    $casOk  = '7777793-77-3';   // an active (non-hazardous) CAS determination: reviewed, and no missing hazard data
    $casNew = '7777794-77-4';   // no determination
    $db->insert('competent_person_determinations', ['cas_number' => $casOk, 'determination_json' => json_encode(['h_statements' => '', 'p_statements' => '', 'pictograms' => '']),
        'rationale_text' => 'ZZPLRM test', 'is_active' => 1, 'created_by' => $uid]);
    $db->query('UPDATE competent_person_determinations SET updated_at = ? WHERE cas_number = ?', [$old, $casOk]);
    $rm = function (string $code, string $name, ?string $cas, bool $reviewed, array $extra = []) use ($db, $uid, $old): int {
        $id = (int) $db->insert('raw_materials', ['internal_code' => $code, 'supplier_product_name' => $name] + $extra);
        if ($cas !== null) {
            $db->insert('raw_material_constituents', ['raw_material_id' => $id, 'cas_number' => $cas, 'chemical_name' => 'ZZPLRM ' . $name, 'pct_exact' => 100]);
            $db->query('UPDATE raw_material_constituents SET updated_at = ? WHERE raw_material_id = ?', [$old, $id]);
        }
        if ($reviewed) {
            $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $id, 'action' => 'update']);
        }
        $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $id]);
        return $id;
    };
    $oil   = $rm('ZZPLRMOIL-20', 'ZZPLRM soybean oil', $casOk, true);          // reviewed, composition; no alias, not resale
    $al    = $rm('ZZPLRMAL-20', 'ZZPLRM alias oil', $casOk, true);            // its base has an alias (the representative)
    $alSib = $rm('ZZPLRMAL-55', 'ZZPLRM alias oil drum', $casOk, true);       // a pack sibling
    $dry   = $rm('ZZPLRMDRY-20', 'ZZPLRM dryer', $casNew, false);             // unreviewed
    $wax   = $rm('ZZPLRMWAX-20', 'ZZPLRM wax', null, true);                   // reviewed, no composition
    $nr    = $rm('ZZPLRMBOX-01', 'ZZPLRM carton', null, true, ['sds_not_required' => 1]);
    $res   = $rm('ZZPLRMRES-20', 'ZZPLRM resale oil', $casOk, true, ['is_resale' => 1]);
    $sh    = $rm('ZZPLRMSH-20', 'ZZPLRM shadowed', $casOk, true);
    $shFg  = (int) $db->insert('finished_goods', ['product_code' => 'ZZPLRMSH', 'description' => 'ZZPLRM ink', 'is_active' => 1]);
    $db->insert('formulas', ['finished_good_id' => $shFg, 'is_current' => 1]);
    $aliasRow = ['customer_code' => 'ZZPLRMCUST-20', 'description' => 'ZZPLRM customer oil', 'internal_code' => 'ZZPLRMAL-20', 'internal_code_base' => 'ZZPLRMAL'];
    if ($db->fetch("SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND COLUMN_NAME = 'customer_code_base'") !== null) {
        $aliasRow['customer_code_base'] = \SDS\Services\PackExtensions::strip('ZZPLRMCUST-20');
    }
    $alias = (int) $db->insert('aliases', $aliasRow);
    $mfg = static fn (string $name, string $phone): int => (int) $db->insert('manufacturers', ['name' => $name, 'emergency_phone' => $phone, 'address' => '1 Test Way']);
    $acme  = $mfg('ZZPLRM Acme', '800-555-0101');
    $beta  = $mfg('ZZPLRM Beta', '800-555-0102');
    $noPh  = $mfg('ZZPLRM Nophone', '');
    $ids   = $mfg('ZZPLRM Ids', '800-555-0103');
    $item = function (array $data) use (&$itemIds): int {
        $id        = PLI::create($data + ['created_by' => null]);
        $itemIds[] = $id;
        return $id;
    };
    $svAll  = static fn (): int => (int) ($db->fetch('SELECT COUNT(*) AS n FROM sds_versions')['n'] ?? 0);
    $svMine = static fn (): int => (int) ($db->fetch("SELECT COUNT(*) AS n FROM sds_versions sv LEFT JOIN raw_materials rm ON rm.id = sv.raw_material_id
                                                      WHERE rm.internal_code LIKE 'ZZPLRM%' OR sv.finished_good_id = ?", [$shFg])['n'] ?? 0);
    $sv0 = $svAll();
    $plRows = static fn (int $itemId): array => $db->fetchAll(
        'SELECT language, version, finished_good_id, raw_material_id, source_fg_version, product_code, product_description, pdf_path, published_at, change_summary, snapshot_json
         FROM private_label_sds WHERE item_id = ? ORDER BY version, language', [$itemId]);
    $collect = static function (array $rows) use (&$tmpFiles): void {
        foreach ($rows as $r) {
            if (!empty($r['pdf_path'])) {
                $tmpFiles[] = \SDS\Core\App::basePath() . '/' . ltrim((string) $r['pdf_path'], '/');
            }
        }
    };

    // ------------------------------------------------------------------
    echo "\nSchema at work\n";
    $iA = $item(['manufacturer_id' => $acme, 'raw_material_id' => $oil]);          // base identity
    check(($db->fetch('SELECT identity_key FROM private_label_items WHERE id = ?', [$iA])['identity_key'] ?? null) === 'rm:' . $oil
        && PLI::identityKey(null, null, 0, $oil) === 'rm:' . $oil, 'a raw-material base item: identity_key rm:N (= identityKey())');
    check(pdoError(static fn () => PLI::create(['manufacturer_id' => $acme, 'raw_material_id' => $oil])) === ['23000', 1062],
        'a second base item of the same raw material for the same manufacturer: refused (1062)');
    check((pdoError(static fn () => $db->insert('private_label_items', ['manufacturer_id' => $ids, 'custom_code' => 'ZZPLRM-CHK1']))[0] ?? '') === '23000',
        'no base product: refused by the CHECK (23000)');
    check((pdoError(static fn () => $db->insert('private_label_items', ['manufacturer_id' => $ids, 'finished_good_id' => $shFg, 'raw_material_id' => $oil, 'custom_code' => 'ZZPLRM-CHK2']))[0] ?? '') === '23000',
        'both base products: refused by the CHECK (23000)');
    $same = $db->fetch('SELECT fg.id FROM finished_goods fg INNER JOIN raw_materials rm ON rm.id = fg.id ORDER BY fg.id LIMIT 1');
    if ($same === null) {
        check(true, 'finished good and raw material with the same number: none in this database (not checked)');
    } else {
        $n = (int) $same['id'];
        $e1 = pdoError(static function () use ($db, $ids, $n): void {
            $db->insert('private_label_items', ['manufacturer_id' => $ids, 'raw_material_id' => $n]);
            $db->insert('private_label_items', ['manufacturer_id' => $ids, 'finished_good_id' => $n]);
        });
        $keys = array_column($db->fetchAll('SELECT identity_key FROM private_label_items WHERE manufacturer_id = ? ORDER BY id', [$ids]), 'identity_key');
        check($e1 === null && $keys === ['rm:' . $n, 'fg:' . $n], "raw material #{$n} and finished good #{$n} as base items of one manufacturer: both accepted (rm:{$n}, fg:{$n})", [$e1, $keys]);
        $db->query('DELETE FROM private_label_items WHERE manufacturer_id = ?', [$ids]);   // probes only: kept out of the plans below
    }
    $del = null;
    try {
        RawMaterial::delete($oil);
    } catch (\RuntimeException $e) {
        $del = $e->getMessage();
    }
    check($del === 'Cannot delete: raw material is used by private label items of: ZZPLRM Acme (' . sds_pack_code('ZZPLRMOIL-20') . ')',
        'deleting a raw material a private label item uses: refused with the items named', $del);
    check(pdoError(static fn () => $db->query('DELETE FROM raw_materials WHERE id = ?', [$oil])) === ['23000', 1451]
        && $db->fetch('SELECT id FROM raw_materials WHERE id = ?', [$oil]) !== null, '... and the foreign key refuses it too (1451)');

    // ------------------------------------------------------------------
    echo "\nModel\n";
    $iB  = $item(['manufacturer_id' => $beta, 'raw_material_id' => $oil]);                                                  // never published (bulk creates it)
    $iF  = $item(['manufacturer_id' => $beta, 'raw_material_id' => $oil, 'custom_code' => 'ZZPLRM-FROZEN', 'auto_republish' => 0]);
    $iNP = $item(['manufacturer_id' => $noPh, 'raw_material_id' => $oil, 'custom_code' => 'ZZPLRM-NP']);
    $iD  = $item(['manufacturer_id' => $acme, 'raw_material_id' => $dry, 'custom_code' => 'ZZPLRM-DRY']);
    $iW  = $item(['manufacturer_id' => $acme, 'raw_material_id' => $wax, 'custom_code' => 'ZZPLRM-WAX']);
    $iNR = $item(['manufacturer_id' => $acme, 'raw_material_id' => $nr, 'custom_code' => 'ZZPLRM-BOX']);   // flagged after the item was made
    $iR  = $item(['manufacturer_id' => $acme, 'raw_material_id' => $res, 'custom_code' => 'ZZPLRM-RES']);
    $iAl = $item(['manufacturer_id' => $beta, 'raw_material_id' => $al, 'alias_id' => $alias]);
    $a = PLI::findById($iA);
    $b = PLI::baseProduct($a);
    check($b['kind'] === 'rm' && $b['id'] === $oil && $b['code'] === 'ZZPLRMOIL-20' && $b['printed_code'] === sds_pack_code('ZZPLRMOIL-20') && $b['match_code'] === 'ZZPLRMOIL'
        && $b['description'] === 'ZZPLRM soybean oil' && $b['link'] === '/raw-materials/' . $oil . '/edit' && $a['finished_good_id'] === null,
        'findById() + baseProduct(): the raw material, its printed code and name; no finished good', $b);
    $forRm = array_map('intval', array_column(PLI::forRawMaterial($oil), 'id'));
    sort($forRm);
    $want = [$iA, $iB, $iNP];
    sort($want);
    check($forRm === $want, 'forRawMaterial(): its active automatic items (the frozen one left out)', $forRm);
    check(count(PLI::forRawMaterial($oil, false)) === 4 && PLI::forRawMaterial($dry, true)[0]['id'] == $iD, 'forRawMaterial(..., false): the frozen one too');
    $acmeList = array_map('intval', array_column(PLI::forManufacturer($acme), 'id'));
    check(count($acmeList) === 5 && in_array($iA, $acmeList, true) && array_map('intval', array_column(PLI::forManufacturer($acme, false, 'soybean'), 'id')) === [$iA],
        'forManufacturer(): its items; search finds the supplier product name', $acmeList);
    $data = static fn (array $x) => $x + ['manufacturer_id' => $ids, 'identity_mode' => 'base'];
    check(PLI::validate($data(['raw_material_id' => $nr]), PLI::productRow('rm', $nr)) === RawMaterial::sdsNotRequiredMessage('ZZPLRMBOX-01'), 'validate(): No SDS required refused');
    check(PLI::validate($data(['raw_material_id' => $sh]), PLI::productRow('rm', $sh)) === PLI::shadowedMessage('ZZPLRMSH-20', 'ZZPLRMSH'),
        'validate(): the code of a finished good with a current formula refused');
    check(PLI::validate($data(['raw_material_id' => $alSib, 'identity_mode' => 'shared_alias', 'alias_id' => $alias]), PLI::productRow('rm', $alSib))
        === 'Alias ' . \SDS\Services\PackExtensions::strip('ZZPLRMCUST-20') . ' does not belong to raw material ZZPLRMAL-55.', 'validate(): the alias of the base refused for a pack sibling');
    check(PLI::validate($data(['raw_material_id' => $al, 'identity_mode' => 'shared_alias', 'alias_id' => $alias, 'manufacturer_id' => $acme]), PLI::productRow('rm', $al)) === null,
        'validate(): ... accepted for the row the base resolves to');
    check(PLI::validate($data(['raw_material_id' => $dry]), PLI::productRow('rm', $dry)) === null, 'validate(): an unreviewed raw material may be saved (Publish refuses it)');
    check(PLI::validate($data(['raw_material_id' => $oil, 'manufacturer_id' => $acme]), PLI::productRow('rm', $oil)) === PLI::DUPLICATE_MESSAGE, 'validate(): the duplicate base item');

    // ------------------------------------------------------------------
    echo "\nItem form\n";
    $eligible = new ReflectionMethod(PLC::class, 'eligibleProducts');
    $eligible->setAccessible(true);
    $texts = [];
    foreach ($eligible->invoke(new PLC()) as $o) {
        if (str_starts_with($o['code'], 'ZZPLRM')) {
            $texts[$o['key']] = $o['text'];
        }
    }
    check(($texts['rm:' . $oil] ?? null) === 'ZZPLRMOIL-20 — ZZPLRM soybean oil (raw material)' && ($texts['rm:' . $res] ?? null) === 'ZZPLRMRES-20 — ZZPLRM resale oil (raw material, resale)'
        && isset($texts['rm:' . $dry], $texts['rm:' . $wax], $texts['rm:' . $alSib]) && ($texts['fg:' . $shFg] ?? null) === 'ZZPLRMSH — ZZPLRM ink (finished good)'
        && !isset($texts['rm:' . $nr]) && !isset($texts['rm:' . $sh]),
        'Product list: raw materials (resale ones say so) and finished goods; not No SDS required, not the code of a finished good', $texts);
    $info = new ReflectionMethod(PLC::class, 'productInfoFor');
    $info->setAccessible(true);
    $iOil = $info->invoke(null, 'rm', $oil, null);
    check($iOil['kind'] === 'rm' && $iOil['publish_ok'] === true && $iOil['base_version'] === null && $iOil['block'] === null && $iOil['aliases'] === [] && $iOil['alias_note'] === null
        && str_contains($iOil['help'], 'from the current data of raw material ZZPLRMOIL-20. Publishing it makes no SDS under the raw material\'s own code.'),
        'productInfo: a reviewed raw material can be published now; no base version', $iOil);
    $iDry = $info->invoke(null, 'rm', $dry, null);
    check($iDry['publish_ok'] === false && $iDry['block'] === PLP::rawMaterialBlock(RawMaterial::findById($dry), $db) && str_contains((string) $iDry['block'], 'has not been reviewed'),
        'productInfo: an unreviewed raw material cannot (the reason shown)', $iDry);
    $iAlI = $info->invoke(null, 'rm', $al, null);
    $iSib = $info->invoke(null, 'rm', $alSib, null);
    check(array_column($iAlI['aliases'], 'id') === [$alias] && $iSib['aliases'] === []
        && $iSib['alias_note'] === 'Aliases of ZZPLRMAL belong to raw material ZZPLRMAL-20, so none can be printed for this raw material.',
        'productInfo: the base\'s aliases for the row they resolve to; a pack sibling gets none, and why', [$iAlI['aliases'], $iSib['alias_note']]);
    check($info->invoke(null, 'fg', $shFg, null)['publish_ok'] === false && $info->invoke(null, 'fg', $shFg, null)['kind'] === 'fg', 'productInfo: a finished good without a base SDS: as before');

    // ------------------------------------------------------------------
    echo "\nPublish by hand\n";
    $pub = new PLP();
    $r = $pub->republishItems([$iD], $uid, 'ZZPLRM test publish', 'manual_item');
    check($r['published'] === 0 && $r['skipped'] === ['ZZPLRMDRY-20: ' . PLP::rawMaterialBlock(RawMaterial::findById($dry), $db)] && $plRows($iD) === [],
        'an unreviewed raw material: skipped with the reason, nothing written', $r);
    $r = $pub->republishItems([$iNR], $uid, 'ZZPLRM test publish', 'manual_item');
    check($r['published'] === 0 && $r['skipped'] === ['ZZPLRMBOX-01: ' . RawMaterial::sdsNotRequiredMessage('ZZPLRMBOX-01')], 'No SDS required: skipped', $r);
    $r = $pub->republishItems([$iA], $uid, 'ZZPLRM test publish', 'manual_item');
    $rowsA = $plRows($iA);
    $collect($rowsA);
    check($r === ['published' => 1, 'failed' => [], 'skipped' => [], 'versions' => [$iA => 1]], 'a reviewed raw material: published (v1), only the item asked for', $r);
    $shape = array_unique(array_map(static fn (array $x): string => json_encode([$x['finished_good_id'], (int) $x['raw_material_id'], $x['source_fg_version'], (int) $x['version'],
        $x['product_code'], $x['product_description']]), $rowsA));
    check(count($rowsA) === count($languages) && $shape === [json_encode([null, $oil, null, 1, sds_pack_code('ZZPLRMOIL-20'), 'ZZPLRM soybean oil'])],
        'one row per language: raw_material_id set, finished_good_id and source_fg_version NULL; prints the raw material\'s code and name', $rowsA === [] ? $r : array_values($shape));
    check($svAll() === $sv0 && $svMine() === 0, 'NO sds_versions row written (no SDS under the raw material\'s own code)', [$sv0, $svAll(), $svMine()]);
    check($plRows($iB) === [] && $plRows($iNP) === [], 'no cascade to the raw material\'s other items');
    $onDisk = array_filter(array_map(static fn (array $x): string => \SDS\Core\App::basePath() . '/' . ltrim((string) $x['pdf_path'], '/'), $rowsA), 'is_file');
    check(count($onDisk) === count($languages) && str_starts_with(basename((string) $rowsA[0]['pdf_path']), 'ZZPLRM'), 'the PDFs are on disk (ZZPLRM...)', array_column($rowsA, 'pdf_path'));
    $snap = (string) ($rowsA[0]['snapshot_json'] ?? '');
    check(str_contains($snap, 'ZZPLRM Acme') && str_contains($snap, '800-555-0101'), 'Section 1: the manufacturer and its emergency phone');
    check($pdo->inTransaction(), 'publishOne() left the outer transaction open (no commit)');
    $audit = $db->fetch("SELECT diff_json FROM audit_log WHERE entity_type = 'private_label_sds' AND entity_id = ? AND action = 'publish' ORDER BY id DESC LIMIT 1", [(string) $iA]);
    $ad = json_decode((string) ($audit['diff_json'] ?? ''), true) ?: [];
    check((int) ($ad['raw_material_id'] ?? 0) === $oil && array_key_exists('finished_good_id', $ad) && $ad['finished_good_id'] === null && $ad['source_fg_version'] === null,
        'audited with the raw material', $ad);

    // ------------------------------------------------------------------
    echo "\nStaleness (R2)\n";
    $first = PLI::currentVersionFirstPublishedAt(PLI::latestByItem([$iA])[$iA] ?? []);
    $stat = static function (int $itemId) use ($languages): array {
        $it = PLI::findById($itemId);
        return PLI::status($it, PLI::latestByItem([$itemId])[$itemId] ?? [], null, $languages,
            PLI::rawMaterialDataChangedAt([(int) $it['raw_material_id']])[(int) $it['raw_material_id']] ?? null);
    };
    check($stat($iA)['code'] === 'current' && $stat($iA)['source_fg_version'] === null && $stat($iA)['version'] === 1, 'just published: current', $stat($iA));
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$first, $oil]);
    check($stat($iA)['code'] === 'current', 'the raw material changed in the same second as the publish: still current', $stat($iA));
    $db->query('UPDATE raw_materials SET updated_at = DATE_ADD(?, INTERVAL 1 SECOND) WHERE id = ?', [$first, $oil]);
    check($stat($iA) === ['code' => 'stale', 'label' => 'Stale', 'reason' => "ZZPLRMOIL-20's data changed since this document was published", 'version' => 1, 'source_fg_version' => null],
        'touching raw_materials.updated_at after the publish: stale', $stat($iA));
    check(PLI::status(PLI::findById($iA), PLI::latestByItem([$iA])[$iA], null, $languages)['code'] === 'stale', '... also when status() looks the time up itself');
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $oil]);
    check($stat($iA)['code'] === 'current', 'back to its old time: current');
    $db->query('UPDATE raw_material_constituents SET updated_at = DATE_ADD(?, INTERVAL 1 SECOND) WHERE raw_material_id = ?', [$first, $oil]);
    check($stat($iA)['code'] === 'stale', 'a constituent edited after the publish: stale (Rule 2\'s inputs)');
    $db->query('UPDATE raw_material_constituents SET updated_at = ? WHERE raw_material_id = ?', [$old, $oil]);
    $db->query('UPDATE competent_person_determinations SET updated_at = DATE_ADD(?, INTERVAL 1 SECOND) WHERE cas_number = ?', [$first, $casOk]);
    check($stat($iA)['code'] === 'stale', 'a CAS determination on a constituent edited after the publish: stale');
    $db->query('UPDATE competent_person_determinations SET updated_at = ? WHERE cas_number = ?', [$old, $casOk]);
    check($stat($iA)['code'] === 'current', 'all inputs back: current');
    check($stat($iB)['code'] === 'never' && $stat($iB)['reason'] === 'Bulk publish creates it once ZZPLRMOIL-20 clears the checks — use Publish to do it now',
        'never published: bulk publish creates it', $stat($iB));
    // For the bulk run below: v1 published in June, the raw material changed in July.
    $db->query("UPDATE private_label_sds SET published_at = '2026-06-01 00:00:00', created_at = '2026-06-01 00:00:00' WHERE item_id = ?", [$iA]);
    $db->query("UPDATE private_label_items SET updated_at = '2026-05-01 00:00:00' WHERE id = ?", [$iA]);
    $db->query("UPDATE manufacturers SET updated_at = '2026-05-01 00:00:00' WHERE id = ?", [$acme]);
    $db->query("UPDATE raw_materials SET updated_at = '2026-07-01 00:00:00' WHERE id = ?", [$oil]);
    check($stat($iA)['code'] === 'stale', 'published in June, the raw material changed in July: stale', $stat($iA));

    // ------------------------------------------------------------------
    echo "\nBulk publish (R4)\n";
    $mineIds = array_flip($itemIds);
    $planOf  = static function () use ($db, $mineIds): array {
        $p   = BP::computeRawMaterialPrivateLabels($db);
        $out = ['eligible' => [], 'blocked' => []];
        foreach ($p['eligible'] as $e) {
            if (isset($mineIds[(int) $e['pl_item_id']])) {
                $out['eligible'][(int) $e['pl_item_id']] = $e;
            }
        }
        foreach ($p['blocked'] as $e) {
            if (isset($mineIds[(int) $e['pl_item_id']])) {
                $out['blocked'][(int) $e['pl_item_id']] = $e['reason'];
            }
        }
        return $out;
    };
    $plan = $planOf();
    $why  = array_map(static fn (array $e): string => $e['why'], $plan['eligible']);
    ksort($why);
    $wantWhy = [$iA => 'stale', $iB => 'never', $iR => 'never', $iAl => 'never'];
    ksort($wantWhy);
    check($why === $wantWhy, 'planner: the stale item and the never-published ones of reviewed raw materials with a composition', $why);
    $noComp = PLP::rawMaterialBlock(RawMaterial::findById($wax), $db, true);
    check(($plan['blocked'][$iD] ?? null) === PLP::rawMaterialBlock(RawMaterial::findById($dry), $db, true)
        && ($plan['blocked'][$iW] ?? null) === $noComp && str_contains((string) $noComp, 'has no composition entered')
        && ($plan['blocked'][$iNR] ?? null) === RawMaterial::sdsNotRequiredMessage('ZZPLRMBOX-01')
        && str_contains((string) ($plan['blocked'][$iNP] ?? ''), 'emergency') && !isset($plan['blocked'][$iF]) && !isset($plan['eligible'][$iF]),
        'planner: blocked with the reason (unreviewed, no composition, No SDS required, the manufacturer\'s phone); the frozen item is not planned', $plan['blocked']);

    $resale    = BP::computeEligibleResaleItems($db);
    $resaleIds = [];
    foreach (['eligible', 'blocked', 'incomplete'] as $k) {
        foreach ($resale[$k] ?? [] as $e) {
            $resaleIds[(int) $e['rm_id']] = $k;
        }
    }
    check(!isset($resaleIds[$oil]) && !isset($resaleIds[$wax]) && !isset($resaleIds[$dry]) && !isset($resaleIds[$alSib]),
        'resale candidates: a raw material with private label items only is NOT listed (no SDS of its own)', array_intersect_key($resaleIds, array_flip([$oil, $wax, $dry, $alSib])));
    check(($resaleIds[$res] ?? null) === 'eligible' && ($resaleIds[$al] ?? null) === 'eligible',
        'resale candidates as before: the Resale GL raw material and the alias representative', array_intersect_key($resaleIds, array_flip([$res, $al])));
    $resMine = array_values(array_filter($resale['eligible'], static fn (array $e): bool => in_array((int) $e['rm_id'], [$res, $al], true)));
    $built   = BP::buildWorkItems($db, [], $resMine, $languages);
    check($built !== [] && array_filter($built, static fn (array $w): bool => ($w['type'] ?? '') === 'private_label') === []
        && count(array_filter($built, static fn (array $w): bool => ($w['type'] ?? '') === 'resale' && (int) $w['rm_id'] === $res && empty($w['alias_id']))) === count($languages),
        'buildWorkItems(): the resale items as before, and no private-label item (no cascade from a resale SDS)', array_map(static fn (array $w): string => ($w['type'] ?? 'fg') . ' ' . $w['product_code'] . ' ' . $w['language'], $built));
    $plItems = BP::rawMaterialPrivateLabelWorkItems(array_values($plan['eligible']));
    $byItem  = array_column($plItems, null, 'pl_item_id');
    check(count($plItems) === 4 && (int) ($byItem[$iA]['rm_id'] ?? 0) === $oil && (int) ($byItem[$iB]['rm_id'] ?? 0) === $oil && (int) ($byItem[$iR]['rm_id'] ?? 0) === $res
        && ($byItem[$iA]['type'] ?? '') === 'private_label' && ($byItem[$iA]['language'] ?? '') === 'all' && (int) ($byItem[$iA]['id'] ?? -1) === 0,
        'the run\'s work items (buildWorkItems() + rawMaterialPrivateLabelWorkItems(), as cron/bulk-publish.php): one per document, with rm_id', $plItems);
    $all     = array_merge($built, $plItems);
    $batches = BP::planWorkerBatches($all, 3, BP::publishLanguageOrder($languages));
    $batchOf = [];
    foreach ($batches as $bi => $batch) {
        foreach ($batch as $w) {
            $batchOf[($w['type'] ?? '') . ':' . ($w['pl_item_id'] ?? ($w['rm_id'] ?? $w['id'])) . ':' . ($w['alias_id'] ?? '') . ':' . $w['language']][] = $bi;
        }
    }
    $resBatch = $batchOf['resale:' . $res . '::' . $languages[0]][0] ?? null;
    check(count($all) === array_sum(array_map('count', $batches)) && $resBatch !== null && ($batchOf['private_label:' . $iR . '::all'][0] ?? null) === $resBatch,
        'planWorkerBatches(): a private label document runs with its raw material\'s resale items (one data build per raw material)');

    // What the worker does for such an item: the raw material's data, the private-label document only.
    $gen  = new \SDS\Services\SDSGenerator();
    $base = $gen->computeBaseForResaleRawMaterial($oil);
    $ld   = [];
    foreach ($languages as $l) {
        $ld[$l] = $gen->generateFromBase($base, $l);
    }
    $okB = $pub->publishItemFromBase(PLI::findById($iB), $ld, (int) $byItem[$iB]['source_fg_version'], null, 'Bulk publish (private label)', 'bulk_publish');
    $okA = $pub->publishItemFromBase(PLI::findById($iA), $ld, (int) $byItem[$iA]['source_fg_version'], null, 'Bulk publish (private label)', 'bulk_publish');
    $rowsB = $plRows($iB);
    $collect($rowsB);
    $collect($plRows($iA));
    check($okA === ['ok' => true, 'version' => 2] && $okB === ['ok' => true, 'version' => 1]
        && array_unique(array_map(static fn (array $x): string => json_encode([$x['finished_good_id'], (int) $x['raw_material_id'], $x['source_fg_version'], $x['change_summary']]), $rowsB))
            === [json_encode([null, $oil, null, 'Bulk publish (private label)'])],
        'bulk: the stale item v2 and the never-published one v1, from the raw material\'s data (source_fg_version NULL)', [$okA, $okB]);
    check($svAll() === $sv0 && $svMine() === 0, 'bulk: NO sds_versions row written');
    $plan2 = $planOf();
    check(!isset($plan2['eligible'][$iA]) && !isset($plan2['eligible'][$iB]) && isset($plan2['eligible'][$iR]),
        'the next plan finds nothing to do for them (no republish loop)', array_map(static fn (array $e): string => $e['why'], $plan2['eligible']));

    // R3, bulk: no composition -> blocked until the item is published by hand.
    $r = $pub->republishItems([$iW], $uid, 'ZZPLRM test publish', 'manual_item');
    $collect($plRows($iW));
    check($r['published'] === 1 && $r['versions'] === [$iW => 1], 'by hand: a reviewed raw material without a composition may be published', $r);
    $plan3 = $planOf();
    check(!isset($plan3['blocked'][$iW]) && !isset($plan3['eligible'][$iW]) && isset(PLP::itemsPublishedByHand([$iW, $iB], $db)[$iW]) && !isset(PLP::itemsPublishedByHand([$iW, $iB], $db)[$iB]),
        'bulk: after that by-hand publish it is no longer blocked (current); a document bulk publish wrote is not "by hand"', $plan3['blocked'][$iW] ?? null);
    $wFirst = PLI::currentVersionFirstPublishedAt(PLI::latestByItem([$iW])[$iW] ?? []);
    $db->query('UPDATE raw_materials SET updated_at = DATE_ADD(?, INTERVAL 1 SECOND) WHERE id = ?', [$wFirst, $wax]);
    check(($planOf()['eligible'][$iW]['why'] ?? null) === 'stale', '... and kept current by bulk publish when its data changes');
    check($svAll() === $sv0 && $svMine() === 0, 'still no sds_versions row');

    // R4: a bulk failure (a render gate only the worker meets: transport,
    // missing hazard data, trade-secret Prop 65) holds the item with the
    // reason instead of trying it every hour; a data change after the failing
    // run started lets it through (failed_at is when the run ended and wrote
    // its errors, maybe hours after the item failed).
    if (\SDS\Services\PublishFailureLog::available($db)) {
        $wUpd = (string) $db->fetch('SELECT updated_at FROM raw_materials WHERE id = ?', [$wax])['updated_at'];
        $db->query("INSERT INTO sds_publish_failures (item_code, language, message, job_id, failed_at)
                     VALUES ('ZZPLRM-WAX', ?, 'ZZPLRM Section 14 transport not determined', NULL, DATE_ADD(?, INTERVAL 1 HOUR))",
            [implode(',', $languages), $wUpd]);
        $failedAt = (string) $db->fetch("SELECT failed_at FROM sds_publish_failures WHERE item_code = 'ZZPLRM-WAX'")['failed_at'];
        $plan4 = $planOf();
        check(!isset($plan4['eligible'][$iW]) && str_starts_with((string) ($plan4['blocked'][$iW] ?? ''), 'Bulk publish failed at ' . $failedAt . ' UTC: ZZPLRM Section 14 transport not determined (tried again 24 h after that')
            && isset($plan4['eligible'][$iR]),
            'planner: a due item whose bulk publish failed in the last 24 h is held, listed with the failure (not tried every hour); others as before', $plan4['blocked'][$iW] ?? $plan4['eligible'][$iW] ?? null);
        $db->query('UPDATE raw_materials SET updated_at = DATE_SUB(?, INTERVAL 1 SECOND) WHERE id = ?', [$failedAt, $wax]);
        check(isset($planOf()['blocked'][$iW]), '... no run on record (job_id NULL): counted from the failure, a change before it still held');
        $jobId = (int) $db->insert('bulk_publish_jobs', ['status' => 'completed', 'triggered_by' => 'cron',
            'started_at' => $db->fetch('SELECT DATE_ADD(?, INTERVAL 1 SECOND) AS t', [$wUpd])['t'], 'completed_at' => $failedAt]);
        $db->query("UPDATE sds_publish_failures SET job_id = ? WHERE item_code = 'ZZPLRM-WAX'", [$jobId]);
        $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$wUpd, $wax]);
        check(isset($planOf()['blocked'][$iW]), '... its data changed before the failing run started: still held');
        $db->query('UPDATE raw_materials SET updated_at = DATE_ADD(?, INTERVAL 1 SECOND) WHERE id = ?', [$wUpd, $wax]);
        $plan5 = $planOf();
        check(($plan5['eligible'][$iW]['why'] ?? null) === 'stale' && !isset($plan5['blocked'][$iW]),
            '... its data changed after the failing run started, though before it wrote the failure an hour later (the fix may be in it): tried again at once', $plan5['blocked'][$iW] ?? null);
        $db->query("DELETE FROM sds_publish_failures WHERE item_code = 'ZZPLRM-WAX'");
    } else {
        check(true, 'planner failure hold: sds_publish_failures (migration 069) missing, not checked');
    }

    // ------------------------------------------------------------------
    echo "\nManufacturer ZIP\n";
    $entries = PrivateLabelZip::entries($db, $acme, 'ZZPLRM Acme', $languages);
    $aPaths  = array_map(static fn (array $x): string => basename((string) $x['pdf_path']), array_filter($plRows($iA), static fn (array $x): bool => (int) $x['version'] === 2));
    $zipped  = array_map(static fn (array $e): string => basename((string) $e['path']), $entries);
    check(count($entries) === 2 * count($languages) && array_diff($aPaths, $zipped) === [], 'the ZIP holds the latest documents of its raw-material items (v2 of the oil, the wax)', $zipped);
    if (class_exists(\ZipArchive::class)) {
        $zipPath = tempnam(sys_get_temp_dir(), 'zzplrm');
        $n = PrivateLabelZip::write($entries, $zipPath);
        $zip = new \ZipArchive();
        $okZip = $zip->open($zipPath) === true && $zip->numFiles === count($entries);
        if ($okZip) {
            $zip->close();
        }
        @unlink($zipPath);
        check($n === count($entries) && $okZip, 'write(): every document in the .zip');
    }

    // ------------------------------------------------------------------
    echo "\nData read time (published_at of a raw-material document)\n";
    // Its staleness clock is one second before its data was read, so a change
    // made while it rendered, or in the read's second, is not taken as in it
    // (publishItemFromBase() $dataReadAt).
    $db->query("UPDATE raw_materials SET updated_at = '2026-07-01 00:00:00' WHERE id = ?", [$oil]);
    $db->query("UPDATE private_label_items SET updated_at = '2026-05-01 00:00:00' WHERE id = ?", [$iB]);
    $db->query("UPDATE manufacturers SET updated_at = '2026-05-01 00:00:00' WHERE id = ?", [$beta]);
    $vB  = (int) max(array_column($plRows($iB), 'version'));
    $okR = $pub->publishItemFromBase(PLI::findById($iB), $ld, null, null, 'Bulk publish (private label)', 'bulk_publish', [], '2026-06-15 00:00:00');
    $rowsR = array_values(array_filter($plRows($iB), static fn (array $x): bool => (int) $x['version'] === $vB + 1));
    $collect($rowsR);
    check($okR === ['ok' => true, 'version' => $vB + 1] && count($rowsR) === count($languages)
        && array_unique(array_column($rowsR, 'published_at')) === ['2026-06-14 23:59:59'],
        'published with one second before its data was read', [$okR, array_column($rowsR, 'published_at')]);
    check($stat($iB)['code'] === 'stale' && $stat($iB)['reason'] === "ZZPLRMOIL-20's data changed since this document was published",
        '... so a change after that moment (July) leaves it stale, not lost', $stat($iB));
    $nowUtc = \SDS\Services\PublishClock::nowUtc();
    $okF = $pub->publishItemFromBase(PLI::findById($iB), $ld, null, null, 'Bulk publish (private label)', 'bulk_publish', [], '2099-01-01 00:00:00');
    $rowsF = array_values(array_filter($plRows($iB), static fn (array $x): bool => (int) $x['version'] === $vB + 2));
    $collect($rowsF);
    check($okF['ok'] === true && $rowsF !== [] && max(array_column($rowsF, 'published_at')) < '2099' && min(array_column($rowsF, 'published_at')) >= $nowUtc,
        'a read time in the future is ignored (the insert time)', array_column($rowsF, 'published_at'));
    // By hand: the data is read again when it changed at or after the read; every item still published.
    $db->query("UPDATE raw_materials SET updated_at = '2099-01-01 00:00:00' WHERE id = ?", [$oil]);
    $before = PublishClock::nowUtc();
    $r = $pub->republishItems([$iA, $iB], $uid, 'ZZPLRM test publish', 'manual_item');
    $collect($plRows($iA));
    $collect($plRows($iB));
    $newAt = array_merge(
        array_column(array_filter($plRows($iA), static fn (array $x): bool => (int) $x['version'] === (int) ($r['versions'][$iA] ?? -1)), 'published_at'),
        array_column(array_filter($plRows($iB), static fn (array $x): bool => (int) $x['version'] === (int) ($r['versions'][$iB] ?? -1)), 'published_at')
    );
    check($r['published'] === 2 && $r['failed'] === [] && $r['skipped'] === [] && count($newAt) === 2 * count($languages)
        && min($newAt) >= PublishClock::nowUtc((int) PublishClock::parseUtc($before) - 1) && max($newAt) <= PublishClock::nowUtc(),
        'by hand, the raw material\'s data changing during the publish (read again for the next item): both items published, each stamped with its read', [$r, $newAt]);
    check($stat($iA)['code'] === 'stale' && $stat($iB)['code'] === 'stale', '... and a change after the read leaves them stale');
    check($svAll() === $sv0 && $svMine() === 0, 'still no sds_versions row');
} finally {
    try {
        if ($itemIds !== []) {
            $collect($db->fetchAll('SELECT pdf_path FROM private_label_sds WHERE item_id IN (' . implode(',', array_map('intval', $itemIds)) . ')'));
        }
    } catch (\Throwable $e) {
        echo '  (could not list the test PDFs: ' . $e->getMessage() . ")\n";
    }
    $pdo->rollBack();
    foreach (array_unique($tmpFiles) as $f) {
        @unlink($f);
    }
    foreach (glob($pdfDir . '/ZZPLRM*') ?: [] as $f) {
        if (filemtime($f) >= $started - 5) {
            @unlink($f);
        }
    }
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM raw_materials WHERE internal_code LIKE 'ZZPLRM%'")['n'] ?? 0) === 0
    && (int) ($db->fetch("SELECT COUNT(*) AS n FROM manufacturers WHERE name LIKE 'ZZPLRM%'")['n'] ?? 0) === 0
    && ($itemIds === [] || (int) ($db->fetch('SELECT COUNT(*) AS n FROM private_label_sds WHERE item_id IN (' . implode(',', array_map('intval', $itemIds)) . ')')['n'] ?? 0) === 0),
    'rolled back: no test rows left');
$left = array_values(array_filter(array_merge(glob($pdfDir . '/ZZPLRM*') ?: [], array_filter(array_unique($tmpFiles), 'is_file')),
    static fn (string $f): bool => is_file($f) && filemtime($f) >= $started - 5));
check($tmpFiles !== [] && $left === [], 'no test PDF left on disk (' . count(array_unique($tmpFiles)) . ' written and deleted)', $left);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
