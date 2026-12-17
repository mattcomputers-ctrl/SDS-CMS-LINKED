#!/usr/bin/env php
<?php
/**
 * CMS import: pack sizes of products that are not finished goods, and the
 * formula-recipe rule (DB-free, no CMS connection; owner, 2026-12-16).
 *
 * Sync errors before this change:
 *   Formula for E6143: raw material 'E4846-50' not found.
 *   Formula for E6143: Formula lines must total 100%. Current total: 99.1000%.
 *   Formula for E6288: raw material 'E1062-1G' not found.
 *   Formula for E6288: Formula lines must total 100%. Current total: 60.9000%.
 * E4846-50 and E1062-1G are pack sizes (pack recipes) of the Resale items
 * E4846-3G and E1062, which are not finished goods. A pack line now
 * stands for its contents: the pack recipe's lines that are not
 * Packaging, when they total 100%.
 *
 * Owner: "A dotless recipe is in error. It was a data entry error by a
 * human, but we cannot change a recipe number once it has been created
 * so it's stuck in the system forever." (E1325, recipe number E1325.)
 * A recipe is a formula recipe when its number has a dot OR the item
 * code has no pack extension.
 *
 * Fixtures are real CMS rows (CMS.dbo.Item / Recipe / RecipeDetail /
 * GLGroup, read 2026-12-16; QtyReqd is a float column, the values below
 * are its exact doubles).
 *
 * Checks:
 *   a. isFormulaRecipe() / formulaRecipeSql() / isFinishedGoodIngredient();
 *      getAvailableItems() and the check script use the rule;
 *   b. planFormulaLines(): E6143, E6288, E6098 resolve their pack lines to
 *      the Resale raw materials (0.9% / 39.1% / 47.5%); E1325's formula;
 *      a finished-good pack size (3UC47111-3G) unchanged; recipes without
 *      pack contents give exactly the lines the old code gave;
 *   c. packaging dropped; contents not totalling 100% (one error, no
 *      lines), also just outside the 1e-6 tolerance, and float noise
 *      inside it resolving; nested pack; cycle; depth limit; rounding (pieces total
 *      exactly the line, the remainder on the largest piece, never a
 *      negative piece);
 *   d. planRecipeScan(): Phase 2 / preview candidates; their raw
 *      materials are exactly what Phase 3 needs;
 *   e. preview() and Phases 1-3 of import() run on a fake CMS and a fake
 *      database: preview's raw material lists match what Phase 2 creates
 *      and maps, and Phase 3 builds the expected formulas;
 *   f. a new item whose formula fails is tried again by the next sync
 *      (its import-log recipe number is cleared); a revised one keeps
 *      its old recipe number.
 *
 * Run:
 *   php tests/Services/CMSImportPackContentTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Core\Database;
use SDS\Services\CMSDatabase;
use SDS\Services\CMSImportService as CIS;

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

function fn_body(string $src, string $signature): string
{
    preg_match('/' . preg_quote($signature, '/') . '.*?\R    }\R/s', $src, $m);
    return $m[0] ?? '';
}

/* ------------------------------------------------------------------
 *  Real CMS rows
 * ----------------------------------------------------------------*/

/** One getRecipeIngredients() row. */
function ing(int $rd, ?int $line, float $qty, int $pk, string $code, string $desc, ?int $costingRecipe, ?string $recipeNumber, ?string $gl): array
{
    return [
        'RecipeDetail'              => $rd,
        'Line'                      => $line,
        'QtyReqd'                   => $qty,
        'ingredient_item_pk'        => $pk,
        'ingredient_code'           => $code,
        'ingredient_description'    => $desc,
        'ingredient_costing_recipe' => $costingRecipe,
        'ingredient_recipe_number'  => $recipeNumber,
        'ingredient_gl_group'       => $gl,
    ];
}

// recipe pk => UI lines (ORDER BY Line)
$RECIPES = [
    // E6143 (PULSE UV PANTONE 108 YELLOW), recipe E6143.03
    22485 => [
        ing(306931, 1, 0.4510000001, 122481, '3UC47111-3G', 'NEW-GEN XLT TRANS WHITE CLEAR (30 LB)', 20628, '3UC47111-3G', 'Finished Good'),
        ing(306932, 2, 0.04, 101281, '4UC0955', 'UV MAX WAX COMPOUND', 18815, '4UC0955.05', 'Intermediate'),
        ing(306933, 3, 0.5, 123389, '2UY0658-3G', 'LED MIXING YELLOW (30 LB)', 21565, '2UY0658-3G', 'Finished Good'),
        ing(306934, 4, 0.0089999999, 110906, 'E4846-50', 'ARROWSTAR UV 7700 BLENDING WARM RED (5 LB)', 9928, 'E4846-50', 'Finished Good'),
    ],
    // E6288 (O/S S/F PRIMASET FR SW 6205 COMFORT GRAY), recipe E6288.03
    23034 => [
        ing(311332, 1, 0.31, 101268, '3AC3200', 'NO WAX / NO DRIER EXTENDER', 18315, '3AC3200.05', 'Intermediate'),
        ing(311333, 2, 0.3910000001, 102207, 'E1062-1G', 'DULL OVERPRINT VARNISH (8 LB)', 1905, 'E1062-1G', 'Finished Good'),
        ing(311334, 3, 0.04, 108604, 'CPC0104', 'POLYETHYLENE COMPOUND', null, null, 'Raw Material'),
        ing(311335, 4, 0.2, 123404, '2JW0100-3G', 'O/S OPAQUE WHITE (50 LB)', 21580, '2JW0100-3G', 'Finished Good'),
        ing(311336, 5, 0.013, 119583, 'FLY1502', 'SOYA YELLOW 154 FLUSH', null, null, 'Raw Material'),
        ing(311337, 6, 0.01, 101257, '2AG0100', 'NO WAX / NO DRIER PANTONE GREEN', 17950, '2AG0100.08', 'Intermediate'),
        ing(311338, 7, 0.016, 101258, '2AK0100', 'NO WAX / NO DRIER PANTONE NEUTRAL BLACK', 17694, '2AK0100.05', 'Intermediate'),
        ing(311339, 8, 0.02, 101270, '5AC0300', 'TWO WAY DRIER', 16607, '5AC0300.03', 'Intermediate'),
    ],
    // E6098 (HARD DRY MATTE OVERPRINT VARNISH), recipe E6098.01
    10214 => [
        ing(137667, 1, 0.4750000001, 101269, '3AC3500', 'PLASTIC EXTENDER', 17688, '3AC3500.04', 'Intermediate'),
        ing(137668, 2, 0.4750000001, 102207, 'E1062-1G', 'DULL OVERPRINT VARNISH (8 LB)', 1905, 'E1062-1G', 'Finished Good'),
        ing(137669, 3, 0.0350000001, 100834, 'VEC3600', 'LINSEED OIL', null, null, 'Raw Material'),
        ing(137670, 4, 0.0150000001, 101270, '5AC0300', 'TWO WAY DRIER', 16607, '5AC0300.03', 'Intermediate'),
    ],
    // E1325 (O/S S/F PRIMASTAR PANTONE 876 GOLD), the dotless recipe E1325
    2608 => [
        ing(32164, 1, 0.95, 101034, 'E1020-53', 'METALSTAR SUPER GLOSS 07-4874 GOLD', null, null, 'Resale'),
        ing(32165, 2, 0.0419999999, 100851, 'FLR0802', '100% SOLIDS 268 YS NAPTHOL FLUSH', null, null, 'Raw Material'),
        ing(32166, 3, 0.0080000001, 101258, '2AK0100', 'NO WAX / NO DRIER PANTONE NEUTRAL BLACK', 17694, '2AK0100.05', 'Intermediate'),
    ],
    // Pack recipes (Line is NULL on pack recipe lines in CMS)
    9928 => [   // E4846-50 = the Resale item E4846-3G in a 5 lb can
        ing(182772, null, 0.215, 111075, '5LBPT', '5LB PLASTIC TALL SLIP COVER CAN W/LID', null, null, 'Packaging'),
        ing(182773, null, 1.0, 103474, 'E4846-3G', 'ARROWSTAR UV 7700 BLENDING WARM RED', null, null, 'Resale'),
    ],
    1905 => [   // E1062-1G = the Resale item E1062 in a 1 gallon pail
        ing(294188, null, 0.143, 101197, '1GP', '1 GALLON BLACK PLASTIC PAIL', null, null, 'Packaging'),
        ing(294189, null, 0.143, 101198, '1GP LID', '1 GALLON PLASTIC TEAR TAB LID (BLACK)', null, null, 'Packaging'),
        ing(294190, null, 1.0, 101025, 'E1062', '(DISCONTINUED - WHEN INVENTORY IS CONSUMED MOVE TO VEC3803) DULL PTFE FREE OPV', null, null, 'Resale'),
    ],
    20628 => [  // 3UC47111-3G = the finished good 3UC47111 in a 3.5 gallon pail
        ing(289250, null, 0.04, 101208, '3.5GP', '3.5 GALLON BLACK PLASTIC PAIL TALL', null, null, 'Packaging'),
        ing(289251, null, 0.04, 101209, '3.5GP LID', '3.5 GALLON BLACK PLASTIC TEAR TAB COVER', null, null, 'Packaging'),
        ing(289252, null, 1.0, 113541, '3UC47111', 'NEW-GEN XLT TRANS WHITE CLEAR', 21348, '3UC47111.06', 'Intermediate'),
    ],
    21565 => [  // 2UY0658-3G
        ing(299558, null, 0.04, 101208, '3.5GP', '3.5 GALLON BLACK PLASTIC PAIL TALL', null, null, 'Packaging'),
        ing(299559, null, 0.04, 101209, '3.5GP LID', '3.5 GALLON BLACK PLASTIC TEAR TAB COVER', null, null, 'Packaging'),
        ing(299560, null, 1.0, 101290, '2UY0658', 'LED MIXING YELLOW', 19858, '2UY0658.15', 'Intermediate'),
    ],
    2607 => [   // E1325-50 = E1325 in a 5 lb can
        ing(170072, null, 0.215, 111075, '5LBPT', '5LB PLASTIC TALL SLIP COVER CAN W/LID', null, null, 'Packaging'),
        ing(170073, null, 1.0, 103317, 'E1325', 'O/S S/F PRIMASTAR PANTONE 876 GOLD', 2608, 'E1325', 'Finished Good'),
    ],
    // Formula recipes without pack contents (same item on two lines is common in CMS: 992 recipes, 1,014 repeated items)
    20077 => [  // 2JW0100.10
        ing(282771, 1, 0.3, 107853, 'VEC0507', '#7 BODY LINSEED ALKYD', null, null, 'Raw Material'),
        ing(282772, 2, 0.07, 100837, 'VEC4300', 'SOYBEAN OIL 25-1300', null, null, 'Raw Material'),
        ing(282773, 3, 0.62, 101129, 'PGW0103', 'BILLIONS TR-52 TITANIUM DIOXIDE', null, null, 'Raw Material'),
        ing(282774, 4, 0.01, 100837, 'VEC4300', 'SOYBEAN OIL 25-1300', null, null, 'Raw Material'),
    ],
    18315 => [  // 3AC3200.05
        ing(264265, 1, 0.4849999999, 101255, 'VEC3218', 'HIGH SOLIDS FF VARNISH', null, null, 'Raw Material'),
        ing(264266, 2, 0.4550000001, 101256, 'VEC3217', 'HIGH SOLIDS QS GEL VARNISH', null, null, 'Raw Material'),
        ing(264267, 3, 0.0010000001, 119445, 'REC0512', '25% BHT ANTI OXIDANT', null, null, 'Raw Material'),
        ing(264268, 4, 0.0489999999, 100837, 'VEC4300', 'SOYBEAN OIL 25-1300', null, null, 'Raw Material'),
        ing(264269, 5, 0.01, 100837, 'VEC4300', 'SOYBEAN OIL 25-1300', null, null, 'Raw Material'),
    ],
    15172 => [  // E2666.03: the Resale item E1062 used directly
        ing(228664, 1, 0.48, 101025, 'E1062', '(DISCONTINUED - WHEN INVENTORY IS CONSUMED MOVE TO VEC3803) DULL PTFE FREE OPV', null, null, 'Resale'),
        ing(228665, 2, 0.5050000001, 100835, 'VEC3802', 'S/F PTFE FREE GLOSS W/T OVERPRINT VARNISH', null, null, 'Raw Material'),
        ing(228666, 3, 0.01, 117230, '9AC0505', 'HARD DRY COMPOUND', 15939, '9AC0505.02', 'Intermediate'),
        ing(228667, 4, 0.0050000001, 101270, '5AC0300', 'TWO WAY DRIER', 16607, '5AC0300.03', 'Intermediate'),
    ],
];

