<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\Manufacturer;
use SDS\Models\PrivateLabelItem;

/**
 * PrivateLabelPublisher — the ONE code path that creates private label SDS
 * versions (private_label_sds rows) for private_label_items.
 *
 * An item's base product is a finished good or (migration 077) a raw
 * material (PrivateLabelItem::baseProduct()). A raw-material item's
 * documents are built directly from the raw material's data
 * (SDSGenerator::computeBaseForResaleRawMaterial() + generateFromBase(),
 * what the live preview shows); nothing here ever writes sds_versions, so
 * no SDS exists under the raw material's own code because of it (owner,
 * 2026-12-21: "I'd never sell it under the base raw material code").
 *
 *  - publishForFinishedGood(): the cascade. Called by the three live
 *    finished-good publish paths with the base per-language SDS data they
 *    already generated, so the hazard engine runs once per FG.
 *  - republishItems(): the manual paths (item create/edit "Publish now",
 *    per-item Republish, "Republish stale", the SDS-update PL-only button).
 *    Recomputes the base once per product from live data.
 *  - publishItemFromBase(): the bulk / cron worker (audit #54) — one item from
 *    the worker's already-generated base data, through publishOne().
 *  - rawMaterialBlock() / rawMaterialAutoBlocks(): why a raw-material item
 *    may not be published now (by hand / by bulk publish).
 *
 * Both are safe to call from inside a request that has already committed
 * other rows: they NEVER throw. Each item is all-or-nothing — every
 * language is rendered first and a version number is only consumed when
 * all PDFs succeeded; the rows for one version are inserted in a single
 * transaction.
 */
final class PrivateLabelPublisher
{
    /** manufacturer_id => Manufacturer::toCompanyInfo() array, cached for one call. */
    private array $mfgInfoCache = [];

    /* ------------------------------------------------------------------
     *  Identity resolution
     * ----------------------------------------------------------------*/

    /**
     * R4 — why an item's shared alias may not be printed any more: a CMS
     * sync can delete an alias or re-point it to a different product. Null
     * for an item without one, and while the alias is this product's. The
     * publish (publishOne()) and the GHS label (LabelController::generate())
     * share it.
     *
     * @param array $item joined PrivateLabelItem row
     */
    public static function aliasBlock(array $item): ?string
    {
        $aliasId = (int) ($item['alias_id'] ?? 0);
        if ($aliasId <= 0) {
            return null;
        }
        $aliasBase = $item['alias_internal_code_base'] ?? null;
        if ($aliasBase === null) {
            return 'Shared alias #' . $aliasId . ' not found';
        }
        $base = PrivateLabelItem::baseProduct($item);
        return PrivateLabelItem::aliasBelongsTo($base, (string) $aliasBase) ? null
            : 'Shared alias ' . PackExtensions::strip((string) ($item['alias_customer_code'] ?? ('#' . $aliasId))) . ' no longer belongs to ' . $base['code'];
    }

    /**
     * Resolve the identity the NEXT publish will print, from a joined
     * PrivateLabelItem row.
     *
     * Code (first set value wins):
     *   custom_code (verbatim, never cut: a customer code)
     *   -> sds_pack_code(alias.customer_code) -> the base product's printed code:
     *      sds_pack_code(fg.product_code), or for a raw material
     *      sds_pack_code(rm.internal_code), what a resale SDS of it would print
     * (sds_pack_code(): the pack extension list on Admin > Settings,
     * PackExtensions; UV49-9800-2G prints UV49-9800.)
     * Description (independent chain):
     *   custom_description -> alias.description (when alias_id) -> fg.description
     *   (raw material: its supplier product name; blank = the identifier
     *   prints the code alone)
     *
     * @return array{code:string,description:string,source:string}  source: custom | shared_alias | base
     */
    public static function resolveIdentity(array $item): array
    {
        $aliasId    = (int) ($item['alias_id'] ?? 0);
        $hasAlias   = $aliasId > 0;
        $customCode = trim((string) ($item['custom_code'] ?? ''));
        $aliasCode  = trim((string) ($item['alias_customer_code'] ?? ''));

        if ($customCode !== '') {
            $code   = $customCode;
            $source = 'custom';
        } elseif ($hasAlias && $aliasCode !== '') {
            $code   = sds_pack_code($aliasCode);
            $source = 'shared_alias';
        } else {
            $code   = PrivateLabelItem::baseProduct($item)['printed_code'];
            $source = 'base';
        }

        $customDesc = trim((string) ($item['custom_description'] ?? ''));
        $aliasDesc  = trim((string) ($item['alias_description'] ?? ''));

        if ($customDesc !== '') {
            $description = $customDesc;
        } elseif ($hasAlias && $aliasDesc !== '') {
            $description = $aliasDesc;
        } else {
            $description = PrivateLabelItem::baseProduct($item)['description'];
        }

        return [
            'code'        => $code,
            'description' => $description,
            'source'      => $source,
        ];
    }

