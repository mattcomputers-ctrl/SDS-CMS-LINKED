<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;
use SDS\Models\PrivateLabelItem;
use SDS\Models\ProductFamily;
use SDS\Models\RawMaterial;

/**
 * SDS Wording (owner, 2026-12-28; migration 080): which published SDSs print an
 * old version of a text, and republishing just those.
 *
 * Only the current sheets that are made from a product's own data are looked
 * at: finished goods (fg), resale raw materials (rm) and private label items
 * made from a raw material (pl), at their current version. Alias SDSs and
 * the other private labels are copies: they follow their product. The private
 * labels of finished goods are read too (plf), for one that was left behind:
 * it counts as its product.
 *
 * Reading (search()): sds_versions is far too big to search in one query, so
 * the products are taken in small groups by id. Inside the database each
 * sheet's stored text is only tested for the old wording (JSON text, so / and "
 * are escaped); the few that have it are read and checked properly here
 * (outdated()): the right section, whole sentence, fill-in spots allowed for.
 *
 * Old versions of a text: what the history says it was, the built-in text when
 * it is not the one in use, and the built-in texts of earlier releases
 * (templates/wording/former-texts.php). A heading or label is stored with
 * every sheet under its own name, so there the stored word is compared.
 *
 * Queueing (queue()): the product, the version it was found on and the texts.
 * The bulk publish planner (BulkPublishController) gives a fresh product a new
 * version while a row names its current version (pending()); after any republish
 * the row no longer counts. No timestamp moves, so nothing else sees the product
 * as changed. The publish worker asks once more before a product's first sheet
 * (gone()): cancelled, or the text reset since, and the product is left as it is.
 */
final class SdsWordingRepublish
{
    /** What can be republished by itself. */
    public const TYPES = ['fg', 'rm', 'pl'];
    /** What search() goes through, in order. */
    public const SCAN = ['fg', 'rm', 'pl', 'plf'];

    /** Products per round trip to the database. */
    private const CHUNK = 40;

    /** Labels whose text is put into the sections as a value (not only printed as a heading). */
    private const VALUE_LABELS = ['not_determined', 'not_regulated', 'not_applicable', 'trade_secret', 'trade_secret_cas'];

    /* ------------------------------------------------------------------
     *  Pure: is a stored sheet's text old?
     * ----------------------------------------------------------------*/

    /** Label and heading texts are stored with each sheet under their own name. */
    public static function isStoredByName(string $key): bool
    {
        return str_starts_with($key, 'labels.') || (str_starts_with($key, 'document.') && $key !== 'document.ghs_section_note');
    }

    /**
     * The fields a text prints in, when another text of the same section can say
     * the same ("No data available." under Persistence, Bioaccumulation and
     * Mobility): only those are looked at. [] = the whole section.
     *
     * @return list<string> 'section.field'
     */
    private static function fields(string $key): array
    {
        return match (true) {
            $key === 'document.ghs_section_note'             => ['15.ghs_note'],
            str_starts_with($key, 'section7.handling_')      => ['7.handling'],
            str_starts_with($key, 'section7.storage_')       => ['7.storage'],
            str_starts_with($key, 'section9.appearance_')    => ['9.appearance'],
            str_starts_with($key, 'section9.color_')         => ['9.color'],            // the Appearance line is made of these two;
            str_starts_with($key, 'section9.state_')         => ['9.physical_state'],   // a typed one ("Clear gel") says nothing
            str_starts_with($key, 'section10.cond_')         => ['10.conditions_avoid'],
            str_starts_with($key, 'section10.incompat_')     => ['10.incompatible', '7.storage'],
            in_array($key, ['section12.persistence', 'section12.bioaccumulation', 'section12.mobility'], true)
                                                             => ['12.' . substr($key, 10)],
            default                                          => [],
        };
    }

    /**
     * What a text prints on, when another text says the same on the rest
     * ("Restrictions on use" of our products and of resold raw materials).
     *
     * @return list<string> of SCAN
     */
    private static function kinds(string $key): array
    {
        return match ($key) {
            'section1.recommended_use', 'section1.restrictions'               => ['fg', 'plf'],
            'section1.recommended_use_resale', 'section1.restrictions_resale' => ['rm', 'pl'],
            default                                                           => self::SCAN,
        };
    }

    /** GHS label words: labels are made when they are printed, there is no SDS to republish. */
    public static function isLabelOnly(string $key): bool
    {
        return (string) (SdsWording::entry($key)['group'] ?? '') === 'label';
    }

    /**
     * The built-in texts of earlier releases.
     *
     * @return list<string>
     */
    public static function formerBuiltIn(string $key, string $language): array
    {
        static $data = null;
        $data ??= require dirname(__DIR__, 2) . '/templates/wording/former-texts.php';
        return array_map('strval', $data['texts'][$language][$key] ?? []);
    }

