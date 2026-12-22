<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Services\GHSHazardData;
use SDS\Services\GHSStatements;
use SDS\Services\GlobalHazardRuleException;
use SDS\Services\GlobalHazardRulePreview as Preview;
use SDS\Services\GlobalHazardRules as R;
use SDS\Services\GlobalHazardRuleStore as Store;
use SDS\Services\PictogramHelper;

/**
 * Regulatory Data > Global Hazard Rules (owner, 2026-12-22; migration 078).
 *
 * Owner: "Give me a way to set up global hazards - add this H code (and
 * associated P codes) if none of these H codes are listed. Allow for multiple
 * lines of global logic like this. Then allow for an exemption list for each
 * global H code rule. ... Making it robust and able to be automated. Make it
 * easy to use too."
 *
 * Pages: the list (order, status, counts), the rule form (classification
 * picker, "unless already has" codes, the AND / OR condition builder for
 * "Only apply to" and "Exemptions") and the preview (what the rule does to
 * every finished good, with the Excel download). A rule is saved as a
 * DRAFT, which is never applied. Anything that changes documents
 * (activating, deactivating, saving edits of an active rule) is done from
 * the preview, after its counts: the preview carries the rule's fingerprint
 * and a save or activation is refused when the rule changed since. The one
 * exception is Deactivate on the list page's red banner for an active rule
 * that cannot run (finished-good SDS generation is stopped while it stands).
 *
 * Permission page key 'global_hazard_rules' (admins always; other groups as
 * set in Admin > Groups): read access opens the pages, full access writes.
 * Every write: the permission, then the CSRF token, then migration 078
 * (guard()). Each change is audited (GlobalHazardRuleStore).
 */
class GlobalHazardRuleController
{
    public const PAGE     = '/global-hazard-rules';
    public const PAGE_KEY = 'global_hazard_rules';

    private const NO_READ  = 'You do not have permission to open Global Hazard Rules.';
    private const NO_EDIT  = 'You do not have permission to change global hazard rules. Admins and users with full access to Global Hazard Rules can.';
    private const NEED_078 = 'Global hazard rules need migration 078: run update.sh.';
    private const CHANGED  = 'This rule was changed after its preview was shown. Look at the preview again before you save or activate it.';
    private const FROM_PREVIEW = 'Activate and deactivate a rule with the button on its preview, after it shows which products change.';

    /** GET /global-hazard-rules */
    public function index(): void
    {
        $this->requireRead();
        $db = Database::getInstance();
        $available = Store::available($db);
        session_release();   // the counts can read published SDSs: never hold the session lock meanwhile
        $rules    = $available ? Store::allRules($db) : [];
        $overview = $available && $rules !== [] ? Preview::overview($db) : null;
        view('global-hazard-rules/index', [
            'pageTitle' => 'Global Hazard Rules',
            'available' => $available,
            'rules'     => $rules,
            'problems'  => $available ? Store::activeProblems($db) : [],
            'overview'  => $overview,
            'cap'       => BulkPublishController::maxRuleRepublishPerRun($db),
            'canEdit'   => can_edit(self::PAGE_KEY),
            'canDelete' => can_delete(self::PAGE_KEY),
        ]);
    }

    /** GET /global-hazard-rules/create */
    public function create(): void
    {
        $db = $this->requireEditForm();
        view('global-hazard-rules/form', [
            'pageTitle'     => 'Add a global hazard rule',
            'rule'          => null,
            'data'          => self::classificationData(),
            'hCodes'        => self::hCodeOptions(),
            'nextSortOrder' => Store::nextSortOrder($db),
            'count'         => count(Store::allRules($db)),
        ]);
    }

    /** GET /global-hazard-rules/{id}/edit */
    public function edit(string $id): void
    {
        $db = $this->requireEditForm();
        $rule = $this->findOrBack($db, $id);
        view('global-hazard-rules/form', [
            'pageTitle'     => 'Edit global hazard rule: ' . $rule['name'],
            'rule'          => $rule,
            'data'          => self::classificationData(),
            'hCodes'        => self::hCodeOptions(),
            'nextSortOrder' => (int) $rule['sort_order'],
            'count'         => count(Store::allRules($db)),
        ]);
    }

