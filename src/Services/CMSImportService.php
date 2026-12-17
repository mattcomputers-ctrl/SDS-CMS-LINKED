<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;
use SDS\Models\FinishedGood;
use SDS\Models\Formula;
use SDS\Models\RawMaterial;

/**
 * CMSImportService — imports items and recipes from the CMS MSSQL database
 * into the SDS system as finished goods with formulas, and raw materials.
 *
 * Designed to be run repeatedly from the web interface:
 *   - New CMS items → created as finished goods or raw materials
 *   - Existing items whose active recipe (chooseActiveRecipe(): the
 *     CostingRecipe, or the recipe made active in CMS when the costing
 *     recipe is not) has a different number → formula updated
 *     (new formula version created in the SDS system)
 *   - Existing items with the same recipe → skipped
 *
 * Key classification:
 *   - CMS Items with a formula recipe (isFormulaRecipe()) → Finished Goods
 *   - Recipe ingredients (RecipeDetail Context='UI') that do NOT have their
 *     own CostingRecipe → Raw Materials
 *   - Recipe ingredients with a formula recipe → Finished Good
 *     sub-components (linked via finished_good_component_id)
 *   - Recipe ingredients with a pack recipe (a pack size) → the finished
 *     good they are a pack size of, else their contents (resolveRecipeLine())
 */
class CMSImportService
{
    private CMSDatabase $cms;
    private Database $db;

    public function __construct()
    {
        $this->cms = CMSDatabase::getInstance();
        $this->db  = Database::getInstance();
    }

    /* ------------------------------------------------------------------
     *  Query CMS data
     * ----------------------------------------------------------------*/

    /**
     * Get all CMS items whose CostingRecipe is a formula recipe, each with
     * the recipe the sync uses (chooseActiveRecipe()) as cms_recipe_pk /
     * RecipeNumber / ingredient_count. Also: costing_recipe_pk and
     * costing_recipe_number (the CMS costing recipe, for display),
     * recipe_rule (RECIPE_* constant) and recipe_note (plain words when
     * the recipe used is not the costing recipe, else null).
     *
     * Each item is tagged with its SDS-system status:
     *   - 'new'       — not yet imported
     *   - 'current'   — imported, same recipe number
     *   - 'revised'   — imported, but the recipe number the sync uses has
     *                   changed (a new costing recipe, or an old recipe made
     *                   active again in CMS), or is NULL in the log: its
     *                   first formula failed, see retryFormulaNextSync(),
     *                   so it is tried again
     */
    public function getAvailableItems(): array
    {
        $items = $this->cms->fetchAll(
            "SELECT
                i.Item AS cms_item_pk,
                i.ItemCode,
                i.Description,
                r.Recipe AS cms_recipe_pk,
                r.RecipeNumber,
                r.Inactive AS costing_inactive,
                r.IsPublished AS costing_is_published,
                CONVERT(varchar(23), r.DatePublished, 121) AS costing_date_published,
                (SELECT COUNT(*) FROM CMS.dbo.RecipeDetail rd
                 WHERE rd.Recipe = r.Recipe AND rd.Context = 'UI') AS ingredient_count
             FROM CMS.dbo.Item i
             JOIN CMS.dbo.Recipe r ON i.CostingRecipe = r.Recipe
             WHERE i.CostingRecipe IS NOT NULL
               AND " . self::formulaRecipeSql('i', 'r') . "
             ORDER BY i.ItemCode"
        );
        // The SQL above narrows the rows; isFormulaRecipe() is the rule.
        $items = array_values(array_filter(
            $items,
            static fn(array $i): bool => self::isFormulaRecipe((string) ($i['ItemCode'] ?? ''), (string) ($i['RecipeNumber'] ?? ''))
        ));

        // The recipe the sync uses: one more query for the whole sync (the
        // items' other active, published recipes), then the PHP rule.
        $otherLive = [];
        foreach ($this->cms->fetchAll(self::otherLiveRecipesSql()) as $row) {
            $otherLive[(int) $row['cms_item_pk']][] = $row;
        }
        foreach ($items as &$item) {
            $item = self::applyActiveRecipe($item, $otherLive[(int) $item['cms_item_pk']] ?? []);
        }
        unset($item);

        // Load import log for FGs — keyed by item code
        $importLog = $this->getImportLogForFinishedGoods();

        foreach ($items as &$item) {
            $code = $item['ItemCode'];
            $log = $importLog[$code] ?? null;

            if ($log === null) {
                $item['import_status'] = 'new';
                $item['sds_entity_id'] = null;
                $item['last_recipe']   = null;
            } elseif ($log['cms_recipe_number'] !== $item['RecipeNumber']) {
                $item['import_status'] = 'revised';
                $item['sds_entity_id'] = (int) $log['entity_id'];
                $item['last_recipe']   = $log['cms_recipe_number'];
            } else {
                $item['import_status'] = 'current';
                $item['sds_entity_id'] = (int) $log['entity_id'];
                $item['last_recipe']   = $log['cms_recipe_number'];
            }
        }
        unset($item);

        return $items;
    }

    /**
     * Get the recipe detail (ingredients) for a CMS recipe, with each line
     * item's GL group name (ingredient_gl_group: 'Packaging' lines of a
     * pack recipe are not product contents).
     */
    public function getRecipeIngredients(int $cmsRecipePk): array
    {
        return $this->cms->fetchAll(
            "SELECT
                rd.RecipeDetail,
                rd.Line,
                rd.QtyReqd,
                ing.Item AS ingredient_item_pk,
                ing.ItemCode AS ingredient_code,
                ing.Description AS ingredient_description,
                ing.CostingRecipe AS ingredient_costing_recipe,
                ing_r.RecipeNumber AS ingredient_recipe_number,
                ing_g.Description AS ingredient_gl_group
             FROM CMS.dbo.RecipeDetail rd
             JOIN CMS.dbo.Item ing ON rd.Item = ing.Item
             LEFT JOIN CMS.dbo.Recipe ing_r ON ing.CostingRecipe = ing_r.Recipe
             LEFT JOIN CMS.dbo.GLGroup ing_g ON ing_g.GLGroup = ing.GLGroup
             WHERE rd.Recipe = ? AND rd.Context = 'UI'
             ORDER BY rd.Line",
            [$cmsRecipePk]
        );
    }

    /* ------------------------------------------------------------------
     *  Formula recipes and pack recipes
     *
     *  A CMS item with a costing recipe is either a product with a formula
     *  (a "formula recipe": imported as a finished good) or a pack size of
     *  a product (a "pack recipe", e.g. 5545-1GT: packaging plus the
     *  product). Owner, 2026-12-16: "A dotless recipe is in error. It was
     *  a data entry error by a human, but we cannot change a recipe number
     *  once it has been created so it's stuck in the system forever."
     *  (E1325, recipe number E1325.) So a recipe whose number has no dot
     *  is still a formula recipe when the item code has no pack extension.
     *
     *  A recipe line that is a pack size of a finished good resolves to
     *  that finished good (by its pack-stripped base). A pack size of
     *  something that is not a finished good (E4846-50 = the Resale item
     *  E4846-3G in a 5 lb can) resolves to its contents: the pack recipe's
     *  lines that are not Packaging, when they total 100%.
     * ----------------------------------------------------------------*/

    /** GL group of pack recipe lines that are packaging, not contents. */
    public const PACKAGING_GL_GROUP = 'Packaging';

    /** Pack sizes inside pack sizes are followed this many levels deep. */
    public const PACK_MAX_DEPTH = 5;

    /** Pack contents count as 100% within this much (shares of 1). */
    public const PACK_TOTAL_TOLERANCE = 1e-6;

    /**
     * The formula-recipe rule (one definition for the whole import): the
     * costing recipe number contains a dot (E6143.03), or the item code
     * has no pack extension (E1325). Any other costing recipe is a pack
     * recipe. Only meaningful for an item that has a costing recipe.
     */
    public static function isFormulaRecipe(string $itemCode, ?string $recipeNumber): bool
    {
        return str_contains((string) $recipeNumber, '.')
            || strip_pack_extension($itemCode) === $itemCode;
    }

    /**
     * isFormulaRecipe() as a CMS SQL condition (item and recipe aliases).
     * strip_pack_extension() cuts at the first '-', so "no pack extension"
     * is "no '-' in the code".
     */
    public static function formulaRecipeSql(string $itemAlias = 'i', string $recipeAlias = 'r'): string
    {
        return "({$recipeAlias}.RecipeNumber LIKE '%.%' OR {$itemAlias}.ItemCode NOT LIKE '%-%')";
    }

    /* ------------------------------------------------------------------
     *  Which recipe the sync uses (owner, 2026-12-16)
     *
     *  "I want you to make sure that if we make an old recipe active it
     *  should generate a new sds for what is now the active recipe
     *  version." Making an old recipe active in CMS sets it Inactive = 0
     *  and the item's other recipes Inactive = 1, but CMS does not always
     *  move Item.CostingRecipe: E1902's costing recipe E1902.03 is
     *  inactive while production uses E1902.02 again.
     *
     *  A recipe is live when it is active and published (Inactive = 0
     *  AND IsPublished = 1). An item's recipes are those with a PK
     *  RecipeDetail line for the item. The sync uses (chooseActiveRecipe()):
     *    1. the costing recipe, when it is live;
     *    2. else the item's live formula recipe (several: the latest
     *       DatePublished, then the highest Recipe pk);
     *    3. else the costing recipe (nothing live: a discontinued item).
     *  Active drafts that were never published (2AK0100.03, E8274.03) are
     *  not live. Which items are formula items does not change: their
     *  costing recipe is a formula recipe, as before. When the recipe used
     *  changes, the item is 'revised' and gets a new formula version, which
     *  bulk publish turns into a new SDS version.
     * ----------------------------------------------------------------*/

    /** chooseActiveRecipe() rule 1: the costing recipe is live. */
    public const RECIPE_COSTING = 'costing';

    /** Rule 2: the costing recipe is not live; the item's live recipe is used. */
    public const RECIPE_LIVE = 'live';

    /** Rule 3: nothing is live; the costing recipe is used (as before). */
    public const RECIPE_NONE_LIVE = 'none_live';

    /**
     * Live = active and published in CMS (Recipe.Inactive = 0 AND
     * Recipe.IsPublished = 1). NULL counts as not live. Takes bit values
     * as the drivers return them (0/1, '0'/'1', bool).
     */
    public static function isLiveRecipe(mixed $inactive, mixed $isPublished): bool
    {
        return $inactive !== null && $isPublished !== null
            && (int) $inactive === 0 && (int) $isPublished === 1;
    }

    /** isLiveRecipe() as a CMS SQL condition (recipe alias). */
    public static function liveRecipeSql(string $recipeAlias = 'r'): string
    {
        return "({$recipeAlias}.Inactive = 0 AND {$recipeAlias}.IsPublished = 1)";
    }

    /**
     * CMS query (one per sync): for each item whose costing recipe is a
     * formula recipe, its other live formula recipes (PK line for the
     * item). Columns: cms_item_pk, recipe_pk, RecipeNumber, Inactive,
     * IsPublished, DatePublished (style 121, 'YYYY-MM-DD hh:mi:ss.mmm',
     * which sorts as text), ui_line_count. It narrows the rows;
     * chooseActiveRecipe() decides.
     */
    public static function otherLiveRecipesSql(): string
    {
        return "SELECT
                    pk.Item AS cms_item_pk,
                    o.Recipe AS recipe_pk,
                    o.RecipeNumber,
                    o.Inactive,
                    o.IsPublished,
                    CONVERT(varchar(23), o.DatePublished, 121) AS DatePublished,
                    (SELECT COUNT(*) FROM CMS.dbo.RecipeDetail ui
                     WHERE ui.Recipe = o.Recipe AND ui.Context = 'UI') AS ui_line_count
                 FROM CMS.dbo.RecipeDetail pk
                 JOIN CMS.dbo.Recipe o ON o.Recipe = pk.Recipe
                 JOIN CMS.dbo.Item i ON i.Item = pk.Item
                 JOIN CMS.dbo.Recipe r ON r.Recipe = i.CostingRecipe
                 WHERE pk.Context = 'PK'
                   AND o.Recipe <> r.Recipe
                   AND " . self::liveRecipeSql('o') . "
                   AND " . self::formulaRecipeSql('i', 'r') . "
                   AND " . self::formulaRecipeSql('i', 'o') . "
                 ORDER BY pk.Item, o.Recipe";
    }

    /**
     * Pure: the recipe the sync uses for a formula item (rules above).
     *
     * Recipe rows: recipe_pk, RecipeNumber, Inactive, IsPublished,
     * DatePublished ('YYYY-MM-DD hh:mi:ss.mmm' or null), any other keys
     * ride along. $recipes are the item's recipes (its PK lines); rows
     * that are not live, not a formula recipe for the item
     * (isFormulaRecipe()) or the costing recipe itself are skipped.
     *
     * @param array      $costing the item's CMS costing recipe
     * @param list<array> $recipes
     * @return array{recipe: array, rule: string, costing: array, live: list<array>}
     *         live = the item's live formula recipes other than the costing
     *         recipe, the chosen one first
     */
    public static function chooseActiveRecipe(string $itemCode, array $costing, array $recipes): array
    {
        $costingPk = (int) ($costing['recipe_pk'] ?? 0);
        $live = [];
        foreach ($recipes as $row) {
            $pk = (int) ($row['recipe_pk'] ?? 0);
            if ($pk === $costingPk || isset($live[$pk])
                || !self::isLiveRecipe($row['Inactive'] ?? null, $row['IsPublished'] ?? null)
                || !self::isFormulaRecipe($itemCode, (string) ($row['RecipeNumber'] ?? ''))) {
                continue;
            }
            $live[$pk] = $row;
        }
        // Latest DatePublished first (no date last), then the highest pk.
        uasort($live, static fn(array $a, array $b): int =>
            [(string) ($b['DatePublished'] ?? ''), (int) $b['recipe_pk']] <=> [(string) ($a['DatePublished'] ?? ''), (int) $a['recipe_pk']]);
        $live = array_values($live);

        if (self::isLiveRecipe($costing['Inactive'] ?? null, $costing['IsPublished'] ?? null)) {
            return ['recipe' => $costing, 'rule' => self::RECIPE_COSTING, 'costing' => $costing, 'live' => $live];
        }
        if ($live !== []) {
            return ['recipe' => $live[0], 'rule' => self::RECIPE_LIVE, 'costing' => $costing, 'live' => $live];
        }
        return ['recipe' => $costing, 'rule' => self::RECIPE_NONE_LIVE, 'costing' => $costing, 'live' => []];
    }

