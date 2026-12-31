#!/usr/bin/env php
<?php
/**
 * From which percentage an ingredient counts (owner, 2026-12-29) — DB-free.
 *
 * HazardLimits itself, and the parts of HazardEngine that read it: the limit a
 * single ingredient has to reach, how a stored category is counted toward a
 * limit, adding skin and eye ingredients together (29 CFR 1910.1200 Appendix A
 * Tables A.2.3 and A.3.3), counting each ingredient only once, and printing one
 * skin code and one eye code.
 *
 * The limits in use are HazardLimits::before(), which is every rule and number
 * the engine had up to v1.13: those are checked here too, so a change to the
 * OSHA side cannot quietly move today's SDSs.
 *
 * Run: php tests/Services/HazardLimitsTest.php
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\GHSHazardClass as G;
use SDS\Services\HazardEngine;
use SDS\Services\HazardLimits;

// App statics without a DB connection (as CpdAutoSignalWordTest)
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp  = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => []]);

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

$osha   = HazardLimits::osha();
$before = HazardLimits::before();

$cutoff      = new ReflectionMethod(HazardEngine::class, 'getCutoff');
$freeText    = new ReflectionMethod(HazardEngine::class, 'freeTextCutoff');
$limitCat    = new ReflectionMethod(HazardEngine::class, 'limitCategory');
$skinEye     = new ReflectionMethod(HazardEngine::class, 'applySkinEyeLimits');
$dropCodes   = new ReflectionMethod(HazardEngine::class, 'dropLessSevereSkinEyeCodes');
$dedupe      = new ReflectionMethod(HazardEngine::class, 'dedupedSummationBuffer');
$bufferProp  = new ReflectionProperty(HazardEngine::class, 'summationBuffer');
foreach ([$cutoff, $freeText, $limitCat, $skinEye, $dropCodes, $dedupe, $bufferProp] as $accessible) {
    $accessible->setAccessible(true);
}

echo "a. The set in use is the one the engine has always had\n";
check(HazardLimits::current()->isBefore(), 'nothing switched to the OSHA limits yet: deploying changes no SDS');
check($before->isBefore() && !$osha->isBefore(), 'before() and osha() say which they are');

echo "\nb. OSHA's numbers are the ones in Appendix A\n";
foreach ([
    ['skin_1', 5.0, 'skin, corrosive ingredients added up (Table A.2.3)'],
    ['skin_1_low', 1.0, 'skin, corrosive below that -> irritant'],
    ['skin_2', 10.0, 'skin, irritants added up'],
    ['skin_strict_1', 1.0, 'skin, one corrosive where adding up does not work (Table A.2.4)'],
    ['eye_1', 3.0, 'eyes, damaging + skin-corrosive added up (Table A.3.3)'],
    ['eye_1_low', 1.0, 'eyes, those below that -> irritant'],
    ['eye_2', 10.0, 'eyes, irritants added up'],
    ['skin_sens_1', 0.1, 'skin allergy, Category 1 (Table A.4.5)'],
    ['resp_sens_1', 0.1, 'breathing allergy, Category 1'],
    ['stot_se_2', 1.0, 'organ damage, one exposure, Category 2 (Table A.8.2)'],
    ['stot_re_2', 1.0, 'organ damage, repeated, Category 2 (Table A.9.3)'],
    ['carc_1', 0.1, 'cancer, Category 1 (Table A.6.1)'],
    ['asp_1', 10.0, 'swallowing into the lungs'],
] as [$key, $want, $what]) {
    check(abs(((float) $osha->get($key)) - $want) < 1e-9, sprintf('%s = %s %%', $what, HazardLimits::number($want)), $osha->get($key));
}
check($osha->get('acute_high') === null && $osha->get('acute_4') === null,
    'poisoning has no limit for one ingredient: it is calculated from the whole formula (A.1.3.6)');

echo "\nc. The limit one ingredient has to reach\n";
$at = static fn (HazardLimits $limits, string $class, ?string $category, string $cas = '', string $name = ''): float
    => (float) $cutoff->invokeArgs(new HazardEngine($limits), [$class, $category, $cas, $name]);
check($at($before, G::SKIN_CORROSION_IRRITATION, 'Cat 1') === 1.0, 'today: a corrosive ingredient classifies the product from 1 %');
check($at($osha, G::SKIN_CORROSION_IRRITATION, 'Cat 1') === 5.0, 'OSHA: from 5 % (below that it is added up instead)');
check($at($osha, G::SKIN_CORROSION_IRRITATION, 'Cat 2') === 10.0, 'OSHA: an irritating ingredient from 10 %');
check($at($osha, G::EYE_DAMAGE_IRRITATION, 'Cat 1') === 3.0, 'OSHA: an eye-damaging ingredient from 3 %');
check($at($osha, G::SKIN_SENSITIZATION, 'Cat 1') === 0.1, 'OSHA: a skin sensitizer from 0.1 % (was 1 %)');
check($at($before, G::SKIN_SENSITIZATION, 'Cat 1') === 1.0, 'today: a skin sensitizer from 1 %');
check($at($osha, G::STOT_REPEATED, 'Cat 2') === 1.0, 'OSHA: organ damage Category 2 from 1 % (was 10 %)');
check(is_infinite($at($osha, G::ACUTE_TOXICITY_ORAL, 'Cat 4')), 'OSHA: one harmful ingredient never classifies the product by itself');
check($at($before, G::ACUTE_TOXICITY_ORAL, 'Cat 4') === 1.0, 'today: it does, from 1 %');
check($at($osha, G::ACUTE_TOXICITY_ORAL, '') === 0.1,
    'a poisoning category that is not known keeps the strictest limit, as today');
check($at($osha, '', null) === 1.0 && $at($before, '', null) === 1.0, 'anything else: 1 %, in both sets');

echo "\nd. Ingredients the adding-up rule does not work for (acids, bases, ...)\n";
check($osha->rule('64-19-7', 'Acetic acid') === HazardLimits::STRICT
    || $osha->rule('64-19-7', 'Acetic acid') === HazardLimits::SUGGESTED, 'a listed acid is not counted as an ordinary ingredient');
check(HazardLimits::looksStrict('', 'Potassium hydroxide'), 'a hydroxide is recognised by name');
check(HazardLimits::looksStrict('', 'Triethylenetetramine'), 'an amine is recognised by name');
check(!HazardLimits::looksStrict('', 'Trimethylolpropane Triacrylate'), 'an acrylate is not an acid');
check(!HazardLimits::looksStrict('15625-89-5', '2-Propenoic acid, 1,1,1-trimethylolpropane ester'),
    'an index name ("... acid, ... ester") is an ester, not an acid');
check($at($osha, G::SKIN_CORROSION_IRRITATION, 'Cat 1', '64-19-7', 'Acetic acid') === 1.0,
    'such an ingredient keeps the 1 % limit for burns (Table A.2.4)');
check($at($osha, G::EYE_DAMAGE_IRRITATION, 'Cat 1', '', 'Sodium hydroxide') === 1.0, 'and for serious eye damage (Table A.3.4)');
check($at($osha, G::SKIN_CORROSION_IRRITATION, 'Cat 2', '', 'Sodium hydroxide') === 10.0,
    'the 3 % irritant limit needs the owner to say so: a guess alone does not lower it');
check($at($osha->rule('x', 'x') === HazardLimits::NORMAL ? HazardLimits::osha(['64-19-7' => HazardLimits::STRICT]) : $osha,
    G::SKIN_CORROSION_IRRITATION, 'Cat 2', '64-19-7', 'Acetic acid') === 3.0, 'marked Strict: the irritant limit is 3 %');
check($at(HazardLimits::osha(['64-19-7' => HazardLimits::NORMAL]), G::SKIN_CORROSION_IRRITATION, 'Cat 1', '64-19-7', 'Acetic acid') === 5.0,
    'marked Normal: it is added up like any other ingredient');

echo "\ne. A stored category is counted toward the right limit\n";
$counted = static fn (string $class, string $category): string => (string) $limitCat->invokeArgs(new HazardEngine($osha), [$class, $category]);
check($counted(G::SKIN_CORROSION_IRRITATION, 'Cat 1B') === 'Cat 1', 'a "Skin Corr. 1B" row counts as corrosive (it used to be left out)');
check($counted(G::EYE_DAMAGE_IRRITATION, 'Cat 2B') === 'Cat 2A', 'an "Eye Irrit. 2B" row counts as an eye irritant');
check($counted(G::SKIN_CORROSION_IRRITATION, 'Cat 3') === '', 'mild skin irritation (Category 3) is not an OSHA hazard');
check($counted(G::CARCINOGENICITY, 'Cat 1') === 'Cat 1',
    'a cancer row without a letter keeps Category 1: the sheet must not claim the 1A it does not say');
check($counted(G::CARCINOGENICITY, 'Cat 1B') === 'Cat 1B', 'and one with a letter keeps it');
check($counted(G::REPRODUCTIVE_TOXICITY, 'Lactation') === 'Lactation', 'effects on breast-fed children keep their own line');
check($counted(G::ACUTE_TOXICITY_ORAL, 'Cat 4') === '', 'poisoning is not added up this way at all');

echo "\nf. Each ingredient counts once, however many copies of its data are on file\n";
$engine = new HazardEngine($osha);
$bufferProp->setValue($engine, [
    G::SKIN_CORROSION_IRRITATION => [
        'Cat 1' => [
            ['cas' => '111-11-1', 'name' => 'A', 'conc' => 2.0, 'source' => 'copy 1', 'triggered_directly' => false],
            ['cas' => '111-11-1', 'name' => 'A', 'conc' => 2.0, 'source' => 'copy 2', 'triggered_directly' => false],
            ['cas' => '111-11-1', 'name' => 'A', 'conc' => 2.0, 'source' => 'copy 3', 'triggered_directly' => false],
        ],
        'Cat 2' => [
            ['cas' => '111-11-1', 'name' => 'A', 'conc' => 2.0, 'source' => 'a second row of the same class', 'triggered_directly' => false],
            ['cas' => '222-22-2', 'name' => 'B', 'conc' => 4.0, 'source' => 'x', 'triggered_directly' => false],
        ],
    ],
]);
$deduped = $dedupe->invoke($engine);
check(count($deduped[G::SKIN_CORROSION_IRRITATION]['Cat 1'] ?? []) === 1, 'three copies of one ingredient count once');
check(count($deduped[G::SKIN_CORROSION_IRRITATION]['Cat 2'] ?? []) === 1
    && ($deduped[G::SKIN_CORROSION_IRRITATION]['Cat 2'][0]['cas'] ?? '') === '222-22-2',
    'an ingredient counts in its most severe category only');

echo "\ng. Skin and eyes added up (Tables A.2.3 and A.3.3)\n";
/**
 * @param list<array{0:string,1:float}> $corrosive CAS => percent of ingredients that burn the skin
 * @param list<array{0:string,1:float}> $irritant  the same for skin irritants
 * @param list<array{0:string,1:float}> $eyeSevere ingredients that damage the eyes (not the skin)
 * @param list<array{0:string,1:float}> $eyeMild   eye irritants
 * @return array<string,string> class => category that fired
 */
