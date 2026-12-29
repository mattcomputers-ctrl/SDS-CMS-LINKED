<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * SDS Wording (owner, 2026-12-28; migration 080): what a typed text looks like
 * on a real product before it is saved. The sheet is generated the way a
 * publish generates it, with the unsaved text in place (withDraft()); nothing
 * is stored.
 *
 * Where a text prints is not guessed: the sheet is generated once more with the
 * text between two marker characters, and the fields the markers come out in
 * are the places.
 */
final class SdsWordingPreview
{
    /** Private-use characters: in no text, never printed. */
    private const OPEN  = "\u{E000}";
    private const CLOSE = "\u{E001}";

    /**
     * The product's data, once for every language ('fg:12' or 'rm:7', the values of
     * PrivateLabelController::eligibleProducts()).
     *
     * @throws \RuntimeException the product's SDS cannot be made (message for the admin)
     */
    public static function base(string $product): array
    {
        if (!preg_match('/^(fg|rm):(\d+)$/', $product, $m)) {
            throw new \RuntimeException('Pick a product first.');
        }
        $generator = new SDSGenerator();
        return $m[1] === 'fg' ? $generator->computeBase((int) $m[2]) : $generator->computeBaseForResaleRawMaterial((int) $m[2]);
    }

    /**
     * The sheet with unsaved texts.
     *
     * @param array<string,array<string,?string>> $draft language => key => text (null = the original); [] = as it is now
     */
    public static function sheet(array $base, string $language, array $draft = []): array
    {
        return SdsWordingStore::withDraft($draft, static fn (): array => (new SDSGenerator())->generateFromBase($base, $language));
    }

    /**
     * Where the texts print on this product, now and with the change.
     *
     * @param list<string>                        $keys  the text and its twins
     * @param array<string,array<string,string>>  $draft language => key => text
     * @return list<array{place:string, before:string, after:string, mark:?array{0:int,1:int}}>
     *         mark: start and length (characters) of the text inside 'after'; [] = it does not print on this product
     */
    public static function places(array $keys, string $language, array $base, array $draft): array
    {
        $texts  = $draft[$language] ?? [];
        $before = self::sheet($base, $language);
        $after  = self::sheet($base, $language, $draft);
        $out    = [];
        foreach ($keys as $key) {
            $text = $texts[$key] ?? (string) SdsWording::current($key, $language);
            $marked = $draft;
            $marked[$language][$key] = self::OPEN . $text . self::CLOSE;
            $sheet = self::sheet($base, $language, $marked);
            $paths = [];
            self::markedPaths(is_array($sheet['sections'] ?? null) ? $sheet['sections'] : [], [], $paths);
            foreach ($paths as $path) {
                if ($path === [2, 'not_classified_text'] && SDSGenerator::section2IsClassified($after['sections'][2] ?? [])) {
                    continue;   // stored with every sheet, printed only on a product that is not classified
                }
                $was = self::at($before['sections'], $path);
                $now = self::at($after['sections'], $path);
                if ($now !== null) {
                    $out[self::placeName($path)] = ['place' => self::placeName($path), 'before' => (string) $was, 'after' => $now, 'mark' => self::mark($now, $text)];
                }
            }
            if ($paths === [] && SdsWordingRepublish::isStoredByName($key)) {
                [$set, $name] = explode('.', $key, 2);
                if ($set !== 'labels' || AbbreviationService::labelPrints($name, $after['sections'] ?? [])) {
                    $out[$key] = [
                        'place'  => SdsWording::title($key),
                        'before' => (string) SdsWording::current($key, $language),
                        'after'  => $text,
                        'mark'   => [0, mb_strlen($text)],
                    ];
                }
            }
        }
        return array_values($out);
    }

    /** The whole SDS as a PDF. */
    public static function pdf(string $language, array $base, array $draft): array
    {
        $sheet = self::sheet($base, $language, $draft);
        // The renderer asks for a few texts itself, so it runs with the draft too.
        $bytes = SdsWordingStore::withDraft($draft, static fn (): string => (new PDFService())->generateString($sheet));
        return ['bytes' => $bytes, 'filename' => SDSPreviewResponse::filename($sheet)];
    }

    /**
     * A product whose published SDS prints one of the texts, for a page opened
     * without one: 'fg:12'; '' = no published SDS prints it; null = none found
     * in the time.
     */
    public static function findProduct(Database $db, string $key, float $seconds = 4.0): ?string
    {
        if (SdsWordingRepublish::isLabelOnly($key)) {
            return '';
        }
        $r = SdsWordingRepublish::search($db, [$key], [], $seconds, 1, true);
        foreach ($r['found'] as [$type, $id]) {
            if ($type === 'fg' || $type === 'rm') {
                return $type . ':' . $id;
            }
            $item = $db->fetch('SELECT raw_material_id FROM private_label_items WHERE id = ?', [$id]);
            return $item !== null ? 'rm:' . (int) $item['raw_material_id'] : '';
        }
        return $r['cursor'] === null ? '' : null;
    }

    /** @param list<list<int|string>> $out */
    private static function markedPaths(array $node, array $path, array &$out): void
    {
        foreach ($node as $k => $v) {
            $here = array_merge($path, [$k]);
            if (is_array($v)) {
                self::markedPaths($v, $here, $out);
            } elseif (is_string($v) && str_contains($v, self::OPEN)) {
                $out[] = $here;
            }
        }
    }

    private static function at(array $node, array $path): ?string
    {
        $v = $node;
        foreach ($path as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return null;
            }
            $v = $v[$k];
        }
        return is_scalar($v) ? (string) $v : null;
    }

    /** "Section 8, Eye Protection": the section and, when the field has a heading of its own, that. */
    private static function placeName(array $path): string
    {
        $labels = TranslationService::builtIn('en')['labels'] ?? [];
        $field  = '';
        foreach (array_slice($path, 1) as $segment) {
            $label = PDFService::FIELD_LABEL_MAP[$segment] ?? $segment;
            if (is_string($label) && isset($labels[$label]) && is_string($labels[$label])) {
                $field = $labels[$label];
            }
        }
        return 'Section ' . (int) $path[0] . ($field !== '' ? ', ' . rtrim($field, ':') : '');
    }

    /** @return ?array{0:int,1:int} where the text is in a printed field, in characters */
    private static function mark(string $printed, string $text): ?array
    {
        if ($text === '' || !preg_match(SdsWordingRepublish::pattern($text), $printed, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        return [mb_strlen(substr($printed, 0, $m[0][1])), mb_strlen($m[0][0])];
    }
}
