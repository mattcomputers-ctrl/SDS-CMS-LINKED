<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * SpanishLabelLists — the two lists the Mexico / South America label is
 * printed from (owner, 2026-12-18; migration 076):
 *   - importers (IMPORTADOR): a name and the address as printed, one line
 *     per printed line ("Saved list, pick one");
 *   - product types (PRODUCTO), e.g. TINTAS PARA LITOGRAFÍA ("Drop down
 *     list with the ability to add/remove options from that list").
 * GHS Labels > Manage lists (/labels/es-lists) adds and removes entries
 * (admins and users with full access to Label Templates; CSRF); each change
 * is audited (label_importer_added / _removed, label_product_type_added /
 * _removed). Before migration 076 available() is false: the lists are empty
 * and nothing is written.
 *
 * Text is printed with the label's core font (Latin-1 letters and the
 * Windows-1252 punctuation): a character it cannot print is refused when an
 * entry is added (LabelPDFService::unprintableCharacters()).
 */
final class SpanishLabelLists
{
    public const MAX_NAME = 120;
    public const MAX_ADDRESS_LINES = 5;
    public const MAX_ADDRESS_LINE = 100;
    public const MAX_PRODUCT_TYPE = 100;

    public const AUDIT_IMPORTER = 'label_importer';
    public const AUDIT_PRODUCT_TYPE = 'label_product_type';

    /** @var bool|null both tables exist (cached per process; resetCache()) */
    private static ?bool $available = null;

