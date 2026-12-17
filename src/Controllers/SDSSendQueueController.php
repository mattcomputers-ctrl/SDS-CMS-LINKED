<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Models\Customer;
use SDS\Services\AliasPublisher;
use SDS\Services\BulkPublishQueue;
use SDS\Services\MailService;
use SDS\Services\NoSdsItems;
use SDS\Services\SDSAutoSendService;
use SDS\Services\SdsNotRequiredException;
use SDS\Services\SendQueueCheck;

class SDSSendQueueController
{
    /** Why findPublishedSds() returned null for an alias (audit #53 / Q9). */
    private ?string $aliasError = null;

    /** findPublishedSds() returned null because the alias resolves to a raw material marked No SDS required (migration 064). */
    private bool $aliasNotRequired = false;

    /** The alias's own rows (lang => sds_versions row) from the last findPublishedSds(); null = not an alias. */
    private ?array $aliasRows = null;
    /** The code the alias's sheet prints (AliasPublisher::printedCode()); '' when not an alias. */
    private string $aliasSheetCode = '';

    /** Why the last findPublishedSds() could not publish an alias's other languages (English still goes out). */
    private ?string $languageError = null;

    /** Finished good ids bulk publish cannot publish (computeEligibleFinishedGoods 'blocked'), loaded once per request. */
    private ?array $bulkBlocked = null;


    /** NoSdsItems::bases() (raw-material flag + list) for this request (migrations 064, 075). */
    private ?array $noSdsBases = null;

    public function index(): void
    {
        $db = Database::getInstance();

        // Migration 064: pending rows for items marked No SDS required (non-
        // chemicals, and since 075 packaging and services on the list) are
        // dismissed before the list is shown. This also runs without mail
        // configured, when the cron auto-send never retries.
        try {
            $dismissed = SDSAutoSendService::dismissNotRequiredPending($db);
            if ($dismissed > 0) {
                $_SESSION['_flash']['info'] = "{$dismissed} pending item(s) dismissed: they are marked No SDS required.";
            }
        } catch (\Throwable $e) {
            // Never break the queue page over the clean-up.
        }
        session_release();   // 2026-12-14: read-only from here; other tabs need not wait

        $items = $db->fetchAll(
            "SELECT q.*, c.ship_to_name AS customer_name, c.regulatory_email, c.sds_languages, c.sds_send_mode,
                    c.is_active AS customer_is_active, c.sds_send_active_since AS customer_active_since
             FROM sds_send_queue q
             JOIN customers c ON c.id = q.customer_id
             WHERE q.status = 'pending'
             ORDER BY c.ship_to_name, q.shipment_date DESC, q.id"
        );

        $sentCount = $db->fetch(
            "SELECT COUNT(*) AS cnt FROM sds_send_queue WHERE status = 'sent'"
        );

        // Owner, 2026-12-14: "SDSs Not Sent": who each should have gone to,
        // whether it is ready to send now (stored by Re-check and the hourly
        // auto-send, migration 071), and why not.
        $show = in_array($_GET['show'] ?? '', [SendQueueCheck::READY, 'waiting'], true) ? $_GET['show'] : 'all';
        $counts = ['all' => count($items), SendQueueCheck::READY => 0, 'waiting' => 0, 'unchecked' => 0];
        foreach ($items as $it) {
            $st = $it['check_status'] ?? null;
            if ($st === SendQueueCheck::READY) {
                $counts[SendQueueCheck::READY]++;
            } elseif ($st === null) {
                $counts['unchecked']++;
            } else {
                $counts['waiting']++;
            }
        }
        if ($show !== 'all') {
            $items = array_values(array_filter($items, static fn (array $it): bool => $show === SendQueueCheck::READY
                ? ($it['check_status'] ?? null) === SendQueueCheck::READY
                : ($it['check_status'] ?? null) !== null && $it['check_status'] !== SendQueueCheck::READY));
        }

        // Owner, 2026-12-17: the "No SDS required" button on each row. What
        // it would do for each item (NoSdsItems::targets(): refused for one
        // of our products, a raw material's own flag, or the list), worked
        // out again when it is pressed. Every item at once, in a few queries
        // (reviewer, 2026-12-17: not up to six per item).
        $noSdsTargets = [];
        if (can_edit('rm_sds_not_required') && $items !== []) {
            try {
                $noSdsTargets = NoSdsItems::targets($db, array_map([SendQueueCheck::class, 'item'], $items));
            } catch (\Throwable $e) {
                $noSdsTargets = [];   // never break the page over the buttons
            }
        }

        view('sds-send-queue/index', [
            'pageTitle'      => 'SDSs Not Sent',
            'items'          => $items,
            'sentCount'      => (int) ($sentCount['cnt'] ?? 0),
            'counts'         => $counts,
            'show'           => $show,
            'canCheck'       => SendQueueCheck::available($db),
            'bulkRunning'    => BulkPublishQueue::isRunning(),
            'noSdsTargets'   => $noSdsTargets,
            'noSdsListReady' => NoSdsItems::available($db),
        ]);
    }

