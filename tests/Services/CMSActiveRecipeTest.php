#!/usr/bin/env php
<?php
/**
 * CMS import: which recipe the sync uses (DB-free, no CMS connection;
 * owner, 2026-12-16).
 *
 * Owner: "I want you to make sure that if we make an old recipe active it
 * should generate a new sds for what is now the active recipe version."
 *
 * Making an old recipe active in CMS sets it Inactive = 0 and the item's
 * other recipes Inactive = 1, but CMS does not always move
 * Item.CostingRecipe. The sync followed only the costing recipe, so the
 * SDS of E1902 was built from E1902.03 (inactive, last ticket 2024-03)
 * while production uses E1902.02 again. Now
 * CMSImportService::chooseActiveRecipe() picks:
 *   1. the costing recipe, when it is live (Inactive 0, IsPublished 1);
 *   2. else the item's live formula recipe (PK line for the item; several:
 *      latest DatePublished, then highest Recipe pk);
 *   3. else the costing recipe (nothing live).
 *
 * Fixtures are real CMS rows (CMS.dbo.Item / Recipe / RecipeDetail /
 * GLGroup, read 2026-12-16; QtyReqd is a float column, the values below
 * are its exact doubles). CMS on 2026-12-16 (aggregates over the
 * getAvailableItems() SQL): 6,066 formula items; 6,053 with a live costing
 * recipe (rule 1: unchanged); 13 without, listed in $NOT_LIVE; the
 * otherLiveRecipesSql() query returns the 7 rows in $OTHER_LIVE (no item
 * with a live costing recipe has another live recipe).
 *
 * Checks:
 *   a. isLiveRecipe() / liveRecipeSql() / recipeStateWords(); the exact
 *      text of otherLiveRecipesSql() (the fakes answer it by identity, so
 *      its PK-line join is pinned here);
 *   b. chooseActiveRecipe() on every recipe on the PK line of the 7 items
 *      whose costing recipe is inactive, of items with active drafts that
 *      were never published (2AK0100, E8274), of a discontinued item
 *      (E3572), of the dotless E1325 and of a normal item (E6143);
 *   c. the 13 items without a live costing recipe through
 *      applyActiveRecipe(): exactly the 7 change, the 6 discontinued keep
 *      their costing recipe; a live costing recipe always wins;
 *   d. the tie-break and the skipped rows, on synthetic rows;
 *   e. getAvailableItems() on a fake CMS: logged costing recipe ->
 *      'revised' with the live recipe; logged live recipe -> 'current';
 *      two CMS queries in all; preview() shows which recipe is used;
 *   f. Phase 2 scans a sub-component through the recipe the sync uses
 *      (E4776.05 uses 5UC0865: its live 5UC0865.03 needs ODC0811; the
 *      inactive costing recipe 5UC0865.04 needs ODC0817), and preview()
 *      lists the same raw materials;
 *   g. the pages, the check script and the formula note;
 *   h. parentRecipeUse() (check script, "Used as an ingredient in"): a
 *      parent recipe is marked when the sync does not read it (ODC0817 is
 *      only in the inactive 5UC0865.04 / 5UC0866.02; ODC0811 is in the
 *      live 5UC0865.03 / 5UC0866.01, which are not costing recipes).
 *
 * Run:
 *   php tests/Services/CMSActiveRecipeTest.php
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

/** One recipe row: Recipe pk, RecipeNumber, Inactive, IsPublished, DatePublished (style 121). */
function rcp(int $pk, string $number, int $inactive, int $published, ?string $date): array
{
    return ['recipe_pk' => $pk, 'RecipeNumber' => $number, 'Inactive' => $inactive, 'IsPublished' => $published, 'DatePublished' => $date];
}

// Item code => [costing recipe pk, every recipe on the item's PK line]
$PK = [
    // The 7 items whose costing recipe is inactive and that have one live recipe
    'E1618'   => [4484, [rcp(3180, 'E1618.01', 0, 1, '2019-04-24 15:05:06.720'), rcp(4484, 'E1618.02', 1, 1, '2019-09-04 13:52:57.760')]],
    'E1902'   => [5768, [rcp(2334, 'E1902.01', 1, 1, '2019-02-08 10:44:07.247'), rcp(5525, 'E1902.02', 0, 1, '2020-02-04 11:52:25.353'),
                         rcp(5768, 'E1902.03', 1, 1, '2020-03-05 10:11:04.467')]],
    'E4409'   => [7420, [rcp(3658, 'E4409.01', 1, 1, '2019-06-11 13:42:06.197'), rcp(7420, 'E4409.02', 1, 1, '2020-11-10 15:14:32.470'),
                         rcp(8684, 'E4409.03', 0, 1, '2021-02-08 13:58:18.903')]],
    'E4877'   => [5459, [rcp(2901, 'E4877.01', 1, 1, '2019-04-04 14:06:43.987'), rcp(3126, 'E4877.02', 1, 1, '2019-04-22 09:46:16.527'),
                         rcp(4097, 'E4877.03', 0, 1, '2019-07-29 16:09:45.310'), rcp(5459, 'E4877.04', 1, 1, '2020-01-24 10:52:08.163')]],
    // E6379.01 has E6379's number but its PK line is E6378 (published 2 minutes after E6378.01)
    'E6378'   => [11345, [rcp(11344, 'E6378.01', 0, 1, '2023-03-23 08:05:35.017'), rcp(11345, 'E6379.01', 1, 1, '2023-03-23 08:07:23.947')]],
    '5UC0865' => [5756, [rcp(2197, '5UC0865.01', 1, 1, '2019-01-28 15:31:28.237'), rcp(2920, '5UC0865.02', 1, 1, '2019-04-09 09:18:05.110'),
                         rcp(4329, '5UC0865.03', 0, 1, '2019-08-14 16:04:02.197'), rcp(5756, '5UC0865.04', 1, 1, '2020-03-04 08:23:08.607')]],
    '5UC0866' => [5474, [rcp(4357, '5UC0866.01', 0, 1, '2019-08-19 16:37:19.433'), rcp(5474, '5UC0866.02', 1, 1, '2020-01-29 12:28:02.620')]],
    // Active drafts that were never published (Inactive 0, IsPublished 0, no DatePublished)
    '2AK0100' => [17694, [rcp(1006, '2AK0100.01', 1, 1, '2018-12-13 16:13:35.413'), rcp(1023, '2AK0100.02', 1, 1, '2018-12-15 09:09:01.710'),
                          rcp(1070, '2AK0100.03', 0, 0, null), rcp(2555, '2AK0100.04', 1, 1, '2019-02-28 11:19:31.307'),
                          rcp(17694, '2AK0100.05', 0, 1, '2025-11-17 16:25:09.617')]],
    'E8274'   => [23347, [rcp(18455, 'E8274.01', 1, 1, '2026-01-20 13:12:05.420'), rcp(19307, 'E8274.02', 1, 1, '2026-04-10 09:06:43.577'),
                          rcp(20888, 'E8274.03', 0, 0, null), rcp(23347, 'E8274.04', 0, 1, '2026-12-10 10:46:54.167')]],
    // Discontinued: nothing live
    'E3572'   => [3279, [rcp(1284, 'E3572.01', 1, 1, '2018-12-21 09:33:36.777'), rcp(3279, 'E3572.02', 1, 1, '2019-04-29 18:29:01.050')]],
    // The dotless recipe (a formula recipe: the code has no pack extension)
    'E1325'   => [2608, [rcp(2608, 'E1325', 0, 1, '2019-03-08 13:50:50.737')]],
    // A normal item
    'E6143'   => [22485, [rcp(10525, 'E6143.01', 1, 1, '2022-04-28 13:18:04.340'), rcp(15664, 'E6143.02', 1, 1, '2024-11-06 13:13:50.590'),
                          rcp(22485, 'E6143.03', 0, 1, '2026-12-10 10:40:59.537')]],
];

