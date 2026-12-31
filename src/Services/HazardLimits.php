<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * From which percentage the ingredients of a product give it a health hazard
 * (owner, 2026-12-29: "yes, build the fixes and the report").
 *
 * One object = one complete set of limits, never changed after it is made:
 *
 *   before()  the limits HazardEngine has had up to v1.13, in its own tables
 *             (HEALTH_CUTOFFS, SUMMATION_RULES, ...).
 *   osha()    29 CFR 1910.1200 Appendix A, FIELDS below, calculated the way
 *             Appendix A says:
 *             - each ingredient counts once per hazard, in its most severe
 *               category, whatever number of sources or old copies is on file;
 *             - skin corrosives and irritants, and eye ones, are added
 *               together, a corrosive below its limit counting 10 times toward
 *               irritation (Tables A.2.3 and A.3.3), and a skin corrosive
 *               counts for the eyes too;
 *             - acute toxicity comes from the whole formula (A.1.3.6), not
 *               from one ingredient.
 *
 * IN_USE says which one SDSs and labels are made with. It is before() until the
 * owner has read scripts/hazard-limits-report.php and says yes. Switching to
 * osha() changes SDSs: raise HazardEngine::ENGINE_VERSION with it, and republish
 * what the report lists (nothing else notices the change).
 */
final class HazardLimits
{
    /** The set in use: 'before' or 'osha'. */
    private const IN_USE = 'before';

    /** The rule of one ingredient. SUGGESTED: nobody chose yet, and its CAS or name says acid, base, ... */
    public const NORMAL    = 'normal';
    public const STRICT    = 'strict';
    public const SUGGESTED = 'suggested';

