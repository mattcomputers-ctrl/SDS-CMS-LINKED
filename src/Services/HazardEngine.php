<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * HazardEngine — GHS hazard determination for a finished-product composition.
 *
 * Takes the expanded CAS-level composition and applies GHS mixture
 * classification rules (OSHA HazCom 2012) to determine:
 *   - Overall hazard classes and categories
 *   - Aggregated H-statements, P-statements
 *   - Applicable pictograms
 *   - Signal word (Danger > Warning)
 *   - Exposure limits (PEL, TLV, REL)
 *   - Full decision trace for audit
 *
 * Classification follows the cut-off / concentration limit approach from
 * Annex I of GHS Rev.9 and 29 CFR 1910.1200 Appendix A.
 */
class HazardEngine
{
    /**
     * Ruleset identifier stamped onto every sds_generation_trace row.
     * Bumped each time the engine's classification logic changes so audits
     * can identify which version produced any given classification.
     * See docs/hazard-engine-refactor-plan.md for the version timeline.
     *
     * v1.1-canonical-names (Phase 1): class names and categories are now
     *   normalised via HazardClassAliases. Cutoffs and precedence rules
     *   unchanged — behaviour-identical for every cleanly-normalised input.
     *
     * v1.2-cpd-cutoffs (Phase 2): competent-person determinations now
     *   participate in the GHS cutoff check. A CPD-sourced hazard only
     *   contributes at concentrations ≥ its canonical class cutoff; the
     *   entire CPD contribution (hazard classes, H/P-codes, pictograms,
     *   signal word) is suppressed when no individual class triggers.
     *   Exposure limits are unaffected — they flow regardless for
     *   Section 8 reporting.
     *
     * v1.3-summation (Phase 3): additivity rules per GHS Annex I /
     *   29 CFR 1910.1200 App A. Multiple sub-threshold components of
     *   the same hazard class sum to trigger the mixture classification
     *   once their combined concentration clears the summation
     *   threshold (e.g. three Cat 1A carcinogens at 0.04% each sum to
     *   0.12% and trigger Carcinogenicity Cat 1A). Applies to health
     *   hazards only in this phase — physical hazards are test-based,
     *   aquatic hazards need M-factors (Phase 4), acute toxicity needs
     *   ATE formula (deferred). Per-component triggers still fire
     *   independently; summation is purely additive.
     *
     * v1.3b-cross-category (Phase 3b): cross-category summation per
     *   GHS Annex I 3.2.3 (Skin Corr/Irrit), 3.3.3 (Eye Dam/Irrit),
     *   3.8.3 (STOT-SE), 3.9.3 (STOT-RE). Sub-threshold Cat 1
     *   contributors count 10× toward Cat 2 (or Cat 2A) classification.
     *   (The comment here used to say this caught products with 1-5 % of a
     *   Cat 1 skin corrosive. It never did: up to v1.13 such an ingredient
     *   was over its own 1 % cut-off and classified the product Category 1
     *   outright. Appendix A puts it at Category 2 — see HazardLimits and
     *   applySkinEyeLimits(), owner 2026-12-29.)
     *
     * v1.3c-ate (Phase 3c): acute-toxicity mixture classification via
     *   the GHS Annex I 3.1.3.6 ATE harmonic-mean formula. For each
     *   of three routes (oral, dermal, inhalation) the engine computes
     *   100 / ATE_mix = Σ(Ci / ATE_i), falls the result back through
     *   the GHS Table 3.1.1 category ranges, and stamps the resulting
     *   acute-toxicity category on the mixture. ATE_i comes from
     *   vendor data when present, otherwise from the GHS Table 3.1.2
     *   category-default conversion values. Every contributor's ATE
     *   source (vendor / cpd / category_default) is logged in the trace.
     *
     * v1.4-aquatic-mfactor (Phase 4): aquatic-hazard summation with
     *   M-factor weighting per GHS Annex I 4.1.3.5.5. Each aquatic
     *   Cat 1 component contributes M × concentration to the mixture
     *   summation, so an M=100 substance at 0.5 % weighs as much as a
     *   standard Cat 1 substance at 50 %. Chronic categories 2 and 3
     *   chain Cat 1 contributors through 10× and 100× weights per the
     *   standard aquatic cross-category formulas. M-factors come from
     *   hazard_classifications.m_factor_{acute,chronic} (vendor /
     *   ECHA seed) or the CPD JSON; NULL is treated as 1.0 per GHS.
     *
     * v1.5-fg-override (Phase 5): finished-good hazard override support.
     *   classify() accepts an optional override descriptor sourced from
     *   finished_goods.hazard_override_json. Two modes:
     *     - additive:  merge override hazards, H/P-codes, pictograms,
     *                  signal word into the computed classification
     *     - replace:   discard composition-derived classification
     *                  entirely; use only the override payload
     *   The engine always applies pictogram precedence, consolidation,
     *   and PPE derivation on the merged result so downstream rendering
     *   sees a valid classification regardless of mode.
     *
     * v1.6-aquatic-summation-only: corrects a pre-refactor bug where
     *   aquatic classes were able to trigger per-component via the 1 %
     *   default cutoff fallback. GHS Annex I 4.1.3 specifies that
     *   aquatic mixture classification is purely additive via the
     *   M-factor-weighted summation formulas — there is no
     *   "component-at-X% triggers mixture" rule. The per-component
     *   trigger path is now skipped for aquatic classes, leaving
     *   applyAquaticSummation() as the only classifier for GHS09
     *   hazards. Net effect: some SDSs whose only aquatic exposure was
     *   a single Cat 2/3 component above 1 % will now correctly not
     *   classify as aquatic-hazardous unless the summation threshold
     *   is met.
     *
     * v1.6.1-cpd-code-filter: when a CPD declares multiple hazard
     *   classes with a single shared h_statements / pictograms list,
     *   and only some of those classes trigger at the component's
     *   concentration, the engine now filters the companion H-codes
     *   and pictograms to only those whose GHS-declared class is in
     *   the triggered set. Fixes SDSs that carried H411 + GHS09 with
     *   no environmental hazard class listed because the CPD declared
     *   Acute Tox + Aquatic but only Acute Tox fired. P-codes are left
     *   alone (many are cross-cutting across classes).
     *
     * v1.8-flash-point-flammability (decision Q3, audit #9/#5/#10/#44):
     *   the mixture Flammable Liquids category is derived from the product
     *   flash point (formula_props, wt%-weighted) and initial boiling point
     *   passed as classify()'s third argument; ingredient H224-H227 /
     *   Flammable Liquids rows no longer classify the mixture (physical
     *   hazards are not classified by ingredient cut-off). See
     *   applyFlammableLiquidsFromFlashPoint().
     *
     * v1.9-cpd-auto-signal-word (2026-10-28): a CAS determination (or a
     *   raw material's trade-secret hazards) on Auto with selected hazard
     *   classes contributes the signal word of its triggered classes,
     *   worked out on every classify, not the word stored when it was
     *   saved. A stored word could be stale (saved before its hazards
     *   changed) or come from a class that does not trigger at the
     *   component's concentration. A manual override
     *   (signal_word_override) still applies; legacy free-text classes
     *   keep their stored word; a selected key no longer in GHSHazardData
     *   keeps the stored word as a floor.
     *
     * v1.10-q3-cross-cutting-pcodes (2026-10-28): the Q3 P-code filter
     *   drops the cross-cutting Flammable Liquids P-codes (P280, P501,
     *   P303+P361+P353, which health classes carry too) only when the
     *   determination has a Flammable Liquids entry that is ignored (a
     *   Flammable Liquids class, or an H224-H227 stored without one).
     *   Without one they are the determination's own: a P280 ticked by
     *   hand next to Acute Toxicity Oral 3 prints again. Flammability-only
     *   P-codes (P210, P233, P240-P243, P370+P378, P403+P235) are filtered
     *   as before. A legacy free-text class HazardClassAliases does not
     *   map ("Flam. Liq. 2") is ignored like Flammable Liquids, as the
     *   mixture step already treated it: its P-codes are filtered and,
     *   when no other class triggers, nothing (not even the stored word)
     *   is contributed. With other classes the row keeps its stored
     *   signal word, as before.
     *
     * v1.11-free-text-signal-floor (2026-10-28): the re-derived signal
     *   word of a legacy free-text determination with an ignored Flammable
     *   Liquids class (Q3) no longer drops a stored word that a class still
     *   needs. A class its H-codes cannot work out now keeps the stored word
     *   up to the word its name surely needs at its own cut-off
     *   (readFreeTextClass(): "Acute Tox. 3", "Carc. 1B" Danger; "Eye Irrit.
     *   2" Warning; "Carcinogenicity" Warning, as it may be Category 2), an
     *   unaliased name below the 1 % default included ("Carc. 1B" at 0.5 %).
     *   A route-less "Acute Toxicity" keeps it for a declared H-code of any
     *   route (H331 next to H302: Danger), as the filter drops the dermal and
     *   inhalation codes. Before, the stored word was dropped as soon as one
     *   class could be worked out (Warning next to "Acute Tox. 3"). The word
     *   only ever rises, never above the stored word: every other result is
     *   as in v1.10, including a stored word that prints only because no
     *   class can be worked out, and unmapped spellings ("Flam. Liq. 2").
     *
     * v1.12-free-text-class-codes (2026-10-29): a legacy free-text class
     *   name HazardClassAliases does not map is read for its class and
     *   category (readFreeTextClass(): "Acute Tox. 3", "Carc. 1B", "STOT SE
     *   3", "Skin Irrit. 2", "Aquatic Chronic 2", "Carcinogenicity (Category
     *   2)"). It applies at that category's cut-off (0.1 % for Carc. 1B,
     *   20 % for STOT SE 3), not the 1 % default, and keeps its class's
     *   H-codes and pictograms, which the code filter dropped. Below its
     *   cut-off it feeds the summation as a ticked category does. A
     *   route-less "Acute Toxicity" / "Acute Tox." keeps the codes of every
     *   route (H311, H331), one naming its route only that route's. The
     *   entry keeps its name and no canonical class, so its Section 2 line
     *   and the v1.11 signal word are as before (counting under 1 %, it adds
     *   only the word its name needs); a code it now keeps sets its floor
     *   (v1.9), on a row that keeps its stored word too. Flammable Liquids
     *   spellings stay ignored (Q3).
     *
     * v1.13-free-text-cat-cutoffs (2026-10-29): a legacy free-text name the
     *   alias table maps with its category in it ("STOT SE Category 3", "Eye
     *   Irritation Cat 2A", "Skin Sensitization Cat 1") applies at that
     *   category's cut-off (20 %, 10 %, 1 %) like a v1.12 short name, not at
     *   its class's lowest (1 %, 1 %, 0.1 %), and below it feeds the
     *   summation. A name without a category ("Eye Irritation") keeps its
     *   class's lowest. Its entry, codes and signal word rules are unchanged.
     *
     * Must fit sds_generation_trace.engine_version (VARCHAR(30), migration
     * 036): a longer value fails the trace INSERT under strict SQL mode
     * after the sds_versions row is already written.
     */
    public const ENGINE_VERSION = 'v1.13-free-text-cat-cutoffs';

    /**
     * GHS summation thresholds per canonical class + category.
     * When the combined concentration of all components that share a
     * (canonical_class, category) classification meets or exceeds the
     * threshold, the mixture is classified at that (class, category) even
     * though no single component triggered its per-component cutoff.
     *
     * Values sourced from 29 CFR 1910.1200 Appendix A (OSHA HazCom). Physical
     * hazards (flammable, oxidizer, etc.) are test-based and not subject
     * to additivity. Aquatic hazards need M-factor weighting — Phase 4.
     * Acute toxicity uses the ATE formula — deferred to a follow-up.
     */
    private const SUMMATION_RULES = [
        GHSHazardClass::SKIN_CORROSION_IRRITATION => [
            'Cat 1'  => 5.0,
            'Cat 2'  => 10.0,
        ],
        GHSHazardClass::EYE_DAMAGE_IRRITATION => [
            'Cat 1'  => 3.0,
            'Cat 2A' => 10.0,
        ],
        GHSHazardClass::CARCINOGENICITY => [
            'Cat 1A' => 0.1,
            'Cat 1B' => 0.1,
            'Cat 2'  => 0.1,  // OSHA HazCom uses 0.1%; EU CLP uses 1.0%. OSHA stricter.
        ],
        GHSHazardClass::GERM_CELL_MUTAGENICITY => [
            'Cat 1' => 0.1,
            'Cat 2' => 1.0,
        ],
        GHSHazardClass::REPRODUCTIVE_TOXICITY => [
            'Cat 1' => 0.1,
            'Cat 2' => 0.1,
            'Lactation' => 0.1,
        ],
        GHSHazardClass::SKIN_SENSITIZATION => [
            'Cat 1A' => 0.1,
            'Cat 1'  => 1.0,
            'Cat 1B' => 1.0,
        ],
        GHSHazardClass::RESPIRATORY_SENSITIZATION => [
            'Cat 1A' => 0.1,
            'Cat 1'  => 1.0,
            'Cat 1B' => 1.0,
        ],
        GHSHazardClass::STOT_SINGLE => [
            'Cat 1' => 10.0,
            'Cat 2' => 10.0,
            'Cat 3' => 20.0,
        ],
        GHSHazardClass::STOT_REPEATED => [
            'Cat 1' => 10.0,
            'Cat 2' => 10.0,
        ],
        GHSHazardClass::ASPIRATION_HAZARD => [
            'Cat 1' => 10.0,  // Full GHS rule also requires kinematic viscosity
                              // ≤ 20.5 mm²/s at 40 °C; not modelled here.
        ],
    ];

    /**
     * GHS Table 3.1.2 category-default ATE values per route.
     *
     * Used by the ATE mixture calculation when a component is known to be
     * acute-toxic at a given category but no vendor LD50/LC50 value is
     * available. The engine resolves ATE_i in this order:
     *
     *   1. Explicit vendor value on hazard_classifications.ate_* (if present)
     *   2. Explicit CPD value in determination_json.ate_*               (if present)
     *   3. Category-default from this table                            (fallback)
     *   4. Component skipped from the route's mixture calc
     *
     * Units: oral/dermal mg/kg; inhalation vapour & dust/mist mg/L over 4 h.
     * Cat 5 has no GHS-defined default for dermal / inhalation — entries
     * left out so callers know to skip those components from the calc.
     */
    private const CATEGORY_DEFAULT_ATES = [
        'oral' => [
            'Cat 1' => 0.5,
            'Cat 2' => 5.0,
            'Cat 3' => 100.0,
            'Cat 4' => 500.0,
            'Cat 5' => 2500.0,
        ],
        'dermal' => [
            'Cat 1' => 5.0,
            'Cat 2' => 50.0,
            'Cat 3' => 300.0,
            'Cat 4' => 1100.0,
        ],
        // #23: GHS Rev. 7 Table 3.1.2 converted point estimates (were 1.5 / 10,
        // which pushed a 100 % Cat 4 vapour to ATEmix 10 = Cat 3 / H331).
        'inhalation_vapor' => [
            'Cat 1' => 0.05,
            'Cat 2' => 0.5,
            'Cat 3' => 3.0,
            'Cat 4' => 11.0,
        ],
        'inhalation_dust' => [
            'Cat 1' => 0.005,
            'Cat 2' => 0.05,
            'Cat 3' => 0.5,
            'Cat 4' => 1.5,
        ],
    ];

    /**
     * GHS Table 3.1.1 ATE → category ranges per route.
     *
     * Mapping (exclusive lower, inclusive upper bound):
     *   ATE_mix ≤ upper → category whose upper is smallest satisfying bound.
     *
     * Iterate in order (Cat 1 first) and pick the first category where
     * ATE_mix ≤ upper. Categories 1-4 only: 29 CFR 1910.1200 App. A.1 does
     * not adopt GHS Category 5, so an ATE_mix above the Cat 4 bound is not
     * classified (the CATEGORY_DEFAULT_ATES 'Cat 5' point estimate is kept
     * so a vendor-declared Cat 5 contributor still feeds the summation).
     */
    private const ATE_CATEGORY_RANGES = [
        'oral' => [
            ['category' => 'Cat 1', 'upper' => 5.0],
            ['category' => 'Cat 2', 'upper' => 50.0],
            ['category' => 'Cat 3', 'upper' => 300.0],
            ['category' => 'Cat 4', 'upper' => 2000.0],
        ],
        'dermal' => [
            ['category' => 'Cat 1', 'upper' => 50.0],
            ['category' => 'Cat 2', 'upper' => 200.0],
            ['category' => 'Cat 3', 'upper' => 1000.0],
            ['category' => 'Cat 4', 'upper' => 2000.0],
        ],
        'inhalation_vapor' => [
            ['category' => 'Cat 1', 'upper' => 0.5],
            ['category' => 'Cat 2', 'upper' => 2.0],
            ['category' => 'Cat 3', 'upper' => 10.0],
            ['category' => 'Cat 4', 'upper' => 20.0],
        ],
        'inhalation_dust' => [
            ['category' => 'Cat 1', 'upper' => 0.05],
            ['category' => 'Cat 2', 'upper' => 0.5],
            ['category' => 'Cat 3', 'upper' => 1.0],
            ['category' => 'Cat 4', 'upper' => 5.0],
        ],
    ];

    /**
     * Canonical class code per ATE route.
     */
    private const ATE_ROUTE_TO_CANONICAL = [
        'oral'             => GHSHazardClass::ACUTE_TOXICITY_ORAL,
        'dermal'           => GHSHazardClass::ACUTE_TOXICITY_DERMAL,
        'inhalation_vapor' => GHSHazardClass::ACUTE_TOXICITY_INHALATION,
        'inhalation_dust'  => GHSHazardClass::ACUTE_TOXICITY_INHALATION,
    ];

