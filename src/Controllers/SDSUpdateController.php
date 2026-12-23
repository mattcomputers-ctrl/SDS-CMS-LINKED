<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\App;
use SDS\Core\CSRF;
use SDS\Core\Database;
use SDS\Services\AuditService;
use SDS\Services\SDSGenerator;

/**
 * SDSUpdateController — "SDS Update Required" page.
 *
 * Detects finished goods whose published SDS may be stale because
 * a raw material or constituent was updated after the SDS was last
 * published.  Users can scan for changes, review the queue, and
 * trigger republishing of standard and private-label SDS documents.
 */
class SDSUpdateController
{
    /**
     * GET /sds-updates — Main page showing the update queue.
     */
    public function index(): void
    {
        if (!can_read('sds_updates')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/');
        }

        $db = Database::getInstance();

        // Global hazard rules (2026-12-22, migration 078): a row the scan
        // queued because a rule changed a product's hazards is completed once
        // that is no longer so (republished, or the rule reverted). Unknown
        // stays pending; other rows are never touched. The session is
        // released first: nothing below writes to it.
        session_release();
        try {
            \SDS\Services\GlobalHazardRuleStaleness::resolveQueueRows($db);
        } catch (\Throwable $e) {
            error_log('SDSUpdateController::index: global hazard rule rows: ' . $e->getMessage());
        }

        // Pending queue items grouped by finished good
        $pending = $db->fetchAll(
            "SELECT q.*, fg.product_code, fg.description AS fg_description,
                    u.display_name AS queued_by_name
             FROM sds_update_queue q
             JOIN finished_goods fg ON fg.id = q.finished_good_id
             LEFT JOIN users u ON u.id = q.queued_by
             WHERE q.status = 'pending'
             ORDER BY q.queued_at DESC"
        );

        // Group by finished_good_id so we show one row per FG with all reasons
        $grouped = [];
        foreach ($pending as $row) {
            $fgId = (int) $row['finished_good_id'];
            if (!isset($grouped[$fgId])) {
                $grouped[$fgId] = [
                    'finished_good_id' => $fgId,
                    'product_code'     => $row['product_code'],
                    'fg_description'   => $row['fg_description'],
                    'reasons'          => [],
                    'queue_ids'        => [],
                    'earliest_queued'  => $row['queued_at'],
                    'queued_by_name'   => $row['queued_by_name'],
                ];
            }
            $grouped[$fgId]['reasons'][] = $row['reason'];
            $grouped[$fgId]['queue_ids'][] = (int) $row['id'];
            if ($row['queued_at'] < $grouped[$fgId]['earliest_queued']) {
                $grouped[$fgId]['earliest_queued'] = $row['queued_at'];
            }
        }

        // Enrich each group with alias count and latest SDS version info
        foreach ($grouped as &$group) {
            $fgId = $group['finished_good_id'];

            // Count alias groups (one per alias code without its pack size)
            $cb = \SDS\Services\PackExtensions::baseColumnSql($db, 'a');   // customer_code before migration 074
            $aliasRow = $db->fetch(
                "SELECT COUNT(DISTINCT {$cb}) AS cnt
                 FROM aliases a WHERE a.internal_code_base = ?",
                [$group['product_code']]
            );
            $group['alias_count'] = (int) ($aliasRow['cnt'] ?? 0);

            // Latest published SDS version date (standard)
            $latestSds = $db->fetch(
                "SELECT MAX(published_at) AS last_published
                 FROM sds_versions
                 WHERE finished_good_id = ? AND alias_id IS NULL AND status = 'published' AND is_deleted = 0",
                [$fgId]
            );
            $group['last_sds_published'] = $latestSds['last_published'] ?? null;

            // Count private label items the republish cascade will regenerate
            $plCount = $db->fetch(
                "SELECT COUNT(*) AS cnt
                 FROM private_label_items
                 WHERE finished_good_id = ? AND is_active = 1 AND auto_republish = 1",
                [$fgId]
            );
            $group['private_label_count'] = (int) ($plCount['cnt'] ?? 0);
        }
        unset($group);

        // Count completed items (last 30 days)
        $recentCompleted = $db->fetch(
            "SELECT COUNT(*) AS cnt FROM sds_update_queue
             WHERE status = 'completed' AND resolved_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );

        view('sds-updates/index', [
            'pageTitle'         => 'SDS Update Required',
            'queue'             => array_values($grouped),
            'pendingCount'      => count($grouped),
            'totalPendingItems' => count($pending),
            'recentCompleted'   => (int) ($recentCompleted['cnt'] ?? 0),
        ]);
    }

