#!/usr/bin/env php
<?php
/**
 * GHS (manufacturing) labels never show an alias (owner, 2026-12-17;
 * DB-free).
 *
 * Owner: "manufacturing labels (GHS labels) should not contain aliases. What
 * we refer to as manufacturing labels are the GHS compliant labels that are
 * applied when the item is manufactured." A shipping label with the alias
 * may come later; it is not this page.
 *   a. LabelController::aliasRefusal(): the message for a customer code
 *      and the link to our own code's label.
 *   b. GHS Labels lists finished goods and raw materials only (no alias
 *      entries); generate() resolves a code as our own finished good, then
 *      our own raw material, and refuses a code that is only an alias; no
 *      alias variant of the sheet and no alias description on a label; a
 *      raw material picked from the list prints as that raw material.
 *   c. Every way to a label: the only routes are GET /labels and POST
 *      /labels/generate; nothing else renders a label.
 *   d. The page, the Admin Settings help text and the docs say so.
 *
 * Run:
 *   php tests/Services/GhsLabelOwnCodeTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\LabelController;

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
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}

/** Body of a function in a source file, from its signature to the next top-level "    }" line. */
function fn_body(string $src, string $signature): string
{
    $at = strpos($src, $signature);
    if ($at === false) {
        return '';
    }
    $end = strpos($src, "\n    }\n", $at);
    return substr($src, $at, $end === false ? null : $end - $at);
}

/** True when $a comes before $b in $s (both present). */
function before(string $s, string $a, string $b): bool
{
    $i = strpos($s, $a);
    $j = strpos($s, $b);
    return $i !== false && $j !== false && $i < $j;
}

$src = static fn(string $rel): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $rel));

// ---------------------------------------------------------------------
echo "a. The message for a customer code\n";
$r = LabelController::aliasRefusal('UV49-9800', '2UG0188');
check($r['message'] === 'UV49-9800 is a customer code (alias) for 2UG0188. Manufacturing labels print our own code.'
    && $r['own_code'] === '2UG0188' && $r['link'] === '/labels?code=2UG0188',
    'names the alias and our own code; the page links "Print the 2UG0188 label." to /labels?code=2UG0188', $r);
$r2 = LabelController::aliasRefusal(' MS1277-20 ', 'KT25-024U-01HA');
check($r2['message'] === 'MS1277-20 is a customer code (alias) for KT25-024U-01HA. Manufacturing labels print our own code.'
    && $r2['link'] === '/labels?code=KT25-024U-01HA' && LabelController::aliasRefusal('X', 'A B&C')['link'] === '/labels?code=A%20B%26C',
    'a resale alias names the code its raw material\'s label prints; the code is URL-encoded in the link', $r2);

// ---------------------------------------------------------------------
echo "\nb. GHS Labels: our own codes only\n";
$lc  = $src('src/Controllers/LabelController.php');
$idx = fn_body($lc, 'public function index()');
$gen = fn_body($lc, 'public function generate()');
$res = fn_body($lc, 'private static function resolveLabelTarget(');
check(!str_contains($idx, 'FROM aliases') && !str_contains($lc, "'type'        => 'alias'") && !str_contains($idx, 'PackExtensions::strip(')
    && str_contains($idx, "'type'        => 'fg',") && str_contains($idx, '$rmEntries = self::rawMaterialEntries($rawMaterials);'),
    'the product list: finished goods and raw materials, no alias entries');
check(before($res, 'INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1', 'AliasResolver::resolveByRawMaterialCode($code)')
    && before($res, 'AliasResolver::resolveByRawMaterialCode($code)', 'AliasResolver::resolveByCustomerCode($code)')
    && str_contains($res, 'WHERE fg.product_code IN (?, ?)') && str_contains($res, '[$code, AliasResolver::stripPack($code), $code]')
    && str_contains($res, "return ['refused' => self::aliasRefusal(\$code, \$ownCode)];"),
    'a posted code: our own finished good (as given, then before the first hyphen), then our own raw material; only then an alias, which is refused');
check(str_contains($res, "? (string) \$alias['fg']['product_code']") && str_contains($res, "AliasResolver::rawMaterialPrintCode(\$alias['rm'], (string) \$alias['alias']['internal_code_base'])"),
    'the refusal names our own code: the finished good\'s code, or the code the raw material\'s label prints');
check(!str_contains($lc, 'createAliasVariant') && !str_contains($lc, "\$alias['alias']['description']") && !str_contains($lc, '$aliasDesc'),
    'no alias variant of the sheet and no alias description on a label');
check(str_contains($res, "(new SDSGenerator())->generate(\$fgId, 'en')") && str_contains($res, "'display_code' => (string) \$fg['product_code'],")
    && str_contains($res, '$generator->generateForResaleRawMaterial($rmId, \'en\');'),
    'a finished good prints its own sheet and its own code (E6391-50 as before); a raw material its resale sheet');
