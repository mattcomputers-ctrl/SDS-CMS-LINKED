#!/usr/bin/env php
<?php
/**
 * Bulk Publish Worker — processes a batch of (finished-good, language) items.
 *
 * Usage:
 *   php scripts/publish-worker.php <batch-file> <progress-file> <user-id>
 *
 * The batch file is a JSON array of {id, product_code, language, version} objects.
 * Items may carry type "resale" (rm_id instead of id) or type "private_label"
 * (pl_item_id, manufacturer_id, pl_code, source_fg_version, pl_error). A private
 * label item is ONE work item covering every language and is published through
 * PrivateLabelPublisher::publishItemFromBase() (audit #54). One made from a raw
 * material (migration 077) carries rm_id (id 0): its document is built from that
 * raw material's data, and no SDS is written under the raw material's own code.
 * The progress file is updated after each item is processed.
 * On completion, the progress file contains final counts.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__);
require_once $basePath . '/vendor/autoload.php';

// Bootstrap app (DB, config, session — but no routing/dispatch)
new \SDS\Core\App();

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Services\SDSGenerator;
use SDS\Services\PDFService;
use SDS\Services\AuditService;

// ── Parse arguments ──────────────────────────────────────────────────
if ($argc < 4) {
    fwrite(STDERR, "Usage: php publish-worker.php <batch-file> <progress-file> <user-id>\n");
    exit(1);
}

$batchFile    = $argv[1];
$progressFile = $argv[2];
// Cron dispatches the workers with user id "0" because there's no
// HTTP user. published_by / created_by on sds_versions are FK'd to
// users.id so a literal 0 fails the constraint; translate to null
// here so system-initiated publishes just leave the user columns
// blank.
$userId = (int) $argv[3];
if ($userId <= 0) {
    $userId = null;
}

if (!file_exists($batchFile)) {
    fwrite(STDERR, "Batch file not found: {$batchFile}\n");
    exit(1);
}

$workItems = json_decode(file_get_contents($batchFile), true);
if (!is_array($workItems) || empty($workItems)) {
    // Empty batch — write complete immediately
    writeWorkerProgress($progressFile, 0, 0, 0, 0, [], true);
    exit(0);
}

// ── Process batch ────────────────────────────────────────────────────
$generator  = new SDSGenerator();
$pdfService = new PDFService();
$db         = Database::getInstance();
// Audit #59 — one clock. published_at is UTC (PublishClock::nowUtc(), taken per
// item when its PDF is written), like every MySQL-written timestamp (App sets
// the session time_zone to UTC) and the UTC_TIMESTAMP() staleness bumps. The
// printed effective date is today in the admin time zone (PublishClock::
// todayLocal()), also per item, so an evening US run never prints tomorrow's
// date and base, alias and private-label copies agree.
$languages   = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
$plPublisher = new \SDS\Services\PrivateLabelPublisher();
// UTC, like private_label_sds.published_at: rows written after this were
// written during the run (the superseded checks below).
$workerStartedAt = \SDS\Services\PublishClock::nowUtc();

$total     = count($workItems);
$published = 0;
$failed    = 0;
$errors    = [];

// Cache computeBase() results — every item of a source (all languages,
// aliases, private label) is in this worker's batch (planWorkerBatches,
// 2026-10-19), sorted by language, English first; the source's first item
// computes the base, the later languages reuse it. Separate cache
// keys for FG vs resale so a resale RM id can't collide with an FG id.
$baseDataCache       = [];
$resaleBaseDataCache = [];
// Private label documents made from a raw material (077): rm id => [data, read at (UTC)], plRawMaterialData().
$plRmDataCache       = [];
// Publish-gate result per source ('fg{id}' / 'rm{id}'). Hazard data and the
// transport status are language-independent, so the gates run once per source.
$gateCache           = [];

writeWorkerProgress($progressFile, $total, 0, 0, 0, [], false);

// Stop-flag path: derived from the progress file name so every worker
// polls the same marker regardless of which token/batch it is processing.
//   .../publish_worker_{token}_{idx}.json  →  .../publish_stop_{token}.flag
$stopFlagFile = null;
if (preg_match('/publish_worker_([a-f0-9]+)_\d+\.json$/', $progressFile, $m)) {
    $stopFlagFile = dirname($progressFile) . '/publish_stop_' . $m[1] . '.flag';
}

foreach ($workItems as $i => $item) {
    // Poll the stop-flag file at the top of every work-item iteration.
    // When the controller's stop() action creates this file, every worker
    // observes it and exits cleanly without writing further PDFs — the
    // already-written ones stay (they're complete) and the progress file
    // is finalised so the UI can detect the stop and stop polling.
    if ($stopFlagFile !== null && file_exists($stopFlagFile)) {
        $errors[] = 'Worker stopped by user request after ' . ($published + $failed) . ' item(s).';
        writeWorkerProgress($progressFile, $total, $published + $failed, $published, $failed, $errors, true);
        exit(0);
    }

    // SDS Wording (080): a text saved while the run is on its way counts from the next sheet on.
    \SDS\Services\SdsWordingStore::refresh();

    $isResale = (($item['type'] ?? null) === 'resale');
    $isPrivateLabel = (($item['type'] ?? null) === 'private_label');
    $fgId     = $isResale ? null : (int) $item['id'];
    $rmId     = $isResale ? (int) $item['rm_id'] : null;
    $code     = $item['product_code'];
    $lang     = $item['language'];
    $version  = (int) $item['version'];
    // 2-year republish (owner, 2026-12-15): own change summary, 'age_due' in
    // the audit data; the audit action names stay (the housekeeping purge).
    $ageDue   = !empty($item['age_due']);
    // Global hazard rules (2026-12-22, migration 078): a new version because a
    // rule changed the product's hazards. Own change summary on base and alias
    // sheets, 'hazard_rules' in the audit data; private labels keep theirs.
    $ruleDriven = !empty($item['hazard_rules']);
    // SDS Wording (2026-12-28, migration 080): the same for a wording change ('wording').
    $wordingDriven = !empty($item['wording']);

    // Alias support: items with alias_id get a modified section 1
    // alias_code is already the code the alias sheet prints (BulkPublishController::
    // deduplicateAliasesByBaseCode -> AliasPublisher::dedupeRows: pack size cut by the pack extension list);
    // alias_id and version are the group's sheet owner and next number (AliasPublisher::nextWrite())
    $aliasId          = isset($item['alias_id']) ? (int) $item['alias_id'] : null;
    $aliasCode        = $item['alias_code'] ?? null;
    $aliasDescription = $item['alias_description'] ?? null;

    // Private label items carry their resolved code so error strings and
    // audit rows show the code actually printed, not the base FG code.
    $displayCode = $item['pl_code'] ?? $aliasCode ?? $code;

    // Audit #54 — a private label item is published through the same code
    // path as every other private-label publish (PrivateLabelPublisher): the
    // version is read and re-checked inside a transaction, every language is
    // rendered first and all rows are inserted together or not at all. A
    // concurrent manual publish therefore cannot duplicate or split a version.
    if ($isPrivateLabel) {
        try {
            if (!empty($item['pl_error'])) {
                throw new \RuntimeException((string) $item['pl_error']);
            }
            $plItem = \SDS\Models\PrivateLabelItem::findById((int) $item['pl_item_id']);
            if ($plItem === null) {
                throw new \RuntimeException('Private label item #' . (int) $item['pl_item_id'] . ' not found');
            }
            // Retired or frozen since the work list was built: skip quietly.
            if ((int) ($plItem['is_active'] ?? 0) !== 1 || (int) ($plItem['auto_republish'] ?? 0) !== 1) {
                writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
                continue;
            }
            // Made from a raw material (077): its gates, plRawMaterialGate() ('skip' = No SDS required since).
            $plRmId = (int) ($plItem['raw_material_id'] ?? 0);
            if ($plRmId > 0 && ($plGate = plRawMaterialGate($plItem, $gateCache, $db)) !== null) {
                if ($plGate !== 'skip') {
                    throw new \RuntimeException($plGate);
                }
                writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
                continue;
            }
            // A manual publish since the work list was built made a newer base
            // version (and republished the private-label copies from it): skip
            // quietly rather than publish this item from the older base.
            // Also skip when, since this worker started, the item was already
            // published from this base version in every configured language (a
            // manual publish of the same version number before this worker
            // reached it). Older rows from that version do not count: a run
            // with a blank company phone republishes private labels from the
            // latest base version on purpose, with current data.
            $plFgLatest = (int) (\SDS\Models\PrivateLabelItem::fgLatestBaseVersions([$fgId])[$fgId] ?? 0);
            $plFresh    = 0;
            foreach (array_intersect_key(\SDS\Models\PrivateLabelItem::latestByItem([(int) $item['pl_item_id']])[(int) $item['pl_item_id']] ?? [], array_flip($languages)) as $plRow) {
                // A raw-material row's published_at is when its data was read (it can be
                // before this worker started for a row inserted after): judged by
                // its insert time instead.
                $plRowAt = $plRmId > 0 ? (string) ($plRow['created_at'] ?? '') : (string) ($plRow['published_at'] ?? '');
                if ((int) ($plRow['source_fg_version'] ?? 0) >= (int) $item['source_fg_version'] && $plRowAt >= $workerStartedAt) {
                    $plFresh++;
                }
            }
            $plCurrent = $plFresh === count($languages);
            if ($plRmId > 0 ? $plCurrent : ((int) $item['source_fg_version'] > 0 && ($plFgLatest > (int) $item['source_fg_version'] || $plCurrent))) {
                writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
                continue;
            }
            // Its product's rule change was taken back during the run: skipped with the base (ruleChangeGone()).
            if ($plRmId === 0 && ruleChangeGone($item, (int) $fgId, $baseDataCache, $gateCache, $generator, $db)) {
                writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
                continue;
            }
            // The same for an SDS Wording change (080).
            if (wordingChangeGone($item, $plRmId > 0 ? 'pl' : 'fg', $plRmId > 0 ? (int) $item['pl_item_id'] : (int) $fgId, $gateCache, $db)) {
                writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
                continue;
            }
            if ($plRmId > 0) {   // the raw material's data and when it was read; read again once it changed
                [$plBase, $plDataAt] = plRawMaterialData($plRmId, $resaleBaseDataCache, $plRmDataCache, $gateCache, $generator, $db);
            } else {
                if (!isset($baseDataCache[$fgId])) {
                    $baseDataCache[$fgId] = $generator->computeBase($fgId);
                }
                $plBase = $baseDataCache[$fgId];
            }
            $plLangData = [];
            foreach ($languages as $plLang) {
                $plLangData[$plLang] = $generator->generateFromBase($plBase, $plLang);
            }
            // Same gates as the FG items: Q4 trade-secret Prop 65, Q11/#28
            // missing data, #27 transport. Own cache key: the FG items' cached
            // chain does not include the trade-secret gate (checked separately).
            $gateKey = $plRmId > 0 ? 'plrm' . $plRmId : 'plfg' . $fgId;
            if (!array_key_exists($gateKey, $gateCache)) {
                $gateCache[$gateKey] = \SDS\Services\SDSReadinessService::tradeSecretProp65Error($plLangData[$languages[0]]['prop65_result'] ?? [])
                    ?? \SDS\Services\SDSReadinessService::missingHazardDataError($plLangData[$languages[0]], $db);
            }
            if ($gateCache[$gateKey] !== null) {
                throw new \RuntimeException($gateCache[$gateKey]);
            }
            // Finding #6: Section 14 overrides are stored per language → every language.
            foreach ($plLangData as $plLangSds) {
                $transportError = \SDS\Services\SDSReadinessService::transportNotDeterminedError($plLangSds);
                if ($transportError !== null) {
                    throw new \RuntimeException($transportError);
                }
            }
            $r = $plPublisher->publishItemFromBase(
                $plItem,
                $plLangData,
                (int) $item['source_fg_version'],
                $userId,
                $ageDue ? \SDS\Controllers\BulkPublishController::AGE_PL_CHANGE_SUMMARY : 'Bulk publish (private label)',
                'bulk_publish',
                $ageDue ? ['age_due' => true] : [],
                $plRmId > 0 ? $plDataAt : null
            );
            if (!$r['ok']) {
                throw new \RuntimeException((string) ($r['error'] ?? 'Private label publish failed'));
            }
            $published++;
        } catch (\Throwable $e) {
            $failed++;
            $errors[] = $displayCode . ' [' . implode(',', $languages) . ']: ' . $e->getMessage();
        }
        writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
        continue;
    }

    // Migration 064: a resale raw material marked "No SDS required" since
    // the work list was built is skipped quietly (progress advances, not
    // counted as failed), like a retired private label item above. SELECT *
    // so this also runs before the migration adds the column; cached per RM.
    if ($isResale) {
        $nrKey = 'nr' . $rmId;
        if (!array_key_exists($nrKey, $gateCache)) {
            $nrRow = $db->fetch('SELECT * FROM raw_materials WHERE id = ?', [$rmId]);
            $gateCache[$nrKey] = $nrRow !== null && \SDS\Models\RawMaterial::isSdsNotRequired($nrRow);
        }
        if ($gateCache[$nrKey]) {
            writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
            continue;
        }
    }

    try {
        // Batches run language by language (English first, 2026-10-19), so a
        // source's later languages publish hours after its first. A manual
        // publish in between already wrote a newer version for this sheet:
        // skip quietly (progress advances, not failed), never write an older one.
        // A deleted sheet (Admin > SDS Versions) does not count (owner,
        // 2026-12-15): bulk publish publishes that language again. An alias
        // sheet is judged over its whole group (every member's sheets,
        // 2026-12-17), as its version was numbered (AliasPublisher::nextWrite()).
        // One function for base, resale and alias items
        // (BulkPublishController::publishedVersionFor(), also run by the tests).
        $supRow = ['v' => \SDS\Controllers\BulkPublishController::publishedVersionFor($item, $db)];
        if ((int) ($supRow['v'] ?? 0) >= $version) {
            writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
            continue;
        }
        // Global hazard rules (migration 078): planned because a rule changed the
        // product's outcome, but a rule edited since (deactivated, an exemption)
        // took that back: skip quietly, base and alias sheets alike (decided once
        // per finished good, ruleChangeGone()). The next run plans it again if it
        // still differs.
        if (!$isResale && ruleChangeGone($item, (int) $fgId, $baseDataCache, $gateCache, $generator, $db)) {
            writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
            continue;
        }
        // The same for an SDS Wording change (080).
        if (wordingChangeGone($item, $isResale ? 'rm' : 'fg', (int) ($isResale ? $rmId : $fgId), $gateCache, $db)) {
            writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
            continue;
        }

        // Compute language-independent data once per source — formula
        // path caches by fg_id, resale path caches by rm_id, so the two
        // can't collide.
        if ($isResale) {
            // Resale import (2026-10-13): re-check the resale rule at publish
            // time (reviewed, and composition entered or a sheet already
            // published by hand), cached per raw material like the gates below.
            $resaleKey = 'resale' . $rmId;
            if (!array_key_exists($resaleKey, $gateCache)) {
                $gateCache[$resaleKey] = \SDS\Services\SDSReadinessService::resaleAutoPublishError($rmId, $db);
            }
            if ($gateCache[$resaleKey] !== null) {
                throw new \RuntimeException($gateCache[$resaleKey]);
            }
            if (!isset($resaleBaseDataCache[$rmId])) {
                $resaleBaseDataCache[$rmId] = $generator->computeBaseForResaleRawMaterial($rmId);
            }
            $sdsData = $generator->generateFromBase($resaleBaseDataCache[$rmId], $lang);
        } else {
            if (!isset($baseDataCache[$fgId])) {
                $baseDataCache[$fgId] = $generator->computeBase($fgId);
            }
            $sdsData = $generator->generateFromBase($baseDataCache[$fgId], $lang);
        }

        // Audit #13 / decision Q4: a trade-secret constituent on the Prop 65 list blocks publishing.
        $tsProp65Error = \SDS\Services\SDSReadinessService::tradeSecretProp65Error($sdsData['prop65_result'] ?? []);
        if ($tsProp65Error !== null) {
            throw new \RuntimeException($tsProp65Error);
        }

        // Publish gates, same rules and order as SDSController::publish (the
        // exception lands in errors[] below): Q11/#28 missing federal hazard data
        // at or above the threshold (language-independent: cached per source),
        // then #27 Section 14 transport across EVERY configured language
        // (finding #6: Section 14 overrides are stored per language). A source
        // that fails in any language fails all its items (base and alias, every
        // language), so no version is written for only some languages — the
        // all-language staleness check would otherwise treat it as current.
        // Cached per source; each worker computes the same result, so items
        // of one source split across workers agree.
        $gateKey = $isResale ? 'rm' . $rmId : 'fg' . $fgId;
        if (!array_key_exists($gateKey, $gateCache)) {
            $gateCache[$gateKey] = \SDS\Services\SDSReadinessService::missingHazardDataError($sdsData, $db);
        }
        if ($gateCache[$gateKey] !== null) {
            throw new \RuntimeException($gateCache[$gateKey]);
        }
        $txKey = 'tx' . $gateKey;
        if (!array_key_exists($txKey, $gateCache)) {
            $gateCache[$txKey] = null;
            $txBase = $isResale ? $resaleBaseDataCache[$rmId] : $baseDataCache[$fgId];
            foreach ($languages as $txLang) {
                $txSds = $txLang === $lang ? $sdsData : $generator->generateFromBase($txBase, $txLang);
                $txError = \SDS\Services\SDSReadinessService::transportNotDeterminedError($txSds);
                if ($txError !== null) {
                    $gateCache[$txKey] = $txError;
                    break;
                }
            }
            unset($txBase, $txSds);
        }
        if ($gateCache[$txKey] !== null) {
            throw new \RuntimeException($gateCache[$txKey]);
        }
        // The gate above is cached from the source's first item, which may
        // be hours old by the time a later language runs (batches are
        // ordered by language): re-check this item's own Section 14, read
        // with this language's overrides as they are now. Renders nothing extra.
        $itemTxError = \SDS\Services\SDSReadinessService::transportNotDeterminedError($sdsData);
        if ($itemTxError !== null) {
            throw new \RuntimeException($itemTxError);
        }

        // For alias items, replace product code/description in section 1
        if ($aliasId !== null && $aliasCode !== null) {
            $sdsData = SDSGenerator::createAliasVariant($sdsData, $aliasCode, $aliasDescription ?? '');
        }

        // The version was assigned per work item by BulkPublishController;
        // stamp it on meta (after the alias branch) so PDFService::generate()
        // names the file {code}_v{n}[_{lang}].pdf. The same call writes the
        // Section 16 "Version" / "Effective Date" lines (and the footer) from
        // the version number and the effective date written to the row below.
        // Audit #59: today in the admin time zone, taken per item.
        $effectiveDate = \SDS\Services\PublishClock::todayLocal();   // matches the row written below
        $sdsData = SDSGenerator::stampPublishedVersion($sdsData, $version, $effectiveDate);

        $pdfPath      = $pdfService->generate($sdsData);
        $relativePath = str_replace(App::basePath() . '/', '', $pdfPath);

        // published_at = when THIS PDF was written (not when the worker
        // started), in UTC like every staleness timestamp (audit #59).
        $now = \SDS\Services\PublishClock::nowUtc();

        // Insert version record. For resale items finished_good_id is
        // NULL and raw_material_id carries the source; for FG items
        // it's the other way round.
        $versionData = [
            'finished_good_id' => $fgId,
            'raw_material_id'  => $rmId,
            'language'         => $lang,
            'version'          => $version,
            'status'           => 'published',
            'effective_date'   => $effectiveDate,
            'published_by'     => $userId,
            'published_at'     => $now,
            'snapshot_json'    => \SDS\Services\SDSGenerator::snapshotJson($sdsData),   // finding #70
            'pdf_path'         => $relativePath,
            // Resale keeps its constant also for the 2-year republish: any other
            // summary counts as published by hand (SDSReadinessService).
            'change_summary'   => $isResale ? \SDS\Services\SDSReadinessService::BULK_RESALE_CHANGE_SUMMARY
                : ($ageDue ? \SDS\Controllers\BulkPublishController::AGE_CHANGE_SUMMARY : 'Bulk publish'),
            'created_by'       => $userId,
        ];
        if ($ruleDriven && !$isResale) {
            $versionData['change_summary'] = \SDS\Controllers\BulkPublishController::RULE_CHANGE_SUMMARY;
        }
        if ($wordingDriven && !$isResale) {
            $versionData['change_summary'] = \SDS\Controllers\BulkPublishController::WORDING_CHANGE_SUMMARY;
        }

        if ($aliasId !== null) {
            $versionData['alias_id'] = $aliasId;
        }

        $versionId = $db->insert('sds_versions', $versionData);

        // Global hazard rules: what this base sheet was generated with (the
        // planner compares it with the rules as they are now). Every language
        // records it (the same record is a no-op). A cache: never fails the item.
        if (!$isResale && !$isPrivateLabel && $aliasId === null) {
            try {
                \SDS\Services\GlobalHazardRuleState::recordPublish($db, (int) $fgId, $version, $baseDataCache[$fgId]['globalHazardRules'] ?? null);
            } catch (\Throwable $e) {
                error_log('publish-worker: global hazard rule state for ' . $code . ' v' . $version . ': ' . $e->getMessage());
            }
        }

        $traceData = array_merge(
            $sdsData['hazard_result']['trace'] ?? [],
            $sdsData['voc_result']['trace'] ?? []
        );
        $db->insert('sds_generation_trace', [
            'sds_version_id' => $versionId,
            'trace_json'     => json_encode($traceData, JSON_UNESCAPED_UNICODE),
        ]);

        if ($isResale) {
            $auditAction = $aliasId !== null ? 'bulk_publish_resale_alias' : 'bulk_publish_resale';
        } else {
            $auditAction = $aliasId !== null ? 'bulk_publish_alias' : 'bulk_publish';
        }
        $auditData = [
            'finished_good_id' => $fgId,
            'raw_material_id'  => $rmId,
            'product_code'     => $displayCode,
            'language'         => $lang,
            'version'          => $version,
        ];
        if ($aliasId !== null) {
            $auditData['alias_id']   = $aliasId;
            $auditData['alias_code'] = $aliasCode;
        }
        if ($ageDue) {
            $auditData['age_due'] = true;
        }
        if ($ruleDriven) {
            $auditData['hazard_rules'] = true;
        }
        if ($wordingDriven) {
            $auditData['wording'] = true;
        }

        $auditKey = $isResale ? (string) $rmId : (string) $fgId;
        AuditService::log('sds_version', $auditKey, $auditAction, $auditData);

        $published++;
    } catch (\Throwable $e) {
        $failed++;
        $errors[] = $displayCode . ' [' . $lang . ']: ' . $e->getMessage();
    }

    writeWorkerProgress($progressFile, $total, $i + 1, $published, $failed, $errors, false);
}

// Write final progress
writeWorkerProgress($progressFile, $total, $total, $published, $failed, $errors, true);

// Clean up batch file
@unlink($batchFile);

exit(0);

// ── Helpers ──────────────────────────────────────────────────────────

/**
 * Gates of a private label item made from a raw material (migration 077),
 * before its document is built from the raw material's data: 'skip' when the
 * raw material was marked No SDS required since the work list was built
 * (skipped quietly, as a resale item; the cached flag is shared with them),
 * else why bulk publish may not publish it now (PrivateLabelPublisher::
 * rawMaterialAutoBlocks(): a finished good's code, not reviewed, no
 * composition and never published by hand), else null. The reviewed set is
 * read once per worker.
 */
