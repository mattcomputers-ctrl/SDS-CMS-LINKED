<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\Customer;
use SDS\Models\FinishedGood;

/**
 * SDSAutoSendService — sends SDS documents to customer regulatory
 * contacts based on shipment data.
 *
 * Called after each CMS sync, AFTER the bulk SDS publish step in
 * cron/cms-sync.php — by then any SDS that could have been published
 * already has been, so this service only has to match shipments to
 * published SDSs and send the emails (or queue missing-data items
 * for regulatory review).
 *
 * The flow is:
 *   1. Identify new shipments since last run.
 *   2. For each shipment to a customer with a regulatory email:
 *      - Determine if an SDS needs to be sent (based on send mode)
 *      - If SDS is published → send email with PDF
 *      - If SDS can't be published (missing data) → queue for regulatory review
 *
 * Auto-send never publishes a base sheet. The bulk publish (cron/bulk-publish.php)
 * runs first and applies every publish gate (SDSReadinessService). The one
 * exception is an alias with no published sheet of its own (audit #53 / Q9):
 * AliasPublisher::ensurePublished() publishes it first, through the same gates. The old
 * autoPublishReady()/canAutoPublish()/publishSds() path was dead code and
 * was removed (audit #69).
 *
 * Migration 064: an item whose base resolves to a raw material marked "No
 * SDS required" (a non-chemical) is skipped, never queued for review, and
 * pending queue rows for such items are dismissed (dismissNotRequiredPending).
 * The flag is checked only where this service's own resolver found no
 * finished good, on the base that resolver produced, so a finished good with
 * a current formula is never affected. Owner, 2026-12-17 (migration 075): the
 * same for any shipped item on the "No SDS required items" list (packaging,
 * services): NoSdsItems::bases() is the raw-material flag and the list.
 */
class SDSAutoSendService
{
    private Database $db;

    /** Why getLatestPublishedSds() returned null for an alias (audit #53 / Q9). */
    private ?string $aliasPublishError = null;

    /** getLatestPublishedSds() returned null because the alias resolves to a raw material marked No SDS required (migration 064). */
    private bool $aliasNotRequired = false;

    /** Rows per language from the last getLatestPublishedSds() for an alias (null for a finished good). */
    private ?array $lastAliasRows = null;

    /** Finished good ids bulk publish cannot publish (bulkHoldReason()), loaded once per instance. */
    private ?array $bulkBlocked = null;

    /**
     * How long a shipment line may wait for its product's other languages
     * (languagesCatchingUp), counted from the English sheet being sent.
     */
    public const LANGUAGE_CATCH_UP_HOURS = 24;

    /** Queue reason for a catch-up line deferred because a bulk publish was running (owner, 2026-12-14). */
    public const WAITING_FOR_BULK_REASON = 'Waiting: a bulk publish was running; the next auto-send sends this after it has finished.';

    /** Shown when a send from the web is refused because a bulk publish is running (owner, 2026-12-14). */
    public const BULK_RUNNING_MESSAGE = 'A bulk publish is running, or emailing customers after its last job. Send again in a few minutes, once it has finished, so the customer gets the sheets it is publishing.';

    /** Named lock held by one auto-send at a time (two hourly syncs must not email the same shipments). */
    public const SEND_LOCK = 'sds_auto_send';

    /** NoSdsItems::bases() (raw-material flag + list), loaded once per run (migrations 064, 075). */
    private ?array $noSdsBases = null;