$sum = static function (array $corrosive, array $irritant = [], array $eyeSevere = [], array $eyeMild = []) use ($osha, $skinEye, $bufferProp): array {
    $rows = static function (array $list): array {
        $out = [];
        foreach ($list as [$cas, $conc]) {
            $out[] = ['cas' => $cas, 'name' => 'ZZ ' . $cas, 'conc' => $conc, 'source' => 'test', 'triggered_directly' => false];
        }
        return $out;
    };
    $buffer = [];
    if ($corrosive !== []) {
        $buffer[G::SKIN_CORROSION_IRRITATION]['Cat 1'] = $rows($corrosive);
    }
    if ($irritant !== []) {
        $buffer[G::SKIN_CORROSION_IRRITATION]['Cat 2'] = $rows($irritant);
    }
    if ($eyeSevere !== []) {
        $buffer[G::EYE_DAMAGE_IRRITATION]['Cat 1'] = $rows($eyeSevere);
    }
    if ($eyeMild !== []) {
        $buffer[G::EYE_DAMAGE_IRRITATION]['Cat 2A'] = $rows($eyeMild);
    }
    $engine = new HazardEngine($osha);
    $bufferProp->setValue($engine, $buffer);
    $classes = [];
    $h = $p = $pictograms = [];
    $signal = null;
    $hazardous = [];
    $skinEye->invokeArgs($engine, [$buffer, &$classes, &$h, &$p, &$pictograms, &$signal, &$hazardous]);
    $out = [];
    foreach ($classes as $class) {
        $out[(string) $class['canonical']] = (string) $class['category_canonical'];
    }
    $out['codes'] = implode(' ', array_keys($h));
    return $out;
};

