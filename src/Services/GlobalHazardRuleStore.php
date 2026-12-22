<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * Global hazard rules (2026-12-22, migration 078): the database side.
 *
 * Read side (this file, part 1): available() guards every access, so code
 * deployed before migration 078 runs behaves exactly as before (no rules).
 * activeRules() is what SDS generation uses (SDSGenerator::
 * applyGlobalHazardRulesStep(), every finished-good computeBase() /
 * generate(), so aliases, private labels and labels follow). It FAILS
 * CLOSED: a rules table that exists but cannot be read, or an active rule
 * that cannot run (GlobalHazardRules::ruleProblem()), throws
 * GlobalHazardRuleException, and finished-good generation stops with that
 * message until the rule is fixed or deactivated. Only "tables missing"
 * gives no rules.
 *
 * suspendForTests(): live tests that are not about rules switch the rules
 * off for their process (activeRules() returns [] without a query), so
 * rules the owner has activated in production never change their fixtures.
 *
 * Write side (part 3, Regulatory Data > Global Hazard Rules): create() saves
 * a DRAFT (never applied), update(), setActive() (activation refuses a rule
 * that cannot run), move() (up / down, then every rule renumbered 10, 20,
 * 30, ...) and delete() (drafts only). Each runs in a transaction (its own,
 * or the caller's) and writes one audit_log row (entity global_hazard_rule,
 * actions create / update / activate / deactivate / reorder / delete) with
 * the changed columns in their stored (canonical) form, so a save that
 * changes nothing writes nothing and keeps the revision. 'revision' goes up
 * by one when what the rule does changes (classification, unless codes,
 * conditions, active, its place in the order); not for its name or notes.
 */
final class GlobalHazardRuleStore
{
    public const RULES_TABLE = 'global_hazard_rules';
    public const STATE_TABLE = 'global_hazard_rule_state';

    /** true once both tables were seen; a false answer (or an error) is asked again next time. */
    private static bool $available = false;

    private static bool $suspended = false;

    /**
     * Whether migration 078 is in (both tables exist). Only true is cached,
     * so a long-running worker started before the migration starts using
     * rules once it has run.
     */
    public static function available(Database $db): bool
    {
        if (self::$available) {
            return true;
        }
        try {
            $row = $db->fetch(
                "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('" . self::RULES_TABLE . "', '" . self::STATE_TABLE . "')"
            );
        } catch (\Throwable $e) {
            return false;
        }
        if ((int) ($row['n'] ?? 0) === 2) {
            self::$available = true;
        }
        return self::$available;
    }

    /** Forget the cached available() answer (tests). */
    public static function resetCache(): void
    {
        self::$available = false;
    }

    /**
     * Tests not about rules: no rule applies in this process (activeRules()
     * returns [] without a query; the staleness check is off as well).
     */
    public static function suspendForTests(bool $on = true): void
    {
        self::$suspended = $on;
    }

    public static function suspendedForTests(): bool
    {
        return self::$suspended;
    }

    /**
     * The active rules in evaluation order (sort_order, then id), as
     * GlobalHazardRules::ruleFromRow() reads them. [] before migration 078
     * (or while suspended for tests).
     *
     * @throws GlobalHazardRuleException when the table cannot be read or an
     *         active rule cannot run (fail closed)
     */
    public static function activeRules(Database $db): array
    {
        return self::activeRulesExcept($db, 0);
    }

    /**
     * activeRules() without the rule $exceptId (0 = none): the preview of
     * corrected edits to an active rule that cannot run (GlobalHazardRulePreview::
     * build(), MODE_SAVE) puts the edits in its place. Never used to generate.
     *
     * @throws GlobalHazardRuleException as activeRules(), for any other active rule
     */
    public static function activeRulesExcept(Database $db, int $exceptId): array
    {
        if (self::$suspended || !self::available($db)) {
            return [];
        }
        try {
            $rows = $db->fetchAll(
                'SELECT * FROM `' . self::RULES_TABLE . '` WHERE is_active = 1 ORDER BY sort_order, id'
            );
        } catch (\Throwable $e) {
            throw new GlobalHazardRuleException(
                'Global hazard rules could not be read (' . $e->getMessage() . '). Finished-good SDS generation is stopped until they can be read.',
                0,
                $e
            );
        }
        $rules = [];
        foreach ($rows as $row) {
            if ($exceptId > 0 && (int) ($row['id'] ?? 0) === $exceptId) {
                continue;
            }
            $rule = GlobalHazardRules::ruleFromRow($row);
            $problem = GlobalHazardRules::ruleProblem($rule);
            if ($problem !== null) {
                throw new GlobalHazardRuleException(self::problemMessage($rule, $problem));
            }
            $rules[] = $rule;
        }
        return $rules;
    }

