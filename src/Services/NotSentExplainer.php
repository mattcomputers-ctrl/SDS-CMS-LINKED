<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Controllers\BulkPublishController;
use SDS\Core\Database;

/**
 * Why a shipped item's SDS could not be sent, in specific terms (owner,
 * 2026-12-14): which raw material is missing information, which CAS needs a
 * determination and which raw material contains it, which component cannot
 * be published, or which publish rule failed. Used by the SDS Not Sent email
 * and the 2am notification (NotificationService).
 *
 * "Missing information" is whatever makes a product ineligible for bulk
 * publish, judged by the planner itself
 * (BulkPublishController::computeEligibleFinishedGoods in upstream mode,
 * computeEligibleResaleItems), run at most once per instance:
 *   - Rule 1: a raw material in the formula tree has not been reviewed (no
 *     user has saved it and none of its CAS numbers has a determination).
 *     Raw-material lines whose code is an active finished good's are walked
 *     into that product by the planner, so they are never blamed.
 *   - Rule 3: a finished-good component has no published SDS and cannot be
 *     published (inactive, no current formula, or blocked itself).
 *   - Inactive product, no current formula, resale blocks.
 * A product bulk publish may publish but that still has no sheet failed a
 * publish gate when it was rendered; the worker's message is kept by
 * PublishFailureLog (Section 14, missing hazard data, ...). A missing
 * hazard data message names CAS numbers only, so the raw materials that
 * contain them are added: "a CAS determination is pending for CAS# X, which
 * is contained in RM1234".
 */
final class NotSentExplainer
{
    /** Raw materials named per product before "and N more". */
    public const MAX_RMS = 10;

    private Database $db;
    private ?array $reviewed = null;
    private ?array $plan = null;
    private ?array $blockedIds = null;
    private ?array $eligibleIds = null;
    private ?array $activeFgByCode = null;
    private ?array $resaleBlocked = null;
    private array $rmInfo = [];
    private array $fgById = [];
    private array $publishedFg = [];
    private array $depsMemo = [];
    /** NoSdsItems::bases() (raw-material flag + list), loaded once per instance. */
    private ?array $noSdsBases = null;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    /* ------------------------------------------------------------------
     *  Queue rows
     * ----------------------------------------------------------------*/

    /**
     * Reasons for one pending sds_send_queue row (array with item_code,
     * item_name, reason; regulatory_email when joined).
     *
     * @return list<string>
     */
    public function explainQueueRow(array $row): array
    {
        $reason = trim((string) ($row['reason'] ?? ''));
        $item = (!empty($row['item_name']) && $row['item_name'] !== $row['item_code'])
            ? (string) $row['item_name'] : (string) ($row['item_code'] ?? '');
        $current = self::currentReason($reason);

        // Owner, 2026-12-17: an item marked No SDS required (a raw material's
        // flag, or the "No SDS required items" list) needs nothing; its rows
        // are cleared by the next check.
        if ($this->isNoSdsItem($item)) {
            return [NoSdsItems::explanation($item)];
        }

        // The hourly retry only reads rows of an active customer with a
        // regulatory email and a "send from" date on or before the shipment.
        $skip = self::customerSkipReason($row);
        if ($skip !== null) {
            return [$skip];
        }
        if (str_starts_with($current, 'Email send failed')) {
            $msg = trim((string) preg_replace('/^Email send failed\s*[—-]\s*(Email send failed:\s*)?/u', '', $current));
            $to  = trim((string) ($row['regulatory_email'] ?? ''));
            return ['The email' . ($to !== '' ? " to {$to}" : '') . ' could not be sent: ' . ($msg !== '' ? rtrim($msg, '. ') : 'mail server error') . '. It is retried every hour.'];
        }
        if (str_starts_with($reason, 'Waiting:')) {
            return [$current];
        }

        // Resolved again, not read from the stored text: an alias or product
        // added since the row was queued changes the answer.
        // What auto-send sends for the item: a finished good or a resale
        // item (SDSAutoSendService::resolveSendTarget).
        try {
            $fg   = SDSAutoSendService::resolveSendTarget($this->db, $item);
            $code = $fg === null ? SDSAutoSendService::resolveProductCode($this->db, $item) : (string) $fg['product_code'];
        } catch (\Throwable $e) {
            $code = null;
            $fg   = null;
        }
        if ($fg === null) {
            return $code === null
                ? ["The shipped item {$item} does not match any finished good, resale raw material or alias in the SDS system. Add it as an alias (Aliases) or check the item in CMS."]
                : ["Product {$code} is not in the SDS system yet (it may not have been imported from CMS)."];
        }

        if (str_starts_with($current, 'SDS PDF missing')) {
            return [$current];
        }
        if (str_starts_with($current, 'SDS not published')) {
            $out = [];
            $treeRmIds = $this->plan()['upstream_rms'][(int) $fg['id']] ?? [];
            // Failures are logged under the code the sheet prints (an alias:
            // its code without the pack size, PackExtensions::strip()).
            foreach (array_unique([PackExtensions::strip($item), strip_pack_extension($item), (string) $fg['product_code']]) as $c) {
                foreach (PublishFailureLog::forCode($this->db, $c, null) as $f) {
                    foreach ($this->gateSentences($f['message'], $treeRmIds) as $sentence) {
                        $out[$sentence] = true;
                    }
                }
            }
            return $out !== [] ? array_keys($out) : [$current . ' Bulk publish completes missing languages on its next run.'];
        }

        $aliasError = null;
        foreach ([$current, (string) self::wasPart($reason)] as $r) {
            if (preg_match('/^Alias SDS could not be published\s*[—-]\s*(.+)$/su', $r, $m)) {
                $aliasError = trim($m[1]);
                break;
            }
        }

        $out = $this->explainProduct($fg, $item, $aliasError);
        return $out !== [] ? $out : [$current !== '' ? $current : 'Reason unknown; see the SDSs Not Sent page.'];
    }

