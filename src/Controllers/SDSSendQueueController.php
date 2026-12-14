<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Models\Customer;
use SDS\Models\FinishedGood;
use SDS\Services\AliasPublisher;
use SDS\Services\BulkPublishQueue;
use SDS\Services\MailService;
use SDS\Services\SDSAutoSendService;
use SDS\Services\SdsNotRequiredException;

class SDSSendQueueController
{
    /** Why findPublishedSds() returned null for an alias (audit #53 / Q9). */
    private ?string $aliasError = null;

    /** findPublishedSds() returned null because the alias resolves to a raw material marked No SDS required (migration 064). */
    private bool $aliasNotRequired = false;

    /** The alias's own rows (lang => sds_versions row) from the last findPublishedSds(); null = not an alias. */
    private ?array $aliasRows = null;

    /** Why the last findPublishedSds() could not publish an alias's other languages (English still goes out). */
    private ?string $languageError = null;

    /** Finished good ids bulk publish cannot publish (computeEligibleFinishedGoods 'blocked'), loaded once per request. */
    private ?array $bulkBlocked = null;


    /** RawMaterial::sdsNotRequiredBases() for this request (migration 064). */
    private ?array $noSdsBases = null;

    public function index(): void
    {
        $db = Database::getInstance();

        // Migration 064: pending rows for items marked No SDS required (non-
        // chemicals) are dismissed before the list is shown. This also runs
        // without mail configured, when the cron auto-send never retries.
        try {
            $dismissed = SDSAutoSendService::dismissNotRequiredPending($db);
            if ($dismissed > 0) {
                $_SESSION['_flash']['info'] = "{$dismissed} pending item(s) dismissed: they are marked No SDS required (not a chemical).";
            }
        } catch (\Throwable $e) {
            // Never break the queue page over the clean-up.
        }

        $items = $db->fetchAll(
            "SELECT q.*, c.ship_to_name AS customer_name, c.regulatory_email
             FROM sds_send_queue q
             JOIN customers c ON c.id = q.customer_id
             WHERE q.status = 'pending'
             ORDER BY q.shipment_date DESC, q.ship_to_name"
        );

        $sentCount = $db->fetch(
            "SELECT COUNT(*) AS cnt FROM sds_send_queue WHERE status = 'sent'"
        );

        view('sds-send-queue/index', [
            'pageTitle'  => 'SDS Send Queue',
            'items'      => $items,
            'sentCount'  => (int) ($sentCount['cnt'] ?? 0),
        ]);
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

        // Determine item identifier
        $itemIdentifier = (!empty($item['item_name']) && $item['item_name'] !== $item['item_code'])
            ? $item['item_name'] : $item['item_code'];

        // Resolve to FG
        $stripped = str_contains($itemIdentifier, '-')
            ? substr($itemIdentifier, 0, strpos($itemIdentifier, '-'))
            : $itemIdentifier;

        $fg = FinishedGood::findByProductCode($stripped);
        $alias = null;
        if (!$fg) {
            $alias = $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$itemIdentifier])
                ?? $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$stripped]);
            if ($alias) {
                $fg = FinishedGood::findByProductCode($alias['internal_code_base']);
            }
        }

        if (!$fg) {
            // Migration 064: a non-chemical is dismissed, not failed.
            if ($this->isNoSdsBase((string) ($alias['internal_code_base'] ?? $stripped), $db)) {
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
        $sdsVersion = $this->findPublishedSds((int) $fg['id'], $itemIdentifier, $db, $languages);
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
            $_SESSION['_flash']['success'] = $msg;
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

        $items = $db->fetchAll(
            "SELECT * FROM sds_send_queue WHERE customer_id = ? AND status = 'pending' ORDER BY shipment_date, id",
            [$customerId]
        );

        $sent = 0;
        $failed = 0;
        $held = 0;
        $covered = 0;    // OSHA modes: rows resolved by an email already sent for the same product
        $emailed = [];   // pack-stripped item => true, once its sheet has gone out in this request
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

            $fg = FinishedGood::findByProductCode($stripped);
            $alias = null;
            if (!$fg) {
                $alias = $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$itemIdentifier])
                    ?? $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$stripped]);
                if ($alias) {
                    $fg = FinishedGood::findByProductCode($alias['internal_code_base']);
                }
            }

            if (!$fg) {
                // Migration 064: a non-chemical is dismissed, not counted as failed.
                if ($this->isNoSdsBase((string) ($alias['internal_code_base'] ?? $stripped), $db)) {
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

            // Rows for one product on several shipment dates (held until bulk
            // publish could publish it) would each email the same sheet. In the
            // OSHA modes the customer needs it once: the earliest row sends it
            // and the later rows are resolved with that email, as the cron
            // retry does.
            if ($onePerItem && isset($emailed[$stripped])) {
                $db->update('sds_send_queue', [
                    'status'      => 'sent',
                    'resolved_by' => current_user_id(),
                    'resolved_at' => date('Y-m-d H:i:s'),
                ], "id = ? AND status = 'pending'", [(int) $item['id']]);
                $covered++;
                continue;
            }

            $sdsVersion = $this->findPublishedSds((int) $fg['id'], $itemIdentifier, $db, $languages);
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

            try {
                $result = $this->sendEmail($customer, $fg, $sdsVersion, $item, $db, $languages);
                $emailed[$stripped] = true;
                $db->update('sds_send_queue', [
                    'status'      => 'sent',
                    'resolved_by' => current_user_id(),
                    'resolved_at' => date('Y-m-d H:i:s'),
                ], 'id = ?', [(int) $item['id']]);
                $sent++;
                if ($result['missing'] !== []) {
                    $notSent[] = $itemIdentifier . ' (' . implode(', ', array_map('strtoupper', $result['missing'])) . ')';
                }
            } catch (\Throwable $e) {
                $failed++;
            }
        }

        $_SESSION['_flash']['success'] = "{$sent} SDS sent to {$customer['regulatory_email']}."
            . ($failed > 0 ? " {$failed} could not be sent." : '')
            . ($held > 0 ? " {$held} held: bulk publish cannot publish their product, so they were not sent (see Reason)." : '')
            . ($covered > 0 ? " {$covered} more for a product already emailed above resolved with that email (the customer's send mode needs one sheet per product)." : '')
            . ($notRequired > 0 ? " {$notRequired} dismissed: marked No SDS required (not a chemical)." : '')
            . ($notSent !== [] ? ' Not published, so not sent: ' . implode('; ', $notSent) . '.' : '');
        redirect('/sds-send-queue');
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
     * raw material is marked No SDS required? Loaded once per request.
     */
    private function isNoSdsBase(string $base, Database $db): bool
    {
        $this->noSdsBases ??= \SDS\Models\RawMaterial::sdsNotRequiredBases($db);
        return isset($this->noSdsBases[\SDS\Models\RawMaterial::baseKey($base)]);
    }

    /** Migration 064: dismiss one queue row whose item needs no SDS, flash why, back to the queue. */
    private function dismissNoSds(array $item, string $itemIdentifier, Database $db): never
    {
        SDSAutoSendService::dismissQueueItemNoSds($db, (int) $item['id'], (string) ($item['reason'] ?? ''), current_user_id());
        $_SESSION['_flash']['success'] = "Nothing to send for '{$itemIdentifier}': it is marked No SDS required (not a chemical). The queue item was dismissed.";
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
    private function findPublishedSds(int $fgId, string $itemIdentifier, Database $db, array $languages): ?array
    {
        $this->aliasError = null;
        $this->aliasNotRequired = false;
        $this->aliasRows = null;
        $this->languageError = null;
        $alias = $db->fetch("SELECT id FROM aliases WHERE customer_code = ? LIMIT 1", [$itemIdentifier]);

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
            return $this->aliasRows['en'] ?? null;
        }

        return $db->fetch(
            "SELECT * FROM sds_versions
             WHERE finished_good_id = ? AND alias_id IS NULL AND status = 'published' AND is_deleted = 0 AND language = 'en'
             ORDER BY version DESC LIMIT 1",
            [$fgId]
        );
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
     * named R1055_v3.pdf / R1055_v3_ESP.pdf (SDSAutoSendService::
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
                $row = $db->fetch(
                    "SELECT * FROM sds_versions
                     WHERE finished_good_id = ? AND alias_id IS NULL AND language = ? AND status = 'published' AND is_deleted = 0
                     ORDER BY version DESC LIMIT 1",
                    [(int) $fg['id'], $lang]
                );
            }
            $stored = $row !== null ? ltrim((string) ($row['pdf_path'] ?? ''), '/') : '';
            $pdfPath = $basePath . '/' . $stored;
            if ($stored === '' || !is_file($pdfPath)) {
                $missing[] = $lang;
                continue;
            }
            $attachments[] = [
                'path' => $pdfPath,
                'name' => SDSAutoSendService::uniqueAttachmentName(
                    SDSAutoSendService::attachmentName((string) $itemIdentifier, (int) ($row['version'] ?? 0), $lang),
                    $usedNames
                ),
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
            $db->insert('sds_send_log', [
                'customer_id'      => (int) $customer['id'],
                'finished_good_id' => (int) $fg['id'],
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
