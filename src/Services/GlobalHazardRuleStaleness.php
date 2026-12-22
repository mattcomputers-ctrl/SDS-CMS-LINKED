<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;

/**
 * Global hazard rules (2026-12-22, migration 078), part 2: which published
 * finished goods carry a different rule outcome than the active rules give
 * them now.
 *
 * A product's current base version was recorded with its H codes before any
 * rule and its outcome signature (GlobalHazardRuleState). decide() replays
 * the active rules on those codes (GlobalHazardRules::evaluate(), with the
 * product's live code, description and hazard override mode) and compares
 * signatures: added classes and, for an upgrade (owner decision D4), the
 * less severe codes it removed. Only a product whose PRINTED outcome differs
 * is republished: renaming a rule, editing its notes, toggling it before a
 * run or two rules adding the same class change nothing, and
 * finished_goods.updated_at is never touched.
 *
 * Users: Bulk SDS Publish's planner (BulkPublishController::
 * computeEligibleFinishedGoods(), full mode only: send holds, TSCA and the
 * 2am lists never see rules), SDS Update Required (scan rows and their
 * auto-resolve, resolveQueueRows()). Unknown is never "changed": a product
 * whose state is not known for its current version is left alone (and
 * counted as not checked / could not be checked).
 */
final class GlobalHazardRuleStaleness
{
    /** Snapshots the planner reads per run for products not recorded yet (self-healing; normally none). */
    public const REFRESH_PER_RUN = 300;

    /** Every SDS Update Required row this check queues starts with this (resolveQueueRows()). */
    public const QUEUE_REASON_PREFIX = 'Global hazard rule';

    /** decide() 'reason' of a changed outcome: this, then GlobalHazardRules::describeChange(). */
    public const REASON_PREFIX = 'Global hazard rule change: ';

    /** decide() 'reason' of a version whose languages carry different outcomes. */
    public const MIXED_REASON = 'Global hazard rules: its languages carry different rule results (a rule changed during a run)';

    /**
     * Built once per planner run (or page). null = nothing to check: before
     * migration 078, rules suspended for tests, or no active rule and no
     * recorded outcome with a rule in it ($evenWithoutRules: build it anyway,
     * for resolving queue rows). ['halted' => reason] = an active rule cannot
     * run (or the state cannot be read): no rule decision is made, and
     * finished-good generation fails closed anyway.
     *
     * Otherwise: the active rules, the state map (finished goods with no row
     * for their current version are read back from their snapshots first, up
     * to $refreshLimit, never-recorded ones first), 'unchecked' (still not
     * known), 'unreadable' (known to be unreadable for the current version),
     * and slots the planner fills ('failures', 'retry').
     *
     * $rules: these rules instead of the active ones (the preview of corrected
     * edits to an active rule that cannot run, GlobalHazardRulePreview::build()).
     *
     * @param array<int,int> $currentVersionByFg finished good id => current base version (> 0)
     */
    public static function context(Database $db, array $currentVersionByFg, int $refreshLimit = self::REFRESH_PER_RUN, ?float $deadline = null, bool $evenWithoutRules = false, ?array $rules = null): ?array
    {
        if (GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
            return null;
        }
        if ($rules === null) {
            try {
                $rules = GlobalHazardRuleStore::activeRules($db);
            } catch (GlobalHazardRuleException $e) {
                return ['halted' => $e->getMessage()];
            }
        }
        $rules = array_values($rules);
        try {
            if ($rules === [] && !$evenWithoutRules && $db->fetch(
                'SELECT 1 AS x FROM `' . GlobalHazardRuleStore::STATE_TABLE . "` WHERE signature <> '' OR mixed = 1 LIMIT 1"
            ) === null) {
                return null;
            }
            $state = GlobalHazardRuleState::loadAll($db);
            $need  = self::needList($state, $currentVersionByFg);
            if ($refreshLimit > 0 && $need !== []) {
                GlobalHazardRuleState::refreshFromSnapshots($db, $need, $refreshLimit, $deadline);
                $state = GlobalHazardRuleState::loadAll($db);
                $need  = self::needList($state, $currentVersionByFg);
            }
        } catch (\Throwable $e) {
            return ['halted' => 'Global hazard rule state could not be read (' . $e->getMessage() . '). No product is republished for a rule until it can be read.'];
        }
        $unreadable = 0;
        foreach ($currentVersionByFg as $fgId => $v) {
            $s = $state[(int) $fgId] ?? null;
            if ($s !== null && $s['version'] === (int) $v && $s['pre_codes'] === null) {
                $unreadable++;
            }
        }
        $byId = [];
        foreach ($rules as $r) {
            $byId[(int) $r['id']] = $r;
        }
        return [
            'rules'       => $rules,
            'rules_by_id' => $byId,
            'state'       => $state,
            'unchecked'   => count($need),
            'unreadable'  => $unreadable,
            'failures'    => null,   // the planner loads recentPublishFailures() lazily
            'retry'       => [],
        ];
    }

