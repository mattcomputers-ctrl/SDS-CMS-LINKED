#!/usr/bin/env php
<?php
/**
 * Alerts stay until closed (DB-free; owner, 2026-12-16: "Errors should be
 * shown until they are dismissed.")
 *
 *   - flash_messages(): only the success message carries data-auto-dismiss;
 *     every flash message has a visible close button (x);
 *   - tests/js/alerts-page.html (the page the node test runs app.js on)
 *     holds flash_messages() output byte for byte and the sync results
 *     error list as src/Views/cms-import/results.php writes it;
 *   - app.js no longer removes every .alert after 5 s; boxes a page script
 *     shows and refills (Bulk SDS Publish, Export) get an x that hides
 *     them, not one that removes them (the Bulk SDS Publish run summary,
 *     which its script turns red, too); no view script turns a box red
 *     or yellow without the x padding; the sign-in page loads app.js;
 *   - app.css: a visible x (3:1 contrast or more on every alert colour),
 *     text kept clear of it, the x left out of copied text, nothing
 *     makes alert text unselectable;
 *   - the layout (and the login / public SDS book pages) version app.css
 *     and app.js by file time, so browsers load the new files.
 * The behaviour itself is tested by tests/js/app-alerts.test.js (node).
 *
 * Run:
 *   php tests/Services/AlertDismissTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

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

$read = static fn(string $rel): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $rel));
$fixture = $read('tests/js/alerts-page.html');

echo "Flash messages\n";
$messages = [
    'success' => 'Raw material saved.',
    'error'   => 'Could not save: code exists.',
    'warning' => 'Check the supplier SDS date.',
    'info'    => 'Bulk publish is running.',
];
$_SESSION['_flash'] = $messages;
$html = flash_messages();
check(!isset($_SESSION['_flash']['success']) && !isset($_SESSION['_flash']['error']), 'flash messages are consumed');
preg_match_all('/<div class="alert [^"]*"[^>]*>.*?<\/div>/', $html, $m);
check(count($m[0]) === 4, 'four messages rendered', $html);
foreach ($m[0] as $div) {
    $isSuccess = str_contains($div, 'alert-success');
    check(str_contains($div, ' data-auto-dismiss') === $isSuccess, ($isSuccess ? 'success: fades (data-auto-dismiss)' : 'not success: stays (no data-auto-dismiss)') . ' — ' . strip_tags($div));
    check(str_contains($div, 'class="btn-close"') && str_contains($div, '>&times;</button>') && str_contains($div, 'type="button"'), 'close button shows an x — ' . strip_tags($div));
    check(str_contains($div, 'alert-dismissible'), 'alert-dismissible padding class — ' . strip_tags($div));
}
check(str_contains($html, 'alert-danger') && !str_contains($html, 'alert-error'), 'error maps to alert-danger');
check(str_contains($fixture, $html), 'tests/js/alerts-page.html holds this exact flash markup');
$_SESSION['_flash'] = ['error' => 'A <b> & "quote"'];
check(str_contains(flash_messages(), 'A &lt;b&gt; &amp; &quot;quote&quot;'), 'messages stay escaped');

echo "\nSync results error list\n";
$results = $read('src/Views/cms-import/results.php');
$open = '<div class="alert alert-warning alert-dismissible" id="import-errors" style="margin-bottom: 20px;">';
$btn  = '<button type="button" class="btn-close" aria-label="Close" title="Close">&times;</button>';
check(str_contains($results, $open . "\n    " . $btn), 'results.php: the error list has its own close button and padding class');
check(str_contains($fixture, $open . "\n    " . $btn), 'tests/js/alerts-page.html uses the same markup');
check(str_contains($results, '<li><?= e($error) ?></li>'), 'errors are plain list items (selectable, copyable)');

echo "\napp.js\n";
$js = (string) file_get_contents($basePath . '/public/js/app.js');
check(!str_contains($js, "document.querySelectorAll('.alert').forEach"), 'no longer removes every .alert');
check(str_contains($js, "document.querySelectorAll('.alert[data-auto-dismiss]')"), 'fades only marked (success flash) alerts');
check(str_contains($js, "document.querySelectorAll('.alert-danger, .alert-warning')"), 'adds a close button to error / warning alerts');
check(str_contains($js, "document.addEventListener('click'"), 'close buttons handled by one delegated listener');
check(str_contains($js, '|| hiddenAtLoad(alert)) return;'), 'no x added to a box hidden at load (its page script shows and refills it)');
check(str_contains($js, "btn.getAttribute('data-close-hides')") && str_contains($js, "box.style.display = 'none';"), 'an x with data-close-hides hides that box instead of removing the alert');

echo "\nBoxes a page script reuses (verifier, 2026-12-16: closing one lost every later error)\n";
foreach (['admin/bulk-publish.php' => ['publish-errors', 'publish-logs', 'publish-error'], 'admin/export.php' => ['export-error']] as $view => $ids) {
    $v = $read('src/Views/' . $view);
    foreach ($ids as $id) {
        check((bool) preg_match('/<div id="' . $id . '" style="display: none;[^"]*">\s*<div class="alert alert-danger alert-dismissible"[^>]*>\s*<button type="button" class="btn-close" data-close-hides="' . $id . '" aria-label="Close" title="Close">&times;<\/button>/', $v),
            "{$view}: #{$id} has an x that hides #{$id}");
    }
}
// The run summary turns red after load (verifier, 2026-12-16: it had no x).
$bp = $read('src/Views/admin/bulk-publish.php');
check((bool) preg_match('/<div id="complete-alert" class="alert alert-success">\s*<button type="button" class="btn-close" id="complete-close" data-close-hides="complete-alert" aria-label="Close" title="Close" hidden>&times;<\/button>/', $bp),
    'admin/bulk-publish.php: #complete-alert has an x (hidden while green) that hides #complete-alert');
check(str_contains($bp, "completeAlert.className = 'alert ' + (hasProblem ? 'alert-danger alert-dismissible' : 'alert-success');")
    && str_contains($bp, 'completeClose.hidden = !hasProblem;') && str_contains($bp, "completeAlert.style.display = '';"),
    '... the script shows the x when it turns the summary red, and shows the summary again on the next run');
// No other view script turns a box red or yellow without the x padding.
$scriptClasses = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/src/Views', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') {
        continue;
    }
    preg_match_all('/(?:className\s*=|classList\.(?:add|toggle|replace)\()[^;\n]*alert-(?:danger|warning)[^;\n]*/', (string) file_get_contents($f->getPathname()), $sm);
    foreach ($sm[0] as $stmt) {
        if (!str_contains($stmt, 'alert-dismissible')) {
            $scriptClasses[] = substr($f->getPathname(), strlen($basePath) + 1) . ': ' . trim($stmt);
        }
    }
}
check($scriptClasses === [], 'no view script sets alert-danger / alert-warning without alert-dismissible', $scriptClasses);
$inc = $read('src/Views/cms-import/incomplete.php');
check(str_contains($inc, '<div class="alert alert-warning alert-dismissible"><?= e($inventoryError) ?><button type="button" class="btn-close"'), 'cms-import/incomplete.php: the warning in the hidden In Inventory tab has its own x');