    /** @var array<string,bool> item code + resolved base => base marked No SDS required (per run). */
    private array $noSdsItemCache = [];

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    /**
     * Main entry point — called after CMS sync + bulk publish.
     *
     * No longer auto-publishes SDSs itself; cron/bulk-publish.php
     * handles that using the Bulk SDS Publish page's eligibility
     * rules, running before this service is invoked.
     *
     * @param  string|null $sessionStart Retained for call-site
     *                                   compatibility; no longer used.
     *                                   Shipment selection is driven by
     *                                   the sds_processed_at marker —
     *                                   time-window comparisons silently
     *                                   missed rows whenever the PHP and
     *                                   MySQL clocks disagreed.
     */
    public function processNewShipments(?string $sessionStart = null): array
    {
        $results = [
            'emails_sent' => 0,
            'queued'      => 0,
            'skipped'     => 0,
            'errors'      => [],
            'retried'     => 0,
            'held'        => 0,
            'deferred'    => null,
            'notified'    => 0,
        ];

        // Owner, 2026-12-14: nothing is sent while another process's bulk
        // publish runner is active. Shipments stay unprocessed and queue rows
        // pending; that runner's post-job auto-send, or the next sync, sends
        // them. The runner's own post-job call is not deferred (isRunning()
        // ignores the lock holder's own connection).
        if (BulkPublishQueue::isRunning()) {
            $results['deferred'] = 'another bulk publish runner is active; it emails after its last job, or the next sync does';
            return $results;
        }
        // One auto-send at a time: two syncs finishing together would both
        // pick the same unprocessed shipments and pending rows before either
        // logs a send, and email them twice.
        $lock = $this->db->fetch("SELECT GET_LOCK(?, 0) AS g", [self::SEND_LOCK]);
        if ($lock === null || (int) ($lock['g'] ?? 0) !== 1) {
            $results['deferred'] = 'another auto-send is running; it or the next sync sends these';
            return $results;
        }

        try {
            $this->resetNoSdsCache();
            // The pack extension list as saved now: a cron process that ran a
            // bulk publish first may hold one read before a Settings save.
            PackExtensions::resetCache();

            // Phase A: Process shipments not yet examined by auto-send
            $this->processUnsentShipments($results);
            $this->setLastRunTimestamp();

            // Phase B: Retry pending queue items whose SDS may now be available
            $this->retryPendingQueue($results);

            // Phase C (owner, 2026-12-14): email the shipments whose SDS could
            // not be sent, with the specific reason, to users with "SDS Not
            // Sent Notification" ticked; each once, again if its reason
            // changes. Before migration 069: the old count email.
            $explainer = new NotSentExplainer($this->db);
            if (NotificationService::hasColumns($this->db)) {
                try {
                    $results['notified'] = NotificationService::notifyNotSent($this->db, $explainer, $results['errors']);
                } catch (\Throwable $e) {
                    $results['errors'][] = 'SDS Not Sent notification: ' . $e->getMessage();
                }
            } elseif ($results['queued'] > 0) {
                $this->notifyRegulatoryStaff($results['queued']);
            }

            // Owner, 2026-12-14 (migration 071): refresh the SDSs Not Sent
            // page's ready / not ready status, with the same explainer (the
            // bulk publish planner runs once). Only when something is pending.
            if (SendQueueCheck::available($this->db)
                && $this->db->fetch("SELECT id FROM sds_send_queue WHERE status = 'pending' LIMIT 1") !== null) {
                try {
                    $results['checked'] = SendQueueCheck::checkAll($this->db, null, $explainer)['checked'];
                } catch (\Throwable $e) {
                    $results['errors'][] = 'SDSs Not Sent check: ' . $e->getMessage();
                }
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK(?)", [self::SEND_LOCK]);
        }

        return $results;
    }

    /* ------------------------------------------------------------------
     *  Phase B: Process Shipments
     * ----------------------------------------------------------------*/

    private function processUnsentShipments(array &$results): void
    {
        // Rows are selected by the sds_processed_at marker, never by a
        // time window: imported_at is stamped by MySQL while cron session
        // timestamps come from PHP, and any clock/timezone disagreement
        // between the two made the old window match nothing — shipments
        // were then permanently skipped without ever being queued.
        $shipments = $this->db->fetchAll(
            "SELECT sd.* FROM shipment_detail sd
             WHERE sd.sds_processed_at IS NULL
             ORDER BY sd.date_shipped"
        );

        if (empty($shipments)) {
            return;
        }

        // Load all active customers with emails, keyed by ship_to
        $customerMap = [];
        foreach (Customer::getActiveWithEmail() as $cust) {
            $customerMap[$cust['ship_to']] = $cust;
        }

        // Pre-load FG map for performance

        // Group shipment lines into orders: key = "customer_id::order_number::date"
        // Each order collects its items that need SDS sent
        $orders = [];
        $orderQueued = []; // track orders with queued items
        $heldIds = [];     // lines waiting for their product's other languages (stay unprocessed)
        $planned = [];     // OSHA modes: customer::sendOnceKey => the order that sends it (coveredByEarlierOrder())

        foreach ($shipments as $row) {
            $shipTo = $row['ship_to'] ?? '';
            $customer = $customerMap[$shipTo] ?? null;

            if ($customer === null) {
                $results['skipped']++;
                continue;
            }

            if (empty($customer['sds_send_active_since']) || ($row['date_shipped'] ?? '') < $customer['sds_send_active_since']) {
                $results['skipped']++;
                continue;
            }

            $itemName = (!empty($row['item_name']) && $row['item_name'] !== $row['item_code'])
                ? $row['item_name']
                : $row['item_code'];

            // What is sent: a finished good, or a resale item (owner,
            // 2026-12-14; resolved as AliasResolver and bulk publish do).
            $fg = $this->sendTarget($itemName);
            if ($fg === null || (!empty($fg['resale_rm_id']) && $this->isNoSdsItem($itemName, (string) $fg['product_code']))) {
                $fgProductCode = $fg !== null ? (string) $fg['product_code'] : $this->resolveToProductCode($itemName);
                // Migration 064: a non-chemical (No SDS required) is skipped, not queued.
                if ($this->isNoSdsItem($itemName, $fgProductCode)) {
                    $results['skipped']++;
                    continue;
                }
                $this->queueForReview($customer, $row, $fgProductCode === null
                    ? "Product not found in system — '{$itemName}' could not be resolved to a finished good"
                    : "Finished good '{$fgProductCode}' not found in database");
                $results['queued']++;
                continue;
            }

            // Owner, 2026-12-14: a product bulk publish cannot publish is
            // held (queued with the reason) when a send would be due.
            $hold = $this->bulkHoldReason($fg);
            if ($hold !== null) {
                if ($this->heldSendDue($customer, $fg, $itemName, $row['date_shipped'] ?? null)) {
                    $this->queueForReview($customer, $row, $hold);
                    $results['queued']++;
                } else {
                    $results['skipped']++;
                }
                continue;
            }

            // Look up the latest published SDS first — we need its ID
            // for the shouldSend version comparison.
            $sdsVersion = $this->getLatestPublishedSds($fg, $itemName);

            if ($sdsVersion === null) {
                if ($this->aliasNotRequired) {
                    $results['skipped']++;
                    continue;
                }
                $this->queueForReview($customer, $row, $this->sdsUnavailableReason());
                $results['queued']++;
                continue;
            }

            // Bulk publish runs English first (2026-10-19). A run stopped
            // part-way leaves products whose newest English sheet is a version
            // the customer's other languages do not have yet, and the send
            // decision below is keyed on the English sheet: the customer would
            // get the old sheet in their language and never the completed one.
            // Such a line waits (sds_processed_at stays NULL) until the next
            // run completes those languages, at most LANGUAGE_CATCH_UP_HOURS.
            if ($this->languagesCatchingUp($customer, $fg, $sdsVersion)) {
                $heldIds[(int) $row['id']] = true;
                $results['held']++;
                continue;
            }

            // Check if we need to send based on mode
            if (!$this->shouldSend($customer, (int) $fg['id'], $itemName, $row['date_shipped'] ?? null, (int) $sdsVersion['id'])) {
                $results['skipped']++;
                continue;
            }

            // Group by order: customer + order_number + shipment date
            $orderKey = $customer['id'] . '::' . ($row['order_number'] ?? '') . '::' . ($row['date_shipped'] ?? '');

            // Pack sizes of one product (Y1011-50, Y1011-84) send its sheet
            // once; lines of different products are all sent (sendOnceKey()).
            // In the OSHA modes also once across the orders of this run: the
            // earliest order sends it (coveredByEarlierOrder()).
            $sendKey = self::sendOnceKey($itemName, $sdsVersion);
            if (self::coveredByEarlierOrder($planned, $customer, $sendKey, $orderKey) !== null) {
                $results['skipped']++;
                continue;
            }

            if (!isset($orders[$orderKey])) {
                $orders[$orderKey] = [
                    'customer'      => $customer,
                    'order_number'  => $row['order_number'] ?? '',
                    'date_shipped'  => $row['date_shipped'] ?? '',
                    'items'         => [],
                ];
            }

            if (!isset($orders[$orderKey]['send_keys'][$sendKey])) {
                $orders[$orderKey]['send_keys'][$sendKey] = true;
                $orders[$orderKey]['items'][] = [
                    'item_identifier' => $itemName,
                    'fg'              => $fg,
                    'sds_version'     => $sdsVersion,
                    'row'             => $row,
                ];
            }
        }

        // Send one email per order with all PDFs attached
        foreach ($orders as $order) {
            $this->sendOrderAndQueueFailures($order['customer'], $order, $results, "Send to {$order['customer']['ship_to']}");
        }

        // Mark every scanned row as examined — including skipped ones
        // (no customer, gated by active-since date, or already sent).
        // Stamped only after the send loop so a crash mid-run leaves
        // rows NULL for the next sweep; sds_send_log dedup in
        // shouldSend() keeps re-scanned rows from emailing twice.
        // Failed sends are queued above, so the retry phase owns them.
        $now = date('Y-m-d H:i:s');
        $examined = array_values(array_filter(array_column($shipments, 'id'), static fn ($id): bool => !isset($heldIds[(int) $id])));
        foreach (array_chunk($examined, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $this->db->update(
                'shipment_detail',
                ['sds_processed_at' => $now],
                "id IN ({$placeholders})",
                array_map('intval', $chunk)
            );
        }
    }

    /**
     * Determine if an SDS should be sent based on the customer's send mode.
     *
     * A send is found by the shipped code OR by the sheet (owner, 2026-12-17:
     * "If a product was sent to a customer in multiple different packs, they
     * should only get one SDS"): the sheet a line resolves to
     * ($currentSdsVersionId, the English row of the product or alias group)
     * is shared by the pack sizes of one product, so R1055-84 counts as sent
     * once R1055-50 brought the same sheet, also when R1055-84 never shipped
     * before or was not logged (one email logs one line per sheet). Different
     * products and different alias codes resolve to different sheets and stay
     * separate (UV49-8500 / UV49-9800, B1876-50 of E5847 / B1876-80 of E4216).
     * sendLogLookup() builds the query.
     *
     * @param int $currentSdsVersionId  The sds_versions.id that would be sent
     *                                  (from getLatestPublishedSds). Compared
     *                                  against the last-sent version to detect
     *                                  updates — avoids a MAX(id) query that
     *                                  miscompares across unrelated aliases.
     */
    private function shouldSend(array $customer, int $fgId, string $itemIdentifier, ?string $shipmentDate = null, ?int $currentSdsVersionId = null): bool
    {
        $mode = $customer['sds_send_mode'];

        if ($mode === 'every_order') {
            // Send once per shipment — check if we already sent this item,
            // or the same sheet for another pack size, on this shipment date.
            if ($shipmentDate !== null) {
                [$sql, $params] = self::sendLogLookup((int) $customer['id'], $itemIdentifier, $currentSdsVersionId, $shipmentDate);
                if ($this->db->fetch($sql, $params)) {
                    return false;
                }
            }
            return true;
        }

        // Find the last send for this customer of this item, or of the sheet
        // it resolves to (another pack size of the same product).
        [$sql, $params] = self::sendLogLookup((int) $customer['id'], $itemIdentifier, $currentSdsVersionId);
        $lastSend = $this->db->fetch($sql, $params);

        if ($lastSend === null) {
            return true; // Never sent — first shipment
        }

        // Check if SDS has been updated since last send by comparing
        // the version that would be sent now against what was last sent.
        if ($currentSdsVersionId !== null) {
            if ($currentSdsVersionId !== (int) $lastSend['sds_version_id']) {
                return true;
            }
        }

        // OSHA + 6mo: also send if last send was > 6 months ago
        if ($mode === 'osha_6mo') {
            $sixMonthsAgo = PublishClock::nowUtc(strtotime('-6 months'));   // sent_at is UTC (audit #59)
            if ($lastSend['sent_at'] < $sixMonthsAgo) {
                return true;
            }
        }

        return false;
    }

    /**
     * The sds_send_log query of shouldSend(): the customer's newest send of
     * $itemIdentifier or of the sheet $sheetId (any code it was logged
     * under: another pack size of the same product or alias code), on
     * $shipmentDate when given (every_order mode). Without a sheet id, by the
     * code alone. Newest first by sent_at, then id (same second).
     *
     * @return array{0:string, 1:list<int|string>} SQL and parameters
     */
    public static function sendLogLookup(int $customerId, string $itemIdentifier, ?int $sheetId, ?string $shipmentDate = null): array
    {
        // Alias `slog` (not `ssl`) — MariaDB parses `ssl` as a keyword
        $match  = 'slog.item_identifier = ?';
        $params = [$customerId, $itemIdentifier];
        if ($sheetId !== null && $sheetId > 0) {
            $match   .= ' OR slog.sds_version_id = ?';
            $params[] = $sheetId;
        }
        $date = '';
        if ($shipmentDate !== null) {
            $date     = ' AND slog.shipment_date = ?';
            $params[] = $shipmentDate;
        }
        return [
            "SELECT slog.sent_at, slog.sds_version_id
             FROM sds_send_log slog
             WHERE slog.customer_id = ? AND ({$match}){$date}
             ORDER BY slog.sent_at DESC, slog.id DESC LIMIT 1",
            $params,
        ];
    }

    /**
     * Customers in the OSHA modes get a product's sheet once (owner,
     * 2026-12-17): every send decision of a run is made before its first
     * email goes out, so lines of one product in several orders of the run
     * (processUnsentShipments(), catchUpCustomer(), retryPendingQueue()) would
     * each pass shouldSend(). The first order that has the line's
     * sendOnceKey() for this customer sends the sheet; for a later order this
     * returns that first order's key (the line is covered by it). Null when
     * the line is the first, or in every_order mode (one per order). Records
     * the line in $planned.
     *
     * @param array<string,string> $planned customer::sendOnceKey => order key (updated)
     */
    public static function coveredByEarlierOrder(array &$planned, array $customer, string $sendKey, string $orderKey): ?string
    {
        if (($customer['sds_send_mode'] ?? '') === 'every_order') {
            return null;
        }
        $k = (string) ($customer['id'] ?? '') . '::' . $sendKey;
        if (isset($planned[$k]) && $planned[$k] !== $orderKey) {
            return $planned[$k];
        }
        $planned[$k] = $orderKey;
        return null;
    }

    /**
     * Get the latest published SDS version for a specific item identifier.
     * If the item is an alias, returns the alias's own published SDS (published first when missing) and never the base sheet.
     */
    private function getLatestPublishedSds(array $fg, string $itemIdentifier): ?array
    {
        // Check if this identifier is an alias
        $alias = $this->db->fetch(
            "SELECT id, customer_code, internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1",
            [$itemIdentifier]
        );

        $this->aliasPublishError = null;
        $this->aliasNotRequired  = false;
        $this->lastAliasRows     = null;
        if ($alias) {
            // Audit #53 / Q9: an alias is always sent as its OWN published
            // sheet (alias base code + description); published first when it
            // has none. Never the base sheet, never another alias's sheet.
            try {
                $rows = AliasPublisher::ensurePublished((int) $alias['id'], null, 'Auto-published for shipment SDS send', $this->db);
                $this->lastAliasRows = $rows;
                $default = strtolower((string) App::config('sds.default_language', 'en'));
                return $rows[$default] ?? (reset($rows) ?: null);
            } catch (SdsNotRequiredException $e) {
                // Migration 064: the alias resolves to a non-chemical; callers skip it.
                $this->aliasNotRequired  = true;
                $this->aliasPublishError = $e->getMessage();
                return null;
            } catch (\Throwable $e) {
                $this->aliasPublishError = $e->getMessage();
                return null;
            }
        }

        // Not an alias: the FG's (or the resale item's) published SDS
        return self::publishedBaseSheet($this->db, $fg, 'en');
    }

    /**
     * True when a shipment line should wait for its product's other languages:
     * the sheet about to be sent ($sdsVersion, the English / default-language
     * row from getLatestPublishedSds) is newer than the newest sheet in one of
     * the customer's languages, and was published within
     * LANGUAGE_CATCH_UP_HOURS. Uses the alias rows of the last
     * getLatestPublishedSds() call for an alias, else the FG's base rows.
     */
    private function languagesCatchingUp(array $customer, array $fg, array $sdsVersion): bool
    {
        $byLang = [];
        if ($this->lastAliasRows !== null) {
            foreach ($this->lastAliasRows as $lang => $r) {
                $byLang[(string) $lang] = (int) ($r['version'] ?? 0);
            }
        } else {
            [$where, $id] = self::baseSheetWhere($fg);
            foreach ($this->db->fetchAll(
                "SELECT language, MAX(version) AS v FROM sds_versions
                 WHERE {$where} AND alias_id IS NULL AND status = 'published' AND is_deleted = 0
                 GROUP BY language",
                [$id]
            ) as $r) {
                $byLang[(string) $r['language']] = (int) $r['v'];
            }
        }

        return self::languagesBehind(
            $byLang,
            (int) ($sdsVersion['version'] ?? 0),
            (string) ($sdsVersion['published_at'] ?? ''),
            Customer::getLanguages($customer),
            PublishClock::nowUtc(time() - self::LANGUAGE_CATCH_UP_HOURS * 3600)
        );
    }

    /**
     * DB-free core of languagesCatchingUp(): one of $customerLanguages is
     * below $sentVersion (or has no sheet) while the sent sheet was published
     * at or after $holdSince (UTC, like sds_versions.published_at).
     *
     * @param array<string,int> $versionByLanguage newest live version per language
     */
    public static function languagesBehind(array $versionByLanguage, int $sentVersion, string $sentPublishedAt, array $customerLanguages, string $holdSince): bool
    {
        if ($sentVersion <= 0 || $sentPublishedAt === '' || $sentPublishedAt < $holdSince) {
            return false;
        }
        foreach ($customerLanguages as $lang) {
            if ((int) ($versionByLanguage[$lang] ?? 0) < $sentVersion) {
                return true;
            }
        }
        return false;
    }

    /**
     * Send an SDS email to a customer's regulatory contact.
     */
    /**
     * Send one email per order with all SDS PDFs for that order attached.
     *
     * @param array $customer  Customer record
     * @param array $items     Array of ['item_identifier', 'fg', 'sds_version']
     * @param string|null $shipmentDate
     */
    /**
     * Email one order's SDS PDFs. Returns the items that got no PDF (item
     * identifier => reason), which are not logged as sent: an alias sheet
     * that could not be published, or no published PDF file on the server.
     * When no item has a PDF, nothing is emailed. Throws when the email
     * itself fails.
     *
     * @return array<string,string>
     */
    private function sendOrderEmail(array $customer, array $items, ?string $shipmentDate): array
    {
        if (!MailService::isConfigured()) {
            throw new \RuntimeException('Mail not configured');
        }

        $basePath = App::basePath();
        $languages = \SDS\Models\Customer::getLanguages($customer);

        $attachments = [];
        $tempFiles = [];
        $seenPdfPaths = [];
        $usedAttachNames = [];

        $unsent = [];

        // For each item in the order, collect PDFs in all requested languages
        foreach ($items as $orderItem) {
            $itemIdentifier = $orderItem['item_identifier'];
            $fg = $orderItem['fg'];
            $itemAttached = false;
            $aliasError = null;
            $noRowLangs = [];
            $noFileLangs = [];

            $alias = $this->db->fetch(
                "SELECT * FROM aliases WHERE customer_code = ? LIMIT 1",
                [$itemIdentifier]
            );

            // Audit #53 / Q9: alias rows per language from the alias's own
            // sheet (published first when missing); null = not an alias.
            $aliasRows = null;
            $aliasSheetCode = $alias ? AliasPublisher::printedCode($alias, $this->db) : '';
            if ($alias) {
                try {
                    $aliasRows = AliasPublisher::ensurePublished((int) $alias['id'], null, 'Auto-published for shipment SDS send', $this->db, $languages);
                } catch (\Throwable $e) {
                    $aliasRows = []; // not publishable: attach nothing for this alias (never the base sheet)
                    $aliasError = $e->getMessage();
                }
            }

            foreach ($languages as $lang) {
                if ($aliasRows !== null) {
                    $langVersion = $aliasRows[strtolower((string) $lang)] ?? null;
                } else {
                    $langVersion = self::publishedBaseSheet($this->db, $fg, (string) $lang);
                }

                if (!$langVersion) {
                    $noRowLangs[] = strtoupper((string) $lang);
                    continue;
                }

                $pdfPath = $basePath . '/' . ltrim($langVersion['pdf_path'] ?? '', '/');

                if (!file_exists($pdfPath)) {
                    $noFileLangs[] = strtoupper((string) $lang);
                    continue;
                }

                // The same sheet on several shipment lines (or for several
                // pack sizes of one product) is attached once.
                $itemAttached = true;
                if (isset($seenPdfPaths[$pdfPath])) {
                    continue;
                }
                $seenPdfPaths[$pdfPath] = true;

                // R1055_SDS.pdf / R1055_ESP_SDS.pdf (owner, 2026-12-15); a
                // different sheet that would get the same name: R1055_2_SDS.pdf.
                $attachName = self::attachmentName((string) $itemIdentifier, (string) $lang, $usedAttachNames, $aliasRows === null ? $fg : null, $aliasRows === null ? '' : $aliasSheetCode);

                $attachments[] = ['path' => $pdfPath, 'name' => $attachName];
            }

            // Owner, 2026-12-14: an item with no PDF is reported, never
            // logged as sent (it used to vanish without a trace).
            if (!$itemAttached) {
                $code = PackExtensions::strip((string) $itemIdentifier);
                $unsent[(string) $itemIdentifier] = $aliasError !== null
                    ? 'Alias SDS could not be published — ' . $aliasError
                    : ($noFileLangs !== []
                        ? 'SDS PDF missing — no published PDF file was found on the server for ' . $code . ' (' . implode(', ', $noFileLangs) . '). Republish it from its SDS page.'
                        : 'SDS not published — ' . $code . ' has no published SDS in the customer\'s language(s) (' . implode(', ', $noRowLangs) . ').');
            }
        }

        if (empty($attachments)) {
            foreach ($tempFiles as $f) { @unlink($f); }
            return $unsent; // Nothing to send for this order
        }

        // Build email
        $companyName = $this->getCompanyName();

        $subject = $this->getEmailSubject();
        $body = $this->getEmailBody($companyName);

        MailService::send(
            $customer['regulatory_email'],
            $subject,
            $body,
            $attachments
        );

        // Clean up temp PDFs
        foreach ($tempFiles as $f) { @unlink($f); }

        // Log the send — one entry per item. The email has gone out: a
        // failed log write must not reach the caller, which would queue the
        // order as a failed send and email it again.
        foreach ($items as $orderItem) {
            if (isset($unsent[(string) $orderItem['item_identifier']])) {
                continue;
            }
            try {
                $this->db->insert('sds_send_log', self::sendLogProduct($this->db, $orderItem['fg']) + [
                    'customer_id'      => (int) $customer['id'],
                    'item_identifier'  => $orderItem['item_identifier'],
                    'sds_version_id'   => (int) $orderItem['sds_version']['id'],
                    'language'         => implode(',', $languages),
                    'shipment_date'    => $shipmentDate,
                ]);
            } catch (\Throwable $e) {
                error_log('SDS auto-send: email sent but sds_send_log not written for ' . $orderItem['item_identifier'] . ': ' . $e->getMessage());
            }
        }
        return $unsent;
    }

    /**
     * Phase A and catch-up: send one order; queue each item that was not
     * sent (the email failed, or the item had no PDF) with its shipment
     * line, so the retry and the SDS Not Sent email pick it up.
     *
     * @param array{items:list<array>, date_shipped:string} $order
     */
    private function sendOrderAndQueueFailures(array $customer, array $order, array &$results, string $label): void
    {
        $queue = function (array $orderItem, string $reason) use ($customer, $order, &$results): void {
            $row = $orderItem['row'] ?? [
                'ship_to'               => $customer['ship_to'] ?? '',
                'ship_to_name'          => $customer['ship_to_name'] ?? '',
                'date_shipped'          => $order['date_shipped'],
                'item_code'             => $orderItem['fg']['product_code'] ?? $orderItem['item_identifier'],
                'item_name'             => $orderItem['item_identifier'],
                'item_name_description' => $orderItem['fg']['description'] ?? '',
                'item_description'      => $orderItem['fg']['description'] ?? '',
            ];
            $this->queueForReview($customer, $row, $reason);
            $results['queued']++;
        };

        try {
            $unsent = $this->sendOrderEmail($customer, $order['items'], $order['date_shipped']);
        } catch (\Throwable $e) {
            $results['errors'][] = $label . ': ' . $e->getMessage();
            // Queue failed items so the retry phase picks them up next run
            foreach ($order['items'] as $orderItem) {
                $queue($orderItem, 'Email send failed — ' . $e->getMessage());
            }
            return;
        }
        if (count($unsent) < count($order['items'])) {
            $results['emails_sent']++;
        }
        foreach ($order['items'] as $orderItem) {
            $why = $unsent[(string) $orderItem['item_identifier']] ?? null;
            if ($why !== null) {
                $queue($orderItem, $why);
            }
        }
    }

    /**
     * The key shipment lines are sent once by: in one email, and in the OSHA
     * modes once per customer across the orders of one run (new shipments,
     * the customer catch-up, the queue retry: coveredByEarlierOrder(); Send
     * all on SDSs Not Sent; per shipment date for every_order there). Across
     * runs shouldSend() finds an earlier send of the same sheet under any
     * code. It is the shipped code without its pack size
     * (PackExtensions::strip(), the pack extension list; owner, 2026-12-17)
     * together with the sheet the line resolves to ($sdsVersion: the row
     * getLatestPublishedSds() returns, the product's or alias group's
     * English sheet). Pack sizes of one product (Y1011-50 and Y1011-84, or
     * UV49-8500-2G and UV49-8500-3G) share both and send the sheet once.
     * Different aliases are different products: UV49-8500-2G and
     * UV49-9800-2G are two keys and two sheets (UV49-8500_SDS.pdf,
     * UV49-9800_SDS.pdf). Two products whose codes are the same without the
     * pack size (aliases B1876-50 of E5847 and B1876-80 of E4216) resolve to
     * two sheets, so each is sent, the second named B1876_2_SDS.pdf
     * (attachmentName()).
     */
    public static function sendOnceKey(string $itemIdentifier, ?array $sdsVersion): string
    {
        return PackExtensions::strip($itemIdentifier) . '#' . (int) ($sdsVersion['id'] ?? 0);
    }

    /**
     * Name of an SDS PDF attached to a customer email (owner, 2026-12-15;
     * replaces R1055_v3_ESP.pdf of 2026-12-14): the code from fileCode()
     * (R1055-84 -> R1055), the language tag before "SDS", no version:
     * R1055_SDS.pdf (English), R1055_ESP_SDS.pdf. A different sheet that
     * would get the same name in the same email gets R1055_2_SDS.pdf, then
     * _3 (sds_unique_file_name()); callers attach the same PDF only once (by
     * path), never dedupe by name. Customers get every new version under the
     * same name: the version is printed in the PDF and kept in
     * sds_send_log.sds_version_id. Used by shipment emails and the SDS send
     * queue.
     *
     * @param array<string,true> $used      names already in the email (updated)
     * @param array|null         $target    the send target whose own sheet is
     *                                      attached; null for an alias's sheet
     * @param string             $sheetCode an alias's sheet: the code it prints
     *                                      (AliasPublisher::printedCode(): the
     *                                      alias code without its pack size,
     *                                      UV49-9800 for UV49-9800-2G), used as
     *                                      is, as on the SDS page.
     */
    public static function attachmentName(string $itemCode, string $lang, array &$used, ?array $target = null, string $sheetCode = ''): string
    {
        $code = trim($sheetCode) !== '' ? trim($sheetCode) : self::fileCode($itemCode, $target);
        return sds_unique_file_name($used, $code, $lang);
    }

    /**
     * The code an email attachment or Shipped SDS ZIP entry is named with
     * (owner, 2026-12-15: "The code without the pack extension should be what
     * is listed in the file name and in the sheet itself"):
     *   - an alias's sheet ($target null): the shipped alias code without its
     *     pack size (sds_pack_code(), the pack extension list: UV00-9500-2G ->
     *     UV00-9500). Callers that know the alias pass
     *     AliasPublisher::printedCode() to attachmentName(), the same code;
     *   - a finished good's or resale item's own sheet ($target from
     *     resolveSendTarget() / sendTargetForCode()): the code that sheet
     *     prints, so the name matches the sheet and its download name. That
     *     is the finished good's code, or the resale raw material's code,
     *     without its pack size. The pack rule is applied once, to that code,
     *     never to the shipped code: a pack recipe shipped as E6391-50-50
     *     whose sheet prints E6391 is E6391_SDS.pdf, not E6391-50_SDS.pdf.
     * Falls back to the shipped code without its pack size when the target
     * carries no code.
     */
    public static function fileCode(string $itemCode, ?array $target = null): string
    {
        if ($target !== null) {
            $own = !empty($target['resale_rm_id'])
                ? trim((string) ($target['resale_code'] ?? ''))
                : trim((string) ($target['product_code'] ?? ''));
            if ($own !== '') {
                return sds_pack_code($own);
            }
        }
        return sds_pack_code($itemCode);
    }

    /**
     * Get the company name from admin settings.
     */
    private function getCompanyName(): string
    {
        $row = $this->db->fetch("SELECT `value` FROM settings WHERE `key` = 'company.name'");
        return $row['value'] ?? App::config('company.name', 'SDS System');
    }

    private function getEmailSubject(): string
    {
        $row = $this->db->fetch("SELECT `value` FROM settings WHERE `key` = 'mail.sds_subject'");
        return !empty($row['value']) ? $row['value'] : 'Safety Data Sheets';
    }

    private function getEmailBody(string $companyName): string
    {
        $row = $this->db->fetch("SELECT `value` FROM settings WHERE `key` = 'mail.sds_body'");

        if (!empty($row['value'])) {
            $text = str_replace('{company_name}', htmlspecialchars($companyName), $row['value']);
            // Convert line breaks to HTML
            return '<p>' . nl2br(htmlspecialchars_decode($text)) . '</p>';
        }

        // Default
        return "<p>Hello,</p>"
            . "<p>Please see attached for Safety Data Sheets from \"{$companyName}\".</p>"
            . "<p>Best regards,<br>Regulatory Team<br>\"{$companyName}\"</p>";
    }

    /* ------------------------------------------------------------------
     *  Retry Pending Queue
     * ----------------------------------------------------------------*/

    /**
     * Retry pending queue items whose SDS may now be available.
     *
     * Items land in sds_send_queue when auto-send can't resolve them
     * (product not found, SDS not published, etc.). Each cron run
     * retries all pending items — if the blocker has been fixed, the
     * SDS is sent and the queue entry marked 'sent'.
     */
    private function retryPendingQueue(array &$results): void
    {
        // Migration 064: pending rows for items marked No SDS required are
        // dismissed, not retried forever. Never breaks the retry.
        try {
            self::dismissNotRequiredPending($this->db);
        } catch (\Throwable $e) {
            $results['errors'][] = 'Queue clean-up (No SDS required): ' . $e->getMessage();
        }

        $pending = $this->db->fetchAll(
            "SELECT q.*, c.regulatory_email, c.sds_send_mode, c.sds_languages, c.sds_send_active_since
             FROM sds_send_queue q
             JOIN customers c ON c.id = q.customer_id
             WHERE q.status = 'pending' AND c.is_active = 1 AND c.regulatory_email IS NOT NULL AND c.regulatory_email != ''
               AND c.sds_send_active_since IS NOT NULL AND q.shipment_date >= c.sds_send_active_since
             ORDER BY q.shipment_date, q.id"
        );

        if (empty($pending)) {
            return;
        }

        $orders = [];
        $planned = []; // customer::pack-stripped item => order key (OSHA modes)

        foreach ($pending as $item) {
            $itemIdentifier = (!empty($item['item_name']) && $item['item_name'] !== $item['item_code'])
                ? $item['item_name'] : $item['item_code'];

            $fg = $this->sendTarget($itemIdentifier);
            if ($fg === null) {
                continue;
            }

            // Owner, 2026-12-14: stays pending (flagged) until bulk publish can publish the product.
            $hold = $this->bulkHoldReason($fg);
            if ($hold !== null) {
                self::holdQueueRow($this->db, $item, $hold);
                continue;
            }

            $sdsVersion = $this->getLatestPublishedSds($fg, $itemIdentifier);
            if ($sdsVersion === null) {
                // Still no sheet: the row shows today's reason (a held or
                // deferred row bulk publish can now publish, an item that
                // resolves since it was queued, an alias failing another
                // gate), so the SDS Not Sent email reports the change.
                $now = self::clampReason($this->sdsUnavailableReason());
                if (!$this->aliasNotRequired && $now !== (string) ($item['reason'] ?? '')) {
                    $this->db->update('sds_send_queue', ['reason' => $now], "id = ? AND status = 'pending'", [(int) $item['id']]);
                }
                continue;
            }

            $customer = [
                'id'             => $item['customer_id'],
                'ship_to'        => $item['ship_to'],
                'ship_to_name'   => $item['ship_to_name'],
                'regulatory_email' => $item['regulatory_email'],
                'sds_send_mode'  => $item['sds_send_mode'],
                'sds_languages'  => $item['sds_languages'] ?? 'en',
            ];

            if (!$this->shouldSend($customer, (int) $fg['id'], $itemIdentifier, $item['shipment_date'], (int) $sdsVersion['id'])) {
                $this->db->update('sds_send_queue', [
                    'status'      => 'sent',
                    'resolved_at' => date('Y-m-d H:i:s'),
                ], 'id = ?', [(int) $item['id']]);
                $results['retried']++;
                continue;
            }

            $orderKey = $item['customer_id'] . '::retry::' . $item['shipment_date'];
            // One email per customer and shipment date, so rows of several
            // orders meet here: rows of one product (pack sizes) send its
            // sheet once, rows of different products (another alias code, or
            // the same code without its pack size on another product) all go
            // out (sendOnceKey(); CMS has such a pair on one day).
            $sendKey = self::sendOnceKey($itemIdentifier, $sdsVersion);

            // Every decision above is made before any email of this run goes
            // out, so rows for one item on several shipment dates (held until
            // bulk publish could publish it) would each pass shouldSend(). In
            // the OSHA modes the customer needs the sheet once: the earliest
            // row sends it and the later rows are resolved with that email.
            $firstOrder = self::coveredByEarlierOrder($planned, $customer, $sendKey, $orderKey);
            if ($firstOrder !== null) {
                $orders[$firstOrder]['queue_ids'][] = (int) $item['id'];
                $orders[$firstOrder]['ids_by_item'][$sendKey][] = (int) $item['id'];
                continue;
            }

            if (!isset($orders[$orderKey])) {
                $orders[$orderKey] = [
                    'customer'      => $customer,
                    'date_shipped'  => $item['shipment_date'],
                    'items'         => [],
                    'queue_ids'     => [],
                ];
            }

            if (!isset($orders[$orderKey]['send_keys'][$sendKey])) {
                $orders[$orderKey]['send_keys'][$sendKey] = true;
                $orders[$orderKey]['items'][] = [
                    'item_identifier' => $itemIdentifier,
                    'fg'              => $fg,
                    'sds_version'     => $sdsVersion,
                    'send_key'        => $sendKey,
                ];
            }
            $orders[$orderKey]['queue_ids'][] = (int) $item['id'];
            $orders[$orderKey]['ids_by_item'][$sendKey][] = (int) $item['id'];
        }

        foreach ($orders as $order) {
            if (empty($order['items'])) {
                continue;
            }
            try {
                $unsent = $this->sendOrderEmail($order['customer'], $order['items'], $order['date_shipped']);
            } catch (\Throwable $e) {
                $results['errors'][] = 'Queue retry: ' . $e->getMessage();
                // The rows stay pending; their reason says the email failed,
                // so the SDS Not Sent email reports it. A row that already
                // says so keeps its first message: server replies carry
                // per-attempt IDs and would re-report it every hour.
                $reason = self::clampReason('Email send failed — ' . $e->getMessage());
                foreach ($order['queue_ids'] as $qId) {
                    $this->db->update('sds_send_queue', ['reason' => $reason],
                        "id = ? AND status = 'pending' AND (reason IS NULL OR reason NOT LIKE 'Email send failed%')", [$qId]);
                }
                continue;
            }
            if (count($unsent) < count($order['items'])) {
                $results['emails_sent']++;
            }
            // sendOrderEmail() reports an item it could not attach by its
            // identifier; its rows (and the rows it covers) stay pending.
            $unsentByKey = [];
            foreach ($order['items'] as $orderItem) {
                $why = $unsent[(string) $orderItem['item_identifier']] ?? null;
                if ($why !== null) {
                    $unsentByKey[(string) $orderItem['send_key']] = $why;
                }
            }

            $now = date('Y-m-d H:i:s');
            foreach ($order['ids_by_item'] ?? [] as $sendKey => $ids) {
                $why = $unsentByKey[(string) $sendKey] ?? null;
                foreach ($ids as $qId) {
                    if ($why !== null) {
                        // No PDF for this item: it stays pending with the reason.
                        $this->db->update('sds_send_queue', ['reason' => self::clampReason($why)], "id = ? AND status = 'pending'", [$qId]);
                        continue;
                    }
                    $this->db->update('sds_send_queue', [
                        'status'      => 'sent',
                        'resolved_at' => $now,
                    ], 'id = ?', [$qId]);
                    $results['retried']++;
                }
            }
        }
    }

    /* ------------------------------------------------------------------
     *  Catch-Up: backfill sends when active-since date is set/moved
     * ----------------------------------------------------------------*/

    /**
     * Process all shipments for a customer from their sds_send_active_since
     * date onward, sending any SDSs that haven't been sent yet.
     */
    public function catchUpCustomer(int $customerId): array
    {
        $customer = Customer::findById($customerId);
        if ($customer === null || empty($customer['regulatory_email']) || empty($customer['sds_send_active_since'])) {
            return ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'errors' => []];
        }

        $shipments = $this->db->fetchAll(
            "SELECT sd.* FROM shipment_detail sd
             WHERE sd.ship_to = ? AND sd.date_shipped >= ?
             ORDER BY sd.date_shipped",
            [$customer['ship_to'], $customer['sds_send_active_since']]
        );

        $results = ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'errors' => []];
        $orders = [];
        $planned = [];   // OSHA modes: customer::sendOnceKey => the order that sends it
        $this->resetNoSdsCache();
        // The pack extension list as saved now (Admin > Settings).
        PackExtensions::resetCache();
        // Owner, 2026-12-14: while a bulk publish runs, nothing is sent; the
        // lines are queued and the next auto-send's retry sends them after it.
        $deferForBulk = BulkPublishQueue::isRunning();

        foreach ($shipments as $row) {
            $itemName = (!empty($row['item_name']) && $row['item_name'] !== $row['item_code'])
                ? $row['item_name']
                : $row['item_code'];

            // What is sent: a finished good, or a resale item (owner,
            // 2026-12-14; resolved as AliasResolver and bulk publish do).
            $fg = $this->sendTarget($itemName);
            if ($fg === null || (!empty($fg['resale_rm_id']) && $this->isNoSdsItem($itemName, (string) $fg['product_code']))) {
                $fgProductCode = $fg !== null ? (string) $fg['product_code'] : $this->resolveToProductCode($itemName);
                // Migration 064: a non-chemical (No SDS required) is skipped, not queued.
                if ($this->isNoSdsItem($itemName, $fgProductCode)) {
                    $results['skipped']++;
                    continue;
                }
                $this->queueForReview($customer, $row, $fgProductCode === null
                    ? "Product not found in system — '{$itemName}' could not be resolved to a finished good"
                    : "Finished good '{$fgProductCode}' not found in database");
                $results['queued']++;
                continue;
            }

            // Owner, 2026-12-14: a product bulk publish cannot publish is held.
            $hold = $this->bulkHoldReason($fg);
            if ($hold === null && $deferForBulk) {
                $hold = self::WAITING_FOR_BULK_REASON;
            }
            if ($hold !== null) {
                if ($this->heldSendDue($customer, $fg, $itemName, $row['date_shipped'] ?? null)) {
                    $this->queueForReview($customer, $row, $hold);
                    $results['queued']++;
                } else {
                    $results['skipped']++;
                }
                continue;
            }

            $sdsVersion = $this->getLatestPublishedSds($fg, $itemName);
            if ($sdsVersion === null) {
                if ($this->aliasNotRequired) {
                    $results['skipped']++;
                    continue;
                }
                $this->queueForReview($customer, $row, $this->sdsUnavailableReason());
                $results['queued']++;
                continue;
            }

            if (!$this->shouldSend($customer, (int) $fg['id'], $itemName, $row['date_shipped'] ?? null, (int) $sdsVersion['id'])) {
                $results['skipped']++;
                continue;
            }

            $orderKey = ($row['order_number'] ?? '') . '::' . ($row['date_shipped'] ?? '');

            // Pack sizes of one product send its sheet once (sendOnceKey()),
            // and in the OSHA modes once across the customer's orders: the
            // earliest order sends it (coveredByEarlierOrder()).
            $sendKey = self::sendOnceKey($itemName, $sdsVersion);
            if (self::coveredByEarlierOrder($planned, $customer, $sendKey, $orderKey) !== null) {
                $results['skipped']++;
                continue;
            }

            if (!isset($orders[$orderKey])) {
                $orders[$orderKey] = [
                    'customer'     => $customer,
                    'order_number' => $row['order_number'] ?? '',
                    'date_shipped' => $row['date_shipped'] ?? '',
                    'items'        => [],
                ];
            }

            if (!isset($orders[$orderKey]['send_keys'][$sendKey])) {
                $orders[$orderKey]['send_keys'][$sendKey] = true;
                $orders[$orderKey]['items'][] = [
                    'item_identifier' => $itemName,
                    'fg'              => $fg,
                    'sds_version'     => $sdsVersion,
                    'row'             => $row,
                ];
            }
        }

        foreach ($orders as $order) {
            $this->sendOrderAndQueueFailures($customer, $order, $results, "Order {$order['order_number']}");
        }

        return $results;
    }

