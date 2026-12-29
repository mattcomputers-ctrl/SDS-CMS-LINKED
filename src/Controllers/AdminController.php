<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Models\User;
use SDS\Services\AuditService;
use SDS\Services\BackupService;
use SDS\Services\CasElementFlagSeeder;
use SDS\Services\NetworkService;
use SDS\Services\PermissionService;
use SDS\Services\SARA313Service;
use SDS\Services\TSCAInventoryImporter;
use SDS\Services\TSCAService;
use SDS\Services\TrainingDataService;
use SDS\Services\FederalData\Connectors\PubChemConnector;
use SDS\Services\FederalData\Connectors\NIOSHConnector;

class AdminController
{
    /* ------------------------------------------------------------------
     *  Before filter — admin only
     * ----------------------------------------------------------------*/

    private function requireAdmin(): void
    {
        if (!can_manage_users()) {
            $this->sendForbidden();
        }
    }

    /**
     * Require a specific permission level on a page key.
     * Defaults to 'read' (any access). Pass 'full' for write operations.
     */
    private function requirePageAccess(string $pageKey, string $minLevel = 'read'): void
    {
        $userId = current_user_id();
        if ($minLevel === 'full') {
            if (!PermissionService::canEdit($userId, $pageKey)) {
                $this->sendForbidden();
            }
        } else {
            if (!PermissionService::canRead($userId, $pageKey)) {
                $this->sendForbidden();
            }
        }
    }

    private function sendForbidden(): never
    {
        http_response_code(403);
        $viewFile = dirname(__DIR__) . '/Views/errors/403.php';
        if (file_exists($viewFile)) {
            include $viewFile;
        } else {
            echo '<h1>403 — Forbidden</h1>';
        }
        exit;
    }

    /* ------------------------------------------------------------------
     *  Users
     * ----------------------------------------------------------------*/

    public function users(): void
    {
        $this->requireAdmin();

        $filters = [
            'search'   => $_GET['search'] ?? '',
            'page'     => (int) ($_GET['page'] ?? 1),
            'per_page' => 25,
        ];

        $items = User::all($filters);
        $total = User::count($filters);

        view('admin/users', [
            'pageTitle' => 'Manage Users',
            'items'     => $items,
            'total'     => $total,
            'filters'   => $filters,
            'pages'     => (int) ceil($total / $filters['per_page']),
        ]);
    }

    public function createUser(): void
    {
        $this->requireAdmin();

        $allGroups = PermissionService::allGroups();

        view('admin/user-form', [
            'pageTitle'    => 'Create User',
            'item'         => null,
            'mode'         => 'create',
            'allGroups'    => $allGroups,
            'userGroupId'  => null,
        ]);
    }

    public function storeUser(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        try {
            $id = User::create($_POST);

            // Save permission group assignment
            $groupId = $_POST['group_id'] ?? '';
            if ($groupId !== '') {
                PermissionService::setUserGroups($id, [(int) $groupId]);
            }

            AuditService::log('user', $id, 'create', ['username' => $_POST['username'] ?? '']);
            $_SESSION['_flash']['success'] = 'User created successfully.';
            redirect('/admin/users');
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/users/create');
        }
    }

    public function editUser(string $id): void
    {
        $this->requireAdmin();

        $item = User::findById((int) $id);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'User not found.';
            redirect('/admin/users');
        }

        $allGroups = PermissionService::allGroups();
        $userGroups = PermissionService::getUserGroups((int) $id);
        $userGroupId = !empty($userGroups) ? (int) $userGroups[0]['id'] : null;

