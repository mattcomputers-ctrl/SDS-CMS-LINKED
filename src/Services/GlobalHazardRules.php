<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * Global hazard rules (owner, 2026-12-22; migration 078): the DB-free core.
 *
 * Owner: "Give me a way to set up global hazards - add this H code (and
 * associated P codes) if none of these H codes are listed. Allow for multiple
 * lines of global logic like this. Then allow for an exemption list for each
 * global H code rule." and "Also allow for the ability to only apply a Hazard
 * rule to certain things. So 'Only apply to items with a description
 * containing Ink'."
 *
 * A rule adds one GHS classification (a GHSHazardData::HAZARD_CLASSIFICATIONS
 * key from ALLOWED_CLASSIFICATIONS: it brings its H code, P codes,
 * pictograms and signal word) to every FINISHED GOOD it reaches. Per finished
 * good and per rule, in order (evaluate()):
 *   1. a product whose hazard override is in Replace mode is skipped;
 *   2. an "Only apply to" filter (rows of conditions; empty = every finished
 *      good) narrows it, then the exemptions are subtracted;
 *   3. a product that already has the rule's own code, any code of the
 *      rule's "unless" list, or a code of the same kind that is as severe or
 *      more severe (SEVERITY_LADDERS) is skipped ("already has");
 *   4. UPGRADE (owner decision D4, 2026-12-22): a product with a LESS severe
 *      code of the same kind (eye: H314 > H318 > H319 > H320; skin: H314 >
 *      H315 > H316) loses that classification (its class entry or entries
 *      and its H code, wherever it came from: ingredients, CAS
 *      determinations, an additive hazard override) and gets the rule's own;
 *   5. otherwise the rule's class is added.
 * Later rules see the codes earlier rules added and removed.
 *
 * Conditions: field 'code' (the product code as listed, or the code the
 * sheet prints, without its pack size) or 'description'; operators
 * contains / starts with / ends with / equals; case-insensitive (multibyte),
 * whitespace folded. Conditions in one row are ANDed, rows are ORed.
 *
 * The added class is a MIXTURE-level entry (cas 'MIXTURE', no contributors,
 * source SOURCE): it is never attributed to an ingredient, so Section 3 never
 * lists or gains anything because of a rule (the combustible-dust precedent).
 * A removed class keeps counting for Section 3 (REMOVED_CLASSES_KEY), so an
 * ingredient row keeps its own H codes.
 *
 * Everything here is pure and static; GlobalHazardRuleStore reads the rules,
 * SDSGenerator::applyGlobalHazardRulesStep() runs them for every finished
 * good it generates (generate() and computeBase(), after combustible dust).
 */
final class GlobalHazardRules
{
    /** hazard_classes[*]['source'] of a class a rule added. */
    public const SOURCE = 'global_rule';

    /** Hazard-result key: class entries a rule removed (Section 3 attribution only; never printed). */
    public const REMOVED_CLASSES_KEY = 'global_rule_removed_classes';

    /** Trace step name (src/Views/sds/trace.php renders steps generically). */
    public const TRACE_STEP = 'global_hazard_rules';

    public const FIELDS = ['code' => 'Product code', 'description' => 'Product description'];
    public const OPS    = ['contains' => 'contains', 'starts_with' => 'starts with', 'ends_with' => 'ends with', 'equals' => 'equals'];

    public const MAX_ROWS       = 50;
    public const MAX_CONDITIONS = 10;
    public const MAX_VALUE      = 100;
    public const MAX_NAME       = 150;
    public const MAX_NOTES      = 5000;

    /** An H code as rules store and compare it (upper case; sub-codes such as H350I, H360FD allowed). */
    public const CODE_PATTERN = '/^H\d{3}[A-Z]{0,3}$/';

    /** Evaluation results per rule. */
    public const RESULT_APPLIED  = 'applied';
    public const RESULT_OUTSIDE  = 'outside_scope';
    public const RESULT_EXEMPT   = 'exempt';
    public const RESULT_HAS_CODE = 'has_code';
    public const RESULT_REPLACE  = 'replace_override';
    public const RESULT_PENDING  = 'pending_codes';
    public const RESULT_INVALID  = 'invalid';

    /**
     * Classifications a rule may add (owner decision D1). Health classes whose
     * SDS text is driven by the H code alone: no transport class, no
     * ingredient listing, no flash point, no ATE, no target organs.
     */
    public const ALLOWED_CLASSIFICATIONS = [
        'Skin Irritation - Category 2',
        'Serious Eye Damage - Category 1', 'Eye Irritation - Category 2A', 'Eye Irritation - Category 2B',
        'Skin Sensitization - Category 1', 'Skin Sensitization - Category 1A', 'Skin Sensitization - Category 1B',
        'Respiratory Sensitization - Category 1', 'Respiratory Sensitization - Category 1A', 'Respiratory Sensitization - Category 1B',
        'STOT Single Exposure - Category 3 (RI)', 'STOT Single Exposure - Category 3 (Narcotic)',
    ];

    /**
     * Severity ladders per canonical class (GHSHazardClass constants), most
     * severe first (owner decision D4 = upgrade, 2026-12-22). For a rule whose
     * own code is on a ladder, the codes up to and including its own block it
     * ("already has"; H314, Skin Corr. 1, already implies serious eye damage),
     * the codes below it are replaced by it. Kinds without a ladder
     * (sensitisation H317 / H334, STOT SE 3 H335 / H336) are blocked by their
     * own code only: H335 and H336 are independent Category 3 effects.
     */
    public const SEVERITY_LADDERS = [
        GHSHazardClass::EYE_DAMAGE_IRRITATION     => ['H314', 'H318', 'H319', 'H320'],
        GHSHazardClass::SKIN_CORROSION_IRRITATION => ['H314', 'H315', 'H316'],
    ];

    /**
     * Text-override fields (text_overrides section => field_key) whose
     * automatic text follows the H codes a rule adds or removes. A product
     * that gets a rule and has a stored override on one of them is flagged
     * ("check it") in the preview and on the finished-good panel: the
     * override wins over the new text.
     */
    public const DRIVEN_OVERRIDE_FIELDS = [
        4  => ['symptoms', 'inhalation', 'skin', 'eyes'],
        7  => ['handling', 'storage'],
        8  => ['respiratory', 'hand_protection', 'eye_protection', 'skin_protection', 'engineering'],
        11 => ['acute_toxicity', 'chronic_effects'],
    ];