// getAvailableItems() SQL rows whose costing recipe is not live (all 13 on 2026-12-16)
$NOT_LIVE = [
    ['cms_item_pk' => 102760, 'ItemCode' => '5UC0865', 'Description' => 'LED PHOTOINITIATOR COLORS', 'cms_recipe_pk' => 5756, 'RecipeNumber' => '5UC0865.04', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2020-03-04 08:23:08.607', 'ingredient_count' => 4],
    ['cms_item_pk' => 105995, 'ItemCode' => '5UC0866', 'Description' => 'LED PHOTOINITIATOR WHITES', 'cms_recipe_pk' => 5474, 'RecipeNumber' => '5UC0866.02', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2020-01-29 12:28:02.620', 'ingredient_count' => 3],
    ['cms_item_pk' => 104279, 'ItemCode' => 'E1618', 'Description' => 'HANCO ARCHIVAL RED SHADE PROCESS BLUE LITHO INK 21-3300 (BLUE)', 'cms_recipe_pk' => 4484, 'RecipeNumber' => 'E1618.02', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-09-04 13:52:57.760', 'ingredient_count' => 3],
    ['cms_item_pk' => 102957, 'ItemCode' => 'E1902', 'Description' => 'HANCO ARCHIVAL PROCESS BLACK ETCHING INK 22-3900 (BLACK)', 'cms_recipe_pk' => 5768, 'RecipeNumber' => 'E1902.03', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2020-03-05 10:11:04.467', 'ingredient_count' => 5],
    ['cms_item_pk' => 105040, 'ItemCode' => 'E2296', 'Description' => 'O/S S/F METALLIC PANTONE 10219 PURPLE', 'cms_recipe_pk' => 3683, 'RecipeNumber' => 'E2296.01', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-06-12 15:36:44.007', 'ingredient_count' => 6],
    ['cms_item_pk' => 101520, 'ItemCode' => 'E3572', 'Description' => 'O/S S/F NEW PROCESS BLACK', 'cms_recipe_pk' => 3279, 'RecipeNumber' => 'E3572.02', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-04-29 18:29:01.050', 'ingredient_count' => 13],
    ['cms_item_pk' => 101518, 'ItemCode' => 'E3574', 'Description' => 'O/S S/F NEW PROCESS MAGENTA', 'cms_recipe_pk' => 4550, 'RecipeNumber' => 'E3574.03', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-09-16 12:11:11.827', 'ingredient_count' => 12],
    ['cms_item_pk' => 105003, 'ItemCode' => 'E4409', 'Description' => 'O/S S/F PANTONE 801 BLUE', 'cms_recipe_pk' => 7420, 'RecipeNumber' => 'E4409.02', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2020-11-10 15:14:32.470', 'ingredient_count' => 6],
    ['cms_item_pk' => 103422, 'ItemCode' => 'E4838', 'Description' => 'HANCO JUMPIN JACK BLACK RELIEF INK 28-2100 (BLACK)', 'cms_recipe_pk' => 15110, 'RecipeNumber' => 'E4838.02', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2024-10-28 08:47:39.010', 'ingredient_count' => 6],
    ['cms_item_pk' => 103834, 'ItemCode' => 'E4877', 'Description' => 'HARD DRY GLOSS OVERPRINT VARNISH', 'cms_recipe_pk' => 5459, 'RecipeNumber' => 'E4877.04', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2020-01-24 10:52:08.163', 'ingredient_count' => 2],
    ['cms_item_pk' => 105373, 'ItemCode' => 'E5037', 'Description' => 'N/H SOYA LASER FORMS MIXING PURPLE', 'cms_recipe_pk' => 3923, 'RecipeNumber' => 'E5037.01', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-07-08 16:30:06.267', 'ingredient_count' => 3],
    ['cms_item_pk' => 105992, 'ItemCode' => 'E5095', 'Description' => 'O/S S/F PRIMASET COATABLE 5503 LT. BLUE', 'cms_recipe_pk' => 4356, 'RecipeNumber' => 'E5095.01', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2019-08-19 13:14:45.747', 'ingredient_count' => 5],
    ['cms_item_pk' => 112558, 'ItemCode' => 'E6378', 'Description' => 'O/S S/F PRIMASET PANTONE 217 PINK', 'cms_recipe_pk' => 11345, 'RecipeNumber' => 'E6379.01', 'costing_inactive' => 1, 'costing_is_published' => 1, 'costing_date_published' => '2023-03-23 08:07:23.947', 'ingredient_count' => 5],
];

// otherLiveRecipesSql() rows (all 7 on 2026-12-16). Bit columns as the
// drivers may return them: ints, strings, bools.
$OTHER_LIVE = [
    ['cms_item_pk' => 102760, 'recipe_pk' => 4329,  'RecipeNumber' => '5UC0865.03', 'Inactive' => 0,     'IsPublished' => 1,    'DatePublished' => '2019-08-14 16:04:02.197', 'ui_line_count' => 4],
    ['cms_item_pk' => 102957, 'recipe_pk' => 5525,  'RecipeNumber' => 'E1902.02',   'Inactive' => '0',   'IsPublished' => '1',  'DatePublished' => '2020-02-04 11:52:25.353', 'ui_line_count' => 5],
    ['cms_item_pk' => 103834, 'recipe_pk' => 4097,  'RecipeNumber' => 'E4877.03',   'Inactive' => false, 'IsPublished' => true, 'DatePublished' => '2019-07-29 16:09:45.310', 'ui_line_count' => 2],
    ['cms_item_pk' => 104279, 'recipe_pk' => 3180,  'RecipeNumber' => 'E1618.01',   'Inactive' => 0,     'IsPublished' => 1,    'DatePublished' => '2019-04-24 15:05:06.720', 'ui_line_count' => 3],
    ['cms_item_pk' => 105003, 'recipe_pk' => 8684,  'RecipeNumber' => 'E4409.03',   'Inactive' => 0,     'IsPublished' => 1,    'DatePublished' => '2021-02-08 13:58:18.903', 'ui_line_count' => 6],
    ['cms_item_pk' => 105995, 'recipe_pk' => 4357,  'RecipeNumber' => '5UC0866.01', 'Inactive' => 0,     'IsPublished' => 1,    'DatePublished' => '2019-08-19 16:37:19.433', 'ui_line_count' => 3],
    ['cms_item_pk' => 112558, 'recipe_pk' => 11344, 'RecipeNumber' => 'E6378.01',   'Inactive' => 0,     'IsPublished' => 1,    'DatePublished' => '2023-03-23 08:05:35.017', 'ui_line_count' => 6],
];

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
    // E4776 (UV LED HF PROCESS YELLOW), recipe E4776.05 (costing, live): 5UC0865 is a sub-component
    18805 => [
        ing(269002, 1, 0.2, 101111, 'VEC4713', 'EPOXY ACRYLATE', null, null, 'Raw Material'),
        ing(269003, 2, 0.2189999999, 101118, 'VEC4705', 'MOD POLYESTER ACRYLATE', null, null, 'Raw Material'),
        ing(269004, 3, 0.0750000001, 101108, 'VEC4709', 'DENDRITIC POLYESTER ACRYLATE', null, null, 'Raw Material'),
        ing(269005, 4, 0.057, 101251, 'VEC4706', 'AROMATIC URETHANE ACRYLATE', null, null, 'Raw Material'),
        ing(269006, 5, 0.01, 101101, 'REC0505', 'GENORAD 16', null, null, 'Raw Material'),
        ing(269007, 6, 0.0254999999, 101106, 'SOC0403', 'GPTA', null, null, 'Raw Material'),
        ing(269008, 7, 0.04, 101106, 'SOC0403', 'GPTA', null, null, 'Raw Material'),
        ing(269009, 8, 0.1410000001, 101168, 'PGY0600', 'FGP PRINT YELLOW', null, null, 'Raw Material'),
        ing(269010, 9, 0.0075000001, 110012, 'PGW1203', 'AEROSIL 972W', null, null, 'Raw Material'),
        ing(269011, 10, 0.0350000001, 101245, 'PGW0601', 'TALC', null, null, 'Raw Material'),
        ing(269012, 11, 0.056, 101173, 'PGW0801', 'CHINA CLAY LITHOSPERSE', null, null, 'Raw Material'),
        ing(269013, 12, 0.01, 116515, 'WXC0300', 'PARAFFIN WAX BLEND', null, null, 'Raw Material'),
        ing(269014, 13, 0.104, 102760, '5UC0865', 'LED PHOTOINITIATOR COLORS', 5756, '5UC0865.04', 'Intermediate'),
        ing(269015, 14, 0.02, 101106, 'SOC0403', 'GPTA', null, null, 'Raw Material'),
    ],
    // 5UC0865.03 (live): TPO PHOTOINITIATOR ODC0811
    4329 => [
        ing(51776, 1, 0.3, 101123, 'ODC0813', '1173 PHOTOINITIATOR', null, null, 'Raw Material'),
        ing(51777, 2, 0.5749999999, 101125, 'ODC0811', 'TPO PHOTOINITIATOR', null, null, 'Raw Material'),
        ing(51769, 3, 0.0749999999, 101117, 'ODC0810', 'EMK PHOTOINITIATOR', null, null, 'Raw Material'),
        ing(51770, 4, 0.05, 101121, 'ODC0814', 'DETX PHOTOINITIATOR', null, null, 'Raw Material'),
    ],
    // 5UC0865.04 (costing, inactive): TPO ODC0817 instead
    5756 => [
        ing(67402, 1, 0.3, 101123, 'ODC0813', '1173 PHOTOINITIATOR', null, null, 'Raw Material'),
        ing(67403, 2, 0.5749999999, 106345, 'ODC0817', 'TPO', null, null, 'Raw Material'),
        ing(67400, 3, 0.0749999999, 101117, 'ODC0810', 'EMK PHOTOINITIATOR', null, null, 'Raw Material'),
        ing(67401, 4, 0.05, 101121, 'ODC0814', 'DETX PHOTOINITIATOR', null, null, 'Raw Material'),
    ],
    // E1902.02 (live): CARBAZOLE VIOLET FLUSH FLP0201
    5525 => [
        ing(64892, 1, 0.4515000001, 101268, '3AC3200', 'NO WAX / NO DRIER EXTENDER', 18315, '3AC3200.05', 'Intermediate'),
        ing(64893, 2, 0.02, 101252, '2AB0200', 'NO WAX / NO DRIER PANTONE PROCESS BLUE', 17923, '2AB0200.07', 'Intermediate'),
        ing(64894, 3, 0.0035, 100849, 'FLP0201', 'CARBAZOLE VIOLET FLUSH', null, null, 'Raw Material'),
        ing(64895, 4, 0.4, 101258, '2AK0100', 'NO WAX / NO DRIER PANTONE NEUTRAL BLACK', 17694, '2AK0100.05', 'Intermediate'),
        ing(64896, 5, 0.1249999999, 100868, 'PGW0301', 'MAGNESIUM CARBONATE LIGHT PE GD', null, null, 'Raw Material'),
    ],
    // E1902.03 (costing, inactive): ARIES QS CARBAZOLE VIOLET FLP0200 instead
    5768 => [
        ing(67530, 1, 0.4515000001, 101268, '3AC3200', 'NO WAX / NO DRIER EXTENDER', 18315, '3AC3200.05', 'Intermediate'),
        ing(67531, 2, 0.02, 101252, '2AB0200', 'NO WAX / NO DRIER PANTONE PROCESS BLUE', 17923, '2AB0200.07', 'Intermediate'),
        ing(67532, 3, 0.0035, 101141, 'FLP0200', 'ARIES QS CARBAZOLE VIOLET', null, null, 'Raw Material'),
        ing(67533, 4, 0.4, 101258, '2AK0100', 'NO WAX / NO DRIER PANTONE NEUTRAL BLACK', 17694, '2AK0100.05', 'Intermediate'),
        ing(67534, 5, 0.1249999999, 100868, 'PGW0301', 'MAGNESIUM CARBONATE LIGHT PE GD', null, null, 'Raw Material'),
    ],
];

/** Costing recipe row of $PK[$code]. */
$costingOf = static function (string $code) use ($PK): array {
    [$costingPk, $rows] = $PK[$code];
    foreach ($rows as $r) {
        if ($r['recipe_pk'] === $costingPk) {
            return $r;
        }
    }
    throw new \RuntimeException("no costing row for {$code}");
};

/* ------------------------------------------------------------------
 *  a. Live recipes
 * ----------------------------------------------------------------*/
echo "a. Live = active and published\n";
check(CIS::isLiveRecipe(0, 1) && CIS::isLiveRecipe('0', '1') && CIS::isLiveRecipe(false, true), 'Inactive 0 + IsPublished 1 is live (ints, strings, bools)');
check(!CIS::isLiveRecipe(1, 1) && !CIS::isLiveRecipe(0, 0) && !CIS::isLiveRecipe(1, 0), 'inactive, or not published, is not live');
check(!CIS::isLiveRecipe(null, 1) && !CIS::isLiveRecipe(0, null), 'NULL is not live');
check(CIS::liveRecipeSql('o') === '(o.Inactive = 0 AND o.IsPublished = 1)', 'SQL form of the rule', CIS::liveRecipeSql('o'));

// The fake CMS objects answer otherLiveRecipesSql() by identity with fixed
// rows, so its text is pinned here. The PK line is the only thing that
// makes a recipe "the item's recipe" (F1): without `pk.Context = 'PK'`
// the query also returns the pack recipes that have the item on a UI line
// (E3572 would get E3572-50, a formula recipe by isFormulaRecipe(): no
// dash in "E3572"). This exact text returned the 7 $OTHER_LIVE rows from
// CMS on 2026-12-16.
$normSql = static fn(string $sql): string => trim((string) preg_replace('/\s+/', ' ', $sql));
$EXPECTED_OTHER_LIVE_SQL = "SELECT pk.Item AS cms_item_pk, o.Recipe AS recipe_pk, o.RecipeNumber, o.Inactive, o.IsPublished,"
    . " CONVERT(varchar(23), o.DatePublished, 121) AS DatePublished,"
    . " (SELECT COUNT(*) FROM CMS.dbo.RecipeDetail ui WHERE ui.Recipe = o.Recipe AND ui.Context = 'UI') AS ui_line_count"
    . " FROM CMS.dbo.RecipeDetail pk"
    . " JOIN CMS.dbo.Recipe o ON o.Recipe = pk.Recipe"
    . " JOIN CMS.dbo.Item i ON i.Item = pk.Item"
    . " JOIN CMS.dbo.Recipe r ON r.Recipe = i.CostingRecipe"
    . " WHERE pk.Context = 'PK'"
    . " AND o.Recipe <> r.Recipe"
    . " AND (o.Inactive = 0 AND o.IsPublished = 1)"
    . " AND (r.RecipeNumber LIKE '%.%' OR i.ItemCode NOT LIKE '%-%')"
    . " AND (o.RecipeNumber LIKE '%.%' OR i.ItemCode NOT LIKE '%-%')"
    . " ORDER BY pk.Item, o.Recipe";
check($normSql(CIS::otherLiveRecipesSql()) === $EXPECTED_OTHER_LIVE_SQL,
    "otherLiveRecipesSql(): the item's recipes are its PK lines (pk.Context = 'PK', pk.Item), live, formula recipes, not the costing recipe",
    $normSql(CIS::otherLiveRecipesSql()));
check(CIS::recipeStateWords(1, 1) === 'inactive' && CIS::recipeStateWords(0, 0) === 'not published'
    && CIS::recipeStateWords(1, 0) === 'inactive and not published' && CIS::recipeStateWords(0, 1) === 'active and published',
    'recipe state in plain words');

/* ------------------------------------------------------------------
 *  b. chooseActiveRecipe() on real PK lines
 * ----------------------------------------------------------------*/
echo "\nb. chooseActiveRecipe() on real CMS rows\n";
$expectLive = [
    'E1618' => 'E1618.01', 'E1902' => 'E1902.02', 'E4409' => 'E4409.03', 'E4877' => 'E4877.03',
    'E6378' => 'E6378.01', '5UC0865' => '5UC0865.03', '5UC0866' => '5UC0866.01',
];
foreach ($expectLive as $code => $want) {
    $c = CIS::chooseActiveRecipe($code, $costingOf($code), $PK[$code][1]);
    check($c['rule'] === CIS::RECIPE_LIVE && $c['recipe']['RecipeNumber'] === $want,
        "{$code}: costing {$costingOf($code)['RecipeNumber']} is inactive -> {$want}", [$c['rule'], $c['recipe']['RecipeNumber']]);
}
$c = CIS::chooseActiveRecipe('E1902', $costingOf('E1902'), $PK['E1902'][1]);
check(CIS::activeRecipeNote($c) === 'active recipe; the CMS costing recipe E1902.03 is inactive', 'E1902 note in plain words', CIS::activeRecipeNote($c));
check(CIS::activeRecipeReason($c) === "the CMS costing recipe E1902.03 is inactive; E1902.02 is the item's active, published recipe", 'E1902 reason (check script)', CIS::activeRecipeReason($c));
$c = CIS::chooseActiveRecipe('E6378', $costingOf('E6378'), $PK['E6378'][1]);
check(CIS::activeRecipeNote($c) === 'active recipe; the CMS costing recipe E6379.01 is inactive', 'E6378: the costing recipe numbered for E6379 is inactive -> E6378.01', CIS::activeRecipeNote($c));

foreach (['2AK0100' => '2AK0100.05', 'E8274' => 'E8274.04'] as $code => $want) {
    $c = CIS::chooseActiveRecipe($code, $costingOf($code), $PK[$code][1]);
    check($c['rule'] === CIS::RECIPE_COSTING && $c['recipe']['RecipeNumber'] === $want && $c['live'] === [] && CIS::activeRecipeNote($c) === null,
        "{$code}: live costing recipe {$want}; the unpublished active draft is ignored", [$c['rule'], $c['recipe']['RecipeNumber'], $c['live']]);
    // Even with the costing recipe made inactive, an unpublished draft is never used.
    $off = array_merge($costingOf($code), ['Inactive' => 1]);
    $c = CIS::chooseActiveRecipe($code, $off, $PK[$code][1]);
    check($c['rule'] === CIS::RECIPE_NONE_LIVE && $c['recipe']['RecipeNumber'] === $want,
        "{$code}: costing recipe inactive and only a draft active -> nothing live, the costing recipe is kept", [$c['rule'], $c['recipe']['RecipeNumber']]);
}
$c = CIS::chooseActiveRecipe('E3572', $costingOf('E3572'), $PK['E3572'][1]);
check($c['rule'] === CIS::RECIPE_NONE_LIVE && $c['recipe']['RecipeNumber'] === 'E3572.02' && CIS::activeRecipeNote($c) === null,
    'E3572 (discontinued, nothing live): costing recipe E3572.02 kept, no note', [$c['rule'], $c['recipe']['RecipeNumber']]);
check(CIS::activeRecipeReason($c) === 'the CMS costing recipe E3572.02 is inactive and the item has no other active, published recipe, so the sync keeps the costing recipe',
    'E3572 reason', CIS::activeRecipeReason($c));
$c = CIS::chooseActiveRecipe('E1325', $costingOf('E1325'), $PK['E1325'][1]);
check($c['rule'] === CIS::RECIPE_COSTING && $c['recipe']['RecipeNumber'] === 'E1325', 'E1325 (dotless recipe E1325): its costing recipe', [$c['rule'], $c['recipe']['RecipeNumber']]);
$c = CIS::chooseActiveRecipe('E6143', $costingOf('E6143'), $PK['E6143'][1]);
check($c['rule'] === CIS::RECIPE_COSTING && $c['recipe']['RecipeNumber'] === 'E6143.03' && CIS::activeRecipeReason($c) === 'the CMS costing recipe E6143.03 is active and published',
    'E6143 (normal item): costing recipe E6143.03', [$c['rule'], $c['recipe']['RecipeNumber']]);

/* ------------------------------------------------------------------
 *  c. Nothing else changes (the 13 rows without a live costing recipe)
 * ----------------------------------------------------------------*/
echo "\nc. Only the 7 items with an inactive costing recipe and a live recipe change\n";
$liveByItem = [];
foreach ($OTHER_LIVE as $row) {
    $liveByItem[(int) $row['cms_item_pk']][] = $row;
}
$changed = [];
$kept    = [];
foreach ($NOT_LIVE as $row) {
    $out = CIS::applyActiveRecipe($row, $liveByItem[(int) $row['cms_item_pk']] ?? []);
    if ($out['cms_recipe_pk'] !== (int) $row['cms_recipe_pk']) {
        $changed[$out['ItemCode']] = $out['RecipeNumber'];
    } else {
        $kept[$out['ItemCode']] = $out['RecipeNumber'] . ':' . $out['recipe_rule'];
    }
}
ksort($changed);
$want = $expectLive;
ksort($want);
check($changed === $want, 'changed: exactly E1618, E1902, E4409, E4877, E6378, 5UC0865, 5UC0866 to their live recipe', $changed);
check($kept === ['E2296' => 'E2296.01:none_live', 'E3572' => 'E3572.02:none_live', 'E3574' => 'E3574.03:none_live',
                 'E4838' => 'E4838.02:none_live', 'E5037' => 'E5037.01:none_live', 'E5095' => 'E5095.01:none_live'],
    'the 6 discontinued items keep their costing recipe', $kept);
$e1902 = CIS::applyActiveRecipe($NOT_LIVE[3], $liveByItem[102957]);
check($e1902['cms_recipe_pk'] === 5525 && $e1902['RecipeNumber'] === 'E1902.02' && $e1902['costing_recipe_pk'] === 5768
    && $e1902['costing_recipe_number'] === 'E1902.03' && $e1902['ingredient_count'] === 5 && $e1902['recipe_rule'] === CIS::RECIPE_LIVE,
    'E1902 row: recipe used E1902.02 (5 lines), costing recipe E1902.03 kept for display', $e1902);
check(CIS::recipeUsedLabel($e1902) === 'E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)', 'label: "E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)"', CIS::recipeUsedLabel($e1902));
// The other 6,053 items: a live costing recipe is used whatever else is live.
$liveCosting = ['cms_item_pk' => 111519, 'ItemCode' => 'E6143', 'Description' => 'PULSE UV PANTONE 108 YELLOW', 'cms_recipe_pk' => 22485, 'RecipeNumber' => 'E6143.03',
                'costing_inactive' => 0, 'costing_is_published' => 1, 'costing_date_published' => '2026-12-10 10:40:59.537', 'ingredient_count' => 4];
$newer = ['cms_item_pk' => 111519, 'recipe_pk' => 99999, 'RecipeNumber' => 'E6143.04', 'Inactive' => 0, 'IsPublished' => 1, 'DatePublished' => '2026-12-15 00:00:00.000', 'ui_line_count' => 9];
$out = CIS::applyActiveRecipe($liveCosting, [$newer]);
check($out['cms_recipe_pk'] === 22485 && $out['recipe_rule'] === CIS::RECIPE_COSTING && $out['recipe_note'] === null && $out['ingredient_count'] === 4,
    'a live costing recipe is used even when a newer recipe is also live', $out);
check(CIS::itemsNotOnCostingRecipe([$out, $e1902]) === ['E1902' => 'E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)'],
    'itemsNotOnCostingRecipe() lists only items on another recipe');

/* ------------------------------------------------------------------
 *  d. Tie-break and skipped rows (synthetic)
 * ----------------------------------------------------------------*/
echo "\nd. Several live recipes (none in CMS today)\n";
$costing = rcp(50, 'X100.05', 1, 1, '2025-01-01 00:00:00.000');
$rows = [
    rcp(10, 'X100.01', 0, 1, '2021-03-01 08:00:00.000'),
    rcp(5,  'X100.02', 0, 1, '2022-06-01 08:00:00.000'),
    rcp(7,  'X100.03', 0, 1, '2022-06-01 08:00:00.000'),
    rcp(9,  'X100.04', 0, 1, null),
];
$c = CIS::chooseActiveRecipe('X100', $costing, $rows);
check($c['recipe']['recipe_pk'] === 7 && array_column($c['live'], 'recipe_pk') === [7, 5, 10, 9],
    'latest DatePublished first, then the highest Recipe pk; no date last', array_column($c['live'], 'recipe_pk'));
check(CIS::activeRecipeReason($c) === "the CMS costing recipe X100.05 is inactive; X100.03 is the item's active, published recipe (the latest published of 4)", 'reason names the choice', CIS::activeRecipeReason($c));
$c = CIS::chooseActiveRecipe('X100', $costing, array_reverse($rows));
check($c['recipe']['recipe_pk'] === 7, 'the order of the rows does not matter');
$c = CIS::chooseActiveRecipe('X100-1G', rcp(60, 'X100.06', 1, 1, null), [rcp(61, 'X100-1G', 0, 1, '2026-01-01 00:00:00.000'), rcp(62, 'X100.07', 0, 0, '2026-02-01 00:00:00.000')]);
check($c['rule'] === CIS::RECIPE_NONE_LIVE && $c['recipe']['recipe_pk'] === 60, 'a pack-recipe number (X100-1G for a pack-extension code) and a draft are not candidates', [$c['rule'], $c['recipe']['recipe_pk']]);
$c = CIS::chooseActiveRecipe('X100', $costing, [$costing, rcp(10, 'X100.01', 0, 1, '2021-03-01 08:00:00.000'), rcp(10, 'X100.01', 0, 1, '2021-03-01 08:00:00.000')]);
check($c['recipe']['recipe_pk'] === 10 && count($c['live']) === 1, 'the costing recipe itself and duplicate PK lines are skipped', $c['live']);
$c = CIS::chooseActiveRecipe('X100', $costing, []);
check($c['rule'] === CIS::RECIPE_NONE_LIVE && $c['recipe'] === $costing, 'no recipes at all: the costing recipe');

/* ------------------------------------------------------------------
 *  Fakes
 * ----------------------------------------------------------------*/

final class ActiveFakeCms extends CMSDatabase
{
    /** @var list<string> */
    public array $queries = [];
    /** @var list<int> */
    public array $recipeCalls = [];

    public function __construct(private array $items, private array $otherLive, private array $recipes)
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
            $this->queries[] = 'items';
            return $this->items;
        }
        if ($sql === CIS::otherLiveRecipesSql()) {
            $this->queries[] = 'other_live';
            return $this->otherLive;
        }
        if (str_contains($sql, 'FROM CMS.dbo.RecipeDetail rd') && str_contains($sql, 'WHERE rd.Recipe = ?')) {
            $pk = (int) $params[0];
            $this->recipeCalls[] = $pk;
            return $this->recipes[$pk] ?? [];
        }
        if ($sql === CIS::glGroupRawMaterialSql()) {
            return [];
        }
        throw new \RuntimeException('unexpected CMS query: ' . substr((string) preg_replace('/\s+/', ' ', $sql), 0, 160));
    }
}

final class ActiveFakeDb extends Database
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
            return [];
        }
        throw new \RuntimeException('unexpected DB query: ' . substr($s, 0, 160));
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $s = self::norm($sql);
        if (str_contains($s, 'INFORMATION_SCHEMA.COLUMNS')) {
            return null;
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
        if ($table !== 'cms_import_log' || $where !== 'id = ?') {
            throw new \RuntimeException("unexpected update of {$table}");
        }
        $this->log[(int) $whereParams[0]] = array_merge($this->log[(int) $whereParams[0]], $data);
        return 1;
    }
}

$db = new ActiveFakeDb();
$instance = new ReflectionProperty(Database::class, 'instance');
$instance->setAccessible(true);
$instance->setValue(null, $db);   // RawMaterial::create() uses the singleton

$service = static function (ActiveFakeCms $cms) use ($db): CIS {
    $svc = (new ReflectionClass(CIS::class))->newInstanceWithoutConstructor();
    foreach (['cms' => $cms, 'db' => $db] as $prop => $val) {
        $rp = new ReflectionProperty(CIS::class, $prop);
        $rp->setAccessible(true);
        $rp->setValue($svc, $val);
    }
    return $svc;
};
$phase = static function (CIS $svc, string $name, array $args) {
    $m = new ReflectionMethod(CIS::class, $name);
    $m->setAccessible(true);
    return $m->invokeArgs($svc, $args);
};
$sorted = static function (array $a): array {
    $a = array_values(array_unique($a));
    sort($a);
    return $a;
};

/* ------------------------------------------------------------------
 *  e. getAvailableItems(): status against the recipe used
 * ----------------------------------------------------------------*/
echo "\ne. getAvailableItems() and preview() on a fake CMS\n";
$byCode = array_column($NOT_LIVE, null, 'ItemCode');
$itemRows = [$byCode['E1902'], $byCode['E3572'], $byCode['E4409'], $byCode['E6378'], $liveCosting];
$cms = new ActiveFakeCms($itemRows, $OTHER_LIVE, $RECIPES);
$svc = $service($cms);

// Already imported: E1902 from its costing recipe E1902.03 (the import
// before this change), E4409 already from its live recipe, E6378 from the
// costing recipe numbered E6379.01, E3572 and E6143 from their costing recipes.
$fgId = 1;
foreach (['E1902' => 'E1902.03', 'E3572' => 'E3572.02', 'E4409' => 'E4409.03', 'E6378' => 'E6379.01', 'E6143' => 'E6143.03'] as $code => $logged) {
    $db->fg[$fgId] = $code;
    $db->log[100 + $fgId] = ['cms_item_code' => $code, 'cms_item_pk' => 0, 'cms_recipe_number' => $logged, 'cms_recipe_pk' => 0, 'entity_type' => 'finished_good', 'entity_id' => $fgId];
    $fgId++;
}
$items = array_column($svc->getAvailableItems(), null, 'ItemCode');
check($cms->queries === ['items', 'other_live'], 'two CMS queries for the whole list (not one per item)', $cms->queries);
check(($items['E1902']['import_status'] ?? null) === 'revised' && $items['E1902']['RecipeNumber'] === 'E1902.02' && $items['E1902']['cms_recipe_pk'] === 5525
    && $items['E1902']['last_recipe'] === 'E1902.03' && $items['E1902']['costing_recipe_number'] === 'E1902.03',
    'E1902 logged with its costing recipe E1902.03 -> revised, with the live recipe E1902.02', $items['E1902'] ?? null);
check(($items['E4409']['import_status'] ?? null) === 'current' && $items['E4409']['RecipeNumber'] === 'E4409.03',
    'E4409 logged with its live recipe E4409.03 -> current', $items['E4409'] ?? null);
check(($items['E6378']['import_status'] ?? null) === 'revised' && $items['E6378']['RecipeNumber'] === 'E6378.01' && $items['E6378']['last_recipe'] === 'E6379.01',
    'E6378 logged with E6379.01 -> revised, with E6378.01', $items['E6378'] ?? null);
check(($items['E3572']['import_status'] ?? null) === 'current' && $items['E3572']['RecipeNumber'] === 'E3572.02' && ($items['E6143']['import_status'] ?? null) === 'current',
    'E3572 (nothing live) and E6143 (live costing recipe) are current');
check(sprintf('Updated from CMS recipe %s (was %s)', $items['E1902']['RecipeNumber'], $items['E1902']['last_recipe']) === 'Updated from CMS recipe E1902.02 (was E1902.03)',
    'the formula note reads "Updated from CMS recipe E1902.02 (was E1902.03)"');

// Same recipe moved in CMS as well (the costing recipe is now E1902.02): still the same answer.
$moved = array_merge($byCode['E1902'], ['cms_recipe_pk' => 5525, 'RecipeNumber' => 'E1902.02', 'costing_inactive' => 0, 'costing_date_published' => '2020-02-04 11:52:25.353']);
$svcMoved = $service(new ActiveFakeCms([$moved], [], $RECIPES));
$m = $svcMoved->getAvailableItems()[0];
check($m['import_status'] === 'revised' && $m['RecipeNumber'] === 'E1902.02' && $m['recipe_rule'] === CIS::RECIPE_COSTING && $m['recipe_note'] === null,
    'CMS also moves the costing recipe to E1902.02: revised the same way, no note', $m);
// Logged recipe = the live one: current.
$db->log[101]['cms_recipe_number'] = 'E1902.02';
$items2 = array_column($svc->getAvailableItems(), null, 'ItemCode');
check($items2['E1902']['import_status'] === 'current', 'E1902 logged with E1902.02 -> current (nothing to do)', $items2['E1902']);
$db->log[101]['cms_recipe_number'] = 'E1902.03';

$cms->recipeCalls = [];
$preview = $svc->preview();
$upd = array_column($preview['fg_to_update'], null, 'code');
check(array_keys($upd) === ['E1902', 'E6378'], 'preview: E1902 and E6378 under Revised Formulas', array_keys($upd));
check(($upd['E1902']['old_recipe'] ?? null) === 'E1902.03' && $upd['E1902']['new_recipe'] === 'E1902.02'
    && $upd['E1902']['new_recipe_label'] === 'E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)',
    'preview: E1902.03 -> "E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)"', $upd['E1902'] ?? null);
check(($preview['recipe_not_costing'] ?? null) === [
        'E1902' => 'E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)',
        'E4409' => 'E4409.03 (active recipe; the CMS costing recipe E4409.02 is inactive)',
        'E6378' => 'E6378.01 (active recipe; the CMS costing recipe E6379.01 is inactive)',
    ], 'preview: the items not on their costing recipe', $preview['recipe_not_costing'] ?? null);
check(in_array(5525, $cms->recipeCalls, true) && !in_array(5768, $cms->recipeCalls, true), 'preview reads E1902.02, never E1902.03', $cms->recipeCalls);
check(in_array('FLP0201', $preview['rm_to_create'], true) && !in_array('FLP0200', $preview['rm_to_create'], true),
    'preview: E1902.02\'s FLP0201 is a raw material to create, E1902.03\'s FLP0200 is not', $preview['rm_to_create']);

/* ------------------------------------------------------------------
 *  f. Phase 2: a sub-component is scanned through the recipe used
 * ----------------------------------------------------------------*/
echo "\nf. Phase 2 scans 5UC0865 inside E4776 through 5UC0865.03\n";
$lookup = CIS::subRecipeLookup([CIS::applyActiveRecipe($byCode['5UC0865'], $liveByItem[102760])]);
$fgNone = CIS::finishedGoodCodeLookup([]);
$noLines = static fn(int $pk): array => [];
$scanOld = CIS::planRecipeScan($RECIPES[18805], $fgNone, $noLines);
$scanNew = CIS::planRecipeScan($RECIPES[18805], $fgNone, $noLines, $lookup);
check($scanOld['sub_recipes'] === [5756] && $scanNew['sub_recipes'] === [4329], 'E4776.05: sub-recipe 5UC0865.04 by default (costing), 5UC0865.03 with the lookup', [$scanOld['sub_recipes'], $scanNew['sub_recipes']]);
check($lookup(['ingredient_item_pk' => 999, 'ingredient_costing_recipe' => 1234]) === 1234, 'an ingredient outside the item list keeps its costing recipe');
// A pack size whose contents include 5UC0865 (synthetic pack recipe 9001)
$packLine = ing(1, 1, 0.5, 990001, 'ZPACK-1G', 'PACK OF 5UC0865', 9001, 'ZPACK-1G', 'Finished Good');
$packLines = static fn(int $pk): array => $pk === 9001 ? [
    ing(2, 1, 1.0, 102760, '5UC0865', 'LED PHOTOINITIATOR COLORS', 5756, '5UC0865.04', 'Intermediate'),
    ing(3, 2, 0.1, 990002, 'PAIL', 'PAIL', null, null, 'Packaging'),
] : [];
check(CIS::planRecipeScan([$packLine], $fgNone, $packLines, $lookup)['sub_recipes'] === [4329], 'pack contents: 5UC0865 inside a pack size is scanned through 5UC0865.03 too');

$e4776 = ['cms_item_pk' => 102774, 'ItemCode' => 'E4776', 'Description' => 'UV LED HF PROCESS YELLOW', 'cms_recipe_pk' => 18805, 'RecipeNumber' => 'E4776.05',
          'costing_inactive' => 0, 'costing_is_published' => 1, 'costing_date_published' => '2026-02-19 14:54:58.147', 'ingredient_count' => 14];
$db2 = new ActiveFakeDb();
$instance->setValue(null, $db2);
$db = $db2;
$cms2 = new ActiveFakeCms([$byCode['5UC0865'], $e4776], $OTHER_LIVE, $RECIPES);
$svc2 = $service($cms2);
$items = $svc2->getAvailableItems();
check(array_column($items, 'RecipeNumber', 'ItemCode') === ['5UC0865' => '5UC0865.03', 'E4776' => 'E4776.05'] && array_column($items, 'import_status') === ['new', 'new'],
    'both new: 5UC0865 with 5UC0865.03, E4776 with E4776.05', array_column($items, 'RecipeNumber', 'ItemCode'));
$preview = $svc2->preview();
$results = ['fg_created' => [], 'fg_skipped' => [], 'rm_created' => [], 'rm_skipped' => [], 'errors' => [], 'rm_flagged_in_formula' => []];
$db2->fg = [1 => '5UC0865', 2 => 'E4776'];   // Phase 1 made them
$cms2->recipeCalls = [];
$rmMap = $phase($svc2, 'importRawMaterials', [$items, null, &$results]);
check(!in_array(5756, $cms2->recipeCalls, true) && in_array(4329, $cms2->recipeCalls, true), 'Phase 2 never reads the inactive costing recipe 5UC0865.04', $cms2->recipeCalls);
// Phase 2 (the recipe scan) only: in a full sync the GL-group import
// (Phase 2a) still creates ODC0817, which is in the Raw Material GL group.
check(in_array('ODC0811', $results['rm_created'], true) && !in_array('ODC0817', $results['rm_created'], true),
    'Phase 2 creates ODC0811 (5UC0865.03), not ODC0817 (only in 5UC0865.04)', $results['rm_created']);
check($sorted($results['rm_created']) === $sorted($preview['rm_to_create']), 'preview lists exactly what Phase 2 creates', [$results['rm_created'], $preview['rm_to_create']]);
check($results['errors'] === [], 'no errors', $results['errors']);
$plan = CIS::planFormulaLines('E4776', $RECIPES[18805], ['5UC0865' => 1, 'E4776' => 2], $rmMap, $noLines);
check($plan['error'] === null && count($plan['lines']) === 14, 'Phase 3: E4776.05 resolves with the raw materials Phase 2 made', $plan['error']);
$plan = CIS::planFormulaLines('5UC0865', $RECIPES[4329], ['5UC0865' => 1, 'E4776' => 2], $rmMap, $noLines);
check($plan['error'] === null && array_sum(array_column($plan['lines'], 'pct')) === 100.0, 'Phase 3: 5UC0865.03 totals 100%', $plan);

/* ------------------------------------------------------------------
 *  g. Pages, check script, formula note
 * ----------------------------------------------------------------*/
echo "\ng. Pages, check script and formula note\n";
$src = (string) file_get_contents($basePath . '/src/Services/CMSImportService.php');
$gai = fn_body($src, 'public function getAvailableItems(');
check(substr_count($gai, 'self::otherLiveRecipesSql()') === 1 && str_contains($gai, 'self::applyActiveRecipe($item,'), 'getAvailableItems(): one extra query, then the PHP rule');
$p2 = fn_body($src, 'private function importRawMaterials(');
check(str_contains($p2, '$subRecipe = self::subRecipeLookup($items);') && str_contains($p2, 'self::planRecipeScan($this->getRecipeIngredients($recipePk), $fgCodeFor, $recipeLines, $subRecipe)'),
    'Phase 2 passes the recipe-used lookup to planRecipeScan()');
$if = fn_body($src, 'private function importFormulas(');
check(str_contains($if, "sprintf('Updated from CMS recipe %s (was %s)', \$item['RecipeNumber'] ?? '', \$item['last_recipe'])")
    && str_contains($if, "\$item['RecipeNumber'],\n                    (int) \$item['cms_recipe_pk'],"),
    'importFormulas(): note and import log use the recipe the sync uses');
$pv = (string) file_get_contents($basePath . '/src/Views/cms-import/preview.php');
check(str_contains($pv, "e(\$upd['new_recipe_label'] ?? \$upd['new_recipe'])") && str_contains($pv, "\$preview['recipe_not_costing']"), 'preview page shows the recipe used and why');
$ix = (string) file_get_contents($basePath . '/src/Views/cms-import/index.php');
check(str_contains($ix, 'CMSImportService::itemsNotOnCostingRecipe($items)') && str_contains($ix, 'use their active recipe, not the CMS costing recipe'), 'CMS Import page lists items not on their costing recipe');
$chk = (string) file_get_contents($basePath . '/scripts/cms-check-item.php');
check(str_contains($chk, 'CMSImportService::chooseActiveRecipe(') && str_contains($chk, 'CMSImportService::activeRecipeReason($choice)')
    && str_contains($chk, "WHERE pk.Item = ? AND pk.Context = 'PK'"), 'scripts/cms-check-item.php lists the PK-line recipes and uses the same rule');
check(str_contains($chk, 'JOIN CMS.dbo.RecipeDetail pk ON pk.Recipe = pr.Recipe AND pk.Context = \'PK\'')
    && str_contains($chk, "CMSImportService::liveRecipeSql('pr')")
    && str_contains($chk, '$cms->fetchAll(CMSImportService::otherLiveRecipesSql())')
    && str_contains($chk, "CMSImportService::parentRecipeUse(\$p, \$otherLiveByItem[(int) \$p['parent_item_pk']] ?? [])"),
    'scripts/cms-check-item.php: "Used as an ingredient in" lists live non-costing recipes too and marks what the sync reads (same rows and rule as the sync)');
check(str_contains($chk, "PublishClock::display((string) \$current['created_at'], 'Y-m-d H:i:s')"),
    'scripts/cms-check-item.php: the current formula time (stored UTC) is shown in the admin time zone');

/* ------------------------------------------------------------------
 *  h. Check script: which parent recipes the sync reads
 * ----------------------------------------------------------------*/
echo "\nh. parentRecipeUse() on real CMS rows (\"Used as an ingredient in\")\n";
$otherLiveByItem = [];
foreach ($OTHER_LIVE as $row) {
    $otherLiveByItem[(int) $row['cms_item_pk']][] = $row;
}
/** One cms-check-item.php parent row (CMS, 2026-12-16). */
function parent_row(int $itemPk, string $code, int $recipePk, string $recipe, int $costingPk, string $costingNumber, int $inactive, int $published, ?string $date): array
{
    return [
        'parent_item_pk' => $itemPk, 'parent_code' => $code, 'parent_desc' => '', 'parent_recipe_pk' => $recipePk, 'parent_recipe' => $recipe,
        'costing_pk' => $costingPk, 'costing_number' => $costingNumber, 'costing_inactive' => $inactive,
        'costing_is_published' => $published, 'costing_date_published' => $date,
    ];
}
$use = static fn(array $p): array => CIS::parentRecipeUse($p, $otherLiveByItem[(int) $p['parent_item_pk']] ?? []);

// ODC0817 (TPO) is only in the inactive costing recipes 5UC0865.04 and
// 5UC0866.02; the sync uses 5UC0865.03 and 5UC0866.01, which have ODC0811.
$u = $use(parent_row(102760, '5UC0865', 5756, '5UC0865.04', 5756, '5UC0865.04', 1, 1, '2020-03-04 08:23:08.607'));
check($u === ['read' => false, 'note' => 'not used by the sync: 5UC0865 uses 5UC0865.03, its active recipe'], 'ODC0817 in 5UC0865.04: not read by the sync', $u);
$u = $use(parent_row(105995, '5UC0866', 5474, '5UC0866.02', 5474, '5UC0866.02', 1, 1, '2020-01-29 12:28:02.620'));
check($u === ['read' => false, 'note' => 'not used by the sync: 5UC0866 uses 5UC0866.01, its active recipe'], 'ODC0817 in 5UC0866.02: not read by the sync', $u);
// ODC0811 is in the live 5UC0865.03 and 5UC0866.01 (not costing recipes)
$u = $use(parent_row(102760, '5UC0865', 4329, '5UC0865.03', 5756, '5UC0865.04', 1, 1, '2020-03-04 08:23:08.607'));
check($u === ['read' => true, 'note' => 'active recipe; the CMS costing recipe 5UC0865.04 is inactive'], 'ODC0811 in 5UC0865.03: read (the active recipe)', $u);
$u = $use(parent_row(105995, '5UC0866', 4357, '5UC0866.01', 5474, '5UC0866.02', 1, 1, '2020-01-29 12:28:02.620'));
check($u === ['read' => true, 'note' => 'active recipe; the CMS costing recipe 5UC0866.02 is inactive'], 'ODC0811 in 5UC0866.01: read (the active recipe)', $u);
// A live costing recipe (ODC0811 in 2UB02125.10) and a pack recipe (E1902 in E1902-10): read, as before
$u = $use(parent_row(113585, '2UB02125', 20377, '2UB02125.10', 20377, '2UB02125.10', 0, 1, '2026-08-04 17:08:48.697'));
check($u === ['read' => true, 'note' => null], 'ODC0811 in 2UB02125.10 (live costing recipe): read, no note', $u);
$u = $use(parent_row(102958, 'E1902-10', 2333, 'E1902-10', 2333, 'E1902-10', 0, 1, null));
check($u === ['read' => true, 'note' => null], 'E1902 in the pack recipe E1902-10: read through the pack lines, as before', $u);
// A discontinued item keeps its inactive costing recipe (rule 3): read
$u = $use(parent_row(101520, 'E3572', 3279, 'E3572.02', 3279, 'E3572.02', 1, 1, '2019-04-29 18:29:01.050'));
check($u === ['read' => true, 'note' => null], 'E3572.02 (nothing live): read, the sync keeps the costing recipe', $u);
// A live recipe the sync does not choose (synthetic: the costing recipe is live too)
$u = CIS::parentRecipeUse(parent_row(900, 'E9000', 902, 'E9000.02', 901, 'E9000.01', 0, 1, '2026-01-01 00:00:00.000'),
    [['cms_item_pk' => 900, 'recipe_pk' => 902, 'RecipeNumber' => 'E9000.02', 'Inactive' => 0, 'IsPublished' => 1, 'DatePublished' => '2026-02-01 00:00:00.000', 'ui_line_count' => 3]]);
check($u === ['read' => false, 'note' => 'not used by the sync: E9000 uses E9000.01, its costing recipe'], 'a live recipe beside a live costing recipe: not read', $u);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