    /**
     * Every text the key had before in a language and does not have now.
     *
     * @param array<array> $history sds_wording_history rows of the key
     * @return list<string>
     */
    public static function oldTexts(string $key, string $language, array $history): array
    {
        $texts = self::formerBuiltIn($key, $language);
        $texts[] = (string) SdsWording::original($key, $language);
        foreach ($history as $h) {
            if ((string) $h['language'] === $language) {
                $texts[] = (string) $h['old_text'];
                $texts[] = (string) ($h['new_text'] ?? '');
            }
        }
        $current = (string) SdsWording::current($key, $language);
        return array_values(array_unique(array_filter($texts, static fn (string $t): bool => trim($t) !== '' && $t !== $current)));
    }

    /**
     * A text as a pattern: fill-in spots stand for anything; the first letter
     * in either case (the program capitalises some). $whole: the string is this
     * text and nothing else.
     */
    public static function pattern(string $text, bool $whole = false): string
    {
        $parts = preg_split('/:[a-z][a-z0-9_]*/i', $text) ?: [$text];
        $re    = implode('.{0,4000}?', array_map(static fn (string $p): string => preg_quote($p, '/'), $parts));
        $first = mb_substr($text, 0, 1);
        if (preg_match('/^\p{L}$/u', $first) && $first !== ':') {
            $re = '(?:' . preg_quote(mb_strtoupper($first), '/') . '|' . preg_quote(mb_strtolower($first), '/') . ')' . mb_substr($re, 1);
        }
        return $whole ? '/^\s*' . $re . '\s*$/us' : '/(?<![\p{L}\p{N}])' . $re . '(?![\p{L}\p{N}])/us';
    }

    /** Whether a text has a letter outside its fill-in spots (":state, :lc_color" has none: it would match anything). */
    private static function hasLetters(string $text): bool
    {
        return (bool) preg_match('/\p{L}/u', (string) preg_replace(SdsWording::HOLE, '', $text));
    }

    /**
     * The Appearance line is made of the color and the physical state the sheet
     * has, so only the way they are put together can be old.
     *
     * @param list<string> $old
     */
    private static function appearanceOld(string $key, array $s9, array $old, string $current): bool
    {
        $color   = trim((string) ($s9['color'] ?? ''));
        $state   = trim((string) ($s9['physical_state'] ?? ''));
        $printed = trim((string) ($s9['appearance'] ?? ''));
        if ($printed === '' || ($color !== '') !== ($key === 'section9.appearance_color_state')) {
            return false;
        }
        $line = static fn (string $t): string => trim(strtr($t, [
            ':lc_color' => mb_strtolower($color), ':color' => $color, ':lc_state' => mb_strtolower($state), ':state' => $state,
        ]));
        return $printed !== $line($current) && in_array($printed, array_map($line, $old), true);
    }

