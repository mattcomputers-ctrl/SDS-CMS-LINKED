#!/usr/bin/env php
<?php
/**
 * What would change if the website used the OSHA limits
 * (owner, 2026-12-29: "build the fixes and the report ... I'm mostly concerned
 * with the items that will be stricter").
 *
 * Classifies every product twice — with the limits in use and with the OSHA
 * ones (HazardLimits) — and lists the products whose SDS would come out
 * different. Reads only: nothing is published, nothing is saved, no SDS
 * changes. Safe to run while people are working.
 *
 * The whole sheet is worked out each time, the way publishing does it
 * (SDSGenerator::computeBase), so per-raw-material overrides, global hazard
 * rules, the carcinogen lists and the powder rules are all in the answer.
 *
 * Covered: our products (finished goods) and resold raw materials. Alias
 * numbers and private label items copy their product's sheet, so they change
 * with it; the spreadsheet says how many copies each product has.
 *
 * Usage:
 *   php scripts/hazard-limits-report.php                    (everything)
 *   php scripts/hazard-limits-report.php --only=stricter    (only what gets stricter)
 *   php scripts/hazard-limits-report.php --limit=25 --quiet
 *   php scripts/hazard-limits-report.php --out=/tmp/hazard-limits.xlsx
 *
 * Exit codes: 0 ran to the end, 1 could not start, 2 ran but some products
 * could not be classified (they are in the spreadsheet as "Could not check").
 */

declare(strict_types=1);

$basePath = dirname(__DIR__);
require_once $basePath . '/vendor/autoload.php';

new \SDS\Core\App();

use SDS\Core\Database;
use SDS\Models\PrivateLabelItem;
use SDS\Models\RawMaterial;
use SDS\Services\HazardLimits;
use SDS\Services\SDSGenerator;
use SDS\Services\TransportClassifier;
use SDS\Services\XlsxWriter;

/* ── options ─────────────────────────────────────────────────────────── */

$options = ['out' => null, 'limit' => null, 'only' => 'all', 'quiet' => false];
foreach (array_slice($argv ?? [], 1) as $argument) {
    if ($argument === '--quiet') {
        $options['quiet'] = true;
        continue;
    }
    if (preg_match('/^--([a-z\-]+)=(.*)$/', $argument, $m) !== 1 || !array_key_exists($m[1], $options)) {
        fwrite(STDERR, "Unknown option: {$argument}\n");
        exit(1);
    }
    $options[$m[1]] = $m[2];
}
if (!in_array($options['only'], ['all', 'stricter'], true)) {
    fwrite(STDERR, "--only must be 'all' or 'stricter'.\n");
    exit(1);
}
$limit = $options['limit'] !== null ? max(1, (int) $options['limit']) : null;
$quiet = (bool) $options['quiet'];

$outPath = $options['out'];
if ($outPath === null) {
    $dir = $basePath . '/storage/exports';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        fwrite(STDERR, "Could not create {$dir}.\n");
        exit(1);
    }
    $outPath = $dir . '/hazard-limits-' . gmdate('Ymd-His') . '.xlsx';
}

$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo $line . "\n";
    }
};

/* ── which code is more severe than which ────────────────────────────── */

/**
 * Statements that say the same thing at different strengths: code => [family,
 * rank]; a lower rank is more severe. A code outside this list counts as a
 * hazard of its own (added = stricter, gone = milder).
 */