// getAvailableItems() rows (CMS), by item code
$ITEMS = [
    ['cms_item_pk' => 101257, 'ItemCode' => '2AG0100',  'Description' => 'NO WAX / NO DRIER PANTONE GREEN',           'cms_recipe_pk' => 17950, 'RecipeNumber' => '2AG0100.08',  'ingredient_count' => 6],
    ['cms_item_pk' => 101258, 'ItemCode' => '2AK0100',  'Description' => 'NO WAX / NO DRIER PANTONE NEUTRAL BLACK',   'cms_recipe_pk' => 17694, 'RecipeNumber' => '2AK0100.05',  'ingredient_count' => 6],
    ['cms_item_pk' => 101267, 'ItemCode' => '2JW0100',  'Description' => 'O/S OPAQUE WHITE',                          'cms_recipe_pk' => 20077, 'RecipeNumber' => '2JW0100.10',  'ingredient_count' => 4],
    ['cms_item_pk' => 101290, 'ItemCode' => '2UY0658',  'Description' => 'LED MIXING YELLOW',                         'cms_recipe_pk' => 19858, 'RecipeNumber' => '2UY0658.15',  'ingredient_count' => 14],
    ['cms_item_pk' => 101268, 'ItemCode' => '3AC3200',  'Description' => 'NO WAX / NO DRIER EXTENDER',                'cms_recipe_pk' => 18315, 'RecipeNumber' => '3AC3200.05',  'ingredient_count' => 5],
    ['cms_item_pk' => 101269, 'ItemCode' => '3AC3500',  'Description' => 'PLASTIC EXTENDER',                          'cms_recipe_pk' => 17688, 'RecipeNumber' => '3AC3500.04',  'ingredient_count' => 4],
    ['cms_item_pk' => 113541, 'ItemCode' => '3UC47111', 'Description' => 'NEW-GEN XLT TRANS WHITE CLEAR',             'cms_recipe_pk' => 21348, 'RecipeNumber' => '3UC47111.06', 'ingredient_count' => 12],
    ['cms_item_pk' => 101281, 'ItemCode' => '4UC0955',  'Description' => 'UV MAX WAX COMPOUND',                       'cms_recipe_pk' => 18815, 'RecipeNumber' => '4UC0955.05',  'ingredient_count' => 4],
    ['cms_item_pk' => 101270, 'ItemCode' => '5AC0300',  'Description' => 'TWO WAY DRIER',                             'cms_recipe_pk' => 16607, 'RecipeNumber' => '5AC0300.03',  'ingredient_count' => 2],
    ['cms_item_pk' => 117230, 'ItemCode' => '9AC0505',  'Description' => 'HARD DRY COMPOUND',                         'cms_recipe_pk' => 15939, 'RecipeNumber' => '9AC0505.02',  'ingredient_count' => 3],
    ['cms_item_pk' => 103317, 'ItemCode' => 'E1325',    'Description' => 'O/S S/F PRIMASTAR PANTONE 876 GOLD',        'cms_recipe_pk' => 2608,  'RecipeNumber' => 'E1325',       'ingredient_count' => 3],
    // A pack recipe the SQL filter leaves out; the PHP rule must drop it too.
    ['cms_item_pk' => 103318, 'ItemCode' => 'E1325-50', 'Description' => 'O/S S/F PRIMASTAR PANTONE 876 GOLD (5 LB)', 'cms_recipe_pk' => 2607,  'RecipeNumber' => 'E1325-50',    'ingredient_count' => 2],
    ['cms_item_pk' => 101461, 'ItemCode' => 'E2666',    'Description' => 'SATIN OVERPRINT VARNISH',                   'cms_recipe_pk' => 15172, 'RecipeNumber' => 'E2666.03',    'ingredient_count' => 4],
    ['cms_item_pk' => 111315, 'ItemCode' => 'E6098',    'Description' => 'HARD DRY MATTE OVERPRINT VARNISH',          'cms_recipe_pk' => 10214, 'RecipeNumber' => 'E6098.01',    'ingredient_count' => 4],
    ['cms_item_pk' => 111519, 'ItemCode' => 'E6143',    'Description' => 'PULSE UV PANTONE 108 YELLOW',               'cms_recipe_pk' => 22485, 'RecipeNumber' => 'E6143.03',    'ingredient_count' => 4],
    ['cms_item_pk' => 112144, 'ItemCode' => 'E6288',    'Description' => 'O/S S/F PRIMASET FR SW 6205 COMFORT GRAY',  'cms_recipe_pk' => 23034, 'RecipeNumber' => 'E6288.03',    'ingredient_count' => 8],
];