    /** POST /global-hazard-rules: save a new rule as a draft (then the list, or its preview). */
    public function store(): void
    {
        $db = $this->guard();
        $v  = R::validateRule($_POST, Store::otherNames($db), Store::nextSortOrder($db));
        if ($v['errors'] !== []) {
            $this->backToForm(self::PAGE . '/create', $v['errors']);
        }
        $id = Store::create($db, $v['rule'], current_user_id());
        if ($v['warnings'] !== []) {
            $_SESSION['_flash']['warning'] = implode(' ', $v['warnings']);
        }
        if ((string) ($_POST['after'] ?? '') === 'preview') {
            $_SESSION['_flash']['success'] = "Saved draft '" . $v['rule']['name'] . "'. Below: what it would do. Nothing changes until you activate it.";
            redirect(self::PAGE . '/' . $id . '/preview');
        }
        $_SESSION['_flash']['success'] = "Saved draft '" . $v['rule']['name'] . "'. Drafts are never applied: open its preview to see which products it changes and to activate it.";
        redirect(self::PAGE);
    }

    /**
     * POST /global-hazard-rules/{id}: save a rule's definition. A draft saves
     * from the form; an active rule only from its preview ("Save these
     * changes", with the fingerprint of the rule that preview showed).
     */
    public function update(string $id): void
    {
        $db   = $this->guard();
        $rule = $this->findOrBack($db, $id);
        $rid  = (int) $rule['id'];
        $v    = R::validateRule($_POST, Store::otherNames($db, $rid), (int) $rule['sort_order']);
        if ($v['errors'] !== []) {
            $this->backToForm(self::PAGE . '/' . $rid . '/edit', $v['errors']);
        }
        $fp = trim((string) ($_POST['fingerprint'] ?? ''));
        if ($fp !== '' && !hash_equals(Store::fingerprint($rule), $fp)) {
            $this->backToForm(self::PAGE . '/' . $rid . '/edit', [self::CHANGED]);
        }
        if (!empty($rule['is_active']) && $fp === '') {
            $this->backToForm(self::PAGE . '/' . $rid . '/edit', ['This rule is active: press Preview changes and save them from the preview, after its counts.']);
        }
        $r = Store::update($db, $rid, $v['rule'], current_user_id());
        if ($r === null) {
            $_SESSION['_flash']['error'] = 'That rule no longer exists.';
            redirect(self::PAGE);
        }
        if ($v['warnings'] !== []) {
            $_SESSION['_flash']['warning'] = implode(' ', $v['warnings']);
        }
        if (!$r['changed']) {
            $_SESSION['_flash']['info'] = "Nothing changed in '" . $v['rule']['name'] . "'.";
        } elseif (!empty($rule['is_active']) && $r['revised']) {
            $_SESSION['_flash']['success'] = "Saved '" . $v['rule']['name'] . "'. " . $this->changeSentence($db);
        } else {
            $_SESSION['_flash']['success'] = "Saved '" . $v['rule']['name'] . "'." . (empty($rule['is_active']) ? ' It is still a draft: open its preview to activate it.' : '');
        }
        if (empty($rule['is_active']) && (string) ($_POST['after'] ?? '') === 'preview') {
            redirect(self::PAGE . '/' . $rid . '/preview');
        }
        redirect(self::PAGE);
    }

    /**
     * POST /global-hazard-rules/preview (a new rule) and
     * /global-hazard-rules/{id}/preview (unsaved edits): the preview of the
     * posted definition, nothing saved. The page carries it in hidden
     * fields, with "Save these changes" and "Back to the form" (back=1:
     * the form again, filled with the posted definition).
     */
    public function previewDraft(?string $id = null): void
    {
        $db    = $this->guard();
        $saved = $id === null ? null : $this->findOrBack($db, $id);
        $rid   = $saved === null ? 0 : (int) $saved['id'];
        if (!empty($_POST['back'])) {
            // "Back to the form" on the preview: the form again, filled with what was previewed.
            $_SESSION['_flash']['_old_input'] = $_POST;
            redirect($saved === null ? self::PAGE . '/create' : self::PAGE . '/' . $rid . '/edit');
        }
        $v = R::validateRule($_POST, Store::otherNames($db, $rid > 0 ? $rid : null), $saved !== null ? (int) $saved['sort_order'] : Store::nextSortOrder($db));
        if ($v['errors'] !== []) {
            $this->backToForm($saved === null ? self::PAGE . '/create' : self::PAGE . '/' . $rid . '/edit', $v['errors']);
        }
        session_release();
        $draft = $v['rule'] + [
            'id'        => $rid,
            'is_active' => !empty($saved['is_active']),
            'revision'  => (int) ($saved['revision'] ?? 1),
            'corrupt'   => false,
        ];
        $preview = Preview::build($db, $draft, Preview::MODE_SAVE);
        $this->renderPreview($preview, $draft, $saved, true, $v['warnings']);
    }