    /**
     * POST /sds-updates/scan — Scan for stale SDS documents.
     *
     * Compares raw_materials.updated_at and raw_material_constituents
     * timestamps against the latest published SDS date for each
     * finished good.  Queues any FG whose source data is newer.
     * Last, for a product nothing else queued: a global hazard rule now gives
     * it another outcome than its current SDS carries (migration 078,
     * GlobalHazardRuleStaleness::decide()).
     */
    public function scan(): void
    {
        if (!can_edit('sds_updates')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/sds-updates');
        }

        CSRF::validateRequest();

        $db = Database::getInstance();
        $userId = current_user_id();
        $queued = 0;

        // Find all active finished goods with a current formula and a published SDS
        $finishedGoods = $db->fetchAll(
            "SELECT DISTINCT fg.id, fg.product_code, fg.updated_at AS fg_updated_at,
                    svmax.last_published
             FROM finished_goods fg
             INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
             LEFT JOIN (
                 SELECT finished_good_id, MAX(published_at) AS last_published
                 FROM sds_versions
                 WHERE status = 'published' AND is_deleted = 0 AND alias_id IS NULL
                 GROUP BY finished_good_id
             ) svmax ON svmax.finished_good_id = fg.id
             WHERE fg.is_active = 1
             ORDER BY fg.product_code ASC"
        );

        // Global hazard rules (2026-12-22, migration 078): the last check, for
        // a product nothing else queued: its current version carries another
        // rule outcome than the active rules give it now. null = nothing to
        // check (no rule and no recorded rule outcome, or before 078).
        $ruleCtx = null;
        $ruleFgs = [];
        $ruleVer = [];
        try {
            if (\SDS\Services\GlobalHazardRuleStore::available($db)) {
                // Current version as bulk publish reads it (configured languages), for the products scanned.
                $ruleVer = array_intersect_key(
                    \SDS\Services\GlobalHazardRuleState::currentBaseVersions($db, (array) App::config('sds.supported_languages', ['en', 'es', 'fr', 'de'])),
                    array_flip(array_map(static fn (array $f): int => (int) $f['id'], $finishedGoods))
                );
                $ruleCtx = \SDS\Services\GlobalHazardRuleStaleness::context(
                    $db,
                    $ruleVer,
                    \SDS\Services\GlobalHazardRuleStaleness::REFRESH_PER_RUN,
                    \SDS\Services\GlobalHazardRuleStaleness::refreshDeadline()
                );
            }
            if ($ruleCtx !== null && !isset($ruleCtx['halted'])) {
                foreach ($db->fetchAll('SELECT id, product_code, description, hazard_override_mode, hazard_override_json FROM finished_goods WHERE is_active = 1') as $f) {
                    $ruleFgs[(int) $f['id']] = $f;
                }
            }
        } catch (\Throwable $e) {
            error_log('SDSUpdateController::scan: global hazard rules: ' . $e->getMessage());
            $ruleCtx = null;
        }

        foreach ($finishedGoods as $fg) {
            $fgId = (int) $fg['id'];
            $lastPublished = $fg['last_published'];
            $queuedBefore  = $queued;

            // Skip FGs that have never been published (they don't need "updating")
            if ($lastPublished === null) {
                continue;
            }

            // Skip if this FG already has a pending queue item
            $existing = $db->fetch(
                "SELECT id FROM sds_update_queue WHERE finished_good_id = ? AND status = 'pending'",
                [$fgId]
            );
            if ($existing) {
                continue;
            }

            // Audit #58 — product-level edits (SDS text, hazard override, printed
            // finished-good columns) move finished_goods.updated_at.
            if (!empty($fg['fg_updated_at']) && $fg['fg_updated_at'] > $lastPublished) {
                $db->insert('sds_update_queue', [
                    'finished_good_id' => $fgId,
                    'reason'           => 'Product data or SDS text edited on ' . \SDS\Services\PublishClock::display($fg['fg_updated_at'], 'm/d/Y H:i'),
                    'source_type'      => 'finished_good',
                    'source_id'        => $fgId,
                    'queued_by'        => $userId,
                ]);
                $queued++;
                continue;
            }

            // Check if any raw material in the current formula was updated
            // after the last SDS publish date
            $staleRMs = $db->fetchAll(
                "SELECT DISTINCT rm.id, rm.internal_code, rm.updated_at
                 FROM formula_lines fl
                 JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1 AND f.finished_good_id = ?
                 JOIN raw_materials rm ON rm.id = fl.raw_material_id
                 WHERE rm.updated_at > ?",
                [$fgId, $lastPublished]
            );

            foreach ($staleRMs as $rm) {
                $db->insert('sds_update_queue', [
                    'finished_good_id' => $fgId,
                    'reason'           => 'Raw material ' . $rm['internal_code'] . ' updated on ' . $rm['updated_at'],
                    'source_type'      => 'raw_material',
                    'source_id'        => (int) $rm['id'],
                    'queued_by'        => $userId,
                ]);
                $queued++;
            }

            // Also check for constituent-level changes via the raw_material_constituents table
            // (constituents don't have updated_at, so we check the RM's updated_at which
            //  is bumped when constituents are saved via saveConstituents)
            // This is already covered by the RM check above since saveConstituents
            // triggers an RM updated_at change. But let's also check for formula
            // version changes (new formula created after last publish).
            if (empty($staleRMs)) {
                $formulaChange = $db->fetch(
                    "SELECT f.id, f.version, f.created_at
                     FROM formulas f
                     WHERE f.finished_good_id = ? AND f.is_current = 1 AND f.created_at > ?",
                    [$fgId, $lastPublished]
                );

                if ($formulaChange) {
                    $db->insert('sds_update_queue', [
                        'finished_good_id' => $fgId,
                        'reason'           => 'Formula updated to v' . $formulaChange['version'] . ' on ' . $formulaChange['created_at'],
                        'source_type'      => 'raw_material',
                        'source_id'        => null,
                        'queued_by'        => $userId,
                    ]);
                    $queued++;
                } else {
                    // Check if any upstream finished good component has changes
                    $fgCompLines = $db->fetchAll(
                        "SELECT fl.finished_good_component_id
                         FROM formula_lines fl
                         JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1 AND f.finished_good_id = ?
                         WHERE fl.finished_good_component_id IS NOT NULL",
                        [$fgId]
                    );

                    foreach ($fgCompLines as $compLine) {
                        $reason = $this->hasUpstreamChanges(
                            $db,
                            (int) $compLine['finished_good_component_id'],
                            $lastPublished
                        );
                        if ($reason !== null) {
                            $db->insert('sds_update_queue', [
                                'finished_good_id' => $fgId,
                                'reason'           => $reason,
                                'source_type'      => 'finished_good',
                                'source_id'        => (int) $compLine['finished_good_component_id'],
                                'queued_by'        => $userId,
                            ]);
                            $queued++;
                            break;
                        }
                    }
                }
            }

            // Global hazard rules (migration 078): only when nothing above
            // queued it. The reason starts with GlobalHazardRuleStaleness::
            // QUEUE_REASON_PREFIX, so index() completes the row once it no
            // longer applies.
            if ($ruleCtx !== null && $queued === $queuedBefore && isset($ruleFgs[$fgId])) {
                $change = \SDS\Services\GlobalHazardRuleStaleness::decide(
                    $ruleCtx,
                    $ruleFgs[$fgId] + ['printed_code' => sds_pack_code((string) $ruleFgs[$fgId]['product_code'])],
                    (int) ($ruleVer[$fgId] ?? 0)
                );
                if ($change !== null) {
                    $db->insert('sds_update_queue', [
                        'finished_good_id' => $fgId,
                        'reason'           => mb_substr($change['reason'], 0, 500),   // VARCHAR(500)
                        'source_type'      => 'finished_good',
                        'source_id'        => $fgId,
                        'queued_by'        => $userId,
                    ]);
                    $queued++;
                }
            }
        }

        AuditService::log('sds_update_queue', '0', 'scan', [
            'items_queued' => $queued,
        ]);

        if ($queued > 0) {
            $_SESSION['_flash']['success'] = "Scan complete: {$queued} finished good(s) queued for SDS update.";
        } else {
            $_SESSION['_flash']['success'] = 'Scan complete: all published SDS documents are up to date.';
        }

        redirect('/sds-updates');
    }