// glGroupRawMaterialSql() rows for the items in the fixtures
$GL_ROWS = [
    ['ItemCode' => 'E1020-53', 'Description' => 'METALSTAR SUPER GLOSS 07-4874 GOLD', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'E1062',    'Description' => '(DISCONTINUED - WHEN INVENTORY IS CONSUMED MOVE TO VEC3803) DULL PTFE FREE OPV', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'E4846-3G', 'Description' => 'ARROWSTAR UV 7700 BLENDING WARM RED', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'CPC0104',  'Description' => 'POLYETHYLENE COMPOUND', 'GLGroupName' => 'Raw Material'],
    ['ItemCode' => 'FLR0802',  'Description' => '100% SOLIDS 268 YS NAPTHOL FLUSH', 'GLGroupName' => 'Raw Material'],
    ['ItemCode' => 'FLY1502',  'Description' => 'SOYA YELLOW 154 FLUSH', 'GLGroupName' => 'Raw Material'],
    ['ItemCode' => 'VEC3600',  'Description' => 'LINSEED OIL', 'GLGroupName' => 'Raw Material'],
];

$recipeCalls = [];
$recipeLines = static function (int $pk) use (&$recipeCalls, $RECIPES): array {
    $recipeCalls[] = $pk;
    return $RECIPES[$pk] ?? [];
};

// Finished goods (Phase 1 map) and raw materials (Phase 2 map), made-up ids
$FG = ['E6143' => 1, 'E6288' => 2, 'E6098' => 3, 'E1325' => 4, 'E2666' => 5,
       '3UC47111' => 11, '2UY0658' => 12, '4UC0955' => 13, '3AC3200' => 14, '2JW0100' => 15,
       '2AG0100' => 16, '2AK0100' => 17, '5AC0300' => 18, '3AC3500' => 19, '9AC0505' => 20];
$RM = ['E4846-3G' => 101, 'E1062' => 102, 'E1020-53' => 103, 'FLR0802' => 104, 'CPC0104' => 105,
       'FLY1502' => 106, 'VEC3600' => 107, 'VEC0507' => 108, 'VEC4300' => 109, 'PGW0103' => 110,
       'VEC3218' => 111, 'VEC3217' => 112, 'REC0512' => 113, 'VEC3802' => 114];
$fgCode = array_flip($FG);
$rmCode = array_flip($RM);

/** Formula lines as readable rows: [type, code, pct, sort]. */
$show = static function (array $lines) use ($fgCode, $rmCode): array {
    return array_map(static fn(array $l): array => isset($l['raw_material_id'])
        ? ['RM', $rmCode[$l['raw_material_id']] ?? ('#' . $l['raw_material_id']), $l['pct'], $l['sort_order']]
        : ['FG', $fgCode[$l['finished_good_component_id']] ?? ('#' . $l['finished_good_component_id']), $l['pct'], $l['sort_order']], $lines);
};
$total = static fn(array $lines): float => round(array_sum(array_column($lines, 'pct')), 4);

/**
 * The formula lines the import built before this change (copy of the old
 * buildFormulaLines() with the old dotted rule), for the "unchanged" checks.
 */
$legacy = static function (string $code, array $ingredients, array $fgMap, array $rmMap): array {
    $lines = [];
    $errors = [];
    $sortOrder = 1;
    foreach ($ingredients as $ing) {
        $isSub = $ing['ingredient_costing_recipe'] !== null && str_contains($ing['ingredient_recipe_number'] ?? '', '.');
        $ingCode = $ing['ingredient_code'];
        $pct = round((float) $ing['QtyReqd'] * 100, 4);
        if ($isSub) {
            $subFgId = $fgMap[$ingCode] ?? null;
            if ($subFgId === null) {
                $errors[] = "Formula for {$code}: sub-component FG '{$ingCode}' not found.";
                continue;
            }
            $lines[] = ['finished_good_component_id' => $subFgId, 'pct' => $pct, 'sort_order' => $sortOrder++];
            continue;
        }
        $fgComponentId = $fgMap[$ingCode] ?? null;
        if ($fgComponentId === null) {
            $baseCode = strip_pack_extension($ingCode);
            if ($baseCode !== $ingCode) {
                $fgComponentId = $fgMap[$baseCode] ?? null;
            }
        }
        if ($fgComponentId !== null) {
            $lines[] = ['finished_good_component_id' => $fgComponentId, 'pct' => $pct, 'sort_order' => $sortOrder++];
            continue;
        }
        $rmId = $rmMap[$ingCode] ?? null;
        if ($rmId === null) {
            $errors[] = "Formula for {$code}: raw material '{$ingCode}' not found.";
            continue;
        }
        $lines[] = ['raw_material_id' => $rmId, 'pct' => $pct, 'sort_order' => $sortOrder++];
    }
    return ['lines' => $lines, 'errors' => $errors];
};

/* ------------------------------------------------------------------
 *  a. The formula-recipe rule
 * ----------------------------------------------------------------*/
echo "a. Formula recipes and pack recipes\n";
check(CIS::isFormulaRecipe('E6143', 'E6143.03'), 'E6143 / E6143.03: formula recipe (dot)');
check(CIS::isFormulaRecipe('E1325', 'E1325'), 'E1325 / E1325: formula recipe (no pack extension), the owner\'s dotless recipe');
check(!CIS::isFormulaRecipe('E4846-50', 'E4846-50'), 'E4846-50 / E4846-50: pack recipe');
check(!CIS::isFormulaRecipe('3UC47111-3G', '3UC47111-3G'), '3UC47111-3G: pack recipe');
check(!CIS::isFormulaRecipe('5545-1GT', '5545-1GT'), '5545-1GT: pack recipe');
check(CIS::isFormulaRecipe('5545-1GT', '5545.01'), 'a dotted recipe counts even on a dashed code');
check(preg_replace('/\s+/', ' ', CIS::formulaRecipeSql('i', 'r')) === "(r.RecipeNumber LIKE '%.%' OR i.ItemCode NOT LIKE '%-%')", 'SQL form of the rule', CIS::formulaRecipeSql('i', 'r'));
check(CIS::isFinishedGoodIngredient($RECIPES[2607][1]), 'E1325 as an ingredient (inside E1325-50) is a finished good sub-component');
check(CIS::isFinishedGoodIngredient($RECIPES[2608][2]), '2AK0100 (2AK0100.05, Intermediate) is a finished good sub-component');
check(!CIS::isFinishedGoodIngredient($RECIPES[22485][3]), 'E4846-50 is not a sub-component (pack recipe)');
check(!CIS::isFinishedGoodIngredient($RECIPES[2608][0]), 'E1020-53 (no costing recipe) is not a sub-component');

$src = (string) file_get_contents($basePath . '/src/Services/CMSImportService.php');
$gai = fn_body($src, 'public function getAvailableItems(');
check(str_contains($gai, "AND \" . self::formulaRecipeSql('i', 'r') . \"") && str_contains($gai, 'self::isFormulaRecipe('), 'getAvailableItems() selects and filters by the rule');
check(substr_count($src, "LIKE '%.%'") === 1, 'the dotted rule is written once (formulaRecipeSql)');
check(str_contains(fn_body($src, 'public static function isFinishedGoodIngredient('), 'self::isFormulaRecipe('), 'isFinishedGoodIngredient() uses the rule');
check(!preg_match("/str_contains\\(\\\$recipeNumber, '\\.'\\)/", $src), 'no other dot test on recipe numbers in the service');
$chk = (string) file_get_contents($basePath . '/scripts/cms-check-item.php');
check(str_contains($chk, 'CMSImportService::isFormulaRecipe(') && !str_contains($chk, "str_contains(\$recipeNum, '.')"), 'scripts/cms-check-item.php uses the rule');
$ri = preg_replace('/\s+/', ' ', fn_body($src, 'public function getRecipeIngredients('));
check(str_contains($ri, 'ing_g.Description AS ingredient_gl_group') && str_contains($ri, 'LEFT JOIN CMS.dbo.GLGroup ing_g ON ing_g.GLGroup = ing.GLGroup'), 'getRecipeIngredients() returns the line item\'s GL group');

/* ------------------------------------------------------------------
 *  b. Formula lines
 * ----------------------------------------------------------------*/
echo "\nb. Formula lines (Phase 3)\n";
$recipeCalls = [];
$p = CIS::planFormulaLines('E6143', $RECIPES[22485], $FG, $RM, $recipeLines);
check($p['error'] === null, 'E6143: no error', $p['error']);
check($show($p['lines']) === [['FG', '3UC47111', 45.1, 1], ['FG', '4UC0955', 4.0, 2], ['FG', '2UY0658', 50.0, 3], ['RM', 'E4846-3G', 0.9, 4]],
    'E6143: 3UC47111 45.1, 4UC0955 4, 2UY0658 50, E4846-3G 0.9 (the Resale item in E4846-50)', $show($p['lines']));
check($total($p['lines']) === 100.0, 'E6143 totals 100%', $total($p['lines']));
check($recipeCalls === [9928], 'only the E4846-50 pack recipe is read (3UC47111-3G and 2UY0658-3G resolve by base)', $recipeCalls);

