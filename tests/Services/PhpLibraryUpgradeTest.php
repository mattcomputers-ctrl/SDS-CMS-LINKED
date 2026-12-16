#!/usr/bin/env php
<?php
/**
 * PHP 8.4 and the PHP library upgrade (owner, 2026-12-14): "Upgrade PHPMailer
 * and TCPDF past advisories" and "We should upgrade to php 8.2" (owner chose
 * 8.4 when told 8.2's security support ends on 31 Dec 2026).
 *
 *   a. composer: PHPMailer 7.5 and TCPDF 7 (owner chose to move to TCPDF 7
 *      after seeing the layout differences; the code was adapted, see
 *      docs/operations.md), PHP 8.2+ for the libraries.
 *   b. TCPDF 7 settings (fonts shipped in resources/, local-file allowlist)
 *      and no remote resources on either TCPDF version.
 *   c. MailService sends UTF-8 (em dashes and accents were mislabelled
 *      ISO-8859-1, shown as "â€”").
 *   d. No PHP 8.4 deprecations in app code: CSV calls pass $escape, no
 *      implicitly nullable parameters.
 *   e. scripts/upgrade-php.sh, update.sh and install-ubuntu.sh move servers
 *      to PHP 8.4 safely.
 *
 * Run: php tests/Services/PhpLibraryUpgradeTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
// As the other PDF tests: TCPDF errors throw instead of die() (exit 0).
// K_CURLOPTS still comes from src/Helpers/functions.php (autoconfig keeps it).
define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);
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
        echo '       got: ' . (is_string($actual) ? $actual : json_encode($actual)) . "\n";
    }
}

$read = static fn(string $rel): string => (string) file_get_contents($basePath . '/' . $rel);

// ---------------------------------------------------------------------
echo "a. composer.json / composer.lock\n";
$cj = json_decode($read('composer.json'), true);
check(($cj['require']['php'] ?? '') === '>=8.2', 'composer floor PHP 8.2 (TCPDF 7); update.sh moves the server to 8.4', $cj['require']['php'] ?? null);
check(($cj['require']['phpmailer/phpmailer'] ?? '') === '^7.5', 'PHPMailer ^7.5', $cj['require']['phpmailer/phpmailer'] ?? null);
check(($cj['require']['tecnickcom/tcpdf'] ?? '') === '^7.0.33', 'TCPDF ^7.0.33', $cj['require']['tecnickcom/tcpdf'] ?? null);
check(($cj['config']['platform']['php'] ?? '') === '8.2.0', 'lock resolved for the PHP 8.2 floor', $cj['config']['platform'] ?? null);
check(!isset($cj['config']['audit']['ignore']), 'no security advisory ignored');
$lock = json_decode($read('composer.lock'), true);
$ver = [];
foreach ($lock['packages'] ?? [] as $p) {
    $ver[$p['name']] = ltrim((string) $p['version'], 'v');
}
check(isset($ver['phpmailer/phpmailer']) && version_compare($ver['phpmailer/phpmailer'], '7.4.0', '>='), 'locked PHPMailer >= 7.4.0 (fixes its 8 advisories)', $ver['phpmailer/phpmailer'] ?? null);
check(isset($ver['tecnickcom/tcpdf']) && version_compare($ver['tecnickcom/tcpdf'], '7.0.20', '>='), 'locked TCPDF >= 7.0.20 (no open advisory)', $ver['tecnickcom/tcpdf'] ?? null);
check(isset($ver['tecnickcom/tc-lib-pdf']), 'tc-lib-pdf (the TCPDF 7 engine) locked', array_keys($ver));
check(version_compare(\PHPMailer\PHPMailer\PHPMailer::VERSION, '7.4.0', '>='), 'installed PHPMailer >= 7.4.0', \PHPMailer\PHPMailer\PHPMailer::VERSION);
$tcpdfVer = trim($read('vendor/tecnickcom/tcpdf/VERSION'));
check(version_compare($tcpdfVer, '7.0.20', '>='), 'installed TCPDF 7', $tcpdfVer);
$pc = @file_get_contents($basePath . '/vendor/composer/platform_check.php');
check($pc === false || !preg_match('/PHP_VERSION_ID >= 80[3-9]/', $pc), 'installed platform check needs no more than PHP 8.2');

// ---------------------------------------------------------------------
echo "\nb. TCPDF 7 settings; no remote resources\n";
$fontDir = $basePath . '/resources/fonts/tcpdf/core';
$fonts = glob($fontDir . '/*.json') ?: [];
check(count($fonts) === 14 && is_file($fontDir . '/helvetica.json') && is_file($fontDir . '/helveticab.json') && is_file($fontDir . '/courier.json'), 'the 14 core font metrics ship in resources/fonts/tcpdf/core', count($fonts));
check(str_contains((string) @file_get_contents($fontDir . '/LICENSE'), 'may be used, copied, and distributed'), 'with their licence (APAFML)');
check(defined('K_PATH_FONTS') && rtrim((string) K_PATH_FONTS, '/') === $basePath . '/resources/fonts/tcpdf', 'K_PATH_FONTS points at them', defined('K_PATH_FONTS') ? K_PATH_FONTS : null);
check(defined('K_ALLOWED_PATHS') && in_array($basePath . '/public/', (array) K_ALLOWED_PATHS, true), 'public/ (logos, uploads, pictograms) is on the local-file allowlist for cron and workers too');
check(defined('K_ALLOWED_HOSTS') ? K_ALLOWED_HOSTS === [] : true, 'no remote host allowed');
check(defined('K_CURLOPTS') && (K_CURLOPTS[CURLOPT_PROTOCOLS] ?? null) === CURLPROTO_FILE, 'curl limited to file:// (also blocks TCPDF 6 if it is ever reinstalled)');
$fsrc = $read('src/Helpers/functions.php');
check(str_contains($fsrc, "isInstalled('tecnickcom/tc-lib-pdf')"), 'TCPDF 7 settings only when TCPDF 7 is installed (code still runs on TCPDF 6)');
// A local listener: any connection TCPDF makes would be queued on it.
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int) substr((string) strrchr((string) stream_socket_get_name($srv, false), ':'), 1);
$url = "http://127.0.0.1:{$port}/logo.png";
$t0 = microtime(true);
$drawn = null;
try {
    $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 5, 'x', 0, 1);
    $before = strlen($pdf->Output('', 'S'));
    $pdf2 = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
    $pdf2->setPrintHeader(false);
    $pdf2->setPrintFooter(false);
    $pdf2->AddPage();
    $pdf2->SetFont('helvetica', '', 10);
    $pdf2->Cell(0, 5, 'x', 0, 1);
    try {
        $pdf2->Image($url, 10, 10, 20, 20);
    } catch (\Throwable $e) {
        // TCPDF 7 refuses a host that is not allowed with an exception.
    }
    $drawn = strlen($pdf2->Output('', 'S')) - $before > 200;
} catch (\Throwable $e) {
    check(false, 'TCPDF remote-load check ran', get_class($e) . ': ' . $e->getMessage());
}
$elapsed = microtime(true) - $t0;
$conn = @stream_socket_accept($srv, 0);
check($drawn === false, 'Image() of an http URL draws nothing');
check($conn === false && $elapsed < 2.0, 'TCPDF never connected to the URL (no connection on the listener)', [$conn !== false, round($elapsed, 3)]);
$png = $basePath . '/public/assets/pictograms/png/GHS07.png';
$a = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
$a->setPrintHeader(false);
$a->setPrintFooter(false);
$a->AddPage();
$plain = strlen($a->Output('', 'S'));
$b = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
$b->setPrintHeader(false);
$b->setPrintFooter(false);
$b->AddPage();
$b->Image($png, 10, 10, 20, 20, 'PNG');
check(is_file($png) && strlen($b->Output('', 'S')) - $plain > 1000, 'a local pictogram PNG still prints');

// ---------------------------------------------------------------------
echo "\nc. Email charset\n";
$ms = $read('src/Services/MailService.php');
$csPos = strpos($ms, '$mail->CharSet = PHPMailer::CHARSET_UTF8;');
check($csPos !== false && $csPos < strpos($ms, '$mail->send();'), 'MailService sets CharSet UTF-8 before sending');
check(\PHPMailer\PHPMailer\PHPMailer::CHARSET_UTF8 === 'utf-8', 'PHPMailer::CHARSET_UTF8 is utf-8');

// ---------------------------------------------------------------------
echo "\nd. PHP 8.4 deprecations in app code\n";
$files = [];
foreach (['src', 'cron', 'scripts', 'public', 'tests', 'seeds'] as $dir) {
    if (!is_dir($basePath . '/' . $dir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
            $files[] = $f->getPathname();
        }
    }
}
$csvBad = [];
$csvCalls = 0;
$nullableBad = [];
foreach ($files as $file) {
    $src = (string) file_get_contents($file);
    $rel = substr($file, strlen($basePath) + 1);
    $tokens = token_get_all($src);
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t)) {
            continue;
        }
        // CSV calls must pass $escape (PHP 8.4: "the $escape parameter must be provided").
        if ($t[0] === T_STRING && in_array(strtolower($t[1]), ['fgetcsv', 'fputcsv', 'str_getcsv'], true)) {
            $p = $i - 1;
            while ($p >= 0 && is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) {
                $p--;
            }
            if ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR], true)) {
                continue;
            }
            $j = $i + 1;
            while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                $j++;
            }
            if (($tokens[$j] ?? null) !== '(') {
                continue;
            }
            $depth = 0;
            $commas = 0;
            $named = false;
            for ($k = $j; $k < $n; $k++) {
                $s = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                if (in_array($s, ['(', '[', '{'], true)) {
                    $depth++;
                } elseif (in_array($s, [')', ']', '}'], true)) {
                    if (--$depth === 0) {
                        break;
                    }
                } elseif ($depth === 1 && $s === ',') {
                    $commas++;
                } elseif ($depth === 1 && is_array($tokens[$k]) && $tokens[$k][0] === T_STRING && strtolower($tokens[$k][1]) === 'escape'
                    && (($tokens[$k + 1] ?? null) === ':' || (is_array($tokens[$k + 1] ?? null) && ($tokens[$k + 2] ?? null) === ':'))) {
                    $named = true;
                }
            }
            $csvCalls++;
            $need = strtolower($t[1]) === 'str_getcsv' ? 3 : 4;
            if (!$named && $commas < $need) {
                $csvBad[] = $rel . ':' . $t[2];
            }
        }
        // Implicitly nullable parameter: "Type $x = null" without ?Type / Type|null.
        if ($t[0] === T_FUNCTION || $t[0] === T_FN) {
            $j = $i + 1;
            while ($j < $n && $tokens[$j] !== '(') {
                $j++;
            }
            $sig = '';
            $depth = 0;
            for ($k = $j; $k < $n; $k++) {
                $s = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
                $sig .= $s;
                if ($s === '(') {
                    $depth++;
                } elseif ($s === ')' && --$depth === 0) {
                    break;
                }
            }
            foreach (preg_split('/,(?![^(]*\))/', trim($sig, '()')) as $param) {
                if (preg_match('/^\s*(?:(?:public|protected|private|readonly)\s+)*([?\\\\\w|&()]+)\s+&?(?:\.\.\.)?\$\w+\s*=\s*null\s*$/i', $param, $m)) {
                    $type = strtolower($m[1]);
                    if ($type[0] !== '?' && !str_contains($type, 'null') && $type !== 'mixed') {
                        $nullableBad[] = $rel . ':' . $t[2] . ' ' . trim($param);
                    }
                }
            }
        }
    }
}
check($csvCalls > 50 && $csvBad === [], "every fgetcsv/fputcsv/str_getcsv call passes \$escape ({$csvCalls} calls)", $csvBad);
check($nullableBad === [], 'no implicitly nullable parameters', array_slice($nullableBad, 0, 10));

// ---------------------------------------------------------------------
echo "\ne. Server scripts\n";
$up = $read('scripts/upgrade-php.sh');
check(str_contains($up, 'TARGET="8.4"'), 'upgrade-php.sh targets PHP 8.4');
check(str_contains($up, 'MODE="check"') && str_contains($up, '--apply) MODE="apply"') && str_contains($up, '--rollback) MODE="rollback"'), 'check-only by default; --apply and --rollback');
check(str_contains($up, 'URIs: https://packages.sury.org/php/') && str_contains($up, 'debsuryorg-archive-keyring'), 'PHP repository: packages.sury.org/php with its keyring');
check(str_contains($up, 'jammy|noble)'), 'Ubuntu 22.04 and 24.04 only');
check(substr_count($up, 'bulk_running') >= 3 && str_contains($up, "pgrep -f 'bulk-publish\\.php|publish-worker\\.php'"), 'refuses while a bulk publish runs (Apache restart would kill it)');
check(str_contains($up, 'php${SRC}-*') && str_contains($up, 'sybase'), 'mirrors the installed extensions, including sybase (CMS sync)');
check(str_contains($up, '99-sds-carried-over.ini') && str_contains($up, 'php.ini-production'), 'carries over php.ini settings changed by hand');
check(str_contains($up, 'systemctl restart apache2') && str_contains($up, 'apache2ctl -k stop') && !preg_match('/apache2ctl -k (graceful|restart)|systemctl reload|service apache2 (reload|restart)/', $up), 'full Apache stop/start (a graceful restart cannot swap PHP modules)');
check(str_contains($up, 'REQUIRED_MODULES=') && strpos($up, 'missing required modules') < strpos($up, 'a2enmod -q "php${TARGET}"'), 'checks the required modules before switching');
check(str_contains($up, '/etc/php/.sds-previous-php'), 'remembers the previous PHP for --rollback');
$pin = strpos($up, 'switch_cli "$CLI_VER" >/dev/null');
check($pin !== false && $pin < strpos($up, 'apt-get $APT_OPTS install -y -qq -o Dpkg::Options::=--force-confold $avail'), 'pins the php command before installing (php8.4-cli would take it over)');
check(str_contains($up, 'A bulk publish started during the install; nothing was switched'), 'checks for a bulk publish again just before switching');
check(str_contains($up, "Apache's configuration already fails its test (see above); nothing was switched."), 'refuses to switch when Apache\'s config already fails');
check(str_contains($up, 'if ! try_restart; then') && str_contains($up, 'Switched back: Apache and the php command run PHP'), 'switches back to the old PHP if Apache does not come back');
check(str_contains($up, 'libphp${PREV}.so') && str_contains($up, '/usr/bin/php${PREV}'), '--rollback checks the old PHP is really installed');
check(str_contains($up, 'platform_check.php') && str_contains($up, '"$PREV_ID" -lt "$NEED_ID"'), '--rollback refuses a PHP the installed libraries cannot run');
check(str_contains($up, '/etc/php/.sds-php-held') && str_contains($up, 'rm -f /etc/php/.sds-php-held'), '--rollback holds the old PHP; --apply clears the hold');
check(str_contains($up, '51sds-php-updates') && str_contains($up, '"origin=deb.sury.org";'), 'PHP updates from the repository install automatically (unattended-upgrades)');
check(substr_count($up, 'DPkg::Lock::Timeout') >= 1 && substr_count($up, 'apt-get $APT_OPTS') >= 3, 'apt waits for the package lock');
$us = $read('update.sh');
$s1b = strpos($us, 'Step 1b: PHP version');
check($s1b !== false && $s1b < strpos($us, 'Step 2: Pre-update backup') && str_contains($us, 'REQUIRED_PHP="8.4"'), 'update.sh checks PHP 8.4 before changing anything');
check(str_contains($us, 'PHP_UPGRADE_SCRIPT="$SCRIPT_DIR/scripts/upgrade-php.sh"') && str_contains($us, 'bash "$PHP_UPGRADE_SCRIPT" --apply'), 'update.sh offers the upgrade with the script shipped with this release');
check(str_contains($us, 'MIN_PHP="8.2"') && str_contains($us, "Update stopped: this release's PHP libraries need PHP \$MIN_PHP or newer"), 'answer n on PHP 8.1: the update stops (TCPDF 7 needs 8.2); on 8.2/8.3 it carries on');
check(str_contains($us, '/etc/php/.sds-php-held') && str_contains($us, 'PHP is held at'), 'after --rollback update.sh keeps the held PHP without asking');
check(!str_contains($us, 'the site runs as before'), 'a failed upgrade reports the real state');
check(str_contains($us, 'composer install --no-dev') && !preg_match('/^\s*COMPOSER_ALLOW_SUPERUSER=1 composer update/m', $us), 'update.sh installs from composer.lock');
$inst = $read('install-ubuntu.sh');
check(str_contains($inst, 'scripts/upgrade-php.sh') && !str_contains($inst, 'add-apt-repository -y ppa:ondrej/php'), 'install-ubuntu.sh installs PHP 8.4 with the same script (not the frozen PPA)');
check(str_contains($inst, '"$UBUNTU_MAJOR" -lt 22'), 'install-ubuntu.sh needs Ubuntu 22.04+');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
