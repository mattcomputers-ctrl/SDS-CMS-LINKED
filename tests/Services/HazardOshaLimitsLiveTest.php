#!/usr/bin/env php
<?php
/**
 * From which percentage an ingredient counts — live-DB test (needs config/config.php).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on the
 * production database: its ingredients (CAS 7777770..7777775) disappear at the
 * end, also on failure. Nothing is published and no SDS is written.
 *
 * Checks the whole classification, as a sheet gets it, for both sets of limits
 * (HazardLimits): the set in use must still answer exactly as it always has,
 * and the OSHA set must follow 29 CFR 1910.1200 Appendix A — in particular the
 * question this work started from: a small amount of an ingredient that burns
 * the skin no longer makes the whole product burn the skin.
 *
 * Run:
 *   sudo -u www-data php tests/Services/HazardOshaLimitsLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\HazardEngine;
use SDS\Services\HazardLimits;

if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live-DB test)\n";
    exit(0);
}
new \SDS\Core\App();
$db  = \SDS\Core\Database::getInstance();
$pdo = $db->getPdo();
$testCas = ['7777770-77-1', '7777771-77-2', '7777772-77-3', '7777773-77-4', '7777774-77-5', '7777775-77-6', '7777776-77-7',
            '7777777-77-8', '7777778-77-9', '7777779-77-0', '7777781-77-2', '7777782-77-3', '7777783-77-4', '7777784-77-5',
            '7777785-77-6', '7777786-77-7', '7777787-77-8', '7777788-77-9', '7777789-77-0', '7777790-77-1',
            '7777791-77-2', '7777792-77-3', '7777793-77-4', '7777794-77-5', '7777795-77-6',
            '7777796-77-7', '7777797-77-8'];
$in = implode(',', array_fill(0, count($testCas), '?'));
if ((int) ($db->fetch("SELECT COUNT(*) AS n FROM hazard_source_records WHERE cas_number IN ({$in})", $testCas)['n'] ?? 0) > 0
    || (int) ($db->fetch("SELECT COUNT(*) AS n FROM competent_person_determinations WHERE cas_number IN ({$in})", $testCas)['n'] ?? 0) > 0) {
    echo "SKIP: the test CAS numbers already exist\n";
    exit(0);
}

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

$pdo->beginTransaction();
try {
    /** One ingredient with one hazard class, stored the way PubChem stores it. */
    $ingredient = static function (string $cas, array $classes, int $copies = 1) use ($db): void {
        for ($copy = 0; $copy < $copies; $copy++) {
            $recordId = $db->insert('hazard_source_records', [
                'cas_number'   => $cas,
                'source_name'  => 'PubChem',
                'retrieved_at' => gmdate('Y-m-d H:i:s', time() - 86400 * (10 - $copy)),
                'payload_hash' => hash('sha256', $cas . $copy),
                'payload_json' => '{"zz":"live test"}',
                'is_current'   => 1,
            ]);
            foreach ($classes as [$class, $category, $hCode, $pictogram, $signal]) {
                $db->insert('hazard_classifications', [
                    'hazard_source_record_id' => $recordId,
                    'cas_number'              => $cas,
                    'jurisdiction'            => 'US',
                    'class_name'              => $class,
                    'category'                => $category,
                    'h_statements_json'       => json_encode([$hCode]),
                    'p_statements_json'       => '[]',
                    'pictograms_json'         => json_encode([$pictogram]),
                    'signal_word'             => $signal,
                ]);
            }
        }
    };

    $corrosive  = ['Skin Corrosion/Irritation', 'Category 1', 'H314', 'GHS05', 'Danger'];
    $sensitizer = ['Skin Sensitization', 'Category 1', 'H317', 'GHS07', 'Warning'];
    $harmful    = ['Acute Toxicity (Oral)', 'Category 4', 'H302', 'GHS07', 'Warning'];
    $organs     = ['STOT Repeated Exposure', 'Category 2', 'H373', 'GHS08', 'Warning'];

    $ingredient($testCas[0], [$corrosive]);
    $ingredient($testCas[1], [$corrosive]);
    $ingredient($testCas[2], [$sensitizer]);
    $ingredient($testCas[3], [$harmful]);
    $ingredient($testCas[4], [$organs]);
    // The same ingredient with three copies of its data on file, as a repeated
    // refresh used to leave behind (fixed in PubChemConnector, 2026-12-29).
    $ingredient($testCas[5], [$corrosive], 3);

    /** @param list<array{0:string,1:float}> $parts CAS and percent; water makes up the rest */
    $codes = static function (array $parts, HazardLimits $limits): array {
        $composition = [];
        $total       = 0.0;
        foreach ($parts as [$cas, $pct]) {
            $composition[] = ['cas_number' => $cas, 'chemical_name' => 'ZZ ' . $cas, 'concentration_pct' => $pct];
            $total        += $pct;
        }
        $composition[] = ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => max(0.0, 100.0 - $total)];
        $result = (new HazardEngine($limits))->classify($composition);
        $out    = [];
        foreach ($result['h_statements'] as $statement) {
            $out[] = (string) $statement['code'];
        }
        sort($out);
        return $out;
    };
    $before = HazardLimits::before();
    $osha   = HazardLimits::osha();

    echo "a. Today's answers do not move\n";
    check($codes([[$testCas[0], 1.0]], $before) === ['H314'], 'today: 1 % of a corrosive ingredient makes the product corrosive');
    check($codes([[$testCas[0], 0.9]], $before) === [], 'today: under 1 % classifies nothing');
    check($codes([[$testCas[2], 0.5]], $before) === [], 'today: 0.5 % of a skin sensitizer classifies nothing');
    check($codes([[$testCas[3], 15.0]], $before) === ['H302'], 'today: 15 % of a harmful ingredient makes the product harmful');
    check($codes([[$testCas[4], 5.0]], $before) === [], 'today: 5 % of an organ-damage Category 2 ingredient classifies nothing');

    echo "\nb. The OSHA limits: a small amount of a corrosive ingredient (Tables A.2.3 and A.3.3)\n";
    check($codes([[$testCas[0], 0.9]], $osha) === [], 'under 1 %: still nothing');
    check($codes([[$testCas[0], 1.0]], $osha) === ['H315', 'H319'], '1 %: the product irritates skin and eyes, it does not burn');
    check($codes([[$testCas[0], 3.0]], $osha) === ['H315', 'H318'], '3 %: skin irritation, and now serious eye damage');
    check($codes([[$testCas[0], 5.0]], $osha) === ['H314', 'H318'], '5 %: the product burns the skin');
    check($codes([[$testCas[0], 2.0], [$testCas[1], 3.5]], $osha) === ['H314', 'H318'],
        'two corrosive ingredients of 2 % and 3.5 % add up to over 5 %');
    check(!in_array('H315', $codes([[$testCas[0], 5.0]], $osha), true), 'a corrosive product never also says "irritating"');

    echo "\nc. The OSHA limits: hazards that start counting earlier\n";
    check($codes([[$testCas[2], 0.5]], $osha) === ['H317'], '0.5 % of a skin sensitizer now makes the product a sensitizer');
    check($codes([[$testCas[2], 0.05]], $osha) === [], 'under 0.1 % it still does not');
    check($codes([[$testCas[4], 5.0]], $osha) === ['H373'], '5 % of an organ-damage Category 2 ingredient now counts (was 10 %)');

    echo "\nd. The OSHA limits: poisoning is calculated from the whole formula (A.1.3.6)\n";
    check($codes([[$testCas[3], 15.0]], $osha) === [], '15 % of a harmful ingredient is too dilute to make the product harmful');
    check($codes([[$testCas[3], 30.0]], $osha) === ['H302'], '30 % of it does');

    echo "\ne. The same ingredient is not counted twice\n";
    check($codes([[$testCas[5], 2.0]], $before) === ['H314'],
        'today: three copies of one ingredient at 2 % add up to 6 % and make the product corrosive');
    check($codes([[$testCas[5], 2.0]], $osha) === ['H315', 'H319'],
        'with the OSHA limits it counts once: 2 %, so the product only irritates');
    check($codes([[$testCas[5], 2.0]], $osha) === $codes([[$testCas[0], 2.0]], $osha),
        'and it answers the same as the ingredient with one copy on file');

    echo "\ng. A poisoning ingredient is still named in Section 3\n";
    // Appendix A works poisoning out from the whole formula, so a harmful
    // ingredient no longer classifies the product by itself. App. D 3(b) still
    // has it named among the ingredients: hazardous_cas is what Section 3 reads.
    $listed = static function (array $parts, HazardLimits $limits) use ($testCas): array {
        $composition = [];
        $total = 0.0;
        foreach ($parts as [$cas, $pct]) {
            $composition[] = ['cas_number' => $cas, 'chemical_name' => 'ZZ ' . $cas, 'concentration_pct' => $pct];
            $total += $pct;
        }
        $composition[] = ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => max(0.0, 100.0 - $total)];
        return (new HazardEngine($limits))->classify($composition);
    };
    $harmfulOnly = $listed([[$testCas[3], 15.0]], $osha);
    check($harmfulOnly['h_statements'] === [], 'the product is not classified as harmful');
    check(in_array($testCas[3], $harmfulOnly['hazardous_cas'], true),
        'but the ingredient is still listed, so Section 3 does not lose it', $harmfulOnly['hazardous_cas']);

    echo "\nh. The decision trail can still be stored\n";
    // A class that is only ever worked out from the whole formula has no limit
    // for one ingredient. That used to be recorded as INF, which json_encode()
    // refuses, so the whole trail failed to save.
    $json = json_encode($harmfulOnly['trace']);
    check($json !== false, 'the trail turns into JSON (it is saved with every published SDS)', json_last_error_msg());
    check(is_string($json) && !str_contains($json, 'INF') && !str_contains($json, 'Infinity'), 'and holds no INF');

    echo "\ni. A trade-secret ingredient counts at its real share\n";
    $tradeSecret = static function (float $share, HazardLimits $limits): array {
        $json = [
            'selected_hazards' => json_encode(['Skin Corrosion - Category 1']),
            'h_statements'     => 'H314',
            'p_statements'     => '',
            'pictograms'       => 'GHS05',
            'signal_word'      => 'Danger',
            '_contribution_pct' => $share,
        ];
        return (new HazardEngine($limits))->classify([
            ['cas_number' => 'TRADE_SECRET', 'chemical_name' => 'Trade Secret', 'concentration_pct' => $share,
             'is_trade_secret' => true, 'trade_secret_description' => 'Trade Secret', 'manual_hazard_json' => [$json]],
            ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => 100.0 - $share],
        ]);
    };
    $codesOfResult = static function (array $result): array {
        $out = array_map(static fn (array $s): string => (string) $s['code'], $result['h_statements']);
        sort($out);
        return $out;
    };
    $tsSmall = $codesOfResult($tradeSecret(0.5, $osha));
    check(in_array('H314', $tsSmall, true),
        'a vendor declaration still applies whatever the dilution: the product burns the skin', $tsSmall);
    check(!in_array('H318', $tsSmall, true),
        'but 0.5 % of it does not reach the 3 % the eyes need (it used to count as 100 %)', $tsSmall);

    echo "\nj. An eye irritant that is only ever Category 2B\n";
    $ingredient($testCas[6], [['Serious Eye Damage/Eye Irritation', 'Category 2B', 'H320', '', 'Warning']]);
    $mild2b = $codes([[$testCas[6], 12.0]], $osha);
    check($mild2b === ['H320'], '12 % of a 2B irritant gives "causes eye irritation", not the more severe wording', $mild2b);

    echo "\nk. A hazard a more severe line does not cover is not lost\n";
    // Organ damage Category 3 is irritated airways or drowsiness, not a milder
    // Category 1 (A.8.3.4.5), and "effects on or via lactation" is its own line
    // of Table A.7.1: a Category 1 line of the same class must not swallow them.
    $ingredient($testCas[7], [['STOT Single Exposure', 'Category 1', 'H370', 'GHS08', 'Danger']]);
    $ingredient($testCas[8], [['STOT Single Exposure', 'Category 3 (RI)', 'H335', 'GHS07', 'Warning']]);
    $ingredient($testCas[9], [['STOT Single Exposure', 'Category 3 (Narcotic)', 'H336', 'GHS07', 'Warning']]);
    $ingredient($testCas[10], [['Reproductive Toxicity', 'Category 1', 'H360', 'GHS08', 'Danger'],
                               ['Reproductive Toxicity', 'Lactation', 'H362', '', null]]);
    $organs = $codes([[$testCas[7], 1.5], [$testCas[8], 21.0]], $osha);
    check(in_array('H370', $organs, true) && in_array('H335', $organs, true),
        'organ damage Category 1 and irritated airways both print', $organs);
    $lact = $codes([[$testCas[10], 0.5]], $osha);
    check(in_array('H360', $lact, true) && in_array('H362', $lact, true),
        'harm to the unborn child and to breast-fed children both print', $lact);

    echo "\nl. The two Category 3 effects are added up separately (A.8.3.4.5)\n";
    $mixed = $codes([[$testCas[8], 12.0], [$testCas[9], 12.0]], $osha);
    check($mixed === [], '12 % of an airway irritant and 12 % of a narcotic reach neither 20 %', $mixed);
    $sameEffect = $codes([[$testCas[9], 21.0]], $osha);
    check($sameEffect === ['H336'], '21 % of narcotics gives the drowsiness statement, not the airway one', $sameEffect);

    echo "\nm. One ingredient cannot count at two weights at once\n";
    // Its data puts it in Category 1 AND Category 2. Counted once at its most
    // severe category that is 0.95 x 10 = 9.5, under the 10 of the Category 2
    // rule; counted at both it would be 10.45 and would wrongly classify.
    $ingredient($testCas[11], [['STOT Repeated Exposure', 'Category 1', 'H372', 'GHS08', 'Danger'],
                               ['STOT Repeated Exposure', 'Category 2', 'H373', 'GHS08', 'Warning']]);
    $both = $codes([[$testCas[11], 0.95]], $osha);
    check($both === [], '0.95 % of it classifies nothing', $both);
    check(in_array('H372', $codes([[$testCas[11], 1.0]], $osha), true), 'at 1 % it is organ damage Category 1');

    echo "\nn. A category the GHS tables do not list still prints its statement\n";
    // "Carcinogenicity Category 1" without a letter: the tables list 1A and 1B
    // only, so the statement is taken from the class's most severe line.
    $ingredient($testCas[12], [['Carcinogenicity', 'Category 1A', 'H350', 'GHS08', 'Danger']]);
    $db->query("UPDATE hazard_classifications SET category = 'Category 1', category_canonical = 'Cat 1' WHERE cas_number = ?", [$testCas[12]]);
    $carc = $codes([[$testCas[12], 0.06], [$testCas[12], 0.0]], $osha);
    $carcTwo = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[12], 'chemical_name' => 'ZZ a', 'concentration_pct' => 0.12],
        ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => 99.88],
    ]);
    $carcCodes = array_map(static fn (array $s): string => (string) $s['code'], $carcTwo['h_statements']);
    check(in_array('H350', $carcCodes, true), 'the cancer statement prints', $carcCodes);
    $line = null;
    foreach ($carcTwo['hazard_classes'] as $class) {
        if ((string) ($class['canonical'] ?? '') === 'carcinogenicity') {
            $line = $class;
        }
    }
    check($line !== null && ($line['h_codes'] ?? []) !== [], 'and the class line carries it', $line);
    check($line !== null && str_starts_with((string) ($line['category'] ?? ''), 'Category '),
        'and the category printed is one the GHS tables know, never a bare code', $line['category'] ?? null);

    echo "\no. A determination with nothing but poisoning keeps its ingredient listed\n";
    $db->insert('competent_person_determinations', [
        'cas_number' => $testCas[13], 'jurisdiction' => 'US', 'is_active' => 1,
        'rationale_text' => 'ZZ live test',
        'determination_json' => (string) json_encode([
            'selected_hazards' => json_encode(['Acute Toxicity Oral - Category 4']),
            'h_statements' => 'H302', 'p_statements' => '', 'pictograms' => 'GHS07', 'signal_word' => 'Warning',
        ]),
    ]);
    $cpdOnly = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[13], 'chemical_name' => 'ZZ cpd', 'concentration_pct' => 5.0],
        ['cas_number' => '7732-18-5', 'chemical_name' => 'Water', 'concentration_pct' => 95.0],
    ]);
    check($cpdOnly['h_statements'] === [], '5 % is too dilute to make the product harmful');
    check(in_array($testCas[13], $cpdOnly['hazardous_cas'], true),
        'but the ingredient is still listed for Section 3', $cpdOnly['hazardous_cas']);

    echo "\np. An ingredient's hazards typed as free text (owner, 2026-12-30)\n";
    // The four gaps the OSHA review found. Each is typed the way a competent
    // person types it into a determination: a class name, not a ticked box.
    $freeText = static function (string $cas, string $classText, string $hCodes) use ($db): void {
        $db->insert('competent_person_determinations', [
            'cas_number' => $cas, 'jurisdiction' => 'US', 'is_active' => 1,
            'rationale_text' => 'ZZ live test',
            'determination_json' => (string) json_encode([
                'hazard_classes' => $classText, 'selected_hazards' => '[]',
                'h_statements' => $hCodes, 'p_statements' => '', 'pictograms' => '', 'signal_word' => 'Danger',
            ]),
        ]);
    };
    $codesOf = static fn (array $result): array => array_values(array_map(static fn (array $s): string => $s['code'], $result['h_statements']));

    $freeText($testCas[14], 'Acute Tox. 3 (Inhalation)', 'H331');
    // 80 %: the whole-formula calculation gives ATEmix 3.75 mg/l, Category 3.
    // (At 8 % it comes to 37.5 and nothing is classified — which is the right
    // answer, and the reason the route it lands in has to be the right one.)
    $breathed = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[14], 'chemical_name' => 'ZZ breathed in', 'concentration_pct' => 80.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',          'concentration_pct' => 20.0],
    ]);
    $routes = array_column($breathed['ate_results'] ?? [], 'route');
    check(in_array('inhalation_vapor', $routes, true) && !in_array('oral', $routes, true),
        'poisoning by breathing goes to the breathing calculation, not the swallowing one (it used to go to swallowing)', $routes);
    check(in_array('H331', $codesOf($breathed), true), 'and the product says it is toxic if inhaled', $codesOf($breathed));

    echo "\np2. Which routes a typed acute name feeds\n";
    // freeTextAcuteRoutes() answers "all three" both for a name that states
    // all three and for one that states none, so the engine asks the words.
    $routesFed = static function (array $result): array {
        $routes = array_column($result['ate_results'] ?? [], 'route');
        sort($routes);
        return $routes;
    };
    $freeText($testCas[21], 'Acute Tox. 4 (Oral/Dermal/Inhalation)', 'H302');
    $allThree = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[21], 'chemical_name' => 'ZZ all three', 'concentration_pct' => 90.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',        'concentration_pct' => 10.0],
    ]);
    check($routesFed($allThree) === ['dermal', 'inhalation_vapor', 'oral'],
        'a name that states all three routes feeds all three (it used to be read as stating none)', $routesFed($allThree));

    $freeText($testCas[22], 'Acute Tox. 4', 'H302');
    $swallowed = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[22], 'chemical_name' => 'ZZ no route', 'concentration_pct' => 90.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',       'concentration_pct' => 10.0],
    ]);
    check($routesFed($swallowed) === ['oral'] && $codesOf($swallowed) === ['H302'],
        'a name that states no route follows its own statement (H302), and does not invent skin and breathing harm',
        [$routesFed($swallowed), $codesOf($swallowed)]);

    $freeText($testCas[23], 'Acute Tox. 4', '');
    $nothingSaid = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[23], 'chemical_name' => 'ZZ nothing said', 'concentration_pct' => 90.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',           'concentration_pct' => 10.0],
    ]);
    check($routesFed($nothingSaid) === [] && $codesOf($nothingSaid) === [],
        'a name that states no route and declares no statement is left out, not counted toward all three',
        [$routesFed($nothingSaid), $codesOf($nothingSaid)]);

    echo "\nq. A skin-burning ingredient typed as free text still counts for the eyes\n";
    $freeText($testCas[15], 'Skin Corrosion/Irritation Category 1', 'H314');
    $burns = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[15], 'chemical_name' => 'ZZ corrosive', 'concentration_pct' => 6.0],
    ]);
    check(in_array('H314', $codesOf($burns), true) && in_array('H318', $codesOf($burns), true),
        'Table A.3.3: 6 % of a skin corrosive damages the eyes too (the eye line used to be lost)', $codesOf($burns));
    // The same ingredient under the set in use: the answer it has always given.
    $burnsBefore = (new HazardEngine($before))->classify([
        ['cas_number' => $testCas[15], 'chemical_name' => 'ZZ corrosive', 'concentration_pct' => 6.0],
    ]);
    check($codesOf($burnsBefore) === ['H314'],
        'and the set in use still answers exactly as it did: H314 alone', $codesOf($burnsBefore));

    echo "\nr. Irritated airways and drowsiness are added up separately (A.8.3.4.5)\n";
    $ingredient($testCas[16], [
        ['STOT SE', 'Category 3 (Respiratory Irritation)', 'H335', 'GHS07', 'Warning'],
        ['STOT SE', 'Category 3 (Narcotic Effects)', 'H336', 'GHS07', 'Warning'],
    ]);
    $ingredient($testCas[17], [['STOT SE', 'Category 3 (Narcotic Effects)', 'H336', 'GHS07', 'Warning']]);
    $ingredient($testCas[18], [['STOT SE', 'Category 3 (Respiratory Irritation)', 'H335', 'GHS07', 'Warning']]);
    $bothEffects = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[16], 'chemical_name' => 'ZZ both effects', 'concentration_pct' => 12.0],
        ['cas_number' => $testCas[17], 'chemical_name' => 'ZZ drowsiness',   'concentration_pct' => 10.0],
        ['cas_number' => $testCas[18], 'chemical_name' => 'ZZ airways',      'concentration_pct' => 9.0],
    ]);
    // Airways 12 + 9 = 21 %, drowsiness 12 + 10 = 22 %: both pass the 20 %.
    check(in_array('H335', $codesOf($bothEffects), true) && in_array('H336', $codesOf($bothEffects), true),
        'an ingredient that does both counts toward both totals, so both statements print (only one used to)', $codesOf($bothEffects));

    // The same ingredient again, this time with BOTH effects on ONE stored row,
    // which is how a source that lists H335 and H336 together is stored.
    $ingredient($testCas[24], [['STOT SE', 'Category 3', 'H335', 'GHS07', 'Warning']]);
    $db->query('UPDATE hazard_classifications SET h_statements_json = ? WHERE cas_number = ?',
        [json_encode(['H335', 'H336']), $testCas[24]]);
    $oneRow = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[24], 'chemical_name' => 'ZZ both on one row', 'concentration_pct' => 12.0],
        ['cas_number' => $testCas[17], 'chemical_name' => 'ZZ drowsiness',      'concentration_pct' => 10.0],
        ['cas_number' => $testCas[18], 'chemical_name' => 'ZZ airways',         'concentration_pct' => 9.0],
    ]);
    check(in_array('H335', $codesOf($oneRow), true) && in_array('H336', $codesOf($oneRow), true),
        'and the same when both effects sit on one row, not two', $codesOf($oneRow));

    echo "\ns. An ingredient with nothing on file is not an ingredient of unknown toxicity\n";
    // Owner, 2026-12-30: "There are items that contain no hazards. If the items
    // have cleared the requirements to be eligible for bulk publish, yet they
    // have no hazards, then there are no hazards to speak of. It\'s not that the
    // hazards are unknown." Two gates make that true before anything is
    // published: every upstream raw material must have been reviewed by a
    // person, and SDSReadinessService::missingHazardDataError() refuses to
    // publish while a CAS at or above 1 % has no data and no determination. So
    // such an ingredient has been looked at and had nothing to declare, which
    // A.1.3.6.1(b) tells us to ignore — the correction of A.1.3.6.2.4 is for
    // ingredients whose toxicity is genuinely unknown, and must NOT fire here.
    $ingredient($testCas[19], [['Acute Toxicity (Oral)', 'Category 4', 'H302', 'GHS07', 'Warning']]);
    $withNothing = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[19], 'chemical_name' => 'ZZ harmful',         'concentration_pct' => 15.0],
        ['cas_number' => $testCas[20], 'chemical_name' => 'ZZ nothing on file', 'concentration_pct' => 50.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',             'concentration_pct' => 35.0],
    ]);
    $oralMix = static function (array $result): ?float {
        foreach ($result['ate_results'] ?? [] as $r) {
            if ($r['route'] === 'oral') {
                return (float) $r['ate_mix'];
            }
        }
        return null;
    };
    check($oralMix($withNothing) !== null && abs($oralMix($withNothing) - 100.0 / (15.0 / 500.0)) < 1.0,
        'the plain formula of A.1.3.6.1 is used: 100 / 0.03 = 3333, not corrected down to 1667', $oralMix($withNothing));
    check($codesOf($withNothing) === [],
        '15 % of a Category 4 ingredient is too dilute to make the product harmful, whatever else is in it', $codesOf($withNothing));
    check(!array_key_exists('acute_unknown_pct', $withNothing),
        'and the engine keeps no "unknown toxicity" share: nothing on file is not the same as unknown');

    // The same for an ingredient whose rows name no hazard the engine can read.
    $ingredient($testCas[25], [['Unclassified', '', 'EUH066', '', null]]);
    $db->query('UPDATE hazard_classifications SET class_name_canonical = NULL, category_canonical = ? WHERE cas_number = ?', ['', $testCas[25]]);
    $unreadable = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[19], 'chemical_name' => 'ZZ harmful',      'concentration_pct' => 15.0],
        ['cas_number' => $testCas[25], 'chemical_name' => 'ZZ says nothing', 'concentration_pct' => 50.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',           'concentration_pct' => 35.0],
    ]);
    // Its own sentence still prints (EUH066 is what the row carries); what it
    // must not do is make the product poisonous.
    check(array_values(array_filter($codesOf($unreadable), static fn (string $c): bool => preg_match('/^H3[0-3]\d$/', $c) === 1)) === [],
        'a row that names no hazard does not make the product poisonous either', $codesOf($unreadable));

    // And the answer does not move when the other half IS classified, just not
    // for poisoning: it was assessed, so it is ignored either way.
    $ingredient($testCas[26], [['Skin Corrosion/Irritation', 'Category 2', 'H315', 'GHS07', 'Warning']]);
    $assessed = (new HazardEngine($osha))->classify([
        ['cas_number' => $testCas[19], 'chemical_name' => 'ZZ harmful',  'concentration_pct' => 15.0],
        ['cas_number' => $testCas[26], 'chemical_name' => 'ZZ irritant', 'concentration_pct' => 50.0],
        ['cas_number' => '7732-18-5',  'chemical_name' => 'Water',       'concentration_pct' => 35.0],
    ]);
    check($oralMix($assessed) !== null && abs((float) $oralMix($assessed) - (float) $oralMix($withNothing)) < 0.001,
        'the poisoning calculation gives the same answer either way', [$oralMix($assessed), $oralMix($withNothing)]);
    check(!in_array('H302', $codesOf($assessed), true), 'and the product is still not harmful if swallowed', $codesOf($assessed));

    echo "\nt. Nothing was written\n";
    check((int) ($db->fetch('SELECT COUNT(*) AS n FROM sds_versions WHERE change_summary = ?', ['ZZ live test'])['n'] ?? 0) === 0,
        'no SDS was published by this test');
} finally {
    $pdo->rollBack();
}

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