$p = CIS::planFormulaLines('E6288', $RECIPES[23034], $FG, $RM, $recipeLines);
check($p['error'] === null, 'E6288: no error', $p['error']);
check($show($p['lines']) === [['FG', '3AC3200', 31.0, 1], ['RM', 'E1062', 39.1, 2], ['RM', 'CPC0104', 4.0, 3], ['FG', '2JW0100', 20.0, 4],
                              ['RM', 'FLY1502', 1.3, 5], ['FG', '2AG0100', 1.0, 6], ['FG', '2AK0100', 1.6, 7], ['FG', '5AC0300', 2.0, 8]],
    'E6288: E1062 39.1 (the Resale item in E1062-1G), the rest as before', $show($p['lines']));
check($total($p['lines']) === 100.0, 'E6288 totals 100%', $total($p['lines']));

$p = CIS::planFormulaLines('E6098', $RECIPES[10214], $FG, $RM, $recipeLines);
check($p['error'] === null && $show($p['lines']) === [['FG', '3AC3500', 47.5, 1], ['RM', 'E1062', 47.5, 2], ['RM', 'VEC3600', 3.5, 3], ['FG', '5AC0300', 1.5, 4]],
    'E6098: E1062 47.5 (E1062-1G at 0.475)', $p);
check($total($p['lines']) === 100.0, 'E6098 totals 100%', $total($p['lines']));

$p = CIS::planFormulaLines('E1325', $RECIPES[2608], $FG, $RM, $recipeLines);
check($p['error'] === null && $show($p['lines']) === [['RM', 'E1020-53', 95.0, 1], ['RM', 'FLR0802', 4.2, 2], ['FG', '2AK0100', 0.8, 3]],
    'E1325: E1020-53 95, FLR0802 4.2, 2AK0100 (finished good) 0.8', $p);

echo "\n   unchanged where there is no pack content\n";
foreach ([20077 => '2JW0100', 18315 => '3AC3200', 15172 => 'E2666'] as $pk => $code) {
    $new = CIS::planFormulaLines($code, $RECIPES[$pk], $FG, $RM, $recipeLines);
    $old = $legacy($code, $RECIPES[$pk], $FG, $RM);
    check($new['error'] === null && $new['lines'] === $old['lines'], "{$code}: exactly the old lines (duplicate VEC4300 lines kept)", [$show($new['lines']), $show($old['lines'])]);
}
$synthetic = [$RECIPES[22485][0], $RECIPES[22485][2], $RECIPES[23034][2], $RECIPES[23034][3], $RECIPES[23034][2]];
$new = CIS::planFormulaLines('X', $synthetic, $FG, $RM, $recipeLines);
$old = $legacy('X', $synthetic, $FG, $RM);
check($new['lines'] === $old['lines'], 'finished-good pack sizes (3UC47111-3G, 2UY0658-3G, 2JW0100-3G) and repeated lines: old lines', [$show($new['lines']), $show($old['lines'])]);
check($new['lines'][0]['finished_good_component_id'] === 11 && $new['lines'][0]['pct'] === 45.1, '3UC47111-3G -> finished good 3UC47111 at round(QtyReqd x 100, 4)', $new['lines'][0]);

echo "\n   what the old code did with these recipes\n";
$old = $legacy('E6143', $RECIPES[22485], $FG, $RM);
check($old['errors'] === ["Formula for E6143: raw material 'E4846-50' not found."] && $total($old['lines']) === 99.1, 'old: E6143 lost E4846-50 (99.1% left: the owner\'s error)', $old);
$old = $legacy('E6288', $RECIPES[23034], $FG, $RM);
check($total($old['lines']) === 60.9, 'old: E6288 lost E1062-1G (60.9% left)', $total($old['lines']));

echo "\n   errors: one per recipe, no formula\n";
$rmNoE1062 = $RM;
unset($rmNoE1062['E1062']);
$p = CIS::planFormulaLines('E6288', $RECIPES[23034], $FG, $rmNoE1062, $recipeLines);
check($p['lines'] === [] && $p['error'] === "Formula for E6288: raw material 'E1062' in pack item 'E1062-1G' (recipe E1062-1G) not found. Formula not created.",
    'pack content raw material missing: one error naming the finished good, the item and the pack', $p);
$rmNoCpc = $RM;
unset($rmNoCpc['CPC0104']);
$p = CIS::planFormulaLines('E6288', $RECIPES[23034], $FG, $rmNoCpc, $recipeLines);
check($p['lines'] === [] && $p['error'] === "Formula for E6288: raw material 'CPC0104' not found. Formula not created.", 'plain missing raw material keeps the old wording', $p['error']);
check(!str_contains((string) $p['error'], 'must total'), 'no "must total 100%" follow-up error');
$fgNo = $FG;
unset($fgNo['2AK0100'], $fgNo['5AC0300']);
$p = CIS::planFormulaLines('E6288', $RECIPES[23034], $fgNo, $RM, $recipeLines);
check($p['error'] === "Formula for E6288: sub-component FG '2AK0100' not found; sub-component FG '5AC0300' not found. Formula not created.", 'two problems in one recipe: one error listing both', $p['error']);

/* ------------------------------------------------------------------
 *  c. Pack contents
 * ----------------------------------------------------------------*/
echo "\nc. Pack contents\n";
$lookup = CIS::finishedGoodCodeLookup($FG);
$r = CIS::resolveRecipeLine($RECIPES[22485][3], $lookup, $recipeLines);
check($r['error'] === null && count($r['parts']) === 1 && $r['parts'][0]['ing']['ingredient_code'] === 'E4846-3G' && $r['parts'][0]['share'] === 1.0,
    'E4846-50: packaging (5LBPT 0.215) dropped, content E4846-3G x 1.0', $r);
$r = CIS::resolveRecipeLine($RECIPES[23034][1], $lookup, $recipeLines);
check(array_map(static fn($p) => $p['ing']['ingredient_code'], $r['parts']) === ['E1062'], 'E1062-1G: pail and lid dropped, content E1062', $r);
$r = CIS::resolveRecipeLine($RECIPES[22485][0], $lookup, $recipeLines);
check($r['parts'][0]['kind'] === 'finished_good' && $r['parts'][0]['fg_code'] === '3UC47111', '3UC47111-3G resolves to finished good 3UC47111 by base', $r['parts'][0]);
$r = CIS::resolveRecipeLine(ing(1, null, 0.1, 103318, 'E1325-50', 'E1325 5 LB', 2607, 'E1325-50', 'Finished Good'), $lookup, $recipeLines);
check($r['parts'][0]['kind'] === 'finished_good' && $r['parts'][0]['fg_code'] === 'E1325', 'E1325-50 resolves to the new finished good E1325 by base', $r['parts'][0]);
$r = CIS::resolveRecipeLine(ing(1, null, 0.1, 103318, 'E1325-50', 'E1325 5 LB', 2607, 'E1325-50', 'Finished Good'), CIS::finishedGoodCodeLookup([]), $recipeLines);
check($r['parts'][0]['kind'] === 'sub_component' && $r['parts'][0]['ing']['ingredient_code'] === 'E1325', '... and its contents are E1325 (a formula recipe) when no finished good matches', $r['parts']);

// Synthetic pack recipes for the edge cases (CMS has none today)
$synth = $RECIPES;
$synth[900] = [  // 60% contents: the E1062-1G shape with a short content line
    ing(1, null, 0.143, 101197, '1GP', '1 GALLON BLACK PLASTIC PAIL', null, null, 'Packaging'),
    ing(2, null, 0.6, 101025, 'E1062', 'DULL', null, null, 'Resale'),
];
$synth[901] = [  // nested: P-1 = Q-5 (0.5) + E1062 (0.5) + packaging
    ing(3, null, 0.5, 9001, 'Q-5', 'Q IN A PAIL', 902, 'Q-5', 'Finished Good'),
    ing(4, null, 0.5, 101025, 'E1062', 'DULL', null, null, 'Resale'),
    ing(5, null, 0.143, 101197, '1GP', 'PAIL', null, null, 'Packaging'),
];
$synth[902] = [  // Q-5 = FLR0802 0.8 + CPC0104 0.2
    ing(6, null, 0.8, 100851, 'FLR0802', 'FLUSH', null, null, 'Raw Material'),
    ing(7, null, 0.2, 108604, 'CPC0104', 'PE COMPOUND', null, null, 'Raw Material'),
];
$synth[903] = [ing(8, null, 1.0, 9004, 'Y-1', 'Y', 904, 'Y-1', 'Finished Good')];   // X-1 -> Y-1
$synth[904] = [ing(9, null, 1.0, 9003, 'X-1', 'X', 903, 'X-1', 'Finished Good')];   // Y-1 -> X-1 (cycle)
for ($d = 0; $d < 7; $d++) {   // D0-1 -> D1-1 -> ... -> D6-1 -> E1062
    $synth[910 + $d] = $d < 6
        ? [ing(20 + $d, null, 1.0, 9100 + $d + 1, 'D' . ($d + 1) . '-1', 'D', 910 + $d + 1, 'D' . ($d + 1) . '-1', 'Finished Good')]
        : [ing(30, null, 1.0, 101025, 'E1062', 'DULL', null, null, 'Resale')];
}
$synth[920] = [  // thirds
    ing(40, null, 1 / 3, 100851, 'FLR0802', 'FLUSH', null, null, 'Raw Material'),
    ing(41, null, 1 / 3, 108604, 'CPC0104', 'PE', null, null, 'Raw Material'),
    ing(42, null, 1 / 3, 119583, 'FLY1502', 'FLUSH', null, null, 'Raw Material'),
];
$synth[921] = [  // only packaging
    ing(43, null, 0.215, 111075, '5LBPT', 'CAN', null, null, 'Packaging'),
];
$synth[922] = [  // 0.9 / 0.1: a piece below 0.0001% on a tiny line
    ing(44, null, 0.9, 100851, 'FLR0802', 'F', null, null, 'Raw Material'),
    ing(45, null, 0.1, 108604, 'CPC0104', 'C', null, null, 'Raw Material'),
];
$synthLines = static fn(int $pk): array => $synth[$pk] ?? [];
$packLine = static fn(string $code, int $recipe, float $q): array => ing(99, 9, $q, 9999, $code, $code, $recipe, $code, 'Finished Good');