    /**
     * POST /sds-updates/republish — Republish SDS for selected finished goods.
     *
     * Regenerates standard SDS (all languages) + alias SDSs for each
     * selected finished good, then marks queue items as completed.
     */
    public function republish(): void
    {
        if (!can_edit('sds_updates')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/sds-updates');
        }

        CSRF::validateRequest();

        $fgIds = $_POST['fg_ids'] ?? [];
        if (!is_array($fgIds) || empty($fgIds)) {
            $_SESSION['_flash']['error'] = 'No products selected.';
            redirect('/sds-updates');
        }

        $db = Database::getInstance();
        $languages = App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']);
        $userId = current_user_id();
        $publishedCount = 0;
        $failedCount = 0;
        $errors = [];
        $publisher = new \SDS\Services\PrivateLabelPublisher();
        $plPublished = 0;
        $plWarnings = [];
        $aliasFailed = [];   // AliasPublisher::unwrittenGroup() entries of every product (2026-12-22)
        $aliasErrors = [];   // products whose aliases could not be read at all
        $relisted    = [];   // product codes listed again for their alias SDSs (aliasReminder())
        $blockCache  = null; // BulkPublishController::aliasCatchUpBlock()'s lists, read once

        // Audit #2 — every standard SDS prints the company emergency phone.
        $phoneError = \SDS\Services\SDSReadinessService::companyEmergencyPhoneErrorFromDb($db);
        if ($phoneError !== null) {
            // Audit #68 — private-label documents print the manufacturer's own
            // number; the PL-only button is not gated on the company phone.
            $_SESSION['_flash']['error'] = $phoneError
                . ' Private label SDSs print the manufacturer\'s own emergency number: "Republish Private Labels Only" still regenerates them.';
            redirect('/sds-updates');
        }

        foreach ($fgIds as $fgId) {
            $fgId = (int) $fgId;
            $fg = \SDS\Models\FinishedGood::findById($fgId);
            if ($fg === null) {
                continue;
            }
            // Audit #69 — an inactive product is not published on any path.
            $inactiveError = \SDS\Services\SDSReadinessService::inactiveFinishedGoodError($fg);
            if ($inactiveError !== null) {
                $failedCount++;
                $errors[] = $fg['product_code'] . ': ' . $inactiveError;
                continue;
            }

            try {
                $generator = new SDSGenerator();
                $baseData = $generator->computeBase($fgId);
                // Audit #13 / decision Q4: same gate as SDSController::publish; lands in $errors[] via the catch below.
                $tsProp65Error = \SDS\Services\SDSReadinessService::tradeSecretProp65Error($baseData['prop65Result'] ?? []);
                if ($tsProp65Error !== null) {
                    throw new \RuntimeException($tsProp65Error);
                }

                // Determine next version BEFORE rendering so the PDFs are
                // named {code}_v{n}[_{lang}].pdf (meta.sds_version); the
                // inserts below use the same number.
                $lastVersion = $db->fetch(
                    "SELECT MAX(version) AS max_ver FROM sds_versions WHERE finished_good_id = ? AND alias_id IS NULL",
                    [$fgId]
                );
                $nextVersion = ((int) ($lastVersion['max_ver'] ?? 0)) + 1;

                // Generate all languages
                $effectiveDate = \SDS\Services\PublishClock::todayLocal();
                $langData = [];
                foreach ($languages as $lang) {
                    $langData[$lang] = $generator->generateFromBase($baseData, $lang);
                    // Same gates and order as SDSController::publish: Q11/#28 missing
                    // hazard data, then #27 transport. A block lands in $errors[] via
                    // the catch below and leaves the queue row pending.
                    if ($lang === $languages[0]) {
                        $blockError = \SDS\Services\SDSReadinessService::missingHazardDataError($langData[$lang], $db);
                        if ($blockError !== null) {
                            throw new \RuntimeException($blockError);
                        }
                    }
                    // Finding #6: Section 14 overrides are stored per language, so the
                    // transport gate runs on EVERY language. No PDF is rendered yet.
                    $transportError = \SDS\Services\SDSReadinessService::transportNotDeterminedError($langData[$lang]);
                    if ($transportError !== null) {
                        throw new \RuntimeException($transportError);
                    }
                    $langData[$lang] = SDSGenerator::stampPublishedVersion($langData[$lang], $nextVersion, $effectiveDate);
                }

                // Generate PDFs in parallel
                $pdfResults = $this->generatePdfsInParallel($langData);

                $now = \SDS\Services\PublishClock::nowUtc();

                // Check every language before the first insert so a partial
                // failure leaves no orphan {code}_v{n}[_{lang}].pdf behind (the
                // retry would otherwise be handed the _2 name) and no row
                // pointing at a file we are about to remove.
                foreach ($languages as $lang) {
                    if (!($pdfResults[$lang]['ok'] ?? false)) {
                        self::unlinkRenderedPdfs($pdfResults);
                        throw new \RuntimeException(
                            'PDF failed for ' . strtoupper($lang) . ': ' . ($pdfResults[$lang]['error'] ?? 'unknown')
                        );
                    }
                }

                foreach ($languages as $lang) {
                    $relativePath = str_replace(App::basePath() . '/', '', $pdfResults[$lang]['pdf_path']);

                    $versionId = $db->insert('sds_versions', [
                        'finished_good_id' => $fgId,
                        'language'         => $lang,
                        'version'          => $nextVersion,
                        'status'           => 'published',
                        'effective_date'   => $effectiveDate,
                        'published_by'     => $userId,
                        'published_at'     => $now,
                        'snapshot_json'    => \SDS\Services\SDSGenerator::snapshotJson($langData[$lang]),
                        'pdf_path'         => $relativePath,
                        'change_summary'   => 'Republished via SDS Update Required',
                        'created_by'       => $userId,
                    ]);

                    $traceData = array_merge(
                        $langData[$lang]['hazard_result']['trace'] ?? [],
                        $langData[$lang]['voc_result']['trace'] ?? []
                    );
                    $db->insert('sds_generation_trace', [
                        'sds_version_id' => $versionId,
                        'engine_version' => \SDS\Services\HazardEngine::ENGINE_VERSION,
                        'trace_json'     => json_encode($traceData, JSON_UNESCAPED_UNICODE),
                    ]);
                }

                // Global hazard rules (2026-12-22, migration 078): what this base
                // version was generated with. A cache: never fails the republish.
                try {
                    \SDS\Services\GlobalHazardRuleState::recordPublish($db, $fgId, $nextVersion, $baseData['globalHazardRules'] ?? null);
                } catch (\Throwable $e) {
                    error_log('SDSUpdateController::republish: global hazard rule state: ' . $e->getMessage());
                }

                // Publish alias SDSs. The base is published: an alias group that
                // fails is named in a warning and the queue row is still completed
                // (2026-12-22: the next bulk publish catches the alias up). This
                // page has no review gate: a group bulk publish cannot catch up
                // yet (withBulkBlock()), or aliases not read at all, list the
                // product here again (aliasReminder(), below).
                $aliasFailedOne = [];
                $aliasErrorOne  = null;
                try {
                    $this->publishAliasSDSs($fg, $langData, $now, $db, $userId, $aliasFailedOne);
                    $aliasFailedOne = \SDS\Services\AliasPublisher::withBulkBlock($aliasFailedOne, $db, ['fg' => $fgId, 'rm' => null], $blockCache);
                    array_push($aliasFailed, ...$aliasFailedOne);
                } catch (\Throwable $aliasEx) {
                    $aliasErrorOne = $aliasEx->getMessage();
                    $aliasErrors[] = $fg['product_code'] . ': ' . $aliasErrorOne;
                }

                // Cascade to private label items (active + auto_republish)
                // from the same base data. Base + alias rows are already
                // inserted above; a private label failure is NOT an FG
                // failure — it is collected as a warning and never fails
                // or rolls back this republish.
                try {
                    $pl = $publisher->publishForFinishedGood(
                        $fgId,
                        $langData,
                        $nextVersion,
                        $userId,
                        'Republished via SDS Update Required',
                        'sds_update_republish'
                    );
                    $plPublished += (int) $pl['published'];
                    foreach ($pl['failed'] as $f) {
                        $plWarnings[] = $f;
                    }
                } catch (\Throwable $plEx) {
                    $plWarnings[] = $fg['product_code'] . ': ' . $plEx->getMessage();
                }

                AuditService::log('sds_version', (string) $fgId, 'republish_update', [
                    'version' => $nextVersion,
                    'trigger' => 'sds_update_queue',
                ]);

                $publishedCount++;

                // Mark queue items as completed for this FG. Inside the try
                // so a failed republish leaves the queue row pending instead
                // of silently clearing it.
                $db->query(
                    "UPDATE sds_update_queue SET status = 'completed', resolved_by = ?, resolved_at = NOW()
                     WHERE finished_good_id = ? AND status = 'pending'",
                    [$userId, $fgId]
                );

                // Alias SDSs nothing else will publish (2026-12-22): the product is
                // listed again with its own reason, which index() never completes
                // (not a global hazard rule row), until it is republished here.
                $reminder = self::aliasReminder($aliasFailedOne, $aliasErrorOne, $languages);
                if ($reminder !== null) {
                    try {
                        $db->insert('sds_update_queue', [
                            'finished_good_id' => $fgId,
                            'reason'           => mb_substr($reminder, 0, 500),   // VARCHAR(500)
                            'source_type'      => 'finished_good',
                            'source_id'        => $fgId,
                            'queued_by'        => $userId,
                        ]);
                        $relisted[] = (string) $fg['product_code'];
                    } catch (\Throwable $qEx) {
                        error_log('SDSUpdateController::republish: alias reminder: ' . $qEx->getMessage());
                    }
                }
            } catch (\Throwable $e) {
                $failedCount++;
                $errors[] = $fg['product_code'] . ': ' . $e->getMessage();
            }
        }

        $msg = "{$publishedCount} product(s) republished successfully.";
        if ($plPublished > 0) {
            $msg .= " (+ {$plPublished} private label SDS)";
        }
        if ($failedCount > 0) {
            $msg .= " {$failedCount} failed: " . implode('; ', $errors);
            $_SESSION['_flash']['error'] = $msg;
        } else {
            $_SESSION['_flash']['success'] = $msg;
        }
        $warnings = [];
        if (!empty($plWarnings)) {
            $warnings[] = 'Private label SDS not regenerated: ' . implode('; ', $plWarnings);
        }
        $aliasWarning = self::aliasWarning($aliasFailed, $aliasErrors, $languages, $relisted);
        if ($aliasWarning !== null) {
            $warnings[] = $aliasWarning;
        }
        if ($warnings !== []) {
            $_SESSION['_flash']['warning'] = implode(' ', $warnings);
        }

        redirect('/sds-updates');
    }