    /**
     * What else changes on the SDS and the labels for each allowed
     * classification, besides the Section 2 class line, H code, P statements,
     * pictogram and signal word it brings (outputSummary() adds those from
     * GHSHazardData). Shown under the classification picker. For a product
     * that was not classified before, OUTPUT_NOTE_UNCLASSIFIED applies too.
     */
    public const OUTPUT_NOTES = [
        'Skin Irritation - Category 2' =>
            'Section 2 hand-protection line; Section 4 skin first aid and the symptoms line; Section 8 chemical-resistant gloves; '
            . 'Section 11 symptoms line and the repeated skin contact sentence. A product with H316 has it replaced by H315.',
        'Serious Eye Damage - Category 1' =>
            'Section 2 eye-protection line (GHS07 is no longer shown next to GHS05); Section 4 eye first aid (serious eye damage text '
            . 'and the contact lens sentence) and the symptoms line; Section 8 goggles and face shield and the corrosive engineering '
            . 'sentence; Section 11 symptoms line and the repeated eye contact sentence. A product with H319 or H320 has it replaced by '
            . 'H318 (its P statements that no other hazard needs are removed).',
        'Eye Irritation - Category 2A' =>
            'Section 2 eye-protection line; Section 4 contact lens sentence and the symptoms line; Section 8 goggles (on UV '
            . 'products the UV eyewear sentence: wraparound safety glasses as the minimum); Section 11 '
            . 'symptoms line and the repeated eye contact sentence. A product with H320 has it replaced by H319.',
        'Eye Irritation - Category 2B' =>
            'Section 2 eye-protection line; Section 4 symptoms line (the eye first aid text is unchanged); Section 8 safety glasses; '
            . 'Section 11 symptoms line. Labels keep "No GHS pictograms required." when nothing else gives a pictogram.',
        'Skin Sensitization - Category 1' =>
            'Section 2 hand-protection line; Section 4 skin first aid and the symptoms line; Section 7 the sensitizer handling '
            . 'sentence; Section 8 sensitizer gloves (and the UV glove sentence on UV products); Section 11 symptoms line and the '
            . 'sensitisation sentence.',
        'Skin Sensitization - Category 1A' =>
            'Section 2 hand-protection line; Section 4 skin first aid and the symptoms line; Section 7 the sensitizer handling '
            . 'sentence; Section 8 sensitizer gloves (and the UV glove sentence on UV products); Section 11 symptoms line and the '
            . 'sensitisation sentence.',
        'Skin Sensitization - Category 1B' =>
            'Section 2 hand-protection line; Section 4 skin first aid and the symptoms line; Section 7 the sensitizer handling '
            . 'sentence; Section 8 sensitizer gloves (and the UV glove sentence on UV products); Section 11 symptoms line and the '
            . 'sensitisation sentence.',
        'Respiratory Sensitization - Category 1' =>
            'Section 2 respiratory-protection line; Section 4 inhalation first aid and the symptoms line; Section 7 the sensitizer '
            . 'handling sentence; Section 8 respirator for sensitizers; Section 11 inhalation route, symptoms line and the '
            . 'sensitisation sentence.',
        'Respiratory Sensitization - Category 1A' =>
            'Section 2 respiratory-protection line; Section 4 inhalation first aid and the symptoms line; Section 7 the sensitizer '
            . 'handling sentence; Section 8 respirator for sensitizers; Section 11 inhalation route, symptoms line and the '
            . 'sensitisation sentence.',
        'Respiratory Sensitization - Category 1B' =>
            'Section 2 respiratory-protection line; Section 4 inhalation first aid and the symptoms line; Section 7 the sensitizer '
            . 'handling sentence; Section 8 respirator for sensitizers; Section 11 inhalation route, symptoms line and the '
            . 'sensitisation sentence.',
        'STOT Single Exposure - Category 3 (RI)' =>
            'Section 2 respiratory-protection line; Section 4 inhalation first aid and the symptoms line; Section 7 storage adds '
            . '"Store locked up" (P405); Section 8 cartridge respirator; Section 11 inhalation route and symptoms line.',
        'STOT Single Exposure - Category 3 (Narcotic)' =>
            'Section 2 respiratory-protection line; Section 4 inhalation first aid and the symptoms line; Section 7 storage adds '
            . '"Store locked up" (P405); Section 8 cartridge respirator; Section 11 inhalation route and symptoms line.',
    ];

    /** For a product that was not classified before (OUTPUT_NOTES). */
    public const OUTPUT_NOTE_UNCLASSIFIED =
        'A product that was not classified before also loses the "Not classified" sentence, Section 3 prints the classified '
        . 'note when it lists no ingredient, Section 8 prints general protection for the other PPE fields and Section 15 gives '
        . 'the hazardous OSHA status. Section 3 never lists an ingredient because of a rule.';

    /** describeChange() text for a version whose languages carry different rule outcomes. */
    public const MIXED_CHANGE_TEXT = 'its languages carry different rule results';

    /* ==================================================================
     *  Matching
     * ================================================================*/

    /** Lower case (multibyte), trimmed, runs of white space folded to one space. */
    public static function normalizeText(string $s): string
    {
        $t = trim($s);
        $folded = preg_replace('/\s+/u', ' ', $t);
        if (!is_string($folded)) {   // invalid UTF-8: keep the trimmed text
            $folded = $t;
        }
        return mb_strtolower($folded, 'UTF-8');
    }

    /**
     * The finished good a rule is matched against: its code as listed
     * (finished_goods.product_code), the code its sheet prints
     * (SDSGenerator::printedProductCode(): without the pack size) and its
     * description.
     *
     * @return array{code:string, printed_code:string, description:string}
     */
    public static function subject(string $code, string $printedCode, string $description): array
    {
        return ['code' => $code, 'printed_code' => $printedCode, 'description' => $description];
    }

    /** One condition: a code condition holds for the listed code or the printed code. An empty value never matches. */
    public static function conditionMatches(array $c, array $subject): bool
    {
        $value = self::normalizeText(is_scalar($c['value'] ?? null) ? (string) $c['value'] : '');
        if ($value === '') {
            return false;
        }
        $field = (string) ($c['field'] ?? '');
        if ($field === 'code') {
            $candidates = array_values(array_unique([
                self::normalizeText((string) ($subject['code'] ?? '')),
                self::normalizeText((string) ($subject['printed_code'] ?? '')),
            ]));
        } elseif ($field === 'description') {
            $candidates = [self::normalizeText((string) ($subject['description'] ?? ''))];
        } else {
            return false;
        }
        $op = (string) ($c['op'] ?? '');
        foreach ($candidates as $cand) {
            $hit = match ($op) {
                'contains'    => str_contains($cand, $value),
                'starts_with' => str_starts_with($cand, $value),
                'ends_with'   => str_ends_with($cand, $value),
                'equals'      => $cand === $value,
                default       => false,
            };
            if ($hit) {
                return true;
            }
        }
        return false;
    }

    /** Every condition of the row holds (AND). An empty row never matches. */
    public static function rowMatches(array $row, array $subject): bool
    {
        if ($row === []) {
            return false;
        }
        foreach ($row as $c) {
            if (!is_array($c) || !self::conditionMatches($c, $subject)) {
                return false;
            }
        }
        return true;
    }

    /** 1-based index of the first matching row (rows are ORed), or null. */
    public static function firstMatchingRow(array $rows, array $subject): ?int
    {
        foreach (array_values($rows) as $i => $row) {
            if (is_array($row) && self::rowMatches($row, $subject)) {
                return $i + 1;
            }
        }
        return null;
    }

    /* ==================================================================
     *  Codes
     * ================================================================*/

    /**
     * H codes as a sorted unique list: strings only, trimmed, upper case,
     * combined codes ("H315+H320") split into their parts; only items that
     * read as an H code (CODE_PATTERN) are kept.
     *
     * @return string[]
     */
    public static function splitCodes(iterable $codes): array
    {
        $out = [];
        foreach ($codes as $c) {
            if (!is_string($c)) {
                continue;
            }
            foreach (explode('+', strtoupper(trim($c))) as $part) {
                $part = trim($part);
                if ($part !== '' && preg_match(self::CODE_PATTERN, $part) === 1) {
                    $out[$part] = true;
                }
            }
        }
        $list = array_map('strval', array_keys($out));
        sort($list, SORT_STRING);
        return $list;
    }

    /**
     * The H codes a hazard result carries before any rule: its H statements
     * and every class's h_codes (an additive override can add a class without
     * typing its H code; the engine stamps class h_codes).
     *
     * @return string[]
     */
    public static function preCodesFromHazardResult(array $hr): array
    {
        $codes = [];
        foreach ((array) ($hr['h_statements'] ?? []) as $s) {
            if (is_array($s)) {
                $codes[] = (string) ($s['code'] ?? '');
            }
        }
        foreach ((array) ($hr['hazard_classes'] ?? []) as $hc) {
            if (is_array($hc)) {
                foreach ((array) ($hc['h_codes'] ?? []) as $c) {
                    $codes[] = is_scalar($c) ? (string) $c : '';
                }
            }
        }
        return self::splitCodes($codes);
    }