    /**
     * Whether a string prints an old text. The text in use is taken out first
     * when it contains the old one ("Wear gloves." in "Wear gloves. Change
     * them often."), so an up-to-date sheet is not reported.
     *
     * @param list<string> $old
     * @param list<string> $others containing(), and the product's own typed texts
     */
    public static function hasOldText(string $printed, array $old, string $current, array $others = []): bool
    {
        foreach ($others as $other) {
            $printed = (string) preg_replace(self::pattern($other), "\u{E000}", $printed);
        }
        foreach ($old as $text) {
            if (!self::hasLetters($text)) {
                continue;
            }
            $re = self::pattern($text);
            $in = $printed;
            if (preg_match($re, $current)) {
                $in = (string) preg_replace(self::pattern($current), "\u{E000}", $in);
            }
            if (preg_match($re, $in)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The other texts, in use or built in (today or in an earlier release),
     * that have an old one inside them ("combustible materials" in "organic and
     * other combustible materials"): not a sign of it.
     *
     * @param list<string> $old
     * @return list<string>
     */
    public static function containing(string $key, string $language, array $old): array
    {
        $out = [];
        $old = array_filter($old, self::hasLetters(...));
        foreach ($old === [] ? [] : array_keys(SdsWording::catalogue()) as $other) {
            if ($other === $key) {
                continue;
            }
            foreach (array_merge([(string) SdsWording::current((string) $other, $language), (string) SdsWording::original((string) $other, $language)],
                self::formerBuiltIn((string) $other, $language)) as $text) {
                if (in_array($text, $old, true)) {
                    continue;   // this text's own old version, still in use elsewhere (changed together, then apart)
                }
                foreach (!self::hasLetters($text) ? [] : $old as $o) {
                    if (mb_strlen($text) > mb_strlen($o) && preg_match(self::pattern($o), $text)) {
                        $out[$text] = true;
                        break;
                    }
                }
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Whether a stored sheet (sds_versions.snapshot_json, decoded) prints an
     * old version of the text.
     *
     * @param list<string> $old    oldTexts()
     * @param list<string> $others containing()
     */
    public static function outdated(string $key, array $snapshot, array $old, string $current, array $others = []): bool
    {
        $sections = is_array($snapshot['sections'] ?? null) ? $snapshot['sections'] : [];
        if (self::isStoredByName($key)) {
            [$set, $name] = explode('.', $key, 2);
            $stored = $snapshot['meta'][$set === 'labels' ? 'labels' : 'document'][$name] ?? null;
            if (!is_string($stored) || $stored === '' || $stored === $current) {
                return false;
            }
            if (in_array($name, self::VALUE_LABELS, true)) {
                return self::anyString($sections, static fn (string $s): bool => self::hasOldText($s, [$stored], $current, $others));
            }
            return $set !== 'labels' || AbbreviationService::labelPrints($name, $sections);
        }
        if ($old === []) {
            return false;
        }
        if (str_starts_with($key, 'section9.appearance_')) {
            return self::appearanceOld($key, is_array($sections[9] ?? null) ? $sections[9] : [], $old, $current);
        }
        if (str_starts_with($key, 'section16.abbreviation_table.')) {
            $term = substr($key, strlen('section16.abbreviation_table.'));
            $old  = array_map(static fn (string $t): string => $term . ' = ' . $t, $old);
            $current = $term . ' = ' . $current;
        }
        if ($key === 'section2.not_classified' && SDSGenerator::section2IsClassified(is_array($sections[2] ?? null) ? $sections[2] : [])) {
            return false;   // stored with every sheet, printed only on a product that is not classified
        }
        $whole  = (bool) preg_match('/^section9\.(color|state)_/', $key);
        $fields = self::fields($key);
        if ($fields !== []) {
            foreach ($fields as $field) {
                [$n, $name] = explode('.', $field, 2);
                $printed = $sections[$n][$name] ?? null;
                if (is_string($printed) && $printed !== '' && ($whole ? in_array(trim($printed), $old, true) : self::hasOldText($printed, $old, $current, $others))) {
                    return true;
                }
            }
            return false;
        }
        foreach (self::places($key) as $n) {
            if (isset($sections[$n]) && self::anyString([$sections[$n]], static fn (string $s): bool => self::hasOldText($s, $old, $current, $others))) {
                return true;
            }
        }
        return false;
    }

    /** @return list<int> the sections a text prints in */
    private static function places(string $key): array
    {
        $entry = SdsWording::entry($key) ?? [];
        $own   = (string) ($entry['group'] ?? '');
        return array_map('intval', $entry['places'] ?? [$own === 'abbr' ? 16 : (int) $own]);
    }

    private static function anyString(array $node, callable $test): bool
    {
        foreach ($node as $v) {
            if (is_array($v) ? self::anyString($v, $test) : (is_string($v) && $v !== '' && $test($v))) {
                return true;
            }
        }
        return false;
    }

    /**
     * What to look for in the stored JSON text before a sheet is read: per old
     * text its longest fixed piece, as JSON writes it. '' = nothing useful:
     * every sheet has to be read.
     *
     * @param list<string> $old
     * @return list<string>
     */
    public static function needles(array $old): array
    {
        $out = [];
        foreach ($old as $text) {
            $parts = preg_split('/:[a-z][a-z0-9_]*/i', $text) ?: [];
            usort($parts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            $piece = mb_substr(trim((string) ($parts[0] ?? '')), 1);   // without the first letter: it can be printed in the other case
            if (mb_strlen($piece) < 3) {
                return [''];
            }
            $out[] = substr((string) json_encode($piece, JSON_UNESCAPED_UNICODE), 1, -1);
        }
        return array_values(array_unique($out));
    }

    /* ------------------------------------------------------------------
     *  The published sheets
     * ----------------------------------------------------------------*/

    /**
     * Products with a published SDS, in id order after $afterId: only the ones
     * a bulk publish can give a new version.
     *
     * @param ?list<int> $of only these
     * @return list<int>
     */
    private static function sources(Database $db, string $type, int $afterId, int $limit, ?array $of = null): array
    {
        if ($of === []) {
            return [];
        }
        $only = $of === null ? '' : ' AND %s.id IN (' . implode(',', array_fill(0, count($of), '?')) . ')';
        $in   = static fn (string $table): string => sprintf($only, $table);
        $sql  = match ($type) {
            'fg' => "SELECT fg.id FROM finished_goods fg
                      WHERE fg.id > ? AND fg.is_active = 1{$in('fg')}
                        AND EXISTS (SELECT 1 FROM formulas f WHERE f.finished_good_id = fg.id AND f.is_current = 1)
                        AND EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.finished_good_id = fg.id AND sv.alias_id IS NULL
                                     AND sv.status = 'published' AND sv.is_deleted = 0)
                      ORDER BY fg.id LIMIT " . $limit,
            'rm' => "SELECT rm.id FROM raw_materials rm
                      WHERE rm.id > ?{$in('rm')} AND " . RawMaterial::sqlNeedsSds('rm') . "
                        AND NOT EXISTS (SELECT 1 FROM finished_goods fg INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
                                         WHERE fg.product_code = SUBSTRING_INDEX(rm.internal_code, '-', 1))
                        AND EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.raw_material_id = rm.id AND sv.alias_id IS NULL
                                     AND sv.finished_good_id IS NULL AND sv.status = 'published' AND sv.is_deleted = 0)
                      ORDER BY rm.id LIMIT " . $limit,
            'pl' => PrivateLabelItem::hasRawMaterialColumn($db)
                ? "SELECT i.id FROM private_label_items i
                    WHERE i.id > ? AND i.raw_material_id IS NOT NULL AND i.is_active = 1{$in('i')}
                      AND EXISTS (SELECT 1 FROM private_label_sds p WHERE p.item_id = i.id)
                    ORDER BY i.id LIMIT " . $limit
                : '',
            'plf' => "SELECT i.id FROM private_label_items i INNER JOIN finished_goods fg ON fg.id = i.finished_good_id AND fg.is_active = 1
                       WHERE i.id > ? AND i.is_active = 1{$in('i')}
                         AND EXISTS (SELECT 1 FROM private_label_sds p WHERE p.item_id = i.id)
                         AND EXISTS (SELECT 1 FROM formulas f WHERE f.finished_good_id = fg.id AND f.is_current = 1)
                         AND EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.finished_good_id = fg.id AND sv.alias_id IS NULL
                                      AND sv.status = 'published' AND sv.is_deleted = 0)
                       ORDER BY i.id LIMIT " . $limit,
        };
        return $sql === '' ? [] : array_map(static fn (array $r): int => (int) $r['id'], $db->fetchAll($sql, array_merge([$afterId], $of ?? [])));
    }

    /** How many products search() goes through (the progress bar). */
    public static function total(Database $db): int
    {
        $n = 0;
        foreach (self::SCAN as $type) {
            $n += count(self::sources($db, $type, 0, 1000000));
        }
        return $n;
    }

    /**
     * Current version (highest live one over the configured languages, as the
     * planner reads it) and its sheet per language.
     *
     * @param list<int> $ids
     * @return array<int, array{version:int, sheets:array<string,int>}> source id => version, language => row id
     */
    public static function currentSheets(Database $db, string $type, array $ids): array
    {
        $languages = array_map('strval', array_keys(SdsWording::languageNames()));
        if ($ids === [] || $languages === []) {
            return [];
        }
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $lang = implode(',', array_fill(0, count($languages), '?'));
        $sql  = match ($type) {
            'fg' => "SELECT id, finished_good_id AS source, language, version FROM sds_versions
                      WHERE finished_good_id IN ({$in}) AND alias_id IS NULL AND status = 'published' AND is_deleted = 0 AND language IN ({$lang})",
            'rm' => "SELECT id, raw_material_id AS source, language, version FROM sds_versions
                      WHERE raw_material_id IN ({$in}) AND finished_good_id IS NULL AND alias_id IS NULL AND status = 'published' AND is_deleted = 0 AND language IN ({$lang})",
            'pl', 'plf' => "SELECT id, item_id AS source, language, version FROM private_label_sds WHERE item_id IN ({$in}) AND language IN ({$lang})",
        };
        $out = [];
        foreach ($db->fetchAll($sql . ' ORDER BY id', array_merge($ids, $languages)) as $r) {
            $source  = (int) $r['source'];
            $version = (int) $r['version'];
            if ($version > ($out[$source]['version'] ?? 0)) {
                $out[$source] = ['version' => $version, 'sheets' => []];
            }
            if ($version === $out[$source]['version']) {
                $out[$source]['sheets'][(string) $r['language']] = (int) $r['id'];
            }
        }
        return $out;
    }

    /**
     * Go through the published SDSs from $cursor until the time is up.
     *
     * @param list<string> $keys the text, and the ones changed with it
     * @param array{type?:string, id?:int} $cursor where the last call stopped; [] = start
     * @param float    $seconds   stop after about this long (at least one group of products is done)
     * @param int      $stopAfter stop at this many products found (0 = no limit)
     * @param bool     $current   true: sheets that print the text in use or an old one (the preview's "find a product")
     * @return array{found: list<array{0:string,1:int,2:int}>, own: list<array{0:string,1:int,2:int}>, frozen: list<array{0:string,1:int,2:int}>, unread:int, checked:int, cursor: ?array{type:string, id:int}}
     *         found: [type, id, version], type of TYPES (a product can come twice, in two calls);
     *         own: the old text is in the text typed for that product, so a new version would print it again;
     *         frozen: private labels that never republish by themselves; unread: sheets without a stored text;
     *         cursor null = finished
     */
    public static function search(Database $db, array $keys, array $cursor, float $seconds, int $stopAfter = 0, bool $current = false): array
    {
        $out  = ['found' => [], 'own' => [], 'frozen' => [], 'unread' => 0, 'checked' => 0, 'cursor' => null];
        $look = self::look($db, $keys, $current);
        if ($look === []) {
            return $out;
        }
        $until = microtime(true) + $seconds;
        $start = array_search((string) ($cursor['type'] ?? 'fg'), self::SCAN, true);
        $after = (int) ($cursor['id'] ?? 0);
        foreach (array_slice(self::SCAN, $start === false ? 0 : (int) $start) as $type) {
            while (true) {
                $ids = self::sources($db, $type, $after, self::CHUNK);
                if ($ids === []) {
                    break;
                }
                $after  = (int) end($ids);
                $sheets = self::currentSheets($db, $type, $ids);
                $r      = self::hits($db, $type, $sheets, $look, $current);
                $hits   = $r['hits'];
                $frozen = in_array($type, ['pl', 'plf'], true) && $hits !== [] ? self::frozen($db, array_keys($hits)) : [];
                foreach (array_intersect_key($hits, $frozen) as $id => $version) {
                    $out['frozen'][] = ['pl', $id, $version];
                }
                $out['unread'] += $r['unread'];
                $hits = array_diff_key($hits, $frozen);
                if ($type === 'plf') {
                    $as = 'fg';
                    $hits  = $hits === [] ? [] : self::productsOf($db, array_keys($hits), $look, $current);
                } else {
                    $as = $type;
                    foreach ($r['own'] as $id => $version) {
                        $out['own'][] = [$type, $id, $version];
                    }
                }
                foreach ($hits as $id => $version) {
                    $out['found'][] = [$as, $id, $version];
                }
                $out['checked'] += count($ids);
                if (microtime(true) >= $until || ($stopAfter > 0 && count($out['found']) >= $stopAfter)) {
                    $out['cursor'] = ['type' => $type, 'id' => $after];
                    return $out;
                }
            }
            $after = 0;
        }
        return $out;
    }

    /**
     * What to look for on the sheets, per language and text.
     *
     * @param list<string> $keys
     * @return array<string, list<array{key:string, old:list<string>, now:string, needles:list<string>, others:list<string>}>>
     */
    private static function look(Database $db, array $keys, bool $current = false): array
    {
        $look = [];
        foreach ($keys as $key) {
            if (SdsWording::entry($key) === null || self::isLabelOnly($key)) {
                continue;
            }
            $history = SdsWordingStore::history($db, $key, 1000);
            foreach (SdsWording::languages($key) as $language) {
                $now = (string) SdsWording::current($key, $language);
                $old = array_merge($current ? [$now] : [], self::oldTexts($key, $language, $history));
                if ($old !== [] || self::isStoredByName($key)) {
                    $look[$language][] = [
                        'key'     => $key,
                        'old'     => $old,
                        'now'     => $current ? "\u{E001}" : $now,
                        'needles' => self::needles($old),
                        'others'  => $current ? [] : self::containing($key, $language, $old),
                    ];
                }
            }
        }
        return $look;
    }

    /**
     * The products of private label items whose sheet is old: only those whose
     * own sheets are not (those were found as products).
     *
     * @param list<int> $itemIds
     * @return array<int,int> finished good id => its current version
     */
    private static function productsOf(Database $db, array $itemIds, array $look, bool $current): array
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $db->fetchAll(
            'SELECT DISTINCT finished_good_id AS id FROM private_label_items WHERE id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')',
            $itemIds
        ));
        $sheets = self::currentSheets($db, 'fg', $ids);
        return array_diff_key(array_map(static fn (array $s): int => $s['version'], $sheets), self::hits($db, 'fg', $sheets, $look, $current)['hits']);
    }

    /**
     * The products whose sheets print an old text in one of the languages.
     *
     * @param array<int, array{version:int, sheets:array<string,int>}> $sheets currentSheets()
     * @return array{hits: array<int,int>, own: array<int,int>, unread:int} source id => version (search())
     */
    private static function hits(Database $db, string $type, array $sheets, array $look, bool $current = false): array
    {
        $out  = ['hits' => [], 'own' => [], 'unread' => 0];
        $look = array_filter(array_map(
            static fn (array $list): array => array_filter($list, static fn (array $l): bool => in_array($type, self::kinds($l['key']), true)),
            $look
        ));
        $rows = [];   // sheet id => [source, language]
        foreach ($sheets as $source => $s) {
            foreach ($look as $language => $_) {
                if (isset($s['sheets'][$language])) {
                    $rows[$s['sheets'][$language]] = [$source, $language];
                }
            }
        }
        if ($rows === []) {
            return $out;
        }
        $table = in_array($type, ['pl', 'plf'], true) ? 'private_label_sds' : 'sds_versions';
        $in    = implode(',', array_fill(0, count($rows), '?'));
        // Which sheets are worth reading: decided inside the database, per language.
        $case = '';
        $args = [];
        foreach ($look as $language => $list) {
            $tests  = [];
            $args[] = $language;
            foreach ($list as $l) {
                if ($l['needles'] === [''] || ($current && self::isStoredByName($l['key']))) {
                    $tests[] = '1';
                } elseif (self::isStoredByName($l['key'])) {
                    $tests[] = 'INSTR(snapshot_json, ?) = 0';
                    $args[]  = json_encode(explode('.', $l['key'], 2)[1]) . ':' . json_encode($l['now'], JSON_UNESCAPED_UNICODE);
                } else {
                    foreach ($l['needles'] as $needle) {
                        $tests[] = 'INSTR(snapshot_json, ?) > 0';
                        $args[]  = $needle;
                    }
                }
            }
            $case .= ' WHEN ? THEN (' . implode(' OR ', $tests) . ')';
        }
        $read = [];
        foreach ($db->fetchAll(
            "SELECT id, snapshot_json IS NULL AS none, CASE language{$case} ELSE 0 END AS hit FROM {$table} WHERE id IN ({$in})",
            array_merge($args, array_keys($rows))
        ) as $r) {
            if ((int) $r['none'] === 1) {
                $out['unread']++;
            } elseif ((int) $r['hit'] === 1) {
                $read[] = (int) $r['id'];
            }
        }
        foreach (array_chunk($read, 20) as $ids) {
            foreach ($db->fetchAll("SELECT id, snapshot_json FROM {$table} WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $r) {
                [$source, $language] = $rows[(int) $r['id']];
                if (isset($out['hits'][$source])) {
                    continue;
                }
                $snapshot = json_decode((string) $r['snapshot_json'], true);
                foreach (is_array($snapshot) ? $look[$language] : [] as $l) {
                    if (!self::outdated($l['key'], $snapshot, $l['old'], $l['now'], $l['others'])) {
                        continue;
                    }
                    // Only a typed text that has the old one inside: "Water" typed as something else is no sign of it.
                    $own = self::isStoredByName($l['key']) ? [] : array_values(array_filter(
                        self::ownTexts($db, $type, $source, $language, $l['key']),
                        static fn (string $t): bool => self::hasOldText($t, $l['old'], $l['now'], $l['others'])
                    ));
                    if ($own !== [] && !self::outdated($l['key'], $snapshot, $l['old'], $l['now'], array_merge($own, $l['others']))) {
                        $out['own'][$source] = $sheets[$source]['version'];
                        continue;
                    }
                    $out['hits'][$source] = $sheets[$source]['version'];
                    break;
                }
            }
        }
        $out['own'] = array_diff_key($out['own'], $out['hits']);
        ksort($out['hits']);
        ksort($out['own']);
        return $out;
    }

    /**
     * The texts typed for this product: they print whatever the wording is here.
     *
     * @return list<string> longest first
     */
    private static function ownTexts(Database $db, string $type, int $id, string $language, string $key): array
    {
        $column = in_array($type, ['fg', 'plf'], true) ? 'finished_good_id' : 'raw_material_id';
        if ($type === 'pl' || $type === 'plf') {
            $id = (int) ($db->fetch("SELECT {$column} AS id FROM private_label_items WHERE id = ?", [$id])['id'] ?? 0);
        }
        $texts = [];
        foreach ($db->fetchAll(
            "SELECT section_number, field_key, override_text FROM text_overrides WHERE sds_version_id IS NULL AND {$column} = ? AND language = ?"
            . ($column === 'raw_material_id' ? ' AND finished_good_id IS NULL' : ''),
            [$id, $language]
        ) as $r) {
            array_push($texts, ...((int) $r['section_number'] === 5 && $r['field_key'] === 'specific_hazards'
                ? self::aroundFlashPoint((string) $r['override_text'], $language) : [(string) $r['override_text']]));
        }
        $field = ['section1.recommended_use' => ['recommended_use', 'recommended_use_json'], 'section1.restrictions' => ['restrictions_on_use', 'restrictions_json']][$key] ?? null;
        if ($field !== null) {   // typed on the product, or on its family
            $row = $db->fetch(
                "SELECT fg.{$field[0]} AS own, f.{$field[1]} AS family FROM finished_goods fg LEFT JOIN product_families f ON f.id = fg.family_id WHERE fg.id = ?",
                [$id]
            );
            $texts[] = (string) ($row['own'] ?? '');
            $texts[] = (string) (ProductFamily::decodeLangJson($row['family'] ?? null)[$language] ?? '');
        }
        $texts = array_values(array_unique(array_filter(array_map(static fn (mixed $t): string => trim((string) $t), $texts), 'strlen')));
        usort($texts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return $texts;
    }

    /**
     * Section 5 Specific Hazards as typed for a product, in the pieces around
     * its flash point sentence: the program keeps that one current when it
     * prints (SDSGenerator::refreshFlashPointSentence()), so the typed text as
     * a whole can differ from the sheet.
     *
     * @return list<string>
     */
    public static function aroundFlashPoint(string $text, string $language): array
    {
        [$lead, $tail] = array_pad(explode(':fp', (string) SdsWording::current('section5.flash_point_line', $language), 2), 2, '');
        $lead = rtrim($lead);
        $text = (string) preg_replace('/[ \t]{2,}/u', ' ', $text);
        return $lead === '' ? [$text] : (preg_split('/' . preg_quote($lead, '/') . '\s*.*?' . preg_quote($tail, '/') . '(?=\s|$)/iu', $text) ?: [$text]);
    }

    /**
     * Private label items for the page: "ACME-10 (Acme Inc.)".
     *
     * @param list<array{0:string,1:int,2:int}> $items search()['frozen']
     * @return list<string>
     */
    public static function labelNames(array $items): array
    {
        return array_map(static function (array $f): string {
            $item = PrivateLabelItem::findById($f[1]);
            return $item === null ? '#' . $f[1] : PrivateLabelPublisher::resolveIdentity($item)['code'] . ' (' . $item['manufacturer_name'] . ')';
        }, $items);
    }

    /**
     * The codes of products found, for the page.
     *
     * @param list<array{0:string,1:int,2:int}> $found
     * @return list<string> one per product, in the same order
     */
    public static function codes(Database $db, array $found): array
    {
        $sql = [
            'fg' => 'SELECT id, product_code AS code FROM finished_goods WHERE id IN (%s)',
            'rm' => 'SELECT id, internal_code AS code FROM raw_materials WHERE id IN (%s)',
        ];
        $ids = [];
        foreach ($found as [$type, $id]) {
            $ids[$type][] = $id;
        }
        $names = [];
        foreach ($ids as $type => $list) {
            if (isset($sql[$type])) {
                foreach ($db->fetchAll(sprintf($sql[$type], implode(',', array_fill(0, count($list), '?'))), $list) as $r) {
                    $names[$type][(int) $r['id']] = (string) $r['code'];
                }
            } else {
                foreach ($list as $id) {
                    $item = PrivateLabelItem::findById($id);
                    $names[$type][$id] = $item === null ? '' : (string) PrivateLabelPublisher::resolveIdentity($item)['code'];
                }
            }
        }
        return array_map(static fn (array $f): string => ($names[$f[0]][$f[1]] ?? '') ?: '#' . $f[1], $found);
    }

    /** @param list<int> $itemIds @return array<int,true> private label items whose republish box is off */
    private static function frozen(Database $db, array $itemIds): array
    {
        $rows = $db->fetchAll(
            'SELECT id FROM private_label_items WHERE auto_republish = 0 AND id IN (' . implode(',', array_fill(0, count($itemIds), '?')) . ')',
            array_values($itemIds)
        );
        return array_fill_keys(array_map(static fn (array $r): int => (int) $r['id'], $rows), true);
    }

    /* ------------------------------------------------------------------
     *  Republishing
     * ----------------------------------------------------------------*/

    /**
     * Give these products a new version at the next bulk publish. A product
     * published again since it was found is left out, unless that sheet has the
     * old text too (it was being made while the text was saved).
     *
     * @param list<string>                      $keys  the text, and the ones changed with it
     * @param list<array{0:string,1:int,2:int}> $found search()'s
     * @return int products queued
     */
    public static function queue(Database $db, array $keys, array $found, ?int $userId): int
    {
        $key    = (string) reset($keys);
        $reason = 'Wording changed: ' . SdsWording::title($key);
        $byType = [];
        foreach ($found as $f) {
            if (is_array($f) && in_array($f[0] ?? null, self::TYPES, true) && (int) ($f[1] ?? 0) > 0) {
                $byType[(string) $f[0]][(int) $f[1]] = (int) ($f[2] ?? 0);
            }
        }
        $n   = 0;
        $now = PublishClock::nowUtc();
        SdsWordingStore::inTransaction($db, static function () use ($db, $byType, $reason, $userId, $now, $keys, $key, &$n): void {
            $before = self::pending($db);
            $look   = null;
            foreach ($byType as $type => $versions) {
                foreach (array_chunk(array_keys($versions), 500) as $ids) {
                    $values = [];
                    $args   = [];
                    $sheets = self::currentSheets($db, $type, $ids);
                    $moved  = array_filter($sheets, static fn (array $s, int $id): bool => $s['version'] !== $versions[$id], ARRAY_FILTER_USE_BOTH);
                    $still  = $moved === [] ? [] : self::hits($db, $type, $moved, $look ??= self::look($db, $keys))['hits'];
                    foreach ($sheets as $id => $sheet) {
                        if ($sheet['version'] === $versions[$id] || isset($still[$id])) {
                            // Waiting already for another text: both count.
                            $row     = $before[$type][$id] ?? null;
                            $row     = $row !== null && $row['version'] === $sheet['version'] ? $row : ['keys' => [], 'reason' => ''];
                            $reasons = array_filter(array_unique(array_merge(explode('; ', $row['reason']), [$reason])), 'strlen');
                            $values[] = '(?, ?, ?, ?, ?, ?, ?)';
                            array_push($args, $type, $id, $sheet['version'], self::jsonKeys(array_merge($row['keys'], $keys)), mb_substr(implode('; ', $reasons), 0, 500), $userId, $now);
                        }
                    }
                    if ($values !== []) {
                        $db->query(
                            'INSERT INTO sds_wording_republish (source_type, source_id, found_version, text_keys, reason, queued_by, queued_at) VALUES ' . implode(', ', $values)
                            . ' ON DUPLICATE KEY UPDATE found_version = VALUES(found_version), text_keys = VALUES(text_keys), reason = VALUES(reason),
                                                        queued_by = VALUES(queued_by), queued_at = VALUES(queued_at)',
                            $args
                        );
                        $n += count($values);
                    }
                }
            }
            if ($n > 0) {
                AuditService::log('sds_wording', $key, 'republish', ['products' => $n], $userId);
            }
        });
        return $n;
    }

    /** @param list<string> $keys */
    private static function jsonKeys(array $keys): string
    {
        return (string) json_encode(array_values(array_unique($keys)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * What the planner still has to republish for a wording change.
     *
     * @return array<string, array<int, array{version:int, reason:string, queued_at:string, keys:list<string>}>> type => source id => row
     */
    public static function pending(Database $db): array
    {
        $out = ['fg' => [], 'rm' => [], 'pl' => []];
        if (!SdsWordingStore::available($db)) {
            return $out;
        }
        foreach ($db->fetchAll('SELECT source_type, source_id, found_version, text_keys, reason, queued_at FROM sds_wording_republish') as $r) {
            $out[(string) $r['source_type']][(int) $r['source_id']] = [
                'version'   => (int) $r['found_version'],
                'reason'    => (string) $r['reason'],
                'queued_at' => (string) $r['queued_at'],
                'keys'      => array_map('strval', (array) json_decode((string) $r['text_keys'], true)),
            ];
        }
        return $out;
    }

    /**
     * Products still waiting (the pages), after deleting the rows that are
     * done: the product has a newer version, or none can be made any more
     * (inactive, no formula, No SDS required, a private label item whose
     * republish box was switched off).
     *
     * @param ?string $key only the ones waiting for this text
     */
    public static function waiting(Database $db, ?string $key = null): int
    {
        $n = 0;
        foreach (self::pending($db) as $type => $rows) {
            foreach (array_chunk(array_keys($rows), 500) as $ids) {
                $now  = self::currentSheets($db, $type, $ids);
                $can  = array_flip(self::sources($db, $type, 0, count($ids), $ids));
                $off  = $type === 'pl' ? self::frozen($db, $ids) : [];
                $done = array_values(array_filter($ids, static fn (int $id): bool => !isset($can[$id]) || isset($off[$id]) || ($now[$id]['version'] ?? 0) !== $rows[$id]['version']));
                if ($done !== []) {
                    $db->query(
                        'DELETE FROM sds_wording_republish WHERE source_type = ? AND source_id IN (' . implode(',', array_fill(0, count($done), '?')) . ')',
                        array_merge([$type], $done)
                    );
                }
                foreach (array_diff($ids, $done) as $id) {
                    $n += $key === null || in_array($key, $rows[$id]['keys'], true) ? 1 : 0;
                }
            }
        }
        return $n;
    }

    /**
     * Take back the products still waiting: all of them, or only those of one
     * text (one that also waits for another text keeps waiting for that one).
     */
    public static function cancel(Database $db, ?int $userId, ?string $key = null): int
    {
        $n = 0;
        SdsWordingStore::inTransaction($db, static function () use ($db, $userId, $key, &$n): void {
            if ($key === null) {
                $n = $db->query('DELETE FROM sds_wording_republish')->rowCount();
            } else {
                foreach (self::pending($db) as $type => $rows) {
                    foreach ($rows as $id => $row) {
                        if (!in_array($key, $row['keys'], true)) {
                            continue;
                        }
                        $left = array_values(array_diff($row['keys'], [$key], SdsWording::twins($key)));
                        if ($left === []) {
                            $db->delete('sds_wording_republish', 'source_type = ? AND source_id = ?', [$type, $id]);
                        } else {
                            $reasons = array_unique(array_map(static fn (string $k): string => 'Wording changed: ' . SdsWording::title($k), $left));
                            $db->query('UPDATE sds_wording_republish SET text_keys = ?, reason = ? WHERE source_type = ? AND source_id = ?',
                                [self::jsonKeys($left), mb_substr(implode('; ', $reasons), 0, 500), $type, $id]);
                        }
                        $n++;
                    }
                }
            }
            if ($n > 0) {
                AuditService::log('sds_wording', $key ?? 'republish', 'cancel', ['products' => $n], $userId);
            }
        });
        return $n;
    }

    /**
     * The publish worker, before the first sheet of a product that only gets a
     * new version for its wording: nothing left to do? The admin took it off
     * the list, or its SDSs print no old text any more (reset during the run).
     * Once a sheet of the new version is out, the rest is finished.
     */
    public static function gone(Database $db, string $type, int $id, int $fromVersion): bool
    {
        $sheets = self::currentSheets($db, $type, [$id]);
        if (($sheets[$id]['version'] ?? 0) !== $fromVersion || !SdsWordingStore::available($db)) {
            return false;
        }
        $row = $db->fetch('SELECT text_keys FROM sds_wording_republish WHERE source_type = ? AND source_id = ?', [$type, $id]);
        if ($row === null) {
            return true;
        }
        $look = self::look($db, array_map('strval', (array) json_decode((string) $row['text_keys'], true)));
        if (self::hits($db, $type, $sheets, $look)['hits'] !== []) {
            return false;
        }
        if ($type === 'fg') {   // or one of its private labels was left behind
            $items = array_map(static fn (array $r): int => (int) $r['id'], $db->fetchAll(
                'SELECT id FROM private_label_items WHERE finished_good_id = ? AND is_active = 1 AND auto_republish = 1', [$id]
            ));
            if (self::hits($db, 'plf', self::currentSheets($db, 'plf', $items), $look)['hits'] !== []) {
                return false;
            }
        }
        $db->delete('sds_wording_republish', 'source_type = ? AND source_id = ?', [$type, $id]);
        return true;
    }
}
