<?php

declare(strict_types=1);

namespace SDS\Models;

use SDS\Core\Database;

/**
 * User Model — authentication, CRUD.
 *
 * Passwords are hashed with Argon2id.
 */
class User
{
    /* ------------------------------------------------------------------
     *  Finders
     * ----------------------------------------------------------------*/

    /**
     * Find a user by primary key.
     *
     * @param  int $id
     * @return array|null  User row (password_hash excluded) or null.
     */
    public static function findById(int $id): ?array
    {
        $db = Database::getInstance();
        $row = $db->fetch(
            "SELECT id, username, email, display_name, is_active,
                    created_at, updated_at, last_login" . self::notificationColumnsSql() . "
             FROM users WHERE id = ?",
            [$id]
        );
        return $row;
    }

    /**
     * Find a user by username (case-insensitive).
     */
    public static function findByUsername(string $username): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT id, username, email, password_hash, display_name,
                    is_active, created_at, updated_at, last_login
             FROM users WHERE username = ?",
            [$username]
        );
    }

    /**
     * Find a user by email (case-insensitive).
     */
    public static function findByEmail(string $email): ?array
    {
        $db = Database::getInstance();
        return $db->fetch(
            "SELECT id, username, email, display_name, is_active,
                    created_at, updated_at, last_login
             FROM users WHERE email = ?",
            [$email]
        );
    }

    /* ------------------------------------------------------------------
     *  Listing & Pagination
     * ----------------------------------------------------------------*/

    /**
     * Return a paginated list of users.
     *
     * Supported $filters keys:
     *   - is_active        (int)     0 or 1
     *   - search           (string)  partial match on username, email, display_name
     *   - page             (int)     page number, default 1 (offset-based, ignored when keyset is used)
     *   - per_page         (int)     rows per page, default 25
     *   - sort             (string)  column name, default 'username'
     *   - dir              (string)  'asc' or 'desc', default 'asc'
     *   - after_id         (int)     keyset pagination: last row's id
     *   - after_sort_value (string)  keyset pagination: last row's sort column value
     *
     * @return array  List of user rows (password_hash excluded).
     */
    public static function all(array $filters = []): array
    {
        $db = Database::getInstance();

        $where   = [];
        $params  = [];

        if (isset($filters['is_active'])) {
            $where[]  = 'is_active = ?';
            $params[] = (int) $filters['is_active'];
        }
        if (!empty($filters['search'])) {
            $where[]  = '(username LIKE ? OR email LIKE ? OR display_name LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $allowedSorts = ['id', 'username', 'email', 'display_name', 'created_at', 'last_login'];
        $sort = in_array($filters['sort'] ?? '', $allowedSorts, true)
            ? $filters['sort']
            : 'username';
        $dir = strtolower($filters['dir'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC';

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 25)));

        // Keyset pagination: use (sort_col, id) cursor when provided
        $afterId        = isset($filters['after_id']) ? (int) $filters['after_id'] : null;
        $afterSortValue = $filters['after_sort_value'] ?? null;

        if ($afterId !== null && $afterSortValue !== null) {
            $cmp = $dir === 'ASC' ? '>' : '<';
            $where[]  = "(`{$sort}`, id) {$cmp} (?, ?)";
            $params[] = $afterSortValue;
            $params[] = $afterId;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        if ($afterId !== null && $afterSortValue !== null) {
            $sql = "SELECT id, username, email, display_name, is_active,
                           created_at, updated_at, last_login" . self::notificationColumnsSql() . "
                    FROM users
                    {$whereSQL}
                    ORDER BY `{$sort}` {$dir}, id {$dir}
                    LIMIT {$perPage}";
        } else {
            $page   = max(1, (int) ($filters['page'] ?? 1));
            $offset = ($page - 1) * $perPage;

            $sql = "SELECT id, username, email, display_name, is_active,
                           created_at, updated_at, last_login" . self::notificationColumnsSql() . "
                    FROM users
                    {$whereSQL}
                    ORDER BY `{$sort}` {$dir}, id {$dir}
                    LIMIT {$perPage} OFFSET {$offset}";
        }

        return $db->fetchAll($sql, $params);
    }

    /**
     * Count users matching the given filters.
     */
    public static function count(array $filters = []): int
    {
        $db = Database::getInstance();

        $where  = [];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[]  = 'is_active = ?';
            $params[] = (int) $filters['is_active'];
        }
        if (!empty($filters['search'])) {
            $where[]  = '(username LIKE ? OR email LIKE ? OR display_name LIKE ?)';
            $term     = '%' . $filters['search'] . '%';
            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $row = $db->fetch("SELECT COUNT(*) AS cnt FROM users {$whereSQL}", $params);
        return (int) ($row['cnt'] ?? 0);
    }

    /* ------------------------------------------------------------------
     *  Create / Update
     * ----------------------------------------------------------------*/

    /**
     * Create a new user.
     *
     * Required keys in $data: username, password.
     * Optional: email, display_name, is_active.
     *
     * @return int  New user ID.
     * @throws \InvalidArgumentException on validation failure.
     * @throws \RuntimeException on duplicate username/email.
     */
    public static function create(array $data): int
    {
        $db = Database::getInstance();

        // --- Validation ---
        $username = trim($data['username'] ?? '');
        $email    = trim($data['email'] ?? '');
        $password = $data['password'] ?? '';

        if ($username === '') {
            throw new \InvalidArgumentException('Username is required.');
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Email address is not valid.');
        }
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters.');
        }

        // Check uniqueness
        if ($email !== '') {
            $existing = $db->fetch("SELECT id FROM users WHERE username = ? OR email = ?", [$username, $email]);
        } else {
            $existing = $db->fetch("SELECT id FROM users WHERE username = ?", [$username]);
        }
        if ($existing) {
            throw new \RuntimeException('A user with that username' . ($email ? ' or email' : '') . ' already exists.');
        }

        $insertData = [
            'username'      => $username,
            'email'         => $email !== '' ? $email : null,
            'password_hash' => password_hash($password, PASSWORD_ARGON2ID),
            'display_name'  => trim($data['display_name'] ?? ''),
            'is_active'     => isset($data['is_active']) ? (int) $data['is_active'] : 1,
        ];
        foreach (self::notificationFlags($data, $email) as $flag => $on) {
            $insertData[$flag] = $on;
        }

        $id = $db->insert('users', $insertData);
        return (int) $id;
    }

    /**
     * Update an existing user.
     *
     * If 'password' key is present and non-empty, it will be re-hashed.
     *
     * @return int  Number of affected rows.
     */
    public static function updateUser(int $id, array $data): int
    {
        $db = Database::getInstance();

        $updateData = [];

        if (isset($data['username']) && trim($data['username']) !== '') {
            // Check uniqueness (exclude self)
            $dup = $db->fetch(
                "SELECT id FROM users WHERE username = ? AND id != ?",
                [trim($data['username']), $id]
            );
            if ($dup) {
                throw new \RuntimeException('Username already taken.');
            }
            $updateData['username'] = trim($data['username']);
        }

        if (array_key_exists('email', $data)) {
            $email = trim($data['email'] ?? '');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Email address is not valid.');
            }
            if ($email !== '') {
                $dup = $db->fetch(
                    "SELECT id FROM users WHERE email = ? AND id != ?",
                    [$email, $id]
                );
                if ($dup) {
                    throw new \RuntimeException('Email already taken.');
                }
            }
            $updateData['email'] = $email !== '' ? $email : null;
        }

        if (isset($data['display_name'])) {
            $updateData['display_name'] = trim($data['display_name']);
        }

        if (isset($data['is_active'])) {
            $updateData['is_active'] = (int) $data['is_active'];
        }

        $emailAfter = array_key_exists('email', $updateData)
            ? (string) ($updateData['email'] ?? '')
            : (string) ($db->fetch("SELECT email FROM users WHERE id = ?", [$id])['email'] ?? '');
        foreach (self::notificationFlags($data, $emailAfter) as $flag => $on) {
            $updateData[$flag] = $on;
        }

        // Only re-hash if password provided and non-empty
        if (!empty($data['password'])) {
            if (strlen($data['password']) < 8) {
                throw new \InvalidArgumentException('Password must be at least 8 characters.');
            }
            $updateData['password_hash'] = password_hash($data['password'], PASSWORD_ARGON2ID);
        }

        if (empty($updateData)) {
            return 0;
        }

        return $db->update('users', $updateData, 'id = ?', [$id]);
    }

    /* ------------------------------------------------------------------
     *  Authentication
     * ----------------------------------------------------------------*/

    /**
     * Authenticate a user by username and password.
     *
     * @return array|false  User row (without password_hash) on success, false on failure.
     */
    public static function authenticate(string $username, string $password): array|false
    {
        $db = Database::getInstance();

        $user = $db->fetch(
            "SELECT id, username, email, password_hash, display_name, is_active,
                    created_at, updated_at, last_login
             FROM users WHERE username = ?",
            [$username]
        );

        if (!$user) {
            return false;
        }

        if (!(int) $user['is_active']) {
            return false;
        }

        if (!password_verify($password, $user['password_hash'])) {
            return false;
        }

        // Check if password needs rehash (algorithm upgrade path)
        if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
            $db->update(
                'users',
                ['password_hash' => password_hash($password, PASSWORD_ARGON2ID)],
                'id = ?',
                [$user['id']]
            );
        }

        // Remove sensitive data before returning
        unset($user['password_hash']);

        return $user;
    }

    /**
     * Update the last_login timestamp for a user.
     */
    public static function updateLastLogin(int $id): void
    {
        $db = Database::getInstance();
        $db->update('users', ['last_login' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    /**
     * Notification flags posted by the user form (migration 069): flag => 0|1
     * for each flag present in $data. A ticked flag needs an email address.
     * Nothing before migration 069 has added the columns.
     *
     * @return array<string,int>
     */
    private static function notificationFlags(array $data, string $email): array
    {
        if (!\SDS\Services\NotificationService::hasColumns(Database::getInstance())) {
            return [];
        }
        $out = [];
        foreach (\SDS\Services\NotificationService::FLAGS as $flag) {
            if (array_key_exists($flag, $data)) {
                $out[$flag] = !empty($data[$flag]) ? 1 : 0;
            }
        }
        if (array_sum($out) > 0 && trim($email) === '') {
            throw new \InvalidArgumentException('A notification needs an email address: enter one, or untick the notifications.');
        }
        return $out;
    }

    /** ", notify_sds_not_sent, notify_missing_info" once migration 069 has added them, else "". */
    private static function notificationColumnsSql(): string
    {
        return \SDS\Services\NotificationService::hasColumns(Database::getInstance())
            ? ', ' . implode(', ', \SDS\Services\NotificationService::FLAGS)
            : '';
    }
}
