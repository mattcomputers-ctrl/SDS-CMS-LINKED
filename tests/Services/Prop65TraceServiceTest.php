#!/usr/bin/env php
<?php
/**
 * Prop 65 Lookup test (owner request 2026-12-16; DB-free).
 *
 * "I also need a way to see what items trip prop 65 and what raw material
 * contains the CAS number that is tripping prop65." Prop65TraceService is the
 * one source for the Prop 65 Lookup page, the Prop 65 shipping report and the
 * Prop 65 section of the raw material edit page. Checks:
 *   a. the raw material listing (the edit page rule): prop65_data decoding,
 *      legacy single entry, redirect-back rows, auto rows (effective %,
 *      trace, trade secret, last constituent wins), manual rows (auto CAS
 *      hidden, list name for non-override, typed name for override);
 *   b. the SDS column read from a Prop65Service-shaped result: Yes, Yes
 *      (trace), trade secret, bound in liquid, no type, below 0.01 %, not in
 *      the composition, manual entries the SDS does not use, errors;
 *   c. search input: CAS canonicalisation ("CAS-No." labels), digits with a
 *      check digit, codes; a raw material's share in an item;
 *   d. one item's chemistry assembled from a snapshot and an SDS base
 *      (sub-component path, concentrations, raw material % for manual
 *      entries, chemicals the SDS names without a listing, a constituent
 *      CAS with hidden characters the SDS still matches, current codes over
 *      cached ones, the warning wording in the signature; round 3: one CAS
 *      typed two ways (ZSPLIT1 / ZSPLIT3 / ZSPLIT4: summed, "below 0.01%"
 *      per composition row), a name-only entry named as one list chemical
 *      (keyed by its CAS), a manual entry CAS with hidden characters);
 *   e. wiring: computeBase keeps the pre-filter result, the edit page and the
 *      report use the service, route, permission, sidebar, migration 073,
 *      warm-up cron, docs;
 *   f. codes from a snapshot (fixes of 2026-12-16): resale items (alias
 *      representative, pack variants folded or listed on their own), what a
 *      shipped or typed code resolves to (alias, resale pack variant, the
 *      code of a resale raw material itself, private label custom codes
 *      sharing a prefix, inactive finished good, plain raw material, an alias
 *      of a No SDS required base or of nothing), folded variants named as
 *      shipped, the "Shipped in the last 3 years" match; round 3: a private
 *      label custom code two items share (both), an alias code that is also
 *      a finished good's code (pick list), the base row of a resale extra
 *      row; 2026-12-17: a private label item named after a multi-hyphen
 *      alias (ZZ-9500-2G) prints ZZ-9500 and counts as shipped when the
 *      alias shipped (matched on ZZ, the code before the first hyphen);
 *      2026-12-21 (migration 077): a private label item made from a raw
 *      material and printing its code counts as shipped when a code of that
 *      raw material shipped, also when it is no resale item.
 * The DB-backed comparison against a fresh computeBase is a separate scratch
 * check (see docs/post-update-checklist.md 3.8r).
 *
 * Run:
 *   php tests/Services/Prop65TraceServiceTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\Prop65TraceService as P;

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
        echo '       actual: ' . var_export($actual, true) . "\n";
    }
}

$src = static fn (string $rel): string => (string) @file_get_contents($basePath . '/' . $rel);

/* ======================================================================
 *  a. The raw material listing (edit page rule)
 * ====================================================================*/

echo "a. Raw material listing\n";
check(P::decodeManualData(null) === [] && P::decodeManualData('') === [] && P::decodeManualData('not json') === [], 'blank / invalid prop65_data = no entries');
check(P::decodeManualData('[{"cas_number":"50-00-0"}]') === [['cas_number' => '50-00-0']], 'JSON list kept');
check(P::decodeManualData('{"cas_number":"50-00-0"}') === [['cas_number' => '50-00-0']], 'single JSON object wrapped in a list');

$legacy = ['is_prop65' => 1, 'prop65_data' => null, 'prop65_chemical_name' => 'Lead', 'prop65_toxicity_types' => 'cancer'];
check(P::storedManualEntries($legacy) === [['chemical_name' => 'Lead', 'cas_number' => '', 'toxicity_types' => 'cancer']], 'legacy single entry when prop65_data is empty');
check(P::storedManualEntries($legacy, false) === [], 'no legacy entry after a validation error (redirect-back)');
check(P::storedManualEntries(['is_prop65' => 0] + $legacy) === [], 'legacy entry needs is_prop65');
check(P::storedManualEntries(null) === [], 'create page: no entries');

$old = ['p65_cas_number' => [3 => '71-43-2', 5 => ''], 'p65_chemical_name' => [5 => 'Typed'], 'p65_tox_cancer' => [5 => '1'], 'p65_is_override' => [5 => '1'], 'p65_is_trace' => [3 => '1']];
$rows = P::manualEntriesFromOldInput($old);
check(count($rows) === 2 && $rows[0]['cas_number'] === '71-43-2' && $rows[0]['is_trace'] === 1 && $rows[1]['chemical_name'] === 'Typed'
    && $rows[1]['toxicity_types'] === 'cancer' && $rows[1]['is_override'] === 1, 'redirect-back rows rebuilt from POST', $rows);
check(P::manualEntriesFromOldInput(['name' => 'x']) === null, 'no posted Prop 65 rows = null (stored entries shown)');

$list = [
    ['cas_number' => '50-00-0', 'chemical_name' => 'Formaldehyde (gas)', 'toxicity_type' => 'cancer'],
    ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'toxicity_type' => 'cancer, developmental'],
    ['cas_number' => '7440-02-0', 'chemical_name' => 'Nickel', 'toxicity_type' => 'cancer'],
    ['cas_number' => '100-41-4', 'chemical_name' => 'Ethylbenzene', 'toxicity_type' => 'cancer'],
];
$cons = [
    ['cas_number' => '50-00-0 ', 'pct_exact' => '0.0500', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0],
    ['cas_number' => '7440-02-0', 'pct_exact' => '', 'pct_min' => '1', 'pct_max' => '5', 'is_trade_secret' => 1],
    ['cas_number' => '100-41-4', 'pct_exact' => null, 'pct_min' => '0.2', 'pct_max' => null, 'is_trade_secret' => 0],
    ['cas_number' => '100-41-4', 'pct_exact' => null, 'pct_min' => null, 'pct_max' => '3', 'is_trade_secret' => 0],
    ['cas_number' => '67-63-0', 'pct_exact' => '90', 'is_trade_secret' => 0],
];
$auto = P::autoRows($cons, $list, 0.1);
$byCas = array_column($auto, null, 'cas_number');
check(array_column($auto, 'cas_number') === ['50-00-0', '7440-02-0', '100-41-4'], 'one auto row per list CAS found in the constituents, in list order (CAS trimmed)', array_column($auto, 'cas_number'));
check($byCas['50-00-0']['effective_pct'] === 0.05 && $byCas['50-00-0']['is_trace'] === true, 'exact % used; below the threshold = trace');
check($byCas['7440-02-0']['effective_pct'] === 5.0 && $byCas['7440-02-0']['is_trace'] === false && $byCas['7440-02-0']['is_trade_secret'] === true, 'range: maximum used; trade-secret badge');
check($byCas['100-41-4']['effective_pct'] === 3.0, 'the last constituent with the CAS gives the % (as the page showed)', $byCas['100-41-4']);
check($byCas['50-00-0']['chemical_name'] === 'Formaldehyde (gas)' && $byCas['50-00-0']['toxicity_type'] === 'cancer', 'name + toxicity from the list');

$listByCas = array_column($list, null, 'cas_number');
$entries = [
    ['cas_number' => '50-00-0', 'chemical_name' => 'dup', 'is_override' => 0],                                          // covered by auto: hidden
    ['cas_number' => '71-43-2', 'chemical_name' => 'typed long ago', 'toxicity_types' => 'Cancer', 'is_override' => 0],   // list name wins
    ['cas_number' => '9999-99-9', 'chemical_name' => 'Special', 'toxicity_types' => 'Cancer', 'is_override' => 1, 'is_trace' => 1],
    ['cas_number' => '', 'chemical_name' => 'Lead', 'toxicity_types' => 'cancer'],                                        // legacy name only
    ['cas_number' => '1234-56-6', 'chemical_name' => 'Mystery', 'is_override' => 0],                                      // not on list
];
$man = P::manualRows($entries, ['50-00-0' => true], $listByCas);
check(count($man) === 4 && $man[0]['cas_number'] === '71-43-2', 'entry whose CAS is an auto row is hidden', array_column($man, 'cas_number'));
check($man[0]['display_name'] === 'Benzene' && $man[0]['display_types'] === ['cancer', 'developmental'] && $man[0]['list_match'] === true, 'non-override: list name and types shown');
check($man[1]['display_name'] === 'Special' && $man[1]['display_types'] === ['cancer'] && $man[1]['is_override'] && $man[1]['is_trace'], 'override: typed name, normalised types, trace flag');
check($man[2]['is_legacy'] === true && $man[2]['display_name'] === 'Lead', 'legacy name-only entry flagged');
check($man[3]['list_match'] === false && $man[3]['display_name'] === 'Mystery', 'non-override CAS not on the list keeps its typed name');

/* ======================================================================
 *  b. The SDS column
 * ====================================================================*/