$p = CIS::planFormulaLines('E6288', array_merge([$packLine('E1062-1G', 900, 0.3910000001)], array_slice($RECIPES[23034], 2)), $FG, $RM, $synthLines);
check($p['lines'] === [] && $p['error'] === "Formula for E6288: pack item 'E1062-1G' (recipe E1062-1G) contents total 60.0000%, not 100% (packaging left out). Formula not created.",
    'contents not totalling 100%: one error naming the pack, its recipe and the total; no formula', $p['error']);
$p = CIS::planFormulaLines('Z', [$packLine('Z-50', 921, 1.0)], $FG, $RM, $synthLines);
check($p['error'] === "Formula for Z: pack item 'Z-50' (recipe Z-50) contents total 0.0000%, not 100% (packaging left out). Formula not created.", 'a pack of packaging only: 0% contents', $p['error']);

// The 100% check is |total - 1| <= PACK_TOTAL_TOLERANCE (1e-6), no looser
// (verifier, 2026-12-16: a tolerance of 0.05 passed every case above; it
// would let 95-99% contents through to Formula::create()'s "must total
// 100%" error). Contents just off 100% fail; float noise inside 1e-6
// (CMS stores shares like 0.0419999999) still resolves.
check(CIS::PACK_TOTAL_TOLERANCE === 1e-6, 'PACK_TOTAL_TOLERANCE is 1e-6', CIS::PACK_TOTAL_TOLERANCE);
$tolerance = [   // recipe pk => [second content share, contents total, error expected]
    930 => [0.49,      '99.0000%',  true],    // 1% short
    931 => [0.50001,   '100.0010%', true],    // 0.001% over
    932 => [0.500002,  '100.0002%', true],    // 2e-6 over: just outside
    933 => [0.499998,  '99.9998%',  true],    // 2e-6 short: just outside
    934 => [0.4999995, null,        false],   // 5e-7 short: inside
    935 => [0.5000005, null,        false],   // 5e-7 over: inside
];
foreach ($tolerance as $pk => [$second, $shown, $fails]) {
    $synth[$pk] = [
        ing(60, null, 0.5, 100851, 'FLR0802', 'F', null, null, 'Raw Material'),
        ing(61, null, $second, 108604, 'CPC0104', 'C', null, null, 'Raw Material'),
        ing(62, null, 0.143, 101197, '1GP', 'PAIL', null, null, 'Packaging'),
    ];
    $p = CIS::planFormulaLines('W', [$packLine('W-1', $pk, 0.2), ing(95, 2, 0.8, 101034, 'E1020-53', 'GOLD', null, null, 'Resale')], $FG, $RM,
        static fn(int $k): array => $synth[$k] ?? []);
    $sum = 0.5 + $second;
    if ($fails) {
        check($p['lines'] === [] && $p['error'] === "Formula for W: pack item 'W-1' (recipe W-1) contents total {$shown}, not 100% (packaging left out). Formula not created.",
            sprintf('contents total %.7f (|total - 1| = %.0e): one error, no formula', $sum, abs($sum - 1)), $p);
    } else {
        check($p['error'] === null && $show($p['lines']) === [['RM', 'FLR0802', 10.0, 1], ['RM', 'CPC0104', 10.0, 2], ['RM', 'E1020-53', 80.0, 3]] && $total($p['lines']) === 100.0,
            sprintf('contents total %.7f (|total - 1| = %.0e): within the tolerance, resolves (10 + 10 of the 20%% line)', $sum, abs($sum - 1)), $p);
    }
}

$p = CIS::planFormulaLines('N', [$packLine('P-1', 901, 0.1), ing(98, 10, 0.9, 101034, 'E1020-53', 'GOLD', null, null, 'Resale')], $FG, $RM, $synthLines);
check($p['error'] === null && $show($p['lines']) === [['RM', 'FLR0802', 4.0, 1], ['RM', 'CPC0104', 1.0, 2], ['RM', 'E1062', 5.0, 3], ['RM', 'E1020-53', 90.0, 4]],
    'nested pack: P-1 10% = Q-5 (FLR0802 4 + CPC0104 1) + E1062 5', $p);
$rmNoCpc = $RM;
unset($rmNoCpc['CPC0104']);
$p = CIS::planFormulaLines('N', [$packLine('P-1', 901, 1.0)], $FG, $rmNoCpc, $synthLines);
check($p['error'] === "Formula for N: raw material 'CPC0104' in pack item 'Q-5' (recipe Q-5) in pack item 'P-1' (recipe P-1) not found. Formula not created.", 'nested: the message names the way back to the recipe line', $p['error']);

$p = CIS::planFormulaLines('C', [$packLine('X-1', 903, 1.0)], $FG, $RM, $synthLines);
check($p['lines'] === [] && str_contains((string) $p['error'], "pack item 'X-1' (recipe X-1) in pack item 'Y-1' (recipe Y-1) in pack item 'X-1' (recipe X-1) contains itself"), 'cycle: stops with an error', $p['error']);
$p = CIS::planFormulaLines('D', [$packLine('D0-1', 910, 1.0)], $FG, $RM, $synthLines);
check($p['lines'] === [] && str_contains((string) $p['error'], 'is nested more than 5 pack sizes deep'), 'more than 5 pack sizes deep: stops with an error', $p['error']);
// The limit itself: 6 pack sizes (D1-1 .. D6-1) is one too many, 5 is fine.
$p = CIS::planFormulaLines('D', [$packLine('D1-1', 911, 1.0)], $FG, $RM, $synthLines);
check($p['lines'] === [] && str_contains((string) $p['error'], "pack item 'D6-1' (recipe D6-1)") && str_contains((string) $p['error'], 'is nested more than 5 pack sizes deep'),
    '6 pack sizes deep: one too many, the error names the 6th', $p['error']);
$p = CIS::planFormulaLines('D', [$packLine('D2-1', 912, 1.0)], $FG, $RM, $synthLines);
check($p['error'] === null && $show($p['lines']) === [['RM', 'E1062', 100.0, 1]], '5 pack sizes deep still resolves', $p);

echo "\n   rounding\n";
$p = CIS::planFormulaLines('R', [$packLine('T-1', 920, 0.0100000001), $packLine('T-2', 920, 0.99)], $FG, $RM, $synthLines);
$pcts = array_column($p['lines'], 'pct');
check($pcts === [0.3334, 0.3333, 0.3333, 33.0, 33.0, 33.0], 'thirds of 1%: 0.3334 + 0.3333 + 0.3333 (remainder on the largest piece)', $pcts);
check(round(array_sum(array_slice($pcts, 0, 3)), 4) === 1.0 && $total($p['lines']) === 100.0, 'the pieces add up to exactly the line, and the formula to 100%');
check(CIS::splitPercent(0.9, [1.0]) === [0.9], 'one piece: the line itself');
check(CIS::splitPercent(10.0, [0.95, 0.0419999999, 0.0080000001]) === [9.5, 0.42, 0.08], 'E1325 shares of a 10% line', CIS::splitPercent(10.0, [0.95, 0.0419999999, 0.0080000001]));
check(CIS::splitPercent(0.0003, [0.9, 0.1]) === [0.0003, 0.0], 'a piece below 0.0001% rounds to 0', CIS::splitPercent(0.0003, [0.9, 0.1]));
$p = CIS::planFormulaLines('S', [$packLine('S-1', 922, 0.000003), ing(97, 2, 0.999997, 101034, 'E1020-53', 'GOLD', null, null, 'Resale')], $FG, $RM, $synthLines);
check($show($p['lines']) === [['RM', 'FLR0802', 0.0003, 1], ['RM', 'E1020-53', 99.9997, 2]], '... and is left out (Formula::create() refuses a 0% line)', $show($p['lines']));

