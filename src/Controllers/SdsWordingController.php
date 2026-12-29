<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Services\GHSStatements;
use SDS\Services\SDSPreviewResponse;
use SDS\Services\SdsWording as W;
use SDS\Services\SdsWordingPreview as Preview;
use SDS\Services\SdsWordingRepublish as Republish;
use SDS\Services\SdsWordingStore as Store;

/**
 * Admin > SDS Wording (owner, 2026-12-28; migration 080).
 *
 * Owner: "I'd like for there to be a tool in the website that allows me to
 * change any hardcoded language like that. ... make it as easy to use as
 * possible."
 *
 * The list (search a few words, or pick a section), one page per text (the
 * languages side by side, a preview on a real product, the history) and the
 * republish button for the published SDSs that print the old wording. A text
 * is never written here into a file: Store keeps the admin's version, Reset is
 * saving the original again. Admins only; every POST needs the CSRF token and
 * migration 080.
 */
class SdsWordingController
{
    public const PAGE = '/admin/sds-wording';

    private const NEED_080 = 'SDS Wording needs migration 080: run update.sh.';
    /** Seconds one search request may take (the page asks again until it is done). */
    private const SEARCH_SECONDS = 3.0;

    /** GET /admin/sds-wording */
    public function index(): void
    {
        $this->requireAdmin();
        $db = Database::getInstance();
        $available = Store::available($db);
        session_release();
        view('sds-wording/index', [
            'pageTitle' => 'SDS Wording',
            'available' => $available,
            'texts'     => self::listData($available ? Store::stored($db) : []),
            'groups'    => W::groups(),
            'languages' => W::languageNames(),
            'waiting'   => $available ? Republish::waiting($db) : 0,
        ]);
    }

    /** GET /admin/sds-wording/edit?key= */
    public function edit(): void
    {
        $this->requireAdmin();
        $db  = $this->requireTables();
        $key = $this->keyFrom($_GET);
        $old = $_SESSION['_flash']['_old_input'] ?? null;
        $old = is_array($old) && ($old['key'] ?? null) === $key && is_array($old['text'] ?? null) ? $old : null;
        session_release();
        $stored = Store::stored($db, $key)[$key] ?? [];
        // Bulk publish starts by itself after a CMS sync: only with both on (cron/cms-sync.php).
        $off    = $db->fetch("SELECT 1 AS off FROM settings WHERE `key` IN ('cms_sync.enabled', 'cms_sync.auto_bulk_publish') AND `value` = '0' LIMIT 1");
        $twins  = W::twins($key);
        view('sds-wording/edit', [
            'pageTitle'   => 'SDS Wording',
            'key'         => $key,
            'entry'       => W::entry($key),
            'title'       => W::title($key),
            'lock'        => W::lockReason($key),
            'languages'   => array_intersect_key(W::languageNames(), array_flip(W::languages($key))),
            'current'     => W::currentTexts($key),
            'typed'       => $old['text'] ?? null,
            'withTwins'   => $old === null || !empty($old['twins']),
            'stored'      => $stored,
            'twins'       => array_map(static fn (string $k): string => W::title($k), $twins),
            'history'     => Store::history($db, $key, 100),
            'fingerprint' => W::fingerprint($key),
            'labelOnly'   => Republish::isLabelOnly($key),
            'byName'      => Republish::isStoredByName($key),
            'products'    => W::lockReason($key) === null ? PrivateLabelController::eligibleProducts() : [],
            'saved'       => ($_GET['saved'] ?? '') === '1',
            'waiting'     => Republish::waiting($db, $key),
            'autoPublish' => $off === null,
        ]);
    }

    /** POST /admin/sds-wording/preview (JSON): checks the typed texts and shows them on a product. */
    public function preview(): void
    {
        [$db, $key] = $this->jsonGuard();
        $check = W::check($key, self::typed());
        $out   = [
            'texts'  => (object) $check['texts'],
            'errors' => (object) $check['errors'],
            'notes'  => (object) $check['notes'],
        ];
        if (empty($_POST['show'])) {
            $this->json($out);
        }
        $product = (string) ($_POST['product'] ?? '');
        if ($product === '') {
            // Looked for once: the page says so (nofind) while the admin types on.
            $product = empty($_POST['nofind']) ? Preview::findProduct($db, $key) : null;
            if ($product === null || $product === '') {
                $this->json($out + ['nofind' => true] + (empty($_POST['nofind']) ? ['message' => $product === ''
                    ? 'No published SDS prints this text today. Pick a product to try it on.'
                    : 'No product with this text was found quickly. Pick one to see it there.'] : []));
            }
        }
        try {
            $base  = Preview::base($product);
            // A language with a problem shows what it prints today.
            $keys  = array_merge([$key], !empty($_POST['twins']) ? W::twins($key) : []);
            $draft = self::draft($keys, array_diff_key($check['texts'], $check['errors']));
            $out  += ['product' => $product, 'places' => []];
            foreach (W::languages($key) as $language) {
                $out['places'][$language] = Preview::places($keys, $language, $base, $draft);
            }
        } catch (\Throwable $e) {
            $out['message'] = 'The SDS of this product cannot be made: ' . $e->getMessage();
        }
        $this->json($out);
    }