    /**
     * GHS Annex I 4.1.3.5.5 aquatic-hazard summation rules with
     * M-factor weighting. Each rule spells out per-category contributor
     * weights and the common 25 % summation threshold.
     *
     * Aquatic Acute Cat 1:
     *   Σ ( M_acute × C_Cat1 ) ≥ 25 %
     *
     * Aquatic Chronic Cat 1:
     *   Σ ( M_chronic × C_Cat1 ) ≥ 25 %
     *
     * Aquatic Chronic Cat 2 (cross-category):
     *   10 × Σ ( M_chronic × C_Cat1 )  +  Σ ( C_Cat2 )  ≥ 25 %
     *
     * Aquatic Chronic Cat 3 (cross-category):
     *   100 × Σ ( M_chronic × C_Cat1 )  +  10 × Σ ( C_Cat2 )  +  Σ ( C_Cat3 )
     *                                  ≥ 25 %
     *
     * Aquatic Chronic Cat 4 is not modelled — the GHS rule depends on
     * solubility and degradability data not tracked in the current
     * schema.
     */
    private const AQUATIC_SUMMATION_RULES = [
        'acute' => [
            'Cat 1' => [
                'threshold'    => 25.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 1.0, 'use_m_factor' => true],
                ],
            ],
        ],
        'chronic' => [
            'Cat 1' => [
                'threshold'    => 25.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 1.0, 'use_m_factor' => true],
                ],
            ],
            'Cat 2' => [
                'threshold'    => 25.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 10.0,  'use_m_factor' => true],
                    ['category' => 'Cat 2', 'weight' => 1.0,   'use_m_factor' => false],
                ],
            ],
            'Cat 3' => [
                'threshold'    => 25.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 100.0, 'use_m_factor' => true],
                    ['category' => 'Cat 2', 'weight' => 10.0,  'use_m_factor' => false],
                    ['category' => 'Cat 3', 'weight' => 1.0,   'use_m_factor' => false],
                ],
            ],
        ],
    ];

    /** Maps aquatic "route" to its canonical class code. */
    private const AQUATIC_ROUTE_TO_CANONICAL = [
        'acute'   => GHSHazardClass::AQUATIC_ACUTE,
        'chronic' => GHSHazardClass::AQUATIC_CHRONIC,
    ];

    /** DB column / CPD JSON field for M-factor per aquatic route. */
    private const AQUATIC_M_FACTOR_COLUMN = [
        'acute'   => 'm_factor_acute',
        'chronic' => 'm_factor_chronic',
    ];

    /**
     * Column name (on hazard_classifications / field name in CPD JSON) per
     * ATE route.
     */
    private const ATE_ROUTE_COLUMN = [
        'oral'             => 'ate_oral_mg_kg',
        'dermal'           => 'ate_dermal_mg_kg',
        'inhalation_vapor' => 'ate_inhalation_vapor_mg_l_4h',
        'inhalation_dust'  => 'ate_inhalation_dust_mg_l_4h',
    ];

    /**
     * Language-neutral unit per ATE route (GHS Rev. 7 Table 3.1.1), carried
     * on ate_results for trace / debugging; the SDS prints the translated
     * section11.acute_unit_* key instead.
     */
    private const ATE_ROUTE_UNIT = [
        'oral'             => 'mg/kg',
        'dermal'           => 'mg/kg',
        'inhalation_vapor' => 'mg/L/4h',
        'inhalation_dust'  => 'mg/L/4h',
    ];

    /**
     * GHS cross-category summation rules (Phase 3b).
     *
     * A handful of hazard classes let sub-threshold Cat 1 contributors
     * contribute to Cat 2 classification at a 10× weight. Up to v1.13 a skin
     * or eye Cat 1 ingredient cleared its own cut-off at 1 %, so for those two
     * classes this only ever fired below 1 %; with an OSHA set in use they are
     * handled by applySkinEyeLimits() instead (owner, 2026-12-29).
     *
     *   target_category triggers when
     *     sum over contributors of (weight × concentration) ≥ threshold
     *
     * Applies to:
     *   - Skin Corrosion/Irritation (GHS Annex I 3.2.3.3.2)
     *   - Eye Damage/Irritation (GHS Annex I 3.3.3.3.2)
     *   - STOT Single Exposure (GHS Annex I 3.8.3.4.5)
     *   - STOT Repeated Exposure (GHS Annex I 3.9.3.4.5)
     *
     * Carcinogenicity, Mutagenicity, Reproductive Toxicity, Sensitisation,
     * and Aspiration don't get cross-category treatment — their categories
     * are hierarchically independent or single-category.
     */
    private const CROSS_CATEGORY_SUMMATION_RULES = [
        GHSHazardClass::SKIN_CORROSION_IRRITATION => [
            'Cat 2' => [
                'threshold'    => 10.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 10.0],
                    ['category' => 'Cat 2', 'weight' => 1.0],
                ],
            ],
        ],
        GHSHazardClass::EYE_DAMAGE_IRRITATION => [
            'Cat 2A' => [
                'threshold'    => 10.0,
                'contributors' => [
                    ['category' => 'Cat 1',  'weight' => 10.0],
                    ['category' => 'Cat 2A', 'weight' => 1.0],
                ],
            ],
        ],
        GHSHazardClass::STOT_SINGLE => [
            'Cat 2' => [
                'threshold'    => 10.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 10.0],
                    ['category' => 'Cat 2', 'weight' => 1.0],
                ],
            ],
        ],
        GHSHazardClass::STOT_REPEATED => [
            'Cat 2' => [
                'threshold'    => 10.0,
                'contributors' => [
                    ['category' => 'Cat 1', 'weight' => 10.0],
                    ['category' => 'Cat 2', 'weight' => 1.0],
                ],
            ],
        ],
    ];

    /**
     * GHS concentration cut-offs for health hazards, keyed by canonical
     * GHSHazardClass code. Category keys match HazardClassAliases::normalizeCategory()
     * output ("Cat 1", "Cat 2A", etc.) so lookups are exact equality — no
     * more fuzzy stripos matching against display strings.
     *
     * Acute toxicity uses identical cutoffs for all three routes in Phase 1;
     * per-route ATE-weighted summation arrives in Phase 3b.
     */
    private const HEALTH_CUTOFFS = [
        GHSHazardClass::ACUTE_TOXICITY_ORAL       => ['Cat 1' => 0.1, 'Cat 2' => 0.1, 'Cat 3' => 0.1, 'Cat 4' => 1.0],
        GHSHazardClass::ACUTE_TOXICITY_DERMAL     => ['Cat 1' => 0.1, 'Cat 2' => 0.1, 'Cat 3' => 0.1, 'Cat 4' => 1.0],
        GHSHazardClass::ACUTE_TOXICITY_INHALATION => ['Cat 1' => 0.1, 'Cat 2' => 0.1, 'Cat 3' => 0.1, 'Cat 4' => 1.0],
        GHSHazardClass::SKIN_CORROSION_IRRITATION => ['Cat 1' => 1.0, 'Cat 2' => 10.0],
        GHSHazardClass::EYE_DAMAGE_IRRITATION     => ['Cat 1' => 1.0, 'Cat 2A' => 10.0],
        GHSHazardClass::SKIN_SENSITIZATION        => ['Cat 1A' => 0.1, 'Cat 1' => 1.0, 'Cat 1B' => 1.0],
        GHSHazardClass::RESPIRATORY_SENSITIZATION => ['Cat 1A' => 0.1, 'Cat 1' => 1.0, 'Cat 1B' => 1.0],
        GHSHazardClass::GERM_CELL_MUTAGENICITY    => ['Cat 1' => 0.1, 'Cat 2' => 1.0],
        GHSHazardClass::CARCINOGENICITY           => ['Cat 1A' => 0.1, 'Cat 1B' => 0.1, 'Cat 2' => 0.1],
        GHSHazardClass::REPRODUCTIVE_TOXICITY     => ['Cat 1' => 0.1, 'Cat 2' => 0.1, 'Lactation' => 0.1],
        GHSHazardClass::STOT_SINGLE               => ['Cat 1' => 1.0, 'Cat 2' => 10.0, 'Cat 3' => 20.0],
        GHSHazardClass::STOT_REPEATED             => ['Cat 1' => 1.0, 'Cat 2' => 10.0],
        GHSHazardClass::ASPIRATION_HAZARD         => ['Cat 1' => 10.0],
    ];

    /** Q3: the Flammable Liquids H-codes (Cat 1-4). Never taken from ingredients. */
    public const FLAMMABLE_LIQUID_H_CODES = ['H224', 'H225', 'H226', 'H227'];

    /** Q3: 'basis' values of the result's 'flammability' block. */
    public const FLAMMABILITY_FLASH_POINT    = 'flash_point';
    public const FLAMMABILITY_NO_FLASH_POINT = 'no_flash_point';
    public const FLAMMABILITY_NOT_LIQUID     = 'not_liquid';
    public const FLAMMABILITY_NOT_EVALUATED  = 'not_evaluated';

    /** Q3: physical states that are never classified as flammable liquids (lower-case). */
    private const NOT_LIQUID_STATES = ['solid', 'powder', 'paste'];

    /** Signal word hierarchy. Public for GlobalHazardRules (raise-only signal word, 2026-12-22). */
    public const SIGNAL_HIERARCHY = ['Danger' => 2, 'Warning' => 1];


    /** Pictogram hierarchy (higher overrides lower in same hazard group). */
    private const PICTOGRAM_PRIORITY = [
        'GHS01' => 9, // Exploding bomb
        'GHS05' => 8, // Corrosion
        'GHS06' => 7, // Skull
        'GHS02' => 6, // Flame
        'GHS04' => 5, // Gas cylinder
        'GHS03' => 4, // Flame over circle
        'GHS08' => 3, // Health hazard
        'GHS07' => 2, // Exclamation mark
        'GHS09' => 1, // Environment
    ];

    /**
     * From which percentage an ingredient counts (owner, 2026-12-29). Set once
     * per engine; HazardLimits::before() is every rule and number this class
     * had up to v1.13, so nothing below changes while that set is in use.
     */
    private HazardLimits $limits;

    /** @param ?HazardLimits $limits null = the set in use (HazardLimits::current()). */
    public function __construct(?HazardLimits $limits = null)
    {
        $this->limits = $limits ?? HazardLimits::current();
    }

    /**
     * The share of the formula made of ingredients of 1 % or more with no
     * hazard data on file at all (A.1.3.6.2.4). 0 while the old limits are in
     * use, which never collected them.
     */
    private function unknownAcutePct(): float
    {
        return array_sum($this->acuteUnknown);
    }

    /** Which limits this engine classifies with (the "what would change" report). */
    public function limits(): HazardLimits
    {
        return $this->limits;
    }

    /**
     * The limits in one word, for the trace and the result. ENGINE_VERSION
     * covers the rules in this file; this covers the numbers they use, so a
     * stored trace says which were in force. Raise ENGINE_VERSION as well when
     * switching HazardLimits::IN_USE, so published sheets can be told apart.
     */
    private function limitsName(): string
    {
        return $this->limits->isBefore() ? 'engine-v1.13' : 'osha-appendix-a';
    }

    /**
     * The limit of a (class, category) when the ingredients are added together
     * (HazardLimits), and how a category of a stored row is counted toward it.
     * Skin and eye are not here: they are added together by
     * applySkinEyeLimits(). Only used while an OSHA set is in use.
     */
    private const LIMIT_KEYS = [
        GHSHazardClass::SKIN_SENSITIZATION        => ['Cat 1' => 'skin_sens_1', 'Cat 1A' => 'skin_sens_1a', 'Cat 1B' => 'skin_sens_1b'],
        GHSHazardClass::RESPIRATORY_SENSITIZATION => ['Cat 1' => 'resp_sens_1', 'Cat 1A' => 'resp_sens_1a', 'Cat 1B' => 'resp_sens_1b'],
        GHSHazardClass::CARCINOGENICITY           => ['Cat 1' => 'carc_1', 'Cat 1A' => 'carc_1', 'Cat 1B' => 'carc_1', 'Cat 2' => 'carc_2'],
        GHSHazardClass::GERM_CELL_MUTAGENICITY    => ['Cat 1' => 'muta_1', 'Cat 2' => 'muta_2'],
        GHSHazardClass::REPRODUCTIVE_TOXICITY     => ['Cat 1' => 'repr_1', 'Cat 2' => 'repr_2', 'Lactation' => 'lact'],
        GHSHazardClass::STOT_SINGLE               => ['Cat 1' => 'stot_se_1', 'Cat 2' => 'stot_se_2', 'Cat 3' => 'stot_se_3'],
        GHSHazardClass::STOT_REPEATED             => ['Cat 1' => 'stot_re_1', 'Cat 2' => 'stot_re_2'],
        GHSHazardClass::ASPIRATION_HAZARD         => ['Cat 1' => 'asp_1'],
    ];

    /**
     * Categories that are a separate effect, not a milder band of the same one:
     * a more severe line of the class does not cover them, so they are never
     * suppressed. Organ damage Category 3 is irritated airways or drowsiness
     * (A.8.3.4.5, evaluated separately), and "effects on or via lactation" is
     * its own line of Table A.7.1.
     */
    private const ENDPOINT_CATEGORIES = [
        GHSHazardClass::STOT_SINGLE           => ['Cat 3' => true],
        GHSHazardClass::REPRODUCTIVE_TOXICITY => ['Lactation' => true],
    ];

    /** Skin and eye, added together (applySkinEyeLimits()): class => prefix of its limit keys. */
    private const SKIN_EYE = [
        GHSHazardClass::SKIN_CORROSION_IRRITATION => 'skin',
        GHSHazardClass::EYE_DAMAGE_IRRITATION     => 'eye',
    ];

    private array $trace = [];

    /**
     * Per-classify() summation accumulator.
     *
     * Structure:
     *   [canonical_class => [category_canonical => [
     *       ['cas' => ..., 'name' => ..., 'conc' => float,
     *        'source' => ..., 'triggered_directly' => bool], …
     *   ]]]
     *
     * Populated during the main component loop (and the CPD /
     * trade-secret fallbacks) with every hazard-class entry that
     * attaches to a component, whether or not it individually cleared
     * its per-component cutoff. applySummationRules() runs after the
     * loop and fires the mixture-level classification when the sum of
     * contributions for a (class, category) meets the GHS summation
     * threshold.
     */
    private array $summationBuffer = [];

    /**
     * Per-classify() acute-toxicity mixture accumulator.
     *
     * Structure:
     *   [route => [
     *       ['cas' => ..., 'name' => ..., 'conc' => float,
     *        'category' => ..., 'ate' => float|null,
     *        'ate_source' => 'vendor'|'cpd'|'category_default'], …
     *   ]]
     *
     * route ∈ {'oral', 'dermal', 'inhalation_vapor', 'inhalation_dust'}.
     * applyATECalculation() consumes this after the main loop, plugs the
     * contributors into the GHS Annex I 3.1.3.6 mixture formula, and
     * classifies the mixture per-route.
     */
    private array $ateBuffer = [];

    /**
     * Owner, 2026-12-29: CAS fed to the acute-toxicity calculation while an
     * OSHA set is in use. They no longer classify the product by themselves,
     * so nothing else would mark them, and Section 3 would lose the ingredient.
     *
     * @var array<string,true>
     */
    private array $acuteDisclosure = [];

    /**
     * Owner, 2026-12-30: the share of each ingredient of 1 % or more that has
     * no hazard data on file at all, so nothing is known about how poisonous it
     * is (A.1.3.3(a) calls those the relevant ingredients; A.1.3.6.2.4 corrects
     * the whole-formula calculation for them once they pass 10 %). An
     * ingredient that IS classified but carries no acute toxicity is not
     * unknown: it was looked at and found not to poison (A.1.3.6.1(b)).
     *
     * @var array<string,float> CAS => percent
     */
    private array $acuteUnknown = [];

    /**
     * Ingredients taken as not poisonous although nothing is on file for them,
     * so they are not counted as unknown above: A.1.3.6.1(b) says to "ignore
     * ingredients that are presumed not acutely toxic (e.g., water, sugar)",
     * and these are that paragraph's own examples. Nothing else is assumed
     * safe — an ingredient with no data counts as unknown.
     */
    private const PRESUMED_NOT_ACUTELY_TOXIC = [
        '7732-18-5' => 'water',
        '57-50-1'   => 'sucrose',
        '50-99-7'   => 'glucose',
        '57-48-7'   => 'fructose',
    ];

    /**
     * Per-classify() acute-toxicity mixture RESULTS (audit #20), one entry
     * per ATE route applyATECalculation() evaluated:
     *
     *   [route => ['route' => ..., 'canonical' => ..., 'ate_mix' => float,
     *              'category' => 'Cat 1'..'Cat 4'|null, 'unit' => string,
     *              'outcome' => 'classified'|'already_classified'|'dominated'|'not_classified',
     *              'contributor_count' => int]]
     *
     * Exposed as $result['ate_results'] so SDS Section 11 can print ATEmix
     * even when the route's class entry came from a per-component trigger
     * (the ATE entry is then skipped as a duplicate and the value would
     * otherwise survive only in the trace).
     */
    private array $ateResults = [];

    /**
     * Per-classify() aquatic-hazard accumulator.
     *
     * Structure:
     *   [route => [
     *       ['cas' => ..., 'name' => ..., 'conc' => float,
     *        'category' => 'Cat 1'|'Cat 2'|'Cat 3',
     *        'm_factor' => float, 'm_factor_source' => string,
     *        'source' => 'hazard_classification'|'cpd'|'manual_trade_secret'], …
     *   ]]
     *
     * route ∈ {'acute', 'chronic'}. applyAquaticSummation() consumes
     * this after the main loop and fires aquatic mixture classifications
     * via the GHS Annex I 4.1.3.5.5 weighted summation formulas.
     */
    private array $aquaticBuffer = [];

    /**
     * Per-classify() record of where the aquatic H-codes came from (audit #25),
     * exposed as $result['aquatic_basis'] via aquaticBasisResult():
     *   summation_codes - codes applyAquaticSummation() fired (keys)
     *   override_mode   - 'additive' | 'replace' | null (no FG override)
     *   override_codes  - aquatic H-codes named by the FG override payload
     *                     (h_statements, plus the defaults of any aquatic class)
     */
    private array $aquaticBasis = ['summation_codes' => [], 'override_mode' => null, 'override_codes' => []];

    /**
     * Audit #18: CAS numbers left out of classify() entirely (cas => name).
     * SDSGenerator sets it to the Settings inhalation-only CAS (carbon black,
     * TiO2, ...) present in a bound product (any raw-material line not
     * Solid/Powder). Their hazard rows, CPDs, exposure limits and summation /
     * ATE / aquatic contributions never enter classification, so the signal
     * word, pictograms, P-codes and most-severe consolidation come from the
     * remaining ingredients only. Kept across classify() calls on the same
     * instance; pass [] to clear.
     *
     * @var array<string,string>
     */
    private array $inhalationOnlyExcluded = [];

    /** Fluent: `(new HazardEngine())->excludeInhalationOnlyCas($casToName)->classify(...)`. */
    public function excludeInhalationOnlyCas(array $casToName): self
    {
        $this->inhalationOnlyExcluded = [];
        foreach ($casToName as $cas => $name) {
            $cas = trim((string) $cas);
            if ($cas !== '') {
                $this->inhalationOnlyExcluded[$cas] = (string) $name;
            }
        }
        return $this;
    }

    /**
     * Per-classify() Q3 flammability block (flammabilityFromProps()), exposed
     * as $result['flammability'] so Sections 13 and 14 classify from the SAME
     * flash point / IBP / physical state the engine used.
     */
    private array $flammability = [];

    /**
     * Per-classify() CAS => concentration of disclosed ingredients whose own
     * data carries a Flammable Liquids class (>= 1 %, the former physical
     * cut-off). They no longer classify the mixture; they are credited as
     * contributors of the flash-point-derived class (Section 3 attribution,
     * Section 14 technical names, 49 CFR 172.203(k)).
     */
    private array $flammableIngredients = [];

    /**
     * Per-classify() disclosed CAS => most severe OWN Flammable Liquids
     * category number (1-4) from the ingredient's data. Only used to credit
     * the ingredient's own H224-H227 in the per-CAS map (Section 3 / Section
     * 14 technical names); never classifies the mixture (Q3). The
     * flash-point MIXTURE code is not credited to contributors, so Section 3
     * never shows e.g. H227 against ethanol (own H225).
     */
    private array $flammableIngredientCats = [];

    /**
     * Run hazard classification for a composition.
     *
     * @param  array $composition  From Formula::getExpandedComposition()
     * @return array {
     *   hazard_classes: array,
     *   h_statements: array,
     *   p_statements: array,
     *   pictograms: string[],
     *   signal_word: string|null,
     *   exposure_limits: array,
     *   hazardous_cas: string[],
     *   cas_h_codes: array<string,string[]>,  // #37 per-CAS codes before consolidation
     *   ppe_recommendations: array,
     *   aquatic_components: array,   // per-CAS aquatic category + M-factor (Phase 4 buffer), for SDS Section 12
     *   aquatic_basis: array,        // summation_codes / override_mode / override_codes (audit #25), for SDS Section 12
     *   ate_results: array,          // per-route ATE summation results (audit #20), see $ateResults; #66: cleared in FG replace mode
     *   flammability: array,         // Q3: flash point / IBP / state / category 0-4 / basis / ibp_assumed the Flammable Liquids class was derived from
     *   trace: array,
     * }
     */
    /**
     * @param array|null $finishedGoodOverride Optional Phase-5 FG-level
     *     override. Expected shape:
     *       [
     *         'mode'       => 'none' | 'additive' | 'replace',
     *         'hazards'    => [
     *             'hazard_classes' => [['class' => ..., 'category' => ...], …]
     *                                  // or ['selected_hazards' => [<GHSHazardData keys>]]
     *             'h_statements' => ['H226', …] | 'H226,H319,…',
     *             'p_statements' => ['P210', …] | 'P210,…',
     *             'pictograms'   => ['GHS02', …] | 'GHS02,…',
     *             'signal_word'  => 'Warning' | 'Danger' | null,
     *         ],
     *         'rationale'  => '…',  // informational; logged in trace
     *         'set_by'     => int|null,
     *         'set_at'     => 'YYYY-MM-DD HH:MM:SS'|null,
     *       ]
     * @param array|null $flammabilityInputs Q3: ['flash_point_c' => ?float,
     *     'flash_point_greater_than' => bool, 'boiling_point_c' => ?float,
     *     'physical_state' => string] — the product flash point (formula_props),
     *     initial boiling point and resolved physical state. Null = not
     *     evaluated: no Flammable Liquids class at all (ingredient rows are
     *     still ignored).
     */
    public function classify(array $composition, ?array $finishedGoodOverride = null, ?array $flammabilityInputs = null): array
    {
        $this->trace = [];
        $this->summationBuffer = [];
        $this->ateBuffer = [];
        $this->acuteDisclosure = [];
        $this->acuteUnknown = [];
        $this->ateResults = [];
        $this->aquaticBuffer = [];
        $this->aquaticBasis = ['summation_codes' => [], 'override_mode' => null, 'override_codes' => []];
        // #23: seeded from the inputs (not null) so the ATE inhalation route
        // sees the product physical state during the main loop
        // (productIsDustForm()); applyFlammableLiquidsFromFlashPoint()
        // re-derives the same block from the same inputs later.
        $this->flammability = self::flammabilityFromProps($flammabilityInputs);
        $this->flammableIngredients = [];
        $this->flammableIngredientCats = [];
        $db = Database::getInstance();

        $allHClasses   = [];
        $allHStmts     = [];
        $allPStmts     = [];
        $allPictograms = [];
        $signalWord    = null;
        $exposureLimits = [];
        $hazardousCas   = [];

        $this->traceStep('start', 'Beginning hazard classification', [
            'component_count' => count($composition),
        ]);

        // Batch-load all hazard classifications and exposure limits upfront
        // to avoid N+1 queries (one per CAS number).
        $casNumbers = [];
        foreach ($composition as $component) {
            if ((float) $component['concentration_pct'] >= 0.01) {
                $casNumbers[] = $component['cas_number'];
            }
        }
        $casNumbers = array_unique($casNumbers);

        $hazardByCas = [];
        $limitsByCas = [];

        if (!empty($casNumbers)) {
            $placeholders = implode(',', array_fill(0, count($casNumbers), '?'));

            $allHazardRows = $db->fetchAll(
                "SELECT hc.*
                 FROM hazard_classifications hc
                 JOIN hazard_source_records hsr ON hsr.id = hc.hazard_source_record_id
                 WHERE hc.cas_number IN ({$placeholders}) AND hsr.is_current = 1
                 ORDER BY hsr.retrieved_at DESC",
                $casNumbers
            );
            foreach ($allHazardRows as $row) {
                $hazardByCas[$row['cas_number']][] = $row;
            }

            $allLimitRows = $db->fetchAll(
                "SELECT el.*
                 FROM exposure_limits el
                 JOIN hazard_source_records hsr ON hsr.id = el.hazard_source_record_id
                 WHERE el.cas_number IN ({$placeholders}) AND hsr.is_current = 1",
                $casNumbers
            );
            foreach ($allLimitRows as $row) {
                $limitsByCas[$row['cas_number']][] = $row;
            }
        }

        foreach ($composition as $component) {
            $cas  = $component['cas_number'];
            $conc = (float) $component['concentration_pct'];
            $name = $component['chemical_name'];

            // Skip trace-level components
            if ($conc < 0.01) {
                continue;
            }

            // Audit #18: inhalation-only CAS bound in a non-powder product
            // (see $inhalationOnlyExcluded) — no classes, codes or limits.
            if (isset($this->inhalationOnlyExcluded[(string) $cas])) {
                $this->traceStep('inhalation_only_excluded', "CAS {$cas} ({$name}) excluded: inhalation-only hazard, bound in a non-powder product", [
                    'cas' => $cas, 'concentration_pct' => $conc,
                ]);
                continue;
            }

            // --- Trade-secret row: no CAS, manual hazard JSON(s) attached ---
            // The composition row was synthesized by Formula::getExpandedComposition
            // for one or more raw materials flagged `hazardous_no_cas = 1`.
            // Merge each contributing RM's hazard JSON the same way a CPD would.
            // 100% concentration bypasses the cut-off checks only — the vendor has
            // explicitly declared these hazards apply regardless of dilution. The
            // ATE and aquatic summations use the RM's real share of the product
            // (#15; Formula stamps it on each JSON as _contribution_pct).
            if (!empty($component['manual_hazard_json']) && is_array($component['manual_hazard_json'])) {
                $hasHazards = false;
                foreach ($component['manual_hazard_json'] as $detIndex => $detJson) {
                    if (!is_array($detJson) || empty($detJson)) {
                        continue;
                    }
                    $parsed = $this->parseDeterminationStructure(
                        $detJson,
                        $cas,
                        $name,
                        100.0,
                        'manual (trade secret)',
                        self::tradeSecretContributionPct($detJson, $component),
                        // Each trade-secret raw material is its own ingredient,
                        // although they all share the CAS 'TRADE_SECRET'.
                        'TRADE_SECRET#' . $detIndex
                    );

                    if (empty($parsed['h_statements']) && empty($parsed['hazard_classes'])) {
                        continue;
                    }
                    $hasHazards = true;

                    foreach ($parsed['h_statements'] as $code => $stmt) {
                        $allHStmts[$code] = $stmt;
                    }
                    foreach ($parsed['p_statements'] as $code => $stmt) {
                        $allPStmts[$code] = $stmt;
                    }
                    foreach ($parsed['pictograms'] as $p) {
                        $allPictograms[$p] = true;
                    }
                    if ($parsed['signal_word'] !== null) {
                        $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                        $newPri = self::SIGNAL_HIERARCHY[$parsed['signal_word']] ?? 0;
                        if ($newPri > $curPri) {
                            $signalWord = $parsed['signal_word'];
                        }
                    }
                    foreach ($parsed['hazard_classes'] as $hcEntry) {
                        $allHClasses[] = $hcEntry;
                    }
                    foreach ($parsed['exposure_limits'] as $el) {
                        $exposureLimits[] = $el;
                    }
                }

                if ($hasHazards) {
                    // Section 3 uses 'TRADE_SECRET' as the CAS key so grouping by
                    // trade_secret_description collapses multiple contributions.
                    $hazardousCas['TRADE_SECRET'] = true;
                    $this->traceStep('trade_secret_applied', 'Trade-secret RMs contributed manual GHS classifications', [
                        'concentration_pct' => $conc,
                        'rm_count'          => count($component['manual_hazard_json']),
                    ]);
                }
                continue; // Skip the CAS-based path — no CAS to look up
            }

            // Look up hazard data from pre-fetched batch results
            $hazardData = $hazardByCas[$cas] ?? [];

            // Exposure limits from pre-fetched batch results
            $limits = $limitsByCas[$cas] ?? [];

            foreach ($limits as $limit) {
                $entry = [
                    'cas_number'        => $cas,
                    'chemical_name'     => $name,
                    'concentration_pct' => $conc,
                    'limit_type'        => $limit['limit_type'],
                    'value'             => $limit['value'],
                    'units'             => $limit['units'],
                ];
                if (!empty($limit['notes'])) {
                    $entry['notes'] = $limit['notes'];
                }
                $exposureLimits[] = $entry;
            }

            // Note: CAS is only marked hazardous below when a GHS classification
            // actually triggers (concentration >= cutoff) or a CPD applies.

            // Fall back to CAS number determination if no federal data
            if (empty($hazardData)) {
                $cpdResult = $this->applyCASDetermination($db, $cas, $name, $conc);
                if ($cpdResult !== null) {
                    // Only mark as hazardous if the determination actually has
                    // hazard classifications; a CPD with nothing checked should
                    // not cause the CAS to appear in Section 3.
                    // As of Phase 2, parseDeterminationStructure already strips
                    // H/P-codes, pictograms, and signal word when no hazard
                    // class clears its cutoff — so hazard_classes is the sole
                    // authoritative "did anything trigger" flag. h_statements
                    // is no longer a valid tie-breaker.
                    $hasHazards = !empty($cpdResult['hazard_classes']);
                    if (!$hasHazards) {
                        $this->traceStep('cpd_no_hazards', "CAS {$cas} has determination but no hazard class cleared its cutoff", [
                            'cas' => $cas, 'concentration' => $conc,
                        ]);
                        // Still merge exposure limits even if not hazardous —
                        // Section 8 reporting is independent of Section 3
                        // classification.
                        foreach ($cpdResult['exposure_limits'] as $el) {
                            $exposureLimits[] = $el;
                        }
                        continue;
                    }

                    $hazardousCas[$cas] = true;
                    // Merge determination data
                    foreach ($cpdResult['h_statements'] as $code => $stmt) {
                        $allHStmts[$code] = $stmt;
                    }
                    foreach ($cpdResult['p_statements'] as $code => $stmt) {
                        $allPStmts[$code] = $stmt;
                    }
                    foreach ($cpdResult['pictograms'] as $p) {
                        $allPictograms[$p] = true;
                    }
                    if ($cpdResult['signal_word'] !== null) {
                        $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                        $newPri = self::SIGNAL_HIERARCHY[$cpdResult['signal_word']] ?? 0;
                        if ($newPri > $curPri) {
                            $signalWord = $cpdResult['signal_word'];
                        }
                    }
                    foreach ($cpdResult['hazard_classes'] as $hcEntry) {
                        $allHClasses[] = $hcEntry;
                    }
                    // Exposure limits from determination
                    foreach ($cpdResult['exposure_limits'] as $el) {
                        $exposureLimits[] = $el;
                    }
                    $this->traceStep('cpd_applied', "CAS {$cas} uses CAS number determination", [
                        'cas' => $cas, 'h_count' => count($cpdResult['h_statements']),
                    ]);
                    continue;
                }

                // Nothing on file at all: how poisonous it is is unknown, and
                // A.1.3.6.2.4 corrects the whole-formula calculation for these
                // once they come to more than 10 %. Only ingredients of 1 % or
                // more count (A.1.3.3(a)).
                if (!$this->limits->isBefore() && $conc >= 1.0
                    && !isset(self::PRESUMED_NOT_ACUTELY_TOXIC[trim($cas)])) {
                    $this->acuteUnknown[$cas] = max($this->acuteUnknown[$cas] ?? 0.0, $conc);
                }
                $this->traceStep('no_data', "No hazard data for CAS {$cas} ({$name})", [
                    'cas' => $cas, 'concentration_pct' => $conc,
                ]);
                continue;
            }

            // #19/#20: per-class attribution of stored rows. Unreadable class
            // rows (PubChem 'Unclassified', generic "Acute Toxicity") become one
            // row per class their H-codes imply; a readable class with no usable
            // category takes the category its H-codes imply. Rows stored before
            // batch E are corrected here at run time.
            $hazardData = HazardRowNormalizer::expandRows($hazardData);

            // Whether anything on file reads as a hazard class. A row the
            // alias table cannot name and whose statements name no class
            // ('Unclassified' carrying one EUH sentence) says nothing about
            // how poisonous the ingredient is, so such an ingredient counts as
            // unknown below, exactly as one with no row at all does
            // (A.1.3.6.2.4; owner, 2026-12-30).
            $anyReadableClass = false;

            // Process each hazard classification
            foreach ($hazardData as $hc) {
                $className = (string) ($hc['class_name'] ?? '');
                $category  = (string) ($hc['category']   ?? '');

                // Prefer pre-backfilled canonical columns; fall back to runtime
                // normalisation for rows the backfill hasn't reached or that
                // arrived via a non-DB source.
                $canonical = $hc['class_name_canonical'] ?? null;
                if ($canonical === null || $canonical === '') {
                    $canonical = HazardClassAliases::normalize($className);
                }
                $categoryCanon = $hc['category_canonical'] ?? null;
                if ($categoryCanon === null || $categoryCanon === '') {
                    $categoryCanon = HazardClassAliases::normalizeCategory($category);
                }
                $anyReadableClass = $anyReadableClass || $canonical !== null;

                if ($canonical === null) {
                    $this->traceStep('class_name_unmapped', "CAS {$cas} class_name '{$className}' not in alias table; using default cutoff", [
                        'cas' => $cas, 'class_name' => $className, 'category' => $category,
                    ]);
                }

                // Q3 (audit #9): an ingredient's Flammable Liquids row never
                // classifies the mixture — physical hazards are not classified
                // by ingredient cut-off; the category comes from the product
                // flash point (applyFlammableLiquidsFromFlashPoint()).
                if ($canonical === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                    $this->recordFlammableIngredient($cas, $name, $conc, (string) ($categoryCanon ?? ''), 'hazard_classification');
                    continue;
                }

                // Check against GHS concentration cutoffs
                $cutoff = $this->getCutoff($canonical ?? '', $categoryCanon, (string) $cas, (string) $name);

                // Feed the summation buffer regardless of whether this
                // component individually triggers — a sub-threshold entry
                // still counts toward the mixture-level summation check.
                $this->addToSummationBuffer(
                    $canonical, $categoryCanon ?? '', $cas, $name, $conc,
                    'hazard_classification', $conc >= $cutoff, null, $category, self::rowHCodes($hc)
                );

                // Phase 3c: feed the ATE buffer for acute-toxicity routes.
                // Acute tox contributes to the mixture calc regardless of
                // per-component trigger, using explicit vendor ATE when
                // present or category-defaults at resolve time.
                $ateRoute = $this->canonicalToAteRoute($canonical, $hc);
                if ($ateRoute !== null && $categoryCanon !== null && $categoryCanon !== '') {
                    $explicitAte = $this->resolveExplicitAte($hc, $ateRoute);
                    $this->addToAteBuffer(
                        $ateRoute, $cas, $name, $conc, $categoryCanon,
                        $explicitAte['value'], $explicitAte['source'],
                        'hazard_classification'
                    );
                    // Appendix A works poisoning out from the whole formula, so
                    // this ingredient no longer classifies the product on its
                    // own. It is still a hazardous chemical in the product, and
                    // App. D 3(b) has it named in Section 3, which reads this
                    // list (Section 3 applies its own 0.1 % rule).
                }

                // Phase 4: feed the aquatic buffer with M-factor context.
                $aquaticRoute = $this->canonicalToAquaticRoute($canonical);
                if ($aquaticRoute !== null && $categoryCanon !== null && $categoryCanon !== '') {
                    $mFactor = $this->resolveMFactor($hc, $aquaticRoute);
                    $this->addToAquaticBuffer(
                        $aquaticRoute, $cas, $name, $conc, $categoryCanon,
                        $mFactor['value'], $mFactor['source'],
                        'hazard_classification'
                    );
                    // GHS Annex I 4.1.3: aquatic mixture classification is
                    // purely summation-based with M-factor weighting. There
                    // is no "single component at X% triggers mixture at this
                    // category" rule for aquatic like there is for health
                    // hazards — skip the per-component trigger path and let
                    // applyAquaticSummation() be the only path that can
                    // classify the mixture at an aquatic category.
                    $this->traceStep('aquatic_per_component_skipped', "CAS {$cas} aquatic — per-component trigger skipped; summation-only per GHS 4.1.3", [
                        'cas' => $cas, 'canonical' => $canonical, 'category' => $categoryCanon,
                        'concentration' => $conc,
                    ]);
                    continue;
                }

                if ($conc >= $cutoff) {
                    // Mark CAS as hazardous only when a GHS category actually triggers
                    $hazardousCas[$cas] = true;

                    $allHClasses[] = [
                        // #20: standard English display class / category so
                        // consolidation, grouping, translation and Section 2
                        // see one form whatever the source spelling
                        // ('Flammable liquids' / '3').
                        'class'              => $canonical !== null ? GHSHazardClass::displayName($canonical) : $className,
                        'category'           => HazardRowNormalizer::categoryDisplay($canonical, (string) $categoryCanon, $category),
                        'canonical'          => $canonical,
                        'category_canonical' => $categoryCanon,
                        'cas'                => $cas,
                        'chemical'           => $name,
                        'concentration_pct'  => $conc,
                        'cutoff_pct'         => $cutoff,
                    ];

                    // #19: only this row's own class contributes — its
                    // GHSHazardData defaults plus the row's codes that belong
                    // to that class (PubChem stored the substance's whole
                    // label on every class row).
                    $contrib = HazardRowNormalizer::contributionForRow($hc, $canonical, (string) $categoryCanon);
                    $sw = $contrib['signal_word'];
                    if ($sw !== null) {
                        $currentPriority = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                        $newPriority     = self::SIGNAL_HIERARCHY[$sw] ?? 0;
                        if ($newPriority > $currentPriority) {
                            $signalWord = $sw;
                        }
                    }
                    foreach ($contrib['h'] as $code => $stmt) {
                        $allHStmts[$code] = $stmt;
                    }
                    foreach ($contrib['p'] as $code => $stmt) {
                        $allPStmts[$code] = $stmt;
                    }
                    foreach ($contrib['pictograms'] as $p) {
                        $allPictograms[$p] = true;
                    }
                    if ($contrib['dropped'] !== []) {
                        $this->traceStep('row_codes_filtered', "CAS {$cas} {$className}: codes of other classes dropped", [
                            'cas' => $cas, 'canonical' => $canonical, 'category_canonical' => $categoryCanon,
                            'dropped' => $contrib['dropped'],
                        ]);
                    }

                    $this->traceStep('classified', "CAS {$cas} triggers {$className} {$category}", [
                        'cas' => $cas, 'class' => $className, 'category' => $category,
                        'canonical' => $canonical, 'category_canonical' => $categoryCanon,
                        'concentration' => $conc, 'cutoff' => $cutoff,
                    ]);
                } else {
                    $this->traceStep('below_cutoff', "CAS {$cas} below cutoff for {$className} {$category}", [
                        'cas' => $cas, 'class' => $className, 'category' => $category,
                        'canonical' => $canonical, 'category_canonical' => $categoryCanon,
                        'concentration' => $conc, 'cutoff' => self::traceCutoff($cutoff),
                    ]);
                }
            }

            // Rows on file, but not one of them names a hazard: nothing is
            // known about this ingredient's poisoning either (A.1.3.3(a):
            // 1 % and over; water and sugar are presumed not poisonous).
            if (!$anyReadableClass && !$this->limits->isBefore() && $conc >= 1.0
                && !isset(self::PRESUMED_NOT_ACUTELY_TOXIC[trim($cas)])) {
                $this->acuteUnknown[$cas] = max($this->acuteUnknown[$cas] ?? 0.0, $conc);
            }
        }

        // Ingredients the acute-toxicity calculation was fed: still named in
        // Section 3 even when the calculation classifies nothing (see $acuteDisclosure).
        foreach ($this->acuteDisclosure as $acuteCas => $_) {
            $hazardousCas[(string) $acuteCas] = true;
        }

        // Phase 3: apply GHS summation rules before precedence / consolidation.
        // Any (class, category) whose combined component concentrations clear
        // the summation threshold classifies the mixture, contributing default
        // H/P-codes / pictograms / signal word for that category.
        $this->applySummationRules(
            $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
        );

        // Phase 3c: acute-toxicity mixture classification via ATE harmonic mean.
        // Runs per-route (oral, dermal, inhalation-vapour, inhalation-dust),
        // using vendor / CPD ATE values when present and GHS Table 3.1.2
        // category-default ATEs when not. Skipped per route when a
        // per-component trigger already classified the mixture on that route.
        $this->applyATECalculation(
            $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
        );

        // Phase 4: aquatic-hazard mixture classification with M-factor
        // weighting. Each Cat 1 contributor's concentration is multiplied
        // by its M-factor before summation; cross-category Cat 2/3 chronic
        // rules chain Cat 1 through 10×/100× further multipliers.
        $this->applyAquaticSummation(
            $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
        );

        // Q3 (audit #9): mixture Flammable Liquids category from the product
        // flash point + initial boiling point, the one flammability source for
        // Sections 2, 5, 7, 10, 13 and 14. Runs before the FG override so an
        // operator's additive / replace override still wins.
        $this->applyFlammableLiquidsFromFlashPoint(
            $flammabilityInputs,
            $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
        );

        // Phase 5: finished-good hazard override. Applied after every
        // composition-derived rule so additive mode layers on top and
        // replace mode can cleanly discard earlier contributions.
        if ($finishedGoodOverride !== null) {
            $this->applyFinishedGoodOverride(
                $finishedGoodOverride,
                $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord
            );
        }

        // #66 / Q6: acute-toxicity Category 5 is not adopted by OSHA HazCom
        // (29 CFR 1910.1200 App. A.1); drop it so Sections 2, 4 and 11 agree.
        $this->dropUnadoptedAcuteCategories(
            $allHClasses, $allHStmts, $allPStmts, $signalWord, $hazardousCas,
            (string) ($finishedGoodOverride['mode'] ?? 'none') === 'replace'
        );

        // Audit #25: one aquatic H-code per route. consolidateHazardClasses()
        // keeps one category per class; the H-statements must agree, so an
        // additive override H410 over a summation H411 (or a CPD / trade-secret
        // H411 next to a summation H410) prints only the more severe code.
        $this->dropLessSevereAquaticCodes($allHStmts);
        // Q3: likewise one Flammable Liquids H-code (H224 > H225 > H226 > H227).
        $this->dropLessSevereFlammableCodes($allHStmts);

        // Apply pictogram precedence rules
        $finalPictograms = $this->applyPictogramPrecedence(array_keys($allPictograms));

        // #37: per-CAS H-codes BEFORE consolidation. consolidateHazardClasses()
        // keeps one entry per class, so a second CAS in the same class would
        // lose its code in Section 3 and in the Section 14 technical names.
        $casHCodes = $this->buildCasHCodeMap($allHClasses);

        // A12(b) / T4a: STOT target organs + route (cas_master.stot_*) for the
        // H370-H373 this product prints. Language-free; SDSGenerator fills the
        // statement text per sheet language. Needs the per-CAS map above and
        // the UNconsolidated classes (override / trade-secret sources).
        $stot = StotTargetOrgans::resolve(
            array_keys($allHStmts),
            $casHCodes,
            $allHClasses,
            StotTargetOrgans::loadByCas($db, StotTargetOrgans::casCarryingStot($casHCodes))
        );
        if ($stot['details'] !== [] || $stot['incomplete'] !== []) {
            $this->traceStep('stot_target_organs', 'STOT target organs resolved from cas_master', $stot);
        }

        // Consolidate hazard classes: keep only the most severe category per class,
        // then sort by GHS group order (physical > health > environmental) and severity
        $allHClasses = $this->consolidateHazardClasses($allHClasses);

        // Attach per-class H-codes to each surviving hazard_class entry so
        // renderers (PDF Section 2, HTML preview) can display the code(s)
        // inline with the class name — e.g. "Skin Sensitization (Category 1) — H317"
        // — rather than making operators cross-reference the flat H-statement
        // list at the bottom of the section.
        foreach ($allHClasses as &$hcRef) {
            $hcCanonical = (string) ($hcRef['canonical'] ?? '');
            $hcCategory  = (string) ($hcRef['category_canonical'] ?? '');
            if ($hcCanonical !== '' && $hcCategory !== '') {
                // #40: pick the entry by its display category too, so STOT SE
                // 'Category 3 (Narcotic Effects)' shows H336, not RI's H335.
                $entry = HazardRowNormalizer::entryFor($hcCanonical, $hcCategory, (string) ($hcRef['category'] ?? ''));
                // A category the tables do not list keeps the codes it was
                // stamped with (fireMixtureClass borrows them from the class's
                // most severe line), instead of losing them here.
                $hcRef['h_codes'] = $entry['h_codes'] ?? ($hcRef['h_codes'] ?? []);
            } else {
                $hcRef['h_codes'] = [];
            }
        }
        unset($hcRef);

        // Owner, 2026-12-29: one skin code and one eye code. After the class
        // lines are settled above, so a line is never left with a statement the
        // sheet no longer prints.
        if (!$this->limits->isBefore()) {
            $this->dropLessSevereSkinEyeCodes($allHStmts, $allHClasses);
        }

        // #39: P281 was withdrawn in GHS Rev. 6 (merged into P280). PubChem
        // lists, CPDs, trade-secret JSON and the FG override can still carry
        // it; map it once here so no section ever prints P281.
        $allPStmts = GHSStatements::replaceWithdrawnPCodes($allPStmts);

        // Sort H and P statements by code
        $hStatements = array_values($allHStmts);
        $pStatements = array_values($allPStmts);
        usort($hStatements, fn($a, $b) => strcmp($a['code'], $b['code']));
        usort($pStatements, fn($a, $b) => strcmp($a['code'], $b['code']));

        // Resolve missing statement text from the GHS standard reference
        $hStatements = GHSStatements::resolveHStatements($hStatements);
        $pStatements = GHSStatements::resolvePStatements($pStatements);

        // Derive PPE recommendations from the classified H/P codes
        $ppeRecommendations = self::derivePPE($hStatements, $pStatements);

        $this->traceStep('complete', 'Hazard classification complete', [
            'limits'             => $this->limitsName(),
            'hazard_class_count' => count($allHClasses),
            'h_statement_count'  => count($hStatements),
            'pictogram_count'    => count($finalPictograms),
            'signal_word'        => $signalWord,
            'hazardous_cas_count' => count($hazardousCas),
        ]);

        return [
            'hazard_classes'      => $allHClasses,
            'h_statements'        => $hStatements,
            'p_statements'        => $pStatements,
            'pictograms'          => $finalPictograms,
            'signal_word'         => $signalWord,
            // Dedupe exposure limits by (cas, limit_type, value, units) —
            // notes are not part of the key (#64). If the regulatory seed gets re-run and leaves two
            // hazard_source_records rows marked is_current = 1 for the
            // same CAS (one per OSHA/NIOSH/ACGIH source, each with an
            // identical copy of the same limits), the JOIN in the main
            // loop above produces duplicate limit entries. That used to
            // surface as "Carbon Black REL-TWA 3.5 mg/m3" appearing
            // twice in Section 8 of the generated SDS. Dedup here keeps
            // the first occurrence so operators see one row per unique
            // limit, regardless of the source data's cleanliness.
            'exposure_limits'     => self::dedupeExposureLimits($exposureLimits),
            'hazardous_cas'       => array_keys($hazardousCas),
            // #37 per-CAS H-codes recorded before consolidation; read through
            // TransportClassifier::casHCodeMap() (Section 3 cell, Section 14 names).
            'cas_h_codes'         => $casHCodes,
            // A12(b) / T4a: H370-H373 => organs / route when every CAS behind the
            // code has them (SDSGenerator::applyStotTargetOrgans fills the text);
            // 'stot_incomplete' feeds an operator warning only.
            'stot_details'        => $stot['details'],
            'stot_incomplete'     => $stot['incomplete'],
            'ppe_recommendations' => $ppeRecommendations,
            // Per-component aquatic classification + M-factor, flattened
            // from the Phase 4 aquatic buffer so SDS Section 12 can print a
            // component table without re-deriving it. Mixture-level
            // classification is still decided solely by
            // applyAquaticSummation() above.
            'aquatic_components'  => $this->buildAquaticComponentSummary(),
            // Source of the aquatic H-codes (audit #25) so Section 12 can say
            // whether the classification came from the summation or the
            // finished-good override.
            'aquatic_basis'       => $this->aquaticBasisResult(),
            // Per-route ATE summation results (audit #20) — see $ateResults.
            'ate_results'         => $this->ateResults,
            'flammability'        => $this->flammability, // Q3: read by SDS Sections 13 / 14
            // Which percentage limits classified this product (HazardLimits).
            // Never printed; the trace and the "what would change" report read it.
            'limits'              => $this->limitsName(),
            // The share of the formula with no toxicity data on file at all
            // (A.1.3.6.2.4; 0 under the old limits). Appendix C 3.3 asks for
            // this on the label and the sheet once it passes 1 %, which is not
            // written anywhere yet — see docs/operations.md.
            'acute_unknown_pct'   => $this->unknownAcutePct(),
            // Q3: disclosed CAS (>= 1 %) whose own data carries a Flammable
            // Liquids class (CAS => conc); read by the generator's
            // missing-raw-material-flash-point warning. Never classifies.
            'flammable_ingredients' => $this->flammableIngredients,
            'trace'               => $this->trace,
        ];
    }

    /**
     * Drop duplicate rows from the exposure_limits array, keyed by
     * (cas_number, limit_type, value, units) — #64: notes are NOT part of the
     * key, so the same limit imported with different notes prints once. The
     * first row is kept (stable order); if its notes are blank it adopts the
     * first non-blank notes of a duplicate.
     */
    private static function dedupeExposureLimits(array $limits): array
    {
        $seen   = [];
        $unique = [];
        foreach ($limits as $el) {
            $value = trim((string) ($el['value'] ?? ''));
            if (is_numeric($value)) {
                $value = (string) (float) $value;
            }
            $key = implode('|', [
                (string) ($el['cas_number'] ?? ''),
                strtoupper(trim((string) ($el['limit_type'] ?? ''))),
                $value,
                strtolower(trim((string) ($el['units'] ?? ''))),
            ]);
            if (isset($seen[$key])) {
                $i = $seen[$key];
                if (trim((string) ($unique[$i]['notes'] ?? '')) === '' && trim((string) ($el['notes'] ?? '')) !== '') {
                    $unique[$i]['notes'] = $el['notes'];
                }
                continue;
            }
            $seen[$key] = count($unique);
            $unique[]   = $el;
        }
        return $unique;
    }

    /**
     * PPE tiers that are good-practice baselines rather than hazard-driven.
     * Section 2 shows a PPE field only when its tier is NOT one of these.
     */
    public const PPE_BASELINE_TIERS = ['general', 'none'];

    /** Output fields of derivePPE(), in Section 8 print order. */
    public const PPE_FIELDS = ['respiratory', 'hand_protection', 'eye_protection', 'skin_protection'];

    /**
     * Derive PPE tiers from the classified H-statements.
     *
     * Each field maps to one translation key, section8.ppe.<field>.<tier>
     * in templates/translations/{en,es,fr,de}.php, so the sentence is
     * rendered in the SDS language by SDSGenerator::resolvePPE(). Tiers
     * 'general' (product is classified, but no H-code on this route) and
     * 'none' (no H-codes at all) are baselines, see PPE_BASELINE_TIERS;
     * every other tier is hazard-driven.
     *
     * P-statements are accepted for signature compatibility but do not
     * influence the result: P280/P284/P285 are themselves assigned from
     * the same H-codes, so keying on them duplicated the H-code logic.
     *
     * @param  array $hStatements  [['code' => 'H225', 'text' => '...'], ...]
     * @param  array $pStatements  Ignored (kept for signature compatibility)
     * @return array<string, array{tier: string, key: string}>  keyed by PPE_FIELDS
     */
    public static function derivePPE(array $hStatements, array $pStatements = []): array
    {
        // Individual H-codes (combined codes like H300+H310+H330 are split)
        $hCodes = [];
        foreach ($hStatements as $s) {
            $code = trim((string) ($s['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            foreach (explode('+', $code) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $hCodes[$part] = true;
                }
            }
        }
        $classified = $hCodes !== [];
        $has = static function (array $codes) use ($hCodes): bool {
            return array_intersect_key($hCodes, array_flip($codes)) !== [];
        };

        // Systemic / chronic health codes: the route of exposure is not
        // specified by the code, so they raise the conditional respirator,
        // glove and clothing tiers.
        $systemic = ['H340', 'H341', 'H350', 'H351', 'H360', 'H361', 'H370', 'H371', 'H372', 'H373'];

        // ── Respiratory Protection ──
        if ($has(['H330', 'H331'])) {
            $respiratory = 'scba';
        } elseif ($has(['H334'])) {
            $respiratory = 'sensitizer';
        } elseif ($has(array_merge(['H332', 'H333', 'H335', 'H336'], $systemic))) {
            $respiratory = 'cartridge';
        } else {
            $respiratory = $classified ? 'general' : 'none';
        }

        // ── Hand Protection ──
        if ($has(['H310', 'H311', 'H314'])) {
            $hand = 'impervious';
        } elseif ($has(['H317'])) {
            $hand = 'sensitizer';
        } elseif ($has(array_merge(['H312', 'H313', 'H315', 'H316'], $systemic))) {
            $hand = 'resistant';
        } else {
            $hand = $classified ? 'general' : 'none';
        }

        // ── Eye Protection ──
        if ($has(['H314', 'H318'])) {
            $eye = 'goggles_faceshield';
        } elseif ($has(['H319'])) {
            $eye = 'goggles';
        } elseif ($has(['H320'])) {
            $eye = 'glasses';
        } else {
            $eye = $classified ? 'general' : 'none';
        }

        // ── Skin / Body Protection ──
        if ($has(['H310', 'H311', 'H314'])) {
            $skin = 'suit';
        } elseif ($has(array_merge(['H312', 'H313', 'H315', 'H316', 'H317'], $systemic))) {
            $skin = 'clothing';
        } else {
            $skin = $classified ? 'general' : 'none';
        }

        $tiers = [
            'respiratory'     => $respiratory,
            'hand_protection' => $hand,
            'eye_protection'  => $eye,
            'skin_protection' => $skin,
        ];
        $out = [];
        foreach ($tiers as $field => $tier) {
            $out[$field] = ['tier' => $tier, 'key' => 'section8.ppe.' . $field . '.' . $tier];
        }
        return $out;
    }

    /**
     * Get the concentration cutoff for a canonical hazard class code + category.
     *
     * Inputs are expected to be normalised via HazardClassAliases. Callers
     * that hand in NULL / unknown-code inputs get the conservative 1%
     * default — matches pre-Phase-1 behaviour for physical hazards and
     * any unrecognised classification.
     *
     * @param string      $canonical  GHSHazardClass::* code (or '' / unknown)
     * @param string|null $category   Canonicalised category ('Cat 1', 'Cat 2A', …)
     */
    private function getCutoff(string $canonical, ?string $category, string $cas = '', string $name = ''): float
    {
        if (!$this->limits->isBefore()) {
            // Appendix A: an ingredient of a class that is only ever calculated
            // from the whole formula (acute toxicity) gives INF, so nothing
            // triggers on it alone.
            return $this->limits->cutoff($canonical, $category, $this->limits->rule($cas, $name));
        }
        if ($canonical === '' || !isset(self::HEALTH_CUTOFFS[$canonical])) {
            // Physical / environmental / unknown canonical codes → 1% default.
            // Preserves the pre-Phase-1 "Flammable and anything else lands at 1%"
            // behaviour. Phase 2+ may tighten this per-class.
            return 1.0;
        }

        $categories = self::HEALTH_CUTOFFS[$canonical];
        if ($category !== null && $category !== '' && isset($categories[$category])) {
            return $categories[$category];
        }

        // Return the most conservative (smallest) cutoff for the class when
        // the category is missing or unrecognised — matches pre-Phase-1 min()
        // fallback behaviour.
        return (float) min($categories);
    }

    /**
     * v1.11: the cut-off of a category read from a free-text class name. One
     * the table lacks is looked up without its letter ('Cat 1B' as 'Cat 1'),
     * else the class's highest cut-off applies ("Acute Tox. 5": 1 %), not
     * getCutoff()'s lowest. No category: getCutoff() as for the class.
     */
    private function freeTextCutoff(string $canonical, string $category, string $cas = '', string $name = ''): float
    {
        if (!$this->limits->isBefore()) {
            return $this->limits->cutoff($canonical, $category !== '' ? $category : null, $this->limits->rule($cas, $name));
        }
        $table = self::HEALTH_CUTOFFS[$canonical] ?? null;
        if ($category === '' || $table === null || isset($table[$category])) {
            return $this->getCutoff($canonical, $category !== '' ? $category : null);
        }
        $number = (string) preg_replace('/[A-D]$/', '', $category);
        return (float) ($table[$number] ?? max($table));
    }

    /**
     * Map a canonical aquatic class code to its aquatic summation route key.
     * Returns null for non-aquatic codes.
     */
    private function canonicalToAquaticRoute(?string $canonical): ?string
    {
        return match ($canonical) {
            GHSHazardClass::AQUATIC_ACUTE   => 'acute',
            GHSHazardClass::AQUATIC_CHRONIC => 'chronic',
            default                         => null,
        };
    }

    /**
     * Pull the M-factor for the given aquatic route out of a
     * hazard_classifications row or CPD determination-JSON array.
     * Returns 1.0 and source='default' when no explicit value is present
     * (per GHS Annex I 4.1.3.4 default).
     */
    private function resolveMFactor(array $row, string $route, string $source = 'vendor'): array
    {
        $col = self::AQUATIC_M_FACTOR_COLUMN[$route] ?? null;
        if ($col !== null && isset($row[$col]) && $row[$col] !== null && $row[$col] !== '') {
            $val = (float) $row[$col];
            if ($val > 0) {
                return ['value' => $val, 'source' => $source];
            }
        }
        return ['value' => 1.0, 'source' => 'default'];
    }

    /**
     * Record an aquatic-hazard contribution into the aquaticBuffer.
     * Called for every component that carries an aquatic classification
     * — regardless of whether the per-component cutoff fires. The
     * summation formulas in GHS Annex I 4.1.3.5.5 weight contributors
     * by M-factor, so every contributor participates.
     */
    private function addToAquaticBuffer(
        string $route,
        string $cas,
        string $name,
        float $conc,
        string $category,
        float $mFactor,
        string $mFactorSource,
        string $source,
        ?string $contributorKey = null
    ): void {
        if (!isset(self::AQUATIC_SUMMATION_RULES[$route])) {
            return;
        }
        $this->aquaticBuffer[$route][] = [
            'cas'             => $cas,
            'key'             => $contributorKey ?? $cas,
            'name'            => $name,
            'conc'            => $conc,
            'category'        => $category,
            'm_factor'        => $mFactor,
            'm_factor_source' => $mFactorSource,
            'source'          => $source,
        ];
    }

    /**
     * Flatten the aquatic buffer into one row per CAS for SDS Section 12.
     *
     * Each row: cas, name, conc (the composition-line concentration; the
     * same CAS is buffered once per route per line, so max() keeps the
     * line value rather than doubling it), acute_category / acute_m_factor /
     * acute_m_factor_source and chronic_category / chronic_m_factor /
     * chronic_m_factor_source (null when the CAS carries no classification
     * on that route). Categories are canonical ('Cat 1' … 'Cat 4').
     * M-factor source is 'vendor' | 'cpd' | 'default' (default = 1.0 per
     * GHS Rev. 7 4.1.3.5.5.5 when no explicit value is on file).
     * Rows are ordered by descending concentration, then CAS.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildAquaticComponentSummary(): array
    {
        $rows = [];
        foreach (['acute', 'chronic'] as $route) {
            foreach ($this->aquaticBuffer[$route] ?? [] as $c) {
                $cas = (string) ($c['cas'] ?? '');
                if ($cas === '') {
                    continue;
                }
                if (!isset($rows[$cas])) {
                    $rows[$cas] = [
                        'cas'                     => $cas,
                        'name'                    => (string) ($c['name'] ?? ''),
                        'conc'                    => 0.0,
                        'acute_category'          => null,
                        'acute_m_factor'          => null,
                        'acute_m_factor_source'   => null,
                        'chronic_category'        => null,
                        'chronic_m_factor'        => null,
                        'chronic_m_factor_source' => null,
                    ];
                }
                $rows[$cas]['conc'] = max((float) $rows[$cas]['conc'], (float) ($c['conc'] ?? 0));
                $rows[$cas][$route . '_category']        = (string) ($c['category'] ?? '');
                $rows[$cas][$route . '_m_factor']        = (float) ($c['m_factor'] ?? 1.0);
                $rows[$cas][$route . '_m_factor_source'] = (string) ($c['m_factor_source'] ?? 'default');
            }
        }
        $rows = array_values($rows);
        usort($rows, static function (array $a, array $b): int {
            if ($a['conc'] !== $b['conc']) {
                return $b['conc'] <=> $a['conc'];
            }
            return strcmp($a['cas'], $b['cas']);
        });
        return $rows;
    }

    /**
     * Map a canonical acute-toxicity class code to its ATE route key.
     * Returns null for non-acute-tox codes. Inhalation (#23): the dust/mist
     * route when the product is a Solid or Powder (the classify() Q3
     * flammability inputs' physical_state) or when the row carries a
     * dust/mist ATE but no vapour ATE; otherwise the vapour route.
     *
     * @param array $row hazard_classifications row, CPD determination JSON
     *                   or trade-secret manual hazard JSON
     */
    private function canonicalToAteRoute(?string $canonical, array $row = []): ?string
    {
        return match ($canonical) {
            GHSHazardClass::ACUTE_TOXICITY_ORAL       => 'oral',
            GHSHazardClass::ACUTE_TOXICITY_DERMAL     => 'dermal',
            GHSHazardClass::ACUTE_TOXICITY_INHALATION => $this->inhalationAteRoute($row),
            default                                   => null,
        };
    }

    /** #23: inhalation ATE route for one contributor row. */
    private function inhalationAteRoute(array $row): string
    {
        if ($this->productIsDustForm()) {
            return 'inhalation_dust';
        }
        $has = static function (string $col) use ($row): bool {
            return isset($row[$col]) && is_numeric($row[$col]) && (float) $row[$col] > 0;
        };
        if ($has('ate_inhalation_dust_mg_l_4h') && !$has('ate_inhalation_vapor_mg_l_4h')) {
            return 'inhalation_dust';
        }
        return 'inhalation_vapor';
    }

    /**
     * #23: Solid / Powder products are assessed on the dust/mist route.
     * Reads the physical state classify() received in its Q3 flammability
     * inputs ($this->flammability is seeded from them at the start of
     * classify()); unknown / Liquid / Paste / Gel = vapour route.
     */
    private function productIsDustForm(): bool
    {
        $state = (string) ($this->flammability['physical_state'] ?? '');
        return in_array(mb_strtolower(trim($state)), ['solid', 'powder'], true);
    }

    /**
     * #15: a trade-secret declaration's real share of the product (%),
     * stamped by Formula::getExpandedComposition as _contribution_pct.
     * Falls back to the whole TRADE_SECRET bucket (never 100 %) when the
     * JSON carries no stamp (resale sheets, older callers).
     */
    private static function tradeSecretContributionPct(array $detJson, array $component): float
    {
        $stamped = $detJson['_contribution_pct'] ?? null;
        if (is_numeric($stamped) && (float) $stamped > 0) {
            return (float) $stamped;
        }
        return (float) ($component['concentration_pct'] ?? 0);
    }

    /**
     * Pull an explicit ATE value out of a hazard_classifications row (or
     * CPD determination JSON) for the given route. Returns
     *   ['value' => float|null, 'source' => 'vendor'|'cpd'|'unknown']
     * so the caller can feed the ATE buffer with accurate provenance.
     *
     * For the inhalation route we also probe the dust/mist column as a
     * fallback — rare for ink/coatings catalogs but correct when present.
     */
    private function resolveExplicitAte(array $row, string $route, string $source = 'vendor'): array
    {
        $col = self::ATE_ROUTE_COLUMN[$route] ?? null;
        if ($col !== null && isset($row[$col]) && $row[$col] !== null && $row[$col] !== '') {
            return ['value' => (float) $row[$col], 'source' => $source];
        }
        return ['value' => null, 'source' => 'unknown'];
    }

    /**
     * Record an acute-toxicity contribution into the ATE accumulator.
     *
     * Called for every component that carries an acute-toxicity
     * classification — regardless of whether the per-component cutoff
     * fired. The ATE mixture formula uses ALL acute-tox contributors,
     * not just the ones that triggered individually.
     *
     * $ate values arrive pre-resolved:
     *   null   — no explicit value; applyATECalculation falls back to
     *            the GHS Table 3.1.2 category-default before inclusion
     *   float  — explicit LD50/LC50 in the route's native units
     *
     * $ateSource is one of 'vendor', 'cpd', 'category_default'.
     */
    private function addToAteBuffer(
        string $route,
        string $cas,
        string $name,
        float $conc,
        string $category,
        ?float $ate,
        string $ateSource,
        string $source,
        ?string $contributorKey = null
    ): void {
        if (!isset(self::ATE_CATEGORY_RANGES[$route])) {
            return;
        }
        // Appendix A works poisoning out from the whole formula, so this
        // ingredient no longer classifies the product on its own. It is still a
        // hazardous chemical in the product, and App. D 3(b) has it named in
        // Section 3, which reads hazardous_cas (and applies its own 0.1 % rule).
        if (!$this->limits->isBefore()) {
            $this->acuteDisclosure[$cas] = true;
        }
        $this->ateBuffer[$route][] = [
            'cas'        => $cas,
            'key'        => $contributorKey ?? $cas,
            'name'       => $name,
            'conc'       => $conc,
            'category'   => $category,
            'ate'        => $ate,
            'ate_source' => $ateSource,
            'source'     => $source,
        ];
    }

    /**
     * Appendix A: one contribution per ingredient, whatever number of rows,
     * sources or old copies it has. $rank gives the sort key of a row (lowest
     * wins). Only used while an OSHA set is in use.
     *
     * @param  list<array>                   $rows
     * @param  callable(array): list<float|int> $rank
     * @return list<array>
     */
    private static function oneContributionPerIngredient(array $rows, callable $rank): array
    {
        $best = [];
        foreach ($rows as $row) {
            // Every trade-secret raw material of a formula shares the CAS
            // 'TRADE_SECRET', so they carry their own key: they are different
            // ingredients and each one's share counts.
            $key = (string) ($row['key'] ?? $row['cas'] ?? '');
            if (!isset($best[$key]) || $rank($row) < $rank($best[$key])) {
                $best[$key] = $row;
            }
        }
        return array_values($best);
    }

    /**
     * Record a (class, category) contribution from a single component into
     * the summation accumulator. Safe to call for every hazard entry the
     * engine sees, triggered or not — entries for classes without a
     * SUMMATION_RULES entry are silently dropped so the buffer stays focused.
     */
    private function addToSummationBuffer(
        ?string $canonical,
        string $category,
        string $cas,
        string $name,
        float $conc,
        string $source,
        bool $triggeredDirectly,
        ?string $contributorKey = null,
        string $categoryDisplay = '',
        array $hCodes = []
    ): void {
        if ($canonical === null || $canonical === '') {
            return;
        }
        $stored = $category;
        if ($this->limits->isBefore()) {
            if (!isset(self::SUMMATION_RULES[$canonical][$category])) {
                return;
            }
        } else {
            // A sub-category the old tables had no line for ('Skin Corr. 1B')
            // is counted with its category, so it is no longer left out.
            $category = $this->limitCategory($canonical, $category);
            if ($category === '') {
                return;
            }
        }
        $this->summationBuffer[$canonical][$category][] = [
            'cas'                => $cas,
            'key'                => $contributorKey ?? $cas,
            'name'               => $name,
            'conc'               => $conc,
            'source'             => $source,
            'triggered_directly' => $triggeredDirectly,
            // What the ingredient's own data said, before it was counted
            // toward a limit: note b of Table A.3.3 needs to know whether every
            // eye irritant was Category 2B, and A.8.3.4.5 which effect an
            // organ-damage Category 3 row names.
            'category_stored'    => $stored,
            'category_display'   => $categoryDisplay,
            'own_codes'          => array_values(array_map('strval', $hCodes)),
        ];
    }

    /**
     * After the main component loop, iterate every SUMMATION_RULES entry
     * and fire mixture-level classifications whose combined concentration
     * meets the GHS Annex I / 29 CFR 1910.1200 App A summation threshold.
     *
     * Skips any (class, category) already classified by a per-component
     * trigger — summation only fills gaps where no single component
     * reached its own cutoff but the combined mass does.
     */
    private function applySummationRules(
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        if (!$this->limits->isBefore()) {
            $this->applyOshaSummation($allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas);
            return;
        }
        foreach (self::SUMMATION_RULES as $canonical => $categoryThresholds) {
            foreach ($categoryThresholds as $category => $threshold) {
                $contributors = $this->summationBuffer[$canonical][$category] ?? [];
                if (empty($contributors)) {
                    continue;
                }

                $sum = 0.0;
                foreach ($contributors as $c) {
                    $sum += (float) $c['conc'];
                }

                if ($sum < $threshold) {
                    continue;
                }

                if ($this->alreadyClassified($allHClasses, $canonical, $category)) {
                    continue;
                }

                $this->traceStep('summation_triggered', "Summation rule fired for {$canonical} {$category}", [
                    'canonical'    => $canonical,
                    'category'     => $category,
                    'sum_pct'      => $sum,
                    'threshold_pct' => $threshold,
                    'contributors' => array_map(fn($c) => [
                        'cas' => $c['cas'], 'conc' => $c['conc'], 'source' => $c['source'],
                        'triggered_directly' => $c['triggered_directly'],
                    ], $contributors),
                ]);

                $defaults = $this->getDefaultsForClassCategory($canonical, $category);

                $allHClasses[] = [
                    'class'              => GHSHazardClass::displayName($canonical),
                    'category'           => $defaults['category_display'] ?? $category,
                    'canonical'          => $canonical,
                    'category_canonical' => $category,
                    'cas'                => 'MIXTURE',
                    'chemical'           => 'Multiple components (summation)',
                    'concentration_pct'  => $sum,
                    'cutoff_pct'         => $threshold,
                    'source'             => 'summation',
                    // Carry the H-codes + contributor CAS list on the
                    // mixture entry so Section 3 can attribute each
                    // H-code back to the CAS numbers that drove it,
                    // even though the classification fires at mixture
                    // level rather than per-component.
                    'h_codes'            => array_values($defaults['h_codes'] ?? []),
                    'contributors'       => array_values(array_unique(array_filter(
                        array_map(fn($c) => (string) $c['cas'], $contributors),
                        fn($cas) => $cas !== '' && $cas !== 'TRADE_SECRET'
                    ))),
                ];

                foreach ($defaults['h_codes'] as $hc) {
                    if (!isset($allHStmts[$hc])) {
                        $allHStmts[$hc] = ['code' => $hc, 'text' => ''];
                    }
                }
                foreach ($defaults['p_codes'] as $pc) {
                    if (!isset($allPStmts[$pc])) {
                        $allPStmts[$pc] = ['code' => $pc, 'text' => ''];
                    }
                }
                foreach ($defaults['pictograms'] as $pict) {
                    $allPictograms[$pict] = true;
                }
                if ($defaults['signal_word'] !== null) {
                    $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                    $newPri = self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0;
                    if ($newPri > $curPri) {
                        $signalWord = $defaults['signal_word'];
                    }
                }

                foreach ($contributors as $c) {
                    $casId = (string) $c['cas'];
                    if ($casId === '' || $casId === 'TRADE_SECRET') {
                        continue;
                    }
                    $hazardousCas[$casId] = true;
                }
            }
        }

        // Phase 3b: cross-category summation rules. A Cat 1 contributor
        // counts 10× toward Cat 2 classification for certain classes
        // (skin/eye corrosion/irritation, STOT-SE, STOT-RE). Run after
        // the simple rules so alreadyClassified correctly sees any Cat 1
        // that was just stamped by the simple path.
        foreach (self::CROSS_CATEGORY_SUMMATION_RULES as $canonical => $targetCategories) {
            foreach ($targetCategories as $targetCategory => $rule) {
                // If a more-severe category is already classified for this
                // class, Cat 2 would be dropped by consolidation anyway —
                // skip the work.
                if ($this->moreSevereAlreadyClassified($allHClasses, $canonical, $targetCategory)) {
                    continue;
                }

                // Skip if the target category itself already fired (via
                // per-component trigger or the simple summation pass).
                if ($this->alreadyClassified($allHClasses, $canonical, $targetCategory)) {
                    continue;
                }

                $weightedSum     = 0.0;
                $contributorRows = [];
                foreach ($rule['contributors'] as $contribSpec) {
                    $bucket = $this->summationBuffer[$canonical][$contribSpec['category']] ?? [];
                    foreach ($bucket as $c) {
                        $contribution = (float) $c['conc'] * (float) $contribSpec['weight'];
                        $weightedSum += $contribution;
                        $contributorRows[] = [
                            'cas'               => $c['cas'],
                            'source_category'   => $contribSpec['category'],
                            'source_conc'       => $c['conc'],
                            'weight'            => $contribSpec['weight'],
                            'weighted_contrib'  => $contribution,
                        ];
                    }
                }

                if ($weightedSum < $rule['threshold']) {
                    continue;
                }

                $this->traceStep('cross_category_summation_triggered',
                    "Cross-category summation fired for {$canonical} -> {$targetCategory}",
                    [
                        'canonical'         => $canonical,
                        'target_category'   => $targetCategory,
                        'weighted_sum'      => $weightedSum,
                        'threshold'         => $rule['threshold'],
                        'contributors'      => $contributorRows,
                    ]
                );

                $defaults = $this->getDefaultsForClassCategory($canonical, $targetCategory);

                $allHClasses[] = [
                    'class'              => GHSHazardClass::displayName($canonical),
                    'category'           => $defaults['category_display'] ?? $targetCategory,
                    'canonical'          => $canonical,
                    'category_canonical' => $targetCategory,
                    'cas'                => 'MIXTURE',
                    'chemical'           => 'Multiple components (cross-category summation)',
                    'concentration_pct'  => $weightedSum,
                    'cutoff_pct'         => $rule['threshold'],
                    'source'             => 'cross_category_summation',
                    'h_codes'            => array_values($defaults['h_codes'] ?? []),
                    'contributors'       => array_values(array_unique(array_filter(
                        array_map(fn($c) => (string) $c['cas'], $contributorRows),
                        fn($cas) => $cas !== '' && $cas !== 'TRADE_SECRET'
                    ))),
                ];

                foreach ($defaults['h_codes'] as $hc) {
                    if (!isset($allHStmts[$hc])) {
                        $allHStmts[$hc] = ['code' => $hc, 'text' => ''];
                    }
                }
                foreach ($defaults['p_codes'] as $pc) {
                    if (!isset($allPStmts[$pc])) {
                        $allPStmts[$pc] = ['code' => $pc, 'text' => ''];
                    }
                }
                foreach ($defaults['pictograms'] as $pict) {
                    $allPictograms[$pict] = true;
                }
                if ($defaults['signal_word'] !== null) {
                    $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                    $newPri = self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0;
                    if ($newPri > $curPri) {
                        $signalWord = $defaults['signal_word'];
                    }
                }

                foreach ($contributorRows as $c) {
                    $casId = (string) $c['cas'];
                    if ($casId === '' || $casId === 'TRADE_SECRET') {
                        continue;
                    }
                    $hazardousCas[$casId] = true;
                }
            }
        }
    }

    /* ------------------------------------------------------------------
     *  29 CFR 1910.1200 Appendix A (owner, 2026-12-29; HazardLimits)
     *
     *  Only reached while an OSHA set is in use. HazardLimits::before() keeps
     *  every rule above exactly as it was up to v1.13.
     * ----------------------------------------------------------------*/

    /**
     * How a stored category is counted toward a limit, '' when the class is
     * not added up at all. A sub-category the limit has no line of its own for
     * counts with its category ('Skin Corr. 1B' as Category 1, 'Eye Irrit. 2B'
     * as Category 2), which the old tables left out altogether.
     */
    private function limitCategory(string $canonical, string $category): string
    {
        $cat    = trim($category);
        $number = preg_match('/^Cat (\d)([A-D]?)$/', $cat, $m) === 1 ? (int) $m[1] : 0;
        if (isset(self::SKIN_EYE[$canonical])) {
            return match ($number) {
                1       => 'Cat 1',
                2       => $canonical === GHSHazardClass::EYE_DAMAGE_IRRITATION ? 'Cat 2A' : 'Cat 2',
                default => '',   // Skin Irrit. 3 (H316) is not an OSHA hazard
            };
        }
        $keys = self::LIMIT_KEYS[$canonical] ?? null;
        if ($keys === null) {
            return '';
        }
        if (isset($keys[$cat])) {
            return $cat;
        }
        if ($number >= 1) {
            foreach (["Cat {$number}", "Cat {$number}A", "Cat {$number}B"] as $key) {
                if (isset($keys[$key])) {
                    return $key;
                }
            }
        }
        return '';
    }

    /**
     * One contribution per ingredient per class: its most severe category, as
     * Appendix A.3.3 requires ("its concentration is considered only once").
     * Two rows of one class, and old copies of a source that were never
     * superseded, can no longer count twice.
     *
     * @return array<string, array<string, list<array>>> class => category => contributors
     */
    private function dedupedSummationBuffer(): array
    {
        $out = [];
        foreach ($this->summationBuffer as $canonical => $byCategory) {
            // Inside a category: one row per ingredient, the largest share.
            // This is what stops old copies of a source counting again.
            $perCategory = [];
            foreach ($byCategory as $category => $rows) {
                foreach ($rows as $row) {
                    $key = (string) ($row['key'] ?? $row['cas'] ?? '');
                    // A category that covers more than one effect (organ damage
                    // Category 3 is irritated airways AND drowsiness, worked out
                    // separately under A.8.3.4.5) counts the ingredient once per
                    // effect. Keying on the ingredient alone let an ingredient
                    // that names both count toward one of them only, so the
                    // other effect's total came out short (owner, 2026-12-30).
                    foreach ($this->rowEffects((string) $canonical, (string) $category, $row) as $effect) {
                        $slot = $effect === '' ? $key : $key . '|' . $effect;
                        // Keep which effect this copy of the row counts toward,
                        // so byEffect() groups it the same way.
                        $copy = $row;
                        if ($effect !== '') {
                            // The effect THIS copy counts toward: byEffect()
                            // groups on it, so a row naming both effects is
                            // not pulled back into one group by its codes.
                            $copy['effect']           = $effect;
                            $copy['category_display'] = $effect;
                        }
                        if (!isset($perCategory[(string) $category][$slot])
                            || (float) $copy['conc'] > (float) $perCategory[(string) $category][$slot]['conc']) {
                            $perCategory[(string) $category][$slot] = $copy;
                        }
                    }
                }
            }
            // Skin and eyes are bands of one effect, so an ingredient belongs
            // to one of them: the most severe. Every other class has
            // categories that are separate effects (organ damage Category 3 is
            // irritated airways, not a milder Category 1; "effects on
            // breast-fed children" is its own line), so those all count.
            if (isset(self::SKIN_EYE[$canonical])) {
                $severest = [];
                foreach ($perCategory as $category => $rows) {
                    foreach ($rows as $slot => $row) {
                        $key      = (string) ($row['key'] ?? $row['cas'] ?? '');
                        $severity = self::categoryToSeverity((string) $category);
                        if (!isset($severest[$key]) || $severity < $severest[$key]) {
                            $severest[$key] = $severity;
                        }
                    }
                }
                foreach ($perCategory as $category => $rows) {
                    foreach ($rows as $slot => $row) {
                        $key = (string) ($row['key'] ?? $row['cas'] ?? '');
                        if (self::categoryToSeverity((string) $category) > ($severest[$key] ?? PHP_INT_MAX)) {
                            unset($perCategory[$category][$slot]);
                        }
                    }
                }
            }
            foreach ($perCategory as $category => $rows) {
                if ($rows !== []) {
                    $out[$canonical][(string) $category] = array_values($rows);
                }
            }
        }
        return $out;
    }

    /**
     * Stamp a mixture-level classification with the default H/P-codes,
     * pictograms and signal word of its category, and mark its ingredients as
     * hazardous (so Section 3 lists them). The body the summation, ATE and
     * aquatic passes above all repeat.
     *
     * @param list<array> $contributors rows carrying at least 'cas'
     */
    private function fireMixtureClass(
        string $canonical,
        string $category,
        string $chemical,
        string $source,
        ?float $amount,
        ?float $limit,
        array $contributors,
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas,
        string $categoryDisplay = ''
    ): void {
        $defaults = $this->getDefaultsForClassCategory($canonical, $category);
        if ($categoryDisplay !== '') {
            $entry = HazardRowNormalizer::entryFor($canonical, $category, $categoryDisplay);
            if ($entry !== null) {
                $defaults = [
                    'h_codes' => $entry['h_codes'] ?? [], 'p_codes' => $entry['p_codes'] ?? [],
                    'pictograms' => $entry['pictograms'] ?? [], 'signal_word' => $entry['signal_word'] ?? null,
                    'category_display' => $entry['category'] ?? $category,
                ];
            }
        }
        if (($defaults['h_codes'] ?? []) === []) {
            // The tables have no line for this exact category (an ingredient
            // marked "Carcinogenicity Category 1", where they only list 1A and
            // 1B). The category stands as it was determined — the sheet must
            // not claim a sub-category nobody said — but the statement,
            // pictogram and signal word come from the most severe line the
            // class does have, so the hazard is never printed without them.
            $fallback = $this->mostSevereDefaults($canonical);
            if ($fallback !== null) {
                $this->traceStep('category_defaults_borrowed', "No {$canonical} {$category} in the GHS tables; its statement comes from {$fallback['category_display']}", [
                    'canonical' => $canonical, 'category' => $category, 'from' => $fallback['category_display'],
                ]);
                $defaults = ['h_codes' => $fallback['h_codes'], 'p_codes' => $fallback['p_codes'],
                             'pictograms' => $fallback['pictograms'], 'signal_word' => $fallback['signal_word'],
                             'category_display' => $category];
            }
        }

        $allHClasses[] = [
            'class'              => GHSHazardClass::displayName($canonical),
            'category'           => $defaults['category_display'] ?? $category,
            'canonical'          => $canonical,
            'category_canonical' => $category,
            'cas'                => 'MIXTURE',
            'chemical'           => $chemical,
            'concentration_pct'  => $amount,
            'cutoff_pct'         => $limit,
            'source'             => $source,
            'h_codes'            => array_values($defaults['h_codes'] ?? []),
            'contributors'       => array_values(array_unique(array_filter(
                array_map(static fn (array $c): string => (string) ($c['cas'] ?? ''), $contributors),
                static fn (string $cas): bool => $cas !== '' && $cas !== 'TRADE_SECRET'
            ))),
        ];

        foreach ($defaults['h_codes'] as $hCode) {
            $allHStmts[$hCode] = $allHStmts[$hCode] ?? ['code' => $hCode, 'text' => ''];
        }
        foreach ($defaults['p_codes'] as $pCode) {
            $allPStmts[$pCode] = $allPStmts[$pCode] ?? ['code' => $pCode, 'text' => ''];
        }
        foreach ($defaults['pictograms'] as $pictogram) {
            $allPictograms[$pictogram] = true;
        }
        if ($defaults['signal_word'] !== null
            && (self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0) > (self::SIGNAL_HIERARCHY[$signalWord ?? ''] ?? 0)) {
            $signalWord = $defaults['signal_word'];
        }
        foreach ($allHClasses[count($allHClasses) - 1]['contributors'] as $contributor) {
            $hazardousCas[$contributor] = true;
        }
    }

    /**
     * The most severe line a class has in the GHS tables, for a category the
     * tables do not list. Null when the class has none at all.
     */
    private function mostSevereDefaults(string $canonical): ?array
    {
        $best = null;
        foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
            if (HazardClassAliases::normalize((string) ($entry['class'] ?? '')) !== $canonical
                || ($entry['h_codes'] ?? []) === []) {
                continue;
            }
            $severity = self::categoryToSeverity((string) ($entry['category'] ?? ''));
            if ($best === null || $severity < $best['severity']) {
                $best = [
                    'severity' => $severity,
                    'h_codes' => $entry['h_codes'] ?? [], 'p_codes' => $entry['p_codes'] ?? [],
                    'pictograms' => $entry['pictograms'] ?? [], 'signal_word' => $entry['signal_word'] ?? null,
                    'category_display' => (string) ($entry['category'] ?? ''),
                ];
            }
        }
        return $best;
    }

    /**
     * Which acute-toxicity classes a hazard typed as free text feeds, in the
     * order given: the routes its own name states ("Acute Tox. 3 (Dermal)");
     * for a name that states none, the routes its declared statements point at
     * (H302 swallowed, H312 on skin, H332 breathed in); for a name that states
     * neither, every route, which is what its codes have always done (v1.12).
     * Empty for a class that is not acute toxicity.
     *
     * @param  list<string>                                  $hCodes the determination's own statements
     * @param  array{canonical: string, category: string}    $read   readFreeTextClass()
     * @return list<string>
     */
    private function freeTextAteCanonicals(string $classStr, array $hCodes, array $read): array
    {
        $named = self::freeTextAcuteRoutes($classStr);
        if ($named === null) {
            // Not an "Acute Tox." name at all: its own class decides (null for
            // everything that is not acute toxicity).
            return [(string) $read['canonical']];
        }
        // Whether the NAME states routes at all. freeTextAcuteRoutes() answers
        // with all three both for a name that states all three and for one
        // that states none, so the count cannot tell them apart: ask the words.
        if (preg_match('/oral|derm|inhal/i', $classStr) === 1) {
            return $named;
        }
        $byCode = [];
        foreach ($hCodes as $code) {
            foreach (HazardRowNormalizer::canonicalsForCode('h_codes', (string) $code) as $canonical) {
                if (in_array($canonical, self::ACUTE_ROUTE_CANONICALS, true)) {
                    $byCode[$canonical] = true;
                }
            }
        }
        if ($byCode !== []) {
            return array_keys($byCode);
        }
        // The name states no route and the determination declares no statement
        // that names one. Counting it toward all three routes would make the
        // whole-formula calculation stamp a swallowing, a skin AND a breathing
        // statement on the product from one vague entry, which is not what
        // A.1.3.2 asks for ("there is no relevant evidence to suggest acute
        // toxicity by multiple routes"). It is left out and said out loud.
        $this->traceStep('free_text_acute_no_route', "'{$classStr}' names no route and declares no statement that names one, so it is left out of the poisoning calculation", [
            'cas' => '', 'class' => $classStr, 'category' => $read['category'] ?? '',
        ]);
        return [];
    }

    /** The H-codes a stored row carries, however they were written. @return list<string> */
    private static function rowHCodes(array $row): array
    {
        $list = json_decode((string) ($row['h_statements_json'] ?? '[]'), true);
        $out  = [];
        foreach (is_array($list) ? $list : [] as $code) {
            $code = is_array($code) ? (string) ($code['code'] ?? '') : (string) $code;
            if (trim($code) !== '') {
                $out[] = trim($code);
            }
        }
        return $out;
    }

    /**
     * Contributors of one category grouped by the effect they name, where a
     * category covers more than one (organ damage Category 3: irritated
     * airways and drowsiness). One group, keyed '', for every other category.
     *
     * @param  list<array> $contributors
     * @return array<string, list<array>> the category as the ingredient named it => its contributors
     */
    private function byEffect(string $canonical, string $category, array $contributors): array
    {
        if (count(HazardRowNormalizer::entriesFor($canonical, $category)) < 2) {
            return ['' => $contributors];
        }
        $groups = [];
        foreach ($contributors as $contributor) {
            $effect = isset($contributor['effect'])
                ? (string) $contributor['effect']
                : $this->rowEffect($canonical, $category, $contributor);
            $groups[$effect][] = $contributor;
        }
        return $groups;
    }

    /**
     * Which effect of its category one buffer row names, '' where the category
     * has only one. The ingredient's own statement decides (H335 irritated
     * airways, H336 drowsiness); its category wording is only a fallback, since
     * a source may write it any way it likes.
     */
    private function rowEffect(string $canonical, string $category, array $row): string
    {
        return $this->rowEffects($canonical, $category, $row)[0];
    }

    /**
     * Every effect of its category one buffer row names, [''] where the
     * category has only one. A row usually names one, but a source may store
     * both of a Category 3 ingredient's effects on a single row (H335 and H336
     * together): A.8.3.4.5 adds each effect up on its own, so such a row has to
     * count toward both totals, not just the first (owner, 2026-12-30).
     *
     * @return list<string> never empty
     */
    private function rowEffects(string $canonical, string $category, array $row): array
    {
        $entries = HazardRowNormalizer::entriesFor($canonical, $category);
        if ($canonical === '' || $category === '' || count($entries) < 2) {
            return [''];
        }
        $display = (string) ($row['category_display'] ?? '');
        $codes   = array_map('strval', (array) ($row['own_codes'] ?? []));
        // Each effect the row's own statements name.
        $named = [];
        foreach ($entries as $entry) {
            foreach ((array) ($entry['h_codes'] ?? []) as $code) {
                if (in_array((string) $code, $codes, true)) {
                    $named[(string) ($entry['category'] ?? '')] = true;
                }
            }
        }
        if ($named !== []) {
            return array_keys($named);
        }
        // Nothing in its codes says which: fall back to its category wording.
        $entry = HazardRowNormalizer::entryFor($canonical, $category, $display, $codes);
        return [(string) ($entry['category'] ?? $display)];
    }

    /**
     * Whether one effect of a (class, category) is already on a hazard line.
     * alreadyClassified() answers for the category as a whole, which skipped
     * the whole Category 3 summation as soon as either effect was classified,
     * so the other effect's ingredients were never added up (owner, 2026-12-30).
     */
    private function effectAlreadyClassified(array $hazardClasses, string $canonical, string $category, string $effect): bool
    {
        foreach ($hazardClasses as $hc) {
            if (($hc['canonical'] ?? null) !== $canonical || ($hc['category_canonical'] ?? null) !== $category) {
                continue;
            }
            if ($effect === '' || (string) ($hc['category'] ?? '') === $effect) {
                return true;
            }
        }
        return false;
    }

    /**
     * Appendix A: add the ingredients of each class together, each counted
     * once, against the limits in use. Skin and eye go through
     * applySkinEyeLimits() (they are added together across the two classes);
     * acute toxicity through the ATE calculation; aquatic through its own
     * weighted sum.
     */
    private function applyOshaSummation(
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        $buffer = $this->dedupedSummationBuffer();

        foreach (self::LIMIT_KEYS as $canonical => $categoryKeys) {
            foreach ($categoryKeys as $category => $limitKey) {
                $contributors = $buffer[$canonical][$category] ?? [];
                $limit        = $this->limits->get($limitKey);
                if ($contributors === [] || $limit === null) {
                    continue;
                }
                // A.8.3.4.5: irritated airways and drowsiness are worked out
                // separately, although both are Category 3. Each effect's
                // ingredients are added up against the 20 % on their own, and
                // each is skipped on its own: one of them being classified
                // already must not take the other's sum with it.
                foreach ($this->byEffect($canonical, $category, $contributors) as $display => $group) {
                    if ($this->effectAlreadyClassified($allHClasses, $canonical, $category, (string) $display)
                        || (empty(self::ENDPOINT_CATEGORIES[$canonical][$category])
                            && $this->moreSevereAlreadyClassified($allHClasses, $canonical, $category))) {
                        continue;
                    }
                    $sum = 0.0;
                    foreach ($group as $contributor) {
                        $sum += (float) $contributor['conc'];
                    }
                    if ($sum < $limit) {
                        continue;
                    }
                    $this->traceStep('summation_triggered', "Summation rule fired for {$canonical} {$category}", [
                        'canonical' => $canonical, 'category' => $category, 'effect' => $display, 'sum_pct' => $sum,
                        'threshold_pct' => $limit, 'limit' => $limitKey,
                        'contributors' => array_map(static fn (array $c): array => [
                            'cas' => $c['cas'], 'conc' => $c['conc'], 'source' => $c['source'],
                            'triggered_directly' => $c['triggered_directly'],
                        ], $group),
                    ]);
                    $this->fireMixtureClass(
                        $canonical, $category, 'Multiple components (summation)', 'summation', $sum, $limit, $group,
                        $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas,
                        (string) $display
                    );
                }
            }
        }

        // Organ damage: a Category 1 ingredient below its own limit still
        // counts ten times toward Category 2 (GHS Annex I 3.8.3.4.5 /
        // 3.9.3.4.5). The 10 % of that rule is not a limit of its own.
        foreach (self::CROSS_CATEGORY_SUMMATION_RULES as $canonical => $targetCategories) {
            if (isset(self::SKIN_EYE[$canonical])) {
                continue;   // applySkinEyeLimits()
            }
            foreach ($targetCategories as $targetCategory => $rule) {
                if ($this->alreadyClassified($allHClasses, $canonical, $targetCategory)
                    || $this->moreSevereAlreadyClassified($allHClasses, $canonical, $targetCategory)) {
                    continue;
                }
                // One contribution per ingredient here too: an ingredient
                // whose data has it in two categories must not count at both
                // weights (10 x its share AND 1 x its share).
                $best = [];
                foreach ($rule['contributors'] as $spec) {
                    foreach ($buffer[$canonical][$spec['category']] ?? [] as $contributor) {
                        $key      = (string) ($contributor['key'] ?? $contributor['cas'] ?? '');
                        $severity = self::categoryToSeverity((string) $spec['category']);
                        if (!isset($best[$key]) || $severity < $best[$key]['severity']) {
                            $best[$key] = ['severity' => $severity, 'weight' => (float) $spec['weight'], 'row' => $contributor];
                        }
                    }
                }
                $weighted = 0.0;
                $rows     = [];
                foreach ($best as $entry) {
                    $weighted += (float) $entry['row']['conc'] * $entry['weight'];
                    $rows[]    = $entry['row'];
                }
                if ($rows === [] || $weighted < (float) $rule['threshold']) {
                    continue;
                }
                $this->traceStep('cross_category_summation_triggered',
                    "Cross-category summation fired for {$canonical} -> {$targetCategory}",
                    ['canonical' => $canonical, 'target_category' => $targetCategory,
                     'weighted_sum' => $weighted, 'threshold' => $rule['threshold']]);
                $this->fireMixtureClass(
                    $canonical, $targetCategory, 'Multiple components (cross-category summation)', 'cross_category_summation',
                    $weighted, (float) $rule['threshold'], $rows,
                    $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
                );
            }
        }

        $this->applySkinEyeLimits($buffer, $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas);
    }

    /**
     * Skin and eyes, Tables A.2.3 and A.3.3. The two classes are decided
     * together because an ingredient that burns the skin counts for the eyes
     * as well, and each ingredient counts only once:
     *
     *   skin: corrosives >= 5 %            -> burns skin (H314)
     *         corrosives >= 1 % but < 5 %  -> irritates skin (H315)
     *         irritants >= 10 %, or 10 x corrosives + irritants >= 10 %  -> H315
     *   eyes: (corrosives + eye-damaging) >= 3 %           -> damages eyes (H318)
     *         the same >= 1 % but < 3 %                    -> irritates eyes (H319)
     *         eye irritants >= 10 %, or 10 x the above + eye irritants >= 10 % -> H319
     *
     * An ingredient at or above its own limit has already been classified by
     * the main loop (a Strict one from 1 %, Table A.2.4 / A.3.4), and
     * alreadyClassified() keeps that entry.
     *
     * @param array<string, array<string, list<array>>> $buffer dedupedSummationBuffer()
     */
    private function applySkinEyeLimits(
        array $buffer,
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        $skin = GHSHazardClass::SKIN_CORROSION_IRRITATION;
        $eye  = GHSHazardClass::EYE_DAMAGE_IRRITATION;
        $sum  = static function (array $rows): float {
            $total = 0.0;
            foreach ($rows as $row) {
                $total += (float) $row['conc'];
            }
            return $total;
        };

        $skinSevere = $buffer[$skin]['Cat 1'] ?? [];
        $skinMild   = $buffer[$skin]['Cat 2'] ?? [];
        // Each ingredient once: an ingredient that burns the skin AND damages
        // the eyes is counted on the eye line only once (note a of Table A.3.3).
        $eyeSevere  = $skinSevere;
        $counted    = [];
        $keyOf      = static fn (array $row): string => (string) ($row['key'] ?? $row['cas'] ?? '');
        foreach ($skinSevere as $row) {
            $counted[$keyOf($row)] = true;
        }
        foreach ($buffer[$eye]['Cat 1'] ?? [] as $row) {
            if (!isset($counted[$keyOf($row)])) {
                $eyeSevere[] = $row;
                $counted[$keyOf($row)] = true;
            }
        }
        $eyeMild = [];
        foreach ($buffer[$eye]['Cat 2A'] ?? [] as $row) {
            if (!isset($counted[$keyOf($row)])) {
                $eyeMild[] = $row;
            }
        }

        foreach ([
            [$skin, 'skin', 'Cat 1', 'Cat 2',  $skinSevere, $skinMild],
            [$eye,  'eye',  'Cat 1', 'Cat 2A', $eyeSevere,  $eyeMild],
        ] as [$canonical, $prefix, $severeCategory, $mildCategory, $severeRows, $mildRows]) {
            if ($severeRows === [] && $mildRows === []) {
                continue;
            }
            $severe   = $sum($severeRows);
            $mild     = $sum($mildRows);
            $severeAt = (float) $this->limits->get($prefix . '_1');
            $mildAt   = (float) $this->limits->get($prefix . '_2');
            $lowAt    = (float) $this->limits->get($prefix . '_1_low');

            [$category, $amount, $limit, $rows] = match (true) {
                $severe >= $severeAt              => [$severeCategory, $severe, $severeAt, $severeRows],
                $severe >= $lowAt                 => [$mildCategory, $severe, $lowAt, $severeRows],
                $mild >= $mildAt                  => [$mildCategory, $mild, $mildAt, $mildRows],
                10.0 * $severe + $mild >= $mildAt => [$mildCategory, 10.0 * $severe + $mild, $mildAt, array_merge($severeRows, $mildRows)],
                default                           => [null, 0.0, 0.0, []],
            };
            // Note b of Table A.3.3: where every eye irritant that counts is
            // Category 2B, the product is 2B ("causes eye irritation", H320),
            // not 2A ("causes serious eye irritation", H319).
            if ($category === $mildCategory && $canonical === $eye && $rows !== []
                && array_filter($rows, static fn (array $r): bool => (string) ($r['category_stored'] ?? '') !== 'Cat 2B') === []) {
                $category = 'Cat 2B';
            }
            if ($category === null
                || $this->alreadyClassified($allHClasses, $canonical, $category)
                || $this->moreSevereAlreadyClassified($allHClasses, $canonical, $category)) {
                continue;
            }
            $this->traceStep('skin_eye_summation_triggered', "Skin / eye summation fired for {$canonical} {$category}", [
                'canonical' => $canonical, 'category' => $category,
                'severe_pct' => $severe, 'mild_pct' => $mild, 'amount' => $amount, 'threshold_pct' => $limit,
                'contributors' => array_map(static fn (array $c): array => [
                    'cas' => $c['cas'], 'conc' => $c['conc'], 'source' => $c['source'],
                ], $rows),
            ]);
            $this->fireMixtureClass(
                $canonical, $category, 'Multiple components (summation)', 'summation', $amount, $limit, $rows,
                $allHClasses, $allHStmts, $allPStmts, $allPictograms, $signalWord, $hazardousCas
            );
        }
    }

    /**
     * One skin code and one eye code: a product that burns the skin does not
     * also print "causes skin irritation", and one that damages the eyes does
     * not also print "causes eye irritation". consolidateHazardClasses() keeps
     * one category per class; the statements must agree with it.
     */
    private function dropLessSevereSkinEyeCodes(array &$allHStmts, array $hazardClasses): void
    {
        // What the product's own class lines say, so a line is never left
        // naming a statement that was taken away (its H314 may have come from
        // somewhere else, e.g. an operator's override).
        $lineCodes = [];
        foreach ($hazardClasses as $class) {
            foreach ((array) ($class['h_codes'] ?? []) as $code) {
                $lineCodes[strtoupper((string) $code)] = true;
            }
        }
        foreach (['H314' => ['H315', 'H316'], 'H318' => ['H319', 'H320']] as $severe => $milder) {
            if (!isset($allHStmts[$severe]) || !isset($lineCodes[$severe])) {
                continue;
            }
            foreach ($milder as $code) {
                if (isset($allHStmts[$code])) {
                    unset($allHStmts[$code]);
                    $this->traceStep('less_severe_skin_eye_code_dropped', "{$code} dropped: the product already prints {$severe}", [
                        'kept' => $severe, 'dropped' => $code,
                    ]);
                }
            }
        }
    }

    /**
     * Phase 5: apply a finished-good hazard override on top of the
     * composition-derived classification.
     *
     * Override shape — see classify() docblock. Two modes:
     *
     *   - "additive": override's hazard classes, H-codes, P-codes,
     *     pictograms, and signal word are merged with whatever the
     *     composition produced. Duplicate (class, category) entries
     *     are deduplicated through alreadyClassified; H/P-codes and
     *     pictograms go through the same keyed-merge the rest of the
     *     engine uses.
     *
     *   - "replace": the composition-derived classification is
     *     discarded entirely (hazard_classes, H-codes, P-codes,
     *     pictograms, signal word). Only the override content remains.
     *     Exposure limits and the generation trace are preserved —
     *     Section 8 and audit trails still reflect the composition.
     *
     * Every invocation logs a fg_override_applied trace step with the
     * mode, rationale, and the full override payload for auditability.
     */
    private function applyFinishedGoodOverride(
        array $override,
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord
    ): void {
        $mode = (string) ($override['mode'] ?? 'none');
        if ($mode === 'none') {
            return;
        }
        if ($mode !== 'additive' && $mode !== 'replace') {
            $this->traceStep('fg_override_ignored_invalid_mode', "Unknown FG override mode '{$mode}' — ignored", [
                'mode' => $mode,
            ]);
            return;
        }

        $this->traceStep('fg_override_applied', "FG hazard override applied in '{$mode}' mode", [
            'mode'      => $mode,
            'rationale' => $override['rationale'] ?? null,
            'set_by'    => $override['set_by']    ?? null,
            'set_at'    => $override['set_at']    ?? null,
            'payload'   => $override['hazards']   ?? null,
        ]);
        $this->aquaticBasis['override_mode'] = $mode;

        if ($mode === 'replace') {
            $allHClasses    = [];
            $allHStmts      = [];
            $allPStmts      = [];
            $allPictograms  = [];
            $signalWord     = null;
            // #66: the composition ATEmix no longer stands behind any printed
            // category, so Section 11 must not append it.
            $this->ateResults = [];
        }

        $hazards = $override['hazards'] ?? [];
        if (empty($hazards)) {
            return;
        }

        // Hazard classes may come as either a list of display-form entries
        // or a list of GHSHazardData keys (selected_hazards shape).
        $hazardClassEntries = [];
        if (!empty($hazards['selected_hazards']) && is_array($hazards['selected_hazards'])) {
            $ghsData = GHSHazardData::HAZARD_CLASSIFICATIONS;
            foreach ($hazards['selected_hazards'] as $key) {
                if (!isset($ghsData[$key])) continue;
                $hazardClassEntries[] = [
                    'class'    => $ghsData[$key]['class'],
                    'category' => $ghsData[$key]['category'],
                ];
            }
        }
        if (!empty($hazards['hazard_classes']) && is_array($hazards['hazard_classes'])) {
            foreach ($hazards['hazard_classes'] as $hc) {
                if (!is_array($hc) || empty($hc['class'])) continue;
                $hazardClassEntries[] = [
                    'class'    => (string) $hc['class'],
                    'category' => (string) ($hc['category'] ?? ''),
                ];
            }
        }

        // Q3 (one flammability source): an override that brings a Flammable
        // Liquids class or any of H224-H227 REPLACES the flash-point-derived
        // category in additive mode too — otherwise Section 2 printed e.g.
        // H225 next to the derived H227. The flash-point row and its default
        // H-codes go; the override's own class / codes are merged below.
        $ovHCodes = array_map('strtoupper', $this->parseOverrideCodeList($hazards['h_statements'] ?? []));
        $ovFlamEntries = [];
        foreach ($hazardClassEntries as $entry) {
            if (HazardClassAliases::normalize($entry['class']) === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                $ovFlamEntries[] = $entry;
            }
        }
        if ($ovFlamEntries !== [] || array_intersect($ovHCodes, self::FLAMMABLE_LIQUID_H_CODES) !== []) {
            $droppedCodes = [];
            $allHClasses = array_values(array_filter($allHClasses, static function (array $hc) use (&$droppedCodes): bool {
                if (($hc['cas'] ?? '') === 'MIXTURE' && ($hc['source'] ?? '') === 'flash_point') {
                    $droppedCodes = array_merge($droppedCodes, array_map('strval', (array) ($hc['h_codes'] ?? [])));
                    return false;
                }
                return true;
            }));
            foreach ($droppedCodes as $code) {
                unset($allHStmts[$code]);
            }
            if ($droppedCodes !== []) {
                $this->traceStep('flash_point_flammability_replaced_by_override',
                    'FG override sets the Flammable Liquids category; the flash-point-derived entry is dropped (Q3)',
                    ['dropped_h_codes' => $droppedCodes]);
            }
            // An override Flammable Liquids class without its H-code would
            // leave the class line with no statement: add the category's
            // default H/P-codes, pictogram and signal-word floor.
            foreach ($ovFlamEntries as $entry) {
                $defaults = $this->getDefaultsForClassCategory(
                    GHSHazardClass::FLAMMABLE_LIQUIDS,
                    (string) HazardClassAliases::normalizeCategory($entry['category'])
                );
                foreach ($defaults['h_codes'] ?? [] as $hc) {
                    $allHStmts[$hc] = $allHStmts[$hc] ?? ['code' => $hc, 'text' => ''];
                }
                foreach ($defaults['p_codes'] ?? [] as $pc) {
                    $allPStmts[$pc] = $allPStmts[$pc] ?? ['code' => $pc, 'text' => ''];
                }
                foreach ($defaults['pictograms'] ?? [] as $pict) {
                    $allPictograms[$pict] = true;
                }
                $dsw = $defaults['signal_word'] ?? null;
                if ($dsw !== null && (self::SIGNAL_HIERARCHY[$dsw] ?? 0) > (self::SIGNAL_HIERARCHY[$signalWord ?? ''] ?? 0)) {
                    $signalWord = $dsw;
                }
            }
        }

        foreach ($hazardClassEntries as $entry) {
            $canonical     = HazardClassAliases::normalize($entry['class']);
            $categoryCanon = HazardClassAliases::normalizeCategory($entry['category']);
            if ($canonical === GHSHazardClass::AQUATIC_ACUTE || $canonical === GHSHazardClass::AQUATIC_CHRONIC) {
                foreach ($this->getDefaultsForClassCategory($canonical, $categoryCanon)['h_codes'] as $aqCode) {
                    $this->aquaticBasis['override_codes'][strtoupper((string) $aqCode)] = true;
                }
            }
            if ($canonical !== null
                && $this->alreadyClassified($allHClasses, $canonical, $categoryCanon)) {
                continue;
            }
            $allHClasses[] = [
                'class'              => $entry['class'],
                'category'           => $entry['category'],
                'canonical'          => $canonical,
                'category_canonical' => $categoryCanon,
                'cas'                => 'FG_OVERRIDE',
                'chemical'           => 'Finished-good override',
                'concentration_pct'  => null,
                'cutoff_pct'         => null,
                'source'             => 'fg_override',
            ];
        }

        foreach ($this->parseOverrideCodeList($hazards['h_statements'] ?? []) as $code) {
            if (!isset($allHStmts[$code])) {
                $allHStmts[$code] = ['code' => $code, 'text' => ''];
            }
            if (preg_match('/^H4(0[0-2]|1[0-3])$/', strtoupper($code))) {
                $this->aquaticBasis['override_codes'][strtoupper($code)] = true;
            }
        }
        foreach ($this->parseOverrideCodeList($hazards['p_statements'] ?? []) as $code) {
            if (!isset($allPStmts[$code])) {
                $allPStmts[$code] = ['code' => $code, 'text' => ''];
            }
        }
        foreach ($this->parseOverrideCodeList($hazards['pictograms'] ?? []) as $pict) {
            $allPictograms[$pict] = true;
        }

        $sw = $hazards['signal_word'] ?? null;
        if (is_string($sw) && $sw !== '') {
            $normalised = HazardClassAliases::normalizeSignalWord($sw) ?? $sw;
            $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
            $newPri = self::SIGNAL_HIERARCHY[$normalised] ?? 0;
            if ($mode === 'replace' || $newPri > $curPri) {
                $signalWord = $normalised;
            }
        }
    }

    /**
     * Accept a list of statement / pictogram codes in either of two
     * forms a CPD or FG-override payload might carry:
     *   - a real array of strings
     *   - a single comma-separated string
     * Returns a cleaned list.
     */
    private function parseOverrideCodeList(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map(
                fn($c) => is_string($c) ? trim($c) : (string) $c,
                $raw
            ), fn($c) => $c !== ''));
        }
        if (is_string($raw) && $raw !== '') {
            return array_values(array_filter(
                array_map('trim', explode(',', $raw)),
                fn($c) => $c !== ''
            ));
        }
        return [];
    }

    /** Aquatic H-codes per route, most severe first (GHS Rev. 7 Table 4.1.0). */
    private const AQUATIC_H_LADDER = [
        'acute'   => ['H400', 'H401', 'H402'],
        'chronic' => ['H410', 'H411', 'H412', 'H413'],
    ];

    /**
     * Audit #25: keep only the most severe aquatic H-code per route
     * (acute H400 > H401 > H402; chronic H410 > H411 > H412 > H413). The two
     * routes are independent, so H400 + H412 both stay. Runs after the
     * finished-good override, whatever its mode, and after every
     * composition-derived rule (summation, CPD, trade-secret JSON).
     */
    /**
     * Q3: one Flammable Liquids category per sheet. Keeps only the most
     * severe of H224 > H225 > H226 > H227 (e.g. an additive override H226
     * next to a stray H227), matching consolidateHazardClasses(), which keeps
     * the most severe Flammable Liquids row.
     */
    private function dropLessSevereFlammableCodes(array &$allHStmts): void
    {
        $kept = null;
        foreach (self::FLAMMABLE_LIQUID_H_CODES as $code) {
            if (!isset($allHStmts[$code])) {
                continue;
            }
            if ($kept === null) {
                $kept = $code;
                continue;
            }
            unset($allHStmts[$code]);
            $this->traceStep('flammable_code_dropped', "{$code} dropped: {$kept} is the more severe Flammable Liquids code", [
                'kept' => $kept, 'dropped' => $code,
            ]);
        }
    }

    private function dropLessSevereAquaticCodes(array &$allHStmts): void
    {
        foreach (self::AQUATIC_H_LADDER as $route => $ladder) {
            $kept = null;
            foreach ($ladder as $code) {
                if (!isset($allHStmts[$code])) {
                    continue;
                }
                if ($kept === null) {
                    $kept = $code;
                    continue;
                }
                unset($allHStmts[$code]);
                $this->traceStep('aquatic_code_dropped', "{$code} dropped: {$kept} is the more severe {$route} aquatic code", [
                    'route' => $route, 'kept' => $kept, 'dropped' => $code,
                ]);
            }
        }
    }

    /**
     * $result['aquatic_basis'] (audit #25): lists, not key maps.
     *
     * @return array{summation_codes: string[], override_mode: ?string, override_codes: string[]}
     */
    private function aquaticBasisResult(): array
    {
        return [
            'summation_codes' => array_map('strval', array_keys($this->aquaticBasis['summation_codes'] ?? [])),
            'override_mode'   => $this->aquaticBasis['override_mode'] ?? null,
            'override_codes'  => array_map('strval', array_keys($this->aquaticBasis['override_codes'] ?? [])),
        ];
    }

    /**
     * Phase 4: aquatic-hazard mixture classification per GHS Annex I
     * 4.1.3.5.5. Iterates each route (acute / chronic), evaluates
     * every AQUATIC_SUMMATION_RULES entry (Cat 1 for acute; Cat 1/2/3
     * for chronic), and fires the mixture classification when the
     * weighted summation meets the 25 % threshold.
     *
     * Weighting rules:
     *   - Cat 1 contributors always carry M-factor weighting (M × C).
     *   - Cat 2 / Cat 3 contributors use concentration only (M = 1).
     *   - Cross-category rules (Cat 2 / Cat 3) apply an additional 10× or
     *     100× multiplier to Cat 1 contributors per the standard GHS
     *     aquatic-cross-category formulas.
     *
     * Skip conditions:
     *   - A more-severe category for the same route is already
     *     classified (prevents default statements from leaking).
     *   - The target category itself is already classified.
     */
    private function applyAquaticSummation(
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        foreach (self::AQUATIC_SUMMATION_RULES as $route => $targetCategories) {
            $canonical = self::AQUATIC_ROUTE_TO_CANONICAL[$route] ?? null;
            if ($canonical === null) {
                continue;
            }
            $contributors = $this->aquaticBuffer[$route] ?? [];
            if (empty($contributors)) {
                continue;
            }
            if (!$this->limits->isBefore()) {
                $contributors = self::oneContributionPerIngredient(
                    $contributors,
                    // The most severe category, then the largest M-factor, then the largest share.
                    static fn (array $r): array => [self::categoryToSeverity((string) $r['category']), -(float) $r['m_factor'], -(float) $r['conc']]
                );
            }

            foreach ($targetCategories as $targetCategory => $rule) {
                if ($this->moreSevereAlreadyClassified($allHClasses, $canonical, $targetCategory)) {
                    continue;
                }
                if ($this->alreadyClassified($allHClasses, $canonical, $targetCategory)) {
                    continue;
                }

                // Compute weighted sum across all contributor categories.
                $weightedSum = 0.0;
                $usedRows    = [];
                foreach ($rule['contributors'] as $spec) {
                    foreach ($contributors as $c) {
                        if ($c['category'] !== $spec['category']) {
                            continue;
                        }
                        $w = (float) $spec['weight'];
                        $m = $spec['use_m_factor'] ? (float) $c['m_factor'] : 1.0;
                        $contribution = (float) $c['conc'] * $w * $m;
                        $weightedSum += $contribution;
                        $usedRows[] = [
                            'cas'              => $c['cas'],
                            'source_category'  => $spec['category'],
                            'conc'             => $c['conc'],
                            'weight'           => $spec['weight'],
                            'm_factor'         => $m,
                            'm_factor_source'  => $c['m_factor_source'],
                            'weighted_contrib' => $contribution,
                        ];
                    }
                }

                // The 25 % of GHS 4.1.3.5.5; the weights (10x, 100x) are the rule's own.
                $threshold = $this->limits->isBefore() ? (float) $rule['threshold'] : (float) $this->limits->get('aquatic');
                if ($weightedSum < $threshold) {
                    continue;
                }

                $this->traceStep('aquatic_summation_triggered', "Aquatic {$route} {$targetCategory} summation fired", [
                    'route'           => $route,
                    'canonical'       => $canonical,
                    'target_category' => $targetCategory,
                    'weighted_sum'    => $weightedSum,
                    'threshold'       => $threshold,
                    'contributors'    => $usedRows,
                ]);

                $defaults = $this->getDefaultsForClassCategory($canonical, $targetCategory);
                foreach ($defaults['h_codes'] as $aqCode) {
                    $this->aquaticBasis['summation_codes'][(string) $aqCode] = true;   // audit #25
                }

                $allHClasses[] = [
                    'class'              => GHSHazardClass::displayName($canonical),
                    'category'           => $defaults['category_display'] ?? $targetCategory,
                    'canonical'          => $canonical,
                    'category_canonical' => $targetCategory,
                    'cas'                => 'MIXTURE',
                    'chemical'           => 'Multiple components (aquatic summation)',
                    'concentration_pct'  => $weightedSum,
                    'cutoff_pct'         => $threshold,
                    'source'             => 'aquatic_summation',
                    'h_codes'            => array_values($defaults['h_codes'] ?? []),
                    'contributors'       => array_values(array_unique(array_filter(
                        array_map(fn($c) => (string) $c['cas'], $usedRows),
                        fn($cas) => $cas !== '' && $cas !== 'TRADE_SECRET'
                    ))),
                ];

                foreach ($defaults['h_codes'] as $hc) {
                    if (!isset($allHStmts[$hc])) {
                        $allHStmts[$hc] = ['code' => $hc, 'text' => ''];
                    }
                }
                foreach ($defaults['p_codes'] as $pc) {
                    if (!isset($allPStmts[$pc])) {
                        $allPStmts[$pc] = ['code' => $pc, 'text' => ''];
                    }
                }
                foreach ($defaults['pictograms'] as $pict) {
                    $allPictograms[$pict] = true;
                }
                if ($defaults['signal_word'] !== null) {
                    $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                    $newPri = self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0;
                    if ($newPri > $curPri) {
                        $signalWord = $defaults['signal_word'];
                    }
                }

                foreach ($usedRows as $c) {
                    $casId = (string) $c['cas'];
                    if ($casId === '' || $casId === 'TRADE_SECRET') {
                        continue;
                    }
                    $hazardousCas[$casId] = true;
                }
            }
        }
    }

    /**
     * Phase 3c: compute the mixture's acute-toxicity category per route via
     * the GHS Annex I 3.1.3.6 ATE harmonic-mean formula:
     *
     *     100 / ATE_mix  =  Σ ( C_i / ATE_i )
     *
     * Iterate the ateBuffer for each route; resolve any null ATE_i from
     * the route's category-default table; skip components whose category
     * has no route-appropriate default (Cat 5 inhalation, etc.); compute
     * ATE_mix; look up the resulting category in ATE_CATEGORY_RANGES;
     * stamp the mixture with that classification.
     *
     * Skips a route entirely if it's already classified (per-component
     * trigger beat us to it) or if no contributors are available for
     * that route.
     */
    private function applyATECalculation(
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        foreach (self::ATE_CATEGORY_RANGES as $route => $categoryRanges) {
            $canonical   = self::ATE_ROUTE_TO_CANONICAL[$route] ?? null;
            $contributors = $this->ateBuffer[$route] ?? [];
            if ($canonical === null || empty($contributors)) {
                continue;
            }
            if (!$this->limits->isBefore()) {
                $contributors = self::oneContributionPerIngredient(
                    $contributors,
                    // The most severe category first (a milder row of the same
                    // ingredient must never set the calculation), then a
                    // measured value over a category default, then the largest share.
                    static fn (array $r): array => [self::categoryToSeverity((string) $r['category']), $r['ate'] === null ? 1 : 0, -(float) $r['conc']]
                );
            }

            // Resolve any null ATEs via category defaults; compute
            // the running sum of Ci / ATE_i for the formula.
            $reciprocalSum   = 0.0;
            $usedContributors = [];
            foreach ($contributors as $c) {
                $ate = $c['ate'];
                $ateSource = $c['ate_source'];
                if ($ate === null) {
                    $defaultAte = self::CATEGORY_DEFAULT_ATES[$route][$c['category']] ?? null;
                    if ($defaultAte === null) {
                        // No explicit ATE and no category default — skip,
                        // but log so operators can see which components
                        // were left out of the mixture calc.
                        $this->traceStep('ate_contributor_skipped', "Component {$c['cas']} has no ATE and no default for {$route} {$c['category']}", [
                            'cas' => $c['cas'], 'route' => $route, 'category' => $c['category'],
                        ]);
                        continue;
                    }
                    $ate = $defaultAte;
                    $ateSource = 'category_default';
                }
                if ($ate <= 0) {
                    continue;  // Degenerate value; skip to avoid divide-by-zero
                }
                $reciprocalSum += (float) $c['conc'] / $ate;
                $usedContributors[] = array_merge($c, [
                    'ate_resolved'        => $ate,
                    'ate_source_resolved' => $ateSource,
                ]);
            }

            if ($reciprocalSum <= 0) {
                continue;
            }

            // A.1.3.6.2.4: "If the total concentration of the relevant
            // ingredient(s) with unknown acute toxicity is <= 10% then the
            // formula presented in A.1.3.6.1 must be used. If [it] is > 10%,
            // the formula ... is corrected to adjust for the percentage of the
            // unknown ingredient(s)". Without this the unknown share was
            // treated as harmless filler and the mixture came out less
            // poisonous than it is (owner, 2026-12-30).
            $unknownPct = $this->unknownAcutePct();
            $ateMix     = ($unknownPct > 10.0 ? max(100.0 - $unknownPct, 0.0) : 100.0) / $reciprocalSum;
            if ($unknownPct > 10.0) {
                $this->traceStep('ate_unknown_correction', sprintf('%s: %s %% of the formula has no toxicity data, so the calculation is corrected (A.1.3.6.2.4)', $route, HazardLimits::number($unknownPct)), [
                    'route' => $route, 'unknown_pct' => $unknownPct, 'ate_mix' => $ateMix,
                    'uncorrected_ate_mix' => 100.0 / $reciprocalSum,
                ]);
            }

            // Find the category whose upper bound ATE_mix falls into.
            $mixCategory = null;
            foreach ($categoryRanges as $range) {
                if ($ateMix <= $range['upper']) {
                    $mixCategory = $range['category'];
                    break;
                }
            }

            // Audit #20: carry the summation result into the hazard result
            // regardless of whether an ate_mixture class entry is stamped
            // below, so Section 11 can print ATEmix next to a route that a
            // per-component trigger already classified at the same category.
            $this->ateResults[$route] = [
                'route'             => $route,
                'canonical'         => $canonical,
                'ate_mix'           => $ateMix,
                'category'          => $mixCategory,
                'unit'              => self::ATE_ROUTE_UNIT[$route] ?? '',
                'outcome'           => $mixCategory === null ? 'not_classified' : 'classified',
                'contributor_count' => count($usedContributors),
                // What share of the formula nothing is known about (A.1.3.6.2.4).
                'unknown_pct'       => $unknownPct,
            ];

            if ($mixCategory === null) {
                // ATE_mix above the highest category's upper bound — not
                // classified as acute-toxic by this route. Log the result
                // for audit; move on.
                $this->traceStep('ate_mixture_not_classified', "ATE mix {$ateMix} for {$route} exceeds all category upper bounds — not classified", [
                    'route' => $route, 'ate_mix' => $ateMix,
                ]);
                continue;
            }

            if ($this->alreadyClassified($allHClasses, $canonical, $mixCategory)) {
                // Per-component or earlier summation already classified
                // at this (route, category) — don't duplicate. The ATEmix
                // value still reaches Section 11 via ate_results.
                $this->ateResults[$route]['outcome'] = 'already_classified';
                continue;
            }

            if ($this->moreSevereAlreadyClassified($allHClasses, $canonical, $mixCategory)) {
                // A more-severe category is already classified for this
                // route (per-component trigger or summation). Consolidation
                // would drop the ATE entry in favour of the severe one,
                // but the ATE entry's default H/P-codes / pictograms get
                // merged before consolidation — which would leak a Cat 3 /
                // Cat 4 H-statement into an SDS that's classified Cat 1,
                // producing an inconsistent output. Skip entirely.
                $this->traceStep('ate_mixture_dominated', "ATE mix for {$route} at {$mixCategory} dominated by existing more-severe classification", [
                    'route' => $route, 'ate_mix' => $ateMix, 'would_be_category' => $mixCategory,
                ]);
                $this->ateResults[$route]['outcome'] = 'dominated';
                continue;
            }

            $this->traceStep('ate_mixture_classified', "ATE mixture classified for {$route} at {$mixCategory}", [
                'route'             => $route,
                'canonical'         => $canonical,
                'category'          => $mixCategory,
                'ate_mix'           => $ateMix,
                'reciprocal_sum'    => $reciprocalSum,
                'contributor_count' => count($usedContributors),
                'contributors'      => array_map(fn($c) => [
                    'cas'        => $c['cas'],
                    'conc'       => $c['conc'],
                    'category'   => $c['category'],
                    'ate'        => $c['ate_resolved'],
                    'ate_source' => $c['ate_source_resolved'],
                ], $usedContributors),
            ]);

            $defaults = $this->getDefaultsForClassCategory($canonical, $mixCategory);

            $allHClasses[] = [
                'class'              => GHSHazardClass::displayName($canonical),
                'category'           => $defaults['category_display'] ?? $mixCategory,
                'canonical'          => $canonical,
                'category_canonical' => $mixCategory,
                'cas'                => 'MIXTURE',
                'chemical'           => 'Multiple components (ATE calculation)',
                'concentration_pct'  => null,
                'cutoff_pct'         => null,
                'source'             => 'ate_mixture',
                'ate_mix'            => $ateMix,
                'route'              => $route,
                'h_codes'            => array_values($defaults['h_codes'] ?? []),
                'contributors'       => array_values(array_unique(array_filter(
                    array_map(fn($c) => (string) $c['cas'], $usedContributors),
                    fn($cas) => $cas !== '' && $cas !== 'TRADE_SECRET'
                ))),
            ];

            foreach ($defaults['h_codes'] as $hc) {
                if (!isset($allHStmts[$hc])) {
                    $allHStmts[$hc] = ['code' => $hc, 'text' => ''];
                }
            }
            foreach ($defaults['p_codes'] as $pc) {
                if (!isset($allPStmts[$pc])) {
                    $allPStmts[$pc] = ['code' => $pc, 'text' => ''];
                }
            }
            foreach ($defaults['pictograms'] as $pict) {
                $allPictograms[$pict] = true;
            }
            if ($defaults['signal_word'] !== null) {
                $curPri = self::SIGNAL_HIERARCHY[$signalWord] ?? 0;
                $newPri = self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0;
                if ($newPri > $curPri) {
                    $signalWord = $defaults['signal_word'];
                }
            }

            foreach ($usedContributors as $c) {
                $casId = (string) $c['cas'];
                if ($casId === '' || $casId === 'TRADE_SECRET') {
                    continue;
                }
                $hazardousCas[$casId] = true;
            }
        }
    }

    /**
     * #66 / Q6: 29 CFR 1910.1200 App. A.1 does not adopt GHS acute-toxicity
     * Category 5, and Section 11 prints such a route as "Not classified".
     * Drop Category 5 acute-toxicity entries and H303 / H313 / H333 (alone or
     * combined only with each other) so Sections 2, 4 and 11 agree. The ATE
     * buffer is untouched (a Category 5 ingredient still feeds the ATEmix).
     * After a removal:
     *   - a CAS that only carried the removed entries leaves hazardous_cas;
     *   - nothing classified left (no class, no H-statement): P-statements
     *     and the signal word are cleared;
     *   - otherwise, when every remaining class has a canonical class and
     *     category: P312 / P304+P312 (the Category 5 defaults) are removed
     *     unless a remaining class carries them by default, and a 'Warning'
     *     signal word is cleared when no remaining class has one by default
     *     (not in replace mode, where the operator's signal word stands;
     *     'Danger' is never touched).
     */
    private function dropUnadoptedAcuteCategories(
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        ?string &$signalWord,
        array &$hazardousCas,
        bool $replaceMode
    ): void {
        $acute = [
            GHSHazardClass::ACUTE_TOXICITY_ORAL,
            GHSHazardClass::ACUTE_TOXICITY_DERMAL,
            GHSHazardClass::ACUTE_TOXICITY_INHALATION,
        ];

        $kept    = [];
        $removed = [];
        foreach ($allHClasses as $hc) {
            $canonical = (string) ($hc['canonical'] ?? '');
            if ($canonical === '') {
                $canonical = (string) (HazardClassAliases::normalize((string) ($hc['class'] ?? '')) ?? '');
            }
            $category = (string) ($hc['category_canonical'] ?? '');
            if ($category === '') {
                $category = HazardClassAliases::normalizeCategory((string) ($hc['category'] ?? ''));
            }
            if ($category === 'Cat 5' && in_array($canonical, $acute, true)) {
                $removed[] = $hc;
                continue;
            }
            $kept[] = $hc;
        }

        $droppedCodes = [];
        foreach (array_keys($allHStmts) as $code) {
            $parts = array_filter(array_map('trim', explode('+', strtoupper((string) $code))));
            if ($parts !== [] && array_diff($parts, ['H303', 'H313', 'H333']) === []) {
                unset($allHStmts[$code]);
                $droppedCodes[] = (string) $code;
            }
        }

        if ($removed === [] && $droppedCodes === []) {
            return;
        }
        $allHClasses = $kept;

        $stillHazardous = [];
        foreach ($kept as $hc) {
            $stillHazardous[(string) ($hc['cas'] ?? '')] = true;
            foreach ((array) ($hc['contributors'] ?? []) as $contrib) {
                $stillHazardous[(string) (is_array($contrib) ? ($contrib['cas'] ?? '') : $contrib)] = true;
            }
        }
        foreach ($removed as $hc) {
            $rCas = (string) ($hc['cas'] ?? '');
            if ($rCas !== '' && !isset($stillHazardous[$rCas])) {
                unset($hazardousCas[$rCas]);
            }
        }

        $this->traceStep('acute_cat5_dropped', 'Acute toxicity Category 5 is not adopted by 29 CFR 1910.1200 App. A.1; entries and H303/H313/H333 removed', [
            'removed_classes' => array_map(fn($hc) => trim(($hc['class'] ?? '') . ' ' . ($hc['category'] ?? '') . ' [' . ($hc['cas'] ?? '') . ']'), $removed),
            'removed_h'       => $droppedCodes,
        ]);

        if ($allHClasses === [] && $allHStmts === []) {
            $allPStmts  = [];
            $signalWord = null;
            return;
        }
        if ($allHClasses === []) {
            return; // H-statements without a class line (finding #40): leave P-codes / signal word
        }

        $neededP = [];
        $bestSw  = null;
        foreach ($allHClasses as $hc) {
            $canonical = (string) ($hc['canonical'] ?? '');
            $category  = (string) ($hc['category_canonical'] ?? '');
            if ($canonical === '' || $category === '') {
                return; // cannot re-derive defaults for this entry: leave P-codes and signal word
            }
            $defaults = $this->getDefaultsForClassCategory($canonical, $category);
            foreach ($defaults['p_codes'] as $pc) {
                $neededP[$pc] = true;
            }
            $sw = $defaults['signal_word'];
            if ($sw !== null && (self::SIGNAL_HIERARCHY[$sw] ?? 0) > (self::SIGNAL_HIERARCHY[$bestSw ?? ''] ?? 0)) {
                $bestSw = $sw;
            }
        }
        foreach (['P312', 'P304+P312'] as $pc) {
            if (isset($allPStmts[$pc]) && !isset($neededP[$pc])) {
                unset($allPStmts[$pc]);
            }
        }
        if (!$replaceMode && $signalWord === 'Warning' && $bestSw === null) {
            $signalWord = null;
        }
    }

    /**
     * Filter CPD-declared companion codes (H-codes or pictograms) to only
     * those whose GHS associations include at least one canonical class
     * that actually triggered in this CPD contribution.
     *
     * Builds a lazy, cached reverse map from GHSHazardData once:
     *   h_codes:    H-code    → set of canonical classes that carry it
     *   pictograms: pictogram → set of canonical classes that carry it
     *
     * Items with no known class association are kept defensively (an
     * unmapped code could still be legitimate vendor-specific data).
     * Items whose every associated class is in the untriggered set are
     * dropped, with a trace step recording the reason for the drop.
     *
     * @param array  $items               Key-value map (H/P codes) or flat list (pictograms)
     * @param array  $triggeredCanonicals canonical_code => true (set of actually-fired classes)
     * @param string $codeType            'h_codes' | 'pictograms'
     */
    private function filterCpdCodesByTriggeredClasses(
        array $items,
        array $triggeredCanonicals,
        string $codeType,
        string $cas,
        string $source
    ): array {
        $mapForType = self::cpdCodeCanonicals($codeType);

        $filtered = [];
        foreach ($items as $key => $value) {
            // H/P statement entries are keyed by code with array values;
            // pictograms are flat lists of code strings.
            $code = is_array($value) ? (string) ($value['code'] ?? $key) : (string) $value;
            if ($code === '') {
                continue;
            }

            $canonicalsForCode = $mapForType[$code] ?? null;
            if ($canonicalsForCode === null) {
                // Unmapped — not associated with any known class. Keep
                // defensively; custom / non-GHS codes shouldn't be silently dropped.
                $filtered[$key] = $value;
                continue;
            }

            $keep = false;
            foreach ($canonicalsForCode as $cls => $_) {
                if (isset($triggeredCanonicals[$cls])) {
                    $keep = true;
                    break;
                }
            }

            if ($keep) {
                $filtered[$key] = $value;
            } else {
                $this->traceStep('cpd_code_dropped_untriggered_class',
                    "CPD {$cas} {$codeType} '{$code}' dropped — only maps to classes that didn't trigger",
                    [
                        'cas' => $cas,
                        'code' => $code,
                        'code_type' => $codeType,
                        'associated_classes' => array_keys($canonicalsForCode),
                        'triggered_classes' => array_keys($triggeredCanonicals),
                        'source' => $source,
                    ]
                );
            }
        }
        return $filtered;
    }

    /**
     * Code => set of canonical classes GHSHazardData gives it, per code type
     * ('h_codes' | 'pictograms' | 'p_codes'); built once per type.
     *
     * @return array<string, array<string, true>>
     */
    private static function cpdCodeCanonicals(string $codeType): array
    {
        static $codeToCanonicalsCache = [];
        if (!isset($codeToCanonicalsCache[$codeType])) {
            $map = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                $canonical = HazardClassAliases::normalize((string) ($entry['class'] ?? ''));
                if ($canonical === null) continue;
                foreach (($entry[$codeType] ?? []) as $code) {
                    $map[(string) $code][$canonical] = true;
                }
            }
            $codeToCanonicalsCache[$codeType] = $map;
        }
        return $codeToCanonicalsCache[$codeType];
    }

    /**
     * True if any existing $hazardClasses entry for the same canonical class
     * has a strictly more-severe category than $targetCategory. Used by the
     * cross-category summation pass to skip a Cat 2 firing when Cat 1 has
     * already been stamped — it would only be dropped in consolidation.
     */
    private function moreSevereAlreadyClassified(array $hazardClasses, string $canonical, string $targetCategory): bool
    {
        $targetSeverity = $this->categoryToSeverity($targetCategory);
        foreach ($hazardClasses as $hc) {
            if (($hc['canonical'] ?? null) !== $canonical) continue;
            $cat = (string) ($hc['category_canonical'] ?? '');
            if ($cat === '') continue;
            $severity = $this->categoryToSeverity($cat);
            if ($severity < $targetSeverity) {  // lower severity number = more severe
                return true;
            }
        }
        return false;
    }

    /**
     * True if $hazardClasses already contains an entry for the given
     * canonical class + canonical category — used by applySummationRules
     * to avoid stamping a mixture-level duplicate when a per-component
     * trigger already classified the same (class, category).
     */
    private function alreadyClassified(array $hazardClasses, string $canonical, string $category): bool
    {
        foreach ($hazardClasses as $hc) {
            if (($hc['canonical'] ?? null) !== $canonical) continue;
            if (($hc['category_canonical'] ?? null) !== $category) continue;
            return true;
        }
        return false;
    }

    /**
     * Pull the default H-codes, P-codes, pictograms, and signal word for a
     * given canonical class + canonical category out of GHSHazardData.
     * The lookup is by matching entry['class'] to the canonical's display
     * name and normalising entry['category'] through HazardClassAliases.
     * Returns empty arrays if no match is found.
     */
    private function getDefaultsForClassCategory(string $canonical, string $category): array
    {
        $displayClass = GHSHazardClass::displayName($canonical);
        foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
            if (($entry['class'] ?? null) !== $displayClass) {
                continue;
            }
            $entryCat = HazardClassAliases::normalizeCategory((string) ($entry['category'] ?? ''));
            if ($entryCat !== $category) {
                continue;
            }
            return [
                'h_codes'          => $entry['h_codes']    ?? [],
                'p_codes'          => $entry['p_codes']    ?? [],
                'pictograms'       => $entry['pictograms'] ?? [],
                'signal_word'      => $entry['signal_word'] ?? null,
                'category_display' => $entry['category']   ?? $category,
            ];
        }
        return [
            'h_codes'          => [],
            'p_codes'          => [],
            'pictograms'       => [],
            'signal_word'      => null,
            'category_display' => $category,
        ];
    }

    /**
     * Q3: GHS Flammable Liquids category (0 = not classified) for a product
     * flash point / initial boiling point (GHS Rev. 7 Table 2.6.1; 29 CFR
     * 1910.1200 App. B.6 adopts Cat 4):
     *   Cat 1 FP < 23 °C and IBP <= 35 °C;  Cat 2 FP < 23 °C and IBP > 35 °C
     *   (unknown IBP -> Cat 2);  Cat 3 23 <= FP <= 60 °C;  Cat 4 60 < FP <= 93 °C.
     * A "> n" value (FP > n) is classified as if just above n, so the upper
     * bounds become strict ("> 60" -> Cat 4, "> 93" -> 0). No flash point,
     * or a Solid / Powder / Paste product -> 0. Pure (no DB).
     */
    public static function flammableLiquidCategory(?float $fpC, bool $gt, ?float $ibpC, ?string $physicalState): int
    {
        if ($fpC === null || in_array(mb_strtolower(trim((string) $physicalState)), self::NOT_LIQUID_STATES, true)) {
            return 0;
        }
        if ($fpC < 23.0) {
            return ($ibpC !== null && $ibpC <= 35.0) ? 1 : 2;
        }
        if ($gt ? $fpC < 60.0 : $fpC <= 60.0) {
            return 3;
        }
        if ($gt ? $fpC < 93.0 : $fpC <= 93.0) {
            return 4;
        }
        return 0;
    }

    /**
     * Q3: the 'flammability' block for a set of classify() inputs (null = not
     * evaluated). Numeric strings from the DB are accepted. Shared with
     * SDSGenerator as the fallback for hazard results built without the block.
     *
     * @return array{flash_point_c: ?float, flash_point_greater_than: bool, boiling_point_c: ?float,
     *               physical_state: string, category: int, basis: string, ibp_assumed: bool}
     */
    public static function flammabilityFromProps(?array $in): array
    {
        $num   = static fn($v): ?float => ($v === null || $v === '' || !is_numeric($v)) ? null : (float) $v;
        $fp    = $num($in['flash_point_c'] ?? null);
        $ibp   = $num($in['boiling_point_c'] ?? null);
        $state = trim((string) ($in['physical_state'] ?? ''));
        if ($in === null) {
            $basis = self::FLAMMABILITY_NOT_EVALUATED;
        } elseif (in_array(mb_strtolower($state), self::NOT_LIQUID_STATES, true)) {
            $basis = self::FLAMMABILITY_NOT_LIQUID;
        } elseif ($fp === null) {
            $basis = self::FLAMMABILITY_NO_FLASH_POINT;
        } else {
            $basis = self::FLAMMABILITY_FLASH_POINT;
        }
        $gt  = $fp !== null && !empty($in['flash_point_greater_than']);
        $cat = $basis === self::FLAMMABILITY_FLASH_POINT ? self::flammableLiquidCategory($fp, $gt, $ibp, $state) : 0;
        return [
            'flash_point_c'            => $fp,
            'flash_point_greater_than' => $gt,
            'boiling_point_c'          => $ibp,
            'physical_state'           => $state,
            'category'                 => $cat,
            'basis'                    => $basis,
            'ibp_assumed'              => $cat === 2 && $ibp === null,
        ];
    }

    /**
     * Q3: remember an ignored ingredient Flammable Liquids entry. Disclosed
     * CAS at >= 1 % (the former physical cut-off) become contributors of the
     * flash-point-derived class; trade-secret rows are never named.
     */
    private function recordFlammableIngredient(string $cas, string $name, float $conc, string $category, string $source): void
    {
        $this->traceStep('flammable_liquid_ingredient_not_classified',
            "CAS {$cas} Flammable Liquids {$category} not used for the mixture — the product flash point decides (Q3)", [
                'cas' => $cas, 'name' => $name, 'category' => $category, 'concentration' => $conc, 'source' => $source,
            ]);
        if ($cas === '' || $cas === 'TRADE_SECRET') {
            return;
        }
        if (preg_match('/^Cat\s*([1-4])$/i', trim($category), $m) === 1) {
            $n = (int) $m[1];
            $this->flammableIngredientCats[$cas] = min($this->flammableIngredientCats[$cas] ?? 9, $n);
        }
        if ($conc < 1.0) {
            return;
        }
        $this->flammableIngredients[$cas] = max($this->flammableIngredients[$cas] ?? 0.0, $conc);
    }

    /**
     * Q3 (one flammability source, audit #9/#5/#10/#44(1)): derive the mixture
     * Flammable Liquids class from the product flash point / IBP / physical
     * state (flammableLiquidCategory()) and stamp it as a MIXTURE entry
     * (source 'flash_point') with the default H/P-codes, pictogram and signal
     * word. First strips H224-H227 / Flammable Liquids entries that reached the
     * buffers another way (e.g. a whole PubChem code list on another class row)
     * and drops GHS02 unless another remaining H-code needs it. Runs before the
     * FG override.
     */
    private function applyFlammableLiquidsFromFlashPoint(
        ?array $inputs,
        array &$allHClasses,
        array &$allHStmts,
        array &$allPStmts,
        array &$allPictograms,
        ?string &$signalWord,
        array &$hazardousCas
    ): void {
        $flam = self::flammabilityFromProps($inputs);
        $this->flammability = $flam;

        $strayH = array_values(array_intersect(array_map('strval', array_keys($allHStmts)), self::FLAMMABLE_LIQUID_H_CODES));
        foreach ($strayH as $code) {
            unset($allHStmts[$code]);
        }
        $allHClasses = array_values(array_filter($allHClasses, static fn (array $hc): bool
            => !self::isFlammableLiquidsClass($hc['canonical'] ?? null, (string) ($hc['class'] ?? ''))));
        $droppedGhs02 = false;
        if (isset($allPictograms['GHS02'])
            && array_intersect(array_map('strval', array_keys($allHStmts)), self::otherFlameHCodes()) === []) {
            unset($allPictograms['GHS02']);
            $droppedGhs02 = true;
        }
        if ($strayH !== [] || $droppedGhs02) {
            $this->traceStep('flammable_liquid_ingredient_codes_dropped',
                'Ingredient Flammable Liquids H-codes / GHS02 removed — the product flash point decides (Q3)',
                ['h_codes' => $strayH, 'ghs02_dropped' => $droppedGhs02]);
        }

        $byConc = $this->flammableIngredients;
        arsort($byConc);
        $contributors = array_map('strval', array_keys($byConc));

        $this->traceStep('flammable_liquids_from_flash_point',
            $flam['category'] > 0 ? "Flammable Liquids Cat {$flam['category']} from the product flash point" : 'Not a flammable liquid (product flash point)',
            $flam + ['contributors' => $contributors]);

        if ($flam['category'] === 0) {
            return;
        }
        $category = 'Cat ' . $flam['category'];
        $defaults = $this->getDefaultsForClassCategory(GHSHazardClass::FLAMMABLE_LIQUIDS, $category);
        $allHClasses[] = [
            'class'              => GHSHazardClass::displayName(GHSHazardClass::FLAMMABLE_LIQUIDS),
            'category'           => $defaults['category_display'] ?? $category,
            'canonical'          => GHSHazardClass::FLAMMABLE_LIQUIDS,
            'category_canonical' => $category,
            'cas'                => 'MIXTURE',
            'chemical'           => 'Product flash point',
            'concentration_pct'  => null,
            'cutoff_pct'         => null,
            'source'             => 'flash_point',
            'h_codes'            => array_values($defaults['h_codes'] ?? []),
            'contributors'       => $contributors,
        ];
        foreach ($defaults['h_codes'] as $hc) {
            $allHStmts[$hc] = $allHStmts[$hc] ?? ['code' => $hc, 'text' => ''];
        }
        foreach ($defaults['p_codes'] as $pc) {
            $allPStmts[$pc] = $allPStmts[$pc] ?? ['code' => $pc, 'text' => ''];
        }
        foreach ($defaults['pictograms'] as $pict) {
            $allPictograms[$pict] = true;
        }
        if ($defaults['signal_word'] !== null
            && (self::SIGNAL_HIERARCHY[$defaults['signal_word']] ?? 0) > (self::SIGNAL_HIERARCHY[$signalWord ?? ''] ?? 0)) {
            $signalWord = $defaults['signal_word'];
        }
        foreach ($contributors as $casId) {
            $hazardousCas[$casId] = true;
        }
    }

    /**
     * Q3: a Flammable Liquids hazard class, including unmapped vendor names
     * such as "Flam. Liq. 2" or "Flammable Liquids - Category 2" (canonical
     * null), which HazardClassAliases does not normalise.
     */
    private static function isFlammableLiquidsClass(?string $canonical, string $class): bool
    {
        return $canonical === GHSHazardClass::FLAMMABLE_LIQUIDS
            || ($canonical === null && preg_match('/flam(mable)?\.?\s*liq/i', $class) === 1);
    }

    /** Q3: union of the Flammable Liquids P-codes in GHSHazardData. */
    private static function flammableLiquidPCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            $set = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                if (HazardClassAliases::normalize((string) ($entry['class'] ?? '')) === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                    foreach ($entry['p_codes'] ?? [] as $p) {
                        $set[(string) $p] = true;
                    }
                }
            }
            $codes = array_keys($set);
        }
        return $codes;
    }

    /**
     * Q3: the Flammable Liquids P-codes that no health or environmental
     * GHSHazardData entry carries (P210, P233, P240-P243, P370+P378,
     * P403+P235). P280, P501 and P303+P361+P353 are cross-cutting.
     */
    private static function flammabilityOnlyPCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            $shared = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                $canonical = HazardClassAliases::normalize((string) ($entry['class'] ?? ''));
                if ($canonical !== null && GHSHazardClass::group($canonical) !== 'physical') {
                    foreach ($entry['p_codes'] ?? [] as $p) {
                        $shared[(string) $p] = true;
                    }
                }
            }
            $codes = array_values(array_filter(self::flammableLiquidPCodes(), static fn (string $p): bool => !isset($shared[$p])));
        }
        return $codes;
    }

    /** v1.11: a route-less "Acute Toxicity" / "Acute Tox." (aliased to oral) stands for any route. */
    private const ACUTE_ROUTE_CANONICALS = [
        GHSHazardClass::ACUTE_TOXICITY_ORAL,
        GHSHazardClass::ACUTE_TOXICITY_DERMAL,
        GHSHazardClass::ACUTE_TOXICITY_INHALATION,
    ];

    /**
     * v1.11: a free-text class name ending in its category: "Acute Tox. 3",
     * "Eye Irritation - Category 2A", "Carcinogenicity (Category 2)",
     * "Acute Tox. 4 Inhalation". Groups: class, number, letter.
     */
    private const FREE_TEXT_CATEGORY = '/^(.+?)[\s,:\-–—(]*(?:\bcat(?:egory)?\.?\s*)?(\d+)([A-D]?)\)?(?:\s*\([^)]*\))?(?:\s+(?:oral|dermal|inhalation))?(?:\s*\*+)?$/iu';

    /** v1.11: "Acute Toxicity" / "Acute Tox." naming no route, with or without a category. */
    private static function isRoutelessAcute(string $class): bool
    {
        if (preg_match('/oral|derm|inhal/i', $class) === 1) {
            return false;
        }
        $name = preg_match(self::FREE_TEXT_CATEGORY, trim($class), $m) === 1 ? $m[1] : $class;
        return preg_match('/^acute\s+tox(?:icity|\.)?$/i', trim($name)) === 1;
    }

    /**
     * v1.12: the routes whose codes a free-text "Acute Toxicity" / "Acute
     * Tox." name keeps: the routes it names ("Acute Tox. 4 Inhalation",
     * "Acute Toxicity Cat 4 (Inhalation)", which the alias table maps to
     * oral), every route when it names none (isRoutelessAcute()). Null for
     * any other name ("Dermal toxicity", a translation): its class decides.
     */
    private static function freeTextAcuteRoutes(string $class): ?array
    {
        if (preg_match('/^\s*acute\s+tox(?:icity|\.)?(?![a-z])/i', $class) !== 1) {
            return null;
        }
        $routes = [];
        foreach (['oral' => GHSHazardClass::ACUTE_TOXICITY_ORAL, 'derm' => GHSHazardClass::ACUTE_TOXICITY_DERMAL,
                  'inhal' => GHSHazardClass::ACUTE_TOXICITY_INHALATION] as $word => $route) {
            if (preg_match('/' . $word . '/i', $class) === 1) {
                $routes[] = $route;
            }
        }
        return $routes ?: self::ACUTE_ROUTE_CANONICALS;
    }

    /**
     * v1.12: the SUMMATION_RULES category of a category read from a free-text
     * name, as a ticked category would feed it: 'Cat 1B' of Skin Corr. as
     * 'Cat 1' (the rules have no sub-category), the CLP 'Cat 2' of Eye Irrit.
     * as 'Cat 2A'. '' when the class has no such rule (Eye Irrit. 2B).
     */
    private static function freeTextSummationCategory(string $canonical, string $category): string
    {
        $rules = self::SUMMATION_RULES[$canonical] ?? [];
        if ($category === '' || isset($rules[$category])) {
            return isset($rules[$category]) ? $category : '';
        }
        $number = (string) preg_replace('/[A-D]$/', '', $category);
        if ($number !== $category) {
            return isset($rules[$number]) ? $number : '';
        }
        return isset($rules[$category . 'A']) ? $category . 'A' : '';
    }

    /** v1.11: the H-codes of the three acute-toxicity routes in GHSHazardData. */
    private static function acuteHCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            $codes = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                if (in_array(HazardClassAliases::normalize((string) ($entry['class'] ?? '')), self::ACUTE_ROUTE_CANONICALS, true)) {
                    foreach ($entry['h_codes'] ?? [] as $c) {
                        $codes[strtoupper((string) $c)] = true;
                    }
                }
            }
        }
        return $codes;
    }

    /**
     * v1.11: what a legacy free-text class name says, for the signal word of
     * a determination whose H-codes cannot work the class out (v1.12: and,
     * for a name the alias table does not map, the class and cut-off it is
     * classified with in parseDeterminationStructure()): its canonical
     * class, its category ('Cat 3', '' when the name gives none; for its
     * cut-off) and 'floor', the least severe word of the categories the name
     * allows, so the word the class surely needs. A category in the name
     * decides ("Acute Tox. 3", "Carc. 1B", "Skin Corr. 1B" Danger; "Eye
     * Irrit. 2", "STOT SE 3" Warning; "Aquatic Chronic 2" none), as does a
     * GHSHazardData key or "class category" text ("Explosives - Division
     * 1.4" Warning). Otherwise the categories the name covers do: "Serious
     * Eye Damage" and "Skin Corrosion" Danger; "Eye Irritation", "Skin
     * Sensitization" and "Carcinogenicity" (it may be Category 2) Warning.
     * Null when no class can be read from the name ("Toxic", a category split
     * off by the comma, a long name the alias table lacks, a category
     * GHSHazardData does not have, a bracket with a code or a "not": "Serious
     * Eye Damage (H319)") or it is Flammable Liquids (Q3).
     *
     * @return array{canonical: string, category: string, floor: ?string}|null
     */
    private static function readFreeTextClass(string $class, ?string $canonical): ?array
    {
        $text = trim($class);
        $low  = mb_strtolower((string) preg_replace('/\s+/', ' ', $text));
        $read = null;
        foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $key => $entry) {
            $cls = mb_strtolower((string) ($entry['class'] ?? ''));
            $cat = mb_strtolower((string) ($entry['category'] ?? ''));
            if ($low === mb_strtolower((string) $key) || $low === "{$cls} {$cat}" || $low === "{$cls} - {$cat}") {
                $read = [
                    'canonical' => (string) HazardClassAliases::normalize((string) ($entry['class'] ?? '')),
                    'category'  => HazardClassAliases::normalizeCategory((string) ($entry['category'] ?? '')),
                    'floor'     => $entry['signal_word'] ?? null,
                ];
                break;
            }
        }
        // "Lactation", "Lact.", "Reproductive Toxicity (Lactation)", "Effects on or via lactation"
        if ($read === null && preg_match('/^(?:(?:reproductive toxicity|repr\.?)[\s\-–—:,(]*)?(?:effects on or via\s+)?lact(?:ation|\.)\)?$/iu', $text) === 1) {
            $read = ['canonical' => GHSHazardClass::REPRODUCTIVE_TOXICITY, 'category' => 'Lactation', 'floor' => null];
        }
        if ($read !== null) {
            return $read['canonical'] === GHSHazardClass::FLAMMABLE_LIQUIDS ? null : $read;
        }
        $base   = $text;
        $num    = '';
        $letter = '';
        if (preg_match(self::FREE_TEXT_CATEGORY, $text, $m) === 1) {
            $named = HazardClassAliases::normalize(trim($m[1]));
            if ($named !== null && ($canonical === null || $named === $canonical)) {
                [$base, $num, $letter, $canonical] = [trim($m[1]), $m[2], strtoupper($m[3]), $named];
            }
        }
        // A qualifier in brackets ("Press. Gas (Liq.)"): every category of the
        // class decides. One holding a code, a number or a "not" ("Serious Eye
        // Damage (H319)", "(not classified)") is not read.
        if ($canonical === null && preg_match('/^(.+?)\s*\(([^)]*)\)$/u', $text, $pm) === 1
            && preg_match('/\d|\bnot?\b|\bnon\b/i', $pm[2]) !== 1) {
            $base      = '';
            $canonical = HazardClassAliases::normalize($pm[1]);
        }
        if ($canonical === null || $canonical === GHSHazardClass::FLAMMABLE_LIQUIDS) {
            return null;
        }
        $routes = $canonical === GHSHazardClass::ACUTE_TOXICITY_ORAL && self::isRoutelessAcute($text)
            ? self::ACUTE_ROUTE_CANONICALS : [$canonical];
        $name = rtrim(str_replace('.', '', mb_strtolower((string) preg_replace('/\s+/', ' ', $base))));
        $all = $byNum = $byName = [];
        foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $key => $entry) {
            if (!in_array(HazardClassAliases::normalize((string) ($entry['class'] ?? '')), $routes, true)) {
                continue;
            }
            $all[] = $entry;
            if ($num !== '' && preg_match('/^Cat (\d+)/', HazardClassAliases::normalizeCategory((string) ($entry['category'] ?? '')), $cm) === 1 && $cm[1] === $num) {
                $byNum[] = $entry;
            }
            // The key names the category's own class: 'Eye Irritation - Category 2A'.
            if ($name !== '' && str_starts_with(mb_strtolower(explode(' - ', (string) $key)[0]), $name)) {
                $byName[] = $entry;
            }
        }
        if ($all === [] || ($num !== '' && $byNum === [])) {
            return null;
        }
        $floor = 'Danger';
        foreach ($num !== '' ? $byNum : ($byName ?: $all) as $entry) {
            $sw = $entry['signal_word'] ?? null;
            if ((self::SIGNAL_HIERARCHY[$sw ?? ''] ?? 0) < (self::SIGNAL_HIERARCHY[$floor ?? ''] ?? 0)) {
                $floor = $sw;
            }
        }
        return ['canonical' => $canonical, 'category' => $num !== '' ? "Cat {$num}{$letter}" : '', 'floor' => $floor];
    }

    /** Q3: H-codes of every non-Flammable-Liquids GHSHazardData entry that carries GHS02. */
    private static function otherFlameHCodes(): array
    {
        static $codes = null;
        if ($codes === null) {
            $set = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                if (!in_array('GHS02', $entry['pictograms'] ?? [], true)
                    || HazardClassAliases::normalize((string) ($entry['class'] ?? '')) === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                    continue;
                }
                foreach ($entry['h_codes'] ?? [] as $h) {
                    $set[(string) $h] = true;
                }
            }
            $codes = array_keys($set);
        }
        return $codes;
    }

    /**
     * Apply GHS pictogram precedence rules.
     * GHS06 (skull) takes precedence over GHS07 (exclamation).
     * GHS05 (corrosion) takes precedence over GHS07 for skin/eye.
     */
    private function applyPictogramPrecedence(array $pictograms): array
    {
        return self::orderPictograms($pictograms);
    }

    /**
     * The pictogram precedence and order of applyPictogramPrecedence() as a
     * pure static helper (GlobalHazardRules, 2026-12-22: a rule's pictograms
     * are merged with the same rules the engine uses).
     *
     * @param  string[] $pictograms
     * @return string[]
     */
    public static function orderPictograms(array $pictograms): array
    {
        // If GHS06 present, remove GHS07
        if (in_array('GHS06', $pictograms)) {
            $pictograms = array_filter($pictograms, fn($p) => $p !== 'GHS07');
        }
        // If GHS05 present, remove GHS07
        if (in_array('GHS05', $pictograms)) {
            $pictograms = array_filter($pictograms, fn($p) => $p !== 'GHS07');
        }
        // If GHS02 or GHS01 present with GHS04, remove GHS04 context overlap
        // (gas cylinder for compressed gases is separate, keep it)

        $result = array_values(array_unique($pictograms));
        usort($result, function ($a, $b) {
            return (self::PICTOGRAM_PRIORITY[$b] ?? 0) <=> (self::PICTOGRAM_PRIORITY[$a] ?? 0);
        });

        return $result;
    }

    /**
     * Look up a CAS number determination and convert it to hazard data
     * that can be merged into the classification result.
     *
     * @return array|null  Null if no active determination exists.
     */
    private function applyCASDetermination(Database $db, string $cas, string $name, float $conc): ?array
    {
        $cpd = $db->fetch(
            "SELECT determination_json FROM competent_person_determinations
             WHERE cas_number = ? AND is_active = 1
             ORDER BY updated_at DESC LIMIT 1",
            [$cas]
        );

        if (!$cpd) {
            return null;
        }

        $det = json_decode($cpd['determination_json'] ?? '{}', true);
        if (empty($det)) {
            return null;
        }

        return $this->parseDeterminationStructure($det, $cas, $name, $conc, 'CAS determination');
    }

    /**
     * Parse a determination JSON structure (same shape as
     * competent_person_determinations.determination_json OR the
     * raw_materials.manual_hazard_json column) into a normalized
     * hazard contribution suitable for merging into classify() output.
     *
     * @param array  $det    Decoded determination JSON
     * @param string $cas    The CAS number (or '' for trade-secret rows)
     * @param string $name   Chemical name (or 'Trade Secret')
     * @param float  $conc   Concentration percent in the composition
     * @param string $source Label for the `source` field on hazard_classes
     * @param float|null $bufferConc #15: concentration for the ATE / aquatic buffers (trade secrets: the RM's real share while $conc = 100 bypasses the cut-offs); null = $conc
     * @return array  Same shape as applyCASDetermination() return value
     */
    private function parseDeterminationStructure(array $det, string $cas, string $name, float $conc, string $source, ?float $bufferConc = null, ?string $contributorKey = null): array
    {
        // Parse H-statements
        $hStmts = [];
        $hRaw = array_filter(array_map('trim', explode(',', $det['h_statements'] ?? '')));
        foreach ($hRaw as $code) {
            $hStmts[$code] = ['code' => $code, 'text' => GHSStatements::hText($code)];
        }

        // Parse P-statements
        $pStmts = [];
        $pRaw = array_filter(array_map('trim', explode(',', $det['p_statements'] ?? '')));
        foreach ($pRaw as $code) {
            $pStmts[$code] = ['code' => $code, 'text' => GHSStatements::pText($code)];
        }
        // #39: a legacy P281 is P280 here already (classify() maps it at the
        // end), so the Q3 filter below treats it as after a form resave.
        $pStmts = GHSStatements::replaceWithdrawnPCodes($pStmts);

        // Parse pictograms
        $pictograms = array_filter(array_map('trim', explode(',', $det['pictograms'] ?? '')));

        // Signal word
        $signalWord = !empty($det['signal_word']) ? $det['signal_word'] : null;

        // Hazard classes — use selected_hazards keys to get proper class/category
        $hazardClasses = [];
        $ghsData = GHSHazardData::HAZARD_CLASSIFICATIONS;
        $selectedHazards = json_decode($det['selected_hazards'] ?? '[]', true) ?: [];

        // Phase 2 (v1.2-cpd-cutoffs): each CPD-sourced hazard class must
        // clear its canonical GHS cutoff to contribute. Entries that fall
        // below the cutoff at the component's concentration are dropped and
        // logged as 'cpd_below_cutoff' in the trace. If no entry triggers,
        // the whole CPD contribution (H/P-codes, pictograms, signal word)
        // is suppressed — see below.
        $anyTriggered = false;
        $bufferConc    = $bufferConc ?? $conc;
        // A trade-secret declaration applies whatever the dilution, so $conc is
        // 100 and its own class triggers; but what it adds to a TOTAL has to be
        // its real share of the product, or a 0.5 % ingredient would fill a
        // 3 % limit on its own. (The old limits never added these up: the class
        // had already triggered, so the total was skipped.)
        $sumConc       = $this->limits->isBefore() ? $conc : $bufferConc;
        // #15: one determination feeds each ATE route once, at its most severe
        // declared category (an H300-derived JSON selects Oral Cat 1 AND Cat 2).
        $ateCandidates = [];
        $flSkipped    = false; // Q3: a Flammable Liquids entry was ignored
        $flUnmapped   = false; // v1.10: a free-text one HazardClassAliases does not map ("Flam. Liq. 2") was ignored
        $unknownKey   = false; // v1.9: a selected hazard key GHSHazardData no longer has
        $ftCanonicals = [];    // v1.12: classes whose codes triggered free-text names keep (a read class, acute routes)

        if (!empty($selectedHazards)) {
            foreach ($selectedHazards as $key) {
                if (!isset($ghsData[$key])) {
                    $unknownKey = true;
                    continue;
                }
                $entry         = $ghsData[$key];

                $canonical     = HazardClassAliases::normalize($entry['class']);
                $categoryCanon = HazardClassAliases::normalizeCategory($entry['category']);
                // Q3: a declared Flammable Liquids entry never triggers (the
                // product flash point decides); remember the CAS as a contributor.
                if ($canonical === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                    $this->recordFlammableIngredient($cas, $name, $conc, (string) ($categoryCanon ?? ''), $source);
                    $flSkipped = true;
                    continue;
                }
                $cutoff        = $this->getCutoff($canonical ?? '', $categoryCanon, (string) $cas, (string) $name);

                // Feed the summation buffer for every CPD-declared
                // (class, category), triggered or not. The buffer is
                // consulted by applySummationRules after the main loop.
                $this->addToSummationBuffer(
                    $canonical, $categoryCanon, $cas, $name, $sumConc,
                    $source, $conc >= $cutoff, $contributorKey, (string) ($entry['category'] ?? ''), (array) ($entry['h_codes'] ?? [])
                );

                // Phase 3c: feed the ATE buffer for acute-toxicity routes.
                // CPDs may carry explicit LD50/LC50 values via the ate_*
                // fields on determination_json; otherwise we fall back to
                // GHS Table 3.1.2 category-defaults at resolve time.
                $ateRoute = $this->canonicalToAteRoute($canonical, $det);
                if ($ateRoute !== null && $categoryCanon !== '') {
                    $prevCat = $ateCandidates[$ateRoute] ?? null;
                    if ($prevCat === null || $this->categoryToSeverity($categoryCanon) < $this->categoryToSeverity($prevCat)) {
                        $ateCandidates[$ateRoute] = $categoryCanon;
                    }
                }

                // Phase 4: feed the aquatic buffer for GHS09 routes. CPDs
                // may carry explicit M-factors via the m_factor_* fields.
                $aquaticRoute = $this->canonicalToAquaticRoute($canonical);
                if ($aquaticRoute !== null && $categoryCanon !== '') {
                    $mFactor = $this->resolveMFactor($det, $aquaticRoute, 'cpd');
                    $this->addToAquaticBuffer(
                        $aquaticRoute, $cas, $name, $bufferConc, $categoryCanon,
                        $mFactor['value'], $mFactor['source'],
                        $source, $contributorKey
                    );
                    // Aquatic classification is summation-only per GHS 4.1.3.
                    // Don't let the CPD's aquatic entries trigger a
                    // per-component classification (which would bypass the
                    // M-factor summation entirely) — flag triggered=false so
                    // the summation pass is authoritative, and record the
                    // skip in the trace for audit.
                    $this->traceStep('aquatic_per_component_skipped', "CPD {$cas} aquatic — per-component trigger skipped; summation-only per GHS 4.1.3", [
                        'cas' => $cas, 'canonical' => $canonical, 'category' => $categoryCanon,
                        'concentration' => $conc, 'source' => $source,
                    ]);
                    continue;
                }

                if ($conc < $cutoff) {
                    $this->traceStep('cpd_below_cutoff', "CPD {$cas} {$entry['class']} {$entry['category']} below cutoff", [
                        'cas' => $cas, 'class' => $entry['class'], 'category' => $entry['category'],
                        'canonical' => $canonical, 'category_canonical' => $categoryCanon,
                        'concentration' => $conc, 'cutoff' => self::traceCutoff($cutoff), 'source' => $source,
                    ]);
                    continue;
                }

                $anyTriggered = true;
                $hazardClasses[] = [
                    'class'              => $entry['class'],
                    'category'           => $entry['category'],
                    'canonical'          => $canonical,
                    'category_canonical' => $categoryCanon,
                    'cas'                => $cas,
                    'chemical'           => $name,
                    'concentration_pct'  => $conc,
                    'cutoff_pct'         => $cutoff,
                    'source'             => $source,
                ];
            }
            foreach ($ateCandidates as $ateRoute => $ateCategory) {
                $explicitAte = $this->resolveExplicitAte($det, $ateRoute, 'cpd');
                $this->addToAteBuffer(
                    $ateRoute, $cas, $name, $bufferConc, $ateCategory,
                    $explicitAte['value'], $explicitAte['source'],
                    $source, $contributorKey
                );
            }
        } else {
            $classRaw = array_filter(array_map('trim', explode(',', $det['hazard_classes'] ?? '')));
            foreach ($classRaw as $classStr) {
                $canonical = HazardClassAliases::normalize($classStr);
                if (self::isFlammableLiquidsClass($canonical, $classStr)) {   // Q3, as above
                    $this->recordFlammableIngredient($cas, $name, $conc, '', $source);
                    // An unmapped spelling used to count as a class of its own,
                    // so the row kept its stored word: it still does (the
                    // signal-word re-derivation below stays for mapped ones).
                    if ($canonical === GHSHazardClass::FLAMMABLE_LIQUIDS) {
                        $flSkipped = true;
                    } else {
                        $flUnmapped = true;
                    }
                    continue;
                }
                // v1.12: a name the alias table does not map is read for its
                // class and category ("Acute Tox. 3", "Carc. 1B", "STOT SE 3",
                // "Carcinogenicity (Category 2)"; Flammable Liquids never). It
                // applies at that category's cut-off and keeps its class's codes
                // below; its entry keeps the name and no canonical class.
                // v1.13: a name it maps with its category in it ("STOT SE
                // Category 3", "Eye Irritation Cat 2A") is held to that
                // category's cut-off too, not its class's lowest; one without
                // a category ("Eye Irritation") keeps the class's lowest.
                $read = self::readFreeTextClass($classStr, $canonical);
                if ($read !== null && $canonical !== null && ($read['category'] === '' || $read['canonical'] !== $canonical)) {
                    $read = null;
                }
                $cutoff = $read !== null
                    ? $this->freeTextCutoff($read['canonical'], $read['category'], (string) $cas, (string) $name)
                    : $this->getCutoff($canonical ?? '', null, (string) $cas, (string) $name);

                // Free-text entries have no category, so they don't land in
                // SUMMATION_RULES (which is keyed by specific categories).
                // Still record the attempt — addToSummationBuffer silently
                // drops uncategorised entries so the buffer stays coherent.
                // v1.12: a category read from the name feeds it below its
                // cut-off, as a ticked one does (one that triggers is
                // classified already: its entry has no category to dedupe on).
                if ($read !== null) {
                    // Under the OSHA limits the buffer decides the whole class
                    // (applyOshaSummation and applySkinEyeLimits read nothing
                    // else), so an ingredient AT or above its own cut-off has to
                    // be in it as well. Feeding only the ones below it lost, for
                    // example, the serious eye damage that Table A.3.3 gets from
                    // a skin corrosive the sheet had already classified
                    // (owner, 2026-12-30). The old limits read the buffer only
                    // for ingredients below their cut-off: unchanged for them.
                    if ($conc < $cutoff || !$this->limits->isBefore()) {
                        $this->addToSummationBuffer(
                            $read['canonical'],
                            $this->limits->isBefore()
                                ? self::freeTextSummationCategory($read['canonical'], $read['category'])
                                : $read['category'],   // limitCategory() counts it with its category
                            $cas, $name, $sumConc, $source, $conc >= $cutoff, $contributorKey,
                            // Which effect it names, for A.8.3.4.5 (byEffect()):
                            // the typed class and the codes the determination declares.
                            $classStr, array_keys($hStmts)
                        );
                    }
                    // Poisoning written as free text ("Acute Tox. 4") is worked
                    // out from the whole formula like any other, or it would be
                    // dropped by the limits above and never counted at all.
                    // The ROUTES come from the name itself ("Acute Tox. 3
                    // (Dermal)"), never from $read['canonical']: the alias table
                    // maps every acute name to the oral class, so reading the
                    // route from it put skin and breathing poisoning into the
                    // swallowing sum (owner, 2026-12-30). A name that states no
                    // route is read from the statements the determination
                    // declares (H302 = swallowed): A.1.3.2 asks for the routes
                    // there is evidence for, so "Acute Tox. 4" with only H302
                    // on it must not come out as harmful on the skin and
                    // breathed in as well.
                    foreach ($this->limits->isBefore() ? [] : $this->freeTextAteCanonicals($classStr, array_keys($hStmts), $read) as $ftCanonical) {
                        $ftRoute = $this->canonicalToAteRoute($ftCanonical, $det);
                        if ($ftRoute === null || $read['category'] === '') {
                            continue;
                        }
                        $explicitAte = $this->resolveExplicitAte($det, $ftRoute, 'cpd');
                        $this->addToAteBuffer(
                            $ftRoute, $cas, $name, $bufferConc, $read['category'],
                            $explicitAte['value'], $explicitAte['source'], $source, $contributorKey
                        );
                    }
                } else {
                    $this->addToSummationBuffer(
                        $canonical, '', $cas, $name, $sumConc,
                        $source, $conc >= $cutoff, $contributorKey
                    );
                }

                if ($conc < $cutoff) {
                    $this->traceStep('cpd_below_cutoff', "CPD {$cas} {$classStr} below cutoff (free-text, no category)", [
                        'cas' => $cas, 'class' => $classStr,
                        'canonical' => $canonical,
                        'read' => $read,
                        'concentration' => $conc, 'cutoff' => self::traceCutoff($cutoff), 'source' => $source,
                    ]);
                    continue;
                }

                // v1.12: the codes it keeps. A route-less acute name keeps
                // every route's, one naming a route that route's.
                $own = $read['canonical'] ?? $canonical;
                if ($own !== null) {
                    $routes = in_array($own, self::ACUTE_ROUTE_CANONICALS, true) ? self::freeTextAcuteRoutes($classStr) : null;
                    foreach ($routes ?? ($read !== null && $canonical === null ? [$own] : []) as $keep) {
                        $ftCanonicals[$keep] = true;
                    }
                }

                $anyTriggered = true;
                $hazardClasses[] = [
                    'class'              => $classStr,
                    'category'           => '',
                    // Under the OSHA limits the same hazard is now in the
                    // summation buffer as well (it has to be, for the eye
                    // total of Table A.3.3). Naming the class and category it
                    // was read as lets alreadyClassified() see it, so the
                    // summation does not add a second line for the hazard this
                    // line already states (owner, 2026-12-30). The line still
                    // prints the words that were typed.
                    'canonical'          => $canonical ?? (!$this->limits->isBefore() && $read !== null ? $read['canonical'] : null),
                    'category_canonical' => !$this->limits->isBefore() && $read !== null ? $read['category'] : '',
                    'cas'                => $cas,
                    'chemical'           => $name,
                    'concentration_pct'  => $conc,
                    'cutoff_pct'         => $cutoff,
                    'source'             => $source,
                ];
            }
        }

        // If no CPD-sourced hazard class triggered, strip H/P-codes,
        // pictograms, and the signal word as well. The CPD's companion
        // statements are only valid contributions when at least one of
        // its declared hazard classes clears a cutoff — otherwise a
        // CPD-declared H350 would leak into the SDS even when the
        // underlying carcinogenicity classification doesn't fire.
        if (!$anyTriggered && (!empty($hStmts) || !empty($pStmts) || !empty($pictograms) || $signalWord !== null)) {
            $this->traceStep('cpd_all_below_cutoff', "CPD {$cas} ({$name}) had no hazard class clear cutoff; suppressing H/P-codes, pictograms, signal word", [
                'cas' => $cas, 'concentration' => $conc, 'source' => $source,
                'dropped_h' => array_keys($hStmts),
                'dropped_p' => array_keys($pStmts),
                'dropped_pictograms' => $pictograms,
                'dropped_signal_word' => $signalWord,
            ]);
            $hStmts     = [];
            $pStmts     = [];
            $pictograms = [];
            $signalWord = null;
        } elseif ($anyTriggered) {
            // When SOME classes fire but not all the CPD declared, filter
            // the companion H-codes and pictograms to drop those whose
            // only associated classes are among the non-triggered ones.
            // Without this, a CPD declaring both Acute Tox Oral Cat 4 and
            // Aquatic Chronic Cat 2 (with h_statements="H302,H411" and
            // pictograms="GHS07,GHS09") would leak H411+GHS09 onto every
            // SDS even when the aquatic class didn't trigger — producing
            // environmental pictograms on products with no environmental
            // hazard classes listed.
            //
            // P-codes are left alone: many (P210, P280, P304+P340, …) are
            // cross-cutting across multiple hazard classes and a strict
            // filter would drop legitimate P-code contributions.
            $entryCanonicals = [];
            foreach ($hazardClasses as $hc) {
                if (!empty($hc['canonical'])) {
                    $entryCanonicals[$hc['canonical']] = true;
                }
            }
            $triggeredCanonicals = $entryCanonicals + $ftCanonicals;
            $hStmts     = $this->filterCpdCodesByTriggeredClasses($hStmts,     $triggeredCanonicals, 'h_codes',    $cas, $source);
            $pictograms = $this->filterCpdCodesByTriggeredClasses($pictograms, $triggeredCanonicals, 'pictograms', $cas, $source);
            // Q3: flammability P-codes must not ride along on another
            // triggered class; the product flash point decides flammability.
            // The flammability-only ones (P210, P233, P240-P243, P370+P378,
            // P403+P235) are filtered on every determination; the
            // cross-cutting ones (P280, P501, P303+P361+P353) only when a
            // Flammable Liquids entry was ignored, as they may have come from
            // it: a Flammable Liquids class, or an H224-H227 stored without one
            // (left after the class was deselected, or a federal prefill row
            // whose class matched no key; the mixture step strips it).
            // Otherwise they are the determination's own (a P280 ticked by
            // hand next to Acute Toxicity Oral 3). Only the Flammable Liquids
            // P-code set is filtered; every other P-code stays cross-cutting.
            $flEntry = $flSkipped || $flUnmapped || array_intersect(array_map('strtoupper', $hRaw), self::FLAMMABLE_LIQUID_H_CODES) !== [];
            $flP     = array_intersect_key($pStmts, array_flip($flEntry ? self::flammableLiquidPCodes() : self::flammabilityOnlyPCodes()));
            $pStmts  = array_diff_key($pStmts, $flP)
                     + $this->filterCpdCodesByTriggeredClasses($flP, $triggeredCanonicals, 'p_codes', $cas, $source);
            // v1.9: on Auto (no signal_word_override) the signal word of a
            // determination with selected hazard classes follows the classes
            // that trigger, so a stored word never sticks when the hazards
            // change. A manual override is kept, except over an ignored
            // Flammable Liquids entry (Q3, below). Legacy free-text classes
            // (no selected_hazards) keep their stored word: a free-text class
            // cannot always be worked out (H350i, a shared H-code). The form
            // ticks their hazards where the class names match, and asks for
            // the rest before saving.
            $autoSignal = !empty($selectedHazards) && GHSHelper::signalWordOverride($det) === '';
            if ($flSkipped || $autoSignal) {
                // The declared signal word may come from the ignored Flam. Liq.
                // entry (e.g. Danger for Cat 2), from a class that did not
                // trigger, or be stale: re-derive it from the triggered
                // classes and never fall back to the declared word when every
                // triggered class could be re-derived (e.g. Lactation-only →
                // no signal word). A free-text class (no category) is derived
                // from the H-codes that survived filtering; only when that
                // finds nothing is the declared word kept (legacy data).
                $sw = null;
                $underivable = false;
                $keptH = [];
                foreach (array_keys($hStmts) as $kc) {
                    foreach (explode('+', (string) $kc) as $part) {
                        $keptH[strtoupper(trim($part))] = true;
                    }
                }
                // v1.11: the most severe word a free-text class still needs
                // although the codes above cannot work it out (readFreeTextClass()),
                // when it applies at its own class's cut-off.
                $needs = null;
                $need  = function (string $class, ?string $canonical) use (&$needs, $conc, $cas, $name): void {
                    $read = self::readFreeTextClass($class, $canonical);
                    if ($read !== null
                        && $conc >= $this->freeTextCutoff($read['canonical'], $read['category'], $cas, $name)
                        && (self::SIGNAL_HIERARCHY[$read['floor'] ?? ''] ?? 0) > (self::SIGNAL_HIERARCHY[$needs ?? ''] ?? 0)) {
                        $needs = $read['floor'];
                    }
                };
                foreach ($hazardClasses as $hcT) {
                    $canT = (string) ($hcT['canonical'] ?? '');
                    $catT = (string) ($hcT['category_canonical'] ?? '');
                    $cand = null;
                    if ($canT !== '' && $catT !== '') {
                        $cand = $this->getDefaultsForClassCategory($canT, $catT)['signal_word'] ?? null;
                    } else {
                        $found = false;
                        foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $gEntry) {
                            if ($canT === '' || HazardClassAliases::normalize((string) ($gEntry['class'] ?? '')) !== $canT) {
                                continue;
                            }
                            if (array_intersect_key(array_flip(array_map('strval', $gEntry['h_codes'] ?? [])), $keptH) === []) {
                                continue;
                            }
                            $found = true;
                            $gsw = $gEntry['signal_word'] ?? null;
                            if ($gsw !== null && (self::SIGNAL_HIERARCHY[$gsw] ?? 0) > (self::SIGNAL_HIERARCHY[$cand ?? ''] ?? 0)) {
                                $cand = $gsw;
                            }
                        }
                        if (!$found) {
                            // v1.12: a name read below the 1 % default cut-off
                            // (it counts from its own) gives only the word its
                            // name needs, as in v1.11, not the stored word.
                            if ($canT !== '' || $conc >= $this->getCutoff('', null)) {
                                $underivable = true;
                            }
                            $need((string) ($hcT['class'] ?? ''), $canT === '' ? null : $canT);
                        }
                        // v1.11: a route-less "Acute Toxicity" is aliased to oral, so
                        // the filter dropped its dermal / inhalation codes (H311, H331).
                        if ($canT === GHSHazardClass::ACUTE_TOXICITY_ORAL && self::isRoutelessAcute((string) ($hcT['class'] ?? ''))) {
                            $declAcute = [];
                            foreach ($hRaw as $kc) {
                                foreach (explode('+', (string) $kc) as $part) {
                                    if (isset(self::acuteHCodes()[strtoupper(trim($part))])) {
                                        $declAcute[] = strtoupper(trim($part));
                                    }
                                }
                            }
                            $acute = GHSHelper::hCodesSignalFloor($declAcute);
                            if ((self::SIGNAL_HIERARCHY[$acute ?? ''] ?? 0) > (self::SIGNAL_HIERARCHY[$needs ?? ''] ?? 0)) {
                                $needs = $acute;
                            }
                        }
                    }
                    if ($cand !== null
                        && (self::SIGNAL_HIERARCHY[$cand] ?? 0) > (self::SIGNAL_HIERARCHY[$sw ?? ''] ?? 0)) {
                        $sw = $cand;
                    }
                }
                $derived = $underivable ? ($sw ?? $signalWord) : $sw;
                // v1.11: such a class keeps the declared word up to the word it
                // needs ("Acute Tox. 3" next to "Eye Irritation": Danger, where
                // the word of the worked-out class alone gave Warning). Only ever
                // raises, never above the declared word.
                if ($needs !== null && $signalWord !== null) {
                    $kept = (self::SIGNAL_HIERARCHY[$signalWord] ?? 0) > (self::SIGNAL_HIERARCHY[$needs] ?? 0) ? $needs : $signalWord;
                    if ((self::SIGNAL_HIERARCHY[$kept] ?? 0) > (self::SIGNAL_HIERARCHY[$derived ?? ''] ?? 0)) {
                        $derived = $kept;
                    }
                }
                if (!$flSkipped && $unknownKey && $signalWord !== null
                    && (self::SIGNAL_HIERARCHY[$signalWord] ?? 0) > (self::SIGNAL_HIERARCHY[$derived ?? ''] ?? 0)) {
                    // A selected key GHSHazardData no longer has: its word
                    // cannot be worked out, so the stored word is the floor.
                    $derived = $signalWord;
                }
                // v1.9: the word also covers every H-code that still prints
                // (one ticked by hand, one left from a more severe category of
                // a class that triggers, a combined code): each needs at least
                // the lowest word GHS gives it (GHSHelper::hCodeSignalFloor():
                // H350 Danger, H228 Warning, H362 / H231 / EUH066 none).
                $floor = GHSHelper::hCodesSignalFloor(array_keys($hStmts));
                if ($floor !== null && (self::SIGNAL_HIERARCHY[$floor] ?? 0) > (self::SIGNAL_HIERARCHY[$derived ?? ''] ?? 0)) {
                    $derived = $floor;
                }
                if ($derived !== $signalWord) {
                    $this->traceStep('cpd_signal_word_derived', "CPD {$cas} signal word from its triggered classes: " . ($derived ?? 'none') . ' (stored: ' . ($signalWord ?? 'none') . ')', [
                        'cas' => $cas, 'stored' => $signalWord, 'derived' => $derived, 'source' => $source,
                    ]);
                }
                $signalWord = $derived;
            } elseif ($ftCanonicals !== []) {
                // v1.12: a legacy free-text row keeps its stored word, which
                // never covered the codes it keeps only now (H301 of "Acute
                // Tox. 3", H331 of a route-less "Acute Toxicity"): those set
                // their floor, as above. Only ever raises.
                $newCodes = [];
                foreach (array_keys($hStmts) as $kc) {
                    $classes = self::cpdCodeCanonicals('h_codes')[(string) $kc] ?? null;
                    if ($classes !== null && array_intersect_key($classes, $entryCanonicals) === []) {
                        $newCodes[] = (string) $kc;
                    }
                }
                $floor = GHSHelper::hCodesSignalFloor($newCodes);
                if ((self::SIGNAL_HIERARCHY[$floor ?? ''] ?? 0) > (self::SIGNAL_HIERARCHY[$signalWord ?? ''] ?? 0)) {
                    $this->traceStep('cpd_signal_word_derived', "CPD {$cas} signal word raised for its free-text class codes: {$floor} (stored: " . ($signalWord ?? 'none') . ')', [
                        'cas' => $cas, 'stored' => $signalWord, 'derived' => $floor, 'codes' => $newCodes, 'source' => $source,
                    ]);
                    $signalWord = $floor;
                }
            }
        }

        // Exposure limits from determination
        $exposureLimits = [];
        $detLimits = json_decode($det['exposure_limits'] ?? '[]', true) ?: [];
        foreach ($detLimits as $el) {
            if (empty($el['value'])) {
                continue;
            }
            $exposureLimits[] = [
                'cas_number'        => $cas,
                'chemical_name'     => $name,
                'concentration_pct' => $conc,
                'limit_type'        => $el['limit_type'] ?? '',
                'value'             => $el['value'] ?? '',
                'units'             => $el['units'] ?? 'mg/m3',
                'notes'             => $el['notes'] ?? '',
                'source'            => $source,
            ];
        }

        return [
            'h_statements'     => $hStmts,
            'p_statements'     => $pStmts,
            'pictograms'       => $pictograms,
            'signal_word'      => $signalWord,
            'hazard_classes'   => $hazardClasses,
            'exposure_limits'  => $exposureLimits,
        ];
    }

    /**
     * GHS hazard group classification for sort ordering.
     *
     * Group 1 = Physical hazards, Group 2 = Health hazards, Group 3 = Environmental hazards.
     * Public for GlobalHazardRules (sorted class insertion, 2026-12-22).
     */
    public const HAZARD_GROUP_ORDER = [
        // Physical hazards (Group 1)
        'Explosives'                         => 1,
        'Flammable Gases'                    => 1,
        'Flammable Aerosols'                 => 1,
        'Flammable Liquids'                  => 1,
        'Flammable Solids'                   => 1,
        'Self-Reactive Substances'           => 1,
        'Pyrophoric Liquids'                 => 1,
        'Pyrophoric Solids'                  => 1,
        'Self-Heating Substances'            => 1,
        'Oxidizing Liquids'                  => 1,
        'Oxidizing Solids'                   => 1,
        'Oxidizing Gases'                    => 1,
        'Gases Under Pressure'               => 1,
        'Corrosive to Metals'                => 1,
        'Substances which, in contact with water, emit flammable gases' => 1,
        'Combustible Dust'                   => 1, // A12(c) OSHA-defined physical hazard (SDSGenerator::applyCombustibleDust)

        // Health hazards (Group 2)
        'Acute Toxicity (Oral)'              => 2,
        'Acute Toxicity (Dermal)'            => 2,
        'Acute Toxicity (Inhalation)'        => 2,
        'Skin Corrosion/Irritation'          => 2,
        'Serious Eye Damage/Eye Irritation'  => 2,
        'Respiratory Sensitization'          => 2,
        'Skin Sensitization'                 => 2,
        'Germ Cell Mutagenicity'             => 2,
        'Carcinogenicity'                    => 2,
        'Reproductive Toxicity'              => 2,
        'STOT — Single Exposure'             => 2,
        'STOT — Repeated Exposure'           => 2,
        'Aspiration Hazard'                  => 2,

        // Environmental hazards (Group 3)
        'Hazardous to the Aquatic Environment (Acute)'   => 3,
        'Hazardous to the Aquatic Environment (Chronic)' => 3,
        'Hazardous to the Ozone Layer'                   => 3,
    ];

    /**
     * #37 Per-CAS H-codes from the UNconsolidated hazard-class list. A
     * per-component entry credits its own CAS; a mixture entry (cas 'MIXTURE':
     * summation, ATE, aquatic, Q3 flash point) credits each contributor CAS.
     * FG_OVERRIDE, TRADE_SECRET, MIXTURE and any other upper-case pseudo-key
     * are never attributed. Codes are the class/category entry the h_codes
     * stamping in classify() uses (HazardRowNormalizer::entryFor); a
     * sub-category with no row of its own (Skin Corr. 'Cat 1B') falls back to
     * its base category ('Cat 1'); an entry's own h_codes are the last resort.
     *
     * @return array<string,string[]>  CAS => sorted unique H-codes
     */
    private function buildCasHCodeMap(array $hazardClasses): array
    {
        $isPseudo = static fn(string $key): bool => $key === '' || preg_match('/^[A-Z_]+$/', $key) === 1;
        $map = [];
        foreach ($hazardClasses as $hc) {
            $canonical = (string) ($hc['canonical'] ?? '');
            $category  = (string) ($hc['category_canonical'] ?? '');
            $ownCodes  = array_map('strval', (array) ($hc['h_codes'] ?? []));
            $codes = [];
            if ($canonical !== '' && $category !== '') {
                $entry = HazardRowNormalizer::entryFor($canonical, $category, (string) ($hc['category'] ?? ''), $ownCodes);
                if ($entry === null && preg_match('/^Cat (\d)[A-C]$/', $category, $m) === 1) {
                    $entry = HazardRowNormalizer::entryFor($canonical, 'Cat ' . $m[1], '', $ownCodes);
                }
                $codes = (array) ($entry['h_codes'] ?? []);
            }
            if ($codes === []) {
                $codes = $ownCodes;
            }
            $codes = array_values(array_filter(
                array_map(static fn($c): string => (string) $c, $codes),
                static fn(string $c): bool => $c !== ''
            ));
            if ($codes === []) {
                continue;
            }
            $cas = (string) ($hc['cas'] ?? '');
            // The Q3 flash-point entry is the MIXTURE's category: its code is
            // never credited to the contributing solvents (they keep their own
            // code, added below). Contributors stay for disclosure / trace.
            if ($cas === 'MIXTURE' && ($hc['source'] ?? '') === 'flash_point') {
                continue;
            }
            $targets = $cas === 'MIXTURE' ? (array) ($hc['contributors'] ?? []) : [$cas];
            foreach ($targets as $target) {
                $target = is_array($target) ? (string) ($target['cas'] ?? '') : (string) $target;
                if ($isPseudo($target)) {
                    continue;
                }
                foreach ($codes as $code) {
                    $map[$target][$code] = true;
                }
            }
        }
        // Each flammable ingredient's OWN Flammable Liquids code (per-CAS map
        // only; never $allHStmts / hazard_classes, so Section 2 still follows
        // the product flash point alone).
        $ownFlamCode = [1 => 'H224', 2 => 'H225', 3 => 'H226', 4 => 'H227'];
        foreach ($this->flammableIngredientCats as $flCas => $flCat) {
            if (isset($ownFlamCode[$flCat]) && !$isPseudo((string) $flCas)) {
                $map[(string) $flCas][$ownFlamCode[$flCat]] = true;
            }
        }
        $out = [];
        foreach ($map as $cas => $set) {
            $list = array_keys($set);
            sort($list, SORT_STRING);
            $out[(string) $cas] = $list;
        }
        return $out;
    }

    /**
     * Consolidate hazard classes: for each unique hazard class, keep only the
     * most severe (lowest numbered) category. Then sort by GHS group order
     * (physical > health > environmental) with most severe categories first.
     *
     * @param  array $hazardClasses  Raw list from classification
     * @return array                 Consolidated and sorted list
     */
    private function consolidateHazardClasses(array $hazardClasses): array
    {
        // Group by class name, keeping only the most severe category per class
        $bestPerClass = [];
        foreach ($hazardClasses as $hc) {
            $class = $hc['class'] ?? '';
            if ($class === '') {
                continue;
            }

            // #20: one class from two sources ('Flammable liquids' / 'Flammable
            // Liquids', 'Skin Irrit.' / 'Skin Corrosion/Irritation') groups on
            // its canonical code, and ranks by the canonical category so a bare
            // PubChem '1' is not outranked by 'Category 2A'.
            $key = !empty($hc['canonical']) ? 'c:' . $hc['canonical'] : 'n:' . mb_strtolower((string) $class);
            $severity = $this->categoryToSeverity((string) (($hc['category_canonical'] ?? '') !== '' ? $hc['category_canonical'] : ($hc['category'] ?? '')));

            if (!isset($bestPerClass[$key])) {
                $bestPerClass[$key] = ['entry' => $hc, 'severity' => $severity];
            } elseif ($severity < $bestPerClass[$key]['severity']) {
                // Lower severity number = more severe (Category 1 < Category 2)
                $bestPerClass[$key] = ['entry' => $hc, 'severity' => $severity];
            }
        }

        // Extract the winning entries
        $consolidated = array_map(fn($item) => $item['entry'], $bestPerClass);

        // Sort by: 1) GHS group (physical=1, health=2, environmental=3)
        //          2) Severity within group (most severe first)
        usort($consolidated, [self::class, 'hazardClassSortCompare']);

        $beforeCount = count($hazardClasses);
        $afterCount = count($consolidated);
        if ($beforeCount !== $afterCount) {
            $this->traceStep('consolidate', 'Consolidated hazard classes to most severe per class', [
                'before' => $beforeCount,
                'after'  => $afterCount,
            ]);
        }

        return $consolidated;
    }

    /**
     * The Section 2 class order of consolidateHazardClasses(): 1) GHS group
     * (physical = 1, health = 2, environmental = 3; an unknown class counts
     * as health), 2) severity within the group (most severe first), 3) class
     * name. Public static for GlobalHazardRules (a rule's class is inserted at
     * its sorted place, 2026-12-22).
     */
    public static function hazardClassSortCompare(array $a, array $b): int
    {
        $groupA = self::HAZARD_GROUP_ORDER[$a['class'] ?? ''] ?? 2;
        $groupB = self::HAZARD_GROUP_ORDER[$b['class'] ?? ''] ?? 2;
        if ($groupA !== $groupB) {
            return $groupA <=> $groupB;
        }
        // Within same group, sort by severity (lower = more severe = listed first)
        $sevA = self::categoryToSeverity((string) (($a['category_canonical'] ?? '') !== '' ? $a['category_canonical'] : ($a['category'] ?? '')));
        $sevB = self::categoryToSeverity((string) (($b['category_canonical'] ?? '') !== '' ? $b['category_canonical'] : ($b['category'] ?? '')));
        if ($sevA !== $sevB) {
            return $sevA <=> $sevB;
        }
        // Tie-break by class name alphabetically
        return strcmp($a['class'] ?? '', $b['class'] ?? '');
    }

    /**
     * Convert a GHS category string to a numeric severity value.
     * Lower number = more severe.
     *
     * Handles formats like: "Category 1", "Category 1A", "Category 1 (1A/1B)",
     * "Category 2A", "Division 1.1", "Type A", "Lactation", etc.
     * Public static since 2026-12-22 (GlobalHazardRules); the body never used $this.
     */
    public static function categoryToSeverity(string $category): int
    {
        $cat = trim($category);
        if ($cat === '') {
            return 999;
        }

        // Accept both the GHSHazardData display form ("Category 1A") and
        // the HazardClassAliases canonical form ("Cat 1A") so callers
        // don't need to know which representation they're dealing with.
        if (preg_match('/(?:Category|Cat\.?)\s+(\d+)/i', $cat, $m)) {
            $base = (int) $m[1] * 10; // Cat 1 = 10, Cat 2 = 20, etc.
            // Sub-categories: 1A < 1B < 1C (more specific = slightly more severe)
            if (preg_match('/(\d+)([A-C])/i', $cat, $sub)) {
                $base += ord(strtoupper($sub[2])) - ord('A'); // A=0, B=1, C=2
            }
            return $base;
        }

        // #20: bare PubChem tokens ('2', '1B') rank like 'Category 2' / 'Category 1B'.
        if (preg_match('/^(\d+)([A-C])?$/i', $cat, $m)) {
            return (int) $m[1] * 10 + (isset($m[2]) && $m[2] !== '' ? ord(strtoupper($m[2])) - ord('A') : 0);
        }

        // "Division 1.1", "Division 1.2", etc. (Explosives)
        if (preg_match('/Division\s+(\d+)\.(\d+)/i', $cat, $m)) {
            return (int) $m[1] * 10 + (int) $m[2];
        }

        // "Type A", "Type B", etc. (Self-Reactive)
        if (preg_match('/Type\s+([A-G])/i', $cat, $m)) {
            return ord(strtoupper($m[1])) - ord('A') + 1; // A=1, B=2, etc.
        }

        // Special categories
        if (stripos($cat, 'Lactation') !== false) {
            return 100;
        }
        if (stripos($cat, 'Compressed') !== false) {
            return 10;
        }
        if (stripos($cat, 'Liquefied') !== false) {
            return 20;
        }
        if (stripos($cat, 'Refrigerated') !== false) {
            return 30;
        }
        if (stripos($cat, 'Dissolved') !== false) {
            return 40;
        }

        return 500; // Unknown categories sort last
    }

    /**
     * Group hazard classes by GHS hazard type (physical, health, environmental).
     *
     * @param  array $hazardClasses  Consolidated hazard class list
     * @return array  ['physical' => [...], 'health' => [...], 'environmental' => [...]]
     */
    public static function groupByHazardType(array $hazardClasses): array
    {
        $groups = ['physical' => [], 'health' => [], 'environmental' => []];
        $groupNames = [1 => 'physical', 2 => 'health', 3 => 'environmental'];

        foreach ($hazardClasses as $hc) {
            $className = $hc['class'] ?? '';
            $group = self::HAZARD_GROUP_ORDER[$className] ?? 2; // default to health
            $groupKey = $groupNames[$group] ?? 'health';
            $groups[$groupKey][] = $hc;
        }

        return $groups;
    }

    /**
     * A cut-off for the trace. A class that is only ever calculated from the
     * whole formula has no limit for one ingredient (INF), and json_encode()
     * refuses INF — the whole trace would fail to store. 'calculated from the
     * whole formula' says the same thing and survives the round trip.
     */
    private static function traceCutoff(float $cutoff)
    {
        return is_finite($cutoff) ? $cutoff : 'calculated from the whole formula';
    }

    private function traceStep(string $type, string $description, array $data): void
    {
        $this->trace[] = [
            'step'        => $type,
            'description' => $description,
            'data'        => $data,
        ];
    }
}