echo "\napp.css\n";
$css = (string) file_get_contents($basePath . '/public/css/app.css');
check((bool) preg_match('/\.alert-dismissible\s*\{[^}]*padding-right:\s*2\.75rem/', $css), '.alert-dismissible keeps text clear of the x');
preg_match('/\.alert \.btn-close\s*\{([^}]*)\}/', $css, $bc);
$rule = $bc[1] ?? '';
check(str_contains($rule, 'color: inherit') && str_contains($rule, 'position: absolute') && str_contains($rule, 'user-select: none'), '.btn-close: visible x in the alert colour, out of copied text', $rule);
check(!preg_match('/\.alert[^{]*\{[^}]*user-select:\s*none/', preg_replace('/\.alert \.btn-close\s*\{[^}]*\}/', '', $css)), 'alert text itself stays selectable');

// The x must be easy to see (verifier, 2026-12-16: at opacity 0.6 it was
// 2.2-2.8:1, below the WCAG 1.4.11 minimum of 3:1 for controls). The x is
// the alert's text colour at the rule's opacity over the alert background.
$hex = static fn(string $h): array => array_map('hexdec', str_split(ltrim($h, '#'), 2));
$lum = static function (array $rgb): float {
    $l = array_map(static function (float $c): float {
        $c /= 255;
        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }, $rgb);
    return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
};
$opacity = preg_match('/(?:^|;|\s)opacity:\s*([\d.]+)/', $rule, $om) ? (float) $om[1] : 1.0;
$ratios = [];
foreach (['success', 'danger', 'warning', 'info'] as $kind) {
    if (!preg_match('/\.alert-' . $kind . '\s*\{[^}]*background:\s*(#[0-9a-fA-F]{6})[^}]*;\s*color:\s*(#[0-9a-fA-F]{6})/', $css, $cm)) {
        $ratios[$kind] = 0.0;
        continue;
    }
    [$bg, $fg] = [$hex($cm[1]), $hex($cm[2])];
    $x = array_map(static fn($f, $b) => $f * $opacity + $b * (1 - $opacity), $fg, $bg);
    [$a, $b] = [$lum($x), $lum($bg)];
    $ratios[$kind] = round((max($a, $b) + 0.05) / (min($a, $b) + 0.05), 2);
}
check(min($ratios) >= 3.0, 'the x has at least 3:1 contrast on every alert colour (WCAG 1.4.11)', ['opacity' => $opacity] + $ratios);
preg_match('/\.alert \.btn-close:hover[^{]*\{([^}]*)\}/', $css, $hv);
check(isset($hv[1]) && !preg_match('/opacity:\s*0?\.\d/', $hv[1]), 'hover / focus does not fade the x', $hv[1] ?? null);

echo "\nNew app.css / app.js reach the browser\n";
$main   = (string) file_get_contents($basePath . '/src/Views/layouts/main.php');
$footer = (string) file_get_contents($basePath . '/src/Views/layouts/footer.php');
check(str_contains($main, "href=\"/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/css/app.css') ?>\""), 'layout: app.css?v=<file time>');
check(str_contains($footer, "src=\"/js/app.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/js/app.js') ?>\""), 'layout footer: app.js?v=<file time>');
foreach (['auth/login.php', 'sds-book/public.php'] as $view) {
    $v = (string) file_get_contents($basePath . '/src/Views/' . $view);
    check(str_contains($v, "/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/css/app.css') ?>"), "{$view}: app.css?v=<file time>");
}
$login = (string) file_get_contents($basePath . '/src/Views/auth/login.php');
check(str_contains($login, '<?= flash_messages() ?>') && str_contains($login, "<script src=\"/js/app.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/js/app.js') ?>\"></script>"),
    'auth/login.php shows flash messages and loads app.js?v=<file time> (so their x works)');
check(is_file(dirname($basePath . '/src/Views/layouts', 3) . '/public/css/app.css'), 'dirname(__DIR__, 3) from a view folder is the project root');
check(!preg_match('#(href|src)="/(css/app\.css|js/app\.js)"#', $main . $footer), 'no unversioned app.css / app.js tag left in the layout');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