    /**
     * The same, read from a stored Section 2 payload. Null when a class came
     * from a rule: such a sheet cannot be trusted to show the codes before
     * the rules (its snapshot meta carries them).
     *
     * @return string[]|null
     */
    public static function preCodesFromSection2(array $s2): ?array
    {
        foreach ((array) ($s2['hazard_classes'] ?? []) as $hc) {
            if (is_array($hc) && (string) ($hc['source'] ?? '') === self::SOURCE) {
                return null;
            }
        }
        return self::preCodesFromHazardResult($s2);
    }

    /** True when $code is $want or $want followed by letters only (H350 matches H350I; H350I matches only itself). */
    public static function codeMatches(string $code, string $want): bool
    {
        $code = strtoupper(trim($code));
        $want = strtoupper(trim($want));
        if ($code === '' || $want === '') {
            return false;
        }
        return $code === $want || preg_match('/^' . preg_quote($want, '/') . '[A-Z]+$/', $code) === 1;
    }

    /** The code of $set that matches $want (codeMatches(); an exact match first), or null. */
    public static function hasCode(array $set, string $want): ?string
    {
        $want = strtoupper(trim($want));
        foreach ($set as $c) {
            if (strtoupper((string) $c) === $want) {
                return strtoupper((string) $c);
            }
        }
        foreach ($set as $c) {
            if (self::codeMatches((string) $c, $want)) {
                return strtoupper((string) $c);
            }
        }
        return null;
    }

    /** The H codes the classification brings (upper case), [] for an unknown key. @return string[] */
    public static function ownCodes(string $key): array
    {
        $entry = GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
        return $entry === null ? [] : array_values(array_map(static fn ($c): string => strtoupper((string) $c), (array) $entry['h_codes']));
    }

    /** Canonical class (GHSHazardClass) of a classification key, or null. */
    public static function canonicalOf(string $key): ?string
    {
        $entry = GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
        return $entry === null ? null : HazardClassAliases::normalize((string) $entry['class']);
    }