    /** GET /global-hazard-rules/{id}/preview: a saved rule (a draft: Activate; an active rule: Deactivate). */
    public function preview(string $id): void
    {
        $this->requireRead();
        $db   = Database::getInstance();
        $rule = $this->findOrBack($db, $id);
        session_release();
        $mode    = !empty($rule['is_active']) ? Preview::MODE_DEACTIVATE : Preview::MODE_ACTIVATE;
        $preview = Preview::build($db, $rule, $mode);
        $this->renderPreview($preview, $rule, $rule, false, []);
    }

    /** GET /global-hazard-rules/{id}/preview/export: every row of a saved rule's preview as .xlsx. */
    public function exportPreview(string $id): void
    {
        $this->requireRead();
        $db   = Database::getInstance();
        $rule = $this->findOrBack($db, $id);
        $back = self::PAGE . '/' . (int) $rule['id'] . '/preview';
        set_time_limit(0);
        session_release();   // build() can read published SDSs: never hold the session lock meanwhile
        $mode    = !empty($rule['is_active']) ? Preview::MODE_DEACTIVATE : Preview::MODE_ACTIVATE;
        $preview = Preview::build($db, $rule, $mode);
        if (empty($preview['available']) || !empty($preview['halted'])) {
            self::flashAfterRelease('error', !empty($preview['halted']) ? (string) $preview['halted'] : self::NEED_078);
            redirect($back);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'ghr_xlsx_');
        try {
            if ($tmp === false) {
                throw new \RuntimeException('no temporary file');
            }
            \SDS\Services\XlsxWriter::write($tmp, 'Preview', Preview::exportHeaders($mode), Preview::exportRows($preview), Preview::exportWidths($mode));
        } catch (\Throwable $e) {
            if ($tmp !== false) {
                @unlink($tmp);
            }
            self::flashAfterRelease('error', 'Could not build the spreadsheet: ' . $e->getMessage() . '.');
            redirect($back);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . Preview::exportFileName((int) $rule['id'], date('Y-m-d')) . '"');
        header('Content-Length: ' . filesize($tmp));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }

    /** POST /global-hazard-rules/{id}/activate (from the preview, with its fingerprint). */
    public function activate(string $id): void
    {
        $db   = $this->guard();
        $rule = $this->findOrBack($db, $id);
        $rid  = (int) $rule['id'];
        $fp = trim((string) ($_POST['fingerprint'] ?? ''));
        if (!hash_equals(Store::fingerprint($rule), $fp)) {
            $_SESSION['_flash']['error'] = $fp === '' ? self::FROM_PREVIEW : self::CHANGED;
            redirect(self::PAGE . '/' . $rid . '/preview');
        }
        try {
            $changed = Store::setActive($db, $rid, true, current_user_id());
        } catch (GlobalHazardRuleException $e) {
            $_SESSION['_flash']['error'] = $e->getMessage() . ' Edit it first.';
            redirect(self::PAGE . '/' . $rid . '/preview');
        }
        $_SESSION['_flash'][$changed ? 'success' : 'info'] = $changed
            ? "Activated '" . $rule['name'] . "'. " . $this->changeSentence($db)
            : "'" . $rule['name'] . "' is already active.";
        redirect(self::PAGE);
    }

