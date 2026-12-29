<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * SDS Wording (owner, 2026-12-28; migration 080): the admin's versions of the
 * built-in SDS texts, in the database.
 *
 * Read side: TranslationService::load() lays them over
 * templates/translations/{language}.php through overlay(), so every printed
 * sentence, heading and abbreviation follows, for get() and all(). No database
 * (unit tests) or no table yet (code copied before migration 080 ran): the
 * built-in texts. Any other database error is thrown: falling back would
 * publish the old wording without a word. A row for a text the files no longer
 * have, or a blank one, is ignored.
 *
 * Long-running processes (publish workers) call refresh() between two work
 * items: one small query, and the texts are read again only when something was
 * saved (sds_wording_history is written with every change).
 *
 * withDraft(): the preview of unsaved texts. Nothing may be published or
 * cached inside it.
 *
 * Write side: save() and reset(), one transaction with the history rows and one
 * audit_log row (entity sds_wording). The caller has checked the texts
 * (SdsWording::check()).
 */
final class SdsWordingStore
{
    /** true once the tables were seen; false is asked again (a process started before the migration). */
    private static bool $available = false;
    /** @var array<string, array<string,string>>|null language => (key => text); null = not read yet */
    private static ?array $rows = null;
    /** @var array<string, array<string,?string>>|null unsaved texts of a preview; null = no preview */
    private static ?array $draft = null;
    /** Fingerprint of the history when $rows was read ('' = no table then). */
    private static string $revision = '';
    private static bool $suspended = false;

    /** Whether migration 080 is in (the pages and the planner; overlay() needs no check). */
    public static function available(Database $db): bool
    {
        if (self::$available) {
            return true;
        }
        try {
            $row = $db->fetch(
                "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('sds_wording', 'sds_wording_history', 'sds_wording_republish')"
            );
        } catch (\Throwable $e) {
            return false;
        }
        return self::$available = (int) ($row['n'] ?? 0) === 3;
    }

    /* ------------------------------------------------------------------
     *  Reading
     * ----------------------------------------------------------------*/

    /** The built-in texts of a language with the admin's versions in place. */
    public static function overlay(string $language, array $builtIn): array
    {
        foreach (self::texts($language) as $key => $text) {
            $path = self::path($builtIn, (string) $key);
            if ($path === null || trim($text) === '') {
                continue;
            }
            $node = &$builtIn;
            foreach ($path as $segment) {
                $node = &$node[$segment];
            }
            $node = $text;
            unset($node);
        }
        return $builtIn;
    }

    /** @return array<string,string> key => text to lay over the built-in ones */
    private static function texts(string $language): array
    {
        $stored = self::$suspended ? [] : ((self::$rows ??= self::read())[$language] ?? []);
        if (self::$draft === null) {
            return $stored;
        }
        // null in a draft = show the original
        return array_filter(array_merge($stored, self::$draft[$language] ?? []), 'is_string');
    }

    /** Every stored text, one query for all languages. */
    private static function read(): array
    {
        self::$revision = '';
        try {
            $db = Database::getInstance();
        } catch (\RuntimeException $e) {
            return [];                       // unit test or script without a database
        }
        try {
            // The fingerprint first: a save in between is then noticed by the next refresh().
            self::$revision = self::currentRevision($db);
            $rows = $db->fetchAll('SELECT language, text_key, text FROM sds_wording');
        } catch (\PDOException $e) {
            if (self::isMissingTable($e)) {
                self::$revision = '';
                return [];                   // code copied before migration 080 ran
            }
            throw $e;
        }
        $out = [];
        foreach ($rows as $r) {
            if (isset($r['language'], $r['text_key'], $r['text'])) {
                $out[(string) $r['language']][(string) $r['text_key']] = (string) $r['text'];
            }
        }
        return $out;
    }

    private static function currentRevision(Database $db): string
    {
        // COUNT too: of two saves at the same moment, the lower id can become visible last.
        $row = $db->fetch('SELECT COUNT(*) AS n, MAX(id) AS last FROM sds_wording_history');
        return (int) ($row['n'] ?? 0) . ':' . (int) ($row['last'] ?? 0);
    }

    private static function isMissingTable(\PDOException $e): bool
    {
        return (string) $e->getCode() === '42S02' || ($e->errorInfo[0] ?? '') === '42S02';
    }