    /**
     * Pure: the finished goods whose state is not known for their current
     * version (finished good id => version), never-recorded ones first, then
     * those recorded for another version, each by id. A row for the current
     * version is never in it, an 'unreadable' one included, so unreadable
     * products cannot starve the refresh window.
     *
     * @param array<int,int> $currentVersionByFg
     * @return array<int,int>
     */
    public static function needList(array $state, array $currentVersionByFg): array
    {
        $none  = [];
        $other = [];
        foreach ($currentVersionByFg as $fgId => $v) {
            $fgId = (int) $fgId;
            $v    = (int) $v;
            if ($v <= 0) {
                continue;
            }
            $s = $state[$fgId] ?? null;
            if ($s === null) {
                $none[$fgId] = $v;
            } elseif ((int) $s['version'] !== $v) {
                $other[$fgId] = $v;
            }
        }
        ksort($none);
        ksort($other);
        return $none + $other;
    }

    /**
     * Pure: the change for one finished good, or null (no change, or unknown:
     * halted, no state for its current version, codes unreadable).
     * $fg: id, product_code, printed_code (the code the sheet prints; the
     * listed code when missing), description, hazard_override_mode,
     * hazard_override_json.
     *
     * @return array{published:string, current:?string, mixed:bool, change:string, reason:string, rules:string[]}|null
     */
    public static function decide(array $ctx, array $fg, int $currentVersion): ?array
    {
        if (isset($ctx['halted']) || $currentVersion <= 0) {
            return null;
        }
        $s = $ctx['state'][(int) ($fg['id'] ?? 0)] ?? null;
        if ($s === null || (int) $s['version'] !== $currentVersion || $s['pre_codes'] === null) {
            return null;
        }
        if (!empty($s['mixed'])) {
            return [
                'published' => (string) $s['signature'], 'current' => null, 'mixed' => true,
                'change'    => GlobalHazardRules::MIXED_CHANGE_TEXT,
                'reason'    => self::MIXED_REASON,
                'rules'     => [],
            ];
        }
        $rules = array_values((array) ($ctx['rules'] ?? []));
        $code  = (string) ($fg['product_code'] ?? '');
        $eval  = GlobalHazardRules::evaluate(
            GlobalHazardRules::subject($code, (string) ($fg['printed_code'] ?? $code), (string) ($fg['description'] ?? '')),
            $s['pre_codes'],
            SDSGenerator::effectiveOverrideMode($fg),
            $rules
        );
        $current = GlobalHazardRules::signature($eval);
        if ($current === (string) $s['signature']) {
            return null;
        }
        $change = GlobalHazardRules::describeChange((string) $s['signature'], $current);
        $publishedKeys = GlobalHazardRules::parseSignature((string) $s['signature'])['add'];
        $names = [];
        foreach ($eval['rules'] as $i => $res) {
            $rule = $rules[$i] ?? null;
            if ($res['result'] === GlobalHazardRules::RESULT_APPLIED || in_array((string) ($rule['classification_key'] ?? ''), $publishedKeys, true)) {
                $names[] = (string) $res['name'];
            }
        }
        return [
            'published' => (string) $s['signature'],
            'current'   => $current,
            'mixed'     => false,
            'change'    => $change,
            'reason'    => self::REASON_PREFIX . $change,
            'rules'     => array_values(array_unique($names)),
        ];
    }