    /* ------------------------------------------------------------------
     *  Queue & Notifications
     * ----------------------------------------------------------------*/

    private function queueForReview(array $customer, array $shipmentRow, string $reason): void
    {
        // Check if already queued for this shipment
        $existing = $this->db->fetch(
            "SELECT id FROM sds_send_queue
             WHERE customer_id = ? AND item_code = ? AND shipment_date = ? AND status = 'pending'",
            [(int) $customer['id'], $shipmentRow['item_code'], $shipmentRow['date_shipped']]
        );

        if ($existing) {
            return; // Already queued
        }

        $itemName = (!empty($shipmentRow['item_name']) && $shipmentRow['item_name'] !== $shipmentRow['item_code'])
            ? $shipmentRow['item_name'] : null;
        $desc = $itemName
            ? ($shipmentRow['item_name_description'] ?? '')
            : ($shipmentRow['item_description'] ?? '');

        // sds_send_queue.reason is VARCHAR(500) (migration 031). Alias
        // publish-gate messages (Section 14 / trade-secret Prop 65) can be
        // longer; under strict SQL mode an over-long value throws and
        // aborts the whole auto-send run before sds_processed_at is
        // stamped, so every later run fails on the same row.
        $reason = self::clampReason($reason);

        $this->db->insert('sds_send_queue', [
            'customer_id'      => (int) $customer['id'],
            'ship_to'          => $shipmentRow['ship_to'] ?? '',
            'ship_to_name'     => $shipmentRow['ship_to_name'] ?? '',
            'shipment_date'    => $shipmentRow['date_shipped'],
            'item_code'        => $shipmentRow['item_code'],
            'item_name'        => $itemName,
            'item_description' => $desc,
            'reason'           => $reason,
        ]);
    }