    /** POST /admin/sds-wording/pdf: the whole SDS with the typed texts, in a new tab. */
    public function pdf(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $this->requireTables();
        $key = $this->keyFrom($_POST);
        session_write_close();   // as in jsonGuard()
        $language = (string) ($_POST['language'] ?? 'en');
        try {
            if (!in_array($language, W::languages($key), true)) {
                throw new \RuntimeException('This text does not print in that language.');
            }
            $check = W::check($key, self::typed());
            $keys  = array_merge([$key], !empty($_POST['twins']) ? W::twins($key) : []);
            $pdf   = Preview::pdf(
                $language,
                Preview::base((string) ($_POST['product'] ?? '')),
                self::draft($keys, array_diff_key($check['texts'], $check['errors']))
            );
        } catch (\Throwable $e) {
            http_response_code(422);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'The preview could not be made: ' . $e->getMessage();
            exit;
        }
        SDSPreviewResponse::send($pdf['bytes'], $pdf['filename']);
    }

    /** POST /admin/sds-wording/save. A text equal to the original is a reset. */
    public function save(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $db   = $this->requireTables();
        $key  = $this->keyFrom($_POST);
        $back = self::PAGE . '/edit?key=' . rawurlencode($key);

        $check = W::check($key, self::typed());
        if ($check['errors'] !== []) {
            $names = W::languageNames();
            $lines = [];
            foreach ($check['errors'] as $language => $problems) {
                $lines[] = (isset($names[$language]) ? $names[$language] . ': ' : '') . implode(' ', $problems);
            }
            $this->backTo($back, 'Not saved. ' . implode(' ', $lines));
        }
        $keys = array_merge([$key], !empty($_POST['twins']) ? W::twins($key) : []);
        if (!hash_equals(W::fingerprint($key), (string) ($_POST['fingerprint'] ?? ''))) {
            if (self::isSaved($keys, $check['texts'])) {   // the same form twice (a double click)
                redirect($back . '&saved=1');
            }
            $this->backTo($back, 'Not saved: somebody changed this text while you had it open. The boxes have what you typed; under "History" is what changed. Save again to use yours.');
        }
        $changes = [];
        foreach ($keys as $k) {
            $changes[$k] = array_intersect_key($check['texts'], array_flip(W::languages($k)));
        }
        try {
            $changed = Store::save($db, $changes, current_user_id());
        } catch (\Throwable $e) {
            error_log('SDS Wording save: ' . $e->getMessage());
            $this->backTo($back, 'Not saved: the database refused it. The boxes have what you typed; try again. (' . $e->getMessage() . ')');
        }
        if ($changed === []) {
            $_SESSION['_flash']['info'] = 'Nothing to save: the text is the same as before.';
            redirect($back);
        }
        $names = W::languageNames();
        $langs = array_values(array_unique(array_merge(...array_values($changed))));
        $notes = [];
        foreach ($check['notes'] as $language => $list) {
            foreach ($list as $note) {
                if (in_array($language, $langs, true) && !str_ends_with($note, '?')) {
                    $notes[] = ($names[$language] ?? $language) . ': ' . $note;
                }
            }
        }
        $isReset = array_filter($langs, static fn (string $l): bool => $check['texts'][$l] !== W::original($key, $l)) === [];
        $_SESSION['_flash']['success'] = ($isReset ? 'Reset to original (' : 'Saved (')
            . implode(', ', array_map(static fn (string $l): string => $names[$l] ?? $l, $langs))
            . (count($changed) > 1 ? '; ' . count($changed) . ' places' : '')
            . '). ' . (Republish::isLabelOnly($key) ? 'Labels printed from now on have the ' : 'New SDSs print the ')
            . ($isReset ? 'original' : 'new') . ' wording' . (Republish::isLabelOnly($key) ? '.' : ' from now on.')
            . ($notes !== [] ? ' ' . implode(' ', $notes) : '');
        redirect($back . '&saved=1');
    }