    /**
     * Every limit: key => osha (percent; null = calculated from the whole
     * formula, no limit for one ingredient), ref (where Appendix A says so)
     * and name (for the report).
     */
    public const FIELDS = [
        'skin_1'        => ['osha' => 5.0, 'ref' => 'Table A.2.3', 'name' => 'Corrosive ingredients (Category 1), total'],
        'skin_1_low'    => ['osha' => 1.0, 'ref' => 'Table A.2.3', 'name' => 'Corrosive ingredients (Category 1), total below the limit above'],
        'skin_2'        => ['osha' => 10.0, 'ref' => 'Table A.2.3', 'name' => 'Irritating ingredients (Category 2), total'],
        'skin_strict_1' => ['osha' => 1.0, 'ref' => 'Table A.2.4', 'name' => 'One corrosive ingredient marked Strict'],
        'skin_strict_2' => ['osha' => 3.0, 'ref' => 'Table A.2.4', 'name' => 'One irritating ingredient marked Strict'],
        'eye_1'         => ['osha' => 3.0, 'ref' => 'Table A.3.3', 'name' => 'Eye-damaging and skin-corrosive ingredients (Category 1), total'],
        'eye_1_low'     => ['osha' => 1.0, 'ref' => 'Table A.3.3', 'name' => 'The same ingredients, total below the limit above'],
        'eye_2'         => ['osha' => 10.0, 'ref' => 'Table A.3.3', 'name' => 'Eye-irritating ingredients (Category 2), total'],
        'eye_strict_1'  => ['osha' => 1.0, 'ref' => 'Table A.3.4', 'name' => 'One eye-damaging or skin-corrosive ingredient marked Strict'],
        'eye_strict_2'  => ['osha' => 3.0, 'ref' => 'Table A.3.4', 'name' => 'One eye-irritating ingredient marked Strict'],
        'skin_sens_1'   => ['osha' => 0.1, 'ref' => 'Table A.4.5', 'name' => 'Skin sensitizer, Category 1'],
        'skin_sens_1a'  => ['osha' => 0.1, 'ref' => 'Table A.4.5', 'name' => 'Skin sensitizer, Category 1A'],
        'skin_sens_1b'  => ['osha' => 1.0, 'ref' => 'Table A.4.5', 'name' => 'Skin sensitizer, Category 1B'],
        'resp_sens_1'   => ['osha' => 0.1, 'ref' => 'Table A.4.5', 'name' => 'Respiratory sensitizer, Category 1'],
        'resp_sens_1a'  => ['osha' => 0.1, 'ref' => 'Table A.4.5', 'name' => 'Respiratory sensitizer, Category 1A'],
        'resp_sens_1b'  => ['osha' => 1.0, 'ref' => 'Table A.4.5', 'name' => 'Respiratory sensitizer, Category 1B'],
        'carc_1'        => ['osha' => 0.1, 'ref' => 'Table A.6.1', 'name' => 'Carcinogen, Category 1'],
        'carc_2'        => ['osha' => 0.1, 'ref' => 'Table A.6.1', 'name' => 'Carcinogen, Category 2'],
        'muta_1'        => ['osha' => 0.1, 'ref' => 'Table A.5.1', 'name' => 'Mutagen, Category 1'],
        'muta_2'        => ['osha' => 1.0, 'ref' => 'Table A.5.1', 'name' => 'Mutagen, Category 2'],
        'repr_1'        => ['osha' => 0.1, 'ref' => 'Table A.7.1', 'name' => 'Reproductive toxicant, Category 1'],
        'repr_2'        => ['osha' => 0.1, 'ref' => 'Table A.7.1', 'name' => 'Reproductive toxicant, Category 2'],
        'lact'          => ['osha' => 0.1, 'ref' => 'Table A.7.1', 'name' => 'Effects on breast-fed children'],
        'stot_se_1'     => ['osha' => 1.0, 'ref' => 'Table A.8.2', 'name' => 'Organ damage, one exposure, Category 1'],
        'stot_se_2'     => ['osha' => 1.0, 'ref' => 'Table A.8.2', 'name' => 'Organ damage, one exposure, Category 2'],
        'stot_se_3'     => ['osha' => 20.0, 'ref' => 'A.8.3.4.5', 'name' => 'Irritated airways or drowsiness (Category 3), total of each'],
        'stot_re_1'     => ['osha' => 1.0, 'ref' => 'Table A.9.3', 'name' => 'Organ damage, repeated exposure, Category 1'],
        'stot_re_2'     => ['osha' => 1.0, 'ref' => 'Table A.9.3', 'name' => 'Organ damage, repeated exposure, Category 2'],
        'asp_1'         => ['osha' => 10.0, 'ref' => 'A.10.3.3.2', 'name' => 'Aspiration hazard (Category 1), total'],
        'acute_high'    => ['osha' => null, 'ref' => 'A.1.3.6', 'name' => 'One toxic ingredient, Category 1, 2 or 3'],
        'acute_4'       => ['osha' => null, 'ref' => 'A.1.3.6', 'name' => 'One harmful ingredient, Category 4'],
        'aquatic'       => ['osha' => 25.0, 'ref' => 'GHS 4.1.3.5.5', 'name' => 'Harmful to water life, weighted total (GHS rule, not an OSHA hazard)'],
        'other'         => ['osha' => 1.0, 'ref' => 'none', 'name' => 'Any other hazard of an ingredient (for example an oxidizer)'],
    ];

    /**
     * The owner's choice for single ingredients: CAS => NORMAL or STRICT. Wins
     * over the two lists below.
     *
     * @var array<string, string>
     */
    private const RULES = [];