    /**
     * Owner, 2026-12-14: an SDS is emailed (shipment emails, the cron's
     * queue retry, catch-up, send for selected orders and the SDS send
     * queue) only for a product the bulk publish cron can publish, judged
     * by its own check (BulkPublishController::computeEligibleFinishedGoods):
     * an active finished good with a current formula whose upstream raw
     * materials are all reviewed and whose finished-good components are
     * published or publishable. Otherwise its sheets can be out of date or
     * missing languages that no run will complete, so the send is held and
     * the queue row flagged "Held: ...". Versions are not compared: a run
     * cancelled earlier can leave one language on an older version.
     *
     * A finished-good row without a current formula whose code is a raw
     * material's is published by bulk publish as resale, as AliasResolver
     * resolves it, so it is judged by the resale check instead.
     *
     * @param array{fg?: array<int,true>, resale?: array<int,true>}|null $blockedCache
     *        the 'blocked' ids of each check, loaded on first use
     * @return string|null why the send is held; null = it may be sent
     */
    public static function bulkHoldReasonFor(array $fg, Database $db, ?array &$blockedCache): ?string
    {
        $code = (string) ($fg['product_code'] ?? '');
        $why  = 'Held: bulk publish cannot publish ' . $code;
        $blockedCache ??= [];
        if ($db->fetch('SELECT id FROM formulas WHERE finished_good_id = ? AND is_current = 1 LIMIT 1', [(int) $fg['id']]) === null) {
            // The resale raw material resolveSendTarget() chose (the one whose
            // sheet is sent), else the lowest id for the base (AliasResolver).
            $rm = !empty($fg['resale_rm_id']) ? ['id' => (int) $fg['resale_rm_id']] : $db->fetch(
                "SELECT id FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1",
                [$code]
            );
            if ($rm === null) {
                return $why . ' (it has no current formula), so its sheets may be out of date.';
            }
            if (!isset($blockedCache['resale'])) {
                $blockedCache['resale'] = [];
                foreach (\SDS\Controllers\BulkPublishController::computeEligibleResaleItems($db)['blocked'] as $b) {
                    $blockedCache['resale'][(int) $b['rm_id']] = true;
                }
            }
            return isset($blockedCache['resale'][(int) $rm['id']])
                ? $why . ' (resale: a raw material is not reviewed, or it has no composition), so its sheets may be out of date. SDS Review shows what is missing.'
                : null;
        }
        if (empty($fg['is_active'])) {
            return $why . ' (the product is inactive), so its sheets may be out of date.';
        }
        if (!isset($blockedCache['fg'])) {
            $blockedCache['fg'] = [];
            // Upstream mode: the same 'blocked' list without the alias-history
            // scan the full mode does for 'incomplete' (2026-12-14).
            foreach (\SDS\Controllers\BulkPublishController::computeEligibleFinishedGoods($db, true)['blocked'] as $b) {
                $blockedCache['fg'][(int) $b['id']] = true;
            }
        }
        if (isset($blockedCache['fg'][(int) $fg['id']])) {
            return $why . ' (a raw material in its formula is not reviewed, or a finished-good component is not published), so its sheets may be out of date. SDS Review shows what is missing.';
        }
        return null;
    }