    /**
     * Pure (owner, 2026-12-22): the warning for alias SDSs "Republish
     * Selected" did not write (AliasPublisher::notPublishedWarning()) and
     * for products whose aliases could not be read ($errors), saying that
     * their queue rows were still completed, or which products are listed
     * here again ($relisted: aliasReminder()); null when there are none.
     *
     * @param list<array{code: string, languages: list<string>, bulk: bool, blocked?: string}> $failed
     * @param list<string> $errors "CODE: message"
     * @param list<string> $languages
     * @param list<string> $relisted product codes
     */
    public static function aliasWarning(array $failed, array $errors, array $languages, array $relisted = []): ?string
    {
        $parts = [];
        $text  = \SDS\Services\AliasPublisher::notPublishedWarning($failed, $languages);
        if ($text !== null) {
            $parts[] = $text;
        }
        if ($errors !== []) {
            $parts[] = 'Alias SDSs were not published for ' . rtrim(implode('; ', $errors), '. ') . '. Republish the product to write them.';
        }
        if ($parts === []) {
            return null;
        }
        $parts[] = $relisted === []
            ? 'Their products were still marked done here: their base SDS is published.'
            : 'Their base SDS is published. Listed here again until their alias SDSs are published: ' . implode(', ', $relisted) . '.';
        return implode(' ', $parts);
    }