    /**
     * Ingredients the adding rule is known not to work for (Appendix A.2.3.3.4
     * and A.3.3.3.4: acids and bases, inorganic salts, aldehydes, phenols,
     * surfactants): strong acids, strong bases and a few more, by CAS. Others
     * are recognised by name (SUGGEST_NAME). When in doubt: strict.
     */
    private const SUGGEST_CAS = [
        // strong or corrosive acids
        '7664-93-9', '7647-01-0', '7697-37-2', '7664-38-2', '7664-39-3', '10035-10-6', '7601-90-3', '7738-94-5', '75-75-2',
        '104-15-4', '6192-52-5', '5329-14-6', '76-05-1', '76-03-9', '79-11-8', '64-18-6', '64-19-7', '144-62-7', '7681-38-1',
        // strong or corrosive bases
        '1310-73-2', '1310-58-3', '1310-65-2', '1310-66-3', '1336-21-6', '7664-41-7', '1305-62-0', '1305-78-8', '75-59-2',
        '1344-09-8', '6834-92-0', '10213-79-3', '7601-54-9', '497-19-8', '1312-76-1', '7681-52-9',
        '141-43-5', '108-01-0', '100-37-8', '124-68-5', '121-44-8', '111-42-2', '107-15-3', '111-40-0', '112-24-3', '110-91-8',
        // phenols, aldehydes, quaternary ammonium compounds
        '108-95-2', '1319-77-3', '95-48-7', '108-39-4', '106-44-5', '50-00-0', '111-30-8', '107-22-2',
        '8001-54-5', '68424-85-1', '7173-51-5', '57-09-0', '112-02-7',
    ];

    /** Names that say so ("Acrylic acid", "Potassium hydroxide", "Triethylenetetramine", "... ammonium chloride"). */
    private const SUGGEST_NAME = '/\bacids?\b|hydroxide|ammonia\b|amines?\b|aminoethanol|amino-?2?-?(?:methyl|ethyl)|imidazol|\bphenols?\b|phenol\b|cresol|aldehyde|glyoxal|glutaral|formalin|hypochlorite|silicate|\bcarbonate|phosphate, tri|ammonium\b|quaternary|sulfate|sulfonate|sulfosuccinate|sulphate|sulphonate|ethoxylat|\blaureth|ether sulf|surfactant/i';

    /** Index names of esters ("2-Propenoic acid, 1,6-hexanediyl ester"): not an acid. */
    private const ESTER_NAME = '/\\b(?:propenoic|propanoic|acrylic|methacrylic|acetic|benzoic|butanoic|hexanedioic)\\s+acid,.*\\bester/i';

    /** @var self|null the set of using(); null = the one in use */
    private static ?self $override = null;

    /**
     * @param array<string, ?float> $limits key => percent, null = calculated; [] = before()
     * @param array<string, string> $rules  CAS => NORMAL | STRICT
     */
    private function __construct(
        private readonly bool $before,
        private readonly array $limits,
        private readonly array $rules,
    ) {
    }

    /** The limits up to v1.13: HazardEngine's own tables. */
    public static function before(): self
    {
        static $before = null;
        return $before ??= new self(true, [], []);
    }

    /** @param array<string, string>|null $rules CAS => NORMAL | STRICT instead of RULES (tests) */
    public static function osha(?array $rules = null): self
    {
        return new self(false, array_map(static fn (array $f): ?float => $f['osha'], self::FIELDS), $rules ?? self::RULES);
    }

    /** What HazardEngine classifies with. */
    public static function current(): self
    {
        return self::$override ?? (self::IN_USE === 'osha' ? self::osha() : self::before());
    }

    /** Run $fn with these limits (the report, tests). Nothing may be published inside it. */
    public static function using(self $limits, callable $fn): mixed
    {
        $was = self::$override;
        self::$override = $limits;
        try {
            return $fn();
        } finally {
            self::$override = $was;
        }
    }

    public function isBefore(): bool
    {
        return $this->before;
    }

    public function get(string $key): ?float
    {
        return $this->limits[$key] ?? null;
    }