function plRawMaterialGate(array $plItem, array &$gateCache, Database $db): ?string
{
    $rm  = (int) $plItem['raw_material_id'];
    $key = 'nr' . $rm;
    if (!array_key_exists($key, $gateCache)) {
        $row = $db->fetch('SELECT * FROM raw_materials WHERE id = ?', [$rm]);
        $gateCache[$key] = $row !== null && \SDS\Models\RawMaterial::isSdsNotRequired($row);
    }
    if ($gateCache[$key]) {
        return 'skip';
    }
    $gateCache['reviewed'] ??= \SDS\Services\SDSReadinessService::loadReviewedRmIds($db);
    return \SDS\Services\PrivateLabelPublisher::rawMaterialAutoBlocks([$plItem], $db, $gateCache['reviewed'])[(int) $plItem['id']] ?? null;
}

/**
 * A private label document made from a raw material (migration 077): that
 * raw material's data (computeBaseForResaleRawMaterial()) and the moment it
 * was read (UTC), cached per raw material for this worker. Read again (its
 * gate result dropped) once PrivateLabelItem::rawMaterialDataChangedAt() -
 * the document's staleness inputs - is at or after that moment: a change
 * made while earlier documents of it were rendering is in the next one, not
 * lost. The document is stamped with that moment (publishItemFromBase()),
 * so a change made while it renders makes it stale for the next run. A
 * first read is shared with the raw material's resale items as before
 * ($resaleCache, kept as it is: a resale sheet's languages come from one
 * read); they never use a later one.
 *
 * @return array{0: array, 1: string}
 */