    /**
     * Pure (owner, 2026-12-22): the reason one product is listed here again
     * after "Republish Selected" published its base SDS, or null. Alias SDSs
     * bulk publish cannot catch up yet ('blocked' entries: AliasPublisher::
     * withBulkBlock(), e.g. a raw material not reviewed; this page has no
     * review gate) or aliases that could not be read at all ($error) are
     * published by nothing else. Without this row the reminder would be lost:
     * the product's queue rows are completed, and index() completes a global
     * hazard rule row once the base SDS carries the rule.
     *
     * @param list<array{code: string, languages: list<string>, bulk: bool, blocked?: string}> $failed one product's entries
     * @param list<string> $languages
     */
    public static function aliasReminder(array $failed, ?string $error, array $languages): ?string
    {
        if ($error !== null) {
            return 'Alias SDSs were not published: ' . rtrim($error, '. ') . '. Republish the product to write them.';
        }
        return \SDS\Services\AliasPublisher::notPublishedWarning(
            array_values(array_filter($failed, static fn (array $g): bool => !empty($g['bulk']) && isset($g['blocked']))),
            $languages
        );
    }

    /**
     * POST /sds-updates/republish-private-label — "Republish Private Labels Only".
     *
     * Re-brand path: regenerates the private label documents (active +
     * auto_republish items) of the selected finished goods from live data
     * WITHOUT publishing a new base SDS version. "Republish Selected"
     * already cascades to private labels; this exists for e.g. a
     * manufacturer address/logo change. Touches neither sds_versions nor
     * the update queue.
     */
    public function republishPrivateLabel(): void
    {
        if (!can_edit('sds_updates')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/sds-updates');
        }

        CSRF::validateRequest();

        $fgIds = $_POST['fg_ids'] ?? [];
        if (!is_array($fgIds) || empty($fgIds)) {
            $_SESSION['_flash']['error'] = 'No products selected.';
            redirect('/sds-updates');
        }

        $userId = current_user_id();

        // Collect every active, auto-republish private label item of the
        // selected finished goods. republishItems() groups them by FG so the
        // base SDS data is computed once per FG, refuses FGs with no
        // published base SDS, and publishes all-or-nothing per item.
        $itemIds = [];
        foreach ($fgIds as $fgId) {
            $fgId = (int) $fgId;
            if ($fgId <= 0) {
                continue;
            }
            foreach (\SDS\Models\PrivateLabelItem::forFinishedGood($fgId, true) as $pli) {
                $itemIds[] = (int) $pli['id'];
            }
        }
        $itemIds = array_values(array_unique($itemIds));

        if (empty($itemIds)) {
            $_SESSION['_flash']['warning'] = 'No active private label items are linked to the selected product(s).';
            redirect('/sds-updates');
        }

        $result = (new \SDS\Services\PrivateLabelPublisher())->republishItems(
            $itemIds,
            $userId,
            'Private label republished (re-brand) via SDS Update Required',
            'sds_update_pl_only'
        );

        $published = (int) ($result['published'] ?? 0);
        $failed    = $result['failed'] ?? [];
        $skipped   = $result['skipped'] ?? [];

        $msg = "{$published} private label SDS republished.";
        if (!empty($skipped)) {
            $msg .= ' Skipped: ' . implode('; ', $skipped) . '.';
        }
        if (!empty($failed)) {
            $msg .= ' Failed: ' . implode('; ', $failed);
            $_SESSION['_flash']['error'] = $msg;
        } elseif ($published === 0) {
            $_SESSION['_flash']['warning'] = $msg;
        } else {
            $_SESSION['_flash']['success'] = $msg;
        }

        redirect('/sds-updates');
    }