    /**
     * Every rule (drafts too), in order, each with 'problem' (null when it
     * can run) and its audit columns. Never throws for an invalid rule. []
     * before migration 078.
     */
    public static function allRules(Database $db): array
    {
        if (!self::available($db)) {
            return [];
        }
        $rows = $db->fetchAll('SELECT * FROM `' . self::RULES_TABLE . '` ORDER BY sort_order, id');
        return array_map(static fn (array $r): array => self::withProblem($r), $rows);
    }

    /** One rule (allRules() shape), or null. */
    public static function find(Database $db, int $id): ?array
    {
        if ($id <= 0 || !self::available($db)) {
            return null;
        }
        $row = $db->fetch('SELECT * FROM `' . self::RULES_TABLE . '` WHERE id = ?', [$id]);
        return $row === null ? null : self::withProblem($row);
    }

    /**
     * The active rules that cannot run (rules page banner, planner halt,
     * update.sh). [] before migration 078.
     *
     * @return list<array{id:int, name:string, problem:string, message:string}>
     */
    public static function activeProblems(Database $db): array
    {
        $out = [];
        foreach (self::allRules($db) as $rule) {
            if (!empty($rule['is_active']) && $rule['problem'] !== null) {
                $out[] = [
                    'id'      => (int) $rule['id'],
                    'name'    => (string) $rule['name'],
                    'problem' => (string) $rule['problem'],
                    'message' => self::problemMessage($rule, (string) $rule['problem']),
                ];
            }
        }
        return $out;
    }

    /** "Global hazard rule #3 'Eye irritation default' cannot run: ... Fix or deactivate it on ..." */
    public static function problemMessage(array $rule, string $problem): string
    {
        return sprintf(
            "Global hazard rule #%d '%s' cannot run: %s. Fix or deactivate it on Regulatory Data > Global Hazard Rules.",
            (int) ($rule['id'] ?? 0),
            (string) ($rule['name'] ?? ''),
            $problem
        );
    }

    /* ==================================================================
     *  Write side (part 3: the rules page)
     * ================================================================*/

    /** Audit entity type of every rule change. */
    public const AUDIT_ENTITY = 'global_hazard_rule';

    /** Stored columns whose change alters what a rule does (revision + 1). Not name or notes. */
    public const REVISION_COLUMNS = ['classification_key', 'unless_codes', 'only_apply_json', 'exemptions_json', 'is_active', 'sort_order'];

    /**
     * Pure: the stored (canonical) columns of a normalised rule
     * (GlobalHazardRules::validateRule()['rule'] or ruleFromRow() shape):
     * an unchanged rule always gives the same strings.
     *
     * @return array{name:string, classification_key:string, unless_codes:string, only_apply_json:string, exemptions_json:string, sort_order:int, notes:?string}
     */
    public static function columns(array $rule): array
    {
        $notes = isset($rule['notes']) ? trim((string) $rule['notes']) : '';
        return [
            'name'               => trim((string) ($rule['name'] ?? '')),
            'classification_key' => (string) ($rule['classification_key'] ?? ''),
            'unless_codes'       => GlobalHazardRules::canonicalCodesJson((array) ($rule['unless_codes'] ?? [])),
            'only_apply_json'    => GlobalHazardRules::canonicalRowsJson((array) ($rule['only_apply'] ?? [])),
            'exemptions_json'    => GlobalHazardRules::canonicalRowsJson((array) ($rule['exemptions'] ?? [])),
            'sort_order'         => (int) ($rule['sort_order'] ?? 0),
            'notes'              => $notes === '' ? null : $notes,
        ];
    }

    /** Pure: true when a change between these column sets alters what the rule does (REVISION_COLUMNS). */
    public static function revisionChanges(array $old, array $new): bool
    {
        foreach (self::REVISION_COLUMNS as $col) {
            if (array_key_exists($col, $new) && (string) ($old[$col] ?? '') !== (string) $new[$col]) {
                return true;
            }
        }
        return false;
    }

