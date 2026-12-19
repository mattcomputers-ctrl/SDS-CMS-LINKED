<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;

/**
 * SpanishLabel — the Mexico / South America GHS label (owner, 2026-12-17/18):
 * "There should be a check box for Mexico/South America. When that box is
 * checked, everything is converted to KG, all the words on the label are in
 * spanish, and there needs to be a spot for the product code, which will be
 * either an item or an alias."
 *
 * The label prints on the OL835 sheet only (its geometry is read from the
 * OL835 template row, isTemplate()); LabelPDFService::
 * generateSpanishFromTemplate() lays it out. Besides the GHS elements in
 * Spanish (as the Spanish SDS words them) it prints:
 *   PRODUCTO: <product type>            (SpanishLabelLists)
 *   IMPORTADOR: <importer and address>  (SpanishLabelLists)
 *   HECHO EN: EUA
 *   CLAVE DEL PRODUCTO: <code>          (productCodeOptions())
 *   LOTE: <lot>
 *   FECHA DE FABRICACIÓN: <DD/MM/AAAA>  (lotDate())
 *   CONTENIDO EN KGS: <kg>              (netWeightKg())
 * The fixed words come from templates/translations/es.php (labels.ghs_label_*,
 * texts()). The GHS Labels page itself stays in English.
 *
 * Everything here is pure except aliasCodes() (reads aliases).
 */
final class SpanishLabel
{
    /** The language the label prints in (templates/translations/es.php, ghs_es.php). */
    public const LANGUAGE = 'es';

    /** The template the label prints on: the label_templates row migrations 023-047 update by this name. */
    public const TEMPLATE_NAME = 'OL835';

    /** The weight units the page names in its messages. */
    public const WEIGHT_UNITS_HINT = 'LBS, OZ, G or KG';

    /** Longest net weight value taken (characters): the page's box holds 10 (maxlength). */
    public const MAX_WEIGHT_CHARS = 10;

    /** Largest net weight the label prints (kg): no single container holds more (review 2026-12-18). */
    public const MAX_KG = 100000;

    /**
     * Kilograms per unit, by normalizeUnit() of the unit (owner: "everything
     * is converted to KG"; weight units only). The pound and the
     * avoirdupois ounce are the exact international values.
     */
    private const KG_PER_UNIT = [
        'LB' => 0.45359237, 'LBS' => 0.45359237, 'POUND' => 0.45359237, 'POUNDS' => 0.45359237,
        'OZ' => 0.028349523125, 'OZS' => 0.028349523125, 'OUNCE' => 0.028349523125, 'OUNCES' => 0.028349523125,
        'G' => 0.001, 'GR' => 0.001, 'GRAM' => 0.001, 'GRAMS' => 0.001,
        'KG' => 1.0, 'KGS' => 1.0, 'KILOGRAM' => 1.0, 'KILOGRAMS' => 1.0,
    ];

    /** Volume units (normalizeUnit()): refused with their own message (a volume is not a weight). */
    private const VOLUME_UNITS = [
        'GAL', 'GALS', 'GALLON', 'GALLONS', 'L', 'LT', 'LTR', 'LTRS', 'LITER', 'LITERS', 'LITRE', 'LITRES',
        'ML', 'MLS', 'CL', 'QT', 'QTS', 'QUART', 'QUARTS', 'PT', 'PTS', 'PINT', 'PINTS',
        'FL OZ', 'FLOZ', 'FL OZS', 'FLUID OZ', 'FLUID OUNCE', 'FLUID OUNCES', 'CC', 'M3', 'CU FT', 'FT3',
    ];

    /**
     * A unit as compared: upper case, without full stops, its spaces as one
     * ("fl. oz" -> "FL OZ", "lbs." -> "LBS").
     */
    public static function normalizeUnit(string $unit): string
    {
        $u = mb_strtoupper(trim($unit), 'UTF-8');
        $u = str_replace('.', ' ', $u);
        return trim((string) preg_replace('/\s+/u', ' ', $u));
    }