// The remainder goes on the largest piece, also when it is not the first.
check(CIS::splitPercent(1.0, [0.33335, 0.5, 0.16665]) === [0.3334, 0.4999, 0.1667], 'unequal shares, pieces overshoot by 0.0001: it comes off the largest piece (the 2nd)', CIS::splitPercent(1.0, [0.33335, 0.5, 0.16665]));
check(CIS::splitPercent(1.0, [0.11112, 0.55554, 0.33334]) === [0.1111, 0.5556, 0.3333], 'unequal shares, pieces fall short by 0.0001: it goes on the largest piece (the 2nd)', CIS::splitPercent(1.0, [0.11112, 0.55554, 0.33334]));

// A tiny line where every piece rounds up: no negative piece (verifier,
// 2026-12-16: 0.0002 over four quarters gave -0.0001 + 3 x 0.0001).
check(CIS::splitPercent(0.0002, [0.25, 0.25, 0.25, 0.25]) === [0.0, 0.0, 0.0001, 0.0001], '0.0002% over four quarters: 0 + 0 + 0.0001 + 0.0001 (no negative piece)', CIS::splitPercent(0.0002, [0.25, 0.25, 0.25, 0.25]));
$tenths = CIS::splitPercent(0.0005, array_fill(0, 10, 0.1));
check(min($tenths) >= 0.0 && (int) round(array_sum($tenths) * 10000) === 5, '0.0005% over ten tenths: no negative piece, total 0.0005', $tenths);
$synth[923] = [  // four quarters
    ing(46, null, 0.25, 100851, 'FLR0802', 'F', null, null, 'Raw Material'),
    ing(47, null, 0.25, 108604, 'CPC0104', 'C', null, null, 'Raw Material'),
    ing(48, null, 0.25, 119583, 'FLY1502', 'Y', null, null, 'Raw Material'),
    ing(49, null, 0.25, 100834, 'VEC3600', 'L', null, null, 'Raw Material'),
];
$p = CIS::planFormulaLines('Q', [$packLine('Q-1', 923, 0.000002), ing(96, 2, 0.999998, 101034, 'E1020-53', 'GOLD', null, null, 'Resale')], $FG, $RM, static fn(int $pk): array => $synth[$pk] ?? []);
check($p['error'] === null && $show($p['lines']) === [['RM', 'FLY1502', 0.0001, 1], ['RM', 'VEC3600', 0.0001, 2], ['RM', 'E1020-53', 99.9998, 3]] && $total($p['lines']) === 100.0,
    '... through planFormulaLines(): the 0.0002% pack line gives 0.0001 + 0.0001, the formula totals 100%', [$show($p['lines']), $total($p['lines'])]);

// Random splits, tiny and ordinary lines: never negative, whole 0.0001
// units, the pieces total exactly the line, and every piece but the
// largest is its own share rounded (the remainder sits on the largest,
// spilling to the next largest only when the largest reaches 0).
mt_srand(20261216);
$bad = [];
for ($k = 0; $k < 20000 && count($bad) < 5; $k++) {
    $n = mt_rand(2, 8);
    $raw = [];
    for ($i = 0; $i < $n; $i++) {
        $raw[] = mt_rand(1, 1000);
    }
    $shares = array_map(static fn(int $x): float => $x / array_sum($raw), $raw);
    $line = ($k % 2 === 0 ? mt_rand(1, 20) : mt_rand(1, 1000000)) / 10000;
    $pieces = CIS::splitPercent($line, $shares);
    $units = array_map(static fn(float $x): float => $x * 10000, $pieces);
    $whole = array_reduce($units, static fn(bool $ok, float $u): bool => $ok && abs($u - round($u)) < 1e-6, true);
    $rounded = array_map(static fn(float $s): int => (int) round($line * $s * 10000), $shares);
    $largest = array_keys($rounded, max($rounded), true)[0];
    $diff = 0;
    foreach ($units as $i => $u) {
        if ($i !== $largest && (int) round($u) !== $rounded[$i]) {
            $diff++;
        }
    }
    $spill = (int) round($line * 10000) - array_sum($rounded) < -$rounded[$largest];
    if (min($pieces) < 0 || !$whole || (int) round(array_sum($units)) !== (int) round($line * 10000) || ($diff > 0 && !$spill)) {
        $bad[] = [$line, $shares, $pieces];
    }
}
check($bad === [], '20,000 random splits: no negative piece, whole 0.0001 units, exact total, remainder on the largest piece', $bad);

/* ------------------------------------------------------------------
 *  d. Phase 2 / preview plan
 * ----------------------------------------------------------------*/
echo "\nd. Raw material candidates (Phase 2 and preview)\n";
$codes = static fn(array $rows): array => array_map(static fn($r) => $r['ingredient_code'], $rows);
$s = CIS::planRecipeScan($RECIPES[22485], $lookup, $recipeLines);
check($codes($s['raw_materials']) === ['E4846-3G'] && $s['sub_recipes'] === [18815], 'E6143: E4846-3G from E4846-50; 4UC0955 queued; pack sizes of finished goods add nothing', $s);
$s = CIS::planRecipeScan($RECIPES[23034], $lookup, $recipeLines);
check($codes($s['raw_materials']) === ['E1062', 'CPC0104', 'FLY1502'] && $s['sub_recipes'] === [18315, 17950, 17694, 16607], 'E6288: E1062 from E1062-1G, then the direct raw materials', $s);
$s = CIS::planRecipeScan($RECIPES[2608], $lookup, $recipeLines);
check($codes($s['raw_materials']) === ['E1020-53', 'FLR0802'] && $s['sub_recipes'] === [17694], 'E1325: E1020-53, FLR0802; 2AK0100 queued', $s);
$s = CIS::planRecipeScan($RECIPES[22485], CIS::finishedGoodCodeLookup([]), $recipeLines);
check($codes($s['raw_materials']) === ['E4846-3G'] && $s['sub_recipes'] === [21348, 18815, 19858], 'no finished goods known yet: 3UC47111-3G / 2UY0658-3G contents are formula items (queued), never raw materials', $s);
$s = CIS::planRecipeScan([$packLine('E1062-1G', 900, 1.0)], $lookup, $synthLines);
check($s === ['raw_materials' => [], 'sub_recipes' => []], 'a pack whose contents do not total 100% adds no candidates (Phase 3 reports it)', $s);
$s = CIS::planRecipeScan([$packLine('P-1', 901, 1.0)], $lookup, $synthLines);
check($codes($s['raw_materials']) === ['FLR0802', 'CPC0104', 'E1062'], 'nested pack contents are candidates', $s);

// Phase 2's candidates are exactly what Phase 3 needs: an rmMap holding
// only the planned candidates resolves every recipe.
foreach ([22485 => 'E6143', 23034 => 'E6288', 10214 => 'E6098', 2608 => 'E1325', 15172 => 'E2666'] as $pk => $code) {
    $planned = [];
    foreach (CIS::planRecipeScan($RECIPES[$pk], $lookup, $recipeLines)['raw_materials'] as $row) {
        $planned[$row['ingredient_code']] = $RM[$row['ingredient_code']];
    }
    $p = CIS::planFormulaLines($code, $RECIPES[$pk], $FG, $planned, $recipeLines);
    $used = [];
    foreach ($p['lines'] as $l) {
        if (isset($l['raw_material_id'])) {
            $used[$rmCode[$l['raw_material_id']]] = true;
        }
    }
    ksort($used);
    ksort($planned);
    check($p['error'] === null && array_keys($used) === array_keys($planned), "{$code}: Phase 2 candidates = Phase 3 raw materials", [$p['error'], array_keys($used), array_keys($planned)]);
}

$pv = fn_body($src, 'public function preview(');
$p2 = fn_body($src, 'private function importRawMaterials(');
$bf = fn_body($src, 'private function buildFormulaLines(');
check(str_contains($pv, 'self::planRecipeScan(') && str_contains($p2, 'self::planRecipeScan('), 'preview() and Phase 2 share planRecipeScan()');
check(str_contains($bf, 'self::planFormulaLines(') && str_contains($bf, "\$results['errors'][] = \$plan['error'];"), 'Phase 3 uses planFormulaLines() and reports its one error');
check(!str_contains($pv, 'static $fgProductCodes'), 'preview() no longer keeps finished goods in a function-static between calls');
check(str_contains($pv, "\$fgProductCodes[(string) \$item['ItemCode']] ??= -1;"), 'preview() counts this sync\'s new finished goods (Phase 1 creates them before Phase 2)');

/* ------------------------------------------------------------------
 *  e. preview() and import() Phases 1-3 on a fake CMS and database
 * ----------------------------------------------------------------*/
echo "\ne. preview() and import() on fake CMS / database\n";

final class PackFakeCms extends CMSDatabase
{
    public array $unknownRecipes = [];