    /**
     * Pure: a short fingerprint of a rule as stored (its columns, active flag
     * and revision). The preview page carries it, so a save or an activation
     * is refused when someone changed the rule after the preview was shown.
     */
    public static function fingerprint(array $rule): string
    {
        $cols = self::columns($rule);
        $cols['is_active'] = !empty($rule['is_active']) ? 1 : 0;
        $cols['revision']  = (int) ($rule['revision'] ?? 1);
        return substr(hash('sha256', (string) json_encode($cols, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 16);
    }

    /** The order a new rule gets when none is entered: the highest + 10 (10 for the first). */
    public static function nextSortOrder(Database $db): int
    {
        if (!self::available($db)) {
            return 10;
        }
        $row = $db->fetch('SELECT MAX(sort_order) AS m FROM `' . self::RULES_TABLE . '`');
        return $row === null || $row['m'] === null ? 10 : (int) $row['m'] + 10;
    }

    /** The names of every rule but $exceptId (name uniqueness in validateRule()). @return string[] */
    public static function otherNames(Database $db, ?int $exceptId = null): array
    {
        if (!self::available($db)) {
            return [];
        }
        $rows = $db->fetchAll('SELECT id, name FROM `' . self::RULES_TABLE . '`');
        $out = [];
        foreach ($rows as $r) {
            if ($exceptId === null || (int) $r['id'] !== $exceptId) {
                $out[] = (string) $r['name'];
            }
        }
        return $out;
    }

    /**
     * Save a new rule as a DRAFT ($rule: GlobalHazardRules::validateRule()
     * ['rule']). Drafts are never applied; activation happens on the preview
     * page (setActive()). Returns the new id.
     */
    public static function create(Database $db, array $rule, ?int $userId): int
    {
        $cols = self::columns($rule);
        return (int) self::inTransaction($db, static function () use ($db, $cols, $userId): int {
            $id = (int) $db->insert(self::RULES_TABLE, $cols + [
                'is_active'  => 0,
                'revision'   => 1,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);
            AuditService::log(self::AUDIT_ENTITY, (string) $id, 'create', AuditService::diff([], $cols + ['is_active' => 0]), $userId);
            return $id;
        });
    }

    /**
     * Save a rule's definition ($rule: validateRule()['rule']); its active
     * flag is kept. Nothing is written (no audit row, same revision) when
     * nothing changed. The revision goes up when what the rule does changes.
     *
     * @return array{changed:bool, revised:bool, diff:array}|null null = no such rule
     */
    public static function update(Database $db, int $id, array $rule, ?int $userId): ?array
    {
        $new = self::columns($rule);
        return self::inTransaction($db, static function () use ($db, $id, $new, $userId): ?array {
            $row = $db->fetch('SELECT * FROM `' . self::RULES_TABLE . '` WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null) {
                return null;
            }
            $old  = self::storedColumns($row);
            $diff = AuditService::diff($old, $new);
            if ($diff === []) {
                return ['changed' => false, 'revised' => false, 'diff' => []];
            }
            $revised = self::revisionChanges($old, $new);
            $db->update(self::RULES_TABLE, $new + ['updated_by' => $userId]
                + ($revised ? ['revision' => (int) $row['revision'] + 1] : []), 'id = ?', [$id]);
            AuditService::log(self::AUDIT_ENTITY, (string) $id, 'update', $diff, $userId);
            return ['changed' => true, 'revised' => $revised, 'diff' => $diff];
        });
    }

    /**
     * Activate or deactivate a rule. false when it already is in that state
     * (nothing written). Activation refuses a rule that cannot run
     * (GlobalHazardRuleException with the reason).
     *
     * @throws GlobalHazardRuleException
     */
    public static function setActive(Database $db, int $id, bool $active, ?int $userId): bool
    {
        return (bool) self::inTransaction($db, static function () use ($db, $id, $active, $userId): bool {
            $row = $db->fetch('SELECT * FROM `' . self::RULES_TABLE . '` WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || (bool) $row['is_active'] === $active) {
                return false;
            }
            if ($active) {
                $rule = GlobalHazardRules::ruleFromRow($row);
                $problem = GlobalHazardRules::ruleProblem($rule);
                if ($problem !== null) {
                    throw new GlobalHazardRuleException("Rule '" . $rule['name'] . "' cannot be activated: " . $problem . '.');
                }
            }
            $set = ['is_active' => $active ? 1 : 0, 'revision' => (int) $row['revision'] + 1, 'updated_by' => $userId];
            if ($active) {
                $set += ['activated_by' => $userId, 'activated_at' => PublishClock::nowUtc()];
            }
            $db->update(self::RULES_TABLE, $set, 'id = ?', [$id]);
            AuditService::log(self::AUDIT_ENTITY, (string) $id, $active ? 'activate' : 'deactivate', [
                'is_active' => ['old' => (int) $row['is_active'], 'new' => $active ? 1 : 0],
                'name'      => (string) $row['name'],
                'classification_key' => (string) $row['classification_key'],
            ], $userId);
            return true;
        });
    }

    /**
     * Pure: the rule ids in their new order after moving $id one place
     * $dir ('up' | 'down'); the same order when it cannot move.
     *
     * @param int[] $orderedIds
     * @return int[]
     */
    public static function movedOrder(array $orderedIds, int $id, string $dir): array
    {
        $ids = array_values(array_map('intval', $orderedIds));
        $i = array_search($id, $ids, true);
        if ($i === false) {
            return $ids;
        }
        $j = $dir === 'up' ? $i - 1 : ($dir === 'down' ? $i + 1 : $i);
        if ($j < 0 || $j >= count($ids) || $j === $i) {
            return $ids;
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        return $ids;
    }

    /**
     * Move a rule one place up or down, then number every rule 10, 20, 30,
     * ... in that order. A rule whose place changed gets revision + 1.
     *
     * @return array{moved:bool, active:bool}|null null = no such rule; 'active' = an active rule changed place
     */
    public static function move(Database $db, int $id, string $dir, ?int $userId): ?array
    {
        return self::inTransaction($db, static function () use ($db, $id, $dir, $userId): ?array {
            $rows = $db->fetchAll('SELECT id, name, sort_order, revision, is_active FROM `' . self::RULES_TABLE . '` ORDER BY sort_order, id FOR UPDATE');
            $byId = [];
            foreach ($rows as $r) {
                $byId[(int) $r['id']] = $r;
            }
            if (!isset($byId[$id])) {
                return null;
            }
            $before = array_map('intval', array_keys($byId));
            $after  = self::movedOrder($before, $id, $dir);
            if ($after === $before) {
                return ['moved' => false, 'active' => false];
            }
            $activeMoved = false;
            foreach ($after as $pos => $rid) {
                $r = $byId[$rid];
                $set = [];
                if ((int) $r['sort_order'] !== ($pos + 1) * 10) {
                    $set['sort_order'] = ($pos + 1) * 10;
                }
                if (array_search($rid, $before, true) !== $pos) {
                    $set['revision'] = (int) $r['revision'] + 1;
                    $activeMoved = $activeMoved || !empty($r['is_active']);
                }
                if ($set !== []) {
                    $db->update(self::RULES_TABLE, $set + ['updated_by' => $userId], 'id = ?', [$rid]);
                }
            }
            $oldPos = array_search($id, $before, true) + 1;
            $newPos = array_search($id, $after, true) + 1;
            $other  = $after[$oldPos - 1];
            AuditService::log(self::AUDIT_ENTITY, (string) $id, 'reorder', [
                'position'  => ['old' => $oldPos, 'new' => $newPos],
                'name'      => (string) $byId[$id]['name'],
                'swapped_with' => ['id' => $other, 'name' => (string) $byId[$other]['name']],
            ], $userId);
            return ['moved' => true, 'active' => $activeMoved];
        });
    }

    /**
     * Delete a DRAFT (an active rule must be deactivated first, from its
     * preview). The audit row keeps its whole definition. false when there
     * is no such rule or it is active.
     */
    public static function delete(Database $db, int $id, ?int $userId): bool
    {
        return (bool) self::inTransaction($db, static function () use ($db, $id, $userId): bool {
            $row = $db->fetch('SELECT * FROM `' . self::RULES_TABLE . '` WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || !empty($row['is_active'])) {
                return false;
            }
            $db->delete(self::RULES_TABLE, 'id = ? AND is_active = 0', [$id]);
            AuditService::log(self::AUDIT_ENTITY, (string) $id, 'delete',
                ['definition' => self::storedColumns($row) + ['revision' => (int) $row['revision']]], $userId);
            return true;
        });
    }

    /** The stored columns of a table row, read back through ruleFromRow() into their canonical form. */
    private static function storedColumns(array $row): array
    {
        $rule = GlobalHazardRules::ruleFromRow($row);
        $cols = self::columns($rule);
        if (!empty($rule['corrupt'])) {
            // Keep what is stored, so a corrupt column shows as changed when it is replaced.
            $cols['unless_codes']    = (string) ($row['unless_codes'] ?? '');
            $cols['only_apply_json'] = (string) ($row['only_apply_json'] ?? '');
            $cols['exemptions_json'] = (string) ($row['exemptions_json'] ?? '');
        }
        $cols['is_active'] = (int) ($row['is_active'] ?? 0);
        return $cols;
    }

    /**
     * Run $work in a transaction: its own, or the caller's when one is open
     * (live tests run in one). Rolled back (own only) and rethrown on error.
     */
    private static function inTransaction(Database $db, callable $work): mixed
    {
        $pdo = $db->getPdo();
        $own = !$pdo->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $result = $work();
            if ($own) {
                $db->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $db->rollback();
            }
            throw $e;
        }
    }

    private static function withProblem(array $row): array
    {
        $rule = GlobalHazardRules::ruleFromRow($row);
        $rule['problem'] = GlobalHazardRules::ruleProblem($rule);
        foreach (['created_by', 'updated_by', 'activated_by', 'activated_at', 'created_at', 'updated_at'] as $col) {
            $rule[$col] = $row[$col] ?? null;
        }
        return $rule;
    }
}