    /** Kilograms per $unit, or null when it is not a weight unit (a volume unit, or anything else). */
    public static function kgPerUnit(string $unit): ?float
    {
        return self::KG_PER_UNIT[self::normalizeUnit($unit)] ?? null;
    }

    /** Whether $unit is a weight unit the label converts to kg. */
    public static function isWeightUnit(string $unit): bool
    {
        return self::kgPerUnit($unit) !== null;
    }

    /** Whether $unit is a volume unit (refused: the label prints the weight). */
    public static function isVolumeUnit(string $unit): bool
    {
        return in_array(self::normalizeUnit($unit), self::VOLUME_UNITS, true);
    }

    /**
     * The net weight in kg as printed after "CONTENIDO EN KGS:", or why it
     * cannot print. $value: digits with an optional decimal point (5, 2.5,
     * .5; no commas, no sign); $unit: a weight unit (kgPerUnit(): LB/LBS/
     * POUND(S) x 0.45359237, OZ x 0.028349523125, G/GR/GRAM(S) / 1000,
     * KG/KGS/KILOGRAM(S) as is; case ignored). Rounded to 2 decimals,
     * trailing zeros dropped (formatKg(): 5 LBS -> 2.27, 50 LBS -> 22.68,
     * 20 KG -> 20). A weight that rounds to 0 kg is refused, and so are a
     * value longer than MAX_WEIGHT_CHARS (the page's box holds 10) and a
     * weight over MAX_KG kg (review 2026-12-18: a forged or pasted value
     * printed 'inf').
     *
     * @return array{kg:?string, error:?string}
     */
    public static function netWeightKg(string $value, string $unit): array
    {
        $value = trim($value);
        $unit  = trim($unit);
        if ($value === '') {
            return ['kg' => null, 'error' => 'Enter the net weight: the Mexico / South America label prints it in kg (CONTENIDO EN KGS).'];
        }
        if (strlen($value) > self::MAX_WEIGHT_CHARS) {
            return ['kg' => null, 'error' => 'The net weight is longer than ' . self::MAX_WEIGHT_CHARS . ' characters. Type the number only, for example 50 or 2.5.'];
        }
        if (!preg_match('/^(\d+(\.\d*)?|\.\d+)$/', $value)) {
            return ['kg' => null, 'error' => 'The net weight "' . $value . '" is not a number. Type digits with a decimal point only, for example 50 or 2.5 (no commas).'];
        }
        if ($unit === '') {
            return ['kg' => null, 'error' => 'Pick the unit of the net weight (' . self::WEIGHT_UNITS_HINT . '): the label converts it to kg.'];
        }
        $factor = self::kgPerUnit($unit);
        if ($factor === null) {
            return ['kg' => null, 'error' => self::isVolumeUnit($unit)
                ? '"' . $unit . '" is a volume unit. The Mexico / South America label prints the weight in kg: enter the net weight in ' . self::WEIGHT_UNITS_HINT . '.'
                : '"' . $unit . '" is not a weight unit. Enter the net weight in ' . self::WEIGHT_UNITS_HINT . ' (it is converted to kg).'];
        }
        $kg = (float) $value * $factor;
        if (!is_finite($kg) || $kg > self::MAX_KG) {
            return ['kg' => null, 'error' => 'The net weight ' . $value . ' ' . $unit . ' is more than ' . self::MAX_KG . ' kg, which no single container holds. Check the net weight.'];
        }
        $text = self::formatKg($kg);
        if ($text === '0') {
            return ['kg' => null, 'error' => 'The net weight ' . $value . ' ' . $unit . ' is less than 0.01 kg, which is the smallest the label prints.'];
        }
        return ['kg' => $text, 'error' => null];
    }