    public function __construct(private array $items, private array $recipes, private array $glRows)
    {
        // no connection
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'AS ingredient_count')) {
            // Every fixture recipe is active and published in CMS (2026-12-16),
            // so each item's costing recipe is the recipe the sync uses.
            return array_map(static fn(array $i): array => $i + ['costing_inactive' => 0, 'costing_is_published' => 1, 'costing_date_published' => null], $this->items);
        }
        if ($sql === CIS::otherLiveRecipesSql()) {
            return [];   // no other active recipes (CMSActiveRecipeTest covers them)
        }
        if (str_contains($sql, 'FROM CMS.dbo.RecipeDetail rd') && str_contains($sql, 'WHERE rd.Recipe = ?')) {
            $pk = (int) $params[0];
            if (!isset($this->recipes[$pk])) {
                $this->unknownRecipes[$pk] = true;   // a sub-component whose lines the fixture leaves out
                return [];
            }
            return $this->recipes[$pk];
        }
        if ($sql === CIS::glGroupRawMaterialSql()) {
            return $this->glRows;
        }
        throw new \RuntimeException('unexpected CMS query: ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160));
    }
}

final class PackFakeDb extends Database
{
    /** @var array<int,string> */
    public array $rm = [];
    /** @var array<int,string> */
    public array $fg = [];
    /** @var array<int,array> */
    public array $log = [];
    private int $nextId = 500;

    public function __construct()
    {
        // no connection
    }

    private static function norm(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $s = self::norm($sql);
        if ($s === 'SELECT internal_code FROM raw_materials') {
            return array_map(static fn($c) => ['internal_code' => $c], array_values($this->rm));
        }
        if ($s === 'SELECT id, internal_code FROM raw_materials') {
            return array_map(static fn($id, $c) => ['id' => $id, 'internal_code' => $c], array_keys($this->rm), array_values($this->rm));
        }
        if ($s === 'SELECT product_code FROM finished_goods') {
            return array_map(static fn($c) => ['product_code' => $c], array_values($this->fg));
        }
        if ($s === 'SELECT id, product_code FROM finished_goods') {
            return array_map(static fn($id, $c) => ['id' => $id, 'product_code' => $c], array_keys($this->fg), array_values($this->fg));
        }
        if (str_starts_with($s, "SELECT cms_item_code, cms_recipe_number, cms_recipe_pk, entity_id FROM cms_import_log WHERE entity_type = 'finished_good'")) {
            return array_values(array_filter($this->log, static fn($r) => $r['entity_type'] === 'finished_good'));
        }
        if ($s === "SELECT entity_id FROM cms_import_log WHERE entity_type = 'raw_material'") {
            return array_values(array_filter($this->log, static fn($r) => $r['entity_type'] === 'raw_material'));
        }
        if ($s === 'SELECT item_code FROM cms_rm_import_exclusions') {
            return [];
        }
        if (str_starts_with($s, 'SELECT rm.id FROM raw_materials rm WHERE')) {
            return [];   // no "No SDS required" marks
        }
        throw new \RuntimeException('unexpected DB query: ' . substr($s, 0, 160));
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $s = self::norm($sql);
        if (str_contains($s, 'INFORMATION_SCHEMA.COLUMNS')) {
            return null;   // pre-064 / pre-071 columns: the guarded paths
        }
        if ($s === 'SELECT id FROM finished_goods WHERE product_code IN (?, ?)') {
            foreach ($this->fg as $id => $c) {
                if ($c === $params[0] || $c === $params[1]) {
                    return ['id' => $id];
                }
            }
            return null;
        }
        if ($s === 'SELECT id FROM raw_materials WHERE internal_code = ?') {
            $id = array_search($params[0], $this->rm, true);
            return $id === false ? null : ['id' => $id];
        }
        if ($s === 'SELECT id FROM cms_import_log WHERE entity_type = ? AND entity_id = ?') {
            foreach ($this->log as $id => $r) {
                if ($r['entity_type'] === $params[0] && (int) $r['entity_id'] === (int) $params[1]) {
                    return ['id' => $id];
                }
            }
            return null;
        }
        if (str_starts_with($s, 'SELECT f.*, fg.product_code, u.display_name AS created_by_name FROM formulas f')) {
            return null;   // Formula::findCurrentByFinishedGood(): no formula yet
        }
        throw new \RuntimeException('unexpected DB fetch: ' . substr($s, 0, 160));
    }

    public function insert(string $table, array $data): string
    {
        $id = ++$this->nextId;
        if ($table === 'raw_materials') {
            $this->rm[$id] = (string) $data['internal_code'];
        } elseif ($table === 'cms_import_log') {
            $this->log[$id] = $data;
        } else {
            throw new \RuntimeException("unexpected insert into {$table}");
        }
        return (string) $id;
    }

    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if ($table === 'cms_import_log' && $where === "entity_type = 'finished_good' AND entity_id = ?") {
            $n = 0;
            foreach ($this->log as $id => $r) {
                if ($r['entity_type'] === 'finished_good' && (int) $r['entity_id'] === (int) $whereParams[0]) {
                    $this->log[$id] = array_merge($r, $data);
                    $n++;
                }
            }
            return $n;
        }
        if ($table !== 'cms_import_log' || $where !== 'id = ?') {
            throw new \RuntimeException("unexpected update of {$table}");
        }
        $this->log[(int) $whereParams[0]] = array_merge($this->log[(int) $whereParams[0]], $data);
        return 1;
    }
}

$db = new PackFakeDb();
$instance = new ReflectionProperty(Database::class, 'instance');
$instance->setAccessible(true);
$instance->setValue(null, $db);   // RawMaterial::create() uses the singleton

// Finished goods already in the system: every formula item (Phase 1 maps
// them without creating). Sub-components are 'current'; E6143 / E6288 are
// 'revised' (their .02 formulas exist in production); E6098, E1325, E2666 'new'.
$fgId = 1;
foreach ($ITEMS as $it) {
    if ($it['ItemCode'] === 'E1325-50') {
        continue;
    }
    $db->fg[$fgId] = $it['ItemCode'];
    $old = ['E6143' => 'E6143.02', 'E6288' => 'E6288.02'][$it['ItemCode']] ?? null;
    if (!in_array($it['ItemCode'], ['E6098', 'E1325', 'E2666'], true)) {
        $db->log[100 + $fgId] = ['cms_item_code' => $it['ItemCode'], 'cms_item_pk' => $it['cms_item_pk'], 'cms_recipe_number' => $old ?? $it['RecipeNumber'],
                                 'cms_recipe_pk' => $it['cms_recipe_pk'], 'entity_type' => 'finished_good', 'entity_id' => $fgId];
    }
    $fgId++;
}
// Raw materials already in the system: E1062 (exact code), an older pack
// size of the Resale product E4846 (E4846-3G maps to it), the direct
// raw materials of E6288 / E6098. E1020-53 and the sub-recipes' raw
// materials are new.
$db->rm = [201 => 'E4846-1G', 202 => 'E1062', 203 => 'CPC0104', 204 => 'FLY1502', 205 => 'VEC3600', 206 => 'FLR0802'];

$cms = new PackFakeCms($ITEMS, $RECIPES, array_merge($GL_ROWS, [['ItemCode' => 'E4846-1G', 'Description' => 'ARROWSTAR UV 7700 BLENDING WARM RED', 'GLGroupName' => 'Resale']]));
$svc = (new ReflectionClass(CIS::class))->newInstanceWithoutConstructor();
foreach (['cms' => $cms, 'db' => $db] as $prop => $val) {
    $rp = new ReflectionProperty(CIS::class, $prop);
    $rp->setAccessible(true);
    $rp->setValue($svc, $val);
}

$items = $svc->getAvailableItems();
$byCode = array_column($items, null, 'ItemCode');
check(!isset($byCode['E1325-50']), 'getAvailableItems(): the pack recipe E1325-50 is dropped by the rule');
check(($byCode['E1325']['import_status'] ?? null) === 'new', 'getAvailableItems(): E1325 is a new finished good', $byCode['E1325'] ?? null);
check(($byCode['E6143']['import_status'] ?? null) === 'revised' && ($byCode['E6098']['import_status'] ?? null) === 'new', 'E6143 revised, E6098 new');

$preview = $svc->preview();
$sorted = static function (array $a): array {
    $a = array_values(array_unique($a));
    sort($a);
    return $a;
};
check($sorted($preview['rm_to_create']) === ['E1020-53', 'PGW0103', 'REC0512', 'VEC0507', 'VEC3217', 'VEC3218', 'VEC3802', 'VEC4300'], 'preview: raw materials to create', $sorted($preview['rm_to_create']));
check($sorted($preview['rm_existing']) === ['CPC0104', 'E1062', 'E4846-3G', 'FLR0802', 'FLY1502', 'VEC3600'], 'preview: existing raw materials (E4846-3G through its E4846 base row)', $sorted($preview['rm_existing']));
check($preview['fg_to_create'] === ['E1325', 'E2666', 'E6098'] && array_column($preview['fg_to_update'], 'code') === ['E6143', 'E6288'], 'preview: E1325 to create; E6143 / E6288 to update', [$preview['fg_to_create'], $preview['fg_to_update']]);