    /* ------------------------------------------------------------------
     *  Cascade: called by the FG publish paths
     * ----------------------------------------------------------------*/

    /**
     * Version every active, auto_republish item of a finished good from the
     * caller's already-generated base data. Never throws.
     *
     * @param  int      $fgId             Finished good
     * @param  array    $baseLangData     lang => base SDS data (from generateFromBase)
     * @param  int      $sourceFgVersion  The sds_versions.version just published
     * @param  int|null $userId           Publishing user (null = system / cron)
     * @param  string   $changeSummary    Stored on every row
     * @param  string   $trigger          Audit tag (fg_publish, sds_update_republish, ...)
     * @return array{published:int,failed:string[]}
     */
    public function publishForFinishedGood(
        int $fgId,
        array $baseLangData,
        int $sourceFgVersion,
        ?int $userId,
        string $changeSummary,
        string $trigger
    ): array {
        $result = ['published' => 0, 'failed' => []];

        try {
            $items = PrivateLabelItem::forFinishedGood($fgId, true);

            foreach ($items as $item) {
                try {
                    $r = $this->publishOne($item, $baseLangData, $sourceFgVersion, $userId, $changeSummary, $trigger);
                    if ($r['ok']) {
                        $result['published']++;
                    } else {
                        $result['failed'][] = (string) $r['error'];
                    }
                } catch (\Throwable $e) {
                    $result['failed'][] = self::itemLabel($item) . ': ' . $e->getMessage();
                }
            }
        } catch (\Throwable $e) {
            $result['failed'][] = 'Private label publish failed: ' . $e->getMessage();
        }

        return $result;
    }

    /* ------------------------------------------------------------------
     *  Raw-material items (migration 077): publish gates
     * ----------------------------------------------------------------*/

    /**
     * Change summaries bulk publish writes on private label rows
     * (scripts/publish-worker.php): such a row was not published by hand.
     */
    public const BULK_CHANGE_SUMMARIES = [
        'Bulk publish (private label)',
        \SDS\Controllers\BulkPublishController::AGE_PL_CHANGE_SUMMARY,
    ];

    /**
     * Why a raw-material item may not be published now, or null (owner,
     * 2026-12-21). Checked in this order:
     *   1. the raw material is marked No SDS required;
     *   2. it is shadowed: a finished good with a current formula has its
     *      code before the first hyphen, so its SDS comes from that finished
     *      good everywhere (PrivateLabelItem::shadowingFinishedGood());
     *   3. review, mirroring the resale rules:
     *      - by hand (Publish, Publish SDS now, Republish stale): the checks
     *        the by-hand resale publish applies (SDSController::
     *        publishResale()): reviewed. No composition is required by hand,
     *        the explicit route for a genuinely non-hazardous item;
     *      - $automatic (bulk publish): SDSReadinessService::
     *        resaleAutoPublishBlock(), with "published before" = this item
     *        already has a private label SDS published by hand
     *        ($publishedBefore, itemsPublishedByHand()): reviewed, and a
     *        composition or a by-hand publish of this item.
     * The render gates (trade-secret Prop 65, missing hazard data on the
     * first language, transport on every language) run on the generated data
     * afterwards, and the manufacturer phone and name gates in publishOne(),
     * as for finished goods. The company emergency phone is not a gate: the
     * document prints the manufacturer's.
     *
     * @param array                $rm        raw_materials row (id, internal_code, sds_not_required)
     * @param array<int,true>|null $reviewed  SDSReadinessService::loadReviewedRmIds() when already loaded
     */
    public static function rawMaterialBlock(
        array $rm,
        Database $db,
        bool $automatic = false,
        bool $publishedBefore = false,
        ?array $reviewed = null
    ): ?string {
        $rmId  = (int) ($rm['id'] ?? 0);
        $block = self::rawMaterialBaseBlock($rm, $db);
        if ($block !== null) {
            return $block;
        }
        $reviewed    ??= SDSReadinessService::loadReviewedRmIds($db);
        $noComposition = $automatic && isset(self::noCompositionRmIds([$rmId])[$rmId]);
        return self::reviewBlock(self::rawMaterialCode($rm), isset($reviewed[$rmId]), $noComposition, $publishedBefore);
    }

