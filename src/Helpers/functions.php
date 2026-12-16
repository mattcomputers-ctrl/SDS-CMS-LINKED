<?php

/**
 * Global helper functions for the SDS System.
 *
 * These are intentionally NOT namespaced so they can be called
 * conveniently from controllers and views without a use statement.
 */

// Guard against double-include
if (defined('SDS_HELPERS_LOADED')) {
    return;
}
define('SDS_HELPERS_LOADED', true);

/* ------------------------------------------------------------------
 *  TCPDF settings (2026-12-14)
 *
 *  Defined here because this file is loaded (Composer "files") before any
 *  TCPDF class, and TCPDF's autoconfig keeps constants defined earlier.
 *
 *  TCPDF 7 (a facade over tc-lib-pdf, composer.lock):
 *  - K_PATH_FONTS: the core font metrics (Helvetica, Courier, ...) ship in
 *    resources/fonts/tcpdf/core. tc-lib-pdf-font does not include them and
 *    would otherwise need a font build after every composer install.
 *  - K_ALLOWED_PATHS: TCPDF 7 reads local files only from an allowlist (its
 *    own folders, the working directory and the script's folder). Logos,
 *    uploads and pictograms live under public/, which is the working
 *    directory of web requests but not of cron and bulk publish workers.
 *  - K_TCPDF_THROW_EXCEPTION_ERROR: a TCPDF error throws instead of die(),
 *    so a failed render is reported instead of ending the request.
 *  - Remote loading stays off (K_ALLOWED_HOSTS empty, TCPDF 7's default).
 *  These only apply when TCPDF 7 is installed, so the code keeps working
 *  with TCPDF 6 (6.11.3 would warn on the redefined exception constant).
 *
 *  Both versions: K_CURLOPTS limits TCPDF's curl to file://, so no remote
 *  image, SVG or font is fetched (TCPDF 6 advisory PKSA-2q83-1815-s24b:
 *  redirects followed when loading a remote resource).
 * ----------------------------------------------------------------*/
if (class_exists(\Composer\InstalledVersions::class)
    && \Composer\InstalledVersions::isInstalled('tecnickcom/tc-lib-pdf')) {
    $sdsBase = dirname(__DIR__, 2);
    if (!defined('K_PATH_FONTS')) {
        define('K_PATH_FONTS', $sdsBase . '/resources/fonts/tcpdf/');
    }
    if (!defined('K_ALLOWED_PATHS')) {
        define('K_ALLOWED_PATHS', [$sdsBase . '/public/', $sdsBase . '/resources/', $sdsBase . '/storage/']);
    }
    if (!defined('K_TCPDF_THROW_EXCEPTION_ERROR')) {
        define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
    }
    unset($sdsBase);
}
if (extension_loaded('curl') && !defined('K_CURLOPTS')) {
    define('K_CURLOPTS', [
        CURLOPT_PROTOCOLS       => CURLPROTO_FILE,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_FILE,
        CURLOPT_FOLLOWLOCATION  => false,
        CURLOPT_MAXREDIRS       => 0,
        CURLOPT_CONNECTTIMEOUT  => 2,
        CURLOPT_TIMEOUT         => 5,
    ]);
}

/* ------------------------------------------------------------------
 *  HTTP helpers
 * ----------------------------------------------------------------*/

/**
 * Send a Location redirect and terminate execution.
 */
function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

/**
 * Redirect back to the referring page (falls back to /).
 */
function back(): never
{
    $referer = $_SERVER['HTTP_REFERER'] ?? '/';
    redirect($referer);
}

/* ------------------------------------------------------------------
 *  Output / escaping
 * ----------------------------------------------------------------*/

/**
 * HTML-escape a string for safe output.
 */