    /**
     * Pure: a getAvailableItems() row (costing recipe columns) with the
     * recipe the sync uses applied (chooseActiveRecipe()); $otherLive are
     * the item's otherLiveRecipesSql() rows.
     */
    public static function applyActiveRecipe(array $item, array $otherLive): array
    {
        $costing = [
            'recipe_pk'        => (int) $item['cms_recipe_pk'],
            'RecipeNumber'     => $item['RecipeNumber'],
            'Inactive'         => $item['costing_inactive'] ?? null,
            'IsPublished'      => $item['costing_is_published'] ?? null,
            'DatePublished'    => $item['costing_date_published'] ?? null,
            'ingredient_count' => $item['ingredient_count'] ?? null,
        ];
        $choice = self::chooseActiveRecipe((string) $item['ItemCode'], $costing, $otherLive);
        $used   = $choice['recipe'];

        $item['costing_recipe_pk']     = $costing['recipe_pk'];
        $item['costing_recipe_number'] = $costing['RecipeNumber'];
        $item['cms_recipe_pk']         = (int) $used['recipe_pk'];
        $item['RecipeNumber']          = $used['RecipeNumber'];
        $item['ingredient_count']      = $used['ingredient_count'] ?? $used['ui_line_count'] ?? null;
        $item['recipe_rule']           = $choice['rule'];
        $item['recipe_note']           = self::activeRecipeNote($choice);
        return $item;
    }

    /**
     * Plain words for a costing recipe that is not live: 'inactive',
     * 'not published', or 'inactive and not published' ('active and
     * published' when it is live).
     */
    public static function recipeStateWords(mixed $inactive, mixed $isPublished): string
    {
        if (self::isLiveRecipe($inactive, $isPublished)) {
            return 'active and published';
        }
        $words = [];
        if ($inactive === null || (int) $inactive !== 0) {
            $words[] = 'inactive';
        }
        if ($isPublished === null || (int) $isPublished !== 1) {
            $words[] = 'not published';
        }
        return implode(' and ', $words);
    }

    /**
     * For the CMS import pages: when the recipe used is not the costing
     * recipe, why ("active recipe; the CMS costing recipe E1902.03 is
     * inactive"), else null.
     *
     * @param array $choice chooseActiveRecipe() result
     */
    public static function activeRecipeNote(array $choice): ?string
    {
        if ($choice['rule'] !== self::RECIPE_LIVE) {
            return null;
        }
        $c = $choice['costing'];
        return 'active recipe; the CMS costing recipe ' . (string) ($c['RecipeNumber'] ?? '') . ' is '
            . self::recipeStateWords($c['Inactive'] ?? null, $c['IsPublished'] ?? null);
    }

    /**
     * For the CMS import pages: "E1902.02 (active recipe; the CMS costing
     * recipe E1902.03 is inactive)", or just the recipe number when it is
     * the costing recipe.
     */
    public static function recipeUsedLabel(array $item): string
    {
        $note = $item['recipe_note'] ?? null;
        return (string) ($item['RecipeNumber'] ?? '') . ($note !== null && $note !== '' ? " ({$note})" : '');
    }

    /**
     * For scripts/cms-check-item.php: which recipe the sync uses and why,
     * in a sentence.
     *
     * @param array $choice chooseActiveRecipe() result
     */
    public static function activeRecipeReason(array $choice): string
    {
        $c      = $choice['costing'];
        $num    = (string) ($c['RecipeNumber'] ?? '');
        $state  = self::recipeStateWords($c['Inactive'] ?? null, $c['IsPublished'] ?? null);
        $others = count($choice['live']);
        switch ($choice['rule']) {
            case self::RECIPE_COSTING:
                return "the CMS costing recipe {$num} is active and published"
                    . ($others > 0 ? " (the item also has {$others} other active, published recipe(s); the costing recipe is used)" : '');
            case self::RECIPE_LIVE:
                return "the CMS costing recipe {$num} is {$state}; "
                    . (string) $choice['recipe']['RecipeNumber'] . " is the item's active, published recipe"
                    . ($others > 1 ? " (the latest published of {$others})" : '');
            default:
                return "the CMS costing recipe {$num} is {$state} and the item has no other active, published recipe, so the sync keeps the costing recipe";
        }
    }

    /**
     * Pure (scripts/cms-check-item.php, "Used as an ingredient in"):
     * whether the sync reads a parent recipe that has the item on a UI
     * line. A formula item's recipe is read when it is the recipe the sync
     * uses for that item (chooseActiveRecipe()); an inactive costing
     * recipe that an old recipe replaced is not. A pack size's costing
     * (pack) recipe is read as before, through the lines that use it.
     *
     * $parent: parent_code, parent_recipe_pk, parent_recipe, costing_pk,
     * costing_number, costing_inactive, costing_is_published,
     * costing_date_published (the parent item's costing recipe).
     * $otherLive: the parent item's otherLiveRecipesSql() rows.
     *
     * @return array{read: bool, note: ?string} note: plain words when the
     *         recipe is not the parent's costing recipe or is not read
     */
    public static function parentRecipeUse(array $parent, array $otherLive): array
    {
        $code      = (string) ($parent['parent_code'] ?? '');
        $recipePk  = (int) ($parent['parent_recipe_pk'] ?? 0);
        $costing   = [
            'recipe_pk'     => (int) ($parent['costing_pk'] ?? 0),
            'RecipeNumber'  => (string) ($parent['costing_number'] ?? ''),
            'Inactive'      => $parent['costing_inactive'] ?? null,
            'IsPublished'   => $parent['costing_is_published'] ?? null,
            'DatePublished' => $parent['costing_date_published'] ?? null,
        ];
        if (!self::isFormulaRecipe($code, $costing['RecipeNumber'])) {
            return $recipePk === $costing['recipe_pk']
                ? ['read' => true, 'note' => null]
                : ['read' => false, 'note' => "not used by the sync: {$code} is a pack size with costing recipe {$costing['RecipeNumber']}"];
        }
        $choice = self::chooseActiveRecipe($code, $costing, $otherLive);
        $used   = $choice['recipe'];
        if ((int) $used['recipe_pk'] === $recipePk) {
            return ['read' => true, 'note' => self::activeRecipeNote($choice)];
        }
        return ['read' => false, 'note' => "not used by the sync: {$code} uses " . (string) ($used['RecipeNumber'] ?? '')
            . ($choice['rule'] === self::RECIPE_LIVE ? ', its active recipe' : ', its costing recipe')];
    }