        view('admin/user-form', [
            'pageTitle'    => 'Edit User: ' . $item['username'],
            'item'         => $item,
            'mode'         => 'edit',
            'allGroups'    => $allGroups,
            'userGroupId'  => $userGroupId,
        ]);
    }

    public function updateUser(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        try {
            User::updateUser((int) $id, $_POST);

            // Save permission group assignment
            $groupId = $_POST['group_id'] ?? '';
            if ($groupId !== '') {
                PermissionService::setUserGroups((int) $id, [(int) $groupId]);
            }

            AuditService::log('user', $id, 'update');
            $_SESSION['_flash']['success'] = 'User updated.';
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
        }

        redirect('/admin/users/' . $id . '/edit');
    }

    /* ------------------------------------------------------------------
     *  Permission Groups
     * ----------------------------------------------------------------*/

    public function groups(): void
    {
        $this->requireAdmin();

        $groups = PermissionService::allGroups();

        view('admin/groups', [
            'pageTitle' => 'Permission Groups',
            'groups'    => $groups,
        ]);
    }

    public function createGroup(): void
    {
        $this->requireAdmin();

        view('admin/group-form', [
            'pageTitle' => 'Create Permission Group',
            'group'     => null,
            'mode'      => 'create',
            'pageKeys'  => PermissionService::PAGE_KEYS,
            'accessLevels' => PermissionService::ACCESS_LEVELS,
        ]);
    }

    public function storeGroup(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $name        = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $isAdmin     = !empty($_POST['is_admin']);
        $permissions = $_POST['permissions'] ?? [];

        if ($name === '') {
            $_SESSION['_flash']['error'] = 'Group name is required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/groups/create');
        }

        try {
            $id = PermissionService::createGroup($name, $description, $isAdmin, $permissions);
            AuditService::log('permission_group', $id, 'create', ['name' => $name]);
            $_SESSION['_flash']['success'] = 'Permission group created.';
            redirect('/admin/groups');
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/groups/create');
        }
    }

    public function editGroup(string $id): void
    {
        $this->requireAdmin();

        $group = PermissionService::findGroup((int) $id);
        if ($group === null) {
            $_SESSION['_flash']['error'] = 'Group not found.';
            redirect('/admin/groups');
        }

        view('admin/group-form', [
            'pageTitle'    => 'Edit Group: ' . $group['name'],
            'group'        => $group,
            'mode'         => 'edit',
            'pageKeys'     => PermissionService::PAGE_KEYS,
            'accessLevels' => PermissionService::ACCESS_LEVELS,
        ]);
    }

    public function updateGroup(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $name        = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $isAdmin     = !empty($_POST['is_admin']);
        $permissions = $_POST['permissions'] ?? [];

        if ($name === '') {
            $_SESSION['_flash']['error'] = 'Group name is required.';
            redirect('/admin/groups/' . $id . '/edit');
        }

        try {
            PermissionService::updateGroup((int) $id, $name, $description, $isAdmin, $permissions);
            AuditService::log('permission_group', $id, 'update', ['name' => $name]);
            $_SESSION['_flash']['success'] = 'Permission group updated.';
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
        }

        redirect('/admin/groups/' . $id . '/edit');
    }

    public function deleteGroup(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $group = PermissionService::findGroup((int) $id);
        if ($group === null) {
            $_SESSION['_flash']['error'] = 'Group not found.';
            redirect('/admin/groups');
        }

        try {
            PermissionService::deleteGroup((int) $id);
            AuditService::log('permission_group', $id, 'delete', ['name' => $group['name']]);
            $_SESSION['_flash']['success'] = 'Permission group deleted.';
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
        }

        redirect('/admin/groups');
    }

    /* ------------------------------------------------------------------
     *  Settings
     * ----------------------------------------------------------------*/

    public function settings(): void
    {
        $this->requireAdmin();

        $db = Database::getInstance();
        $rows = $db->fetchAll("SELECT `key`, `value` FROM settings ORDER BY `key`");
        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['key']] = $row['value'];
        }

        // Resolve inhalation-only CAS names from prop65_list
        $inhalationCasNames = [];
        $casSetting = $settings['sds.inhalation_only_cas'] ?? "1333-86-4\n13463-67-7";
        $casLines = array_filter(array_map('trim', explode("\n", $casSetting)));
        foreach ($casLines as $line) {
            if ($line === '' || str_starts_with($line, '#')) continue;
            // Support legacy "CAS | Name" format — extract just the CAS
            $cas = trim(explode('|', $line, 2)[0]);
            if ($cas === '') continue;
            $p65 = $db->fetch("SELECT chemical_name FROM prop65_list WHERE cas_number = ?", [$cas]);
            $inhalationCasNames[$cas] = $p65 ? $p65['chemical_name'] : '(not in Prop 65 list)';
        }

        // Audit #34: per-language disclaimer textareas + built-in default as placeholder
        $disclaimerLangs = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        if (!is_array($disclaimerLangs) || $disclaimerLangs === []) {
            $disclaimerLangs = ['en'];
        }
        $disclaimerDefaults = [];
        foreach ($disclaimerLangs as $lang) {
            $disclaimerDefaults[$lang] = (new \SDS\Services\TranslationService((string) $lang))->get('section16.disclaimer');
        }

        // Pack extension list (migration 074) and the final code parts in use
        // that are not on it, so a missing pack size shows up (one query each
        // over aliases, finished goods and resale raw materials).
        \SDS\Services\PackExtensions::resetCache();
        $packList     = \SDS\Services\PackExtensions::list($db);
        $packUnlisted = \SDS\Services\PackExtensions::unlistedSuffixesInUse($db, $packList);
        // A list whose save waits for confirmation (saveSettings()), shown once.
        $packPending  = $_SESSION['pack_extensions_pending'] ?? null;
        unset($_SESSION['pack_extensions_pending']);

        view('admin/settings', [
            'pageTitle' => 'System Settings',
            'settings'  => $settings,
            'inhalationCasNames' => $inhalationCasNames,
            'disclaimerLangs'    => $disclaimerLangs,
            'disclaimerDefaults' => $disclaimerDefaults,
            'packList'           => $packList,
            'packUnlisted'       => $packUnlisted,
            'packPending'        => is_array($packPending) ? $packPending : null,
        ]);
    }

    public function saveSettings(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $db = Database::getInstance();

        // Audit #2 — refuse the save (nothing written, no logo touched) when
        // the company emergency phone would be blanked: it prints in Section 1
        // of every standard SDS and every publish path is gated on it.
        if (array_key_exists('company__emergency_phone', $_POST)
            && trim((string) $_POST['company__emergency_phone']) === '') {
            $_SESSION['_flash']['error'] = 'Settings not saved: Emergency Phone is required. 29 CFR 1910.1200 Appendix D (Section 1(d)) requires an emergency phone number in Section 1 of every SDS.';
            redirect('/admin/settings');
            return;
        }

        // Audit #69 — the missing-data threshold is a percentage from 0.01 to 100.
        // A blank field used to save as 0 %, which blocked every constituent with
        // no federal data regardless of its concentration.
        if (array_key_exists('sds__missing_threshold_pct', $_POST)) {
            $thresholdError = \SDS\Services\SDSReadinessService::missingThresholdInputError((string) $_POST['sds__missing_threshold_pct']);
            if ($thresholdError !== null) {
                $_SESSION['_flash']['error'] = 'Settings not saved: ' . $thresholdError;
                redirect('/admin/settings');
                return;
            }
            $_POST['sds__missing_threshold_pct'] = trim((string) $_POST['sds__missing_threshold_pct']);
        }

        // A11 — water-based threshold (% water CAS 7732-18-5 in the formula), 1 to 100.
        if (array_key_exists('sds__water_based_threshold_pct', $_POST)) {
            $wbError = \SDS\Services\WaterBasedRule::thresholdInputError((string) $_POST['sds__water_based_threshold_pct']);
            if ($wbError !== null) {
                $_SESSION['_flash']['error'] = 'Settings not saved: ' . $wbError;
                redirect('/admin/settings');
                return;
            }
            $_POST['sds__water_based_threshold_pct'] = trim((string) $_POST['sds__water_based_threshold_pct']);
        }

        // Pack extensions (owner, 2026-12-17): the whole list is checked before
        // anything is saved; a bad entry refuses the save. Stored one per line,
        // upper case, with a hyphen in front.
        $packNew    = null;
        $packBefore = null;
        if (array_key_exists('sds__pack_extensions', $_POST)) {
            try {
                $packNew = \SDS\Services\PackExtensions::parse((string) $_POST['sds__pack_extensions']);
            } catch (\InvalidArgumentException $e) {
                $_SESSION['_flash']['error'] = 'Settings not saved: ' . $e->getMessage();
                redirect('/admin/settings');
                return;
            }
            $_POST['sds__pack_extensions'] = \SDS\Services\PackExtensions::toText($packNew);
            \SDS\Services\PackExtensions::resetCache();
            $packBefore = \SDS\Services\PackExtensions::list($db);

            // A change that makes many aliases print another code (or empties
            // the list) is saved only once confirmed: every one of them gets a
            // new SDS version. Counted first, nothing written (dry run).
            if ($packNew !== $packBefore) {
                try {
                    $packChanged = \SDS\Services\PackExtensions::refreshAliasBases($db, $packNew, true)['changed'];
                } catch (\Throwable $e) {
                    $packChanged = null;   // cannot count (before migration 074): no confirmation asked
                }
                $packConfirmed = isset($_POST['pack_extensions_confirm']) ? (int) $_POST['pack_extensions_confirm'] : null;
                if ($packChanged !== null && self::packChangeNeedsConfirm($packBefore, $packNew, $packChanged, $packConfirmed)) {
                    $_SESSION['_flash']['error'] = 'Settings not saved: ' . self::packConfirmMessage($packNew, $packChanged);
                    $_SESSION['pack_extensions_pending'] = [
                        'text'    => \SDS\Services\PackExtensions::toText($packNew),
                        'changed' => $packChanged,
                    ];
                    redirect('/admin/settings');
                    return;
                }
            }
        }
        unset($_POST['pack_extensions_confirm']);

        // Audit #58 — snapshot before saving, to offer an SDS bump when a setting
        // that prints on every sheet changes (end of this method).
        $settingsBefore = self::settingsSnapshot($db);

        // Handle logo removal
        if (!empty($_POST['remove_logo'])) {
            $currentLogo = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.logo_path'");
            if ($currentLogo && $currentLogo['value']) {
                $absPath = \SDS\Core\App::basePath() . '/public' . $currentLogo['value'];
                if (file_exists($absPath)) {
                    unlink($absPath);
                }
            }
            $this->saveSetting($db, 'company.logo_path', '');
        }

        // Handle logo upload
        if (!empty($_FILES['company_logo']['tmp_name']) && $_FILES['company_logo']['error'] === UPLOAD_ERR_OK) {
            $logoError = $this->processLogoUpload($db);
            if ($logoError !== null) {
                $_SESSION['_flash']['error'] = $logoError;
                redirect('/admin/settings');
                return;
            }
        }

        // Handle login logo removal
        if (!empty($_POST['remove_login_logo'])) {
            $currentLogin = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'login.logo_path'");
            if ($currentLogin && $currentLogin['value']) {
                $absPath = \SDS\Core\App::basePath() . '/public' . $currentLogin['value'];
                if (file_exists($absPath)) {
                    unlink($absPath);
                }
            }
            $this->saveSetting($db, 'login.logo_path', '');
        }

        // Handle login logo upload
        if (!empty($_FILES['login_logo']['tmp_name']) && $_FILES['login_logo']['error'] === UPLOAD_ERR_OK) {
            $loginLogoError = $this->processImageUpload($db, 'login_logo', 'login-logo', 'login.logo_path');
            if ($loginLogoError !== null) {
                $_SESSION['_flash']['error'] = $loginLogoError;
                redirect('/admin/settings');
                return;
            }
        }

        // Save all text settings
        // Form field names use '__' (double underscore) as separator instead of '.'
        // because PHP converts dots in POST field names to underscores.
        foreach ($_POST as $key => $value) {
            if (in_array($key, ['_csrf_token', 'remove_logo', 'remove_login_logo', 'pack_extensions_confirm'], true)) {
                continue;
            }
            $key = preg_replace('/[^a-zA-Z0-9_.\[\]]/', '', $key);
            $key = rtrim($key, '[]');
            if ($key === '') {
                continue;
            }
            // Convert double-underscore separator back to dot for DB storage
            $key = str_replace('__', '.', $key);

            if (is_array($value)) {
                if ($key === 'cms_sync.active_hours') {
                    $value = implode(',', array_map('intval', $value));
                } else {
                    continue;
                }
            }

            $this->saveSetting($db, $key, $value);
        }

        // If no active hours checkboxes were checked, save empty string
        if (!isset($_POST['cms_sync__active_hours'])) {
            $this->saveSetting($db, 'cms_sync.active_hours', '');
        }

        // The run minute lives in the system crontab, not in the schedule
        // gate inside cron/cms-sync.php — rewrite the crontab line so the
        // job actually fires at the chosen minute.
        $crontabWarning = null;
        if (isset($_POST['cms_sync__run_minute']) && ctype_digit(trim((string) $_POST['cms_sync__run_minute']))) {
            $crontabWarning = $this->syncCmsCrontabMinute((int) trim((string) $_POST['cms_sync__run_minute']));
        }

        // A changed pack extension list: every alias's code without its pack
        // size (aliases.customer_code_base) is worked out again, so alias
        // groups, printed codes and file names follow the new list.
        $packNote = null;
        if ($packNew !== null && $packNew !== $packBefore) {
            \SDS\Services\PackExtensions::resetCache();
            try {
                $refresh  = \SDS\Services\PackExtensions::refreshAliasBases($db, $packNew);
                $packNote = self::packExtensionsSavedNote($refresh['changed']);
            } catch (\Throwable $e) {
                $crontabWarning = trim(($crontabWarning ?? '') . ' The pack extension list was saved, but the aliases were not updated: '
                    . $e->getMessage() . ' Run scripts/refresh-alias-code-bases.php on the server.');
            }
            AuditService::log('settings', 'pack_extensions', 'update', [
                'before' => $packBefore,
                'after'  => $packNew,
                'aliases_changed' => $refresh['changed'] ?? null,
            ]);
        }

        AuditService::log('settings', 'global', 'update');
        if ($crontabWarning !== null) {
            $_SESSION['_flash']['error'] = $crontabWarning;
        } else {
            $_SESSION['_flash']['success'] = 'Settings saved.';
        }
        if ($packNote !== null) {
            $_SESSION['_flash']['info'] = $packNote;
        }
        $changedSheetSettings = \SDS\Services\SheetContentSettings::changedKeys($settingsBefore, self::settingsSnapshot($db));
        if ($changedSheetSettings !== []) {
            $_SESSION['_flash']['warning'] = 'You changed settings that print on every SDS ('
                . implode(', ', $changedSheetSettings) . '). Published SDSs keep the old text until they are republished: '
                . 'to reissue them, click "Bump ALL unblocked SDSs" under Maintenance below, then run Bulk SDS Publish.';
        }
        redirect('/admin/settings');
    }

    /** A pack extension change above this many aliases is saved only once confirmed. */
    public const PACK_CONFIRM_ALIASES = 100;

    /**
     * Pure: whether saving the pack extension list $new (was $before) needs
     * the admin to confirm first: it empties the list, or more than
     * PACK_CONFIRM_ALIASES aliases would print a different code ($changed,
     * from a dry run). Each of them gets a new SDS version, and a list
     * cleared by mistake would put pack sizes back on the SDSs. Confirmed
     * when the form sends back the same count ($confirmed) the admin was
     * shown; a different count (the aliases changed since) asks again.
     *
     * @param list<string> $before
     * @param list<string> $new
     */
    public static function packChangeNeedsConfirm(array $before, array $new, int $changed, ?int $confirmed): bool
    {
        if ($new === $before) {
            return false;
        }
        $big = ($new === [] && $before !== []) || $changed > self::PACK_CONFIRM_ALIASES;
        return $big && $confirmed !== $changed;
    }

    /** The message when packChangeNeedsConfirm() refuses the save. */
    public static function packConfirmMessage(array $new, int $changed): string
    {
        return ($new === [] ? 'the pack extension list is empty, so no code would have its pack size left off. ' : '')
            . 'With this list ' . $changed . ($changed === 1 ? ' alias prints' : ' aliases print') . ' a different product code,'
            . ' and each of their SDSs gets a new version. If that is what you want, tick "Yes, save this list" under Pack extensions and save again.';
    }

    /**
     * The note shown after the pack extension list changed: how many aliases
     * now print another code, and what happens to their SDSs.
     */
    public static function packExtensionsSavedNote(int $changed): string
    {
        if ($changed === 0) {
            return 'Pack extensions saved. No alias prints a different code with the new list.';
        }
        return 'Pack extensions saved. ' . $changed . ($changed === 1 ? ' alias now prints' : ' aliases now print')
            . ' a different product code. Bulk SDS Publish gives their SDSs a new version on its next run,'
            . ' and an SDS is published again before it is sent if it still shows the old code.'
            . ' Finished good and resale SDSs show the new code from their next version.';
    }

    /**
     * Rewrite this user's crontab so the cms-sync entry fires at the
     * given minute past the hour. The schedule gate inside the script
     * only decides IF a fired run proceeds (frequency, active hours) —
     * WHEN it fires is purely the crontab's minute field, which used to
     * be hardcoded to 7 by the installer.
     *
     * Returns a warning message on failure, or null on success.
     */
    private function syncCmsCrontabMinute(int $minute): ?string
    {
        $minute   = max(0, min(59, $minute));
        $basePath = \SDS\Core\App::basePath();
        $newLine  = "{$minute} * * * * cd {$basePath} && /usr/bin/php cron/cms-sync.php >> storage/logs/cms-sync.log 2>&1";
        $manualHint = "To set it manually run: crontab -u www-data -e and change the cms-sync line to: {$newLine}";

        $lines = [];
        exec('crontab -l 2>/dev/null', $lines);

        // Already at the right minute — nothing to do.
        foreach ($lines as $line) {
            if (str_contains($line, 'cron/cms-sync.php') && preg_match('/^\s*' . $minute . '\s+\*/', $line)) {
                return null;
            }
        }

        $kept = [];
        foreach ($lines as $line) {
            if (str_contains($line, 'cron/cms-sync.php') || str_contains($line, '# CMS Sync:')) {
                continue;
            }
            $kept[] = $line;
        }
        $kept[] = '# CMS Sync: import items, formulas, aliases, shipments from CMS (hourly)';
        $kept[] = $newLine;

        $tmp = tempnam(sys_get_temp_dir(), 'cron');
        if ($tmp === false || file_put_contents($tmp, implode("\n", $kept) . "\n") === false) {
            return 'Settings saved, but the cron schedule could not be written to a temp file. ' . $manualHint;
        }

        $rc = 1;
        $out = [];
        exec('crontab ' . escapeshellarg($tmp) . ' 2>&1', $out, $rc);
        @unlink($tmp);

        if ($rc !== 0) {
            return 'Settings saved, but updating the system crontab failed ('
                . trim(implode(' ', $out)) . '). The sync will keep firing at the old minute. ' . $manualHint;
        }

        // Verify the line landed.
        $verify = [];
        exec('crontab -l 2>/dev/null', $verify);
        foreach ($verify as $line) {
            if (str_contains($line, 'cron/cms-sync.php') && preg_match('/^\s*' . $minute . '\s+\*/', $line)) {
                return null;
            }
        }

        return 'Settings saved, but the crontab update could not be verified. ' . $manualHint;
    }

    /**
     * AJAX: bump all SDSs containing inhalation-only CAS numbers.
     */
    public function bumpInhalationCas(): void
    {
        $this->requireAdmin();

        header('Content-Type: application/json');
        $input = json_decode(file_get_contents('php://input'), true);
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!CSRF::validate($csrfToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
            return;
        }

        $casText = trim($input['cas_list'] ?? '');
        if ($casText === '') {
            echo json_encode(['success' => false, 'message' => 'No CAS numbers provided.']);
            return;
        }

        $casList = [];
        foreach (explode("\n", $casText) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            $cas = trim(explode('|', $line, 2)[0]);
            if ($cas !== '') {
                $casList[] = $cas;
            }
        }

        if (empty($casList)) {
            echo json_encode(['success' => false, 'message' => 'No valid CAS numbers found.']);
            return;
        }

        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCasMany($casList);

        AuditService::log('settings', 'inhalation_only_cas', 'bump', [
            'cas_list' => $casList,
            'raw_materials_bumped' => $bumped,
        ]);

        $casCount = count($casList);
        $msg = "Bumped {$bumped} raw material(s) across {$casCount} CAS number(s). Affected SDSs will regenerate on next bulk publish.";
        echo json_encode(['success' => true, 'message' => $msg, 'bumped' => $bumped]);
    }

    /**
     * Bump every raw material so all unblocked finished goods are marked
     * stale and get regenerated at the next Bulk SDS Publish.
     *
     * Blocked finished goods (those with a raw material that has never been
     * user-reviewed) stay blocked and are skipped by bulk publish's own
     * eligibility gate, so this only causes unblocked FGs to republish.
     */
    public function bumpAllUnblockedSds(): void
    {
        $this->requireAdmin();

        header('Content-Type: application/json');
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!CSRF::validate($csrfToken)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Invalid CSRF token.']);
            return;
        }

        $db = Database::getInstance();

        // Bump the upstream timestamp on every raw material. Bulk publish's
        // staleness check (published_at vs MAX upstream updated_at) then sees
        // every unblocked FG as stale; blocked FGs remain blocked regardless.
        $bumped = $db->query("UPDATE raw_materials SET updated_at = UTC_TIMESTAMP()")->rowCount();

        // Best-effort count of how many FGs will actually be regenerated.
        $eligibleCount = null;
        try {
            $result = BulkPublishController::computeEligibleFinishedGoods($db);
            $eligibleCount = count($result['eligible'] ?? []);
        } catch (\Throwable $e) {
            // Non-fatal — the bump already succeeded.
        }

        AuditService::log('settings', 'bump_all_unblocked_sds', 'bump', [
            'raw_materials_bumped' => $bumped,
            'eligible_fg'          => $eligibleCount,
        ]);

        $countPart = $eligibleCount !== null
            ? "{$eligibleCount} unblocked finished good(s) will be regenerated"
            : 'All unblocked finished goods will be regenerated';
        $msg = "Bumped {$bumped} raw material(s). {$countPart} at the next Bulk SDS Publish — "
             . 'expect it to take a long time to complete, likely several hours.';
        echo json_encode(['success' => true, 'message' => $msg, 'eligible' => $eligibleCount]);
    }

    /* ------------------------------------------------------------------
     *  Product Families (SDS content audit #3) — Settings > Product Families
     *  Admin-only like settings(): /admin/* is gated in AuthMiddleware and
     *  requireAdmin() below. No PAGE_KEYS entry (same as Settings).
     * ----------------------------------------------------------------*/

    /** Languages for the per-language default text (config sds.supported_languages). */
    private function familyLanguages(): array
    {
        $langs = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        return (is_array($langs) && $langs !== []) ? array_map('strval', $langs) : ['en'];
    }

    public function productFamilies(): void
    {
        $this->requireAdmin();
        $families = \SDS\Models\ProductFamily::all(false);
        $usage    = \SDS\Models\ProductFamily::usageCounts();
        $pending  = null;
        try {
            $pending = \SDS\Services\FamilyResolver::recompute(false)['counts'];
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Could not compute pending family changes: ' . $e->getMessage();
        }
        $legacyManual = 0;
        try {
            $legacyManual = count(\SDS\Services\FamilyResolver::legacyManualFinishedGoodIds(\SDS\Core\Database::getInstance()));
        } catch (\Throwable $e) {
            // non-fatal: the button is simply hidden
        }
        view('admin/product-families', [
            'pageTitle'    => 'Product Families',
            'families'     => $families,
            'usage'        => $usage,
            'pending'      => $pending,
            'legacyManual' => $legacyManual,
        ]);
    }

    public function createProductFamily(): void
    {
        $this->requireAdmin();
        view('admin/product-family-form', [
            'pageTitle' => 'Add Product Family',
            'item'      => null,
            'mode'      => 'create',
            'langs'     => $this->familyLanguages(),
            'defaults'  => $this->familyTranslationDefaults(),
            'rules'     => [],
            'usage'     => null,
            'waterThreshold' => \SDS\Services\WaterBasedRule::threshold(), // A11
        ]);
    }

    public function storeProductFamily(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $data = $this->collectProductFamilyInput();
        try {
            $id = \SDS\Models\ProductFamily::create($data);
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error']      = $e->getMessage();
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/product-families/create');
        }
        AuditService::log('product_family', $id, 'create', $data);
        $_SESSION['_flash']['success'] = 'Product family created. Add rules below, then Recompute to assign items.';
        redirect('/admin/product-families/' . $id . '/edit');
    }

    public function editProductFamily(string $id): void
    {
        $this->requireAdmin();
        $item = \SDS\Models\ProductFamily::findById((int) $id);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Product family not found.';
            redirect('/admin/product-families');
        }
        view('admin/product-family-form', [
            'pageTitle' => 'Edit Product Family: ' . $item['name'],
            'item'      => $item,
            'mode'      => 'edit',
            'langs'     => $this->familyLanguages(),
            'defaults'  => $this->familyTranslationDefaults(),
            'rules'     => \SDS\Models\ProductFamily::rules((int) $id),
            'usage'     => \SDS\Models\ProductFamily::usageCounts()[(int) $id] ?? null,
            'waterThreshold' => \SDS\Services\WaterBasedRule::threshold(), // A11
        ]);
    }

    public function updateProductFamily(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $item = \SDS\Models\ProductFamily::findById((int) $id);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Product family not found.';
            redirect('/admin/product-families');
        }
        $data = $this->collectProductFamilyInput();
        try {
            \SDS\Models\ProductFamily::update((int) $id, $data);
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error']      = $e->getMessage();
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/product-families/' . (int) $id . '/edit');
        }
        // A11: the stored row after the save (normalised profile) for the audit diff and the bump decision.
        $after = \SDS\Models\ProductFamily::findById((int) $id) ?? $item;
        AuditService::log('product_family', (int) $id, 'update', AuditService::diff($item, [
            'name'                 => $data['name'],
            'is_uv'                => $data['is_uv'],
            'is_active'            => $data['is_active'],
            'sort_order'           => $data['sort_order'],
            'recommended_use_json' => \SDS\Models\ProductFamily::encodeLangJson($data['recommended_use']),
            'restrictions_json'    => \SDS\Models\ProductFamily::encodeLangJson($data['restrictions']),
            'storage_temp_min_c'     => $after['storage_temp_min_c'] ?? null,
            'storage_temp_max_c'     => $after['storage_temp_max_c'] ?? null,
            'water_based'            => $after['water_based'] ?? 'auto',
            'default_physical_state' => $after['default_physical_state'] ?? null,
            'ph_min'                 => $after['ph_min'] ?? null,
            'ph_max'                 => $after['ph_max'] ?? null,
        ]));

        $msg = 'Product family updated.';
        // Default text, UV/LED flag or name changed -> the printed sheet of every item
        // resolved to this family changes (Section 1 text / family name, which Section
        // 14 also keyword-matches; the UV flag drives the UV rule pack and the Section
        // 10 UV condition). None of these alter RESOLUTION, so the recompute diff never
        // flags them: bump / flag here (count was shown on the form before Save).
        $textChanged = \SDS\Models\ProductFamily::encodeLangJson($data['recommended_use']) !== ($item['recommended_use_json'] ?? null)
            || \SDS\Models\ProductFamily::encodeLangJson($data['restrictions']) !== ($item['restrictions_json'] ?? null);
        $uvChanged     = (int) ($item['is_uv'] ?? 0) !== (int) $data['is_uv'];
        $nameChanged   = (string) ($item['name'] ?? '') !== (string) $data['name'];
        $activeChanged = (int) ($item['is_active'] ?? 1) !== (int) $data['is_active'];
        // A11: the SDS profile prints (Sections 6-10, 14 physical state; freezing; storage; pH), so a change bumps like default text.
        $profileChanged = \SDS\Models\ProductFamily::profile($item) !== \SDS\Models\ProductFamily::profile($after);
        if ($textChanged || $uvChanged || $nameChanged || $activeChanged || $profileChanged) {
            $what = implode(' / ', array_keys(array_filter(['default text' => $textChanged, 'UV/LED flag' => $uvChanged, 'name' => $nameChanged, 'active flag' => $activeChanged, 'SDS profile' => $profileChanged])));
            $f = \SDS\Services\FamilyResolver::flagFamilyTextChange((int) $id, current_user_id(), 'Product family "' . $data['name'] . '" ' . $what . ' changed');
            $msg .= self::bumpedTail($f['bumped_rms']) . self::queuedTail($f['queued']);
        }
        if ($activeChanged) {
            // Audit #61 / Q13: an inactive family never drives Section 1 text or
            // the UV flag (SDSGenerator::familyFields); FamilyResolver ignores its
            // rules, content shares and manual picks. Re-resolve now (members were
            // flagged above, before they move) so stored families match the sheets.
            $r = \SDS\Services\FamilyResolver::recompute(true, current_user_id(), 'Product family "' . $data['name'] . '" ' . ((int) $data['is_active'] === 1 ? 'activated' : 'deactivated'));
            $msg .= \SDS\Services\FamilyResolver::summaryLine($r);
        } else {
            // A rename shows the legacy fg.family name sync as pending; that write is metadata-only.
            $msg .= $this->pendingFamilyTail();
        }
        $_SESSION['_flash']['success'] = $msg;
        redirect('/admin/product-families/' . (int) $id . '/edit');
    }

    public function deleteProductFamily(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $item = \SDS\Models\ProductFamily::findById((int) $id);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Product family not found.';
            redirect('/admin/product-families');
        }
        // Capture the rule / content members BEFORE the delete: the FK (ON DELETE SET
        // NULL) nulls their family_id first, so the recompute below sees old = new =
        // NULL and would write them as metadata only (updated_at = updated_at) —
        // yet their Section 1 family text / UV flag leave the sheet on the next
        // generation. Bump and flag them explicitly, after the delete succeeds (a
        // delete refused for manual overrides must bump nothing).
        $db    = \SDS\Core\Database::getInstance();
        $rmIds = array_map(static fn(array $r): int => (int) $r['id'], $db->fetchAll('SELECT id FROM raw_materials WHERE family_id = ?', [(int) $id]));
        $fgIds = array_map(static fn(array $r): int => (int) $r['id'], $db->fetchAll('SELECT id FROM finished_goods WHERE family_id = ?', [(int) $id]));
        try {
            \SDS\Models\ProductFamily::delete((int) $id);
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
            redirect('/admin/product-families');
        }
        AuditService::log('product_family', (int) $id, 'delete', ['name' => $item['name']]);
        $reason = 'Product family "' . $item['name'] . '" deleted';
        // Rule/content references were released by the FK (SET NULL): re-resolve now.
        $r = \SDS\Services\FamilyResolver::recompute(true, current_user_id(), $reason);
        if ($rmIds !== []) {
            // Content change (family text / UV flag gone): the bulk-publish staleness signal.
            $db->query('UPDATE raw_materials SET updated_at = UTC_TIMESTAMP() WHERE id IN (' . implode(',', array_fill(0, count($rmIds), '?')) . ')', $rmIds);
        }
        $f = \SDS\Services\FamilyResolver::flagFinishedGoods($fgIds, current_user_id(), $reason);
        $r['bumped_rms'] = ($r['bumped_rms'] ?? 0) + count($rmIds) + $f['bumped_rms'];
        $r['queued']     = ($r['queued'] ?? 0) + $f['queued'];
        $_SESSION['_flash']['success'] = 'Product family "' . $item['name'] . '" deleted.' . \SDS\Services\FamilyResolver::summaryLine($r)
            . self::bumpedTail(count($rmIds) + $f['bumped_rms']) . self::queuedTail($f['queued']);
        redirect('/admin/product-families');
    }

    public function storeProductFamilyRule(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $item = \SDS\Models\ProductFamily::findById((int) $id);
        if ($item === null) {
            $_SESSION['_flash']['error'] = 'Product family not found.';
            redirect('/admin/product-families');
        }
        try {
            $ruleId = \SDS\Models\ProductFamily::addRule(
                (int) $id,
                (string) ($_POST['rule_type'] ?? ''),
                (string) ($_POST['pattern'] ?? ''),
                (string) ($_POST['applies_to'] ?? 'both'),
                current_user_id()
            );
            AuditService::log('product_family_rule', $ruleId, 'create', ['family_id' => (int) $id, 'rule_type' => $_POST['rule_type'] ?? '', 'pattern' => $_POST['pattern'] ?? '', 'applies_to' => $_POST['applies_to'] ?? '']);
            $_SESSION['_flash']['success'] = 'Rule added.' . $this->pendingFamilyTail();
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
        }
        redirect('/admin/product-families/' . (int) $id . '/edit');
    }

    public function deleteProductFamilyRule(string $id, string $rule_id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $n = \SDS\Models\ProductFamily::deleteRule((int) $id, (int) $rule_id);
        if ($n > 0) {
            AuditService::log('product_family_rule', (int) $rule_id, 'delete', ['family_id' => (int) $id]);
            $_SESSION['_flash']['success'] = 'Rule removed.' . $this->pendingFamilyTail();
        } else {
            $_SESSION['_flash']['error'] = 'Rule not found.';
        }
        redirect('/admin/product-families/' . (int) $id . '/edit');
    }

    /** GET /admin/product-families/recompute — preview every item whose family would change. */
    public function recomputeProductFamilies(): void
    {
        $this->requireAdmin();
        $r = \SDS\Services\FamilyResolver::recompute(false);
        view('admin/product-families-recompute', [
            'pageTitle' => 'Product Families — Recompute',
            'result'    => $r,
        ]);
    }

    /** POST /admin/product-families/recompute — apply the preview. */
    public function applyProductFamilies(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $r = \SDS\Services\FamilyResolver::recompute(true, current_user_id(), 'Product family recompute (Settings > Product Families)');
        AuditService::log('product_family', 'recompute', 'apply', ['counts' => $r['counts'], 'bumped_rms' => $r['bumped_rms'], 'queued' => $r['queued']]);
        $_SESSION['_flash']['success'] = 'Recompute applied.' . \SDS\Services\FamilyResolver::summaryLine($r);
        redirect('/admin/product-families');
    }

    /**
     * POST /admin/product-families/reset-legacy-manual (audit #61 / Q13):
     * release every manual family link migration 053 created from the legacy
     * family name (FamilyResolver::legacyManualFinishedGoodIds) back to Auto
     * and re-resolve those products by rule / content. family_id is kept while
     * the source is cleared, so the scoped recompute writes only real
     * reassignments (flagged for republish) and source-only metadata.
     */
    public function resetLegacyFamilyPicks(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $db  = Database::getInstance();
        $ids = \SDS\Services\FamilyResolver::legacyManualFinishedGoodIds($db);
        if ($ids === []) {
            $_SESSION['_flash']['success'] = 'No legacy manual family picks left.';
            redirect('/admin/product-families');
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->query("UPDATE finished_goods SET family_source = NULL, updated_at = updated_at WHERE family_source = 'manual' AND id IN ({$ph})", $ids);
        $db->query("DELETE FROM fg_legacy_family_picks WHERE finished_good_id IN ({$ph})", $ids);   // Q13 snapshot (059): done
        $r = \SDS\Services\FamilyResolver::recompute(true, current_user_id(), 'Legacy manual family picks reset to Auto', ['raw_material_ids' => [], 'finished_good_ids' => $ids]);
        AuditService::log('product_family', 'reset_legacy_manual', 'apply', ['finished_good_ids' => $ids, 'counts' => $r['counts'], 'bumped_rms' => $r['bumped_rms'], 'queued' => $r['queued']]);
        $_SESSION['_flash']['success'] = 'Reset ' . count($ids) . ' legacy manual family pick(s) to Auto.' . \SDS\Services\FamilyResolver::summaryLine($r);
        redirect('/admin/product-families');
    }

    /** Validate + normalise the family form. Never fails (model validates name/dup). */
    private function collectProductFamilyInput(): array
    {
        $rec = [];
        $res = [];
        foreach ($this->familyLanguages() as $lang) {
            $rec[$lang] = trim((string) ($_POST['recommended_use'][$lang] ?? ''));
            $res[$lang] = trim((string) ($_POST['restrictions'][$lang] ?? ''));
        }
        return [
            'name'            => trim((string) ($_POST['name'] ?? '')),
            'is_uv'           => !empty($_POST['is_uv']) ? 1 : 0,
            'is_active'       => !empty($_POST['is_active']) ? 1 : 0,
            'sort_order'      => (int) ($_POST['sort_order'] ?? 0),
            'recommended_use' => $rec,
            'restrictions'    => $res,
            // A11 SDS profile (raw strings; ProductFamily::normaliseProfileInput validates)
            'profile'         => [
                'storage_temp_min_c'     => (string) ($_POST['storage_temp_min_c'] ?? ''),
                'storage_temp_max_c'     => (string) ($_POST['storage_temp_max_c'] ?? ''),
                'water_based'            => (string) ($_POST['water_based'] ?? 'auto'),
                'default_physical_state' => (string) ($_POST['default_physical_state'] ?? ''),
                'ph_min'                 => (string) ($_POST['ph_min'] ?? ''),
                'ph_max'                 => (string) ($_POST['ph_max'] ?? ''),
            ],
        ];
    }

    /** Translation-file Section 1 defaults per language, shown as placeholders. */
    private function familyTranslationDefaults(): array
    {
        $out = [];
        foreach ($this->familyLanguages() as $lang) {
            $t = new \SDS\Services\TranslationService($lang);
            $out[$lang] = ['recommended_use' => $t->get('section1.recommended_use'), 'restrictions' => $t->get('section1.restrictions')];
        }
        return $out;
    }

    /** " N item(s) would change family — review and apply on Recompute." or ''. */
    private function pendingFamilyTail(): string
    {
        try {
            $c = \SDS\Services\FamilyResolver::recompute(false)['counts'];
            $n = (int) $c['rm_changed'] + (int) $c['fg_changed'];
            return $n > 0 ? " {$n} item(s) would change family — review and apply on Recompute." : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Upsert a single setting key/value.
     */
    /** Audit #58 — every settings row as key => value (string). */
    private static function settingsSnapshot(Database $db): array
    {
        $out = [];
        foreach ($db->fetchAll("SELECT `key`, `value` FROM settings") as $r) {
            $out[(string) $r['key']] = (string) ($r['value'] ?? '');
        }
        return $out;
    }

    private function saveSetting(Database $db, string $key, string $value): void
    {
        $existing = $db->fetch("SELECT `key` FROM settings WHERE `key` = ?", [$key]);
        if ($existing) {
            $db->update('settings', ['value' => $value], '`key` = ?', [$key]);
        } else {
            $db->insert('settings', ['key' => $key, 'value' => $value]);
        }
    }

    /**
     * Validate and save an uploaded company logo.
     *
     * @return string|null  Error message, or null on success.
     */
    private function processLogoUpload(Database $db): ?string
    {
        $file = $_FILES['company_logo'];

        // Validate size (2 MB max)
        if ($file['size'] > 2 * 1024 * 1024) {
            return 'Logo file is too large. Maximum size is 2 MB.';
        }

        // Validate MIME type
        $allowed = ['image/png', 'image/jpeg', 'image/gif'];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            return 'Invalid file type. Only PNG, JPG, and GIF are accepted.';
        }

        // Determine extension from MIME
        $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'];
        $ext = $extMap[$mime];

        // Delete previous logo if it exists
        $currentLogo = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.logo_path'");
        if ($currentLogo && $currentLogo['value']) {
            $oldPath = \SDS\Core\App::basePath() . '/public' . $currentLogo['value'];
            if (file_exists($oldPath)) {
                unlink($oldPath);
            }
        }

        // Save to public/uploads/
        $uploadDir = \SDS\Core\App::basePath() . '/public/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = 'company-logo.' . $ext;
        $destPath = $uploadDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return 'Failed to save the uploaded file.';
        }

        // Store the web-accessible path
        $this->saveSetting($db, 'company.logo_path', '/uploads/' . $filename);

        return null;
    }

    /**
     * Generic image upload handler for settings.
     *
     * @param Database $db           Database instance
     * @param string   $fileKey      $_FILES key (e.g. 'login_logo')
     * @param string   $filenameBase Base filename without extension (e.g. 'login-logo')
     * @param string   $settingKey   Settings key to store the path (e.g. 'login.logo_path')
     * @return string|null  Error message, or null on success.
     */
    private function processImageUpload(Database $db, string $fileKey, string $filenameBase, string $settingKey): ?string
    {
        $file = $_FILES[$fileKey];

        if ($file['size'] > 2 * 1024 * 1024) {
            return 'Image file is too large. Maximum size is 2 MB.';
        }

        $allowed = ['image/png', 'image/jpeg', 'image/gif'];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            return 'Invalid file type. Only PNG, JPG, and GIF are accepted.';
        }

        $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'];
        $ext = $extMap[$mime];

        // Delete previous file if it exists
        $current = $db->fetch("SELECT `value` FROM settings WHERE `key` = ?", [$settingKey]);
        if ($current && $current['value']) {
            $oldPath = \SDS\Core\App::basePath() . '/public' . $current['value'];
            if (file_exists($oldPath)) {
                unlink($oldPath);
            }
        }

        $uploadDir = \SDS\Core\App::basePath() . '/public/uploads';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $filename = $filenameBase . '.' . $ext;
        $destPath = $uploadDir . '/' . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return 'Failed to save the uploaded file.';
        }

        $this->saveSetting($db, $settingKey, '/uploads/' . $filename);

        return null;
    }

    /* ------------------------------------------------------------------
     *  Exempt VOC Library
     * ----------------------------------------------------------------*/

    public function exemptVocs(): void
    {
        $this->requirePageAccess('exempt_vocs');
        $db = Database::getInstance();

        $items = $db->fetchAll("SELECT * FROM exempt_voc_list ORDER BY cas_number");

        view('admin/exempt-vocs', [
            'pageTitle' => 'Exempt VOC Library',
            'items'     => $items,
        ]);
    }

    public function createExemptVoc(): void
    {
        $this->requirePageAccess('exempt_vocs', 'full');
        view('admin/exempt-voc-form', [
            'pageTitle' => 'Add Exempt VOC',
            'item'      => null,
            'mode'      => 'create',
        ]);
    }

    public function storeExemptVoc(): void
    {
        $this->requirePageAccess('exempt_vocs', 'full');
        CSRF::validateRequest();

        $db = Database::getInstance();
        $cas = trim($_POST['cas_number'] ?? '');

        if ($cas === '' || !preg_match('/^\d{1,7}-\d{2}-\d$/', $cas)) {
            $_SESSION['_flash']['error'] = 'A valid CAS number is required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/exempt-vocs/create');
            return;
        }

        $existing = $db->fetch("SELECT id FROM exempt_voc_list WHERE cas_number = ?", [$cas]);
        if ($existing) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is already in the exempt list.";
            redirect('/exempt-vocs');
            return;
        }

        $db->insert('exempt_voc_list', [
            'cas_number'     => $cas,
            'chemical_name'  => trim($_POST['chemical_name'] ?? ''),
            'regulation_ref' => trim($_POST['regulation_ref'] ?? ''),
            'notes'          => trim($_POST['notes'] ?? '') ?: null,
        ]);

        AuditService::log('exempt_voc', $cas, 'create');
        $_SESSION['_flash']['success'] = "Exempt VOC {$cas} added.";
        redirect('/exempt-vocs');
    }

    public function editExemptVoc(string $id): void
    {
        $this->requirePageAccess('exempt_vocs', 'full');
        $db = Database::getInstance();
        $item = $db->fetch("SELECT * FROM exempt_voc_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'Exempt VOC not found.';
            redirect('/exempt-vocs');
            return;
        }

        view('admin/exempt-voc-form', [
            'pageTitle' => 'Edit Exempt VOC: ' . $item['cas_number'],
            'item'      => $item,
            'mode'      => 'edit',
        ]);
    }

    public function updateExemptVoc(string $id): void
    {
        $this->requirePageAccess('exempt_vocs', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $db->update('exempt_voc_list', [
            'chemical_name'  => trim($_POST['chemical_name'] ?? ''),
            'regulation_ref' => trim($_POST['regulation_ref'] ?? ''),
            'notes'          => trim($_POST['notes'] ?? '') ?: null,
        ], 'id = ?', [(int) $id]);

        AuditService::log('exempt_voc', $id, 'update');
        $_SESSION['_flash']['success'] = 'Exempt VOC updated.';
        redirect('/exempt-vocs');
    }

    public function deleteExemptVoc(string $id): void
    {
        $this->requirePageAccess('exempt_vocs', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT cas_number FROM exempt_voc_list WHERE id = ?", [(int) $id]);
        $db->query("DELETE FROM exempt_voc_list WHERE id = ?", [(int) $id]);

        AuditService::log('exempt_voc', $item['cas_number'] ?? $id, 'delete');
        $_SESSION['_flash']['success'] = 'Exempt VOC removed.';
        redirect('/exempt-vocs');
    }

    /* ------------------------------------------------------------------
     *  California Prop 65 List
     *
     *  Entries saved through this UI are tagged source_ref='manual' and
     *  are preserved verbatim by scripts/import-prop65-list.php so a
     *  future OEHHA refresh won't stomp them.
     * ----------------------------------------------------------------*/

    private const PROP65_TOXICITY_OPTIONS = [
        'cancer',
        'developmental',
        'female reproductive',
        'male reproductive',
    ];

    public function prop65(): void
    {
        $this->requirePageAccess('prop65_list');
        $db = Database::getInstance();

        $q      = trim((string) ($_GET['q'] ?? ''));
        $source = (string) ($_GET['source'] ?? 'all');

        $where  = [];
        $params = [];
        if ($q !== '') {
            $where[]  = '(cas_number LIKE ? OR chemical_name LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        if ($source === 'manual') {
            $where[] = "source_ref = 'manual'";
        } elseif ($source === 'oehha') {
            $where[] = "source_ref LIKE 'OEHHA%'";
        } elseif ($source === 'seed') {
            $where[] = 'source_ref IS NULL';
        }
        $sql = 'SELECT * FROM prop65_list';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY chemical_name';

        $items = $db->fetchAll($sql, $params);

        $counts = $db->fetch(
            "SELECT
                SUM(CASE WHEN source_ref = 'manual'         THEN 1 ELSE 0 END) AS manual,
                SUM(CASE WHEN source_ref LIKE 'OEHHA%'      THEN 1 ELSE 0 END) AS oehha,
                SUM(CASE WHEN source_ref IS NULL            THEN 1 ELSE 0 END) AS seed,
                COUNT(*)                                                       AS total
             FROM prop65_list"
        );

        view('admin/prop65', [
            'pageTitle' => 'California Prop 65 List',
            'items'     => $items,
            'q'         => $q,
            'source'    => $source,
            'counts'    => $counts,
        ]);
    }

    public function createProp65(): void
    {
        $this->requirePageAccess('prop65_list', 'full');
        view('admin/prop65-form', [
            'pageTitle'        => 'Add Prop 65 Chemical',
            'item'             => null,
            'mode'             => 'create',
            'toxicityOptions'  => self::PROP65_TOXICITY_OPTIONS,
        ]);
    }

    public function storeProp65(): void
    {
        $this->requirePageAccess('prop65_list', 'full');
        CSRF::validateRequest();

        $db   = Database::getInstance();
        $data = $this->collectProp65Input();

        if ($data === null) {
            redirect('/prop65/create');
            return;
        }

        $existing = $db->fetch("SELECT id FROM prop65_list WHERE cas_number = ?", [$data['cas_number']]);
        if ($existing) {
            $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} is already in the Prop 65 list. Edit the existing entry instead.";
            redirect('/prop65');
            return;
        }

        $db->insert('prop65_list', array_merge($data, ['source_ref' => 'manual']));

        // Prop 65 name is the canonical description for this CAS —
        // propagate to all constituent rows.
        $db->query(
            "UPDATE raw_material_constituents SET chemical_name = ? WHERE cas_number = ?",
            [$data['chemical_name'], $data['cas_number']]
        );

        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($data['cas_number']);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
            [$data['cas_number']],
            current_user_id(),
            'Prop 65 listing added for CAS ' . $data['cas_number']
                . (($data['chemical_name'] ?? '') !== '' ? ' (' . $data['chemical_name'] . ')' : '')
        );
        AuditService::log('prop65_list', $data['cas_number'], 'create');
        $_SESSION['_flash']['success'] = "Prop 65 entry added for CAS {$data['cas_number']}." . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/prop65');
    }

    public function editProp65(string $id): void
    {
        $this->requirePageAccess('prop65_list', 'full');
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM prop65_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'Prop 65 entry not found.';
            redirect('/prop65');
            return;
        }

        view('admin/prop65-form', [
            'pageTitle'       => 'Edit Prop 65 Chemical: ' . $item['cas_number'],
            'item'            => $item,
            'mode'            => 'edit',
            'toxicityOptions' => self::PROP65_TOXICITY_OPTIONS,
        ]);
    }

    public function updateProp65(string $id): void
    {
        $this->requirePageAccess('prop65_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM prop65_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'Prop 65 entry not found.';
            redirect('/prop65');
            return;
        }

        $data = $this->collectProp65Input();
        if ($data === null) {
            redirect('/prop65/' . (int) $id . '/edit');
            return;
        }

        // If the CAS changed, make sure the new CAS isn't already taken.
        if ($data['cas_number'] !== $item['cas_number']) {
            $clash = $db->fetch(
                "SELECT id FROM prop65_list WHERE cas_number = ? AND id <> ?",
                [$data['cas_number'], (int) $id]
            );
            if ($clash) {
                $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} is already in the Prop 65 list.";
                redirect('/prop65/' . (int) $id . '/edit');
                return;
            }
        }

        $db->update(
            'prop65_list',
            array_merge($data, ['source_ref' => 'manual']),
            'id = ?',
            [(int) $id]
        );

        // Prop 65 name is the canonical description for this CAS —
        // propagate to all constituent rows.
        $db->query(
            "UPDATE raw_material_constituents SET chemical_name = ? WHERE cas_number = ?",
            [$data['chemical_name'], $data['cas_number']]
        );

        // Bump RMs for both the old CAS (if changed) and the new CAS,
        // since either side may now produce different SDS regulatory
        // text. Same-CAS edits dedupe naturally inside the bumper.
        $cases = [$data['cas_number']];
        if ($item['cas_number'] !== $data['cas_number']) {
            $cases[] = $item['cas_number'];
        }
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCasMany($cases);

        // Flag downstream published SDSs for review/regeneration so the
        // updated Prop 65 text (name, toxicity) propagates.
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
            $cases,
            current_user_id(),
            'Prop 65 list updated for CAS ' . $data['cas_number']
                . (($data['chemical_name'] ?? '') !== '' ? ' (' . $data['chemical_name'] . ')' : '')
        );

        AuditService::log('prop65_list', $data['cas_number'], 'update');
        $_SESSION['_flash']['success'] = 'Prop 65 entry updated.' . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/prop65');
    }

    public function deleteProp65(string $id): void
    {
        $this->requirePageAccess('prop65_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT cas_number FROM prop65_list WHERE id = ?", [(int) $id]);
        $db->query("DELETE FROM prop65_list WHERE id = ?", [(int) $id]);

        $bumped = 0;
        $queued = 0;
        if (isset($item['cas_number'])) {
            $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($item['cas_number']);
            $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
                [$item['cas_number']],
                current_user_id(),
                'Prop 65 listing removed for CAS ' . $item['cas_number']
            );
        }

        AuditService::log('prop65_list', $item['cas_number'] ?? $id, 'delete');
        $_SESSION['_flash']['success'] = 'Prop 65 entry removed.' . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/prop65');
    }

    /**
     * Collect, validate, and normalize Prop 65 form input. Returns null
     * and sets a flash error on validation failure.
     */
    private function collectProp65Input(): ?array
    {
        $cas  = trim((string) ($_POST['cas_number'] ?? ''));
        $name = trim((string) ($_POST['chemical_name'] ?? ''));
        $date = trim((string) ($_POST['date_listed'] ?? ''));

        if ($cas === '' || !preg_match('/^\d{1,7}-\d{2}-\d$/', $cas)) {
            $_SESSION['_flash']['error'] = 'A valid CAS number is required (e.g. 15625-89-5).';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }
        if ($name === '') {
            $_SESSION['_flash']['error'] = 'Chemical name is required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }

        $rawTox = $_POST['toxicity_type'] ?? [];
        if (!is_array($rawTox)) { $rawTox = [$rawTox]; }
        $tox = [];
        foreach ($rawTox as $t) {
            $t = trim((string) $t);
            if (in_array($t, self::PROP65_TOXICITY_OPTIONS, true)) {
                $tox[] = $t;
            }
        }
        $tox = array_values(array_unique($tox));
        if ($tox === []) {
            $_SESSION['_flash']['error'] = 'Select at least one toxicity type.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }

        $dateSql = null;
        if ($date !== '') {
            $ts = strtotime($date);
            if ($ts === false) {
                $_SESSION['_flash']['error'] = 'Date Listed must be a valid date (YYYY-MM-DD).';
                $_SESSION['_flash']['_old_input'] = $_POST;
                return null;
            }
            $dateSql = date('Y-m-d', $ts);
        }

        sort($tox);
        return [
            'cas_number'    => $cas,
            'chemical_name' => $name,
            'toxicity_type' => implode(',', $tox),
            'date_listed'   => $dateSql,
        ];
    }

    /* ------------------------------------------------------------------
     *  EPA HAP List (Clean Air Act §112(b))
     *
     *  Same pattern as the Prop 65 admin page. Entries saved through
     *  this UI are tagged source_ref='manual' so a future EPA-list
     *  importer (when it lands) can refresh seed-loaded rows without
     *  trampling operator additions.
     * ----------------------------------------------------------------*/

    public function haps(): void
    {
        $this->requirePageAccess('hap_list');
        $db = Database::getInstance();

        $q      = trim((string) ($_GET['q'] ?? ''));
        $source = (string) ($_GET['source'] ?? 'all');

        $where  = [];
        $params = [];
        if ($q !== '') {
            $where[]  = '(cas_number LIKE ? OR chemical_name LIKE ? OR category LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        if ($source === 'manual') {
            $where[] = "source_ref = 'manual'";
        } elseif ($source === 'seed') {
            $where[] = "(source_ref IS NULL OR source_ref <> 'manual')";
        }
        $sql = 'SELECT * FROM hap_list';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY chemical_name';

        $items = $db->fetchAll($sql, $params);

        $counts = $db->fetch(
            "SELECT
                SUM(CASE WHEN source_ref = 'manual'                          THEN 1 ELSE 0 END) AS manual,
                SUM(CASE WHEN source_ref IS NULL OR source_ref <> 'manual'   THEN 1 ELSE 0 END) AS seed,
                COUNT(*) AS total
             FROM hap_list"
        );

        view('admin/haps', [
            'pageTitle' => 'EPA HAP List',
            'items'     => $items,
            'q'         => $q,
            'source'    => $source,
            'counts'    => $counts,
        ]);
    }

    public function createHap(): void
    {
        $this->requirePageAccess('hap_list', 'full');
        view('admin/haps-form', [
            'pageTitle' => 'Add HAP Entry',
            'item'      => null,
            'mode'      => 'create',
        ]);
    }

    public function storeHap(): void
    {
        $this->requirePageAccess('hap_list', 'full');
        CSRF::validateRequest();

        $db   = Database::getInstance();
        $data = $this->collectHapInput();
        if ($data === null) {
            redirect('/haps/create');
            return;
        }

        $existing = $db->fetch("SELECT id FROM hap_list WHERE cas_number = ?", [$data['cas_number']]);
        if ($existing) {
            $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} is already in the HAP list. Edit the existing entry instead.";
            redirect('/haps');
            return;
        }

        $db->insert('hap_list', array_merge($data, ['source_ref' => 'manual']));

        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($data['cas_number']);
        AuditService::log('hap_list', $data['cas_number'], 'create');
        $_SESSION['_flash']['success'] = "HAP entry added for CAS {$data['cas_number']}." . self::bumpedTail($bumped);
        redirect('/haps');
    }

    public function editHap(string $id): void
    {
        $this->requirePageAccess('hap_list', 'full');
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM hap_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'HAP entry not found.';
            redirect('/haps');
            return;
        }

        view('admin/haps-form', [
            'pageTitle' => 'Edit HAP Entry: ' . $item['cas_number'],
            'item'      => $item,
            'mode'      => 'edit',
        ]);
    }

    public function updateHap(string $id): void
    {
        $this->requirePageAccess('hap_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM hap_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'HAP entry not found.';
            redirect('/haps');
            return;
        }

        $data = $this->collectHapInput();
        if ($data === null) {
            redirect('/haps/' . (int) $id . '/edit');
            return;
        }

        // CAS-uniqueness check on rename.
        if ($data['cas_number'] !== $item['cas_number']) {
            $clash = $db->fetch(
                "SELECT id FROM hap_list WHERE cas_number = ? AND id <> ?",
                [$data['cas_number'], (int) $id]
            );
            if ($clash) {
                $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} is already in the HAP list.";
                redirect('/haps/' . (int) $id . '/edit');
                return;
            }
        }

        $db->update(
            'hap_list',
            array_merge($data, ['source_ref' => 'manual']),
            'id = ?',
            [(int) $id]
        );

        $cases = [$data['cas_number']];
        if ($item['cas_number'] !== $data['cas_number']) {
            $cases[] = $item['cas_number'];
        }
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCasMany($cases);

        AuditService::log('hap_list', $data['cas_number'], 'update');
        $_SESSION['_flash']['success'] = 'HAP entry updated.' . self::bumpedTail($bumped);
        redirect('/haps');
    }

    public function deleteHap(string $id): void
    {
        $this->requirePageAccess('hap_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT cas_number FROM hap_list WHERE id = ?", [(int) $id]);
        $db->query("DELETE FROM hap_list WHERE id = ?", [(int) $id]);

        $bumped = isset($item['cas_number'])
            ? \SDS\Services\RegulatoryListBumper::bumpByCas($item['cas_number'])
            : 0;

        AuditService::log('hap_list', $item['cas_number'] ?? $id, 'delete');
        $_SESSION['_flash']['success'] = 'HAP entry removed.' . self::bumpedTail($bumped);
        redirect('/haps');
    }

    /**
     * Suffix for success flash messages reporting how many RMs were
     * bumped. Empty when zero — keeps the common "no constituents
     * carry this CAS yet" case from cluttering the message.
     */
    private static function bumpedTail(int $bumped): string
    {
        if ($bumped <= 0) {
            return '';
        }
        $unit = $bumped === 1 ? 'raw material' : 'raw materials';
        return " {$bumped} {$unit} flagged for re-publish.";
    }

    private static function queuedTail(int $queued): string
    {
        if ($queued <= 0) {
            return '';
        }
        $unit = $queued === 1 ? 'SDS' : 'SDSs';
        return " {$queued} {$unit} queued for update (see SDS Updates).";
    }

    /**
     * Collect, validate, and normalize HAP form input. Returns null
     * and sets a flash error on validation failure.
     */
    private function collectHapInput(): ?array
    {
        $cas      = trim((string) ($_POST['cas_number']    ?? ''));
        $name     = trim((string) ($_POST['chemical_name'] ?? ''));
        $category = trim((string) ($_POST['category']      ?? ''));

        if ($cas === '' || !preg_match('/^\d{1,7}-\d{2}-\d$/', $cas)) {
            $_SESSION['_flash']['error']     = 'A valid CAS number is required (e.g. 75-07-0).';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }
        if ($name === '') {
            $_SESSION['_flash']['error']     = 'Chemical name is required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }

        return [
            'cas_number'    => $cas,
            'chemical_name' => $name,
            'category'      => $category !== '' ? $category : null,
        ];
    }

    /* ------------------------------------------------------------------
     *  TSCA Inventory (audit #29)
     *
     *  Prop 65 pattern. Rows saved here are tagged source_ref='manual' so
     *  scripts/import-tsca-inventory.php never overwrites them; EPA rows
     *  carry source_ref='EPA' + source_version. The table is large
     *  (~40–90k rows) so the list caps at 200 rows until a filter narrows it.
     * ----------------------------------------------------------------*/

    private const TSCA_LIST_CAP = 200;

    public function tsca(): void
    {
        $this->requirePageAccess('tsca_list');
        $db = Database::getInstance();

        $q      = trim((string) ($_GET['q'] ?? ''));
        $source = (string) ($_GET['source'] ?? 'all');
        $active = (string) ($_GET['active'] ?? 'all');
        $inUse  = (string) ($_GET['in_use'] ?? '') === '1';

        $where  = [];
        $params = [];
        if ($q !== '') {
            $where[]  = '(t.cas_number LIKE ? OR t.chemical_name LIKE ?)';
            $params[] = $q . '%';
            $params[] = '%' . $q . '%';
        }
        if ($source === 'manual') {
            $where[] = "t.source_ref = 'manual'";
        } elseif ($source === 'epa') {
            $where[] = "(t.source_ref IS NULL OR t.source_ref <> 'manual')";
        }
        if ($active === 'active') {
            $where[] = 't.is_active_inventory = 1';
        } elseif ($active === 'inactive') {
            $where[] = 't.is_active_inventory = 0';
        }
        if ($inUse) {
            $where[] = 'EXISTS (SELECT 1 FROM raw_material_constituents rmc WHERE rmc.cas_number = t.cas_number)';
        }

        $sql = "SELECT t.*,
                       (SELECT COUNT(DISTINCT rmc.raw_material_id) FROM raw_material_constituents rmc
                         WHERE rmc.cas_number = t.cas_number) AS rm_count
                FROM tsca_inventory t";
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY t.cas_number LIMIT ' . (self::TSCA_LIST_CAP + 1);

        $items     = $db->fetchAll($sql, $params);
        $truncated = count($items) > self::TSCA_LIST_CAP;
        if ($truncated) {
            array_pop($items);
        }

        $counts = $db->fetch(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN source_ref = 'manual' THEN 1 ELSE 0 END) AS manual,
                    SUM(CASE WHEN is_active_inventory = 1 THEN 1 ELSE 0 END) AS active,
                    MAX(source_version) AS latest_version,
                    MAX(imported_at)    AS last_import
             FROM tsca_inventory"
        );

        view('admin/tsca', [
            'pageTitle' => 'TSCA Inventory',
            'items'     => $items,
            'truncated' => $truncated,
            'cap'       => self::TSCA_LIST_CAP,
            'q'         => $q,
            'source'    => $source,
            'active'    => $active,
            'inUse'     => $inUse,
            'counts'    => $counts,
        ]);
    }

    public function createTsca(): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        view('admin/tsca-form', ['pageTitle' => 'Add TSCA Inventory Entry', 'item' => null, 'mode' => 'create']);
    }

    public function storeTsca(): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        CSRF::validateRequest();
        $db   = Database::getInstance();
        $data = $this->collectTscaInput();
        if ($data === null) {
            redirect('/tsca/create');
            return;
        }
        if ($db->fetch("SELECT cas_number FROM tsca_inventory WHERE cas_number = ?", [$data['cas_number']])) {
            $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} is already on the TSCA inventory list. Edit the existing entry instead.";
            redirect('/tsca');
            return;
        }
        $db->insert('tsca_inventory', array_merge($data, ['source_ref' => 'manual', 'source_version' => null, 'imported_at' => null]));

        $rmIds  = TSCAService::rawMaterialIdsForCas($data['cas_number']);   // any spelling (2026-10-21)
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds($rmIds, current_user_id(), 'TSCA inventory entry added for CAS ' . $data['cas_number']);
        AuditService::log('tsca_inventory', $data['cas_number'], 'create');
        $_SESSION['_flash']['success'] = "TSCA entry added for CAS {$data['cas_number']}." . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/tsca');
    }

    public function editTsca(string $cas): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        $item = Database::getInstance()->fetch("SELECT * FROM tsca_inventory WHERE cas_number = ?", [TSCAService::normaliseCas($cas)]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'TSCA entry not found.';
            redirect('/tsca');
            return;
        }
        view('admin/tsca-form', ['pageTitle' => 'Edit TSCA Inventory Entry: ' . $item['cas_number'], 'item' => $item, 'mode' => 'edit']);
    }

    public function updateTsca(string $cas): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        CSRF::validateRequest();
        $db  = Database::getInstance();
        $cas = TSCAService::normaliseCas($cas);
        $item = $db->fetch("SELECT * FROM tsca_inventory WHERE cas_number = ?", [$cas]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'TSCA entry not found.';
            redirect('/tsca');
            return;
        }
        $_POST['cas_number'] = $cas;              // CAS is the key: immutable on edit
        $data = $this->collectTscaInput();
        if ($data === null) {
            redirect('/tsca/' . rawurlencode($cas) . '/edit');
            return;
        }
        unset($data['cas_number']);
        $db->update('tsca_inventory', array_merge($data, ['source_ref' => 'manual']), 'cas_number = ?', [$cas]);

        // Name/active/flags do not change the resolution (presence does), but
        // the row is now operator-owned; keep the Prop 65 behaviour and bump.
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds(TSCAService::rawMaterialIdsForCas($cas));
        AuditService::log('tsca_inventory', $cas, 'update');
        $_SESSION['_flash']['success'] = 'TSCA entry updated.' . self::bumpedTail($bumped);
        redirect('/tsca');
    }

    public function deleteTsca(string $cas): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        CSRF::validateRequest();
        $db  = Database::getInstance();
        $cas = TSCAService::normaliseCas($cas);
        $db->query("DELETE FROM tsca_inventory WHERE cas_number = ?", [$cas]);

        $rmIds  = TSCAService::rawMaterialIdsForCas($cas);   // any spelling (2026-10-21)
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds($rmIds, current_user_id(), 'TSCA inventory entry removed for CAS ' . $cas);
        AuditService::log('tsca_inventory', $cas, 'delete');
        $_SESSION['_flash']['success'] = 'TSCA entry removed.' . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/tsca');
    }

    /** Collect/validate TSCA form input (Prop 65 pattern). Null + flash on failure. */
    private function collectTscaInput(): ?array
    {
        $cas   = TSCAService::normaliseCas((string) ($_POST['cas_number'] ?? ''));
        $name  = trim((string) ($_POST['chemical_name'] ?? ''));
        $flags = mb_substr(trim((string) ($_POST['flags'] ?? '')), 0, 50);

        if ($cas === '' || !preg_match(TSCAService::CAS_PATTERN, $cas)) {
            $_SESSION['_flash']['error']      = 'A valid CAS number is required (e.g. 108-88-3).';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }
        if ($name === '') {
            $_SESSION['_flash']['error']      = 'Chemical name is required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        }
        return [
            'cas_number'          => $cas,
            'chemical_name'       => mb_substr($name, 0, 500),
            'is_active_inventory' => isset($_POST['is_active_inventory']) ? 1 : 0,
            'flags'               => $flags !== '' ? $flags : null,
        ];
    }

    /* ------------------------------------------------------------------
     *  TSCA Inventory — EPA CSV / ZIP upload (two-step, shares
     *  TSCAInventoryImporter with scripts/import-tsca-inventory.php)
     *
     *  POST /tsca/import          upload → storage/temp/tsca-import-<token>.csv
     *                             + .json sidecar (options), parse + plan,
     *                             render the dry-run preview.
     *  POST /tsca/import/apply    token → apply, audit, delete temp, flash.
     *  POST /tsca/import/discard  token → delete temp.
     *
     *  The client only ever sees the 32-hex token; the CSV path comes from
     *  the sidecar, never from the request. Uploads older than 2 h are
     *  refused and swept.
     * ----------------------------------------------------------------*/

    private const TSCA_IMPORT_TTL = 7200;

    /** Upper bound on the CSV extracted from an uploaded ZIP (the real EPA CSV is tens of MB). */
    private const TSCA_IMPORT_MAX_CSV = 1024 * 1024 * 1024;

    private static function tscaImportDir(): string
    {
        $dir = App::basePath() . '/storage/temp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    /** Validate a client token and resolve its sidecar; null when unknown / expired. */
    private static function tscaImportMeta(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        $metaPath = self::tscaImportDir() . '/tsca-import-' . $token . '.json';
        if (!is_file($metaPath)) {
            return null;
        }
        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta) || ($meta['token'] ?? null) !== $token) {
            return null;
        }
        $meta['csv_path']  = self::tscaImportDir() . '/tsca-import-' . $token . '.csv';
        $meta['meta_path'] = $metaPath;
        if (!is_file($meta['csv_path'])) {
            return null;
        }
        if (time() - (int) ($meta['created_at'] ?? 0) > self::TSCA_IMPORT_TTL) {
            self::tscaImportCleanup($token);
            return null;
        }
        return $meta;
    }

    private static function tscaImportCleanup(string $token): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return;
        }
        $dir = self::tscaImportDir();
        @unlink($dir . '/tsca-import-' . $token . '.csv');
        @unlink($dir . '/tsca-import-' . $token . '.json');
    }

    /** Drop abandoned uploads (older than the TTL) so storage/temp does not fill up. */
    private static function tscaImportSweep(): void
    {
        foreach (glob(self::tscaImportDir() . '/tsca-import-*.json') ?: [] as $metaPath) {
            if (time() - (int) @filemtime($metaPath) > self::TSCA_IMPORT_TTL
                && preg_match('/tsca-import-([0-9a-f]{32})\.json$/', $metaPath, $m)) {
                self::tscaImportCleanup($m[1]);
            }
        }
    }

    public function importTsca(): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        // A body larger than post_max_size makes PHP drop $_POST and $_FILES
        // entirely, so the CSRF token would be "missing". Nothing is written
        // on this branch, so flash the real cause before validating CSRF.
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $_POST === [] && $_FILES === []
            && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $_SESSION['_flash']['error'] = 'The file is larger than the server upload limit (post_max_size = '
                . ini_get('post_max_size') . ', upload_max_filesize = ' . ini_get('upload_max_filesize') . ').';
            redirect('/tsca');
        }
        CSRF::validateRequest();
        self::tscaImportSweep();

        $file = $_FILES['tsca_file'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
            $_SESSION['_flash']['error'] = match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server upload limit.',
                UPLOAD_ERR_NO_FILE                        => 'Choose the EPA TSCA inventory CSV (or the ZIP that contains it) first.',
                default                                   => 'Upload failed (error code ' . $code . ').',
            };
            redirect('/tsca');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp) || (int) ($file['size'] ?? 0) <= 0) {
            $_SESSION['_flash']['error'] = 'The uploaded file is empty.';
            redirect('/tsca');
        }
        $origName = basename((string) ($file['name'] ?? 'upload'));
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'zip'], true)) {
            $_SESSION['_flash']['error'] = "Only .csv or .zip files are accepted (got .{$ext}).";
            redirect('/tsca');
        }

        $token    = bin2hex(random_bytes(16));
        $dir      = self::tscaImportDir();
        $csvPath  = $dir . '/tsca-import-' . $token . '.csv';
        $metaPath = $dir . '/tsca-import-' . $token . '.json';
        $csvName  = $origName;

        if ($ext === 'zip') {
            if (!class_exists(\ZipArchive::class)) {
                $_SESSION['_flash']['error'] = 'ZIP uploads need the PHP zip extension on this server — unzip the file and upload the CSV instead.';
                redirect('/tsca');
            }
            $zip = new \ZipArchive();
            if ($zip->open($tmp) !== true) {
                $_SESSION['_flash']['error'] = 'The ZIP file could not be opened.';
                redirect('/tsca');
            }
            // Exactly one real entry, and it must be a CSV. Directory entries
            // and macOS resource forks are ignored.
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                    continue;
                }
                $entries[] = $name;
            }
            if (count($entries) !== 1) {
                $zip->close();
                $_SESSION['_flash']['error'] = count($entries) === 0
                    ? 'The ZIP file is empty.'
                    : 'The ZIP must contain exactly one CSV file (found ' . count($entries) . ' files: ' . implode(', ', array_slice($entries, 0, 5)) . ').';
                redirect('/tsca');
            }
            $entry = $entries[0];
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) !== 'csv') {
                $zip->close();
                $_SESSION['_flash']['error'] = 'The ZIP must contain a .csv file (found ' . basename($entry) . ').';
                redirect('/tsca');
            }
            // The declared uncompressed size bounds the extraction (the CSV
            // branch is bounded by upload_max_filesize; this one is not) and
            // lets a short / corrupt extraction be rejected instead of being
            // previewed as a plausible smaller inventory.
            $st  = $zip->statName($entry);
            $max = self::TSCA_IMPORT_MAX_CSV;
            if ($st === false || (int) ($st['size'] ?? 0) <= 0 || (int) $st['size'] > $max) {
                $zip->close();
                $_SESSION['_flash']['error'] = 'The CSV inside the ZIP is empty or implausibly large (over '
                    . (int) ($max / 1048576) . ' MB).';
                redirect('/tsca');
            }
            $declared = (int) $st['size'];
            $in  = $zip->getStream($entry);
            $out = $in !== false ? fopen($csvPath, 'wb') : false;
            if ($in === false || $out === false) {
                if ($in !== false) {
                    fclose($in);
                }
                $zip->close();
                self::tscaImportCleanup($token);
                $_SESSION['_flash']['error'] = 'Could not extract the CSV from the ZIP.';
                redirect('/tsca');
            }
            // The declared size can be forged, so the cap is enforced while copying too.
            $copied = stream_copy_to_stream($in, $out, $max + 1);
            fclose($in);
            $closed = fclose($out);
            $zip->close();
            if ($copied === false || !$closed || $copied > $max || $copied !== $declared
                || (int) @filesize($csvPath) !== $declared) {
                self::tscaImportCleanup($token);
                $_SESSION['_flash']['error'] = 'Could not extract the CSV from the ZIP (corrupt archive or incomplete write). '
                    . 'Re-download the EPA file and try again.';
                redirect('/tsca');
            }
            $csvName = basename($entry);
        } elseif (!move_uploaded_file($tmp, $csvPath)) {
            $_SESSION['_flash']['error'] = 'Could not save the uploaded file. Check filesystem permissions on storage/temp.';
            redirect('/tsca');
        }

        $version = TSCAInventoryImporter::normaliseVersion((string) ($_POST['version'] ?? ''), $csvName);
        $prune   = isset($_POST['prune']);

        $importer = new TSCAInventoryImporter(Database::getInstance());
        $parsed   = $importer->parse($csvPath);
        if ($parsed['headerError'] !== null || !$parsed['ok']) {
            self::tscaImportCleanup($token);
            $msg = $parsed['headerError'] ?? 'No valid CAS rows parsed — nothing to do.';
            if ($parsed['headerFound'] !== []) {
                $msg .= ' Headers found: ' . implode(' | ', array_slice($parsed['headerFound'], 0, 12));
            }
            $_SESSION['_flash']['error'] = 'Import aborted: ' . $msg;
            redirect('/tsca');
        }

        $plan = $importer->plan($parsed['parsed'], $importer->fetchExisting($version), $importer->fetchInUseCas(), $version, $prune);

        $meta = [
            'token'         => $token,
            'original_name' => $origName,
            'csv_name'      => $csvName,
            'version'       => $version,
            'prune'         => $prune,
            'created_at'    => time(),
            'user_id'       => current_user_id(),
        ];
        if (file_put_contents($metaPath, json_encode($meta, JSON_UNESCAPED_UNICODE)) === false) {
            self::tscaImportCleanup($token);
            $_SESSION['_flash']['error'] = 'Could not store the upload. Check filesystem permissions on storage/temp.';
            redirect('/tsca');
        }

        unset($parsed['parsed']);
        unset($plan['toUpsert'], $plan['toRestamp']);
        view('admin/tsca-import-preview', [
            'pageTitle' => 'TSCA Inventory Import — Preview',
            'token'     => $token,
            'meta'      => $meta,
            'parsed'    => $parsed,
            'plan'      => $plan,
            'fileSize'  => (int) @filesize($csvPath),
        ]);
    }

    public function applyTscaImport(): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        CSRF::validateRequest();

        $token = (string) ($_POST['token'] ?? '');
        $meta  = self::tscaImportMeta($token);
        if ($meta === null) {
            $_SESSION['_flash']['error'] = 'That upload is no longer available (uploads expire after 2 hours). Please upload the file again.';
            redirect('/tsca');
        }

        // The label is fixed at upload time: the previewed prune set depends
        // on it, so the applied plan must use the same one that was shown.
        $version = TSCAInventoryImporter::normaliseVersion((string) ($meta['version'] ?? ''), (string) $meta['csv_name']);
        $prune   = isset($_POST['prune']);

        set_time_limit(0);
        ignore_user_abort(true);

        $importer = new TSCAInventoryImporter(Database::getInstance());
        $parsed   = $importer->parse($meta['csv_path']);
        if ($parsed['headerError'] !== null || !$parsed['ok']) {
            self::tscaImportCleanup($token);
            $_SESSION['_flash']['error'] = 'Import aborted: ' . ($parsed['headerError'] ?? 'No valid CAS rows parsed.');
            redirect('/tsca');
        }

        try {
            $r = $importer->apply($parsed['parsed'], [
                'version' => $version,
                'prune'   => $prune,
                'queue'   => true,
                'userId'  => current_user_id(),
            ]);
        } catch (\RuntimeException $e) {
            self::tscaImportCleanup($token);
            $_SESSION['_flash']['error'] = $e->getMessage();
            redirect('/tsca');
        }

        AuditService::log('tsca_inventory', $version, 'import', TSCAInventoryImporter::summary($r) + [
            'file'         => $meta['original_name'],
            'rows'         => $parsed['rows'],
            'unique_cas'   => $parsed['uniqueCas'],
            'skipped_no_cas' => $parsed['skippedNoCas'],
            'duplicates'   => $parsed['dupes'],
            'prune'        => $prune,
        ]);
        self::tscaImportCleanup($token);

        $_SESSION['_flash']['success'] = sprintf(
            'EPA TSCA inventory %s imported: %d inserted, %d updated, %d unchanged, %d manual preserved, %d pruned. '
            . '%d CAS in use changed status; %d raw material%s bumped, %d SDS%s queued for update.',
            $version,
            $r['inserted'], $r['updated'], $r['unchanged'], $r['skippedManual'], $r['pruned'],
            $r['affectedCount'],
            $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's',
            $r['sdsQueued'], $r['sdsQueued'] === 1 ? '' : 's'
        );
        redirect('/tsca');
    }

    public function discardTscaImport(): void
    {
        $this->requirePageAccess('tsca_list', 'full');
        CSRF::validateRequest();
        self::tscaImportCleanup((string) ($_POST['token'] ?? ''));
        $_SESSION['_flash']['info'] = 'Upload discarded — nothing was imported.';
        redirect('/tsca');
    }

    /* ------------------------------------------------------------------
     *  EPA RCRA Waste Codes (40 CFR 261) — audit #26 (T3)
     *
     *  Same pattern as the HAP admin page. One row per (CAS, waste code):
     *  a CAS can carry a toxicity-characteristic code (D004–D043, with its
     *  TCLP regulatory level in mg/L) and one or more listed-waste codes
     *  (F / K / P / U). Section 13 prints "contains <name> (<codes>)" for
     *  every component whose CAS appears here (RCRAService). D001–D003 are
     *  derived from product properties and are refused here. Every save /
     *  delete bumps raw_materials.updated_at for the RMs carrying the CAS
     *  (RegulatoryListBumper) so affected SDSs republish on the next bulk
     *  publish. Rows saved here are tagged source_ref='manual'; migration
     *  055 seeds carry their CFR citation.
     * ----------------------------------------------------------------*/

    private const RCRA_KINDS = ['D', 'F', 'K', 'P', 'U'];

    public function rcra(): void
    {
        $this->requirePageAccess('rcra_list');
        $db = Database::getInstance();

        $q      = trim((string) ($_GET['q'] ?? ''));
        $kind   = strtoupper(trim((string) ($_GET['kind'] ?? '')));
        $source = (string) ($_GET['source'] ?? 'all');

        $where  = [];
        $params = [];
        if ($q !== '') {
            $where[]  = '(cas_number LIKE ? OR waste_code LIKE ? OR description LIKE ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
        }
        if (in_array($kind, self::RCRA_KINDS, true)) {
            $where[]  = 'kind = ?';
            $params[] = $kind;
        } else {
            $kind = '';
        }
        if ($source === 'manual') {
            $where[] = "source_ref = 'manual'";
        } elseif ($source === 'seed') {
            $where[] = "(source_ref IS NULL OR source_ref <> 'manual')";
        }
        $sql = 'SELECT * FROM rcra_waste_codes';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY waste_code, cas_number';

        $items = $db->fetchAll($sql, $params);

        $counts = $db->fetch(
            "SELECT
                SUM(CASE WHEN source_ref = 'manual'                          THEN 1 ELSE 0 END) AS manual,
                SUM(CASE WHEN source_ref IS NULL OR source_ref <> 'manual'   THEN 1 ELSE 0 END) AS seed,
                COUNT(*) AS total
             FROM rcra_waste_codes"
        );

        view('admin/rcra', [
            'pageTitle' => 'EPA RCRA Waste Codes',
            'items'     => $items,
            'q'         => $q,
            'kind'      => $kind,
            'source'    => $source,
            'counts'    => $counts,
        ]);
    }

    public function createRcra(): void
    {
        $this->requirePageAccess('rcra_list', 'full');
        view('admin/rcra-form', [
            'pageTitle' => 'Add RCRA Waste Code',
            'item'      => null,
            'mode'      => 'create',
        ]);
    }

    public function storeRcra(): void
    {
        $this->requirePageAccess('rcra_list', 'full');
        CSRF::validateRequest();

        $db   = Database::getInstance();
        $data = $this->collectRcraInput();
        if ($data === null) {
            redirect('/rcra/create');
            return;
        }

        $existing = $db->fetch(
            "SELECT id FROM rcra_waste_codes WHERE cas_number = ? AND waste_code = ?",
            [$data['cas_number'], $data['waste_code']]
        );
        if ($existing) {
            $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} already carries {$data['waste_code']}. Edit the existing entry instead.";
            redirect('/rcra');
            return;
        }

        $db->insert('rcra_waste_codes', array_merge($data, ['source_ref' => 'manual']));

        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($data['cas_number']);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas([$data['cas_number']], current_user_id(), 'RCRA waste code ' . $data['waste_code'] . ' added for CAS ' . $data['cas_number']);
        AuditService::log('rcra_waste_codes', $data['cas_number'] . ' ' . $data['waste_code'], 'create');
        $_SESSION['_flash']['success'] = "RCRA code {$data['waste_code']} added for CAS {$data['cas_number']}." . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/rcra');
    }

    public function editRcra(string $id): void
    {
        $this->requirePageAccess('rcra_list', 'full');
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM rcra_waste_codes WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'RCRA waste code entry not found.';
            redirect('/rcra');
            return;
        }

        view('admin/rcra-form', [
            'pageTitle' => 'Edit RCRA Waste Code: ' . $item['waste_code'] . ' / ' . $item['cas_number'],
            'item'      => $item,
            'mode'      => 'edit',
        ]);
    }

    public function updateRcra(string $id): void
    {
        $this->requirePageAccess('rcra_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM rcra_waste_codes WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'RCRA waste code entry not found.';
            redirect('/rcra');
            return;
        }

        $data = $this->collectRcraInput();
        if ($data === null) {
            redirect('/rcra/' . (int) $id . '/edit');
            return;
        }

        // (CAS, code) uniqueness check on rename.
        if ($data['cas_number'] !== $item['cas_number'] || $data['waste_code'] !== $item['waste_code']) {
            $clash = $db->fetch(
                "SELECT id FROM rcra_waste_codes WHERE cas_number = ? AND waste_code = ? AND id <> ?",
                [$data['cas_number'], $data['waste_code'], (int) $id]
            );
            if ($clash) {
                $_SESSION['_flash']['error'] = "CAS {$data['cas_number']} already carries {$data['waste_code']}.";
                redirect('/rcra/' . (int) $id . '/edit');
                return;
            }
        }

        $db->update(
            'rcra_waste_codes',
            array_merge($data, ['source_ref' => 'manual']),
            'id = ?',
            [(int) $id]
        );

        $cases = [$data['cas_number']];
        if ($item['cas_number'] !== $data['cas_number']) {
            $cases[] = $item['cas_number'];
        }
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCasMany($cases);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas($cases, current_user_id(), 'RCRA waste code ' . $data['waste_code'] . ' updated for CAS ' . $data['cas_number']);

        AuditService::log('rcra_waste_codes', $data['cas_number'] . ' ' . $data['waste_code'], 'update');
        $_SESSION['_flash']['success'] = 'RCRA waste code entry updated.' . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/rcra');
    }

    public function deleteRcra(string $id): void
    {
        $this->requirePageAccess('rcra_list', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT cas_number, waste_code FROM rcra_waste_codes WHERE id = ?", [(int) $id]);
        $db->query("DELETE FROM rcra_waste_codes WHERE id = ?", [(int) $id]);

        $bumped = 0;
        $queued = 0;
        if (isset($item['cas_number'])) {
            $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($item['cas_number']);
            $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas([$item['cas_number']], current_user_id(), 'RCRA waste code ' . $item['waste_code'] . ' removed for CAS ' . $item['cas_number']);
        }

        AuditService::log('rcra_waste_codes', isset($item['cas_number']) ? $item['cas_number'] . ' ' . $item['waste_code'] : $id, 'delete');
        $_SESSION['_flash']['success'] = 'RCRA waste code entry removed.' . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/rcra');
    }

    /**
     * Collect, validate and normalise RCRA form input. Returns null and
     * sets a flash error on failure. D001–D003 are characteristic codes
     * derived by the generator and are refused; limit_mg_l is accepted
     * for D-codes only.
     */
    private function collectRcraInput(): ?array
    {
        $cas   = trim((string) ($_POST['cas_number']  ?? ''));
        $code  = strtoupper(trim((string) ($_POST['waste_code'] ?? '')));
        $desc  = trim((string) ($_POST['description'] ?? ''));
        $kind  = strtoupper(trim((string) ($_POST['kind']        ?? '')));
        $limit = trim((string) ($_POST['limit_mg_l']  ?? ''));

        $fail = static function (string $msg): ?array {
            $_SESSION['_flash']['error']      = $msg;
            $_SESSION['_flash']['_old_input'] = $_POST;
            return null;
        };

        if ($cas === '' || !preg_match('/^\d{1,7}-\d{2}-\d$/', $cas)) {
            return $fail('A valid CAS number is required (e.g. 108-88-3).');
        }
        if (!preg_match('/^[DFKPU]\d{3}$/', $code)) {
            return $fail('Waste code must be D, F, K, P or U followed by three digits (e.g. D035, U220).');
        }
        if (in_array($code, ['D001', 'D002', 'D003'], true)) {
            return $fail('D001–D003 are characteristic codes derived from the product (flash point / H-codes) and cannot be assigned to a CAS.');
        }
        if ($kind === '') {
            $kind = $code[0];
        }
        if (!in_array($kind, self::RCRA_KINDS, true) || $kind !== $code[0]) {
            return $fail('Kind must match the first letter of the waste code.');
        }
        if ($desc === '') {
            return $fail('Description (chemical / waste name) is required.');
        }
        $limitVal = null;
        if ($limit !== '') {
            if ($kind !== 'D') {
                return $fail('A TCLP regulatory level applies to D-codes only.');
            }
            if (!is_numeric($limit) || (float) $limit <= 0) {
                return $fail('TCLP regulatory level must be a positive number (mg/L).');
            }
            $limitVal = round((float) $limit, 3);
        }

        return [
            'cas_number'  => $cas,
            'waste_code'  => $code,
            'description' => $desc,
            'kind'        => $kind,
            'limit_mg_l'  => $limitVal,
        ];
    }

    /* ------------------------------------------------------------------
     *  Competent Person Determinations
     * ----------------------------------------------------------------*/

    public function determinations(): void
    {
        $this->requirePageAccess('cas_determinations');
        session_release();   // 2026-12-14: the planner runs here; other tabs need not wait
        $db = Database::getInstance();

        // Existing determinations
        $items = $db->fetchAll(
            "SELECT cpd.*, u.display_name AS created_by_name, ua.display_name AS approved_by_name
             FROM competent_person_determinations cpd
             LEFT JOIN users u ON u.id = cpd.created_by
             LEFT JOIN users ua ON ua.id = cpd.approved_by
             ORDER BY cpd.created_at DESC"
        );

        // All distinct CAS numbers from raw material constituents without an
        // active determination (ReviewCounts: the dashboard counts the same).
        $needsDetermination = \SDS\Services\ReviewCounts::needsDeterminationRows($db);

        // Canonical CAS descriptions registry. Prop 65 listed substances
        // take their description from the Prop 65 page instead.
        $descriptions = $db->fetchAll(
            "SELECT cm.cas_number, cm.preferred_name,
                    cm.has_nitrogen, cm.has_sulfur, cm.has_halogen, cm.element_flags_source,
                    cm.tc_metals, cm.tc_metals_source,
                    cm.is_acrylate, cm.acrylate_source,
                    p.chemical_name AS prop65_name,
                    (SELECT COUNT(DISTINCT rmc.raw_material_id)
                     FROM raw_material_constituents rmc
                     WHERE rmc.cas_number = cm.cas_number) AS rm_count
             FROM cas_master cm
             LEFT JOIN prop65_list p ON p.cas_number = cm.cas_number
             ORDER BY cm.cas_number"
        );

        // Audit #29 — TSCA Review tab: constituent CAS not on the inventory
        // with no override, plus the overrides currently in effect.
        // 2026-10-21 (migration 066): raw materials that cannot be checked by
        // CAS (trade secrets, missing constituent data), with their overrides.
        // 2026-10-21: the TSCA Review lists the provided CAS numbers that are
        // not on the inventory (no override), on a sheet Bulk SDS Publish is
        // cleared to publish, so what it shows is what publishes; the rest
        // wait ("Not listed yet"). Components without a CAS are assumed listed.
        $tscaScope       = BulkPublishController::rawMaterialsOnClearedSheets($db);
        $tscaNotCleared  = [];
        $tscaReview      = TSCAService::reviewCandidates($tscaScope, $tscaNotCleared);
        $tscaOverrides   = TSCAService::overridesInEffect();
        $tscaRmOverrides = TSCAService::rawMaterialOverridesInEffect();
        asort($tscaNotCleared);

        // A12(b) / T4a: STOT Target Organs tab — CAS whose hazard data or active
        // determination carries H370-H373, plus every CAS with organs entered.
        $stotRows = \SDS\Services\StotTargetOrgans::adminRows($db);

        // The dashboard shows these counts (2026-10-22): store the ones just
        // computed, so it need not run the bulk publish planner itself.
        \SDS\Services\ReviewCounts::store(\SDS\Services\ReviewCounts::fromLists($needsDetermination, $tscaReview, $stotRows));

        view('admin/determinations', [
            'pageTitle'          => 'CAS Number Determinations',
            'items'              => $items,
            'needsDetermination' => $needsDetermination,
            'descriptions'       => $descriptions,
            'tscaReview'         => $tscaReview,
            'tscaOverrides'      => $tscaOverrides,
            'tscaOptions'        => TSCAService::OVERRIDE_OPTIONS,
            'tscaRmOverrides'    => $tscaRmOverrides,
            'tscaRmOptions'      => TSCAService::RM_OVERRIDE_OPTIONS,
            'tscaNotCleared'     => $tscaNotCleared,
            'stotRows'           => $stotRows,                                   // A12(b)
            'stotOrgans'         => \SDS\Services\StotTargetOrgans::ORGANS,
            'stotRoutes'         => \SDS\Services\StotTargetOrgans::ROUTES,
        ]);
    }

    /**
     * POST /determinations/descriptions — update the canonical description
     * for a CAS number and propagate it to every constituent row.
     */
    public function saveCasDescription(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $cas  = trim($_POST['cas_number'] ?? '');
        $desc = trim($_POST['description'] ?? '');

        if ($cas === '' || $desc === '') {
            $_SESSION['_flash']['error'] = 'CAS number and description are required.';
            redirect('/determinations?tab=descriptions');
            return;
        }

        // Prop 65 substances are described by the Prop 65 list — one source
        // of truth means edits happen there, not here.
        $p65 = $db->fetch("SELECT chemical_name FROM prop65_list WHERE cas_number = ?", [$cas]);
        if ($p65) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is on the Prop 65 list — edit its description on the Prop 65 page.";
            redirect('/determinations?tab=descriptions');
            return;
        }

        $existing = $db->fetch("SELECT cas_number FROM cas_master WHERE cas_number = ?", [$cas]);
        if ($existing) {
            $db->update('cas_master', ['preferred_name' => $desc], 'cas_number = ?', [$cas]);
        } else {
            $db->insert('cas_master', ['cas_number' => $cas, 'preferred_name' => $desc]);
        }

        // Propagate to every constituent row so all appearances match.
        $updated = $db->query(
            "UPDATE raw_material_constituents SET chemical_name = ? WHERE cas_number = ?",
            [$desc, $cas]
        )->rowCount();

        // Bump downstream SDSs so the new description gets republished.
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($cas);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
            [$cas],
            current_user_id(),
            "CAS description updated for {$cas} ({$desc})"
        );

        AuditService::log('cas_description', $cas, 'update', ['description' => $desc]);
        $_SESSION['_flash']['success'] = "Description for CAS {$cas} updated"
            . ($updated > 0 ? " and applied to {$updated} constituent row(s)." : '.')
            . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/determinations?tab=descriptions');
    }

    /**
     * POST /determinations/tsca — per-CAS TSCA override (audit #29).
     * 'auto' clears the override. A note is required for any override.
     */
    public function saveTscaOverride(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $status = (string) ($_POST['tsca_status'] ?? 'auto');
        $saved  = TSCAService::writeCasOverride($db, (string) ($_POST['cas_number'] ?? ''), $status, (string) ($_POST['tsca_note'] ?? ''));
        if (isset($saved['error'])) {
            $_SESSION['_flash']['error'] = $saved['error'];
            redirect('/determinations?tab=tsca');
            return;
        }
        $cas = $saved['cas'];

        // The Section 15 TSCA sentence of every product carrying this CAS may
        // change: bump the RMs (bulk-publish staleness) and queue SDS updates.
        // Matched in any spelling (zero padding, invisible characters;
        // 2026-10-21), like the Section 15 check itself.
        $rmIds  = TSCAService::rawMaterialIdsForCas($cas);
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds(
            $rmIds,
            current_user_id(),
            'TSCA status override set to ' . $status . ' for CAS ' . $cas
        );

        $_SESSION['_flash']['success'] = "TSCA status for CAS {$cas} set to '{$status}'." . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/determinations?tab=tsca');
    }

    /**
     * POST /determinations/tsca-rm — per-raw-material TSCA override
     * (migration 066, 2026-10-21) for components that cannot be checked by
     * CAS. 'listed' / 'exempt' = the supplier certifies every component;
     * 'auto' clears it. A note is required for an override. Audited as
     * 'tsca_rm_override' (not 'raw_material', which would count as a review).
     * Posted from the TSCA Review tab and from the raw material's edit page.
     */
    public function saveTscaRawMaterialOverride(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $rmId   = (int) ($_POST['raw_material_id'] ?? 0);
        $status = (string) ($_POST['tsca_status'] ?? 'auto');
        // The raw-material edit page posts back_to=raw_material (a fixed
        // target, never a URL from the request).
        $back   = ($_POST['back_to'] ?? '') === 'raw_material' && $rmId > 0
            ? '/raw-materials/' . $rmId . '/edit#tsca-override'
            : '/determinations?tab=tsca';

        if (!TSCAService::hasRawMaterialOverrideColumns()) {
            $_SESSION['_flash']['error'] = 'Run the database update (migration 066) before setting raw-material TSCA overrides.';
            redirect($back);
            return;
        }
        $saved = TSCAService::writeRawMaterialOverride($db, $rmId, $status, (string) ($_POST['tsca_note'] ?? ''));
        if (isset($saved['error'])) {
            $_SESSION['_flash']['error'] = $saved['error'];
            redirect($back);
            return;
        }
        $code = $saved['code'];

        // The Section 15 TSCA sentence of every product using this raw
        // material may change: bump it and queue SDS updates.
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds([$rmId]);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds(
            [$rmId],
            current_user_id(),
            'TSCA raw-material override set to ' . $status . ' for ' . $code
        );

        $_SESSION['_flash']['success'] = "TSCA status for raw material {$code} set to '{$status}'." . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect($back);
    }

    /** Most rows one TSCA Review batch save takes. */
    private const TSCA_BATCH_MAX = 1000;

    /**
     * POST /determinations/tsca-batch (2026-10-21): save several TSCA
     * overrides from the TSCA Review at once — CAS overrides and
     * raw-material overrides, each row with its own status and note. The
     * rows come as one JSON field, 'payload' =
     *   {"cas": [{"cas_number", "tsca_status", "tsca_note"}, ...],
     *    "rm":  [{"raw_material_id", "tsca_status", "tsca_note"}, ...]},
     * so a long selection never meets PHP's max_input_vars. Rows that fail
     * validation are reported and skipped; the rest are written, and every
     * raw material they touch is bumped once, in one transaction (so a
     * failure leaves the rows on the review lists to retry). SDS Updates
     * queueing follows the commit; if it fails the flash says to run the
     * SDS Updates scan (as CasElementFlagSeeder::apply does).
     */
    public function saveTscaBatch(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db   = Database::getInstance();
        $back = '/determinations?tab=tsca';

        $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
        $casRows = is_array($payload) && is_array($payload['cas'] ?? null) ? array_values($payload['cas']) : [];
        $rmRows  = is_array($payload) && is_array($payload['rm'] ?? null) ? array_values($payload['rm']) : [];
        $total   = count($casRows) + count($rmRows);
        if ($total === 0) {
            $_SESSION['_flash']['error'] = 'No rows were selected to save.';
            redirect($back);
            return;
        }
        if ($total > self::TSCA_BATCH_MAX) {
            $_SESSION['_flash']['error'] = 'Save at most ' . self::TSCA_BATCH_MAX . " TSCA overrides at once ({$total} were selected).";
            redirect($back);
            return;
        }
        if ($rmRows !== [] && !TSCAService::hasRawMaterialOverrideColumns()) {
            $_SESSION['_flash']['error'] = 'Run the database update (migration 066) before setting raw-material TSCA overrides.';
            redirect($back);
            return;
        }

        $str    = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $errors = [];
        $cas    = [];   // canonical CAS => true
        $rms    = [];   // raw material id => code
        $db->beginTransaction();
        try {
            foreach ($casRows as $row) {
                $row = is_array($row) ? $row : [];
                $r   = TSCAService::writeCasOverride($db, $str($row['cas_number'] ?? ''), $str($row['tsca_status'] ?? ''), $str($row['tsca_note'] ?? ''));
                if (isset($r['error'])) {
                    $errors[] = $r['error'];
                } else {
                    $cas[$r['cas']] = true;
                }
            }
            foreach ($rmRows as $row) {
                $row  = is_array($row) ? $row : [];
                $rmId = (int) $str($row['raw_material_id'] ?? 0);
                $r    = TSCAService::writeRawMaterialOverride($db, $rmId, $str($row['tsca_status'] ?? ''), $str($row['tsca_note'] ?? ''));
                if (isset($r['error'])) {
                    $errors[] = $r['error'];
                } else {
                    $rms[$rmId] = $r['code'];
                }
            }
            // One bump for everything saved, committed with the overrides.
            $rmIds  = [];
            $bumped = 0;
            if ($cas !== [] || $rms !== []) {
                $rmIds  = array_values(array_unique(array_merge(TSCAService::rawMaterialIdsForCasMany(array_keys($cas)), array_keys($rms))));
                $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        $saved = count($cas) + count($rms);
        if ($saved > 0) {
            $queued = 0;
            try {
                $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds(
                    $rmIds,
                    current_user_id(),
                    'TSCA overrides saved from the TSCA Review (' . $saved . ')'
                );
            } catch (\Throwable $e) {
                $_SESSION['_flash']['error'] = 'The overrides were saved and their raw materials flagged for re-publish, but adding the products to SDS Updates failed ('
                    . $e->getMessage() . '). Run the scan on SDS Updates to queue them.';
            }
            $names = array_merge(array_map(static fn (string $c): string => 'CAS ' . $c, array_keys($cas)), array_values($rms));
            $_SESSION['_flash']['success'] = "Saved {$saved} TSCA override" . ($saved === 1 ? '' : 's') . ': ' . self::listForFlash($names, ', ') . '.'
                . self::bumpedTail($bumped) . self::queuedTail($queued);
        }
        if ($errors !== []) {
            $n = count($errors);
            $_SESSION['_flash']['warning'] = $n . ' row' . ($n === 1 ? ' was' : 's were') . ' not saved: ' . self::listForFlash($errors, ' ');
        }
        redirect($back);
    }

    /** Up to $max items joined for a flash message, with a "+N more" tail. */
    private static function listForFlash(array $items, string $glue, int $max = 10): string
    {
        $shown = implode($glue, array_slice($items, 0, $max));
        return count($items) > $max ? $shown . $glue . '… (+' . (count($items) - $max) . ' more)' : $shown;
    }

    /**
     * GET /determinations/element-flags — audit #19. The element-flag seed
     * dry run in the browser: CasElementFlagSeeder::plan() (the same numbers
     * scripts/seed-cas-element-flags.php prints without --confirm), rendered
     * as a table of every CAS whose flags would change, plus the Apply form.
     * Nothing is written here. ?force=1 previews with manual rows included.
     */
    public function elementFlagsSeedPreview(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');

        $force  = isset($_GET['force']) && (string) $_GET['force'] !== '0';
        $seeder = new CasElementFlagSeeder(Database::getInstance());
        $plan   = $seeder->plan($force);

        view('determinations/element-flags', [
            'pageTitle' => 'Seed Element Flags — Preview',
            'plan'      => $plan,
            'force'     => $force,
        ]);
    }

    /**
     * POST /determinations/element-flags/apply — audit #19. Applies the seed
     * previewed above through CasElementFlagSeeder::apply() (re-planned
     * against the live table), bumps the raw materials carrying a changed
     * CAS and, unless "no_queue" is ticked, queues SDS-update rows.
     */
    public function applyElementFlagsSeed(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();

        $force   = isset($_POST['force']);
        $noQueue = isset($_POST['no_queue']);

        set_time_limit(0);
        ignore_user_abort(true);

        $seeder = new CasElementFlagSeeder(Database::getInstance());
        try {
            $r = $seeder->apply([
                'force'  => $force,
                'queue'  => !$noQueue,
                'userId' => current_user_id(),
            ]);
        } catch (\RuntimeException $e) {
            // Transaction rolled back: nothing was written (flags or bumps).
            $_SESSION['_flash']['error'] = $e->getMessage();
            redirect('/determinations/element-flags');
        }

        // Flags and RM bumps are committed at this point — always record it,
        // even if the post-commit SDS queueing failed.
        AuditService::log('cas_master', 'element_flags', 'seed', CasElementFlagSeeder::summary($r) + [
            'changed_cas'       => $r['changedCas'],
            'post_commit_error' => $r['postCommitError'],
        ]);

        if ($r['postCommitError'] !== null) {
            $_SESSION['_flash']['error'] = sprintf(
                'Element flags were written (%d changed, %d raw material%s bumped) but %s '
                . 'The affected CAS are listed in the audit log; run the SDS Updates scan to queue the affected products.',
                $r['changed'],
                $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's',
                $r['postCommitError']
            );
            redirect('/determinations/element-flags');
        }

        $_SESSION['_flash']['success'] = sprintf(
            'Element flags seeded: %d changed, %d manual skipped; %d raw material%s bumped, %d SDS%s queued%s.',
            $r['changed'],
            $r['skippedManual'],
            $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's',
            $r['sdsQueued'], $r['sdsQueued'] === 1 ? '' : 's',
            $noQueue ? ' (SDS-update queue skipped)' : ''
        );
        redirect('/determinations/element-flags');
    }

    /**
     * POST /determinations/element-flags — audit #19. Sets the nitrogen /
     * sulfur / halogen flags that drive the Section 10 "Hazardous
     * decomposition products" sentence. A change is SDS content, so every
     * RM carrying the CAS is bumped (bulk-publish staleness) and the
     * affected published SDSs are queued, exactly like saveCasDescription().
     */
    public function saveCasElementFlags(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $cas = trim($_POST['cas_number'] ?? '');
        if ($cas === '') {
            $_SESSION['_flash']['error'] = 'CAS number is required.';
            redirect('/determinations?tab=descriptions');
            return;
        }

        $new = [
            'has_nitrogen' => isset($_POST['has_nitrogen']) ? 1 : 0,
            'has_sulfur'   => isset($_POST['has_sulfur']) ? 1 : 0,
            'has_halogen'  => isset($_POST['has_halogen']) ? 1 : 0,
        ];

        $existing = $db->fetch(
            "SELECT has_nitrogen, has_sulfur, has_halogen FROM cas_master WHERE cas_number = ?",
            [$cas]
        );
        if ($existing === null) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is not in the registry.";
            redirect('/determinations?tab=descriptions');
            return;
        }
        $old = array_map('intval', $existing);
        if ($old == $new) {
            $_SESSION['_flash']['success'] = "Element flags for CAS {$cas} unchanged.";
            redirect('/determinations?tab=descriptions');
            return;
        }

        $db->update('cas_master', $new + ['element_flags_source' => 'manual'], 'cas_number = ?', [$cas]);

        // Deliberate content change: Section 10 text changes for every product carrying this CAS.
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($cas);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
            [$cas],
            current_user_id(),
            "Section 10 element flags updated for {$cas}"
        );

        AuditService::log('cas_element_flags', $cas, 'update', ['before' => $old, 'after' => $new]);
        $_SESSION['_flash']['success'] = "Element flags for CAS {$cas} saved."
            . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/determinations?tab=descriptions');
    }

    /**
     * GET /determinations/tc-metals — audit #12. Dry run of the RCRA metal-flag
     * seed (CasTcMetalSeeder::plan(); the same rows scripts/seed-cas-tc-metals.php
     * prints without --confirm). Nothing is written. ?force=1 includes manual rows.
     */
    public function tcMetalsSeedPreview(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');

        $force = isset($_GET['force']) && (string) $_GET['force'] !== '0';
        $plan  = (new \SDS\Services\CasTcMetalSeeder(Database::getInstance()))->plan($force);

        view('determinations/tc-metals', [
            'pageTitle' => 'Seed RCRA Metal Flags — Preview',
            'plan'      => $plan,
            'force'     => $force,
        ]);
    }

    /**
     * POST /determinations/tc-metals/apply — audit #12. Applies the seed
     * (re-planned live), bumps the RMs carrying a changed CAS and, unless
     * "no_queue" is ticked, queues SDS-update rows.
     */
    public function applyTcMetalsSeed(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();

        $force   = isset($_POST['force']);
        $noQueue = isset($_POST['no_queue']);

        set_time_limit(0);
        ignore_user_abort(true);

        $seeder = new \SDS\Services\CasTcMetalSeeder(Database::getInstance());
        try {
            $r = $seeder->apply(['force' => $force, 'queue' => !$noQueue, 'userId' => current_user_id()]);
        } catch (\RuntimeException $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
            redirect('/determinations/tc-metals');
            return;
        }

        AuditService::log('cas_master', 'tc_metals', 'seed', \SDS\Services\CasTcMetalSeeder::summary($r) + [
            'changed_cas'       => $r['changedCas'],
            'post_commit_error' => $r['postCommitError'],
        ]);

        if ($r['postCommitError'] !== null) {
            $_SESSION['_flash']['error'] = sprintf(
                'RCRA metal flags were written (%d changed, %d raw material%s bumped) but %s '
                . 'The affected CAS are listed in the audit log; run the SDS Updates scan to queue the affected products.',
                $r['changed'], $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's', $r['postCommitError']
            );
            redirect('/determinations/tc-metals');
            return;
        }

        $_SESSION['_flash']['success'] = sprintf(
            'RCRA metal flags seeded: %d changed, %d manual skipped; %d raw material%s bumped, %d SDS%s queued%s.',
            $r['changed'], $r['skippedManual'],
            $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's',
            $r['sdsQueued'], $r['sdsQueued'] === 1 ? '' : 's',
            $noQueue ? ' (SDS-update queue skipped)' : ''
        );
        redirect('/determinations/tc-metals');
    }

    /**
     * POST /determinations/tc-metals — audit #12. Sets cas_master.tc_metals by
     * hand (CAS Descriptions tab, "RCRA metals"). Content change: bump + queue,
     * like saveCasElementFlags().
     */
    public function saveCasTcMetals(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $cas = trim($_POST['cas_number'] ?? '');
        if ($cas === '') {
            $_SESSION['_flash']['error'] = 'CAS number is required.';
            redirect('/determinations?tab=descriptions');
            return;
        }

        $raw     = trim((string) ($_POST['tc_metals'] ?? ''));
        $unknown = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $tok) {
            if ($tok !== '' && !in_array(ucfirst(strtolower($tok)), \SDS\Services\CasElementFlagger::TC_METALS, true)) {
                $unknown[] = $tok;
            }
        }
        if ($unknown !== []) {
            $_SESSION['_flash']['error'] = 'Unknown RCRA metal symbol(s): ' . implode(', ', $unknown)
                . '. Use As, Ba, Cd, Cr, Pb, Hg, Se, Ag (comma-separated), or leave blank for none.';
            redirect('/determinations?tab=descriptions');
            return;
        }
        $new = \SDS\Services\CasElementFlagger::parseTcMetals($raw);

        $existing = $db->fetch("SELECT tc_metals FROM cas_master WHERE cas_number = ?", [$cas]);
        if ($existing === null) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is not in the registry.";
            redirect('/determinations?tab=descriptions');
            return;
        }
        $old = \SDS\Services\CasElementFlagger::parseTcMetals($existing['tc_metals'] ?? null);
        if ($old === $new) {
            $_SESSION['_flash']['success'] = "RCRA metal flags for CAS {$cas} unchanged.";
            redirect('/determinations?tab=descriptions');
            return;
        }

        $db->update('cas_master', ['tc_metals' => implode(',', $new), 'tc_metals_source' => 'manual'], 'cas_number = ?', [$cas]);

        // Deliberate content change: Section 13 changes for every product carrying this CAS.
        $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($cas);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
            [$cas],
            current_user_id(),
            "Section 13 RCRA metal flags updated for {$cas}"
        );

        AuditService::log('cas_tc_metals', $cas, 'update', ['before' => $old, 'after' => $new]);
        $_SESSION['_flash']['success'] = "RCRA metal flags for CAS {$cas} saved."
            . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/determinations?tab=descriptions');
    }

    /**
     * POST /determinations/stot — A12(b) / T4a. Sets the STOT target organs and
     * route of a CAS: single exposure (H370/H371) and repeated exposure
     * (H372/H373). Blank organs = the generic GHS statement, as before. A change
     * is SDS content (Sections 2, 4, 11), so every RM carrying the CAS is bumped
     * (bulk-publish staleness) and affected published SDSs are queued, like
     * saveCasElementFlags().
     */
    public function saveCasStot(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $saved = \SDS\Services\StotTargetOrgans::writeCasStot($db, (string) ($_POST['cas_number'] ?? ''), $_POST);
        if (isset($saved['error'])) {
            $_SESSION['_flash']['error'] = $saved['error'];
            redirect('/determinations?tab=stot');
            return;
        }
        $cas = $saved['cas'];
        if (!$saved['changed']) {
            $_SESSION['_flash']['success'] = "STOT target organs for CAS {$cas} unchanged.";
            redirect('/determinations?tab=stot');
            return;
        }
        if (!$saved['content']) {
            // Only a "not specified" mark changed: the sheet prints the same generic statement.
            $_SESSION['_flash']['success'] = "STOT target organs for CAS {$cas} saved. The printed text is unchanged, so nothing was flagged for re-publish.";
            redirect('/determinations?tab=stot');
            return;
        }

        // Deliberate content change: Sections 2, 4 and 11 change for every
        // product whose H370-H373 come from this CAS (matched in any spelling).
        $rmIds  = TSCAService::rawMaterialIdsForCas($cas);
        $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
        $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds(
            $rmIds,
            current_user_id(),
            "STOT target organs updated for {$cas}"
        );

        $_SESSION['_flash']['success'] = "STOT target organs for CAS {$cas} saved."
            . self::bumpedTail($bumped) . self::queuedTail($queued);
        redirect('/determinations?tab=stot');
    }

    /** Most substances one STOT batch save takes. */
    private const STOT_BATCH_MAX = 1000;

    /**
     * POST /determinations/stot-batch (2026-10-21): save the target organs
     * of several substances edited on the STOT tab at once. 'payload' =
     *   {"rows": [{"cas_number", "stot_se_organs": [...], "stot_se_route", "stot_se_not_specified",
     *              "stot_re_organs": [...], "stot_re_route", "stot_re_not_specified"}, ...]}
     * (one JSON field, so a long batch never meets max_input_vars). Rows
     * that fail validation are reported and skipped; the rest, and the bump
     * of every raw material carrying a CAS whose organs or route changed
     * (not one where only a "not specified" mark did), are written in one
     * transaction; SDS Updates queueing follows (as saveTscaBatch()).
     */
    public function saveCasStotBatch(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db   = Database::getInstance();
        $back = '/determinations?tab=stot';

        $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
        $rows    = is_array($payload) && is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];
        if ($rows === []) {
            $_SESSION['_flash']['error'] = 'No STOT changes were sent.';
            redirect($back);
            return;
        }
        if (count($rows) > self::STOT_BATCH_MAX) {
            $_SESSION['_flash']['error'] = 'Save at most ' . self::STOT_BATCH_MAX . ' substances at once (' . count($rows) . ' were sent).';
            redirect($back);
            return;
        }

        $str       = static fn ($v): string => is_scalar($v) ? (string) $v : '';
        $errors    = [];
        $changed   = [];   // canonical CAS => true
        $content   = [];   // canonical CAS => true: organs or a route changed (a "not specified" mark alone prints nothing new)
        $seen      = [];   // canonical CAS => true: a second row for one CAS would overwrite the first
        $unchanged = 0;
        $db->beginTransaction();
        try {
            foreach ($rows as $row) {
                $row   = is_array($row) ? $row : [];
                $canon = TSCAService::normaliseCas($str($row['cas_number'] ?? ''));
                if ($canon !== '' && isset($seen[$canon])) {
                    $errors[] = "CAS {$canon} was sent twice; only its first row was saved.";
                    continue;
                }
                $seen[$canon] = true;
                $values = [];
                foreach (['se', 're'] as $x) {
                    $values['stot_' . $x . '_organs'] = is_array($row['stot_' . $x . '_organs'] ?? null) ? $row['stot_' . $x . '_organs'] : [];
                    $values['stot_' . $x . '_route']  = $str($row['stot_' . $x . '_route'] ?? '');
                    $values['stot_' . $x . '_not_specified'] = !empty($row['stot_' . $x . '_not_specified']) ? 1 : 0;   // migration 067
                }
                $r = \SDS\Services\StotTargetOrgans::writeCasStot($db, $str($row['cas_number'] ?? ''), $values);
                if (isset($r['error'])) {
                    $errors[] = $r['error'] . ($str($row['cas_number'] ?? '') !== '' ? ' (' . $str($row['cas_number']) . ')' : '');
                } elseif ($r['changed']) {
                    $changed[$r['cas']] = true;
                    if ($r['content']) {
                        $content[$r['cas']] = true;
                    }
                } else {
                    $unchanged++;
                }
            }
            // One bump for every CAS whose printed organs or route changed, committed with them.
            $rmIds  = [];
            $bumped = 0;
            if ($content !== []) {
                $rmIds  = TSCAService::rawMaterialIdsForCasMany(array_keys($content));
                $bumped = \SDS\Services\RegulatoryListBumper::bumpRawMaterialIds($rmIds);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }

        $n = count($changed);
        if ($n > 0) {
            $queued = 0;
            try {
                if ($rmIds !== []) {
                    $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByRawMaterialIds($rmIds, current_user_id(), 'STOT target organs updated (' . count($content) . ' CAS)');
                }
            } catch (\Throwable $e) {
                $_SESSION['_flash']['error'] = 'The target organs were saved and their raw materials flagged for re-publish, but adding the products to SDS Updates failed ('
                    . $e->getMessage() . '). Run the scan on SDS Updates to queue them.';
            }
            $_SESSION['_flash']['success'] = "Saved STOT target organs for {$n} CAS: " . self::listForFlash(array_keys($changed), ', ') . '.'
                . ($unchanged > 0 ? " {$unchanged} unchanged." : '') . self::bumpedTail($bumped) . self::queuedTail($queued);
        } elseif ($errors === []) {
            $_SESSION['_flash']['success'] = 'No STOT target organs changed.';
        }
        if ($errors !== []) {
            $e = count($errors);
            $_SESSION['_flash']['warning'] = $e . ' substance' . ($e === 1 ? ' was' : 's were') . ' not saved: ' . self::listForFlash($errors, ' ');
        }
        redirect($back);
    }

    /**
     * GET /determinations/acrylate-flags — A12(a). Dry run of the acrylate-flag
     * seed (CasAcrylateFlagSeeder::plan(); the same rows
     * scripts/seed-cas-acrylate-flags.php prints without --confirm). Nothing
     * is written. ?force=1 includes manual rows.
     */
    public function acrylateFlagsSeedPreview(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');

        $force = isset($_GET['force']) && (string) $_GET['force'] !== '0';
        $plan  = (new \SDS\Services\CasAcrylateFlagSeeder(Database::getInstance()))->plan($force);

        view('determinations/acrylate-flags', [
            'pageTitle' => 'Seed Acrylate Flags — Preview',
            'plan'      => $plan,
            'force'     => $force,
        ]);
    }

    /**
     * POST /determinations/acrylate-flags/apply — A12(a). Applies the seed
     * (re-planned live); bumps only the RMs whose acrylate detection changes
     * and, unless "no_queue" is ticked, queues SDS-update rows for them.
     */
    public function applyAcrylateFlagsSeed(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();

        $force   = isset($_POST['force']);
        $noQueue = isset($_POST['no_queue']);

        set_time_limit(0);
        ignore_user_abort(true);

        $seeder = new \SDS\Services\CasAcrylateFlagSeeder(Database::getInstance());
        try {
            $r = $seeder->apply(['force' => $force, 'queue' => !$noQueue, 'userId' => current_user_id()]);
        } catch (\RuntimeException $e) {
            $_SESSION['_flash']['error'] = $e->getMessage();
            redirect('/determinations/acrylate-flags');
            return;
        }

        AuditService::log('cas_master', 'acrylate_flags', 'seed', \SDS\Services\CasAcrylateFlagSeeder::summary($r) + [
            'changed_cas'       => $r['changedCas'],
            'bump_cas'          => $r['bumpCas'],
            'post_commit_error' => $r['postCommitError'],
        ]);

        if ($r['postCommitError'] !== null) {
            $_SESSION['_flash']['error'] = sprintf(
                'Acrylate flags were written (%d changed, %d raw material%s bumped) but %s '
                . 'The affected CAS are listed in the audit log; run the SDS Updates scan to queue the affected products.',
                $r['changed'], $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's', $r['postCommitError']
            );
            redirect('/determinations/acrylate-flags');
            return;
        }

        $_SESSION['_flash']['success'] = sprintf(
            'Acrylate flags seeded: %d changed (%d change sheet text), %d manual skipped; %d raw material%s bumped, %d SDS%s queued%s.',
            $r['changed'], $r['textChanges'], $r['skippedManual'],
            $r['rmsBumped'], $r['rmsBumped'] === 1 ? '' : 's',
            $r['sdsQueued'], $r['sdsQueued'] === 1 ? '' : 's',
            $noQueue ? ' (SDS-update queue skipped)' : ''
        );
        redirect('/determinations/acrylate-flags');
    }

    /**
     * POST /determinations/acrylate — A12(a). Sets cas_master.is_acrylate by
     * hand (CAS Descriptions, "Acrylate" column): ticked = 1, unticked = 0 (an
     * explicit "not an acrylate" that beats the name rule and the legacy
     * list); acrylate_source = 'manual'. Bump + queue only when the effective
     * detection changes for any name a sheet tests (Prop 65 / registry name or a
     * constituent name; CasAcrylateFlagSeeder::detectionChanges()) (a save that
     * confirms what the sheets already detect
     * is metadata only, raw_materials.updated_at untouched).
     */
    public function saveCasAcrylateFlag(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $cas = trim($_POST['cas_number'] ?? '');
        if ($cas === '') {
            $_SESSION['_flash']['error'] = 'CAS number is required.';
            redirect('/determinations?tab=descriptions');
            return;
        }

        $existing = $db->fetch(
            "SELECT cm.is_acrylate, cm.acrylate_source, cm.preferred_name,
                    (SELECT p.chemical_name FROM prop65_list p
                      WHERE p.cas_number = cm.cas_number AND p.chemical_name <> '' LIMIT 1) AS prop65_name
             FROM cas_master cm
             WHERE cm.cas_number = ?",
            [$cas]
        );
        if ($existing === null) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is not in the registry.";
            redirect('/determinations?tab=descriptions');
            return;
        }

        $new     = isset($_POST['is_acrylate']) ? 1 : 0;
        $oldBool = \SDS\Services\UVAcrylateRulePack::flagValue($existing['is_acrylate'] ?? null);
        $old     = $oldBool === null ? null : (int) $oldBool;
        if ($old === $new && ($existing['acrylate_source'] ?? null) === 'manual') {
            $_SESSION['_flash']['success'] = "Acrylate flag for CAS {$cas} unchanged.";
            redirect('/determinations?tab=descriptions');
            return;
        }

        // The name a finished-good sheet prints for this CAS: Prop 65 name, then the
        // registry description; resale sheets (and FG rows with both blank) test the
        // constituent's own chemical_name, so every distinct one counts as well.
        $sheetName = trim((string) ($existing['prop65_name'] ?? ''));
        if ($sheetName === '') {
            $sheetName = trim((string) ($existing['preferred_name'] ?? ''));
        }
        $sheetNames = [$sheetName];
        foreach ($db->fetchAll(
            "SELECT DISTINCT chemical_name FROM raw_material_constituents WHERE cas_number = ? AND chemical_name <> ''",
            [$cas]
        ) as $nr) {
            $sheetNames[] = (string) $nr['chemical_name'];
        }
        $before = \SDS\Services\UVAcrylateRulePack::effectiveFlag($old, $cas, $sheetName);
        $textChange = \SDS\Services\CasAcrylateFlagSeeder::detectionChanges($old, $new, $cas, $sheetNames);

        $db->update('cas_master', ['is_acrylate' => $new, 'acrylate_source' => 'manual'], 'cas_number = ?', [$cas]);

        $tail = ' No sheet text changes.';
        if ($textChange) {
            // Content change: the Section 4 acrylate names of UV products carrying this CAS.
            $bumped = \SDS\Services\RegulatoryListBumper::bumpByCas($cas);
            $queued = \SDS\Services\RegulatoryListBumper::queueSdsUpdatesByCas(
                [$cas],
                current_user_id(),
                "Acrylate flag updated for {$cas}"
            );
            $tail = self::bumpedTail($bumped) . self::queuedTail($queued);
        }

        AuditService::log('cas_acrylate_flag', $cas, 'update', ['before' => $old, 'after' => $new, 'detected_before' => $before]);
        $_SESSION['_flash']['success'] = "Acrylate flag for CAS {$cas} saved." . $tail;
        redirect('/determinations?tab=descriptions');
    }

    public function createDetermination(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');

        // Pre-fill CAS number if passed via query string (from the needs-determination list)
        $prefillCas = trim($_GET['cas'] ?? '');
        $item = null;
        if ($prefillCas !== '') {
            $item = ['cas_number' => $prefillCas];

            // Pre-load federal data if available
            $federalDet = $this->buildFederalPrefill($prefillCas);
            if ($federalDet !== null) {
                $item['determination'] = $federalDet;
            }
        }

        view('admin/determination-form', [
            'pageTitle' => 'New CAS Number Determination',
            'item'      => $item,
            'mode'      => 'create',
        ]);
    }

    /**
     * Look up federal hazard classifications and exposure limits for a CAS
     * number and build a determination-compatible data structure to pre-fill
     * the form.
     *
     * @return array|null  Null if no federal data exists.
     */
    private function buildFederalPrefill(string $cas): ?array
    {
        $db = Database::getInstance();

        // Fetch federal hazard classifications
        $hazardRows = $db->fetchAll(
            "SELECT hc.class_name, hc.category, hc.signal_word,
                    hc.h_statements_json, hc.p_statements_json, hc.pictograms_json
             FROM hazard_classifications hc
             JOIN hazard_source_records hsr ON hsr.id = hc.hazard_source_record_id
             WHERE hc.cas_number = ? AND hsr.is_current = 1
             ORDER BY hsr.retrieved_at DESC",
            [$cas]
        );

        // Fetch federal exposure limits
        $limitRows = $db->fetchAll(
            "SELECT el.limit_type, el.value, el.units, el.notes
             FROM exposure_limits el
             JOIN hazard_source_records hsr ON hsr.id = el.hazard_source_record_id
             WHERE el.cas_number = ? AND hsr.is_current = 1",
            [$cas]
        );

        if (empty($hazardRows) && empty($limitRows)) {
            return null;
        }

        // Map federal hazard data to GHS determination keys
        $ghsData = \SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS;
        $selectedHazards = [];
        $allHCodes = [];
        $allPCodes = [];
        $pictograms = [];
        $signalWord = null;
        $signalHierarchy = ['Danger' => 2, 'Warning' => 1];

        foreach ($hazardRows as $row) {
            $className = $row['class_name'] ?? '';
            $category  = $row['category'] ?? '';

            // Try to match to a GHS_DATA key ("ClassName - Category")
            $matchKey = $className . ' - ' . $category;
            if (isset($ghsData[$matchKey])) {
                $selectedHazards[] = $matchKey;
            }

            // Collect H-codes from federal data
            $hStmts = json_decode($row['h_statements_json'] ?? '[]', true);
            if (is_array($hStmts)) {
                foreach ($hStmts as $stmt) {
                    $code = is_string($stmt) ? $stmt : ($stmt['code'] ?? '');
                    if ($code !== '') {
                        $allHCodes[$code] = true;
                    }
                }
            }

            // Collect P-codes from federal data
            $pStmts = json_decode($row['p_statements_json'] ?? '[]', true);
            if (is_array($pStmts)) {
                foreach ($pStmts as $stmt) {
                    $code = \SDS\Services\GHSStatements::normalisePCode(is_string($stmt) ? $stmt : (string) ($stmt['code'] ?? '')); // #39
                    if ($code !== '') {
                        $allPCodes[$code] = true;
                    }
                }
            }

            // Collect pictograms
            $pics = json_decode($row['pictograms_json'] ?? '[]', true);
            if (is_array($pics)) {
                foreach ($pics as $p) {
                    $pictograms[$p] = true;
                }
            }

            // Signal word (highest priority wins)
            $sw = $row['signal_word'] ?? null;
            if ($sw !== null) {
                $newPri = $signalHierarchy[$sw] ?? 0;
                $curPri = $signalWord ? ($signalHierarchy[$signalWord] ?? 0) : 0;
                if ($newPri > $curPri) {
                    $signalWord = $sw;
                }
            }
        }

        $selectedHazards = array_values(array_unique($selectedHazards));

        // Build exposure limits array
        $exposureLimits = [];
        foreach ($limitRows as $el) {
            if (empty($el['value'])) {
                continue;
            }
            $exposureLimits[] = [
                'limit_type' => $el['limit_type'] ?? '',
                'value'      => $el['value'] ?? '',
                'units'      => $el['units'] ?? 'mg/m3',
                'notes'      => $el['notes'] ?? '',
            ];
        }

        // Apply pictogram precedence
        $pictogramKeys = array_keys($pictograms);
        if (in_array('GHS06', $pictogramKeys) || in_array('GHS05', $pictogramKeys)) {
            $pictogramKeys = array_filter($pictogramKeys, fn($p) => $p !== 'GHS07');
        }
        sort($pictogramKeys);

        $hCodes = array_keys($allHCodes);
        sort($hCodes);
        $pCodes = array_keys($allPCodes);
        sort($pCodes);

        return [
            'selected_hazards' => json_encode($selectedHazards),
            'hazard_classes'   => '',
            'signal_word'      => $signalWord ?? '',
            'h_statements'     => implode(', ', $hCodes),
            'p_statements'     => implode(', ', $pCodes),
            'pictograms'       => implode(', ', $pictogramKeys),
            'exposure_limits'  => json_encode($exposureLimits),
            'basis'            => 'Pre-loaded from federal source data',
        ];
    }

    public function storeDetermination(): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $cas = trim($_POST['cas_number'] ?? '');
        $rationale = trim($_POST['rationale_text'] ?? '');

        if ($cas === '' || $rationale === '') {
            $_SESSION['_flash']['error'] = 'CAS number and rationale are required.';
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/determinations/create');
            return;
        }

        $determination = $this->buildDeterminationJson();

        $id = $db->insert('competent_person_determinations', [
            'cas_number'         => $cas,
            'jurisdiction'       => trim($_POST['jurisdiction'] ?? 'US'),
            'determination_json' => json_encode($determination),
            'rationale_text'     => $rationale,
            'is_active'          => 1,
            'created_by'         => current_user_id(),
        ]);

        AuditService::log('competent_determination', $id, 'create', ['cas' => $cas]);
        $_SESSION['_flash']['success'] = "Determination created for CAS {$cas}.";
        redirect('/determinations');
    }

    public function editDetermination(string $id): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        $db = Database::getInstance();

        $item = $db->fetch(
            "SELECT cpd.*, u.display_name AS created_by_name
             FROM competent_person_determinations cpd
             LEFT JOIN users u ON u.id = cpd.created_by
             WHERE cpd.id = ?",
            [(int) $id]
        );
        if (!$item) {
            $_SESSION['_flash']['error'] = 'Determination not found.';
            redirect('/determinations');
            return;
        }
        $item['determination'] = json_decode($item['determination_json'] ?? '{}', true);

        // Raw materials that carry this CAS — useful when reviewing a
        // determination to see what's actually affected. Flag which ones
        // are in-use by any current formula so the operator knows where
        // changes will propagate.
        $rawMaterials = $db->fetchAll(
            "SELECT rm.id,
                    rm.internal_code,
                    rm.supplier,
                    rm.supplier_product_name,
                    EXISTS (
                        SELECT 1 FROM formula_lines fl
                        JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1
                        WHERE fl.raw_material_id = rm.id
                    ) AS in_formula
             FROM raw_material_constituents rmc
             JOIN raw_materials rm ON rm.id = rmc.raw_material_id
             WHERE rmc.cas_number = ?
             GROUP BY rm.id, rm.internal_code, rm.supplier, rm.supplier_product_name
             ORDER BY rm.internal_code",
            [$item['cas_number']]
        );

        view('admin/determination-form', [
            'pageTitle'    => 'Edit CAS Determination: ' . $item['cas_number'],
            'item'         => $item,
            'mode'         => 'edit',
            'rawMaterials' => $rawMaterials,
        ]);
    }

    public function updateDetermination(string $id): void
    {
        $this->requirePageAccess('cas_determinations', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $determination = $this->buildDeterminationJson();
        $stored        = $db->fetch("SELECT determination_json FROM competent_person_determinations WHERE id = ?", [(int) $id]);

        $db->update('competent_person_determinations', [
            'rationale_text'     => trim($_POST['rationale_text'] ?? ''),
            'determination_json' => \SDS\Services\GHSHelper::determinationJsonForUpdate($determination, $stored['determination_json'] ?? null),
            'is_active'          => isset($_POST['is_active']) ? 1 : 0,
            'approved_by'        => !empty($_POST['mark_approved']) ? current_user_id() : null,
        ], 'id = ?', [(int) $id]);

        AuditService::log('competent_determination', $id, 'update');
        $_SESSION['_flash']['success'] = 'Determination updated.';
        redirect('/determinations');
    }

    /**
     * Build the determination JSON from the admin's CAS determination form.
     * Thin wrapper around the shared GHSHelper — delegates merging of
     * H/P/pictogram/signal-word data from $_POST.
     */
    private function buildDeterminationJson(): array
    {
        return \SDS\Services\GHSHelper::buildDeterminationJson($_POST);
    }

    /* ------------------------------------------------------------------
     *  Pictograms
     * ----------------------------------------------------------------*/

    public function pictograms(): void
    {
        $this->requirePageAccess('pictograms');

        $codes = \SDS\Services\PictogramHelper::ALL_CODES;
        $names = \SDS\Services\PictogramHelper::NAMES;

        $items = [];
        foreach ($codes as $code) {
            $items[] = [
                'code'       => $code,
                'name'       => $names[$code] ?? $code,
                'web_path'   => \SDS\Services\PictogramHelper::getWebPath($code),
                'has_custom' => \SDS\Services\PictogramHelper::hasCustomUpload($code),
            ];
        }

        view('admin/pictograms', [
            'pageTitle' => 'Pictograms',
            'items'     => $items,
        ]);
    }

    public function uploadPictogram(string $code): void
    {
        $this->requirePageAccess('pictograms', 'full');
        CSRF::validateRequest();

        if (!in_array($code, \SDS\Services\PictogramHelper::ALL_CODES, true)) {
            $_SESSION['_flash']['error'] = 'Invalid pictogram code.';
            redirect('/admin/pictograms');
            return;
        }

        if (empty($_FILES['pictogram_file']) || $_FILES['pictogram_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['_flash']['error'] = 'No file uploaded or upload error.';
            redirect('/admin/pictograms');
            return;
        }

        $file = $_FILES['pictogram_file'];

        // Validate size (2 MB max)
        if ($file['size'] > 2 * 1024 * 1024) {
            $_SESSION['_flash']['error'] = 'File is too large. Maximum size is 2 MB.';
            redirect('/admin/pictograms');
            return;
        }

        // Validate MIME type
        $allowed = ['image/png', 'image/jpeg', 'image/gif'];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        if (!in_array($mime, $allowed, true)) {
            $_SESSION['_flash']['error'] = 'Invalid file type. Only PNG, JPG, and GIF are accepted.';
            redirect('/admin/pictograms');
            return;
        }

        // Validate pixel size: the labels convert the upload with GD, which
        // holds every pixel in memory (a small file can be a huge picture).
        $dims = @getimagesize($file['tmp_name']);
        if (is_array($dims) && (int) $dims[0] * (int) $dims[1] > \SDS\Services\PictogramHelper::UPLOAD_MAX_PIXELS) {
            $_SESSION['_flash']['error'] = sprintf('The image is %d x %d pixels. A pictogram may have at most %d megapixels (for example 5000 x 5000).',
                (int) $dims[0], (int) $dims[1], intdiv(\SDS\Services\PictogramHelper::UPLOAD_MAX_PIXELS, 1000000));
            redirect('/admin/pictograms');
            return;
        }

        $extMap = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'];
        $ext = $extMap[$mime];

        // Delete any existing custom upload for this code
        \SDS\Services\PictogramHelper::deleteCustomUpload($code);

        // Save the new file
        $uploadDir = \SDS\Services\PictogramHelper::getUploadDir();
        $destPath = $uploadDir . '/' . $code . '.' . $ext;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            $_SESSION['_flash']['error'] = 'Failed to save the uploaded file.';
            redirect('/admin/pictograms');
            return;
        }

        $name = \SDS\Services\PictogramHelper::NAMES[$code] ?? $code;
        AuditService::log('pictogram', 0, 'upload', ['code' => $code, 'name' => $name]);
        $_SESSION['_flash']['success'] = "Pictogram \"{$name}\" ({$code}) updated successfully.";
        redirect('/admin/pictograms');
    }

    public function deletePictogram(string $code): void
    {
        $this->requirePageAccess('pictograms', 'full');
        CSRF::validateRequest();

        if (!in_array($code, \SDS\Services\PictogramHelper::ALL_CODES, true)) {
            $_SESSION['_flash']['error'] = 'Invalid pictogram code.';
            redirect('/admin/pictograms');
            return;
        }

        \SDS\Services\PictogramHelper::deleteCustomUpload($code);

        $name = \SDS\Services\PictogramHelper::NAMES[$code] ?? $code;
        AuditService::log('pictogram', 0, 'revert', ['code' => $code, 'name' => $name]);
        $_SESSION['_flash']['success'] = "Pictogram \"{$name}\" ({$code}) reverted to default.";
        redirect('/admin/pictograms');
    }

    /* ------------------------------------------------------------------
     *  Federal Data
     * ----------------------------------------------------------------*/

    /**
     * GET /admin/echa-import — ECHA CLP Annex VI M-factor import page.
     * Shows current M-factor count, last-imported file, and an upload
     * form. Upload drops the CSV at seeds/echa_m_factors.csv and runs
     * import-echa-m-factors.php.
     */
    public function echaImport(): void
    {
        $this->requirePageAccess('federal_data');

        $db = Database::getInstance();

        // Current state: how many hazard_classifications rows carry an
        // M-factor value, and when was the last import?
        $counts = $db->fetch(
            "SELECT
                SUM(CASE WHEN m_factor_acute   IS NOT NULL THEN 1 ELSE 0 END) AS acute_cnt,
                SUM(CASE WHEN m_factor_chronic IS NOT NULL THEN 1 ELSE 0 END) AS chronic_cnt
             FROM hazard_classifications"
        );

        $csvPath = App::basePath() . '/seeds/echa_m_factors.csv';
        $csvExists = file_exists($csvPath);
        $csvMtime  = $csvExists ? date('Y-m-d H:i:s', filemtime($csvPath)) : null;
        $csvSize   = $csvExists ? filesize($csvPath) : 0;

        view('admin/echa-import', [
            'pageTitle'  => 'ECHA M-Factor Import',
            'acuteCount'   => (int) ($counts['acute_cnt']   ?? 0),
            'chronicCount' => (int) ($counts['chronic_cnt'] ?? 0),
            'csvExists'  => $csvExists,
            'csvMtime'   => $csvMtime,
            'csvSize'    => $csvSize,
            'flash'      => $_SESSION['_flash']['echa'] ?? null,
        ]);
        unset($_SESSION['_flash']['echa']);
    }

    /**
     * POST /admin/echa-import/upload — accept a CSV upload, save it to
     * seeds/echa_m_factors.csv, run the import script, and display the
     * results. Idempotent — upload the same file twice and no new
     * synthetic rows are created.
     */
    public function uploadEchaCsv(): void
    {
        $this->requirePageAccess('federal_data', 'full');
        CSRF::validateRequest();

        $file = $_FILES['echa_csv'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $_SESSION['_flash']['echa'] = ['type' => 'error', 'msg' => 'No file uploaded, or upload failed.'];
            redirect('/admin/echa-import');
        }

        // Sanity check: must be CSV-ish (size, extension). Don't verify
        // full schema here — import-echa-m-factors.php does that and
        // reports specific parse problems per row.
        $name = (string) ($file['name'] ?? '');
        $ext  = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt'], true)) {
            $_SESSION['_flash']['echa'] = ['type' => 'error', 'msg' => "File must be .csv (got .{$ext}). If you have an .xls/.xlsx, open in Excel and Save As CSV UTF-8 first."];
            redirect('/admin/echa-import');
        }
        if ((int) $file['size'] > 50 * 1024 * 1024) {
            $_SESSION['_flash']['echa'] = ['type' => 'error', 'msg' => 'File is too large (>50 MB). ECHA Annex VI Table 3 is typically <5 MB as CSV.'];
            redirect('/admin/echa-import');
        }

        // Save to seeds/echa_m_factors.csv, overwriting any prior import.
        $dest = App::basePath() . '/seeds/echa_m_factors.csv';
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            $_SESSION['_flash']['echa'] = ['type' => 'error', 'msg' => 'Failed to save uploaded file. Check filesystem permissions on seeds/.'];
            redirect('/admin/echa-import');
        }

        // Run import synchronously, capture output.
        $script = App::basePath() . '/scripts/import-echa-m-factors.php';
        $cmd = escapeshellarg(\php_cli_binary()) . ' '
             . escapeshellarg($script) . ' '
             . escapeshellarg($dest) . ' 2>&1';

        $output = shell_exec($cmd);
        $exit   = 0;  // shell_exec doesn't return exit code; rely on output patterns

        AuditService::log('echa_import', basename($dest), 'upload', [
            'size'   => (int) $file['size'],
            'summary' => self::extractEchaSummary((string) $output),
        ]);

        $_SESSION['_flash']['echa'] = [
            'type'   => 'success',
            'msg'    => 'Import complete.',
            'output' => (string) $output,
        ];
        redirect('/admin/echa-import');
    }

    /**
     * Pull the "Summary" section out of the import script's stdout so
     * the audit log captures row counts without storing the whole dump.
     */
    private static function extractEchaSummary(string $output): string
    {
        if (preg_match('/=== Summary ===(.*)$/s', $output, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    public function federalData(): void
    {
        $this->requirePageAccess('federal_data');

        $db = Database::getInstance();

        $sources = $db->fetchAll(
            "SELECT source_name, COUNT(*) AS record_count, MAX(retrieved_at) AS last_refresh
             FROM hazard_source_records
             GROUP BY source_name
             ORDER BY source_name"
        );

        $refreshLog = $db->fetchAll(
            "SELECT * FROM dataset_refresh_log ORDER BY started_at DESC LIMIT 20"
        );

        view('admin/federal-data', [
            'pageTitle'  => 'Federal Data Sources',
            'sources'    => $sources,
            'refreshLog' => $refreshLog,
        ]);
    }

    public function refreshFederalData(): void
    {
        $this->requirePageAccess('federal_data', 'full');
        CSRF::validateRequest();

        $source = $_POST['source'] ?? '';
        $db = Database::getInstance();

        // Get all unique CAS numbers in the system
        $casList = array_column(
            $db->fetchAll("SELECT DISTINCT cas_number FROM raw_material_constituents ORDER BY cas_number"),
            'cas_number'
        );

        // Log the refresh
        $logId = $db->insert('dataset_refresh_log', [
            'source_name' => $source ?: 'all',
            'status'      => 'running',
        ]);

        try {
            $results = ['success' => [], 'failed' => []];

            if ($source === 'pubchem' || $source === '') {
                $connector = new PubChemConnector();
                $r = $connector->refreshAll($casList);
                $results['success'] = array_merge($results['success'], $r['success']);
                $results['failed']  = array_merge($results['failed'], $r['failed']);
            }

            if ($source === 'niosh' || $source === '') {
                $connector = new NIOSHConnector();
                $r = $connector->refreshAll($casList);
                $results['success'] = array_merge($results['success'], $r['success']);
                $results['failed']  = array_merge($results['failed'], $r['failed']);
            }

            $db->update('dataset_refresh_log', [
                'finished_at'       => date('Y-m-d H:i:s'),
                'status'            => empty($results['failed']) ? 'success' : 'partial',
                'records_processed' => count($casList),
                'records_updated'   => count($results['success']),
                'details_json'      => json_encode($results),
            ], 'id = ?', [$logId]);

            $msg = count($results['success']) . ' CAS records refreshed.';
            if (!empty($results['failed'])) {
                $msg .= ' ' . count($results['failed']) . ' failed.';
            }
            // Failures make it a warning: it stays until closed (only success
            // messages fade).
            $_SESSION['_flash'][empty($results['failed']) ? 'success' : 'warning'] = $msg;
        } catch (\Throwable $e) {
            $db->update('dataset_refresh_log', [
                'finished_at'  => date('Y-m-d H:i:s'),
                'status'       => 'error',
                'details_json' => json_encode(['error' => $e->getMessage()]),
            ], 'id = ?', [$logId]);

            $_SESSION['_flash']['error'] = 'Refresh failed: ' . $e->getMessage();
        }

        redirect('/admin/federal-data');
    }

    /* ------------------------------------------------------------------
     *  Audit Log
     * ----------------------------------------------------------------*/

    public function auditLog(): void
    {
        $this->requireAdmin();

        $filters = [
            'entity_type' => $_GET['entity_type'] ?? '',
            'action'      => $_GET['action'] ?? '',
            'from'        => $_GET['from'] ?? '',
            'to'          => $_GET['to'] ?? '',
            'page'        => (int) ($_GET['page'] ?? 1),
            'per_page'    => 50,
        ];

        $entries = AuditService::getEntries($filters);
        $total   = AuditService::count($filters);

        view('admin/audit-log', [
            'pageTitle' => 'Audit Log',
            'entries'   => $entries,
            'total'     => $total,
            'filters'   => $filters,
            'pages'     => (int) ceil($total / $filters['per_page']),
        ]);
    }

    /* ------------------------------------------------------------------
     *  SDS Versions Management
     * ----------------------------------------------------------------*/

    public function sdsVersions(): void
    {
        $this->requireAdmin();

        $search = trim($_GET['search'] ?? '');

        $db = Database::getInstance();

        // Resale and resale-alias sheets (finished_good_id NULL, raw_material_id
        // set) are listed too, so an admin can retire old sheets of an item
        // later marked No SDS required (migration 064).
        $sql = "SELECT " . \SDS\Services\SDSAutoSendService::sheetColumns('sv') . ",
                       COALESCE(fg.product_code, SUBSTRING_INDEX(rm.internal_code, '-', 1)) AS product_code,
                       COALESCE(fg.description, rm.supplier_product_name)                     AS description,
                       (" . \SDS\Models\RawMaterial::sqlNoSdsRequired('rm') . ") AS rm_sds_not_required,
                       u.display_name AS published_by_name,
                       a.customer_code AS alias_customer_code,
                       a.description   AS alias_description
                FROM sds_versions sv
                LEFT JOIN finished_goods fg ON fg.id = sv.finished_good_id
                LEFT JOIN raw_materials rm ON rm.id = sv.raw_material_id AND sv.finished_good_id IS NULL
                LEFT JOIN users u ON u.id = sv.published_by
                LEFT JOIN aliases a ON a.id = sv.alias_id
                WHERE (fg.id IS NOT NULL OR rm.id IS NOT NULL)";

        $params = [];

        if ($search !== '') {
            $like = '%' . $search . '%';
            $sql .= " AND (fg.product_code LIKE ?
                         OR fg.description LIKE ?
                         OR rm.internal_code LIKE ?
                         OR rm.supplier_product_name LIKE ?
                         OR a.customer_code LIKE ?
                         OR a.description LIKE ?)";
            $params = [$like, $like, $like, $like, $like, $like];
        }

        // id follows creation order: a backward primary-key scan that stops
        // at 200 rows, not a sort of the whole history (2026-12-14).
        $sql .= " ORDER BY sv.id DESC LIMIT 200";

        $versions = $db->fetchAll($sql, $params);

        view('admin/sds-versions', [
            'pageTitle' => 'SDS Versions',
            'versions'  => $versions,
            'search'    => $search,
        ]);
    }

    public function deleteSdsVersion(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $db = Database::getInstance();
        $db->update('sds_versions', [
            'is_deleted' => 1,
            'deleted_by' => current_user_id(),
            'deleted_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int) $id]);

        AuditService::log('sds_version', $id, 'soft_delete');
        $_SESSION['_flash']['success'] = 'SDS version soft-deleted.';
        redirect('/admin/sds-versions');
    }

    public function restoreSdsVersion(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $db = Database::getInstance();

        // Bulk publish publishes a deleted current sheet again at the same
        // version (owner, 2026-12-15). Restoring the old one after that would
        // leave two live sheets of one version and language, and customers
        // who get SDSs when they change would be sent that version again.
        $twin = self::liveTwinOfDeletedSheet($db, (int) $id);
        if ($twin !== null) {
            $_SESSION['_flash']['error'] = 'Not restored: bulk publish has already published this sheet again (v'
                . (int) $twin['version'] . ' ' . strtoupper((string) $twin['language']) . ', ' . \SDS\Services\PublishClock::display((string) $twin['published_at'], 'm/d/Y H:i')
                . '). Restoring this one too would make two live sheets of the same version.';
            redirect('/admin/sds-versions');
        }

        $db->update('sds_versions', [
            'is_deleted' => 0,
            'deleted_by' => null,
            'deleted_at' => null,
        ], 'id = ?', [(int) $id]);

        AuditService::log('sds_version', $id, 'restore');
        $_SESSION['_flash']['success'] = 'SDS version restored.';
        redirect('/admin/sds-versions');
    }

    /**
     * The live sheet (published, not deleted) of the same product or resale
     * item, alias, language and version as deleted sheet $id, or null.
     *
     * @return array{id:int|string, version:int|string, language:string, published_at:?string}|null
     */
    public static function liveTwinOfDeletedSheet(Database $db, int $id): ?array
    {
        return $db->fetch(
            "SELECT l.id, l.version, l.language, l.published_at
             FROM sds_versions d
             INNER JOIN sds_versions l ON l.id <> d.id AND l.status = 'published' AND l.is_deleted = 0
                  AND l.language = d.language AND l.version = d.version
                  AND l.finished_good_id <=> d.finished_good_id AND l.raw_material_id <=> d.raw_material_id AND l.alias_id <=> d.alias_id
             WHERE d.id = ? AND d.is_deleted = 1
             ORDER BY l.id DESC LIMIT 1",
            [$id]
        );
    }

    /* ------------------------------------------------------------------
     *  Backups
     * ----------------------------------------------------------------*/

    public function backups(): void
    {
        $this->requireAdmin();

        $backups   = BackupService::listAll();
        $sections  = BackupService::SECTIONS;
        $ftpConfig = BackupService::getFtpConfig();

        view('admin/backups', [
            'pageTitle' => 'Backup & Restore',
            'backups'   => $backups,
            'sections'  => $sections,
            'ftpConfig' => $ftpConfig,
        ]);
    }

    public function createBackup(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $validTypes = array_merge(['full'], array_keys(BackupService::SECTIONS));
        $type  = in_array($_POST['backup_type'] ?? '', $validTypes, true)
               ? $_POST['backup_type']
               : 'full';
        $notes = trim($_POST['notes'] ?? '') ?: null;

        try {
            $result = BackupService::create($type, $notes);
            AuditService::log('backup', (string) $result['id'], 'create', [
                'type'     => $type,
                'filename' => $result['filename'],
            ]);

            $sizeStr = self::formatBytes($result['file_size']);
            $_SESSION['_flash']['success'] = "Backup created: {$result['filename']} ({$sizeStr})";
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Backup failed: ' . $e->getMessage();
        }

        redirect('/admin/backups');
    }

    public function uploadBackup(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $notes = trim($_POST['notes'] ?? '') ?: null;

        try {
            $file = $_FILES['backup_file'] ?? null;
            if (!$file) {
                throw new \RuntimeException('No file was uploaded.');
            }

            $result = BackupService::importUploadedFile($file, $notes);
            AuditService::log('backup', (string) $result['id'], 'upload', [
                'filename' => $result['filename'],
                'size'     => $result['file_size'],
            ]);

            $sizeStr = self::formatBytes($result['file_size']);
            $_SESSION['_flash']['success'] = "Backup uploaded: {$result['filename']} ({$sizeStr}). You can now restore it from the list below.";
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Upload failed: ' . $e->getMessage();
        }

        redirect('/admin/backups');
    }

    public function restoreBackup(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        if (empty($_POST['confirm_restore'])) {
            $_SESSION['_flash']['error'] = 'You must confirm to restore a backup.';
            redirect('/admin/backups');
            return;
        }

        try {
            $result = BackupService::restore((int) $id, true);
            AuditService::log('backup', $id, 'restore', [
                'type'            => $result['type'] ?? 'unknown',
                'tables_restored' => $result['tables_restored'],
            ]);

            $typeLabel = $result['type'] ?? 'unknown';
            $sectionInfo = BackupService::SECTIONS[$typeLabel]['label'] ?? ucfirst(str_replace('_', ' ', $typeLabel));
            $_SESSION['_flash']['success'] = "Backup restored successfully ({$sectionInfo})."
                . ($result['files_restored'] ? ' Files were also restored.' : '');
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Restore failed: ' . $e->getMessage();
        }

        redirect('/admin/backups');
    }

    public function deleteBackup(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        BackupService::delete((int) $id);
        AuditService::log('backup', $id, 'delete');
        $_SESSION['_flash']['success'] = 'Backup deleted.';
        redirect('/admin/backups');
    }

    public function downloadBackup(string $id): void
    {
        $this->requireAdmin();

        $path = BackupService::getFilePath((int) $id);
        if ($path === null) {
            $_SESSION['_flash']['error'] = 'Backup file not found.';
            redirect('/admin/backups');
            return;
        }

        $filename = basename($path);
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    public function saveFtpSettings(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $config = [
            'ftp_enabled'        => !empty($_POST['ftp_enabled']) ? '1' : '0',
            'ftp_host'           => trim($_POST['ftp_host'] ?? ''),
            'ftp_port'           => trim($_POST['ftp_port'] ?? '21'),
            'ftp_username'       => trim($_POST['ftp_username'] ?? ''),
            'ftp_password'       => $_POST['ftp_password'] ?? '',
            'ftp_path'           => trim($_POST['ftp_path'] ?? ''),
            'ftp_passive'        => !empty($_POST['ftp_passive']) ? '1' : '0',
            'ftp_ssl'            => !empty($_POST['ftp_ssl']) ? '1' : '0',
            'schedule_enabled'   => !empty($_POST['schedule_enabled']) ? '1' : '0',
            'schedule_frequency' => in_array($_POST['schedule_frequency'] ?? '', ['daily', 'weekly', 'monthly'], true)
                                     ? $_POST['schedule_frequency'] : 'daily',
            'schedule_type'      => in_array($_POST['schedule_type'] ?? '', array_merge(['full'], array_keys(BackupService::SECTIONS)), true)
                                     ? $_POST['schedule_type'] : 'full',
            'schedule_time'      => preg_match('/^\d{2}:\d{2}$/', $_POST['schedule_time'] ?? '') ? $_POST['schedule_time'] : '02:00',
            'schedule_retention' => max(1, min(100, (int) ($_POST['schedule_retention'] ?? 10))),
        ];

        BackupService::saveFtpConfig($config);
        AuditService::log('backup_settings', 'ftp', 'update');
        $_SESSION['_flash']['success'] = 'Backup schedule and FTP settings saved.';
        redirect('/admin/backups');
    }

    public function testFtpConnection(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $config = [
            'ftp_host'     => trim($_POST['ftp_host'] ?? ''),
            'ftp_port'     => trim($_POST['ftp_port'] ?? '21'),
            'ftp_username' => trim($_POST['ftp_username'] ?? ''),
            'ftp_password' => $_POST['ftp_password'] ?? '',
            'ftp_path'     => trim($_POST['ftp_path'] ?? ''),
            'ftp_passive'  => !empty($_POST['ftp_passive']) ? '1' : '0',
            'ftp_ssl'      => !empty($_POST['ftp_ssl']) ? '1' : '0',
        ];

        $result = BackupService::testFtpConnection($config);

        if ($result['success']) {
            $_SESSION['_flash']['success'] = $result['message'];
        } else {
            $_SESSION['_flash']['error'] = $result['message'];
        }

        redirect('/admin/backups');
    }

    public function uploadBackupToFtp(string $id): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $path = BackupService::getFilePath((int) $id);
        if ($path === null) {
            $_SESSION['_flash']['error'] = 'Backup file not found.';
            redirect('/admin/backups');
            return;
        }

        $result = BackupService::uploadToFtp($path, basename($path));
        AuditService::log('backup', $id, 'ftp_upload', [
            'success' => $result['success'],
            'message' => $result['message'],
        ]);

        if ($result['success']) {
            $_SESSION['_flash']['success'] = $result['message'];
        } else {
            $_SESSION['_flash']['error'] = $result['message'];
        }

        redirect('/admin/backups');
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    /* ------------------------------------------------------------------
     *  Storage
     * ----------------------------------------------------------------*/

    public function storage(): void
    {
        $this->requireAdmin();

        $basePath = \SDS\Core\App::basePath();

        // Total Drive (/ filesystem)
        $totalBytes = (int) (@disk_total_space('/') ?: 0);
        $freeBytes  = (int) (@disk_free_space('/') ?: 0);
        $usedBytes  = $totalBytes - $freeBytes;

        $categories = [];

        $categories[] = [
            'label'        => 'Total Drive',
            'total'        => self::formatBytes($totalBytes),
            'used'         => self::formatBytes($usedBytes),
            'free'         => self::formatBytes($freeBytes),
            'used_percent' => $totalBytes > 0 ? round(($usedBytes / $totalBytes) * 100, 1) : 0,
            'is_drive'     => true,
        ];

        // Directory-based categories
        $dirs = [
            'Supplier SDSs'         => $basePath . '/public/uploads/supplier-sds',
            'Generated PDFs'        => $basePath . '/public/generated-pdfs',
            'Logs, Cache, and Temp'  => $basePath . '/storage',
        ];

        foreach ($dirs as $label => $path) {
            $bytes = 0;
            if (is_dir($path)) {
                $bytes = $this->directorySize($path);
            }
            $categories[] = [
                'label'        => $label,
                'size'         => self::formatBytes($bytes),
                'used_percent' => $totalBytes > 0 ? round(($bytes / $totalBytes) * 100, 1) : 0,
                'is_drive'     => false,
            ];
        }

        view('admin/storage', [
            'pageTitle'   => 'Storage',
            'categories'  => $categories,
        ]);
    }

    /**
     * Recursively calculate the total size of a directory in bytes.
     */
    private function directorySize(string $path): int
    {
        $size = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $size += $file->getSize();
            }
        }
        return $size;
    }

    /* ------------------------------------------------------------------
     *  Training Data
     * ----------------------------------------------------------------*/

    public function trainingData(): void
    {
        $this->requireAdmin();

        $db = Database::getInstance();
        $rmCount = (int) ($db->fetch("SELECT COUNT(*) AS cnt FROM raw_materials")['cnt'] ?? 0);
        $fgCount = (int) ($db->fetch("SELECT COUNT(*) AS cnt FROM finished_goods")['cnt'] ?? 0);

        view('admin/training-data', [
            'pageTitle'      => 'Training Data',
            'rawMaterialCount' => $rmCount,
            'finishedGoodCount' => $fgCount,
        ]);
    }

    public function generateTrainingData(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        $db = Database::getInstance();

        // Prevent generating if data already exists
        $rmCount = (int) ($db->fetch("SELECT COUNT(*) AS cnt FROM raw_materials")['cnt'] ?? 0);
        $fgCount = (int) ($db->fetch("SELECT COUNT(*) AS cnt FROM finished_goods")['cnt'] ?? 0);

        if ($rmCount > 0 || $fgCount > 0) {
            $_SESSION['_flash']['error'] = 'Training data cannot be generated while raw materials or finished goods exist. Use Purge Data first to clear existing data.';
            redirect('/admin/training-data');
            return;
        }

        try {
            $result = TrainingDataService::generate(current_user_id());
            AuditService::log('system', 'training_data', 'generate', $result);

            $_SESSION['_flash']['success'] = sprintf(
                'Training data created: %d raw materials, %d finished goods, %d formulas.',
                $result['raw_materials'],
                $result['finished_goods'],
                $result['formulas']
            );
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Training data generation failed: ' . $e->getMessage();
        }

        redirect('/admin/training-data');
    }

    public function downloadTrainingCsv(string $type): void
    {
        $this->requireAdmin();

        if ($type === 'alias') {
            $csv = TrainingDataService::generateAliasCsv();
            $filename = 'training_item_aliases.csv';
        } elseif ($type === 'shipping') {
            $csv = TrainingDataService::generateShippingCsv();
            $filename = 'training_shipping_detail.csv';
        } else {
            $_SESSION['_flash']['error'] = 'Invalid CSV type.';
            redirect('/admin/training-data');
            return;
        }

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($csv));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        echo $csv;
        exit;
    }

    /* ------------------------------------------------------------------
     *  Purge Data
     * ----------------------------------------------------------------*/

    public function purgeData(): void
    {
        $this->requireAdmin();

        view('admin/purge-data', [
            'pageTitle' => 'Purge All Data',
        ]);
    }

    public function executePurgeData(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        // 1. Verify the confirmation keyword is exactly "DELETE"
        $confirmation = $_POST['confirm_delete'] ?? '';
        if ($confirmation !== 'DELETE') {
            $_SESSION['_flash']['error'] = 'You must type DELETE (in all caps) to confirm the data purge.';
            redirect('/admin/purge-data');
            return;
        }

        // 2. Re-authenticate admin credentials
        $username = trim($_POST['admin_username'] ?? '');
        $password = $_POST['admin_password'] ?? '';

        if ($username === '' || $password === '') {
            $_SESSION['_flash']['error'] = 'Admin username and password are required.';
            redirect('/admin/purge-data');
            return;
        }

        $admin = User::authenticate($username, $password);
        if ($admin === false) {
            $_SESSION['_flash']['error'] = 'Invalid admin credentials. The purge was NOT executed.';
            redirect('/admin/purge-data');
            return;
        }

        // Verify the authenticated user is in an admin permission group
        $adminGroups = PermissionService::getUserGroups((int) $admin['id']);
        $isAdminUser = false;
        foreach ($adminGroups as $g) {
            if ((int) $g['is_admin']) {
                $isAdminUser = true;
                break;
            }
        }
        if (!$isAdminUser) {
            $_SESSION['_flash']['error'] = 'Invalid admin credentials. The purge was NOT executed.';
            redirect('/admin/purge-data');
            return;
        }

        // 3. Execute the purge
        $db = Database::getInstance();

        try {
            $db->query("SET FOREIGN_KEY_CHECKS = 0");

            // Tables to truncate — user-created content only.
            // Preserved: settings, users, schema_migrations, pictograms (files),
            // manufacturers (reference data; harmless once their private label
            // items and documents are gone), seed/regulatory data (sara313_list,
            // exempt_voc_list, hap_list, prop65_list, carcinogen_list), and
            // hazard/exposure reference data (hazard_source_records,
            // hazard_classifications, exposure_limits, dot_transport_info,
            // cas_master).
            // Private label registry items and documents must go with the
            // finished goods: TRUNCATE resets finished_goods AUTO_INCREMENT, so
            // surviving private_label_items rows would re-attach to whatever new
            // product receives the recycled id and the publish cascade would emit
            // private label SDSs for it under the old manufacturer/identity.
            $tables = [
                'sds_generation_trace',
                'text_overrides',
                'sds_versions',
                'private_label_sds',    // child of private_label_items
                'private_label_items',  // registry, references finished_goods and raw_materials (migration 077)
                'formula_lines',
                'formulas',
                'raw_material_sds',
                'raw_material_constituents',
                'raw_materials',
                'finished_goods',
                'competent_person_determinations',
                'dataset_refresh_log',
                'audit_log',
                'backups',
            ];

            if (\SDS\Services\SdsWordingStore::available($db)) {
                $tables[] = 'sds_wording_republish';   // products waiting for new wording (migration 080); the wording stays
            }

            foreach ($tables as $table) {
                $db->query("TRUNCATE TABLE `{$table}`");
            }

            $db->query("SET FOREIGN_KEY_CHECKS = 1");

            // 4. Remove uploaded files (supplier SDS, generated PDFs) but NOT pictograms
            $basePath = \SDS\Core\App::basePath();
            $dirsToClean = [
                $basePath . '/public/uploads/supplier-sds',
                $basePath . '/public/generated-pdfs',
            ];
            foreach ($dirsToClean as $dir) {
                if (is_dir($dir)) {
                    $this->removeDirectoryContents($dir);
                }
            }

            // 5. Log the purge (new audit_log entry after truncation)
            AuditService::log('system', 'purge', 'purge_all_data', [
                'executed_by' => $username,
                'tables_purged' => $tables,
            ]);

            $_SESSION['_flash']['success'] = 'All data has been purged (including private label items and documents). Settings, users, manufacturers, pictograms, and regulatory seed data were preserved.';
        } catch (\Throwable $e) {
            $db->query("SET FOREIGN_KEY_CHECKS = 1");
            $_SESSION['_flash']['error'] = 'Purge failed: ' . $e->getMessage();
        }

        redirect('/admin/purge-data');
    }

    /**
     * Remove all files and subdirectories within a directory, but keep the directory itself.
     */
    private function removeDirectoryContents(string $dir): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }

    /* ------------------------------------------------------------------
     *  Network Settings
     * ----------------------------------------------------------------*/

    public function networkSettings(): void
    {
        $this->requireAdmin();

        $config = NetworkService::getCurrentConfig();

        view('admin/network-settings', [
            'pageTitle' => 'Network Settings',
            'network'   => $config,
        ]);
    }

    public function saveNetworkSettings(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();

        if (empty($_POST['confirm_network'])) {
            $_SESSION['_flash']['error'] = 'You must confirm that you understand the risk of disconnection.';
            redirect('/admin/network-settings');
            return;
        }

        $config = [
            'ip_address'  => $_POST['ip_address'] ?? '',
            'subnet_mask' => $_POST['subnet_mask'] ?? '',
            'cidr'        => $_POST['cidr'] ?? '',
            'gateway'     => $_POST['gateway'] ?? '',
            'dns_servers' => $_POST['dns_servers'] ?? '',
        ];

        $result = NetworkService::applyConfig($config);

        AuditService::log('network_settings', 'system', 'update', [
            'ip'      => $config['ip_address'],
            'cidr'    => $config['cidr'],
            'gateway' => $config['gateway'],
            'success' => $result['success'],
            'method'  => $result['method'],
        ]);

        // Also update the app server URL setting to match the new IP
        if ($result['success'] && !empty($config['ip_address'])) {
            $db = Database::getInstance();
            $protocol = 'http';
            $currentUrl = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'app.server_url'");
            if ($currentUrl && str_starts_with($currentUrl['value'] ?? '', 'https')) {
                $protocol = 'https';
            }
            $this->saveSetting($db, 'app.server_url', "{$protocol}://{$config['ip_address']}");
        }

        if ($result['success']) {
            $_SESSION['_flash']['success'] = $result['message']
                . ' The server URL has been updated. You may need to reconnect at the new address.';
        } else {
            $_SESSION['_flash']['error'] = $result['message'];
        }

        redirect('/admin/network-settings');
    }

    /* ------------------------------------------------------------------
     *  SNUR List Management
     * ----------------------------------------------------------------*/

    public function snurList(): void
    {
        $this->requirePageAccess('snur_list');

        $db = Database::getInstance();
        $snurs = $db->fetchAll("SELECT * FROM snur_list ORDER BY cas_number ASC");

        view('admin/snur-list', [
            'pageTitle' => 'SNUR List',
            'snurs'     => $snurs,
        ]);
    }

    public function storeSnur(): void
    {
        $this->requirePageAccess('snur_list', 'full');
        CSRF::validateRequest();

        $db = Database::getInstance();

        $casNumber    = trim($_POST['cas_number'] ?? '');
        $chemicalName = trim($_POST['chemical_name'] ?? '');
        $ruleCitation = trim($_POST['rule_citation'] ?? '');
        $description  = trim($_POST['description'] ?? '');

        if ($casNumber === '' || $chemicalName === '') {
            $_SESSION['_flash']['error'] = 'CAS number and chemical name are required.';
            redirect('/admin/snur-list');
            return;
        }

        // Check for duplicate CAS
        $existing = $db->fetch("SELECT id FROM snur_list WHERE cas_number = ?", [$casNumber]);
        if ($existing) {
            // Update existing
            $db->update('snur_list', [
                'chemical_name' => $chemicalName,
                'rule_citation' => $ruleCitation ?: null,
                'description'   => $description ?: null,
            ], 'id = ?', [(int) $existing['id']]);
            $_SESSION['_flash']['success'] = "SNUR entry for CAS {$casNumber} updated.";
        } else {
            $db->insert('snur_list', [
                'cas_number'    => $casNumber,
                'chemical_name' => $chemicalName,
                'rule_citation' => $ruleCitation ?: null,
                'description'   => $description ?: null,
            ]);
            $_SESSION['_flash']['success'] = "SNUR entry for CAS {$casNumber} added.";
        }

        AuditService::log('snur_list', $casNumber, 'upsert', [
            'cas_number'    => $casNumber,
            'chemical_name' => $chemicalName,
        ]);

        redirect('/admin/snur-list');
    }

    public function deleteSnur(string $id): void
    {
        $this->requirePageAccess('snur_list', 'full');
        CSRF::validateRequest();

        $db = Database::getInstance();
        $entry = $db->fetch("SELECT cas_number FROM snur_list WHERE id = ?", [(int) $id]);
        if ($entry) {
            $db->query("DELETE FROM snur_list WHERE id = ?", [(int) $id]);
            AuditService::log('snur_list', $entry['cas_number'], 'delete');
            $_SESSION['_flash']['success'] = 'SNUR entry removed.';
        }

        redirect('/admin/snur-list');
    }

    /* ------------------------------------------------------------------
     *  SARA 313 List Management
     * ----------------------------------------------------------------*/

    public function sara313List(): void
    {
        $this->requirePageAccess('sara313');

        $db = Database::getInstance();
        $search = trim($_GET['search'] ?? '');
        $pbtFilter = $_GET['is_pbt'] ?? '';

        $where = [];
        $params = [];

        if ($search !== '') {
            $where[] = '(cas_number LIKE ? OR chemical_name LIKE ?)';
            $term = '%' . $search . '%';
            $params[] = $term;
            $params[] = $term;
        }
        if ($pbtFilter !== '') {
            $where[] = 'is_pbt = ?';
            $params[] = (int) $pbtFilter;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $items = $db->fetchAll(
            "SELECT * FROM sara313_list {$whereSQL} ORDER BY chemical_name ASC",
            $params
        );

        $totalCount = $db->fetch("SELECT COUNT(*) AS cnt FROM sara313_list");

        view('admin/sara313-list', [
            'pageTitle'  => 'SARA 313 List',
            'items'      => $items,
            'totalCount' => (int) ($totalCount['cnt'] ?? 0),
            'search'     => $search,
            'pbtFilter'  => $pbtFilter,
        ]);
    }

    public function createSara313(): void
    {
        $this->requirePageAccess('sara313', 'full');

        view('admin/sara313-form', [
            'pageTitle' => 'Add SARA 313 Chemical',
            'item'      => null,
            'mode'      => 'create',
        ]);
    }

    public function storeSara313(): void
    {
        $this->requirePageAccess('sara313', 'full');
        CSRF::validateRequest();

        $db = Database::getInstance();
        $cas = trim($_POST['cas_number'] ?? '');

        if ($cas === '' || !preg_match('/^\d{1,7}-\d{2}-\d$/', $cas)) {
            $_SESSION['_flash']['error'] = 'A valid CAS number is required (format: digits-digits-digit).';
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect('/admin/sara313/create');
            return;
        }

        $existing = $db->fetch("SELECT id FROM sara313_list WHERE cas_number = ?", [$cas]);
        if ($existing) {
            $_SESSION['_flash']['error'] = "CAS {$cas} is already in the SARA 313 list.";
            redirect('/admin/sara313');
            return;
        }

        $db->insert('sara313_list', [
            'cas_number'        => $cas,
            'chemical_name'     => trim($_POST['chemical_name'] ?? ''),
            'category_code'     => trim($_POST['category_code'] ?? '') ?: null,
            'deminimis_pct'     => ($_POST['deminimis_pct'] ?? '') !== '' ? (float) $_POST['deminimis_pct'] : 1.0,
            'is_pbt'            => !empty($_POST['is_pbt']) ? 1 : 0,
            'pbt_threshold_pct' => ($_POST['pbt_threshold_pct'] ?? '') !== '' ? (float) $_POST['pbt_threshold_pct'] : null,
            'source_ref'        => trim($_POST['source_ref'] ?? '') ?: null,
            'last_updated_at'   => date('Y-m-d H:i:s'),
        ]);

        AuditService::log('sara313_list', $cas, 'create');
        $_SESSION['_flash']['success'] = "SARA 313 chemical {$cas} added.";
        redirect('/admin/sara313');
    }

    public function editSara313(string $id): void
    {
        $this->requirePageAccess('sara313', 'full');
        $db = Database::getInstance();
        $item = $db->fetch("SELECT * FROM sara313_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'SARA 313 entry not found.';
            redirect('/admin/sara313');
            return;
        }

        view('admin/sara313-form', [
            'pageTitle' => 'Edit SARA 313: ' . $item['cas_number'],
            'item'      => $item,
            'mode'      => 'edit',
        ]);
    }

    public function updateSara313(string $id): void
    {
        $this->requirePageAccess('sara313', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM sara313_list WHERE id = ?", [(int) $id]);
        if (!$item) {
            $_SESSION['_flash']['error'] = 'SARA 313 entry not found.';
            redirect('/admin/sara313');
            return;
        }

        $db->update('sara313_list', [
            'chemical_name'     => trim($_POST['chemical_name'] ?? ''),
            'category_code'     => trim($_POST['category_code'] ?? '') ?: null,
            'deminimis_pct'     => ($_POST['deminimis_pct'] ?? '') !== '' ? (float) $_POST['deminimis_pct'] : 1.0,
            'is_pbt'            => !empty($_POST['is_pbt']) ? 1 : 0,
            'pbt_threshold_pct' => ($_POST['pbt_threshold_pct'] ?? '') !== '' ? (float) $_POST['pbt_threshold_pct'] : null,
            'source_ref'        => trim($_POST['source_ref'] ?? '') ?: null,
            'last_updated_at'   => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int) $id]);

        AuditService::log('sara313_list', $item['cas_number'], 'update');
        $_SESSION['_flash']['success'] = 'SARA 313 entry updated.';
        redirect('/admin/sara313');
    }

    public function deleteSara313(string $id): void
    {
        $this->requirePageAccess('sara313', 'full');
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT cas_number FROM sara313_list WHERE id = ?", [(int) $id]);
        if ($item) {
            $db->query("DELETE FROM sara313_list WHERE id = ?", [(int) $id]);
            AuditService::log('sara313_list', $item['cas_number'], 'delete');
            $_SESSION['_flash']['success'] = 'SARA 313 entry removed.';
        }

        redirect('/admin/sara313');
    }

    public function importSara313(): void
    {
        $this->requirePageAccess('sara313', 'full');
        CSRF::validateRequest();

        if (!isset($_FILES['sara313_file']) || $_FILES['sara313_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['_flash']['error'] = 'Please select a valid CSV file.';
            redirect('/admin/sara313');
            return;
        }

        $ext = strtolower(pathinfo($_FILES['sara313_file']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'txt'], true)) {
            $_SESSION['_flash']['error'] = 'Only CSV files are supported.';
            redirect('/admin/sara313');
            return;
        }

        $result = SARA313Service::importFromCsv($_FILES['sara313_file']['tmp_name']);

        AuditService::log('sara313_list', '0', 'import', [
            'inserted' => $result['inserted'],
            'updated'  => $result['updated'],
        ]);

        $msg = "CSV imported: {$result['inserted']} added, {$result['updated']} updated.";
        if (!empty($result['errors'])) {
            $msg .= ' ' . count($result['errors']) . ' error(s): ' . implode('; ', array_slice($result['errors'], 0, 5));
        }

        // Errors make it a warning: it stays until closed (only success
        // messages fade).
        $_SESSION['_flash'][empty($result['errors']) ? 'success' : 'warning'] = $msg;
        redirect('/admin/sara313');
    }
}