    /**
     * rawMaterialBlock() with $automatic for many items at once (bulk
     * publish): item_id => why it is not published, for each blocked
     * raw-material item of $items (joined PrivateLabelItem rows; items of a
     * finished good and items that may be published are absent).
     *
     * @param  array<int,true>|null $reviewed  SDSReadinessService::loadReviewedRmIds() when already loaded
     * @return array<int,string>
     */
    public static function rawMaterialAutoBlocks(array $items, Database $db, ?array $reviewed = null): array
    {
        $rmIds   = [];
        $itemIds = [];
        foreach ($items as $item) {
            $rmId = (int) ($item['raw_material_id'] ?? 0);
            if ($rmId > 0) {
                $rmIds[$rmId] = true;
                $itemIds[]    = (int) ($item['id'] ?? 0);
            }
        }
        if ($rmIds === []) {
            return [];
        }
        $rmIds = array_keys($rmIds);

        // SELECT *: RawMaterial::isSdsNotRequired() also works before migration 064.
        $rms = [];
        foreach ($db->fetchAll(
            'SELECT * FROM raw_materials WHERE id IN (' . implode(',', array_fill(0, count($rmIds), '?')) . ')',
            $rmIds
        ) as $r) {
            $rms[(int) $r['id']] = $r;
        }
        $reviewed ??= SDSReadinessService::loadReviewedRmIds($db);
        $empty      = self::noCompositionRmIds($rmIds);
        $byHand     = self::itemsPublishedByHand($itemIds, $db);

        $baseBlocks = [];
        $out        = [];
        foreach ($items as $item) {
            $rmId   = (int) ($item['raw_material_id'] ?? 0);
            $itemId = (int) ($item['id'] ?? 0);
            if ($rmId <= 0) {
                continue;
            }
            if (!isset($rms[$rmId])) {
                $out[$itemId] = 'Raw material #' . $rmId . ' not found';
                continue;
            }
            if (!array_key_exists($rmId, $baseBlocks)) {
                $baseBlocks[$rmId] = self::rawMaterialBaseBlock($rms[$rmId], $db);
            }
            $block = $baseBlocks[$rmId]
                ?? self::reviewBlock(self::rawMaterialCode($rms[$rmId]), isset($reviewed[$rmId]), isset($empty[$rmId]), isset($byHand[$itemId]));
            if ($block !== null) {
                $out[$itemId] = $block;
            }
        }
        return $out;
    }