    /**
     * POST /sds-updates/dismiss — Dismiss selected queue items without republishing.
     */
    public function dismiss(): void
    {
        if (!can_edit('sds_updates')) {
            $_SESSION['_flash']['error'] = 'Permission denied.';
            redirect('/sds-updates');
        }

        CSRF::validateRequest();

        $fgIds = $_POST['fg_ids'] ?? [];
        if (!is_array($fgIds) || empty($fgIds)) {
            $_SESSION['_flash']['error'] = 'No products selected.';
            redirect('/sds-updates');
        }

        $db = Database::getInstance();
        $userId = current_user_id();
        $dismissed = 0;

        foreach ($fgIds as $fgId) {
            $fgId = (int) $fgId;
            $affected = $db->query(
                "UPDATE sds_update_queue SET status = 'dismissed', resolved_by = ?, resolved_at = NOW()
                 WHERE finished_good_id = ? AND status = 'pending'",
                [$userId, $fgId]
            );
            $dismissed++;
        }

        AuditService::log('sds_update_queue', '0', 'dismiss', [
            'dismissed_fg_count' => $dismissed,
        ]);

        $_SESSION['_flash']['success'] = "{$dismissed} product(s) dismissed from update queue.";
        redirect('/sds-updates');
    }

    /* ------------------------------------------------------------------
     *  Private helpers
     * ----------------------------------------------------------------*/

