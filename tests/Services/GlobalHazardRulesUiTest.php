#!/usr/bin/env php
<?php
/**
 * Global hazard rules (owner, 2026-12-22; migration 078), part 3: the rules
 * page, its preview and the finished-good panel. DB-free.
 *
 * Owner: "Give me a way to set up global hazards - add this H code (and
 * associated P codes) if none of these H codes are listed. ... Make it easy
 * to use too." Checks:
 *   - wiring: the routes (literal paths before {id}, matched the way the
 *     router matches them), the permission page key and its label, the
 *     middleware map, the sidebar entry and the Regulatory Data heading,
 *     the audit log filter;
 *   - the controller: every write goes through guard() (permission, then
 *     CSRF, then migration 078; delete access for destroy), reads check read
 *     access, activation / deactivation / saving an active rule need the
 *     preview's fingerprint (except the invalid-rule banner's Deactivate),
 *     match-count uses the publishing matcher, the Excel export uses
 *     XlsxWriter;
 *   - the views: no Active field on the form, no activate / deactivate form
 *     on the list but the invalid-rule banner's, both on the preview with the
 *     fingerprint, confirms JSON-encoded, the JS cache-busted, no undefined
 *     layout classes, plain-English labels, the D4 "Upgrades" bucket;
 *   - pure parts: the form's classification data (12 classifications, what
 *     each adds, built-in codes, milder codes it replaces, suggestions), the
 *     H code finder list, the store's canonical columns, revision rule,
 *     fingerprint and reorder, the preview buckets (gets it / new / upgrade
 *     / already has / exempt by row / outside / Replace / not published /
 *     could not be checked / change at the next bulk publish / waiting /
 *     held / not republished yet / text overrides) in every mode, the Excel
 *     rows, the list counts and the finished-good panel;
 *   - migration 078 is additive; update.sh Step 8d; docs/operations.md and
 *     the post-update checklist 3.8ad (with the label checks).
 *
 * Run:
 *   php tests/Services/GlobalHazardRulesUiTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\GlobalHazardRuleController as C;
use SDS\Services\GlobalHazardRulePreview as P;
use SDS\Services\GlobalHazardRules as R;
use SDS\Services\GlobalHazardRuleStore as Store;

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
        echo '       actual: ' . substr(var_export($actual, true), 0, 2500) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

/** Both present and $first before $then. */
function before(string $hay, string $first, string $then): bool
{
    return str_contains($hay, $first) && str_contains($hay, $then) && strpos($hay, $first) < strpos($hay, $then);
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

// ---------------------------------------------------------------------------
echo "Routes, permission, menu\n";
$app = $src('src/Core/App.php');
preg_match_all("/\\\$router->(get|post)\\('([^']+)',\\s*'([^']+)'\\);/", $app, $m, PREG_SET_ORDER);
$routes = ['GET' => [], 'POST' => []];
foreach ($m as $r) {
    $regex = '#^' . preg_replace('/\{([a-zA-Z_]+)\}/', '(?P<$1>[^/]+)', $r[2]) . '$#';
    $routes[strtoupper($r[1])][] = [$r[2], $regex, $r[3]];
}
$dispatch = static function (string $method, string $uri) use ($routes): ?string {
    foreach ($routes[$method] as [$pattern, $regex, $handler]) {
        if (preg_match($regex, $uri) === 1) {
            return $handler;
        }
    }
    return null;
};
$expect = [
    ['GET', '/global-hazard-rules', 'index'],
    ['GET', '/global-hazard-rules/create', 'create'],
    ['GET', '/global-hazard-rules/match-count', 'matchCount'],
    ['POST', '/global-hazard-rules/preview', 'previewDraft'],
    ['POST', '/global-hazard-rules', 'store'],
    ['GET', '/global-hazard-rules/7/edit', 'edit'],
    ['GET', '/global-hazard-rules/7/preview/export', 'exportPreview'],
    ['GET', '/global-hazard-rules/7/preview', 'preview'],
    ['POST', '/global-hazard-rules/7/preview', 'previewDraft'],
    ['POST', '/global-hazard-rules/7/activate', 'activate'],
    ['POST', '/global-hazard-rules/7/deactivate', 'deactivate'],
    ['POST', '/global-hazard-rules/7/move', 'move'],
    ['POST', '/global-hazard-rules/7/delete', 'destroy'],
    ['POST', '/global-hazard-rules/7', 'update'],
];
foreach ($expect as [$method, $uri, $action]) {
    $h = $dispatch($method, $uri);
    check($h === 'GlobalHazardRuleController@' . $action, "{$method} {$uri} -> {$action} (literal paths before {id})", $h);
    check(method_exists(C::class, $action), "GlobalHazardRuleController::{$action}() exists");
}
check(before($app, "'/determinations/{id}',", "'/global-hazard-rules',") && before($app, "'/global-hazard-rules/{id}',", "'/exempt-vocs',"), 'the routes sit after the CAS Determinations block');

$authMap = (new ReflectionClass(\SDS\Middleware\AuthMiddleware::class))->getConstant('URI_TO_PAGE_KEY');
check(($authMap['/global-hazard-rules'] ?? null) === 'global_hazard_rules', "AuthMiddleware: '/global-hazard-rules' needs read access to 'global_hazard_rules'");
$keys = array_keys(\SDS\Services\PermissionService::PAGE_KEYS);
check(isset(\SDS\Services\PermissionService::PAGE_KEYS['global_hazard_rules'])
    && str_contains(\SDS\Services\PermissionService::PAGE_KEYS['global_hazard_rules'], 'Global Hazard Rules')
    && array_search('global_hazard_rules', $keys, true) === array_search('hazard_override', $keys, true) + 1,
    "PermissionService::PAGE_KEYS: 'global_hazard_rules' (Global Hazard Rules (competent person)) right after hazard_override");
check(C::PAGE_KEY === 'global_hazard_rules' && C::PAGE === '/global-hazard-rules', 'controller page key and path');

$main = $src('src/Views/layouts/main.php');
check(str_contains($main, "<?php if (can_read('cas_determinations') || can_read('global_hazard_rules') ||"), 'menu: the Regulatory Data heading shows for read access to Global Hazard Rules');
check(before($main, '</span> CAS Determinations</a></li>', '</span> Global Hazard Rules</a></li>')
    && before($main, '</span> Global Hazard Rules</a></li>', '</span> Exempt VOC Library</a></li>')
    && str_contains($main, "<?php if (can_read('global_hazard_rules')): // 2026-12-22, migration 078 ?>")
    && str_contains($main, "href=\"/global-hazard-rules\" class=\"<?= str_starts_with(\$_SERVER['REQUEST_URI'] ?? '', '/global-hazard-rules') ? 'active' : '' ?>\""),
    'menu: Global Hazard Rules after CAS Determinations, for read access, active on its pages');
check(str_contains($src('src/Views/admin/audit-log.php'), "'global_hazard_rule'"), 'Audit Log: entity filter offers global_hazard_rule');

// ---------------------------------------------------------------------------
echo "\nController\n";
$ctl = $src('src/Controllers/GlobalHazardRuleController.php');
$guard = fn_body($ctl, 'private function guard(');
check($guard !== '' && before($guard, "can_delete(self::PAGE_KEY)", 'CSRF::validateRequest()') && before($guard, "can_edit(self::PAGE_KEY)", 'CSRF::validateRequest()')
    && before($guard, 'CSRF::validateRequest()', 'Store::available($db)'), 'guard(): permission, then CSRF, then migration 078');
check(str_contains($guard, "\$perm === 'delete' ? can_delete(self::PAGE_KEY) : can_edit(self::PAGE_KEY)"), "guard('delete') checks delete access, every other write edit access");
foreach (['store()' => '$this->guard()', 'update(string $id)' => '$this->guard()', 'previewDraft(?string $id = null)' => '$this->guard()',
          'activate(string $id)' => '$this->guard()', 'deactivate(string $id)' => '$this->guard()', 'move(string $id)' => '$this->guard()',
          'destroy(string $id)' => "\$this->guard('delete')"] as $sig => $call) {
    $body = fn_body($ctl, 'public function ' . $sig);
    check($body !== '' && preg_match('/\{\s*\$db\s+=\s*' . preg_quote($call, '/') . ';/', $body) === 1, "{$sig}: its first statement is {$call}");
}
foreach (['index()', 'preview(string $id)', 'exportPreview(string $id)'] as $sig) {
    $body = fn_body($ctl, 'public function ' . $sig);
    check(str_contains($body, '$this->requireRead();') && str_contains($body, 'session_release();'), "{$sig}: read access; the session lock is released before the counts");
}
foreach (['create()', 'edit(string $id)'] as $sig) {
    check(str_contains(fn_body($ctl, 'public function ' . $sig), '$this->requireEditForm();'), "{$sig}: the form needs full access and migration 078");
}
$mc = fn_body($ctl, 'public function matchCount()');
check(str_contains($mc, "can_read(self::PAGE_KEY)") && str_contains($mc, 'R::rowMatches($row, $subject)') && str_contains($mc, 'sds_pack_code($code)')
    && str_contains($mc, 'Preview::finishedGoods($db)') && str_contains($mc, "header('Content-Type: application/json')"),
    'match-count: read access, JSON, the publishing matcher (GlobalHazardRules::rowMatches on the listed and pack-less code) over the planner\'s candidates');
$act = fn_body($ctl, 'public function activate(string $id)');
$deact = fn_body($ctl, 'public function deactivate(string $id)');
$upd = fn_body($ctl, 'public function update(string $id)');
check(str_contains($act, 'hash_equals(Store::fingerprint($rule), $fp)') && before($act, 'hash_equals(', 'Store::setActive($db, $rid, true'),
    'activate: only with the fingerprint of the rule its preview showed');
check(str_contains($deact, "\$rule['problem'] === null && !hash_equals(Store::fingerprint(\$rule), \$fp)") && before($deact, 'hash_equals(', 'Store::setActive($db, $rid, false'),
    'deactivate: with the preview\'s fingerprint, or without it for a rule that cannot run (the list banner)');
check(str_contains($upd, "if (!empty(\$rule['is_active']) && \$fp === '')") && str_contains($upd, '!hash_equals(Store::fingerprint($rule), $fp)'),
    'update: an active rule only from its preview (fingerprint); a changed rule is refused');
$exp = fn_body($ctl, 'public function exportPreview(string $id)');
check(str_contains($exp, "\\SDS\\Services\\XlsxWriter::write(\$tmp, 'Preview', Preview::exportHeaders(\$mode), Preview::exportRows(\$preview), Preview::exportWidths(\$mode))")
    && str_contains($exp, '@unlink($tmp)') && str_contains($exp, 'session_write_close()') && str_contains($exp, 'Preview::exportFileName('),
    'Excel export: XlsxWriter::write (the project\'s own writer), every row, the mode\'s columns, temporary file removed');
// Review finding: the session is released before the slow build(); its error messages reopen it, so they are shown.
check(before($exp, 'session_release();', 'Preview::build(') && substr_count($exp, "self::flashAfterRelease('error', ") === 2 && !str_contains($exp, "\$_SESSION['_flash']")
    && str_contains(fn_body($ctl, 'private static function flashAfterRelease('), '@session_start();'),
    'Excel export: its error messages (stopped, 078, the spreadsheet) reopen the released session, so the preview shows them');
check(P::exportFileName(3, '2026-12-22') === 'global-hazard-rule-3-preview-2026-12-22.xlsx', 'export file name');
check(str_contains(fn_body($ctl, 'public function destroy(string $id)'), "if (!empty(\$rule['is_active']))"), 'destroy: drafts only');

// ---------------------------------------------------------------------------
echo "\nViews and JS\n";
$form = $src('src/Views/global-hazard-rules/form.php');
$list = $src('src/Views/global-hazard-rules/index.php');
$prev = $src('src/Views/global-hazard-rules/preview.php');
$js   = $src('public/js/global-hazard-rules.js');
check(!str_contains($form, 'name="is_active"') && str_contains($form, 'Drafts are never applied. Preview a draft to activate it.'), 'form: no Active field; drafts explained');
check(str_contains($form, '<button type="submit" class="btn btn-primary">Preview changes</button>') && str_contains($form, "\$action   = \$isEdit ? (\$isActive ? \$previewAction : \$base . '/' . \$rid) : \$base;"),
    'form: an active rule posts to its preview ("Preview changes"), never straight to save');
check(str_contains($form, 'formaction="<?= e($previewAction) ?>"') && str_contains($form, 'name="after" value="preview"') && str_contains($form, 'name="after" value="list"'),
    'form (draft / new): Save and preview, Save draft, Preview without saving');
check(str_contains($form, '<script src="/js/global-hazard-rules.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . \'/public/js/global-hazard-rules.js\') ?>"></script>'), 'form: the JS is cache-busted');
check(str_contains($form, '<template id="ghr-row-tpl">') && str_contains($form, '<template id="ghr-cond-tpl">') && str_contains($form, 'name="only_apply_json" id="only_apply_json"')
    && str_contains($form, 'name="exemptions_json" id="exemptions_json"') && str_contains($form, 'list="ghr-hcodes"'), 'form: row / condition templates, hidden JSON fields, the H code finder');
check(preg_match_all('#action="/global-hazard-rules/<\?= \(int\) \$pr\[\'id\'\] \?>/deactivate"#', $list) === 1 && !str_contains($list, '/activate"')
    && substr_count($list, '/deactivate"') === 1 && before($list, 'foreach ($problems as $pr)', '/deactivate"'),
    'list: no activate / deactivate form except the invalid-rule banner\'s Deactivate');
check(str_contains($list, "'Preview and deactivate' : 'Preview and activate'") && str_contains($list, 'Global hazard rules need migration 078: run <code>update.sh</code>.')
    && str_contains($list, 'How to start') && str_contains($list, 'not yet published (decided at first publish)'), 'list: links to the preview, migration warning, empty state, counts');
check(str_contains($prev, "/activate\" style=\"display:inline\"") && str_contains($prev, "/deactivate\" style=\"display:inline\"")
    && substr_count($prev, 'name="fingerprint"') === 3, 'preview: Activate, Deactivate and Save these changes, each with the fingerprint');
foreach (['index.php' => $list, 'preview.php' => $prev] as $name => $v) {
    check(str_contains($v, '$confirm = static fn(string $text): string => e((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));')
        && preg_match('/[^$]confirm\(\'/', $v) === 0 && str_contains($v, 'confirm(<?= $confirm('), "{$name}: confirms are JSON-encoded");
}
foreach (['form.php' => $form, 'index.php' => $list, 'preview.php' => $prev] as $name => $v) {
    check(!str_contains($v, 'd-flex') && !str_contains($v, 'justify-between'), "{$name}: no .d-flex / .justify-between (not defined in app.css)");
    check(str_contains($v, "dirname(__DIR__) . '/layouts/main.php'") && str_contains($v, "dirname(__DIR__) . '/layouts/footer.php'"), "{$name}: in the app layout");
}
check(str_contains($prev, '<small class="text-muted">Upgrades: <?= e((string) $label) ?>: <?= (int) $cnt ?></small>') && str_contains($prev, 'Download as Excel (every row)')
    && str_contains($prev, 'id="ghr-refilter"') && str_contains($prev, '$limit = GhrPreview::ROW_LIMIT;'),
    'preview: "Upgrades: removes ..., adds ..." counts, Excel download, filters that re-post unsaved edits, 500-row page');
// Review finding: an active rule that cannot run is fixed in place (Edit, Preview changes, Save these
// changes), not only deactivated: its corrected edits are previewed with the other active rules.
$pvSrc = $src('src/Services/GlobalHazardRulePreview.php');
$bld   = fn_body($pvSrc, 'public static function build(');
$fixFn = fn_body($pvSrc, 'private static function rulesWhileFixing(');
check(before($bld, "if (isset(\$ctx['halted'])) {", 'self::rulesWhileFixing($db, $draft, $mode)') && str_contains($bld, "\$preview['fixing']    = \$fixing;")
    && str_contains($bld, "return ['available' => true, 'halted' => (string) \$ctx['halted']];"),
    'preview: halted, unless the edits correct the one active rule that cannot run (then the other active rules and the edits)');
check(str_contains($fixFn, '$mode !== self::MODE_SAVE') && str_contains($fixFn, 'GlobalHazardRules::ruleProblem($draft) !== null') && str_contains($fixFn, "\$saved['problem'] === null")
    && str_contains($fixFn, 'GlobalHazardRuleStore::activeRulesExcept($db, $id)'), 'fixing: only unsaved edits of that saved, active rule that themselves can run');
check(str_contains($prev, "<?php if (!empty(\$p['fixing'])): ?>") && str_contains($prev, 'Saving them starts generation again.')
    && str_contains($list, '<a href="/global-hazard-rules/<?= (int) $pr[\'id\'] ?>/edit" class="btn btn-sm btn-outline">Fix it</a>'),
    'the preview says the edits fix a rule that cannot run; the list banner links to its form ("Fix it")');
check(str_contains($js, "'/global-hazard-rules/match-count'") === false && str_contains($form, "matchUrl: '/global-hazard-rules/match-count'")
    && str_contains($js, "fetchCount('row', JSON.stringify(row)") && str_contains($js, "fetchCount('rows', JSON.stringify(filled)"), 'JS: per-row and per-set counts from match-count');
check(str_contains($js, "form.addEventListener('submit'") && str_contains($js, 'hidden.value = JSON.stringify(rows);') && str_contains($js, "'+ and'") === false
    && str_contains($js, ".ghr-add-cond") && str_contains($js, ".ghr-remove-row") && str_contains($js, ".ghr-add-row"), 'JS: the builder serialises on change and on submit (and / or / remove)');
check(str_contains($js, 'These codes were chosen for ') && str_contains($js, 'built_in') && str_contains($js, 'upgrades') && str_contains($js, 'suggest'),
    'JS: built-in chips, the upgrade note, suggestions, the "chosen for" note on a classification change');
foreach (['contains', 'starts with', 'ends with', 'equals'] as $op) {
    check(in_array($op, R::OPS, true), "operator offered: {$op}");
}

// ---------------------------------------------------------------------------
echo "\nForm data\n";
// The pictogram paths need the project root (as the app sets it); uploads are read from an empty folder.
$bp = (new ReflectionClass(\SDS\Core\App::class))->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
\SDS\Services\PictogramHelper::useUploadDir(sys_get_temp_dir() . '/ghr-ui-test-no-uploads');
$data = C::classificationData();
check(count($data) === 12 && array_diff(R::ALLOWED_CLASSIFICATIONS, array_keys($data)) === [], 'the form offers exactly the 12 allowed classifications', array_keys($data));
$labels = array_column($data, 'label');
$sorted = $labels;
sort($sorted, SORT_STRING);
check($labels === $sorted && str_starts_with($labels[0], 'H315 — Skin Irritation - Category 2 — '), 'sorted by H code ("H320 — Eye Irritation - Category 2B — Causes eye irritation")', $labels);
$e2b = $data['Eye Irritation - Category 2B'];
check($e2b['label'] === 'H320 — Eye Irritation - Category 2B — Causes eye irritation' && $e2b['signal_word'] === 'Warning' && $e2b['pictograms'] === []
    && array_column($e2b['h'], 'code') === ['H320'] && array_column($e2b['p'], 'code') === ['P264', 'P305+P351+P338', 'P337+P313']
    && $e2b['built_in'] === ['H314', 'H318', 'H319', 'H320'] && $e2b['upgrades'] === [] && $e2b['suggest'] === [] && $e2b['outputs'] !== '',
    'Eye Irritation 2B: Warning, no pictogram, H320, 3 P statements, built in H314 H318 H319 H320, replaces nothing', $e2b);
$e2a = $data['Eye Irritation - Category 2A'];
check($e2a['upgrades'] === ['H320'] && array_column($e2a['suggest'], 'code') === ['H320'] && str_contains($e2a['suggest'][0]['why'], 'replaces H320 with H319'),
    'Eye Irritation 2A: replaces H320; suggests listing H320 to keep such products as they are', $e2a['suggest']);
$e1 = $data['Serious Eye Damage - Category 1'];
check($e1['signal_word'] === 'Danger' && array_column($e1['pictograms'], 'code') === ['GHS05'] && $e1['pictograms'][0]['path'] === '/assets/pictograms/png/GHS05.png' && $e1['upgrades'] === ['H319', 'H320'] && $e1['built_in'] === ['H314', 'H318'],
    'Serious Eye Damage 1: Danger, GHS05, replaces H319 and H320', $e1);
check(array_column($data['STOT Single Exposure - Category 3 (RI)']['suggest'], 'code') === ['H336'] && $data['STOT Single Exposure - Category 3 (RI)']['built_in'] === ['H335']
    && $data['Skin Irritation - Category 2']['upgrades'] === ['H316'], 'STOT SE 3 (RI): built in H335 only, H336 only suggested; Skin Irritation 2 replaces H316');
foreach ($data as $k => $d) {
    if ($d['h'] === [] || $d['p'] === [] || $d['outputs'] === '' || $d['built_in'] === []) {
        check(false, "{$k}: H, P, built-in codes and outputs", $d);
    }
}
$hc = C::hCodeOptions();
check(count($hc) > 50 && isset($hc['H320'], $hc['H350']) && array_filter(array_keys($hc), static fn ($c) => preg_match(R::CODE_PATTERN, strtoupper((string) $c)) !== 1) === [],
    'H code finder: single H codes only (no combined statements such as H300+H310); sub-codes can still be typed');

// ---------------------------------------------------------------------------
echo "\nStore (pure parts)\n";
$v = R::validateRule(['name' => ' Eye irritation default ', 'classification_key' => 'Eye Irritation - Category 2B', 'unless_codes' => 'h335, H320',
    'only_apply_json' => '[[{"value":"ink","op":"contains","field":"description"}]]', 'exemptions_json' => '[]', 'sort_order' => '', 'notes' => ''], [], 30);
$cols = Store::columns($v['rule']);
check($cols === ['name' => 'Eye irritation default', 'classification_key' => 'Eye Irritation - Category 2B', 'unless_codes' => '["H335"]',
    'only_apply_json' => '[[{"field":"description","op":"contains","value":"ink"}]]', 'exemptions_json' => '[]', 'sort_order' => 30, 'notes' => null],
    'columns(): the stored canonical form (built-in H320 dropped, keys in field / op / value order, blank notes NULL)', $cols);
check(Store::columns(R::ruleFromRow($cols + ['id' => 1, 'is_active' => 0])) === $cols, 'columns() of a stored row read back is identical (an unchanged save writes nothing)');
check(!Store::revisionChanges($cols, ['name' => 'Renamed', 'notes' => 'why'] + $cols) && Store::revisionChanges($cols, ['sort_order' => 40] + $cols)
    && Store::revisionChanges($cols, ['classification_key' => 'Eye Irritation - Category 2A'] + $cols) && Store::revisionChanges($cols + ['is_active' => 0], ['is_active' => 1] + $cols),
    'revision: not for the name or notes; for the classification, order, conditions, active');
$ruleA = $v['rule'] + ['id' => 3, 'is_active' => false, 'revision' => 2];
check(Store::fingerprint($ruleA) === Store::fingerprint($ruleA) && strlen(Store::fingerprint($ruleA)) === 16
    && Store::fingerprint($ruleA) !== Store::fingerprint(['revision' => 3] + $ruleA) && Store::fingerprint($ruleA) !== Store::fingerprint(['is_active' => true] + $ruleA)
    && Store::fingerprint($ruleA) !== Store::fingerprint(['name' => 'x'] + $ruleA), 'fingerprint: stable; changes with the revision, the active flag and the name');
check(Store::movedOrder([4, 7, 9], 7, 'up') === [7, 4, 9] && Store::movedOrder([4, 7, 9], 7, 'down') === [4, 9, 7]
    && Store::movedOrder([4, 7, 9], 4, 'up') === [4, 7, 9] && Store::movedOrder([4, 7, 9], 9, 'down') === [4, 7, 9] && Store::movedOrder([4, 7, 9], 5, 'up') === [4, 7, 9],
    'movedOrder: up / down swap with the neighbour; first / last / unknown stay');
$storeSrc = $src('src/Services/GlobalHazardRuleStore.php');
foreach (['create' => "'create'", 'update' => "'update'", 'setActive' => "\$active ? 'activate' : 'deactivate'", 'move' => "'reorder'", 'delete' => "'delete'"] as $fn => $action) {
    $b = fn_body($storeSrc, 'public static function ' . $fn . '(');
    check(str_contains($b, 'AuditService::log(self::AUDIT_ENTITY, (string) $id, ' . $action) && str_contains($b, 'self::inTransaction($db,'),
        "Store::{$fn}(): in a transaction, audited ({$action})");
}
check(Store::AUDIT_ENTITY === 'global_hazard_rule', "audit entity 'global_hazard_rule'");
check(str_contains(fn_body($storeSrc, 'public static function setActive('), 'GlobalHazardRules::ruleProblem($rule)') && str_contains(fn_body($storeSrc, 'public static function delete('), "!empty(\$row['is_active'])"),
    'setActive refuses a rule that cannot run; delete refuses an active rule');

// ---------------------------------------------------------------------------
echo "\nPreview (pure)\n";
$rows = static fn (array $list): string => R::canonicalRowsJson($list);
$rule = static function (int $id, string $key, array $only, array $exempt, int $sort, array $unless = [], string $name = 'Eye irritation default'): array {
    return R::ruleFromRow(['id' => $id, 'name' => $name, 'classification_key' => $key, 'unless_codes' => json_encode($unless),
        'only_apply_json' => R::canonicalRowsJson($only), 'exemptions_json' => R::canonicalRowsJson($exempt), 'is_active' => 1, 'sort_order' => $sort, 'revision' => 1]);
};
$ink   = [[['field' => 'description', 'op' => 'contains', 'value' => 'ink']]];
$uv    = [[['field' => 'code', 'op' => 'ends_with', 'value' => 'uv']]];
$fgs = [
    ['id' => 1, 'product_code' => 'E1', 'description' => 'BLACK INK', 'printed_code' => 'E1'],
    ['id' => 2, 'product_code' => 'E2UV', 'description' => 'UV INK', 'printed_code' => 'E2UV'],
    ['id' => 3, 'product_code' => 'V3', 'description' => 'VARNISH', 'printed_code' => 'V3'],
    ['id' => 4, 'product_code' => 'E4', 'description' => 'BLUE INK', 'printed_code' => 'E4'],
    ['id' => 5, 'product_code' => 'E5', 'description' => 'RED INK', 'printed_code' => 'E5', 'hazard_override_mode' => 'replace', 'hazard_override_json' => '{"h_statements":["H315"]}'],
    ['id' => 6, 'product_code' => 'E6', 'description' => 'NEW INK', 'printed_code' => 'E6'],
    ['id' => 7, 'product_code' => 'E7', 'description' => 'OLD INK', 'printed_code' => 'E7'],
    ['id' => 8, 'product_code' => 'E8', 'description' => 'GREEN INK', 'printed_code' => 'E8'],
];
$st = static fn (int $v, ?array $pre, string $sig = '', bool $mixed = false): array => ['version' => $v, 'pre_codes' => $pre, 'signature' => $sig, 'mixed' => $mixed, 'source' => 'publish'];
$versions = [1 => 1, 2 => 1, 3 => 1, 4 => 1, 5 => 1, 7 => 2, 8 => 1];
$state = [1 => $st(1, []), 2 => $st(1, []), 3 => $st(1, []), 4 => $st(1, ['H319']), 5 => $st(1, ['H315']), 7 => $st(1, []), 8 => $st(1, ['H320'])];
$draft = $rule(0, 'Eye Irritation - Category 2B', $ink, $uv, 10) + [];
$draft['id'] = 0;
$p = P::compute($fgs, $versions, $state, [], $draft, P::MODE_SAVE, [1 => [[8, 'eye_protection'], [4, 'symptoms']]]);
$by = [];
foreach ($p['rows'] as $r) {
    $by[$r['code']] = $r;
}
$c = $p['counts'];
check($by['E1']['result'] === R::RESULT_APPLIED && in_array('gets', $by['E1']['buckets'], true) && in_array('new', $by['E1']['buckets'], true)
    && $by['E1']['change'] === 'adds Eye Irritation - Category 2B (H320)' && $by['E1']['caused'] === true && $by['E1']['reason'] === 'Applied',
    'E1 (ink): gets it, new on the SDS, "adds Eye Irritation - Category 2B (H320)" at the next bulk publish', $by['E1']);
check($by['E2UV']['result'] === R::RESULT_EXEMPT && $by['E2UV']['reason'] === 'Exempt: row 1 (code ends with "uv")' && $p['by']['exempt'] === [1 => 1],
    'E2UV: exempt, row 1, with the row in plain English', $by['E2UV']);
check($by['V3']['result'] === R::RESULT_OUTSIDE && $by['V3']['outcome'] === "Outside 'Only apply to'" && $by['V3']['change'] === '', 'V3 (varnish): outside "Only apply to"');
check($by['E4']['result'] === R::RESULT_HAS_CODE && $by['E4']['outcome'] === 'Already has H319'
    && $by['E4']['reason'] === 'Already has H319 (built in: already classified for this kind of hazard)'
    && ($p['by']['has']['H319 (built in)'] ?? 0) === 1 && ($p['by']['has']["H320 (the rule's own code)"] ?? 0) === 1, 'E4 (H319): already has, built in (H319 > H320); by code', [$by['E4'], $p['by']['has']]);
check($by['E5']['result'] === R::RESULT_REPLACE && in_array('replace', $by['E5']['buckets'], true), 'E5: Replace override skipped');
check(in_array('pending', $by['E6']['buckets'], true) && $by['E6']['reason'] === 'Decided when first published' && $by['E6']['change'] === '', 'E6 (never published): decided when first published');
check(in_array('unknown', $by['E7']['buckets'], true) && $by['E7']['change'] === '' && str_contains($by['E7']['reason'], 'could not be read yet'),
    'E7 (state for an older version): could not be checked, never a change', $by['E7']);
check($by['E8']['result'] === R::RESULT_HAS_CODE && $by['E8']['outcome'] === 'Already has H320', 'E8 (H320) under a 2B rule: already has its own code');
check(in_array('overrides', $by['E1']['buckets'], true) && $by['E1']['overrides'] === ['Section 8 eye protection', 'Section 4 symptoms']
    && $by['E1']['note'] === 'Check text overrides: Section 8 eye protection, Section 4 symptoms are text overrides and keep their typed text.',
    'E1: its text overrides on driven fields are flagged ("Check text overrides")', $by['E1']['note']);
check($c['total'] === 8 && $c['gets'] === 1 && $c['new'] === 1 && $c['already'] === 0 && $c['exempt'] === 1 && $c['outside'] === 1 && $c['has'] === 2
    && $c['replace'] === 1 && $c['pending'] === 1 && $c['unknown'] === 1 && $c['change'] === 1 && $c['caused'] === 1 && $c['overrides'] === 1 && $c['upgrade'] === 0,
    'counts add up', $c);
check($p['by']['change'] === ['adds Eye Irritation - Category 2B (H320)' => 1], 'change counts by change text');

// D4 upgrade bucket.
$draft2 = $rule(0, 'Eye Irritation - Category 2A', $ink, $uv, 10);
$draft2['id'] = 0;
$p2 = P::compute($fgs, $versions, $state, [], $draft2, P::MODE_SAVE);
$e8 = array_values(array_filter($p2['rows'], static fn ($r) => $r['code'] === 'E8'))[0];
check($e8['result'] === R::RESULT_APPLIED && in_array('upgrade', $e8['buckets'], true) && $e8['outcome'] === 'Upgrade: removes H320, adds H319'
    && $e8['reason'] === 'Applied: replaced H320 with H319' && $e8['change'] === 'adds Eye Irritation - Category 2A (H319); removes H320'
    && $p2['by']['upgrades'] === ['removes H320, adds H319' => 1] && $p2['counts']['upgrade'] === 1,
    'D4: a 2A rule on an H320 product is an upgrade ("Upgrades: removes H320, adds H319"; the change removes H320)', [$e8, $p2['by']['upgrades']]);
$e4b = array_values(array_filter($p2['rows'], static fn ($r) => $r['code'] === 'E4'))[0];
check($e4b['result'] === R::RESULT_HAS_CODE && $e4b['outcome'] === 'Already has H319', 'a 2A rule on an H319 product: already has its own code');

// Statuses and the cap.
$failures24 = ['E1' => ['en' => ['failed_at' => '2026-12-22 10:00:00', 'message' => 'Section 14 not determined']]];
$ps = P::withStatuses($p2, [8 => true], $failures24, 1);
$sBy = [];
foreach ($ps['rows'] as $r) {
    $sBy[$r['code']] = $r;
}
check($sBy['E8']['status'] === 'waiting' && in_array('waiting', $sBy['E8']['buckets'], true) && str_starts_with($sBy['E8']['note'], P::WAITING_NOTE)
    && $sBy['E1']['status'] === 'held' && str_contains($sBy['E1']['note'], 'Section 14 not determined') && in_array('held', $sBy['E1']['buckets'], true),
    'changing products: waiting (blocked by the planner), held (failed in the last 24 hours) with the reason', [$sBy['E8'], $sBy['E1']]);
$ps2 = P::withStatuses($p2, [], [], 1);
check($ps2['counts']['next'] === 2 && $ps2['counts']['runs'] === 2 && $ps2['cap'] === 1 && P::withStatuses($p2, [], [], 0)['counts']['runs'] === 1,
    'next runs: 2 products at 1 per run = 2 runs; no limit = 1 run', $ps2['counts']);
check(count(P::rowsFor($ps, 'upgrade')) === 1 && count(P::rowsFor($ps, 'all')) === 8 && count(P::rowsFor($ps, 'bogus')) === 8 && P::defaultFilter($ps) === 'gets',
    'filters: one bucket, every row, unknown filter = every row; opens on "Gets it"');
$x = P::exportRows($ps);
// 2026-12-22: an "Aliases" column after the description (GlobalHazardRulePreviewAliasesTest).
check(count($x) === 8 && count(P::EXPORT_HEADERS) === 7 && count($x[0]) === 7 && $x[array_search('E8', array_column($x, 0), true)][3] === 'Upgrade: removes H320, adds H319'
    && $x[0][2] === '',
    'Excel rows: every product, 7 columns (code, description, aliases, outcome, reason, change, note)');

// Deactivate mode: the saved active rule as it is now, and what deactivating it changes.
$saved = $rule(5, 'Eye Irritation - Category 2B', $ink, $uv, 10);
$stateD = [1 => $st(1, [], 'add=Eye Irritation - Category 2B'), 4 => $st(1, ['H319']), 3 => $st(1, [])];
$pd = P::compute($fgs, $versions, $stateD, [$saved], $saved, P::MODE_DEACTIVATE);
$d1 = array_values(array_filter($pd['rows'], static fn ($r) => $r['code'] === 'E1'))[0];
check(in_array('gets', $d1['buckets'], true) && !in_array('new', $d1['buckets'], true) && $pd['counts']['already'] === 1
    && $d1['change'] === 'removes Eye Irritation - Category 2B (H320)' && !in_array('now', $d1['buckets'], true),
    'deactivate: E1 gets it now (already on its SDS); deactivating "removes Eye Irritation - Category 2B (H320)"', $d1);
$stateN = [1 => $st(1, [])];
$pn = P::compute($fgs, $versions, $stateN, [$saved], $saved, P::MODE_DEACTIVATE);
$n1 = array_values(array_filter($pn['rows'], static fn ($r) => $r['code'] === 'E1'))[0];
check(in_array('now', $n1['buckets'], true) && $n1['change'] === '' && $pn['counts']['now'] === 1,
    'deactivate: a product the active rule changed but bulk publish has not republished yet is "Not republished yet"; deactivating changes nothing for it', $n1);
// Review finding: an active rule's preview (and its Excel file) names the column what deactivating changes,
// with the next bulk publish's own change (the rules as they are now) beside it.
$hd = P::exportHeaders(P::MODE_DEACTIVATE);
check($hd === ['Product code', 'Description', 'Aliases', 'Outcome', 'Reason', 'Change if you deactivate it', P::NOW_HEADER, 'Note'] && count(P::exportWidths(P::MODE_DEACTIVATE)) === 8
    && P::exportHeaders(P::MODE_ACTIVATE) === P::EXPORT_HEADERS && P::exportWidths(P::MODE_ACTIVATE) === P::EXPORT_WIDTHS && P::changeHeader(P::MODE_SAVE) === 'Change at the next bulk publish',
    'Excel columns: an active rule\'s file says "Change if you deactivate it" and adds "Change at the next bulk publish (rules as they are now)"; a draft\'s as before', $hd);
$xd = P::exportRows($pd);
$xn = P::exportRows($pn);
$xE1 = static fn (array $x): array => $x[array_search('E1', array_column($x, 0), true)];
check(count($xd[0]) === 8 && $xE1($xd)[5] === 'removes Eye Irritation - Category 2B (H320)' && $xE1($xd)[6] === ''
    && $xE1($xn)[5] === '' && $xE1($xn)[6] === 'adds Eye Irritation - Category 2B (H320)' && $n1['change_now'] === 'adds Eye Irritation - Category 2B (H320)',
    'deactivate rows: E1 on its SDS: deactivating removes it, the next run changes nothing; E1 not republished yet: the next run adds it, deactivating changes nothing', [$xE1($xd), $xE1($xn)]);
check(str_contains($prev, '<th><?= e(GhrPreview::changeHeader($mode)) ?></th><?php if ($mode === GhrPreview::MODE_DEACTIVATE): ?><th><?= e(GhrPreview::NOW_HEADER) ?></th><?php endif; ?>')
    && str_contains($prev, "(string) (\$r['change_now'] ?? '')"), 'preview table: the same two columns for an active rule');

// Review finding: a draft whose class a later active rule replaces (superseded) never reaches the sheet:
// "Replaced by a later rule", not "Gets it" / "New on the SDS" / "Upgrades" / "Check text overrides".
$later2A = $rule(6, 'Eye Irritation - Category 2A', [], [], 10, [], 'Eye 2A everything');
$early2B = $rule(0, 'Eye Irritation - Category 2B', [], [], 5, [], 'Rule draft');
$early2B['id'] = 0;
$supFgs  = [$fgs[0], $fgs[7]];
$supPv   = P::compute($supFgs, [1 => 1, 8 => 1], [1 => $st(1, [], 'add=Eye Irritation - Category 2A'), 8 => $st(1, ['H320'], 'add=Eye Irritation - Category 2A;drop=H320')],
    [$later2A], $early2B, P::MODE_SAVE, [1 => [[8, 'eye_protection']]]);
$supE1 = array_values(array_filter($supPv['rows'], static fn ($r) => $r['code'] === 'E1'))[0];
check($supE1['buckets'] === ['all', 'replaced'] && $supE1['outcome'] === "Replaced by rule 'Eye 2A everything'" && $supE1['reason'] === "Applied (then replaced by rule 'Eye 2A everything')"
    && $supE1['change'] === '' && $supE1['overrides'] === [] && $supPv['counts']['gets'] === 0 && $supPv['counts']['new'] === 0 && $supPv['counts']['replaced'] === 1
    && $supPv['counts']['change'] === 0 && $supPv['counts']['overrides'] === 0,
    'a 2B draft before an active 2A rule: E1 "Replaced by rule \'Eye 2A everything\'" (not gets it, not new, no override flag, no change)', [$supE1, $supPv['counts']]);
$eyeDam  = $rule(7, 'Serious Eye Damage - Category 1', [], [], 10, [], 'Eye Dam everything');
$early2A = $rule(0, 'Eye Irritation - Category 2A', [], [], 5, [], 'Rule draft');
$early2A['id'] = 0;
$supPv2 = P::compute([$fgs[7]], [8 => 1], [8 => $st(1, ['H320'], 'add=Serious Eye Damage - Category 1;drop=H320')], [$eyeDam], $early2A, P::MODE_SAVE);
$supE8 = $supPv2['rows'][0];
check(in_array('replaced', $supE8['buckets'], true) && !in_array('upgrade', $supE8['buckets'], true) && $supPv2['counts']['upgrade'] === 0 && $supPv2['by']['upgrades'] === []
    && $supPv2['counts']['gets'] === 0 && $supPv2['counts']['change'] === 0,
    'a 2A draft before an active Eye Dam. 1 rule on an H320 product: replaced, never counted under "Upgrades: removes H320, adds H319"', [$supE8, $supPv2['counts'], $supPv2['by']['upgrades']]);
check(P::FILTERS['replaced'] === 'Replaced by a later rule' && count(P::rowsFor($supPv, 'replaced')) === 1 && count(P::rowsFor($supPv, 'gets')) === 0
    && str_contains($prev, "foreach (['gets', 'new', 'upgrade', 'replaced', 'has',"), 'the "Replaced by a later rule" filter');
$ocSup = P::overviewCounts([$fgs[0]], [1 => 1], ['rules' => [['id' => 9] + $early2B, $later2A], 'state' => [1 => $st(1, [], 'add=Eye Irritation - Category 2A')]]);
check($ocSup['applies'] === [9 => 0, 6 => 1], 'the list page agrees: the replaced rule applies to none, the later one to E1', $ocSup['applies']);

$pm = P::compute($fgs, $versions, [1 => $st(1, [], '', true)], [], $draft, P::MODE_SAVE);
check(array_values(array_filter($pm['rows'], static fn ($r) => $r['code'] === 'E1'))[0]['change'] === R::MIXED_CHANGE_TEXT, 'a version whose languages differ always changes');
$withDraft = P::withDraft([$rule(9, 'Eye Irritation - Category 2B', [], [], 20), $rule(4, 'Skin Irritation - Category 2', [], [], 10, [], 'skin')], ['id' => 0, 'sort_order' => 20] + $draft);
check(array_column($withDraft, 'id') === [4, 9, 0] && P::withDraft([$saved], ['sort_order' => 1] + $saved)[0]['sort_order'] === 1 && count(P::withDraft([$saved], $saved)) === 1,
    'withDraft: a new rule goes in its order place (after equal orders), a saved one replaces itself', array_column($withDraft, 'id'));
check(P::hasLabel(['code' => 'H320', 'from_rule' => 9], [9 => ['name' => 'First']]) === "H320 (added by rule 'First')" && P::hasLabel(['code' => 'H335', 'via' => 'unless']) === 'H335 (listed)',
    'has labels: added by an earlier rule; listed');

// Finished-good panel and list counts.
$panel = P::panel($fgs[0], 1, $st(1, []), [$saved], [[8, 'eye_protection']]);
check($panel['lines'] === [['rule' => 'Eye irritation default', 'key' => 'Eye Irritation - Category 2B', 'text' => 'Applied', 'applied' => true]]
    && $panel['change'] === 'adds Eye Irritation - Category 2B (H320)' && $panel['overrides'] === ['Section 8 eye protection'] && $panel['known'] && $panel['published'],
    'panel: Applied, the change its SDS still needs, the text override to check', $panel);
$panel6 = P::panel($fgs[5], 0, null, [$saved]);
check($panel6['lines'][0]['text'] === 'Decided when first published (it is not excluded by its code or description)' && !$panel6['published'] && $panel6['change'] === '',
    'panel: a product never published', $panel6);
check(P::panel($fgs[1], 1, $st(1, []), [$saved], [[8, 'eye_protection']])['overrides'] === [] && P::panel($fgs[1], 1, $st(1, []), [$saved])['lines'][0]['text'] === 'Exempt: row 1 (code ends with "uv")',
    'panel: exempt (no override warning when no rule applies)');
$ctx = ['rules' => [$saved], 'state' => [1 => $st(1, []), 2 => $st(1, []), 4 => $st(1, ['H319'])], 'unchecked' => 3, 'unreadable' => 1];
$oc = P::overviewCounts($fgs, $versions, $ctx);
check($oc['checked'] && $oc['changes'] === 1 && $oc['applies'] === [5 => 1] && $oc['pending'] === [5 => 1] && $oc['unchecked'] === 3 && $oc['unreadable'] === 1,
    'list counts: 1 published product changes, the rule applies to 1, +1 not yet published', $oc);

// ---------------------------------------------------------------------------
echo "\nFinished good page\n";
$fgc = $src('src/Controllers/FinishedGoodController.php');
$fgv = $src('src/Views/finished-goods/form.php');
check(str_contains(fn_body($fgc, 'public function edit(string $id)'), "'globalRules'    => \$globalRules,")
    && str_contains($fgc, '\SDS\Services\GlobalHazardRulePreview::forFinishedGood(\SDS\Core\Database::getInstance(), $item)'), 'FinishedGoodController::edit passes the rules panel');
check(str_contains($fgv, "<?php if (\$isEdit && is_array(\$globalRules ?? null)):") && before($fgv, '<h3>Global hazard rules</h3>', 'Hazard Classification Override</h3>')
    && str_contains($fgv, 'is a text override: it keeps its typed text. Check it.'), 'the card shows (read only) before the hazard override, only when a rule is active');
$pvSrc = $src('src/Services/GlobalHazardRulePreview.php');
check(str_contains(fn_body($pvSrc, 'public static function forFinishedGood('), "catch (\\Throwable \$e)") , 'the panel never breaks the finished good page');

// ---------------------------------------------------------------------------
echo "\nMigration, update.sh, docs\n";
$mig = $src('migrations/078_global_hazard_rules.sql');
// Comments and quoted strings (COMMENT '...') out, then one statement per ';'.
$migSql = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", (string) preg_replace('/--[^\n]*\n/', "\n", $mig));
$stmts = array_filter(array_map('trim', explode(';', $migSql)), static fn ($x) => $x !== '');
$bad = array_filter($stmts, static fn ($x) => preg_match('/^(SET NAMES utf8mb4|CREATE TABLE IF NOT EXISTS `global_hazard_rules?(_state)?`|INSERT IGNORE INTO `schema_migrations`)/', $x) !== 1);
check(count($stmts) === 4 && $bad === [], 'migration 078 is additive: two CREATE TABLE IF NOT EXISTS and the schema_migrations row', $bad);
$upd = $src('update.sh');
check(before($upd, 'Step 8c', 'Step 8d: Global hazard rules') && before($upd, 'Step 8d: Global hazard rules', 'Step 9:') && str_contains($upd, 'scripts/backfill-global-hazard-rule-state.php'),
    'update.sh: Step 8d runs the backfill, after 8c and before 9');
$ops = $src('docs/operations.md');
check(before($ops, '## No SDS required items', '## Global hazard rules') && before($ops, '## Global hazard rules', '## Mexico / South America labels (Spanish)'),
    'operations.md: "## Global hazard rules" after "No SDS required items"');
$opsSec = (string) preg_replace('/\s+/', ' ', substr($ops, (int) strpos($ops, '## Global hazard rules'), (int) strpos($ops, '## Mexico / South America labels (Spanish)') - (int) strpos($ops, '## Global hazard rules')));
foreach (['Make sure this applies to the labels' => 'the owner\'s label quote', "replaced H320 with H319" => 'the D4 trace text', 'Mexico / South America label' => 'the Spanish label',
          'Bulk publish (global hazard rule)' => 'the change summary', 'Global hazard rule republishes per bulk run' => 'the per-run cap', 'backfill-global-hazard-rule-state.php' => 'the backfill',
          'Replace' => 'Replace overrides skipped', 'Section 3 never lists an ingredient' => 'Section 3', 'GlobalHazardRulesLiveTest.php' => 'the live test',
          'suspendForTests()' => 'other live tests', 'Deactivate it' => 'the invalid-rule banner', "global_hazard_rule`" => 'the audit entity'] as $needle => $what) {
    check(str_contains($opsSec, $needle), "operations.md covers {$what}");
}
$chk = $src('docs/post-update-checklist.md');
check(before($chk, '### 3.8ac ', '### 3.8ad Global hazard rules (2026-12-22, migration 078)') && before($chk, '### 3.8ad ', '### 3.9 Finish'), 'checklist: 3.8ad between 3.8ac and 3.9');
$sec = (string) preg_replace('/\s+/', ' ', substr($chk, (int) strpos($chk, '### 3.8ad '), (int) strpos($chk, '### 3.9 Finish') - (int) strpos($chk, '### 3.8ad ')));
foreach (['Applying 078_global_hazard_rules' => 'the migration line', 'Step 8d' => 'Step 8d', 'Do this after 3.8ac and before 3.9.' => 'its place',
          'GlobalHazardRulesTest.php' => 'the DB-free tests', 'GlobalHazardRulesUiTest.php' => 'this test', 'GlobalHazardRulesLiveTest.php' => 'the live test',
          'Mexico / South America (Spanish)' => 'the Spanish label check', 'Provoca irritación ocular' => 'the Spanish statement', "B's English and Spanish labels are as before the rule" => 'the exempt product\'s labels',
          'smallest' => 'the smallest template', 'Upgrades: removes H320, adds H319' => 'the D4 preview bucket', 'Download as Excel' => 'the Excel download',
          'Prop 65 Lookup is slower' => 'the Prop 65 cache note', 'no aliases, no private label items and no shipments' => 'a safe test product'] as $needle => $what) {
    check(str_contains($sec, $needle), "checklist 3.8ad: {$what}");
}

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