    /**
     * Pure: why the hourly retry skips a queue row because of its customer
     * (joined columns customer_is_active, regulatory_email,
     * customer_active_since), or null.
     */
    public static function customerSkipReason(array $row): ?string
    {
        $name = trim((string) (($row['customer_name'] ?? '') !== '' ? $row['customer_name'] : ($row['ship_to_name'] ?? $row['ship_to'] ?? 'The customer')));
        $tail = ', so the hourly retry skips this shipment. Fix it under Customers, or dismiss the row on the SDSs Not Sent page.';
        if (array_key_exists('customer_is_active', $row) && $row['customer_is_active'] !== null && (int) $row['customer_is_active'] === 0) {
            return "{$name} is inactive" . $tail;
        }
        if (array_key_exists('regulatory_email', $row) && trim((string) $row['regulatory_email']) === '') {
            return "{$name} has no regulatory email" . $tail;
        }
        if (array_key_exists('customer_active_since', $row)) {
            $since = (string) ($row['customer_active_since'] ?? '');
            if ($since === '') {
                return "{$name} has automatic SDS sending turned off (no \"send from\" date)" . $tail;
            }
            $shipped = substr((string) ($row['shipment_date'] ?? ''), 0, 10);
            if ($shipped !== '' && $shipped < substr($since, 0, 10)) {
                return "{$name} gets SDSs automatically only for shipments from " . NotificationService::usDate($since) . $tail;
            }
        }
        return null;
    }