function plRawMaterialData(int $rmId, array &$resaleCache, array &$plCache, array &$gateCache, SDSGenerator $generator, Database $db): array
{
    if (isset($plCache[$rmId])) {
        $changed = \SDS\Models\PrivateLabelItem::rawMaterialDataChangedAt([$rmId], $db)[$rmId] ?? null;
        if ($changed === null || (string) $changed < $plCache[$rmId][1]) {   // UTC strings compared as stored (as Rule 2): strtotime() would read them in the admin zone
            return $plCache[$rmId];
        }
        unset($gateCache['plrm' . $rmId]);
    }
    $at   = \SDS\Services\PublishClock::nowUtc();
    $data = $generator->computeBaseForResaleRawMaterial($rmId);
    $resaleCache[$rmId] ??= $data;
    return $plCache[$rmId] = [$data, $at];
}

/**
 * Global hazard rules (migration 078): whether a finished good planned for a
 * rule change ('hazard_rules' with 'rule_from_version', BulkPublishController::
 * buildWorkItems()) no longer needs its new version: a rule edited during the
 * run (deactivated, an exemption) gives the freshly computed base the outcome
 * its current version already carries (GlobalHazardRuleStaleness::
 * ruleChangeGone()). Decided once per finished good, at its first item, and
 * cached, so its base, alias and private-label items all follow that one
 * decision. A completion item, or an unreadable state, is never skipped.
 */
