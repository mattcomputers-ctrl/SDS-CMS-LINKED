<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Models\RawMaterial;
use SDS\Services\NoSdsItems;
use SDS\Services\SDSAutoSendService;

/**
 * SDSs Not Sent > No SDS required items (owner, 2026-12-17; migration 075):
 * the shipped items that need no SDS (packaging, services). The page lists
 * them with what each covers, takes new codes (one per line, with an
 * optional note) and removes entries. Raw materials marked with their own
 * flag are in the same table; their Remove clears the flag as their edit
 * page does (owner, 2026-12-17: "Make it so an admin can go and remove
 * things from the no sds required list if we need to do that.").
 * mark() is shared with the "No SDS required" button on SDSs Not Sent rows.
 *
 * Viewing needs read access to SDSs Not Sent (AuthMiddleware: the
 * /sds-send-queue prefix); every change needs the rm_sds_not_required
 * capability (as the raw-material flag; admins have it) and a CSRF token.
 */
class NoSdsItemsController
{
    private const PAGE = '/sds-send-queue/no-sds-items';

    public function index(): void
    {
        $db = Database::getInstance();
        $items = NoSdsItems::all($db);
        $rawMaterials = NoSdsItems::flaggedRawMaterials($db);
        $rows = NoSdsItems::pageRows($items, $rawMaterials);
        view('sds-send-queue/no-sds-items', [
            'pageTitle' => 'No SDS required items',
            'available' => NoSdsItems::available($db),
            'rows'      => $rows,
            'coverage'  => NoSdsItems::coverage($db, array_map('strval', array_column($rows, 'key'))),
            'flagBases' => RawMaterial::sdsNotRequiredBases($db),
            'canEdit'   => can_edit('rm_sds_not_required'),
        ]);
    }

    /** POST /sds-send-queue/no-sds-items: mark the codes typed (one per line) with an optional note. */
    public function add(): void
    {
        if (!can_edit('rm_sds_not_required')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to mark items "No SDS required".';
            redirect(self::PAGE);
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!NoSdsItems::available($db)) {
            $_SESSION['_flash']['error'] = 'The No SDS required items list needs migration 075: run update.sh.';
            redirect(self::PAGE);
        }

        $note = trim((string) ($_POST['note'] ?? ''));
        if (mb_strlen($note, 'UTF-8') > NoSdsItems::MAX_NOTE) {
            $_SESSION['_flash']['error'] = 'Nothing was marked: the note is longer than ' . NoSdsItems::MAX_NOTE . ' characters.';
            redirect(self::PAGE);
        }
        $parsed = NoSdsItems::parseCodes((string) ($_POST['codes'] ?? ''));
        if ($parsed['codes'] === [] && $parsed['errors'] === []) {
            $_SESSION['_flash']['error'] = 'Type at least one item code, one per line.';
            redirect(self::PAGE);
        }

        $done = [];
        $refused = $parsed['errors'];
        $warnings = [];
        foreach ($parsed['codes'] as $code) {
            try {
                $r = self::mark($db, $code, $note);
            } catch (\Throwable $e) {
                $r = ['ok' => false, 'message' => $code . ' was not marked: ' . $e->getMessage(), 'warning' => null];
            }
            if ($r['ok']) {
                $done[] = $r['message'];
            } else {
                $refused[] = $r['message'];
            }
            if ($r['warning'] !== null) {
                $warnings[] = $r['warning'];
            }
        }
        if ($done !== []) {
            $_SESSION['_flash']['success'] = implode(' ', $done);
        }
        if ($refused !== []) {
            $_SESSION['_flash']['error'] = implode(' ', $refused);
        }
        if ($warnings !== []) {
            $_SESSION['_flash']['warning'] = implode(' ', $warnings);
        }
        redirect(self::PAGE);
    }

