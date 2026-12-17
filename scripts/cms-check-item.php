#!/usr/bin/env php
<?php
/**
 * cms-check-item.php — diagnose why a CMS item was (or would be)
 * imported as a raw material.
 *
 * Shows the item's GL group, costing recipe, the recipes on its PK line
 * (active / published), which recipe the sync uses and why
 * (CMSImportService::chooseActiveRecipe(): an old recipe made active
 * again in CMS is used when the costing recipe is not active), which
 * recipes use it as an ingredient (costing recipes and active recipes
 * that are not, each marked when the sync does not read it:
 * CMSImportService::parentRecipeUse()), and how the import classifies it
 * (formula recipe = finished good; pack recipe = a pack size, with its
 * contents; no recipe = raw material). Locally it
 * also shows the "No SDS required" flag (migration 064), whether the
 * item's base is ignored by aliases / labels / sends, and any CMS import
 * exclusion left by a delete (migration 063).
 *
 * Usage:
 *   php scripts/cms-check-item.php 5545-1GT
 *   php scripts/cms-check-item.php E1902
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\RawMaterial;
use SDS\Services\CMSDatabase;
use SDS\Services\CMSImportService;
use SDS\Services\PublishClock;

$code = trim($argv[1] ?? '');
if ($code === '') {
    fwrite(STDERR, "Usage: php scripts/cms-check-item.php <ItemCode>\n");
    exit(1);
}

new App();
$db = Database::getInstance();

if (!CMSDatabase::isConfigured()) {
    fwrite(STDERR, "CMS database is not configured.\n");
    exit(1);
}
$cms = CMSDatabase::getInstance();

echo "=============================================================\n";
echo "  CMS Item Check: {$code}\n";
echo "=============================================================\n\n";

// ── 1. The item itself ──
$item = $cms->fetch(
    "SELECT i.Item, i.ItemCode, i.Description, i.CostingRecipe,
            g.Description AS gl_group,
            r.RecipeNumber, r.Inactive, r.IsPublished,
            CONVERT(varchar(23), r.DatePublished, 121) AS DatePublished
     FROM CMS.dbo.Item i
     LEFT JOIN CMS.dbo.GLGroup g ON g.GLGroup = i.GLGroup
     LEFT JOIN CMS.dbo.Recipe r ON i.CostingRecipe = r.Recipe
     WHERE i.ItemCode = ?",
    [$code]
);

if ($item === null) {
    echo "Item '{$code}' not found in CMS.\n";
    exit(1);
}

$hasRecipe   = $item['CostingRecipe'] !== null;
$recipeNum   = (string) ($item['RecipeNumber'] ?? '');
// The import's rule (owner, 2026-12-16): a dot in the recipe number, or a
// code with no pack extension (the dotless E1325), is a formula recipe.
$formulaRule = $hasRecipe && CMSImportService::isFormulaRecipe((string) $item['ItemCode'], $recipeNum);
$costingState = $hasRecipe ? CMSImportService::recipeStateWords($item['Inactive'], $item['IsPublished']) : '';

echo "CMS item:\n";
echo "  Description:    " . ($item['Description'] ?? '—') . "\n";
echo "  GL group:       " . ($item['gl_group'] ?? '—') . "\n";
echo "  CostingRecipe:  " . ($hasRecipe ? "yes (RecipeNumber: {$recipeNum}, {$costingState})" : 'none (NULL)') . "\n\n";

// ── 1b. The item's recipes (PK line) and the recipe the sync uses ──
// Owner, 2026-12-16: "if we make an old recipe active it should generate a
// new sds for what is now the active recipe version." Same rule as the sync.
$pkRecipes = $cms->fetchAll(
    "SELECT DISTINCT r.Recipe AS recipe_pk, r.RecipeNumber, r.Inactive, r.IsPublished,
            CONVERT(varchar(23), r.DatePublished, 121) AS DatePublished
     FROM CMS.dbo.RecipeDetail pk
     JOIN CMS.dbo.Recipe r ON r.Recipe = pk.Recipe
     WHERE pk.Item = ? AND pk.Context = 'PK'
     ORDER BY r.RecipeNumber, r.Recipe",
    [(int) $item['Item']]
);
$choice = null;
if ($formulaRule) {
    $choice = CMSImportService::chooseActiveRecipe((string) $item['ItemCode'], [
        'recipe_pk'     => (int) $item['CostingRecipe'],
        'RecipeNumber'  => $recipeNum,
        'Inactive'      => $item['Inactive'],
        'IsPublished'   => $item['IsPublished'],
        'DatePublished' => $item['DatePublished'],
    ], $pkRecipes);
}
$usedNum = $choice !== null ? (string) $choice['recipe']['RecipeNumber'] : $recipeNum;

if ($hasRecipe || $pkRecipes !== []) {
    echo "Recipes on the item's PK line (" . count($pkRecipes) . "):\n";
    if ($pkRecipes === []) {
        echo "  (none)\n";
    } else {
        printf("  %-16s %-9s %-12s %-24s\n", 'RecipeNumber', 'Inactive', 'IsPublished', 'DatePublished');
    }
    $costingOnPk = false;
    foreach ($pkRecipes as $r) {
        $marks = [];
        if ($hasRecipe && (int) $r['recipe_pk'] === (int) $item['CostingRecipe']) {
            $marks[] = 'costing recipe';
            $costingOnPk = true;
        }
        if ($choice !== null && (int) $r['recipe_pk'] === (int) $choice['recipe']['recipe_pk']) {
            $marks[] = 'used by the sync';
        }
        printf("  %-16s %-9s %-12s %-24s%s\n", (string) $r['RecipeNumber'],
            $r['Inactive'] === null ? 'NULL' : (string) (int) $r['Inactive'],
            $r['IsPublished'] === null ? 'NULL' : (string) (int) $r['IsPublished'],
            (string) ($r['DatePublished'] ?? '—'),
            $marks !== [] ? '  <- ' . implode(', ', $marks) : '');
    }
    if ($hasRecipe && !$costingOnPk) {
        echo "  (the costing recipe {$recipeNum} is not on this item's PK line)\n";
    }
    if ($choice !== null) {
        echo "  A recipe counts when it is active and published (Inactive 0, IsPublished 1).\n";
        echo "\nRecipe the sync uses: {$usedNum}\n";
        echo "  Why: " . CMSImportService::activeRecipeReason($choice) . ".\n";
    }
    echo "\n";
}

// ── 2. Recipes that use it as an ingredient ──
// An item's costing recipe, and an item's active, published recipe that is
// not its costing recipe (the sync may use it instead: chooseActiveRecipe()).
// Each is marked when the sync does not read it, with the sync's own rows
// (otherLiveRecipesSql()) and rule.
$parents = $cms->fetchAll(
    "SELECT pi.Item AS parent_item_pk, pi.ItemCode AS parent_code, pi.Description AS parent_desc,
            pr.Recipe AS parent_recipe_pk, pr.RecipeNumber AS parent_recipe,
            c.Recipe AS costing_pk, c.RecipeNumber AS costing_number, c.Inactive AS costing_inactive,
            c.IsPublished AS costing_is_published, CONVERT(varchar(23), c.DatePublished, 121) AS costing_date_published
     FROM CMS.dbo.RecipeDetail rd
     JOIN CMS.dbo.Recipe pr ON rd.Recipe = pr.Recipe
     JOIN CMS.dbo.Item pi ON pi.CostingRecipe = pr.Recipe
     JOIN CMS.dbo.Recipe c ON c.Recipe = pi.CostingRecipe
     WHERE rd.Item = ? AND rd.Context = 'UI'
     UNION
     SELECT pi.Item, pi.ItemCode, pi.Description, pr.Recipe, pr.RecipeNumber,
            c.Recipe, c.RecipeNumber, c.Inactive, c.IsPublished, CONVERT(varchar(23), c.DatePublished, 121)
     FROM CMS.dbo.RecipeDetail rd
     JOIN CMS.dbo.Recipe pr ON rd.Recipe = pr.Recipe
     JOIN CMS.dbo.RecipeDetail pk ON pk.Recipe = pr.Recipe AND pk.Context = 'PK'
     JOIN CMS.dbo.Item pi ON pi.Item = pk.Item
     JOIN CMS.dbo.Recipe c ON c.Recipe = pi.CostingRecipe
     WHERE rd.Item = ? AND rd.Context = 'UI' AND pr.Recipe <> c.Recipe
       AND " . CMSImportService::liveRecipeSql('pr') . "
     ORDER BY parent_code, parent_recipe",
    [(int) $item['Item'], (int) $item['Item']]
);
$otherLiveByItem = [];
foreach ($cms->fetchAll(CMSImportService::otherLiveRecipesSql()) as $row) {
    $otherLiveByItem[(int) $row['cms_item_pk']][] = $row;
}

$readCount = 0;
$parentLines = [];
foreach ($parents as $p) {
    $use = CMSImportService::parentRecipeUse($p, $otherLiveByItem[(int) $p['parent_item_pk']] ?? []);
    $readCount += $use['read'] ? 1 : 0;
    $parentLines[] = "  - {$p['parent_code']} ({$p['parent_desc']}) recipe {$p['parent_recipe']}"
        . ($use['note'] !== null ? " ({$use['note']})" : '') . "\n";
}
echo "Used as an ingredient in " . count($parents) . " recipe(s)"
    . ($readCount !== count($parents) ? ", {$readCount} of them read by the sync" : '') . ":\n";
if ($readCount === 0) {
    echo "  (none" . ($parents !== [] ? ' read by the sync' : '') . " — the formula-ingredient import path never sees this item)\n";
}
echo implode('', $parentLines);
echo "\n";

// ── 3. Classification verdicts ──
echo "Import classification (formula recipe = a dot in the recipe number,\n";
echo "or an item code with no pack extension):\n";
if ($formulaRule) {
    echo "  → FINISHED GOOD: imported with a formula from recipe {$usedNum}"
        . ($usedNum !== $recipeNum ? " (not the costing recipe {$recipeNum}, see above)" : '') . ".\n";
    echo "    As an ingredient it is a finished good sub-component (its raw\n";
    echo "    materials are found through recipe {$usedNum}).\n\n";
} elseif ($hasRecipe) {
    $packBase = strip_pack_extension((string) $item['ItemCode']);
    echo "  → PACK SIZE (pack recipe {$recipeNum}): never a raw material itself.\n";
    echo "    As an ingredient it stands for finished good '{$packBase}' when that\n";
    echo "    is a finished good, else for the pack recipe's contents (its lines\n";
    echo "    that are not Packaging, when they total 100%):\n";
    $packTotal = 0.0;
    foreach ($cms->fetchAll(
        "SELECT ing.ItemCode, rd.QtyReqd, g.Description AS gl_group
         FROM CMS.dbo.RecipeDetail rd
         JOIN CMS.dbo.Item ing ON ing.Item = rd.Item
         LEFT JOIN CMS.dbo.GLGroup g ON g.GLGroup = ing.GLGroup
         WHERE rd.Recipe = ? AND rd.Context = 'UI'
         ORDER BY rd.Line",
        [(int) $item['CostingRecipe']]
    ) as $line) {
        $isPackaging = trim((string) ($line['gl_group'] ?? '')) === CMSImportService::PACKAGING_GL_GROUP;
        if (!$isPackaging) {
            $packTotal += (float) $line['QtyReqd'];
        }
        printf("      %-16s %8.4f%%  %s%s\n", $line['ItemCode'], (float) $line['QtyReqd'] * 100,
            $line['gl_group'] ?? '—', $isPackaging ? ' (packaging, left out)' : '');
    }
    printf("    contents total %.4f%%%s\n\n", $packTotal * 100,
        abs($packTotal - 1.0) <= CMSImportService::PACK_TOTAL_TOLERANCE ? '' : ' — NOT 100%: a recipe using it gets no formula');
} else {
    echo "  → RAW MATERIAL (no costing recipe).\n";
    echo "    The finished-good guard (base code match against\n";
    echo "    finished_goods) is the only protection.\n\n";
}

// ── 4. Local SDS system state ──
// SELECT *: also works before migration 064 (no sds_not_required column).
$rm = $db->fetch("SELECT * FROM raw_materials WHERE internal_code = ?", [$code]);
$baseCode = strip_pack_extension($code);
$fg = $db->fetch("SELECT id, product_code FROM finished_goods WHERE product_code IN (?, ?)", [$code, $baseCode]);
$lineCount = 0;
if ($rm) {
    $row = $db->fetch("SELECT COUNT(*) AS cnt FROM formula_lines WHERE raw_material_id = ?", [(int) $rm['id']]);
    $lineCount = (int) ($row['cnt'] ?? 0);
}
$hasNrCol = RawMaterial::hasSdsNotRequiredColumn($db);
$flagged  = $rm ? RawMaterial::isSdsNotRequired($rm) : false;
$currentFormulaProducts = $rm ? array_column(RawMaterial::getCurrentFormulaProducts((int) $rm['id']), 'product_code') : [];

// Base-level decisions (aliases, labels, sends, reports) follow the base's
// first raw material (lowest id); a finished good with a current formula
// is never ignored.
$baseIgnored = isset(RawMaterial::sdsNotRequiredBases($db)[RawMaterial::baseKey($code)]);
$rep = $db->fetch(
    "SELECT * FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id LIMIT 1",
    [$baseCode]
);

// Migration 063: a delete records the code; for a Resale item every pack
// size of the same product stays out of the GL-group import.
$exclusions = null;
try {
    $exclusions = $db->fetchAll(
        "SELECT item_code, reason, created_by, created_at FROM cms_rm_import_exclusions
          WHERE item_code = ? OR SUBSTRING_INDEX(item_code, '-', 1) = ?
          ORDER BY item_code",
        [$code, $baseCode]
    );
} catch (\Throwable $e) {
    $exclusions = null;   // table missing: migration 063 not applied
}
$exactExcluded = false;
$siblingExcluded = [];
foreach ($exclusions ?? [] as $ex) {
    if ((string) $ex['item_code'] === $code) {
        $exactExcluded = true;
    } else {
        $siblingExcluded[] = (string) $ex['item_code'];
    }
}
$isResale = ($item['gl_group'] ?? '') === 'Resale';

echo "Local SDS system:\n";
echo "  raw_materials row:  " . ($rm ? "id {$rm['id']} (created {$rm['created_at']}, referenced by {$lineCount} formula line(s))" : 'none') . "\n";
echo "  finished_goods:     " . ($fg ? "'{$fg['product_code']}' (id {$fg['id']})" : "no match for '{$code}' or '{$baseCode}'") . "\n";
if ($formulaRule) {
    // The sync compares the logged recipe number with the recipe it uses.
    $logRow = $db->fetch(
        "SELECT cms_recipe_number, imported_at, entity_id FROM cms_import_log
          WHERE entity_type = 'finished_good' AND cms_item_code = ? ORDER BY id DESC LIMIT 1",
        [(string) $item['ItemCode']]
    );
    $current = $logRow ? $db->fetch(
        "SELECT version, notes, created_at FROM formulas WHERE finished_good_id = ? AND is_current = 1 ORDER BY version DESC LIMIT 1",
        [(int) $logRow['entity_id']]
    ) : null;
    if ($logRow === null) {
        echo "  import log:         none: the next sync creates it from {$usedNum}\n";
    } else {
        $logged = $logRow['cms_recipe_number'] ?? null;
        echo "  import log:         recipe " . ($logged ?? 'NULL (its first formula failed)') . " (imported {$logRow['imported_at']})"
            . ($logged === $usedNum ? ", up to date\n" : "; the next sync makes a new formula from {$usedNum}\n");
        // formulas.created_at is stored in UTC: shown in the admin time zone
        // (PublishClock::display(), as on the formula history page), the zone
        // upsertImportLog() writes imported_at in when a formula is made.
        echo "  current formula:    " . ($current ? "v{$current['version']} (" . PublishClock::display((string) $current['created_at'], 'Y-m-d H:i:s') . "): " . ($current['notes'] ?? '') : 'none') . "\n";
    }
}
if (!$hasNrCol) {
    echo "  No SDS required:    (column missing: migration 064 not applied)\n";
} elseif ($rm) {
    echo "  No SDS required:    " . ($flagged ? 'YES (not a chemical: no resale/alias SDS or label, left off worklists and sends)' : 'no') . "\n";
    if ($flagged && $currentFormulaProducts !== []) {
        echo "                      still used in the current formula of: " . implode(', ', $currentFormulaProducts) . " (its data feeds those SDSs)\n";
    }
}
if ($hasNrCol && $rep) {
    $repNote = ($rm && (int) $rep['id'] === (int) $rm['id']) ? 'this row' : "{$rep['internal_code']} (id {$rep['id']})";
    echo "  base '{$baseCode}':" . str_repeat(' ', max(1, 12 - strlen($baseCode))) . "follows {$repNote}; aliases, labels and sends "
        . ($baseIgnored ? 'IGNORE it (No SDS required)' : 'treat it normally') . "\n";
}
// Migration 075: the "No SDS required items" list (packaging, services),
// keyed by the code before its first hyphen.
if (\SDS\Services\NoSdsItems::available($db)) {
    $listRow = $db->fetch("SELECT item_code, note FROM no_sds_items WHERE item_key = ?", [RawMaterial::baseKey($code)]);
    echo "  No SDS list:        " . ($listRow !== null
        ? "YES, entered as {$listRow['item_code']} (key " . RawMaterial::baseKey($code) . "): shipments, SDSs Not Sent and reports ignore it"
        : 'no') . "\n";
} else {
    echo "  No SDS list:        (table missing: migration 075 not applied)\n";
}
if ($exclusions === null) {
    echo "  import exclusion:   (table missing: migration 063 not applied)\n";
} else {
    echo "  import exclusion:   ";
    if ($exactExcluded) {
        $ex = array_values(array_filter($exclusions, static fn(array $e): bool => (string) $e['item_code'] === $code))[0];
        echo "yes, deleted " . $ex['created_at'] . ($ex['reason'] !== '' ? " ({$ex['reason']})" : '') . " — the GL-group sync will not recreate it\n";
    } elseif ($siblingExcluded !== [] && $isResale) {
        echo "yes, via deleted pack size(s) " . implode(', ', $siblingExcluded) . " — the GL-group sync will not recreate this Resale product\n";
    } elseif ($siblingExcluded !== []) {
        echo "no (pack size(s) " . implode(', ', $siblingExcluded) . " deleted; that only excludes Resale items)\n";
    } else {
        echo "no\n";
    }
}
echo "\n";

if ($rm && $fg) {
    echo "  → This RM matches finished good '{$fg['product_code']}'.\n";
    echo "    Clean it up with: php scripts/fix-fg-as-raw-materials.php\n";
    echo "    (dry run first; add --confirm to apply)\n";
} elseif ($rm) {
    echo "  → RM exists but no finished good match — cleanup script will\n";
    echo "    not remove it. Import the base finished good first. If it is\n";
    echo "    not a chemical (pail, lid, colour guide, tool), mark it\n";
    echo "    No SDS required (Raw Materials → Edit → SDS requirement);\n";
    echo "    delete it only if the code should not exist at all.\n";
} elseif ($exactExcluded || ($isResale && $siblingExcluded !== [])) {
    echo "  → Deleted by an admin, so the sync does not recreate it. To keep\n";
    echo "    it as a non-chemical instead, create it by hand with\n";
    echo "    No SDS required ticked; that lifts the exclusion.\n";
}