function ruleChangeGone(array $item, int $fgId, array &$baseDataCache, array &$gateCache, SDSGenerator $generator, Database $db): bool
{
    if (empty($item['hazard_rules']) || !empty($item['completion']) || (int) ($item['rule_from_version'] ?? 0) <= 0 || $fgId <= 0) {
        return false;
    }
    $key = 'ghr' . $fgId;
    if (!array_key_exists($key, $gateCache)) {
        try {
            $state = \SDS\Services\GlobalHazardRuleState::loadOne($db, $fgId);
        } catch (\Throwable $e) {
            error_log('publish-worker: global hazard rule state of finished good #' . $fgId . ' not read: ' . $e->getMessage());
            $state = null;   // unknown: publish as planned
        }
        if ($state !== null) {
            $baseDataCache[$fgId] ??= $generator->computeBase($fgId);   // shared with the items (an exception fails the item, as before)
        }
        $gateCache[$key] = $state !== null && \SDS\Services\GlobalHazardRuleStaleness::ruleChangeGone(
            $item,
            $state,
            (string) ($baseDataCache[$fgId]['globalHazardRules']['signature'] ?? '')
        );
    }
    return $gateCache[$key];
}

/**
 * SDS Wording (080): whether a product planned only for a wording change
 * ('wording' with 'wording_from_version') needs no new version any more: taken
 * off the list, or the old text was put back during the run
 * (SdsWordingRepublish::gone()). Decided once per product, at its first item,
 * so its base, alias and private-label items all follow that one decision.
 */
function wordingChangeGone(array $item, string $type, int $id, array &$gateCache, Database $db): bool
{
    if (empty($item['wording']) || !empty($item['completion']) || (int) ($item['wording_from_version'] ?? 0) <= 0) {
        return false;
    }
    $key = 'wording' . $type . $id;
    if (!array_key_exists($key, $gateCache)) {
        try {
            $gateCache[$key] = \SDS\Services\SdsWordingRepublish::gone($db, $type, $id, (int) $item['wording_from_version']);
        } catch (\Throwable $e) {
            error_log("publish-worker: wording of {$type} #{$id} not checked: " . $e->getMessage());
            $gateCache[$key] = false;   // unknown: publish as planned
        }
    }
    return $gateCache[$key];
}

function writeWorkerProgress(string $file, int $total, int $processed, int $published, int $failed, array $errors, bool $complete): void
{
    $data = [
        'total'     => $total,
        'processed' => $processed,
        'published' => $published,
        'failed'    => $failed,
        'errors'    => $errors,
        'complete'  => $complete,
    ];
    file_put_contents($file, json_encode($data), LOCK_EX);
}