    /** POST /sds-send-queue/no-sds-items/{id}/remove: take an entry off the list. */
    public function remove(string $id): void
    {
        if (!can_edit('rm_sds_not_required')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to change the No SDS required items.';
            redirect(self::PAGE);
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        $row = NoSdsItems::remove($db, (int) $id, current_user_id());
        if ($row === null) {
            $_SESSION['_flash']['error'] = 'That entry is not on the list (it may have been removed already).';
            redirect(self::PAGE);
        }
        $still = isset(NoSdsItems::bases($db)[NoSdsItems::key((string) $row['item_key'])]);
        $_SESSION['_flash']['success'] = 'Removed ' . $row['item_code'] . ' from the list. '
            . ($still
                ? 'It is still marked No SDS required on its raw material (also listed on this page).'
                : 'New shipments of it are queued for an SDS again. Shipments already checked are not queued again.');
        redirect(self::PAGE);
    }

    /**
     * POST /sds-send-queue/no-sds-items/raw-material/{id}/remove: clear a raw
     * material's own "No SDS required" flag (owner, 2026-12-17: "Make it so
     * an admin can go and remove things from the no sds required list if we
     * need to do that."). RawMaterialController::clearNoSdsRequired() does
     * what clearing it on the edit page does (the write, the
     * sds_not_required_cleared audit entry); a refusal the edit page also
     * makes shows the edit page's message.
     */
    public function removeRawMaterial(string $id): void
    {
        if (!can_edit('rm_sds_not_required')) {
            $_SESSION['_flash']['error'] = RawMaterialController::SDS_FLAG_NO_PERMISSION;
            redirect(self::PAGE);
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!RawMaterial::hasSdsNotRequiredColumn($db)) {
            $_SESSION['_flash']['error'] = 'The raw-material flag needs migration 064. Run update.sh.';
            redirect(self::PAGE);
        }
        $rm = RawMaterial::findById((int) $id);
        if ($rm === null) {
            $_SESSION['_flash']['error'] = RawMaterialController::SDS_FLAG_NOT_FOUND;
            redirect(self::PAGE);
        }
        $code = (string) $rm['internal_code'];
        $r = (new RawMaterialController())->clearNoSdsRequired($rm);
        if (!$r['changed']) {
            $_SESSION['_flash']['success'] = $code . ' already needs an SDS.';
            redirect(self::PAGE);
        }
        $key = NoSdsItems::key($code);
        $still = isset(NoSdsItems::bases($db)[$key]);
        // A resale item whose resale SDS cannot be published yet (not
        // reviewed, no composition) is not sent anything: its shipments are
        // held on SDSs Not Sent, and the message says what to do.
        $rmId = (int) $rm['id'];
        $resale = NoSdsItems::isResaleRawMaterial($db, $rmId);
        $_SESSION['_flash']['success'] = NoSdsItems::rawMaterialRemovedMessage(
            $code,
            $resale,
            $still ? $key : null,
            $resale && isset(NoSdsItems::resaleBlocks($db, [$rmId])[$rmId])
        );
        redirect(self::PAGE);
    }

    /**
     * Mark one code "No SDS required" (the SDSs Not Sent button, the add
     * form). What it does is NoSdsItems::target():
     *   - a product with a current formula (the code, its code before the
     *     first hyphen, or the product an alias points at), or one of our
     *     products without a formula that no raw material shares: refused;
     *   - an active private label custom code made from a raw material that
     *     needs an SDS (migration 077): refused;
     *   - already marked: nothing changes; its pending rows are cleared;
     *   - a raw material's code: that raw material's own flag
     *     (RawMaterialController::markNoSdsRequired(), the edit-page save
     *     path and audit action), on the first raw material of the base,
     *     the one aliases, labels and shipments follow;
     *   - anything else: the "No SDS required items" list, audited as
     *     no_sds_item_added; that key's pending rows are cleared at once.
     * The caller has checked the rm_sds_not_required capability and CSRF.
     *
     * @return array{ok:bool, kind:string, key:string, cleared:int, message:string, warning:?string}
     */
    public static function mark(Database $db, string $code, string $note = '', string $description = ''): array
    {
        $code = trim($code);
        $t = NoSdsItems::target($db, $code);
        $key = $t['key'];
        $out = ['ok' => false, 'kind' => $t['kind'], 'key' => $key, 'cleared' => 0, 'message' => '', 'warning' => null];
        $covers = ($key !== '' && mb_strtoupper($code, 'UTF-8') !== $key) ? ' (it covers ' . $key . ' and its pack sizes)' : '';

        switch ($t['kind']) {
            case NoSdsItems::KIND_INVALID:
                $out['message'] = '"' . $code . '" was not marked: there is no code before its first hyphen.';
                return $out;

            case NoSdsItems::KIND_FORMULA:
                $out['message'] = $code . ' was not marked: ' . $t['formula'] . ' is a product with a formula, so it needs an SDS.';
                return $out;

            case NoSdsItems::KIND_PRIVATE_LABEL:
                $out['message'] = $code . ' was not marked: it is a private label code made from raw material ' . $t['pl_rm_code'] . ', which needs an SDS.';
                return $out;

            case NoSdsItems::KIND_PRODUCT:
                $out['message'] = $code . ' was not marked: ' . $t['product'] . ' is one of our products, so it needs an SDS.';
                return $out;

            case NoSdsItems::KIND_MARKED:
                $out['ok'] = true;
                $out['cleared'] = self::clearPending($db, $key);
                $out['message'] = $code . ' is already marked No SDS required' . $covers . '; ' . self::rows($out['cleared']) . ' cleared.';
                return $out;

            case NoSdsItems::KIND_RAW_MATERIAL:
                if (!RawMaterial::hasSdsNotRequiredColumn($db)) {
                    $out['message'] = $code . ' was not marked: the raw-material flag needs migration 064. Run update.sh.';
                    return $out;
                }
                $rm = RawMaterial::findById((int) $t['rm_id']);
                if ($rm === null) {
                    $out['message'] = $code . ' was not marked: its raw material was not found.';
                    return $out;
                }
                $r = (new RawMaterialController())->markNoSdsRequired($rm, $note);
                // The flag's own clean-up ran for every marked item; this mark's rows too.
                $out['cleared'] = $r['dismissed'] + self::clearPending($db, $key);
                $out['ok'] = true;
                $out['message'] = 'Marked raw material ' . $rm['internal_code'] . ' No SDS required' . $covers
                    . '; ' . self::rows($out['cleared']) . ' cleared.';
                $out['warning'] = $r['warnings'] !== [] ? implode(' ', $r['warnings']) : null;
                return $out;

            default:   // NoSdsItems::KIND_ITEM
                if (!NoSdsItems::available($db)) {
                    $out['message'] = $code . ' was not marked: the No SDS required items list needs migration 075. Run update.sh.';
                    return $out;
                }
                $description = trim($description) !== '' ? $description : NoSdsItems::shippedDescription($db, $code);
                NoSdsItems::add($db, $code, $key, $note, $description, current_user_id());
                $out['cleared'] = self::clearPending($db, $key);
                $out['ok'] = true;
                $out['message'] = 'Marked ' . $code . ' No SDS required' . $covers . '; ' . self::rows($out['cleared']) . ' cleared.';
                return $out;
        }
    }

    /** Dismiss this key's pending SDSs Not Sent rows now. Never breaks the mark. */
    private static function clearPending(Database $db, string $key): int
    {
        try {
            return SDSAutoSendService::dismissNotRequiredPending($db, [$key => true]);
        } catch (\Throwable $e) {
            error_log('No SDS required: clearing SDSs Not Sent rows for ' . $key . ' failed: ' . $e->getMessage());
            return 0;
        }
    }

    private static function rows(int $n): string
    {
        return $n . ($n === 1 ? ' row' : ' rows');
    }
}