    /** Long-running processes, between two work items: use a wording saved since. */
    public static function refresh(): void
    {
        if (self::$rows === null || self::$suspended) {
            return;                          // nothing read yet: the next use reads it
        }
        try {
            $db = Database::getInstance();
        } catch (\RuntimeException $e) {
            return;
        }
        try {
            $now = self::currentRevision($db);
        } catch (\PDOException $e) {
            if (self::isMissingTable($e)) {
                return;
            }
            throw $e;
        }
        if ($now !== self::$revision) {
            self::resetCache();
        }
    }

    /** Forget what was read; the next text asked for reads it again. */
    public static function resetCache(): void
    {
        self::$rows     = null;
        self::$revision = '';
        TranslationService::resetCache();
    }

    /**
     * Run $fn with unsaved texts in place.
     *
     * @param array<string, array<string,?string>> $draft language => (key => text; null = the original)
     */
    public static function withDraft(array $draft, callable $fn): mixed
    {
        $before = self::$draft;
        self::$draft = $draft;
        TranslationService::resetCache();
        try {
            return $fn();
        } finally {
            self::$draft = $before;
            TranslationService::resetCache();
        }
    }

    /** Tests that compare printed texts on a live database: the built-in texts, whatever the admin saved. */
    public static function suspendForTests(bool $on = true): void
    {
        self::$suspended = $on;
        TranslationService::resetCache();
    }

    /**
     * Where a key is in the texts, as array keys; null when no text has it. A
     * key can have dots of its own: 'section16.abbreviation_table.n.o.s.' is
     * ['section16', 'abbreviation_table', 'n.o.s.'].
     *
     * @return list<string>|null
     */
    public static function path(array $node, string $key): ?array
    {
        if (array_key_exists($key, $node)) {
            return is_string($node[$key]) ? [$key] : null;
        }
        for ($at = strpos($key, '.'); $at !== false; $at = strpos($key, '.', $at + 1)) {
            $head = substr($key, 0, $at);
            if (is_array($node[$head] ?? null)) {
                $rest = self::path($node[$head], substr($key, $at + 1));
                if ($rest !== null) {
                    return array_merge([$head], $rest);
                }
            }
        }
        return null;
    }

    /** The text at a key, or null. */
    public static function textAt(array $texts, string $key): ?string
    {
        $path = self::path($texts, $key);
        if ($path === null) {
            return null;
        }
        foreach ($path as $segment) {
            $texts = $texts[$segment];
        }
        return $texts;
    }

    /* ------------------------------------------------------------------
     *  The page
     * ----------------------------------------------------------------*/