const FAMILIES = [
    'H314' => ['skin', 1], 'H315' => ['skin', 2], 'H316' => ['skin', 3],
    'H318' => ['eye', 1], 'H319' => ['eye', 2], 'H320' => ['eye', 3],
    'H300' => ['swallowed', 1], 'H301' => ['swallowed', 2], 'H302' => ['swallowed', 3], 'H303' => ['swallowed', 4],
    'H310' => ['on skin', 1], 'H311' => ['on skin', 2], 'H312' => ['on skin', 3], 'H313' => ['on skin', 4],
    'H330' => ['breathed in', 1], 'H331' => ['breathed in', 2], 'H332' => ['breathed in', 3], 'H333' => ['breathed in', 4],
    'H370' => ['organs, one exposure', 1], 'H371' => ['organs, one exposure', 2],
    'H372' => ['organs, repeated', 1], 'H373' => ['organs, repeated', 2],
    'H340' => ['genetic', 1], 'H341' => ['genetic', 2],
    'H350' => ['cancer', 1], 'H350i' => ['cancer', 1], 'H351' => ['cancer', 2],
    'H360' => ['unborn child', 1], 'H361' => ['unborn child', 2],
    // The two water-life routes are separate hazards with separate statements,
    // so they are separate ladders: one can change while the other does not.
    'H400' => ['water life, short-term', 1], 'H401' => ['water life, short-term', 2], 'H402' => ['water life, short-term', 3],
    'H410' => ['water life, long-term', 1], 'H411' => ['water life, long-term', 2],
    'H412' => ['water life, long-term', 3], 'H413' => ['water life, long-term', 4],
    'H224' => ['fire', 1], 'H225' => ['fire', 2], 'H226' => ['fire', 3], 'H227' => ['fire', 4],
    'H304' => ['swallowing into the lungs', 1], 'H305' => ['swallowing into the lungs', 2],
    'H317' => ['skin allergy', 1], 'H334' => ['breathing allergy', 1],
    'H335' => ['airways', 1], 'H336' => ['drowsiness', 1],
    'H290' => ['corrodes metal', 1], 'H362' => ['breast-fed children', 1],
];

const SIGNAL_RANK = ['Danger' => 2, 'Warning' => 1, '' => 0];

/** The family a code belongs to: H350i is cancer, H360FD is the unborn child. */
$familyOf = static function (string $code): ?array {
    if (isset(FAMILIES[$code])) {
        return FAMILIES[$code];
    }
    $base = preg_match('/^(H\d{3})/', $code, $m) === 1 ? $m[1] : $code;
    return FAMILIES[$base] ?? null;
};

/** @return list<string> the H codes of a hazard result, sorted */
$codesOf = static function (array $hazardResult): array {
    $codes = [];
    foreach ($hazardResult['h_statements'] ?? [] as $statement) {
        $code = strtoupper(trim((string) ($statement['code'] ?? '')));
        if ($code !== '') {
            $codes[$code] = true;
        }
    }
    $list = array_keys($codes);
    sort($list, SORT_STRING);
    return $list;
};

/**
 * What changed between two sets of codes, in words, plus the direction.
 *
 * @param list<string> $before
 * @param list<string> $after
 * @return array{direction: string, stricter: list<string>, milder: list<string>}
 */
$compareCodes = static function (array $before, array $after) use ($familyOf): array {
    $best = static function (array $codes) use ($familyOf): array {
        $out = [];
        foreach ($codes as $code) {
            [$family, $rank] = $familyOf($code) ?? [null, null];
            if ($family !== null && ($out[$family] ?? 99) > $rank) {
                $out[$family] = $rank;
            }
        }
        return $out;
    };
    $familiesBefore = $best($before);
    $familiesAfter  = $best($after);
    $stricter = $milder = [];
    foreach ($familiesAfter as $family => $rank) {
        $was = $familiesBefore[$family] ?? null;
        if ($was === null) {
            $stricter[] = $family . ' (new)';
        } elseif ($rank < $was) {
            $stricter[] = $family . ' (more severe)';
        }
    }
    foreach ($familiesBefore as $family => $rank) {
        $now = $familiesAfter[$family] ?? null;
        if ($now === null) {
            $milder[] = $family . ' (gone)';
        } elseif ($now > $rank) {
            $milder[] = $family . ' (less severe)';
        }
    }
    // Codes that belong to no family at all.
    foreach (array_diff($after, $before) as $code) {
        if ($familyOf($code) === null) {
            $stricter[] = $code . ' (new)';
        }
    }
    foreach (array_diff($before, $after) as $code) {
        if ($familyOf($code) === null) {
            $milder[] = $code . ' (gone)';
        }
    }
    $stricter = array_values(array_unique($stricter));
    $milder   = array_values(array_unique($milder));
    sort($stricter);
    sort($milder);
    return [
        'direction' => match (true) {
            $stricter !== [] && $milder !== [] => 'Stricter and milder',
            $stricter !== []                   => 'Stricter',
            $milder !== []                     => 'Milder',
            default                            => 'Other',
        },
        'stricter' => $stricter,
        'milder'   => $milder,
    ];
};