    /** POST /admin/sds-wording/search (JSON): the published SDSs with an old wording, a part per request. */
    public function search(): void
    {
        [$db, $key] = $this->jsonGuard();
        $cursor = [];
        if (in_array($_POST['type'] ?? null, Republish::SCAN, true)) {
            $cursor = ['type' => (string) $_POST['type'], 'id' => (int) ($_POST['id'] ?? 0)];
        }
        try {
            $keys = array_merge([$key], !empty($_POST['twins']) ? W::twins($key) : []);
            $r = Republish::search($db, $keys, $cursor, self::SEARCH_SECONDS);
            $r['codes'] = Republish::codes($db, $r['found']);
            $rows       = $r['found'] === [] ? [] : Republish::pending($db);
            $r['listed'] = array_map(static function (array $f) use ($rows, $key): bool {   // waiting for this text already
                $row = $rows[$f[0]][$f[1]] ?? null;
                return $row !== null && $row['version'] === $f[2] && in_array($key, $row['keys'], true);
            }, $r['found']);
            $r['own']   = Republish::codes($db, $r['own']);
            $r['frozen'] = Republish::labelNames($r['frozen']);
            $r['total'] = $cursor === [] ? Republish::total($db) : null;
            $this->json($r);
        } catch (\Throwable $e) {
            error_log('SDS Wording search: ' . $e->getMessage());
            $this->json(['message' => 'The search stopped: ' . $e->getMessage()]);
        }
    }

    /** POST /admin/sds-wording/republish (JSON): give the products found a new version at the next bulk publish. */
    public function republish(): void
    {
        [$db, $key] = $this->jsonGuard();
        $found = json_decode((string) ($_POST['found'] ?? ''), true);
        try {
            $keys = array_merge([$key], !empty($_POST['twins']) ? W::twins($key) : []);
            $n = Republish::queue($db, $keys, is_array($found) ? array_values($found) : [], current_user_id());
            $this->json(['queued' => $n]);
        } catch (\Throwable $e) {
            error_log('SDS Wording republish: ' . $e->getMessage());
            $this->json(['message' => 'Nothing was queued: ' . $e->getMessage()]);
        }
    }