    /** @return array<string, array<string, array>> key => language => row (text, original_text, updated_at, updated_by_name) */
    public static function stored(Database $db, ?string $key = null): array
    {
        if (!self::available($db)) {
            return [];
        }
        $rows = $db->fetchAll(
            'SELECT w.*, u.display_name AS updated_by_name FROM sds_wording w LEFT JOIN users u ON u.id = w.updated_by'
            . ($key !== null ? ' WHERE w.text_key = ?' : ''),
            $key !== null ? [$key] : []
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['text_key']][(string) $r['language']] = $r;
        }
        return $out;
    }

    /** Newest first. $key null = every text (the page's "Latest changes"). */
    public static function history(Database $db, ?string $key = null, int $limit = 200): array
    {
        if (!self::available($db)) {
            return [];
        }
        return $db->fetchAll(
            'SELECT h.*, u.display_name AS changed_by_name FROM sds_wording_history h LEFT JOIN users u ON u.id = h.changed_by'
            . ($key !== null ? ' WHERE h.text_key = ?' : '') . ' ORDER BY h.id DESC LIMIT ' . max(1, $limit),
            $key !== null ? [$key] : []
        );
    }

    /**
     * Save checked texts. A text equal to the original is a reset of that
     * language; one equal to what prints now changes nothing.
     *
     * @param array<string, array<string,string>> $texts key => (language => text)
     * @return array<string, list<string>> key => languages that changed
     */
    public static function save(Database $db, array $texts, ?int $userId): array
    {
        $changed = [];
        $work = static function () use ($db, $texts, $userId, &$changed): void {
            $now = PublishClock::nowUtc();
            foreach ($texts as $key => $byLanguage) {
                $key    = (string) $key;
                $before = $after = [];
                foreach ($byLanguage as $language => $text) {
                    $language = (string) $language;
                    $original = self::textAt(TranslationService::builtIn($language), $key);
                    if ($original === null) {
                        continue;
                    }
                    $row = $db->fetch('SELECT text FROM sds_wording WHERE text_key = ? AND language = ? FOR UPDATE', [$key, $language]);
                    $old = $row !== null ? (string) $row['text'] : $original;
                    if ($text === $old) {
                        continue;
                    }
                    if ($text === $original) {
                        $db->delete('sds_wording', 'text_key = ? AND language = ?', [$key, $language]);
                    } else {
                        $db->query(
                            'INSERT INTO sds_wording (text_key, language, text, original_text, updated_by, updated_at) VALUES (?, ?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE text = VALUES(text), original_text = VALUES(original_text),
                                                     updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                            [$key, $language, $text, $original, $userId, $now]
                        );
                    }
                    $db->insert('sds_wording_history', [
                        'text_key'   => $key,
                        'language'   => $language,
                        'old_text'   => $old,
                        'new_text'   => $text === $original ? null : $text,
                        'changed_by' => $userId,
                        'changed_at' => $now,
                    ]);
                    $before[$language] = $old;
                    $after[$language]  = $text;
                    $changed[$key][]   = $language;
                }
                if ($after !== []) {
                    AuditService::log('sds_wording', $key, 'update', AuditService::diff($before, $after), $userId);
                }
            }
        };
        self::inTransaction($db, $work);
        self::resetCache();
        return $changed;
    }

    /* ------------------------------------------------------------------
     *  Restoring a backup (BackupService::restore())
     * ----------------------------------------------------------------*/

    /** The wording and its history as they are before a restore replaces the tables; null before migration 080. */
    public static function beforeRestore(Database $db): ?array
    {
        if (!self::available($db)) {
            return null;
        }
        return ['texts' => self::read(), 'history' => $db->fetchAll('SELECT * FROM sds_wording_history ORDER BY id')];
    }

    /**
     * Put back the history rows the backup does not have, then one row per text
     * whose wording the restore changed.
     *
     * @return array{rows:int, changed:int}
     */
    public static function afterRestore(Database $db, array $before, ?int $userId): array
    {
        self::$available = false;            // a full restore of an old backup can drop the tables
        self::resetCache();
        if (!self::available($db)) {
            return ['rows' => 0, 'changed' => 0];
        }
        $columns = ['text_key', 'language', 'old_text', 'new_text', 'changed_by', 'changed_at'];
        $id      = static fn (array $r): string => (string) json_encode(array_map(static fn (string $c): ?string => isset($r[$c]) ? (string) $r[$c] : null, $columns));
        $out     = ['rows' => 0, 'changed' => 0];
        self::inTransaction($db, static function () use ($db, $before, $userId, $columns, $id, &$out): void {
            $have = array_count_values(array_map($id, $db->fetchAll('SELECT * FROM sds_wording_history')));
            foreach ($before['history'] as $r) {
                $have[$id($r)] = ($have[$id($r)] ?? 0) - 1;
                if ($have[$id($r)] < 0) {
                    $db->insert('sds_wording_history', array_intersect_key($r, array_flip($columns)));
                    $out['rows']++;
                }
            }
            $after = self::read();
            $now   = PublishClock::nowUtc();
            foreach (array_unique(array_merge(array_keys($before['texts']), array_keys($after))) as $language) {
                $was = $before['texts'][$language] ?? [];
                $is  = $after[$language] ?? [];
                foreach (array_keys($was + $is) as $key) {
                    $original = self::textAt(TranslationService::builtIn((string) $language), (string) $key);
                    if ($original !== null && ($was[$key] ?? $original) !== ($is[$key] ?? $original)) {
                        $db->insert('sds_wording_history', [
                            'text_key'   => (string) $key,
                            'language'   => (string) $language,
                            'old_text'   => $was[$key] ?? $original,
                            'new_text'   => $is[$key] ?? null,
                            'changed_by' => $userId,
                            'changed_at' => $now,
                        ]);
                        $out['changed']++;
                    }
                }
            }
        });
        self::resetCache();
        return $out;
    }

    /** In the caller's transaction (live tests), else in its own. */
    public static function inTransaction(Database $db, callable $work): void
    {
        if ($db->getPdo()->inTransaction()) {
            $work();
            return;
        }
        $db->beginTransaction();
        try {
            $work();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }
}