    /**
     * Items (of $itemIds) with a private label SDS published by hand: a
     * published private_label_sds row bulk publish did not write
     * (BULK_CHANGE_SUMMARIES). For a raw-material item this is what a resale
     * SDS published by hand is for a resale item (SDSReadinessService::
     * resaleAutoPublishBlocks()): a person's decision that lets bulk publish
     * keep an item without a composition current; a row bulk publish wrote
     * is not such a decision.
     *
     * @param  int[] $itemIds
     * @return array<int,true>
     */
    public static function itemsPublishedByHand(array $itemIds, Database $db): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach ($db->fetchAll(
            'SELECT DISTINCT item_id FROM private_label_sds
             WHERE item_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ")
               AND status = 'published'
               AND COALESCE(change_summary, '') NOT IN (?, ?)",
            array_merge($ids, self::BULK_CHANGE_SUMMARIES)
        ) as $r) {
            $out[(int) $r['item_id']] = true;
        }
        return $out;
    }

    /** rawMaterialBlock() gates 1-2 (No SDS required, shadowed by a finished good). */
    private static function rawMaterialBaseBlock(array $rm, Database $db): ?string
    {
        $code = self::rawMaterialCode($rm);
        if (\SDS\Models\RawMaterial::isSdsNotRequired($rm)) {
            return \SDS\Models\RawMaterial::sdsNotRequiredMessage($code);
        }
        $shadow = PrivateLabelItem::shadowingFinishedGood($code, $db);
        return $shadow !== null ? PrivateLabelItem::shadowedMessage($code, $shadow) : null;
    }

    /**
     * rawMaterialBlock() gate 3. The rule is the resale rule itself
     * (SDSReadinessService::resaleAutoPublishBlock(); by hand $noComposition
     * is false, so only "reviewed" counts, as in SDSController::
     * publishResale()); the wording is for a private label of a raw material,
     * whose escape route is publishing this document by hand, never a resale
     * SDS under the raw material's own code.
     */
    private static function reviewBlock(string $code, bool $reviewed, bool $noComposition, bool $publishedBefore): ?string
    {
        if (SDSReadinessService::resaleAutoPublishBlock($code, $reviewed, $noComposition, $publishedBefore) === null) {
            return null;
        }
        if (!$reviewed) {
            return "Raw material {$code} has not been reviewed: no one has saved its data or entered a CAS determination for it. "
                . 'Enter its composition under Raw Materials, then publish this private label SDS.';
        }
        return "Raw material {$code} has no composition entered, so its private label SDS would say it is not hazardous. "
            . 'Enter its constituents from the vendor SDS, or, if it really has no hazardous ingredients, publish this private label SDS by hand (Publish); bulk publish then keeps it current.';
    }

    /** @return array<int,true> raw material ids (of $rmIds) with no constituents (TSCAService::REASON_NO_CONSTITUENTS) */
    private static function noCompositionRmIds(array $rmIds): array
    {
        $out = [];
        foreach (TSCAService::incompleteRawMaterials($rmIds) as $row) {
            if (in_array(TSCAService::REASON_NO_CONSTITUENTS, (array) ($row['reasons'] ?? []), true)) {
                $out[(int) $row['id']] = true;
            }
        }
        return $out;
    }

    /** internal_code of a raw_materials row, or "#id" when blank. */
    private static function rawMaterialCode(array $rm): string
    {
        $code = trim((string) ($rm['internal_code'] ?? ''));
        return $code !== '' ? $code : '#' . (int) ($rm['id'] ?? 0);
    }

    /* ------------------------------------------------------------------
     *  Manual paths
     * ----------------------------------------------------------------*/

    /**
     * Republish specific items from live data. Never throws.
     *
     * Items are grouped by base product (finished good or raw material); per
     * product the base is computed once (SDSGenerator::computeBase(), or
     * computeBaseForResaleRawMaterial() for a raw material, + generateFromBase
     * per configured language).
     * A whole finished-good group is skipped (skipped[] "FG CODE: reason") when:
     *   - the FG is inactive,
     *   - the FG has no published base SDS ("Publish the base SDS for CODE first"),
     *   - computeBase / generateFromBase throws (e.g. no current formula),
     *   - SDSReadinessService::missingHazardDataError() blocks the first language.
     *   - SDSReadinessService::manufacturerEmergencyPhoneError() refuses the item (failed[]).
     * A raw-material group (migration 077) is skipped ("RM CODE: reason")
     * when rawMaterialBlock() refuses it (by-hand gates), or the trade-secret
     * Prop 65 / missing hazard data / transport gate does; its documents are
     * built from the raw material's data (no base sheet: source_fg_version
     * NULL, nothing written to sds_versions).
     * Retired items (is_active = 0) are skipped individually. Frozen items
     * (auto_republish = 0) ARE republished here — the operator asked.
     *
     * @param  int[]    $itemIds
     * @return array{published:int,failed:string[],skipped:string[],versions:array<int,int>}
     */
    public function republishItems(array $itemIds, ?int $userId, string $changeSummary, string $trigger): array
    {
        $result = ['published' => 0, 'failed' => [], 'skipped' => [], 'versions' => []];

        try {
            $ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), fn (int $v): bool => $v > 0)));
            if (empty($ids)) {
                return $result;
            }

            // Load + group by base product ('fg:N' / 'rm:N')
            $byBase = [];
            foreach ($ids as $id) {
                $item = PrivateLabelItem::findById($id);
                if ($item === null) {
                    $result['skipped'][] = 'Item #' . $id . ': not found';
                    continue;
                }
                if ((int) $item['is_active'] !== 1) {
                    $result['skipped'][] = self::itemLabel($item) . ': item is retired — restore it first';
                    continue;
                }
                $product = PrivateLabelItem::baseProduct($item);
                $byBase[$product['kind'] . ':' . $product['id']][] = $item;
            }

            $languages = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
            $db        = Database::getInstance();

            foreach ($byBase as $baseKey => $groupItems) {
                if (str_starts_with((string) $baseKey, 'rm:')) {
                    $this->republishRawMaterialGroup((int) substr((string) $baseKey, 3), $groupItems, $languages, $db, $userId, $changeSummary, $trigger, $result);
                    continue;
                }
                $fgId   = (int) substr((string) $baseKey, 3);
                $fgCode = (string) ($groupItems[0]['fg_product_code'] ?? ('#' . $fgId));

                if ((int) ($groupItems[0]['fg_is_active'] ?? 0) !== 1) {
                    $result['skipped'][] = $fgCode . ': finished good is inactive';
                    continue;
                }

                $fgLatest = PrivateLabelItem::fgLatestBaseVersions([$fgId])[$fgId] ?? null;
                if ($fgLatest === null) {
                    $result['skipped'][] = $fgCode . ': Publish the base SDS for ' . $fgCode . ' first';
                    continue;
                }

                // Compute the base once per FG
                $baseLangData = [];
                $skipReason   = null;
                try {
                    $generator = new SDSGenerator();
                    $base      = $generator->computeBase($fgId);
                    // Audit #13 / decision Q4: lands in $skipReason via the catch below.
                    $tsProp65Error = SDSReadinessService::tradeSecretProp65Error($base['prop65Result'] ?? []);
                    if ($tsProp65Error !== null) {
                        throw new \RuntimeException($tsProp65Error);
                    }

                    [$baseLangData, $skipReason] = self::gatedLangData($generator, $base, $languages, $db);
                } catch (\Throwable $e) {
                    $skipReason = $e->getMessage();
                }

                if ($skipReason !== null) {
                    $result['skipped'][] = $fgCode . ': ' . $skipReason;
                    continue;
                }

                foreach ($groupItems as $item) {
                    try {
                        $r = $this->publishOne($item, $baseLangData, $fgLatest, $userId, $changeSummary, $trigger);
                        if ($r['ok']) {
                            $result['published']++;
                            $result['versions'][(int) $item['id']] = (int) $r['version'];
                        } else {
                            $result['failed'][] = (string) $r['error'];
                        }
                    } catch (\Throwable $e) {
                        $result['failed'][] = self::itemLabel($item) . ': ' . $e->getMessage();
                    }
                }
            }
        } catch (\Throwable $e) {
            $result['failed'][] = 'Private label republish failed: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * Per-language base data with the render gates every manual path applies
     * (missing hazard data on the first language — hazard data is
     * language-independent — and transport on every language: finding #6,
     * Section 14 overrides are stored per language). Throws whatever
     * generateFromBase() throws.
     *
     * @return array{0:array,1:?string}  [lang => data, blocking message or null]
     */
    private static function gatedLangData(SDSGenerator $generator, array $base, array $languages, Database $db): array
    {
        $baseLangData = [];
        foreach ($languages as $lang) {
            $sdsData = $generator->generateFromBase($base, $lang);

            if ($lang === $languages[0]) {
                $blockError = SDSReadinessService::missingHazardDataError($sdsData, $db);
                if ($blockError !== null) {
                    return [$baseLangData, $blockError];
                }
            }

            // Finding #6: Section 14 overrides are stored per language.
            $transportError = SDSReadinessService::transportNotDeterminedError($sdsData);
            if ($transportError !== null) {
                return [$baseLangData, $transportError];
            }

            $baseLangData[$lang] = $sdsData;
        }
        return [$baseLangData, null];
    }

    /**
     * republishItems() for the items of one raw material (migration 077;
     * owner, 2026-12-21). Gates: rawMaterialBlock() (by hand), then the
     * trade-secret Prop 65 gate and gatedLangData() on the data built from
     * the raw material (computeBaseForResaleRawMaterial(), what the live
     * preview shows). No base sheet: each item is published with
     * source_fg_version NULL, and nothing is written to sds_versions.
     * The data is read once and read again (gates too) before an item when
     * the raw material's data changed at or after that read
     * (PrivateLabelItem::rawMaterialDataChangedAt()); each document is
     * stamped with the read it was built from (publishOne() $dataReadAt), so
     * a change made while it renders leaves it stale, not lost.
     */
    private function republishRawMaterialGroup(
        int $rmId,
        array $items,
        array $languages,
        Database $db,
        ?int $userId,
        string $changeSummary,
        string $trigger,
        array &$result
    ): void {
        $rm = \SDS\Models\RawMaterial::findById($rmId);
        if ($rm === null) {
            $result['skipped'][] = 'Raw material #' . $rmId . ': not found';
            return;
        }
        $rmCode = self::rawMaterialCode($rm);

        $block = self::rawMaterialBlock($rm, $db);
        if ($block !== null) {
            $result['skipped'][] = $rmCode . ': ' . $block;
            return;
        }

        $readAt = null;
        foreach ($items as $n => $item) {
            if ($readAt !== null) {
                $changed = PrivateLabelItem::rawMaterialDataChangedAt([$rmId], $db)[$rmId] ?? null;
                if ($changed !== null && (string) $changed >= $readAt) {   // UTC strings compared as stored
                    $readAt = null;   // changed since the read: read (and gate) again
                }
            }
            if ($readAt === null) {
                $readAt = PublishClock::nowUtc();
                [$baseLangData, $skipReason] = self::rawMaterialLangData($rmId, $languages, $db);
                if ($skipReason !== null) {
                    $result['skipped'][] = $rmCode . ': ' . $skipReason . ($n > 0
                        ? ' (its data changed during this publish: ' . (count($items) - $n) . ' of its ' . count($items) . ' items not published)'
                        : '');
                    return;
                }
            }
            try {
                $r = $this->publishOne($item, $baseLangData, null, $userId, $changeSummary, $trigger, [], $readAt);
                if ($r['ok']) {
                    $result['published']++;
                    $result['versions'][(int) $item['id']] = (int) $r['version'];
                } else {
                    $result['failed'][] = (string) $r['error'];
                }
            } catch (\Throwable $e) {
                $result['failed'][] = self::itemLabel($item) . ': ' . $e->getMessage();
            }
        }
    }

    /**
     * The per-language data of a raw material's private label documents and
     * the by-hand render gates on it (trade-secret Prop 65, then
     * gatedLangData()): [lang => data, null] or [partial, blocking message].
     *
     * @return array{0:array,1:?string}
     */
    private static function rawMaterialLangData(int $rmId, array $languages, Database $db): array
    {
        try {
            $generator     = new SDSGenerator();
            $base          = $generator->computeBaseForResaleRawMaterial($rmId);
            $tsProp65Error = SDSReadinessService::tradeSecretProp65Error($base['prop65Result'] ?? []);
            if ($tsProp65Error !== null) {
                return [[], $tsProp65Error];
            }
            return self::gatedLangData($generator, $base, $languages, $db);
        } catch (\Throwable $e) {
            return [[], $e->getMessage()];
        }
    }

    /**
     * Bulk publish (audit #54): publish ONE item from the caller's base data
     * (lang => generateFromBase() output for every configured language), through
     * publishOne(): version re-checked inside a transaction, every language or
     * none. The caller has already applied the base publish gates. Never throws.
     * $auditExtra: added to the audit data (the 2-year republish: 'age_due').
     * $sourceFgVersion: the finished good's base sheet version; null for a
     * raw-material item (built from the raw material's data, no base sheet).
     * $dataReadAt: a raw-material item only, when its data was read (UTC;
     * publishOne()).
     *
     * @return array{ok:bool,version?:int,error?:string}
     */
    public function publishItemFromBase(
        array $item,
        array $baseLangData,
        ?int $sourceFgVersion,
        ?int $userId,
        string $changeSummary,
        string $trigger,
        array $auditExtra = [],
        ?string $dataReadAt = null
    ): array {
        if ((int) ($item['is_active'] ?? 0) !== 1) {
            return ['ok' => false, 'error' => self::itemLabel($item) . ': item is retired'];
        }
        try {
            return $this->publishOne($item, $baseLangData, $sourceFgVersion, $userId, $changeSummary, $trigger, $auditExtra, $dataReadAt);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => self::itemLabel($item) . ': ' . $e->getMessage()];
        }
    }

    /* ------------------------------------------------------------------
     *  Core: one item, one version, all languages
     * ----------------------------------------------------------------*/

    /**
     * Publish one new version of one item. ALL-OR-NOTHING:
     *   1. re-validate a shared alias still belongs to the base product (aliasBelongsTo()),
     *   2. version = MAX(version) WHERE item_id + 1 (read before rendering
     *      so it can go into the PDF filename), resolve identity, build the
     *      private label variant per language with meta.sds_version set,
     *   3. render every PDF (PdfBatchRenderer) — any failure unlinks the
     *      successful PDFs and returns failure WITHOUT consuming a version,
     *   4. in one transaction: re-read MAX(version) and throw if another
     *      publish of this item slipped in since step 2 (the rendered files
     *      would carry a wrong version number), insert one private_label_sds
     *      row per language, commit,
     *   5. audit 'private_label_sds' / 'publish'.
     *
     * published_at is the moment of the insert (UTC), except for a
     * raw-material item given $dataReadAt (when the raw material's data in
     * $baseLangData was read, UTC): one second before that moment (a change
     * stored in the read's own second may be after it), its staleness clock
     * (PrivateLabelItem::status(), BulkPublishController::
     * computeRawMaterialPrivateLabels() compare the raw material's data
     * changes with it), so a change made after the read and before the
     * insert makes the document stale instead of being taken as in it.
     *
     * @return array{ok:bool,version?:int,error?:string}
     */
    private function publishOne(
        array $item,
        array $baseLangData,
        ?int $sourceFgVersion,
        ?int $userId,
        string $changeSummary,
        string $trigger,
        array $auditExtra = [],
        ?string $dataReadAt = null
    ): array {
        $itemId  = (int) $item['id'];
        $mfgId   = (int) $item['manufacturer_id'];
        $base    = PrivateLabelItem::baseProduct($item);
        // Exactly one base column is set (migration 077): a raw-material row
        // has finished_good_id NULL and, having no base sheet, source_fg_version NULL.
        $rmId    = $base['kind'] === 'rm' ? $base['id'] : null;
        $fgId    = $rmId === null ? (int) $item['finished_good_id'] : null;
        if ($rmId !== null) {
            $sourceFgVersion = null;
        }
        $aliasId = ((int) ($item['alias_id'] ?? 0) > 0) ? (int) $item['alias_id'] : null;
        $mfgName = (string) ($item['manufacturer_name'] ?? ('manufacturer #' . $mfgId));

        $identity = self::resolveIdentity($item);
        $code     = $identity['code'];
        $desc     = $identity['description'];
        $label    = $code . ' / ' . $mfgName;

        // R4 — a CMS sync can re-point an alias to a different product.
        $aliasBlock = self::aliasBlock($item);
        if ($aliasBlock !== null) {
            return ['ok' => false, 'error' => $label . ': ' . $aliasBlock];
        }

        // Manufacturer company info (cached per manufacturer for this call)
        if (!isset($this->mfgInfoCache[$mfgId])) {
            $mfgRow = Manufacturer::findById($mfgId);
            if ($mfgRow === null) {
                return ['ok' => false, 'error' => $label . ': Manufacturer not found'];
            }
            $this->mfgInfoCache[$mfgId] = Manufacturer::toCompanyInfo($mfgRow);
        }
        $mfgInfo = $this->mfgInfoCache[$mfgId];

        // Audit #2 — a private label SDS prints the manufacturer's own
        // emergency number; a blank one is refused before a version is consumed.
        $mfgPhoneError = SDSReadinessService::manufacturerEmergencyPhoneError($mfgInfo);
        if ($mfgPhoneError !== null) {
            return ['ok' => false, 'error' => $label . ': ' . $mfgPhoneError];
        }
        // Audit #55 — a blank manufacturer name drops the Section 1 Company line.
        $mfgNameError = SDSReadinessService::manufacturerNameError($mfgInfo + ['id' => $mfgId]);
        if ($mfgNameError !== null) {
            return ['ok' => false, 'error' => $label . ': ' . $mfgNameError];
        }

        // Next version for this item, read BEFORE rendering so the PDFs are
        // named {code}_PL_{Manufacturer}_v{n}[_{lang}].pdf (meta.sds_version).
        // Nothing is written here; the transaction below re-checks the
        // number before inserting.
        $db      = Database::getInstance();
        $last    = $db->fetch("SELECT MAX(version) AS max_ver FROM private_label_sds WHERE item_id = ?", [$itemId]);
        $version = ((int) ($last['max_ver'] ?? 0)) + 1;

        // Build the variant for every configured language — one code path for all three sources
        $languages = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        $effectiveDate = PublishClock::todayLocal();   // audit #59: admin time zone
        $variant       = [];
        foreach ($languages as $lang) {
            if (!isset($baseLangData[$lang]) || !is_array($baseLangData[$lang])) {
                return ['ok' => false, 'error' => $label . ': Base SDS data missing for ' . strtoupper((string) $lang)];
            }
            $variant[$lang] = SDSGenerator::createPrivateLabelVariant($baseLangData[$lang], $code, $desc, $mfgInfo);
            $variant[$lang] = SDSGenerator::stampPublishedVersion($variant[$lang], $version, $effectiveDate);
        }

        // Render all PDFs first
        $pdfResults = PdfBatchRenderer::render($variant, 'plpdf_');

        $pdfPaths = [];
        $errors   = [];
        foreach ($languages as $lang) {
            $r = $pdfResults[$lang] ?? null;
            if ($r !== null && ($r['ok'] ?? false) && !empty($r['pdf_path'])) {
                $pdfPaths[$lang] = (string) $r['pdf_path'];
            } else {
                $errors[] = 'PDF failed for ' . strtoupper((string) $lang) . ': ' . ($r['error'] ?? 'unknown error');
            }
        }

        if (!empty($errors)) {
            self::unlinkAll($pdfPaths);
            return ['ok' => false, 'error' => $label . ': ' . implode('; ', $errors)];
        }

        // All PDFs rendered — insert the version in one transaction
        $pdo   = $db->getPdo();
        $ownTx = !$pdo->inTransaction();

        $now      = PublishClock::nowUtc();          // audit #59: UTC, like created_at
        // A raw-material document: one second before its data was read, so a
        // change stored in the same second as the read (maybe after it) is
        // newer than the document; one stored in an earlier second was in it.
        $readTs = $dataReadAt !== null ? PublishClock::parseUtc($dataReadAt) : null;
        if ($rmId !== null && $readTs !== null && PublishClock::nowUtc($readTs - 1) < $now) {
            $now = PublishClock::nowUtc($readTs - 1);
        }
        $basePath = App::basePath() . '/';

        try {
            if ($ownTx) {
                $db->beginTransaction();
            }

            // Consistency check: the version number is already baked into
            // the rendered filenames, so if a concurrent publish of this item
            // consumed it meanwhile we must not insert under a different
            // number. Throwing here rolls back, unlinks the PDFs and leaves
            // this version unconsumed (the caller can retry).
            $recheck = $db->fetch("SELECT MAX(version) AS max_ver FROM private_label_sds WHERE item_id = ?", [$itemId]);
            $expected = ((int) ($recheck['max_ver'] ?? 0)) + 1;
            if ($expected !== $version) {
                throw new \RuntimeException(
                    'Version changed during publish (expected v' . $version . ', now v' . $expected . ') — retry'
                );
            }

            foreach ($languages as $lang) {
                $row = [
                    'item_id'             => $itemId,
                    'finished_good_id'    => $fgId,
                    'manufacturer_id'     => $mfgId,
                    'alias_id'            => $aliasId,
                    'language'            => $lang,
                    'product_code'        => $code,
                    'product_description' => $desc,
                    'version'             => $version,
                    'source_fg_version'   => $sourceFgVersion,
                    'status'              => 'published',
                    'effective_date'      => $effectiveDate,
                    'published_by'        => $userId,
                    'published_at'        => $now,
                    'snapshot_json'       => SDSGenerator::snapshotJson($variant[$lang]),   // finding #70
                    'pdf_path'            => str_replace($basePath, '', $pdfPaths[$lang]),
                    'change_summary'      => $changeSummary !== '' ? $changeSummary : null,
                    'created_by'          => $userId,
                ];
                // Migration 077: only a raw-material row names the column, so
                // a finished-good publish also works before the migration.
                if ($rmId !== null) {
                    $row['raw_material_id'] = $rmId;
                }
                $db->insert('private_label_sds', $row);
            }

            if ($ownTx) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                try {
                    $db->rollback();
                } catch (\Throwable $ignored) {
                    // nothing more to do
                }
            }
            self::unlinkAll($pdfPaths);
            return ['ok' => false, 'error' => $label . ': ' . $e->getMessage()];
        }

        // Rows are committed — an audit failure must not turn this into a publish failure
        try {
            AuditService::log('private_label_sds', (string) $itemId, 'publish', [
                'manufacturer_id'   => $mfgId,
                'manufacturer'      => $mfgName,
                'finished_good_id'  => $fgId,
                ...($rmId !== null ? ['raw_material_id' => $rmId] : []),   // migration 077; finished-good data unchanged
                'alias_id'          => $aliasId,
                'code'              => $code,
                'description'       => $desc,
                'source'            => $identity['source'],
                'version'           => $version,
                'source_fg_version' => $sourceFgVersion,
                'languages'         => array_map('strtoupper', array_values($languages)),
                'trigger'           => $trigger,
                'change_summary'    => $changeSummary,
            ] + $auditExtra, $userId);
        } catch (\Throwable $e) {
            error_log('PrivateLabelPublisher: audit log failed for item #' . $itemId . ': ' . $e->getMessage());
        }

        return ['ok' => true, 'version' => $version];
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    /** "CODE / Manufacturer" for error strings. */
    private static function itemLabel(array $item): string
    {
        $identity = self::resolveIdentity($item);
        $mfgName  = (string) ($item['manufacturer_name'] ?? ('manufacturer #' . (int) ($item['manufacturer_id'] ?? 0)));
        return $identity['code'] . ' / ' . $mfgName;
    }

    /** Remove orphaned PDFs after a failed (or partially failed) publish. */
    private static function unlinkAll(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_string($path) && $path !== '' && file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