    /** POST /admin/sds-wording/cancel: take back the products not republished yet (key: only the ones waiting for that text). */
    public function cancel(): void
    {
        $this->requireAdmin();
        CSRF::validateRequest();
        $db  = $this->requireTables();
        $key = is_string($_POST['key'] ?? null) && W::entry($_POST['key']) !== null ? $_POST['key'] : null;
        $all  = Republish::waiting($db);
        $n    = Republish::cancel($db, current_user_id(), $key);
        $off  = max(0, $all - Republish::waiting($db));
        $kept = max(0, $n - $off);   // these also wait for another text
        $says = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
        $isReset = $key === null || W::currentTexts($key) == array_combine(W::languages($key), array_map(static fn (string $l): string => (string) W::original($key, $l), W::languages($key)));
        $_SESSION['_flash'][$kept > 0 ? 'info' : 'success'] =   // a success message goes away by itself
            ($off > 0 || $kept === 0 ? $says($off, 'product is', 'products are') . ' off the list. A product a bulk publish is working on right now is still finished. ' : '')
            . ($kept > 0 ? $says($kept, 'product stays', 'products stay') . ' on the list, because another changed text is waiting too.'
                . ($isReset ? '' : ($kept === 1 ? ' Its new SDS' : ' Their new SDSs') . ' will have this wording as well. To stop that, use Reset to original here.') : '');
        redirect($key === null ? self::PAGE : self::PAGE . '/edit?key=' . rawurlencode($key));
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /**
     * Every text for the search box, and the official GHS statements and names
     * (locked), so a search for one says why it cannot be changed.
     *
     * @param array<string,array<string,array>> $stored Store::stored()
     */
    private static function listData(array $stored): array
    {
        $changed = array_map(static fn (array $rows): array => array_map('strval', array_keys($rows)), $stored);
        $out = [];
        foreach (W::catalogue() as $key => $entry) {
            $texts = W::currentTexts((string) $key);
            if ($texts === []) {
                continue;
            }
            $out[] = [
                'k' => (string) $key,
                'g' => (string) $entry['group'],
                'p' => array_map('strval', $entry['places'] ?? []),
                'n' => (string) $entry['name'],
                'w' => (string) $entry['when'],
                't' => $texts,
            ] + (isset($entry['lock']) ? ['l' => (string) $entry['lock']] : [])
              + (isset($changed[$key]) ? ['c' => $changed[$key]] : []);
        }
        $languages = array_map('strval', array_keys(W::languageNames()));
        foreach (GHSStatements::allHStatements() as $code => $_) {
            $texts = [];
            foreach ($languages as $language) {
                $texts[$language] = GHSStatements::hText((string) $code, $language);
            }
            $out[] = ['k' => '', 'g' => 'ghs', 'p' => [], 'n' => 'H statement ' . $code, 'w' => 'Prints when the product has this hazard.', 't' => $texts,
                'l' => 'Official GHS hazard statement. The wording is set by regulation.'];
        }
        foreach (GHSStatements::allNames($languages) as $what => $list) {
            foreach ($list as $texts) {
                $out[] = ['k' => '', 'g' => 'ghs', 'p' => [], 'n' => $what, 'w' => 'Prints in Section 2.', 't' => $texts,
                    'l' => 'Official GHS name. The wording is set by regulation.'];
            }
        }
        foreach (GHSStatements::allPStatements() as $code => $_) {
            $texts = [];
            foreach ($languages as $language) {
                $texts[$language] = GHSStatements::pText((string) $code, $language);
            }
            $out[] = ['k' => '', 'g' => 'ghs', 'p' => [], 'n' => 'P statement ' . $code, 'w' => 'Prints when a hazard of the product calls for it.', 't' => $texts,
                'l' => 'Official GHS precautionary statement. The wording is set by regulation.'];
        }
        return $out;
    }

    /** @return array<string,string> language => what was typed */
    private static function typed(): array
    {
        $text = $_POST['text'] ?? [];
        return is_array($text) ? array_filter($text, 'is_string') : [];
    }

    /** Whether every text prints this already. @param array<string,string> $texts language => text */
    private static function isSaved(array $keys, array $texts): bool
    {
        foreach ($keys as $k) {
            if (array_diff_assoc(array_intersect_key($texts, array_flip(W::languages($k))), W::currentTexts($k)) !== []) {
                return false;
            }
        }
        return $texts !== [];
    }

    /** @return array<string,array<string,string>> language => key => text */
    private static function draft(array $keys, array $texts): array
    {
        $draft = [];
        foreach ($texts as $language => $text) {
            foreach ($keys as $key) {
                $draft[$language][$key] = $text;
            }
        }
        return $draft;
    }

    private function requireAdmin(): void
    {
        if (!can_manage_users()) {
            http_response_code(403);
            include dirname(__DIR__) . '/Views/errors/403.php';
            exit;
        }
    }

    private function requireTables(): Database
    {
        $db = Database::getInstance();
        if (!Store::available($db)) {
            $_SESSION['_flash']['error'] = self::NEED_080;
            redirect(self::PAGE);
        }
        return $db;
    }

    /** A key of the catalogue, or back to the list. */
    private function keyFrom(array $input): string
    {
        $key = is_string($input['key'] ?? null) ? $input['key'] : '';
        if (W::entry($key) === null || W::languages($key) === []) {
            if ($key !== '') {
                $_SESSION['_flash']['error'] = 'That text does not exist.';
            }
            redirect(self::PAGE);
        }
        return $key;
    }

    /** The JSON calls: admin, token, migration, a text that can be changed. @return array{0:Database,1:string} */
    private function jsonGuard(): array
    {
        $message = null;
        if (!can_manage_users()) {
            $message = 'Only admins can change the SDS wording.';
        } elseif (!CSRF::validate((string) ($_POST['_csrf_token'] ?? ''))) {
            $message = 'Your session has ended. Reload the page and sign in again.';
        }
        $key = is_string($_POST['key'] ?? null) ? $_POST['key'] : '';
        if ($message === null && W::lockReason($key) !== null) {
            $message = (string) W::lockReason($key);
        }
        session_write_close();   // other tabs need not wait; not session_release(): a message for the next page stays
        $db = Database::getInstance();
        if ($message === null && !Store::available($db)) {
            $message = self::NEED_080;
        }
        if ($message !== null) {
            $this->json(['message' => $message]);
        }
        return [$db, $key];
    }

    private function json(array $data): never
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private function backTo(string $url, string $error): never
    {
        $_SESSION['_flash']['error']      = $error;
        $_SESSION['_flash']['_old_input'] = $_POST;
        redirect($url);
    }
}