echo "b. SDS column\n";
$after = [
    'listed_chemicals' => [
        ['cas_number' => '50-00-0', 'chemical_name' => 'Formaldehyde (gas)', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer']],
        ['cas_number' => '100-41-4', 'chemical_name' => 'Ethylbenzene', 'concentration_pct' => 0.05, 'toxicity_type' => ['cancer']],
        ['cas_number' => '8888-88-8', 'chemical_name' => 'Untyped', 'concentration_pct' => 5, 'toxicity_type' => [], 'source' => 'manual'],
        ['cas_number' => '', 'chemical_name' => 'Lead', 'concentration_pct' => 10, 'toxicity_type' => ['cancer'], 'source' => 'manual'],
    ],
    'cancer_chemicals' => ['Formaldehyde (gas)', 'Ethylbenzene (trace)', 'Lead'],
    'repro_chemicals' => [],
    'trade_secret_conflicts' => [['cas_number' => '7440-02-0', 'chemical_name' => 'Nickel', 'raw_materials' => ['RM-TS']]],
];
$before = $after;
$before['listed_chemicals'][] = ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black', 'concentration_pct' => 10, 'toxicity_type' => ['cancer']];
$before['cancer_chemicals'][] = 'Carbon black';
$comp  = ['50-00-0' => 0.5, '100-41-4' => 0.05, '1333-86-4' => 10.0, '123-91-1' => 0.005, '7440-02-0' => 0.5];
$flags = [1 => ['is_prop65' => 1, 'hazardous_no_cas' => 0], 2 => ['is_prop65' => 0, 'hazardous_no_cas' => 0], 3 => ['is_prop65' => 0, 'hazardous_no_cas' => 1]];
$auto1 = static fn (string $cas, int $rm = 1): array => ['rm' => $rm, 'kind' => 'auto', 'cas_entered' => $cas];
$man1  = static fn (string $cas, array $x = [], int $rm = 1): array => $x + ['rm' => $rm, 'kind' => 'manual', 'cas_entered' => $cas, 'override' => false, 'legacy' => false, 'list_match' => true, 'name' => 'n'];
$col = static fn (array $chem): string => P::sdsColumn($chem, $after, $before, $comp, null, $flags)['text'];

check($col(['cas' => '50-00-0', 'sources' => [$auto1('50-00-0')]]) === 'Yes', 'named in the warning: Yes');
check($col(['cas' => '100-41-4', 'sources' => [$auto1('100-41-4')]]) === 'Yes (trace)', 'named with the trace mark: Yes (trace)');
check($col(['cas' => '', 'name' => 'lead', 'sources' => [$man1('', ['legacy' => true])]]) === 'Yes', 'name-only entry matched by name');
check($col(['cas' => '7440-02-0', 'sources' => [$auto1('7440-02-0')]]) === P::REASON_TRADE_SECRET, 'trade-secret conflict');
check($col(['cas' => '1333-86-4', 'sources' => [$auto1('1333-86-4')]]) === P::REASON_BOUND, 'named before the liquid filter, not after: bound in liquid');
check($col(['cas' => '8888-88-8', 'sources' => [$man1('8888-88-8', ['override' => true])]]) === P::REASON_NO_TYPE, 'listed without a cancer / reproductive type');
check($col(['cas' => '123-91-1', 'sources' => [$auto1('123-91-1')]]) === P::REASON_BELOW, 'below 0.01% in the composition');
check($col(['cas' => '108-88-3', 'sources' => [$auto1('108-88-3', 3)]]) === P::REASON_HAZ_NO_CAS, 'not in the composition: Hazardous, but no CAS provided');
check($col(['cas' => '108-88-3', 'sources' => [$auto1('108-88-3', 1)]]) === P::REASON_NOT_IN_COMP, 'not in the composition');
check($col(['cas' => '71-43-2', 'sources' => [$man1('71-43-2', [], 2)]]) === P::REASON_RM_FLAG_OFF, 'manual entry on a raw material not marked Prop 65');
check($col(['cas' => '1234-56-6', 'sources' => [$man1('1234-56-6', ['list_match' => false])]]) === P::REASON_NOT_ON_LIST, 'non-override entry not on the list');
check($col(['cas' => '5555-55-5', 'sources' => [$man1('5555-55-5', ['override' => true, 'name' => ' '])]]) === P::REASON_NO_NAME, 'override without a name');
check($col(['cas' => '4444-44-4', 'sources' => [$man1('4444-44-4')]]) === P::REASON_OTHER, 'anything else: not named on the SDS');
// An Override entry can print carbon black under another name; the liquid filter drops entries by CAS
// but printed names by name, so the SDS still warns about it (verifier, 2026-12-16).
$synBefore = ['listed_chemicals' => [
        ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black (airborne, unbound particles of respirable size)', 'toxicity_type' => ['cancer']],
        ['cas_number' => '1333-86-4', 'chemical_name' => 'CI Pigment Black 7', 'toxicity_type' => ['cancer'], 'source' => 'manual', 'is_override' => true],
    ], 'cancer_chemicals' => ['Carbon black (airborne, unbound particles of respirable size)', 'CI Pigment Black 7'], 'repro_chemicals' => []];
$synAfter = ['listed_chemicals' => [], 'cancer_chemicals' => ['CI Pigment Black 7'], 'repro_chemicals' => [], 'trade_secret_conflicts' => []];
$syn = P::sdsColumn(['cas' => '1333-86-4', 'sources' => [$auto1('1333-86-4'), $man1('1333-86-4', ['override' => true, 'name' => 'CI Pigment Black 7'])]],
    $synAfter, $synBefore, ['1333-86-4' => 5.0], null, $flags);
check($syn['text'] === 'Yes' && $syn['named'] === true, 'Override entry naming carbon black otherwise, in a liquid: the warning prints it, so Yes (not "bound in liquid")', $syn);
check(P::printedNames(['cas' => '1333-86-4'], $synAfter, $synBefore) === ['CI Pigment Black 7' => false], 'printed names come from the entries before the filter, kept when the printed list has them');
$synAfter2 = ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => []];
check(P::sdsColumn(['cas' => '1333-86-4', 'sources' => [$auto1('1333-86-4')]], $synAfter2, $synBefore, ['1333-86-4' => 5.0], null, $flags)['text'] === P::REASON_BOUND,
    'every name filtered out: bound in liquid');
$zero = P::sdsColumn(['cas' => '50-00-0', 'on_list' => true, 'list_cas' => '50-00-0', 'sources' => [$man1('0050-00-0', ['list_match' => false])]],
    ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => []], null, [], null, $flags);
check($zero['text'] === 'CAS entered as 0050-00-0 does not match the Prop 65 list entry 50-00-0 (re-enter it on the raw material)',
    'manual entry typed in another CAS form than the list: says so (the SDS looks the CAS up exactly)', $zero);
$err = P::sdsColumn(['cas' => '50-00-0', 'sources' => []], null, null, [], 'No current formula found', []);
check($err['text'] === 'could not be evaluated: No current formula found' && $err['named'] === false, 'SDS could not be computed: the reason says why');
check(P::sdsColumn(['cas' => '50-00-0', 'sources' => []], $after, null, $comp, null, [])['named'] === true, 'no pre-filter result: the SDS result is used for both');

/* ======================================================================
 *  c. Search input and formatting
 * ====================================================================*/

echo "c. Search input, formatting\n";
check(P::queryCas('1333-86-4') === '1333-86-4', 'plain CAS');
check(P::queryCas('  CAS No. 0001333-86-4 ') === '1333-86-4', '"CAS No." prefix and zero padding');
check(P::queryCas("13463\u{2013}67\u{2013}7") === '13463-67-7', 'typographic dashes folded');
check(P::queryCas('1333864') === '1333-86-4' && P::queryCas('1333865') === null, 'digits only: read as a CAS only with a valid check digit');
check(P::queryCas('R1055-50') === null && P::queryCas('E1043') === null && P::queryCas('5562') === null, 'codes are not CAS numbers');
check(P::queryCas('CAS-No 1333-86-4') === '1333-86-4' && P::queryCas('CAS-No.: 1333-86-4') === '1333-86-4' && P::queryCas('CAS RN 1333-86-4') === '1333-86-4'
    && P::queryCas('cas no.: 1333-86-4') === '1333-86-4' && P::queryCas('CAS# 1333-86-4') === '1333-86-4' && P::queryCas("CAS\u{2013}Nr. 1333-86-4") === '1333-86-4',
    'the "CAS-No." label of EU-format SDSs (and CAS RN, CAS#, CAS-Nr.) is ignored (verifier, 2026-12-16)');
check(P::queryCas('Cast iron') === null && P::queryCas('CAS') === null, 'a word starting with "cas" is not a CAS number');
check(P::chemicalKey('0050-00-0 ', 'x') === 'cas:50-00-0' && P::chemicalKey('', ' Lead ') === 'name:lead', 'chemical key: canonical CAS, else name');
check(P::formatPct(0.5) === '0.5%' && P::formatPct(2.0) === '2%' && P::formatPct(0.00005) === '<0.0001%' && P::formatPct(null) === '—' && P::formatPct(0.0) === '0%', 'percent formatting');
check(P::codeKey(' r1055-50 ') === 'R1055', 'code key: pack-stripped, trimmed, upper case');
check(P::pathTexts([['via' => [], 'pct' => 10], ['via' => ['SUB1', 'SUB2'], 'pct' => 2]]) === ['direct', 'SUB1 > SUB2'] && P::pathTexts([['via' => [], 'pct' => 5]]) === [], 'sub-component path text');
check(P::sourceText(['code' => 'RM1', 'kind' => 'auto', 'pct_in_rm' => 2.5, 'rm_trace' => false, 'trade_secret' => false, 'paths' => [['via' => ['SUB'], 'pct' => 1]]])
    === 'RM1 (auto, 2.5% in raw material) via SUB', 'source text (report / CSV)');
check(P::sourceText(['code' => 'RM2', 'kind' => 'manual', 'override' => true, 'legacy' => false, 'pct_in_rm' => null, 'rm_trace' => true, 'paths' => []])
    === 'RM2 (manual, override, trace)', 'manual source text');
check(P::sourceText(['code' => 'RM4', 'kind' => 'auto', 'pct_in_rm' => 1.0, 'hidden_chars' => 'raw material', 'paths' => []]) === 'RM4 (auto, 1% in raw material, ' . P::HIDDEN_CHARS_NOTE . ')'
    && P::sourceText(['code' => 'RM5', 'kind' => 'auto', 'pct_in_rm' => 1.0, 'hidden_chars' => 'list', 'paths' => []]) === 'RM5 (auto, 1% in raw material, ' . P::HIDDEN_LIST_NOTE . ')',
    'source text: a CAS with hidden characters is marked (in the raw material, or in the Prop 65 list row)');
check(P::rawMaterialShare([['kind' => 'auto', 'contrib' => 0.2], ['kind' => 'auto', 'contrib' => 0.05]]) === [0.25, 'composition']
    && P::rawMaterialShare([['kind' => 'manual', 'rm_pct' => 5.0], ['kind' => 'auto', 'contrib' => null]]) === [5.0, 'raw material']
    && P::rawMaterialShare([['kind' => 'auto', 'contrib' => null]]) === [null, null],
    'raw material search: what that raw material brings (its composition share, else its % of the product for a manual entry, verifier 2026-12-16)');
check(P::formatPct(null, P::UNKNOWN_PCT_PLAIN) === 'n/a' && P::sourceText(['code' => 'RM3', 'kind' => 'auto', 'pct_in_rm' => null, 'paths' => []]) === 'RM3 (auto, n/a in raw material)',
    'CSV / PDF: an unknown % is plain ASCII (no em dash: Excel reads a CSV without a BOM as Windows-1252)');
check(P::chemicalLabel(['name' => 'Bisphenol A (BPA)', 'also_named' => ['BPA override name']]) === 'Bisphenol A (BPA) (Override entry: BPA override name)'
    && P::chemicalLabel(['name' => 'Lead']) === 'Lead', 'CSV / PDF chemical name: the list name plus the Override names it is also printed under');

/* ======================================================================
 *  d. One item's chemistry from a snapshot and an SDS base
 * ====================================================================*/