$results = ['fg_created' => [], 'fg_skipped' => [], 'rm_created' => [], 'rm_skipped' => [], 'errors' => [], 'rm_flagged_in_formula' => []];
$phase = static function (string $name, array $args) use ($svc) {
    $m = new ReflectionMethod(CIS::class, $name);
    $m->setAccessible(true);
    return $m->invokeArgs($svc, $args);
};
$fgMap = $phase('importFinishedGoods', [$items, null, &$results]);
$rmMap = $phase('importRawMaterials', [$items, null, &$results]);
check($sorted($results['rm_created']) === $sorted($preview['rm_to_create']), 'Phase 2 creates exactly what preview listed', [$results['rm_created'], $preview['rm_to_create']]);
check($sorted($results['rm_skipped']) === $sorted($preview['rm_existing']), 'Phase 2 maps exactly what preview listed as existing', [$results['rm_skipped'], $preview['rm_existing']]);
check(($rmMap['E4846-3G'] ?? null) === 201 && ($rmMap['E1062'] ?? null) === 202, 'E4846-3G -> the E4846 base row (Resale pack size); E1062 -> its own row', [$rmMap['E4846-3G'] ?? null, $rmMap['E1062'] ?? null]);
$loggedCodes = array_column(array_filter($db->log, static fn($r) => $r['entity_type'] === 'raw_material'), 'cms_item_code');
check(in_array('E4846-3G', $loggedCodes, true) && in_array('E1062', $loggedCodes, true) && in_array('E1020-53', $loggedCodes, true), 'pack contents get import-log rows (Raw Materials Needing Details)', $loggedCodes);
check($results['errors'] === [], 'Phases 1-2: no errors', $results['errors']);

$rmCodeOf = $db->rm;
$fgCodeOf = $db->fg;
$readable = static function (array $lines) use ($rmCodeOf, $fgCodeOf, $db): array {
    return array_map(static fn(array $l): string => (isset($l['raw_material_id']) ? 'RM ' . ($db->rm[$l['raw_material_id']] ?? '?') : 'FG ' . ($fgCodeOf[$l['finished_good_component_id']] ?? '?')) . ' ' . $l['pct'], $lines);
};
$expected = [
    'E6143' => ['FG 3UC47111 45.1', 'FG 4UC0955 4', 'FG 2UY0658 50', 'RM E4846-1G 0.9'],
    'E6288' => ['FG 3AC3200 31', 'RM E1062 39.1', 'RM CPC0104 4', 'FG 2JW0100 20', 'RM FLY1502 1.3', 'FG 2AG0100 1', 'FG 2AK0100 1.6', 'FG 5AC0300 2'],
    'E6098' => ['FG 3AC3500 47.5', 'RM E1062 47.5', 'RM VEC3600 3.5', 'FG 5AC0300 1.5'],
    'E1325' => ['RM E1020-53 95', 'RM FLR0802 4.2', 'FG 2AK0100 0.8'],
];
foreach ($expected as $code => $want) {
    $lines = $phase('buildFormulaLines', [$byCode[$code], $fgMap, $rmMap, &$results]);
    check($readable($lines) === $want, "Phase 3 {$code}: " . implode(', ', $want), $readable($lines));
}
check($results['errors'] === [], 'Phase 3: no errors', $results['errors']);
check(array_keys($cms->unknownRecipes) !== [] && !array_intersect(array_keys($cms->unknownRecipes), [22485, 23034, 10214, 2608, 9928, 1905]), 'only sub-component recipes outside the fixture were unknown to the fake CMS', array_keys($cms->unknownRecipes));

/* ------------------------------------------------------------------
 *  f. A failed formula is tried again next sync
 * ----------------------------------------------------------------*/
echo "\nf. A new item whose formula fails is tried again\n";
// Verifier, 2026-12-16: Phase 1 logs a new item with its recipe number, so
// after a failed formula the next sync saw it 'current' and skipped it
// without an error. ZNEW01.01 = E4846-50 0.5 + FLR0802 0.5, with the
// E4846-50 pack recipe broken (contents 50%).
$recipesZ = $RECIPES;
$recipesZ[9928][1]['QtyReqd'] = 0.5;
$recipesZ[990001] = [
    ing(1, 1, 0.5, 110906, 'E4846-50', 'ARROWSTAR UV 7700 BLENDING WARM RED (5 LB)', 9928, 'E4846-50', 'Finished Good'),
    ing(2, 2, 0.5, 100851, 'FLR0802', '100% SOLIDS 268 YS NAPTHOL FLUSH', null, null, 'Raw Material'),
];
$itemsZ = array_merge($ITEMS, [['cms_item_pk' => 990001, 'ItemCode' => 'ZNEW01', 'Description' => 'NEW ITEM', 'cms_recipe_pk' => 990001, 'RecipeNumber' => 'ZNEW01.01', 'ingredient_count' => 2]]);
$cmsProp = new ReflectionProperty(CIS::class, 'cms');
$cmsProp->setAccessible(true);
$cmsProp->setValue($svc, new PackFakeCms($itemsZ, $recipesZ, $GL_ROWS));
$db->fg[$fgId] = 'ZNEW01';   // Phase 1 maps it (as if made by hand: logged the same way)
$zId = $fgId;
$logOf = static function (string $code) use ($db): array {
    return array_values(array_filter($db->log, static fn($r) => $r['entity_type'] === 'finished_good' && $r['cms_item_code'] === $code));
};

$itemsNow = array_column($svc->getAvailableItems(), null, 'ItemCode');
check(($itemsNow['ZNEW01']['import_status'] ?? null) === 'new' && ($itemsNow['E6143']['import_status'] ?? null) === 'revised', 'sync 1: ZNEW01 new, E6143 revised');
$results = ['fg_created' => [], 'fg_skipped' => [], 'formulas_created' => 0, 'formulas_updated' => 0, 'formulas_skipped' => 0, 'errors' => []];
$fgMapZ = $phase('importFinishedGoods', [[$itemsNow['ZNEW01']], null, &$results]);
check(($fgMapZ['ZNEW01'] ?? null) === $zId && count($logOf('ZNEW01')) === 1 && $logOf('ZNEW01')[0]['cms_recipe_number'] === 'ZNEW01.01', 'Phase 1 logs ZNEW01 with ZNEW01.01', $logOf('ZNEW01'));
$phase('importFormulas', [[$itemsNow['ZNEW01'], $itemsNow['E6143']], $fgMapZ + $fgMap, $rmMap, null, &$results]);
check($results['errors'] === [
    "Formula for ZNEW01: pack item 'E4846-50' (recipe E4846-50) contents total 50.0000%, not 100% (packaging left out). Formula not created.",
    "Formula for E6143: pack item 'E4846-50' (recipe E4846-50) contents total 50.0000%, not 100% (packaging left out). Formula not created.",
], 'sync 1: one error each, no formula', $results['errors']);
check($logOf('ZNEW01')[0]['cms_recipe_number'] === null, 'the new item\'s import-log recipe number is cleared (NULL)', $logOf('ZNEW01'));
check($logOf('E6143')[0]['cms_recipe_number'] === 'E6143.02', 'the revised item keeps its old recipe number', $logOf('E6143'));

$itemsNow = array_column($svc->getAvailableItems(), null, 'ItemCode');
check(($itemsNow['ZNEW01']['import_status'] ?? null) === 'revised' && array_key_exists('last_recipe', $itemsNow['ZNEW01']) && $itemsNow['ZNEW01']['last_recipe'] === null,
    'sync 2: ZNEW01 is revised (from no recipe), so its formula is built again', $itemsNow['ZNEW01'] ?? null);
check(($itemsNow['E6143']['import_status'] ?? null) === 'revised', 'sync 2: E6143 still revised');
$pvZ = array_column($svc->preview()['fg_to_update'], null, 'code');
check(isset($pvZ['ZNEW01']) && $pvZ['ZNEW01']['old_recipe'] === null && $pvZ['ZNEW01']['new_recipe'] === 'ZNEW01.01', 'preview lists ZNEW01 under Revised Formulas (old recipe —)', $pvZ['ZNEW01'] ?? null);
$results = ['formulas_created' => 0, 'formulas_updated' => 0, 'formulas_skipped' => 0, 'errors' => []];
$phase('importFormulas', [[$itemsNow['ZNEW01']], $fgMapZ, $rmMap, null, &$results]);
check(count($results['errors']) === 1 && str_starts_with($results['errors'][0], 'Formula for ZNEW01: ') && $results['formulas_skipped'] === 0,
    'sync 2, pack still broken: tried and reported again (not skipped)', $results);

$if = fn_body($src, 'private function importFormulas(');
check(substr_count($if, '$this->retryFormulaNextSync($fgId, $status);') === 2 && str_contains($if, 'if (!$created) {'), 'a Formula::create() failure clears it too (not a failure after the formula was made)');
check(str_contains($if, "\$firstFormula = \$status === 'new' || (\$item['last_recipe'] ?? null) === null;"), 'its formula is counted and noted as created ("Imported from CMS recipe"), not updated');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