/** Why a class is on the sheet: its source, amount and the ingredients behind it. */
$reasonsFor = static function (array $hazardResult, array $composition, array $wantedCodes): array {
    if ($wantedCodes === []) {
        return [];   // nothing was added or taken away on this side
    }
    $names = [];
    foreach ($composition as $component) {
        $cas = trim((string) ($component['cas_number'] ?? ''));
        if ($cas !== '') {
            $names[$cas] = trim((string) ($component['chemical_name'] ?? ''));
        }
    }
    $wanted = array_flip(array_map('strtoupper', $wantedCodes));
    $out    = [];
    foreach ($hazardResult['hazard_classes'] ?? [] as $class) {
        $codes = array_map('strtoupper', array_map('strval', (array) ($class['h_codes'] ?? [])));
        if (array_intersect_key(array_flip($codes), $wanted) === []) {
            continue;
        }
        $who = [];
        if ((string) ($class['cas'] ?? '') === 'MIXTURE') {
            foreach ((array) ($class['contributors'] ?? []) as $cas) {
                $cas   = (string) $cas;
                $who[] = ($names[$cas] ?? '') !== '' ? $names[$cas] . ' (' . $cas . ')' : $cas;
            }
        } elseif (($class['chemical'] ?? '') !== '') {
            $who[] = (string) $class['chemical'] . (($class['cas'] ?? '') !== '' ? ' (' . $class['cas'] . ')' : '');
        }
        $amount = $class['concentration_pct'] ?? null;
        $cutoff = $class['cutoff_pct'] ?? null;
        $out[]  = implode('', [
            implode(', ', $codes) !== '' ? implode(', ', $codes) . ': ' : '',
            (string) ($class['class'] ?? ''), ' ', (string) ($class['category'] ?? ''),
            $amount !== null ? ', ' . HazardLimits::number((float) $amount) . ' %' : '',
            $cutoff !== null ? ' of ' . HazardLimits::number((float) $cutoff) . ' % needed' : '',
            $who !== [] ? ' — ' . implode('; ', array_slice($who, 0, 6)) . (count($who) > 6 ? ', ...' : '') : '',
        ]);
    }
    return $out;
};

/* ── the products ────────────────────────────────────────────────────── */

$db = Database::getInstance();

// private_label_items.raw_material_id arrived with migration 077.
$rmLabels = PrivateLabelItem::hasRawMaterialColumn($db);