function e(?string $str): string
{
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/* ------------------------------------------------------------------
 *  View rendering
 * ----------------------------------------------------------------*/

/**
 * Render a view template.
 *
 * @param string $template  Dot or slash-separated path relative to src/Views/
 *                          e.g. 'raw-materials/index' or 'layouts/main'
 * @param array  $data      Variables to extract into the view scope
 */
function view(string $__template, array $__data = []): void
{
    // Convert dot notation to directory separators
    $__template = str_replace('.', '/', $__template);

    $__file = dirname(__DIR__) . '/Views/' . $__template . '.php';

    if (!file_exists($__file)) {
        throw new \RuntimeException("View [{$__template}] not found at [{$__file}].");
    }

    // Extract variables into the view scope
    extract($__data, EXTR_SKIP);

    // _old_input (redirect-back form repopulation) must survive until the
    // whole page has rendered — templates call old() throughout — and
    // then be cleared so it can't leak into an unrelated form on the
    // next page. A depth counter keeps nested view() calls (partials)
    // from clearing it out from under the outer template.
    static $__depth = 0;
    $__depth++;
    try {
        include $__file;
    } finally {
        $__depth--;
        if ($__depth === 0) {
            unset($_SESSION['_flash']['_old_input']);
        }
    }
}

/* ------------------------------------------------------------------
 *  Form helpers
 * ----------------------------------------------------------------*/

/**
 * Return the old POST value (useful for re-populating forms after
 * validation failure).  Falls back to a flash'd "old" array, then to
 * the $default.
 */
function old(string $key, string $default = ''): string
{
    // First: check current POST (same-request re-render)
    if (isset($_POST[$key])) {
        return (string) $_POST[$key];
    }

    // Second: check flash'd old input (redirect-back pattern)
    if (isset($_SESSION['_flash']['_old_input'][$key])) {
        return (string) $_SESSION['_flash']['_old_input'][$key];
    }

    return $default;
}

/**
 * Build a full URL from an application path.
 *
 * @param string $path  e.g. '/raw-materials' or ''
 * @return string       e.g. 'http://localhost/raw-materials'
 */
function url(string $path = ''): string
{
    // Check for admin-configured server URL override, with one-time cache
    static $cachedBase = null;
    if ($cachedBase === null) {
        try {
            $db = \SDS\Core\Database::getInstance();
            $row = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'app.server_url'");
            if ($row && !empty(trim($row['value']))) {
                $cachedBase = rtrim(trim($row['value']), '/');
            }
        } catch (\Throwable $e) {
            // DB not available yet (e.g. during install), fall through
        }
        if ($cachedBase === null) {
            $cachedBase = rtrim(\SDS\Core\App::config('app.url', ''), '/');
        }
    }

    if ($path === '' || $path === '/') {
        return $cachedBase . '/';
    }
    return $cachedBase . '/' . ltrim($path, '/');
}

/**
 * Output the CSRF hidden input field.
 */
function csrf_field(): string
{
    return \SDS\Core\CSRF::field();
}

/* ------------------------------------------------------------------
 *  Flash messages
 * ----------------------------------------------------------------*/

/**
 * Render flash messages as Bootstrap-compatible alert HTML.
 *
 * Supported keys in _flash: success, error, warning, info
 *
 * @return string  HTML
 */
/**
 * Release this request's session lock early (2026-12-14). PHP keeps the
 * session file locked until a request ends, so one slow page (the SDS
 * history, the bulk publish planner, a PDF download) made every other tab
 * and click of the same user wait for it. Call it in read-only handlers
 * once they no longer write to the session: it saves the session now
 * without the one-shot messages this response will show, unlocks it, and
 * keeps everything readable in memory for the rest of the request. Later
 * writes to $_SESSION are not saved.
 */
function session_release(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    \SDS\Core\CSRF::generate();   // forms on this page need the token stored
    $all = $_SESSION;
    if (isset($_SESSION['_flash']) && is_array($_SESSION['_flash'])) {
        foreach (['success', 'error', 'warning', 'info', '_old_input', '_old_formula'] as $k) {
            unset($_SESSION['_flash'][$k]);   // shown (or used) by this response
        }
        if ($_SESSION['_flash'] === []) {
            unset($_SESSION['_flash']);
        }
    }
    session_write_close();
    $_SESSION = $all;
}

function flash_messages(): string
{
    $types = ['success', 'error', 'warning', 'info'];
    $html  = '';

    foreach ($types as $type) {
        if (isset($_SESSION['_flash'][$type])) {
            $message  = $_SESSION['_flash'][$type];
            $bsClass  = ($type === 'error') ? 'danger' : $type;
            $escaped  = e($message);
            // Owner, 2026-12-16: only a success message fades out (app.js,
            // after 5 s); errors, warnings and notes stay until closed.
            $fade     = ($type === 'success') ? ' data-auto-dismiss' : '';
            $html    .= '<div class="alert alert-' . $bsClass . ' alert-dismissible fade show" role="alert"' . $fade . '>';
            $html    .= $escaped;
            $html    .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close" title="Close">&times;</button>';
            $html    .= '</div>';
            unset($_SESSION['_flash'][$type]);
        }
    }

    // NOTE: _old_input is deliberately NOT cleared here. This helper runs
    // from the layout header — i.e. before any form field calls old() —
    // so clearing it here wiped every redirect-back form in the app. It
    // is cleared once the outermost view() finishes rendering instead.

    return $html;
}

/* ------------------------------------------------------------------
 *  Formatting
 * ----------------------------------------------------------------*/

/**
 * Format a date/datetime string for display.
 *
 * @param string|null $date  Any strtotime-compatible value
 * @param string      $format  PHP date format
 * @return string
 */
function format_date(?string $date, string $format = 'm/d/Y'): string
{
    if ($date === null || $date === '' || $date === '0000-00-00' || $date === '0000-00-00 00:00:00') {
        return '';
    }
    $ts = strtotime($date);
    return $ts !== false ? date($format, $ts) : '';
}

/* ------------------------------------------------------------------
 *  Validation helpers
 * ----------------------------------------------------------------*/

/**
 * Validate a CAS Registry Number (format and checksum).
 *
 * CAS format: XXXXXXX-YY-Z  where the last digit Z is a check digit.
 * The check digit is the weighted sum of all other digits mod 10.
 *
 * @param string $cas  e.g. "7732-18-5"
 * @return bool
 */
function validate_cas(string $cas): bool
{
    $cas = trim($cas);

    // Must match the pattern: 2-7 digits, dash, 2 digits, dash, 1 digit
    if (!preg_match('/^(\d{2,7})-(\d{2})-(\d)$/', $cas, $m)) {
        return false;
    }

    // Extract the digits (excluding the check digit)
    $digits    = $m[1] . $m[2];       // All digits before the check digit
    $checkDigit = (int) $m[3];

    // Compute check digit: rightmost digit weight 1, next 2, etc.
    $sum    = 0;
    $weight = 1;
    for ($i = strlen($digits) - 1; $i >= 0; $i--) {
        $sum += (int) $digits[$i] * $weight;
        $weight++;
    }

    return ($sum % 10) === $checkDigit;
}

/**
 * Sanitise a filename for safe storage on the filesystem.
 */
function sanitize_filename(string $name): string
{
    // Remove path components
    $name = basename($name);

    // Replace non-alphanumeric characters (except dot, dash, underscore) with underscores
    $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', $name);

    // Collapse multiple underscores
    $name = preg_replace('/_+/', '_', $name);

    // Trim leading/trailing underscores/dots (prevent hidden files)
    $name = trim($name, '_.');

    // Fallback for empty result
    if ($name === '') {
        $name = 'unnamed_file';
    }

    return $name;
}

/**
 * Strip the pack extension from a product/alias code.
 * e.g. "ABC123-5G" → "ABC123", "XYZ" → "XYZ"
 */
function strip_pack_extension(string $code): string
{
    $pos = strpos($code, '-');
    return $pos !== false ? substr($code, 0, $pos) : $code;
}

/**
 * Language tag of an SDS file name (owner, 2026-10-22): none for English,
 * ESP / FRA / DEU for Spanish / French / German, else the code upper-cased.
 * e.g. "es" → "ESP", "EN" → ""
 */
function sds_language_tag(string $lang): string
{
    $lang = (string) preg_replace('/[^a-z]/', '', strtolower($lang));
    return match ($lang) {
        '', 'en' => '',
        'es'     => 'ESP',
        'fr'     => 'FRA',
        'de'     => 'DEU',
        default  => strtoupper($lang),
    };
}

/**
 * The language part of an SDS PDF name, placed after the version:
 * UVNG009_v3.pdf (English), UVNG009_v3_ESP.pdf (Spanish).
 * e.g. "es" → "_ESP", "en" → ""
 */
function sds_language_suffix(string $lang): string
{
    $tag = sds_language_tag($lang);
    return $tag === '' ? '' : '_' . $tag;
}

/* ------------------------------------------------------------------
 *  Auth convenience functions (permission-group based)
 * ----------------------------------------------------------------*/

/**
 * Return the current user's ID, or null if not logged in.
 */
function current_user_id(): ?int
{
    $user = $_SESSION['_user'] ?? null;
    return $user !== null ? (int) ($user['id'] ?? 0) ?: null : null;
}

/**
 * Is the current session user in an admin permission group?
 */
function is_admin(): bool
{
    return can_manage_users();
}

/**
 * Is the current user restricted to only the SDS Book?
 * Returns true if the user can read the SDS book but cannot read the dashboard.
 */
function is_sds_book_only(): bool
{
    $userId = current_user_id();
    if ($userId === null) {
        return false;
    }
    return \SDS\Services\PermissionService::canRead($userId, 'rm_sds_book')
        && !\SDS\Services\PermissionService::canRead($userId, 'dashboard');
}

/* ------------------------------------------------------------------
 *  Permission helpers (group-based)
 * ----------------------------------------------------------------*/

/**
 * Can the current user read (view) a given page?
 */
function can_read(string $pageKey): bool
{
    return \SDS\Services\PermissionService::canRead(current_user_id(), $pageKey);
}

/**
 * Can the current user edit on a given page?
 */
function can_edit(string $pageKey): bool
{
    return \SDS\Services\PermissionService::canEdit(current_user_id(), $pageKey);
}

/**
 * Can the current user delete on a given page?
 */
function can_delete(string $pageKey): bool
{
    return \SDS\Services\PermissionService::canDelete(current_user_id(), $pageKey);
}

/**
 * Can the current user manage users and groups?
 */
function can_manage_users(): bool
{
    return \SDS\Services\PermissionService::canManageUsersAndGroups();
}

/**
 * Resolve the PHP CLI binary path.
 *
 * PHP_BINARY points to php-fpm (or may be empty) when running under
 * FPM/CGI, so we probe common CLI paths and fall back to `which php`.
 */
function php_cli_binary(): string
{
    // If already running under CLI, PHP_BINARY is correct
    if (PHP_SAPI === 'cli' && PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
        return PHP_BINARY;
    }

    // Common CLI binary locations
    $candidates = [
        '/usr/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        '/usr/local/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    ];

    foreach ($candidates as $path) {
        if (is_executable($path)) {
            return $path;
        }
    }

    // Last resort: ask the shell
    $which = trim((string) @shell_exec('which php 2>/dev/null'));
    if ($which !== '' && is_executable($which)) {
        return $which;
    }

    // Absolute fallback
    return '/usr/bin/php';
}