    /**
     * Recursively check if an upstream finished good component has had
     * formula or raw material changes since $since. Walks the full
     * dependency tree so transitive changes (A→B→C) are detected.
     *
     * @return string|null  Human-readable reason, or null if no changes.
     */
    private function hasUpstreamChanges(
        Database $db,
        int $fgId,
        string $since,
        array $visited = []
    ): ?string {
        if (in_array($fgId, $visited, true)) {
            return null;
        }
        $visited[] = $fgId;

        $formula = $db->fetch(
            "SELECT id, version, created_at FROM formulas WHERE finished_good_id = ? AND is_current = 1",
            [$fgId]
        );
        if (!$formula) {
            return null;
        }

        $fgCode = $db->fetch("SELECT product_code FROM finished_goods WHERE id = ?", [$fgId]);
        $code = $fgCode['product_code'] ?? (string) $fgId;

        if ($formula['created_at'] > $since) {
            return 'Component ' . $code . ' formula updated to v' . $formula['version'];
        }

        $staleRM = $db->fetch(
            "SELECT rm.internal_code
             FROM formula_lines fl
             JOIN raw_materials rm ON rm.id = fl.raw_material_id
             WHERE fl.formula_id = ? AND fl.raw_material_id IS NOT NULL AND rm.updated_at > ?
             LIMIT 1",
            [(int) $formula['id'], $since]
        );
        if ($staleRM) {
            return 'Component ' . $code . ': raw material ' . $staleRM['internal_code'] . ' updated';
        }

        $fgComps = $db->fetchAll(
            "SELECT finished_good_component_id
             FROM formula_lines
             WHERE formula_id = ? AND finished_good_component_id IS NOT NULL",
            [(int) $formula['id']]
        );

        foreach ($fgComps as $comp) {
            $reason = $this->hasUpstreamChanges(
                $db,
                (int) $comp['finished_good_component_id'],
                $since,
                $visited
            );
            if ($reason !== null) {
                return $reason . ' (via ' . $code . ')';
            }
        }

        return null;
    }

    /**
     * Publish alias SDSs for a finished good (same logic as SDSController).
     *
     * Owner, 2026-12-22: one alias group's failure (a PDF, an error) no
     * longer stops the other groups or hides. $failed receives one
     * AliasPublisher::unwrittenGroup() entry per group with languages not
     * written; republish() warns. The languages that rendered are written,
     * as before.
     */
    private function publishAliasSDSs(
        array $fg,
        array $langData,
        string $now,
        Database $db,
        ?int $userId,
        ?array &$failed = null
    ): void {
        $failed  = [];
        $aliases = self::deduplicateAliasesByBaseCode($db->fetchAll(
            "SELECT id, customer_code, description, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code",
            [$fg['product_code']]
        ));

        if (empty($aliases)) {
            return;
        }

        foreach ($aliases as $alias) {
            $next       = null;
            $pdfResults = [];
            $written    = [];   // language => true once its sds_versions row is in
            try {
                // Alias version BEFORE rendering so the PDFs are named
                // {alias_code}_v{n}[_{lang}].pdf (meta.sds_version): the group's
                // next number, under the group's sheet owner
                // (AliasPublisher::nextWrite(), as every alias publisher).
                $next        = \SDS\Services\AliasPublisher::nextWrite($alias, $db);
                $nextVersion = $next['version'];
                $effectiveDate = \SDS\Services\PublishClock::localDateOfUtc($now);

                $aliasLangData = [];
                foreach ($langData as $lang => $sdsData) {
                    $aliasLangData[$lang] = SDSGenerator::createAliasVariant(
                        $sdsData,
                        $alias['customer_code'],
                        $alias['description']
                    );
                    $aliasLangData[$lang] = SDSGenerator::stampPublishedVersion($aliasLangData[$lang], $nextVersion, $effectiveDate);
                }

                $pdfResults = $this->generatePdfsInParallel($aliasLangData);

                foreach ($aliasLangData as $lang => $aliasSds) {
                    if (!($pdfResults[$lang]['ok'] ?? false)) {
                        continue;   // not written: in $failed below
                    }

                    $relativePath = str_replace(App::basePath() . '/', '', $pdfResults[$lang]['pdf_path']);

                    $versionId = $db->insert('sds_versions', [
                        'finished_good_id' => (int) $fg['id'],
                        'alias_id'         => $next['alias_id'],
                        'language'         => $lang,
                        'version'          => $nextVersion,
                        'status'           => 'published',
                        'effective_date'   => $effectiveDate,
                        'published_by'     => $userId,
                        'published_at'     => $now,
                        'snapshot_json'    => \SDS\Services\SDSGenerator::snapshotJson($aliasSds),
                        'pdf_path'         => $relativePath,
                        'change_summary'   => 'Republished via SDS Update Required (alias)',
                        'created_by'       => $userId,
                    ]);
                    $written[$lang] = true;

                    $traceData = array_merge(
                        $aliasSds['hazard_result']['trace'] ?? [],
                        $aliasSds['voc_result']['trace'] ?? []
                    );
                    $db->insert('sds_generation_trace', [
                        'sds_version_id' => $versionId,
                        'engine_version' => \SDS\Services\HazardEngine::ENGINE_VERSION,
                        'trace_json'     => json_encode($traceData, JSON_UNESCAPED_UNICODE),
                    ]);
                }
            } catch (\Throwable $e) {
                error_log('SDSUpdateController::publishAliasSDSs: ' . (string) $alias['customer_code'] . ': ' . $e->getMessage());
                // PDFs rendered but not written: removed, so the next publish of that number gets the canonical name.
                self::unlinkRenderedPdfs(array_diff_key($pdfResults, $written));
            }
            $missing = array_values(array_diff(array_keys($langData), array_keys($written)));
            if ($missing !== []) {
                $failed[] = \SDS\Services\AliasPublisher::unwrittenGroup($alias, $missing, $written !== [], $next['ids'] ?? null, $db, ['fg' => (int) $fg['id'], 'rm' => null]);
            }
        }
    }