    /**
     * Pure (the bulk publish worker, scripts/publish-worker.php
     * ruleChangeGone()): whether a work item planned for a rule change no
     * longer needs its new version. $item: 'hazard_rules' and
     * 'rule_from_version' (the current version the planner saw,
     * BulkPublishController::buildWorkItems()); $state: the product's state
     * row now (GlobalHazardRuleState::loadOne()); $freshSignature: the
     * outcome signature of the base computed now. True only when the row is
     * still for that version, known and not mixed, and carries that very
     * outcome: a rule edited during the run took the change back. Completion
     * items (a stopped run's version) and items without the planned version
     * are always needed.
     */
    public static function ruleChangeGone(array $item, ?array $state, string $freshSignature): bool
    {
        $from = (int) ($item['rule_from_version'] ?? 0);
        if (empty($item['hazard_rules']) || !empty($item['completion']) || $from <= 0 || $state === null) {
            return false;
        }
        return (int) ($state['version'] ?? 0) === $from && empty($state['mixed']) && ($state['pre_codes'] ?? null) !== null
            && (string) ($state['signature'] ?? '') === $freshSignature;
    }

    /**
     * SDS Update Required (index()): pending rows this check queued
     * (reason starting QUEUE_REASON_PREFIX) are completed once the finished
     * good's state is known for its current version and decide() finds no
     * change (republished, or the rule reverted). Unknown leaves the row
     * pending; other reasons are never touched. Reads no snapshot. Returns
     * the rows completed.
     *
     * The other writers of SDS Update Required (scan(), ProductStaleness,
     * the transport type change, family and regulatory list bumps) add no
     * row while one is pending, so a rule row may stand for a later change
     * too: when the product changed since its last published base sheet
     * (otherChangeReason(), scan()'s checks) the row stays pending with that
     * reason (no longer a rule reason) instead of being completed.
     */
    public static function resolveQueueRows(Database $db): int
    {
        if (GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
            return 0;
        }
        $rows = $db->fetchAll(
            "SELECT id, finished_good_id FROM sds_update_queue WHERE status = 'pending' AND reason LIKE ?",
            [self::QUEUE_REASON_PREFIX . '%']
        );
        if ($rows === []) {
            return 0;
        }
        $fgIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['finished_good_id'], $rows)));
        $cur   = GlobalHazardRuleState::currentBaseVersions($db, (array) App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']), $fgIds);
        $ctx   = self::context($db, $cur, 0, null, true);
        if ($ctx === null || isset($ctx['halted'])) {
            return 0;
        }
        $fgs = [];
        foreach ($db->fetchAll(
            'SELECT id, product_code, description, hazard_override_mode, hazard_override_json FROM finished_goods WHERE id IN ('
            . implode(',', array_fill(0, count($fgIds), '?')) . ')',
            $fgIds
        ) as $f) {
            $fgs[(int) $f['id']] = $f;
        }
        $done = [];
        foreach ($rows as $r) {
            $fgId = (int) $r['finished_good_id'];
            $fg   = $fgs[$fgId] ?? null;
            $v    = $cur[$fgId] ?? 0;
            $s    = $ctx['state'][$fgId] ?? null;
            if ($fg === null || $v <= 0 || $s === null || (int) $s['version'] !== $v || $s['pre_codes'] === null) {
                continue;   // unknown: stays pending
            }
            if (self::decide($ctx, $fg + ['printed_code' => sds_pack_code((string) $fg['product_code'])], $v) === null) {
                $other = self::otherChangeReason($db, $fgId);
                if ($other !== null) {
                    // Still out of date for another reason the rule row held back: keep it listed.
                    $db->update('sds_update_queue', ['reason' => mb_substr($other, 0, 500)], "status = 'pending' AND id = ?", [(int) $r['id']]);
                    continue;
                }
                $done[] = (int) $r['id'];
            }
        }
        if ($done === []) {
            return 0;
        }
        return $db->update(
            'sds_update_queue',
            ['status' => 'completed', 'resolved_by' => null, 'resolved_at' => PublishClock::nowUtc()],
            "status = 'pending' AND id IN (" . implode(',', array_fill(0, count($done), '?')) . ')',
            $done
        );
    }

    /**
     * Why a published finished good is out of date apart from global hazard
     * rules, judged as SDS Update Required's scan judges it, against its last
     * published base sheet (MAX(published_at)): its product data or SDS text
     * edited since, its current formula newer, a raw material of it updated
     * since, or such a change in a finished good it contains (any depth).
     * null when none (or never published). Reasons as scan() words them.
     */
    public static function otherChangeReason(Database $db, int $fgId): ?string
    {
        $row = $db->fetch(
            "SELECT fg.updated_at AS fg_updated_at,
                    (SELECT MAX(sv.published_at) FROM sds_versions sv
                      WHERE sv.finished_good_id = fg.id AND sv.status = 'published' AND sv.is_deleted = 0 AND sv.alias_id IS NULL) AS last_published
               FROM finished_goods fg
              WHERE fg.id = ?",
            [$fgId]
        );
        $since = (string) ($row['last_published'] ?? '');
        if ($since === '') {
            return null;
        }
        if ((string) ($row['fg_updated_at'] ?? '') > $since) {   // UTC strings compared as stored (as scan())
            return 'Product data or SDS text edited on ' . PublishClock::display((string) $row['fg_updated_at'], 'm/d/Y H:i');
        }
        $visited = [];
        return self::formulaChangeReason($db, $fgId, $since, $visited, null);
    }

    /** otherChangeReason()'s formula part for $fgId (null $component: the product itself), each finished good once. */
    private static function formulaChangeReason(Database $db, int $fgId, string $since, array &$visited, ?string $component): ?string
    {
        if (isset($visited[$fgId])) {
            return null;
        }
        $visited[$fgId] = true;
        $f = $db->fetch('SELECT id, version, created_at FROM formulas WHERE finished_good_id = ? AND is_current = 1', [$fgId]);
        if ($f === null) {
            return null;
        }
        $prefix = $component === null ? '' : 'Component ' . $component . ': ';
        if ((string) ($f['created_at'] ?? '') > $since) {
            return $prefix . 'Formula updated to v' . (int) $f['version'] . ' on ' . (string) $f['created_at'];
        }
        $rm = $db->fetch(
            'SELECT rm.internal_code, rm.updated_at
               FROM formula_lines fl
               JOIN raw_materials rm ON rm.id = fl.raw_material_id
              WHERE fl.formula_id = ? AND rm.updated_at > ?
              ORDER BY rm.updated_at DESC
              LIMIT 1',
            [(int) $f['id'], $since]
        );
        if ($rm !== null) {
            return $prefix . 'Raw material ' . (string) $rm['internal_code'] . ' updated on ' . (string) $rm['updated_at'];
        }
        foreach ($db->fetchAll(
            'SELECT DISTINCT fl.finished_good_component_id AS id, c.product_code
               FROM formula_lines fl
               JOIN finished_goods c ON c.id = fl.finished_good_component_id
              WHERE fl.formula_id = ? AND fl.finished_good_component_id IS NOT NULL',
            [(int) $f['id']]
        ) as $c) {
            $reason = self::formulaChangeReason($db, (int) $c['id'], $since, $visited, (string) $c['product_code']);
            if ($reason !== null) {
                return $component === null ? $reason : $reason . ' (via ' . $component . ')';
            }
        }
        return null;
    }

    /**
     * When a page's snapshot reading must stop (microtime): min(20, max(5,
     * max_execution_time - 10)) seconds from now while max_execution_time is
     * set (web requests), null when it is 0 (the CLI: cron, scripts).
     */
    public static function refreshDeadline(?int $maxExecutionTime = null): ?float
    {
        $met = $maxExecutionTime ?? (int) ini_get('max_execution_time');
        if ($met <= 0) {
            return null;
        }
        return microtime(true) + (float) min(20, max(5, $met - 10));
    }
}
