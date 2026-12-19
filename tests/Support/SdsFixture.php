<?php

declare(strict_types=1);

namespace SDS\Tests\Support;

use SDS\Services\SDSDocumentStrings;
use SDS\Services\TranslationService;

/**
 * SdsFixture — SDS data for PDF layout tests (2026-12-15): the fixtures of
 * the TCPDF 6 / 7 comparison harness that rendered the reference PDFs.
 *
 *  - base():      the tests/smoke_pdf.php fixture (a two-pictogram Warning
 *                 sheet, 5 pages), with a fixed generated_at;
 *  - localise():  sheet language, its labels and document strings, and the
 *                 language-specific texts (accents, umlauts, symbols);
 *  - danger():    signal word Danger, six pictograms, three more H-statements
 *                 (Section 2 runs to the foot of page 1: "Hand Protection:"
 *                 with its value continued on page 2);
 *  - stress():    32 components, 18 exposure limits, 10 toxicology rows,
 *                 12 SARA rows and long paragraphs: tables across pages.
 */
final class SdsFixture
{
    /** Language-specific content: [section, key, value]. */
    private const LOCAL_TEXT = [
        'es' => [
            [4, 'inhalation', 'Trasladar a la víctima al aire libre y mantenerla en reposo en una posición cómoda para respirar. Si la respiración es difícil, administrar oxígeno; consultar a un médico. Ñandú, pingüino, acción, también.'],
            [7, 'storage', 'Almacenar en un lugar fresco y seco, a ≤ 30 °C, protegido de la luz solar directa. Mantener el recipiente herméticamente cerrado. ¿Dudas? ¡Consulte la ficha!'],
            [3, 'components', [
                ['cas_number' => '57472-68-1', 'chemical_name' => 'Diacrilato de dipropilenglicol (DPGDA) — éster acrílico', 'concentration_pct' => 39.0, 'concentration_range' => '35 - 40%'],
                ['cas_number' => '15206-55-0', 'chemical_name' => 'Triacrilato de trimetilolpropano (TMPTA)', 'concentration_pct' => 28.5, 'concentration_range' => '25 - 30%'],
                ['cas_number' => '75980-60-8', 'chemical_name' => 'Óxido de difenil(2,4,6-trimetilbenzoil)fosfina (TPO)', 'concentration_pct' => 4.8, 'concentration_range' => '4 - 5%'],
            ]],
        ],
        'fr' => [
            [4, 'inhalation', 'Transporter la personne à l’extérieur et la maintenir au repos dans une position où elle peut confortablement respirer. Éviter tout contact avec les yeux ; ôter les vêtements contaminés. « Cœur », œuvre, Noël, façade, déjà.'],
            [7, 'storage', 'Stocker dans un endroit frais et sec (≤ 30 °C), à l’abri de la lumière directe du soleil. Garder le récipient fermé de manière étanche.'],
            [3, 'components', [
                ['cas_number' => '57472-68-1', 'chemical_name' => 'Diacrylate de dipropylèneglycol (DPGDA)', 'concentration_pct' => 39.0, 'concentration_range' => '35 - 40%'],
                ['cas_number' => '15206-55-0', 'chemical_name' => 'Triacrylate de triméthylolpropane (TMPTA)', 'concentration_pct' => 28.5, 'concentration_range' => '25 - 30%'],
                ['cas_number' => '75980-60-8', 'chemical_name' => 'Oxyde de diphényl(2,4,6-triméthylbenzoyl)phosphine (TPO)', 'concentration_pct' => 4.8, 'concentration_range' => '4 - 5%'],
            ]],
        ],
        'de' => [
            [4, 'inhalation', 'Die betroffene Person an die frische Luft bringen und in einer Position ruhigstellen, die das Atmen erleichtert. Bei Beschwerden ärztlichen Rat einholen. Größere Mengen: Atemschutz tragen (§ 7 GefStoffV). Grenzwert 5 µg/m³, ± 10 %.'],
            [7, 'storage', 'Kühl und trocken lagern (≤ 30 °C), vor direkter Sonneneinstrahlung schützen. Behälter dicht verschlossen halten. Straße, Maßnahme, Übergröße, Öffnung.'],
            [3, 'components', [
                ['cas_number' => '57472-68-1', 'chemical_name' => 'Dipropylenglykoldiacrylat (DPGDA)', 'concentration_pct' => 39.0, 'concentration_range' => '35 - 40%'],
                ['cas_number' => '15206-55-0', 'chemical_name' => 'Trimethylolpropantriacrylat (TMPTA)', 'concentration_pct' => 28.5, 'concentration_range' => '25 - 30%'],
                ['cas_number' => '75980-60-8', 'chemical_name' => 'Diphenyl(2,4,6-trimethylbenzoyl)phosphinoxid (TPO)', 'concentration_pct' => 4.8, 'concentration_range' => '4 - 5%'],
            ]],
        ],
    ];