    /**
     * POST /sds-send-queue/{id}/no-sds-required (owner, 2026-12-17): mark
     * the row's item "No SDS required". A raw material gets its own flag
     * (RawMaterialController's save path and audit action); any other item
     * goes on the "No SDS required items" list. A product with a formula is
     * refused. The item's pending rows are cleared at once
     * (NoSdsItemsController::mark()). Same permission as the raw-material
     * flag.
     */
    public function markNoSdsRequired(string $id): void
    {
        if (!can_edit('rm_sds_not_required')) {
            $_SESSION['_flash']['error'] = 'You do not have permission to mark items "No SDS required".';
            redirect('/sds-send-queue');
        }
        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM sds_send_queue WHERE id = ?", [(int) $id]);
        if (!$item || $item['status'] !== 'pending') {
            $_SESSION['_flash']['error'] = 'Queue item not found or already processed.';
            redirect('/sds-send-queue');
        }

        try {
            $r = NoSdsItemsController::mark($db, SendQueueCheck::item($item), '', (string) ($item['item_description'] ?? ''));
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'message' => SendQueueCheck::item($item) . ' was not marked: ' . $e->getMessage(), 'warning' => null];
        }
        $_SESSION['_flash'][$r['ok'] ? 'success' : 'error'] = $r['message'];
        if ($r['warning'] !== null) {
            $_SESSION['_flash']['warning'] = $r['warning'];
        }
        redirect('/sds-send-queue#customer-' . (int) $item['customer_id']);
    }

    /**
     * Send SDS for a single queued item.
     */
    public function send(string $id): void
    {
        if (!can_edit('sds_send_queue')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/sds-send-queue');
        }

        CSRF::validateRequest();
        $db = Database::getInstance();

        $item = $db->fetch("SELECT * FROM sds_send_queue WHERE id = ?", [(int) $id]);
        if (!$item || $item['status'] !== 'pending') {
            $_SESSION['_flash']['error'] = 'Queue item not found or already processed.';
            redirect('/sds-send-queue');
        }

        $customer = Customer::findById((int) $item['customer_id']);
        if (!$customer || empty($customer['regulatory_email'])) {
            $_SESSION['_flash']['error'] = 'Customer has no regulatory email.';
            redirect('/sds-send-queue');
        }

        // Owner, 2026-12-14: wait for a running bulk publish to finish.
        if (BulkPublishQueue::isRunning()) {
            $_SESSION['_flash']['error'] = SDSAutoSendService::BULK_RUNNING_MESSAGE;
            redirect('/sds-send-queue');
        }
        if (!self::takeSendLock($db)) {
            $_SESSION['_flash']['error'] = self::SEND_BUSY_MESSAGE;
            redirect('/sds-send-queue');
        }

        // Determine item identifier
        $itemIdentifier = (!empty($item['item_name']) && $item['item_name'] !== $item['item_code'])
            ? $item['item_name'] : $item['item_code'];

        // Resolve to FG
        $stripped = str_contains($itemIdentifier, '-')
            ? substr($itemIdentifier, 0, strpos($itemIdentifier, '-'))
            : $itemIdentifier;

        // A finished good or a resale item, resolved as auto-send does
        // (owner, 2026-12-14).
        $fg = SDSAutoSendService::resolveSendTarget($db, $itemIdentifier);
        if ($fg === null || (!empty($fg['resale_rm_id']) && $this->isNoSdsBase((string) $fg['product_code'], $db))) {
            // Migration 064: a non-chemical is dismissed, not failed.
            $base = $fg['product_code'] ?? SDSAutoSendService::resolveProductCode($db, $itemIdentifier) ?? $stripped;
            if ($this->isNoSdsBase((string) $base, $db)) {
                $this->dismissNoSds($item, $itemIdentifier, $db);
            }
            $_SESSION['_flash']['error'] = "Could not resolve product code for '{$itemIdentifier}'.";
            redirect('/sds-send-queue');
        }

        // Owner, 2026-12-14: only a product bulk publish can publish is sent.
        $hold = SDSAutoSendService::bulkHoldReasonFor($fg, $db, $this->bulkBlocked);
        if ($hold !== null) {
            SDSAutoSendService::holdQueueRow($db, $item, $hold);
            $_SESSION['_flash']['error'] = "Not sent for '{$itemIdentifier}'. {$hold}";
            redirect('/sds-send-queue');
        }

        // Find published SDS
        $languages = self::customerLanguages($customer);
        $sdsVersion = $this->findPublishedSds($fg, $itemIdentifier, $db, $languages);
        if (!$sdsVersion && $this->aliasNotRequired) {
            $this->dismissNoSds($item, $itemIdentifier, $db);
        }
        if (!$sdsVersion) {
            $_SESSION['_flash']['error'] = $this->aliasError !== null
                ? "Alias SDS for '{$itemIdentifier}' could not be published: {$this->aliasError}"
                : "No published SDS found for '{$itemIdentifier}'. Please publish the SDS first.";
            redirect('/sds-send-queue');
        }

        try {
            $result = $this->sendEmail($customer, $fg, $sdsVersion, $item, $db, $languages);

            $db->update('sds_send_queue', [
                'status'      => 'sent',
                'resolved_by' => current_user_id(),
                'resolved_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [(int) $id]);

            $msg = 'SDS (' . implode(', ', array_map('strtoupper', $result['sent'])) . ") sent to {$customer['regulatory_email']} for {$itemIdentifier}.";
            if ($result['missing'] !== []) {
                $msg .= ' Not published, so not sent: ' . implode(', ', array_map('strtoupper', $result['missing']))
                    . ($this->languageError !== null ? ' (' . $this->languageError . ')' : '') . '.';
            }
            // A language left out is a warning: it stays until closed (only
            // success messages fade).
            $_SESSION['_flash'][$result['missing'] !== [] ? 'warning' : 'success'] = $msg;
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Send failed: ' . $e->getMessage()
                . ($this->languageError !== null ? ' (' . $this->languageError . ')' : '');
        }

        redirect('/sds-send-queue');
    }

    /**
     * Send SDS for all pending items for a customer.
     */
    public function sendForCustomer(): void
    {
        if (!can_edit('sds_send_queue')) {
            redirect('/sds-send-queue');
        }

        CSRF::validateRequest();
        $db = Database::getInstance();
        $customerId = (int) ($_POST['customer_id'] ?? 0);

        $customer = Customer::findById($customerId);
        if (!$customer || empty($customer['regulatory_email'])) {
            $_SESSION['_flash']['error'] = 'Customer not found or has no regulatory email.';
            redirect('/sds-send-queue');
        }

        // Owner, 2026-12-14: wait for a running bulk publish to finish.
        if (BulkPublishQueue::isRunning()) {
            $_SESSION['_flash']['error'] = SDSAutoSendService::BULK_RUNNING_MESSAGE;
            redirect('/sds-send-queue');
        }
        if (!self::takeSendLock($db)) {
            $_SESSION['_flash']['error'] = self::SEND_BUSY_MESSAGE;
            redirect('/sds-send-queue');
        }

        $items = $db->fetchAll(
            "SELECT * FROM sds_send_queue WHERE customer_id = ? AND status = 'pending' ORDER BY shipment_date, id",
            [$customerId]
        );
        $c = $this->sendRows($customer, $items, $db);
        $_SESSION['_flash']['success'] = self::sendSummary($c, (string) $customer['regulatory_email']);
        redirect('/sds-send-queue');
    }

    /**
     * Re-check whether each unsent SDS is generated and ready to send
     * (owner, 2026-12-14). Read-only: nothing is published or emailed.
     */
    public function recheck(): void
    {
        if (!can_read('sds_send_queue')) {
            redirect('/sds-send-queue');
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!SendQueueCheck::available($db)) {
            $_SESSION['_flash']['error'] = 'Re-check needs migration 071: run update.sh.';
            redirect('/sds-send-queue');
        }
        $customerId = (int) ($_POST['customer_id'] ?? 0);
        try {
            SDSAutoSendService::dismissNotRequiredPending($db);
            $r = SendQueueCheck::checkAll($db, $customerId > 0 ? $customerId : null);
            $_SESSION['_flash']['success'] = "Re-checked {$r['checked']} unsent SDS(s): {$r['ready']} ready to send"
                . ($r['held'] > 0 ? ", {$r['held']} held (bulk publish cannot publish the product)" : '')
                . ($r['not_ready'] > 0 ? ", {$r['not_ready']} not ready" : '')
                . ($r['customer'] > 0 ? ", {$r['customer']} for a customer the automatic send skips" : '')
                . (($r['not_required'] ?? 0) > 0 ? ", {$r['not_required']} cleared (marked No SDS required)" : '') . '.';
        } catch (\Throwable $e) {
            $_SESSION['_flash']['error'] = 'Re-check failed: ' . $e->getMessage();
        }
        redirect('/sds-send-queue' . ($customerId > 0 ? '#customer-' . $customerId : ''));
    }

    /**
     * Send every unsent SDS that is ready (owner, 2026-12-14): re-checks
     * first, then sends the ready rows per customer the way Send all does
     * (the customer's languages; one sheet per product in the OSHA modes).
     */
    public function sendReady(): void
    {
        if (!can_edit('sds_send_queue')) {
            redirect('/sds-send-queue');
        }
        CSRF::validateRequest();
        $db = Database::getInstance();
        if (!SendQueueCheck::available($db)) {
            $_SESSION['_flash']['error'] = 'Send all ready needs migration 071: run update.sh.';
            redirect('/sds-send-queue');
        }
        if (BulkPublishQueue::isRunning()) {
            $_SESSION['_flash']['error'] = SDSAutoSendService::BULK_RUNNING_MESSAGE;
            redirect('/sds-send-queue');
        }
        if (!self::takeSendLock($db)) {
            $_SESSION['_flash']['error'] = self::SEND_BUSY_MESSAGE;
            redirect('/sds-send-queue');
        }
        $customerId = (int) ($_POST['customer_id'] ?? 0);
        SDSAutoSendService::dismissNotRequiredPending($db);
        SendQueueCheck::checkAll($db, $customerId > 0 ? $customerId : null);

        $rows = $db->fetchAll(
            "SELECT * FROM sds_send_queue WHERE status = 'pending' AND check_status = ?"
            . ($customerId > 0 ? ' AND customer_id = ?' : '') . " ORDER BY customer_id, shipment_date, id",
            $customerId > 0 ? [SendQueueCheck::READY, $customerId] : [SendQueueCheck::READY]
        );
        if ($rows === []) {
            $_SESSION['_flash']['info'] = 'Nothing is ready to send. The list below says why each SDS is not ready.';
            redirect('/sds-send-queue');
        }
        $byCustomer = [];
        foreach ($rows as $row) {
            $byCustomer[(int) $row['customer_id']][] = $row;
        }
        $lines = [];
        $total = ['sent' => 0, 'failed' => 0];
        foreach ($byCustomer as $cid => $items) {
            $customer = Customer::findById($cid);
            if (!$customer || empty($customer['regulatory_email'])) {
                continue;
            }
            $c = $this->sendRows($customer, $items, $db);
            $total['sent'] += $c['sent'];
            $total['failed'] += $c['failed'];
            $lines[] = ($customer['ship_to_name'] ?: $customer['ship_to']) . ': ' . self::sendSummary($c, (string) $customer['regulatory_email']);
        }
        SendQueueCheck::checkAll($db, $customerId > 0 ? $customerId : null);
        $_SESSION['_flash'][$total['failed'] > 0 ? 'error' : 'success'] = "Sent {$total['sent']} ready SDS(s). " . implode(' ', $lines);
        redirect('/sds-send-queue');
    }

    /**
     * Send queue rows of one customer (Send all, Send all ready): the
     * customer's languages, one email per row, one sheet per product in the
     * OSHA modes; held, unresolved and No-SDS-required rows are handled as
     * before.
     *
     * @param list<array> $items pending sds_send_queue rows of $customer
     * @return array{sent:int, failed:int, held:int, covered:int, not_required:int, not_sent:list<string>}
     */
    private function sendRows(array $customer, array $items, Database $db): array
    {
        $sent = 0;
        $failed = 0;
        $held = 0;
        $covered = 0;    // rows resolved by an email already sent for the same product (per shipment date for every_order)
        $emailed = [];   // SDSAutoSendService::sendOnceKey() => true, once that sheet has gone out in this request
        $onePerItem = ($customer['sds_send_mode'] ?? '') !== 'every_order';
        $notRequired = 0;
        $notSent = [];   // "R1055 (ES)": languages with no published PDF
        $languages = self::customerLanguages($customer);

        foreach ($items as $item) {
            $itemIdentifier = (!empty($item['item_name']) && $item['item_name'] !== $item['item_code'])
                ? $item['item_name'] : $item['item_code'];

            $stripped = str_contains($itemIdentifier, '-')
                ? substr($itemIdentifier, 0, strpos($itemIdentifier, '-'))
                : $itemIdentifier;

            $fg = SDSAutoSendService::resolveSendTarget($db, $itemIdentifier);
            if ($fg === null || (!empty($fg['resale_rm_id']) && $this->isNoSdsBase((string) $fg['product_code'], $db))) {
                // Migration 064: a non-chemical is dismissed, not counted as failed.
                $base = $fg['product_code'] ?? SDSAutoSendService::resolveProductCode($db, $itemIdentifier) ?? $stripped;
                if ($this->isNoSdsBase((string) $base, $db)) {
                    if (SDSAutoSendService::dismissQueueItemNoSds($db, (int) $item['id'], (string) ($item['reason'] ?? ''), current_user_id())) {
                        $notRequired++;
                    }
                    continue;
                }
                $failed++;
                continue;
            }

            // Owner, 2026-12-14: only a product bulk publish can publish is sent.
            $hold = SDSAutoSendService::bulkHoldReasonFor($fg, $db, $this->bulkBlocked);
            if ($hold !== null) {
                SDSAutoSendService::holdQueueRow($db, $item, $hold);
                $held++;
                continue;
            }

            $sdsVersion = $this->findPublishedSds($fg, $itemIdentifier, $db, $languages);
            if (!$sdsVersion) {
                if ($this->aliasNotRequired) {
                    if (SDSAutoSendService::dismissQueueItemNoSds($db, (int) $item['id'], (string) ($item['reason'] ?? ''), current_user_id())) {
                        $notRequired++;
                    }
                    continue;
                }
                $failed++;
                continue;
            }

            // Rows for one product on several shipment dates (held until bulk
            // publish could publish it) would each email the same sheet. In the
            // OSHA modes the customer needs it once: the earliest row sends it
            // and the later rows are resolved with that email, as the cron
            // retry does. Keyed by the code without its pack size and the
            // sheet (sendOnceKey()), so a different product or another alias
            // code is still sent. A customer who gets an SDS with every order
            // gets it once per shipment date (the pack sizes of one product
            // shipped together), as the cron retry sends them.
            $sendKey = SDSAutoSendService::sendOnceKey($itemIdentifier, $sdsVersion);
            if (!$onePerItem) {
                $sendKey .= '@' . (string) ($item['shipment_date'] ?? '');
            }
            if (isset($emailed[$sendKey])) {
                $db->update('sds_send_queue', [
                    'status'      => 'sent',
                    'resolved_by' => current_user_id(),
                    'resolved_at' => date('Y-m-d H:i:s'),
                ], "id = ? AND status = 'pending'", [(int) $item['id']]);
                $covered++;
                continue;
            }

            // Still pending? (Sent or dismissed since this page loaded.)
            if ($db->fetch("SELECT id FROM sds_send_queue WHERE id = ? AND status = 'pending'", [(int) $item['id']]) === null) {
                continue;
            }
            try {
                $result = $this->sendEmail($customer, $fg, $sdsVersion, $item, $db, $languages);
                $emailed[$sendKey] = true;
                $db->update('sds_send_queue', [
                    'status'      => 'sent',
                    'resolved_by' => current_user_id(),
                    'resolved_at' => date('Y-m-d H:i:s'),
                ], "id = ? AND status = 'pending'", [(int) $item['id']]);
                $sent++;
                if ($result['missing'] !== []) {
                    $notSent[] = $itemIdentifier . ' (' . implode(', ', array_map('strtoupper', $result['missing'])) . ')';
                }
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'held' => $held, 'covered' => $covered, 'not_required' => $notRequired, 'not_sent' => $notSent];
    }

    /** Shown when the hourly auto-send holds the send lock (2026-12-14). */
    private const SEND_BUSY_MESSAGE = 'The hourly auto-send is sending SDSs right now. Try again in a minute, so no customer gets the same SDS twice.';

    /**
     * The lock the hourly auto-send holds while it sends
     * (SDSAutoSendService::SEND_LOCK), so a send from this page and the
     * cron's retry never email the same rows at once. Released when the
     * request ends (the connection closes).
     */
    private static function takeSendLock(Database $db): bool
    {
        $r = $db->fetch("SELECT GET_LOCK(?, 0) AS g", [SDSAutoSendService::SEND_LOCK]);
        return (int) ($r['g'] ?? 0) === 1;
    }

    /** Pure: the message for a sendRows() result. */
    private static function sendSummary(array $c, string $email): string
    {
        return "{$c['sent']} SDS sent to {$email}."
            . ($c['failed'] > 0 ? " {$c['failed']} could not be sent." : '')
            . ($c['held'] > 0 ? " {$c['held']} held: bulk publish cannot publish their product, so they were not sent (see Why)." : '')
            . ($c['covered'] > 0 ? " {$c['covered']} more for a product already emailed above resolved with that email (one SDS per product: pack sizes share it; for customers who get SDSs with every order, one per shipment)." : '')
            . ($c['not_required'] > 0 ? " {$c['not_required']} dismissed: marked No SDS required." : '')
            . ($c['not_sent'] !== [] ? ' Not published, so not sent: ' . implode('; ', $c['not_sent']) . '.' : '');
    }

    public function dismiss(string $id): void
    {
        if (!can_edit('sds_send_queue')) {
            redirect('/sds-send-queue');
        }

        CSRF::validateRequest();
        $db = Database::getInstance();

        $db->update('sds_send_queue', [
            'status'      => 'dismissed',
            'resolved_by' => current_user_id(),
            'resolved_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int) $id]);

        $_SESSION['_flash']['success'] = 'Queue item dismissed.';
        redirect('/sds-send-queue');
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /**
     * Migration 064: is $base (the code this controller's own resolution
     * produced when it found no finished good) a base whose representative
     * raw material is marked No SDS required, or (migration 075) a key on the
     * "No SDS required items" list? Loaded once per request.
     */
    private function isNoSdsBase(string $base, Database $db): bool
    {
        $this->noSdsBases ??= NoSdsItems::bases($db);
        return isset($this->noSdsBases[\SDS\Models\RawMaterial::baseKey($base)]);
    }

    /** Migration 064: dismiss one queue row whose item needs no SDS, flash why, back to the queue. */
    private function dismissNoSds(array $item, string $itemIdentifier, Database $db): never
    {
        SDSAutoSendService::dismissQueueItemNoSds($db, (int) $item['id'], (string) ($item['reason'] ?? ''), current_user_id());
        $_SESSION['_flash']['success'] = "Nothing to send for '{$itemIdentifier}': it is marked No SDS required. The queue item was dismissed.";
        redirect('/sds-send-queue');
    }

    /**
     * The customer's SDS languages (lower-case, English when none is set),
     * the same list shipment emails attach (SDSAutoSendService::sendOrderEmail).
     *
     * @return list<string>
     */
    private static function customerLanguages(array $customer): array
    {
        $langs = array_values(array_unique(array_map('strtolower', Customer::getLanguages($customer))));
        return $langs !== [] ? $langs : ['en'];
    }

    /**
     * The English published row that gates a queue send (and is logged as
     * the version sent). For an alias, its own rows in English plus
     * $languages are kept in $this->aliasRows for sendEmail(). English is
     * the gate, as before: when another language cannot be published, the
     * languages that are published still go out and $this->languageError
     * says why the rest did not.
     *
     * @param list<string> $languages the customer's languages
     */
    private function findPublishedSds(array $fg, string $itemIdentifier, Database $db, array $languages): ?array
    {
        $this->aliasError = null;
        $this->aliasNotRequired = false;
        $this->aliasRows = null;
        $this->aliasSheetCode = '';
        $this->languageError = null;
        $alias = $db->fetch("SELECT id, customer_code, internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$itemIdentifier]);

        if ($alias) {
            // Audit #53 / Q9: an alias is sent as ITS OWN published sheet
            // (pack variants share one), published first when it has none.
            // Never the base sheet re-branded from a snapshot.
            try {
                $rows = AliasPublisher::ensurePublished((int) $alias['id'], current_user_id(), 'Published for the SDS send queue', $db, ['en']);
            } catch (SdsNotRequiredException $e) {
                // Migration 064: the alias resolves to a non-chemical.
                $this->aliasNotRequired = true;
                $this->aliasError = $e->getMessage();
                return null;
            } catch (\Throwable $e) {
                $this->aliasError = $e->getMessage();
                return null;
            }
            if (!isset($rows['en'])) {
                return null;
            }
            $this->aliasRows = $this->withOtherLanguages((int) $alias['id'], $rows, $languages, $db);
            $this->aliasSheetCode = AliasPublisher::printedCode($alias, $db);
            return $this->aliasRows['en'] ?? null;
        }

        // The finished good's own sheet, or a resale item's (owner, 2026-12-14).
        return SDSAutoSendService::publishedBaseSheet($db, $fg, 'en');
    }

    /**
     * An alias's rows ($rows: at least English, on disk) with the customer's
     * other languages added. Publishing the alias again (every language,
     * English too) makes the rows returned the new ones. When that is
     * refused (a publish gate) or a language is still missing, the rows
     * that are published and on disk are used, English included, and
     * $this->languageError says why; sendEmail() reports the languages left.
     *
     * @param array<string,array> $rows      lang => sds_versions row
     * @param list<string>        $languages the customer's languages
     * @return array<string,array>
     */
    private function withOtherLanguages(int $aliasId, array $rows, array $languages, Database $db): array
    {
        $wanted = array_values(array_unique(array_merge(['en'], $languages)));
        if (count($wanted) === 1) {
            return $rows;
        }
        try {
            return AliasPublisher::ensurePublished($aliasId, current_user_id(), 'Published for the SDS send queue', $db, $wanted);
        } catch (\Throwable $e) {
            $this->languageError = $e->getMessage();
            $full = $db->fetch('SELECT id, customer_code, description, internal_code_base FROM aliases WHERE id = ?', [$aliasId]);
            if ($full === null) {
                return $rows;
            }
            return AliasPublisher::onDisk(AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($full, $db), $wanted)) + $rows;
        }
    }

    /**
     * Email the item's sheet in each of the customer's languages, as
     * shipment emails do: the alias's own rows (findPublishedSds()) for an
     * alias, else the newest published row per language. Attachments are
     * named R1055_SDS.pdf / R1055_ESP_SDS.pdf (SDSAutoSendService::
     * attachmentName). A language with no published PDF is skipped and
     * reported back; at least one sheet must go out.
     *
     * @param list<string> $languages the customer's languages
     * @return array{sent: list<string>, missing: list<string>}
     */
    private function sendEmail(array $customer, array $fg, array $sdsVersion, array $queueItem, Database $db, array $languages): array
    {
        $basePath = \SDS\Core\App::basePath();

        $itemIdentifier = (!empty($queueItem['item_name']) && $queueItem['item_name'] !== $queueItem['item_code'])
            ? $queueItem['item_name'] : $queueItem['item_code'];

        // Audit #53 / Q9: each attachment is the PDF of a published row (an
        // alias's own published sheet for alias items) — never a snapshot
        // re-render.
        $gateLang = strtolower((string) ($sdsVersion['language'] ?? 'en'));
        $attachments = [];
        $usedNames = [];
        $sent = [];
        $missing = [];
        foreach ($languages as $lang) {
            if ($this->aliasRows !== null) {
                $row = $this->aliasRows[$lang] ?? null;
            } elseif ($lang === $gateLang) {
                $row = $sdsVersion;
            } else {
                $row = SDSAutoSendService::publishedBaseSheet($db, $fg, (string) $lang);
            }
            $stored = $row !== null ? ltrim((string) ($row['pdf_path'] ?? ''), '/') : '';
            $pdfPath = $basePath . '/' . $stored;
            if ($stored === '' || !is_file($pdfPath)) {
                $missing[] = $lang;
                continue;
            }
            $attachments[] = [
                'path' => $pdfPath,
                'name' => SDSAutoSendService::attachmentName((string) $itemIdentifier, $lang, $usedNames, $this->aliasRows === null ? $fg : null, $this->aliasRows === null ? '' : $this->aliasSheetCode),   // R1055_ESP_SDS.pdf
            ];
            $sent[] = $lang;
        }
        if ($attachments === []) {
            throw new \RuntimeException('no published SDS PDF in ' . implode(', ', array_map('strtoupper', $missing)) . '.');
        }

        $companyRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.name'");
        $companyName = $companyRow['value'] ?? \SDS\Core\App::config('company.name', 'SDS System');

        $subjectRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'mail.sds_subject'");
        $subject = !empty($subjectRow['value']) ? $subjectRow['value'] : 'Safety Data Sheets';

        $bodyRow = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'mail.sds_body'");
        if (!empty($bodyRow['value'])) {
            $bodyText = str_replace('{company_name}', htmlspecialchars($companyName), $bodyRow['value']);
            $body = '<p>' . nl2br(htmlspecialchars_decode($bodyText)) . '</p>';
        } else {
            $body = "<p>Hello,</p>"
                . "<p>Please see attached for Safety Data Sheets from \"{$companyName}\".</p>"
                . "<p>Best regards,<br>Regulatory Team<br>\"{$companyName}\"</p>";
        }

        MailService::send(
            $customer['regulatory_email'],
            $subject,
            $body,
            $attachments
        );

        // Log the send. sds_version_id stays the English row, which is what
        // SDSAutoSendService::shouldSend() compares against. The email has
        // gone out: a failed log write must not report the send as failed
        // (the item would stay pending and be emailed again).
        try {
            $db->insert('sds_send_log', SDSAutoSendService::sendLogProduct($db, $fg) + [
                'customer_id'      => (int) $customer['id'],
                'item_identifier'  => $itemIdentifier,
                'sds_version_id'   => (int) $sdsVersion['id'],
                'language'         => implode(',', $sent),
                'shipment_date'    => $queueItem['shipment_date'],
            ]);
        } catch (\Throwable $e) {
            error_log('SDS send queue: email sent but sds_send_log not written for ' . $itemIdentifier . ': ' . $e->getMessage());
        }

        return ['sent' => $sent, 'missing' => $missing];
    }
}
