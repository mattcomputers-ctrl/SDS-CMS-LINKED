<?php
/**
 * English (EN) translations for SDS sections.
 */
return [
    'section1' => [
        'title'           => 'Identification',
        'recommended_use' => 'Printing ink for commercial and industrial applications.',
        'restrictions'    => 'For professional/industrial use only. Not for household consumer use.',
        'recommended_use_resale' => 'Raw material for industrial formulation.',
        'restrictions_resale'    => 'For professional/industrial use only. Not for household consumer use.',
    ],
    'section2' => [
        'title'          => 'Hazard(s) Identification',
        'other_hazards'  => 'None known.',
        'other_hazards_uv' => 'Uncured product may polymerize when exposed to UV light, elevated temperatures or contaminants.', // A9: UV/LED families
        'not_classified' => 'Not classified as a hazardous substance or mixture under GHS.',
        // A12(c) combustible dust (raw_materials.combustible_dust = yes; Powder/Solid product)
        'combustible_dust_class'     => 'Combustible Dust',
        'combustible_dust_statement' => 'May form combustible dust concentrations in air.',
    ],
    // A12(b) / T4a: STOT target organs and route (cas_master.stot_*), filled
    // into H370-H373 (Section 2, Sections 4/11 symptoms) and the Section 11
    // STOT RE line by StotTargetOrgans. GHS statement text with the organs in
    // brackets after the organ word and the route last; statements carry no
    // trailing period (Section 2 prints them bare).
    'stot' => [
        'h370'               => 'Causes damage to organs (:organs)',
        'h370_route'         => 'Causes damage to organs (:organs) :route',
        'h371'               => 'May cause damage to organs (:organs)',
        'h371_route'         => 'May cause damage to organs (:organs) :route',
        'h372'               => 'Causes damage to organs (:organs) through prolonged or repeated exposure',
        'h372_route'         => 'Causes damage to organs (:organs) through prolonged or repeated exposure :route',
        'h373'               => 'May cause damage to organs (:organs) through prolonged or repeated exposure',
        'h373_route'         => 'May cause damage to organs (:organs) through prolonged or repeated exposure :route',
        'chronic_re_1'       => 'Specific target organ toxicity, repeated exposure (Category 1): causes damage to organs (:organs) through prolonged or repeated exposure (H372).',
        'chronic_re_1_route' => 'Specific target organ toxicity, repeated exposure (Category 1): causes damage to organs (:organs) through prolonged or repeated exposure :route (H372).',
        'chronic_re_2'       => 'Specific target organ toxicity, repeated exposure (Category 2): may cause damage to organs (:organs) through prolonged or repeated exposure (H373).',
        'chronic_re_2_route' => 'Specific target organ toxicity, repeated exposure (Category 2): may cause damage to organs (:organs) through prolonged or repeated exposure :route (H373).',
        'route' => [
            'inhalation' => 'by inhalation',
            'oral'       => 'by ingestion',
            'dermal'     => 'by skin contact',
        ],
        'organ' => [
            'respiratory_tract'      => 'respiratory tract',
            'lungs'                  => 'lungs',
            'liver'                  => 'liver',
            'kidneys'                => 'kidneys',
            'central_nervous_system' => 'central nervous system',
            'nervous_system'         => 'nervous system',
            'blood'                  => 'blood',
            'heart'                  => 'heart',
            'eyes'                   => 'eyes',
            'skin'                   => 'skin',
            'gastrointestinal_tract' => 'gastrointestinal tract',
            'bone_marrow'            => 'bone marrow',
            'thyroid'                => 'thyroid',
            'reproductive_organs'    => 'reproductive organs',
            'hearing_organs'         => 'hearing organs',
        ],
    ],
    'section3' => [
        'title'            => 'Composition / Information on Ingredients',
        'trade_secret_note' => 'Specific chemical identity and/or exact percentage of composition has been withheld as a trade secret in accordance with 29 CFR 1910.1200(i).',
        // #37 Section 3 lists nothing while Section 2 is classified
        'classified_no_ingredients_note' => 'No ingredient is listed: no single ingredient meets the disclosure thresholds. The classification in Section 2 is based on the mixture as a whole (additivity or calculation methods, or the physical properties of the product) or on the manufacturer\'s assessment of the product.',
    ],
    'section4' => [
        'title'      => 'First-Aid Measures',
        'inhalation' => 'Move to fresh air. If breathing difficulty persists, seek medical attention.',
        'skin'       => 'Remove contaminated clothing. Wash skin thoroughly with soap and water. If irritation persists, seek medical attention.',
        'eyes'       => 'Flush eyes with large amounts of water for at least 15 minutes, lifting upper and lower lids. Seek medical attention if irritation persists.',
        'ingestion'  => 'Do not induce vomiting. Rinse mouth with water. Seek medical attention if symptoms develop.',
        'notes'      => 'Treat symptomatically. Show this SDS to medical personnel.',
        // Smart-logic fragments. "Severe" fragments (fatal/toxic, corrosive, serious eye
        // damage, aspiration, skin_toxic) REPLACE the base paragraph; the same route's
        // toxicity sentence (poison_center_immediate / *_harmful) is still APPENDED after a
        // corrosive or aspiration paragraph (#31); all other fragments are APPENDED.
        'inhalation_fatal'     => 'IMMEDIATELY remove person to fresh air. If not breathing, give artificial respiration. Call a poison center or physician immediately.',
        'inhalation_toxic'     => 'Remove to fresh air immediately. If breathing is difficult, give oxygen. Seek immediate medical attention.',
        'skin_corrosive'       => 'Immediately flush skin with copious amounts of water for at least 20 minutes. Remove all contaminated clothing and shoes. Seek immediate medical attention. Wash contaminated clothing before reuse.',
        'skin_sensitizer'      => 'May cause an allergic skin reaction. If skin irritation or a rash occurs, get medical advice/attention. Avoid further exposure.',
        'eyes_corrosive'       => 'Immediately flush eyes with copious amounts of water for at least 30 minutes, lifting upper and lower lids. Seek immediate medical attention. Do not allow victim to rub eyes.',
        'eyes_serious_damage'  => 'Immediately flush eyes with copious amounts of water for at least 20 minutes, lifting upper and lower lids. Seek immediate medical attention.',
        'ingestion_aspiration' => 'Do NOT induce vomiting — aspiration hazard. If vomiting occurs naturally, keep head below hips to prevent aspiration. Seek immediate medical attention.',
        'ingestion_toxic'      => 'Rinse mouth with water. Do not induce vomiting unless directed by medical personnel. Call a poison center or physician immediately.',
        'inhalation_harmful'         => 'Harmful if inhaled. Call a poison center or physician if you feel unwell.',
        'inhalation_resp_sensitizer' => 'May cause allergy or asthma symptoms or breathing difficulties if inhaled. If experiencing respiratory symptoms, call a poison center or physician.',
        'inhalation_irritant'        => 'May cause respiratory irritation. Keep the person at rest in a position comfortable for breathing.',
        'inhalation_narcotic'        => 'Vapors may cause drowsiness or dizziness. Keep the person under observation; if symptoms persist, call a poison center or physician.',
        'skin_toxic'                 => 'Take off immediately all contaminated clothing. Gently wash with plenty of soap and water. Get emergency medical help immediately. Wash contaminated clothing before reuse.',
        'skin_harmful'               => 'Harmful in contact with skin. Call a poison center or physician if you feel unwell.',
        'skin_irritant'              => 'Wash contaminated clothing before reuse.',
        'eyes_contact_lenses'        => 'Remove contact lenses, if present and easy to do, and continue rinsing.',
        'ingestion_harmful'          => 'Harmful if swallowed. Call a poison center or physician if you feel unwell.',
        // 4(b) symptoms line (built from the H3xx statements present)
        'symptoms_none'              => 'No significant symptoms or effects are known or expected under normal conditions of use.',
        'symptoms_acute_prefix'      => 'Acute:',
        'symptoms_delayed_prefix'    => 'Delayed:',
        // 4(c) notes-to-physician fragments (audit #9): printed BEFORE section4.notes
        'notes_aspiration'           => 'Do not induce vomiting; risk of aspiration into the lungs.',
        'notes_corrosive'            => 'Do not attempt to neutralize; treat corrosive burns as thermal burns.',
        'notes_inhalation_delayed'   => 'Keep under medical observation for at least 48 hours; delayed pulmonary edema possible.',
        'poison_center_immediate'    => 'Immediately call a poison center or physician.',
        'notes_eye_damage'           => 'Serious eye damage: continue rinsing the eyes on the way to medical care and have the patient examined by an ophthalmologist without delay.',
        // A3 (2026-10-12): P308+P313 (H340-H373) / P308+P311 (H370/H371), printed in 4(c) before section4.notes
        'exposed_medical_advice' => 'If exposed or concerned: Get medical advice/attention.',
        'exposed_poison_center'  => 'If exposed or concerned: Call a POISON CENTER/doctor.',
        'call_poison_center'     => 'Call a POISON CENTER/doctor.',
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack); :names = detected acrylate names (#65 fragments)
        'uv_skin'       => 'UV/EB-curable product: remove uncured product from the skin immediately with soap and water. Do not use solvents or thinners to clean the skin.',
        'uv_skin_names' => 'UV/EB-curable product containing acrylate monomers/oligomers (:names): remove uncured product from the skin immediately with soap and water. Do not use solvents or thinners to clean the skin.',
    ],
    'section5' => [
        'title'            => 'Fire-Fighting Measures',
        'suitable_media'   => 'Water spray, dry chemical, carbon dioxide (CO2), foam.',
        'unsuitable_media' => 'Do not use direct water stream as it may spread fire.',
        'specific_hazards' => 'Combustion may produce carbon monoxide, carbon dioxide, and other toxic gases.',
        'firefighter_advice' => 'Wear self-contained breathing apparatus (SCBA) and full protective gear. Cool containers exposed to fire with water spray.',
        // Smart-logic fragments
        'unsuitable_water_reactive' => 'Water, water spray, foam, and any water-based extinguishing agent — the product reacts with water and releases flammable gases.',
        'suitable_oxidizer'         => 'Water spray (flood quantities), foam. Do not use dry chemical on large fires involving oxidizers.',
        'specific_hazards_oxidizer' => 'Oxidizer — may cause or intensify fire.',
        'specific_hazards_organic_peroxide' => 'May catch fire or explode upon heating.',
        // A1 (2026-10-12): combustion sentence with element-derived products; :products = section10.decomp_* items joined ", "
        'combustion_products' => 'Combustion may produce carbon monoxide, carbon dioxide, :products, and other toxic gases.',
        'firefighter_advice_explosive' => 'Evacuate area. Fight fire from a protected location. Wear self-contained breathing apparatus (SCBA) and full protective gear.',
        // Audit #11: Flammable Liquids category (H224/H225/H226) and water-reactive (H260/H261) fragments
        'suitable_flammable'   => 'Alcohol-resistant foam, dry chemical, carbon dioxide (CO2), or water spray (fog).',
        'unsuitable_flammable' => 'Do not use a solid water stream; it may scatter the burning liquid and spread the fire.',
        'suitable_water_reactive' => 'Dry chemical, dry sand, dry lime, soda ash, or carbon dioxide (CO2). Do NOT use water or foam.',
        'specific_hazards_flammable_cat1' => 'Extremely flammable liquid and vapor (Flammable Liquids, Category 1). Vapors form explosive mixtures with air at or below room temperature, are heavier than air, and may travel a considerable distance to an ignition source and flash back. Containers may rupture or explode when heated.',
        'specific_hazards_flammable_cat2' => 'Highly flammable liquid and vapor (Flammable Liquids, Category 2). Vapors form explosive mixtures with air at room temperature, are heavier than air, and may travel a considerable distance to an ignition source and flash back. Containers may rupture or explode when heated.',
        'specific_hazards_flammable_cat3' => 'Flammable liquid and vapor (Flammable Liquids, Category 3). Vapors can form ignitable mixtures with air when the product is heated above its flash point or dispersed as a mist; vapors are heavier than air and may travel to an ignition source and flash back. Containers may rupture or explode when heated.',
        'specific_hazards_flammable_cat4' => 'Combustible liquid (Flammable Liquids, Category 4). Vapors can form ignitable mixtures with air when the product is heated above its flash point or dispersed as a mist. Containers may rupture or explode when heated.',
        'flash_point_line' => 'Flash point: :fp.',
        'specific_hazards_water_reactive'      => 'Reacts with water, moisture, and water-based extinguishing agents to release flammable gases.',
        'specific_hazards_water_reactive_h260' => 'Reacts with water, moisture, and water-based extinguishing agents to release flammable gases which may ignite spontaneously.',
        'firefighter_advice_flammable'      => 'Wear self-contained breathing apparatus (SCBA) and full protective gear. Eliminate all ignition sources and approach from upwind. Use water spray to cool fire-exposed containers and to disperse vapors; move containers from the fire area if this can be done without risk.',
        'firefighter_advice_water_reactive' => 'Wear self-contained breathing apparatus (SCBA) and full protective gear. Do not apply water or foam to the product or to its containers. Smother with a dry extinguishing agent; let small fires burn out if it is safe to do so.',
        'firefighter_no_water' => 'Do not apply water or foam to the product or its containers.', // #64: explosive + water-reactive
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack) (#65 fragments)
        'uv_specific_hazards' => 'When heated, uncured UV/EB-curable product may polymerize uncontrollably, releasing heat and possibly rupturing closed containers. Burning product may generate acrid smoke.',
        // A12(c) combustible dust (raw_materials.combustible_dust = yes; Powder/Solid product)
        'unsuitable_combustible_dust'       => 'Avoid high-pressure water jets and other media that could raise dust and form a dust cloud.',
        'specific_hazards_combustible_dust' => 'Fine dust dispersed in air in sufficient concentration can form an explosive mixture and, in the presence of an ignition source, is a potential dust explosion hazard.',
    ],
    'section6' => [
        'title'                => 'Accidental Release Measures',
        'personal_precautions' => 'Use appropriate PPE (see Section 8). Avoid contact with skin and eyes. Ensure adequate ventilation.',
        'environmental'        => 'Prevent entry into drains, sewers, and waterways.',
        // Smart-logic fragments
        'precautions_corrosive'    => 'Use appropriate PPE including chemical-resistant suit, gloves, and face shield (see Section 8). Avoid all contact with skin and eyes. Ensure adequate ventilation. Evacuate unprotected personnel.',
        'precautions_acute_toxic'  => 'Use appropriate PPE including self-contained breathing apparatus (SCBA) (see Section 8). Evacuate unprotected personnel from affected area.',
        'containment_liquid'       => 'Stop leak if safe to do so. Dam or contain spill. Absorb with inert absorbent material (sand, vermiculite, diatomaceous earth). Collect in suitable containers for disposal.',
        'containment_solid'        => 'Avoid generating dust. Sweep or vacuum up material. Collect in suitable containers for disposal.',
        // Audit item #12 fragments
        'precautions_flammable'           => 'Remove all sources of ignition. Use only non-sparking tools and explosion-proof equipment. Take precautionary measures against static discharge.',
        'precautions_corrosive_addon'     => 'Wear a chemical-resistant suit, gloves and face shield. Avoid all contact with skin and eyes.',
        'environmental_aquatic_acute'     => 'Very toxic to aquatic life.',
        'environmental_aquatic_acute_toxic' => 'Toxic to aquatic life.',
        'environmental_aquatic_chronic_very' => 'Very toxic to aquatic life with long lasting effects.',
        'environmental_aquatic_chronic'   => 'Toxic to aquatic life with long lasting effects.',
        'environmental_aquatic_harmful'   => 'Harmful to aquatic life.', // H402 only (#24)
        'environmental_aquatic_chronic_harmful'  => 'Harmful to aquatic life with long lasting effects.',
        'environmental_aquatic_chronic_may_harm' => 'May cause long lasting harmful effects to aquatic life.',
        'environmental_notify'            => 'Notify authorities if the product enters drains or waterways.',
        'containment_paste'               => 'Stop leak if safe to do so. Scrape up or shovel material and collect in suitable containers for disposal. Clean the affected area with an appropriate cleaning agent.',
        'precautions_ignition'            => 'Eliminate all ignition sources (no smoking, sparks, open flames or hot surfaces) in the immediate area.', // #64: H227/H250/H260/H261
        'containment_gas'                 => 'Stop the leak if this can be done without risk. Ventilate the area and allow the gas to disperse; keep unprotected personnel away and stay upwind.', // #64
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack) (#65 fragments)
        'uv_containment' => 'Keep collected uncured product in closed containers away from UV light and direct sunlight until disposal.',
    ],
    'section7' => [
        'title'    => 'Handling and Storage',
        // Smart-logic fragments
        'handling_self_reactive'   => 'Keep cool. Handle and open container with care. Keep only in original container and avoid contamination.',
        // Audit #13 — additive fragments (base paragraphs carry no fire wording)
        'handling_base'            => 'Use only in well-ventilated areas. Avoid contact with skin, eyes, and clothing. Wash hands thoroughly after handling. Do not eat, drink, or smoke when using this product. Wear the personal protective equipment specified in Section 8.',
        'handling_ignition'        => 'Keep away from heat, hot surfaces, sparks, open flames, and other ignition sources. No smoking.',
        'handling_flammable_static' => 'Keep container tightly closed. Ground and bond container and receiving equipment. Use explosion-proof electrical, ventilating, and lighting equipment. Use non-sparking tools. Take action to prevent static discharges.',
        'handling_aerosol'         => 'Pressurized container: do not pierce or burn, even after use.',
        'handling_oxidizer_combustibles' => 'Keep away from clothing and other combustible materials. Do not mix with flammable or combustible materials.',
        'handling_self_heating'    => 'Keep cool. Protect from sunlight. Maintain air gap between stacks or pallets. Do not allow material to accumulate in bulk.',
        'handling_pyrophoric_air'  => 'Do not allow contact with air. Handle under inert gas.',
        'handling_water_reactive_water' => 'Do not allow contact with water. Handle under inert gas.',
        'handling_moisture'        => 'Protect from moisture.',
        'handling_corrosive'       => 'Do not breathe mist, vapors, or spray. Do not get in eyes, on skin, or on clothing.',
        'handling_corrosive_metals' => 'Keep only in original container.',
        'handling_sensitizer'      => 'Avoid breathing vapors, mist, or spray. Contaminated work clothing must not be allowed out of the workplace.',
        'storage_base'             => 'Store in a cool, dry, well-ventilated area. Keep container tightly closed when not in use. Store in the original container.',
        'storage_ignition'         => 'Keep away from heat and ignition sources.',
        'storage_flammable_area'   => 'Store in an approved flammable-materials storage area. Ground and bond containers when transferring material.',
        'storage_aerosol'          => 'Protect from sunlight. Do not expose to temperatures exceeding 50 °C / 122 °F.',
        'storage_oxidizer_separate' => 'Store separately from combustible materials, reducing agents, and flammable substances.',
        'storage_self_reactive'    => 'Store at the recommended temperature. Keep away from heat and sunlight.',
        'storage_self_heating_cool' => 'Keep cool and protect from sunlight. Maintain air gap between stacks or pallets.',
        'storage_pyrophoric_air'   => 'Protect from air.',
        'storage_water_reactive_water' => 'Protect from water.',
        'storage_inert_moisture'   => 'Store under inert gas. Protect from moisture.',
        'storage_corrosive_metals' => 'Store in a corrosion-resistant container with a resistant inner liner.',
        'storage_locked'           => 'Store locked up.',
        'storage_incompatible'     => 'Store away from incompatible materials (see Section 10): :list.',
        // A11 family SDS profile (storage temperatures; water-based products)
        'storage_temp_range'       => 'Store between :min_c and :max_c °C (:min_f–:max_f °F).',
        'storage_temp_max'         => 'Store at temperatures not exceeding :max_c °C (:max_f °F).',
        'storage_temp_min'         => 'Store at temperatures not below :min_c °C (:min_f °F).',
        'storage_protect_freezing' => 'Protect from freezing.',
        // #64 fragments
        'handling_pyrophoric_water_reactive' => 'Do not allow contact with air or water. Handle under inert gas.',
        'handling_explosive'           => 'Do not subject to grinding, shock or friction. Keep only in the original packaging.',
        'handling_gas_pressure'        => 'Handle pressurized containers with care; do not drop or damage them. Close the valve after each use and when empty.',
        'handling_stot_re'             => 'Do not breathe dust, mist, vapors, or spray.',
        'handling_sensitizer_clothing' => 'Contaminated work clothing must not be allowed out of the workplace.',
        'storage_explosive'            => 'Store in accordance with the applicable explosives storage regulations, away from other materials.',
        'storage_gas_pressure'         => 'Protect from sunlight. Store in a well-ventilated place. Secure cylinders against falling.',
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack) (#65 fragments)
        'uv_handling' => 'Avoid prolonged or repeated skin contact with uncured product.',
        'uv_storage'  => 'Store away from UV light sources and direct sunlight to prevent premature polymerization.',
        // A12(c) combustible dust (raw_materials.combustible_dust = yes; Powder/Solid product)
        'handling_combustible_dust' => 'Prevent dust accumulation and avoid dispersing dust in the air. Clean up with methods that do not raise dust, such as vacuum equipment suitable for combustible dust. Do not use compressed air for cleaning. Ground and bond equipment to prevent static discharge.',
        'handling_combustible_dust_no_ground' => 'Prevent dust accumulation and avoid dispersing dust in the air. Clean up with methods that do not raise dust, such as vacuum equipment suitable for combustible dust. Do not use compressed air for cleaning.',
    ],
    'section8' => [
        'title'           => 'Exposure Controls / Personal Protection',
        'engineering'     => 'Use local exhaust ventilation or other engineering controls to maintain airborne concentrations below exposure limits.',
        // Engineering-control fragments appended after the sentence above (audit #14):
        // physical state Powder (#64), Flam. Liq. 1-3 (H224-H226), Skin Corr. 1 / Eye Dam. 1 (H314/H318).
        'engineering_dust'      => 'Minimize dust generation and accumulation. Use local exhaust ventilation at points of dust generation and transfer, with dust-collection equipment designed and maintained to prevent the release of dust. Enclose the process where practical.',
        'engineering_flammable' => 'Use explosion-proof ventilation and electrical equipment suitable for the hazardous (classified) location (NFPA 70; 29 CFR 1910.307). Ground and bond containers and receiving equipment during transfer to prevent static discharge (NFPA 77). Ventilation must keep vapor concentrations below the lower explosive limit (LEL).',
        'engineering_corrosive' => 'Eyewash stations and safety showers must be located in the immediate work area for emergency use (29 CFR 1910.151(c); ANSI/ISEA Z358.1).',
        'no_exposure_limits'    => 'No occupational exposure limits apply to the components of this product in the form supplied.', // #64
        // Batch F A4(c): base engineering sentence when the product has no exposure-limit rows (no reference to limits).
        'engineering_no_limits' => 'Use adequate general ventilation. Use local exhaust ventilation where mist, vapor or dust is generated, to keep airborne concentrations as low as practicable.',
        // Batch F A4(b): printed under the limits table; :names = components whose limit notes carry a Skin notation.
        'skin_notation'         => 'Components with a skin notation (absorption through the skin can contribute significantly to overall exposure; avoid skin contact): :names.',
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack)
        'uv_respiratory' => 'Use local exhaust ventilation when handling uncured product; if mist or vapor is generated, use a NIOSH-approved air-purifying respirator with organic vapor cartridges (29 CFR 1910.134).',
        'uv_hand_protection' => 'For uncured acrylate product, wear chemical-resistant gloves (nitrile, minimum 0.4 mm thickness recommended) and replace them regularly and at the first sign of glove failure.',
        'uv_eye_protection' => 'Wraparound safety glasses meeting ANSI/ISEA Z87.1 are the required minimum when handling uncured acrylate product under normal conditions of use. Chemical splash goggles, or a face shield worn over the safety glasses, are recommended when splashing is more likely.',
        'uv_skin_protection' => 'Avoid prolonged or repeated skin contact with uncured product.',
        // PPE sentences, selected per field by HazardEngine::derivePPE tier
        // (section8.ppe.<field>.<tier>). 'general' = classified product, no
        // H-code on this route; 'none' = no H-codes at all.
        'ppe' => [
            'respiratory' => [
                'scba'       => 'Where engineering controls cannot keep airborne concentrations below applicable exposure limits, use a NIOSH-approved supplied-air respirator or self-contained breathing apparatus (SCBA) under a respiratory protection program meeting 29 CFR 1910.134. Air-purifying cartridge respirators are not adequate for this material.',
                'sensitizer' => 'Use a NIOSH-approved air-purifying respirator with organic vapor/P100 combination cartridges under a respiratory protection program meeting 29 CFR 1910.134. Use a supplied-air respirator where concentrations are unknown or high, or where sensitization has occurred.',
                'cartridge'  => 'If exposure limits are exceeded or irritation is experienced, use a NIOSH-approved air-purifying respirator with organic vapor and/or particulate (P100) cartridges, selected and used in accordance with 29 CFR 1910.134.',
                'general'    => 'Not normally required under normal conditions of use with adequate ventilation. If exposure limits are exceeded, use a NIOSH-approved respirator selected in accordance with 29 CFR 1910.134.',
                'none'       => 'No special respiratory protection required under normal conditions of use with adequate ventilation.',
            ],
            'hand_protection' => [
                'impervious' => 'Impervious chemical-resistant gloves (butyl rubber or fluoroelastomer (Viton) recommended) meeting 29 CFR 1910.138. Double gloving is recommended. Verify breakthrough time with the glove manufacturer (ASTM F739) and replace gloves at the first sign of degradation.',
                'sensitizer' => 'Chemical-resistant gloves (nitrile recommended) meeting 29 CFR 1910.138. Change gloves frequently and at the first sign of glove failure to prevent sensitization. Verify breakthrough time with the glove manufacturer (ASTM F739).',
                'resistant'  => 'Chemical-resistant gloves (nitrile or neoprene recommended) meeting 29 CFR 1910.138. Verify breakthrough time with the glove manufacturer (ASTM F739).',
                'general'    => 'Chemical-resistant gloves (nitrile or neoprene) are recommended as good industrial hygiene practice to minimize skin contact.',
                'none'       => 'No special hand protection required under normal conditions of use. Gloves may be worn as good industrial hygiene practice.',
            ],
            'eye_protection' => [
                'goggles_faceshield' => 'Chemical splash goggles and a face shield meeting ANSI/ISEA Z87.1 (29 CFR 1910.133). Contact lenses should not be worn. An eyewash station must be immediately accessible.',
                'goggles'            => 'Chemical splash goggles or safety glasses with side shields meeting ANSI/ISEA Z87.1 (29 CFR 1910.133). Use a face shield where a splash hazard exists.',
                'glasses'            => 'Safety glasses with side shields meeting ANSI/ISEA Z87.1 (29 CFR 1910.133).',
                'general'            => 'Safety glasses with side shields meeting ANSI/ISEA Z87.1 are recommended as good industrial hygiene practice.',
                'none'               => 'No special eye protection required under normal conditions of use. Safety glasses may be worn as good industrial hygiene practice.',
            ],
            'skin_protection' => [
                'suit'     => 'Chemical-resistant protective suit or coveralls, chemical-resistant apron and impervious boots. An emergency safety shower and eyewash station must be immediately accessible. Remove contaminated clothing immediately and launder before reuse.',
                'clothing' => 'Wear protective clothing to prevent skin contact. Remove contaminated clothing and launder before reuse.',
                'general'  => 'Wear suitable work clothing to minimize skin contact. Launder contaminated clothing before reuse.',
                'none'     => 'No special protective clothing required under normal conditions of use.',
            ],
        ],
    ],
    'section9' => [
        'title' => 'Physical and Chemical Properties',
        // #18(d) formula-level solubility bands (soluble-fraction thresholds in FormulaCalcService)
        'solubility_soluble'           => 'Soluble in water',
        'solubility_partially_soluble' => 'Partially soluble in water',
        'solubility_negligible'        => 'Negligible solubility in water',
        'solubility_not_soluble'       => 'Not soluble in water',
        // #37 Physical State enum values (stored in English; translated at render time only)
        'state_liquid' => 'Liquid',
        'state_solid'  => 'Solid',
        'state_powder' => 'Powder',
        'state_paste'  => 'Paste',
        'state_gel'    => 'Gel',
        'state_gas'    => 'Gas',
        // #37 Color enum values (default sds.color_options list; other values print as entered)
        'color_black'       => 'Black',
        'color_white'       => 'White',
        'color_yellow'      => 'Yellow',
        'color_cyan'        => 'Cyan',
        'color_magenta'     => 'Magenta',
        'color_transparent' => 'Transparent',
        'color_various'     => 'Various',
        // #37 Appearance = colour + state. :color / :state as printed on their own
        // lines, :lc_color / :lc_state the same words lower-cased (word order per language).
        'appearance_color_state' => ':color :lc_state',
        'appearance_state'       => ':lc_state',
        // A11 family typical pH (Section 9; display only)
        'ph_typical_range'       => ':ph_min – :ph_max (typical)',
        'ph_typical_value'       => ':ph_value (typical)',
        // A10 formula (weighted-average) flash point marker; a measured Section 9 edit prints without it
        'flash_point_calculated' => ':fp (calculated)',
    ],
    'section10' => [
        'title'            => 'Stability and Reactivity',
        'reactivity'       => 'No dangerous reaction known under conditions of normal use.',
        'stability'        => 'Stable under recommended storage conditions.',
        'decomposition'    => 'Carbon monoxide, carbon dioxide, and other toxic gases may be released upon thermal decomposition.',
        'decomposition_nitrogen'          => 'Carbon monoxide, carbon dioxide, nitrogen oxides, and other toxic gases may be released upon thermal decomposition.',
        'decomposition_sulfur'            => 'Carbon monoxide, carbon dioxide, sulfur oxides, and other toxic gases may be released upon thermal decomposition.',
        'decomposition_halogen'           => 'Carbon monoxide, carbon dioxide, hydrogen halides, and other toxic gases may be released upon thermal decomposition.',
        // Audit #19 — reactivity / stability branches (H240-242 / H250 / H260-261)
        'reactivity_self_reactive'      => 'Self-reactive substance or organic peroxide: may undergo exothermic decomposition when heated, subjected to friction or shock, or contaminated.',
        'reactivity_pyrophoric'         => 'Pyrophoric: ignites spontaneously on contact with air.',
        'reactivity_water_reactive'     => 'Reacts with water or moisture, releasing flammable gases which may ignite spontaneously.',
        'stability_unstable'            => 'Unstable under the following conditions: :conditions.',
        'stability_cond_self_reactive'  => 'heating, friction, shock or contamination (self-reactive substance or organic peroxide; may decompose exothermically)',
        'stability_cond_pyrophoric'     => 'exposure to air (pyrophoric; may ignite spontaneously)',
        'stability_cond_water_reactive' => 'contact with water or moisture (releases flammable gases)',
        // #34 — further reactive classes (safety net; Section 14 blocks these products)
        'reactivity_explosive'          => 'Explosive: may explode when exposed to heat, fire, shock or friction.',
        'reactivity_oxidizer'           => 'Oxidizer: may cause or intensify fire in contact with combustible materials.',
        'reactivity_self_heating'       => 'Self-heating: may heat up spontaneously in large quantities and catch fire.',
        'reactivity_unstable_gas'       => 'Chemically unstable gas: may react explosively even in the absence of air.',
        // A9: UV/LED families (Reactivity sentence; Stability sentence only with detected acrylates)
        'reactivity_uv_polymerization' => 'Hazardous polymerization may occur when uncured product is exposed to UV light, elevated temperatures or contamination with peroxides or free-radical initiators.',
        'stability_uv_inhibitor'       => 'Contains acrylates stabilized with a polymerization inhibitor that requires oxygen to remain effective: do not store under an inert gas atmosphere and keep an air space above the product in containers.',
        'stability_cond_explosive'      => 'heat, fire, shock or friction (explosive)',
        'stability_cond_self_heating'   => 'storage in large quantities or at elevated temperature (self-heating; may catch fire)',
        'stability_cond_unstable_gas'   => 'elevated pressure or temperature (chemically unstable gas; may react explosively even without air)',
        // Audit #19 — conditions-to-avoid items (natural case; composed additively by SDSGenerator)
        'cond_heat'         => 'excessive heat',
        'cond_storage_temp' => 'temperatures above the recommended storage limit',
        // A11 family SDS profile
        'cond_storage_max'  => 'temperatures above :max_c °C (:max_f °F)',
        'cond_freezing'     => 'freezing',
        'cond_ignition'     => 'sparks, open flames and other ignition sources',
        'cond_air'          => 'exposure to air',
        'cond_water'        => 'water and moisture',
        'cond_shock'        => 'friction, shock and contamination',
        'cond_oxidizers'    => 'contact with strong oxidizing agents',
        'cond_combustibles' => 'contact with combustible or reducing materials',
        'cond_uv'           => 'exposure to UV light and direct sunlight (risk of premature polymerization; protect from light)',
        // Audit #19 — decomposition products from cas_master element flags (2+ elements)
        'decomposition_multi' => 'Carbon monoxide, carbon dioxide, :products, and other toxic gases may be released upon thermal decomposition.',
        'decomp_nitrogen'     => 'nitrogen oxides',
        'decomp_sulfur'       => 'sulfur oxides',
        'decomp_halogen'      => 'hydrogen halides',
        // Audit #13/#19 — incompatible-material items (natural case; composed by SDSGenerator)
        'incompat_water'           => 'water and moisture',
        'incompat_air'             => 'air',
        'incompat_oxidizers'       => 'strong oxidizing agents',
        'incompat_combustibles'    => 'combustible materials',
        'incompat_reducing_agents' => 'reducing agents',
        'incompat_organics'        => 'organic materials',
        'incompat_metal_powders'   => 'metals in powder form',
        'incompat_acids'           => 'strong acids',
        'incompat_bases'           => 'strong bases',
        'incompat_halogens'        => 'halogens',
        'incompat_amines'          => 'amines',
        'incompat_metal_salts'     => 'heavy metals and metal salts',
        'incompat_metals'          => 'metals',
        'incompat_peroxides_initiators' => 'peroxides and free-radical initiators', // A9: UV/LED families
    ],
    'section11' => [
        'title'           => 'Toxicological Information',
        'acute_toxicity'  => 'Based on available data, the classification criteria are not met.',
        // #20: per-route acute toxicity derived from the engine classification
        // (SDSGenerator::buildAcuteToxicity); the constant above is the fallback.
        'acute_route_oral'       => 'Acute toxicity (oral)',
        'acute_route_dermal'     => 'Acute toxicity (dermal)',
        'acute_route_inhalation' => 'Acute toxicity (inhalation)',
        'acute_route_line'       => ':route: :category — :statement (:code).',
        'acute_route_line_no_category' => ':route: :statement (:code).',   // #40 H300/H310/H330 cover Cat 1 and 2
        'acute_ate'              => 'ATEmix = :value :unit.',
        'acute_unit_oral'        => 'mg/kg bw',
        'acute_unit_dermal'      => 'mg/kg bw',
        'acute_unit_inhalation'  => 'mg/L (4 h)',
        'acute_unit_inhalation_vapor' => 'mg/L (4 h, vapors)',
        'acute_unit_inhalation_dust'  => 'mg/L (4 h, dusts/mists)',
        'acute_route_not_classified'  => ':route: Not classified based on available data.',
        'acute_basis_concentration'   => 'Classified based on ingredient concentration.', // Q6: printed instead of an ATEmix value
        'chronic_effects' => 'Prolonged or repeated exposure may cause skin drying or cracking.',
        'carcinogenicity' => 'No components present at or above :threshold% are listed as carcinogens by IARC, NTP, or OSHA.',
        'carcinogenicity_listed_intro' => 'The following component(s), present at or above :threshold%, are listed as carcinogens or potential carcinogens in the IARC Monographs, the NTP Report on Carcinogens, or by OSHA:',
        // :range is the Section 3 prescribed-range band (e.g. "1 - 5%"), never the exact percentage
        'carcinogenicity_listed_line'  => ':name (CAS :cas, :range) — :listings',
        'carcinogenicity_listing'      => ':agency: :classification',
        'carcinogenicity_inhalable_dust_note' => '(The listing applies to inhalable dust only; in this product the substance is bound and is not expected to be released as dust under normal conditions of use.)',
        // #37 carcinogen_list.classification registry values (stored in English,
        // translated at render time; CarcinogenService::CLASSIFICATION_KEYS). Agency acronyms stay English.
        'carcinogen_class_iarc_group_1'  => 'Group 1',
        'carcinogen_class_iarc_group_2a' => 'Group 2A',
        'carcinogen_class_iarc_group_2b' => 'Group 2B',
        'carcinogen_class_iarc_group_3'  => 'Group 3',
        'carcinogen_class_ntp_known'     => 'Known',
        'carcinogen_class_ntp_rahc'      => 'Reasonably anticipated to be a human carcinogen',
        'carcinogen_class_osha_listed'   => 'Listed',
        // #37 per-class gloss printed after the classification on non-EN sheets
        // (EN sheets keep the registry's own description text)
        'carcinogen_desc_iarc_group_1'   => 'Carcinogenic to humans.',
        'carcinogen_desc_iarc_group_2a'  => 'Probably carcinogenic to humans.',
        'carcinogen_desc_iarc_group_2b'  => 'Possibly carcinogenic to humans.',
        'carcinogen_desc_iarc_group_3'   => 'Not classifiable as to its carcinogenicity to humans.',
        'carcinogen_desc_ntp_known'      => 'Known to be a human carcinogen.',
        'carcinogen_desc_ntp_rahc'       => 'Reasonably anticipated to be a human carcinogen.',
        'carcinogen_desc_osha_listed'    => 'Regulated carcinogen (29 CFR 1910 Subpart Z).',
        // Chronic Effects smart-logic fragments (audit #21). Wording tracks GHS Rev. 7 / HazCom 2024 App. C.
        'chronic_resp_sens'     => 'Respiratory sensitizer: may cause allergy or asthma symptoms or breathing difficulties if inhaled (H334). Repeated inhalation exposure may lead to sensitization; sensitized individuals may react to very low concentrations.',
        'chronic_skin_sens'     => 'Skin sensitizer: may cause an allergic skin reaction (H317). Repeated or prolonged skin contact may lead to sensitization; once sensitized, individuals may react to very low concentrations.',
        'chronic_muta_1'        => 'Germ cell mutagenicity: may cause genetic defects (H340).',
        'chronic_muta_2'        => 'Germ cell mutagenicity: suspected of causing genetic defects (H341).',
        'chronic_carc_1'        => 'Carcinogenicity: may cause cancer (H350). See Carcinogenicity below for agency listings.',
        'chronic_carc_2'        => 'Carcinogenicity: suspected of causing cancer (H351). See Carcinogenicity below for agency listings.',
        'chronic_carc_listed'   => 'One or more components are listed as carcinogens by IARC, NTP, or OSHA; see Carcinogenicity below.',
        // #66: printed when the Carcinogenicity paragraph lists no registry component (or is an operator override)
        'chronic_carc_1_no_ref'      => 'Carcinogenicity: may cause cancer (H350).',
        'chronic_carc_2_no_ref'      => 'Carcinogenicity: suspected of causing cancer (H351).',
        'chronic_carc_listed_no_ref' => 'One or more components are listed as carcinogens by IARC, NTP, or OSHA.',
        'chronic_repr_1'        => 'Reproductive toxicity: may damage fertility or the unborn child (H360).',
        'chronic_repr_2'        => 'Reproductive toxicity: suspected of damaging fertility or the unborn child (H361).',
        'chronic_lactation'     => 'May cause harm to breast-fed children (H362).',
        'chronic_stot_re_1'     => 'Specific target organ toxicity, repeated exposure (Category 1): causes damage to organs through prolonged or repeated exposure (H372). Refer to Section 2 for the affected organs and route of exposure where specified.',
        'chronic_stot_re_2'     => 'Specific target organ toxicity, repeated exposure (Category 2): may cause damage to organs through prolonged or repeated exposure (H373). Refer to Section 2 for the affected organs and route of exposure where specified.',
        'chronic_repeated_skin' => 'Repeated or prolonged skin contact may cause irritation, dryness, or dermatitis.',
        'chronic_repeated_eye'  => 'Repeated eye contact may cause irritation.',
        'chronic_none'          => 'None known. Based on available data for the mixture and its components, the classification criteria for chronic health effects (sensitization, germ cell mutagenicity, carcinogenicity, reproductive toxicity, specific target organ toxicity from repeated exposure) are not met.',
        // Audit #35 — UV acrylate rule pack (UVAcrylateRulePack)
        'uv_acrylate_note' => 'Contains acrylate monomers that are known skin sensitizers. Repeated exposure may cause allergic contact dermatitis. Toxicological information is based on component data; the mixture itself has not been tested.',
        // Printed instead when the mixture carries no H317 (no sensitizer claim; see Section 2).
        'uv_acrylate_note_unclassified' => 'UV/EB curable product containing acrylate monomers/oligomers; avoid prolonged or repeated skin contact with uncured product. Toxicological information is based on component data; the mixture itself has not been tested.',
    ],
    'section12' => [
        'title'            => 'Ecological Information',
        'ecotoxicity'      => 'No data available on the mixture. Avoid release to the environment.',
        'persistence'      => 'No data available.',
        'bioaccumulation'  => 'No data available.',
        'mobility'         => 'No data available.',
        // #24: the only persistence/bioaccumulation data held is the EPA PBT designation (sara313_list.is_pbt); :components = "Name (CAS n-n-n); …"
        'pbt_components'   => 'Contains component(s) identified as persistent, bioaccumulative and toxic (PBT) under SARA 313 (40 CFR 372.28): :components.',
        'pbt_see_persistence' => 'See Persistence and Degradability above.',
        // #37 one :components entry ("CAS" stays English per policy)
        'pbt_component_item' => ':name (CAS :cas)',
        // Smart-logic fragments
        'environmental_warning'    => 'Avoid release to the environment. Prevent entry into waterways, sewers, and soil.',
        // #23: echo the resolved aquatic H-statements instead of paraphrasing
        'ecotoxicity_classified'    => 'Classified as hazardous to the aquatic environment by the GHS summation method applied to the component classifications and M-factors listed below (GHS Rev. 7, Chapter 4.1):',
        // Lead-in when an aquatic H-code is present but no component table follows (e.g. finished-good hazard override)
        'ecotoxicity_classified_no_table' => 'Classified as hazardous to the aquatic environment (GHS Rev. 7, Chapter 4.1):',
        'ecotoxicity_not_classified' => 'Based on the component data below, the mixture does not meet the GHS criteria for classification as hazardous to the aquatic environment (GHS Rev. 7, Chapter 4.1, summation method). Avoid release to the environment.',
        'ecotoxicity_classified_manufacturer' => 'Classified as hazardous to the aquatic environment based on the manufacturer\'s assessment of the mixture (GHS Rev. 7, Chapter 4.1):',
        'ecotoxicity_not_classified_manufacturer' => 'Based on the manufacturer\'s assessment of the mixture, it is not classified as hazardous to the aquatic environment (GHS Rev. 7, Chapter 4.1). Avoid release to the environment.',
        'ecotoxicity_not_classified_no_table' => 'The mixture does not meet the GHS criteria for classification as hazardous to the aquatic environment (GHS Rev. 7, Chapter 4.1). Avoid release to the environment.',
        'm_factor_default' => 'M = :value, default',
    ],
    'section13' => [
        'title'   => 'Disposal Considerations',
        'methods' => 'Dispose of in accordance with all applicable federal, state, and local regulations. Do not dump into sewers, drains, or waterways.',
        // A5: HazCom App. D 13 contaminated packaging (own line, label labels.contaminated_packaging)
        'packaging'       => 'Empty containers retain product residue; follow all precautions on this safety data sheet until the containers are cleaned or destroyed. Dispose of contaminated packaging in the same way as the product, or send completely emptied containers to an approved reconditioner or recycler, in accordance with applicable regulations.',
        // A5: appended to the automatic methods text on UV-family sheets with rcra_none and a complete composition
        'uv_cure_residue' => 'Small amounts of non-hazardous residue may be cured before disposal where permitted.',
        // RCRA hazardous waste classification line (audit #26) — computed only, never overridden.
        // Assembled as: [rcra_intro + "; "-joined as-sold items (D001-D003, D-code components) + "."
        //   | rcra_none_characteristic (listed matches only) | rcra_none (nothing at all)]
        //   + [rcra_listed_intro + "; "-joined F/K/P/U component fragments + "."] + rcra_generator.
        // F/K/P/U listings never apply to the product as sold (261.31 spent solvents; 261.33(d)
        // sole-active-ingredient commercial chemical products), so they print as a reference only.
        'rcra_intro'     => 'If discarded as sold, this product may be regulated as hazardous waste under US EPA RCRA (40 CFR 261):',
        'rcra_none'      => 'No RCRA hazardous waste characteristic (40 CFR 261 Subpart C) has been identified for this product as sold, and no component has been identified as a toxicity characteristic constituent or a listed hazardous waste.',
        'rcra_none_characteristic' => 'No RCRA hazardous waste characteristic (40 CFR 261 Subpart C) has been identified for this product as sold.',
        'rcra_listed_intro' => 'Listed-waste codes of components, for reference (they do not apply to this product as sold):',
        'rcra_generator' => 'The waste generator is responsible for the final hazardous waste determination at the time of disposal; use, contamination or mixing may change the classification.',
        'rcra_d001'      => 'ignitable (D001) — :reasons',
        'rcra_d002'      => 'corrosive (D002) — :reasons',
        'rcra_d003'      => 'reactive (D003) — :reasons',
        'rcra_reason_flash_point'     => 'flash point below 60 °C (140 °F)',
        'rcra_reason_flash_point_gt'  => 'flash point reported only as a minimum value below 60 °C (140 °F)',   // "> n" value with n < 60 (conservative, as Section 14 Class 3)
        'rcra_reason_flammable_liquid' => 'classified as a flammable liquid (Category 1, 2 or 3)',   // Q3: Flam. Liq. 1-3 from the finished-good override, no flash point below 60 °C
        'rcra_reason_oxidizer'        => 'oxidizer',
        'rcra_reason_ignitable_solid' => 'pyrophoric or self-heating material',
        'rcra_reason_flammable_gas'   => 'ignitable compressed gas (flammable gas or aerosol)',   // #11 H220-H223, safety net (Section 14 blocks)
        'rcra_reason_flammable_solid' => 'flammable solid',                                      // #11 H228, safety net
        'rcra_reason_skin_corrosion'  => 'classified as corrosive to skin (H314)',               // #66 D002 reason
        'rcra_reason_metal_corrosion' => 'classified as corrosive to metals (H290)',             // #66 D002 reason
        'rcra_reason_water_reactive'  => 'reacts with water',
        'rcra_reason_explosive'       => 'explosive',
        'rcra_reason_unstable'        => 'self-reactive substance or organic peroxide',
        // Per-component fragment: name only (never a CAS or a percentage); :list = "; "-joined rcra_code_* fragments
        'rcra_component'      => 'contains :name (:list)',
        // Audit #13 (decision Q4): trade-secret constituent: no waste code, no TCLP level, no identity
        'rcra_component_ts_tc'     => 'contains a toxicity characteristic constituent (:name) and may exhibit the toxicity characteristic (40 CFR 261.24) if its TCLP regulatory level is exceeded',
        'rcra_component_ts_listed' => 'contains :name, a listed hazardous waste constituent (code withheld as a trade secret)',
        'rcra_code_d'         => ':code if the toxicity characteristic regulatory level of :limit mg/L (TCLP) is exceeded',
        'rcra_code_d_nolimit' => ':code if the toxicity characteristic regulatory level is exceeded',
        // F/K/P/U conditions state the listing's real scope (none can be met by the product as sold).
        'rcra_code_f'         => ':code applies to spent solvent containing it',
        'rcra_code_k'         => ':code applies only to the listed process waste',
        'rcra_code_p'         => ':code (acutely hazardous) applies only to the unused chemical itself or a formulation in which it is the sole active ingredient',
        'rcra_code_u'         => ':code applies only to the unused chemical itself or a formulation in which it is the sole active ingredient',
    ],
    'section14' => [
        'title' => 'Transport Information',
        'note'  => 'Transport classification should be verified with the carrier and against current 49 CFR (DOT), IATA and IMDG requirements before shipment.',
        // Audit #27 — derived transport classification. PSNs are the 49 CFR
        // 172.101 names (EN) / their ADR-IMDG equivalents (ES/FR/DE).
        'psn_printing_ink'                        => 'Printing ink, flammable',
        'psn_printing_ink_related'                => 'Printing ink related material, flammable',
        'psn_paint'                               => 'Paint (including lacquer, enamel, varnish)',
        'psn_paint_related'                       => 'Paint related material',
        'psn_flammable_liquid_nos'                => 'Flammable liquids, n.o.s.',
        'psn_flammable_liquid_corrosive_nos'      => 'Flammable liquids, corrosive, n.o.s.',
        'psn_flammable_liquid_toxic_nos'          => 'Flammable liquids, toxic, n.o.s.',
        'psn_flammable_liquid_toxic_corrosive_nos' => 'Flammable liquids, toxic, corrosive, n.o.s.',
        'psn_corrosive_liquid_nos'                => 'Corrosive liquids, n.o.s.',
        'psn_corrosive_liquid_toxic_nos'          => 'Corrosive liquids, toxic, n.o.s.',
        'psn_corrosive_solid_nos'                 => 'Corrosive solids, n.o.s.',
        'psn_corrosive_solid_toxic_nos'           => 'Corrosive solids, toxic, n.o.s.',
        'psn_toxic_liquid_organic_nos'            => 'Toxic liquids, organic, n.o.s.',
        'psn_toxic_solid_organic_nos'             => 'Toxic solids, organic, n.o.s.',
        'psn_env_hazardous_liquid_nos'            => 'Environmentally hazardous substance, liquid, n.o.s.',
        'psn_env_hazardous_solid_nos'             => 'Environmentally hazardous substance, solid, n.o.s.',
        // 49 CFR 173.2a(b) precedence entries: 8 or 6.1 outranking 3; 6.1 outranking 8.
        'psn_corrosive_liquid_flammable_nos'      => 'Corrosive liquids, flammable, n.o.s.',
        'psn_toxic_liquid_flammable_organic_nos'  => 'Toxic liquids, flammable, organic, n.o.s.',
        'psn_toxic_liquid_corrosive_organic_nos'  => 'Toxic liquids, corrosive, organic, n.o.s.',
        'psn_toxic_solid_corrosive_organic_nos'   => 'Toxic solids, corrosive, organic, n.o.s.',
        'marine_pollutant_yes'                    => 'Marine pollutant: Yes',
        'marine_pollutant_no'                     => 'Marine pollutant: No',
        'note_combustible'                        => 'Combustible liquid; regulated in bulk packaging (> 450 L) only.',
        // Printed on Class 3 PG II sheets with no subsidiary hazard: 173.121(b)(1) lets a viscous PG II liquid be ASSIGNED PG III.
        'note_viscous'                            => 'If viscous, may be assigned to Packing Group III under 49 CFR 173.121(b)(1) when the solvent-separation and viscosity criteria are met (packagings max. 450 L; max. 30 L on passenger aircraft, max. 100 L on cargo aircraft).',
        // HazCom App. D 14(f) / 14(g) (finding #43): standard wording on every sheet.
        'transport_in_bulk_text'                  => 'Not intended for transport in bulk according to Annex II of MARPOL 73/78 and the IBC Code.',
        'special_precautions_text'                => 'Read this safety data sheet before handling. Keep containers closed, upright and secured against movement during transport, and make sure the persons transporting the product know what to do in the event of an accident or spill.',
        // A6: appended to special_precautions_text from the printed class (3 / 8), marine pollutant = Yes, and the UV family flag
        'special_precautions_flammable'           => 'Flammable liquid (Class 3): keep away from heat, sparks and open flames; no smoking during loading and unloading.',
        'special_precautions_corrosive'           => 'Corrosive (Class 8): keep packages upright and protected against damage; avoid contact with leaking product.',
        'special_precautions_marine'              => 'Marine pollutant: prevent leaking product from entering drains, sewers or waterways.',
        'special_precautions_uv'                  => 'UV/EB-curable product: protect from heat and direct sunlight during transport to prevent polymerization.',
    ],
    'section15' => [
        'title'       => 'Regulatory Information',
        'osha_status' => 'This product is classified as hazardous under OSHA 29 CFR 1910.1200.',
        'osha_status_not_classified' => 'This product is not classified as hazardous under OSHA 29 CFR 1910.1200.',
        'tsca_status' => 'All components of this product are listed on or exempt from the TSCA inventory.',
        'tsca_status_not_verified' => 'TSCA inventory status has not been verified for all components.',
        'tsca_status_not_listed' => 'One or more components of this product are not listed on the TSCA inventory.',
        // Prop 65 listing lines (audit #42): name + OEHHA listing type(s); no NSRL / MADL / dates
        'prop65_listed_line'               => ':name (CAS :cas) — :types',
        'prop65_listed_line_no_cas'        => ':name — :types',
        'snur_trade_secret' => 'Subject to a TSCA Significant New Use Rule (40 CFR Part 721); the specific chemical identity and rule citation are withheld as a trade secret.',
        'prop65_type_cancer'               => 'cancer',
        'prop65_type_developmental'        => 'developmental toxicity',
        'prop65_type_female_reproductive'  => 'female reproductive toxicity',
        'prop65_type_male_reproductive'    => 'male reproductive toxicity',
        'prop65_type_reproductive'         => 'reproductive toxicity',
        // A7 Prop 65 safe-harbor warning (27 CCR 25603(a)), built by Prop65Service::safeHarborWarning():
        // clause _one / _many by the number of names (:names = comma-joined), cancer clause first.
        // www.P65Warnings.ca.gov stays as is.
        'prop65_clause_cancer_one'  => ':names, which is known to the State of California to cause cancer',
        'prop65_clause_cancer_many' => ':names, which are known to the State of California to cause cancer',
        'prop65_clause_repro_one'   => ':names, which is known to the State of California to cause birth defects or other reproductive harm',
        'prop65_clause_repro_many'  => ':names, which are known to the State of California to cause birth defects or other reproductive harm',
        'prop65_warning_one'        => 'WARNING: This product can expose you to chemicals including :clause. For more information go to www.P65Warnings.ca.gov.',
        'prop65_warning_both'       => 'WARNING: This product can expose you to chemicals including :cancer_part, and :repro_part. For more information go to www.P65Warnings.ca.gov.',
        // Chemical name whose every occurrence in the formula is at trace level
        'prop65_trace_name'       => ':name (trace)',
    ],
    'section16' => [
        'title'         => 'Other Information',
        'draft'         => 'Draft (not yet published)',
        'disclaimer'    => 'The information provided in this Safety Data Sheet is correct to the best of our knowledge at the date of publication. It is intended as a guide for safe handling, use, processing, storage, transportation, disposal, and release. It should not be considered a warranty or quality specification. The information relates only to the specific material designated and may not be valid when used in combination with other materials or in any process.',
        // Master abbreviation table (audit #33). Keys = the term exactly as it
        // prints on an EN sheet; AbbreviationService keeps only the matched
        // ones. Keep alphabetical (case-insensitive) — this is the print order.
        'abbreviation_table' => [
            'ACGIH'  => 'American Conference of Governmental Industrial Hygienists',
            'ANSI'   => 'American National Standards Institute',
            'ASTM'   => 'ASTM International (formerly American Society for Testing and Materials)',
            'ATE'    => 'Acute Toxicity Estimate (GHS Chapter 3.1; ATEmix = calculated estimate for the mixture)',
            'bw'     => 'Body weight (mg/kg bw)',
            'CAS'    => 'Chemical Abstracts Service registry number',
            'CFR'    => 'Code of Federal Regulations (United States)',
            'DOT'    => 'United States Department of Transportation',
            'EB'     => 'Electron Beam (energy-curable)', // audit #35: Section 4 UV note prints "UV/EB"
            'EPA'    => 'United States Environmental Protection Agency',
            'GHS'    => 'Globally Harmonized System of Classification and Labelling of Chemicals (United Nations)',
            'HAP'    => 'Hazardous Air Pollutant (Clean Air Act Section 112(b))',
            'HazCom' => 'OSHA Hazard Communication Standard, 29 CFR 1910.1200',
            'Hxxx'   => 'GHS hazard statement code',
            'IARC'   => 'International Agency for Research on Cancer',
            'IATA'   => 'International Air Transport Association (Dangerous Goods Regulations)',
            'IBC'    => 'International Code for the Construction and Equipment of Ships Carrying Dangerous Chemicals in Bulk (IBC Code)',
            'IDLH'   => 'Immediately Dangerous to Life or Health (National Institute for Occupational Safety and Health)',
            'IMDG'   => 'International Maritime Dangerous Goods Code',
            'ISEA'   => 'International Safety Equipment Association',
            'LC50'   => 'Median lethal concentration (inhalation)',
            'LD50'   => 'Median lethal dose (oral or dermal)',
            'LED'    => 'Light-emitting diode (curing lamp)',
            'LEL'    => 'Lower explosive limit',
            'MARPOL' => 'International Convention for the Prevention of Pollution from Ships (MARPOL 73/78)',
            'n.o.s.' => 'Not otherwise specified (proper shipping name)',
            'NFPA'   => 'National Fire Protection Association',
            'NIOSH'  => 'National Institute for Occupational Safety and Health',
            'NTP'    => 'National Toxicology Program (United States)',
            'OSHA'   => 'Occupational Safety and Health Administration (United States)',
            'OV'     => 'Organic vapor (respirator cartridge)',
            'P100'   => 'Particulate respirator filter class, oil-proof, 99.97% efficient (National Institute for Occupational Safety and Health)',
            'PBT'    => 'Persistent, bioaccumulative and toxic (EPA designation, 40 CFR 372.28)',
            'PEL'    => 'Permissible Exposure Limit (OSHA, 29 CFR 1910.1000)',
            'PPE'    => 'Personal Protective Equipment',
            'Pxxx'   => 'GHS precautionary statement code',
            'RCRA'   => 'Resource Conservation and Recovery Act (US EPA hazardous waste regulations, 40 CFR 260–273)',
            'REL'    => 'Recommended Exposure Limit (National Institute for Occupational Safety and Health)',
            'SARA'   => 'Superfund Amendments and Reauthorization Act of 1986 (Title III, Section 313)',
            'SCBA'   => 'Self-Contained Breathing Apparatus',
            'SDS'    => 'Safety Data Sheet',
            'SNUR'   => 'Significant New Use Rule (TSCA Section 5)',
            'STEL'   => 'Short-Term Exposure Limit (15-minute)',
            'STOT'   => 'Specific Target Organ Toxicity',
            'TCLP'   => 'Toxicity Characteristic Leaching Procedure (US EPA SW-846 Method 1311)',
            'TLV'    => 'Threshold Limit Value (American Conference of Governmental Industrial Hygienists)',
            'TRI'    => 'Toxics Release Inventory (Emergency Planning and Community Right-to-Know Act, Section 313)',
            'TSCA'   => 'Toxic Substances Control Act',
            'TWA'    => 'Time-Weighted Average (8-hour)',
            'UN'     => 'United Nations (transport identification number)',
            'UV'     => 'Ultraviolet (energy-curable)',
            'VOC'    => 'Volatile Organic Compound (EPA Method 24)',
            'vol%'   => 'Percent by volume',
            'W&E'    => 'Water and exempt compounds (VOC less water and exempt solvents, EPA Method 24)',
            'wt%'    => 'Percent by weight',
        ],
    ],

    // Document-level strings (header, footer, section banner)
    'document' => [
        'title'           => 'SAFETY DATA SHEET',
        'section_prefix'  => 'SECTION',
        'page'            => 'Page',
        'page_of'         => 'of',
        'revision_prefix' => 'Rev.',
        // #37 PDF document properties (Title / Subject metadata); :code = product code
        'pdf_title'       => 'SDS - :code',
        'pdf_subject'     => 'Safety Data Sheet',
        // #37 HTML preview banner (live render, not in meta.document); :lang = language code, :date = render time
        'preview_banner'  => 'Preview — :lang — Generated :date',
        // Shared Sections 12-15 footnote (audit item #25); printed only when
        // admin setting sds.show_ghs_section_note is on (default on).
        'ghs_section_note' => 'Sections 12–15 are included as required by OSHA HazCom (29 CFR 1910.1200(g)(2)). Their content is regulated by other agencies (e.g., EPA, DOT) and is not enforced by OSHA; it is provided in accordance with the GHS.',
    ],

    // PDF / preview sub-labels used within sections
    'labels' => [
        // Section 1
        'product_identifier'    => 'Product Identifier',
        'product_family'        => 'Product Family',
        'recommended_use'       => 'Recommended Use',
        'restrictions'          => 'Restrictions on Use',
        'manufacturer_info'     => 'Manufacturer / Supplier Information',
        'company'               => 'Company',
        'address'               => 'Address',
        'phone'                 => 'Phone',
        'emergency'             => 'Emergency',
        'email'                 => 'Email',
        'website'               => 'Website',

        // Section 2
        'pictograms'            => 'Pictograms',
        'signal_word'           => 'Signal Word',   // 2026-10-19 Section 2 label (GHS term)
        'ghs_classification'    => 'GHS Classification',
        'physical_hazards'      => 'Physical Hazards',
        'health_hazards'        => 'Health Hazards',
        'environmental_hazards' => 'Environmental Hazards',
        'precautionary_statements' => 'Precautionary Statements',
        'hazard_statements' => 'Hazard Statements',   // #40
        'ppe_recommendations'   => 'Recommended Personal Protective Equipment (PPE)',
        'other_hazards'         => 'Other Hazards',
        'ppe_wear_eye'          => 'Wear Eye Protection',
        'ppe_wear_gloves'       => 'Wear Gloves',
        'ppe_wear_respiratory'  => 'Wear Respiratory Protection',
        'ppe_wear_skin'         => 'Wear Protective Clothing',

        // Section 3
        'type'                  => 'Type',
        'cas_number'            => 'CAS Number',
        'chemical_name'         => 'Chemical Name',
        'concentration'         => 'Concentration',
        'hazardous_only_note'   => 'Hazardous ingredients and ingredients with an occupational exposure limit are listed. Ingredients not listed are non-hazardous or are present below disclosure thresholds.',
        'no_hazardous_note'     => 'No hazardous ingredients above disclosure thresholds.',
        'mixture'               => 'Mixture',
        'substance'             => 'Substance',
        'h_codes'               => 'H-Codes',   // #37 composition table header (H = GHS code letter)

        // Section 4 (First-Aid)
        'inhalation'            => 'Inhalation',
        'skin_contact'          => 'Skin Contact',
        'eye_contact'           => 'Eye Contact',
        'ingestion'             => 'Ingestion',
        'symptoms_effects'      => 'Most Important Symptoms/Effects, Acute and Delayed',
        'notes_to_physician'    => 'Notes to Physician',

        // Section 5 (Fire-Fighting)
        'suitable_media'        => 'Suitable Extinguishing Media',
        'unsuitable_media'      => 'Unsuitable Extinguishing Media',
        'specific_hazards'      => 'Specific Hazards',
        'firefighter_advice'    => 'Advice for Firefighters',

        // Section 6 (Accidental Release)
        'personal_precautions'  => 'Personal Precautions',
        'environmental_precautions' => 'Environmental Precautions',
        'containment_cleanup'   => 'Containment and Cleanup',

        // Section 7 (Handling and Storage)
        'handling'              => 'Handling',
        'storage'               => 'Storage',

        // Section 8 (Exposure Controls) — table headers
        'engineering_controls'  => 'Engineering Controls',
        'respiratory_protection' => 'Respiratory Protection',
        'hand_protection'       => 'Hand Protection',
        'eye_protection'        => 'Eye Protection',
        'skin_protection'       => 'Skin Protection',
        'respiratory'           => 'Respiratory',
        'skin_body'             => 'Skin/Body Protection',
        'el_cas'                => 'CAS',
        'el_chemical'           => 'Chemical',
        'el_type'               => 'Type',
        'el_value'              => 'Value',
        'el_units'              => 'Units',
        'el_conc_pct'           => 'Conc%',
        'el_notes'              => 'Notes',

        // Section 9 (Physical/Chemical Properties)
        'physical_state'        => 'Physical State',
        'color'                 => 'Color',
        'appearance'            => 'Appearance',
        'odor'                  => 'Odor',
        'boiling_point'         => 'Initial Boiling Point and Boiling Range',
        'flash_point'           => 'Flash Point',
        'solubility'            => 'Solubility',
        'specific_gravity'      => 'Specific Gravity',
        'voc_lb_gal'            => 'VOC (lb/gal) (EPA Method 24)',
        'voc_wt_pct'            => 'VOC (wt%)',
        'solids_wt_pct'         => 'Solids (wt%)',
        // #43 / Q8 Appendix D lines (SDSGenerator::SECTION9_APPENDIX_D_FIELDS)
        'odor_threshold'        => 'Odor Threshold',
        'ph'                    => 'pH',
        'melting_point'         => 'Melting Point/Freezing Point',
        'evaporation_rate'      => 'Evaporation Rate',
        'flammability_solid_gas' => 'Flammability (Solid, Gas)',
        'flammability_limits'   => 'Upper/Lower Flammability or Explosive Limits',
        'vapor_pressure'        => 'Vapor Pressure',
        'vapor_density'         => 'Vapor Density',
        'partition_coefficient' => 'Partition Coefficient: n-Octanol/Water',
        'auto_ignition_temp'    => 'Auto-Ignition Temperature',
        'decomposition_temp'    => 'Decomposition Temperature',
        'viscosity'             => 'Viscosity',

        // Section 10 (Stability and Reactivity)
        'reactivity'            => 'Reactivity',
        'chemical_stability'    => 'Chemical Stability',
        'conditions_avoid'      => 'Conditions to Avoid',
        'incompatible_materials' => 'Incompatible Materials',
        'decomposition_products' => 'Hazardous Decomposition Products',

        // Section 11 (Toxicological Information)
        'acute_toxicity'        => 'Acute Toxicity',
        'chronic_effects'       => 'Chronic Effects',
        'carcinogenicity'       => 'Carcinogenicity',
        'component_tox_data'    => 'Component Toxicological Data',
        'tox_exposure_limits'   => 'Exposure Limits',   // 2026-10-19 Section 11 component table
        'tox_carcinogen_listings' => 'Carcinogen Listings',
        'carc_iarc'             => 'IARC',
        'carc_ntp'              => 'NTP',
        'carc_osha'             => 'OSHA',
        'routes_of_exposure'    => 'Likely Routes of Exposure', // Q8 Section 11(a)

        // Section 12 (Ecological Information)
        'ecotoxicity'           => 'Ecotoxicity',
        'persistence'           => 'Persistence and Degradability',
        'bioaccumulation'       => 'Bioaccumulative Potential',
        'mobility'              => 'Mobility in Soil',
        'component_ecotox_data' => 'Component Aquatic Hazard Data',
        'aquatic_acute'         => 'Aquatic Acute',
        'aquatic_chronic'       => 'Aquatic Chronic',
        'm_factor'              => 'M-factor',

        // Section 13 (Disposal)
        'disposal_methods'      => 'Disposal Methods',
        'rcra_classification'   => 'RCRA Hazardous Waste Classification',
        'contaminated_packaging' => 'Contaminated Packaging',   // A5 Section 13

        // Section 14 (Transport)
        'un_number'             => 'UN Number',
        'proper_shipping_name'  => 'Proper Shipping Name',
        'transport_hazard_class' => 'Hazard Class',
        'packing_group'         => 'Packing Group',
        'transport_in_bulk'     => 'Transport in Bulk',              // finding #43
        'special_precautions'   => 'Special Precautions for User',   // finding #43

        // Section 15 (Regulatory)
        'osha_status'           => 'OSHA Status',
        'tsca_status'           => 'TSCA Status',
        'sara_313_title'        => 'SARA 313 / TRI Reporting',
        'sara_313_statement'    => 'This product contains the following toxic chemical(s) subject to the reporting requirements of Section 313 of Title III of the Superfund Amendments and Reauthorization Act of 1986 (SARA) and 40 CFR Part 372 (supplier notification per 40 CFR 372.45):',
        'sara_313_none'         => 'This product does not contain any toxic chemicals subject to the reporting requirements of SARA Title III Section 313 (40 CFR Part 372) at or above the applicable de minimis concentration.',
        'sara_313_threshold'    => 'de minimis threshold',
        'sara_313_pbt'          => 'PBT chemical',
        'sara_313_pbt_no_deminimis' => 'PBT chemical; no de minimis exemption',
        'sara_313_special_concern_no_deminimis' => 'Chemical of special concern (40 CFR 372.28); no de minimis exemption',
        'sara_313_de_minimis'   => 'De Minimis Threshold',   // 2026-10-19 SARA 313 table column
        'hap_title'             => 'Clean Air Act Section 112(b) — Hazardous Air Pollutants (HAP)',   // A8: same wording as ES/FR/DE
        'hap_triggering'        => 'Triggering HAP Chemical',
        'hap_wt_pct'            => 'Wt% in Formula',
        'hap_total'             => 'Total HAP Content',
        'hap_none'              => 'This product does not contain any EPA HAPs listed under Clean Air Act Section 112(b).',
        'prop65_title'          => 'California Proposition 65',
        'prop65_none'           => 'This product is not known to contain any chemicals listed under California Proposition 65.',
        'snur_title'            => 'EPA Significant New Use Rules (SNUR)',
        'state_regulations'     => 'State Regulations',
        'prop65_listed'         => 'Listed chemicals',
        'sara_313_range_note'   => 'Concentrations are stated as the prescribed concentration ranges of 29 CFR 1910.1200(i)(1); the upper end of each range is the maximum percent by weight present (40 CFR 372.45(f)).',

        // Section 16 (Other Information)
        'version'               => 'Version',
        'effective_date'        => 'Effective Date',
        'revision_date'         => 'Revision Date',
        'abbreviations'         => 'Abbreviations',
        'disclaimer'            => 'DISCLAIMER',

        // Generic / shared
        'not_determined'        => 'Not determined',
        'not_regulated'         => 'Not regulated',
        'not_applicable'        => 'Not applicable',
        'note'                  => 'Note',
        // #37 withheld identity (Sections 3, 12, 13): name column / CAS column
        'trade_secret'          => 'Trade Secret',
        'trade_secret_cas'      => 'TRADE SECRET',
        'uv_acrylate_note'      => 'UV Acrylate Information',
        // #37 renderer strings (PDFService / sds/preview.php)
        'none'                  => 'None',            // Section 2: empty Physical/Health/Environmental hazards group
        'company_logo_alt'      => 'Company Logo',    // preview header logo alt text
        'prop65_pictogram_alt'  => 'Warning',         // preview Section 15 Prop 65 pictogram alt text

        // GHS labels in this language (Mexico / South America OL835 label,
        // 2026-12-18; LabelPDFService::generateSpanishFromTemplate()): the
        // header words and the label's own fixed sentences. Printed upper
        // case as given; the statement headings are hazard_statements /
        // precautionary_statements above.
        'ghs_label_product'            => 'PRODUCT',
        'ghs_label_importer'           => 'IMPORTER',
        'ghs_label_made_in'            => 'MADE IN',
        'ghs_label_country_of_origin'  => 'USA',
        'ghs_label_product_code'       => 'PRODUCT CODE',
        'ghs_label_lot'                => 'LOT',
        'ghs_label_manufacture_date'   => 'MANUFACTURING DATE',
        'ghs_label_net_contents_kg'    => 'NET CONTENTS IN KG',
        'ghs_label_no_pictograms'      => 'No GHS pictograms required.',
        'ghs_label_none_required'      => 'None required.',
        'ghs_label_none_short'         => 'No hazard or precautionary statements required.',
        'ghs_label_not_classified'     => 'Not classified as hazardous under GHS.',
        'ghs_label_h_note_more'        => 'See SDS for more hazard statements, precautionary statements, and more information.',
        'ghs_label_h_note_none'        => 'See SDS for hazard statements, precautionary statements, and more information.',
        'ghs_label_p_note_more'        => 'See SDS for more precautionary statements.',
        'ghs_label_p_note_none'        => 'See SDS for precautionary statements and more information.',
        'ghs_label_pdf_title'          => 'GHS Label - :code',
    ],
];