    /**
     * POST /global-hazard-rules/{id}/deactivate: from the preview (with its
     * fingerprint), or from the list page's banner for an active rule that
     * cannot run.
     */
    public function deactivate(string $id): void
    {
        $db   = $this->guard();
        $rule = $this->findOrBack($db, $id);
        $rid  = (int) $rule['id'];
        $fp = trim((string) ($_POST['fingerprint'] ?? ''));
        if ($rule['problem'] === null && !hash_equals(Store::fingerprint($rule), $fp)) {
            $_SESSION['_flash']['error'] = $fp === '' ? self::FROM_PREVIEW : self::CHANGED;
            redirect(self::PAGE . '/' . $rid . '/preview');
        }
        $changed = Store::setActive($db, $rid, false, current_user_id());
        $_SESSION['_flash'][$changed ? 'success' : 'info'] = $changed
            ? "Deactivated '" . $rule['name'] . "' (it is a draft again). " . $this->changeSentence($db)
            : "'" . $rule['name'] . "' is not active.";
        redirect(self::PAGE);
    }

    /** POST /global-hazard-rules/{id}/move (direction = up | down). */
    public function move(string $id): void
    {
        $db   = $this->guard();
        $rule = $this->findOrBack($db, $id);
        $dir  = (string) ($_POST['direction'] ?? '');
        if (!in_array($dir, ['up', 'down'], true)) {
            $_SESSION['_flash']['error'] = 'Choose up or down.';
            redirect(self::PAGE);
        }
        $r = Store::move($db, (int) $rule['id'], $dir, current_user_id());
        if ($r === null || !$r['moved']) {
            $_SESSION['_flash']['info'] = "'" . $rule['name'] . "' is already " . ($dir === 'up' ? 'first' : 'last') . '.';
        } elseif ($r['active']) {
            $_SESSION['_flash']['success'] = "Moved '" . $rule['name'] . "' " . $dir . '. ' . $this->changeSentence($db)
                . ' Open the preview of each rule to see what it does now.';
        } else {
            $_SESSION['_flash']['success'] = "Moved '" . $rule['name'] . "' " . $dir . '. No active rule changed place, so no SDS changes.';
        }
        redirect(self::PAGE);
    }

    /** POST /global-hazard-rules/{id}/delete: drafts only (needs delete access). */
    public function destroy(string $id): void
    {
        $db   = $this->guard('delete');
        $rule = $this->findOrBack($db, $id);
        if (!empty($rule['is_active'])) {
            $_SESSION['_flash']['error'] = "'" . $rule['name'] . "' is active: deactivate it from its preview first.";
            redirect(self::PAGE);
        }
        $ok = Store::delete($db, (int) $rule['id'], current_user_id());
        $_SESSION['_flash'][$ok ? 'success' : 'error'] = $ok
            ? "Deleted draft '" . $rule['name'] . "'."
            : "'" . $rule['name'] . "' could not be deleted (it may have been activated meanwhile).";
        redirect(self::PAGE);
    }

    /**
     * GET /global-hazard-rules/match-count?row=<json> (one row of conditions)
     * or ?rows=<json> (a whole set, rows ORed): how many active finished
     * goods with a current formula it matches, with up to 5 examples. The
     * same matcher as publishing (GlobalHazardRules::rowMatches(), on the
     * listed code and the code without its pack size). JSON.
     */
    public function matchCount(): void
    {
        header('Content-Type: application/json');
        if (!can_read(self::PAGE_KEY)) {
            http_response_code(403);
            echo json_encode(['error' => self::NO_READ]);
            return;
        }
        session_release();
        $errors = [];
        if (isset($_GET['row'])) {
            $rows = R::normalizeRows('[' . (string) $_GET['row'] . ']', 'This row', $errors);
        } else {
            $rows = R::normalizeRows((string) ($_GET['rows'] ?? '[]'), 'These conditions', $errors);
        }
        if ($errors !== []) {
            // "This row row 1: enter a value ..." reads "Enter a value ..." for one row.
            $error = isset($_GET['row']) ? ucfirst((string) preg_replace('/^.*? row \d+: /', '', $errors[0])) : $errors[0];
            echo json_encode(['count' => null, 'error' => $error]);
            return;
        }
        $db = Database::getInstance();
        $fgs = Preview::finishedGoods($db);
        $count = 0;
        $examples = [];
        foreach ($fgs as $fg) {
            $code    = (string) $fg['product_code'];
            $subject = R::subject($code, sds_pack_code($code), (string) ($fg['description'] ?? ''));
            $hit = false;
            foreach ($rows as $row) {
                if (R::rowMatches($row, $subject)) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $count++;
                if (count($examples) < 5) {
                    $examples[] = $code . ((string) ($fg['description'] ?? '') !== '' ? ' — ' . $fg['description'] : '');
                }
            }
        }
        echo json_encode(['count' => $rows === [] ? 0 : $count, 'examples' => $examples, 'total' => count($fgs), 'empty' => $rows === []], JSON_UNESCAPED_UNICODE);
    }