echo "d. Chemistry of one item\n";
$ref = new ReflectionClass(P::class);
$svc = $ref->newInstanceWithoutConstructor();
$wp  = $ref->getProperty('world');
$wp->setAccessible(true);
$listFull = $listByCas + ['1333-86-4' => ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black', 'toxicity_type' => 'cancer']];
$wp->setValue($svc, [
    'list' => $listFull, 'listCanon' => array_combine(array_keys($listFull), array_keys($listFull)), 'threshold' => 0.1,
    'fg' => [10 => ['code' => 'FGTOP'], 11 => ['code' => 'SUB1'], 12 => ['code' => 'SUB2']],
    'rm' => [
        1 => ['internal_code' => 'RM-FORM', 'supplier_product_name' => 'Resin', 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null],
        2 => ['internal_code' => 'RM-MAN', 'supplier_product_name' => 'Additive', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
              'prop65_data' => '[{"cas_number":"71-43-2","chemical_name":"","is_override":0}]'],
        3 => ['internal_code' => 'RM-CB', 'supplier_product_name' => 'Carbon black', 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null],
    ],
    'cons' => [
        1 => [['cas_number' => '50-00-0', 'pct_exact' => '1', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]],
        3 => [['cas_number' => '1333-86-4', 'pct_exact' => '100', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]],
    ],
]);
$occ = [
    ['rm' => 1, 'path' => [11, 12], 'pct' => 20.0],
    ['rm' => 1, 'path' => [], 'pct' => 30.0],
    ['rm' => 2, 'path' => [], 'pct' => 4.0],
    ['rm' => 3, 'path' => [], 'pct' => 10.0],
];
$base = [
    'calcResult' => [
        'composition' => [
            ['cas_number' => '50-00-0', 'concentration_pct' => 0.5, 'contributing_materials' => [['raw_material_id' => 1, 'pct_in_formula' => 0.2], ['raw_material_id' => 1, 'pct_in_formula' => 0.3]]],
            ['cas_number' => '1333-86-4', 'concentration_pct' => 10.0, 'contributing_materials' => [['raw_material_id' => 3, 'pct_in_formula' => 10.0]]],
        ],
        'formula_props' => ['enriched_lines' => [
            ['raw_material_id' => 1, 'pct' => 20.0], ['raw_material_id' => 1, 'pct' => 30.0], ['raw_material_id' => 2, 'pct' => 4.0], ['raw_material_id' => 3, 'pct' => 10.0],
        ]],
    ],
    'prop65Result' => [
        'listed_chemicals' => [
            ['cas_number' => '50-00-0', 'chemical_name' => 'Formaldehyde (gas)', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer']],
            ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'concentration_pct' => 4.0, 'toxicity_type' => ['cancer'], 'source' => 'manual'],
            ['cas_number' => '7782-49-2', 'chemical_name' => 'Unexplained', 'concentration_pct' => 1.0, 'toxicity_type' => ['cancer']],
        ],
        'cancer_chemicals' => ['Formaldehyde (gas)', 'Benzene', 'Unexplained'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [],
        'warning_text' => 'WARNING: ...',
    ],
    'prop65Unfiltered' => [
        'listed_chemicals' => [
            ['cas_number' => '50-00-0', 'chemical_name' => 'Formaldehyde (gas)'], ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene'],
            ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black'],
        ],
        'cancer_chemicals' => ['Formaldehyde (gas)', 'Benzene', 'Carbon black'], 'repro_chemicals' => [],
    ],
];
$bm = $ref->getMethod('buildChemistry');
$bm->setAccessible(true);
$res = $bm->invoke($svc, 'fg:10', $occ, $base, null);
$ch  = $res['chemicals'];
check(array_keys($ch) === ['cas:1333-86-4', 'cas:71-43-2', 'cas:7782-49-2', 'cas:50-00-0'], 'chemicals sorted by concentration', array_keys($ch));
$f = $ch['cas:50-00-0'];
check($f['conc'] === 0.5 && $f['conc_basis'] === 'composition' && $f['sds']['text'] === 'Yes', 'composition CAS: SDS composition value, Yes');
check($f['sources'][0]['rm_pct'] === 50.0 && $f['sources'][0]['contrib'] === 0.5 && P::pathTexts($f['sources'][0]['paths']) === ['direct', 'SUB1 > SUB2'], 'raw material % summed over its lines; path through two sub-components', $f['sources'][0]);
$b = $ch['cas:71-43-2'];
check($b['conc'] === 4.0 && $b['conc_basis'] === 'raw material' && $b['sources'][0]['kind'] === 'manual' && $b['sds']['text'] === 'Yes', 'manual entry: raw material formula % (as the SDS uses), Yes', $b);
check($ch['cas:1333-86-4']['sds']['text'] === P::REASON_BOUND, 'carbon black in a liquid: listed, marked bound in liquid');
check(!empty($ch['cas:7782-49-2']['unexplained']) && $ch['cas:7782-49-2']['sds']['named'] === true, 'a chemical the SDS names without a listing is still shown (flagged)');
$e = $bm->invoke($svc, 'fg:10', $occ, null, 'Boom');
check($e['error'] === 'Boom' && $e['chemicals']['cas:50-00-0']['sds']['text'] === 'could not be evaluated: Boom'
    && $e['chemicals']['cas:50-00-0']['sources'][0]['rm_pct'] === 50.0, 'SDS error: chemicals still listed from the raw materials, the column says why');
// Override entries: the SDS prints the typed name and types (verifier, 2026-12-16)
$wv = $wp->getValue($svc);
$wv['list']['80-05-7'] = ['cas_number' => '80-05-7', 'chemical_name' => 'Bisphenol A (BPA)', 'toxicity_type' => 'female reproductive'];
$wv['listCanon']['80-05-7'] = '80-05-7';
$wv['rm'][4] = ['internal_code' => 'RM-OVR', 'supplier_product_name' => 'Override', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                'prop65_data' => '[{"cas_number":"80-05-7","chemical_name":"BPA override name","toxicity_types":"cancer","is_override":1}]'];
$wp->setValue($svc, $wv);
$lp = $ref->getProperty('listings');
$lp->setAccessible(true);
$lp->setValue($svc, []);
$ovBase = ['calcResult' => ['composition' => [], 'formula_props' => ['enriched_lines' => [['raw_material_id' => 4, 'pct' => 10.0]]]],
    'prop65Result' => ['listed_chemicals' => [['cas_number' => '80-05-7', 'chemical_name' => 'BPA override name', 'toxicity_type' => ['cancer'], 'source' => 'manual', 'is_override' => true]],
                       'cancer_chemicals' => ['BPA override name'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$ov = $bm->invoke($svc, 'fg:10', [['rm' => 4, 'path' => [], 'pct' => 10.0]], $ovBase, null)['chemicals']['cas:80-05-7'];
check($ov['name'] === 'BPA override name' && $ov['toxicity'] === 'cancer' && !empty($ov['override_named']) && $ov['list_name'] === 'Bisphenol A (BPA)' && $ov['sds']['text'] === 'Yes',
    'a listed CAS brought in only by an Override entry: the Override name and types (as the SDS prints them), the list name kept aside', $ov);
$mixed = $bm->invoke($svc, 'fg:10', [['rm' => 4, 'path' => [], 'pct' => 10.0], ['rm' => 1, 'path' => [], 'pct' => 50.0]],
    ['calcResult' => $base['calcResult'], 'prop65Result' => ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => []]], null)['chemicals'];
check($mixed['cas:80-05-7']['name'] === 'BPA override name', 'Override-only chemical next to other chemicals keeps its Override name');
// Safety net: a printed name whose entry the liquid filter removed (CAS) is still matched to it, not shown twice
$cbBase = $base;
$cbBase['prop65Result']['cancer_chemicals'][] = 'Carbon black';   // printed (an Override name the filter kept)
$cbRes = $bm->invoke($svc, 'fg:10', $occ, $cbBase, null)['chemicals'];
check($cbRes['cas:1333-86-4']['sds']['text'] === 'Yes' && empty($cbRes['cas:1333-86-4']['unexplained']) && count(array_filter($cbRes, static fn ($c) => !empty($c['unexplained']))) === 1,
    'safety net walks the printed names: a name kept by the filter is matched to its chemical (Yes), not added as unexplained', array_map(static fn ($c) => $c['sds']['text'], $cbRes));
$rawListing = $svc->rawMaterialListing(2);
check($rawListing['auto'] === [] && $rawListing['manual'][0]['display_name'] === 'Benzene', 'raw material listing from the snapshot (manual entry, list name)');

// A constituent CAS pasted with a no-break space (or zero-width space, BOM, full-width digits): the SDS's
// SQL lookup matches it to the list (the collation ignores them); the edit page compares the text and
// does not show it (verifier, 2026-12-16). collationMatches() gives entered CAS => list CAS.
$nb  = "71-43-2\u{00A0}";
$sup = "71-43-\u{00B2}";   // a character normaliseCas() does not fold, matched by the SDS
$wv = $wp->getValue($svc);
$wv['collate'] = [$nb => '71-43-2', $sup => '71-43-2'];
$wv['rm'][5] = ['internal_code' => 'RM-NBSP', 'supplier_product_name' => 'Pasted CAS', 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null];
$wv['cons'][5] = [['cas_number' => $nb, 'pct_exact' => '1', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$wv['rm'][6] = ['internal_code' => 'RM-SUP', 'supplier_product_name' => 'Odd CAS', 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null];
$wv['cons'][6] = [['cas_number' => $sup, 'pct_exact' => '0.05', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
$nbl = $svc->rawMaterialListing(5);
check($nbl['auto'] === [] && $nbl['manual'] === [] && count($nbl['sds_only']) === 1 && $nbl['sds_only'][0]['list_cas'] === '71-43-2'
    && $nbl['sds_only'][0]['cas_number'] === $nb && $nbl['sds_only'][0]['chemical_name'] === 'Benzene' && $nbl['sds_only'][0]['effective_pct'] === 1.0
    && $nbl['sds_only'][0]['hidden_chars'] === 'raw material',
    'CAS with a no-break space: not an edit page row, but listed as "sds_only" with the list CAS the SDS matches', $nbl);
$nbBase = ['calcResult' => ['composition' => [
        ['cas_number' => $nb, 'concentration_pct' => 0.5, 'contributing_materials' => [['raw_material_id' => 5, 'pct_in_formula' => 0.5]]],
        ['cas_number' => $sup, 'concentration_pct' => 0.005, 'contributing_materials' => [['raw_material_id' => 6, 'pct_in_formula' => 0.005]]],
    ], 'formula_props' => ['enriched_lines' => [['raw_material_id' => 5, 'pct' => 50.0], ['raw_material_id' => 6, 'pct' => 10.0]]]],
    'prop65Result' => ['listed_chemicals' => [['cas_number' => $nb, 'chemical_name' => 'Benzene', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer']]],
                       'cancer_chemicals' => ['Benzene'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$nbc = $bm->invoke($svc, 'fg:10', [['rm' => 5, 'path' => [], 'pct' => 50.0], ['rm' => 6, 'path' => [], 'pct' => 10.0]], $nbBase, null)['chemicals'];
check(array_keys($nbc) === ['cas:71-43-2'] && $nbc['cas:71-43-2']['sds']['text'] === 'Yes' && $nbc['cas:71-43-2']['conc'] === 0.505
    && count($nbc['cas:71-43-2']['sources']) === 2 && !empty($nbc['cas:71-43-2']['sources'][0]['hidden_chars']) && empty($nbc['cas:71-43-2']['unexplained']),
    'the item shows the chemical under the list CAS, the SDS column reads the SDS entry by the CAS as entered: Yes (not a safety-net row)', $nbc);
check($svc->sourceHasListing('rm:5') && $svc->sourceHasListing('rm:6'), 'a raw material whose only Prop 65 CAS has hidden characters still makes its items be run through the SDS');
check(array_keys($svc->rawMaterialsListingCas('71-43-2')) === [2, 5, 6] && !empty($svc->rawMaterialsListingCas('71-43-2')[5][0]['hidden_chars']), 'the CAS search finds the raw materials whose CAS has hidden characters (next to the manual entry of RM-MAN), marked');

// One CAS typed two ways in one item (lead, 2026-12-16, decision 4): the composition keeps the CAS as typed,
// so "110-54-3" and "110-54-3" + no-break space (or a trailing space) are two rows, each tested against
// 0.01 % by the SDS. The concentration shown is their sum; "below 0.01%" is decided per row.
$wv = $wp->getValue($svc);
$wv['list']['110-54-3'] = ['cas_number' => '110-54-3', 'chemical_name' => 'n-Hexane', 'toxicity_type' => 'male reproductive'];
$wv['listCanon']['110-54-3'] = '110-54-3';
$hexNb = "110-54-3\u{00A0}";
$wv['collate'][$hexNb] = '110-54-3';
$hexRm = static fn (string $code): array => ['internal_code' => $code, 'supplier_product_name' => $code, 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null];
$hexCons = static fn (string $cas): array => [['cas_number' => $cas, 'pct_exact' => '20', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$wv['rm'][20] = $hexRm('QHEX');   $wv['cons'][20] = $hexCons('110-54-3');
$wv['rm'][21] = $hexRm('QHEXNB'); $wv['cons'][21] = $hexCons($hexNb);
$wv['rm'][22] = $hexRm('QHEXSP'); $wv['cons'][22] = $hexCons('110-54-3 ');
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
$hexBase = static fn (array $rows, array $printed): array => ['calcResult' => [
        'composition' => array_map(static fn (array $r): array => ['cas_number' => $r[0], 'concentration_pct' => $r[1],
            'contributing_materials' => [['raw_material_id' => $r[2], 'pct_in_formula' => $r[1]]]], $rows),
        'formula_props' => ['enriched_lines' => array_map(static fn (array $r): array => ['raw_material_id' => $r[2], 'pct' => $r[1] * 5], $rows)]],
    'prop65Result' => ['listed_chemicals' => $printed === [] ? [] : [['cas_number' => '110-54-3', 'chemical_name' => 'n-Hexane', 'concentration_pct' => 0.012, 'toxicity_type' => ['male reproductive']]],
        'cancer_chemicals' => [], 'repro_chemicals' => $printed, 'trade_secret_conflicts' => [], 'warning_text' => $printed === [] ? '' : 'W']];
// ZSPLIT1: QHEX 0.04 % + QHEXNB 0.04 % (20 % hexane each): rows 0.008 + 0.008, the SDS prints nothing
$z1 = $bm->invoke($svc, 'fg:30', [['rm' => 20, 'path' => [], 'pct' => 0.04], ['rm' => 21, 'path' => [], 'pct' => 0.04]],
    $hexBase([['110-54-3', 0.008, 20], [$hexNb, 0.008, 21]], []), null)['chemicals'];
check(array_keys($z1) === ['cas:110-54-3'] && abs($z1['cas:110-54-3']['conc'] - 0.016) < 1e-9 && $z1['cas:110-54-3']['sds']['text'] === P::REASON_BELOW,
    'ZSPLIT1: CAS typed with and without a no-break space, 0.008 % each: one row, 0.016 % (the sum), "below 0.01% in the product" (each composition row is)', $z1);
// ZSPLIT4: QHEX 0.06 % + QHEXSP ("110-54-3 ") 0.025 %: rows 0.012 + 0.005, the SDS prints "n-Hexane (trace)"
$z4 = $bm->invoke($svc, 'fg:31', [['rm' => 20, 'path' => [], 'pct' => 0.06], ['rm' => 22, 'path' => [], 'pct' => 0.025]],
    $hexBase([['110-54-3', 0.012, 20], ['110-54-3 ', 0.005, 22]], ['n-Hexane (trace)']), null)['chemicals'];
check(array_keys($z4) === ['cas:110-54-3'] && abs($z4['cas:110-54-3']['conc'] - 0.017) < 1e-9 && $z4['cas:110-54-3']['sds']['text'] === 'Yes (trace)'
    && count($z4['cas:110-54-3']['sources']) === 2,
    'ZSPLIT4: CAS with a trailing space, rows 0.012 + 0.005: 0.017 % (both rows, not the last one), Yes (trace)', $z4);
// ZSPLIT3: trailing space, 0.008 + 0.008: the sum is 0.016 %, still below per row
$z3 = $bm->invoke($svc, 'fg:32', [['rm' => 20, 'path' => [], 'pct' => 0.04], ['rm' => 22, 'path' => [], 'pct' => 0.04]],
    $hexBase([['110-54-3', 0.008, 20], ['110-54-3 ', 0.008, 22]], []), null)['chemicals'];
check(abs($z3['cas:110-54-3']['conc'] - 0.016) < 1e-9 && $z3['cas:110-54-3']['sds']['text'] === P::REASON_BELOW, 'ZSPLIT3: trailing space, 0.008 % each: 0.016 %, below 0.01% per row', $z3);
check(P::sdsColumn(['cas' => '110-54-3', 'sources' => [$auto1('110-54-3')]], ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => []], null,
        ['110-54-3' => [0.008, 0.008]], null, $flags)['text'] === P::REASON_BELOW
    && P::sdsColumn(['cas' => '110-54-3', 'sources' => [$auto1('110-54-3')]], ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => []], null,
        ['110-54-3' => [0.012, 0.005]], null, $flags)['text'] !== P::REASON_BELOW,
    'SDS column: "below 0.01%" when every composition row is below it (a list of rows), not when one row reaches it');

// A name-only manual entry named as a Prop 65 list chemical (lead, 2026-12-16, decision 2): the SDS prints
// it once next to the list row of that name, so it is that chemical (one row, counted once).
$wv = $wp->getValue($svc);
$wv['list']['7439-92-1'] = ['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'toxicity_type' => 'cancer, developmental'];
$wv['listCanon']['7439-92-1'] = '7439-92-1';
$wv['list']['1111-11-1'] = ['cas_number' => '1111-11-1', 'chemical_name' => 'Twin', 'toxicity_type' => 'cancer'];
$wv['list']['2222-22-2'] = ['cas_number' => '2222-22-2', 'chemical_name' => 'twin ', 'toxicity_type' => 'cancer'];
$wv['listCanon']['1111-11-1'] = '1111-11-1';
$wv['listCanon']['2222-22-2'] = '2222-22-2';
$wv['listByName'] = P::listByName($wv['list']);
$wv['rm'][23] = ['internal_code' => 'RLEAD', 'supplier_product_name' => 'Lead pigment', 'is_prop65' => 0, 'hazardous_no_cas' => 0, 'prop65_data' => null];
$wv['cons'][23] = [['cas_number' => '7439-92-1', 'pct_exact' => '5', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$wv['rm'][24] = ['internal_code' => 'RNAMELEAD', 'supplier_product_name' => 'Name-only Lead', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                 'prop65_data' => '[{"cas_number":"","chemical_name":" lead ","toxicity_types":"cancer","is_override":0}]'];
$wv['rm'][25] = ['internal_code' => 'RTWIN', 'supplier_product_name' => 'Name-only Twin', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                 'prop65_data' => '[{"cas_number":"","chemical_name":"Twin","toxicity_types":"cancer","is_override":0}]'];
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
check(P::nameListCas(' LEAD ', $wv['listByName']) === '7439-92-1' && P::nameListCas('Twin', $wv['listByName']) === null && P::nameListCas('Lead compounds', $wv['listByName']) === null,
    'name-only entry => list CAS only when the name (trimmed, case ignored) is the name of exactly one list row');
check(($svc->rawMaterialListing(24)['manual'][0]['name_list_cas'] ?? null) === '7439-92-1' && !isset($svc->rawMaterialListing(25)['manual'][0]['name_list_cas']),
    'the lookup listing marks the name-only entry with the list CAS of its name');
$leadBase = ['calcResult' => ['composition' => [['cas_number' => '7439-92-1', 'concentration_pct' => 0.5, 'contributing_materials' => [['raw_material_id' => 23, 'pct_in_formula' => 0.5]]]],
        'formula_props' => ['enriched_lines' => [['raw_material_id' => 23, 'pct' => 10.0], ['raw_material_id' => 24, 'pct' => 5.0]]]],
    'prop65Result' => ['listed_chemicals' => [
            ['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer', 'developmental']],
            ['cas_number' => '', 'chemical_name' => 'lead', 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer'], 'source' => 'manual', 'is_override' => true]],
        'cancer_chemicals' => ['Lead', 'lead'], 'repro_chemicals' => ['Lead'], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$pl1 = $bm->invoke($svc, 'fg:33', [['rm' => 23, 'path' => [], 'pct' => 10.0], ['rm' => 24, 'path' => [], 'pct' => 5.0]], $leadBase, null)['chemicals'];
check(array_keys($pl1) === ['cas:7439-92-1'] && count($pl1['cas:7439-92-1']['sources']) === 2 && $pl1['cas:7439-92-1']['name'] === 'Lead'
    && $pl1['cas:7439-92-1']['sds']['text'] === 'Yes' && $pl1['cas:7439-92-1']['conc'] === 0.5 && empty($pl1['cas:7439-92-1']['also_named']),
    'PNAMELEAD: lead pigment + name-only "lead" entry: one chemical (7439-92-1), both raw materials, Yes, the composition value', $pl1);
$onlyBase = ['calcResult' => ['composition' => [], 'formula_props' => ['enriched_lines' => [['raw_material_id' => 24, 'pct' => 5.0]]]],
    'prop65Result' => ['listed_chemicals' => [['cas_number' => '', 'chemical_name' => 'lead', 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer'], 'source' => 'manual', 'is_override' => true]],
        'cancer_chemicals' => ['lead'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$pl2 = $bm->invoke($svc, 'fg:34', [['rm' => 24, 'path' => [], 'pct' => 5.0]], $onlyBase, null)['chemicals'];
check(array_keys($pl2) === ['cas:7439-92-1'] && $pl2['cas:7439-92-1']['sds']['text'] === 'Yes' && $pl2['cas:7439-92-1']['name'] === 'lead'
    && $pl2['cas:7439-92-1']['toxicity'] === 'cancer' && $pl2['cas:7439-92-1']['conc'] === 5.0 && $pl2['cas:7439-92-1']['conc_basis'] === 'raw material' && empty($pl2['cas:7439-92-1']['override_named']),
    'PNAMEONLYLEAD: only the name-only entry: keyed by the list CAS, shown with the typed name and types the SDS prints, the raw material %', $pl2);
$twinBase = ['calcResult' => ['composition' => [], 'formula_props' => ['enriched_lines' => [['raw_material_id' => 25, 'pct' => 5.0]]]],
    'prop65Result' => ['listed_chemicals' => [['cas_number' => '', 'chemical_name' => 'Twin', 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer'], 'source' => 'manual', 'is_override' => true]],
        'cancer_chemicals' => ['Twin'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$tw = $bm->invoke($svc, 'fg:35', [['rm' => 25, 'path' => [], 'pct' => 5.0]], $twinBase, null)['chemicals'];
check(array_keys($tw) === ['name:twin'] && $tw['name:twin']['sds']['text'] === 'Yes', 'a name two list rows share stays a name-only chemical (which CAS is unknown)', $tw);

// A manual entry whose CAS has a hidden character (lead, 2026-12-16, decision 3): shown like the constituent
// case in the lookup (list name and types as the SDS prints them, the note and fix hint); the edit page's own
// rows (manualRows(), used by editPageListing()) are unchanged.
$wv = $wp->getValue($svc);
$fNb = "50-00-0\u{00A0}";
$wv['collate'][$fNb] = '50-00-0';
$wv['rm'][26] = ['internal_code' => 'RNBMAN', 'supplier_product_name' => 'Pasted manual CAS', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                 'prop65_data' => json_encode([['cas_number' => $fNb, 'chemical_name' => '', 'toxicity_types' => '', 'is_trace' => 0, 'is_override' => 0]])];
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
$nbm = $svc->rawMaterialListing(26)['manual'][0];
check($nbm['display_name'] === 'Formaldehyde (gas)' && $nbm['display_types'] === ['cancer'] && $nbm['hidden_chars'] === 'raw material' && $nbm['list_cas'] === '50-00-0'
    && $nbm['sds_list_cas'] === '50-00-0' && $nbm['list_match'] === false,
    'manual entry CAS with a no-break space: the lookup listing shows the list name and types the SDS prints, marked "hidden characters" with the list CAS', $nbm);
$editRow = P::manualRows(P::storedManualEntries($wv['rm'][26]), [], $wv['list'])[0];
check($editRow['display_name'] === '' && $editRow['list_match'] === false && !isset($editRow['hidden_chars']),
    'the raw material edit page rows (manualRows) are unchanged: blank name, not a list match', $editRow);
$nbmBase = ['calcResult' => ['composition' => [], 'formula_props' => ['enriched_lines' => [['raw_material_id' => 26, 'pct' => 10.0]]]],
    'prop65Result' => ['listed_chemicals' => [['cas_number' => $fNb, 'chemical_name' => 'Formaldehyde (gas)', 'concentration_pct' => 10.0, 'toxicity_type' => ['cancer'], 'source' => 'manual']],
        'cancer_chemicals' => ['Formaldehyde (gas)'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => 'W']];
$nbc2 = $bm->invoke($svc, 'fg:36', [['rm' => 26, 'path' => [], 'pct' => 10.0]], $nbmBase, null)['chemicals'];
check(array_keys($nbc2) === ['cas:50-00-0'] && $nbc2['cas:50-00-0']['sds']['text'] === 'Yes' && ($nbc2['cas:50-00-0']['sources'][0]['hidden_chars'] ?? null) === 'raw material'
    && $nbc2['cas:50-00-0']['sources'][0]['list_match'] === true
    && P::sourceText($nbc2['cas:50-00-0']['sources'][0]) === 'RNBMAN (manual, ' . P::HIDDEN_MANUAL_NOTE . ')',
    'the item: Formaldehyde, Yes; its source marked "CAS has hidden characters" in the Manual entry wording (page badge, report and CSV text)', $nbc2);

// Round 4 (lead, 2026-12-16): the note names what the edit page does for each kind of row.
check(P::hiddenNote('raw material') === P::HIDDEN_CHARS_NOTE && P::hiddenNote('list') === P::HIDDEN_LIST_NOTE
    && P::hiddenNote('raw material', 'manual') === P::HIDDEN_MANUAL_NOTE && P::hiddenNote('list', 'manual') === P::HIDDEN_MANUAL_LIST_NOTE
    && P::hiddenNote('raw material', 'override') === P::HIDDEN_OVERRIDE_NOTE
    && !str_contains(P::HIDDEN_MANUAL_NOTE, 'not shown on its edit page') && !str_contains(P::HIDDEN_OVERRIDE_NOTE, 'SDS still'),
    'hidden-character note: a constituent is not shown on its edit page; a Manual entry is shown but not matched; an Override entry only has its CAS text wrong');
check(P::hiddenKind(['kind' => 'auto']) === 'auto' && P::hiddenKind(['is_override' => true], true) === 'auto'
    && P::hiddenKind(['kind' => 'manual', 'override' => true]) === 'override' && P::hiddenKind(['is_override' => 1]) === 'override'
    && P::hiddenKind(['kind' => 'manual', 'override' => false]) === 'manual' && P::hiddenKind(['is_override' => 0]) === 'manual',
    'hidden-character note kind of a source, listing row or CAS-search hit');
check(P::hasHiddenChars("50-00-0\u{00A0}") && P::hasHiddenChars("50\u{200B}-00-0") && P::hasHiddenChars("\u{FF15}0-00-0") && P::hasHiddenChars('50-00-0 ')
    && !P::hasHiddenChars('50-00-0') && !P::hasHiddenChars('0050-00-0'),
    'hidden characters: no-break, zero-width, full-width, a trailing space; a leading zero is not one');
check(P::hasHiddenChars(' 50-00-0') && P::hasHiddenChars("50-00-0\u{FEFF}") && !P::hasHiddenChars('50 -00-0') && !P::hasHiddenChars("50\u{2013}00\u{2013}0"),
    'hidden characters: a leading space and a BOM are; a visible inner space or en dashes are not (they keep "CAS entered as")');
check(P::hasHiddenChars("50\u{2011}00\u{2011}0") && P::hasHiddenChars("50\u{2212}00-0") && P::hasHiddenChars("50\u{2010}00-0"),
    'hidden characters: hyphens that look like "-" (non-breaking hyphen, minus sign, U+2010)');
check(str_contains($src('cron/prop65-lookup-warm.php'), '(migration 073) is missing'), 'warm-up: without the cache table it says so and computes nothing');
// An Override entry pasted with a hidden character: the CAS text is marked and shown clean, its typed name kept.
$wv = $wp->getValue($svc);
$wv['rm'][27] = ['internal_code' => 'RNBOVR', 'supplier_product_name' => 'Pasted override CAS', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                 'prop65_data' => json_encode([['cas_number' => $fNb, 'chemical_name' => 'Formalin (typed)', 'toxicity_types' => 'cancer', 'is_trace' => 0, 'is_override' => 1]])];
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
$ovm = $svc->rawMaterialListing(27)['manual'][0];
check($ovm['display_name'] === 'Formalin (typed)' && ($ovm['hidden_chars'] ?? null) === 'raw material' && ($ovm['list_cas'] ?? null) === '50-00-0' && !isset($ovm['sds_list_cas']),
    'Override entry CAS with a no-break space: typed name kept, marked "CAS has hidden characters", shown as 50-00-0 (not keyed by the list)', $ovm);
$ovmCsv = P::hiddenNote($ovm['hidden_chars'], P::hiddenKind(['kind' => 'manual'] + $ovm)) . '. ' . P::hiddenFix($ovm['hidden_chars']);
check($ovmCsv === 'CAS has hidden characters. Re-enter the CAS on the raw material.', 'Override entry: the CAS-search table and CSV note', $ovmCsv);
$wv['rm'][28] = ['internal_code' => 'RZOVR', 'supplier_product_name' => 'Override, leading zero', 'is_prop65' => 1, 'hazardous_no_cas' => 0,
                 'prop65_data' => json_encode([['cas_number' => '0050-00-0', 'chemical_name' => 'Formalin', 'toxicity_types' => 'cancer', 'is_trace' => 0, 'is_override' => 1]])];
$wp->setValue($svc, $wv);
$lp->setValue($svc, []);
check(!isset($svc->rawMaterialListing(28)['manual'][0]['hidden_chars']), 'Override entry with a leading zero only: not called hidden characters ("CAS entered as" stays)');

// Names are never taken from the cache: decorate() fills in today's codes (verifier, 2026-12-16).
$dm = $ref->getMethod('decorate'); $dm->setAccessible(true);
$stale = ['chemicals' => ['cas:50-00-0' => ['sources' => [['rm' => 1, 'code' => 'OLD-RM', 'rm_name' => 'Old name',
    'paths' => [['via_ids' => [11, 12], 'via' => ['OLDSUB1', 'SUB2'], 'pct' => 1.0], ['via_ids' => [], 'via' => [], 'pct' => 2.0]]]]]]];
$dec = $dm->invoke($svc, $stale)['chemicals']['cas:50-00-0']['sources'][0];
check($dec['code'] === 'RM-FORM' && $dec['rm_name'] === 'Resin' && P::pathTexts($dec['paths']) === ['direct', 'SUB1 > SUB2'],
    'a cached result shows the current raw material code and name and the current sub-component codes', $dec);
check(str_contains($src('src/Services/Prop65TraceService.php'), "self::codeFingerprint(), self::translationFingerprint(),")
    && str_contains($src('src/Services/Prop65TraceService.php'), "'src/Services/TSCAService.php',") && str_contains($src('src/Services/Prop65TraceService.php'), "'src/Services/TranslationService.php',"),
    'signature: the English Prop 65 wording (warning text, trace mark), TSCAService (chemical keys) and TranslationService are part of it');

/* ======================================================================
 *  e. Wiring
 * ====================================================================*/

echo "e. Wiring\n";
$gen = $src('src/Services/SDSGenerator.php');
check(substr_count($gen, '$prop65Unfiltered = $prop65Result;') === 2 && substr_count($gen, "'prop65Unfiltered' => \$prop65Unfiltered,") === 2,
    'computeBase and computeBaseForResaleRawMaterial keep the result before the liquid filter');
$bodies = [
    'computeBase'                     => substr($gen, (int) strpos($gen, 'public function computeBase('), 6000),
    'computeBaseForResaleRawMaterial' => substr($gen, (int) strpos($gen, 'public function computeBaseForResaleRawMaterial('), 6000),
];
foreach ($bodies as $fn => $body) {
    $copy   = strpos($body, '$prop65Unfiltered = $prop65Result;');
    $filter = strpos($body, '$this->applySolidPowderLiquidFiltering($carcinogenResult, $hazardResult, $prop65Result, $calcResult);');
    check($copy !== false && $filter !== false && $copy < $filter && $copy > strpos($body, '= Prop65Service::analyse('), "{$fn}: copied after analyse(), before the liquid filter");
}
$form = $src('src/Views/raw-materials/form.php');
check(str_contains($form, '\SDS\Services\Prop65TraceService::editPageListing($item ?? null, $constituents ?? [], $hasOld ? $old : null)')
    && !str_contains($form, 'FROM prop65_list'), 'raw material edit page: the listing comes from the service (no SQL of its own)');
check(str_contains($form, 'Auto-detected (from composition)') && str_contains($form, '<h4 style="margin-top: 1rem; margin-bottom: 0.25rem;">Manual entries</h4>'), 'edit page headings unchanged');
$rc = $src('src/Controllers/ReportController.php');
check(str_contains($rc, '$trace->chemistries(') && str_contains($rc, '$trace->shipmentTargets($rawCode)') && !str_contains($rc, 'getInhalationOnlyCas'), 'Prop 65 report uses the service (no rule of its own), resolving each shipped code as the page does (every private label item of a shared custom code)');
check(str_contains($rc, "\$items[implode(', ', \$codes)] = \$g;") && str_contains($rc, "'shown'   => \$r['display'] ?? \$this->stripPackExtension(\$rawCode),"),
    'report: a private label custom code keeps its code; lines of one stripped code that resolve to different products are not merged');
// 2026-12-17: the Conc. column is Prop65TraceService::reportConcentration() (unknown: "n/a", plain text);
// the Raw Material(s) Listing It column is gone (Prop65ReportConcentrationTest.php).
check(str_contains($rc, "'pct_display'   => Prop65TraceService::reportConcentration(\$c, \$traceThreshold),")
    && P::reportConcentration(['conc' => null, 'conc_basis' => null, 'sources' => [], 'sds' => ['named' => false]], 0.1) === 'n/a',
    'report: Conc. column from the service, unknown concentration written as plain text');
check(str_contains($rc, "'sds'           => \$c['sds']['text'],") && str_contains($rc, "'SDS Prop 65 Warning'"), 'report CSV has the SDS column');
$pdf = $src('src/Services/ReportPDFService.php');
check(str_contains($pdf, "'SDS Prop 65 Warning'") && str_contains($pdf, 'Shipped Items Whose Raw Materials List a Prop 65 Chemical'), 'report PDF has the SDS column');
check(str_contains($pdf, "'Toxicity', 'Conc.', 'SDS Prop 65 Warning'];") && !str_contains($pdf, 'Listing It\'') && !str_contains($rc, "'Raw Material(s) Listing It'")
    && str_contains($pdf, '$headH = max($headH, PdfTextMetrics::stringHeight($pdf, $w[$i], $h, 1));'),
    'report CSV and PDF: no Raw Material(s) Listing It column (2026-12-17); PDF headers wrap');
check(str_contains($src('src/Core/App.php'), "\$router->get('/prop65-lookup',           'Prop65LookupController@index');"), 'route GET /prop65-lookup');
check(str_contains($src('src/Middleware/AuthMiddleware.php'), "'/prop65-lookup'         => 'reports',"), 'needs read access to Reports');
$main = $src('src/Views/layouts/main.php');
check(str_contains($main, '</span> Prop 65 Lookup</a></li>') && strpos($main, '/prop65-lookup') > strpos($main, '</span> Reports</a></li>')
    && strpos($main, '/prop65-lookup') < strpos($main, "<?php if (can_read('fg_sds_lookup')): ?>"), 'sidebar: Prop 65 Lookup right after Reports, same permission block');
// The menu matches per path segment (2026-12-22 UI polish), so '/prop65' is not active on '/prop65-lookup'.
check(str_contains($main, "href=\"/prop65\" class=\"<?= \$navOn('/prop65') ? 'active'")
    && str_contains($main, "\$navOn = static fn (string \$p): bool => \$navPath === \$p || str_starts_with(\$navPath, rtrim(\$p, '/') . '/');"),
    'Prop 65 List is not highlighted on the lookup page');
$mig = $src('migrations/073_prop65_trace_cache.sql');
check(str_contains($mig, 'CREATE TABLE IF NOT EXISTS `prop65_trace_cache`') && str_contains($mig, "('073_prop65_trace_cache')")
    && !preg_match('/\b(ALTER|DROP|DELETE|UPDATE)\b/i', preg_replace('/--.*$/m', '', $mig)), 'migration 073: additive, re-runnable, recorded');
check(count(glob($basePath . '/migrations/073_*.sql') ?: []) === 1, 'exactly one 073 migration');
$cron = $src('cron/prop65-lookup-warm.php');
check(str_contains($cron, '$svc->warm($force, null, $limit)') && str_contains($cron, 'cron_in_blackout($db)') && str_contains($cron, 'LOCK_EX | LOCK_NB'), 'warm-up cron: blackout windows, one run at a time');
check(strpos($cron, 'if ($stats) {') !== false && strpos($cron, 'if ($stats) {') < strpos($cron, 'LOCK_EX | LOCK_NB'), 'warm-up cron: --stats answers before the lock (it computes nothing)');
$upd = $src('update.sh');
check(str_contains($upd, 'touch "$WARM_LOG" && chown www-data:www-data "$WARM_LOG" || true')
    && str_contains($upd, "runuser -u www-data -- sh -c 'exec /usr/bin/php cron/prop65-lookup-warm.php --ignore-blackout >> storage/logs/prop65-lookup-warm.log 2>&1'"),
    'update.sh: the warm-up log belongs to www-data (the hourly cron as www-data can append to it); the post-deploy run ignores blackout windows');
check(str_contains($cron, "\$ignoreBlackout = in_array('--ignore-blackout', \$args, true);") && str_contains($cron, 'if (!$force && !$stats && !$ignoreBlackout && cron_in_blackout($db)) {')
    && !str_contains($upd, 'prop65-lookup-warm.php --force'),
    'warm-up: --ignore-blackout skips only the blackout check (update.sh does not use --force, which empties the cache)');
$ops = $src('docs/operations.md');
check(str_contains(preg_replace('/\s+/', ' ', $ops), 'A private label custom code, which the send path does not handle, resolves to that private label item')
    && !str_contains(preg_replace('/\s+/', ' ', $ops), 'a private label custom code to that item only'),
    'operations.md: the send path does not resolve private label custom codes (said so)');
check(str_contains(preg_replace('/\s+/', ' ', $ops), 'with `--ignore-blackout` so it runs inside a blackout window too')
    && str_contains(preg_replace('/\s+/', ' ', $ops), 'counts as shipping each of them'),
    'operations.md: --ignore-blackout, and a custom code several private label items share');
foreach (['update.sh', 'install.sh', 'install-ubuntu.sh'] as $f) {
    check(str_contains($src($f), 'cron/prop65-lookup-warm.php'), "{$f} installs the warm-up cron");
}
check(str_contains($src('docs/operations.md'), 'Prop 65 Lookup') && str_contains($src('docs/post-update-checklist.md'), '3.8r Prop 65 Lookup and the Prop 65 shipping report (2026-12-16)'), 'docs: operations + post-update checklist 3.8r');
$view = $src('src/Views/prop65-lookup/index.php');
check(str_contains($view, 'Shipped in the last') && str_contains($view, 'Download CSV') && str_contains($view, 'SDS Prop 65 Warning'), 'page: tick box, CSV, SDS column');

/* ======================================================================
 *  f. Codes from a snapshot (resolution fixes, 2026-12-16)
 * ====================================================================*/

echo "f. Codes\n";
$svc2 = $ref->newInstanceWithoutConstructor();
$rmRow = static fn (string $code, array $x = []): array => $x + ['internal_code' => $code, 'supplier_product_name' => $code . ' name', 'physical_state' => 'Liquid',
    'hazardous_no_cas' => 0, 'is_prop65' => 0, 'prop65_data' => null, 'prop65_chemical_name' => null, 'prop65_toxicity_types' => null,
    'sds_not_required' => 0, 'is_resale' => 0, 'updated_at' => ''];
$benz = [['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'pct_exact' => '1', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$ipa  = [['cas_number' => '67-63-0', 'chemical_name' => 'IPA', 'pct_exact' => '100', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$rms = [
    1 => $rmRow('RSX-1', ['is_resale' => 1]), 2 => $rmRow('RSX-5'),                       // alias representative / hand-published sibling, no data
    3 => $rmRow('RS7-1', ['is_resale' => 1]), 4 => $rmRow('RS7-5', ['is_resale' => 1]),   // pack variants, data differs
    5 => $rmRow('RS9-1', ['is_resale' => 1]), 6 => $rmRow('RS9-5', ['is_resale' => 1]),   // pack variants, same data
    7 => $rmRow('RPLAIN'), 8 => $rmRow('RS7-2'),                                          // plain raw materials
    9 => $rmRow('NS1', ['is_resale' => 1, 'sds_not_required' => 1]),                      // No SDS required, with an alias
];
$cons2 = [1 => $benz, 3 => $ipa, 4 => $benz, 5 => $benz, 6 => $benz, 7 => $benz, 8 => $ipa];
$fgs = [
    20 => ['id' => 20, 'code' => 'E1', 'description' => 'Ink one', 'active' => true, 'updated_at' => ''],
    21 => ['id' => 21, 'code' => 'E2', 'description' => 'Ink two', 'active' => true, 'updated_at' => ''],
    22 => ['id' => 22, 'code' => 'EIN', 'description' => 'Inactive ink', 'active' => false, 'updated_at' => ''],
    23 => ['id' => 23, 'code' => 'ENF', 'description' => 'No formula', 'active' => true, 'updated_at' => ''],
];
$aliases = [1 => ['id' => 1, 'customer_code' => 'CRSX-1', 'description' => 'Customer RSX', 'internal_code' => 'RSX-1', 'internal_code_base' => 'RSX'],
            2 => ['id' => 2, 'customer_code' => 'C1-50', 'description' => 'Customer ink', 'internal_code' => 'E1-50', 'internal_code_base' => 'E1'],
            3 => ['id' => 3, 'customer_code' => 'CNS1', 'description' => 'Customer pail', 'internal_code' => 'NS1', 'internal_code_base' => 'NS1'],
            4 => ['id' => 4, 'customer_code' => 'CGHOST-1', 'description' => 'Ghost', 'internal_code' => 'GHOST-1', 'internal_code_base' => 'GHOST'],
            5 => ['id' => 5, 'customer_code' => 'E2', 'description' => 'Alias named like finished good E2', 'internal_code' => 'E1-50', 'internal_code_base' => 'E1']];
$pls = [
    1 => ['id' => 1, 'finished_good_id' => 20, 'alias_id' => null, 'custom_code' => 'ACME-100', 'custom_description' => 'Acme one', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null],
    2 => ['id' => 2, 'finished_good_id' => 21, 'alias_id' => null, 'custom_code' => 'ACME-200', 'custom_description' => 'Acme two', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null],
    3 => ['id' => 3, 'finished_good_id' => 21, 'alias_id' => null, 'custom_code' => 'ACME-300', 'custom_description' => 'Acme three', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null],
    4 => ['id' => 4, 'finished_good_id' => 22, 'alias_id' => null, 'custom_code' => 'ACMEINACT', 'custom_description' => 'Acme inactive', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null],
    5 => ['id' => 5, 'finished_good_id' => 20, 'alias_id' => null, 'custom_code' => 'DUPPL', 'custom_description' => 'Dup A', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null],
    6 => ['id' => 6, 'finished_good_id' => 21, 'alias_id' => null, 'custom_code' => 'DUPPL', 'custom_description' => 'Dup B', 'manufacturer_name' => 'Smith', 'alias_customer_code' => null, 'alias_description' => null],
];
$w2 = [
    'list' => [], 'listCanon' => [], 'threshold' => 0.1,
    'fg' => $fgs, 'fgByCode' => ['E1' => 20, 'E2' => 21, 'EIN' => 22, 'ENF' => 23], 'chosen' => [20 => 1, 21 => 2, 22 => 3],
    'rm' => $rms, 'rmByCode' => [], 'rmByBase' => [], 'cons' => $cons2,
    'alias' => $aliases, 'aliasByCode' => ['CRSX-1' => 1, 'C1-50' => 2, 'CNS1' => 3, 'CGHOST-1' => 4, 'E2' => 5], 'aliasesByBase' => ['RSX' => [1], 'E1' => [2, 5], 'NS1' => [3], 'GHOST' => [4]],
    'pl' => $pls, 'plByCode' => ['ACME-100' => [1], 'ACME-200' => [2], 'ACME-300' => [3], 'ACMEINACT' => [4], 'DUPPL' => [5, 6]],
    'noSds' => ['NS1' => true], 'publishedResale' => [2 => true],
];
foreach ($rms as $id => $r) {
    $w2['rmByCode'][strtoupper($r['internal_code'])] = $id;
    $w2['rmByBase'][P::codeKey($r['internal_code'])][] = $id;
}
$rmm = $ref->getMethod('resaleModel');
$rmm->setAccessible(true);
$w2 = $rmm->invoke(null, $w2);
$wp->setValue($svc2, $w2);
$items2 = $svc2->items();
check($w2['resaleByBase']['RSX'] === 1 && isset($items2['resale:1'], $items2['resale:2']) && $items2['resale:1']['code'] === 'RSX-1' && $items2['resale:2']['code'] === 'RSX-5'
    && $items2['resale:1']['aliases'][0]['code'] === 'CRSX-1' && $items2['resale:2']['aliases'] === [],
    'a base with aliases: its row is the alias representative (lowest id, as AliasResolver), not the sibling with a published sheet; the sibling whose data differs gets its own row; '
    . 'the row is shown under RSX-1, not RSX, because the bare code RSX gets RSX-5\'s published sheet (typing the code shown opens the row)', array_map(static fn ($i) => $i['code'], $items2));
check($items2['resale:3']['code'] === 'RS7' && $items2['resale:5']['code'] === 'RS9', 'a base row the bare code resolves to keeps the base code');
check(isset($items2['resale:3'], $items2['resale:4']) && $items2['resale:3']['code'] === 'RS7' && $items2['resale:4']['code'] === 'RS7-5' && $items2['resale:3']['variants'] === [],
    'pack variants whose data differs: one row each (RS7, RS7-5)');
check(isset($items2['resale:5']) && !isset($items2['resale:6']) && $items2['resale:5']['variants'][0]['code'] === 'RS9-5' && $w2['resaleItemOf'][6] === 5,
    'pack variants with the same Prop 65 data: one row per base, the variant folded into it');
check(!isset($items2['resale:7']) && !isset($items2['resale:8']), 'plain raw materials (not resale candidates) are no items');
$rs = static fn (string $code): array => $svc2->resolveShipment($code);
check($rs('CRSX-1')['item'] === 'resale:1' && $rs('CRSX-1')['source'] === 'rm:1', 'an alias gets the alias representative\'s sheet');
check($rs('RS7-5')['item'] === 'resale:4' && $rs('RS7-5')['display'] === 'RS7-5' && $rs('RS7-1')['item'] === 'resale:3' && $rs('RS7')['item'] === 'resale:3',
    'a shipped pack variant gets its own resale SDS (send path: code shipped), the report shows its own code');
check($rs('RS9-5')['item'] === 'resale:5' && $rs('RS9-5')['display'] === null && $rs('RS9-5')['rm'] === 6, 'a folded variant resolves to its base row, naming the variant (rm)');
check($rs('RSX-1')['item'] === 'resale:1' && $rs('RSX-1')['rm'] === 1 && $rs('RSX-1')['send_rm'] === 2 && $rs('RSX-1')['display'] === 'RSX-1',
    'the code of a resale raw material gets its own resale SDS (its own data, verifier 2026-12-16); the send path\'s pick today (RSX-5\'s published sheet) is kept in send_rm', $rs('RSX-1'));
check($rs('RSX')['item'] === 'resale:2' && $rs('RSX-9')['item'] === 'resale:2', 'any other code of the base: send path order, a published resale sheet first (RSX-5\'s), as SDSAutoSendService::sendTargetForCode');
check($rs('RPLAIN')['source'] === null && $rs('RPLAIN')['item'] === null, 'a plain raw material shipped: nothing to evaluate (the report lists it as could not be evaluated)');
check($rs('RS7-2')['item'] === 'resale:3', 'a raw material of a resale base without a sheet of its own: the send path\'s pick');
check($rs('ACME-100')['source'] === 'fg:20' && $rs('ACME-200')['source'] === 'fg:21' && $rs('ACME-100')['display'] === 'ACME-100' && $rs('ACME-200')['display'] === 'ACME-200',
    'private label custom codes sharing "ACME-": each its own finished good and its own code (never merged)');
check($rs('ACME-100-5')['item'] === 'pl:1', 'a private label custom code followed by a pack extension');
check($rs('EIN')['source'] === 'fg:22' && $rs('ACMEINACT')['source'] === 'fg:22' && $rs('ACMEINACT')['item'] === 'pl:4', 'inactive finished good and its private label item: evaluated (the report and the page agree)');
check($rs('ENF-1')['item'] === 'fg:23' && $rs('ENF-1')['source'] === null, 'finished good without a current formula: nothing to evaluate');
check($rs('C1-50')['item'] === 'fg:20' && $rs('E1-5')['item'] === 'fg:20', 'alias with pack extension, finished good with pack extension');
$t = static fn (string $q): array => array_keys($svc2->exactCodeTargets($q));
check($t('RSX-1') === ['resale:1'] && $t('RSX-5') === ['resale:2'] && $t('CRSX-1') === ['resale:1'], 'search: a resale raw material code resolves to its own resale item; the alias to the representative', [$t('RSX-1'), $t('RSX-5')]);
check($t('RS7-5') === ['resale:4'] && $t('RS9-5') === ['resale:5'] && $t('RPLAIN') === ['rawmaterial:7'], 'search: pack variant (own data / folded), plain raw material');
check($t('RS7-2') === ['resale:3', 'rawmaterial:8'], 'search: a non-resale raw material of a resale base offers the resale item and the raw material', $t('RS7-2'));
check($t('CNS1') === ['rawmaterial:9'] && $t('CNS1-5') === ['rawmaterial:9'] && $svc2->exactCodeTargets('CNS1')['rawmaterial:9']['how'] === ['alias CNS1 of NS1 (No SDS required)'],
    'search: an alias of a No SDS required base (with or without a pack extension) names what it points at, not "Nothing found"', $svc2->exactCodeTargets('CNS1-5'));
check($t('CGHOST-1') === ['alias:4'] && $t('CGHOST') === ['alias:4'], 'search: an alias whose base has no SDS source says so');
$relab = $svc2->relabelFoldedVariants(['cas:71-43-2' => ['sources' => [['rm' => 5, 'code' => 'RS9-1'], ['rm' => 7, 'code' => 'RPLAIN']]]], 5, [6]);
check($relab['cas:71-43-2']['sources'][0]['code'] === 'RS9-5 (same data as RS9-1)' && $relab['cas:71-43-2']['sources'][0]['rm'] === 6 && $relab['cas:71-43-2']['sources'][1]['code'] === 'RPLAIN'
    && $svc2->relabelFoldedVariants(['x' => ['sources' => [['rm' => 5, 'code' => 'RS9-1']]]], 5, [5, 6])['x']['sources'][0]['code'] === 'RS9-1, RS9-5 (same data)'
    && $svc2->relabelFoldedVariants(['x' => ['sources' => [['rm' => 5, 'code' => 'RS9-1']]]], 5, [5])['x']['sources'][0]['code'] === 'RS9-1',
    'a shipped or searched pack variant folded into another raw material\'s item is named as shipped (verifier, 2026-12-16)', $relab);
check($t('ACMEINACT') === ['pl:4'] && ($svc2->itemForTarget('pl:4')['inactive'] ?? false) === true, 'search: private label code of an inactive finished good is found (marked inactive), not "Nothing found"');
check($t('EIN') === ['fg:22'] && ($svc2->itemForTarget('fg:22')['inactive'] ?? false) === true && !isset($items2['fg:22']), 'search: an inactive finished good is shown (left out of the lists)');
// A private label custom code two active private label items share (lead, 2026-12-16, decision 1): a
// shipment of it counts as shipping both; the report gives one row group per item, labelled.
$dup = $svc2->shipmentTargets('DUPPL');
check(count($dup) === 2 && $dup[0]['item'] === 'pl:5' && $dup[1]['item'] === 'pl:6' && $dup[0]['source'] === 'fg:20' && $dup[1]['source'] === 'fg:21'
    && $dup[0]['display'] === 'DUPPL (Acme, made from E1)' && $dup[1]['display'] === 'DUPPL (Smith, made from E2)',
    'shared private label code: one target per item, each labelled with its manufacturer and finished good (never one picked)', $dup);
check(array_column($svc2->shipmentTargets('DUPPL-5'), 'item') === ['pl:5', 'pl:6'] && $rs('DUPPL')['pl_ids'] === [5, 6],
    'shared private label code with a pack extension: both');
check(count($svc2->shipmentTargets('ACME-100')) === 1 && $svc2->shipmentTargets('ACME-100')[0]['display'] === 'ACME-100' && $svc2->shipmentTargets('C1-50')[0]['item'] === 'fg:20',
    'any other code: the one target of resolveShipment()');
check($t('DUPPL') === ['pl:5', 'pl:6'] && $t('DUPPL-5') === ['pl:5', 'pl:6'], 'search: a shared private label code (with or without a pack extension) gives a pick list of both', [$t('DUPPL'), $t('DUPPL-5')]);
// A code that is an alias customer code and another finished good's own code (decision 6)
check($t('E2') === ['fg:20', 'fg:21'] && $svc2->exactCodeTargets('E2')['fg:21']['how'] === ['finished good E2'],
    'search: alias E2 (of E1) and finished good E2: a pick list of both, the alias first', $svc2->exactCodeTargets('E2'));
// A resale pack variant whose data differs names the base's row by the code it is shown under (decision 5)
check(($items2['resale:2']['base_row'] ?? null) === ['key' => 'resale:1', 'code' => 'RSX-1'] && ($items2['resale:4']['base_row'] ?? null) === ['key' => 'resale:3', 'code' => 'RS7']
    && !isset($items2['resale:1']['base_row']),
    'resale extra row: the base\'s row is RSX-1 (no row is shown as RSX), RS7 for RS7-5', [$items2['resale:2']['base_row'] ?? null, $items2['resale:4']['base_row'] ?? null]);
check(str_contains($src('src/Views/prop65-lookup/index.php'), "\$it['base_row']['code']") && !str_contains($src('src/Views/prop65-lookup/index.php'), "differs from the <?= e(\$it['base']) ?> row"),
    'page: the variant text names the base row\'s code, not the bare base');

// Round 4 (lead, 2026-12-16): an alias or private label custom code that is also the code a resale
// item is shown under (RS7, the bare base of RS7-1) gives a pick list with the resale item too.
$w3 = $w2;
$w3['alias'][6] = ['id' => 6, 'customer_code' => 'RS7', 'description' => 'Alias named like resale RS7', 'internal_code' => 'E1-50', 'internal_code_base' => 'E1'];
$w3['aliasByCode']['RS7'] = 6;
$w3['aliasesByBase']['E1'][] = 6;
$svc3 = $ref->newInstanceWithoutConstructor();
$wp->setValue($svc3, $w3);
check(array_keys($svc3->exactCodeTargets('RS7')) === ['fg:20', 'resale:3'] && $svc3->exactCodeTargets('RS7')['resale:3']['how'] === ['resale item RS7 (raw material RS7-1)'],
    'search: alias RS7 (of E1) and resale item RS7: a pick list of both, the alias first', $svc3->exactCodeTargets('RS7'));
$w4 = $w2;
$w4['pl'][7] = ['id' => 7, 'finished_good_id' => 21, 'alias_id' => null, 'custom_code' => 'RS7', 'custom_description' => 'PL named like resale RS7', 'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null];
$w4['plByCode']['RS7'] = [7];
$svc4 = $ref->newInstanceWithoutConstructor();
$wp->setValue($svc4, $w4);
check(array_keys($svc4->exactCodeTargets('RS7')) === ['pl:7', 'resale:3'], 'search: private label code RS7 and resale item RS7: a pick list of both', $svc4->exactCodeTargets('RS7'));
// A resale raw material's own code that also reads as private label code RS7 + pack extension: the
// shipment is the resale item, as the send path sends it; the page offers both (verifier, round 4).
check($svc4->resolveShipment('RS7-5')['item'] === 'resale:4' && $svc4->resolveShipment('RS7-5')['pl'] === null
    && array_column($svc4->shipmentTargets('RS7-5'), 'item') === ['resale:4'],
    'shipment RS7-5 (resale raw material) while private label code RS7 exists: the resale item, not the private label item', $svc4->resolveShipment('RS7-5'));
check(array_keys($svc4->exactCodeTargets('RS7-5')) === ['resale:4', 'pl:7'], 'search RS7-5: the resale item, and the private label item RS7 offered too', $svc4->exactCodeTargets('RS7-5'));
check($svc4->resolveShipment('ACME-100-5')['item'] === 'pl:1' && $svc4->resolveShipment('RS7')['item'] === 'pl:7',
    'a private label code with a pack extension on a base that is not resale still resolves to it; the exact custom code RS7 still does');
check(array_keys($svc2->exactCodeTargets('RS7')) === ['resale:3'] && array_keys($svc3->exactCodeTargets('RSX-1')) === ['resale:1'],
    'search: a resale code with no alias or private label code of the same name opens the resale item only');

check(str_contains($src('src/Controllers/Prop65LookupController.php'), '$service->cacheAvailable()') && str_contains($src('src/Views/prop65-lookup/index.php'), 'migration 073) is missing'),
    'page: without the cache table it answers in one go (no endless self-reload) and says the table is missing');
check(str_contains($src('cron/prop65-lookup-warm.php'), 'Cannot open the lock file') && str_contains($src('src/Controllers/Prop65LookupController.php'), "TSCAService::normaliseCas((string) \$h['list_cas'])"),
    'warm-up: a lock file it cannot open is reported (not "another run"); page CSV writes the clean list CAS');

$sk = $ref->getProperty('shippedKeys');
$sk->setAccessible(true);
$sk->setValue($svc2, ['items' => ['pl:1' => true, 'resale:4' => true], 'aliases' => []]);
check($svc2->itemShipped($items2['pl:1']) && !$svc2->itemShipped($items2['pl:3']) && !$svc2->itemShipped($items2['fg:20']),
    'shipped tick box: ACME-100 shipped does not mark ACME-300 (full private label code) or its finished good');
check($svc2->itemShipped($items2['resale:4']) && !$svc2->itemShipped($items2['resale:3']), 'shipped tick box: the resale pack variant that shipped, not its base row');

// A private label item named after an alias with a second hyphen (ZZ-9500-2G; CMS: UV00-9500-2G).
// The item prints ZZ-9500 (sds_pack_code), and whether its alias shipped is matched on its alias
// group (owner, 2026-12-17: the internal base and the alias code without its pack size, so any pack
// size of ZZ-9500 counts, another alias code such as ZZ-9800 does not).
$w5 = $w2;
$w5['alias'][7] = ['id' => 7, 'customer_code' => 'ZZ-9500-2G', 'description' => 'Customer ZZ', 'internal_code' => 'E1-2G', 'internal_code_base' => 'E1'];
$w5['alias'][8] = ['id' => 8, 'customer_code' => 'QQ-9800-2G', 'description' => 'Customer QQ', 'internal_code' => 'E2-2G', 'internal_code_base' => 'E2'];
$w5['aliasByCode'] += ['ZZ-9500-2G' => 7, 'QQ-9800-2G' => 8];
$w5['aliasesByBase']['E1'][] = 7;
$w5['aliasesByBase']['E2'] = [8];
$w5['pl'][8] = ['id' => 8, 'finished_good_id' => 20, 'alias_id' => 7, 'custom_code' => null, 'custom_description' => null, 'manufacturer_name' => 'Societe Generale Inks', 'alias_customer_code' => 'ZZ-9500-2G', 'alias_description' => 'Customer ZZ'];
$w5['pl'][9] = ['id' => 9, 'finished_good_id' => 21, 'alias_id' => 8, 'custom_code' => null, 'custom_description' => null, 'manufacturer_name' => 'Acme', 'alias_customer_code' => 'QQ-9800-2G', 'alias_description' => 'Customer QQ'];
$shipDb = new class extends \SDS\Core\Database {
    public array $rows = [];
    public function __construct() {}
    public function fetchAll(string $sql, array $params = []): array
    {
        return str_contains($sql, 'FROM shipment_detail') ? $this->rows : [];
    }
};
$shipDb->rows = [['item_code' => 'E1-2G', 'item_name' => 'ZZ-9500-2G']];   // ZZ-9500-2G shipped, QQ-9800-2G did not
$svc5 = $ref->newInstanceWithoutConstructor();
$wp->setValue($svc5, $w5);
$dbp = $ref->getProperty('db');
$dbp->setAccessible(true);
$dbp->setValue($svc5, $shipDb);
$items5 = $svc5->items();
check(($items5['pl:8']['code'] ?? null) === 'ZZ-9500' && ($items5['pl:8']['identity'] ?? null) === 'shared_alias' && ($items5['pl:9']['code'] ?? null) === 'QQ-9800',
    'a private label item named after alias ZZ-9500-2G shows the code its sheet prints (ZZ-9500)', [$items5['pl:8'] ?? null, $items5['pl:9'] ?? null]);
check(isset($svc5->shippedKeys()['aliases']['E1|ZZ-9500']) && !isset($svc5->shippedKeys()['aliases']['E2|QQ-9800']) && !isset($svc5->shippedKeys()['aliases']['ZZ']),
    'shipped aliases are keyed on their alias group (internal base and the alias code without its pack size: E1|ZZ-9500)', $svc5->shippedKeys());
check($svc5->itemShipped($items5['pl:8']) && !$svc5->itemShipped($items5['pl:9']),
    'shipped tick box: a private label item named after a multi-hyphen alias that shipped counts as shipped (ZZ-9500-2G); one whose alias did not ship does not (QQ-9800-2G)');
check(array_values(array_filter(['pl:8', 'pl:9', 'fg:20'], static fn (string $k): bool => $svc5->itemShipped($items5[$k]))) === ['pl:8', 'fg:20'],
    'shipped-only list: the private label item stays in (its finished good E1 shipped too, through the alias)');

// Owner, 2026-12-17: another alias code of the same product (ZZ-9800-2G, also E1) is another product. Its
// shipment does not mark the item named after ZZ-9500 shipped; the report shows each alias code on its own row.
$w6 = $w5;
$w6['alias'][9] = ['id' => 9, 'customer_code' => 'ZZ-9800-2G', 'description' => 'Customer ZZ other', 'internal_code' => 'E1-2G', 'internal_code_base' => 'E1'];
$w6['aliasByCode']['ZZ-9800-2G'] = 9;
$w6['aliasesByBase']['E1'][] = 9;
$shipDb6 = clone $shipDb;
$shipDb6->rows = [['item_code' => 'E1-2G', 'item_name' => 'ZZ-9800-2G']];
$svc6 = $ref->newInstanceWithoutConstructor();
$wp->setValue($svc6, $w6);
$dbp->setValue($svc6, $shipDb6);
$items6 = $svc6->items();
check(!$svc6->itemShipped($items6['pl:8']) && $svc6->itemShipped($items6['fg:20']) && isset($svc6->shippedKeys()['aliases']['E1|ZZ-9800']),
    'ZZ-9800-2G shipped: the private label item named after ZZ-9500 did not ship (its finished good did)', $svc6->shippedKeys());
check($svc6->resolveShipment('ZZ-9800-2G')['display'] === 'ZZ-9800' && $svc6->resolveShipment('ZZ-9500-2G')['display'] === 'ZZ-9500'
    && $svc6->resolveShipment('ZZ-9800-2G')['source'] === $svc6->resolveShipment('ZZ-9500-2G')['source'],
    'Prop 65 report: an alias line is shown under the alias code without its pack size (two rows for one chemistry)');
$e1Aliases = array_column($items6['fg:20']['aliases'], 'code');
check(in_array('ZZ-9500', $e1Aliases, true) && in_array('ZZ-9800', $e1Aliases, true) && !in_array('ZZ', $e1Aliases, true),
    'Prop 65 Lookup: the finished good lists each alias code without its pack size (ZZ-9500, ZZ-9800), not ZZ', $e1Aliases);

// Private label item made from a raw material (migration 077) and printing its code: it counts as shipped
// when a code of that raw material (any pack size) shipped, also when the raw material is no resale item.
$w7 = $w2;
$w7['pl'][10] = ['id' => 10, 'finished_good_id' => null, 'raw_material_id' => 7, 'alias_id' => null, 'custom_code' => null, 'custom_description' => null,
    'manufacturer_name' => 'Acme', 'alias_customer_code' => null, 'alias_description' => null];
$shipRm = static function (array $rows) use ($ref, $wp, $dbp, $shipDb, $w7): object {
    $db = clone $shipDb;
    $db->rows = $rows;
    $svc = $ref->newInstanceWithoutConstructor();
    $wp->setValue($svc, $w7);
    $dbp->setValue($svc, $db);
    return $svc;
};
$svc7  = $shipRm([['item_code' => 'RPLAIN', 'item_name' => null]]);
$items7 = $svc7->items();
check(($items7['pl:10']['identity'] ?? null) === 'base' && ($items7['pl:10']['made_from']['type'] ?? null) === 'rm' && !isset($w7['resaleItemOf'][7])
    && $svc7->itemShipped($items7['pl:10']) && isset($svc7->shippedKeys()['rm_bases']['RPLAIN']),
    'a private label item made from plain raw material RPLAIN (no resale item) printing its code: RPLAIN shipped, so it shipped', [$items7['pl:10'] ?? null, $svc7->shippedKeys()]);
$svc8 = $shipRm([['item_code' => 'RS7-2', 'item_name' => 'CRSX-1']]);
check(!$svc8->itemShipped($svc8->items()['pl:10']) && $svc8->itemShipped($svc8->items()['resale:1']),
    '... another raw material\'s code shipped: it did not (the resale item of that line did, as before)');
$svc9 = $shipRm([['item_code' => 'RPLAIN-55', 'item_name' => null]]);
check($svc9->itemShipped($svc9->items()['pl:10']), '... a pack size of its code shipped (RPLAIN-55): it shipped');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