check(before($gen, "if (isset(\$resolved['refused'])) {", 'if ($resolved === null) {') && before($gen, "\$_SESSION['label_alias_refused'] = \$resolved['refused'];", "\$sdsData     = \$resolved['sds_builder']();")
    && str_contains($gen, "\$rawMaterialOnly = ((\$_POST['label_source'] ?? '') === 'rm');") && str_contains($gen, 'self::resolveLabelTarget($resaleCode, $rawMaterialOnly);'),
    'generate(): a refused code prints nothing and goes back to the page with the message; a raw material picked from the list stays that raw material');
check(str_contains($res, '$own = $rawMaterialOnly ? null : $db->fetch('), 'only the raw material when one was picked from the list (as before)');
check(str_contains($idx, "\$aliasRefusal = \$_SESSION['label_alias_refused'] ?? null;") && str_contains($idx, "unset(\$_SESSION['label_alias_refused']);")
    && str_contains($idx, "\$selectedCode = trim((string) (\$_GET['code'] ?? ''));") && str_contains($idx, "'selectedCode'   => \$selectedCode,")
    && str_contains($idx, "\$aliasRefusal = self::resolveLabelTarget(\$selectedCode)['refused'] ?? null;"),
    'the page shows the refusal once and selects the product of /labels?code=...; /labels?code= with a customer code shows the refusal');

// ---------------------------------------------------------------------
echo "\nc. Every way to a label\n";
$app = $src('src/Core/App.php');
preg_match_all("/router->(get|post)\\('([^']+)',\\s*'LabelController@(\\w+)'\\)/", $app, $m, PREG_SET_ORDER);
$routes = array_map(static fn(array $x): string => strtoupper($x[1]) . ' ' . $x[2] . ' ' . $x[3], $m);
// GET /labels/es-codes (2026-12-18) prints nothing: it lists the Mexico / South America box's
// Product code choices; the Spanish label is printed by POST /labels/generate too.
// GET /labels/private-label-items (2026-12-24) prints nothing either: the Private Label Item choices.
check($routes === ['GET /labels index', 'POST /labels/generate generate', 'GET /labels/es-codes esCodes', 'GET /labels/private-label-items privateLabelItems'], 'the only label routes: GET /labels and POST /labels/generate (no batch or API route), and the Mexico / South America box\'s and the private label item lists', $routes);
$renderers = [];
foreach (['src', 'scripts', 'cron', 'public'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $rel = str_replace('\\', '/', substr((string) $f, strlen($basePath) + 1));
        if (str_ends_with($rel, '.php') && $rel !== 'src/Services/LabelPDFService.php'
            && (str_contains($src($rel), 'new LabelPDFService') || str_contains($src($rel), 'new \SDS\Services\LabelPDFService') || str_contains($src($rel), '->generateFromTemplate('))) {
            $renderers[] = $rel;
        }
    }
}
check($renderers === ['src/Controllers/LabelController.php'], 'only LabelController renders a label', $renderers);

// ---------------------------------------------------------------------
echo "\nd. The page and the docs\n";
$view = $src('src/Views/labels/index.php');
check(!str_contains($view, '(alias)<') && !str_contains($view, "=== 'alias'") && !str_contains($view, 'aliases, and resale') && !str_contains($view, 'product code, alias, or resale')
    && str_contains($view, 'GHS labels are the manufacturing labels: they never show a customer code (alias).')
    && str_contains($view, 'Print the <?= e((string) $aliasRefusal[\'own_code\']) ?> label.</a>')
    && str_contains($view, 'name="label_source" id="resolved_label_source"') && str_contains($view, 'data-source="<?= e((string) $p[\'type\']) ?>"')
    && str_contains($view, 'syncProduct();   // a product selected by /labels?code=...'),
    'the page: no alias entries or wording, the refusal with its link, the list\'s raw materials marked');
$settings = $src('src/Views/admin/settings.php');
check(!str_contains($settings, 'On GHS Labels each alias code is listed once') && str_contains($settings, 'GHS labels never show an alias code.'),
    'Admin Settings, Pack extensions: labels never show an alias');
$ops  = preg_replace('/\s+/', ' ', $src('docs/operations.md'));
$list = $src('docs/post-update-checklist.md');
check(str_contains($ops, 'GHS labels never show an alias') && !str_contains($ops, 'GHS Labels lists one entry per alias group'),
    'docs/operations.md, Labels: no alias on GHS labels');
$w = substr($list, (int) strpos($list, '### 3.8w '), (int) strpos($list, '### 3.8x ') - (int) strpos($list, '### 3.8w '));
check(str_contains($w, 'no alias codes') && !str_contains($w, '"UV49-9800 — … (alias)"') && str_contains($w, 'is a customer code (alias) for 2UG0188'),
    'checklist 3.8w step 6: the list has no alias codes; a typed alias code is refused', $w === '' ? null : 'see 3.8w');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