    /**
     * Whether a held line would be sent now: the mode check against the
     * newest published default-language sheet, read without publishing
     * anything. Nothing published = due (it would be queued without the hold).
     */
    private function heldSendDue(array $customer, array $fg, string $itemIdentifier, ?string $shipmentDate): bool
    {
        $current = $this->currentPublishedId($fg, $itemIdentifier);
        return $current === null || $this->shouldSend($customer, (int) $fg['id'], $itemIdentifier, $shipmentDate, $current);
    }

    /** Id of the sheet getLatestPublishedSds() would send, or null; never publishes. */
    private function currentPublishedId(array $fg, string $itemIdentifier): ?int
    {
        $alias = $this->db->fetch(
            "SELECT id, customer_code, internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1",
            [$itemIdentifier]
        );
        $default = strtolower((string) App::config('sds.default_language', 'en'));
        if ($alias) {
            $rows = AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($alias, $this->db), [$default]);
            return isset($rows[$default]['id']) ? (int) $rows[$default]['id'] : null;
        }
        $row = self::publishedBaseSheet($this->db, $fg, 'en');
        return $row !== null ? (int) $row['id'] : null;
    }

    /** bulkHoldReasonFor() with this instance's cache (one eligibility load per run). */
    private function bulkHoldReason(array $fg): ?string
    {
        return self::bulkHoldReasonFor($fg, $this->db, $this->bulkBlocked);
    }

    /**
     * Flag a pending queue row as held: its reason becomes $hold followed
     * by "Was: " and the reason it was queued for (kept across repeats).
     */
    public static function holdQueueRow(Database $db, array $item, string $hold): void
    {
        $orig = (string) ($item['reason'] ?? '');
        if (str_starts_with($orig, 'Held:') || str_starts_with($orig, 'Waiting:')) {
            $pos  = strpos($orig, ' Was: ');
            $orig = $pos !== false ? substr($orig, $pos + 6) : '';
        }
        $db->update('sds_send_queue', [
            'reason' => self::clampReason($hold . ($orig !== '' ? ' Was: ' . $orig : '')),
        ], "id = ? AND status = 'pending'", [(int) $item['id']]);
    }

    /** Cut a queue reason to the sds_send_queue.reason width (500 chars). */
    public static function clampReason(string $reason, int $max = 500): string
    {
        if (mb_strlen($reason, 'UTF-8') <= $max) {
            return $reason;
        }
        return mb_substr($reason, 0, $max - 1, 'UTF-8') . '…';
    }

    /* ------------------------------------------------------------------
     *  No SDS required (migration 064)
     * ----------------------------------------------------------------*/

    /**
     * Dismiss pending sds_send_queue rows whose item resolves to a base
     * marked No SDS required (NoSdsItems::bases(): the raw-material flag and
     * the "No SDS required items" list). The item is resolved with this
     * service's own order (resolveProductCode), falling back to the
     * pack-stripped item code when nothing resolves. A finished good with a
     * current formula is never in the set. Called by the auto-send retry, the
     * send queue page, the raw-material flag endpoint and a new mark
     * ($onlyKeys: that mark's key only, so its count is its own).
     *
     * @param array<string,true>|null $onlyKeys keys (NoSdsItems::key()) to clear; null = every marked key
     * @return int rows dismissed
     */
    public static function dismissNotRequiredPending(Database $db, ?array $onlyKeys = null): int
    {
        $bases = NoSdsItems::bases($db);
        if ($onlyKeys !== null) {
            $bases = array_intersect_key($bases, $onlyKeys);
        }
        if ($bases === []) {
            return 0;
        }
        $pending = $db->fetchAll(
            "SELECT id, item_code, item_name, reason FROM sds_send_queue WHERE status = 'pending'"
        );
        $cache = [];
        $n = 0;
        foreach ($pending as $q) {
            $itemId = (string) ((!empty($q['item_name']) && $q['item_name'] !== $q['item_code']) ? $q['item_name'] : $q['item_code']);
            if (!array_key_exists($itemId, $cache)) {
                $base = self::resolveProductCode($db, $itemId) ?? AliasResolver::stripPack(trim($itemId));
                $cache[$itemId] = isset($bases[\SDS\Models\RawMaterial::baseKey($base)]);
            }
            if ($cache[$itemId] && self::dismissQueueItemNoSds($db, (int) $q['id'], (string) ($q['reason'] ?? ''))) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Dismiss one pending queue row because its item needs no SDS, keeping
     * the old reason after the new one. Shared with SDSSendQueueController.
     *
     * @return bool true when a pending row was dismissed
     */
    public static function dismissQueueItemNoSds(Database $db, int $queueId, string $oldReason, ?int $userId = null): bool
    {
        $data = [
            'status'      => 'dismissed',
            'resolved_at' => date('Y-m-d H:i:s'),
            'reason'      => self::clampReason('Dismissed: no SDS required. Was: ' . $oldReason),
        ];
        if ($userId !== null) {
            $data['resolved_by'] = $userId;
        }
        return $db->update('sds_send_queue', $data, "id = ? AND status = 'pending'", [$queueId]) > 0;
    }

    /** Forget the per-run No SDS required caches (flags may change between runs). */
    private function resetNoSdsCache(): void
    {
        $this->noSdsBases     = null;
        $this->noSdsItemCache = [];
    }

    /**
     * Is this shipped item marked No SDS required (a non-chemical raw
     * material, or an item on the "No SDS required items" list)? Called only
     * where resolveToProductCode() found no finished good: $resolvedBase is
     * the code it produced (an alias's internal_code_base), or null when it
     * found nothing, in which case the pack-stripped item code is checked.
     * Cached per item code.
     */
    private function isNoSdsItem(string $itemCode, ?string $resolvedBase): bool
    {
        $key = $itemCode . '|' . ($resolvedBase ?? '');
        if (!array_key_exists($key, $this->noSdsItemCache)) {
            $this->noSdsBases ??= NoSdsItems::bases($this->db);
            $base = $resolvedBase ?? AliasResolver::stripPack(trim($itemCode));
            $this->noSdsItemCache[$key] = isset($this->noSdsBases[\SDS\Models\RawMaterial::baseKey($base)]);
        }
        return $this->noSdsItemCache[$key];
    }

    private function notifyRegulatoryStaff(int $queuedCount): void
    {
        if (!MailService::isConfigured()) {
            return;
        }

        $emails = MailService::getRegulatoryEmails();
        if (empty($emails)) {
            return;
        }

        $serverUrl = App::config('app.url', 'http://localhost');
        $subject = "SDS System: {$queuedCount} shipment(s) need SDS attention";
        $body = "<p>{$queuedCount} shipment(s) could not have SDS automatically sent because the SDS data is not yet complete.</p>"
            . "<p>Please review and complete the required raw material data or CAS determinations, then send the SDSs from the queue:</p>"
            . "<p><a href=\"{$serverUrl}/sds-send-queue\">{$serverUrl}/sds-send-queue</a></p>"
            . "<p>— SDS System</p>";

        try {
            MailService::send($emails, $subject, $body);
        } catch (\Throwable $e) {
            // Non-fatal — regulatory notification is best-effort
        }
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    private function resolveToProductCode(string $code): ?string
    {
        return self::resolveProductCode($this->db, $code);
    }

    /** sendTarget() results for this instance, by item code. */
    private array $targetCache = [];

    /** resolveSendTarget() for this instance, cached per item code. */
    private function sendTarget(string $item): ?array
    {
        if (!array_key_exists($item, $this->targetCache)) {
            $this->targetCache[$item] = self::resolveSendTarget($this->db, $item);
        }
        return $this->targetCache[$item];
    }

    /**
     * What a shipped item code sends (owner, 2026-12-14), resolved as
     * AliasResolver and bulk publish resolve it:
     *   - a finished good with a current formula: that finished good;
     *   - otherwise a raw material with that base code (the lowest id, as
     *     AliasResolver): a resale item. Returned as a finished-good-shaped
     *     row ['id' => 0, 'product_code' => base, 'is_active' => 1,
     *     'resale_rm_id' => raw material id, 'resale_code' => its internal
     *     code]; its own sheet is the raw
     *     material's resale SDS (sds_versions.raw_material_id), an alias of
     *     it sends the alias sheet (AliasPublisher's resale path);
     *   - otherwise a finished good without a current formula (held: bulk
     *     publish cannot publish it); otherwise null.
     * The code is an alias's internal_code_base, else the pack-stripped item
     * code (resolveProductCode()).
     */
    public static function resolveSendTarget(Database $db, string $item): ?array
    {
        $item     = trim($item);
        $stripped = AliasResolver::stripPack($item);
        $code     = self::resolveProductCode($db, $item);
        $isAlias  = $code !== null && $db->fetch(
            "SELECT id FROM aliases WHERE customer_code = ? OR customer_code = ? LIMIT 1",
            [$item, $stripped]
        ) !== null;
        return self::sendTargetForCode($db, $code ?? $stripped, $isAlias ? null : $item);
    }

    /**
     * resolveSendTarget() for a product code already resolved: the Shipped
     * SDS ZIP. $shippedCode: null for an alias (its sheet comes from the
     * alias representative, the lowest raw material id, as AliasResolver
     * and bulk publish use); the item code shipped otherwise, when the raw
     * material that owns a published resale sheet comes first (a base can
     * have several raw-material rows, and the sheet may have been published
     * under the one actually sold), then the one with that code.
     */
    public static function sendTargetForCode(Database $db, string $base, ?string $shippedCode = null): ?array
    {
        $base = trim($base);
        if ($base === '') {
            return null;
        }
        $fg = FinishedGood::findByProductCode($base);
        if ($fg !== null && $db->fetch("SELECT id FROM formulas WHERE finished_good_id = ? AND is_current = 1 LIMIT 1", [(int) $fg['id']]) !== null) {
            return $fg;
        }
        $rm = $shippedCode === null
            ? $db->fetch(
                "SELECT id, internal_code, supplier_product_name FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1",
                [$base]
            )
            : $db->fetch(
                "SELECT rm.id, rm.internal_code, rm.supplier_product_name FROM raw_materials rm
                 WHERE SUBSTRING_INDEX(rm.internal_code, '-', 1) = ?
                 ORDER BY EXISTS (SELECT 1 FROM sds_versions sv
                                   WHERE sv.raw_material_id = rm.id AND sv.finished_good_id IS NULL AND sv.alias_id IS NULL
                                     AND sv.status = 'published' AND sv.is_deleted = 0) DESC,
                          (rm.internal_code = ?) DESC, rm.id ASC
                 LIMIT 1",
                [$base, $shippedCode]
            );
        if ($rm !== null) {
            return [
                'id'           => 0,
                'product_code' => $base,
                'description'  => (string) ($rm['supplier_product_name'] ?? ''),
                'is_active'    => 1,
                'resale_rm_id' => (int) $rm['id'],
                'resale_code'  => (string) $rm['internal_code'],   // what its sheet prints, before the pack cut (fileCode())
            ];
        }
        return $fg;
    }

    /**
     * The sds_versions condition for a target's own (non-alias) sheets:
     * the finished good's, or the resale raw material's.
     *
     * @return array{0:string, 1:int} [SQL condition with one placeholder, value]
     */
    public static function baseSheetWhere(array $fg): array
    {
        return !empty($fg['resale_rm_id'])
            ? ['raw_material_id = ? AND finished_good_id IS NULL', (int) $fg['resale_rm_id']]
            : ['finished_good_id = ?', (int) $fg['id']];
    }

    /**
     * sds_versions columns a sender needs: everything but snapshot_json
     * (tens of KB per row; reading it for every lookup made sends and
     * checks slow on a large history, 2026-12-14).
     */
    public const SHEET_COLUMNS = 'id, finished_good_id, alias_id, raw_material_id, language, version, status, effective_date, '
        . 'published_by, published_at, pdf_path, change_summary, is_deleted, deleted_by, deleted_at, created_by, created_at, updated_at';

    /** SHEET_COLUMNS with a table alias ("sv.id, sv.finished_good_id, ..."). */
    public static function sheetColumns(string $alias): string
    {
        return implode(', ', array_map(static fn (string $c): string => $alias . '.' . trim($c), explode(',', self::SHEET_COLUMNS)));
    }

    /** Newest published own sheet of a target in $lang (finished good or resale raw material), or null. */
    public static function publishedBaseSheet(Database $db, array $fg, string $lang): ?array
    {
        [$where, $id] = self::baseSheetWhere($fg);
        return $db->fetch(
            "SELECT " . self::SHEET_COLUMNS . " FROM sds_versions
             WHERE {$where} AND alias_id IS NULL AND language = ? AND status = 'published' AND is_deleted = 0
             ORDER BY version DESC LIMIT 1",
            [$id, strtolower($lang)]
        );
    }

    /**
     * sds_send_log product columns for a target: finished_good_id, or for a
     * resale item raw_material_id (migration 070; before it, a resale send
     * is logged with finished_good_id 0 so the log write never fails).
     *
     * @return array<string,int|null>
     */
    public static function sendLogProduct(Database $db, array $fg): array
    {
        if (empty($fg['resale_rm_id'])) {
            return ['finished_good_id' => (int) $fg['id']];
        }
        return self::sendLogHasRawMaterial($db)
            ? ['finished_good_id' => null, 'raw_material_id' => (int) $fg['resale_rm_id']]
            : ['finished_good_id' => 0];
    }

    private static ?bool $logHasRm = null;

    /** True once migration 070 has added sds_send_log.raw_material_id (cached per process). */
    public static function sendLogHasRawMaterial(Database $db): bool
    {
        if (self::$logHasRm === null) {
            try {
                self::$logHasRm = $db->fetch(
                    "SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_log' AND COLUMN_NAME = 'raw_material_id'"
                ) !== null;
            } catch (\Throwable $e) {
                self::$logHasRm = false;
            }
        }
        return self::$logHasRm;
    }

    /** This service's resolution order (static so dismissNotRequiredPending() and NotSentExplainer use the same one). */
    public static function resolveProductCode(Database $db, string $code): ?string
    {
        // Try full code as an alias first (aliases store the pack extension)
        $alias = $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$code]);
        if ($alias) {
            return $alias['internal_code_base'];
        }

        // Strip pack extension (e.g. R1055-84 → R1055) and try as product code
        $stripped = str_contains($code, '-') ? substr($code, 0, strpos($code, '-')) : $code;

        $fg = $db->fetch("SELECT product_code FROM finished_goods WHERE product_code = ?", [$stripped]);
        if ($fg) {
            return $fg['product_code'];
        }

        // Try stripped code as alias too
        if ($stripped !== $code) {
            $alias = $db->fetch("SELECT internal_code_base FROM aliases WHERE customer_code = ? LIMIT 1", [$stripped]);
            if ($alias) {
                return $alias['internal_code_base'];
            }
        }

        return null;
    }

    /**
     * resolveProductCode() for many codes in three queries per 1,000 codes
     * (the SDSs Not Sent page, NoSdsItems::targets()): the same
     * order and the same answer per code. Rows are matched to the codes as
     * MySQL compares them (case and trailing spaces ignored;
     * aliases.customer_code and finished_goods.product_code are unique).
     *
     * @param list<string> $codes
     * @return array<string,?string> code => resolveProductCode()
     */
    public static function resolveProductCodes(Database $db, array $codes): array
    {
        $norm  = static fn (string $c): string => mb_strtoupper(rtrim($c, ' '), 'UTF-8');
        $codes = array_values(array_unique(array_map('strval', $codes)));
        $first = static fn (string $c): string => str_contains($c, '-') ? substr($c, 0, strpos($c, '-')) : $c;
        $lookup = static function (string $sql, array $values) use ($db, $norm): array {
            $map = [];
            foreach (array_chunk(array_values(array_unique($values)), 1000) as $chunk) {
                foreach ($db->fetchAll(sprintf($sql, implode(',', array_fill(0, count($chunk), '?'))), $chunk) as $r) {
                    $map[$norm((string) $r['code'])] ??= (string) $r['base'];
                }
            }
            return $map;
        };
        $aliasSql = "SELECT customer_code AS code, internal_code_base AS base FROM aliases WHERE customer_code IN (%s)";

        // 1. The full code as an alias; 2. the code before the first hyphen as a product code;
        // 3. that as an alias too.
        $byAlias = $codes === [] ? [] : $lookup($aliasSql, $codes);
        $rest = array_values(array_filter($codes, static fn (string $c): bool => !isset($byAlias[$norm($c)])));
        $stripped = array_map($first, $rest);
        $byFg = $stripped === [] ? [] : $lookup("SELECT product_code AS code, product_code AS base FROM finished_goods WHERE product_code IN (%s)", $stripped);
        $again = array_values(array_filter($rest, static fn (string $c): bool => $first($c) !== $c && !isset($byFg[$norm($first($c))])));
        $byStripped = $again === [] ? [] : $lookup($aliasSql, array_map($first, $again));

        $out = [];
        foreach ($codes as $c) {
            $s = $first($c);
            $out[$c] = $byAlias[$norm($c)]
                ?? $byFg[$norm($s)]
                ?? ($s !== $c ? ($byStripped[$norm($s)] ?? null) : null);
        }
        return $out;
    }

    /**
     * Send SDSs for specific orders selected by the user.
     *
     * @param string[] $orderKeys  Each key is "order_number::date_shipped"
     */
    public function sendForOrderKeys(int $customerId, array $orderKeys): array
    {
        $customer = Customer::findById($customerId);
        if ($customer === null || empty($customer['regulatory_email'])) {
            return ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0,
                    'errors' => ['Customer not found or has no regulatory email.']];
        }

        // Owner, 2026-12-14: wait for a running bulk publish to finish.
        if (BulkPublishQueue::isRunning()) {
            return ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'errors' => [self::BULK_RUNNING_MESSAGE]];
        }

        $results = ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'held' => 0, 'unsent' => 0, 'errors' => []];

        $shipments = $this->db->fetchAll(
            "SELECT sd.* FROM shipment_detail sd
             WHERE sd.ship_to = ?
             ORDER BY sd.date_shipped",
            [$customer['ship_to']]
        );

        $allowed = array_flip($orderKeys);
        $orders  = [];
        $skipReasons = [];
        $this->resetNoSdsCache();
        PackExtensions::resetCache();

        foreach ($shipments as $row) {
            $key = ($row['order_number'] ?? '') . '::' . ($row['date_shipped'] ?? '');
            if (!isset($allowed[$key])) {
                continue;
            }

            $itemName = (!empty($row['item_name']) && $row['item_name'] !== $row['item_code'])
                ? $row['item_name']
                : $row['item_code'];

            $fg = $this->sendTarget($itemName);
            if ($fg === null || (!empty($fg['resale_rm_id']) && $this->isNoSdsItem($itemName, (string) $fg['product_code']))) {
                $fgProductCode = $fg !== null ? (string) $fg['product_code'] : $this->resolveToProductCode($itemName);
                // Migration 064: a non-chemical (No SDS required) is skipped.
                if ($this->isNoSdsItem($itemName, $fgProductCode)) {
                    $skipReasons[] = "{$itemName}: no SDS required (not a chemical)";
                } elseif ($fgProductCode === null) {
                    $stripped = str_contains($itemName, '-') ? substr($itemName, 0, strpos($itemName, '-')) : $itemName;
                    $skipReasons[] = "{$itemName} (looked up '{$stripped}' from item_name='{$row['item_name']}', item_code='{$row['item_code']}'): no matching product";
                } else {
                    $skipReasons[] = "{$itemName} ({$fgProductCode}): product not in database";
                }
                $results['skipped']++;
                continue;
            }

            // Owner, 2026-12-14: a product bulk publish cannot publish is held.
            // Reported to the person sending, not queued: the queue's retry
            // applies the customer's send mode, which could resolve this
            // deliberate resend without an email.
            $hold = $this->bulkHoldReason($fg);
            if ($hold !== null) {
                $skipReasons[] = "{$itemName}: {$hold} Send it again once it can be published.";
                $results['held'] = ($results['held'] ?? 0) + 1;
                continue;
            }

            $sdsVersion = $this->getLatestPublishedSds($fg, $itemName);

            if ($sdsVersion === null) {
                if ($this->aliasNotRequired) {
                    $skipReasons[] = "{$itemName} ({$fg['product_code']}): no SDS required (not a chemical)";
                    $results['skipped']++;
                    continue;
                }
                $this->queueForReview($customer, $row, $this->sdsUnavailableReason());
                $results['queued']++;
                continue;
            }

            if (!isset($orders[$key])) {
                $orders[$key] = [
                    'customer'     => $customer,
                    'order_number' => $row['order_number'] ?? '',
                    'date_shipped' => $row['date_shipped'] ?? '',
                    'items'        => [],
                ];
            }

            // Pack sizes of one product (Y1011-50, Y1011-84) send its sheet
            // once; lines of different products are all sent (sendOnceKey()).
            $sendKey = self::sendOnceKey($itemName, $sdsVersion);
            if (!isset($orders[$key]['send_keys'][$sendKey])) {
                $orders[$key]['send_keys'][$sendKey] = true;
                $orders[$key]['items'][] = [
                    'item_identifier' => $itemName,
                    'fg'              => $fg,
                    'sds_version'     => $sdsVersion,
                ];
            }
        }

        foreach ($orders as $order) {
            try {
                $unsent = $this->sendOrderEmail($order['customer'], $order['items'], $order['date_shipped']);
                if (count($unsent) < count($order['items'])) {
                    $results['emails_sent']++;
                }
                foreach ($unsent as $identifier => $why) {
                    $skipReasons[] = "{$identifier}: {$why}";
                    $results['unsent'] = ($results['unsent'] ?? 0) + 1;
                }
            } catch (\Throwable $e) {
                $results['errors'][] = "Order {$order['order_number']}: " . $e->getMessage();
            }
        }

        if (!empty($skipReasons)) {
            $results['skip_reasons'] = $skipReasons;
        }

        return $results;
    }

    /** Queue reason when getLatestPublishedSds() returned null (audit #53 / Q9). */
    private function sdsUnavailableReason(): string
    {
        return $this->aliasPublishError !== null
            ? 'Alias SDS could not be published — ' . $this->aliasPublishError
            : 'SDS not available — missing raw material data or CAS determination';
    }

    private function setLastRunTimestamp(): void
    {
        $now = date('Y-m-d H:i:s');
        $existing = $this->db->fetch("SELECT `key` FROM settings WHERE `key` = 'auto_send.last_run_at'");
        if ($existing) {
            $this->db->update('settings', ['value' => $now], "`key` = ?", ['auto_send.last_run_at']);
        } else {
            $this->db->insert('settings', ['key' => 'auto_send.last_run_at', 'value' => $now]);
        }
    }
}