    /** Whether migration 076 is in (label_importers and label_product_types exist). Cached; a failed check is not. */
    public static function available(Database $db): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }
        try {
            $row = $db->fetch(
                "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.TABLES
                  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('label_importers', 'label_product_types')"
            );
        } catch (\Throwable $e) {
            return false;
        }
        return self::$available = ((int) ($row['n'] ?? 0) === 2);
    }

    /** Forget the cached available() answer (tests). */
    public static function resetCache(): void
    {
        self::$available = null;
    }

    /** @return list<array{id:int|string, name:string, address:string, created_at:string, created_by_name:?string}> by name; [] before migration 076 */
    public static function importers(Database $db): array
    {
        if (!self::available($db)) {
            return [];
        }
        return $db->fetchAll(
            "SELECT i.id, i.name, i.address, i.created_at, u.display_name AS created_by_name
               FROM label_importers i
               LEFT JOIN users u ON u.id = i.created_by
              ORDER BY i.name, i.id"
        );
    }

    /** @return list<array{id:int|string, name:string, created_at:string, created_by_name:?string}> by name; [] before migration 076 */
    public static function productTypes(Database $db): array
    {
        if (!self::available($db)) {
            return [];
        }
        return $db->fetchAll(
            "SELECT t.id, t.name, t.created_at, u.display_name AS created_by_name
               FROM label_product_types t
               LEFT JOIN users u ON u.id = t.created_by
              ORDER BY t.name, t.id"
        );
    }

    public static function importer(Database $db, int $id): ?array
    {
        return self::available($db) && $id > 0 ? $db->fetch("SELECT * FROM label_importers WHERE id = ?", [$id]) : null;
    }

    public static function productType(Database $db, int $id): ?array
    {
        return self::available($db) && $id > 0 ? $db->fetch("SELECT * FROM label_product_types WHERE id = ?", [$id]) : null;
    }

    /** The printed lines of an importer's address (blank lines left out). @return list<string> */
    public static function addressLines(string $address): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $address) ?: [] as $line) {
            $line = self::tidy($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * Pure: an importer as typed, tidied (spaces, blank lines), or why it
     * cannot be added: a name is needed (at most MAX_NAME characters); the
     * address has at most MAX_ADDRESS_LINES lines of at most
     * MAX_ADDRESS_LINE characters; every character must print on the label.
     *
     * @return array{name:string, address:string, error:?string}
     */
    public static function cleanImporter(string $name, string $address): array
    {
        $name = self::tidy($name);
        $lines = self::addressLines($address);
        $out = ['name' => $name, 'address' => implode("\n", $lines), 'error' => null];
        if ($name === '') {
            $out['error'] = 'Type the importer\'s name.';
        } elseif (mb_strlen($name, 'UTF-8') > self::MAX_NAME) {
            $out['error'] = 'The importer\'s name is longer than ' . self::MAX_NAME . ' characters.';
        } elseif (count($lines) > self::MAX_ADDRESS_LINES) {
            $out['error'] = 'The address has ' . count($lines) . ' lines; the label has room for ' . self::MAX_ADDRESS_LINES . ' at most. Put more on one line, separated by commas.';
        } else {
            foreach ($lines as $i => $line) {
                if (mb_strlen($line, 'UTF-8') > self::MAX_ADDRESS_LINE) {
                    $out['error'] = 'Address line ' . ($i + 1) . ' is longer than ' . self::MAX_ADDRESS_LINE . ' characters.';
                    break;
                }
            }
        }
        if ($out['error'] === null) {
            $bad = LabelPDFService::unprintableCharacters($name . ' ' . implode(' ', $lines));
            if ($bad !== []) {
                $out['error'] = self::unprintableMessage($bad);
            }
        }
        return $out;
    }

    /**
     * Pure: a product type as typed, tidied, or why it cannot be added
     * (blank, longer than MAX_PRODUCT_TYPE, a character the label cannot
     * print).
     *
     * @return array{name:string, error:?string}
     */
    public static function cleanProductType(string $name): array
    {
        $name = self::tidy($name);
        $error = null;
        if ($name === '') {
            $error = 'Type the product type, for example TINTAS PARA LITOGRAFÍA.';
        } elseif (mb_strlen($name, 'UTF-8') > self::MAX_PRODUCT_TYPE) {
            $error = 'The product type is longer than ' . self::MAX_PRODUCT_TYPE . ' characters.';
        } else {
            $bad = LabelPDFService::unprintableCharacters($name);
            if ($bad !== []) {
                $error = self::unprintableMessage($bad);
            }
        }
        return ['name' => $name, 'error' => $error];
    }

    /**
     * Why characters cannot be added (cleanImporter(), cleanProductType()):
     * each named by its code point, and shown in quotes too when it can be
     * seen (review 2026-12-18: a lone combining accent showed as empty
     * quotes). '"→" (U+2192)', 'U+0301 (an accent typed on its own)'.
     *
     * @param list<string> $bad LabelPDFService::unprintableCharacters()
     */
    public static function unprintableMessage(array $bad): string
    {
        $names = [];
        foreach ($bad as $char) {
            $cp = sprintf('U+%04X', mb_ord($char, 'UTF-8'));
            if (preg_match('/^\p{M}$/u', $char)) {
                $names[] = $cp . ' (an accent typed on its own: type the accented letter instead, for example Á)';
            } elseif (preg_match('/^[\p{C}\p{Z}]$/u', $char)) {
                $names[] = $cp . ' (an invisible character)';
            } else {
                $names[] = '"' . $char . '" (' . $cp . ')';
            }
        }
        return 'The label cannot print ' . implode(', ', $names)
            . ' (its font has Latin letters, accents, digits and the usual punctuation). Type it without.';
    }

    /**
     * Whether an importer's address has a telephone number on one of its
     * lines: a line with TEL (TEL., TELÉFONO, TELEFONO) or a run of at
     * least 7 digits written as phone numbers are (spaces, dots, hyphens,
     * brackets and a leading + between them). GHS asks for the supplier's
     * name, address and telephone number; the lists page warns when there
     * is none (review 2026-12-18), it does not refuse.
     */
    public static function hasPhone(string $address): bool
    {
        foreach (self::addressLines($address) as $line) {
            if (preg_match('/\bTEL(\b|[ÉE]FONO)/iu', $line)) {
                return true;
            }
            if (preg_match_all('/\+?\(?\d[\d ().\-]*\d/', $line, $m)) {
                foreach ($m[0] as $run) {
                    if (strlen((string) preg_replace('/\D/', '', $run)) >= 7) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Add an importer (the caller checked the permission and CSRF).
     * Audited as label_importer_added.
     *
     * @return array{ok:bool, id:int, message:string}
     */
    public static function addImporter(Database $db, string $name, string $address, ?int $userId = null): array
    {
        if (!self::available($db)) {
            return ['ok' => false, 'id' => 0, 'message' => 'The importer list needs migration 076: run update.sh.'];
        }
        $c = self::cleanImporter($name, $address);
        if ($c['error'] !== null) {
            return ['ok' => false, 'id' => 0, 'message' => 'Nothing was added: ' . $c['error']];
        }
        foreach ($db->fetchAll("SELECT id, name, address FROM label_importers WHERE name = ?", [$c['name']]) as $row) {
            if (mb_strtoupper(implode("\n", self::addressLines((string) $row['address'])), 'UTF-8') === mb_strtoupper($c['address'], 'UTF-8')) {
                return ['ok' => false, 'id' => (int) $row['id'], 'message' => $c['name'] . ' with that address is already on the list.'];
            }
        }
        $id = (int) $db->insert('label_importers', [
            'name'       => $c['name'],
            'address'    => $c['address'],
            'created_by' => $userId,
            'created_at' => PublishClock::nowUtc(),
        ]);
        AuditService::log(self::AUDIT_IMPORTER, (string) $id, 'label_importer_added', ['name' => $c['name'], 'address' => $c['address']], $userId);
        return ['ok' => true, 'id' => $id, 'message' => 'Added importer ' . $c['name'] . '.'];
    }

    /**
     * Remove an importer. Audited as label_importer_removed (with its name
     * and address). Labels already printed are not affected.
     *
     * @return array|null the removed row; null when there was none
     */
    public static function removeImporter(Database $db, int $id, ?int $userId = null): ?array
    {
        $row = self::importer($db, $id);
        if ($row === null || $db->delete('label_importers', 'id = ?', [$id]) === 0) {
            return null;
        }
        AuditService::log(self::AUDIT_IMPORTER, (string) $id, 'label_importer_removed', [
            'name' => (string) $row['name'], 'address' => (string) $row['address'], 'added_at' => $row['created_at'],
        ], $userId);
        return $row;
    }

    /**
     * Add a product type (the caller checked the permission and CSRF).
     * Audited as label_product_type_added. One that is already there (case
     * and accents ignored, as the column's collation compares) is not
     * added twice.
     *
     * @return array{ok:bool, id:int, message:string}
     */
    public static function addProductType(Database $db, string $name, ?int $userId = null): array
    {
        if (!self::available($db)) {
            return ['ok' => false, 'id' => 0, 'message' => 'The product type list needs migration 076: run update.sh.'];
        }
        $c = self::cleanProductType($name);
        if ($c['error'] !== null) {
            return ['ok' => false, 'id' => 0, 'message' => 'Nothing was added: ' . $c['error']];
        }
        $existing = $db->fetch("SELECT id, name FROM label_product_types WHERE name = ?", [$c['name']]);
        if ($existing !== null) {
            return ['ok' => false, 'id' => (int) $existing['id'], 'message' => $existing['name'] . ' is already on the list.'];
        }
        $id = (int) $db->insert('label_product_types', [
            'name'       => $c['name'],
            'created_by' => $userId,
            'created_at' => PublishClock::nowUtc(),
        ]);
        AuditService::log(self::AUDIT_PRODUCT_TYPE, (string) $id, 'label_product_type_added', ['name' => $c['name']], $userId);
        return ['ok' => true, 'id' => $id, 'message' => 'Added product type ' . $c['name'] . '.'];
    }

    /**
     * Remove a product type. Audited as label_product_type_removed.
     *
     * @return array|null the removed row; null when there was none
     */
    public static function removeProductType(Database $db, int $id, ?int $userId = null): ?array
    {
        $row = self::productType($db, $id);
        if ($row === null || $db->delete('label_product_types', 'id = ?', [$id]) === 0) {
            return null;
        }
        AuditService::log(self::AUDIT_PRODUCT_TYPE, (string) $id, 'label_product_type_removed', [
            'name' => (string) $row['name'], 'added_at' => $row['created_at'],
        ], $userId);
        return $row;
    }

    /**
     * The size (pt) the importer's name and address print at on the label
     * (LabelPDFService::spanishHeaderSize()), with $productType (null: the
     * longest product type on the list), a long product code
     * (KT25-024U-01HA), a 10-digit lot and a 7-character weight, on the
     * OL835 label (its size and default font from its template row, else
     * 6" x 1.5" at 7 pt). Below 6 pt the importer is too long for the 6 pt
     * the rest of the label keeps: it alone prints smaller (the other header
     * lines keep 6 pt), and the lists page warns.
     */
    public static function headerSize(Database $db, string $name, string $address, ?string $productType = null): float
    {
        $type = $productType ?? 'TINTAS PARA LITOGRAFÍA';
        if ($productType === null) {
            foreach (self::productTypes($db) as $row) {
                if (mb_strlen((string) $row['name'], 'UTF-8') > mb_strlen($type, 'UTF-8')) {
                    $type = (string) $row['name'];
                }
            }
        }
        $tpl = null;
        try {
            foreach ($db->fetchAll("SELECT label_width, label_height, default_font_size, name FROM label_templates") as $row) {
                if (SpanishLabel::isTemplate($row)) {
                    $tpl = $row;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $tpl = null;
        }
        return LabelPDFService::spanishHeaderSize([
            'product_type' => $type, 'importer_name' => $name, 'importer_address' => $address, 'product_code' => 'KT25-024U-01HA',
            'lot' => '2412170001', 'manufacture_date' => '17/12/2024', 'net_kg' => '1234.56',
        ], (float) ($tpl['label_width'] ?? 152.4), (float) ($tpl['label_height'] ?? 38.1), (float) ($tpl['default_font_size'] ?? 7.0));
    }

    /**
     * A letter followed by a combining accent, as the one accented
     * character the label prints (NFC for the letters of its font: text
     * pasted from a Mac or a PDF often comes decomposed, A + U+0301 for Á).
     * Used when PHP has no intl Normalizer (composeAccents()).
     */
    private const COMPOSE = [
        "\u{0300}" => ['A' => 'À', 'E' => 'È', 'I' => 'Ì', 'O' => 'Ò', 'U' => 'Ù', 'a' => 'à', 'e' => 'è', 'i' => 'ì', 'o' => 'ò', 'u' => 'ù'],
        "\u{0301}" => ['A' => 'Á', 'E' => 'É', 'I' => 'Í', 'O' => 'Ó', 'U' => 'Ú', 'Y' => 'Ý', 'a' => 'á', 'e' => 'é', 'i' => 'í', 'o' => 'ó', 'u' => 'ú', 'y' => 'ý'],
        "\u{0302}" => ['A' => 'Â', 'E' => 'Ê', 'I' => 'Î', 'O' => 'Ô', 'U' => 'Û', 'a' => 'â', 'e' => 'ê', 'i' => 'î', 'o' => 'ô', 'u' => 'û'],
        "\u{0303}" => ['A' => 'Ã', 'N' => 'Ñ', 'O' => 'Õ', 'a' => 'ã', 'n' => 'ñ', 'o' => 'õ'],
        "\u{0308}" => ['A' => 'Ä', 'E' => 'Ë', 'I' => 'Ï', 'O' => 'Ö', 'U' => 'Ü', 'Y' => 'Ÿ', 'a' => 'ä', 'e' => 'ë', 'i' => 'ï', 'o' => 'ö', 'u' => 'ü', 'y' => 'ÿ'],
        "\u{030A}" => ['A' => 'Å', 'a' => 'å'],
        "\u{030C}" => ['S' => 'Š', 'Z' => 'Ž', 's' => 'š', 'z' => 'ž'],
        "\u{0327}" => ['C' => 'Ç', 'c' => 'ç'],
    ];

    /**
     * $text in composed form (NFC): Normalizer when PHP has intl, else the
     * letters of the label's font with a combining accent (COMPOSE). A
     * combining accent on anything else stays, and is refused as a
     * character the label cannot print (unprintableMessage()).
     */
    public static function composeAccents(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $nfc = \Normalizer::normalize($text, \Normalizer::FORM_C);
            if (is_string($nfc)) {
                $text = $nfc;
            }
        }
        if (!preg_match('/\p{Mn}/u', $text)) {
            return $text;
        }
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::COMPOSE as $mark => $letters) {
                foreach ($letters as $letter => $composed) {
                    $map[$letter . $mark] = $composed;
                }
            }
        }
        return strtr($text, $map);
    }

    /** One line of text: valid UTF-8, composed accents (composeAccents()), white space and control characters as single spaces, trimmed. */
    private static function tidy(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = self::composeAccents($text);
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Z}]+/u', ' ', $text);
        return trim((string) preg_replace('/ {2,}/', ' ', $text));
    }
}
