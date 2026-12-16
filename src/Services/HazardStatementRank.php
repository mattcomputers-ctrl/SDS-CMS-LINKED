<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * HazardStatementRank — the two orders GHS container labels print hazard
 * statements in (owner, 2026-12-15):
 *
 *  - byCode(): when every hazard statement fits on the label, by H code:
 *    the number, then its suffix (H350 before H350i); a combined code
 *    (H300+H310) by its first code; codes that are not H codes (EUH066)
 *    after the H codes.
 *  - bySeverity(): when they do not all fit, most to least hazardous, so
 *    the statements that fit are the most severe ones. For each H code the
 *    most severe GHSHazardData::HAZARD_CLASSIFICATIONS entry carrying it
 *    gives (1) its signal word, Danger before Warning before none, then
 *    (2) its category number, lowest first ('Category 1', '1A', '1B' -> 1,
 *    'Division 1.1' -> 1, 'Chronic Category 2' -> 2, 'Type A' .. 'Type G'
 *    -> 1 .. 7; a category with neither, such as 'Compressed gas', after
 *    the numbered ones),
 *    then (3) the H code order of byCode(). Codes map as
 *    GHSHelper::hCodeSignalFloor() maps them: a sub-code reads as its base
 *    (H350i, H360FD), a combined code ranks as its most severe part, H200
 *    is Danger and H230 / H231 have no signal word. Codes GHS data does not
 *    know (EUH..., typos) rank last.
 *
 * Statements are arrays with a 'code'. Code-less statements (OSHA
 * Combustible Dust, LabelPDFService::labelHazardStatements()) stay first,
 * in their given order, in both orders. Both sorts are stable.
 */
final class HazardStatementRank
{
    /** Signal word rank: lower is more severe; no word ranks after both. */
    private const SIGNAL_RANK = ['Danger' => 0, 'Warning' => 1];
    private const NO_SIGNAL = 2;

    /** Category rank of a category without a number (after every number). */
    private const NO_CATEGORY = PHP_INT_MAX;

    /** Codes GHS data has no entry for, as GHSHelper::hCodeSignalFloor() reads them. */
    private const EXTRA_CODES = ['H200' => 'Danger', 'H230' => null, 'H231' => null];

    /** @var array<string, array{0:int,1:int}>|null H code => [signal rank, category rank], built once */
    private static ?array $ranks = null;

    /**
     * Statements in H code order, code-less ones first.
     *
     * @param list<array> $statements
     * @return list<array>
     */
    public static function byCode(array $statements): array
    {
        return self::sorted($statements, static fn(array $s): array => self::codeKey((string) ($s['code'] ?? '')));
    }

    /**
     * Statements most to least hazardous, code-less ones first.
     *
     * @param list<array> $statements
     * @return list<array>
     */
    public static function bySeverity(array $statements): array
    {
        return self::sorted($statements, static fn(array $s): array => self::severityKey((string) ($s['code'] ?? '')));
    }

    /**
     * Sort key of a code in severity order: [unknown to GHS data (0/1),
     * signal rank, category rank, ...codeKey()]. Compare with <=>.
     *
     * @return list<int|string>
     */
    public static function severityKey(string $code): array
    {
        $best = null;
        foreach (explode('+', $code) as $part) {
            $rank = self::rank($part);
            if ($rank !== null && ($best === null || $rank < $best)) {
                $best = $rank;
            }
        }
        $head = $best === null ? [1, self::NO_SIGNAL, self::NO_CATEGORY] : [0, $best[0], $best[1]];
        return array_merge($head, self::codeKey($code));
    }

    /**
     * Sort key of a code in H code order: [not an H code (0/1), number,
     * suffix] of its first code ('H300+H310' -> H300). Compare with <=>.
     *
     * @return list<int|string>
     */
    public static function codeKey(string $code): array
    {
        $first = strtoupper(trim(explode('+', $code)[0]));
        if (preg_match('/^H(\d{3})(.*)$/', $first, $m)) {
            return [0, (int) $m[1], $m[2]];
        }
        return [1, 0, $first];
    }

    /**
     * Number of a GHS category: the first number in it ('Category 1A' -> 1,
     * 'Division 1.1' -> 1, 'Chronic Category 2' -> 2); for a lettered type
     * (self-reactive substances, organic peroxides) the letter's place,
     * 'Type A' .. 'Type G' -> 1 .. 7 ('Type C & D' -> 3, by its first
     * letter); null when it has neither ('Compressed gas').
     */
    public static function categoryNumber(string $category): ?int
    {
        if (preg_match('/\d+/', $category, $m)) {
            return (int) $m[0];
        }
        return preg_match('/^\s*Type\s+([A-G])\b/i', $category, $m) ? ord(strtoupper($m[1])) - ord('A') + 1 : null;
    }

    /**
     * [signal rank, category rank] of the most severe GHS data entry that
     * carries $code (one code, no '+'); a sub-code reads as its base. Null
     * when GHS data does not know the code.
     *
     * @return array{0:int,1:int}|null
     */
    private static function rank(string $code): ?array
    {
        if (self::$ranks === null) {
            $ranks = [];
            foreach (GHSHazardData::HAZARD_CLASSIFICATIONS as $entry) {
                $word = $entry['signal_word'] ?? null;
                $rank = [
                    self::SIGNAL_RANK[$word ?? ''] ?? self::NO_SIGNAL,
                    self::categoryNumber((string) ($entry['category'] ?? '')) ?? self::NO_CATEGORY,
                ];
                foreach ($entry['h_codes'] ?? [] as $c) {
                    $c = strtoupper(trim((string) $c));
                    if (!isset($ranks[$c]) || $rank < $ranks[$c]) {
                        $ranks[$c] = $rank;
                    }
                }
            }
            foreach (self::EXTRA_CODES as $c => $word) {
                $ranks[$c] ??= [self::SIGNAL_RANK[$word ?? ''] ?? self::NO_SIGNAL, self::NO_CATEGORY];
            }
            self::$ranks = $ranks;
        }
        $code = strtoupper(trim($code));
        return self::$ranks[$code]
            ?? self::$ranks[(string) preg_replace('/^(H\d{3}).+$/', '$1', $code)]
            ?? null;
    }

    /**
     * Code-less statements first (given order), then the others by $key,
     * equal keys in their given order.
     *
     * @param list<array> $statements
     * @param callable(array): array $key
     * @return list<array>
     */
    private static function sorted(array $statements, callable $key): array
    {
        $codeLess = [];
        $coded = [];
        foreach (array_values($statements) as $i => $stmt) {
            if (trim((string) ($stmt['code'] ?? '')) === '') {
                $codeLess[] = $stmt;
            } else {
                $coded[] = [$key($stmt), $i, $stmt];
            }
        }
        usort($coded, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return array_merge($codeLess, array_column($coded, 2));
    }
}