$skinOf = static fn (array $r): string => $r[G::SKIN_CORROSION_IRRITATION] ?? '-';
$eyeOf  = static fn (array $r): string => $r[G::EYE_DAMAGE_IRRITATION] ?? '-';

$oneCorrosive = static fn (float $pct): array => $sum([['111-11-1', $pct]]);
check($skinOf($oneCorrosive(0.9)) === '-', 'a corrosive ingredient under 1 % classifies nothing');
check($skinOf($oneCorrosive(1.0)) === 'Cat 2', '1 % of a corrosive ingredient: the product irritates the skin');
check($skinOf($oneCorrosive(4.9)) === 'Cat 2', 'still irritating just under 5 %');
check($skinOf($oneCorrosive(5.0)) === 'Cat 1', 'from 5 % the product burns the skin');
check($eyeOf($oneCorrosive(1.0)) === 'Cat 2A', 'the same ingredient at 1 % irritates the eyes');
check($eyeOf($oneCorrosive(3.0)) === 'Cat 1', 'and from 3 % it damages them (it burns the skin, so it counts for the eyes)');
check($skinOf($sum([['111-11-1', 2.0], ['222-22-2', 3.1]])) === 'Cat 1',
    'two corrosive ingredients of 2 % and 3.1 % add up to over 5 %');