    public static function base(): array
    {
        return [
            'meta' => [
                'finished_good_id' => 1,
                'product_code'     => 'TEST-001',
                'description'      => 'Smoke Test Ink',
                'family'           => 'UV Offset',
                'language'         => 'en',
                'generated_at'     => '2026-12-14T12:00:00Z',
                'company_logo_path' => '',
                'labels'           => ['uv_acrylate_note' => 'UV Acrylate Information'], // audit #35: deterministic label for [7c]
            ],
            'sections' => [
                1 => [
                    'title' => 'Identification',
                    'product_identifier'   => 'TEST-001 — Smoke Test Ink',
                    'product_family'       => 'UV Offset',
                    'recommended_use'      => 'Printing ink for commercial applications.',
                    'restrictions'         => 'For professional use only.',
                    'manufacturer_name'    => 'Test Co',
                    'manufacturer_address' => '123 Test Blvd, Testville, OH 44000',
                    'manufacturer_phone'   => '(555) 000-0000',
                    'emergency_phone'      => 'CHEMTREC: (800) 424-9300',
                    'manufacturer_email'   => 'info@test.com',
                    'manufacturer_website' => 'https://test.com',
                ],
                2 => [
                    'title'       => 'Hazard(s) Identification',
                    'signal_word' => 'Warning',
                    'is_classified' => true,
                    'signal_word_en' => 'Warning',
                    'pictograms'  => ['GHS07', 'GHS09'],
                    // h_codes as HazardEngine::classify() stamps them on each class
                    // entry (batch E #40: an H-statement no class line carries prints
                    // in its own Section 2 list, so the fixture mirrors real output).
                    'hazard_classes' => [
                        ['class' => 'Skin Irritation', 'category' => 'Category 2', 'h_codes' => ['H315']],
                        ['class' => 'Eye Irritation', 'category' => 'Category 2A', 'h_codes' => ['H319']],
                        ['class' => 'Aquatic Toxicity', 'category' => 'Chronic Category 2', 'h_codes' => ['H411']],
                    ],
                    'h_statements' => [
                        ['code' => 'H315', 'text' => 'Causes skin irritation'],
                        ['code' => 'H319', 'text' => 'Causes serious eye irritation'],
                        ['code' => 'H411', 'text' => 'Toxic to aquatic life with long lasting effects'],
                    ],
                    'p_statements' => [
                        ['code' => 'P264', 'text' => 'Wash hands thoroughly after handling'],
                        ['code' => 'P280', 'text' => 'Wear protective gloves/protective clothing/eye protection/face protection'],
                        ['code' => 'P302+P352', 'text' => 'IF ON SKIN: Wash with plenty of water'],
                        ['code' => 'P305+P351+P338', 'text' => 'IF IN EYES: Rinse cautiously with water for several minutes. Remove contact lenses, if present and easy to do. Continue rinsing'],
                        ['code' => 'P337+P313', 'text' => 'If eye irritation persists: Get medical advice/attention'],
                        ['code' => 'P273', 'text' => 'Avoid release to the environment'],
                        ['code' => 'P501', 'text' => 'Dispose of contents/container in accordance with local regulations'],
                    ],
                    'ppe_recommendations' => [
                        'respiratory'     => null,
                        'hand_protection' => 'Chemical-resistant gloves (nitrile or neoprene recommended). Verify breakthrough time with glove manufacturer.',
                        'eye_protection'  => 'Chemical splash goggles or safety glasses with side shields. Face shield if splash hazard exists.',
                        'skin_protection' => 'Wear protective clothing to prevent skin contact. Impervious apron recommended. Launder contaminated clothing before reuse.',
                    ],
                    'other_hazards' => 'None known.',
                ],
                3 => [
                    'title' => 'Composition / Information on Ingredients',
                    'substance_or_mixture' => 'Mixture',
                    'components' => [
                        ['cas_number' => '57472-68-1', 'chemical_name' => 'Dipropylene Glycol Diacrylate (DPGDA)', 'concentration_pct' => 39.0, 'concentration_range' => '35 - 40%'],
                        ['cas_number' => '15206-55-0', 'chemical_name' => 'Trimethylolpropane Triacrylate (TMPTA)', 'concentration_pct' => 28.5, 'concentration_range' => '25 - 30%'],
                        ['cas_number' => '75980-60-8', 'chemical_name' => 'Diphenyl(2,4,6-trimethylbenzoyl)phosphine oxide (TPO)', 'concentration_pct' => 4.8, 'concentration_range' => '4 - 5%'],
                    ],
                    'trade_secret_note' => null,
                ],
                4 => [
                    'title' => 'First-Aid Measures',
                    'inhalation' => 'Move to fresh air.',
                    'skin'       => 'Wash with soap and water.',
                    'eyes'       => 'Flush with water for 15 minutes.',
                    'ingestion'  => 'Do not induce vomiting. Seek medical attention.',
                    'symptoms'   => 'Acute: Causes skin irritation. Causes serious eye irritation.',
                    'notes'      => 'Show this SDS to medical personnel.',
                    'uv_acrylate_note' => 'UV/EB curable product containing acrylate monomers/oligomers (TMPTA). Wash skin immediately with soap and water.', // audit #35
                ],
                5 => [
                    'title'            => 'Fire-Fighting Measures',
                    'suitable_media'   => 'Water spray, dry chemical, CO2, foam.',
                    'unsuitable_media' => 'Do not use direct water stream.',
                    'specific_hazards' => 'Combustion may produce CO and CO2.',
                    'firefighter_advice' => 'Wear SCBA and full protective gear.',
                    'uv_acrylate_note'   => 'UV-curable formulations may generate acrid smoke in a fire.', // audit #35
                ],
                6 => [
                    'title' => 'Accidental Release Measures',
                    'personal_precautions' => 'Use appropriate PPE.',
                    'environmental'        => 'Prevent entry into drains.',
                    'containment'          => 'Contain spill with inert absorbent.',
                    'uv_acrylate_note'     => 'Uncured acrylate monomers must not enter waterways.', // audit #35
                ],
                7 => [
                    'title'    => 'Handling and Storage',
                    'handling' => 'Use in well-ventilated areas.',
                    'storage'  => 'Store in a cool, dry place.',
                    'uv_acrylate_note' => 'Store away from UV light sources and direct sunlight.', // audit #35
                ],
                8 => [
                    'title'           => 'Exposure Controls / Personal Protection',
                    'exposure_limits' => [
                        ['cas_number' => '57472-68-1', 'chemical_name' => 'DPGDA', 'limit_type' => 'TWA', 'value' => '10', 'units' => 'mg/m3', 'concentration_pct' => 39.0, 'concentration_range' => '30 - 60%'],
                    ],
                    'skin_notation_note' => 'Components with a skin notation (absorption through the skin can contribute significantly to overall exposure; avoid skin contact): DPGDA.', // batch F A4(b)
                    'engineering'      => 'Use local exhaust ventilation.',
                    'respiratory'      => 'NIOSH-approved respirator if needed.',
                    'hand_protection'  => 'Chemical-resistant gloves (nitrile or neoprene).',
                    'eye_protection'   => 'Safety glasses with side shields.',
                    'skin_protection'  => 'Wear protective clothing.',
                ],
                9 => [
                    'title'           => 'Physical and Chemical Properties',
                    'appearance'      => 'Yellow viscous liquid',
                    'odor'            => 'Mild acrylic',
                    'ph'              => 'Not applicable',
                    'boiling_point'   => 'Not determined',
                    'flash_point'     => '> 200°F (93°C)',
                    'specific_gravity' => '1.08',
                    'voc_lb_per_gal'  => '0.45',
                    'voc_wt_pct'      => '5.2',
                    'solids_wt_pct'   => '40.1',
                ],
                10 => [
                    'title'            => 'Stability and Reactivity',
                    'reactivity'       => 'No dangerous reaction known.',
                    'stability'        => 'Stable under recommended conditions.',
                    'conditions_avoid' => 'Heat, sparks, open flames.',
                    'incompatible'     => 'Strong oxidizers, strong acids.',
                    'decomposition'    => 'CO, CO2, toxic gases on thermal decomposition.',
                ],
                11 => [
                    'title'           => 'Toxicological Information',
                    'routes_of_exposure' => 'Skin Contact, Eye Contact.', // Q8
                    'symptoms'        => 'Acute: Causes skin irritation.',  // Q8
                    'acute_toxicity'  => "Acute toxicity (oral): Not classified based on available data.\nAcute toxicity (dermal): Not classified based on available data.\nAcute toxicity (inhalation): Not classified based on available data.",
                    'chronic_effects' => 'Prolonged exposure may cause skin drying.',
                    'carcinogenicity' => 'No listed carcinogens.',
                    'uv_acrylate_note' => 'Contains acrylate monomers that are known skin sensitizers.', // audit #35
                    'hazard_classes'  => [
                        ['class' => 'Skin Irritation', 'category' => 'Category 2'],
                    ],
                    'component_toxicology' => [
                        [
                            'cas_number'        => '57472-68-1',
                            'chemical_name'     => 'DPGDA',
                            'concentration_range' => '35 - 40%',
                            'exposure_limits'   => [
                                ['limit_type' => 'TWA', 'value' => '10', 'units' => 'mg/m3'],
                            ],
                            'carcinogen_listings' => [],
                        ],
                    ],
                    'carcinogen_result' => ['has_carcinogens' => false],
                ],
                12 => [
                    'title'      => 'Ecological Information',
                    'ecotoxicity'     => 'Classified as hazardous to the aquatic environment by the GHS summation method applied to the component classifications and M-factors listed below (GHS Rev. 7, Chapter 4.1): H411: Toxic to aquatic life with long lasting effects. Avoid release to the environment. Prevent entry into waterways, sewers, and soil.',
                    'component_aquatic' => [
                        ['cas_number' => '15206-55-0', 'chemical_name' => 'Trimethylolpropane Triacrylate (TMPTA)', 'concentration_range' => '25 - 30%', 'acute' => 'Category 1 (M = 1)', 'chronic' => 'Category 2'],
                        ['cas_number' => '57472-68-1', 'chemical_name' => 'Dipropylene Glycol Diacrylate (DPGDA)',  'concentration_range' => '35 - 40%', 'acute' => '',                  'chronic' => 'Category 3'],
                    ],
                    'persistence'     => 'No data available.',
                    'bioaccumulation' => 'No data available.',
                    'mobility'        => 'No data available.',
                ],
                13 => [
                    'title'   => 'Disposal Considerations',
                    'methods' => 'Dispose per local regulations.',
                    'rcra_classification' => 'If discarded as sold, this product may be regulated as hazardous waste under US EPA RCRA (40 CFR 261): ignitable (D001) — flash point below 60 °C (140 °F). Listed-waste codes of components, for reference (they do not apply to this product as sold): contains Toluene (U220 applies only to the unused chemical itself or a formulation in which it is the sole active ingredient; F005 applies to spent solvent containing it). The waste generator is responsible for the final hazardous waste determination at the time of disposal; use, contamination or mixing may change the classification.',
                ],
                14 => [
                    'title'                => 'Transport Information',
                    'un_number'            => 'Not regulated',
                    'proper_shipping_name' => 'Not regulated',
                    'hazard_class'         => 'Not regulated',
                    'packing_group'        => 'Not applicable',
                    'environmental_hazards' => 'Marine pollutant: No',
                    'note'                 => 'Verify with carrier.',
                ],
                15 => [
                    'title'       => 'Regulatory Information',
                    'osha_status' => 'Classified as hazardous under OSHA HazCom.',
                    'tsca_status' => 'All components listed on TSCA.',
                    'sara_313'    => [
                        'reportable' => [
                            [
                                'cas_number'          => '108-88-3',
                                'chemical_name'       => 'Toluene',
                                'concentration_range' => '1 - 5%',
                                'threshold_pct'       => 1.0,
                                'is_pbt'              => false,
                                'category_code'       => null,
                                'sara_name'           => 'Toluene',
                                'status'              => 'reportable',
                            ],
                            [
                                'cas_number'          => '7439-92-1',
                                'chemical_name'       => 'Lead',
                                'concentration_range' => '<0.1%',
                                'threshold_pct'       => 0.0,
                                'is_pbt'              => true,
                                'category_code'       => null,
                                'sara_name'           => 'Lead',
                                'status'              => 'reportable',
                            ],
                        ],
                    ],
                    'prop65' => [
                        'requires_warning' => true,
                        'warning_text'     => 'WARNING: This product can expose you to chemicals including Toluene, which is/are known to the State of California to cause birth defects or other reproductive harm. For more information go to www.P65Warnings.ca.gov.',
                        'listed_lines'     => ['Toluene (CAS 108-88-3) — developmental toxicity'],
                    ],
                    'hap' => [
                        'has_haps'      => true,
                        'hap_chemicals' => [['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'hap_name' => 'Toluene', 'concentration_range' => '1 - 5%']],
                        'total_hap_range' => '1 - 5%',
                    ],
                    'state_regs' => '',
                    'ghs_note'   => 'Sections 12-15 are included as required by 29 CFR 1910.1200(g)(2); content not enforced by OSHA.',
                ],
                16 => [
                    'title'        => 'Other Information',
                    'version'      => 'Draft (not yet published)',
                    'effective_date' => '',
                    'revision_note' => '',
                    'abbreviations' => 'CAS = Chemical Abstracts Service; GHS = Globally Harmonized System.',
                ],
            ],
            'hazard_result' => [
                'signal_word' => 'Warning',
                'trace'       => [],
            ],
            'voc_result' => [],
            'sara_result' => ['reportable' => []],
            'prop65_result' => ['requires_warning' => false],
            'carcinogen_result' => ['has_carcinogens' => false],
            'warnings' => [],
            'legal_disclaimer' => 'This SDS is provided for informational purposes only.',
        ];
    }

    /** $d in sheet language $lang, as SDSGenerator would label it. */
    public static function localise(array $d, string $lang): array
    {
        $d['meta']['language'] = $lang;
        $d['meta']['labels'] = (new TranslationService($lang))->all()['labels'];
        $d['meta']['document'] = SDSDocumentStrings::forLanguage([], $lang);
        foreach (self::LOCAL_TEXT[$lang] ?? [] as [$s, $k, $v]) {
            $d['sections'][$s][$k] = $v;
        }
        return $d;
    }

    /**
     * $d with its Section 2 GHS data in sheet language $lang as SDSGenerator
     * gives it (GHSStatements::translateHazardResult(): every coded H- and
     * P-statement takes its text in $lang, the signal word is translated and
     * the English one kept as signal_word_en, hazard classes get their
     * translated names); the hazard result's signal word follows.
     */
    public static function ghsInLanguage(array $d, string $lang): array
    {
        $s2 = $d['sections'][2];
        $hr = \SDS\Services\GHSStatements::translateHazardResult([
            'signal_word'    => $s2['signal_word'] ?? null,
            'pictograms'     => $s2['pictograms'] ?? [],
            'hazard_classes' => $s2['hazard_classes'] ?? [],
            'h_statements'   => $s2['h_statements'] ?? [],
            'p_statements'   => $s2['p_statements'] ?? [],
        ], $lang);
        foreach (['signal_word', 'hazard_classes', 'h_statements', 'p_statements'] as $k) {
            $s2[$k] = $hr[$k];
        }
        $s2['signal_word_en'] = $hr['signal_word_en'] ?? $s2['signal_word'];
        $d['sections'][2] = $s2;
        $d['hazard_result']['signal_word'] = $hr['signal_word'];
        $d['hazard_result']['signal_word_en'] = $s2['signal_word_en'];
        return $d;
    }

    public static function danger(array $d): array
    {
        $d['meta']['product_code'] = 'DANGER-5';
        $d['sections'][2]['signal_word'] = 'Danger';
        $d['sections'][2]['signal_word_en'] = 'Danger';
        $d['sections'][2]['pictograms'] = ['GHS02', 'GHS05', 'GHS06', 'GHS07', 'GHS08', 'GHS09'];
        $d['sections'][2]['h_statements'][] = ['code' => 'H225', 'text' => 'Highly flammable liquid and vapor'];
        $d['sections'][2]['h_statements'][] = ['code' => 'H318', 'text' => 'Causes serious eye damage'];
        $d['sections'][2]['h_statements'][] = ['code' => 'H350', 'text' => 'May cause cancer'];
        $d['hazard_result']['signal_word'] = 'Danger';
        return $d;
    }

    public static function stress(array $d): array
    {
        $comps = [];
        $limits = [];
        $tox = [];
        for ($i = 1; $i <= 32; $i++) {
            $long = $i % 5 === 0
                ? "Distillates (petroleum), hydrotreated heavy naphthenic, solvent dewaxed, with extra words to force wrapping onto a third line, component {$i}"
                : "Component number {$i} acrylate oligomer";
            $ts = $i % 7 === 0;
            $comps[] = ['cas_number' => $ts ? '' : sprintf('%d-%02d-%d', 10000 + $i * 37, $i % 100, $i % 10), 'chemical_name' => $ts ? 'TRADE SECRET' : $long,
                        'concentration_pct' => 40 - $i, 'concentration_range' => $i < 10 ? '10 - 20%' : '1 - 5%', 'is_trade_secret' => $ts,
                        'trade_secret_description' => $ts ? 'Proprietary resin' : null, 'h_codes' => ['H315', 'H317', 'H319']];
            if ($i <= 18) {
                $limits[] = ['cas_number' => sprintf('%d-%02d-%d', 10000 + $i * 37, $i % 100, $i % 10), 'chemical_name' => $long,
                             'limit_type' => ['OSHA PEL-TWA', 'ACGIH TLV-TWA', 'NIOSH REL-TWA', 'ACGIH TLV-STEL'][$i % 4], 'value' => (string) ($i * 5),
                             'units' => $i % 2 ? 'mg/m3' : 'ppm', 'concentration_pct' => 20.0, 'concentration_range' => '10 - 20%', 'notes' => $i % 3 ? '' : 'as respirable fraction'];
            }
            if ($i <= 10) {
                $tox[] = ['cas_number' => sprintf('%d-%02d-%d', 10000 + $i * 37, $i % 100, $i % 10), 'chemical_name' => $long, 'concentration_range' => '10 - 20%',
                          'exposure_limits' => [['limit_type' => 'TWA', 'value' => '10', 'units' => 'mg/m3'], ['limit_type' => 'STEL', 'value' => '20', 'units' => 'mg/m3']],
                          'carcinogen_listings' => $i % 4 === 0 ? [['agency' => 'IARC', 'classification' => 'Group 2B']] : []];
            }
        }
        $d['meta']['product_code'] = 'STRESS-9';
        $d['sections'][3]['components'] = $comps;
        $d['sections'][3]['trade_secret_note'] = 'The specific chemical identity and/or exact percentage of composition has been withheld as a trade secret.';
        $d['sections'][8]['exposure_limits'] = $limits;
        $d['sections'][11]['component_toxicology'] = $tox;
        $d['sections'][11]['carcinogen_intro'] = 'The following component(s), present at or above 0.1%, are listed as carcinogens:';
        $d['sections'][11]['carcinogen_rows'] = [
            ['chemical_name' => 'Ethylbenzene', 'cas_number' => '100-41-4', 'concentration_range' => '1 - 5%', 'iarc' => 'Group 2B', 'ntp' => '', 'osha' => '', 'inhalable_dust_only' => false],
            ['chemical_name' => 'Carbon black', 'cas_number' => '1333-86-4', 'concentration_range' => '10 - 20%', 'iarc' => 'Group 2B', 'ntp' => 'Reasonably anticipated', 'osha' => '', 'inhalable_dust_only' => true],
            ['chemical_name' => 'Titanium dioxide', 'cas_number' => '13463-67-7', 'concentration_range' => '20 - 30%', 'iarc' => 'Group 2B', 'ntp' => '', 'osha' => '', 'inhalable_dust_only' => true],
        ];
        $d['sections'][11]['carcinogen_dust_note'] = 'Listed only in respect of inhalable dust; not applicable to the liquid product as supplied.';
        $sara = [];
        for ($i = 1; $i <= 12; $i++) {
            $sara[] = ['cas_number' => sprintf('%d-%02d-%d', 200 + $i, $i, $i % 10), 'chemical_name' => "SARA chemical {$i} with a fairly long chemical name", 'concentration_range' => '1 - 5%',
                       'threshold_pct' => $i % 3 ? 1.0 : 0.1, 'is_pbt' => $i === 4, 'category_code' => $i === 6 ? 'N982' : null, 'sara_name' => "SARA chemical {$i}", 'status' => 'reportable'];
        }
        $d['sections'][15]['sara_313']['reportable'] = $sara;
        foreach ([4 => 'notes', 7 => 'handling', 13 => 'methods'] as $s => $k) {
            $d['sections'][$s][$k] = str_repeat('This is a long paragraph of handling and safety advice that wraps over several lines to exercise MultiCell line breaking and page breaks in the middle of a block. ', 6);
        }
        return $d;
    }
}
