<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * AuditService — Structured audit logging for all entity changes.
 *
 * Every create, update, delete, and publish action is recorded with
 * the user, entity reference, action name, and a JSON diff of changes.
 */
class AuditService
{
    /**
     * Log an audit event.
     *
     * @param string     $entityType  e.g. 'raw_material', 'finished_good', 'sds_version'
     * @param string|int $entityId    Primary key or identifier
     * @param string     $action      e.g. 'create', 'update', 'delete', 'publish'
     * @param array|null $diff        Before/after diff or contextual data
     * @param int|null   $userId      User performing the action (null = system)
     */
    public static function log(
        string $entityType,
        string|int $entityId,
        string $action,
        ?array $diff = null,
        ?int $userId = null
    ): void {
        $db = Database::getInstance();

        $db->insert('audit_log', [
            'user_id'     => $userId ?? current_user_id(),
            'entity_type' => $entityType,
            'entity_id'   => (string) $entityId,
            'action'      => $action,
            'diff_json'   => $diff !== null ? json_encode($diff, JSON_UNESCAPED_UNICODE) : null,
            'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    }

    /** Form plumbing that is never entity data (any other key starting with "_" is skipped too). */
    private const INTERNAL_KEYS = ['_csrf_token', 'expected_updated_at'];

    /**
     * Compute a diff between an old and new version of an entity.
     *
     * Scalars compare as strings, as they always have (null = '', 1 = '1').
     * When either side is an array (a POST list such as component_code[] or
     * pct[]), both sides compare by their JSON form, scalars inside taken as
     * strings; a JSON string on the other side (a stored _json column) is
     * decoded first, so an unchanged list is not a change, and null or ''
     * equals an empty list. A decoded side is recorded decoded. Keys of $new
     * that are form plumbing (_csrf_token, expected_updated_at, anything
     * starting with "_") are never compared or recorded.
     *
     * @param  array $old  Original values
     * @param  array $new  Updated values
     * @return array       ['field' => ['old' => ..., 'new' => ...], ...]
     */
    public static function diff(array $old, array $new): array
    {
        $changes = [];
        foreach ($new as $key => $newVal) {
            if (self::isInternalKey((string) $key)) {
                continue;
            }
            $oldVal = $old[$key] ?? null;
            if (is_array($oldVal) || is_array($newVal)) {
                $oldVal = self::decodeJsonArray($oldVal);
                $newVal = self::decodeJsonArray($newVal);
                $same   = self::arrayForm($oldVal) === self::arrayForm($newVal);
            } else {
                $same = (string) $oldVal === (string) $newVal;
            }
            if (!$same) {
                $changes[$key] = [
                    'old' => $oldVal,
                    'new' => $newVal,
                ];
            }
        }
        return $changes;
    }

    private static function isInternalKey(string $key): bool
    {
        return str_starts_with($key, '_') || in_array($key, self::INTERNAL_KEYS, true);
    }

    /** A string holding a JSON array or object, decoded; anything else as it is. */
    private static function decodeJsonArray(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }
        $trimmed = ltrim($value);
        if ($trimmed === '' || ($trimmed[0] !== '[' && $trimmed[0] !== '{')) {
            return $value;
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : $value;
    }

    /** Comparison form when one side is an array: null and '' are an empty list. */
    private static function arrayForm(mixed $value): string
    {
        if ($value === null || $value === '') {
            $value = [];
        }
        if (!is_array($value)) {
            return 's:' . (string) $value;
        }
        // serialize(), not json_encode(): exact for any string (json_encode fails on invalid UTF-8).
        return 'a:' . serialize(self::stringLeaves($value));
    }

    /** Every scalar in a nested array as a string (null = ''), as the scalar comparison sees them. */
    private static function stringLeaves(array $value): array
    {
        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::stringLeaves($v);
            } elseif ($v === null || is_scalar($v)) {
                $value[$k] = (string) $v;
            }
        }
        return $value;
    }

    /**
     * Retrieve audit log entries with optional filtering.
     *
     * @param  array $filters  Keys: entity_type, entity_id, user_id, action, from, to, page, per_page
     * @return array           List of audit log rows with user display name joined.
     */
    public static function getEntries(array $filters = []): array
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (!empty($filters['entity_type'])) {
            $where[]  = 'a.entity_type = ?';
            $params[] = $filters['entity_type'];
        }
        if (!empty($filters['entity_id'])) {
            $where[]  = 'a.entity_id = ?';
            $params[] = (string) $filters['entity_id'];
        }
        if (!empty($filters['user_id'])) {
            $where[]  = 'a.user_id = ?';
            $params[] = (int) $filters['user_id'];
        }
        if (!empty($filters['action'])) {
            $where[]  = 'a.action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['from'])) {
            $where[]  = 'a.timestamp >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'a.timestamp <= ?';
            $params[] = $filters['to'];
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $page    = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 50)));
        $offset  = ($page - 1) * $perPage;

        $sql = "SELECT a.*, u.display_name AS user_display_name, u.username
                FROM audit_log a
                LEFT JOIN users u ON u.id = a.user_id
                {$whereSQL}
                ORDER BY a.timestamp DESC
                LIMIT {$perPage} OFFSET {$offset}";

        return $db->fetchAll($sql, $params);
    }

    /**
     * Count audit log entries matching filters.
     */
    public static function count(array $filters = []): int
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (!empty($filters['entity_type'])) {
            $where[]  = 'entity_type = ?';
            $params[] = $filters['entity_type'];
        }
        if (!empty($filters['entity_id'])) {
            $where[]  = 'entity_id = ?';
            $params[] = (string) $filters['entity_id'];
        }
        if (!empty($filters['user_id'])) {
            $where[]  = 'user_id = ?';
            $params[] = (int) $filters['user_id'];
        }
        if (!empty($filters['action'])) {
            $where[]  = 'action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['from'])) {
            $where[]  = 'timestamp >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'timestamp <= ?';
            $params[] = $filters['to'];
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $row = $db->fetch("SELECT COUNT(*) AS cnt FROM audit_log {$whereSQL}", $params);
        return (int) ($row['cnt'] ?? 0);
    }
}