    /**
     * getAvailableItems() rows whose recipe used is not the costing recipe,
     * for the CMS import pages: code => recipeUsedLabel().
     *
     * @return array<string,string>
     */
    public static function itemsNotOnCostingRecipe(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (($item['recipe_rule'] ?? null) === self::RECIPE_LIVE) {
                $out[(string) $item['ItemCode']] = self::recipeUsedLabel($item);
            }
        }
        return $out;
    }

    /**
     * Pure (Phase 2): which recipe a finished-good sub-component line is
     * scanned through: the ingredient item's recipe the sync uses (its
     * getAvailableItems() row), else its costing recipe.
     *
     * @param list<array> $items getAvailableItems() rows
     * @return \Closure(array):int getRecipeIngredients() row -> recipe pk
     */
    public static function subRecipeLookup(array $items): \Closure
    {
        $byItem = [];
        foreach ($items as $item) {
            $byItem[(int) $item['cms_item_pk']] = (int) $item['cms_recipe_pk'];
        }
        return static fn(array $ing): int =>
            $byItem[(int) ($ing['ingredient_item_pk'] ?? 0)] ?? (int) $ing['ingredient_costing_recipe'];
    }

    /**
     * Pure: a lookup for "which finished good does this code stand for":
     * the code itself, else its pack-stripped base (a pack size of the
     * finished good), else null. Same order as the formula import.
     *
     * @param array<string,mixed> $fgCodes finished good product codes as keys
     * @return \Closure(string):?string
     */
    public static function finishedGoodCodeLookup(array $fgCodes): \Closure
    {
        return static function (string $code) use ($fgCodes): ?string {
            if (isset($fgCodes[$code])) {
                return $code;
            }
            $base = strip_pack_extension($code);
            return ($base !== $code && isset($fgCodes[$base])) ? $base : null;
        };
    }

    /**
     * Pure: what one recipe line stands for, as parts with their share of
     * the line (shares of one line add up to 1).
     *
     *  - formula-recipe item         -> 'sub_component' (finished good by its code)
     *  - code or base is a finished good -> 'finished_good' (fg_code says which)
     *  - pack recipe                 -> its contents: the pack recipe's lines
     *                                   that are not Packaging, each resolved
     *                                   the same way (nested pack sizes too,
     *                                   up to PACK_MAX_DEPTH, cycle-safe), only
     *                                   when they total 100%
     *  - anything else               -> 'raw_material' (by its code)
     *
     * @param array $ing getRecipeIngredients() row
     * @param callable(string):?string $finishedGoodCode finishedGoodCodeLookup()
     * @param callable(int):array      $recipeLines      recipe pk -> getRecipeIngredients() rows
     * @param array<int,true>          $visiting         pack recipes on the way down
     * @param string|null              $pack             the pack item this line is content of
     *                                                   (for messages; null for a recipe line)
     * @return array{parts: list<array{kind:string, ing:array, share:float, fg_code:?string, pack:?string}>, error: ?string}
     */
    public static function resolveRecipeLine(
        array $ing,
        callable $finishedGoodCode,
        callable $recipeLines,
        int $depth = 0,
        array $visiting = [],
        ?string $pack = null
    ): array {
        $code = (string) ($ing['ingredient_code'] ?? '');
        $part = static fn(string $kind, ?string $fgCode = null): array => [
            'parts' => [['kind' => $kind, 'ing' => $ing, 'share' => 1.0, 'fg_code' => $fgCode, 'pack' => $pack]],
            'error' => null,
        ];

        if (self::isFinishedGoodIngredient($ing)) {
            return $part('sub_component', $code);
        }
        $fgCode = $finishedGoodCode($code);
        if ($fgCode !== null) {
            return $part('finished_good', $fgCode);
        }
        if (($ing['ingredient_costing_recipe'] ?? null) === null) {
            return $part('raw_material');
        }

        // A pack recipe of something that is not a finished good: its contents.
        $recipePk = (int) $ing['ingredient_costing_recipe'];
        $label = "pack item '{$code}' (recipe " . (string) ($ing['ingredient_recipe_number'] ?? $recipePk) . ')';
        if ($pack !== null) {
            $label .= " in {$pack}";   // nested: name the way back to the recipe line
        }
        if (isset($visiting[$recipePk])) {
            return ['parts' => [], 'error' => "{$label} contains itself"];
        }
        if ($depth >= self::PACK_MAX_DEPTH) {
            return ['parts' => [], 'error' => "{$label} is nested more than " . self::PACK_MAX_DEPTH . ' pack sizes deep'];
        }
        $visiting[$recipePk] = true;

        $contents = [];
        $total = 0.0;
        foreach ($recipeLines($recipePk) as $row) {
            if (trim((string) ($row['ingredient_gl_group'] ?? '')) === self::PACKAGING_GL_GROUP) {
                continue;
            }
            $contents[] = $row;
            $total += (float) ($row['QtyReqd'] ?? 0);
        }
        if ($contents === [] || abs($total - 1.0) > self::PACK_TOTAL_TOLERANCE) {
            return ['parts' => [], 'error' => sprintf(
                '%s contents total %.4f%%, not 100%% (packaging left out)',
                $label,
                $total * 100
            )];
        }

        $parts = [];
        foreach ($contents as $row) {
            $sub = self::resolveRecipeLine($row, $finishedGoodCode, $recipeLines, $depth + 1, $visiting, $label);
            if ($sub['error'] !== null) {
                return ['parts' => [], 'error' => $sub['error']];
            }
            foreach ($sub['parts'] as $p) {
                $p['share'] *= (float) ($row['QtyReqd'] ?? 0);
                $parts[] = $p;
            }
        }
        return ['parts' => $parts, 'error' => null];
    }

    /**
     * Pure: split a pack line's percentage over its parts. 4 decimals, and
     * the pieces add up to exactly the line (the rounding remainder goes
     * on the largest piece). A piece too small to show at 4 decimals
     * comes out 0 (the caller leaves it out). No piece goes below 0: on a
     * tiny line where every piece rounded up, an overshoot bigger than the
     * largest piece takes that piece to 0 and the rest comes off the next
     * largest pieces.
     *
     * @param list<float> $shares
     * @return list<float>
     */
    public static function splitPercent(float $linePct, array $shares): array
    {
        $total = (int) round($linePct * 10000);
        $units = [];
        foreach (array_values($shares) as $i => $share) {
            $units[$i] = (int) round($linePct * (float) $share * 10000);
        }
        if ($units === []) {
            return [];
        }

        // Largest piece first; the first of equal pieces first.
        $order = array_keys($units);
        usort($order, static fn(int $a, int $b): int => [$units[$b], $a] <=> [$units[$a], $b]);

        $remainder = $total - array_sum($units);
        if ($remainder > 0) {
            $units[$order[0]] += $remainder;
        }
        foreach ($order as $i) {
            if ($remainder >= 0) {
                break;
            }
            $take = min(-$remainder, max($units[$i], 0));
            $units[$i] -= $take;
            $remainder += $take;
        }
        return array_map(static fn(int $u): float => $u / 10000, $units);
    }

    /**
     * Pure (Phase 3): the formula lines for one CMS recipe.
     *
     * A line that is not a pack size of a non-finished-good comes out
     * exactly as before (same target, round(QtyReqd x 100, 4), one line).
     * A pack line comes out as its contents, each at line % x share.
     * If any line cannot be resolved, no lines come back and 'error' is
     * one message naming the finished good, each CMS item and why: the
     * formula is not created in that sync.
     *
     * @param array<string,int> $fgMap CMS item code -> finished good id (Phase 1)
     * @param array<string,int> $rmMap CMS item code -> raw material id (Phase 2)
     * @param callable(int):array $recipeLines recipe pk -> getRecipeIngredients() rows
     * @return array{lines: list<array>, error: ?string}
     */
    public static function planFormulaLines(string $fgCode, array $ingredients, array $fgMap, array $rmMap, callable $recipeLines): array
    {
        $lookup = self::finishedGoodCodeLookup($fgMap);
        $lines = [];
        $problems = [];
        $sortOrder = 1;

        foreach ($ingredients as $ing) {
            $ingCode = (string) ($ing['ingredient_code'] ?? '');
            $pct = round((float) $ing['QtyReqd'] * 100, 4);

            $resolved = self::resolveRecipeLine($ing, $lookup, $recipeLines);
            if ($resolved['error'] !== null) {
                $problems[] = $resolved['error'];
                continue;
            }

            $targets = [];
            $lineOk = true;
            foreach ($resolved['parts'] as $part) {
                $partCode = (string) ($part['ing']['ingredient_code'] ?? '');
                $where = $part['pack'] !== null ? " in {$part['pack']}" : '';
                if ($part['kind'] === 'sub_component') {
                    $id = $fgMap[$partCode] ?? null;
                    $miss = "sub-component FG '{$partCode}'{$where} not found";
                    $key = 'finished_good_component_id';
                } elseif ($part['kind'] === 'finished_good') {
                    $id = $fgMap[(string) $part['fg_code']] ?? null;
                    $miss = "finished good '{$partCode}'{$where} not found";
                    $key = 'finished_good_component_id';
                } else {
                    $id = $rmMap[$partCode] ?? null;
                    $miss = "raw material '{$partCode}'{$where} not found";
                    $key = 'raw_material_id';
                }
                if ($id === null) {
                    $problems[] = $miss;
                    $lineOk = false;
                    continue;
                }
                $targets[] = [$key, (int) $id, (float) $part['share']];
            }
            if (!$lineOk) {
                continue;
            }

            $isPack = count($resolved['parts']) !== 1 || $resolved['parts'][0]['pack'] !== null;
            if (!$isPack) {
                [$key, $id] = $targets[0];
                $lines[] = [$key => $id, 'pct' => $pct, 'sort_order' => $sortOrder++];
                continue;
            }
            $pieces = self::splitPercent($pct, array_column($targets, 2));
            foreach ($targets as $i => [$key, $id]) {
                if ($pieces[$i] <= 0) {
                    continue;   // below 0.0001%: the remainder sits on the largest piece
                }
                $lines[] = [$key => $id, 'pct' => $pieces[$i], 'sort_order' => $sortOrder++];
            }
        }

        if ($problems !== []) {
            return ['lines' => [], 'error' => "Formula for {$fgCode}: " . implode('; ', $problems) . '. Formula not created.'];
        }
        return ['lines' => $lines, 'error' => null];
    }

    /**
     * Pure (Phase 2 and preview): the raw material candidates and the
     * sub-component recipes one recipe's lines lead to.
     *
     *  - formula-recipe line          -> its recipe is scanned too (sub_recipes):
     *                                    $subRecipe(line), default its costing
     *                                    recipe; the sync passes
     *                                    subRecipeLookup() (the recipe it uses)
     *  - line without a costing recipe -> raw material candidate (as before;
     *                                    the caller skips finished goods)
     *  - pack line whose code or base is a finished good -> nothing (its
     *                                    content is that finished good)
     *  - other pack line              -> its contents (resolveRecipeLine()):
     *                                    raw materials are candidates,
     *                                    formula-recipe content is queued; a
     *                                    pack whose contents do not resolve
     *                                    adds nothing (Phase 3 reports it)
     *
     * @param callable(string):?string $finishedGoodCode finishedGoodCodeLookup()
     * @param callable(int):array      $recipeLines      recipe pk -> getRecipeIngredients() rows
     * @param (callable(array):int)|null $subRecipe      sub-component line -> recipe pk to scan
     * @return array{raw_materials: list<array>, sub_recipes: list<int>}
     */
    public static function planRecipeScan(array $ingredients, callable $finishedGoodCode, callable $recipeLines, ?callable $subRecipe = null): array
    {
        $subRecipe ??= static fn(array $ing): int => (int) $ing['ingredient_costing_recipe'];
        $out = ['raw_materials' => [], 'sub_recipes' => []];
        foreach ($ingredients as $ing) {
            if (self::isFinishedGoodIngredient($ing)) {
                $out['sub_recipes'][] = $subRecipe($ing);
                continue;
            }
            if (($ing['ingredient_costing_recipe'] ?? null) === null) {
                $out['raw_materials'][] = $ing;
                continue;
            }
            if ($finishedGoodCode((string) ($ing['ingredient_code'] ?? '')) !== null) {
                continue;
            }
            $resolved = self::resolveRecipeLine($ing, $finishedGoodCode, $recipeLines);
            foreach ($resolved['parts'] as $part) {
                if ($part['kind'] === 'sub_component') {
                    $out['sub_recipes'][] = $subRecipe($part['ing']);
                } elseif ($part['kind'] === 'raw_material') {
                    $out['raw_materials'][] = $part['ing'];
                }
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     *  Preview
     * ----------------------------------------------------------------*/

    /**
     * Analyse what would happen on import without making changes.
     */
    public function preview(): array
    {
        $items = $this->getAvailableItems();

        $fgToCreate    = [];
        $fgToUpdate    = [];
        $fgCurrent     = [];
        $rmToCreate    = [];
        $rmExisting    = [];
        $seenRmCodes   = [];

        $existingRmCodes = $this->getExistingRawMaterialCodes();

        // Raw Material + Resale GL rows, fetched once: the ingredient loop
        // mirrors importRawMaterials()' resale pack-size mapping, and the GL
        // section below plans Phase 2a from the same rows.
        $cmsGlRMs = null;
        try {
            $cmsGlRMs = $this->cms->fetchAll(self::glGroupRawMaterialSql());
        } catch (\Throwable $e) {
            // Non-fatal — preview still works without GL group data
        }
        $previewResaleCodes = [];
        foreach ($cmsGlRMs ?? [] as $glRow) {
            if ((string) ($glRow['GLGroupName'] ?? '') === 'Resale') {
                $previewResaleCodes[trim((string) $glRow['ItemCode'])] = true;
            }
        }
        $previewBases = [];
        foreach ($existingRmCodes as $existingCode) {
            $previewBases[strip_pack_extension((string) $existingCode)] = true;
        }

        // Finished good product codes for pack extension matching: those in
        // the system plus every item import() creates in Phase 1 before its
        // Phase 2 looks (so preview and import skip the same codes).
        $fgProductCodes = array_flip(array_column(
            $this->db->fetchAll("SELECT product_code FROM finished_goods"),
            'product_code'
        ));
        foreach ($items as $item) {
            $fgProductCodes[(string) $item['ItemCode']] ??= -1;
        }
        $fgCodeFor = self::finishedGoodCodeLookup($fgProductCodes);
        $recipeLines = fn(int $pk): array => $this->getRecipeIngredients($pk);

        foreach ($items as $item) {
            switch ($item['import_status']) {
                case 'new':
                    $fgToCreate[] = $item['ItemCode'];
                    break;
                case 'revised':
                    $fgToUpdate[] = [
                        'code'       => $item['ItemCode'],
                        'old_recipe' => $item['last_recipe'],
                        'new_recipe' => $item['RecipeNumber'],
                        // "E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)"
                        'new_recipe_label' => self::recipeUsedLabel($item),
                    ];
                    break;
                default:
                    $fgCurrent[] = $item['ItemCode'];
                    break;
            }

            // Check recipe ingredients for new raw materials. Same plan as
            // importRawMaterials(): FG sub-components are not raw materials
            // (every formula item is scanned as an item itself, through the
            // recipe the sync uses for it), a pack size stands for its
            // finished good or, failing that, its contents.
            $scan = self::planRecipeScan(
                $this->getRecipeIngredients((int) $item['cms_recipe_pk']),
                $fgCodeFor,
                $recipeLines
            );

            foreach ($scan['raw_materials'] as $ing) {
                $code = $ing['ingredient_code'];
                if (isset($seenRmCodes[$code])) {
                    continue;
                }
                $seenRmCodes[$code] = true;

                // Skip if this code matches a finished good (with pack extension stripping)
                $baseCode = strip_pack_extension($code);
                if (isset($fgProductCodes[$code]) || isset($fgProductCodes[$baseCode])) {
                    continue;
                }

                if (in_array($code, $existingRmCodes, true)
                    || (isset($previewResaleCodes[$code]) && isset($previewBases[$baseCode]))) {
                    $rmExisting[] = $code;
                } else {
                    $rmToCreate[] = $code;
                    $previewBases[$baseCode] = true;
                }
            }
        }

        // Raw Material and Resale GL group items not yet in the SDS system
        $rmGlToCreate = [];
        try {
            if ($cmsGlRMs === null) {
                throw new \RuntimeException('GL group rows unavailable');
            }
            $fgCodes = array_fill_keys(array_column(
                $this->db->fetchAll("SELECT product_code FROM finished_goods"),
                'product_code'
            ), true);
            // Phase 2 runs first in import(): its new ingredient raw
            // materials already exist when Phase 2a plans.
            $knownCodes = array_fill_keys(array_merge($existingRmCodes, $rmToCreate), true);
            $plan = self::planGlGroupRawMaterials($cmsGlRMs, $knownCodes, $fgCodes, $this->loadImportExclusions());
            $rmGlToCreate = array_column($plan['create'], 'code');
        } catch (\Throwable $e) {
            // Non-fatal — preview still works without GL group data
        }

        return [
            'fg_to_create'      => $fgToCreate,
            'fg_to_update'      => $fgToUpdate,
            'fg_current'        => $fgCurrent,
            'rm_to_create'      => array_unique($rmToCreate),
            'rm_existing'       => array_unique($rmExisting),
            'rm_gl_to_create'   => $rmGlToCreate,
            'total_items'       => count($items),
            // Items whose recipe used is not the CMS costing recipe: code => label
            'recipe_not_costing' => self::itemsNotOnCostingRecipe($items),
        ];
    }

    /* ------------------------------------------------------------------
     *  Execute import
     * ----------------------------------------------------------------*/

    /**
     * Import/sync all CMS items into the SDS system.
     *
     * - New items → created as FG with formula
     * - Revised recipes → new formula version created
     * - Unchanged → skipped
     * - New raw materials discovered → created
     */
    public function import(?int $userId): array
    {
        $items = $this->getAvailableItems();

        $results = [
            'fg_created'            => [],
            'fg_skipped'            => [],
            'formulas_created'      => 0,
            'formulas_updated'      => 0,
            'formulas_skipped'      => 0,
            'rm_created'            => [],
            'rm_skipped'            => [],
            'rm_refreshed'          => 0,
            'aliases_created'       => 0,
            'aliases_updated'       => 0,
            'shipments_imported'    => 0,
            'customers_created'     => 0,
            'errors'                => [],
            'incomplete_materials'  => [],
            'rm_flagged_in_formula' => [],   // migration 064: recipe ingredients marked No SDS required
            'families_changed'      => 0,
            'families_bumped_rms'   => 0,
            'families_queued'       => 0,
        ];

        // Phase 1: Create all finished goods first (so sub-components exist)
        $fgMap = $this->importFinishedGoods($items, $userId, $results);

        // Phase 2: Collect and create all raw materials from formulas
        $rmMap = $this->importRawMaterials($items, $userId, $results);

        // Phase 2a: Import all CMS items in the Raw Material and Resale GL groups
        $this->importRawMaterialsByGLGroup($userId, $results);

        // Phase 2b: Refresh RM metadata (description, preferred supplier, Their Code)
        $this->refreshRawMaterialMetadata($results);

        // Phase 3: Create or update formulas
        $this->importFormulas($items, $fgMap, $rmMap, $userId, $results);

        // Phase 4: Identify incomplete raw materials
        $results['incomplete_materials'] = $this->getIncompleteRawMaterials();

        // Phase 5: Import aliases from CMS
        $this->importAliases($results);

        // Phase 5b: Product families (audit #3) — needs the formulas (content
        // inheritance) and the aliases (alias code/description rules) above.
        $this->recomputeProductFamilies($userId, $results);

        // Phase 6: Import shipment data from CMS
        $this->importShipments($results);

        // Phase 7: Auto-create customers from shipment Ship To codes
        $this->autoCreateCustomers($results);

        // Record import completion metadata
        $this->recordImportCompletion($userId);

        return $results;
    }

    /**
     * Record when the import completed and who/what triggered it.
     * Cron invokes with $userId = null → trigger is "cron".
     * Web UI invokes with current user ID → trigger is "manual".
     */
    private function recordImportCompletion(?int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $trigger = $userId === null ? 'cron' : 'manual';

        $userName = 'cron';
        if ($userId !== null) {
            $user = $this->db->fetch("SELECT display_name, username FROM users WHERE id = ?", [$userId]);
            if ($user) {
                $userName = $user['display_name'] ?: $user['username'];
            }
        }

        foreach ([
            'cms_sync.last_completed_at' => $now,
            'cms_sync.last_trigger'      => $trigger,
            'cms_sync.last_triggered_by' => $userName,
        ] as $key => $val) {
            $existing = $this->db->fetch("SELECT `key` FROM settings WHERE `key` = ?", [$key]);
            if ($existing) {
                $this->db->update('settings', ['value' => $val], "`key` = ?", [$key]);
            } else {
                $this->db->insert('settings', ['key' => $key, 'value' => $val]);
            }
        }
    }

    /* ------------------------------------------------------------------
     *  Phase 1: Import Finished Goods
     * ----------------------------------------------------------------*/

    private function importFinishedGoods(array $items, ?int $userId, array &$results): array
    {
        $fgMap = [];

        // Pre-load all existing FG product codes in one query
        $existingFgs = [];
        $rows = $this->db->fetchAll("SELECT id, product_code FROM finished_goods");
        foreach ($rows as $row) {
            $existingFgs[$row['product_code']] = (int) $row['id'];
        }

        foreach ($items as $item) {
            $code = $item['ItemCode'];

            // If it already exists in SDS (from import log), map it
            if ($item['sds_entity_id'] !== null) {
                $fgMap[$code] = $item['sds_entity_id'];
                $results['fg_skipped'][] = $code;
                continue;
            }

            // Check pre-loaded map in case it was manually created
            if (isset($existingFgs[$code])) {
                $fgMap[$code] = $existingFgs[$code];
                $results['fg_skipped'][] = $code;

                $this->upsertImportLog(
                    $code,
                    (int) $item['cms_item_pk'],
                    $item['RecipeNumber'],
                    (int) $item['cms_recipe_pk'],
                    'finished_good',
                    $existingFgs[$code],
                    $userId
                );
                continue;
            }

            try {
                $fgId = FinishedGood::create([
                    'product_code' => $code,
                    'description'  => $item['Description'] ?? '',
                    'is_active'    => 1,
                    'created_by'   => $userId,
                ]);

                $fgMap[$code] = $fgId;
                $results['fg_created'][] = $code;

                $this->upsertImportLog(
                    $code,
                    (int) $item['cms_item_pk'],
                    $item['RecipeNumber'],
                    (int) $item['cms_recipe_pk'],
                    'finished_good',
                    $fgId,
                    $userId
                );
            } catch (\Throwable $e) {
                $results['errors'][] = "FG {$code}: " . $e->getMessage();
            }
        }

        return $fgMap;
    }

    /* ------------------------------------------------------------------
     *  Phase 2: Import Raw Materials
     * ----------------------------------------------------------------*/

    private function importRawMaterials(array $items, ?int $userId, array &$results): array
    {
        $rmMap = [];
        $processed = [];

        // Pre-load all existing RM codes in one query
        $existingRms = [];
        $rmRows = $this->db->fetchAll("SELECT id, internal_code FROM raw_materials");
        foreach ($rmRows as $rmRow) {
            $existingRms[$rmRow['internal_code']] = (int) $rmRow['id'];
        }
        $loggedRmIds = [];
        foreach ($this->db->fetchAll("SELECT entity_id FROM cms_import_log WHERE entity_type = 'raw_material'") as $logRow) {
            $loggedRmIds[(int) $logRow['entity_id']] = true;
        }

        // Pack sizes of one resale product share one raw material
        // (planGlGroupRawMaterials). A recipe that uses another pack size of
        // a resale product already in the system maps to that raw material
        // (lowest id per base, the row AliasResolver uses) instead of
        // creating an empty sibling.
        $resaleCodes = [];
        try {
            foreach ($this->cms->fetchAll(self::glGroupRawMaterialSql()) as $glRow) {
                if ((string) ($glRow['GLGroupName'] ?? '') === 'Resale') {
                    $resaleCodes[trim((string) $glRow['ItemCode'])] = true;
                }
            }
        } catch (\Throwable $e) {
            $resaleCodes = [];
        }
        $baseRm = [];
        $rmCodeById = [];
        foreach ($rmRows as $rmRow) {
            $rowBase = strip_pack_extension((string) $rmRow['internal_code']);
            $rowId   = (int) $rmRow['id'];
            $rmCodeById[$rowId] = (string) $rmRow['internal_code'];
            if (!isset($baseRm[$rowBase]) || $rowId < $baseRm[$rowBase]) {
                $baseRm[$rowBase] = $rowId;
            }
        }

        // Migration 064: raw materials marked "No SDS required". A recipe
        // that uses one still maps to it (formula behaviour is unchanged);
        // the sync lists it so someone checks it belongs in the recipe.
        // Guarded condition ('1=0' before the migration runs): this is the
        // cron path.
        $flaggedRmIds = [];
        try {
            foreach ($this->db->fetchAll('SELECT rm.id FROM raw_materials rm WHERE ' . RawMaterial::sqlNoSdsRequired('rm')) as $flagRow) {
                $flaggedRmIds[(int) $flagRow['id']] = true;
            }
        } catch (\Throwable $e) {
            $flaggedRmIds = [];
        }
        $noteFlagged = static function (string $code, int $rmId) use (&$results, $flaggedRmIds, $rmCodeById): void {
            if (!isset($flaggedRmIds[$rmId])) {
                return;
            }
            $rmCode = $rmCodeById[$rmId] ?? $code;
            $results['rm_flagged_in_formula'][] = $rmCode === $code ? $code : "{$code} (raw material {$rmCode})";
        };

        // Collect all CMS recipe PKs to scan — top-level items AND FG sub-components
        $recipesToScan = [];
        foreach ($items as $item) {
            $recipesToScan[] = (int) $item['cms_recipe_pk'];
        }

        // Pack sizes: Phase 1 has created this sync's finished goods.
        $fgCodeFor = self::finishedGoodCodeLookup(array_flip(array_column(
            $this->db->fetchAll("SELECT product_code FROM finished_goods"),
            'product_code'
        )));
        $recipeLines = fn(int $pk): array => $this->getRecipeIngredients($pk);
        // A sub-component is scanned through the recipe the sync uses for
        // it (chooseActiveRecipe()), not an inactive costing recipe: the
        // raw materials its live recipe uses are the ones that must exist.
        $subRecipe = self::subRecipeLookup($items);

        // Also walk FG sub-component recipes recursively to find all leaf RMs
        $scannedRecipes = [];
        while (!empty($recipesToScan)) {
            $recipePk = array_shift($recipesToScan);

            if (isset($scannedRecipes[$recipePk])) {
                continue;
            }
            $scannedRecipes[$recipePk] = true;

            // Any costing recipe means the item is manufactured, even a
            // pack-extension recipe like "5545-1GT" — never a raw material
            // itself. A pack size of a finished good stands for that
            // finished good; a pack size of anything else (E4846-50, the
            // Resale item E4846-3G in a can) stands for its contents, the
            // pack recipe's lines that are not packaging (planRecipeScan()).
            $scan = self::planRecipeScan($this->getRecipeIngredients($recipePk), $fgCodeFor, $recipeLines, $subRecipe);
            foreach ($scan['sub_recipes'] as $subRecipePk) {
                if (!isset($scannedRecipes[$subRecipePk])) {
                    $recipesToScan[] = $subRecipePk;
                }
            }

            foreach ($scan['raw_materials'] as $ing) {
                $code = $ing['ingredient_code'];

                if (isset($processed[$code])) {
                    continue;
                }
                $processed[$code] = true;

                // Check pre-loaded map instead of individual query
                if (isset($existingRms[$code])) {
                    $rmMap[$code] = $existingRms[$code];
                    $results['rm_skipped'][] = $code;
                    $noteFlagged($code, $existingRms[$code]);
                    // A raw material created by the GL-group import (Phase 2a)
                    // has no import-log row; once a recipe uses it, add one so
                    // it is listed under Raw Materials Needing Details.
                    if (!isset($loggedRmIds[$existingRms[$code]])) {
                        $this->upsertImportLog($code, (int) $ing['ingredient_item_pk'], null, null, 'raw_material', $existingRms[$code], $userId);
                        $loggedRmIds[$existingRms[$code]] = true;
                    }
                    continue;
                }

                // Skip if this code matches a finished good (with pack extension stripping)
                $baseCode = strip_pack_extension($code);
                $fgMatch = $this->db->fetch(
                    "SELECT id FROM finished_goods WHERE product_code IN (?, ?)",
                    [$code, $baseCode]
                );
                if ($fgMatch) {
                    continue;
                }

                if (isset($resaleCodes[$code]) && isset($baseRm[$baseCode])) {
                    $rmMap[$code] = $baseRm[$baseCode];
                    $results['rm_skipped'][] = $code;
                    $noteFlagged($code, $baseRm[$baseCode]);
                    if (!isset($loggedRmIds[$baseRm[$baseCode]])) {
                        $this->upsertImportLog($code, (int) $ing['ingredient_item_pk'], null, null, 'raw_material', $baseRm[$baseCode], $userId);
                        $loggedRmIds[$baseRm[$baseCode]] = true;
                    }
                    continue;
                }

                try {
                    $rmId = RawMaterial::create([
                        'internal_code'         => $code,
                        'supplier'              => '',
                        'supplier_product_name' => $ing['ingredient_description'] ?? '',
                        'created_by'            => $userId,
                    ]);

                    $rmMap[$code] = $rmId;
                    $baseRm[$baseCode] ??= $rmId;
                    $results['rm_created'][] = $code;

                    $this->upsertImportLog(
                        $code,
                        (int) $ing['ingredient_item_pk'],
                        null,
                        null,
                        'raw_material',
                        $rmId,
                        $userId
                    );
                } catch (\Throwable $e) {
                    $results['errors'][] = "RM {$code}: " . $e->getMessage();
                }
            }
        }

        return $rmMap;
    }

    /* ------------------------------------------------------------------
     *  Phase 2a: Import all CMS items in the Raw Material and Resale
     *  GL groups
     *
     *  Creates raw_materials for any CMS Item in RM_GL_GROUPS that doesn't
     *  already exist in the SDS system. Raw Material items: operators can
     *  enter RM data ahead of time, before the RM appears in any finished
     *  good formula. Resale items (2026-10-13): every resale product gets
     *  a raw material row, so it can have a resale SDS and a product family
     *  even when no formula uses it. Before this only resale items that
     *  were recipe ingredients came in (232 of 324 were missing).
     *
     *  New rows have no audit_log entry, so they are unreviewed. The
     *  automatic paths (bulk publish, shipped-SDS export / send queue,
     *  GHS labels) refuse a resale sheet until the raw material is reviewed
     *  AND has composition data or a resale SDS published by hand
     *  (SDSReadinessService::resaleAutoPublishBlock). Pack sizes of one
     *  resale product get one row (planGlGroupRawMaterials). A code an
     *  admin deletes is recorded in cms_rm_import_exclusions (migration
     *  063) and not recreated here.
     * ----------------------------------------------------------------*/

    /** CMS GL groups whose items are imported as raw materials even when no formula uses them. */
    public const RM_GL_GROUPS = ['Raw Material', 'Resale'];

    /**
     * CMS query for the GL-group raw material import and its preview.
     * Skips items with a costing recipe (finished goods and pack variants,
     * see aed5f67) and alias rows (ReplacedBy), which the alias import handles.
     */
    public static function glGroupRawMaterialSql(): string
    {
        $groups = implode(', ', array_map(
            static fn(string $g): string => "'" . str_replace("'", "''", $g) . "'",
            self::RM_GL_GROUPS
        ));
        return "SELECT i.ItemCode, i.Description, g.Description AS GLGroupName
                 FROM CMS.dbo.Item i
                 INNER JOIN CMS.dbo.GLGroup g ON g.GLGroup = i.GLGroup
                 WHERE g.Description IN ({$groups})
                   AND i.ItemCode IS NOT NULL
                   AND i.CostingRecipe IS NULL
                   AND i.ReplacedBy IS NULL
                 ORDER BY CASE WHEN EXISTS (SELECT 1 FROM CMS.dbo.Item a WHERE a.ReplacedBy = i.Item) THEN 0 ELSE 1 END,
                          i.ItemCode";
    }

    private function importRawMaterialsByGLGroup(?int $userId, array &$results): void
    {
        try {
            $cmsRMs = $this->cms->fetchAll(self::glGroupRawMaterialSql());
        } catch (\Throwable $e) {
            $results['errors'][] = 'GL group RM import failed: ' . $e->getMessage();
            return;
        }

        if (empty($cmsRMs)) {
            return;
        }

        $existingCodes = [];
        foreach ($this->db->fetchAll("SELECT internal_code FROM raw_materials") as $r) {
            $existingCodes[$r['internal_code']] = true;
        }

        $fgCodes = [];
        foreach ($this->db->fetchAll("SELECT product_code FROM finished_goods") as $r) {
            $fgCodes[$r['product_code']] = true;
        }

        $plan = self::planGlGroupRawMaterials($cmsRMs, $existingCodes, $fgCodes, $this->loadImportExclusions());

        $created = 0;
        foreach ($plan['create'] as $row) {
            $code = $row['code'];
            try {
                RawMaterial::create([
                    'internal_code'         => $code,
                    'supplier'              => '',
                    'supplier_product_name' => $row['description'],
                    'created_by'            => $userId,
                ]);
                $results['rm_created'][] = $code;
                $results['rm_gl_group_created_by_group'][$row['group']] = ($results['rm_gl_group_created_by_group'][$row['group']] ?? 0) + 1;
                $created++;
            } catch (\Throwable $e) {
                $results['errors'][] = "GL group RM create [{$code}]: " . $e->getMessage();
            }
        }

        if ($created > 0) {
            $results['rm_gl_group_created'] = $created;
        }
        if ($plan['skipped_siblings'] !== []) {
            $results['rm_gl_group_skipped_siblings'] = count($plan['skipped_siblings']);
        }

        // Owner, 2026-12-14 (migration 071): mark the raw materials that are
        // CMS Resale GL items, in step with CMS on every sync, so bulk
        // publish creates their first resale SDS once they can be published.
        if (RawMaterial::hasIsResaleColumn($this->db)) {
            try {
                $formulaFgCodes = [];
                foreach ($this->db->fetchAll(
                    "SELECT fg.product_code FROM finished_goods fg
                     JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1"
                ) as $r) {
                    $formulaFgCodes[(string) $r['product_code']] = true;
                }
                $ids = RawMaterial::resaleRawMaterialIds(
                    $cmsRMs,
                    $this->db->fetchAll("SELECT id, internal_code FROM raw_materials"),
                    $formulaFgCodes
                );
                // Metadata only: updated_at must not move (it is ON UPDATE
                // CURRENT_TIMESTAMP, and bulk publish reads a newer updated_at
                // as changed data: every sheet containing the raw material
                // would be republished and sent to customers again).
                $marked = 0;
                if ($ids !== []) {
                    foreach (array_chunk($ids, 500) as $chunk) {
                        $ph = implode(',', array_fill(0, count($chunk), '?'));
                        $marked += $this->db->query(
                            "UPDATE raw_materials SET is_resale = 1, updated_at = updated_at WHERE is_resale = 0 AND id IN ({$ph})",
                            $chunk
                        )->rowCount();
                    }
                    $ph = implode(',', array_fill(0, count($ids), '?'));
                    $unmarked = $this->db->query(
                        "UPDATE raw_materials SET is_resale = 0, updated_at = updated_at WHERE is_resale = 1 AND id NOT IN ({$ph})",
                        $ids
                    )->rowCount();
                } else {
                    $unmarked = 0;   // no Resale rows from CMS: leave the marks alone
                }
                $results['rm_resale_marked'] = $marked;
                $results['rm_resale_unmarked'] = $unmarked;
                $results['rm_resale_total'] = count($ids);
            } catch (\Throwable $e) {
                $results['errors'][] = 'Resale item marks: ' . $e->getMessage();
            }
        }
    }

    /**
     * Pure (no DB): which GL-group CMS rows become new raw materials.
     * Shared by importRawMaterialsByGLGroup() and preview() so they agree.
     *
     * A row is skipped when its code is blank, already a raw material,
     * excluded (deleted by an admin, migration 063; for a Resale row any
     * excluded pack size of the same product counts), or a finished good by
     * code or pack-stripped base. A Resale row is also skipped when a raw
     * material with the same pack-stripped base already exists or is
     * planned earlier in this run: pack sizes of one resale product share
     * one raw material, which is the row AliasResolver resolves the base to.
     * glGroupRawMaterialSql() lists alias targets first, so the kept pack
     * code is the one CMS aliases point at.
     *
     * @param list<array{ItemCode:?string,Description:?string,GLGroupName:?string}> $cmsRows
     * @param array<string,true> $existingCodes raw_materials.internal_code (exact)
     * @param array<string,true> $fgCodes       finished_goods.product_code
     * @param array<string,true> $excluded      cms_rm_import_exclusions.item_code
     * @return array{create: list<array{code:string,description:string,group:string}>,
     *               skipped_siblings: list<array{code:string,base:string}>,
     *               excluded: list<string>}
     */
    public static function planGlGroupRawMaterials(array $cmsRows, array $existingCodes, array $fgCodes, array $excluded): array
    {
        $bases = [];
        foreach (array_keys($existingCodes) as $c) {
            $bases[strip_pack_extension((string) $c)] = true;
        }
        // Deleting one pack size of a resale product removes the product:
        // its other pack sizes must not come back as the base's new row.
        $excludedBases = [];
        foreach (array_keys($excluded) as $c) {
            $excludedBases[strip_pack_extension((string) $c)] = true;
        }
        $out = ['create' => [], 'skipped_siblings' => [], 'excluded' => []];
        $planned = [];
        foreach ($cmsRows as $r) {
            $code = trim((string) ($r['ItemCode'] ?? ''));
            if ($code === '' || isset($existingCodes[$code]) || isset($planned[$code])) {
                continue;
            }
            if (isset($excluded[$code])) {
                $out['excluded'][] = $code;
                continue;
            }
            $base = strip_pack_extension($code);
            if (isset($fgCodes[$code]) || isset($fgCodes[$base])) {
                continue;
            }
            $group = (string) ($r['GLGroupName'] ?? '');
            if ($group === 'Resale' && isset($bases[$base])) {
                $out['skipped_siblings'][] = ['code' => $code, 'base' => $base];
                continue;
            }
            if ($group === 'Resale' && isset($excludedBases[$base])) {
                $out['excluded'][] = $code;
                continue;
            }
            $planned[$code] = true;
            $bases[$base] = true;
            $out['create'][] = ['code' => $code, 'description' => (string) ($r['Description'] ?? ''), 'group' => $group];
        }
        return $out;
    }

    /**
     * Codes an admin deleted (migration 063). Empty when the table does not
     * exist yet, so a sync between deploy and migration still runs.
     *
     * @return array<string,true>
     */
    private function loadImportExclusions(): array
    {
        try {
            return array_fill_keys(array_column(
                $this->db->fetchAll('SELECT item_code FROM cms_rm_import_exclusions'),
                'item_code'
            ), true);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /* ------------------------------------------------------------------
     *  Phase 2b: Refresh RM metadata from CMS
     *  Pulls Item.Description, preferred Supplier (Entities.EntityName),
     *  and "Their Code" from the most recent PriceVersion for that
     *  preferred vendor. Batch-upserts into raw_materials keyed by id.
     * ----------------------------------------------------------------*/

    private function refreshRawMaterialMetadata(array &$results): void
    {
        $rows = $this->db->fetchAll("SELECT id, internal_code FROM raw_materials");
        if (empty($rows)) {
            return;
        }

        $idByCode = [];
        foreach ($rows as $r) {
            $idByCode[$r['internal_code']] = (int) $r['id'];
        }
        $codes = array_keys($idByCode);

        // Chunked CMS queries (SQL Server can handle thousands but we'll chunk to 500)
        $itemInfo        = [];  // code => ['description' => ..., 'supplier' => ...]
        $theirCodeByCode = [];  // code => 'EntityItemCode'

        foreach (array_chunk($codes, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));

            // Query 1: description + preferred vendor name
            try {
                $descRows = $this->cms->fetchAll(
                    "SELECT i.ItemCode,
                            i.Description,
                            es.EntityName AS SupplierName
                     FROM CMS.dbo.Item i
                     LEFT JOIN CMS.dbo.Entity   e  ON e.Entity      = i.Supplier
                     LEFT JOIN CMS.dbo.Entities es ON es.EntityCode = e.EntityCode
                     WHERE i.ItemCode IN ({$placeholders})",
                    $chunk
                );
                foreach ($descRows as $dr) {
                    $itemInfo[$dr['ItemCode']] = [
                        'description' => $dr['Description'] ?? null,
                        'supplier'    => $dr['SupplierName'] ?? null,
                    ];
                }
            } catch (\Throwable $e) {
                $results['errors'][] = 'RM metadata (description/supplier) failed: ' . $e->getMessage();
                return;
            }

            // Query 2: Their Code scoped to preferred vendor, ordered newest first.
            // PHP picks first row per InvItemCode (alphabetical Their Code tiebreak).
            try {
                $priceRows = $this->cms->fetchAll(
                    "SELECT inv.ItemCode       AS InvItemCode,
                            pd.EntityItemCode  AS TheirCode
                     FROM CMS.dbo.Item inv
                     JOIN CMS.dbo.PriceDetail pd ON pd.InvItem = inv.Item
                     JOIN CMS.dbo.PriceVersion pv ON pv.PriceVersion = pd.PriceVersion
                     WHERE inv.Supplier IS NOT NULL
                       AND pv.Entity = inv.Supplier
                       AND inv.ItemCode IN ({$placeholders})
                       AND pd.EntityItemCode IS NOT NULL
                       AND pd.EntityItemCode != ''
                     ORDER BY inv.ItemCode ASC,
                              pv.EffectiveDate DESC,
                              pv.Version DESC,
                              pd.EntityItemCode ASC",
                    $chunk
                );
                foreach ($priceRows as $pr) {
                    // Keep only the first row seen per code (deterministic by ORDER BY)
                    $code = $pr['InvItemCode'];
                    if (!isset($theirCodeByCode[$code])) {
                        $theirCodeByCode[$code] = $pr['TheirCode'];
                    }
                }
            } catch (\Throwable $e) {
                $results['errors'][] = 'RM metadata (Their Code) failed: ' . $e->getMessage();
                return;
            }
        }

        // Only update rows where a value actually changed. Owner, 2026-12-14:
        // and keep updated_at (the bulk publish staleness signal) as it is.
        // No finished-good sheet prints the vendor, description or Their
        // Code, so a CMS change to them used to republish every product
        // containing the raw material for nothing. The one sheet that prints
        // one of them is a resale item's own sheet (the description, in
        // Section 1), so only a description change on a resale item moves
        // updated_at. A description change that moves the product family is
        // bumped by FamilyResolver::recompute() at the end of the import.
        $currentData = [];
        foreach ($this->db->fetchAll(
            "SELECT id, supplier, supplier_product_name, supplier_product_code FROM raw_materials"
        ) as $r) {
            $currentData[(int) $r['id']] = $r;
        }

        $changes = [];
        foreach ($idByCode as $code => $rmId) {
            $info  = $itemInfo[$code]        ?? ['description' => null, 'supplier' => null];
            $their = $theirCodeByCode[$code] ?? null;

            $newSupplier = $info['supplier']    ?? '';
            $newDesc     = $info['description'] ?? '';
            $newTheirCode = $their;

            $cur = $currentData[$rmId] ?? null;
            if ($cur !== null
                && $cur['supplier'] === $newSupplier
                && $cur['supplier_product_name'] === $newDesc
                && $cur['supplier_product_code'] === $newTheirCode
            ) {
                continue;
            }
            $changes[$rmId] = [$newSupplier, $newDesc, $newTheirCode, $cur];
        }
        if ($changes === []) {
            $results['rm_refreshed'] = 0;
            return;
        }

        // Which of the changed rows print their description on a sheet of
        // their own (resale items: the bulk publish resale candidates).
        $printsName = [];
        $nameChanged = array_keys(array_filter(
            $changes,
            static fn (array $c): bool => self::printedNameChanged($c[3], $c[1])
        ));
        if ($nameChanged !== []) {
            try {
                $printsName = array_flip(self::resaleSheetRawMaterialIds($this->db, $nameChanged));
            } catch (\Throwable $e) {
                // Unsure which rows are resale items: move updated_at for all of them (the old behaviour).
                $printsName = array_flip($nameChanged);
            }
        }

        $pdo = $this->db->getPdo();
        $keep = $pdo->prepare(
            "UPDATE `raw_materials`
             SET `supplier` = ?,
                 `supplier_product_name` = ?,
                 `supplier_product_code` = ?,
                 `updated_at` = `updated_at`
             WHERE `id` = ?"
        );
        $bump = $pdo->prepare(
            "UPDATE `raw_materials`
             SET `supplier` = ?,
                 `supplier_product_name` = ?,
                 `supplier_product_code` = ?,
                 `updated_at` = UTC_TIMESTAMP()
             WHERE `id` = ?"
        );

        $pdo->beginTransaction();
        try {
            $total = 0;
            $bumped = 0;
            foreach ($changes as $rmId => [$newSupplier, $newDesc, $newTheirCode]) {
                if (isset($printsName[$rmId])) {
                    $bump->execute([$newSupplier, $newDesc, $newTheirCode, $rmId]);
                    $bumped++;
                } else {
                    $keep->execute([$newSupplier, $newDesc, $newTheirCode, $rmId]);
                }
                $total++;
            }
            $pdo->commit();
            $results['rm_refreshed'] = $total;
            $results['rm_refreshed_republish'] = $bumped;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            $results['errors'][] = 'RM metadata update failed: ' . $e->getMessage();
        }
    }

    /**
     * Pure: whether a CMS refresh changes the description as a sheet prints
     * it (SDSGenerator trims it; a new row counts as changed).
     *
     * @param array{supplier_product_name:?string}|null $cur
     */
    public static function printedNameChanged(?array $cur, ?string $newDesc): bool
    {
        return $cur === null || trim((string) ($cur['supplier_product_name'] ?? '')) !== trim((string) $newDesc);
    }

    /**
     * Of $rmIds, the raw materials whose own resale sheet prints their
     * description: CMS Resale GL items, items an alias points at, and items
     * that already have a resale SDS (the bulk publish resale candidates,
     * BulkPublishController::computeEligibleResaleItems).
     *
     * @param list<int> $rmIds
     * @return list<int>
     */
    public static function resaleSheetRawMaterialIds(Database $db, array $rmIds): array
    {
        if ($rmIds === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($rmIds), '?'));
        $rows = $db->fetchAll(
            "SELECT rm.id FROM raw_materials rm
             WHERE rm.id IN ({$ph})
               AND (" . (RawMaterial::hasIsResaleColumn($db) ? "rm.is_resale = 1 OR " : '') . "
                    EXISTS (SELECT 1 FROM aliases a WHERE a.internal_code_base = SUBSTRING_INDEX(rm.internal_code, '-', 1))
                    OR EXISTS (
                        SELECT 1 FROM sds_versions sv
                        WHERE sv.raw_material_id = rm.id
                          AND sv.alias_id IS NULL
                          AND sv.finished_good_id IS NULL
                          AND sv.status = 'published'
                          AND sv.is_deleted = 0
                    ))",
            array_values($rmIds)
        );
        return array_map(static fn (array $r): int => (int) $r['id'], $rows);
    }

    /* ------------------------------------------------------------------
     *  Phase 3: Import / Update Formulas
     * ----------------------------------------------------------------*/

    private function importFormulas(
        array $items,
        array $fgMap,
        array $rmMap,
        ?int $userId,
        array &$results
    ): void {
        foreach ($items as $item) {
            $code = $item['ItemCode'];
            $fgId = $fgMap[$code] ?? null;

            if ($fgId === null) {
                continue;
            }

            $status = $item['import_status'];

            // 'current' means the recipe hasn't changed — skip
            if ($status === 'current') {
                $results['formulas_skipped']++;
                continue;
            }

            // For 'new' items: only create if no formula exists yet
            // For 'revised' items: always create a new formula version
            if ($status === 'new') {
                $existingFormula = Formula::findCurrentByFinishedGood($fgId);
                if ($existingFormula) {
                    $results['formulas_skipped']++;
                    continue;
                }
            }

            $errorsBefore = count($results['errors']);
            $lines = $this->buildFormulaLines($item, $fgMap, $rmMap, $results);

            if (empty($lines)) {
                if (count($results['errors']) > $errorsBefore) {
                    $this->retryFormulaNextSync($fgId, $status);
                }
                continue;
            }

            // A revised item whose logged recipe is NULL never got its first
            // formula (retryFormulaNextSync()): this is its first import.
            $firstFormula = $status === 'new' || ($item['last_recipe'] ?? null) === null;
            $note = $firstFormula
                ? 'Imported from CMS recipe ' . ($item['RecipeNumber'] ?? '')
                : sprintf('Updated from CMS recipe %s (was %s)', $item['RecipeNumber'] ?? '', $item['last_recipe']);

            $created = false;
            try {
                Formula::create($fgId, $lines, $note, $userId);
                $created = true;

                if ($firstFormula) {
                    $results['formulas_created']++;
                } else {
                    $results['formulas_updated']++;
                }

                // Update the import log with the new recipe number
                $this->upsertImportLog(
                    $code,
                    (int) $item['cms_item_pk'],
                    $item['RecipeNumber'],
                    (int) $item['cms_recipe_pk'],
                    'finished_good',
                    $fgId,
                    $userId
                );
            } catch (\Throwable $e) {
                $results['errors'][] = "Formula for {$code}: " . $e->getMessage();
                if (!$created) {
                    $this->retryFormulaNextSync($fgId, $status);
                }
            }
        }
    }

    /**
     * A formula that failed is tried again by the next sync (and reported
     * again until it works). A revised item keeps its old recipe number in
     * the import log, so it is still 'revised' next time. A new item was
     * logged with its recipe number by Phase 1, which would make it
     * 'current' (skipped, no error) next time: its recipe number is set to
     * NULL so the next sync sees it as revised and builds the formula.
     */
    private function retryFormulaNextSync(int $fgId, string $status): void
    {
        if ($status !== 'new') {
            return;
        }
        $this->db->update(
            'cms_import_log',
            ['cms_recipe_number' => null],
            "entity_type = 'finished_good' AND entity_id = ?",
            [$fgId]
        );
    }

    /**
     * Build formula_lines array from CMS recipe ingredients
     * (planFormulaLines()). When a line cannot be resolved the sync
     * reports one error for the recipe and returns no lines, so the
     * formula is not created (it used to be tried without the line and
     * fail again with "Formula lines must total 100%").
     */
    private function buildFormulaLines(
        array $item,
        array $fgMap,
        array $rmMap,
        array &$results
    ): array {
        $ingredients = $this->getRecipeIngredients((int) $item['cms_recipe_pk']);

        if (empty($ingredients)) {
            return [];
        }

        $plan = self::planFormulaLines(
            (string) $item['ItemCode'],
            $ingredients,
            $fgMap,
            $rmMap,
            fn(int $pk): array => $this->getRecipeIngredients($pk)
        );
        if ($plan['error'] !== null) {
            $results['errors'][] = $plan['error'];
            return [];
        }

        return $plan['lines'];
    }

    /* ------------------------------------------------------------------
     *  Incomplete Raw Materials
     * ----------------------------------------------------------------*/

    /**
     * Get raw materials imported from CMS that have no constituents saved
     * (with the supplier and the supplier's code for the item).
     *
     * Each row is augmented with:
     *   fg_direct_count — # of current formulas that reference the RM directly
     *   fg_total_count  — # of finished goods whose formula tree contains the RM
     *                     (transitive through any depth of FG sub-components)
     *
     * Sorted by fg_total_count DESC so the most-impactful raws surface first.
     */
    public function getIncompleteRawMaterials(): array
    {
        // An RM is "incomplete" when it has been imported from CMS but:
        //   - has no constituents, AND
        //   - is not flagged trade-secret (hazardous_no_cas = 0), AND
        //   - has never been saved by a user (no audit_log entry with a
        //     real user_id — that covers the case where the user reviewed
        //     the RM and determined it legitimately has no hazards), AND
        //   - isn't actually a packaged finished good that CMS imported as
        //     a raw material. CMS treats every stocked code as an item, so
        //     a pack variant like "E4404-3G" of a finished good "E4404"
        //     lands in raw_materials; those should never appear on the
        //     "needs info" list. Strip the pack extension (everything after
        //     the first '-') and exclude rows whose base code matches any
        //     finished_goods.product_code.
        // Migration 064: an item marked "No SDS required" is left off,
        // unless a current formula uses it (formula behaviour is unchanged:
        // its data still feeds that finished good, so it keeps a badge
        // here). Marking it is not a data review, so the flag's own audit
        // actions do not count as "saved by a user". This runs on the cron
        // path (import()), so the flag conditions are the guarded helpers.
        $rows = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name, rm.supplier_product_code, rm.created_at,
                    cil.cms_item_code,
                    (" . RawMaterial::sqlNoSdsRequired('rm') . ") AS sds_not_required
             FROM raw_materials rm
             INNER JOIN cms_import_log cil ON cil.entity_type = 'raw_material' AND cil.entity_id = rm.id
             LEFT JOIN raw_material_constituents rmc ON rmc.raw_material_id = rm.id
             WHERE rmc.id IS NULL
               AND (rm.hazardous_no_cas IS NULL OR rm.hazardous_no_cas = 0)
               AND NOT EXISTS (
                   SELECT 1 FROM audit_log a
                    WHERE a.entity_type = 'raw_material'
                      AND a.entity_id   = rm.id
                      AND a.user_id IS NOT NULL
                      AND a.action NOT IN (" . self::sdsNotRequiredAuditActionsSql() . ")
               )
               AND NOT EXISTS (
                   SELECT 1 FROM finished_goods fg
                    WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, '-', 1)
               )
               AND (" . RawMaterial::sqlNeedsSds('rm') . " OR " . self::sqlUsedInCurrentFormula('rm') . ")
             ORDER BY rm.internal_code"
        );

        if (empty($rows)) {
            return $rows;
        }
        foreach ($rows as &$row) {
            $row['sds_not_required'] = (int) ($row['sds_not_required'] ?? 0);
        }
        unset($row);

        // ── Direct usage: count distinct current formulas that reference each RM ──
        $directCounts = [];
        foreach ($this->db->fetchAll(
            "SELECT fl.raw_material_id, COUNT(DISTINCT f.finished_good_id) AS cnt
             FROM formula_lines fl
             JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1
             WHERE fl.raw_material_id IS NOT NULL
             GROUP BY fl.raw_material_id"
        ) as $r) {
            $directCounts[(int) $r['raw_material_id']] = (int) $r['cnt'];
        }

        // ── Transitive usage: count distinct FGs whose entire formula tree
        //    (through any depth of finished_good_component_id nesting)
        //    includes each RM. Build the reverse-dependency map in memory.

        // formula_id → list of { rm: int|null, fg: int|null }
        $linesByFormula = [];
        foreach ($this->db->fetchAll(
            "SELECT formula_id, raw_material_id, finished_good_component_id FROM formula_lines"
        ) as $r) {
            $linesByFormula[(int) $r['formula_id']][] = [
                'rm' => $r['raw_material_id'] !== null ? (int) $r['raw_material_id'] : null,
                'fg' => $r['finished_good_component_id'] !== null ? (int) $r['finished_good_component_id'] : null,
            ];
        }

        // finished_good_id → current formula_id
        $fgToFormulaId = [];
        foreach ($this->db->fetchAll(
            "SELECT id, finished_good_id FROM formulas WHERE is_current = 1"
        ) as $r) {
            $fgToFormulaId[(int) $r['finished_good_id']] = (int) $r['id'];
        }

        // Active FGs we want to count (top-level products, not every intermediate FG)
        $activeFgs = $this->db->fetchAll(
            "SELECT id FROM finished_goods WHERE is_active = 1"
        );

        // For each active FG, walk its formula tree once and collect the
        // set of raw_material_ids it transitively touches. Then increment
        // a per-RM counter for every RM seen.
        $cache = [];  // formula_id → set of RM ids
        $walk = function (int $formulaId, array $visited) use (&$walk, $linesByFormula, $fgToFormulaId, &$cache) {
            if (isset($cache[$formulaId])) {
                return $cache[$formulaId];
            }
            if (isset($visited[$formulaId])) {
                return [];  // cycle guard
            }
            $visited[$formulaId] = true;

            $rms = [];
            foreach ($linesByFormula[$formulaId] ?? [] as $line) {
                if ($line['rm'] !== null) {
                    $rms[$line['rm']] = true;
                } elseif ($line['fg'] !== null) {
                    $subFormulaId = $fgToFormulaId[$line['fg']] ?? null;
                    if ($subFormulaId !== null) {
                        foreach ($walk($subFormulaId, $visited) as $rmId => $_) {
                            $rms[$rmId] = true;
                        }
                    }
                }
            }

            $cache[$formulaId] = $rms;
            return $rms;
        };

        $totalCounts = [];
        foreach ($activeFgs as $fg) {
            $formulaId = $fgToFormulaId[(int) $fg['id']] ?? null;
            if ($formulaId === null) {
                continue;
            }
            $rmSet = $walk($formulaId, []);
            foreach (array_keys($rmSet) as $rmId) {
                $totalCounts[$rmId] = ($totalCounts[$rmId] ?? 0) + 1;
            }
        }

        // Attach counts to each row and sort.
        foreach ($rows as &$row) {
            $rmId = (int) $row['id'];
            $row['fg_direct_count'] = $directCounts[$rmId] ?? 0;
            $row['fg_total_count']  = $totalCounts[$rmId]  ?? 0;
        }
        unset($row);

        usort($rows, function (array $a, array $b): int {
            if ($a['fg_total_count'] !== $b['fg_total_count']) {
                return $b['fg_total_count'] <=> $a['fg_total_count'];
            }
            if ($a['fg_direct_count'] !== $b['fg_direct_count']) {
                return $b['fg_direct_count'] <=> $a['fg_direct_count'];
            }
            return strcmp($a['internal_code'], $b['internal_code']);
        });

        return $rows;
    }

    /**
     * SQL list of the audit_log actions written by the "No SDS required"
     * flag (migration 064). Marking an item is not a data review, so these
     * never count as "saved by a user". Constants only: safe to inline.
     */
    private static function sdsNotRequiredAuditActionsSql(): string
    {
        return "'" . implode("','", RawMaterial::SDS_NOT_REQUIRED_AUDIT_ACTIONS) . "'";
    }

    /** SQL condition: a current formula uses this raw material directly. */
    private static function sqlUsedInCurrentFormula(string $alias = 'rm'): string
    {
        return "EXISTS (SELECT 1 FROM formula_lines fl_nr
                         JOIN formulas f_nr ON f_nr.id = fl_nr.formula_id AND f_nr.is_current = 1
                        WHERE fl_nr.raw_material_id = {$alias}.id)";
    }

    /**
     * Raw materials marked "No SDS required" (migration 064) that a current
     * formula still uses. Formula behaviour is unchanged, so their data
     * (usually none) still feeds those finished goods' SDSs; the Incomplete
     * Raw Materials page lists them so someone checks each one belongs in
     * the formula. [] before the migration runs.
     *
     * @return list<array{id:int, internal_code:string, supplier_product_name:?string, fg_direct_count:int, fg_codes:string}>
     */
    public function getFlaggedRawMaterialsInFormulas(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier_product_name,
                    COUNT(DISTINCT f.finished_good_id) AS fg_direct_count,
                    GROUP_CONCAT(DISTINCT fg.product_code ORDER BY fg.product_code SEPARATOR ', ') AS fg_codes
             FROM raw_materials rm
             JOIN formula_lines fl ON fl.raw_material_id = rm.id
             JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1
             JOIN finished_goods fg ON fg.id = f.finished_good_id
             WHERE " . RawMaterial::sqlNoSdsRequired('rm') . "
             GROUP BY rm.id, rm.internal_code, rm.supplier_product_name
             ORDER BY fg_direct_count DESC, rm.internal_code"
        );
        foreach ($rows as &$row) {
            $row['id']              = (int) $row['id'];
            $row['fg_direct_count'] = (int) $row['fg_direct_count'];
            $row['fg_codes']        = (string) ($row['fg_codes'] ?? '');
        }
        unset($row);
        return $rows;
    }

    /**
     * Unreviewed raw materials ranked by how many finished goods would
     * become eligible for bulk SDS publish if ONLY that RM is reviewed —
     * i.e. RMs that are the *single* remaining blocker for at least one FG.
     *
     * Helps prioritize review work by leverage. Reviewing the top row of
     * this list unblocks the most SDSs per unit of effort. RMs that share
     * blocking with another unreviewed RM (i.e. an FG has ≥2 unreviewed
     * RMs in its formula tree) are excluded — reviewing just one of those
     * wouldn't unblock anything on its own.
     *
     * Returns rows with:
     *   id, internal_code, supplier, supplier_product_name, supplier_product_code,
     *   cms_item_code, created_at, unblock_count, example_fgs (up to 5), all_fgs.
     * Sorted by unblock_count DESC, then internal_code ASC.
     */
    public function getSingleBlockerImpact(): array
    {
        // RMs that are already reviewed — they can't be blockers.
        $reviewedRms = \SDS\Services\SDSReadinessService::loadReviewedRmIds($this->db);

        // Same tree-walk shape as getIncompleteRawMaterials(): build the
        // formula graph in memory so we can accumulate the transitive
        // RM closure per FG cheaply.
        $linesByFormula = [];
        foreach ($this->db->fetchAll(
            "SELECT formula_id, raw_material_id, finished_good_component_id FROM formula_lines"
        ) as $r) {
            $linesByFormula[(int) $r['formula_id']][] = [
                'rm' => $r['raw_material_id']           !== null ? (int) $r['raw_material_id']           : null,
                'fg' => $r['finished_good_component_id'] !== null ? (int) $r['finished_good_component_id'] : null,
            ];
        }

        $fgToFormulaId = [];
        foreach ($this->db->fetchAll(
            "SELECT id, finished_good_id FROM formulas WHERE is_current = 1"
        ) as $r) {
            $fgToFormulaId[(int) $r['finished_good_id']] = (int) $r['id'];
        }

        $activeFgs = $this->db->fetchAll(
            "SELECT id, product_code FROM finished_goods WHERE is_active = 1"
        );

        // RM code → FG match lookup (skip fake RMs that are actually FGs)
        $rmCodeById = [];
        foreach ($this->db->fetchAll("SELECT id, internal_code FROM raw_materials") as $r) {
            $rmCodeById[(int) $r['id']] = $r['internal_code'];
        }
        $fgIdByCode = [];
        foreach ($activeFgs as $r) {
            $fgIdByCode[$r['product_code']] = (int) $r['id'];
        }

        $cache = [];
        $walk = function (int $formulaId, array $visited) use (&$walk, $linesByFormula, $fgToFormulaId, $rmCodeById, $fgIdByCode, &$cache) {
            if (isset($cache[$formulaId])) {
                return $cache[$formulaId];
            }
            if (isset($visited[$formulaId])) {
                return []; // cycle guard
            }
            $visited[$formulaId] = true;

            $rms = [];
            foreach ($linesByFormula[$formulaId] ?? [] as $line) {
                if ($line['rm'] !== null) {
                    $rmCode = $rmCodeById[$line['rm']] ?? '';
                    $baseCode = strip_pack_extension($rmCode);
                    $matchedFgId = $fgIdByCode[$rmCode] ?? $fgIdByCode[$baseCode] ?? null;

                    if ($matchedFgId !== null) {
                        $subFormulaId = $fgToFormulaId[$matchedFgId] ?? null;
                        if ($subFormulaId !== null) {
                            foreach ($walk($subFormulaId, $visited) as $rmId => $_) {
                                $rms[$rmId] = true;
                            }
                        }
                    } else {
                        $rms[$line['rm']] = true;
                    }
                } elseif ($line['fg'] !== null) {
                    $subFormulaId = $fgToFormulaId[$line['fg']] ?? null;
                    if ($subFormulaId !== null) {
                        foreach ($walk($subFormulaId, $visited) as $rmId => $_) {
                            $rms[$rmId] = true;
                        }
                    }
                }
            }

            $cache[$formulaId] = $rms;
            return $rms;
        };

        // For each active FG, find its unreviewed RMs. If the count is
        // exactly 1, that RM is the single blocker for this FG.
        $blockerImpact = []; // rm_id => ['fgs' => [product_code, …]]
        foreach ($activeFgs as $fg) {
            $formulaId = $fgToFormulaId[(int) $fg['id']] ?? null;
            if ($formulaId === null) {
                continue;
            }

            $sole = null;
            foreach (array_keys($walk($formulaId, [])) as $rmId) {
                if (isset($reviewedRms[$rmId])) {
                    continue;
                }
                if ($sole === null) {
                    $sole = $rmId;
                } else {
                    // Second unreviewed RM — this FG has >1 blocker.
                    $sole = false;
                    break;
                }
            }

            if (is_int($sole)) {
                $blockerImpact[$sole]['fgs'][] = $fg['product_code'];
            }
        }

        if (empty($blockerImpact)) {
            return [];
        }

        // Pull metadata for the RMs we care about, keeping existing
        // cms_import_log join pattern so CMS codes appear when available.
        $rmIds = array_keys($blockerImpact);
        $placeholders = implode(',', array_fill(0, count($rmIds), '?'));
        // sds_not_required (migration 064) is display-only here: a marked
        // item in a formula still blocks until someone reviews its data.
        $rmsMeta = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name, rm.supplier_product_code, rm.created_at,
                    cil.cms_item_code,
                    (" . RawMaterial::sqlNoSdsRequired('rm') . ") AS sds_not_required
             FROM raw_materials rm
             LEFT JOIN cms_import_log cil
                    ON cil.entity_type = 'raw_material' AND cil.entity_id = rm.id
             WHERE rm.id IN ({$placeholders})",
            $rmIds
        );

        $result = [];
        foreach ($rmsMeta as $row) {
            $rmId = (int) $row['id'];
            $fgs  = $blockerImpact[$rmId]['fgs'] ?? [];
            sort($fgs);
            $row['sds_not_required'] = (int) ($row['sds_not_required'] ?? 0);
            $row['unblock_count'] = count($fgs);
            $row['example_fgs']   = array_slice($fgs, 0, 5);
            $row['all_fgs']       = $fgs;
            $result[] = $row;
        }

        usort($result, function (array $a, array $b): int {
            if ($a['unblock_count'] !== $b['unblock_count']) {
                return $b['unblock_count'] <=> $a['unblock_count'];
            }
            return strcmp($a['internal_code'], $b['internal_code']);
        });

        return $result;
    }

    /**
     * Raw materials with trade-secret content — either the whole RM
     * is in hazardous_no_cas mode (vendor refused to disclose any
     * CAS at all, hazards live in raw_materials.manual_hazard_json),
     * or specific constituents are flagged is_trade_secret=1 within
     * an otherwise-disclosed composition.
     *
     * The federal hazard-data threshold check trips on the synthetic
     * "TRADE_SECRET" CAS and blocks publishing when the trade-secret
     * percentage exceeds the configured limit. This list is the
     * vendor-outreach worklist: chase the supplier on each row to
     * get full disclosure.
     *
     * Returns rows with:
     *   id, internal_code, supplier, supplier_product_name,
     *   supplier_product_code, cms_item_code, created_at,
     *   ts_type      ('whole_rm' | 'constituents' | 'both'),
     *   ts_pct       — sum of trade-secret pct in this RM (whole_rm = 100),
     *   ts_count     — number of trade-secret constituent rows (0 if whole_rm only),
     *   fg_total_count — distinct active FGs whose formula tree contains the RM.
     * Sorted by fg_total_count DESC, then ts_pct DESC, so the most
     * compliance-impactful vendors surface first.
     */
    public function getTradeSecretRawMaterials(): array
    {
        // Migration 064: items marked "No SDS required" are dropped below
        // unless a current formula uses them (badged then).
        $nrExpr = RawMaterial::sqlNoSdsRequired('rm');

        // Whole-RM trade secret: hazardous_no_cas flag set.
        $whole = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name,
                    rm.supplier_product_code, rm.created_at, cil.cms_item_code,
                    ({$nrExpr}) AS sds_not_required
             FROM raw_materials rm
             LEFT JOIN cms_import_log cil
                    ON cil.entity_type = 'raw_material' AND cil.entity_id = rm.id
             WHERE rm.hazardous_no_cas = 1
             ORDER BY rm.internal_code"
        );

        // Constituent-level trade secret: any rmc row with is_trade_secret=1.
        // Sum pct_exact (or pct_max as fallback) so we can prioritise by
        // how much of the RM is undisclosed.
        $constRows = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name,
                    rm.supplier_product_code, rm.created_at, cil.cms_item_code,
                    rm.hazardous_no_cas,
                    COUNT(rmc.id) AS ts_count,
                    SUM(COALESCE(rmc.pct_exact, rmc.pct_max, rmc.pct_min, 0)) AS ts_pct,
                    MAX({$nrExpr}) AS sds_not_required
             FROM raw_materials rm
             INNER JOIN raw_material_constituents rmc
                     ON rmc.raw_material_id = rm.id AND rmc.is_trade_secret = 1
             LEFT JOIN cms_import_log cil
                    ON cil.entity_type = 'raw_material' AND cil.entity_id = rm.id
             GROUP BY rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name,
                      rm.supplier_product_code, rm.created_at, cil.cms_item_code,
                      rm.hazardous_no_cas
             ORDER BY rm.internal_code"
        );

        // Merge the two sets, classifying each RM by which kind(s) of
        // trade-secret content it has.
        $byId = [];
        foreach ($whole as $row) {
            $byId[(int) $row['id']] = [
                'id'                    => (int) $row['id'],
                'internal_code'         => $row['internal_code'],
                'supplier'              => $row['supplier'],
                'supplier_product_name' => $row['supplier_product_name'],
                'supplier_product_code' => $row['supplier_product_code'],
                'created_at'            => $row['created_at'],
                'cms_item_code'         => $row['cms_item_code'],
                'ts_type'               => 'whole_rm',
                'ts_pct'                => 100.0,
                'ts_count'              => 0,
                'sds_not_required'      => (int) ($row['sds_not_required'] ?? 0),
            ];
        }
        foreach ($constRows as $row) {
            $rmId = (int) $row['id'];
            if (isset($byId[$rmId])) {
                // Already in whole_rm bucket — RM has both flags somehow.
                $byId[$rmId]['ts_type']  = 'both';
                $byId[$rmId]['ts_count'] = (int) $row['ts_count'];
                // Keep ts_pct = 100 because whole_rm dominates.
            } else {
                $byId[$rmId] = [
                    'id'                    => $rmId,
                    'internal_code'         => $row['internal_code'],
                    'supplier'              => $row['supplier'],
                    'supplier_product_name' => $row['supplier_product_name'],
                    'supplier_product_code' => $row['supplier_product_code'],
                    'created_at'            => $row['created_at'],
                    'cms_item_code'         => $row['cms_item_code'],
                    'ts_type'               => 'constituents',
                    'ts_pct'                => round((float) $row['ts_pct'], 4),
                    'ts_count'              => (int) $row['ts_count'],
                    'sds_not_required'      => (int) ($row['sds_not_required'] ?? 0),
                ];
            }
        }

        if (empty($byId)) {
            return [];
        }

        // Reuse the same formula tree walk as getIncompleteRawMaterials
        // to compute transitive FG usage per RM. Identical pattern; if
        // this gets reused a third time it should be extracted.
        $linesByFormula = [];
        foreach ($this->db->fetchAll(
            "SELECT formula_id, raw_material_id, finished_good_component_id FROM formula_lines"
        ) as $r) {
            $linesByFormula[(int) $r['formula_id']][] = [
                'rm' => $r['raw_material_id']            !== null ? (int) $r['raw_material_id']            : null,
                'fg' => $r['finished_good_component_id'] !== null ? (int) $r['finished_good_component_id'] : null,
            ];
        }
        $fgToFormulaId = [];
        foreach ($this->db->fetchAll(
            "SELECT id, finished_good_id FROM formulas WHERE is_current = 1"
        ) as $r) {
            $fgToFormulaId[(int) $r['finished_good_id']] = (int) $r['id'];
        }
        $activeFgs = $this->db->fetchAll("SELECT id FROM finished_goods WHERE is_active = 1");
        $cache = [];
        $walk  = function (int $formulaId, array $visited) use (&$walk, $linesByFormula, $fgToFormulaId, &$cache) {
            if (isset($cache[$formulaId])) { return $cache[$formulaId]; }
            if (isset($visited[$formulaId])) { return []; }
            $visited[$formulaId] = true;
            $rms = [];
            foreach ($linesByFormula[$formulaId] ?? [] as $line) {
                if ($line['rm'] !== null) {
                    $rms[$line['rm']] = true;
                } elseif ($line['fg'] !== null) {
                    $sub = $fgToFormulaId[$line['fg']] ?? null;
                    if ($sub !== null) {
                        foreach ($walk($sub, $visited) as $rmId => $_) { $rms[$rmId] = true; }
                    }
                }
            }
            $cache[$formulaId] = $rms;
            return $rms;
        };
        $totalCounts = [];
        foreach ($activeFgs as $fg) {
            $formulaId = $fgToFormulaId[(int) $fg['id']] ?? null;
            if ($formulaId === null) { continue; }
            foreach (array_keys($walk($formulaId, [])) as $rmId) {
                $totalCounts[$rmId] = ($totalCounts[$rmId] ?? 0) + 1;
            }
        }

        // Raw materials a current formula uses directly.
        $inCurrentFormula = [];
        foreach ($fgToFormulaId as $currentFormulaId) {
            foreach ($linesByFormula[$currentFormulaId] ?? [] as $line) {
                if ($line['rm'] !== null) {
                    $inCurrentFormula[$line['rm']] = true;
                }
            }
        }

        $rows = array_values($byId);
        foreach ($rows as &$row) {
            $row['fg_total_count'] = $totalCounts[(int) $row['id']] ?? 0;
        }
        unset($row);

        // Migration 064: a vendor chase list, so items marked "No SDS
        // required" are dropped, unless a current formula uses them (their
        // data still feeds that finished good; the view badges them).
        $rows = array_values(array_filter(
            $rows,
            static fn(array $r): bool => $r['sds_not_required'] === 0 || isset($inCurrentFormula[(int) $r['id']])
        ));

        usort($rows, function (array $a, array $b): int {
            if ($a['fg_total_count'] !== $b['fg_total_count']) {
                return $b['fg_total_count'] <=> $a['fg_total_count'];
            }
            if ((float) $a['ts_pct'] !== (float) $b['ts_pct']) {
                return ((float) $b['ts_pct']) <=> ((float) $a['ts_pct']);
            }
            return strcmp($a['internal_code'], $b['internal_code']);
        });

        return $rows;
    }

    /* ------------------------------------------------------------------
     *  Phase 5: Import Aliases
     * ----------------------------------------------------------------*/

    /**
     * Import aliases from CMS Item table (ReplacedBy self-join).
     * Alias ItemCode → customer_code, parent ItemCode → internal_code_base
     * (code before the first hyphen: the matching key for the company's own
     * codes). customer_code_base is the alias code without its pack size
     * (PackExtensions::strip(), the Admin Settings list; migration 074): an
     * alias group, the aliases that share one SDS, is one internal_code_base
     * and one customer_code_base. This is the only place aliases are written.
     */
    private function importAliases(array &$results): void
    {
        try {
            $aliases = $this->cms->fetchAll(
                "SELECT alias.ItemCode AS alias_code,
                        alias.Description AS alias_description,
                        inv.ItemCode AS inventory_code
                 FROM CMS.dbo.Item alias
                 JOIN CMS.dbo.Item inv ON alias.ReplacedBy = inv.Item
                 WHERE alias.ReplacedBy IS NOT NULL
                 ORDER BY alias.ItemCode"
            );
        } catch (\Throwable $e) {
            $results['errors'][] = 'Alias import failed: ' . $e->getMessage();
            return;
        }

        // Batch upsert using INSERT ... ON DUPLICATE KEY UPDATE
        $pdo = $this->db->getPdo();
        $batchSize = 500;
        $total = 0;
        // The list as saved now (a long-running sync must not keep an older one).
        PackExtensions::resetCache();
        $packList = PackExtensions::list($this->db);
        // Before migration 074 (update.sh copies the code first, and goes on
        // when a migration fails) the column is left out, so the aliases and
        // the phases after them (families, shipments, customers) still import.
        $withBase = PackExtensions::hasBaseColumn($this->db);
        if (!$withBase) {
            $results['errors'][] = 'Aliases imported without their code without the pack size: aliases.customer_code_base is missing (run migration 074, then scripts/refresh-alias-code-bases.php).';
        }

        for ($offset = 0; $offset < count($aliases); $offset += $batchSize) {
            $batch = array_slice($aliases, $offset, $batchSize);
            $placeholders = [];
            $params = [];

            foreach ($batch as $row) {
                $customerCode = trim($row['alias_code']);
                $description  = trim($row['alias_description'] ?? '');
                $internalCode = trim($row['inventory_code']);

                if ($customerCode === '' || $internalCode === '') {
                    continue;
                }

                $internalCodeBase = str_contains($internalCode, '-')
                    ? substr($internalCode, 0, strpos($internalCode, '-'))
                    : $internalCode;

                $placeholders[] = $withBase ? '(?, ?, ?, ?, ?)' : '(?, ?, ?, ?)';
                $params[] = $customerCode;
                if ($withBase) {
                    $params[] = PackExtensions::strip($customerCode, $packList);
                }
                $params[] = $description;
                $params[] = $internalCode;
                $params[] = $internalCodeBase;
            }

            if (empty($placeholders)) {
                continue;
            }

            $sql = $withBase
                ? "INSERT INTO `aliases` (`customer_code`, `customer_code_base`, `description`, `internal_code`, `internal_code_base`)
                    VALUES " . implode(', ', $placeholders) . "
                    ON DUPLICATE KEY UPDATE
                        `customer_code_base` = VALUES(`customer_code_base`),
                        `description` = VALUES(`description`),
                        `internal_code` = VALUES(`internal_code`),
                        `internal_code_base` = VALUES(`internal_code_base`)"
                : "INSERT INTO `aliases` (`customer_code`, `description`, `internal_code`, `internal_code_base`)
                    VALUES " . implode(', ', $placeholders) . "
                    ON DUPLICATE KEY UPDATE
                        `description` = VALUES(`description`),
                        `internal_code` = VALUES(`internal_code`),
                        `internal_code_base` = VALUES(`internal_code_base`)";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $total += count($placeholders);
        }

        $results['aliases_created'] = $total;
        $results['aliases_updated'] = 0;
    }

    /* ------------------------------------------------------------------
     *  Phase 5b: Product families (audit #3)
     * ----------------------------------------------------------------*/

    /**
     * Re-resolve every raw material / finished good family (manual > rule >
     * content) and apply the result. Reassigned raw materials are bumped and
     * reassigned products flagged by FamilyResolver, so the bulk publish that
     * follows in cron/cms-sync.php regenerates the affected SDSs.
     */
    private function recomputeProductFamilies(?int $userId, array &$results): void
    {
        try {
            $r = \SDS\Services\FamilyResolver::recompute(true, $userId, 'CMS import: product family recompute');
            $results['families_changed']    = (int) $r['counts']['rm_changed'] + (int) $r['counts']['fg_changed'];
            $results['families_bumped_rms'] = (int) $r['bumped_rms'];
            $results['families_queued']     = (int) $r['queued'];
        } catch (\Throwable $e) {
            $results['errors'][] = 'Product family recompute failed: ' . $e->getMessage();
        }
    }

    /* ------------------------------------------------------------------
     *  Phase 6: Import Shipments
     * ----------------------------------------------------------------*/

    /**
     * Import shipment data from CMS ShipmentDetails view.
     * Uses a configurable lookback window (default 90 days).
     */
    private function importShipments(array &$results): void
    {
        $daysRow = $this->db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.shipment_days'");
        $days = (int) ($daysRow['value'] ?? 1095);

        try {
            $shipments = $this->cms->fetchAll(
                "SELECT sd.BillTo, sd.ShipTo, sd.ShipToName, sd.DateShipped,
                        sd.ItemCode, inv_item.Description AS ItemDescription,
                        sd.ItemName, alias_item.Description AS ItemNameDescription,
                        sd.QtyShipped, sd.TransDocument, sd.Ordr, sd.ChangeSet
                 FROM CMS.dbo.ShipmentDetails sd
                 LEFT JOIN CMS.dbo.Item inv_item ON inv_item.ItemCode = sd.ItemCode
                 LEFT JOIN CMS.dbo.Item alias_item ON alias_item.ItemCode = sd.ItemName
                 WHERE sd.DateShipped >= DATEADD(day, -{$days}, GETDATE())
                 ORDER BY sd.DateShipped DESC"
            );
        } catch (\Throwable $e) {
            $results['errors'][] = 'Shipment import failed: ' . $e->getMessage();
            return;
        }

        // Batch upsert using INSERT ... ON DUPLICATE KEY UPDATE
        $pdo = $this->db->getPdo();
        $batchSize = 500;
        $total = 0;
        $cols = ['bill_to','ship_to','ship_to_name','date_shipped','item_code','item_description',
                 'item_name','item_name_description','qty_shipped','invoice_number','order_number','cms_changeset'];
        $colList = '`' . implode('`, `', $cols) . '`';
        $updateParts = [];
        foreach ($cols as $c) {
            if ($c !== 'cms_changeset') { // don't update the dedup key
                $updateParts[] = "`{$c}` = VALUES(`{$c}`)";
            }
        }
        $updateSql = implode(', ', $updateParts);

        for ($offset = 0; $offset < count($shipments); $offset += $batchSize) {
            $batch = array_slice($shipments, $offset, $batchSize);
            $placeholders = [];
            $params = [];

            foreach ($batch as $row) {
                $itemCode    = trim($row['ItemCode'] ?? '');
                $dateShipped = $row['DateShipped'] ?? null;
                if ($itemCode === '' || $dateShipped === null) {
                    continue;
                }

                $placeholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                $params[] = trim($row['BillTo'] ?? '');
                $params[] = trim($row['ShipTo'] ?? '');
                $params[] = trim($row['ShipToName'] ?? '');
                $params[] = $dateShipped;
                $params[] = $itemCode;
                $params[] = trim($row['ItemDescription'] ?? '');
                $params[] = trim($row['ItemName'] ?? '');
                $params[] = trim($row['ItemNameDescription'] ?? '');
                $params[] = (float) ($row['QtyShipped'] ?? 0);
                $params[] = trim($row['TransDocument'] ?? '');
                $params[] = $row['Ordr'] !== null ? (string) $row['Ordr'] : null;
                $params[] = $row['ChangeSet'] ?? null;
            }

            if (empty($placeholders)) {
                continue;
            }

            $sql = "INSERT INTO `shipment_detail` ({$colList})
                    VALUES " . implode(', ', $placeholders) . "
                    ON DUPLICATE KEY UPDATE {$updateSql}";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $total += count($placeholders);
        }

        $results['shipments_imported'] = $total;
    }

    /* ------------------------------------------------------------------
     *  Phase 7: Auto-Create Customers
     * ----------------------------------------------------------------*/

    /**
     * Create customer records for any Ship To codes found in shipment_detail
     * that don't already exist in the customers table.
     * Regulatory email is left blank — admin fills it in via Customer Manager.
     */
    private function autoCreateCustomers(array &$results): void
    {
        $newCustomers = $this->db->fetchAll(
            "SELECT DISTINCT sd.ship_to, sd.ship_to_name
             FROM shipment_detail sd
             LEFT JOIN customers c ON c.ship_to = sd.ship_to
             WHERE c.id IS NULL
               AND sd.ship_to IS NOT NULL AND sd.ship_to != ''"
        );

        $created = 0;
        foreach ($newCustomers as $row) {
            try {
                $this->db->insert('customers', [
                    'ship_to'      => $row['ship_to'],
                    'ship_to_name' => $row['ship_to_name'] ?? '',
                ]);
                $created++;
            } catch (\Throwable $e) {
                // Skip duplicates (race condition safe)
            }
        }

        $results['customers_created'] = $created;
    }

    /* ------------------------------------------------------------------
     *  Import Log helpers
     * ----------------------------------------------------------------*/

    /**
     * Get the import log for all finished goods, keyed by item code.
     */
    private function getImportLogForFinishedGoods(): array
    {
        $rows = $this->db->fetchAll(
            "SELECT cms_item_code, cms_recipe_number, cms_recipe_pk, entity_id
             FROM cms_import_log
             WHERE entity_type = 'finished_good'"
        );

        $map = [];
        foreach ($rows as $row) {
            $map[$row['cms_item_code']] = $row;
        }
        return $map;
    }

    /**
     * Insert or update the import log entry for an entity.
     *
     * Uses the unique index on (entity_type, entity_id) for upsert.
     */
    private function upsertImportLog(
        string $cmsItemCode,
        int $cmsItemPk,
        ?string $recipeNumber,
        ?int $recipePk,
        string $entityType,
        int $entityId,
        ?int $userId
    ): void {
        // Check if entry already exists
        $existing = $this->db->fetch(
            "SELECT id FROM cms_import_log WHERE entity_type = ? AND entity_id = ?",
            [$entityType, $entityId]
        );

        if ($existing) {
            $this->db->update('cms_import_log', [
                'cms_item_code'     => $cmsItemCode,
                'cms_item_pk'       => $cmsItemPk,
                'cms_recipe_number' => $recipeNumber,
                'cms_recipe_pk'     => $recipePk,
                'imported_by'       => $userId,
                'imported_at'       => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $existing['id']]);
        } else {
            $this->db->insert('cms_import_log', [
                'cms_item_code'     => $cmsItemCode,
                'cms_item_pk'       => $cmsItemPk,
                'cms_recipe_number' => $recipeNumber,
                'cms_recipe_pk'     => $recipePk,
                'entity_type'       => $entityType,
                'entity_id'         => $entityId,
                'imported_by'       => $userId,
            ]);
        }
    }

    /**
     * Determine if a recipe ingredient is a true finished good sub-component.
     *
     * An ingredient is only a FG if it has a CostingRecipe that is a formula
     * recipe (isFormulaRecipe(): a versioned formula like "E1202.03", or the
     * dotless E1325 whose code has no pack extension). Ingredients whose
     * CostingRecipe is a pack recipe (like "5545-1GT") return false here;
     * callers resolve them to the finished good they are a pack size of, or
     * to their contents (resolveRecipeLine()) — never to a raw material
     * with their own code.
     */
    public static function isFinishedGoodIngredient(array $ing): bool
    {
        if (($ing['ingredient_costing_recipe'] ?? null) === null) {
            return false;
        }

        return self::isFormulaRecipe(
            (string) ($ing['ingredient_code'] ?? ''),
            (string) ($ing['ingredient_recipe_number'] ?? '')
        );
    }

    private function getExistingRawMaterialCodes(): array
    {
        $rows = $this->db->fetchAll("SELECT internal_code FROM raw_materials");
        return array_column($rows, 'internal_code');
    }

    /**
     * Raw materials with stock on hand in CMS that are missing
     * constituent data and/or a vendor SDS upload (so they can't be
     * listed in the RM SDS Book). Sorted by quantity on hand, descending.
     */
    public function getInventoryGaps(): array
    {
        // On-hand quantity per item, summed across all sublots/locations
        $onHand = $this->cms->fetchAll(
            "SELECT i.ItemCode, i.Unit, SUM(inv.Qty) AS qty_on_hand
             FROM CMS.dbo.Inventory inv
             JOIN CMS.dbo.Item i ON i.Item = inv.Item
             WHERE i.ItemCode IS NOT NULL
             GROUP BY i.ItemCode, i.Unit
             HAVING SUM(inv.Qty) > 0"
        );

        $onHandMap = [];
        foreach ($onHand as $r) {
            $code = trim((string) $r['ItemCode']);
            if ($code !== '') {
                $onHandMap[$code] = $r;
            }
        }
        if (empty($onHandMap)) {
            return [];
        }

        // Migration 064: items marked "No SDS required" (pails, lids, colour
        // guides) never get a vendor SDS, so they are left off this
        // inventory chase list. Marking an item is not a data review, so
        // the flag's own audit actions do not count as user_reviewed.
        $rms = $this->db->fetchAll(
            "SELECT rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name, rm.supplier_product_code, rm.hazardous_no_cas,
                    (SELECT COUNT(*) FROM raw_material_constituents rmc WHERE rmc.raw_material_id = rm.id) AS constituent_count,
                    (SELECT COUNT(*) FROM raw_material_sds rs WHERE rs.raw_material_id = rm.id) AS sds_count,
                    EXISTS(SELECT 1 FROM audit_log a
                           WHERE a.entity_type = 'raw_material' AND a.entity_id = rm.id
                             AND a.user_id IS NOT NULL
                             AND a.action NOT IN (" . self::sdsNotRequiredAuditActionsSql() . ")) AS user_reviewed,
                    EXISTS(SELECT 1 FROM finished_goods fg
                           WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, '-', 1)) AS is_fg_variant
             FROM raw_materials rm
             WHERE " . RawMaterial::sqlNeedsSds('rm')
        );

        $gaps = [];
        foreach ($rms as $rm) {
            $code = $rm['internal_code'];
            if (!isset($onHandMap[$code])) {
                continue;
            }

            // Packaged finished-good variants that CMS imported as RMs are
            // not vendor raw materials — never list them here.
            if ((int) ($rm['is_fg_variant'] ?? 0) === 1) {
                continue;
            }

            // Same completeness rule as the Needs Details tab: an RM with no
            // constituents is fine when it's trade-secret (hazardous_no_cas)
            // or a user reviewed and saved it (legitimately non-hazardous).
            $missingData = ((int) $rm['constituent_count'] === 0)
                && ((int) ($rm['hazardous_no_cas'] ?? 0) === 0)
                && ((int) ($rm['user_reviewed'] ?? 0) === 0);
            $missingSds  = ((int) $rm['sds_count'] === 0);

            if (!$missingData && !$missingSds) {
                continue;
            }

            $gaps[] = [
                'id'                    => (int) $rm['id'],
                'internal_code'         => $code,
                'supplier'              => $rm['supplier'],
                'supplier_product_name' => $rm['supplier_product_name'],
                'supplier_product_code' => $rm['supplier_product_code'],
                'qty_on_hand'           => (float) $onHandMap[$code]['qty_on_hand'],
                'unit'                  => $onHandMap[$code]['Unit'] ?? '',
                'missing_data'          => $missingData,
                'missing_sds'           => $missingSds,
            ];
        }

        usort($gaps, fn($a, $b) => $b['qty_on_hand'] <=> $a['qty_on_hand']);

        return $gaps;
    }
}