$finishedGoods = $db->fetchAll(
    "SELECT fg.id, fg.product_code AS code, fg.description AS name,
            (SELECT COUNT(DISTINCT a.customer_code_base) FROM aliases a WHERE a.internal_code_base = fg.product_code) AS aliases,
            (SELECT COUNT(*) FROM private_label_items i WHERE i.finished_good_id = fg.id AND i.is_active = 1) AS labels
       FROM finished_goods fg
      WHERE fg.is_active = 1
        AND EXISTS (SELECT 1 FROM formulas f WHERE f.finished_good_id = fg.id AND f.is_current = 1)
      ORDER BY fg.product_code"
);
// The same raw materials the bulk publish planner treats as resale items
// (BulkPublishController::computeEligibleResaleItems): the alias
// representative for its base, one marked resale, or one with a published
// resale sheet. Anything else never gets a sheet of its own, so a change to it
// would be a row nobody can act on.
$rawMaterials = $db->fetchAll(
    'SELECT rm.id, rm.internal_code AS code, rm.supplier_product_name AS name,
            (SELECT COUNT(DISTINCT a.customer_code_base) FROM aliases a WHERE a.internal_code_base = rm.internal_code) AS aliases,
            ' . ($rmLabels ? '(SELECT COUNT(*) FROM private_label_items i WHERE i.raw_material_id = rm.id AND i.is_active = 1)' : '0') . ' AS labels
       FROM raw_materials rm
      WHERE ' . RawMaterial::sqlNeedsSds('rm') . '
        AND (EXISTS (SELECT 1 FROM aliases a WHERE a.internal_code_base = SUBSTRING_INDEX(rm.internal_code, \'-\', 1)
                      AND rm.id = (SELECT MIN(r2.id) FROM raw_materials r2
                                    WHERE SUBSTRING_INDEX(r2.internal_code, \'-\', 1) = SUBSTRING_INDEX(rm.internal_code, \'-\', 1)))
             ' . (RawMaterial::hasIsResaleColumn($db) ? 'OR rm.is_resale = 1' : '') . '
             OR EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.raw_material_id = rm.id AND sv.alias_id IS NULL
                         AND sv.finished_good_id IS NULL AND sv.status = \'published\' AND sv.is_deleted = 0)
             ' . ($rmLabels
                // a raw material a private label item is made from has a sheet
                // of its own through that item, so a change to it is read too
                ? 'OR EXISTS (SELECT 1 FROM private_label_items i WHERE i.raw_material_id = rm.id AND i.is_active = 1)'
                : '') . ')
        AND NOT EXISTS (SELECT 1 FROM finished_goods fg INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                         WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, \'-\', 1))
      ORDER BY rm.internal_code'
);

// Ingredients whose hazard data is on file more than once (the refresh fault
// fixed in PubChemConnector on 2026-12-29). Until an old copy is taken out of
// use, every copy counts again toward the percentage limits, so the product
// looks MORE hazardous than it is. The OSHA limits count each ingredient once,
// so for these products part of the change is that over-counting going away.
$doubled = [];
foreach ($db->fetchAll(
    'SELECT r.cas_number, r.source_name, COUNT(*) AS copies FROM hazard_source_records r
      WHERE r.is_current = 1
        AND EXISTS (SELECT 1 FROM hazard_classifications c WHERE c.hazard_source_record_id = r.id)
      GROUP BY r.cas_number, r.source_name HAVING copies > 1'
) as $row) {
    $cas = (string) $row['cas_number'];
    $doubled[$cas] = ($doubled[$cas] ?? 0) + (int) $row['copies'] - 1;   // extra copies, over every source
}
if ($doubled !== []) {
    $say(sprintf('%d ingredients have their hazard data on file more than once; the products using them are marked.', count($doubled)));
}

// With --limit, take some of each kind: a quick run has to exercise the resale
// sheets as well, not only the finished goods.
if ($limit !== null) {
    $share         = (int) max(1, round($limit * count($rawMaterials) / max(1, count($finishedGoods) + count($rawMaterials))));
    $rawMaterials  = array_slice($rawMaterials, 0, $share);
    $finishedGoods = array_slice($finishedGoods, 0, max(0, $limit - count($rawMaterials)));
}

$products = [];
foreach ($finishedGoods as $row) {
    $products[] = ['type' => 'Product', 'row' => $row];
}
foreach ($rawMaterials as $row) {
    $products[] = ['type' => 'Resale raw material', 'row' => $row];
}

$say('Checking ' . count($products) . ' products with both sets of limits. Nothing is changed.');
$say('');

/* ── run ─────────────────────────────────────────────────────────────── */

$before = HazardLimits::before();
$after  = HazardLimits::osha();

$rows      = [];
$counts    = ['Stricter' => 0, 'Stricter and milder' => 0, 'Milder' => 0, 'Other' => 0];
$byHazard  = [];
$errors    = 0;
$started   = microtime(true);

foreach ($products as $index => $product) {
    $row  = $product['row'];
    $id   = (int) $row['id'];
    $code = (string) $row['code'];

    if (!$quiet && $index > 0 && $index % 25 === 0) {
        printf("  %d of %d ...\n", $index, count($products));
    }

    $compute = static function (HazardLimits $limits) use ($product, $id): array {
        return HazardLimits::using($limits, static function () use ($product, $id): array {
            $generator = new SDSGenerator();
            return $product['type'] === 'Product'
                ? $generator->computeBase($id)
                : $generator->computeBaseForResaleRawMaterial($id);
        });
    };

    try {
        $baseBefore = $compute($before);
        $baseAfter  = $compute($after);
    } catch (\Throwable $e) {
        $errors++;
        $rows[] = [
            $product['type'], $code, (string) ($row['name'] ?? ''), 'Could not check', '', '', '', '', '', '',
            $e->getMessage(), '', (string) (int) $row['aliases'], (string) (int) $row['labels'],
        ];
        continue;
    }

    $hazardBefore = $baseBefore['hazardResult'];
    $hazardAfter  = $baseAfter['hazardResult'];
    $codesBefore  = $codesOf($hazardBefore);
    $codesAfter   = $codesOf($hazardAfter);

    $signalBefore = (string) ($hazardBefore['signal_word'] ?? '');
    $signalAfter  = (string) ($hazardAfter['signal_word'] ?? '');
    $pictBefore   = implode(', ', (array) ($hazardBefore['pictograms'] ?? []));
    $pictAfter    = implode(', ', (array) ($hazardAfter['pictograms'] ?? []));

    // Worked out the same way Section 14 does, from the flash point the engine
    // classified with. A Section 14 line typed for the product wins over this on
    // the sheet itself, so the column says "worked out".
    $transport = static function (array $base): string {
        try {
            $flammability = $base['hazardResult']['flammability'] ?? [];
            $result = TransportClassifier::classify([
                'flash_point_c'            => $flammability['flash_point_c'] ?? ($base['calcResult']['formula_props']['flash_point_c'] ?? null),
                'flash_point_greater_than' => (bool) ($flammability['flash_point_greater_than'] ?? false),
                'boiling_point_c'          => $flammability['boiling_point_c'] ?? ($base['calcResult']['formula_props']['boiling_point_c'] ?? null),
                'h_codes'         => array_map(static fn (array $s): string => (string) ($s['code'] ?? ''), $base['hazardResult']['h_statements'] ?? []),
                'hazard_classes'  => $base['hazardResult']['hazard_classes'] ?? [],
                'cas_h_codes'     => TransportClassifier::casHCodeMap($base['hazardResult']),
                'composition'     => $base['calcResult']['composition'] ?? [],
                'physical_state'  => (string) ($base['fg']['physical_state'] ?? ''),
                'product_type'    => $base['fg']['transport_product_type'] ?? null,
                'description'     => (string) ($base['fg']['description'] ?? ''),
            ]);
            return match ($result['status']) {
                TransportClassifier::STATUS_REGULATED => trim($result['un_number'] . ' class ' . $result['hazard_class'] . ' PG ' . $result['packing_group']),
                TransportClassifier::STATUS_NOT_REGULATED => 'not regulated',
                // Not the same as unregulated: this one stops the SDS being published.
                default => 'cannot be worked out - publishing is blocked (' . (string) ($result['reason'] ?? '') . ')',
            };
        } catch (\Throwable $e) {
            return '';
        }
    };
    $transportBefore = $transport($baseBefore);
    $transportAfter  = $transport($baseAfter);

    // Which ingredients Section 3 and Section 12 name, and the precautionary
    // advice: these print on the sheet too, so a change to them is a change.
    // Section 3 lists an ingredient only at 0.1 % or more, so compare what it
    // would really print, not every CAS the engine marked.
    $atLeast = [];
    foreach ($baseAfter['calcResult']['composition'] ?? [] as $component) {
        $casKey = trim((string) ($component['cas_number'] ?? ''));
        if ($casKey !== '' && (float) ($component['concentration_pct'] ?? 0) >= 0.1) {
            $atLeast[$casKey] = true;
        }
    }
    $listedBefore = array_values(array_intersect(array_map('strval', (array) ($hazardBefore['hazardous_cas'] ?? [])), array_keys($atLeast)));
    $listedAfter  = array_values(array_intersect(array_map('strval', (array) ($hazardAfter['hazardous_cas'] ?? [])), array_keys($atLeast)));
    sort($listedBefore);
    sort($listedAfter);
    $pBefore = array_map(static fn (array $s): string => (string) ($s['code'] ?? ''), $hazardBefore['p_statements'] ?? []);
    $pAfter  = array_map(static fn (array $s): string => (string) ($s['code'] ?? ''), $hazardAfter['p_statements'] ?? []);
    sort($pBefore);
    sort($pAfter);

    if ($codesBefore === $codesAfter && $signalBefore === $signalAfter
        && $pictBefore === $pictAfter && $transportBefore === $transportAfter
        && $listedBefore === $listedAfter && $pBefore === $pAfter) {
        continue;   // this product's SDS comes out the same
    }

    $change = $compareCodes($codesBefore, $codesAfter);
    $names  = [];
    foreach ($baseAfter['calcResult']['composition'] ?? [] as $component) {
        $casKey = trim((string) ($component['cas_number'] ?? ''));
        if ($casKey !== '') {
            $names[$casKey] = trim((string) ($component['chemical_name'] ?? '')) ?: $casKey;
        }
    }
    $named = static fn (array $casList): string => implode(', ', array_map(
        static fn (string $c): string => ($names[$c] ?? $c) . ' (' . $c . ')',
        array_slice($casList, 0, 8)
    )) . (count($casList) > 8 ? ', ...' : '');
    $ingredientChange = trim(
        (array_diff($listedAfter, $listedBefore) !== [] ? 'now named: ' . $named(array_values(array_diff($listedAfter, $listedBefore))) : '')
        . (array_diff($listedBefore, $listedAfter) !== [] ? "\nno longer named: " . $named(array_values(array_diff($listedBefore, $listedAfter))) : '')
    );
    if (array_diff($listedAfter, $listedBefore) !== []) {
        // Naming an ingredient that was not named before is stricter, whatever
        // else moved — it must not be filtered out by --only=stricter.
        $change['stricter'][] = 'ingredients named';
        $change['direction']  = $change['milder'] !== [] ? 'Stricter and milder' : 'Stricter';
    }
    if ($change['direction'] === 'Other') {
        // No statement changed, so the signal word, a pictogram or the
        // transport line did: a raised signal word is stricter.
        $change['direction'] = match (true) {
            (SIGNAL_RANK[$signalAfter] ?? 0) > (SIGNAL_RANK[$signalBefore] ?? 0) => 'Stricter',
            (SIGNAL_RANK[$signalAfter] ?? 0) < (SIGNAL_RANK[$signalBefore] ?? 0) => 'Milder',
            default                                                              => 'Other',
        };
    }
    if ($options['only'] === 'stricter' && !str_starts_with($change['direction'], 'Stricter')) {
        continue;
    }
    $counts[$change['direction']]++;
    foreach ($change['stricter'] as $what) {
        $byHazard[$what] = ($byHazard[$what] ?? 0) + 1;
    }

    $composition = $baseAfter['calcResult']['composition'] ?? [];
    $copies      = [];
    foreach ($composition as $component) {
        $cas = trim((string) ($component['cas_number'] ?? ''));
        if ($cas !== '' && isset($doubled[$cas])) {
            $copies[] = trim((string) ($component['chemical_name'] ?? '')) . ' (' . $cas . '): '
                . $doubled[$cas] . ' extra ' . ($doubled[$cas] === 1 ? 'copy' : 'copies');
        }
    }
    $reasons     = array_merge(
        $reasonsFor($hazardAfter, $composition, array_values(array_diff($codesAfter, $codesBefore))),
        array_map(
            static fn (string $line): string => 'was: ' . $line,
            $reasonsFor($hazardBefore, $composition, array_values(array_diff($codesBefore, $codesAfter)))
        )
    );

    $rows[] = [
        $product['type'],
        $code,
        (string) ($row['name'] ?? ''),
        $change['direction'],
        implode(', ', $change['stricter']),
        implode(', ', $change['milder']),
        implode(' ', $codesBefore) . "\n->\n" . implode(' ', $codesAfter),
        ($signalBefore ?: 'none') . ' -> ' . ($signalAfter ?: 'none')
            . ($pictBefore !== $pictAfter ? "\n" . ($pictBefore ?: 'no pictogram') . ' -> ' . ($pictAfter ?: 'no pictogram') : ''),
        $transportBefore === $transportAfter ? '' : $transportBefore . ' -> ' . $transportAfter,
        $ingredientChange,
        implode("\n", $reasons),
        implode("\n", $copies),
        (string) (int) $row['aliases'],
        (string) (int) $row['labels'],
    ];
}

/* ── the spreadsheet ─────────────────────────────────────────────────── */

// What gets stricter first: that is what the owner reads first.
$order = ['Stricter' => 0, 'Stricter and milder' => 1, 'Milder' => 2, 'Other' => 3, 'Could not check' => 4];
usort($rows, static function (array $a, array $b) use ($order): int {
    return [$order[$a[3]] ?? 9, $a[0], $a[1]] <=> [$order[$b[3]] ?? 9, $b[0], $b[1]];
});

$headers = [
    'What', 'Code', 'Name', 'Change', 'Stricter', 'Milder',
    'Hazard statements now -> with the OSHA limits', 'Signal word and pictograms',
    'Transport (worked out; a typed Section 14 wins)', 'Ingredients named in Section 3',
    'Why', 'Ingredient data on file twice', 'Alias sheets', 'Private label items',
];
$widths = [18, 20, 34, 18, 26, 26, 30, 26, 30, 40, 60, 30, 12, 12];

try {
    XlsxWriter::write($outPath, 'Hazard limits', $headers, $rows, $widths);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Could not write the spreadsheet: ' . $e->getMessage() . "\n");
    exit(1);
}

/* ── summary ─────────────────────────────────────────────────────────── */

arsort($byHazard);
$say('');
$say('=== What would change ===');
$say(sprintf('Products checked:        %d', count($products)));
if ($options['only'] === 'stricter') {
    $say('Only what gets stricter was kept (--only=stricter), so the other counts read 0.');
}
$say(sprintf('Stricter:                %d', $counts['Stricter']));
$say(sprintf('Stricter and milder:     %d', $counts['Stricter and milder']));
$say(sprintf('Milder:                  %d', $counts['Milder']));
$say(sprintf('Other (wording only):    %d', $counts['Other']));
$say(sprintf('Could not be checked:    %d', $errors));
$withCopies = 0;
foreach ($rows as $reportRow) {
    $withCopies += ($reportRow[11] ?? '') !== '' ? 1 : 0;
}
if ($withCopies > 0) {
    $say('');
    $say(sprintf('%d of them use an ingredient whose data is on file more than once.', $withCopies));
    $say('For those, part of the change is that the same ingredient stops being counted twice.');
}
if ($byHazard !== []) {
    $say('');
    $say('Hazards added or made more severe:');
    foreach ($byHazard as $what => $n) {
        $say(sprintf('  %-34s %d product%s', $what, $n, $n === 1 ? '' : 's'));
    }
}
$say('');
$say('Spreadsheet: ' . $outPath);
$say(sprintf('Took %.1f seconds. Nothing was changed: no SDS, no label, no setting.', microtime(true) - $started));

exit($errors > 0 ? 2 : 0);