    /** Is this shipped item marked No SDS required (NoSdsItems)? Never breaks an explanation. */
    private function isNoSdsItem(string $item): bool
    {
        try {
            $this->noSdsBases ??= NoSdsItems::bases($this->db);
            return NoSdsItems::isMarkedItem($this->db, $item, $this->noSdsBases);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** The raw material a resale code resolves to (lowest id for the base, as AliasResolver), or null. */
    private function resaleRawMaterial(string $base): ?array
    {
        if ($base === '') {
            return null;
        }
        return $this->db->fetch(
            "SELECT id, internal_code FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1",
            [$base]
        );
    }

    private function hasOwnResaleSheet(int $rmId): bool
    {
        return $this->db->fetch(
            "SELECT id FROM sds_versions WHERE raw_material_id = ? AND finished_good_id IS NULL AND alias_id IS NULL
               AND status = 'published' AND is_deleted = 0 LIMIT 1",
            [$rmId]
        ) !== null;
    }

    /**
     * The raw material marked as this product's CMS Resale GL item (any
     * pack-size row of the base; migration 071), or null: bulk publish
     * creates the product's first resale SDS on that row.
     */
    private function resaleGlRowForBase(string $base): ?int
    {
        if (!\SDS\Models\RawMaterial::hasIsResaleColumn($this->db)) {
            return null;
        }
        $r = $this->db->fetch(
            "SELECT id FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? AND is_resale = 1 ORDER BY id ASC LIMIT 1",
            [$base]
        );
        return $r !== null ? (int) $r['id'] : null;
    }

    /** An alias points at this base code (bulk publish then keeps its resale sheet current). */
    private function isAliasBase(string $base): bool
    {
        return $this->db->fetch("SELECT id FROM aliases WHERE internal_code_base = ? LIMIT 1", [$base]) !== null;
    }

    private function isAlias(string $item): bool
    {
        if ($item === '') {
            return false;
        }
        $stripped = strip_pack_extension($item);
        return $this->db->fetch("SELECT id FROM aliases WHERE customer_code = ? OR customer_code = ? LIMIT 1", [$item, $stripped]) !== null;
    }

    /**
     * Why a product cannot be sent, most specific first.
     *
     * @return list<string>
     */
    public function explainProduct(array $fg, string $itemIdentifier = '', ?string $aliasError = null): array
    {
        $fgId = (int) $fg['id'];
        $code = (string) ($fg['product_code'] ?? '');
        $this->fgById[$fgId] = $fg;

        $hasFormula = $fgId > 0 && $this->currentFormulaId($fgId) !== null;
        if (!$hasFormula) {
            // A resale item (owner, 2026-12-14): sent as the raw material's
            // resale SDS, or an alias sheet of it.
            $rmId = (int) ($fg['resale_rm_id'] ?? 0);
            if ($rmId === 0) {
                $rm = $this->resaleRawMaterial($code);
                if ($rm === null) {
                    return ["{$code} has no current formula, so bulk publish cannot publish its SDS. Add its formula (or import it from CMS)."];
                }
                $rmId = (int) $rm['id'];
            }
            $blocked = $this->resaleBlocked()[$rmId] ?? null;
            if ($blocked !== null) {
                return [$blocked];
            }
            // The product's Resale GL mark may sit on another pack-size row
            // (the one the import keeps): bulk publish creates the first
            // sheet there, so its block is the real reason.
            $glRm = $this->resaleGlRowForBase($code);
            if ($glRm !== null && $glRm !== $rmId && isset($this->resaleBlocked()[$glRm])) {
                return [$this->resaleBlocked()[$glRm]];
            }
            if (!$this->isAlias($itemIdentifier) && !$this->hasOwnResaleSheet($rmId) && !$this->isAliasBase($code) && $glRm === null) {
                // Bulk publish creates a first resale SDS only for CMS Resale
                // GL items (migration 071), items an alias points at, or
                // ones that already have one.
                return ["{$code} is a resale item with no resale SDS yet, and bulk publish only creates one for items in the CMS Resale GL group, items an alias points at, or ones that already have one. Publish its first resale SDS from the SDS Creation Readiness Check (bulk publish keeps it current after that), or put the item in the Resale GL group in CMS."];
            }
            return $this->unpublishedReasons($fg, $itemIdentifier, $aliasError, [$rmId], $code, $rmId);
        }

        if (empty($fg['is_active'])) {
            return ["{$code} is inactive, so bulk publish skips it. Set its Status to Active (Finished Goods > Edit) if it still ships."];
        }

        if (isset($this->blockedIds()[$fgId])) {
            $rms = $this->unreviewedRawMaterials($fgId);
            if ($rms !== []) {
                $out = [];
                foreach (array_slice($rms, 0, self::MAX_RMS) as $rmId) {
                    $out[] = $this->rawMaterialSentence($rmId);
                }
                if (count($rms) > self::MAX_RMS) {
                    $out[] = 'and ' . (count($rms) - self::MAX_RMS) . ' more raw material(s) missing information (SDS Review lists them all).';
                }
                return $out;
            }
            $culprits = $this->componentCulprits($fgId);
            if ($culprits !== []) {
                $out = [];
                foreach (array_slice($culprits, 0, 5) as $depId) {
                    $out[] = 'Component ' . $this->fgCode($depId) . ' has no published SDS and cannot be published: ' . $this->componentReason($depId) . '.';
                }
                return $out;
            }
            return ["{$code} cannot be published by bulk publish (see SDS Review)."];
        }

        return $this->unpublishedReasons($fg, $itemIdentifier, $aliasError, $this->plan()['upstream_rms'][$fgId] ?? [], $code);
    }

    /**
     * A product bulk publish may publish (or a resale item it does not
     * block) that has no usable sheet: a publish gate failed, or no run has
     * published it yet.
     *
     * @param int[] $treeRmIds raw materials on its sheet (for naming CAS sources)
     * @return list<string>
     */
    private function unpublishedReasons(array $fg, string $itemIdentifier, ?string $aliasError, array $treeRmIds, string $code, ?int $resaleRmId = null): array
    {
        $out = [];
        if ($aliasError !== null && $aliasError !== '') {
            foreach ($this->gateSentences($aliasError, $treeRmIds) as $s) {
                $out[] = 'The alias sheet could not be published: ' . (str_starts_with($s, 'A ') ? 'a ' . substr($s, 2) : $s);
            }
        }
        $phone = SDSReadinessService::companyEmergencyPhoneErrorFromDb($this->db);
        if ($phone !== null && $out === []) {
            $out[] = self::stripBlockedPrefix($phone);
        }

        $since = $this->db->fetch(
            "SELECT MAX(published_at) AS t FROM sds_versions
             WHERE " . ($resaleRmId !== null ? 'raw_material_id = ? AND finished_good_id IS NULL' : 'finished_good_id = ?') . "
               AND alias_id IS NULL AND status = 'published' AND is_deleted = 0",
            [$resaleRmId ?? (int) $fg['id']]
        )['t'] ?? null;
        if ($out === []) {
            $codes = array_values(array_unique(array_filter([
                $itemIdentifier !== '' ? PackExtensions::strip($itemIdentifier) : '',
                $itemIdentifier !== '' ? strip_pack_extension($itemIdentifier) : '',
                $code,
            ])));
            $seen = [];
            foreach ($codes as $c) {
                foreach (PublishFailureLog::forCode($this->db, $c, $since !== null ? (string) $since : null) as $f) {
                    foreach ($this->gateSentences($f['message'], $treeRmIds) as $s) {
                        if (!isset($seen[$s])) {
                            $seen[$s] = true;
                            $out[] = $s;
                        }
                    }
                }
            }
        }

        if ($out === [] && $since !== null && ($aliasError === null || $aliasError === '')) {
            $out[] = "{$code} has a published SDS now, so it goes out on the next hourly retry.";
        }
        if ($out === []) {
            $auto = $this->db->fetch("SELECT `value` FROM settings WHERE `key` = 'cms_sync.auto_bulk_publish'");
            $out[] = ($auto !== null && (string) $auto['value'] === '0')
                ? "{$code} has no published SDS yet. Bulk publish can publish it, but automatic bulk publish is turned off, so it waits until someone runs Bulk SDS Publish."
                : "{$code} has no published SDS yet. Bulk publish can publish it, so it should go out after the next bulk publish run.";
        }
        return $out;
    }

    /**
     * A publish-gate message as sentences. The missing federal hazard data
     * gate becomes one sentence per CAS naming the raw materials that hold it.
     *
     * @param int[] $treeRmIds
     * @return list<string>
     */
    public function gateSentences(string $message, array $treeRmIds): array
    {
        $pending = self::parseMissingHazardCas($message);
        if ($pending === []) {
            return [self::stripBlockedPrefix($message)];
        }
        // A CAS whose determination has been entered since the failure no
        // longer blocks; all entered = the failure is old news.
        $cpd = [];
        $ph  = implode(',', array_fill(0, count($pending), '?'));
        foreach ($this->db->fetchAll(
            "SELECT cas_number FROM competent_person_determinations WHERE is_active = 1 AND cas_number IN ({$ph})",
            array_map('strval', array_keys($pending))
        ) as $r) {
            $cpd[TSCAService::normaliseCas((string) $r['cas_number'])] = true;
        }
        $pending = array_filter($pending, static fn ($pct, $cas): bool => !isset($cpd[TSCAService::normaliseCas((string) $cas)]), ARRAY_FILTER_USE_BOTH);
        if ($pending === []) {
            return [];
        }
        $byCas = $this->rawMaterialsHoldingCas(array_keys($pending), $treeRmIds);
        $out = [];
        foreach ($pending as $cas => $pct) {
            $rms = $byCas[TSCAService::normaliseCas($cas)] ?? [];
            $out[] = "A CAS determination is pending for CAS# {$cas}" . ($pct !== '' ? " ({$pct}% of the product)" : '')
                . ($rms !== [] ? ', which is contained in ' . implode(', ', $rms) : '')
                . ': it has no federal hazard data. Enter a determination for it under CAS Determinations.';
        }
        return $out;
    }

    /**
     * Pure: CAS => percentage from a missing-hazard-data gate message
     * (SDSReadinessService::missingHazardDataError), [] for other messages.
     *
     * @return array<string,string>
     */
    public static function parseMissingHazardCas(string $message): array
    {
        // A queue reason cut to 500 characters loses the ". Create a" tail:
        // the complete "CAS (pct%)" entries before the cut still count.
        if (!preg_match('/missing federal hazard data for CAS numbers at or above [\d.]+% threshold: (.+?)(\. Create a|$)/s', $message, $m)) {
            return [];
        }
        $cut = $m[2] === '';
        $out = [];
        foreach (explode(', ', $m[1]) as $part) {
            if (preg_match('/^(.+?) \(([\d.]+)%\)$/', trim($part), $p)) {
                $out[trim($p[1])] = $p[2];
            } elseif (trim($part) !== '' && !$cut) {
                $out[trim($part)] = '';
            }
        }
        return $out;
    }

    /** Pure: drop the "Publishing blocked: " lead-in of a gate message. */
    public static function stripBlockedPrefix(string $message): string
    {
        return trim((string) preg_replace('/^Publishing blocked:\s*/', '', trim($message)));
    }

    /** Pure: the current part of a queue reason (before " Was: "), without "Held: ". */
    public static function currentReason(string $reason): string
    {
        $pos = strpos($reason, ' Was: ');
        $cur = $pos !== false ? substr($reason, 0, $pos) : $reason;
        return trim($cur);
    }

    /** Pure: the text after " Was: " in a queue reason, or null. */
    public static function wasPart(string $reason): ?string
    {
        $pos = strpos($reason, ' Was: ');
        return $pos !== false ? trim(substr($reason, $pos + 6)) : null;
    }

    /* ------------------------------------------------------------------
     *  Lists for the 2am email
     * ----------------------------------------------------------------*/

    /**
     * Raw materials in current formulas that stop an active product from
     * being published (Rule 1), with what is missing and the products held.
     *
     * @return list<array{id:int, code:string, name:string, supplier:string, missing:string, products:list<string>}>
     */
    public function missingInfoRawMaterials(): array
    {
        $byRm = [];
        $blocked = $this->blockedIds();
        foreach ($this->plan()['upstream_rms'] ?? [] as $fgId => $rmIds) {
            if (!isset($blocked[(int) $fgId])) {
                continue;
            }
            foreach ($this->unreviewedRawMaterials((int) $fgId) as $rmId) {
                $byRm[$rmId][] = (string) $blocked[(int) $fgId];
            }
        }
        if ($byRm === []) {
            return [];
        }
        $this->loadRmInfo(array_keys($byRm));
        $out = [];
        foreach ($byRm as $rmId => $products) {
            $info = $this->rmInfo[$rmId] ?? null;
            if ($info === null) {
                continue;
            }
            sort($products);
            $out[] = [
                'id'       => $rmId,
                'code'     => $info['code'],
                'name'     => $info['name'],
                'supplier' => $info['supplier'],
                'missing'  => $this->missingText($rmId),
                'products' => array_values(array_unique($products)),
            ];
        }
        usort($out, static fn (array $a, array $b): int => [count($b['products']), $a['code']] <=> [count($a['products']), $b['code']]);
        return $out;
    }

    /**
     * Active products held only by a component (Rule 3), with the reason.
     *
     * @return list<array{code:string, reason:string}>
     */
    public function componentBlockedProducts(): array
    {
        $out = [];
        foreach ($this->blockedIds() as $fgId => $code) {
            if ($this->unreviewedRawMaterials($fgId) !== []) {
                continue;
            }
            $parts = [];
            foreach (array_slice($this->componentCulprits($fgId), 0, 5) as $depId) {
                $parts[] = $this->fgCode($depId) . ' (' . $this->componentReason($depId) . ')';
            }
            $out[] = ['code' => (string) $code, 'reason' => $parts !== [] ? 'Component without a published SDS: ' . implode('; ', $parts) : 'Cannot be published (see SDS Review).'];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        return $out;
    }

    /**
     * Resale items bulk publish does not publish, with its reason.
     *
     * @return list<array{code:string, reason:string}>
     */
    public function blockedResaleItems(): array
    {
        $out = [];
        $ids = array_keys($this->resaleBlocked());
        if ($ids !== []) {
            $this->loadRmInfo($ids);
        }
        foreach ($this->resaleBlocked() as $rmId => $reason) {
            $out[] = ['code' => (string) ($this->rmInfo[$rmId]['code'] ?? $rmId), 'reason' => $reason];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        return $out;
    }

    /** The upstream plan (for TSCA scope), computed once. */
    public function plan(): array
    {
        return $this->plan ??= BulkPublishController::computeEligibleFinishedGoods($this->db, true, $this->reviewed());
    }

    /** loadReviewedRmIds(), computed once. */
    public function reviewed(): array
    {
        return $this->reviewed ??= SDSReadinessService::loadReviewedRmIds($this->db);
    }

    /* ------------------------------------------------------------------
     *  Internals
     * ----------------------------------------------------------------*/

    /** @return array<int,string> blocked FG id => product code */
    private function blockedIds(): array
    {
        return $this->blockedIds ??= array_column($this->plan()['blocked'] ?? [], 'product_code', 'id');
    }

    /** @return array<int,true> */
    private function eligibleIds(): array
    {
        return $this->eligibleIds ??= array_fill_keys(array_map('intval', array_column($this->plan()['eligible'] ?? [], 'id')), true);
    }

    /** @return array<string,int> active FG product code => id */
    private function activeFgByCode(): array
    {
        if ($this->activeFgByCode === null) {
            $this->activeFgByCode = [];
            foreach ($this->db->fetchAll("SELECT id, product_code FROM finished_goods WHERE is_active = 1") as $r) {
                $this->activeFgByCode[(string) $r['product_code']] = (int) $r['id'];
            }
        }
        return $this->activeFgByCode;
    }

    /** @return array<int,string> resale rm id => block message */
    private function resaleBlocked(): array
    {
        if ($this->resaleBlocked === null) {
            $this->resaleBlocked = [];
            foreach (BulkPublishController::computeEligibleResaleItems($this->db, false, $this->reviewed())['blocked'] ?? [] as $b) {
                $this->resaleBlocked[(int) $b['rm_id']] = (string) ($b['reason'] ?? 'Resale raw material ' . ($b['base_code'] ?? '') . ' cannot be published.');
            }
        }
        return $this->resaleBlocked;
    }

    /**
     * Rule 1 culprits of a blocked product: unreviewed raw materials of its
     * tree, without the lines the planner walks into a finished good.
     *
     * @return list<int>
     */
    private function unreviewedRawMaterials(int $fgId): array
    {
        $ids = array_map('intval', $this->plan()['upstream_rms'][$fgId] ?? []);
        if ($ids === []) {
            return [];
        }
        $reviewed = $this->reviewed();
        $ids = array_values(array_filter($ids, static fn (int $id): bool => !isset($reviewed[$id])));
        if ($ids === []) {
            return [];
        }
        $this->loadRmInfo($ids);
        $active = $this->activeFgByCode();
        $out = [];
        foreach ($ids as $id) {
            $c = (string) ($this->rmInfo[$id]['code'] ?? '');
            if ($c === '' || isset($active[$c]) || isset($active[strip_pack_extension($c)])) {
                continue;
            }
            $out[] = $id;
        }
        sort($out);
        return $out;
    }

    /** Loads code, name, supplier, flags and constituents for raw materials not yet loaded. */
    private function loadRmInfo(array $ids): void
    {
        $need = array_values(array_filter(array_unique(array_map('intval', $ids)), fn (int $id): bool => !isset($this->rmInfo[$id])));
        if ($need === []) {
            return;
        }
        foreach (array_chunk($need, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->fetchAll("SELECT * FROM raw_materials WHERE id IN ({$ph})", $chunk) as $r) {
                $this->rmInfo[(int) $r['id']] = [
                    'code'              => (string) $r['internal_code'],
                    'name'              => (string) ($r['supplier_product_name'] ?? ''),
                    'supplier'          => (string) ($r['supplier'] ?? ''),
                    'sds_not_required'  => !empty($r['sds_not_required']),
                    'cas'               => [],
                    'gaps'              => [],
                ];
            }
            foreach ($this->db->fetchAll(
                "SELECT raw_material_id, cas_number FROM raw_material_constituents
                 WHERE raw_material_id IN ({$ph}) AND is_trade_secret = 0 AND cas_number IS NOT NULL AND cas_number <> ''
                 ORDER BY id",
                $chunk
            ) as $c) {
                $rid = (int) $c['raw_material_id'];
                if (isset($this->rmInfo[$rid]) && !in_array((string) $c['cas_number'], $this->rmInfo[$rid]['cas'], true)) {
                    $this->rmInfo[$rid]['cas'][] = (string) $c['cas_number'];
                }
            }
            foreach (TSCAService::incompleteRawMaterials($chunk) as $inc) {
                if (isset($this->rmInfo[(int) $inc['id']])) {
                    $this->rmInfo[(int) $inc['id']]['gaps'] = (array) ($inc['reasons'] ?? []);
                }
            }
        }
    }

    /** "RM1234 (Name) is missing information: ..." for the SDS Not Sent email. */
    private function rawMaterialSentence(int $rmId): string
    {
        $this->loadRmInfo([$rmId]);
        $info = $this->rmInfo[$rmId] ?? ['code' => '#' . $rmId, 'name' => ''];
        $label = $info['code'] . ($info['name'] !== '' ? ' (' . $info['name'] . ')' : '');
        return $label . ' is missing information: ' . $this->missingText($rmId);
    }

    /** What is missing on an unreviewed raw material and how to clear it. */
    private function missingText(int $rmId): string
    {
        $info = $this->rmInfo[$rmId] ?? null;
        if ($info === null) {
            return 'it has not been reviewed.';
        }
        $gaps = $info['gaps'];
        if (in_array(TSCAService::REASON_NO_CONSTITUENTS, $gaps, true)) {
            return 'it has no composition entered and no one has reviewed it. Enter its constituents from the vendor SDS (Raw Materials > Constituents) and save it.';
        }
        $text = 'no one has reviewed it in the SDS system. Open it under Raw Materials and save it';
        if ($info['cas'] !== []) {
            $cas = array_slice($info['cas'], 0, 5);
            $text .= ', or enter a CAS determination for one of its CAS numbers (' . implode(', ', $cas) . (count($info['cas']) > 5 ? ', ...' : '') . ')';
        }
        $text .= '.';
        $other = array_values(array_filter($gaps, static fn (string $g): bool => $g !== TSCAService::REASON_NO_CONSTITUENTS));
        if ($other !== []) {
            $text .= ' Its composition also has gaps: ' . implode('; ', array_map([TSCAService::class, 'reasonLabel'], $other)) . '.';
        }
        if ($info['sds_not_required']) {
            $text .= ' It is marked No SDS required but is used in a formula; a normal save counts as the review.';
        }
        return $text;
    }

    /**
     * CAS (as given) => raw material codes among $rmIds holding it,
     * compared on the canonical CAS.
     *
     * @param list<string> $casList
     * @param int[] $rmIds
     * @return array<string,list<string>> canonical CAS => codes
     */
    private function rawMaterialsHoldingCas(array $casList, array $rmIds): array
    {
        $want = [];
        foreach ($casList as $cas) {
            $want[TSCAService::normaliseCas((string) $cas)] = true;
        }
        $rmIds = array_values(array_unique(array_map('intval', $rmIds)));
        if ($want === [] || $rmIds === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($rmIds, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->fetchAll(
                "SELECT rm.internal_code, rmc.cas_number FROM raw_material_constituents rmc
                 JOIN raw_materials rm ON rm.id = rmc.raw_material_id
                 WHERE rmc.raw_material_id IN ({$ph}) AND rmc.cas_number IS NOT NULL AND rmc.cas_number <> ''",
                $chunk
            ) as $r) {
                $n = TSCAService::normaliseCas((string) $r['cas_number']);
                if (isset($want[$n]) && !in_array((string) $r['internal_code'], $out[$n] ?? [], true)) {
                    $out[$n][] = (string) $r['internal_code'];
                }
            }
        }
        foreach ($out as &$codes) {
            sort($codes);
        }
        return $out;
    }

    private function currentFormulaId(int $fgId): ?int
    {
        $r = $this->db->fetch("SELECT id FROM formulas WHERE finished_good_id = ? AND is_current = 1 LIMIT 1", [$fgId]);
        return $r !== null ? (int) $r['id'] : null;
    }

    private function fgRow(int $fgId): ?array
    {
        if (!array_key_exists($fgId, $this->fgById)) {
            $this->fgById[$fgId] = $this->db->fetch("SELECT id, product_code, is_active FROM finished_goods WHERE id = ?", [$fgId]);
        }
        return $this->fgById[$fgId];
    }

    private function fgCode(int $fgId): string
    {
        return (string) ($this->fgRow($fgId)['product_code'] ?? ('#' . $fgId));
    }

    private function hasPublishedBase(int $fgId): bool
    {
        if (!array_key_exists($fgId, $this->publishedFg)) {
            $this->publishedFg[$fgId] = $this->db->fetch(
                "SELECT id FROM sds_versions WHERE finished_good_id = ? AND alias_id IS NULL AND status = 'published' AND is_deleted = 0 LIMIT 1",
                [$fgId]
            ) !== null;
        }
        return $this->publishedFg[$fgId];
    }

    /**
     * Every finished good the product's formula depends on, as the planner
     * walks it: component lines, and raw-material lines whose code (or
     * pack-stripped code) is an active finished good's.
     *
     * @return list<int>
     */
    private function componentDeps(int $fgId, array $visiting = []): array
    {
        if (isset($this->depsMemo[$fgId])) {
            return $this->depsMemo[$fgId];
        }
        if (isset($visiting[$fgId])) {
            return [];
        }
        $visiting[$fgId] = true;
        $formulaId = $this->currentFormulaId($fgId);
        if ($formulaId === null) {
            return $this->depsMemo[$fgId] = [];
        }
        $active = $this->activeFgByCode();
        $deps = [];
        foreach ($this->db->fetchAll(
            "SELECT fl.finished_good_component_id, rm.internal_code
             FROM formula_lines fl LEFT JOIN raw_materials rm ON rm.id = fl.raw_material_id
             WHERE fl.formula_id = ?",
            [$formulaId]
        ) as $line) {
            $dep = null;
            if (!empty($line['finished_good_component_id'])) {
                $dep = (int) $line['finished_good_component_id'];
            } elseif (!empty($line['internal_code'])) {
                $c = (string) $line['internal_code'];
                $dep = $active[$c] ?? $active[strip_pack_extension($c)] ?? null;
            }
            if ($dep !== null && $dep !== $fgId) {
                $deps[$dep] = true;
                foreach ($this->componentDeps($dep, $visiting) as $sub) {
                    $deps[$sub] = true;
                }
            }
        }
        unset($deps[$fgId]);
        return $this->depsMemo[$fgId] = array_map('intval', array_keys($deps));
    }

    /**
     * Rule 3 culprits: components with no published base sheet that bulk
     * publish will not publish either.
     *
     * @return list<int>
     */
    private function componentCulprits(int $fgId): array
    {
        $eligible = $this->eligibleIds();
        $out = [];
        foreach ($this->componentDeps($fgId) as $dep) {
            if ($this->hasPublishedBase($dep) || isset($eligible[$dep])) {
                continue;
            }
            $out[] = $dep;
        }
        return $out;
    }

    /** Short reason a component cannot be published. */
    private function componentReason(int $depId): string
    {
        $row = $this->fgRow($depId);
        if ($row === null) {
            return 'it no longer exists';
        }
        if ($this->currentFormulaId($depId) === null) {
            return 'it has no current formula';
        }
        if (empty($row['is_active'])) {
            return 'it is inactive';
        }
        $rms = $this->unreviewedRawMaterials($depId);
        if ($rms !== []) {
            $codes = array_map(fn (int $id): string => (string) ($this->rmInfo[$id]['code'] ?? '#' . $id), array_slice($rms, 0, 3));
            return 'raw material ' . implode(', ', $codes) . (count($rms) > 3 ? ' and ' . (count($rms) - 3) . ' more' : '') . ' missing information';
        }
        return 'one of its own components cannot be published';
    }
}
