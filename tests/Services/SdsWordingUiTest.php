#!/usr/bin/env php
<?php
/**
 * Admin > SDS Wording (owner, 2026-12-28; migration 080): the page and what it
 * is wired to. DB-free.
 *
 *   - routes, admin gate, menu, audit log filter, backup;
 *   - the controller: every write checks admin, CSRF token and migration
 *     before anything else; saving refuses problems and somebody else's
 *     change; a wording change never publishes by itself;
 *   - the pages render: a text that can be changed, one with fill-in spots, a
 *     locked one, a GHS label word, the list; nothing unescaped;
 *   - every published SDS is made with the texts as saved (the bulk publish
 *     run and each worker read them again), file names and stored codes keep
 *     the built-in words;
 *   - migration 080 only adds tables; docs and the update checklist.
 *
 * Run:
 *   php tests/Services/SdsWordingUiTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\SdsWording as W;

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
        echo '       actual: ' . substr(var_export($actual, true), 0, 2000) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

/** All present, in this order. */
function in_order(string $hay, string ...$parts): bool
{
    $at = 0;
    foreach ($parts as $part) {
        $at = strpos($hay, $part, $at);
        if ($at === false) {
            return false;
        }
        $at += strlen($part);
    }
    return true;
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

foreach (['basePath' => $basePath, 'config' => ['sds' => ['supported_languages' => ['en', 'es', 'fr', 'de']]]] as $name => $value) {
    (new ReflectionProperty(\SDS\Core\App::class, $name))->setValue(null, $value);
}
\SDS\Services\SdsWordingStore::suspendForTests();

// ------------------------------------------------------------------
echo "Wiring\n";
// ------------------------------------------------------------------
$app = $src('src/Core/App.php');
foreach (['get' => ['' => 'index', '/edit' => 'edit'], 'post' => ['/preview' => 'preview', '/pdf' => 'pdf', '/save' => 'save', '/search' => 'search', '/republish' => 'republish', '/cancel' => 'cancel']] as $method => $list) {
    foreach ($list as $path => $action) {
        check(preg_match("#\\\$r->{$method}\\('/sds-wording" . preg_quote($path, '#') . "',\\s*'SdsWordingController@{$action}'\\);#", $app) === 1
            && method_exists(\SDS\Controllers\SdsWordingController::class, $action), strtoupper($method) . " /admin/sds-wording{$path} -> {$action}()");
    }
}
check(str_contains($src('src/Views/layouts/main.php'), 'href="/admin/sds-wording"'), 'in the System menu');
check(str_contains($src('src/Views/admin/audit-log.php'), "'sds_wording'"), 'Audit Log: can be filtered');
$backup = $src('src/Services/BackupService.php');
check(str_contains($backup, "'sds_wording'") && str_contains($backup, "'sds_wording_history'"), 'in the settings backup');
check(str_contains($src('scripts/wipe-all-sds.php'), 'sds_wording_republish'), 'wiping all SDSs empties the republish list');

// ------------------------------------------------------------------
echo "\nController\n";
// ------------------------------------------------------------------
$c = $src('src/Controllers/SdsWordingController.php');
foreach (['pdf', 'save', 'cancel'] as $action) {
    check(in_order(fn_body($c, "public function {$action}(): void"), '$this->requireAdmin();', 'CSRF::validateRequest();', '$this->requireTables()'), "{$action}(): admin, then token, then migration");
}
foreach (['preview', 'search', 'republish'] as $action) {
    check(in_order(fn_body($c, "public function {$action}(): void"), '$this->jsonGuard();'), "{$action}(): jsonGuard()");
}
check(in_order(fn_body($c, 'private function jsonGuard(): array'), 'can_manage_users()', 'CSRF::validate(', 'W::lockReason($key)', 'Store::available('), 'jsonGuard(): admin, token, a text that can be changed, migration');
foreach (['index', 'edit'] as $action) {
    check(in_order(fn_body($c, "public function {$action}(): void"), '$this->requireAdmin();'), "{$action}(): admin");
}
$save = fn_body($c, 'public function save(): void');
check(in_order($save, 'W::check(', "\$check['errors'] !== []", 'W::fingerprint(', 'Store::save('), 'save(): problems and somebody else\'s change are refused before anything is written');
check(!preg_match('/Republish::(?!isLabelOnly)/', $save) && !str_contains($save, 'enqueue'), 'save() republishes nothing by itself');

// ------------------------------------------------------------------
echo "\nPages\n";
// ------------------------------------------------------------------
$edit = $src('src/Views/sds-wording/edit.php');
$list = $src('src/Views/sds-wording/index.php');
preg_match_all('/<\?=\s*(.+?)\s*\?>/s', $edit . $list, $m);
$raw = array_values(array_filter($m[1], static fn (string $x): bool => !preg_match('/^(e\(|csrf_field\(\)|\(int\)|\$rows$|\$saved \? |\$locked \? \'|\$withTwins \? \'|\$plural\(|\\\\SDS\\\\Services\\\\PublishClock::display\(|\$reset \? \'<em>Reset to original<\/em>\' : e\()/', $x)
    && !(str_starts_with($x, 'json_encode(') && str_contains($x, 'JSON_HEX_TAG'))));
check($raw === [], 'everything written into the pages is escaped', $raw);
check(str_contains($edit, 'aria-describedby="sdsw-msg-') && str_contains($edit, 'role="status"'), 'messages belong to their box for screen readers');
check(preg_match('#/js/sds-wording\.js\?v=#', $edit) === 1 && preg_match('#/js/sds-wording\.js\?v=#', $list) === 1, 'the script is loaded with its version');
$js = $src('public/js/sds-wording.js');
check($js !== '' && !preg_match('/\.innerHTML\s*=\s*[^\'";]*\b(text|message|code|name)\b/', $js), 'the script never writes texts as HTML');
check(in_order($js, "form.addEventListener('submit'", 'if (submitting) { e.preventDefault(); return; }', 'submitting = true;'), 'a double click saves once');
check(str_contains($js, 'function isBad(b) { return bad[b.lang] === b.area.value'), 'a text that was refused counts as wrong only until it is changed');
preg_match('/for example: ([^"]+)">/', $list, $m);
check(isset($m[1]) && stripos(file_get_contents($basePath . '/templates/translations/en.php'), $m[1]) !== false && str_contains($src('docs/operations.md'), '"' . $m[1] . '"'), 'the example in the search box finds something', $m[1] ?? null);
check(substr_count($c, 'session_write_close();') === 2 && !str_contains(fn_body($c, 'private function jsonGuard(): array'), 'session_release();'), 'the background calls leave the messages for the next page alone');
check(str_contains($edit, 'action="/admin/sds-wording/cancel"') && str_contains($edit, 'name="key" value="<?= e($key) ?>"'), 'a republish can be taken back where it was started');
$worker = $src('scripts/publish-worker.php');
check(preg_match_all('/if \(wordingChangeGone\(\$item, /', $worker) === 2 && str_contains($worker, 'SdsWordingRepublish::gone('), 'the publish worker asks again before the first sheet of a product (base and private labels)');
check(str_contains($src('src/Controllers/AdminController.php'), "'sds_wording_republish'"), 'purging all data empties the republish list');
check(in_order($src('src/Services/BackupService.php'), 'SdsWordingStore::beforeRestore(', 'TRUNCATE TABLE', 'SdsWordingStore::afterRestore('), 'restoring a backup keeps the wording history');
check(str_contains($js, 'beforeunload'), 'leaving with unsaved text asks first');
check(str_contains($js, "form.addEventListener('formdata'"), 'a language that was not touched is not sent: it cannot undo somebody else\'s change');
check(substr_count($js, 'if (saveFirst())') === 2, 'looking for old SDSs and republishing ask to save first');
check(str_contains($src('public/css/app.css'), '#sdsw-published [hidden] { display: none; }'), 'the search button is gone while it searches (.btn would show it)');
check(str_contains($c, "'cms_sync.enabled', 'cms_sync.auto_bulk_publish'"), '"at the next bulk publish" only when one starts by itself');
$bulk = $src('src/Views/admin/bulk-publish.php');
check(str_contains($bulk, "\$wordingChanges['due']") && str_contains($bulk, "\$wordingChanges['retry']") && str_contains($bulk, "\$wordingChanges['phone_waiting']"), 'Bulk SDS Publish lists the products sent for republishing');

// ------------------------------------------------------------------
echo "\nPrinting\n";
// ------------------------------------------------------------------
check(str_contains($src('scripts/publish-worker.php'), '\\SDS\\Services\\SdsWordingStore::refresh();'), 'each worker uses the wording as saved, also when changed during a run');
check(str_contains($src('cron/bulk-publish.php'), '\\SDS\\Services\\SdsWordingStore::refresh();'), '... and the run itself');
$ts = $src('src/Services/TranslationService.php');
check(str_contains($ts, 'SdsWordingStore::overlay('), 'every SDS text goes through the admin\'s wording');
$users = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/src', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'php' && preg_match('#[\'"]/templates/translations/(?!ghs_)#', (string) file_get_contents($f->getPathname()))) {
        $users[] = $f->getFilename();
    }
}
sort($users);
check($users === ['Prop65TraceService.php'], 'nothing else reads the translation files past it (Prop 65 only when that fails)', $users);

// ------------------------------------------------------------------
echo "\nMigration, docs\n";
// ------------------------------------------------------------------
$mig = $src('migrations/080_sds_wording.sql');
$sql = (string) preg_replace('/^--.*$/m', '', $mig);
check(preg_match_all('/CREATE TABLE IF NOT EXISTS/', $sql) === 3 && !preg_match('/\b(ALTER|DROP|UPDATE|DELETE|TRUNCATE)\b/i', $sql), 'migration 080 only adds three tables');
check(str_contains($sql, "('080_sds_wording')"), '... and records itself');
$ops = $src('docs/operations.md');
check(str_contains($ops, '## SDS wording') && str_contains($ops, '/admin/sds-wording') && str_contains($ops, '080_sds_wording'), 'docs/operations.md explains it');
check(str_contains($src('docs/post-update-checklist.md'), 'SDS Wording'), 'the update checklist has it');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