    /**
     * [ladder, position of the key's own code] when the key's class has a
     * severity ladder that holds its code, else null.
     *
     * @return array{0:string[],1:int}|null
     */
    private static function ladderPosition(string $key): ?array
    {
        static $memo = [];
        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }
        $canon = self::canonicalOf($key);
        $ladder = $canon !== null ? (self::SEVERITY_LADDERS[$canon] ?? null) : null;
        if ($ladder === null) {
            return $memo[$key] = null;
        }
        foreach (self::ownCodes($key) as $own) {
            $pos = array_search($own, $ladder, true);
            if ($pos !== false) {
                return $memo[$key] = [$ladder, (int) $pos];
            }
        }
        return $memo[$key] = null;
    }

    /**
     * Codes that always block a rule (not stored; shown as fixed chips): its
     * own codes and, on a ladder, every code as severe or more severe.
     * Eye 2B: H314 H318 H319 H320; Eye 2A: H314 H318 H319; Skin Irrit. 2:
     * H314 H315; STOT SE 3 (RI): H335 only.
     *
     * @return string[] sorted
     */
    public static function builtInBlockingCodes(string $key): array
    {
        $codes = self::ownCodes($key);
        $lp = self::ladderPosition($key);
        if ($lp !== null) {
            $codes = array_merge($codes, array_slice($lp[0], 0, $lp[1] + 1));
        }
        $codes = array_values(array_unique($codes));
        sort($codes, SORT_STRING);
        return $codes;
    }

    /**
     * Less severe codes of the same kind a rule replaces (D4 upgrade), most
     * severe first. Eye Dam. 1: H319 H320; Eye 2A: H320; Eye 2B: none;
     * Skin Irrit. 2: H316; every other allowed key: none.
     *
     * @return string[]
     */
    public static function upgradableCodes(string $key): array
    {
        $lp = self::ladderPosition($key);
        return $lp === null ? [] : array_values(array_slice($lp[0], $lp[1] + 1));
    }

    /* ==================================================================
     *  Evaluation
     * ================================================================*/

    /**
     * Decide every rule for one finished good.
     *
     * $preCodes: the product's H codes before any rule (null = unknown: a
     * preview of a product never published; code-dependent decisions are
     * then 'pending_codes'). $overrideMode: SDSGenerator::effectiveOverrideMode()
     * ('replace' skips every rule; anything else counts as none). $rules:
     * normalised rules (ruleFromRow() shape), in evaluation order.
     *
     * Per rule: 'result' (RESULT_*), 'row' (exempt: 1-based exemption row),
     * 'code' / 'via' / 'from_rule' (has_code: the product code that matched,
     * 'own' | 'unless' | 'same_kind', the earlier rule that added it),
     * 'removes' (applied: the codes it replaced, D4) and 'superseded_by'
     * (applied: a later rule that replaced this rule's code).
     * 'added': keys of applied rules whose class survives, in rule order;
     * 'removed': codes of $preCodes the rules replaced, sorted. Together they
     * are the printed outcome (signature()).
     */
    public static function evaluate(array $subject, ?array $preCodes, string $overrideMode, array $rules, bool $isFinishedGood = true): array
    {
        $pre = $preCodes === null ? null : self::splitCodes($preCodes);
        $out = [
            'skipped'     => null,
            'pre_codes'   => $pre,
            'final_codes' => $pre,
            'rules'       => [],
            'added'       => [],
            'removed'     => [],
        ];
        if (!$isFinishedGood) {
            $out['skipped'] = 'not_finished_good';
            return $out;
        }
        $set     = $pre === null ? null : array_fill_keys($pre, true);
        $addedBy = [];      // code => index in $out['rules'] of the rule that added it
        $removedPre = [];   // codes of $pre a rule replaced
        foreach (array_values($rules) as $r) {
            $key = (string) ($r['classification_key'] ?? '');
            $res = [
                'id'            => (int) ($r['id'] ?? 0),
                'revision'      => (int) ($r['revision'] ?? 1),
                'name'          => (string) ($r['name'] ?? ''),
                'key'           => $key,
                'result'        => '',
                'row'           => null,
                'code'          => null,
                'via'           => null,
                'from_rule'     => null,
                'removes'       => [],
                'superseded_by' => null,
            ];
            $idx = count($out['rules']);
            if (self::ruleProblem($r) !== null) {
                $res['result'] = self::RESULT_INVALID;
            } elseif ($overrideMode === 'replace') {
                $res['result'] = self::RESULT_REPLACE;
            } elseif (($r['only_apply'] ?? []) !== [] && self::firstMatchingRow((array) $r['only_apply'], $subject) === null) {
                $res['result'] = self::RESULT_OUTSIDE;
            } elseif (($n = self::firstMatchingRow((array) ($r['exemptions'] ?? []), $subject)) !== null) {
                $res['result'] = self::RESULT_EXEMPT;
                $res['row'] = $n;
            } elseif ($set === null) {
                $res['result'] = self::RESULT_PENDING;
            } else {
                $codes = array_map('strval', array_keys($set));
                sort($codes, SORT_STRING);
                $own = self::ownCodes($key);
                $blocked = null;
                foreach ($own as $c) {
                    if ($blocked === null && ($m = self::hasCode($codes, $c)) !== null) {
                        $blocked = [$m, 'own'];
                    }
                }
                foreach ((array) ($r['unless_codes'] ?? []) as $u) {
                    if ($blocked === null && is_string($u) && ($m = self::hasCode($codes, $u)) !== null) {
                        $blocked = [$m, 'unless'];
                    }
                }
                foreach (self::builtInBlockingCodes($key) as $c) {
                    if ($blocked === null && !in_array($c, $own, true) && ($m = self::hasCode($codes, $c)) !== null) {
                        $blocked = [$m, 'same_kind'];
                    }
                }
                if ($blocked !== null) {
                    $res['result']    = self::RESULT_HAS_CODE;
                    $res['code']      = $blocked[0];
                    $res['via']       = $blocked[1];
                    $from             = $addedBy[$blocked[0]] ?? null;
                    $res['from_rule'] = $from === null ? null : $out['rules'][$from]['id'];
                } else {
                    $res['result'] = self::RESULT_APPLIED;
                    $removes = [];
                    foreach (self::upgradableCodes($key) as $low) {
                        foreach ($codes as $c) {
                            if (self::codeMatches($c, $low)) {
                                $removes[$c] = true;
                            }
                        }
                    }
                    $removes = array_map('strval', array_keys($removes));
                    sort($removes, SORT_STRING);
                    $res['removes'] = $removes;
                    foreach ($removes as $c) {
                        unset($set[$c]);
                        if (isset($addedBy[$c])) {
                            $out['rules'][$addedBy[$c]]['superseded_by'] = $res['id'];
                            unset($addedBy[$c]);
                        } else {
                            $removedPre[$c] = true;
                        }
                    }
                    foreach ($own as $c) {
                        $set[$c] = true;
                        $addedBy[$c] = $idx;
                    }
                }
            }
            $out['rules'][] = $res;
        }
        foreach ($out['rules'] as $res) {
            if ($res['result'] === self::RESULT_APPLIED && $res['superseded_by'] === null) {
                $out['added'][] = $res['key'];
            }
        }
        $removed = array_map('strval', array_keys($removedPre));
        sort($removed, SORT_STRING);
        $out['removed'] = $removed;
        if ($overrideMode === 'replace' && $rules !== []) {
            $out['skipped'] = 'replace';
        }
        if ($set !== null) {
            $final = array_map('strval', array_keys($set));
            sort($final, SORT_STRING);
            $out['final_codes'] = $final;
        }
        return $out;
    }

    /* ==================================================================
     *  Signature and texts
     * ================================================================*/

    /**
     * The printed outcome of an evaluation: '' when no rule changes the sheet,
     * else 'add=<keys>' plus ';drop=<codes>' when an upgrade replaced codes
     * the product had (keys and codes sorted, comma separated). Keys contain
     * no ',', ';' or '='.
     */
    public static function signature(array $eval): string
    {
        $add  = self::sortUnique((array) ($eval['added'] ?? []));
        $drop = self::sortUnique((array) ($eval['removed'] ?? []));
        if ($add === [] && $drop === []) {
            return '';
        }
        $sig = 'add=' . implode(',', $add);
        if ($drop !== []) {
            $sig .= ';drop=' . implode(',', $drop);
        }
        return $sig;
    }

    /** @return array{add:string[], drop:string[]} */
    public static function parseSignature(string $s): array
    {
        $out = ['add' => [], 'drop' => []];
        foreach (explode(';', trim($s)) as $part) {
            $kv = explode('=', $part, 2);
            if (count($kv) !== 2 || !isset($out[$kv[0]])) {
                continue;
            }
            $out[$kv[0]] = self::sortUnique(array_filter(array_map('trim', explode(',', $kv[1])), static fn (string $x): bool => $x !== ''));
        }
        return $out;
    }

    /**
     * What changes between the outcome a sheet was published with and the one
     * the rules give now, e.g. "adds Eye Irritation - Category 2A (H319);
     * removes H320", "removes Eye Irritation - Category 2B (H320)", "restores
     * H320". '' when they are the same.
     */
    public static function describeChange(string $published, string $current): string
    {
        $p = self::parseSignature($published);
        $c = self::parseSignature($current);
        $parts = [];
        foreach (array_diff($c['add'], $p['add']) as $key) {
            $parts[] = 'adds ' . self::keyWithCodes($key);
        }
        foreach (array_diff($p['add'], $c['add']) as $key) {
            $parts[] = 'removes ' . self::keyWithCodes($key);
        }
        $newDrops = array_values(array_diff($c['drop'], $p['drop']));
        if ($newDrops !== []) {
            $parts[] = 'removes ' . implode(', ', $newDrops);
        }
        $restored = array_values(array_diff($p['drop'], $c['drop']));
        if ($restored !== []) {
            $parts[] = 'restores ' . implode(', ', $restored);
        }
        return implode('; ', $parts);
    }

    /** "Eye Irritation - Category 2B (H320)"; a key no longer in GHSHazardData prints alone. */
    public static function keyWithCodes(string $key): string
    {
        $codes = self::ownCodes($key);
        return $codes === [] ? $key : $key . ' (' . implode(', ', $codes) . ')';
    }

    /** "removes H320, adds H319" for an applied upgrade (D4), '' when nothing was replaced. */
    public static function upgradeText(array $ruleResult): string
    {
        $removes = (array) ($ruleResult['removes'] ?? []);
        if ($removes === []) {
            return '';
        }
        return 'removes ' . implode(', ', $removes) . ', adds ' . implode(', ', self::ownCodes((string) ($ruleResult['key'] ?? '')));
    }

    /** One condition in plain English: code starts with "UV". */
    public static function describeCondition(array $c): string
    {
        $field = (string) ($c['field'] ?? '');
        $fieldText = match ($field) {
            'code'        => 'code',
            'description' => 'description',
            default       => $field,
        };
        $op = self::OPS[(string) ($c['op'] ?? '')] ?? (string) ($c['op'] ?? '');
        return $fieldText . ' ' . $op . ' "' . (string) ($c['value'] ?? '') . '"';
    }

    /** One row: its conditions joined with "and". */
    public static function describeRow(array $row): string
    {
        return implode(' and ', array_map(static fn ($c): string => is_array($c) ? self::describeCondition($c) : '', $row));
    }

    /**
     * Rows in plain English: (code starts with "UV") or (description contains
     * "varnish" and code ends with "X"); $empty for no rows ("every finished
     * good" for Only apply to, "none" for exemptions).
     */
    public static function describeRows(array $rows, string $empty = 'none'): string
    {
        $rows = array_values(array_filter($rows, static fn ($r): bool => is_array($r) && $r !== []));
        if ($rows === []) {
            return $empty;
        }
        if (count($rows) === 1) {
            return self::describeRow($rows[0]);
        }
        return implode(' or ', array_map(static fn (array $r): string => '(' . self::describeRow($r) . ')', $rows));
    }

    /**
     * The reason line for one rule result (preview, finished-good panel,
     * trace). $rulesById: normalised rules by id (exemption rows, rule names).
     */
    public static function describeResult(array $r, array $rulesById = []): string
    {
        $name = static function (?int $id) use ($rulesById): string {
            if ($id === null) {
                return '';
            }
            $n = (string) ($rulesById[$id]['name'] ?? '');
            return $n !== '' ? "'" . $n . "'" : '#' . $id;
        };
        switch ((string) ($r['result'] ?? '')) {
            case self::RESULT_APPLIED:
                $text = ($r['removes'] ?? []) !== []
                    ? 'Applied: replaced ' . implode(', ', (array) $r['removes']) . ' with ' . implode(', ', self::ownCodes((string) ($r['key'] ?? '')))
                    : 'Applied';
                if (($r['superseded_by'] ?? null) !== null) {
                    $text .= ' (then replaced by rule ' . $name((int) $r['superseded_by']) . ')';
                }
                return $text;
            case self::RESULT_OUTSIDE:
                return "Outside 'Only apply to'";
            case self::RESULT_EXEMPT:
                $rowNo = (int) ($r['row'] ?? 0);
                $row = $rulesById[(int) ($r['id'] ?? 0)]['exemptions'][$rowNo - 1] ?? null;
                return 'Exempt: row ' . $rowNo . (is_array($row) && $row !== [] ? ' (' . self::describeRow($row) . ')' : '');
            case self::RESULT_HAS_CODE:
                $code = (string) ($r['code'] ?? '');
                if (($r['from_rule'] ?? null) !== null) {
                    return 'Already has ' . $code . ' (added by rule ' . $name((int) $r['from_rule']) . ')';
                }
                return 'Already has ' . $code . match ((string) ($r['via'] ?? '')) {
                    'own'       => " (the rule's own code)",
                    'unless'    => ' (listed)',
                    'same_kind' => ' (built in: already classified for this kind of hazard)',
                    default     => '',
                };
            case self::RESULT_REPLACE:
                return 'Skipped: hazard override in Replace mode';
            case self::RESULT_PENDING:
                return 'Decided when first published';
            case self::RESULT_INVALID:
                $rule = $rulesById[(int) ($r['id'] ?? 0)] ?? null;
                return 'Rule ignored: ' . ((is_array($rule) && !empty($rule['corrupt'])) ? 'its conditions could not be read' : 'classification no longer available');
        }
        return (string) ($r['result'] ?? '');
    }

    /**
     * The compact, language-free record of an evaluation stored with the
     * sheet (snapshot meta.global_hazard_rules) and the base
     * ('globalHazardRules'): the codes before any rule, the outcome signature
     * and one line per rule.
     *
     * @return array{pre_codes:?array, signature:string, rules:list<array>}
     */
    public static function metaRecord(array $eval): array
    {
        $rules = [];
        foreach ((array) ($eval['rules'] ?? []) as $r) {
            $line = ['id' => (int) $r['id'], 'rev' => (int) $r['revision'], 'result' => (string) $r['result']];
            if (($r['row'] ?? null) !== null) {
                $line['row'] = (int) $r['row'];
            }
            if (($r['code'] ?? null) !== null) {
                $line['code'] = (string) $r['code'];
            }
            if (($r['removes'] ?? []) !== []) {
                $line['removes'] = array_values((array) $r['removes']);
            }
            if (($r['superseded_by'] ?? null) !== null) {
                $line['superseded_by'] = (int) $r['superseded_by'];
            }
            $rules[] = $line;
        }
        return [
            'pre_codes' => $eval['pre_codes'] ?? null,
            'signature' => self::signature($eval),
            'rules'     => $rules,
        ];
    }

    /* ==================================================================
     *  Validation and stored rows
     * ================================================================*/

    /**
     * Validate a posted rule. Conditions come as JSON strings (or arrays);
     * the unless codes as an array or a comma / space separated string.
     * $existingNames: the names of the OTHER rules. $nextSortOrder: the order
     * a rule gets when none is entered (the store passes max + 10).
     *
     * @return array{rule:array, errors:string[], warnings:string[]}
     */
    public static function validateRule(array $input, array $existingNames = [], int $nextSortOrder = 10): array
    {
        $errors   = [];
        $warnings = [];

        $name = trim(is_scalar($input['name'] ?? null) ? (string) $input['name'] : '');
        if ($name === '') {
            $errors[] = 'Enter a name for the rule.';
        } elseif (mb_strlen($name) > self::MAX_NAME) {
            $errors[] = 'The name is longer than ' . self::MAX_NAME . ' characters.';
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            $errors[] = 'The name contains control characters.';
        } else {
            foreach ($existingNames as $other) {
                if (mb_strtolower(trim((string) $other), 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                    $errors[] = 'Another rule is already called "' . $name . '".';
                    break;
                }
            }
        }

        $key = trim(is_scalar($input['classification_key'] ?? null) ? (string) $input['classification_key'] : '');
        $keyOk = isset(GHSHazardData::HAZARD_CLASSIFICATIONS[$key]) && in_array($key, self::ALLOWED_CLASSIFICATIONS, true);
        if (!$keyOk) {
            $errors[] = "This classification cannot be added by a rule (it depends on test data, ingredient listings or transport); use the product's hazard override.";
        }

        $unless = self::normalizeUnlessCodes($input['unless_codes'] ?? [], $keyOk ? $key : '', $errors);
        $only   = self::normalizeRows($input['only_apply'] ?? ($input['only_apply_json'] ?? '[]'), "'Only apply to'", $errors);
        $exempt = self::normalizeRows($input['exemptions'] ?? ($input['exemptions_json'] ?? '[]'), 'Exemptions', $errors);

        $sortRaw = $input['sort_order'] ?? '';
        $sortRaw = is_scalar($sortRaw) ? trim((string) $sortRaw) : '';
        if ($sortRaw === '') {
            $sortOrder = $nextSortOrder;
        } elseif (preg_match('/^-?\d{1,9}$/', $sortRaw) === 1) {
            $sortOrder = (int) $sortRaw;
        } else {
            $errors[] = 'Order must be a whole number.';
            $sortOrder = $nextSortOrder;
        }

        $notes = trim(is_scalar($input['notes'] ?? null) ? (string) $input['notes'] : '');
        if (mb_strlen($notes) > self::MAX_NOTES) {
            $errors[] = 'The notes are longer than ' . self::MAX_NOTES . ' characters.';
        }

        $exemptKeys = [];
        foreach ($exempt as $i => $row) {
            $exemptKeys[self::rowKey($row)] = $i + 1;
        }
        foreach ($only as $i => $row) {
            $k = self::rowKey($row);
            if (isset($exemptKeys[$k])) {
                $warnings[] = 'Row ' . $exemptKeys[$k] . " of the exemptions removes everything row " . ($i + 1) . " of 'Only apply to' adds.";
            }
        }

        return [
            'rule' => [
                'name'               => $name,
                'classification_key' => $key,
                'unless_codes'       => $unless,
                'only_apply'         => $only,
                'exemptions'         => $exempt,
                'sort_order'         => $sortOrder,
                'notes'              => $notes === '' ? null : $notes,
            ],
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * The extra "unless" codes: upper case, valid H codes (a 4-character base
     * the phrase table knows), duplicates and codes already in
     * builtInBlockingCodes($key) removed, sorted. A less severe code of the
     * same kind may be listed: it then stops the upgrade (D4).
     *
     * @return string[]
     */
    public static function normalizeUnlessCodes(mixed $raw, string $key, array &$errors): array
    {
        if (is_string($raw)) {
            $items = preg_split('/[\s,;]+/', $raw) ?: [];
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            $items = [];
        }
        $known = GHSStatements::allHStatements();
        $out = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                $errors[] = 'Unless codes: could not be read.';
                continue;
            }
            $c = strtoupper(trim((string) $item));
            if ($c === '') {
                continue;
            }
            if (preg_match(self::CODE_PATTERN, $c) !== 1) {
                $errors[] = 'Unless codes: "' . (string) $item . '" is not an H code (for example H319).';
                continue;
            }
            if (!isset($known[substr($c, 0, 4)])) {
                $errors[] = 'Unknown H code ' . $c . '.';
                continue;
            }
            $out[$c] = true;
        }
        $builtIn = $key !== '' ? self::builtInBlockingCodes($key) : [];
        $list = array_values(array_diff(array_map('strval', array_keys($out)), $builtIn));
        sort($list, SORT_STRING);
        return $list;
    }

    /**
     * Rows (OR) of conditions (AND) from a JSON string or an array. A wholly
     * blank row is dropped; a partly blank one is an error (dropping an AND
     * would widen the match); identical conditions and rows are removed.
     *
     * @return list<list<array{field:string, op:string, value:string}>>
     */
    public static function normalizeRows(mixed $json, string $label, array &$errors): array
    {
        if (is_string($json)) {
            $t = trim($json);
            $decoded = $t === '' ? [] : json_decode($t, true);
        } else {
            $decoded = $json;
        }
        if (!is_array($decoded) || !array_is_list($decoded)) {
            $errors[] = $label . ': could not be read.';
            return [];
        }
        $rows = [];
        $seenRows = [];
        foreach ($decoded as $i => $row) {
            $n = $i + 1;
            if (!is_array($row) || !array_is_list($row)) {
                $errors[] = $label . ' row ' . $n . ': could not be read.';
                continue;
            }
            $conds = [];
            $seen = [];
            $blank = 0;
            $filled = 0;
            $bad = false;
            foreach ($row as $c) {
                if (!is_array($c)) {
                    $errors[] = $label . ' row ' . $n . ': could not be read.';
                    $bad = true;
                    continue;
                }
                $value = is_scalar($c['value'] ?? null) ? trim((string) $c['value']) : '';
                if ($value === '') {
                    $blank++;
                    continue;
                }
                $filled++;
                $field = is_scalar($c['field'] ?? null) ? (string) $c['field'] : '';
                $op    = is_scalar($c['op'] ?? null) ? (string) $c['op'] : '';
                if (!isset(self::FIELDS[$field]) || !isset(self::OPS[$op])) {
                    $errors[] = $label . ' row ' . $n . ': unknown field or operator.';
                    $bad = true;
                    continue;
                }
                if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                    $errors[] = $label . ' row ' . $n . ': the value contains control characters.';
                    $bad = true;
                    continue;
                }
                if (mb_strlen($value) > self::MAX_VALUE) {
                    $errors[] = $label . ' row ' . $n . ': a value is longer than ' . self::MAX_VALUE . ' characters.';
                    $bad = true;
                    continue;
                }
                $ck = $field . "\x1F" . $op . "\x1F" . self::normalizeText($value);
                if (isset($seen[$ck])) {
                    continue;
                }
                $seen[$ck] = true;
                $conds[] = ['field' => $field, 'op' => $op, 'value' => $value];
            }
            if ($filled === 0 && !$bad) {
                continue;   // a wholly blank row
            }
            if ($blank > 0) {
                $errors[] = $label . ' row ' . $n . ': enter a value or remove the condition.';
                continue;
            }
            if ($bad) {
                continue;
            }
            if (count($conds) > self::MAX_CONDITIONS) {
                $errors[] = $label . ' row ' . $n . ': at most ' . self::MAX_CONDITIONS . ' conditions in a row.';
                continue;
            }
            $rk = self::rowKey($conds);
            if (isset($seenRows[$rk])) {
                continue;
            }
            $seenRows[$rk] = true;
            $rows[] = $conds;
        }
        if (count($rows) > self::MAX_ROWS) {
            $errors[] = $label . ': at most ' . self::MAX_ROWS . ' rows.';
        }
        return $rows;
    }

    /** Order-independent key of a row's normalised conditions. */
    private static function rowKey(array $row): string
    {
        $keys = [];
        foreach ($row as $c) {
            $keys[] = (string) ($c['field'] ?? '') . "\x1F" . (string) ($c['op'] ?? '') . "\x1F" . self::normalizeText((string) ($c['value'] ?? ''));
        }
        sort($keys, SORT_STRING);
        return implode("\x1E", $keys);
    }

    /** The stored JSON of rows: keys in field / op / value order, so an unchanged save gives the same string. */
    public static function canonicalRowsJson(array $rows): string
    {
        $out = [];
        foreach ($rows as $row) {
            $r = [];
            foreach ((array) $row as $c) {
                $r[] = ['field' => (string) ($c['field'] ?? ''), 'op' => (string) ($c['op'] ?? ''), 'value' => (string) ($c['value'] ?? '')];
            }
            $out[] = $r;
        }
        return (string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The stored JSON of the unless codes. */
    public static function canonicalCodesJson(array $codes): string
    {
        return (string) json_encode(array_values(array_map('strval', $codes)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A global_hazard_rules row as a normalised rule. A JSON column that
     * cannot be read (or holds what validation would refuse) sets 'corrupt':
     * never read as an empty list, so an active rule fails closed
     * (GlobalHazardRuleStore::activeRules()).
     */
    public static function ruleFromRow(array $row): array
    {
        $corrupt = false;
        $decode = static function (mixed $raw) use (&$corrupt): array {
            if (is_array($raw)) {
                return $raw;
            }
            $d = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($d) || !array_is_list($d)) {
                $corrupt = true;
                return [];
            }
            return $d;
        };
        $unless = [];
        foreach ($decode($row['unless_codes'] ?? null) as $c) {
            if (!is_string($c) || preg_match(self::CODE_PATTERN, strtoupper(trim($c))) !== 1) {
                $corrupt = true;
                continue;
            }
            $unless[] = strtoupper(trim($c));
        }
        $rowsOf = static function (mixed $raw) use (&$corrupt, $decode): array {
            $list = $decode($raw);
            $errs = [];
            $rows = self::normalizeRows($list, 'rows', $errs);
            if ($errs !== []) {
                $corrupt = true;
                return [];
            }
            return $rows;
        };
        $only   = $rowsOf($row['only_apply_json'] ?? null);
        $exempt = $rowsOf($row['exemptions_json'] ?? null);
        return [
            'id'                 => (int) ($row['id'] ?? 0),
            'name'               => (string) ($row['name'] ?? ''),
            'classification_key' => (string) ($row['classification_key'] ?? ''),
            'unless_codes'       => $corrupt ? [] : $unless,
            'only_apply'         => $corrupt ? [] : $only,
            'exemptions'         => $corrupt ? [] : $exempt,
            'is_active'          => !empty($row['is_active']),
            'sort_order'         => (int) ($row['sort_order'] ?? 0),
            'revision'           => (int) ($row['revision'] ?? 1),
            'notes'              => isset($row['notes']) ? (string) $row['notes'] : null,
            'corrupt'            => $corrupt,
        ];
    }

    /** Why a rule cannot run, or null. */
    public static function ruleProblem(array $rule): ?string
    {
        if (!empty($rule['corrupt'])) {
            return 'its conditions could not be read';
        }
        $key = (string) ($rule['classification_key'] ?? '');
        if (!isset(GHSHazardData::HAZARD_CLASSIFICATIONS[$key]) || !in_array($key, self::ALLOWED_CLASSIFICATIONS, true)) {
            return "classification '" . $key . "' is no longer available";
        }
        return null;
    }

    /**
     * Section 2 and label parts a classification brings (signal word,
     * pictograms, H and P codes), then OUTPUT_NOTES: the plain-English list
     * shown under the classification picker.
     */
    public static function outputSummary(string $key): string
    {
        $entry = GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
        if ($entry === null) {
            return '';
        }
        $pict = (array) ($entry['pictograms'] ?? []);
        $head = 'Section 2 and labels: ' . $entry['class'] . ' (' . $entry['category'] . '), '
            . implode(', ', (array) $entry['h_codes']) . ', ' . implode(', ', (array) $entry['p_codes']) . ', '
            . ((string) ($entry['signal_word'] ?? '') !== '' ? $entry['signal_word'] : 'no signal word') . ', '
            . ($pict === [] ? 'no pictogram' : implode(', ', $pict)) . '.';
        return trim($head . ' ' . (self::OUTPUT_NOTES[$key] ?? ''));
    }

    /* ==================================================================
     *  Application to a hazard result
     * ================================================================*/

    /**
     * Apply an evaluation to the hazard result it was made from (SDSGenerator,
     * after combustible dust, before translation). With no rule at all the
     * result is returned untouched (===). For each applied rule (a rule a
     * later rule replaced is skipped: the later rule's class stands):
     *   1. D4 upgrade: the less severe classes of the same kind (class entries
     *      whose h_codes are all upgradable codes) and those H statements go;
     *      P statements and pictograms only those removed codes needed are
     *      dropped (nothing else on the result still needs them), exactly as
     *      if the removed class had never been there;
     *   2. the class entry (cas MIXTURE, no contributors, source SOURCE,
     *      global_rule_id) is inserted at its sorted place;
     *   3. its H and P statements are inserted at their code order;
     *   4. pictograms merged with the engine's precedence and order (left
     *      untouched when nothing changes);
     *   5. signal word raised only (the codes a rule can remove are all
     *      Warning codes, so raise-only is exact).
     * PPE recommendations are re-derived; one trace step is appended.
     * hazardous_cas, cas_h_codes, exposure limits, aquatic, STOT, ATE and
     * flammability data are never touched, and removed class entries are
     * kept under REMOVED_CLASSES_KEY, so Section 3 is unchanged.
     */
    public static function applyToHazardResult(array $hr, array $eval, array $rulesById): array
    {
        if (($eval['rules'] ?? []) === []) {
            return $hr;
        }
        foreach ((array) ($hr['trace'] ?? []) as $step) {
            if (is_array($step) && ($step['step'] ?? '') === self::TRACE_STEP) {
                return $hr;   // already through this step (idempotent)
            }
        }
        $applied = false;
        $lines = [];
        foreach ((array) $eval['rules'] as $res) {
            if (($res['result'] ?? '') !== self::RESULT_APPLIED) {
                continue;
            }
            $key   = (string) $res['key'];
            $entry = GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
            if ($entry === null) {
                continue;
            }
            $rname = (string) ($rulesById[(int) $res['id']]['name'] ?? $res['name'] ?? '');
            if (($res['superseded_by'] ?? null) !== null) {
                $lines[] = "Global hazard rule '" . $rname . "' added " . self::keyWithCodes($key)
                    . ', replaced by a later rule';
                continue;
            }
            $removedCodes = self::removeLessSevere($hr, $key);
            $hr = self::addClassification($hr, $entry, $key, (int) $res['id']);
            $applied = true;
            $own = implode(', ', self::ownCodes($key));
            $lines[] = $removedCodes !== []
                ? "Global hazard rule '" . $rname . "' replaced " . implode(', ', $removedCodes) . ' with ' . $own
                : "Global hazard rule '" . $rname . "' added " . self::keyWithCodes($key);
        }
        if ($applied) {
            $hr['ppe_recommendations'] = HazardEngine::derivePPE((array) ($hr['h_statements'] ?? []), (array) ($hr['p_statements'] ?? []));
        }
        $rulesData = [];
        foreach ((array) $eval['rules'] as $res) {
            $rulesData[] = [
                'id'       => (int) $res['id'],
                'revision' => (int) $res['revision'],
                'name'     => (string) ($rulesById[(int) $res['id']]['name'] ?? $res['name'] ?? ''),
                'key'      => (string) $res['key'],
                'result'   => (string) $res['result'],
                'row'      => $res['row'] ?? null,
                'code'     => $res['code'] ?? null,
                'via'      => $res['via'] ?? null,
                'removes'  => $res['removes'] ?? [],
                'reason'   => self::describeResult($res, $rulesById),
            ];
        }
        $hr['trace'][] = [
            'step'        => self::TRACE_STEP,
            'description' => $lines === [] ? 'Global hazard rules: nothing added' : implode('; ', $lines),
            'data'        => [
                'pre_codes' => $eval['pre_codes'] ?? null,
                'signature' => self::signature($eval),
                'rules'     => $rulesData,
            ],
        ];
        return $hr;
    }

    /**
     * D4: remove from $hr every class entry and H statement of the less
     * severe codes $key replaces, and the P statements / pictograms nothing
     * else needs. Returns the H codes removed (sorted); $hr is untouched when
     * there are none.
     *
     * @return string[]
     */
    private static function removeLessSevere(array &$hr, string $key): array
    {
        $low = self::upgradableCodes($key);
        if ($low === []) {
            return [];
        }
        $isLow = static function (string $code) use ($low): bool {
            foreach ($low as $l) {
                if (self::codeMatches($code, $l)) {
                    return true;
                }
            }
            return false;
        };
        $canon = self::canonicalOf($key);
        $removed = [];

        // Class entries of the same kind whose codes are all less severe.
        $keptClasses = [];
        foreach ((array) ($hr['hazard_classes'] ?? []) as $hc) {
            $codes = is_array($hc) ? self::splitCodes(array_map(static fn ($c): string => is_scalar($c) ? (string) $c : '', (array) ($hc['h_codes'] ?? []))) : [];
            $hcCanon = is_array($hc) ? ((string) ($hc['canonical'] ?? '') !== '' ? (string) $hc['canonical'] : HazardClassAliases::normalize((string) ($hc['class'] ?? ''))) : null;
            $allLow = $codes !== [] && array_filter($codes, static fn (string $c): bool => !$isLow($c)) === [];
            if ($hcCanon !== null && $hcCanon === $canon && $allLow) {
                foreach ($codes as $c) {
                    $removed[$c] = true;
                }
                $hr[self::REMOVED_CLASSES_KEY][] = $hc;
                continue;
            }
            $keptClasses[] = $hc;
        }

        // H statements: a less severe code goes; a combined statement keeps its other parts.
        $keptH = [];
        $readd = [];
        foreach ((array) ($hr['h_statements'] ?? []) as $s) {
            $code = strtoupper(trim(is_array($s) ? (string) ($s['code'] ?? '') : ''));
            $parts = array_values(array_filter(array_map('trim', explode('+', $code)), static fn (string $p): bool => $p !== ''));
            $lowParts = array_values(array_filter($parts, $isLow));
            if ($lowParts === []) {
                $keptH[] = $s;
                continue;
            }
            foreach ($lowParts as $p) {
                $removed[$p] = true;
            }
            foreach ($parts as $p) {
                if (!$isLow($p)) {
                    $readd[$p] = true;
                }
            }
        }
        if ($removed === []) {
            return [];
        }
        $hr['hazard_classes'] = $keptClasses;
        $present = [];
        foreach ($keptH as $s) {
            $present[strtoupper(trim((string) ($s['code'] ?? '')))] = true;
        }
        foreach (array_keys($readd) as $p) {
            if (!isset($present[$p])) {
                $keptH = self::insertSorted($keptH, ['code' => $p, 'text' => GHSStatements::hText($p)],
                    static fn (array $a, array $b): int => strcmp((string) $a['code'], (string) ($b['code'] ?? '')));
                $present[$p] = true;
            }
        }
        $hr['h_statements'] = $keptH;

        // What the remaining codes and the rule's own class still need.
        $remaining = array_merge(self::preCodesFromHazardResult($hr), self::ownCodes($key));
        $removedList = array_map('strval', array_keys($removed));
        sort($removedList, SORT_STRING);

        $needP = self::pCodesFor($remaining);
        $entry = GHSHazardData::HAZARD_CLASSIFICATIONS[$key];
        foreach ((array) $entry['p_codes'] as $p) {
            $needP[GHSStatements::normalisePCode((string) $p)] = true;
        }
        $gonePCodes = self::pCodesFor($removedList);
        $needParts = self::pParts(array_keys($needP));
        $goneParts = self::pParts(array_keys($gonePCodes));
        $keptP = [];
        foreach ((array) ($hr['p_statements'] ?? []) as $s) {
            $code = GHSStatements::normalisePCode(is_array($s) ? (string) ($s['code'] ?? '') : (string) $s);
            $parts = self::pParts([$code]);
            $fromRemoved = isset($gonePCodes[$code]) || ($parts !== [] && array_diff_key($parts, $goneParts) === []);
            $stillNeeded = isset($needP[$code]) || ($parts !== [] && array_diff_key($parts, $needParts) === []);
            if ($fromRemoved && !$stillNeeded) {
                continue;
            }
            $keptP[] = $s;
        }
        $hr['p_statements'] = $keptP;

        $needG = self::pictogramsFor($remaining);
        foreach ((array) $entry['pictograms'] as $g) {
            $needG[(string) $g] = true;
        }
        $goneG = self::pictogramsFor($removedList);
        $pictograms = (array) ($hr['pictograms'] ?? []);
        $keptG = array_values(array_filter($pictograms, static fn ($g): bool => !(isset($goneG[(string) $g]) && !isset($needG[(string) $g]))));
        if (count($keptG) !== count($pictograms)) {
            $hr['pictograms'] = $keptG;
        }
        return $removedList;
    }

    /** Add the rule's class entry, H and P statements, pictograms and signal word to $hr. */
    private static function addClassification(array $hr, array $entry, string $key, int $ruleId): array
    {
        $canon = HazardClassAliases::normalize((string) $entry['class']);
        $classEntry = [
            'class'              => (string) $entry['class'],
            'category'           => (string) $entry['category'],
            'canonical'          => $canon,
            'category_canonical' => HazardClassAliases::normalizeCategory((string) $entry['category']),
            'h_codes'            => array_values((array) $entry['h_codes']),
            'cas'                => 'MIXTURE',
            'chemical'           => '',
            'concentration_pct'  => null,
            'cutoff_pct'         => null,
            'source'             => self::SOURCE,
            'global_rule_id'     => $ruleId,
        ];
        $hr['hazard_classes'] = self::insertSorted((array) ($hr['hazard_classes'] ?? []), $classEntry, [HazardEngine::class, 'hazardClassSortCompare']);

        $presentH = [];
        foreach ((array) ($hr['h_statements'] ?? []) as $s) {
            $presentH[strtoupper(trim((string) ($s['code'] ?? '')))] = true;
        }
        foreach ((array) $entry['h_codes'] as $c) {
            $c = strtoupper((string) $c);
            if (isset($presentH[$c])) {
                continue;
            }
            $hr['h_statements'] = self::insertSorted((array) ($hr['h_statements'] ?? []), ['code' => $c, 'text' => GHSStatements::hText($c)],
                static fn (array $a, array $b): int => strcmp((string) $a['code'], (string) ($b['code'] ?? '')));
            $presentH[$c] = true;
        }

        $presentP = [];
        foreach ((array) ($hr['p_statements'] ?? []) as $s) {
            $presentP[GHSStatements::normalisePCode(is_array($s) ? (string) ($s['code'] ?? '') : (string) $s)] = true;
        }
        foreach ((array) $entry['p_codes'] as $p) {
            $n = GHSStatements::normalisePCode((string) $p);
            if ($n === '' || isset($presentP[$n])) {
                continue;
            }
            $hr['p_statements'] = self::insertSorted((array) ($hr['p_statements'] ?? []), ['code' => $n, 'text' => GHSStatements::pText($n)],
                static fn (array $a, array $b): int => strcmp((string) $a['code'], (string) ($b['code'] ?? '')));
            $presentP[$n] = true;
        }

        $existing = array_values(array_map('strval', (array) ($hr['pictograms'] ?? [])));
        $new = array_values(array_diff(array_map('strval', (array) $entry['pictograms']), $existing));
        if ($new !== []) {
            $merged = HazardEngine::orderPictograms(array_merge($existing, $new));
            $a = $merged;
            $b = $existing;
            sort($a, SORT_STRING);
            sort($b, SORT_STRING);
            if ($a !== $b) {
                $hr['pictograms'] = $merged;
            }
        }

        $sw = $entry['signal_word'] ?? null;
        if ($sw !== null && (HazardEngine::SIGNAL_HIERARCHY[$sw] ?? 0) > (HazardEngine::SIGNAL_HIERARCHY[(string) ($hr['signal_word'] ?? '')] ?? 0)) {
            $hr['signal_word'] = $sw;
        }
        return $hr;
    }

    /**
     * P codes (normalised => true) the GHSHazardData classifications holding
     * these H codes bring. A sub-code (H350I) reads as its code (H350).
     *
     * @return array<string,true>
     */
    private static function pCodesFor(array $hCodes): array
    {
        $map = self::codeMaps()['p'];
        $out = [];
        foreach ($hCodes as $c) {
            $c = strtoupper((string) $c);
            $list = $map[$c] ?? (preg_match('/^(H\d{3})[A-Z]+$/', $c, $m) === 1 ? ($map[$m[1]] ?? []) : []);
            foreach ($list as $p) {
                $out[$p] = true;
            }
        }
        return $out;
    }

    /** @return array<string,true> pictograms of the GHSHazardData classifications holding these H codes */
    private static function pictogramsFor(array $hCodes): array
    {
        $map = self::codeMaps()['g'];
        $out = [];
        foreach ($hCodes as $c) {
            $c = strtoupper((string) $c);
            $list = $map[$c] ?? (preg_match('/^(H\d{3})[A-Z]+$/', $c, $m) === 1 ? ($map[$m[1]] ?? []) : []);
            foreach ($list as $g) {
                $out[$g] = true;
            }
        }
        return $out;
    }

    /** @return array{p: array<string,list<string>>, g: array<string,list<string>>} H code => P codes / pictograms */
    private static function codeMaps(): array
    {
        static $maps = null;
        if ($maps === null) {
            $maps = ['p' => [], 'g' => []];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $e) {
                foreach ((array) ($e['h_codes'] ?? []) as $h) {
                    $h = strtoupper((string) $h);
                    foreach ((array) ($e['p_codes'] ?? []) as $p) {
                        $maps['p'][$h][] = GHSStatements::normalisePCode((string) $p);
                    }
                    foreach ((array) ($e['pictograms'] ?? []) as $g) {
                        $maps['g'][$h][] = (string) $g;
                    }
                }
            }
            foreach (['p', 'g'] as $k) {
                foreach ($maps[$k] as $h => $list) {
                    $maps[$k][$h] = array_values(array_unique($list));
                }
            }
        }
        return $maps;
    }

    /** @return array<string,true> the single P codes of combined codes ("P305+P351+P338" -> P305, P351, P338) */
    private static function pParts(array $codes): array
    {
        $out = [];
        foreach ($codes as $c) {
            foreach (explode('+', strtoupper((string) $c)) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $out[$part] = true;
                }
            }
        }
        return $out;
    }

    /** Insert $item before the first element $e with $cmp($item, $e) < 0, else append; existing order kept. */
    private static function insertSorted(array $list, array $item, callable $cmp): array
    {
        $list = array_values($list);
        foreach ($list as $i => $e) {
            if (is_array($e) && $cmp($item, $e) < 0) {
                array_splice($list, $i, 0, [$item]);
                return $list;
            }
        }
        $list[] = $item;
        return $list;
    }

    /** @return string[] */
    private static function sortUnique(array $items): array
    {
        $list = array_values(array_unique(array_map('strval', $items)));
        sort($list, SORT_STRING);
        return $list;
    }
}