    /**
     * $kg rounded to 2 decimals without trailing zeros, decimal point, no
     * thousands separator (22.68, 2.27, 20, 0.5). The Spanish SDS prints
     * every number with a decimal point too (decision 2026-10-09).
     */
    public static function formatKg(float $kg): string
    {
        $s = number_format(round($kg, 2), 2, '.', '');
        $s = rtrim(rtrim($s, '0'), '.');
        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /**
     * FECHA DE FABRICACIÓN from the lot number: lots are YYMMDD and a
     * sequence number (CMS Lot.Lot, checked 2026-12-18: all 60,476 lots are
     * 9 digits, YYMMDD###, e.g. 261218014; the owner wrote YYMMDD####, so 4
     * digits are taken too). The first six digits as YYMMDD in 2000-2099,
     * a real calendar date, as DD/MM/AAAA; null when the lot is not 9 or 10
     * digits or the date does not exist.
     */
    public static function lotDate(string $lot): ?string
    {
        if (!preg_match('/^(\d{2})(\d{2})(\d{2})\d{3,4}$/', trim($lot), $m)) {
            return null;
        }
        $y = 2000 + (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if (!checkdate($mo, $d, $y)) {
            return null;
        }
        return sprintf('%02d/%02d/%04d', $d, $mo, $y);
    }

    /**
     * Why a lot number cannot print on the label (lotDate()), or null when
     * it can. A lot whose date is after $today (Y-m-d, the admin time zone;
     * PublishClock::todayLocal() when null) plus one day of slack for time
     * zones is refused: no lot is made in the future, so it is a typo
     * (review 2026-12-18: 621218014 for 261218014 printed 18/12/2062).
     */
    public static function lotError(string $lot, ?string $today = null): ?string
    {
        $lot = trim($lot);
        if (!preg_match('/^\d{9,10}$/', $lot)) {
            return 'For a Mexico / South America label the lot number must be the 9 or 10 digit lot (YYMMDD and the sequence number, e.g. 261218014): the manufacturing date (FECHA DE FABRICACIÓN) is read from it. "' . $lot . '" is not.';
        }
        if (self::lotDate($lot) === null) {
            return 'The lot number ' . $lot . ' does not start with a real date (YYMMDD): ' . substr($lot, 0, 2) . '-' . substr($lot, 2, 2) . '-' . substr($lot, 4, 2)
                . ' is not a date, so the manufacturing date (FECHA DE FABRICACIÓN) cannot be printed. Check the lot number.';
        }
        $date = \DateTimeImmutable::createFromFormat('!d/m/Y', (string) self::lotDate($lot));
        $latest = \DateTimeImmutable::createFromFormat('!Y-m-d', $today ?? PublishClock::todayLocal());
        if ($date !== false && $latest !== false && $date > $latest->modify('+1 day')) {
            return 'The lot number ' . $lot . ' gives a manufacturing date in the future (' . self::lotDate($lot) . ', read from its first six digits YYMMDD), '
                . 'so the manufacturing date (FECHA DE FABRICACIÓN) would be wrong. Check the lot number.';
        }
        return null;
    }

    /**
     * The Product code (CLAVE DEL PRODUCTO) choices for one product: its own
     * code without its pack size first (PackExtensions::strip(): R1055-84 ->
     * R1055), then the codes of its aliases without their pack sizes
     * ($aliasCodes, aliasCodes()), each once (case ignored), in natural
     * order. Blank codes are left out.
     *
     * @param iterable<string> $aliasCodes
     * @return list<string>
     */
    public static function productCodeOptions(string $masterCode, iterable $aliasCodes): array
    {
        $master = PackExtensions::strip($masterCode);
        $seen = [];
        $out = [];
        if ($master !== '') {
            $seen[mb_strtoupper($master, 'UTF-8')] = true;
            $out[] = $master;
        }
        $aliases = [];
        foreach ($aliasCodes as $code) {
            $code = trim((string) $code);
            $k = mb_strtoupper($code, 'UTF-8');
            if ($code === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $aliases[] = $code;
        }
        usort($aliases, static fn(string $a, string $b): int => strnatcasecmp($a, $b) ?: strcmp($a, $b));
        return array_merge($out, $aliases);
    }

    /**
     * The codes, without their pack sizes, of the aliases that point at a
     * product: the aliases with internal_code_base $base whose sheets come
     * from $source (AliasResolver::sourceForBase(): the finished good with
     * that code and a current formula, else the first raw material of that
     * base); [] when they come from another product or from none. Each
     * alias's aliases.customer_code_base (migration 074), else (before 074,
     * or blank) PackExtensions::strip() of its customer_code: the code its
     * SDS prints (AliasPublisher::printedCode()). Not deduplicated
     * (productCodeOptions() does that).
     *
     * @param array{fg:?int, rm:?int} $source
     * @return list<string>
     */
    public static function aliasCodes(Database $db, string $base, array $source): array
    {
        $base = trim($base);
        if ($base === '') {
            return [];
        }
        $actual = AliasResolver::sourceForBase($base, $db);
        if ($actual === null
            || ($actual['fg'] ?? null) !== ($source['fg'] ?? null)
            || ($actual['rm'] ?? null) !== ($source['rm'] ?? null)) {
            return [];
        }
        $withBase = PackExtensions::hasBaseColumn($db);
        $rows = $db->fetchAll(
            'SELECT customer_code' . ($withBase ? ', customer_code_base' : '') . '
               FROM aliases
              WHERE internal_code_base = ?
              ORDER BY customer_code',
            [$base]
        );
        $out = [];
        foreach ($rows as $row) {
            $code = $withBase ? trim((string) ($row['customer_code_base'] ?? '')) : '';
            $out[] = $code !== '' ? $code : PackExtensions::strip((string) $row['customer_code']);
        }
        return $out;
    }

    /**
     * Whether $template is the OL835 template the label prints on: its
     * name, trimmed, is TEMPLATE_NAME (case ignored), as migrations 023-047
     * find the row.
     */
    public static function isTemplate(array $template): bool
    {
        return strcasecmp(trim((string) ($template['name'] ?? '')), self::TEMPLATE_NAME) === 0;
    }

    /**
     * The label's fixed words in Spanish (templates/translations/es.php):
     * the header words (labels.ghs_label_*), the statement headings as the
     * Spanish SDS's Section 2 words them (labels.hazard_statements,
     * labels.precautionary_statements, with a colon), the "See SDS" notes
     * and the no-hazard sentences.
     *
     * @return array<string,string>
     */
    public static function texts(): array
    {
        $t = new TranslationService(self::LANGUAGE);
        $get = static fn(string $key): string => $t->get('labels.' . $key);
        return [
            'lang'              => self::LANGUAGE,
            'h_heading'         => $get('hazard_statements') . ':',
            'p_heading'         => $get('precautionary_statements') . ':',
            'h_note_more'       => $get('ghs_label_h_note_more'),
            'h_note_none'       => $get('ghs_label_h_note_none'),
            'p_note_more'       => $get('ghs_label_p_note_more'),
            'p_note_none'       => $get('ghs_label_p_note_none'),
            'none_required'     => $get('ghs_label_none_required'),
            'none_short'        => $get('ghs_label_none_short'),
            'not_classified'    => $get('ghs_label_not_classified'),
            'no_pictograms'     => $get('ghs_label_no_pictograms'),
            'product'           => $get('ghs_label_product'),
            'importer'          => $get('ghs_label_importer'),
            'made_in'           => $get('ghs_label_made_in'),
            'country_of_origin' => $get('ghs_label_country_of_origin'),
            'product_code'      => $get('ghs_label_product_code'),
            'lot'               => $get('ghs_label_lot'),
            'manufacture_date'  => $get('ghs_label_manufacture_date'),
            'net_contents_kg'   => $get('ghs_label_net_contents_kg'),
            'pdf_title'         => $get('ghs_label_pdf_title'),
        ];
    }
}