check($skinOf($sum([], [['111-11-1', 9.9]])) === '-' && $skinOf($sum([], [['111-11-1', 10.0]])) === 'Cat 2',
    'irritating ingredients classify the product from 10 % together');
check($skinOf($sum([['111-11-1', 0.5]], [['222-22-2', 5.0]])) === 'Cat 2',
    'a corrosive ingredient below its limit counts ten times toward irritation (0.5 x 10 + 5 = 10)');
check($eyeOf($sum([], [], [['111-11-1', 1.5]], [['222-22-2', 1.0]])) === 'Cat 2A',
    'the same for the eyes: 1.5 x 10 + 1 is over 10');
check($eyeOf($sum([['111-11-1', 2.0]], [], [['111-11-1', 2.0]])) === 'Cat 2A',
    'an ingredient that burns the skin AND damages the eyes is counted once (2 %, not 4 %)');
check($eyeOf($sum([['111-11-1', 2.0]], [], [['222-22-2', 1.5]])) === 'Cat 1',
    'two such ingredients of 2 % and 1.5 % together damage the eyes');

echo "\nh. One skin code and one eye code\n";
/**
 * @param list<string> $codes   what the product prints
 * @param list<string> $lines   the codes its own class lines carry (default: the same)
 */
$codesAfter = static function (array $codes, ?array $lines = null) use ($dropCodes, $osha): string {
    $statements = [];
    foreach ($codes as $code) {
        $statements[$code] = ['code' => $code, 'text' => ''];
    }
    $classes = [['h_codes' => $lines ?? $codes]];
    $dropCodes->invokeArgs(new HazardEngine($osha), [&$statements, $classes]);
    return implode(' ', array_keys($statements));
};
check($codesAfter(['H314', 'H315']) === 'H314', 'a product that burns the skin does not also say it irritates it');
check($codesAfter(['H318', 'H319', 'H320']) === 'H318', 'nor eye damage next to eye irritation');
check($codesAfter(['H314', 'H318']) === 'H314 H318', 'skin and eye statements stay side by side');
check($codesAfter(['H315', 'H319']) === 'H315 H319', 'and the milder pair is left alone');
check($codesAfter(['H314', 'H315'], ['H315']) === 'H314 H315',
    'a class line that says "irritates" keeps its statement, even next to an H314 from somewhere else');
check($codesAfter(['H318', 'H319'], ['H319']) === 'H318 H319',
    'the same for the eyes: the line says "irritates", so its statement stays');

echo "\ni. A number reads as a percentage\n";
check(HazardLimits::number(5.0) === '5' && HazardLimits::number(0.1) === '0.1'
    && HazardLimits::number(12.5) === '12.5' && HazardLimits::number(0.0) === '0', 'no trailing zeros');

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