    /* ------------------------------------------------------------------
     *  Form data (pure; tested DB-free)
     * ----------------------------------------------------------------*/

    /**
     * What the form shows for each classification a rule may add
     * (GlobalHazardRules::ALLOWED_CLASSIFICATIONS, sorted by H code): class,
     * category, signal word, pictograms (with their image path), H and P
     * statements with their text, the built-in "already has" codes, the
     * codes an upgrade replaces (D4), suggested extra "unless" codes, and
     * what else changes on the SDS and the labels.
     */
    public static function classificationData(): array
    {
        $out = [];
        foreach (R::ALLOWED_CLASSIFICATIONS as $key) {
            $e = GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
            if ($e === null) {
                continue;
            }
            $h = array_values(array_map('strval', (array) $e['h_codes']));
            $out[$key] = [
                'key'         => $key,
                'class'       => (string) $e['class'],
                'category'    => (string) $e['category'],
                'signal_word' => $e['signal_word'] ?? null,
                'pictograms'  => array_map(static fn ($g): array => ['code' => (string) $g, 'path' => PictogramHelper::getWebPath((string) $g)], (array) $e['pictograms']),
                'h'           => array_map(static fn (string $c): array => ['code' => $c, 'text' => GHSStatements::hText($c)], $h),
                'p'           => array_map(static function ($p): array {
                    $c = GHSStatements::normalisePCode((string) $p);
                    return ['code' => $c, 'text' => GHSStatements::pText($c)];
                }, (array) $e['p_codes']),
                'built_in'    => R::builtInBlockingCodes($key),
                'upgrades'    => R::upgradableCodes($key),
                'suggest'     => self::suggestedUnlessCodes($key),
                'outputs'     => R::OUTPUT_NOTES[$key] ?? '',
                'label'       => implode(', ', $h) . ' — ' . $key . ' — ' . ($h !== [] ? GHSStatements::hText($h[0]) : ''),
            ];
        }
        uasort($out, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
        return $out;
    }

    /**
     * The H codes the "unless" finder offers: single codes (sub-codes such as
     * H350i included, combined statements such as H300+H310 left out) =>
     * their English text.
     *
     * @return array<string,string>
     */
    public static function hCodeOptions(): array
    {
        return array_filter(GHSStatements::allHStatements(), static fn ($code): bool => preg_match('/^H\d{3}[A-Za-z]{0,3}$/', (string) $code) === 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Extra "unless already has" codes worth offering for a classification
     * (none is added by itself): the milder codes of the same kind an
     * upgrade would replace (listing one keeps those products as they are),
     * and for STOT SE 3 the other Category 3 effect (independent, so not
     * built in).
     *
     * @return list<array{code:string, text:string, why:string}>
     */
    public static function suggestedUnlessCodes(string $key): array
    {
        $own = R::ownCodes($key);
        $out = [];
        foreach (R::upgradableCodes($key) as $c) {
            $out[] = ['code' => $c, 'text' => GHSStatements::hText($c),
                'why' => 'Keep products that already have ' . $c . ' as they are. Without it the rule replaces ' . $c . ' with ' . implode(', ', $own) . '.'];
        }
        $stot = ['H335' => 'H336', 'H336' => 'H335'];
        foreach ($own as $c) {
            if (isset($stot[$c])) {
                $o = $stot[$c];
                $out[] = ['code' => $o, 'text' => GHSStatements::hText($o),
                    'why' => 'Skip products that already have the other Category 3 effect. Without it a product can carry both, as GHS allows.'];
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /**
     * Every write: the permission (full access; 'delete' for destroy),
     * then the CSRF token, then migration 078.
     */
    private function guard(string $perm = 'edit'): Database
    {
        $allowed = $perm === 'delete' ? can_delete(self::PAGE_KEY) : can_edit(self::PAGE_KEY);
        if (!$allowed) {
            $_SESSION['_flash']['error'] = self::NO_EDIT;
            redirect(self::PAGE);
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!Store::available($db)) {
            $_SESSION['_flash']['error'] = self::NEED_078;
            redirect(self::PAGE);
        }
        return $db;
    }

    private function requireRead(): void
    {
        if (!can_read(self::PAGE_KEY)) {
            $_SESSION['_flash']['error'] = self::NO_READ;
            redirect('/');
        }
    }

    /** The form pages: full access and migration 078. */
    private function requireEditForm(): Database
    {
        $this->requireRead();
        if (!can_edit(self::PAGE_KEY)) {
            $_SESSION['_flash']['error'] = self::NO_EDIT;
            redirect(self::PAGE);
        }
        $db = Database::getInstance();
        if (!Store::available($db)) {
            $_SESSION['_flash']['error'] = self::NEED_078;
            redirect(self::PAGE);
        }
        return $db;
    }

    private function findOrBack(Database $db, string $id): array
    {
        $rule = ctype_digit($id) ? Store::find($db, (int) $id) : null;
        if ($rule === null) {
            $_SESSION['_flash']['error'] = 'That rule does not exist (it may have been deleted).';
            redirect(self::PAGE);
        }
        return $rule;
    }

    /**
     * A one-shot message after session_release(): that saved and closed the
     * session, so later $_SESSION writes are lost. Open it again (the same
     * session, from its cookie) before writing the message, so the page the
     * redirect lands on shows it.
     */
    private static function flashAfterRelease(string $type, string $message): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli' && !headers_sent()) {
            @session_start();
        }
        $_SESSION['_flash'][$type] = $message;
    }

    /** @param string[] $errors */
    private function backToForm(string $url, array $errors): never
    {
        $_SESSION['_flash']['error'] = implode(' ', $errors);
        $_SESSION['_flash']['_old_input'] = $_POST;
        redirect($url);
    }

    /**
     * After a change that alters documents: how many published products now
     * carry another outcome than their current SDS, and what happens next.
     */
    private function changeSentence(Database $db): string
    {
        $o   = Preview::overview($db, 0);
        $cap = BulkPublishController::maxRuleRepublishPerRun($db);
        if (!empty($o['halted'])) {
            return 'Global hazard rules are stopped: ' . $o['halted'];
        }
        $n = (int) ($o['changes'] ?? 0);
        if ($n === 0) {
            return 'No published SDS needs a new version for it. Labels printed from now on follow the rules.';
        }
        return $n . ' published ' . ($n === 1 ? 'product now gets' : 'products now get') . ' different hazards than ' . ($n === 1 ? 'its' : 'their')
            . ' current SDS: bulk publish republishes ' . ($n === 1 ? 'it' : 'them') . ', with ' . ($n === 1 ? 'its' : 'their') . ' alias and private label SDSs'
            . ($cap > 0 ? ', at most ' . $cap . ' per run' : '') . '. Labels printed from now on already show the change. '
            . 'Run Bulk SDS Publish now, or let the hourly run do it.';
    }

    /** Render the preview page. */
    private function renderPreview(array $preview, array $rule, ?array $saved, bool $unsaved, array $warnings): void
    {
        $show = (string) ($_GET['show'] ?? ($_POST['show'] ?? ''));
        if (!isset(Preview::FILTERS[$show])) {
            $show = !empty($preview['rows']) ? Preview::defaultFilter($preview) : 'all';
        }
        $noProductChange = $unsaved && $saved !== null
            && !Store::revisionChanges(Store::columns($saved) + ['is_active' => (int) !empty($saved['is_active'])], Store::columns($rule) + ['is_active' => (int) !empty($saved['is_active'])]);
        view('global-hazard-rules/preview', [
            'pageTitle'       => 'Preview: ' . ($rule['name'] !== '' ? $rule['name'] : 'new rule'),
            'preview'         => $preview,
            'rule'            => $rule,
            'saved'           => $saved,
            'unsaved'         => $unsaved,
            'warnings'        => $warnings,
            'show'            => $show,
            'fingerprint'     => $saved !== null ? Store::fingerprint($saved) : '',
            'noProductChange' => $noProductChange,
            'data'            => self::classificationData(),
            'canEdit'         => can_edit(self::PAGE_KEY),
        ]);
    }
}
