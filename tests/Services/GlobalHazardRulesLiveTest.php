#!/usr/bin/env php
<?php
/**
 * Global hazard rules (owner, 2026-12-22; migration 078) — live-DB test of
 * generation and staleness (parts 1 and 2; needs config/config.php).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on
 * the production database: every row it inserts (codes ZZGHR*), the rules
 * it switches off and the settings it changes disappear at the end, also on
 * failure, and other sessions never see them. Every active rule is switched
 * off first (inside the transaction), so only the test's own rules count;
 * real products may then appear as "removes ..." planner entries, so every
 * assertion looks at the ZZGHR fixtures only, and the per-run cap is 0 (no
 * limit) unless a check sets it.
 *
 *   - generation: computeBase() carries the rule class and the record; the
 *     sheet in en / es shows it; Section 3 and Section 14 are what they are
 *     with the rules off; generate() and generateFromBase() agree; outside
 *     scope, Replace override and exemption are skipped; D4 upgrade (an
 *     additive override's H320, and an ingredient's H320, replaced by a 2A
 *     rule's H319: Section 2 in en / es has H319 with exactly its P
 *     statements, GHS07 and Warning; the trace says "replaced H320 with
 *     H319"; the ingredient's Section 3 row keeps its own H320); a product
 *     that already has H319 is skipped by the 2B rule; the resale
 *     raw-material sheet and the raw-material private label are unchanged
 *     by a rule for every finished good;
 *   - staleness: published without the rules, the planner lists the rule
 *     products ("adds ...", D4 "adds ...; removes H320"), after the other
 *     eligible products, never the others; work items carry hazard_rules
 *     (base, alias, private label), none with a blank company phone; a
 *     failure in the last 24 hours holds it; published with the rules,
 *     nothing; an alias group whose new-version sheets are deleted (only its
 *     older sheet left) brings the product back as 'incomplete' and is
 *     published in every language at its next number with hazard_rules
 *     (2026-12-22; held after its own failure, nothing once written); a
 *     stopped rule run is completed carrying hazard_rules; a
 *     deactivated rule makes it "removes ..."; the worker's ruleChangeGone()
 *     skips those items once the rule is switched back on before they run;
 *     the state read back from the
 *     snapshot decides the same, a NULL snapshot is unreadable and never
 *     listed; the cap defers the rest (when no real product is in the way);
 *   - fail closed: an invalid active rule stops computeBase() and halts the
 *     planner's rule decisions; its corrected edits are previewed (fixed in
 *     place), its own preview stays stopped;
 *   - SDS Update Required: the scan reason starts with the queue prefix and
 *     its row resolves once the product is republished, but stays (with the
 *     new reason) when the product was edited since;
 *   - labels (owner: "Make sure this applies to the labels too"): the English
 *     GHS label (OL835 and the default template) and the Mexico / South
 *     America (Spanish) label, rendered as LabelController does and read
 *     back, show the rule's signal word, H statement and P statements for a
 *     product it applies to, the upgraded one (H319, not H320) for the D4
 *     products, the label as with the rules off for the product that already
 *     has H319, and nothing for the exempt one (its text is printed);
 *   - the rules page (part 3): GlobalHazardRuleStore create / update /
 *     activate / reorder / deactivate / delete with their audit rows (an
 *     unchanged save writes nothing, a rename keeps the revision), refused
 *     activation of a rule that cannot run, the preview's per-product
 *     results (gets it, Replace override, not published, could not be
 *     checked) and the D4 "Upgrades" bucket, the finished-good panel, and an
 *     activated draft reaching generation; the previews write no SDS
 *     version, private label document or trace. Aliases (2026-12-22): the
 *     preview rows, the Excel column, "Republished with them" (only the
 *     products the next runs republish) and the finished-good panel list
 *     the codes the alias SDSs print, read by internal base;
 *   - alias catch-up after a hand publish (2026-12-22): BulkPublishController::
 *     aliasCatchUpBlock() is null for a reviewed product, gives the reason
 *     for Rule 1, an inactive product and a fresh product whose component
 *     is neither published nor publishable (upstream 'components_waiting'),
 *     and for a raw material that is no resale candidate.
 *
 * Run:
 *   sudo -u www-data php tests/Services/GlobalHazardRulesLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\GlobalHazardRuleException;
use SDS\Services\GlobalHazardRules as R;
use SDS\Services\GlobalHazardRuleStaleness as Stale;
use SDS\Services\GlobalHazardRuleState as State;
use SDS\Services\GlobalHazardRuleStore as Store;
use SDS\Services\SDSGenerator;
use SDS\Services\GlobalHazardRulePreview as Preview;
use SDS\Tests\Support\PdfText;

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
        echo '       actual: ' . substr((string) json_encode($actual), 0, 2000) . "\n";
    }
}

if (!Store::available($db)) {
    echo "SKIP: migration 078 not applied\n";
    exit(0);
}
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZGHR%'")['n'] ?? 0) > 0) {
    echo "SKIP: products ZZGHR* already exist\n";
    exit(0);
}

$languages = array_values((array) \SDS\Core\App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']));
$first     = BP::publishLanguageOrder($languages)[0];
$old       = '2020-01-01 00:00:00';
$mine      = static fn (array $list): array => array_values(array_filter($list, static fn ($x) => str_starts_with((string) ($x['product_code'] ?? ''), 'ZZGHR')));
$byCode    = static function (array $list): array {
    $out = [];
    foreach ($list as $x) {
        $out[(string) $x['product_code']] = $x;
    }
    return $out;
};
$setSetting = static function (string $key, string $value) use ($db): void {
    $db->query("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [$key, $value]);
};
$ruleClasses = static fn (array $classes): array => array_values(array_filter($classes, static fn ($c): bool => is_array($c) && ($c['source'] ?? '') === R::SOURCE));
$codesOf     = static fn (array $statements): array => array_map(static fn ($s): string => (string) (is_array($s) ? $s['code'] : $s), $statements);
$sectionsOf  = static function (array $sds, array $nums): array {
    $out = [];
    foreach ($nums as $n) {
        $out[$n] = $sds['sections'][$n] ?? null;
    }
    return $out;
};
$plan = static function () use ($db): array {
    Store::resetCache();
    return BP::computeEligibleFinishedGoods($db);
};
// Rules and their count before the test (a real rule may be named "ZZ ..." too).
$rulesBefore = static fn (): string => (string) json_encode($db->fetchAll('SELECT id, name, is_active, revision, updated_at FROM global_hazard_rules ORDER BY id'));
$rulesAtStart = $rulesBefore();

$pdo->beginTransaction();
try {
    // Only the test's rules count; no cap; a company phone.
    $db->query('UPDATE global_hazard_rules SET is_active = 0');
    $setSetting('sds.max_rule_republish_per_run', '0');
    $phone = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.emergency_phone'");
    $phoneValue = trim((string) ($phone['value'] ?? ''));
    if ($phoneValue === '') {
        $phoneValue = '800-555-0100';
        $setSetting('company.emergency_phone', $phoneValue);
    }

    $uid = (int) $db->insert('users', ['username' => 'zz_ghr_' . bin2hex(random_bytes(3)), 'email' => 'zz_ghr_' . bin2hex(random_bytes(3)) . '@example.test',
        'password_hash' => 'x', 'display_name' => 'GHR reviewer']);
    if ($db->fetch("SELECT id FROM competent_person_determinations WHERE cas_number = '7732-18-5' AND is_active = 1") === null) {
        $det = \SDS\Services\GHSHelper::buildDeterminationJson(['selected_hazards_json' => json_encode([])]);
        $cpd = (int) $db->insert('competent_person_determinations', ['cas_number' => '7732-18-5', 'jurisdiction' => 'US', 'determination_json' => json_encode($det),
            'rationale_text' => 'ZZGHR test determination', 'is_active' => 1, 'created_by' => $uid]);
        $db->query('UPDATE competent_person_determinations SET updated_at = ? WHERE id = ?', [$old, $cpd]);
    }
    $rmId = (int) $db->insert('raw_materials', ['internal_code' => 'ZZGHRRM1', 'supplier_product_name' => 'ZZ WATER', 'physical_state' => 'Liquid']);
    $db->insert('raw_material_constituents', ['raw_material_id' => $rmId, 'cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'pct_exact' => 100]);
    $db->query('UPDATE raw_material_constituents SET updated_at = ? WHERE raw_material_id = ?', [$old, $rmId]);
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $rmId]);
    $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $rmId, 'action' => 'update']);

    $fg = static function (string $code, string $desc, array $extra = []) use ($db, $rmId, $old): int {
        $id = (int) $db->insert('finished_goods', ['product_code' => $code, 'description' => $desc, 'is_active' => 1, 'physical_state' => 'Liquid'] + $extra);
        $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $id]);
        $f = (int) $db->insert('formulas', ['finished_good_id' => $id, 'is_current' => 1, 'created_at' => $old]);
        $db->insert('formula_lines', ['formula_id' => $f, 'raw_material_id' => $rmId, 'pct' => 100]);
        return $id;
    };
    $ids = [
        'ZZGHR1' => $fg('ZZGHR1', 'ZZ Test Ink'),
        'ZZGHR2' => $fg('ZZGHR2', 'ZZ Test Varnish'),
        'ZZGHR3' => $fg('ZZGHR3', 'ZZ Test Ink 3', ['hazard_override_mode' => 'replace',
            'hazard_override_json' => json_encode(['selected_hazards' => ['Skin Irritation - Category 2'], 'h_statements' => ['H315']])]),
        'ZZGHR4' => $fg('ZZGHR4UV', 'ZZ Test Ink UV'),
        'ZZGHR5' => $fg('ZZGHR5', 'ZZ Test Ink 5', ['hazard_override_mode' => 'additive',
            'hazard_override_json' => json_encode(['selected_hazards' => ['Eye Irritation - Category 2B'], 'h_statements' => ['H320']])]),
        'ZZGHR6' => $fg('ZZGHR6', 'ZZ Never Published Varnish'),
        // Already has H319 (Eye 2A, additive override): the 2B rule is skipped (D4: more severe of the same kind).
        'ZZGHR7' => $fg('ZZGHR7', 'ZZ Test Ink 7', ['hazard_override_mode' => 'additive',
            'hazard_override_json' => json_encode(['selected_hazards' => ['Eye Irritation - Category 2A'], 'h_statements' => ['H319']])]),
    ];
    // ZZGHR8: H320 from an INGREDIENT (a CAS determination on a made-up CAS no real product uses), replaced by
    // rule C's H319 (D4); its Section 3 row keeps the ingredient's own H320.
    $zzCas = '9876543-21-5';
    $det8 = \SDS\Services\GHSHelper::buildDeterminationJson(['selected_hazards_json' => json_encode(['Eye Irritation - Category 2B'])]);
    $db->insert('competent_person_determinations', ['cas_number' => $zzCas, 'jurisdiction' => 'US', 'determination_json' => json_encode($det8),
        'rationale_text' => 'ZZGHR test determination', 'is_active' => 1, 'created_by' => $uid]);
    $rm8 = (int) $db->insert('raw_materials', ['internal_code' => 'ZZGHRRM8', 'supplier_product_name' => 'ZZ EYE IRRITANT', 'physical_state' => 'Liquid']);
    $db->insert('raw_material_constituents', ['raw_material_id' => $rm8, 'cas_number' => $zzCas, 'chemical_name' => 'ZZ eye irritant', 'pct_exact' => 100]);
    $db->query('UPDATE raw_material_constituents SET updated_at = ? WHERE raw_material_id = ?', [$old, $rm8]);
    $db->query('UPDATE raw_materials SET updated_at = ? WHERE id = ?', [$old, $rm8]);
    $db->insert('audit_log', ['user_id' => $uid, 'entity_type' => 'raw_material', 'entity_id' => (string) $rm8, 'action' => 'update']);
    $ids['ZZGHR8'] = $fg('ZZGHR8', 'ZZ Test Ink 8');
    $db->query('UPDATE formula_lines fl JOIN formulas f ON f.id = fl.formula_id SET fl.raw_material_id = ? WHERE f.finished_good_id = ?', [$rm8, $ids['ZZGHR8']]);
    $alias = (int) $db->insert('aliases', ['customer_code' => 'ZZGHRA1', 'customer_code_base' => 'ZZGHRA1', 'internal_code' => 'ZZGHR1', 'internal_code_base' => 'ZZGHR1', 'description' => 'ZZ alias ink']);
    $mfg = (int) $db->insert('manufacturers', ['name' => 'ZZ GHR Private Label Co', 'emergency_phone' => '800-555-0199']);
    $pli = (int) $db->insert('private_label_items', ['manufacturer_id' => $mfg, 'finished_good_id' => $ids['ZZGHR1'], 'custom_code' => 'ZZGHRPL1', 'is_active' => 1, 'auto_republish' => 1]);

    $insRule = static function (string $name, string $key, array $only, array $exempt, int $sort) use ($db): int {
        return (int) $db->insert('global_hazard_rules', ['name' => $name, 'classification_key' => $key, 'unless_codes' => '[]',
            'only_apply_json' => R::canonicalRowsJson($only), 'exemptions_json' => R::canonicalRowsJson($exempt), 'is_active' => 1, 'sort_order' => $sort]);
    };
    $ruleA = $insRule('ZZ Eye irritation default', 'Eye Irritation - Category 2B',
        [[['field' => 'description', 'op' => 'contains', 'value' => 'ink']]], [[['field' => 'code', 'op' => 'ends_with', 'value' => 'uv']]], 900010);
    $ruleB = $insRule('ZZ Eye 2A for ZZGHR5', 'Eye Irritation - Category 2A', [[['field' => 'code', 'op' => 'equals', 'value' => 'ZZGHR5']]], [], 900020);
    $ruleC = $insRule('ZZ Eye 2A for ZZGHR8', 'Eye Irritation - Category 2A', [[['field' => 'code', 'op' => 'equals', 'value' => 'ZZGHR8']]], [], 900030);
    Store::resetCache();

    // ------------------------------------------------------------------
    echo "Generation\n";
    $gen   = new SDSGenerator();
    $base1 = $gen->computeBase($ids['ZZGHR1']);
    $rc    = $ruleClasses($base1['hazardResult']['hazard_classes'] ?? []);
    check(count($rc) === 1 && $rc[0]['h_codes'] === ['H320'] && $rc[0]['cas'] === 'MIXTURE' && (int) $rc[0]['global_rule_id'] === $ruleA,
        'ZZGHR1: computeBase carries the rule class (H320, MIXTURE, rule id)', $rc);
    check(($base1['globalHazardRules']['signature'] ?? null) === 'add=Eye Irritation - Category 2B' && ($base1['globalHazardRules']['pre_codes'] ?? null) === [],
        '... and the record: codes before the rules, signature', $base1['globalHazardRules'] ?? null);
    $base1off = (new SDSGenerator())->withGlobalHazardRules([])->computeBase($ids['ZZGHR1']);
    foreach (array_values(array_unique([$first, 'es'])) as $lang) {
        $s = (new SDSGenerator())->generateFromBase($base1, $lang);
        $o = (new SDSGenerator())->generateFromBase($base1off, $lang);
        check($codesOf($s['sections'][2]['h_statements'] ?? []) === ['H320'] && $codesOf($s['sections'][2]['p_statements'] ?? []) === ['P264', 'P305+P351+P338', 'P337+P313']
            && !empty($s['sections'][2]['is_classified']), "{$lang}: Section 2 H320 and its three P statements, classified");
        check(($s['sections'][3]['components'] ?? null) === ($o['sections'][3]['components'] ?? null) && ($s['sections'][14] ?? null) === ($o['sections'][14] ?? null),
            "{$lang}: Section 3 components and Section 14 are what they are with the rules off");
        check(($s['meta']['global_hazard_rules']['signature'] ?? '') === 'add=Eye Irritation - Category 2B' && !isset($o['meta']['global_hazard_rules']), "{$lang}: meta record only with rules");
        $g = (new SDSGenerator())->generate($ids['ZZGHR1'], $lang);
        check($sectionsOf($g, [2, 3, 4, 7, 8, 11]) === $sectionsOf($s, [2, 3, 4, 7, 8, 11]), "{$lang}: generate() and computeBase()+generateFromBase() agree (Sections 2, 3, 4, 7, 8, 11)");
    }
    $alias1 = SDSGenerator::createAliasVariant((new SDSGenerator())->generateFromBase($base1, 'en'), 'ZZGHRA1', 'ZZ alias ink');
    check($codesOf($alias1['sections'][2]['h_statements'] ?? []) === ['H320'], 'the alias variant keeps Section 2');
    $results = static function (array $base): array {
        return array_column((array) ($base['globalHazardRules']['rules'] ?? []), 'result', 'id');
    };
    $b2 = (new SDSGenerator())->computeBase($ids['ZZGHR2']);
    $b3 = (new SDSGenerator())->computeBase($ids['ZZGHR3']);
    $b4 = (new SDSGenerator())->computeBase($ids['ZZGHR4']);
    check(($results($b2)[$ruleA] ?? '') === R::RESULT_OUTSIDE && ($results($b3)[$ruleA] ?? '') === R::RESULT_REPLACE && ($results($b4)[$ruleA] ?? '') === R::RESULT_EXEMPT
        && $ruleClasses($b2['hazardResult']['hazard_classes'] ?? []) === [] && $ruleClasses($b4['hazardResult']['hazard_classes'] ?? []) === [],
        'ZZGHR2 outside "Only apply to", ZZGHR3 Replace override, ZZGHR4UV exempt: none gets the class', [$results($b2), $results($b3), $results($b4)]);
    $b5 = (new SDSGenerator())->computeBase($ids['ZZGHR5']);
    $hs5 = $codesOf($b5['hazardResult']['h_statements'] ?? []);
    check(($b5['globalHazardRules']['signature'] ?? '') === 'add=Eye Irritation - Category 2A;drop=H320' && in_array('H319', $hs5, true) && !in_array('H320', $hs5, true)
        && in_array('H320', (array) ($b5['globalHazardRules']['pre_codes'] ?? []), true),
        'ZZGHR5 (D4): the additive override\'s H320 is replaced by the 2A rule\'s H319; the signature carries drop=H320', [$b5['globalHazardRules'] ?? null, $hs5]);

    // D4 on the printed sheet (en, es): H319 with exactly its own P statements, pictogram and signal word;
    // H320 gone (also from an ingredient, ZZGHR8, whose Section 3 row keeps its own H320); H319 already
    // there (ZZGHR7): the 2B rule is skipped.
    $eyeP = ['P264', 'P280', 'P305+P351+P338', 'P337+P313'];
    $s2Of = static fn (array $sds): array => [
        'h' => $codesOf($sds['sections'][2]['h_statements'] ?? []), 'p' => $codesOf($sds['sections'][2]['p_statements'] ?? []),
        'pict' => array_values((array) ($sds['sections'][2]['pictograms'] ?? [])), 'signal' => $sds['sections'][2]['signal_word_en'] ?? ($sds['sections'][2]['signal_word'] ?? null),
        'classes' => array_map(static fn ($c): string => implode('+', (array) ($c['h_codes'] ?? [])), (array) ($sds['sections'][2]['hazard_classes'] ?? [])),
    ];
    $b8 = (new SDSGenerator())->computeBase($ids['ZZGHR8']);
    $b8off = (new SDSGenerator())->withGlobalHazardRules([])->computeBase($ids['ZZGHR8']);
    $b7 = (new SDSGenerator())->computeBase($ids['ZZGHR7']);
    check(($results($b8)[$ruleA] ?? '') === R::RESULT_HAS_CODE && ($results($b8)[$ruleC] ?? '') === R::RESULT_APPLIED
        && ($b8['globalHazardRules']['signature'] ?? '') === 'add=Eye Irritation - Category 2A;drop=H320' && ($b8['globalHazardRules']['pre_codes'] ?? null) === ['H320'],
        'ZZGHR8 (D4, ingredient H320): the 2B rule is skipped (own code), the 2A rule replaces H320', $b8['globalHazardRules'] ?? null);
    $trace8 = array_values(array_filter((array) ($b8['hazardResult']['trace'] ?? []), static fn ($t) => is_array($t) && ($t['step'] ?? '') === R::TRACE_STEP));
    check(count($trace8) === 1 && str_contains((string) $trace8[0]['description'], "Global hazard rule 'ZZ Eye 2A for ZZGHR8' replaced H320 with H319"),
        'ZZGHR8: the trace says "Global hazard rule \'ZZ Eye 2A for ZZGHR8\' replaced H320 with H319"', $trace8[0]['description'] ?? null);
    $r7 = array_values(array_filter((array) ($b7['globalHazardRules']['rules'] ?? []), static fn ($r) => (int) $r['id'] === $ruleA))[0] ?? [];
    check(($r7['result'] ?? '') === R::RESULT_HAS_CODE && ($r7['code'] ?? '') === 'H319' && ($b7['globalHazardRules']['signature'] ?? 'x') === '',
        'ZZGHR7 (already has H319): the 2B rule is skipped ("already has H319"), nothing changes', $b7['globalHazardRules'] ?? null);
    foreach (['en', 'es'] as $lang) {
        $s5 = $s2Of((new SDSGenerator())->generate($ids['ZZGHR5'], $lang));
        $s8sds = (new SDSGenerator())->generateFromBase($b8, $lang);
        $s8 = $s2Of($s8sds);
        $s8off = (new SDSGenerator())->generateFromBase($b8off, $lang);
        $s7 = $s2Of((new SDSGenerator())->generate($ids['ZZGHR7'], $lang));
        $s7off = $s2Of((new SDSGenerator())->withGlobalHazardRules([])->generate($ids['ZZGHR7'], $lang));
        foreach (['ZZGHR5' => $s5, 'ZZGHR8' => $s8] as $c => $s) {
            check($s['h'] === ['H319'] && $s['p'] === $eyeP && $s['pict'] === ['GHS07'] && $s['signal'] === 'Warning' && $s['classes'] === ['H319'],
                "{$lang}: {$c} Section 2 shows H319 (one class) with its P statements, GHS07 and Warning, and no H320", $s);
        }
        $rows8 = (array) ($s8sds['sections'][3]['components'] ?? []);
        check($rows8 === ($s8off['sections'][3]['components'] ?? null) && count($rows8) === 1 && str_contains((string) json_encode($rows8), 'H320') && !str_contains((string) json_encode($rows8), 'H319'),
            "{$lang}: ZZGHR8 Section 3 is what it is with the rules off: the ingredient keeps its own H320", $rows8);
        check($s7 === $s7off && $s7['h'] === ['H319'], "{$lang}: ZZGHR7 Section 2 is what it is with the rules off (H319, no H320)", [$s7, $s7off]);
    }

    // Resale raw-material sheet and raw-material private label: never touched, even by a rule for every finished good.
    $rmR = (int) $db->insert('raw_materials', ['internal_code' => 'ZZGHRRMR', 'supplier_product_name' => 'ZZ RESALE EYE IRRITANT', 'physical_state' => 'Liquid']
        + (\SDS\Models\RawMaterial::hasIsResaleColumn($db) ? ['is_resale' => 1] : []));
    $db->insert('raw_material_constituents', ['raw_material_id' => $rmR, 'cas_number' => $zzCas, 'chemical_name' => 'ZZ eye irritant', 'pct_exact' => 100]);
    $everyFg = $insRule('ZZ GHR every finished good', 'Skin Sensitization - Category 1', [], [], 900040);
    $mfgInfo = \SDS\Models\Manufacturer::toCompanyInfo(\SDS\Models\Manufacturer::findById($mfg));
    $rmDocs = static function () use ($rmR, $mfgInfo): array {
        Store::resetCache();
        $out = [];
        foreach (['en', 'es'] as $lang) {
            $out['resale_' . $lang] = SDSGenerator::snapshotJson((new SDSGenerator())->generateForResaleRawMaterial($rmR, $lang));
            $rb = (new SDSGenerator())->computeBaseForResaleRawMaterial($rmR);
            $out['rmpl_' . $lang] = SDSGenerator::snapshotJson(SDSGenerator::createManufacturerVariant((new SDSGenerator())->generateFromBase($rb, $lang), $mfgInfo));
            $out['base_key_' . $lang] = array_key_exists('globalHazardRules', $rb) ? 'set' : 'none';
        }
        return $out;
    };
    $withRule = $rmDocs();
    $everyApplies = ($results((new SDSGenerator())->computeBase($ids['ZZGHR2']))[$everyFg] ?? '') === R::RESULT_APPLIED;
    $db->query('DELETE FROM global_hazard_rules WHERE id = ?', [$everyFg]);
    $withoutRule = $rmDocs();
    check($everyApplies && $withRule === $withoutRule && !str_contains($withRule['resale_en'], 'H317') && !str_contains($withRule['rmpl_en'], R::SOURCE)
        && $withRule['base_key_en'] === 'none',
        'a rule for every finished good (ZZGHR2 gets it): the resale raw-material sheet and the raw-material private label (en, es) are unchanged');
    Store::resetCache();

    // ------------------------------------------------------------------
    echo "\nStaleness\n";
    $now = \SDS\Services\PublishClock::nowUtc();
    // Publish all languages of $version from $base (as the publishers do) and record it.
    $publish = static function (int $fgId, int $version, array $base, ?array $langs = null, string $summary = 'Bulk publish', ?string $at = null) use ($db, $languages, $now): void {
        foreach ($langs ?? $languages as $lang) {
            $sds = (new SDSGenerator())->generateFromBase($base, $lang);
            $db->insert('sds_versions', ['finished_good_id' => $fgId, 'language' => $lang, 'version' => $version, 'status' => 'published',
                'effective_date' => substr($at ?? $now, 0, 10), 'published_at' => $at ?? $now, 'snapshot_json' => SDSGenerator::snapshotJson($sds),
                'pdf_path' => 'public/generated-pdfs/zzghr_' . $fgId . '_v' . $version . '_' . $lang . '.pdf', 'change_summary' => $summary]);
            State::recordPublish($db, $fgId, $version, $base['globalHazardRules'] ?? null);
        }
    };
    $offBase = static fn (int $fgId): array => (new SDSGenerator())->withGlobalHazardRules([])->computeBase($fgId);
    foreach (['ZZGHR1', 'ZZGHR2', 'ZZGHR3', 'ZZGHR4', 'ZZGHR5'] as $c) {
        $publish($ids[$c], 1, $offBase($ids[$c]));
    }
    $st1 = $db->fetch('SELECT * FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR1']]);
    check($st1 !== null && (int) $st1['version'] === 1 && $st1['signature'] === '' && $st1['pre_codes'] === '[]' && $st1['source'] === 'publish' && (int) $st1['mixed'] === 0,
        'published without the rules: the state row (version 1, no codes, no outcome)', $st1);

    $p = $plan();
    $el = $byCode($mine($p['eligible']));
    check(isset($el['ZZGHR1']) && str_contains((string) ($el['ZZGHR1']['hazard_rules']['reason'] ?? ''), 'adds Eye Irritation - Category 2B (H320)')
        && (int) ($el['ZZGHR1']['current_version'] ?? 0) === 1, 'planner: ZZGHR1 eligible because the rule adds Eye Irritation 2B', $el['ZZGHR1'] ?? null);
    check(isset($el['ZZGHR5']) && ($el['ZZGHR5']['hazard_rules']['reason'] ?? '') === 'Global hazard rule change: adds Eye Irritation - Category 2A (H319); removes H320',
        'planner (D4): ZZGHR5 "adds Eye Irritation - Category 2A (H319); removes H320"', $el['ZZGHR5'] ?? null);
    check(!isset($el['ZZGHR2']) && !isset($el['ZZGHR3']) && !isset($el['ZZGHR4UV']) && isset($el['ZZGHR6']) && empty($el['ZZGHR6']['hazard_rules']),
        'outside scope, Replace override and exempt: not eligible; the never-published product is eligible as before (no rule flag)', array_keys($el));
    $codesInOrder = array_column($mine($p['eligible']), 'product_code');
    check(array_search('ZZGHR6', $codesInOrder, true) < array_search('ZZGHR1', $codesInOrder, true), 'rule entries come after the other eligible products', $codesInOrder);
    check(isset($p['hazard_rules']) && $p['hazard_rules']['halted'] === null, 'the plan carries the rule block');
    $up = BP::computeEligibleFinishedGoods($db, true);
    check(!isset($up['hazard_rules']) && !in_array('ZZGHR1', array_column($up['eligible'], 'product_code'), true) && !in_array('ZZGHR1', array_column($up['blocked'], 'product_code'), true),
        'upstream mode (send holds, TSCA): no rule decision, never blocked');

    $items = BP::buildWorkItems($db, [$el['ZZGHR1']], [], $languages);
    $kinds = [];
    foreach ($items as $it) {
        $kinds[] = ($it['type'] ?? (isset($it['alias_id']) ? 'alias' : 'base')) . ':' . ($it['language'] ?? '') . ':' . (!empty($it['hazard_rules']) ? 'rule' : 'plain');
    }
    $baseItems = array_filter($items, static fn ($it) => !isset($it['type']) && !isset($it['alias_id']));
    check(count($items) === 2 * count($languages) + 1 && !in_array(false, array_map(static fn ($it) => !empty($it['hazard_rules']), $items), true)
        && array_values(array_unique(array_column($baseItems, 'version'))) === [2], 'work items: base (v2) and alias per language and the private label, all with hazard_rules', $kinds);
    $setSetting('company.emergency_phone', '');
    check(BP::buildWorkItems($db, [$el['ZZGHR1']], [], $languages) === [], 'blank company phone: nothing at all for a rule product (not even its private label)');
    $setSetting('company.emergency_phone', $phoneValue);

    $db->query("INSERT INTO sds_publish_failures (item_code, language, message, failed_at) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE message = VALUES(message), failed_at = VALUES(failed_at)", ['ZZGHR1', $first, 'ZZ test failure', $now]);
    $p = $plan();
    $retry = $byCode($mine($p['hazard_rules']['retry'] ?? []));
    check(!isset($byCode($mine($p['eligible']))['ZZGHR1']) && isset($retry['ZZGHR1']) && $retry['ZZGHR1']['reason'] === 'ZZ test failure'
        && str_contains((string) $retry['ZZGHR1']['change'], 'adds Eye Irritation - Category 2B'), 'a failure in the last 24 hours: held (listed under retry), not eligible', $retry);
    $db->query("DELETE FROM sds_publish_failures WHERE item_code = 'ZZGHR1'");

    // The cap, when no real product is in the way.
    $realRule = array_filter($plan()['eligible'], static fn ($e) => !empty($e['hazard_rules']) && !str_starts_with((string) $e['product_code'], 'ZZGHR'));
    if ($realRule === []) {
        $setSetting('sds.max_rule_republish_per_run', '1');
        $p = $plan();
        $ruleCodes = array_column(array_filter($p['eligible'], static fn ($e) => !empty($e['hazard_rules'])), 'product_code');
        check($ruleCodes === ['ZZGHR1'] && (int) $p['hazard_rules']['deferred'] === 1 && (int) $p['hazard_rules']['cap'] === 1, 'cap 1: one now (product-code order), one deferred', [$ruleCodes, $p['hazard_rules']]);
        $setSetting('sds.max_rule_republish_per_run', '0');
    } else {
        echo "  (cap check skipped: " . count($realRule) . " real products also change with the test rules switched on)\n";
    }

    // A stopped rule run: v2 written in the first language only, with the rule change summary.
    $publish($ids['ZZGHR1'], 2, $base1, [$first], BP::RULE_CHANGE_SUMMARY, gmdate('Y-m-d H:i:s', time() + 5));
    $p = $plan();
    $inc = $byCode($mine($p['incomplete']));
    check(!isset($byCode($mine($p['eligible']))['ZZGHR1']) && isset($inc['ZZGHR1']) && (int) $inc['ZZGHR1']['version'] === 2, 'v2 in one language with the rules: not a rule change, completed at v2', $inc['ZZGHR1'] ?? null);
    $ci = BP::buildWorkItems($db, [], [], $languages, [$inc['ZZGHR1']], []);
    check($ci !== [] && !in_array(false, array_map(static fn ($it) => !empty($it['hazard_rules']) && !empty($it['completion']), $ci), true)
        && count(array_filter($ci, static fn ($it) => isset($it['alias_id']))) > 0, 'the completion items (base, alias, private label) carry hazard_rules', array_map(static fn ($it) => [$it['language'], isset($it['alias_id']), $it['hazard_rules'] ?? null], $ci));
    $publish($ids['ZZGHR1'], 2, $base1, array_values(array_diff($languages, [$first])), BP::RULE_CHANGE_SUMMARY, gmdate('Y-m-d H:i:s', time() + 6));
    $p = $plan();
    check(!isset($byCode($mine($p['eligible']))['ZZGHR1']) && !isset($byCode($mine($p['incomplete']))['ZZGHR1']), 'published with the rules in every language: nothing to do');
    $ctx = Stale::context($db, [$ids['ZZGHR1'] => 2], 0);
    check(($ctx['state'][$ids['ZZGHR1']]['signature'] ?? null) === 'add=Eye Irritation - Category 2B' && empty($ctx['state'][$ids['ZZGHR1']]['mixed']), 'state: v2, the rule outcome, not mixed');

    // Alias SDSs left behind (owner, 2026-12-22: "It should also apply to all aliases of the items that are
    // impacted."). ZZGHRA1 had v1 from ZZGHR1's v1 (no rule) and got v2 with the rule; its v2 sheets are then
    // deleted (as if every language had failed), so only the older sheet remains.
    $aliasSheets = static function (int $version, string $at, string $summary) use ($db, $languages, $ids, $alias): array {
        $out = [];
        foreach ($languages as $lang) {
            $out[] = (int) $db->insert('sds_versions', ['finished_good_id' => $ids['ZZGHR1'], 'alias_id' => $alias, 'language' => $lang, 'version' => $version,
                'status' => 'published', 'effective_date' => substr($at, 0, 10), 'published_at' => $at, 'change_summary' => $summary,
                'pdf_path' => 'public/generated-pdfs/ZZGHRA1_v' . $version . sds_language_suffix($lang) . '.pdf']);
        }
        return $out;
    };
    $aliasSheets(1, $now, 'Bulk publish');
    $aliasV2 = $aliasSheets(2, gmdate('Y-m-d H:i:s', time() + 6), BP::RULE_CHANGE_SUMMARY);
    check(!isset($byCode($mine($plan()['incomplete']))['ZZGHR1']), 'alias catch-up: the alias has v2 from the rule republish in every language: nothing to do');
    $db->query('UPDATE sds_versions SET is_deleted = 1 WHERE id IN (' . implode(',', array_fill(0, count($aliasV2), '?')) . ')', $aliasV2);
    $p   = $plan();
    $inc = $byCode($mine($p['incomplete']));
    check(isset($inc['ZZGHR1']) && (int) $inc['ZZGHR1']['version'] === 2 && $inc['ZZGHR1']['missing'] === [] && ($inc['ZZGHR1']['aliases_behind'] ?? null) === ['ZZGHRA1']
        && !empty($inc['ZZGHR1']['catch_up_only']) && !isset($byCode($mine($p['eligible']))['ZZGHR1']),
        'alias catch-up: only the older (v1) alias sheet is left: the planner puts ZZGHR1 in incomplete (v2 stays its version), naming ZZGHRA1', $inc['ZZGHR1'] ?? null);
    $catchLog = BP::aliasCatchUpLogLines(BP::aliasCatchUpReport($p, ['incomplete' => []], null));
    check(in_array('  ZZGHRA1 (product ZZGHR1)', $catchLog, true), 'alias catch-up: the run log names it', $catchLog);
    $ci = isset($inc['ZZGHR1']) ? BP::buildWorkItems($db, [], [], $languages, [$inc['ZZGHR1']], []) : [];
    $ciAlias = array_values(array_filter($ci, static fn ($it) => isset($it['alias_id'])));
    $ciLangs = array_column($ciAlias, 'language');
    sort($ciLangs);
    $wantLangs = $languages;
    sort($wantLangs);
    check(count($ci) === count($languages) && $ciAlias === $ci && $ciLangs === $wantLangs
        && array_unique(array_column($ci, 'version')) === [3] && array_unique(array_column($ci, 'alias_id')) === [$alias]
        && array_unique(array_column($ci, 'alias_code')) === ['ZZGHRA1'] && !in_array(false, array_map(static fn ($it) => !empty($it['hazard_rules']) && !empty($it['completion']), $ci), true),
        'alias catch-up: completionItems() emits ZZGHRA1 in every language at its next number (v3, above the deleted v2) with hazard_rules; no base item, no private label item',
        array_map(static fn ($it) => [$it['type'] ?? 'fg', $it['alias_code'] ?? null, $it['language'], $it['version'], $it['hazard_rules'] ?? null], $ci));
    // Its publish failed in the last 24 hours: held (listed), not brought in.
    $db->query("INSERT INTO sds_publish_failures (item_code, language, message, failed_at) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE message = VALUES(message), failed_at = VALUES(failed_at)", ['ZZGHRA1', $first, 'ZZ alias failure', $now]);
    $p    = $plan();
    $held = array_values(array_filter($p['alias_catch_up_held'] ?? [], static fn ($h) => ($h['code'] ?? '') === 'ZZGHRA1'));
    check(!isset($byCode($mine($p['incomplete']))['ZZGHR1']) && count($held) === 1 && $held[0]['product_code'] === 'ZZGHR1' && $held[0]['reason'] === 'ZZ alias failure',
        'alias catch-up: a failure of ZZGHRA1 in the last 24 hours holds it (listed with the reason; tried again the next day)', $held);
    $db->query("DELETE FROM sds_publish_failures WHERE item_code = 'ZZGHRA1'");
    // The worker wrote v3 in every language: nothing the next hour (no loop).
    $aliasSheets(3, gmdate('Y-m-d H:i:s', time() + 7), BP::RULE_CHANGE_SUMMARY);
    check(!isset($byCode($mine($plan()['incomplete']))['ZZGHR1']), 'alias catch-up: once v3 is written, nothing is due the next hour (no loop)');
    $db->query('DELETE FROM sds_versions WHERE alias_id = ?', [$alias]);   // back to no alias sheet for the checks below

    // The rule deactivated: removes.
    $db->query('UPDATE global_hazard_rules SET is_active = 0 WHERE id = ?', [$ruleA]);
    $p = $plan();
    $e1 = $byCode($mine($p['eligible']))['ZZGHR1'] ?? null;
    check($e1 !== null && ($e1['hazard_rules']['reason'] ?? '') === 'Global hazard rule change: removes Eye Irritation - Category 2B (H320)', 'rule deactivated: "removes Eye Irritation - Category 2B (H320)"', $e1);
    // Review finding: the worker skips a rule change taken back during the run (its own function, run for real).
    $wkSrc = str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/scripts/publish-worker.php'));
    $fnAt  = strpos($wkSrc, 'function ruleChangeGone(');
    if ($fnAt !== false && !function_exists('ruleChangeGone')) {
        eval("use SDS\\Core\\Database; use SDS\\Services\\SDSGenerator;\n" . substr($wkSrc, $fnAt, (int) strpos($wkSrc, 'function writeWorkerProgress(') - $fnAt));
    }
    $wItems = BP::buildWorkItems($db, $e1 === null ? [] : [$e1], [], $languages);
    $wBase  = array_values(array_filter($wItems, static fn ($it) => !isset($it['type']) && !isset($it['alias_id'])))[0] ?? [];
    $wPl    = array_values(array_filter($wItems, static fn ($it) => ($it['type'] ?? '') === 'private_label'))[0] ?? [];
    $runGone = static function (array $item) use ($ids, $db): bool {
        $baseCache = [];
        $gates     = [];
        return function_exists('ruleChangeGone') && ruleChangeGone($item, $ids['ZZGHR1'], $baseCache, $gates, new SDSGenerator(), $db);
    };
    check((int) ($wBase['rule_from_version'] ?? 0) === 2 && (int) ($wPl['rule_from_version'] ?? 0) === 2 && $runGone($wBase) === false && $runGone($wPl) === false,
        'worker: the rule still off when it reaches ZZGHR1: published as planned (its items carry the planned version 2)', [$wBase, $wPl]);
    $db->query('UPDATE global_hazard_rules SET is_active = 1 WHERE id = ?', [$ruleA]);
    check($runGone($wBase) === true && $runGone($wPl) === true && $runGone(['completion' => true] + $wBase) === false,
        'worker: the rule switched back on before it ran (its v2 outcome again): the base and private label items are skipped; a completion item never is');
    $db->query('UPDATE global_hazard_rules SET is_active = 0 WHERE id = ?', [$ruleA]);
    // Read back from the snapshot: the same decision.
    $db->query('DELETE FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR1']]);
    $p = $plan();
    $e1b = $byCode($mine($p['eligible']))['ZZGHR1'] ?? null;
    $stB = $db->fetch('SELECT * FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR1']]);
    check($e1b !== null && ($e1b['hazard_rules']['reason'] ?? '') === ($e1['hazard_rules']['reason'] ?? 'x') && ($stB['source'] ?? '') === 'snapshot' && (int) $stB['version'] === 2
        && $stB['pre_codes'] === '[]' && $stB['signature'] === 'add=Eye Irritation - Category 2B', 'state row deleted: read back from the v2 snapshot (meta record), the same decision', $stB);
    // A product published before the feature: its Section 2 codes are its codes before the rules.
    $db->query('DELETE FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR5']]);
    Stale::context($db, [$ids['ZZGHR5'] => 1], 10);
    $st5 = $db->fetch('SELECT * FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR5']]);
    check($st5 !== null && $st5['source'] === 'snapshot' && json_decode((string) $st5['pre_codes'], true) === $b5['globalHazardRules']['pre_codes'] && $st5['signature'] === '',
        'a sheet published without rules (no meta): its Section 2 codes equal the codes generation sees before the rules', [$st5, $b5['globalHazardRules']['pre_codes']]);
    // NULL snapshots: unreadable, never listed.
    $db->query('UPDATE sds_versions SET snapshot_json = NULL WHERE finished_good_id = ? AND version = 2 AND alias_id IS NULL', [$ids['ZZGHR1']]);
    $db->query('DELETE FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR1']]);
    $p = $plan();
    $stU = $db->fetch('SELECT * FROM global_hazard_rule_state WHERE finished_good_id = ?', [$ids['ZZGHR1']]);
    check(!isset($byCode($mine($p['eligible']))['ZZGHR1']) && ($stU['source'] ?? '') === 'unreadable' && $stU['pre_codes'] === null && (int) $p['hazard_rules']['unreadable'] >= 1,
        'no snapshot: marked unreadable (unknown, never "no codes"), not listed, counted', [$stU, $p['hazard_rules']]);

    // SDS Update Required: the scan reason and its row resolving once republished.
    $ctx5 = Stale::context($db, [$ids['ZZGHR5'] => 1], 0);
    $fg5  = $db->fetch('SELECT id, product_code, description, hazard_override_mode, hazard_override_json FROM finished_goods WHERE id = ?', [$ids['ZZGHR5']]);
    $d5   = Stale::decide($ctx5, $fg5 + ['printed_code' => sds_pack_code((string) $fg5['product_code'])], 1);
    check($d5 !== null && str_starts_with($d5['reason'], Stale::QUEUE_REASON_PREFIX), 'scan: the reason starts with the queue prefix', $d5);
    $q = (int) $db->insert('sds_update_queue', ['finished_good_id' => $ids['ZZGHR5'], 'reason' => $d5['reason'] ?? 'x', 'source_type' => 'finished_good', 'source_id' => $ids['ZZGHR5']]);
    check(Stale::resolveQueueRows($db) >= 0 && $db->fetch('SELECT status FROM sds_update_queue WHERE id = ?', [$q])['status'] === 'pending', 'still changing: the row stays pending');
    $publish($ids['ZZGHR5'], 2, (new SDSGenerator())->computeBase($ids['ZZGHR5']), null, BP::RULE_CHANGE_SUMMARY, gmdate('Y-m-d H:i:s', time() + 7));
    Stale::resolveQueueRows($db);
    $qr = $db->fetch('SELECT status, resolved_by, resolved_at FROM sds_update_queue WHERE id = ?', [$q]);
    check($qr['status'] === 'completed' && $qr['resolved_by'] === null && $qr['resolved_at'] !== null, 'republished with the rule: the row is completed', $qr);
    // Review finding: a rule row also stands for changes other writers did not queue while it was pending.
    $q2 = (int) $db->insert('sds_update_queue', ['finished_good_id' => $ids['ZZGHR5'], 'reason' => $d5['reason'] ?? 'Global hazard rule change: x', 'source_type' => 'finished_good', 'source_id' => $ids['ZZGHR5']]);
    $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() + 60), $ids['ZZGHR5']]);
    Stale::resolveQueueRows($db);
    $qr2 = $db->fetch('SELECT status, reason FROM sds_update_queue WHERE id = ?', [$q2]);
    check($qr2['status'] === 'pending' && str_starts_with((string) $qr2['reason'], 'Product data or SDS text edited on '),
        'rule change gone but the product edited since its SDS: the row stays pending with that reason', $qr2);
    $db->query('UPDATE finished_goods SET updated_at = ? WHERE id = ?', [$old, $ids['ZZGHR5']]);
    $db->query("UPDATE sds_update_queue SET status = 'dismissed' WHERE id = ?", [$q2]);

    // Fail closed.
    $db->query("UPDATE global_hazard_rules SET is_active = 1, classification_key = 'Flammable Liquids - Category 2' WHERE id = ?", [$ruleA]);
    try {
        (new SDSGenerator())->computeBase($ids['ZZGHR1']);
        check(false, 'an invalid active rule stops computeBase()');
    } catch (GlobalHazardRuleException $ex) {
        check(str_contains($ex->getMessage(), 'cannot run'), 'an invalid active rule stops computeBase() (fail closed)', $ex->getMessage());
    }
    $p = $plan();
    check(is_string($p['hazard_rules']['halted'] ?? null) && str_contains((string) $p['hazard_rules']['halted'], 'ZZ Eye irritation default')
        && array_filter($mine($p['eligible']), static fn ($e) => !empty($e['hazard_rules'])) === [],
        'the planner halts its rule decisions (no rule entry) and says why', $p['hazard_rules'] ?? null);
    check(in_array("Global hazard rules: STOPPED: " . $p['hazard_rules']['halted'], BP::hazardRuleLogLines(BP::hazardRuleReport($p, null)), true), '... and the run log says STOPPED');
    // Review finding: fixed in place. Its corrected edits are previewed with the other active rules (so
    // "Save these changes" carries the fingerprint); its own preview and an unchanged edit stay stopped.
    $savedA = Store::find($db, $ruleA);
    $fixIn  = ['name' => (string) $savedA['name'], 'classification_key' => 'Eye Irritation - Category 2B', 'unless_codes' => '',
        'only_apply_json' => R::canonicalRowsJson((array) $savedA['only_apply']), 'exemptions_json' => R::canonicalRowsJson((array) $savedA['exemptions']),
        'sort_order' => (string) $savedA['sort_order'], 'notes' => ''];
    $fixV   = R::validateRule($fixIn, Store::otherNames($db, $ruleA), (int) $savedA['sort_order']);
    $fixPv  = Preview::build($db, $fixV['rule'] + ['id' => $ruleA, 'is_active' => true, 'revision' => (int) $savedA['revision'], 'corrupt' => false], Preview::MODE_SAVE);
    $fixRows = array_column($fixPv['rows'] ?? [], null, 'code');
    check($fixV['errors'] === [] && empty($fixPv['halted']) && str_contains((string) ($fixPv['fixing'] ?? ''), 'cannot run')
        && ($fixRows['ZZGHR4UV']['result'] ?? '') === R::RESULT_EXEMPT && ($fixRows['ZZGHR3']['result'] ?? '') === R::RESULT_REPLACE,
        'the invalid active rule\'s corrected edits: previewed (not stopped), with a note that saving starts generation again', [$fixPv['halted'] ?? null, $fixPv['fixing'] ?? null]);
    check(is_string(Preview::build($db, $savedA, Preview::MODE_DEACTIVATE)['halted'] ?? null)
        && is_string(Preview::build($db, ['classification_key' => 'Flammable Liquids - Category 2'] + $fixV['rule'] + ['id' => $ruleA, 'is_active' => true, 'corrupt' => false], Preview::MODE_SAVE)['halted'] ?? null),
        'its own preview and edits that still cannot run stay stopped');
    $db->query("UPDATE global_hazard_rules SET classification_key = 'Eye Irritation - Category 2B' WHERE id = ?", [$ruleA]);
    // ------------------------------------------------------------------
    echo "\nLabels (part 3 checks; labels are generated live)\n";
    $tpl = $db->fetch("SELECT * FROM label_templates WHERE name = 'OL835' LIMIT 1") ?? \SDS\Models\LabelTemplate::getDefault();
    // The first label's text in drawing order (a wrapped statement stays in one piece; the label's
    // other columns, e.g. the Spanish header, are not interleaved line by line).
    $labelText = static function (string $pdf): string {
        $runs = array_filter(PdfText::fromString($pdf)->runs(1), static fn (array $r): bool => !$r['invisible'] && trim((string) $r['text']) !== '');
        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', array_column($runs, 'text'))));
    };
    if ($tpl === null) {
        echo "  (label checks skipped: no label template)\n";
    } else {
        $esHeader = ['product_type' => 'TINTAS', 'importer_name' => 'ZZ IMPORTADOR', 'importer_address' => "CALLE 1\nTEL. +52 55 0000 0000",
            'product_code' => 'ZZ', 'lot' => '261222001', 'manufacture_date' => '22/12/2026', 'net_kg' => '22.68'];
        // As LabelController does: generate() in English / Spanish, then the English GHS label (the default
        // template and OL835) and the Mexico / South America label (OL835).
        $tplDefault = \SDS\Models\LabelTemplate::getDefault() ?? $tpl;
        $enP = ['Wash hands thoroughly after handling', 'IF IN EYES: Rinse cautiously with water for several minutes', 'If eye irritation persists: Get medical advice/attention'];
        $esP = ['Lavarse concienzudamente tras la manipulación', 'EN CASO DE CONTACTO CON LOS OJOS: Aclarar cuidadosamente con agua', 'Si persiste la irritación ocular: Consultar a un médico'];
        $hasAll = static function (string $text, array $needles): bool {
            foreach ($needles as $n) {
                if (!str_contains($text, $n)) {
                    return false;
                }
            }
            return true;
        };
        foreach (['ZZGHR1' => 'applied', 'ZZGHR4' => 'exempt', 'ZZGHR5' => 'upgrade', 'ZZGHR8' => 'upgrade', 'ZZGHR7' => 'has319'] as $c => $kind) {
            $fgRow = \SDS\Models\FinishedGood::findById($ids[$c]);
            $sdsEn = (new SDSGenerator())->generate($ids[$c], 'en');
            $en = $labelText((new \SDS\Services\LabelPDFService())->generateFromTemplate($sdsEn, $fgRow, '261222001', $tpl, 1, '50 LBS'));
            $enD = $labelText((new \SDS\Services\LabelPDFService())->generateFromTemplate($sdsEn, $fgRow, '261222001', $tplDefault, 1, '50 LBS'));
            $es = $labelText((new \SDS\Services\LabelPDFService())->generateSpanishFromTemplate((new SDSGenerator())->generate($ids[$c], 'es'), $tpl, 1, ['product_code' => $c] + $esHeader));
            $code = (string) $fgRow['product_code'];
            if ($kind === 'applied') {
                foreach (['OL835' => $en, (string) $tplDefault['name'] => $enD] as $tn => $t) {
                    check(str_contains($t, 'WARNING') && str_contains($t, 'Causes eye irritation.') && $hasAll($t, $enP) && str_contains($t, 'No GHS pictograms required')
                        && !str_contains($t, 'Not classified'),
                        "English GHS label ({$tn}) of {$code} (the rule applies): WARNING, \"Causes eye irritation\" (H320), P264, P305+P351+P338, P337+P313", $t);
                }
                check(str_contains($es, 'ATENCIÓN') && str_contains($es, 'Provoca irritación ocular.') && $hasAll($es, $esP) && !str_contains($es, 'No clasificado'),
                    "Spanish (Mexico / South America) label of {$code}: ATENCIÓN, \"Provoca irritación ocular\" and its three P statements", $es);
            } elseif ($kind === 'exempt') {
                foreach (['OL835' => $en, (string) $tplDefault['name'] => $enD] as $tn => $t) {
                    check(!str_contains($t, 'eye irritation') && !str_contains($t, 'WARNING') && !str_contains($t, 'Wash hands') && str_contains($t, 'Not classified'),
                        "English GHS label ({$tn}) of {$code} (exempt): no signal word, no eye irritation, no P statements, not classified", $t);
                }
                check(!str_contains($es, 'irritación ocular') && !str_contains($es, 'ATENCIÓN') && !str_contains($es, 'Lavarse') && str_contains($es, 'No clasificado'),
                    "Spanish label of {$code} (exempt): no signal word, no eye irritation, not classified", $es);
            } elseif ($kind === 'has319') {
                // The override types H319 alone (no P statements): the label is what it is with the rules off.
                $offEn = $labelText((new \SDS\Services\LabelPDFService())->generateFromTemplate((new SDSGenerator())->withGlobalHazardRules([])->generate($ids[$c], 'en'), $fgRow, '261222001', $tpl, 1, '50 LBS'));
                $offEs = $labelText((new \SDS\Services\LabelPDFService())->generateSpanishFromTemplate((new SDSGenerator())->withGlobalHazardRules([])->generate($ids[$c], 'es'), $tpl, 1, ['product_code' => $c] + $esHeader));
                check($en === $offEn && str_contains($en, 'Causes serious eye irritation') && !str_contains($en, 'Causes eye irritation'),
                    "English GHS label of {$code} (already has H319: the 2B rule is skipped): as with the rules off, no H320", [$en, $offEn]);
                check($es === $offEs && str_contains($es, 'Provoca irritación ocular grave') && substr_count($es, 'Provoca irritación ocular') === 1,
                    "Spanish label of {$code} (already has H319): as with the rules off, no H320", [$es, $offEs]);
            } else {
                $what = 'D4 upgrade: H319, H320 gone';
                foreach (['OL835' => $en, (string) $tplDefault['name'] => $enD] as $tn => $t) {
                    check(str_contains($t, 'WARNING') && str_contains($t, 'Causes serious eye irritation') && !str_contains($t, 'Causes eye irritation')
                        && str_contains($t, 'Wear protective gloves/protective clothing/eye protection'),
                        "English GHS label ({$tn}) of {$code} ({$what}): \"Causes serious eye irritation\" and P280", $t);
                }
                check(str_contains($es, 'ATENCIÓN') && str_contains($es, 'Provoca irritación ocular grave') && substr_count($es, 'Provoca irritación ocular') === 1,
                    "Spanish label of {$code} ({$what}): only \"Provoca irritación ocular grave\"", $es);
            }
            if ($c === 'ZZGHR1' || $c === 'ZZGHR4') {
                echo "    label text {$code} (English, OL835): " . mb_substr($en, 0, 400) . "\n";
                echo "    label text {$code} (Spanish, OL835): " . mb_substr($es, 0, 400) . "\n";
            }
        }
    }

    // ------------------------------------------------------------------
    echo "\nRules page (part 3)\n";
    $auditActions = static fn (int $id): array => array_column($db->fetchAll(
        "SELECT action FROM audit_log WHERE entity_type = 'global_hazard_rule' AND entity_id = ? ORDER BY id", [(string) $id]), 'action');
    $input = ['name' => 'ZZ GHR page draft', 'classification_key' => 'Skin Irritation - Category 2', 'unless_codes' => 'h334',
        'only_apply_json' => '[[{"field":"description","op":"starts_with","value":"ZZ "},{"field":"code","op":"starts_with","value":"zzghr"}]]', 'exemptions_json' => '[]', 'sort_order' => '', 'notes' => 'ZZ'];
    $v = R::validateRule($input, Store::otherNames($db), Store::nextSortOrder($db));
    check($v['errors'] === [] && $v['rule']['sort_order'] === Store::nextSortOrder($db) && $v['rule']['sort_order'] > 900020, 'validate: a new rule goes last (highest order + 10)', $v);
    $did = Store::create($db, $v['rule'], $uid);
    $d0 = Store::find($db, $did);
    check($d0 !== null && !$d0['is_active'] && (int) $d0['revision'] === 1 && $d0['unless_codes'] === ['H334'] && $auditActions($did) === ['create'],
        'create: a draft (inactive, revision 1), audited', [$d0, $auditActions($did)]);
    $same = Store::update($db, $did, $v['rule'], $uid);
    check($same['changed'] === false && $auditActions($did) === ['create'] && (int) Store::find($db, $did)['revision'] === 1, 'an unchanged save writes nothing (no audit row, same revision)');
    $renamed = Store::update($db, $did, ['name' => 'ZZ GHR page draft 2'] + $v['rule'], $uid);
    check($renamed['changed'] && !$renamed['revised'] && (int) Store::find($db, $did)['revision'] === 1 && $auditActions($did) === ['create', 'update'],
        'a rename is audited but keeps the revision');
    $fpBefore = Store::fingerprint(Store::find($db, $did));
    $draftRow = Store::find($db, $did);
    $docCounts = static fn (): array => [(int) $db->fetch('SELECT COUNT(*) AS n FROM sds_versions')['n'], (int) $db->fetch('SELECT COUNT(*) AS n FROM private_label_sds')['n'],
        (int) $db->fetch('SELECT COUNT(*) AS n FROM sds_generation_trace')['n']];
    $docsBefore = $docCounts();
    // An alias of ZZGHR2 whose internal code carries a pack size (2026-12-22): the preview reads aliases by
    // their internal base (internal_code_base), as the publishers do.
    $db->insert('aliases', ['customer_code' => 'ZZGHRA2', 'customer_code_base' => 'ZZGHRA2', 'internal_code' => 'ZZGHR2-5G', 'internal_code_base' => 'ZZGHR2', 'description' => 'ZZ alias varnish']);
    $pv = Preview::build($db, $draftRow, Preview::MODE_ACTIVATE);
    $pvRows = [];
    foreach ($pv['rows'] ?? [] as $r) {
        $pvRows[(string) $r['code']] = $r;
    }
    check(($pvRows['ZZGHR2']['result'] ?? '') === R::RESULT_APPLIED && in_array('new', $pvRows['ZZGHR2']['buckets'], true)
        && ($pvRows['ZZGHR2']['change'] ?? '') === 'adds Skin Irritation - Category 2 (H315)',
        'preview (activate): ZZGHR2 gets it, new on its SDS, "adds Skin Irritation - Category 2 (H315)" at the next bulk publish', $pvRows['ZZGHR2'] ?? null);
    check(($pvRows['ZZGHR3']['result'] ?? '') === R::RESULT_REPLACE && in_array('pending', $pvRows['ZZGHR6']['buckets'] ?? [], true)
        && in_array('unknown', $pvRows['ZZGHR1']['buckets'] ?? [], true) && ($pvRows['ZZGHR1']['change'] ?? 'x') === '',
        'preview: ZZGHR3 Replace override, ZZGHR6 not published yet, ZZGHR1 (no snapshot) could not be checked and is never a change',
        [$pvRows['ZZGHR3']['result'] ?? null, $pvRows['ZZGHR6']['buckets'] ?? null, $pvRows['ZZGHR1']['buckets'] ?? null]);
    // Aliases (2026-12-22): the codes each product's alias SDSs print, from the database.
    check(($pvRows['ZZGHR1']['aliases'] ?? null) === ['ZZGHRA1'] && ($pvRows['ZZGHR2']['aliases'] ?? null) === ['ZZGHRA2'] && ($pvRows['ZZGHR3']['aliases'] ?? null) === [],
        'preview: each row lists the codes its alias SDSs print (ZZGHR1: ZZGHRA1; ZZGHR2: ZZGHRA2, by its internal base; ZZGHR3: none)',
        [$pvRows['ZZGHR1']['aliases'] ?? null, $pvRows['ZZGHR2']['aliases'] ?? null, $pvRows['ZZGHR3']['aliases'] ?? null]);
    $xl = [];
    foreach (Preview::exportRows($pv) as $xr) {
        $xl[(string) $xr[0]] = $xr;
    }
    check((Preview::exportHeaders(Preview::MODE_ACTIVATE)[2] ?? '') === 'Aliases' && ($xl['ZZGHR1'][2] ?? null) === 'ZZGHRA1' && ($xl['ZZGHR3'][2] ?? null) === '',
        'Excel download: the Aliases column has every code (ZZGHR1: ZZGHRA1; ZZGHR3: empty)', [$xl['ZZGHR1'] ?? null, $xl['ZZGHR3'] ?? null]);
    check(($pvRows['ZZGHR2']['status'] ?? '') === 'next' && (int) ($pv['also']['alias_groups'] ?? 0) >= 1
        && (int) $pv['also']['alias_groups'] === Preview::aliasGroupsRepublished($pv['rows']),
        'preview: "Republished with them" counts the alias SDSs of the products the next runs republish (ZZGHR2\'s ZZGHRA2 among them)',
        [$pvRows['ZZGHR2']['status'] ?? null, $pv['also'] ?? null]);
    // Only a product the next runs republish brings its alias SDSs and private label items (ZZGHRPL1 on ZZGHR1).
    $also  = new \ReflectionMethod(Preview::class, 'alsoRepublished');
    $row1  = ['id' => $ids['ZZGHR1'], 'code' => 'ZZGHR1', 'change' => 'adds Eye Irritation - Category 2B (H320)', 'aliases' => ['ZZGHRA1']];
    $alsoN = $also->invoke(null, $db, [$row1 + ['status' => 'next']], count($languages));
    $alsoW = $also->invoke(null, $db, [$row1 + ['status' => 'waiting']], count($languages));
    check($alsoN['alias_groups'] === 1 && $alsoN['pl_items'] === 1 && $alsoN['frozen'] === [] && $alsoW['alias_groups'] === 0 && $alsoW['pl_items'] === 0,
        'alsoRepublished(): a product the next runs republish counts its alias group and its private label item; one waiting counts neither', [$alsoN, $alsoW]);
    // D4 in the preview: rule B off, an unsaved Eye 2A draft for ZZGHR5 (published with 2A replacing its H320).
    $db->query('UPDATE global_hazard_rules SET is_active = 0 WHERE id = ?', [$ruleB]);
    $up = R::validateRule(['name' => 'ZZ GHR upgrade', 'classification_key' => 'Eye Irritation - Category 2A',
        'only_apply_json' => '[[{"field":"code","op":"equals","value":"zzghr5"}]]'], Store::otherNames($db), 1);
    $pu = Preview::build($db, $up['rule'] + ['id' => 0, 'is_active' => false], Preview::MODE_SAVE);
    $r5 = array_values(array_filter($pu['rows'] ?? [], static fn ($r) => $r['code'] === 'ZZGHR5'))[0] ?? null;
    check($r5 !== null && in_array('upgrade', $r5['buckets'], true) && ($pu['by']['upgrades']['removes H320, adds H319'] ?? 0) === 1
        && $r5['reason'] === 'Applied: replaced H320 with H319' && $r5['change'] === '' && !in_array('new', $r5['buckets'], true),
        'preview (D4): ZZGHR5 in "Upgrades: removes H320, adds H319", already on its SDS, no change', [$r5, $pu['by']['upgrades'] ?? null]);
    $db->query('UPDATE global_hazard_rules SET is_active = 1 WHERE id = ?', [$ruleB]);

    check(Store::setActive($db, $did, true, $uid) && (int) Store::find($db, $did)['revision'] === 2 && Store::find($db, $did)['activated_at'] !== null
        && !Store::setActive($db, $did, true, $uid) && $auditActions($did) === ['create', 'update', 'activate'] && Store::fingerprint(Store::find($db, $did)) !== $fpBefore,
        'activate: revision + 1, activated_at set, audited; activating again does nothing; the fingerprint changes');
    $hc2 = (new SDSGenerator())->computeBase($ids['ZZGHR2'])['hazardResult']['hazard_classes'] ?? [];
    check(in_array('H315', array_merge([], ...array_map(static fn ($c) => (array) $c['h_codes'], $ruleClasses($hc2))), true),
        'the activated rule reaches generation (ZZGHR2 gets H315)', $ruleClasses($hc2));
    $order = static fn (): array => array_map(static fn ($r) => (int) $r['id'], Store::allRules($db));
    $before = $order();
    $moved = Store::move($db, $did, 'up', $uid);
    $after = $order();
    $pos = array_search($did, $before, true);
    check($moved !== null && $moved['moved'] && $moved['active'] && array_search($did, $after, true) === $pos - 1
        && array_map(static fn ($r) => (int) $r['sort_order'], Store::allRules($db)) === array_map(static fn ($i) => ($i + 1) * 10, array_keys($after))
        && in_array('reorder', $auditActions($did), true), 'move up: one place earlier, every rule renumbered 10, 20, ..., audited', [$before, $after]);
    check(Store::delete($db, $did, $uid) === false && Store::find($db, $did) !== null, 'an active rule cannot be deleted');
    check(Store::setActive($db, $did, false, $uid) && Store::delete($db, $did, $uid) && Store::find($db, $did) === null
        && array_slice($auditActions($did), -2) === ['deactivate', 'delete'], 'deactivate, then delete: both audited');
    $del = $db->fetch("SELECT diff_json FROM audit_log WHERE entity_type = 'global_hazard_rule' AND entity_id = ? AND action = 'delete'", [(string) $did]);
    check(str_contains((string) ($del['diff_json'] ?? ''), 'Skin Irritation - Category 2') && str_contains((string) ($del['diff_json'] ?? ''), 'starts_with'), 'the delete audit row keeps the whole definition', $del);
    $bad = Store::create($db, $v['rule'], $uid);
    $db->query("UPDATE global_hazard_rules SET classification_key = 'Flammable Liquids - Category 2' WHERE id = ?", [$bad]);
    try {
        Store::setActive($db, $bad, true, $uid);
        check(false, 'activating a rule that cannot run is refused');
    } catch (GlobalHazardRuleException $ex) {
        check(str_contains($ex->getMessage(), 'cannot be activated') && !Store::find($db, $bad)['is_active'], 'activating a rule that cannot run is refused', $ex->getMessage());
    }
    $panel4 = Preview::forFinishedGood($db, \SDS\Models\FinishedGood::findById($ids['ZZGHR4']));
    $panel3 = Preview::forFinishedGood($db, \SDS\Models\FinishedGood::findById($ids['ZZGHR3']));
    $lineFor = static fn (?array $panel, string $rule): string => (string) (array_values(array_filter($panel['lines'] ?? [], static fn ($l) => $l['rule'] === $rule))[0]['text'] ?? '');
    check($lineFor($panel4, 'ZZ Eye irritation default') === 'Exempt: row 1 (code ends with "uv")'
        && $lineFor($panel3, 'ZZ Eye irritation default') === 'Skipped: hazard override in Replace mode',
        'finished-good panel: ZZGHR4UV exempt (row 1), ZZGHR3 skipped for its Replace override', [$panel4, $panel3]);
    $panel1 = Preview::forFinishedGood($db, \SDS\Models\FinishedGood::findById($ids['ZZGHR1']));
    $panel2 = Preview::forFinishedGood($db, \SDS\Models\FinishedGood::findById($ids['ZZGHR2']));
    check(($panel1['aliases'] ?? null) === ['ZZGHRA1'] && ($panel2['aliases'] ?? null) === ['ZZGHRA2'] && ($panel4['aliases'] ?? null) === [],
        'finished-good panel: the codes its alias SDSs print (ZZGHR1: ZZGHRA1; ZZGHR2: ZZGHRA2, by its internal base; ZZGHR4UV: none)',
        [$panel1['aliases'] ?? null, $panel2['aliases'] ?? null, $panel4['aliases'] ?? null]);
    $ov = Preview::overview($db, 0);
    check($ov['available'] && $ov['checked'] && $ov['halted'] === null && array_key_exists($ruleA, $ov['applies']) && array_key_exists($ruleB, $ov['applies']),
        'list page overview: counts per active rule', $ov);
    check($docCounts() === $docsBefore, 'the previews, the finished-good panel and the overview write no SDS version, private label document or trace', [$docsBefore, $docCounts()]);

    // ------------------------------------------------------------------
    // Hand publish (owner, 2026-12-22): the SDS page and SDS Update Required have no review gate, so their alias
    // warning promises a bulk catch-up only for a product bulk publish may complete (BP::aliasCatchUpBlock()).
    echo "\nAlias catch-up after a hand publish: may bulk publish complete the product?\n";
    check(BP::aliasCatchUpBlock($db, ['fg' => $ids['ZZGHR1'], 'rm' => null]) === null, 'ZZGHR1 (reviewed, published): bulk publish may complete it');
    $rm9 = (int) $db->insert('raw_materials', ['internal_code' => 'ZZGHRRM9', 'supplier_product_name' => 'ZZ NOT REVIEWED', 'physical_state' => 'Liquid']);   // no review, no constituents
    $ids['ZZGHR9'] = $fg('ZZGHR9', 'ZZ Test Base 9');
    $db->query('UPDATE formula_lines fl JOIN formulas f ON f.id = fl.formula_id SET fl.raw_material_id = ? WHERE f.finished_good_id = ?', [$rm9, $ids['ZZGHR9']]);
    check(BP::aliasCatchUpBlock($db, ['fg' => $ids['ZZGHR9'], 'rm' => null]) === BP::ALIAS_CATCH_UP_BLOCK_FG,
        'ZZGHR9 (a raw material not reviewed, Rule 1): blocked, with the reason');
    $db->query('UPDATE formula_lines fl JOIN formulas f ON f.id = fl.formula_id SET fl.raw_material_id = ? WHERE f.finished_good_id = ?', [$rmId, $ids['ZZGHR9']]);
    $db->query('UPDATE finished_goods SET is_active = 0 WHERE id = ?', [$ids['ZZGHR9']]);
    check(BP::aliasCatchUpBlock($db, ['fg' => $ids['ZZGHR9'], 'rm' => null]) === 'it is inactive or has no current formula', 'ZZGHR9 inactive: never completed by bulk publish');
    // Rule 3: ZZGHR10 contains ZZGHR9 (inactive, never published) and was just published (fresh). The full mode keeps
    // it out of 'incomplete', so a left-behind alias of it would wait for ever: 'components_waiting'.
    $ids['ZZGHR10'] = $fg('ZZGHR10', 'ZZ Test Base 10');
    $db->query('UPDATE formula_lines fl JOIN formulas f ON f.id = fl.formula_id SET fl.raw_material_id = NULL, fl.finished_good_component_id = ? WHERE f.finished_good_id = ?',
        [$ids['ZZGHR9'], $ids['ZZGHR10']]);
    $t10 = gmdate('Y-m-d H:i:s', time() + 8);
    foreach ($languages as $lang) {
        $db->insert('sds_versions', ['finished_good_id' => $ids['ZZGHR10'], 'language' => $lang, 'version' => 1, 'status' => 'published',
            'effective_date' => substr($t10, 0, 10), 'published_at' => $t10, 'change_summary' => 'ZZ hand publish',
            'pdf_path' => 'public/generated-pdfs/ZZGHR10_v1' . sds_language_suffix($lang) . '.pdf']);
    }
    $upPlan = BP::computeEligibleFinishedGoods($db, true);
    $idsOf  = static fn (array $list): array => array_map('intval', array_column($list, 'id'));
    check(in_array($ids['ZZGHR10'], $idsOf($upPlan['components_waiting'] ?? []), true) && !in_array($ids['ZZGHR10'], $idsOf($upPlan['blocked']), true)
        && !in_array($ids['ZZGHR1'], $idsOf($upPlan['components_waiting'] ?? []), true)
        && BP::aliasCatchUpBlock($db, ['fg' => $ids['ZZGHR10'], 'rm' => null]) === BP::ALIAS_CATCH_UP_BLOCK_FG,
        'ZZGHR10 (fresh; its component neither published nor publishable, Rule 3): components_waiting, not blocked; blocked for the catch-up',
        [$idsOf($upPlan['components_waiting'] ?? []), $ids['ZZGHR10']]);
    // Resale: ZZGHRRM1 is no resale candidate (no alias, no resale SDS); with a resale SDS of its own it is (reviewed, a composition).
    check(BP::aliasCatchUpBlock($db, ['fg' => null, 'rm' => $rmId]) === BP::ALIAS_CATCH_UP_BLOCK_RESALE, 'resale: a raw material bulk publish does not publish as resale: blocked');
    $db->insert('sds_versions', ['finished_good_id' => null, 'raw_material_id' => $rmId, 'alias_id' => null, 'language' => $first, 'version' => 1, 'status' => 'published',
        'effective_date' => substr($t10, 0, 10), 'published_at' => $t10, 'change_summary' => 'ZZ resale by hand', 'pdf_path' => 'public/generated-pdfs/ZZGHRRM1_v1.pdf']);
    check(BP::aliasCatchUpBlock($db, ['fg' => null, 'rm' => $rmId]) === null, 'resale: with its own resale SDS (reviewed, a composition): bulk publish may complete it');
} catch (\Throwable $e) {
    check(false, 'no exception: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $pdo->rollBack();
    Store::resetCache();
}

check((int) ($db->fetch("SELECT COUNT(*) AS n FROM finished_goods WHERE product_code LIKE 'ZZGHR%'")['n'] ?? 0) === 0
    && $rulesBefore() === $rulesAtStart, 'rolled back: no test rows left, the rules are as they were');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