    /** A percentage as short text: "5", "0.1", "12.5". */
    public static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        return $text === '' || $text === '-' ? '0' : $text;
    }

    /** The rule of an ingredient: the owner's choice, else what its CAS or name suggests. */
    public function rule(string $cas, string $name): string
    {
        return $this->rules[trim($cas)] ?? (self::looksStrict($cas, $name) ? self::SUGGESTED : self::NORMAL);
    }

    /** Whether the adding rule may not work for it (an acid, a base, ...). When in doubt: yes. */
    public static function looksStrict(string $cas, string $name): bool
    {
        return in_array(trim($cas), self::SUGGEST_CAS, true)
            || (preg_match(self::SUGGEST_NAME, $name) === 1 && preg_match(self::ESTER_NAME, $name) !== 1);
    }

    /**
     * The limit for one ingredient by itself, INF when the class is only ever
     * calculated from the whole formula. A category that is not known gives
     * the class's lowest limit, as before. SUGGESTED only keeps the corrosive
     * limit as strict as it was; the irritant one needs the owner's choice.
     *
     * @param string $category canonical ('Cat 1', 'Cat 1B', 'Cat 2A', 'Lactation') or ''
     */
    public function cutoff(string $canonical, ?string $category, string $rule = self::NORMAL): float
    {
        $l      = $this->limits;
        $number = preg_match('/^Cat (\d)([A-D]?)$/', (string) $category, $m) === 1 ? (int) $m[1] : 0;
        $letter = $m[2] ?? '';
        switch ($canonical) {
            case GHSHazardClass::SKIN_CORROSION_IRRITATION:
            case GHSHazardClass::EYE_DAMAGE_IRRITATION:
                $k = $canonical === GHSHazardClass::EYE_DAMAGE_IRRITATION ? 'eye' : 'skin';
                return match (true) {
                    $number === 1 => $rule === self::NORMAL ? $l["{$k}_1"] : min($l["{$k}_strict_1"], $l["{$k}_1"]),
                    $number >= 2  => $rule === self::STRICT ? min($l["{$k}_strict_2"], $l["{$k}_2"]) : $l["{$k}_2"],
                    default       => min($l["{$k}_1_low"], $l["{$k}_strict_1"]),
                };
            case GHSHazardClass::SKIN_SENSITIZATION:
            case GHSHazardClass::RESPIRATORY_SENSITIZATION:
                $k = $canonical === GHSHazardClass::SKIN_SENSITIZATION ? 'skin_sens_1' : 'resp_sens_1';
                return match ($number === 1 ? $letter : '?') {
                    ''      => $l[$k],
                    'A'     => $l["{$k}a"],
                    'B'     => $l["{$k}b"],
                    default => min($l[$k], $l["{$k}a"], $l["{$k}b"]),
                };
            case GHSHazardClass::CARCINOGENICITY:
                return $number === 2 ? $l['carc_2'] : $l['carc_1'];
            case GHSHazardClass::GERM_CELL_MUTAGENICITY:
                return $number === 2 ? $l['muta_2'] : $l['muta_1'];
            case GHSHazardClass::REPRODUCTIVE_TOXICITY:
                return match (true) {
                    $category === 'Lactation' => $l['lact'],
                    $number === 1             => $l['repr_1'],
                    $number === 2             => $l['repr_2'],
                    default                   => min($l['repr_1'], $l['repr_2'], $l['lact']),
                };
            case GHSHazardClass::STOT_SINGLE:
                return $number >= 1 && $number <= 3 ? $l["stot_se_{$number}"] : min($l['stot_se_1'], $l['stot_se_2'], $l['stot_se_3']);
            case GHSHazardClass::STOT_REPEATED:
                return $number === 2 ? $l['stot_re_2'] : $l['stot_re_1'];
            case GHSHazardClass::ASPIRATION_HAZARD:
                return $l['asp_1'];
            case GHSHazardClass::ACUTE_TOXICITY_ORAL:
            case GHSHazardClass::ACUTE_TOXICITY_DERMAL:
            case GHSHazardClass::ACUTE_TOXICITY_INHALATION:
                return match (true) {
                    $number >= 1 && $number <= 3 => $l['acute_high'] ?? INF,
                    $number >= 4                 => $l['acute_4'] ?? INF,   // Category 5 is dropped at the end anyway
                    default                      => 0.1,                     // not known, so it cannot be calculated: as before
                };
            default:
                return $l['other'];
        }
    }
}
