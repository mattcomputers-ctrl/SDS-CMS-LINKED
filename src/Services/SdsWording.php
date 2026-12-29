<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;

/**
 * SDS Wording (owner, 2026-12-28; migration 080): what can be changed on
 * Admin > SDS Wording and what a typed text must satisfy. No database here
 * (SdsWordingStore has it).
 *
 * templates/wording/catalogue.php names every text (key = the translation key)
 * and says where it prints, which ones are locked (official or required
 * wording, or a text the program itself looks for) and what each fill-in spot
 * stands for. The texts themselves are the translation files' ones.
 *
 * check() is the one gate for the preview and for saving: it tidies what was
 * typed (tidy(): characters pasted from Word, spaces, the end punctuation the
 * program relies on when it joins sentences) and refuses what would break an
 * SDS: a blank text, a character the PDF font cannot print, a fill-in spot
 * removed or misspelled.
 */
final class SdsWording
{
    /** Longest text the page accepts (the longest built-in one has about 600 characters). */
    public const MAX_LENGTH = 1500;

    /** A fill-in spot. */
    public const HOLE = '/:[a-z][a-z0-9_]*/i';

    private const LANGUAGE_NAMES = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];

    /** Shortened words that keep their period at the end of a heading ("Approx. temp."). */
    private const SHORT_WORDS = 'etc|approx|conc|konz|no|nr|tel|t\x{00E9}l|fax|max|min|temp|env|ca|vol|wt|incl|inc|co|corp|ltd|rev|r\x{00E9}v';

    /** Printed values the program reads the transport hazard class numbers from. */
    private const NO_DIGITS = ['labels.not_regulated', 'labels.not_determined'];

    /** @var array<string, array>|null */
    private static ?array $catalogue = null;

    /* ------------------------------------------------------------------
     *  The catalogue
     * ----------------------------------------------------------------*/

    /** @return array<string, array> key => entry (see templates/wording/catalogue.php) */
    public static function catalogue(): array
    {
        return self::$catalogue ??= require dirname(__DIR__, 2) . '/templates/wording/catalogue.php';
    }

    public static function entry(string $key): ?array
    {
        return self::catalogue()[$key] ?? null;
    }

    /** The page's lists, in order: group => name. */
    public static function groups(): array
    {
        $out  = [];
        $text = TranslationService::builtIn('en');
        for ($n = 1; $n <= 16; $n++) {
            $out[(string) $n] = 'Section ' . $n . ': ' . (SdsWordingStore::textAt($text, "section{$n}.title") ?? '');
        }
        return $out + [
            'abbr'  => 'Section 16 abbreviations',
            'page'  => 'Title, header and footer',
            'label' => 'Mexico / South America label',
        ];
    }

    /** "Section 8, Eye protection: UV/LED products" */
    public static function title(string $key): string
    {
        $entry = self::entry($key);
        $group = (string) ($entry['group'] ?? '');
        return (ctype_digit($group) ? 'Section ' . $group : (self::groups()[$group] ?? 'SDS')) . ', ' . ($entry['name'] ?? $key);
    }

    /** Configured languages: code => name. */
    public static function languageNames(): array
    {
        $out = [];
        foreach ((array) App::config('sds.supported_languages', ['en', 'es', 'fr', 'de']) as $code) {
            $out[(string) $code] = self::LANGUAGE_NAMES[(string) $code] ?? strtoupper((string) $code);
        }
        return $out;
    }

    /** @return list<string> the languages this text prints in */
    public static function languages(string $key): array
    {
        $only = self::entry($key)['langs'] ?? null;
        return array_values(array_filter(
            array_map('strval', array_keys(self::languageNames())),
            static fn (string $l): bool => ($only === null || in_array($l, $only, true)) && self::original($key, $l) !== null
        ));
    }

    /** The built-in text. */
    public static function original(string $key, string $language): ?string
    {
        return SdsWordingStore::textAt(TranslationService::builtIn($language), $key);
    }

    /** What a new SDS prints today. */
    public static function current(string $key, string $language): ?string
    {
        return SdsWordingStore::textAt((new TranslationService($language))->all(), $key);
    }

    /** @return array<string,string> language => text in use, for the languages() of a key */
    public static function currentTexts(string $key): array
    {
        $out = [];
        foreach (self::languages($key) as $language) {
            $out[$language] = (string) self::current($key, $language);
        }
        return $out;
    }

    /** Null when the text can be changed, else why not (for the admin). */
    public static function lockReason(string $key): ?string
    {
        $entry = self::entry($key);
        return $entry === null ? 'This text is not on the SDS Wording page.' : ($entry['lock'] ?? null);
    }

    /**
     * Other texts that say exactly the same in every language, today and in
     * the original (a sentence the program prints in two places): offered as
     * "change it there too". Two the admin made alike are not: Reset to
     * original would give both the same original. Short words ("air") are left
     * alone.
     *
     * @return list<string> keys
     */
    public static function twins(string $key): array
    {
        $mine = self::currentTexts($key);
        if (mb_strlen((string) reset($mine)) < 15) {
            return [];
        }
        $origin = static fn (string $k): array => array_map(static fn (string $l): ?string => self::original($k, $l), self::languages($k));
        $out    = [];
        foreach (self::catalogue() as $other => $entry) {
            if ($other !== $key && !isset($entry['lock'])) {
                $theirs = self::currentTexts((string) $other);
                if ($theirs !== [] && $theirs == $mine && $origin((string) $other) === $origin($key)) {
                    $out[] = (string) $other;
                }
            }
        }
        return $out;
    }

    /* ------------------------------------------------------------------
     *  Checking a typed text
     * ----------------------------------------------------------------*/

    /** Fill-in spots of a text, each once, in order: [':name', ...]. Whole words: ':names' is not ':name'. */
    public static function holes(string $text): array
    {
        preg_match_all(self::HOLE, $text, $m);
        return array_values(array_unique($m[0]));
    }

    /**
     * What a paste from Word or a web page brings in, put right: narrow and
     * odd spaces, non-breaking hyphens, the minus sign, the Greek mu, ligatures,
     * letters with a separate accent, invisible characters, line breaks and
     * double spaces. Text that is not valid UTF-8 comes back as ''.
     */
    public static function clean(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            return '';
        }
        $text = strtr($text, [
            "\u{202F}" => "\u{00A0}", "\u{2007}" => "\u{00A0}",
            "\u{2002}" => ' ', "\u{2003}" => ' ', "\u{2004}" => ' ', "\u{2005}" => ' ', "\u{2006}" => ' ',
            "\u{2008}" => ' ', "\u{2009}" => ' ', "\u{200A}" => ' ', "\u{2028}" => ' ', "\u{2029}" => ' ',
            "\u{2010}" => '-', "\u{2011}" => '-', "\u{2212}" => "\u{2013}", "\u{03BC}" => "\u{00B5}",
            "\u{FB01}" => 'fi', "\u{FB02}" => 'fl',
            "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{2060}" => '', "\u{FEFF}" => '', "\u{00AD}" => '',
        ]);
        // e + separate accent (a paste from a Mac) = one letter
        $accents = ["\u{0300}" => 'grave', "\u{0301}" => 'acute', "\u{0302}" => 'circ', "\u{0303}" => 'tilde',
                    "\u{0308}" => 'uml', "\u{030A}" => 'ring', "\u{0327}" => 'cedil'];
        $text = (string) preg_replace_callback(
            '/([A-Za-z])([\x{0300}\x{0301}\x{0302}\x{0303}\x{0308}\x{030A}\x{0327}])/u',
            static function (array $m) use ($accents): string {
                $entity = '&' . $m[1] . $accents[$m[2]] . ';';
                $letter = html_entity_decode($entity, ENT_HTML401, 'UTF-8');
                return $letter === $entity ? $m[0] : $letter;
            },
            $text
        );
        $text = (string) preg_replace('/[ \t\r\n\f\v]+/u', ' ', $text);   // /u: \v is also the second byte of "\u{00C5}"
        // Direction marks and control characters: they cannot be seen, so the admin could not take them out.
        $text = (string) preg_replace('/[\p{Cf}\x{00}-\x{08}\x{0E}-\x{1F}\x{7F}-\x{9F}]+/u', '', $text);
        return (string) preg_replace('/^[ \x{00A0}]+|[ \x{00A0}]+$/u', '', $text);
    }

    /**
     * clean(), and the end of the text as the program needs it: it puts
     * sentences behind each other and lists behind a colon, so a text that
     * ends with a period (or a colon) originally must end with one, and a list
     * item or heading must not end with a period, comma, semicolon or colon.
     *
     * @return array{text:string, note:?string} note = what was added or removed
     */
    public static function tidy(string $key, string $language, string $typed): array
    {
        $text     = self::clean($typed);
        $original = (string) self::original($key, $language);
        // These print as written: nothing is put behind them.
        if ($text === '' || $text === $original || in_array($key, ['document.revision_prefix', 'document.page', 'document.page_of'], true)
            || str_starts_with($key, 'section16.abbreviation_table.')) {
            return ['text' => $text, 'note' => null];
        }
        // Always with /u: cutting bytes would break a letter such as "\u{00E0}".
        $without      = static fn (string $t, string $end): string => (string) preg_replace('/[ \x{00A0}' . $end . ']+$/u', '', $t);
        $endsSentence = static fn (string $t): bool => (bool) preg_match('/[.!?\x{2026}]["\'\x{2018}\x{2019}\x{201C}\x{201D}\x{00BB}\x{00A0} )\]]*$/u', $t);
        if (preg_match('/(\x{00A0}?):$/u', $original, $m)) {
            if (str_ends_with($text, ':')) {
                return ['text' => $text, 'note' => null];
            }
            return ['text' => $without($text, '.;,') . $m[1] . ':', 'note' => 'A colon is put at the end: a list follows this text.'];
        }
        if ($endsSentence($original)) {
            return $endsSentence($text)
                ? ['text' => $text, 'note' => null]
                : ['text' => $without($text, ';,:') . '.', 'note' => 'A period is added at the end.'];
        }
        $heading = (self::entry($key)['kind'] ?? '') === 'heading';
        if (preg_match('/(?:(?<!\.)\.|[;,:])$/u', $text)
            && !($heading && preg_match('/(?<!\p{L})(?:' . self::SHORT_WORDS . ')\.$/iu', $text))) {
            $mark = ['.' => 'period', ';' => 'semicolon', ',' => 'comma', ':' => 'colon'][substr($text, -1)];
            return ['text' => $without($text, '.;,:'), 'note' => 'The ' . $mark . ' at the end is left out: '
                . ($heading && $mark !== 'colon' ? 'this is a heading.' : 'the program adds its own where one belongs.')];
        }
        return ['text' => $text, 'note' => null];
    }

    /**
     * What is wrong with a tidied text, in plain words; [] = fine.
     *
     * @return list<string>
     */
    public static function problems(string $key, string $language, string $text): array
    {
        $original = self::original($key, $language);
        if ($original === null) {
            return ['This text does not exist in this language.'];
        }
        if ($text === '') {
            return ['The text is empty. To get the built-in text back, use Reset to original.'];
        }
        if ($text === $original) {
            return [];
        }
        $out = [];
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $out[] = 'The text is too long (' . mb_strlen($text) . ' characters; at most ' . self::MAX_LENGTH . ').';
        }
        $bad = LabelPDFService::unprintableCharacters($text);
        if ($bad !== []) {
            $hints = ["\u{2265}" => 'write "at least"', "\u{2264}" => 'write "at most"', "\u{2192}" => 'write "to"', "\u{2082}" => 'write a normal 2'];
            $shown = array_map(static fn (string $c): string => $c . (isset($hints[$c]) ? ' (' . $hints[$c] . ')' : ''), $bad);
            $out[] = 'The PDF cannot print ' . (count($bad) === 1 ? 'this character: ' : 'these characters: ') . implode(', ', $shown) . '.';
        }
        if (preg_match('/[\p{L}\p{N}]/u', (string) preg_replace(self::HOLE, '', $original))
            && !preg_match('/[\p{L}\p{N}]/u', (string) preg_replace(self::HOLE, '', $text))) {
            $out[] = 'There are no words in this text.';
        }
        $means   = self::entry($key)['holes'] ?? [];
        $need    = self::holes($original);
        $has     = self::holes($text);
        // The color and the physical state come as written (:state) and in small letters (:lc_state): either will do.
        $either  = static fn (array $holes): array => array_map(static fn (string $h): string => str_replace(':lc_', ':', $h), $holes);
        $missing = array_values(array_filter($need, static fn (string $h): bool => !in_array(str_replace(':lc_', ':', $h), $either($has), true)));
        $unknown = array_values(array_filter($has, static fn (string $h): bool => !in_array($h, $need, true) && !isset($means[substr($h, 1)])));
        foreach ($missing as $hole) {
            $what  = $means[substr($hole, 1)] ?? null;
            $out[] = 'Put ' . $hole . ' back' . ($what !== null ? '. The program puts this in its place: ' . rtrim($what, '.') : ': the program puts a value in its place') . '.';
        }
        foreach ($unknown as $hole) {
            $out[] = $hole . ' is not a fill-in spot of this text' . ($need !== [] ? ' (it has ' . implode(', ', $need) . ')' : '') . '. Put a space after the colon if you mean a colon.';
        }
        if (in_array($key, self::NO_DIGITS, true) && preg_match('/\d/', $text)) {
            $out[] = 'No numbers here: the program reads the transport hazard class from this line.';
        }
        if ($key === 'section9.flash_point_calculated' && preg_match('/\.\s/', $text)) {
            $out[] = 'No period inside this text: it is part of a longer sentence in Section 5.';
        }
        if ($key === 'section11.carcinogenicity_inhalable_dust_note' && !preg_match('/^\(.*\)$/u', $text)) {
            $out[] = 'Keep the brackets at both ends.';
        }
        return $out;
    }

    /**
     * Things to look at, not errors: a number of the original that is gone, a
     * text longer than its space.
     *
     * @return list<string>
     */
    public static function hints(string $key, string $language, string $text): array
    {
        $original = (string) self::original($key, $language);
        if ($text === $original) {
            return [];
        }
        $out = [];
        $numbers = static function (string $t): array {
            preg_match_all('/(?<![\w:.,])\d+(?:[.,]\d+)*/u', $t, $m);
            return array_unique($m[0]);
        };
        $gone = array_values(array_diff($numbers($original), $numbers($text)));
        if ($gone !== []) {
            $out[] = 'The original has ' . implode(', ', $gone) . ' and your text does not. Is that right?';
        }
        $max = (int) (self::entry($key)['max'] ?? 0);
        if ($max > 0 && mb_strlen($text) > max($max, mb_strlen($original))) {
            $out[] = 'Long for its space (about ' . $max . ' characters fit). Check it in the PDF preview.';
        }
        return $out;
    }

    /**
     * The gate for the preview and for saving.
     *
     * @param array<string, mixed> $typed language => text; languages left out stay as they are
     * @return array{texts: array<string,string>, errors: array<string, list<string>>, notes: array<string, list<string>>}
     *         texts: the tidied text of every language given
     */
    public static function check(string $key, array $typed): array
    {
        $out  = ['texts' => [], 'errors' => [], 'notes' => []];
        $lock = self::lockReason($key);
        if ($lock !== null) {
            $out['errors'][''] = ['This text cannot be changed. ' . $lock];
            return $out;
        }
        foreach (self::languages($key) as $language) {
            if (!array_key_exists($language, $typed)) {
                continue;
            }
            $raw = is_string($typed[$language]) ? $typed[$language] : '';
            if ($raw === (string) self::current($key, $language)) {   // untouched: never tidied or refused
                $out['texts'][$language] = $raw;
                continue;
            }
            $tidy = self::tidy($key, $language, $raw);
            $out['texts'][$language] = $tidy['text'];
            $problems = self::problems($key, $language, $tidy['text']);
            if ($problems !== []) {
                $out['errors'][$language] = $problems;
            }
            $notes = array_merge($tidy['note'] !== null ? [$tidy['note']] : [], $problems === [] ? self::hints($key, $language, $tidy['text']) : []);
            if ($notes !== []) {
                $out['notes'][$language] = $notes;
            }
        }
        return $out;
    }

    /** What the texts of a key are now, as one value: the edit form refuses to save over somebody else's change. */
    public static function fingerprint(string $key): string
    {
        return substr(hash('sha256', $key . "\0" . json_encode(self::currentTexts($key), JSON_UNESCAPED_UNICODE)), 0, 24);
    }
}