    /**
     * Delete the PDFs of a partially failed parallel render so the canonical
     * {code}_v{n}[_{lang}].pdf names are free for the retry. Mirrors
     * PrivateLabelPublisher::unlinkAll(); iterates every result, not only the
     * languages checked so far, since later languages may have succeeded.
     *
     * @param array<string,array> $pdfResults  Output of generatePdfsInParallel()
     */
    private static function unlinkRenderedPdfs(array $pdfResults): void
    {
        foreach ($pdfResults as $r) {
            $p = $r['pdf_path'] ?? '';
            if (($r['ok'] ?? false) && is_string($p) && $p !== '' && file_exists($p)) {
                @unlink($p);
            }
        }
    }

    /**
     * Spawn parallel child processes to render PDFs via TCPDF.
     * Same pattern as SDSController / PrivateLabelController.
     */
    private function generatePdfsInParallel(array $langData): array
    {
        $basePath     = App::basePath();
        $workerScript = $basePath . '/scripts/pdf-worker.php';
        $tmpDir       = $basePath . '/storage/temp';
        if (!is_dir($tmpDir)) {
            mkdir($tmpDir, 0755, true);
        }

        $phpBin    = php_cli_binary();
        $processes = [];
        $tempFiles = [];

        foreach ($langData as $lang => $sdsData) {
            $inputFile  = $tmpDir . '/upd_input_' . $lang . '_' . bin2hex(random_bytes(4)) . '.json';
            $resultFile = $tmpDir . '/upd_result_' . $lang . '_' . bin2hex(random_bytes(4)) . '.json';

            file_put_contents($inputFile, json_encode($sdsData, JSON_UNESCAPED_UNICODE));

            $cmd = sprintf(
                '%s %s %s %s',
                escapeshellarg($phpBin),
                escapeshellarg($workerScript),
                escapeshellarg($inputFile),
                escapeshellarg($resultFile)
            );

            $proc = proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            fclose($pipes[0]);

            $processes[$lang] = [
                'proc'       => $proc,
                'pipes'      => $pipes,
                'resultFile' => $resultFile,
            ];
            $tempFiles[] = $inputFile;
            $tempFiles[] = $resultFile;
        }

        $results = [];
        foreach ($processes as $lang => $info) {
            $stderr = stream_get_contents($info['pipes'][2]);
            fclose($info['pipes'][1]);
            fclose($info['pipes'][2]);
            $exitCode = proc_close($info['proc']);

            if (file_exists($info['resultFile'])) {
                $result = json_decode(file_get_contents($info['resultFile']), true);
                if (is_array($result)) {
                    $results[$lang] = $result;
                } else {
                    $results[$lang] = ['ok' => false, 'error' => 'Invalid result from PDF worker'];
                }
            } else {
                $errMsg = trim($stderr) ?: 'PDF worker exited with code ' . $exitCode;
                $results[$lang] = ['ok' => false, 'error' => $errMsg];
            }
        }

        foreach ($tempFiles as $f) {
            @unlink($f);
        }

        return $results;
    }

    /** One row per alias group, customer_code = the code its sheet prints (AliasPublisher::dedupeRows()). */
    private static function deduplicateAliasesByBaseCode(array $rows): array
    {
        return \SDS\Services\AliasPublisher::dedupeRows($rows);
    }
}
