<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\Database;
use SDS\Models\RawMaterial;

/**
 * Prop65TraceService — which items trip California Prop 65, and which raw
 * material brings the chemical in (owner, 2026-12-16). The one source for the
 * Prop 65 Lookup page (/prop65-lookup), the Prop 65 shipping report (CSV and
 * PDF) and the Prop 65 section of the raw material edit page.
 *
 * Two questions, two rules:
 *
 *  1. Does a raw material list a Prop 65 chemical? Exactly what its edit page
 *     shows (editPageListing() builds that section): "Auto-detected (from
 *     composition)" = every constituent whose CAS is on prop65_list, at any
 *     percentage (trace below prop65.auto_trace_threshold_pct, trade-secret
 *     badge); "Manual entries" = its prop65_data rows (or the legacy
 *     single-entry fields) that an auto row does not already cover.
 *
 *  2. Does an item's SDS print the Prop 65 warning for it? Only the SDS code
 *     answers that: SDSGenerator::computeBase() (finished goods, their aliases
 *     and the private label items made from them) or
 *     computeBaseForResaleRawMaterial() (resale items). The warning names a
 *     chemical when the name of one of its listed entries (before or after
 *     the inhalation-only liquid filter: an Override entry can give carbon
 *     black another name, which the filter keeps) is in the printed cancer
 *     or reproductive list. When it does not, sdsColumn() reads the same
 *     result to say why (a trade-secret conflict, named before the liquid
 *     filter but not after it, below 0.01 % in the composition, ...). The
 *     SDS decision is never made here.
 *
 * Items: active finished goods with a current formula (aliases shown with
 * them), resale items and active private label items (the chemistry and SDS
 * of their finished good; one made from a raw material, migration 077: that
 * raw material's own chemistry, computeBaseForResaleRawMaterial(), source
 * 'rm:<id>' as a resale item of it has, whether or not it is one, and left out
 * while the raw material is marked No SDS required or has a finished good's
 * code). Resale items are bulk publish's resale candidates
 * (each gets a resale SDS of its own): one row per pack-stripped base, the
 * base's representative (the alias representative, lowest id, when the base
 * has aliases, as AliasResolver; else the send path's pick for the base
 * code), with the base's other candidates folded into it when their Prop 65
 * inputs are identical, and an extra row for each that differs. Items whose
 * base is marked "No SDS required" are left out, as in the reports. A code
 * (searched, or shipped in the report and the tick box) resolves as the send
 * path resolves it (an alias to its finished good or resale raw material, a
 * finished good code), except that the code of a resale raw material itself
 * gets that raw material's own resale SDS; a private label custom code,
 * which the send path does not handle, resolves to that private label item,
 * and to each of them when several active private label items share it:
 * resolveShipment(), shipmentTargets().
 *
 * The SDS looks a CAS up in SQL, whose collation ignores hidden characters
 * (no-break / zero-width space, BOM, full-width digits); the edit page
 * compares the text. A constituent CAS only the SDS matches is added to the
 * raw material's listing as 'sds_only' (marked "CAS has hidden characters"),
 * so the item, the CAS search and the report still show it; a manual entry
 * CAS only the SDS matches is shown the same way. A CAS typed two ways in
 * one item ("110-54-3" and "110-54-3 ") is one chemical whose concentration
 * is the sum of its composition rows, which the SDS tests one by one. A
 * name-only entry named as one list row is that row's chemical.
 *
 * Cache (migration 073, prop65_trace_cache). computeBase() takes a fraction
 * of a second per item: too slow for a CAS that is in thousands of items. The
 * result per chemistry source (fg:<id>, rm:<id>) is stored with a signature,
 * a hash of every input it depends on: the formula tree with its lines (old
 * formula made current again included), each raw material in it (row,
 * constituents, Prop 65 entries, updated_at, physical state), active CAS
 * determinations on its CAS (the bulk publish staleness inputs), the
 * prop65_list rows involved, the Prop 65 settings, the code of the SDS
 * classes and the English Prop 65 wording. A different signature means
 * stale: the result is computed again before anything is shown, so the page
 * always equals a fresh computation. Names are not taken from the cache:
 * raw material codes and names and the sub-component product codes are
 * filled in from the current data each time (decorate()).
 * Items none of whose raw materials list anything need no computation in a
 * list (their SDS cannot name a Prop 65 chemical); one item's own page still
 * runs the SDS for it. cron/prop65-lookup-warm.php keeps the cache warm.
 */
final class Prop65TraceService
{
    /** Bump when the stored result shape or rules change. */
    public const CACHE_VERSION = 'p65trace-6';   // 6: 'conc_rows', 'conc_min', 'trace_unfiltered', 'hidden_manual', manual sources' 'sds_reads', auto sources' 'no_pct_row', 'no_pct_comp' (report Conc. column, 2026-12-17)

    public const SHIPPED_YEARS = 3;

    /** SDS column texts (owner's wording, 2026-12-16). */
    public const SDS_YES                = 'Yes';
    public const SDS_YES_TRACE          = 'Yes (trace)';
    public const REASON_BELOW           = 'below 0.01% in the product';
    public const REASON_BOUND           = 'bound in liquid: no Prop 65 warning on the SDS';
    public const REASON_TRADE_SECRET    = 'trade secret: SDS publishing is blocked';
    public const REASON_ERROR           = 'could not be evaluated: ';
    public const REASON_NOT_ON_LIST     = 'not on the Prop 65 list and Override is not ticked';
    /** sprintf: CAS as entered, list CAS. */
    public const REASON_CAS_FORM        = 'CAS entered as %s does not match the Prop 65 list entry %s (re-enter it on the raw material)';
    public const REASON_RM_FLAG_OFF     = 'not used: the raw material is not marked Prop 65 (save the raw material again)';
    public const REASON_NO_TYPE         = 'no cancer or reproductive toxicity type';
    public const REASON_NO_NAME         = 'Override entry has no chemical name';
    public const REASON_NOT_IN_COMP     = 'not in the SDS composition';
    public const REASON_HAZ_NO_CAS      = 'not in the SDS composition (raw material is "Hazardous, but no CAS provided")';
    public const REASON_OTHER           = 'not named on the SDS';

    /**
     * A constituent CAS typed with hidden characters (no-break or zero-width
     * space, BOM, full-width digits): the SDS still matches it to the list,
     * its edit page does not show it under Auto-detected.
     */
    public const HIDDEN_CHARS_NOTE      = 'CAS has hidden characters: not shown on its edit page, the SDS still matches it';
    /** The same when the hidden characters are in the Prop 65 list row's CAS (the raw material's CAS is clean). */
    public const HIDDEN_LIST_NOTE       = 'Prop 65 list CAS has hidden characters: not shown on its edit page, the SDS still matches it';
    /**
     * A Manual entry's CAS with hidden characters: its edit page shows the
     * entry, but does not match it to the list (no name or toxicity filled
     * in); the SDS matches it and prints the list row.
     */
    public const HIDDEN_MANUAL_NOTE      = 'CAS has hidden characters: its edit page does not match it to the Prop 65 list, the SDS still does';
    /** The same when the hidden characters are in the Prop 65 list row's CAS. */
    public const HIDDEN_MANUAL_LIST_NOTE = 'Prop 65 list CAS has hidden characters: the edit page does not match this entry to it, the SDS still does';
    /** An Override entry's CAS with hidden characters: the SDS prints the name typed on the entry, so only the CAS text is wrong. */
    public const HIDDEN_OVERRIDE_NOTE    = 'CAS has hidden characters';

    public const TYPE_LABELS = ['fg' => 'Finished good', 'resale' => 'Resale', 'pl' => 'Private label'];

    /**
     * Files whose code decides the result; their content is part of every
     * signature. The warning wording (templates/translations/en.php,
     * section15.prop65_*) is part of it too: translationFingerprint().
     */
    private const CODE_FILES = [
        'src/Services/Prop65TraceService.php',
        'src/Services/Prop65Service.php',
        'src/Services/SDSGenerator.php',
        'src/Services/FormulaCalcService.php',
        'src/Services/TSCAService.php',          // normaliseCas(): the chemical keys stored
        'src/Services/TranslationService.php',   // how the warning text is put together
        'src/Models/Formula.php',
        'src/Models/RawMaterial.php',
    ];

    private Database $db;
    private ?array $world = null;
    /** @var array<int, array> raw material id => listing (rawMaterialListing()) */
    private array $listings = [];
    /** @var array<int, list<array>> finished good id => occurrences() */
    private array $occurrenceMemo = [];
    /** @var array<int, string> */
    private array $rmSigMemo = [];
    /** @var array<int, string> */
    private array $treeSigMemo = [];
    private ?string $globalSig = null;
    private ?array $items = null;
    private ?array $shippedKeys = null;
    private ?SDSGenerator $generator = null;
    private static ?string $codeFingerprint = null;
    private static ?bool $hasCacheTable = null;

    /** Counters of the last chemistries() call: cached / computed / skipped (nothing listed). */
    public array $stats = ['cached' => 0, 'computed' => 0, 'not_listed' => 0, 'pending' => 0, 'compute_ms' => 0];

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?? Database::getInstance();
    }

    /* ==================================================================
     *  1. The raw material page listing (DB-free core + one page loader)
     * ================================================================*/

    /**
     * prop65_data as the edit page reads it: a JSON list, or one object
     * wrapped in a list; blank or invalid JSON = no entries.
     */
    public static function decodeManualData(mixed $json): array
    {
        if (empty($json)) {
            return [];
        }
        $decoded = is_array($json) ? $json : json_decode((string) $json, true);
        if (!is_array($decoded)) {
            return [];
        }
        return (array_is_list($decoded) || $decoded === []) ? $decoded : [$decoded];
    }

    /**
     * The stored manual entries of a raw material row: prop65_data, else (with
     * $withLegacy) the legacy single entry when is_prop65 is set and
     * prop65_chemical_name is filled, as the edit page and the SDS read them.
     */
    public static function storedManualEntries(?array $rm, bool $withLegacy = true): array
    {
        $entries = self::decodeManualData($rm['prop65_data'] ?? null);
        if ($withLegacy && $entries === [] && !empty($rm['is_prop65']) && !empty($rm['prop65_chemical_name'])) {
            $entries = [[
                'chemical_name'  => $rm['prop65_chemical_name'],
                'cas_number'     => '',
                'toxicity_types' => $rm['prop65_toxicity_types'] ?? '',
            ]];
        }
        return $entries;
    }

    /**
     * Redirect-back after a validation error: the manual rows the form
     * posted (non-override rows post only the CAS; override rows their typed
     * name and toxicity boxes). Null when the form posted no Prop 65 rows.
     */
    public static function manualEntriesFromOldInput(array $old): ?array
    {
        if (!isset($old['p65_cas_number']) || !is_array($old['p65_cas_number'])) {
            return null;
        }
        $toxMap = [
            'p65_tox_cancer'              => 'cancer',
            'p65_tox_developmental'       => 'developmental',
            'p65_tox_reproductive'        => 'reproductive',
            'p65_tox_female_reproductive' => 'female reproductive',
            'p65_tox_male_reproductive'   => 'male reproductive',
        ];
        $out = [];
        foreach ($old['p65_cas_number'] as $k => $casVal) {
            $types = [];
            foreach ($toxMap as $field => $label) {
                if (!empty($old[$field][$k])) {
                    $types[] = $label;
                }
            }
            $out[] = [
                'cas_number'     => (string) $casVal,
                'chemical_name'  => (string) ($old['p65_chemical_name'][$k] ?? ''),
                'toxicity_types' => implode(',', $types),
                'is_trace'       => !empty($old['p65_is_trace'][$k]) ? 1 : 0,
                'is_override'    => !empty($old['p65_is_override'][$k]) ? 1 : 0,
            ];
        }
        return $out;
    }

    /**
     * "Auto-detected (from composition)": one row per prop65_list row whose
     * CAS is a constituent CAS (trimmed; the last constituent with that CAS
     * gives the percentage), in $listRows order. Effective % = exact, else
     * the range maximum, else the minimum; trace below $threshold; the
     * trade-secret badge when any constituent with that CAS is trade secret.
     *
     * @param array $listRows prop65_list rows (cas_number, chemical_name, toxicity_type)
     */
    public static function autoRows(array $constituents, array $listRows, float $threshold): array
    {
        $byCas = [];
        $tsCas = [];
        foreach ($constituents as $c) {
            $cas = trim((string) ($c['cas_number'] ?? ''));
            if ($cas !== '') {
                $byCas[$cas] = $c;
                if ((int) ($c['is_trade_secret'] ?? 0) === 1) {
                    $tsCas[$cas] = true;
                }
            }
        }
        $rows = [];
        foreach ($listRows as $lr) {
            $cas = (string) ($lr['cas_number'] ?? '');
            $c   = $byCas[$cas] ?? null;
            if ($c === null) {
                continue;
            }
            $eff    = self::constituentPct($c);
            $rows[] = [
                'cas_number'      => $cas,
                'chemical_name'   => (string) ($lr['chemical_name'] ?? ''),
                'toxicity_type'   => (string) ($lr['toxicity_type'] ?? ''),
                'effective_pct'   => $eff,
                'is_trace'        => $eff !== null ? ($eff < $threshold) : false,
                'is_trade_secret' => isset($tsCas[$cas]),
            ];
        }
        return $rows;
    }

    /**
     * Effective % of one constituent row, as the edit page shows it: exact,
     * else the range maximum, else the minimum; null when % Exact, % Max and
     * % Min are all blank (the SDS counts that row as 0 %).
     */
    public static function constituentPct(array $c): ?float
    {
        foreach (['pct_exact', 'pct_max', 'pct_min'] as $f) {
            if (isset($c[$f]) && $c[$f] !== '') {
                return (float) $c[$f];
            }
        }
        return null;
    }

    /**
     * "Manual entries": the entries an auto row does not cover (a blank CAS
     * always shows), each with what the page displays: a non-override entry
     * whose CAS is on the list shows the list's name and toxicity, anything
     * else what was stored.
     *
     * @param array<string,true>  $autoCas   CAS of the auto rows
     * @param array<string,array> $listByCas prop65_list rows keyed by CAS
     */
    public static function manualRows(array $entries, array $autoCas, array $listByCas): array
    {
        $out = [];
        foreach ($entries as $e) {
            $e   = is_array($e) ? $e : [];
            $cas = trim((string) ($e['cas_number'] ?? ''));
            if ($cas !== '' && isset($autoCas[$cas])) {
                continue;
            }
            $over  = !empty($e['is_override']);
            $match = (!$over && $cas !== '' && isset($listByCas[$cas])) ? $listByCas[$cas] : null;
            $types = $match !== null ? (string) $match['toxicity_type'] : (string) ($e['toxicity_types'] ?? '');
            $out[] = [
                'entry'             => $e,
                'cas_number'        => $cas,
                'is_override'       => $over,
                'is_trace'          => !empty($e['is_trace']),
                'is_legacy'         => Prop65Service::isLegacyNameOnly($e),
                'list_match'        => $match !== null,
                'display_name'      => $match !== null ? (string) $match['chemical_name'] : (string) ($e['chemical_name'] ?? ''),
                'display_types_raw' => $types,
                'display_types'     => Prop65Service::normaliseTypes($types),   // #47 'Cancer' ticks the box
            ];
        }
        return $out;
    }

    /**
     * The Prop 65 section of the raw material edit page: $item is the stored
     * row (null on create), $constituents what the page shows (stored or
     * posted back), $old the flashed POST after a validation error (null or []
     * when there is none). The same queries the page always ran.
     *
     * @return array{threshold: float, auto: array, auto_cas: array<string,true>, manual: array}
     */
    public static function editPageListing(?array $item, array $constituents, ?array $old): array
    {
        $db        = Database::getInstance();
        $threshold = Prop65Service::autoTraceThresholdPct();

        $cas = [];
        foreach ($constituents as $c) {
            $v = trim((string) ($c['cas_number'] ?? ''));
            if ($v !== '') {
                $cas[$v] = true;
            }
        }
        $listRows = $cas === [] ? [] : $db->fetchAll(
            "SELECT cas_number, chemical_name, toxicity_type
             FROM prop65_list
             WHERE cas_number IN (" . implode(',', array_fill(0, count($cas), '?')) . ")",
            array_map('strval', array_keys($cas))
        );
        $auto    = self::autoRows($constituents, $listRows, $threshold);
        $autoCas = [];
        foreach ($auto as $a) {
            $autoCas[$a['cas_number']] = true;
        }

        $hasOld  = is_array($old) && $old !== [];
        $entries = $hasOld ? self::manualEntriesFromOldInput($old) : null;
        if ($entries === null) {
            $entries = self::storedManualEntries($item, !$hasOld);
        }

        $manualCas = [];
        foreach ($entries as $e) {
            $v = trim((string) (is_array($e) ? ($e['cas_number'] ?? '') : ''));
            if ($v !== '' && !isset($autoCas[$v])) {
                $manualCas[$v] = true;
            }
        }
        $listByCas = [];
        if ($manualCas !== []) {
            foreach ($db->fetchAll(
                "SELECT cas_number, chemical_name, toxicity_type
                   FROM prop65_list WHERE cas_number IN (" . implode(',', array_fill(0, count($manualCas), '?')) . ")",
                array_map('strval', array_keys($manualCas))
            ) as $lr) {
                $listByCas[(string) $lr['cas_number']] = $lr;
            }
        }

        return [
            'threshold' => $threshold,
            'auto'      => $auto,
            'auto_cas'  => $autoCas,
            'manual'    => self::manualRows($entries, $autoCas, $listByCas),
        ];
    }

    /* ==================================================================
     *  2. Pure helpers: chemical keys, the SDS column, formatting, input
     * ================================================================*/

    /**
     * The lookup keeps the whole formula tree of every item in memory (about
     * 300 MB for 6,000 finished goods when a CAS is in most of them): raise a
     * lower memory_limit for this request. update.sh sets 2048M on the server.
     */
    public static function ensureMemory(int $minMb = 1024): void
    {
        $cur = trim((string) ini_get('memory_limit'));
        if ($cur === '-1' || $cur === '') {
            return;
        }
        $unit  = strtolower(substr($cur, -1));
        $bytes = (float) $cur * match ($unit) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
        if ($bytes < $minMb * 1048576) {
            @ini_set('memory_limit', $minMb . 'M');
        }
    }

    /** Grouping key of a listed chemical: its canonical CAS, else its name. */
    public static function chemicalKey(string $cas, string $name): string
    {
        $c = TSCAService::normaliseCas(trim($cas));
        return $c !== '' ? 'cas:' . $c : 'name:' . mb_strtolower(trim($name));
    }

    /**
     * The SDS column for one chemical of one item, read from the SDS result.
     *
     *   $chem:   ['cas' => canonical CAS or '', 'name' => name (name-only rows),
     *             'sources' => [['rm' => id, 'kind' => auto|manual, 'cas_entered' => ...,
     *             'override' => bool, 'legacy' => bool, 'list_match' => bool, 'name' => ...]]]
     *   $after:  computeBase()['prop65Result'] (what the SDS prints from)
     *   $before: computeBase()['prop65Unfiltered'] (before the liquid filter)
     *   $compByCas: composition CAS (trimmed) => concentration_pct of its
     *            composition row, or the list of them when the CAS has
     *            several rows (typed two ways, e.g. with a trailing space)
     *   $rmFlags:   raw material id => ['is_prop65' => int, 'hazardous_no_cas' => int]
     *
     * "Yes" when the warning names it: the name of one of its listed entries
     * (a listed entry with this CAS, or this name for a name-only entry,
     * taken from the result before the liquid filter and after it) is in the
     * printed cancer or reproductive list; "Yes (trace)" when every such
     * name carries the trace mark. The liquid filter drops inhalation-only
     * entries by CAS but printed names by name, so an Override entry that
     * calls carbon black something else is still printed (and is "Yes").
     * Otherwise the reason, first match: trade-secret conflict; named before
     * the liquid filter (inhalation-only CAS bound in a liquid); listed
     * without a cancer or reproductive type; below 0.01 % in the
     * composition (every composition row of it, as the SDS tests them);
     * not in the composition; manual entries the SDS does not
     * use (raw material not marked Prop 65, Override without a name, a CAS
     * typed in another form than the list's, not on the list without
     * Override).
     *
     * @return array{named: bool, trace: bool, text: string}
     */
    public static function sdsColumn(array $chem, ?array $after, ?array $before, array $compByCas, ?string $error, array $rmFlags): array
    {
        if ($error !== null) {
            return ['named' => false, 'trace' => false, 'text' => self::REASON_ERROR . $error];
        }
        $after  ??= [];
        $before ??= $after;

        $printed = self::printedNames($chem, $after, $before);
        if ($printed !== []) {
            $allTrace = !in_array(false, $printed, true);
            return ['named' => true, 'trace' => $allTrace, 'text' => $allTrace ? self::SDS_YES_TRACE : self::SDS_YES];
        }

        $no = static fn (string $text): array => ['named' => false, 'trace' => false, 'text' => $text];

        $cas = (string) ($chem['cas'] ?? '');
        if ($cas !== '') {
            $entered = [];
            foreach ((array) ($chem['sources'] ?? []) as $s) {
                $entered[trim((string) ($s['cas_entered'] ?? ''))] = true;
            }
            foreach ((array) ($after['trade_secret_conflicts'] ?? []) as $ts) {
                $tsCas = is_array($ts) ? trim((string) ($ts['cas_number'] ?? '')) : '';
                if ($tsCas !== '' && (TSCAService::normaliseCas($tsCas) === $cas || isset($entered[$tsCas]))) {
                    return $no(self::REASON_TRADE_SECRET);
                }
            }
        }
        $hits        = array_merge(self::matchListed($chem, $before), self::matchListed($chem, $after));
        $namedBefore = self::namedSet($before);
        foreach ($hits as $e) {
            if (array_key_exists((string) ($e['chemical_name'] ?? ''), $namedBefore)) {
                return $no(self::REASON_BOUND);
            }
        }
        if ($hits !== []) {
            return $no(self::REASON_NO_TYPE);
        }

        $auto   = array_values(array_filter((array) ($chem['sources'] ?? []), static fn ($s): bool => ($s['kind'] ?? '') === 'auto'));
        $manual = array_values(array_filter((array) ($chem['sources'] ?? []), static fn ($s): bool => ($s['kind'] ?? '') === 'manual'));
        if ($auto !== []) {
            // The SDS tests each composition row against 0.01 % on its own (a CAS typed
            // two ways is two rows): below when every row of the chemical is below it.
            $inComp = false;
            $max    = 0.0;
            $seen   = [];
            foreach ($auto as $s) {
                $c = trim((string) ($s['cas_entered'] ?? ''));
                if ($c !== '' && array_key_exists($c, $compByCas) && !isset($seen[$c])) {
                    $seen[$c] = true;
                    $inComp   = true;
                    foreach ((array) $compByCas[$c] as $rowPct) {
                        $max = max($max, (float) $rowPct);
                    }
                }
            }
            if ($inComp && $max < 0.01) {
                return $no(self::REASON_BELOW);
            }
            if (!$inComp) {
                $allHaz = true;
                foreach ($auto as $s) {
                    $allHaz = $allHaz && !empty($rmFlags[(int) ($s['rm'] ?? 0)]['hazardous_no_cas']);
                }
                return $no($allHaz ? self::REASON_HAZ_NO_CAS : self::REASON_NOT_IN_COMP);
            }
        }
        foreach ($manual as $s) {
            if (empty($rmFlags[(int) ($s['rm'] ?? 0)]['is_prop65'])) {
                return $no(self::REASON_RM_FLAG_OFF);
            }
            if (!empty($s['override'])) {
                if (trim((string) ($s['name'] ?? '')) === '') {
                    return $no(self::REASON_NO_NAME);
                }
            } elseif (empty($s['legacy']) && empty($s['list_match'])) {
                // The SDS looks the CAS up exactly as typed (trimmed): "0050-00-0" is not "50-00-0".
                $entered = trim((string) ($s['cas_entered'] ?? ''));
                $listCas = (string) (($chem['list_cas'] ?? '') !== '' ? $chem['list_cas'] : $cas);
                if ($entered !== '' && $listCas !== '' && strcasecmp($entered, $listCas) !== 0 && !empty($chem['on_list'])) {
                    return $no(sprintf(self::REASON_CAS_FORM, $entered, $listCas));
                }
                return $no(self::REASON_NOT_ON_LIST);
            }
        }
        return $no(self::REASON_OTHER);
    }

    /**
     * The names under which the SDS warning prints this chemical: the names
     * of its listed entries (by CAS, or by name for a name-only chemical) in
     * the result before the liquid filter and after it, kept when the printed
     * cancer or reproductive list has them. name => trace mark; [] = not
     * printed.
     */
    public static function printedNames(array $chem, ?array $after, ?array $before): array
    {
        $after  ??= [];
        $before ??= $after;
        $printed = self::namedSet($after);
        $out     = [];
        foreach (array_merge(self::matchListed($chem, $before), self::matchListed($chem, $after)) as $e) {
            $n = (string) ($e['chemical_name'] ?? '');
            if (array_key_exists($n, $printed)) {
                $out[$n] = $printed[$n];
            }
        }
        return $out;
    }

    /** name => trace mark, over the cancer and reproductive lists of a Prop65Service result. */
    private static function namedSet(array $r): array
    {
        $out = [];
        foreach (array_merge((array) ($r['cancer_chemicals'] ?? []), (array) ($r['repro_chemicals'] ?? [])) as $n) {
            $n     = (string) $n;
            $trace = str_ends_with($n, ' (trace)');
            $out[$trace ? substr($n, 0, -strlen(' (trace)')) : $n] = $trace;
        }
        return $out;
    }

    /**
     * The listed_chemicals entries of a result that are this chemical (CAS,
     * or name for a name-only one). An entry carries the CAS as the raw
     * material has it, so the CAS of the chemical's sources counts too (a
     * CAS with hidden characters the SDS matched to the list). A chemical
     * with a CAS that also has manual entries without a CAS (a name-only
     * entry named as its list row, nameListCas()) is matched by their names
     * too: the SDS lists those entries without a CAS.
     */
    private static function matchListed(array $chem, array $r): array
    {
        $cas  = (string) ($chem['cas'] ?? '');
        $key  = (string) ($chem['key'] ?? '');
        $name = str_starts_with($key, 'name:') ? substr($key, 5) : mb_strtolower(trim((string) ($chem['name'] ?? '')));
        $entered   = [];
        $nameOnly  = [];
        if ($cas !== '') {
            foreach ((array) ($chem['sources'] ?? []) as $s) {
                $c = trim((string) ($s['cas_entered'] ?? ''));
                if ($c !== '') {
                    $entered[$c] = true;
                } elseif (($s['kind'] ?? '') === 'manual' && trim((string) ($s['name'] ?? '')) !== '') {
                    $nameOnly[mb_strtolower(trim((string) $s['name']))] = true;
                }
            }
        }
        $out  = [];
        foreach ((array) ($r['listed_chemicals'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $raw   = trim((string) ($e['cas_number'] ?? ''));
            $ecas  = TSCAService::normaliseCas($raw);
            $ename = mb_strtolower(trim((string) ($e['chemical_name'] ?? '')));
            $hit   = $cas !== ''
                ? ($ecas === $cas || ($raw !== '' && isset($entered[$raw])) || ($ecas === '' && isset($nameOnly[$ename])))
                : ($ecas === '' && $ename === $name);
            if ($hit) {
                $out[] = $e;
            }
        }
        return $out;
    }

    /** Unknown percentage in a CSV / PDF (plain ASCII: Excel opens a CSV without a BOM as Windows-1252). */
    public const UNKNOWN_PCT_PLAIN = 'n/a';

    /**
     * A percentage as the page prints it: up to 4 decimals, '<0.0001%' below
     * that, $unknown ('—' on the page, UNKNOWN_PCT_PLAIN in a CSV or PDF)
     * when unknown.
     */
    public static function formatPct(?float $pct, string $unknown = '—'): string
    {
        if ($pct === null) {
            return $unknown;
        }
        if ($pct <= 0.0) {
            return '0%';
        }
        if ($pct < 0.0001) {
            return '<0.0001%';
        }
        return rtrim(rtrim(number_format($pct, 4, '.', ''), '0'), '.') . '%';
    }

    /**
     * Conc. column of the Prop 65 shipping report: a trace amount; (sprintf) a
     * chemical only Manual entries bring in; a raw material lists it without
     * a percentage (nothing else known, or (sprintf) what the others give).
     */
    public const REPORT_TRACE    = 'trace';
    public const REPORT_UP_TO    = 'up to %s';
    public const REPORT_UNKNOWN  = 'unknown';
    public const REPORT_AT_LEAST = 'at least %s';

    /**
     * The Conc. column of the Prop 65 shipping report, CSV and PDF (owner,
     * 2026-12-17: "list concentration of the cas number in the finished good
     * in the Conc. column. List trace if it's listed as a trace amount"):
     *
     *  - "trace" when it is a trace amount by the SDS's own rule
     *    (Prop65Service::analyse(), per printed name: a name gets "(trace)"
     *    only when every entry printed under it is trace: each composition
     *    row, which adds up every raw material, below the setting
     *    prop65.auto_trace_threshold_pct on its own, each Manual entry the SDS
     *    reads marked trace). When the SDS warning names the chemical, exactly
     *    as the warning marks it (sdsColumn()'s 'trace', "Yes (trace)": every
     *    name it is printed under marked, so an Override synonym's Trace tick
     *    decides for a carbon black bound in a liquid). When only the warning
     *    before the liquid filter names it (carbon black / titanium dioxide
     *    bound in a liquid), exactly as that warning marks it
     *    ('trace_unfiltered'; verifiers, 2026-12-17: a Manual entry on the
     *    raw material of its auto row, which the sources do not show, R3CBSAME).
     *    Both warnings skip a composition row below 0.01 %, so that row never
     *    drops the mark (only matters with a threshold below 0.01 %: carbon
     *    black at 0.008 % bound, plus a Manual entry with Trace ticked, is
     *    "trace" at 0.005 %; the note says so, VCC1).
     *    When no warning names it (below 0.01 % in the product, trade secret,
     *    not on the list, ...), the same rule on its own entries: every
     *    composition row of it ('conc_rows'; a CAS typed two ways is two rows)
     *    below $threshold and every Manual entry of it that the SDS reads
     *    ('sds_reads'; also one on a raw material that lists the CAS as a
     *    constituent, which is not a source: 'hidden_manual') marked trace;
     *    a Manual entry the SDS ignores (raw material not marked Prop 65, CAS
     *    not on the list, ...) does not count.
     *    Brought in only by Manual entries: every one the SDS reads marked
     *    trace, or when it reads none, every one as marked (the SDS never
     *    compares a Manual entry's percentage with the threshold).
     *  - a raw material lists it in its composition without a percentage
     *    (pct_exact, pct_min and pct_max blank) on any of its rows of that
     *    CAS (the auto source's 'no_pct_row'; 'pct_in_rm' null, the last row's,
     *    for a source without it): row order does not matter (verifiers,
     *    2026-12-17: R3PBTW1 / R3PBTW2). The SDS counts that row as 0 %
     *    (Formula::resolveConstituentPct()), so its amount in the product is
     *    not known (verifiers, 2026-12-17: "trace" and "0%" claimed what
     *    nothing shows): "unknown", or "at least X%" when the other rows and
     *    raw materials give X % for certain (their lower bound, 'conc_min':
     *    a range's % Min, 0 for a row with % Max only; reviewers, 2026-12-17:
     *    lead 1-5 % at 10 % gave "at least 0.5%", now "at least 0.1%"; % Max
     *    only gives "unknown"). Unless the SDS
     *    warning marks it "(trace)" (the line above). Also for a CAS only
     *    Manual entries bring in (an Override entry for a CAS not on the
     *    list) whose composition rows come with such a row on a raw material
     *    of the product ('no_pct_comp'; X the sum of their lower bounds,
     *    'conc_min'; verifiers,
     *    2026-12-17: VLO1 "unknown", VLO3 "at least 0.2%", was "0%" / "0.2%").
     *  - otherwise its concentration in the product: the SDS composition
     *    value (spellings of one CAS summed, 'conc'), formatPct(); also for a
     *    CAS only Manual entries list (not on the list, Override) that is in
     *    the composition all the same;
     *  - brought in only by Manual entries (no measured concentration):
     *    "up to X%", X = the share of the product of the raw materials whose
     *    Manual entries list it (each raw material once), the figure the SDS
     *    uses for a Manual entry;
     *  - "n/a" when unknown (not in the SDS composition, SDS not computed).
     *
     * $chem: a chemical of chemistries() / computeFresh(); $threshold:
     * Prop65Service::autoTraceThresholdPct(), the value the SDS result was
     * computed with (it is part of every cache signature).
     */
    public static function reportConcentration(array $chem, float $threshold): string
    {
        $manual = array_values(array_filter((array) ($chem['sources'] ?? []), static fn ($s): bool => is_array($s) && ($s['kind'] ?? '') === 'manual'));
        // The Manual entries the SDS reads: sources, and those hidden behind their raw material's auto row ('hidden_manual').
        $read   = array_values(array_filter(array_merge($manual, array_filter((array) ($chem['hidden_manual'] ?? []), 'is_array')),
            static fn (array $s): bool => (bool) ($s['sds_reads'] ?? true)));
        $allTrace = static function (array $sources): bool {
            foreach ($sources as $s) {
                if (empty($s['rm_trace'])) {
                    return false;
                }
            }
            return true;
        };
        $conc  = isset($chem['conc']) ? (float) $chem['conc'] : null;
        $basis = $chem['conc_basis'] ?? null;
        // Its composition rows (buildChemistry()); a chemical without them (the safety net) its composition value.
        $rows  = isset($chem['conc_rows']) ? array_map('floatval', (array) $chem['conc_rows'])
            : ($basis === 'composition' && $conc !== null ? [$conc] : []);
        $sds   = (array) ($chem['sds'] ?? []);
        // The SDS's own trace mark: as its printed warning marks it, else as its warning before the
        // liquid filter does (bound in a liquid); null when neither names it.
        $mark  = !empty($sds['named']) ? !empty($sds['trace'])
            : (isset($chem['trace_unfiltered']) ? (bool) $chem['trace_unfiltered'] : null);
        // A composition source with a row of this CAS without a percentage on its raw material (its
        // amount is not known; a raw material at 0 % of the product adds nothing either way).
        $noPct = !empty($chem['no_pct_comp']);   // a CAS only Manual entries bring in, with such a row (buildChemistry())
        if (!$noPct && $basis === 'composition') {
            foreach ((array) ($chem['sources'] ?? []) as $s) {
                if (is_array($s) && ($s['kind'] ?? '') === 'auto'
                    && (!empty($s['no_pct_row']) || (array_key_exists('pct_in_rm', $s) && $s['pct_in_rm'] === null))
                    && (!isset($s['rm_pct']) || (float) $s['rm_pct'] > 0.0)) {
                    $noPct = true;
                    break;
                }
            }
        }

        if ($mark !== null) {
            $trace = $mark;
        } elseif ($noPct) {
            $trace = false;
        } elseif ($rows !== []) {
            $trace = max($rows) < $threshold && $allTrace($read);
        } else {
            $trace = $manual !== [] && $allTrace($read !== [] ? $read : $manual);
        }
        if ($trace) {
            return self::REPORT_TRACE;
        }
        if ($noPct) {
            // X: what the other rows give for certain, their lower bound ('conc_min': a range's % Min, 0 for
            // "% Max only"), not the composition value (a range's top). A result cached without it: as before.
            $known = array_key_exists('conc_min', $chem) && $chem['conc_min'] !== null ? (float) $chem['conc_min']
                : ($basis === 'composition' ? $conc : ($rows !== [] ? round(array_sum($rows), 6) : null));
            return $known !== null && $known >= 0.0001 ? sprintf(self::REPORT_AT_LEAST, self::formatPct($known)) : self::REPORT_UNKNOWN;
        }
        if ($rows !== []) {
            return self::formatPct($basis === 'composition' && $conc !== null ? $conc : round(array_sum($rows), 6));
        }
        if ($basis !== 'raw material') {
            return self::formatPct($conc, self::UNKNOWN_PCT_PLAIN);
        }
        $share = null;
        $seen  = [];
        foreach ($manual as $s) {
            $rm = (int) ($s['rm'] ?? 0);
            if (isset($s['rm_pct']) && !isset($seen[$rm])) {
                $seen[$rm] = true;
                $share     = ($share ?? 0.0) + (float) $s['rm_pct'];
            }
        }
        // A chemical the SDS names without a listing (buildChemistry()'s safety net) has no sources: its entry's figure.
        $share ??= $conc;
        return $share !== null ? sprintf(self::REPORT_UP_TO, self::formatPct(round($share, 6))) : self::UNKNOWN_PCT_PLAIN;
    }

    /**
     * The report's Conc. column explained: after "Concentration:" in the
     * CSV's header lines, after "Conc.:" in the PDF's note. $threshold: the
     * trace threshold the report used, null when not known. States the rule
     * as applied (reportConcentration(); verifiers, 2026-12-17): "trace"
     * follows the SDS's own "(trace)" mark; for carbon black / titanium
     * dioxide bound in a liquid, the mark of the warning before the SDS
     * leaves them out ('trace_unfiltered'; that warning skips composition
     * rows below 0.01 %, so with a threshold below 0.01 % a 0.008 % row plus
     * a Manual entry with Trace ticked is "trace": verifiers, 2026-12-17,
     * VCC1). Where the SDS names the chemical nowhere, the same rule: each
     * composition row (which adds up all raw materials, so two raw materials
     * at 0.05 % each are 0.1 %, not trace) below the threshold and each
     * manual entry the SDS uses with Trace ticked (one it does not use does
     * not count). Also why a row says "unknown" or "at least X%". Plain
     * ASCII (Excel opens a CSV without a BOM as Windows-1252). Three lines at
     * most in the PDF.
     */
    public static function reportConcentrationNote(?float $threshold): string
    {
        $setting = 'the Auto-Trace Threshold in Admin Settings' . ($threshold !== null ? ' (' . self::formatPct($threshold) . ')' : '');
        return 'The chemical\'s concentration in the product (its SDS composition). '
            . '"trace": the SDS marks it "(trace)" in its Prop 65 warning (carbon black / titanium dioxide bound in a liquid: as marked there '
            . 'before the SDS leaves them out); when the SDS does not name it at all, each of its composition rows '
            . '(all raw materials added up) is below ' . $setting . ' and each manual entry the SDS uses has Trace ticked. '
            . '"up to X%": only manual entries list it; X is those raw materials\' share of the product. '
            . '"unknown" or "at least X%": a raw material lists it without a percentage; X is the least its other rows and raw materials give.';
    }

    /**
     * The search box as a CAS number, canonical (TSCAService::normaliseCas:
     * pasted spaces and dashes folded, zero padding dropped), or null. A
     * leading "CAS", "CAS No.", "CAS-No.", "CAS number", "CAS RN", "CAS#"
     * (with or without a colon) is ignored, and digits only (1333864) are
     * read as a CAS when the check digit is right.
     */
    public static function queryCas(string $q): ?string
    {
        $q = (string) (preg_replace('/^\s*cas[\s.\p{Pd}]*(?:number|no|nr|rn|#)?[\s.]*[:#]?\s*/iu', '', $q) ?? $q);
        $n = TSCAService::normaliseCas($q);
        if (preg_match(TSCAService::CAS_PATTERN, $n)) {
            return $n;
        }
        if (preg_match('/^\d{5,10}$/', $n)) {
            $first = ltrim(substr($n, 0, -3), '0');
            $cas   = ($first === '' ? '0' : $first) . '-' . substr($n, -3, 2) . '-' . substr($n, -1);
            return self::casCheckDigitOk($cas) ? $cas : null;
        }
        return null;
    }

    private static function casCheckDigitOk(string $cas): bool
    {
        if (!preg_match('/^(\d{1,7})-(\d{2})-(\d)$/', $cas, $m)) {
            return false;
        }
        $digits = $m[1] . $m[2];
        $sum    = 0;
        $weight = 1;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $sum += (int) $digits[$i] * $weight++;
        }
        return $sum % 10 === (int) $m[3];
    }

    /** Pack-stripped, trimmed, upper-cased code (MySQL compares codes case- and trailing-space-insensitively). */
    public static function codeKey(string $code): string
    {
        return RawMaterial::baseKey($code);
    }

    /* ==================================================================
     *  3. The data snapshot ("world") loaded once per request
     * ================================================================*/

    /** Everything the lookup reads, loaded in a handful of queries. */
    private function world(): array
    {
        if ($this->world !== null) {
            return $this->world;
        }
        $db = $this->db;
        $w  = [];

        // Prop 65 list + settings
        $w['list'] = [];
        $w['listCanon'] = [];
        foreach ($db->fetchAll("SELECT cas_number, chemical_name, toxicity_type FROM prop65_list") as $r) {
            $cas = (string) $r['cas_number'];
            $w['list'][$cas] = ['cas_number' => $cas, 'chemical_name' => (string) $r['chemical_name'], 'toxicity_type' => (string) $r['toxicity_type']];
            $w['listCanon'][TSCAService::normaliseCas(trim($cas))] ??= $cas;
        }
        $w['listByName'] = self::listByName($w['list']);
        $w['threshold'] = Prop65Service::autoTraceThresholdPct();
        $set = $db->fetch("SELECT `value` FROM settings WHERE `key` = 'sds.inhalation_only_cas'");
        $w['inhalSetting'] = (string) ($set['value'] ?? '');
        $w['inhal'] = SDSGenerator::getInhalationOnlyCas();

        // Finished goods and their current formulas (Formula::findCurrentByFinishedGood: highest version)
        $w['fg'] = [];
        $w['fgByCode'] = [];
        foreach ($db->fetchAll("SELECT id, product_code, description, is_active, updated_at FROM finished_goods ORDER BY id") as $r) {
            $id = (int) $r['id'];
            $w['fg'][$id] = [
                'id' => $id, 'code' => (string) $r['product_code'], 'description' => (string) $r['description'],
                'active' => (int) $r['is_active'] === 1, 'updated_at' => (string) $r['updated_at'],
            ];
            $w['fgByCode'][self::upper($r['product_code'])] ??= $id;
        }
        $w['chosen']  = [];
        $w['formula'] = [];
        foreach ($db->fetchAll(
            "SELECT id, finished_good_id, version, created_at, updated_at FROM formulas
              WHERE is_current = 1 ORDER BY finished_good_id, version DESC, id DESC"
        ) as $r) {
            $fid  = (int) $r['id'];
            $fgId = (int) $r['finished_good_id'];
            $w['formula'][$fid] = ['fg' => $fgId, 'sig' => $fid . '/' . $r['version'] . '/' . $r['created_at'] . '/' . $r['updated_at']];
            if (isset($w['fg'][$fgId]) && !isset($w['chosen'][$fgId])) {
                $w['chosen'][$fgId] = $fid;
            }
        }
        $w['lines'] = [];
        $stmt = $db->query(
            "SELECT fl.formula_id, fl.raw_material_id, fl.finished_good_component_id, fl.pct
               FROM formula_lines fl
               JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1
              ORDER BY fl.formula_id, fl.sort_order, fl.id"
        );
        while ($r = $stmt->fetch(\PDO::FETCH_NUM)) {
            $w['lines'][(int) $r[0]][] = [
                $r[2] === null && $r[1] !== null ? (int) $r[1] : null,
                $r[2] !== null ? (int) $r[2] : null,
                (float) $r[3],
            ];
        }

        // Raw materials + constituents
        $hasNr     = RawMaterial::hasSdsNotRequiredColumn($db);
        $hasResale = RawMaterial::hasIsResaleColumn($db);
        $w['rm'] = [];
        $w['rmByCode'] = [];
        $w['rmByBase'] = [];
        foreach ($db->fetchAll(
            "SELECT id, internal_code, supplier_product_name, physical_state, hazardous_no_cas, is_prop65,
                    prop65_data, prop65_chemical_name, prop65_toxicity_types, updated_at"
            . ($hasNr ? ', sds_not_required' : ', 0 AS sds_not_required')
            . ($hasResale ? ', is_resale' : ', 0 AS is_resale')
            . " FROM raw_materials ORDER BY id"
        ) as $r) {
            $id = (int) $r['id'];
            $r['id'] = $id;
            $w['rm'][$id] = $r;
            $w['rmByCode'][self::upper($r['internal_code'])] ??= $id;
            $w['rmByBase'][self::codeKey((string) $r['internal_code'])][] = $id;
        }
        $w['cons'] = [];
        $stmt = $db->query(
            "SELECT raw_material_id, cas_number, chemical_name, pct_min, pct_max, pct_exact, is_trade_secret, updated_at
               FROM raw_material_constituents ORDER BY raw_material_id, sort_order, id"
        );
        while ($r = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $w['cons'][(int) $r['raw_material_id']][] = $r;
        }
        $w['collate'] = $this->collationMatches($w);
        $w['cpd'] = [];
        foreach ($db->fetchAll(
            "SELECT cas_number, MAX(updated_at) AS max_upd FROM competent_person_determinations WHERE is_active = 1 GROUP BY cas_number"
        ) as $r) {
            $w['cpd'][(string) $r['cas_number']] = (string) $r['max_upd'];
        }

        // Aliases
        $w['alias'] = [];
        $w['aliasByCode'] = [];
        $w['aliasesByBase'] = [];
        foreach ($db->fetchAll("SELECT id, customer_code, description, internal_code, internal_code_base FROM aliases ORDER BY id") as $r) {
            $id = (int) $r['id'];
            $w['alias'][$id] = $r;
            $w['aliasByCode'][self::upper($r['customer_code'])] ??= $id;
            $w['aliasesByBase'][self::codeKey((string) $r['internal_code_base'])][] = $id;
        }

        // Private label items (active); custom codes indexed for the shipment / search resolver.
        // raw_material_id: migration 077 (an item made from a raw material), named once it exists.
        $w['pl'] = [];
        $w['plByCode'] = [];
        try {
            $plRm = \SDS\Models\PrivateLabelItem::hasRawMaterialColumn($db) ? 'i.raw_material_id' : 'NULL AS raw_material_id';
            foreach ($db->fetchAll(
                "SELECT i.id, i.manufacturer_id, i.finished_good_id, {$plRm}, i.alias_id, i.custom_code, i.custom_description,
                        m.name AS manufacturer_name, a.customer_code AS alias_customer_code, a.description AS alias_description
                   FROM private_label_items i
                   JOIN manufacturers m ON m.id = i.manufacturer_id
                   LEFT JOIN aliases a ON a.id = i.alias_id
                  WHERE i.is_active = 1
                  ORDER BY i.id"
            ) as $r) {
                $w['pl'][(int) $r['id']] = $r;
                $cc = self::upper($r['custom_code'] ?? '');
                if ($cc !== '') {
                    $w['plByCode'][$cc][] = (int) $r['id'];
                }
            }
        } catch (\Throwable $e) {
            // before migration 051: no private label registry
        }

        // No SDS required bases + resale items. The raw-material flag and
        // (migration 075) the "No SDS required items" list: a shipped code
        // marked either way has nothing to evaluate (NoSdsItems::bases()).
        $w['noSds'] = NoSdsItems::bases($db);
        $published = [];
        try {
            foreach ($db->fetchAll(
                "SELECT DISTINCT raw_material_id FROM sds_versions
                  WHERE raw_material_id IS NOT NULL AND alias_id IS NULL AND finished_good_id IS NULL
                    AND status = 'published' AND is_deleted = 0"
            ) as $r) {
                $published[(int) $r['raw_material_id']] = true;
            }
        } catch (\Throwable $e) {
            // before migration 042
        }
        $w['publishedResale'] = $published;
        $w = self::resaleModel($w);
        $this->world = $w;
        return $w;
    }

    private static function upper(mixed $code): string
    {
        return strtoupper(trim((string) $code));
    }

    /**
     * Prop 65 list rows by name (trimmed, lower case) => the list CAS of
     * every row with that name (one per canonical CAS).
     *
     * @param array<string, array> $list prop65_list rows keyed by CAS
     * @return array<string, list<string>>
     */
    public static function listByName(array $list): array
    {
        $out = [];
        foreach ($list as $cas => $row) {
            $n = mb_strtolower(trim((string) ($row['chemical_name'] ?? '')));
            if ($n !== '') {
                $out[$n][TSCAService::normaliseCas(trim((string) $cas))] ??= (string) $cas;
            }
        }
        return array_map('array_values', $out);
    }

    /**
     * The list CAS of a manual entry without a CAS (a name-only entry, or an
     * Override entry with only a name) whose name is the name of exactly one
     * Prop 65 list row (trimmed, case ignored), else null. The SDS prints such
     * an entry under its name, the name the list row prints too, so it is the
     * same chemical as that CAS: one row per item, one in a CAS search
     * (rawMaterialsListingCas() finds it by that name) and one in the
     * report's chemical summary (lead, 2026-12-16).
     */
    public static function nameListCas(string $name, array $listByName): ?string
    {
        $n = mb_strtolower(trim($name));
        $hits = $n !== '' ? ($listByName[$n] ?? []) : [];
        return count($hits) === 1 ? (string) $hits[0] : null;
    }

    /**
     * CAS numbers the SDS matches to a Prop 65 list row although their text
     * differs from it (verifier, 2026-12-16): the SDS looks a composition CAS
     * and a manual entry CAS up in SQL (prop65_list.cas_number = ?), and the
     * column collation ignores no-break and zero-width spaces and a BOM, and
     * reads full-width digits as digits. The raw material edit page compares
     * the text exactly, so it does not show them. Entered CAS (trimmed) =>
     * the list CAS it matches; only where the trimmed text is not itself on
     * the list. The same SQL comparison as the SDS, done once per request.
     */
    private function collationMatches(array $w): array
    {
        $out = [];
        try {
            foreach ($this->db->fetchAll(
                "SELECT rmc.cas_number AS entered, p.cas_number AS list_cas
                   FROM raw_material_constituents rmc
                   JOIN prop65_list p ON p.cas_number = rmc.cas_number
                  WHERE BINARY rmc.cas_number <> BINARY p.cas_number"
            ) as $r) {
                $entered = trim((string) $r['entered']);
                if ($entered !== '' && !isset($w['list'][$entered]) && isset($w['list'][(string) $r['list_cas']])) {
                    $out[$entered] ??= (string) $r['list_cas'];
                }
            }
            // Manual entries (JSON): the SDS trims the CAS and looks it up the same way.
            $manual = [];
            foreach ($w['rm'] as $rm) {
                if (empty($rm['prop65_data'])) {
                    continue;
                }
                foreach (self::storedManualEntries($rm, false) as $e) {
                    $c = is_array($e) ? trim((string) ($e['cas_number'] ?? '')) : '';
                    if ($c !== '' && !isset($w['list'][$c]) && !isset($out[$c])) {
                        $manual[$c] = true;
                    }
                }
            }
            foreach (array_chunk(array_map('strval', array_keys($manual)), 500) as $chunk) {
                $derived = implode(' UNION ALL ', array_fill(0, count($chunk), 'SELECT ? AS entered'));
                foreach ($this->db->fetchAll(
                    "SELECT t.entered, p.cas_number AS list_cas FROM ({$derived}) t JOIN prop65_list p ON p.cas_number = t.entered",
                    $chunk
                ) as $r) {
                    $entered = (string) $r['entered'];
                    if (isset($manual[$entered]) && isset($w['list'][(string) $r['list_cas']])) {
                        $out[$entered] ??= (string) $r['list_cas'];
                    }
                }
            }
        } catch (\Throwable $e) {
            // a database without these tables: nothing beyond the exact matches
        }
        return $out;
    }

    /**
     * Resale items. Candidates per pack-stripped base as bulk publish has
     * them (computeEligibleResaleItems; each gets a resale SDS of its own):
     * not marked No SDS required, and the alias representative of a base
     * that has aliases (lowest id), or a CMS Resale GL item, or with a
     * published resale sheet; never the base of a finished good with a
     * current formula, never a base whose representative is marked No SDS
     * required.
     *
     * The base's row (resaleByBase): when the base has aliases, the alias
     * representative, lowest id, whose sheet the aliases get (AliasResolver,
     * AliasPublisher, the send path for an alias); otherwise the raw material
     * the send path picks for the bare base code (published resale sheet
     * first, then the code that is the base, then the lowest id). The base's
     * other candidates are folded into it when their Prop 65 inputs are the
     * same (pack variants with the same data: the same SDS result), and get a
     * resale item of their own when they differ, so no candidate's SDS is
     * left out of a CAS search.
     *
     * Adds: resaleCands (base => candidate ids, ascending), resaleByBase
     * (base => representative id), resaleItems (raw material id of each item
     * => ['base', 'rep', 'variants', 'bare']; 'bare': the bare base code
     * resolves to this item, so it is shown under the base code), resaleItemOf
     * (candidate id => the id of its item).
     */
    private static function resaleModel(array $w): array
    {
        $fgWithFormula = [];
        foreach ($w['chosen'] as $fgId => $_) {
            $fgWithFormula[self::upper($w['fg'][$fgId]['code'])] = true;
        }
        $w['resaleCands'] = [];
        $w['resaleByBase'] = [];
        $w['resaleItems'] = [];
        $w['resaleItemOf'] = [];
        foreach ($w['rmByBase'] as $base => $ids) {
            $base = (string) $base;   // an all-digit base is an int array key
            if ($base === '' || isset($fgWithFormula[$base]) || isset($w['noSds'][$base])) {
                continue;
            }
            $hasAlias = isset($w['aliasesByBase'][$base]);
            $cands    = [];
            foreach ($ids as $i => $id) {
                $rm = $w['rm'][$id];
                if ((int) $rm['sds_not_required'] === 1) {
                    continue;
                }
                $isRep = $hasAlias && $i === 0;   // ids are in ascending order
                if ($isRep || (int) $rm['is_resale'] === 1 || isset($w['publishedResale'][$id])) {
                    $cands[] = $id;
                }
            }
            if ($cands === []) {
                continue;
            }
            $rep = $hasAlias ? $ids[0] : self::sendPick($w, $cands, $base);
            $w['resaleCands'][$base]  = $cands;
            $w['resaleByBase'][$base] = $rep;

            // Fold candidates with the same Prop 65 inputs; the representative's group first.
            $groups = [];
            foreach (array_merge([$rep], array_values(array_diff($cands, [$rep]))) as $id) {
                $groups[self::resaleDataKey($w, $id)][] = $id;
            }
            foreach ($groups as $members) {
                $head = $members[0];
                $w['resaleItems'][$head] = ['base' => $base, 'rep' => $head === $rep, 'variants' => array_slice($members, 1), 'bare' => false];
                foreach ($members as $id) {
                    $w['resaleItemOf'][$id] = $head;
                }
            }
            // The item the bare base code resolves to (resaleItemForCode()): only that one
            // is shown under the base code; the others under their own raw material code.
            $own  = $w['rmByCode'][$base] ?? null;
            $bare = ($own !== null && in_array($own, $cands, true)) ? $own : self::sendPick($w, $cands, $base);
            $w['resaleItems'][$w['resaleItemOf'][$bare]]['bare'] = true;
        }
        return $w;
    }

    /**
     * SDSAutoSendService::sendTargetForCode() order among a base's resale
     * candidates for a shipped (or searched) code: the one with a published
     * resale sheet first, then the one whose code is $codeUpper, then the
     * lowest id. (The send path orders every raw material of the base; a
     * non-candidate never gets a resale sheet, so only candidates are used.)
     */
    private static function sendPick(array $w, array $cands, string $codeUpper): int
    {
        usort($cands, static function (int $a, int $b) use ($w, $codeUpper): int {
            $pa = isset($w['publishedResale'][$a]) ? 0 : 1;
            $pb = isset($w['publishedResale'][$b]) ? 0 : 1;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $ea = self::upper($w['rm'][$a]['internal_code']) === $codeUpper ? 0 : 1;
            $eb = self::upper($w['rm'][$b]['internal_code']) === $codeUpper ? 0 : 1;
            return $ea !== $eb ? $ea <=> $eb : $a <=> $b;
        });
        return $cands[0];
    }

    /**
     * Everything of a raw material its resale SDS's Prop 65 result and its
     * Prop 65 listing are made from: physical state, the "Hazardous, but no
     * CAS provided" flag, the Prop 65 fields and the constituents. Two pack
     * variants with the same key get the same result.
     */
    private static function resaleDataKey(array $w, int $rmId): string
    {
        $rm    = $w['rm'][$rmId];
        $parts = [
            strtolower(trim((string) $rm['physical_state'])), (int) $rm['hazardous_no_cas'], (int) $rm['is_prop65'],
            (string) $rm['prop65_data'], (string) $rm['prop65_chemical_name'], (string) $rm['prop65_toxicity_types'],
        ];
        foreach ($w['cons'][$rmId] ?? [] as $c) {
            $parts[] = [(string) $c['cas_number'], (string) $c['chemical_name'], (string) $c['pct_min'], (string) $c['pct_max'],
                        (string) $c['pct_exact'], (int) $c['is_trade_secret']];
        }
        return sha1((string) json_encode($parts));
    }

    /* ==================================================================
     *  4. Listings, items, formula trees
     * ================================================================*/

    /**
     * A raw material's Prop 65 listing (the edit page rule) from the snapshot,
     * plus 'sds_only': constituents whose CAS the edit page does not show but
     * the SDS matches to the list (hidden characters in the CAS text,
     * collationMatches()), each as an auto row with 'list_cas' and
     * 'hidden_chars' ('raw material', or 'list' when the entered CAS is
     * clean and the list row's CAS has them). A manual entry the SDS
     * matches that way carries 'sds_list_cas' (= 'list_cas') and
     * 'hidden_chars', with the list row's name and types as the SDS prints
     * them (the edit page itself still shows it as before). A manual entry
     * without a CAS whose name is one list row's name carries
     * 'name_list_cas' (nameListCas()).
     *
     * @return array{auto: array, manual: array, sds_only: array}
     */
    public function rawMaterialListing(int $rmId): array
    {
        if (isset($this->listings[$rmId])) {
            return $this->listings[$rmId];
        }
        $w  = $this->world();
        $rm = $w['rm'][$rmId] ?? null;
        if ($rm === null) {
            return $this->listings[$rmId] = ['auto' => [], 'manual' => [], 'sds_only' => []];
        }
        $collate  = (array) ($w['collate'] ?? []);
        $cons     = $w['cons'][$rmId] ?? [];
        $listRows = [];
        $pseudo   = [];
        foreach ($cons as $c) {
            $cas = trim((string) $c['cas_number']);
            if ($cas !== '' && isset($w['list'][$cas])) {
                $listRows[$cas] = $w['list'][$cas];
            } elseif ($cas !== '' && isset($collate[$cas], $w['list'][$collate[$cas]])) {
                // the list row under the CAS as entered, so autoRows() finds the constituent
                $pseudo[$cas] = ['cas_number' => $cas] + $w['list'][$collate[$cas]];
            }
        }
        ksort($listRows, SORT_STRING);
        $auto    = self::autoRows($cons, array_values($listRows), (float) $w['threshold']);
        $autoCas = [];
        foreach ($auto as $a) {
            $autoCas[$a['cas_number']] = true;
        }
        ksort($pseudo, SORT_STRING);
        $sdsOnly = [];
        foreach (self::autoRows($cons, array_values($pseudo), (float) $w['threshold']) as $a) {
            // where the hidden characters are: in the CAS as entered, or (entered text clean) in the list row's CAS
            $where     = TSCAService::normaliseCas($a['cas_number']) === $a['cas_number'] ? 'list' : 'raw material';
            $sdsOnly[] = $a + ['list_cas' => $collate[$a['cas_number']], 'hidden_chars' => $where];
        }
        $manual = self::manualRows(self::storedManualEntries($rm, true), $autoCas, $w['list']);
        $byName = (array) ($w['listByName'] ?? self::listByName($w['list']));
        foreach ($manual as &$m) {
            if (!$m['list_match'] && !$m['is_override'] && $m['cas_number'] !== '' && isset($collate[$m['cas_number']], $w['list'][$collate[$m['cas_number']]])) {
                // The SDS finds the list row (its SQL collation ignores the hidden characters) and
                // prints that row's name and types: shown the same way, marked (lead, 2026-12-16).
                $lr = $w['list'][$collate[$m['cas_number']]];
                $m['sds_list_cas']      = (string) $lr['cas_number'];
                $m['list_cas']          = (string) $lr['cas_number'];
                $m['hidden_chars']      = TSCAService::normaliseCas($m['cas_number']) === $m['cas_number'] ? 'list' : 'raw material';
                $m['display_name']      = (string) $lr['chemical_name'];
                $m['display_types_raw'] = (string) $lr['toxicity_type'];
                $m['display_types']     = Prop65Service::normaliseTypes((string) $lr['toxicity_type']);
            } elseif ($m['is_override'] && $m['cas_number'] !== '' && self::hasHiddenChars($m['cas_number'])
                && preg_match('/^\d{2,7}-\d{2}-\d$/', TSCAService::normaliseCas($m['cas_number'])) === 1) {
                // An Override entry pasted with hidden characters: the SDS prints the typed name and
                // types, so only the CAS text is marked and shown clean (lead, 2026-12-16, round 4).
                $m['list_cas']     = TSCAService::normaliseCas($m['cas_number']);
                $m['hidden_chars'] = 'raw material';
            } elseif ($m['cas_number'] === '' && ($nameCas = self::nameListCas((string) $m['display_name'], $byName)) !== null) {
                $m['name_list_cas'] = $nameCas;   // a name-only entry named as one list row: that chemical
            }
        }
        unset($m);
        return $this->listings[$rmId] = ['auto' => $auto, 'manual' => $manual, 'sds_only' => $sdsOnly];
    }

    /** True when the listing has anything: an edit page row, or a CAS only the SDS matches. */
    private static function listingHasAny(array $l): bool
    {
        return $l['auto'] !== [] || $l['manual'] !== [] || ($l['sds_only'] ?? []) !== [];
    }

    /** Raw material ids whose listing names this canonical CAS (auto or manual), with the entries. */
    public function rawMaterialsListingCas(string $cas, ?string $listName = null): array
    {
        $w      = $this->world();
        $nameLc = $listName !== null && trim($listName) !== '' ? mb_strtolower(trim($listName)) : null;
        $out    = [];
        foreach ($w['rm'] as $rmId => $rm) {
            $hasCons  = isset($w['cons'][$rmId]);
            $hasManual = !empty($rm['prop65_data']) || !empty($rm['prop65_chemical_name']);
            if (!$hasCons && !$hasManual) {
                continue;
            }
            $l    = $this->rawMaterialListing($rmId);
            $hits = [];
            foreach ($l['auto'] as $a) {
                if (TSCAService::normaliseCas($a['cas_number']) === $cas) {
                    $hits[] = ['kind' => 'auto'] + $a;
                }
            }
            foreach ($l['sds_only'] as $a) {   // CAS with hidden characters the SDS still matches
                if (TSCAService::normaliseCas($a['list_cas']) === $cas) {
                    $hits[] = ['kind' => 'auto'] + $a;
                }
            }
            foreach ($l['manual'] as $m) {
                $mCas = (string) ($m['sds_list_cas'] ?? $m['cas_number']);
                $hit  = $mCas !== ''
                    ? TSCAService::normaliseCas($mCas) === $cas
                    : ($nameLc !== null && mb_strtolower(trim($m['display_name'])) === $nameLc);
                if ($hit) {
                    $hits[] = ['kind' => 'manual'] + $m;
                }
            }
            if ($hits !== []) {
                $out[$rmId] = $hits;
            }
        }
        return $out;
    }

    /**
     * Raw material occurrences in a finished good's current formula tree, as
     * FormulaCalcService::calculate() expands it (sub-components through
     * their current formula, scaled by the line %; a component already in
     * the chain or without a current formula is skipped).
     *
     * @return list<array{rm:int, path:list<int>, pct:float}> path = finished good ids of the sub-components
     */
    public function occurrences(int $fgId): array
    {
        if (isset($this->occurrenceMemo[$fgId])) {
            return $this->occurrenceMemo[$fgId];
        }
        $w   = $this->world();
        $fid = $w['chosen'][$fgId] ?? null;
        $out = [];
        if ($fid !== null) {
            $this->walk($fid, [], 1.0, $out);
        }
        return $this->occurrenceMemo[$fgId] = $out;
    }

    private function walk(int $formulaId, array $ancestors, float $scale, array &$out): void
    {
        $w = $this->world;
        foreach ($w['lines'][$formulaId] ?? [] as [$rm, $fg, $pct]) {
            if ($fg !== null) {
                if (in_array($fg, $ancestors, true)) {
                    continue;
                }
                $sub = $w['chosen'][$fg] ?? null;
                if ($sub === null) {
                    continue;
                }
                $this->walk($sub, array_merge($ancestors, [$fg]), $scale * $pct / 100.0, $out);
                continue;
            }
            if ($rm === null || !isset($w['rm'][$rm])) {
                continue;
            }
            $out[] = ['rm' => $rm, 'path' => $ancestors, 'pct' => $pct * $scale];
        }
    }

    /**
     * Every item, keyed 'fg:<id>' / 'resale:<rm id>' / 'pl:<id>':
     * type, code, description, aliases, the chemistry source ('fg:<id>' or
     * 'rm:<id>'), link, and for private label the manufacturer and the
     * finished good it is made from (and how its code was chosen); for a
     * resale item its raw material and the pack variants folded into it,
     * and for an extra row of a base (a pack variant whose data differs) the
     * base's row ('base_row': key, the code it is shown under).
     */
    public function items(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }
        $w     = $this->world();
        $items = [];
        foreach ($w['chosen'] as $fgId => $_) {
            if ($w['fg'][$fgId]['active']) {
                $items['fg:' . $fgId] = $this->fgItem($fgId);
            }
        }
        foreach ($w['resaleItems'] as $rmId => $ri) {
            $rm   = $w['rm'][$rmId];
            $full = trim((string) $rm['internal_code']);
            // The base's row carries the aliases, and the base code when the bare code
            // resolves to it (else its own code: typing the code shown opens the row);
            // an extra row (a pack variant whose data differs) its own code.
            $code = ($ri['rep'] && !empty($ri['bare'])) ? strip_pack_extension($full) : $full;
            $desc = trim((string) ($rm['supplier_product_name'] ?? ''));
            $items['resale:' . $rmId] = [
                'key' => 'resale:' . $rmId, 'type' => 'resale', 'id' => $rmId, 'code' => $code, 'description' => $desc !== '' ? $desc : $code,
                'aliases' => $ri['rep'] ? $this->aliasesFor((string) $ri['base']) : [], 'source' => 'rm:' . $rmId,
                'link' => '/raw-materials/' . $rmId . '/edit', 'manufacturer' => null, 'made_from' => null,
                'rm_code' => $full, 'base' => (string) $ri['base'], 'rep' => $ri['rep'],
                'variants' => array_map(static fn (int $v): array => ['id' => $v, 'code' => trim((string) $w['rm'][$v]['internal_code'])], $ri['variants']),
            ];
        }
        // An extra row (a pack variant whose data differs) names the base's row by the
        // code it is shown under (RSX-1 when the bare code RSX resolves elsewhere).
        foreach ($w['resaleItems'] as $rmId => $ri) {
            $repId = $w['resaleByBase'][$ri['base']] ?? null;
            if (!$ri['rep'] && $repId !== null && isset($items['resale:' . $repId])) {
                $items['resale:' . $rmId]['base_row'] = ['key' => 'resale:' . $repId, 'code' => $items['resale:' . $repId]['code']];
            }
        }
        foreach ($w['pl'] as $plId => $pl) {
            $rmId = (int) ($pl['raw_material_id'] ?? 0);
            if ($rmId > 0) {   // made from a raw material (migration 077): listed while it can be published
                if ($this->plRawMaterialUsable($rmId)) {
                    $items['pl:' . $plId] = $this->plItem($plId);
                }
                continue;
            }
            $fgId = (int) $pl['finished_good_id'];
            if (isset($items['fg:' . $fgId])) {   // else the finished good is inactive or has no current formula: nothing publishes
                $items['pl:' . $plId] = $this->plItem($plId);
            }
        }
        return $this->items = $items;
    }

    /**
     * A private label item made from this raw material (migration 077) can be
     * published: the raw material exists, is not marked No SDS required, and
     * its code before the first hyphen is not a finished good with a current
     * formula (the publish gates, PrivateLabelPublisher::rawMaterialBlock()).
     */
    private function plRawMaterialUsable(int $rmId): bool
    {
        $w  = $this->world();
        $rm = $w['rm'][$rmId] ?? null;
        if ($rm === null || (int) $rm['sds_not_required'] === 1) {
            return false;
        }
        $fgId = $w['fgByCode'][self::upper(AliasResolver::stripPack((string) $rm['internal_code']))] ?? null;
        return $fgId === null || !isset($w['chosen'][$fgId]);
    }

    /** Why a private label item made from this raw material is not evaluated (plRawMaterialUsable() is false), for messages. */
    private function plRawMaterialUnusableText(int $rmId): string
    {
        $w  = $this->world();
        $rm = $w['rm'][$rmId] ?? null;
        if ($rm === null) {
            return 'which no longer exists';
        }
        if ((int) $rm['sds_not_required'] === 1) {
            return 'which is marked No SDS required';
        }
        return 'whose code is that of finished good ' . AliasResolver::stripPack((string) $rm['internal_code']) . ', which has a current formula';
    }

    /** What a private label item is made from, for labels: the finished good's code, or "raw material CODE" (migration 077). */
    private static function madeFromText(array $item): string
    {
        return (($item['made_from']['type'] ?? 'fg') === 'rm' ? 'raw material ' : '') . $item['made_from']['code'];
    }

    /** The item of a finished good (also one left out of items(): inactive, or no current formula). */
    private function fgItem(int $fgId): array
    {
        $fg = $this->world()['fg'][$fgId];
        return [
            'key' => 'fg:' . $fgId, 'type' => 'fg', 'id' => $fgId, 'code' => $fg['code'], 'description' => $fg['description'],
            'aliases' => $this->aliasesFor(self::upper($fg['code'])), 'source' => 'fg:' . $fgId,   // AliasResolver: internal_code_base = product_code
            'link' => '/finished-goods/' . $fgId . '/edit', 'manufacturer' => null, 'made_from' => null,
            'inactive' => !$fg['active'],
        ];
    }

    /**
     * The item of an active private label item (also one whose finished good is left out of items()).
     * One made from a raw material (migration 077) has that raw material's own chemistry, the
     * source a resale item of it has ('rm:<id>', or the item a pack variant with the same data is
     * folded into), whether or not the raw material is a resale item; made_from type 'rm'.
     */
    private function plItem(int $plId): array
    {
        $w    = $this->world();
        $pl   = $w['pl'][$plId];
        $rmId = (int) ($pl['raw_material_id'] ?? 0);
        if ($rmId > 0) {
            $rm   = $w['rm'][$rmId] ?? ['internal_code' => '#' . $rmId, 'supplier_product_name' => ''];
            $code = trim((string) $rm['internal_code']);
            $id   = PrivateLabelPublisher::resolveIdentity($pl + ['rm_internal_code' => $code, 'rm_description' => (string) ($rm['supplier_product_name'] ?? '')]);
            $made = ['type' => 'rm', 'id' => $rmId, 'code' => $code];
            $src  = 'rm:' . ($w['resaleItemOf'][$rmId] ?? $rmId);
        } else {
            $fgId = (int) $pl['finished_good_id'];
            $fg   = $w['fg'][$fgId] ?? ['code' => '#' . $fgId, 'description' => '', 'active' => false];
            $id   = PrivateLabelPublisher::resolveIdentity($pl + ['fg_product_code' => $fg['code'], 'fg_description' => $fg['description']]);
            $made = ['type' => 'fg', 'id' => $fgId, 'code' => $fg['code']];
            $src  = 'fg:' . $fgId;
        }
        return [
            'key' => 'pl:' . $plId, 'type' => 'pl', 'id' => $plId, 'code' => $id['code'], 'description' => $id['description'],
            'aliases' => [], 'source' => $src, 'link' => '/private-label/items/' . $plId . '/edit',
            'manufacturer' => (string) $pl['manufacturer_name'], 'made_from' => $made,
            'identity' => $id['source'], 'inactive' => $rmId > 0 ? false : !$fg['active'],
            // 'code' is what the sheet prints (UV00-9500 for alias UV00-9500-2G); whether the
            // alias shipped is matched on its alias group, itemShipped().
            'alias_key' => $id['source'] === 'shared_alias'
                ? self::aliasShipKey((string) ($pl['alias_customer_code'] ?? ''), (string) ($w['alias'][(int) ($pl['alias_id'] ?? 0)]['internal_code_base'] ?? ''))
                : null,
        ];
    }

    /**
     * The key a shipped alias is recorded under (shippedKeys()['aliases']) and
     * a private label item named after an alias is looked up by: its alias
     * group, the internal base and the alias code without its pack size
     * (PackExtensions::strip(), owner 2026-12-17: UV00-9500-2G and
     * UV00-9500-84 are one product, UV49-8500-2G and UV49-9800-2G two, and
     * B1876-50 of E5847 is not B1876-80 of E4216).
     */
    private static function aliasShipKey(string $customerCode, string $internalBase): string
    {
        return self::codeKey($internalBase) . '|' . self::upper(PackExtensions::strip($customerCode));
    }

    /**
     * The item behind a target key: one of items(), else a finished good or
     * private label item left out of the lists because the finished good is
     * inactive (shown when searched for, marked 'inactive'). Null when there
     * is none, or the finished good has no current formula.
     */
    public function itemForTarget(string $target): ?array
    {
        $items = $this->items();
        if (isset($items[$target])) {
            return $items[$target];
        }
        $w = $this->world();
        [$kind, $id] = self::splitSource($target);
        if ($kind === 'fg' && isset($w['fg'][$id], $w['chosen'][$id])) {
            return $this->fgItem($id);
        }
        if ($kind === 'pl' && isset($w['pl'][$id]) && isset($w['chosen'][(int) $w['pl'][$id]['finished_good_id']])) {
            return $this->plItem($id);
        }
        // Made from a raw material (migration 077) that is not listed (No SDS required, or a finished good's code): nothing to evaluate.
        return null;
    }

    /** Aliases whose internal base is $baseKey, one per alias group: the code without its pack size (pack extension list). */
    private function aliasesFor(string $baseKey): array
    {
        $w   = $this->world();
        $out = [];
        foreach ($w['aliasesByBase'][$baseKey] ?? [] as $aid) {
            $a    = $w['alias'][$aid];
            $code = PackExtensions::strip((string) $a['customer_code']);
            $k    = self::upper($code);
            if ($k === '' || isset($out[$k])) {
                continue;
            }
            $out[$k] = ['code' => $code, 'description' => (string) $a['description']];
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /** Item keys whose chemistry contains any of these raw materials (formula trees walked upwards). */
    public function itemsContainingRawMaterials(array $rmIds): array
    {
        $w = $this->world();
        $rmUsers = [];
        $compUsers = [];
        foreach ($w['chosen'] as $fgId => $fid) {
            foreach ($w['lines'][$fid] ?? [] as [$rm, $fg]) {
                if ($rm !== null) {
                    $rmUsers[$rm][$fgId] = true;
                } elseif ($fg !== null) {
                    $compUsers[$fg][$fgId] = true;
                }
            }
        }
        $fgs   = [];
        $queue = [];
        foreach ($rmIds as $rm) {
            foreach ($rmUsers[(int) $rm] ?? [] as $fgId => $_) {
                if (!isset($fgs[$fgId])) {
                    $fgs[$fgId] = true;
                    $queue[]    = $fgId;
                }
            }
        }
        while ($queue !== []) {
            $fgId = array_pop($queue);
            foreach ($compUsers[$fgId] ?? [] as $parent => $_) {
                if (!isset($fgs[$parent])) {
                    $fgs[$parent] = true;
                    $queue[]      = $parent;
                }
            }
        }
        $want = [];
        foreach ($rmIds as $rm) {
            // a resale pack variant folded into another raw material's item (same data)
            $want['rm:' . ($w['resaleItemOf'][(int) $rm] ?? (int) $rm)] = true;
        }
        foreach ($fgs as $fgId => $_) {
            $want['fg:' . $fgId] = true;
        }
        $out = [];
        foreach ($this->items() as $key => $item) {
            if (isset($want[$item['source']])) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /* ==================================================================
     *  5. Chemistry per source, cached
     * ================================================================*/

    /**
     * The Prop 65 chemistry of chemistry sources ('fg:<id>' / 'rm:<id>'):
     * cached results whose signature still matches, the rest computed with
     * the SDS code and stored. With $budgetSeconds, computing stops once the
     * budget is spent; the sources still stale are returned in 'pending'.
     *
     * $keepChemicals: only these chemical keys are kept in the results
     * (a CAS search needs one chemical per item; the cache keeps them all).
     *
     * @return array{results: array<string,array>, pending: list<string>}
     */
    public function chemistries(array $sources, ?float $budgetSeconds = null, ?array $keepChemicals = null): array
    {
        $keep = $keepChemicals !== null ? array_fill_keys($keepChemicals, true) : null;
        $trim = static function (array $res) use ($keep): array {
            if ($keep !== null) {
                $res['chemicals'] = array_intersect_key((array) $res['chemicals'], $keep);
            }
            return $res;
        };
        $this->stats = ['cached' => 0, 'computed' => 0, 'not_listed' => 0, 'pending' => 0, 'compute_ms' => 0];
        $sources = array_values(array_unique(array_map('strval', $sources)));
        $results = [];
        $pending = [];
        $sigs    = [];
        $need    = [];
        foreach ($sources as $src) {
            if (!$this->sourceHasListing($src)) {
                $results[$src] = ['source' => $src, 'error' => null, 'chemicals' => [], 'warning_text' => '', 'evaluated' => false];
                $this->stats['not_listed']++;
                continue;
            }
            $sigs[$src] = $this->signature($src);
            $need[]     = $src;
        }
        foreach (array_chunk($need, 500) as $chunk) {   // decoded a chunk at a time: a CAS search reads thousands
            foreach ($this->cacheRead($chunk) as $src => $row) {
                if ($row['signature'] === $sigs[$src]) {
                    $res = json_decode((string) $row['result_json'], true);
                    if (is_array($res)) {
                        $results[$src] = $this->decorate($trim($res));
                        $this->stats['cached']++;
                    }
                }
            }
        }
        $start = microtime(true);
        foreach ($need as $src) {
            if (isset($results[$src])) {
                continue;
            }
            if ($budgetSeconds !== null && $this->stats['computed'] > 0 && microtime(true) - $start > $budgetSeconds) {
                $pending[] = $src;
                continue;
            }
            $t0  = microtime(true);
            $res = $this->computeChemistry($src);
            $ms  = (int) round((microtime(true) - $t0) * 1000);
            $this->stats['computed']++;
            $this->stats['compute_ms'] += $ms;
            if ($res['error'] === null) {
                $this->cacheWrite($src, $sigs[$src], $res, $ms);
            }
            $results[$src] = $this->decorate($trim($res));
        }
        $this->stats['pending'] = count($pending);
        return ['results' => $results, 'pending' => $pending];
    }

    /**
     * Cache state of these sources, computing nothing: fresh entries, stale
     * or missing ones, and sources none of whose raw materials list anything.
     *
     * @return array{fresh: int, stale: int, not_listed: int}
     */
    public function cacheStatus(array $sources): array
    {
        $out  = ['fresh' => 0, 'stale' => 0, 'not_listed' => 0];
        $sigs = [];
        foreach (array_unique($sources) as $src) {
            if (!$this->sourceHasListing($src)) {
                $out['not_listed']++;
                continue;
            }
            $sigs[$src] = $this->signature($src);
        }
        $stored = [];
        if ($sigs !== [] && $this->hasCacheTable()) {
            foreach (array_chunk(array_keys($sigs), 500) as $chunk) {
                foreach ($this->db->fetchAll(
                    "SELECT source_key, signature FROM prop65_trace_cache WHERE source_key IN ("
                    . implode(',', array_fill(0, count($chunk), '?')) . ")",
                    $chunk
                ) as $r) {
                    $stored[(string) $r['source_key']] = (string) $r['signature'];
                }
            }
        }
        foreach ($sigs as $src => $sig) {
            ($stored[$src] ?? null) === $sig ? $out['fresh']++ : $out['stale']++;
        }
        return $out;
    }

    /**
     * Fresh result for one source, the cache neither read nor written (tests,
     * comparisons). A source none of whose raw materials lists anything is
     * not run through the SDS unless $evenIfNothingListed (one item's page).
     */
    public function computeFresh(string $source, bool $evenIfNothingListed = false): array
    {
        if (!$evenIfNothingListed && !$this->sourceHasListing($source)) {
            return ['source' => $source, 'error' => null, 'chemicals' => [], 'warning_text' => '', 'evaluated' => false];
        }
        return $this->decorate($this->computeChemistry($source));
    }

    /**
     * The parts of a result that are names rather than chemistry, as they are
     * now: each source's raw material code and name, and the product codes of
     * the sub-components it comes through ('via', rebuilt from 'via_ids').
     * Applied to every result shown, cached or just computed, so a renamed
     * code never shows its old name (verifier, 2026-12-16).
     */
    private function decorate(array $res): array
    {
        $w = $this->world();
        foreach ((array) ($res['chemicals'] ?? []) as $k => $c) {
            foreach ((array) ($c['sources'] ?? []) as $i => $s) {
                $rm = $w['rm'][(int) ($s['rm'] ?? 0)] ?? null;
                if ($rm !== null) {
                    $s['code']    = (string) $rm['internal_code'];
                    $s['rm_name'] = (string) ($rm['supplier_product_name'] ?? '');
                }
                foreach ((array) ($s['paths'] ?? []) as $j => $p) {
                    if (is_array($p) && isset($p['via_ids'])) {
                        $s['paths'][$j]['via'] = array_map(
                            static fn ($fid): string => (string) ($w['fg'][(int) $fid]['code'] ?? ('#' . $fid)),
                            (array) $p['via_ids']
                        );
                    }
                }
                $res['chemicals'][$k]['sources'][$i] = $s;
            }
        }
        return $res;
    }

    /**
     * True when a raw material in the source's tree lists a Prop 65 chemical
     * (or has a CAS the SDS matches to the list although the edit page does
     * not show it: rawMaterialListing()'s 'sds_only').
     */
    public function sourceHasListing(string $source): bool
    {
        foreach ($this->sourceRawMaterials($source) as $rmId => $_) {
            if (self::listingHasAny($this->rawMaterialListing($rmId))) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, true> raw material ids in the source's tree */
    private function sourceRawMaterials(string $source): array
    {
        [$kind, $id] = self::splitSource($source);
        if ($kind === 'rm') {
            return isset($this->world()['rm'][$id]) ? [$id => true] : [];
        }
        $out = [];
        foreach ($this->occurrences($id) as $o) {
            $out[$o['rm']] = true;
        }
        return $out;
    }

    /** @return array{0: string, 1: int} */
    private static function splitSource(string $source): array
    {
        $parts = explode(':', $source, 2);
        return [$parts[0], (int) ($parts[1] ?? 0)];
    }

    private function computeChemistry(string $source): array
    {
        [$kind, $id] = self::splitSource($source);
        $w   = $this->world();
        $occ = $kind === 'fg'
            ? $this->occurrences($id)
            : (isset($w['rm'][$id]) ? [['rm' => $id, 'path' => [], 'pct' => 100.0]] : []);
        $this->generator ??= new SDSGenerator();
        $base  = null;
        $error = null;
        try {
            $base = $kind === 'fg'
                ? $this->generator->computeBase($id)
                : $this->generator->computeBaseForResaleRawMaterial($id);
        } catch (\Throwable $e) {
            $error = trim($e->getMessage()) !== '' ? trim($e->getMessage()) : get_class($e);
            $this->generator = null;   // never reuse a generator left half-way
        }
        return $this->buildChemistry($source, $occ, $base, $error);
    }

    /**
     * The chemicals of one source: every chemical a raw material in the tree
     * lists, with the raw materials (and sub-component paths), the
     * concentration in the item (composition value; the raw material's
     * formula % for manual-only chemicals, as the SDS uses), its composition
     * rows one by one ('conc_rows'), the trace mark of the SDS's warning
     * before the liquid filter ('trace_unfiltered') and the Manual entries a
     * raw material's auto row hides ('hidden_manual'), all for the report's
     * trace rule, and the SDS column.
     */
    private function buildChemistry(string $source, array $occ, ?array $base, ?string $error): array
    {
        $w         = $this->world();
        // Composition rows by CAS (trimmed). One CAS can have several rows: the
        // composition keeps the CAS as typed, so "110-54-3" and "110-54-3 " (or
        // one with a pasted no-break space) are two rows that the SDS tests
        // against 0.01 % one by one. The concentration shown is their sum; the
        // SDS column reads the rows (sdsColumn()).
        $compByCas = [];   // trimmed CAS => sum of its rows
        $compRows  = [];   // trimmed CAS => list of row concentrations
        // trimmed CAS => sum of its rows' lower bounds (concentration_min: a range row's % Min, 0 for a
        // row with % Max only; Formula::constituentBounds()). concentration_pct is a range's top, so the
        // report's "at least X%" takes X from here (reviewers, 2026-12-17: lead 1-5% gave "at least" the 5%).
        $compMinByCas = [];
        $contrib   = [];
        // Trade-secret CAS of the composition: Prop65Service::analyse() skips a manual entry with one ('sds_reads').
        $tsCas     = Prop65Service::tradeSecretCasSet((array) ($base['calcResult']['composition'] ?? []));
        foreach ((array) ($base['calcResult']['composition'] ?? []) as $c) {
            $cas = trim((string) ($c['cas_number'] ?? ''));
            if ($cas === '' || $cas === 'TRADE_SECRET') {
                continue;
            }
            $compByCas[$cas] = ($compByCas[$cas] ?? 0.0) + (float) ($c['concentration_pct'] ?? 0);
            $compRows[$cas][] = (float) ($c['concentration_pct'] ?? 0);
            // never above the row's own value: a row with % Min typed above % Max (nothing on the edit page stops it)
            $compMinByCas[$cas] = ($compMinByCas[$cas] ?? 0.0)
                + min((float) ($c['concentration_min'] ?? $c['concentration_pct'] ?? 0), (float) ($c['concentration_pct'] ?? 0));
            foreach ((array) ($c['contributing_materials'] ?? []) as $cm) {
                $rid = (int) ($cm['raw_material_id'] ?? 0);
                $contrib[$cas][$rid] = ($contrib[$cas][$rid] ?? 0.0) + (float) ($cm['pct_in_formula'] ?? 0);
            }
        }
        // Raw material % in the item: the SDS figure (enriched lines summed per raw material, finding #47).
        $rmPct = [];
        $lines = $base['calcResult']['formula_props']['enriched_lines'] ?? null;
        if (is_array($lines)) {
            foreach ($lines as $l) {
                $rid = (int) ($l['raw_material_id'] ?? 0);
                if ($rid > 0) {
                    $rmPct[$rid] = ($rmPct[$rid] ?? 0.0) + (float) ($l['pct'] ?? 0);
                }
            }
        } else {
            foreach ($occ as $o) {
                $rmPct[$o['rm']] = ($rmPct[$o['rm']] ?? 0.0) + $o['pct'];
            }
        }
        // Sub-component paths as finished good ids ('via_ids'); decorate() turns them into
        // the current product codes ('via') whenever a result is shown, cached or not.
        $paths = [];
        foreach ($occ as $o) {
            $k = implode('>', $o['path']);
            $paths[$o['rm']][$k] = [
                'via_ids' => $o['path'],
                'via'     => array_map(fn (int $fid): string => (string) ($w['fg'][$fid]['code'] ?? ('#' . $fid)), $o['path']),
                'pct'     => ($paths[$o['rm']][$k]['pct'] ?? 0.0) + $o['pct'],
            ];
        }

        $chems = [];
        foreach ($paths as $rmId => $rmPaths) {
            $rm      = $w['rm'][$rmId];
            $listing = $this->rawMaterialListing($rmId);
            $common  = [
                'rm' => $rmId, 'code' => (string) $rm['internal_code'], 'rm_name' => (string) ($rm['supplier_product_name'] ?? ''),
                'paths' => array_values($rmPaths), 'rm_pct' => isset($rmPct[$rmId]) ? round($rmPct[$rmId], 6) : null,
            ];
            $autoRows = [];
            foreach ($listing['auto'] as $a) {
                $autoRows[] = [$a, $a['cas_number'], false];
            }
            foreach ($listing['sds_only'] as $a) {   // CAS text with hidden characters: keyed by the list CAS the SDS matches
                $autoRows[] = [$a, $a['list_cas'], $a['hidden_chars']];
            }
            // CAS (trimmed, as the auto rows have it) of a constituent row without a percentage. 'pct_in_rm'
            // is the last row's (autoRows(), as the edit page shows it); a CAS listed twice can have one row
            // blank whatever the order (verifiers, 2026-12-17: R3PBTW1 / R3PBTW2).
            $blankCas = [];
            foreach ((array) ($w['cons'][$rmId] ?? []) as $c) {
                $cas = trim((string) ($c['cas_number'] ?? ''));
                if ($cas !== '' && self::constituentPct((array) $c) === null) {
                    $blankCas[$cas] = true;
                }
            }
            foreach ($autoRows as [$a, $keyCas, $hidden]) {
                $key = self::chemicalKey($keyCas, '');
                $chems[$key] ??= $this->newChemical($key, $keyCas, $a['chemical_name'], $a['toxicity_type']);
                $chems[$key]['sources'][] = $common + [
                    'kind' => 'auto', 'cas_entered' => $a['cas_number'], 'pct_in_rm' => $a['effective_pct'],
                    // a row of this CAS on the raw material has no percentage (the report's "unknown" / "at least X%")
                    'no_pct_row' => isset($blankCas[(string) $a['cas_number']]),
                    'rm_trace' => $a['is_trace'], 'trade_secret' => $a['is_trade_secret'],
                    'override' => false, 'legacy' => false, 'list_match' => true, 'name' => $a['chemical_name'],
                    'contrib' => isset($contrib[$a['cas_number']][$rmId]) ? round($contrib[$a['cas_number']][$rmId], 6) : null,
                ] + ($hidden !== false ? ['hidden_chars' => $hidden] : []);
            }
            foreach ($listing['manual'] as $m) {
                // Keyed by the list CAS the SDS matches (hidden characters), or by the list
                // CAS whose name a name-only entry has, else by the CAS as entered or the name.
                $keyCas = (string) ($m['sds_list_cas'] ?? $m['name_list_cas'] ?? $m['cas_number']);
                $key    = self::chemicalKey($keyCas, $m['display_name']);
                $chems[$key] ??= $this->newChemical($key, $keyCas, $m['display_name'], implode(', ', $m['display_types']));
                $chems[$key]['sources'][] = $common + [
                    'kind' => 'manual', 'cas_entered' => $m['cas_number'], 'pct_in_rm' => null,
                    'rm_trace' => $m['is_trace'], 'trade_secret' => false,
                    // the SDS's lookup matches a CAS with hidden characters to the list row
                    'override' => $m['is_override'], 'legacy' => $m['is_legacy'], 'list_match' => $m['list_match'] || isset($m['sds_list_cas']),
                    'name' => $m['display_name'], 'types' => $m['display_types'],
                    'contrib' => null,
                    // The SDS reads this entry: its raw material is marked Prop 65 (SDSGenerator::getManualProp65())
                    // and Prop65Service::analyse() keeps it: its CAS is not a trade-secret CAS of the composition
                    // (analyse() records those as a conflict and skips them; verifiers, 2026-12-17), and it is an
                    // Override entry with a name, a name-only entry or a CAS it finds on the list. The report's
                    // trace rule counts only these (reportConcentration()).
                    'sds_reads' => !empty($rm['is_prop65']) && !isset($tsCas[trim((string) $m['cas_number'])]) && ($m['is_override']
                        ? trim((string) $m['display_name']) !== ''
                        : ($m['is_legacy'] || $m['list_match'] || isset($m['sds_list_cas']))),
                ] + (!empty($m['hidden_chars']) ? ['hidden_chars' => $m['hidden_chars']] : []);
            }
            // Manual entries the edit page hides behind an auto row of the same CAS (manualRows()) and so are
            // not sources. The SDS reads them all the same (getManualProp65()), so the report's trace rule
            // counts them ('hidden_manual', reportConcentration(); verifiers, 2026-12-17: R3CBSAME), with
            // 'sds_reads' as above (an auto row's CAS is on the list as typed).
            $autoCas = array_fill_keys(array_map('strval', array_column($listing['auto'], 'cas_number')), true);
            foreach (self::storedManualEntries($rm, true) as $e) {
                $e   = is_array($e) ? $e : [];
                $cas = trim((string) ($e['cas_number'] ?? ''));
                $key = self::chemicalKey($cas, '');
                if ($cas === '' || !isset($autoCas[$cas], $chems[$key])) {
                    continue;
                }
                $chems[$key]['hidden_manual'][] = [
                    'rm' => $rmId, 'rm_trace' => !empty($e['is_trace']),
                    'sds_reads' => !empty($rm['is_prop65']) && !isset($tsCas[$cas])
                        && (empty($e['is_override']) || trim((string) ($e['chemical_name'] ?? '')) !== ''),
                ];
            }
        }
        foreach ($chems as &$chem) {
            self::applyOverrideNames($chem);
        }
        unset($chem);

        $after  = is_array($base['prop65Result'] ?? null) ? $base['prop65Result'] : null;
        $before = is_array($base['prop65Unfiltered'] ?? null) ? $base['prop65Unfiltered'] : $after;
        $rmFlags = [];
        foreach ($paths as $rmId => $_) {
            $rmFlags[$rmId] = [
                'is_prop65'        => (int) ($w['rm'][$rmId]['is_prop65'] ?? 0),
                'hazardous_no_cas' => (int) ($w['rm'][$rmId]['hazardous_no_cas'] ?? 0),
            ];
        }
        // CAS (trimmed) a raw material in the product (share above 0 %) lists without a percentage on any
        // of its constituent rows. For a CAS only Manual entries bring in (an Override entry for a CAS not on
        // the list), the raw material with the blank row is no source, so the auto sources' 'no_pct_row'
        // never sees it ('no_pct_comp' below; verifiers, 2026-12-17: VLO1 / VLO3).
        $blankInProduct = [];
        foreach ($paths as $rmId => $_) {
            if (isset($rmPct[$rmId]) && $rmPct[$rmId] <= 0.0) {
                continue;
            }
            foreach ((array) ($w['cons'][$rmId] ?? []) as $c) {
                $cas = trim((string) ($c['cas_number'] ?? ''));
                if ($cas !== '' && self::constituentPct((array) $c) === null) {
                    $blankInProduct[$cas] = true;
                }
            }
        }
        // A constituent row with % Min typed above % Max (nothing on the edit page stops it): the composition's
        // floor (concentration_min) adds that % Min, above the row's own value, and the per-CAS cap above
        // cannot see it when other rows of the CAS share the composition row. For such a CAS only, work the
        // floor out row by row as Formula::getExpandedComposition() does (occurrence share x the lower of
        // the row's two bounds) and keep the lower figure: "at least X%" never states more than the rows
        // give (reviewers, 2026-12-17: PDB1 lead 5/1 + % Max 4 + blank gave "at least 0.5%", 0.1% is right).
        // Raw materials marked hazardous without a CAS are left out, as the composition leaves them out
        // (V3H1). A circular formula is walked by the occurrence rule, which can differ from the
        // composition's own cycle rule; FormulaCalcService already warns about those.
        foreach ($paths as $rmId => $_) {
            if (!empty($w['rm'][$rmId]['hazardous_no_cas'])) {
                continue;
            }
            foreach ((array) ($w['cons'][$rmId] ?? []) as $c) {
                $cas = trim((string) ($c['cas_number'] ?? ''));
                if ($cas === '' || !isset($compMinByCas[$cas]) || ($c['pct_exact'] ?? null) !== null
                    || ($c['pct_min'] ?? null) === null || ($c['pct_max'] ?? null) === null || (float) $c['pct_min'] <= (float) $c['pct_max']) {
                    continue;
                }
                $floor = 0.0;
                foreach ($occ as $o) {
                    if (!empty($w['rm'][$o['rm']]['hazardous_no_cas'])) {
                        continue;
                    }
                    foreach ((array) ($w['cons'][$o['rm']] ?? []) as $r) {
                        if (trim((string) ($r['cas_number'] ?? '')) === $cas) {
                            [$lo, $hi] = \SDS\Models\Formula::constituentBounds((array) $r);
                            $floor += (float) $o['pct'] / 100.0 * min($lo, $hi);
                        }
                    }
                }
                $compMinByCas[$cas] = min($compMinByCas[$cas], $floor);
            }
        }
        foreach ($chems as $key => &$chem) {
            $conc  = null;
            $basis = null;
            $seen  = [];
            $rows  = [];   // its composition rows, one by one (the SDS tests each against the trace threshold)
            $noPctComp = false;
            $concMin   = null;   // the lower bound of the same rows ('conc_min')
            foreach ($chem['sources'] as $s) {
                $c = trim((string) $s['cas_entered']);
                if ($s['kind'] === 'auto' && array_key_exists($c, $compByCas) && !isset($seen[$c])) {
                    $seen[$c] = true;
                    $conc     = ($conc ?? 0.0) + $compByCas[$c];
                    $concMin  = ($concMin ?? 0.0) + ($compMinByCas[$c] ?? $compByCas[$c]);
                    $basis    = 'composition';
                    array_push($rows, ...$compRows[$c]);
                }
            }
            if ($conc === null) {
                foreach ($chem['sources'] as $s) {
                    if ($s['kind'] === 'manual' && $s['rm_pct'] !== null && ($conc === null || $s['rm_pct'] > $conc)) {
                        $conc  = (float) $s['rm_pct'];
                        $basis = 'raw material';
                    }
                }
                // Only Manual entries list it, but its CAS is in the SDS composition all the same (a CAS
                // not on the Prop 65 list with an Override entry): the report shows that value.
                foreach ($chem['sources'] as $s) {
                    $c = trim((string) $s['cas_entered']);
                    if ($s['kind'] === 'manual' && $c !== '' && array_key_exists($c, $compRows) && !isset($seen[$c])) {
                        $seen[$c] = true;
                        array_push($rows, ...$compRows[$c]);
                        $concMin   = ($concMin ?? 0.0) + ($compMinByCas[$c] ?? array_sum($compRows[$c]));
                        $noPctComp = $noPctComp || isset($blankInProduct[$c]);
                    }
                }
            }
            $chem['conc']       = $conc !== null ? round($conc, 6) : null;
            $chem['conc_basis'] = $basis;
            $chem['conc_rows']  = $rows;   // the report's Conc. column (reportConcentration())
            // Those composition rows come with a constituent row of the CAS without a percentage ("unknown" /
            // "at least X%", X their lower bound; reportConcentration()).
            $chem['no_pct_comp'] = $noPctComp;
            $chem['conc_min']    = $concMin !== null ? round($concMin, 6) : null;
            $chem['sds']        = self::sdsColumn($chem, $after, $before, $compRows, $error, $rmFlags);
            // The trace mark the SDS's warning gives it before the liquid filter, when only that names it
            // (carbon black / titanium dioxide bound in a liquid): true when every name it is printed under
            // there carries "(trace)", null when not named there either. The report's trace rule reads it
            // (reportConcentration()), so it is the SDS's own mark, whichever raw material an entry is on
            // (verifiers, 2026-12-17: a Manual entry hidden behind its raw material's auto row, R3CBSAME).
            $unfiltered = empty($chem['sds']['named']) ? self::printedNames($chem, $before, $before) : [];
            $chem['trace_unfiltered'] = $unfiltered !== [] ? !in_array(false, $unfiltered, true) : null;
        }
        unset($chem);

        // Safety net: a name the SDS warning prints that no chemical row
        // explains (never expected; the comparison check counts these) is
        // still shown, from the listed entry it comes from (before the liquid
        // filter every entry is there).
        if ($after !== null) {
            $covered = [];
            foreach ($chems as $chem) {
                $covered += self::printedNames($chem, $after, $before);
            }
            $entries = array_merge((array) ($before['listed_chemicals'] ?? []), (array) ($after['listed_chemicals'] ?? []));
            foreach (self::namedSet($after) as $n => $trace) {
                $n = (string) $n;
                if (array_key_exists($n, $covered)) {
                    continue;
                }
                $e = [];
                foreach ($entries as $cand) {
                    if (is_array($cand) && (string) ($cand['chemical_name'] ?? '') === $n) {
                        $e = $cand;
                        break;
                    }
                }
                $key = self::chemicalKey((string) ($e['cas_number'] ?? ''), $n);
                if (isset($chems[$key])) {
                    continue;
                }
                $chems[$key] = $this->newChemical($key, (string) ($e['cas_number'] ?? ''), $n, implode(', ', (array) ($e['toxicity_type'] ?? [])));
                $chems[$key]['conc'] = (float) ($e['concentration_pct'] ?? 0);
                $chems[$key]['conc_basis'] = ($e['source'] ?? '') === 'manual' ? 'raw material' : 'composition';
                $chems[$key]['sds'] = ['named' => true, 'trace' => $trace, 'text' => $trace ? self::SDS_YES_TRACE : self::SDS_YES];
                $chems[$key]['unexplained'] = true;
            }
        }

        uasort($chems, static fn (array $a, array $b): int => [($b['conc'] ?? -1), $a['name']] <=> [($a['conc'] ?? -1), $b['name']]);
        return [
            'source'       => $source,
            'error'        => $error,
            'chemicals'    => $chems,
            'warning_text' => (string) ($after['warning_text'] ?? ''),
            'evaluated'    => true,
        ];
    }

    private function newChemical(string $key, string $cas, string $name, string $toxicity): array
    {
        $w     = $this->world();
        $canon = str_starts_with($key, 'cas:') ? substr($key, 4) : '';
        $list  = $canon !== '' && isset($w['listCanon'][$canon]) ? $w['list'][$w['listCanon'][$canon]] : null;
        return [
            'key'      => $key,
            'cas'      => $canon,
            'name'     => $list !== null && $list['chemical_name'] !== '' ? $list['chemical_name'] : $name,
            'toxicity' => $list !== null ? $list['toxicity_type'] : $toxicity,
            'on_list'  => $list !== null,
            'list_cas' => $list !== null ? (string) $list['cas_number'] : '',
            'list_name' => $list !== null ? (string) $list['chemical_name'] : '',
            'list_toxicity' => $list !== null ? (string) $list['toxicity_type'] : '',
            'sources'  => [],
        ];
    }

    /**
     * Name and toxicity of a chemical as the SDS uses them: an Override
     * entry, and a name-only entry (no CAS, finding #47), is printed under
     * the name and types typed on it (Prop65Service), so a chemical that only
     * such entries bring in shows those ('override_named' when one of them
     * is an Override entry); next to an auto or list-derived entry it keeps
     * the list's name, and the Override names are added ('also_named'). A
     * name-only entry keyed by the list CAS of its name (nameListCas()) has
     * the list's name already (case aside).
     */
    private static function applyOverrideNames(array &$chem): void
    {
        $names     = [];
        $overNames = [];
        $types     = [];
        $other     = false;
        foreach ($chem['sources'] as $s) {
            $manual = ($s['kind'] ?? '') === 'manual';
            if ($manual && (!empty($s['override']) || !empty($s['legacy']))) {
                $n = trim((string) ($s['name'] ?? ''));
                if ($n !== '') {
                    $names[$n] = true;
                    if (!empty($s['override'])) {
                        $overNames[$n] = true;
                    }
                    foreach ((array) ($s['types'] ?? []) as $t) {
                        $types[(string) $t] = true;
                    }
                }
            } else {
                $other = true;
            }
        }
        if ($names === []) {
            return;
        }
        if (!$other) {
            $chem['name']     = implode(' / ', array_keys($names));
            $chem['toxicity'] = implode(', ', array_keys($types));
            if ($overNames !== []) {
                $chem['override_named'] = true;
            }
            return;
        }
        $also = array_values(array_filter(array_keys($overNames), static fn (string $n): bool => strcasecmp($n, (string) $chem['name']) !== 0));
        if ($also !== []) {
            $chem['also_named'] = $also;
        }
    }

    /** The chemical's name for a CSV / PDF cell: the name, plus the Override entry names it is also printed under. */
    public static function chemicalLabel(array $c): string
    {
        $also = (array) ($c['also_named'] ?? []);
        return (string) $c['name'] . ($also !== [] ? ' (Override entry: ' . implode(', ', $also) . ')' : '');
    }

    /* ==================================================================
     *  6. Signatures and the cache table
     * ================================================================*/

    /** Hash of every input of a source's result. */
    public function signature(string $source): string
    {
        [$kind, $id] = self::splitSource($source);
        $w = $this->world();
        if ($kind === 'rm') {
            return sha1($this->globalSignature() . '|rm|' . $id . '|' . $this->rmSignature($id));
        }
        $fg  = $w['fg'][$id] ?? null;
        $fid = $w['chosen'][$id] ?? null;
        return sha1($this->globalSignature() . '|fg|' . $id . '|' . ($fg['updated_at'] ?? 'missing') . '|'
            . ($fid === null ? 'noformula' : $this->treeSignature($fid, [])));
    }

    private function globalSignature(): string
    {
        if ($this->globalSig !== null) {
            return $this->globalSig;
        }
        $w     = $this->world();
        $inhal = [];
        foreach ($w['inhal'] as $cas => $name) {
            $inhal[] = $cas . '=' . $name . '=' . json_encode($w['list'][$cas] ?? null);
        }
        return $this->globalSig = sha1(implode('|', [
            self::CACHE_VERSION, self::codeFingerprint(), self::translationFingerprint(), HazardEngine::ENGINE_VERSION,
            (string) $w['threshold'], $w['inhalSetting'], implode(';', $inhal),
        ]));
    }

    /**
     * Hash of the English Prop 65 wording the SDS builds the stored warning
     * and the "(trace)" names from (section15.prop65_* as TranslationService
     * loads it): a deploy that changes the wording makes every entry stale,
     * one that changes other texts does not.
     */
    public static function translationFingerprint(): string
    {
        try {
            $s15 = (array) ((new TranslationService('en'))->all()['section15'] ?? []);
        } catch (\Throwable $e) {
            $file = dirname(__DIR__, 2) . '/templates/translations/en.php';
            return 'file:' . (is_file($file) ? sha1((string) file_get_contents($file)) : 'missing');
        }
        $p65 = array_filter($s15, static fn ($k): bool => str_starts_with((string) $k, 'prop65'), ARRAY_FILTER_USE_KEY);
        ksort($p65, SORT_STRING);
        return sha1((string) json_encode($p65));
    }

    /** Content hash of the code that decides the result (a deploy that changes it makes every entry stale). */
    public static function codeFingerprint(): string
    {
        if (self::$codeFingerprint !== null) {
            return self::$codeFingerprint;
        }
        $base = dirname(__DIR__, 2);
        $h    = hash_init('sha1');
        foreach (self::CODE_FILES as $rel) {
            $path = $base . '/' . $rel;
            hash_update($h, $rel . ':' . (is_file($path) ? (string) file_get_contents($path) : 'missing') . "\n");
        }
        return self::$codeFingerprint = hash_final($h);
    }

    /**
     * Formula tree content: formula id/version/created/updated, every line
     * and every raw material / sub-component behind it. Memoised per formula
     * unless a circular reference was met while hashing it.
     */
    private function treeSignature(int $formulaId, array $stack): string
    {
        if (isset($this->treeSigMemo[$formulaId])) {
            return $this->treeSigMemo[$formulaId];
        }
        $w       = $this->world;
        $parts   = [$w['formula'][$formulaId]['sig'] ?? (string) $formulaId];
        $stack[] = $formulaId;
        $cyclic  = false;
        foreach ($w['lines'][$formulaId] ?? [] as [$rm, $fg, $pct]) {
            if ($fg !== null) {
                $sub = $w['chosen'][$fg] ?? null;
                if ($sub === null) {
                    $parts[] = 'f' . $fg . '@' . $pct . ':none';
                } elseif (in_array($sub, $stack, true)) {
                    $parts[] = 'f' . $fg . '@' . $pct . ':cycle';
                    $cyclic  = true;
                } else {
                    $parts[] = 'f' . $fg . '@' . $pct . ':' . $this->treeSignature($sub, $stack);
                    $cyclic  = $cyclic || !isset($this->treeSigMemo[$sub]);
                }
            } else {
                $parts[] = 'r' . ($rm ?? 0) . '@' . $pct . ':' . ($rm !== null ? $this->rmSignature($rm) : 'none');
            }
        }
        $sig = sha1(implode('|', $parts));
        if (!$cyclic) {
            $this->treeSigMemo[$formulaId] = $sig;
        }
        return $sig;
    }

    /** One raw material's inputs: row, constituents, CAS determinations, the list rows of its CAS. */
    private function rmSignature(int $rmId): string
    {
        if (isset($this->rmSigMemo[$rmId])) {
            return $this->rmSigMemo[$rmId];
        }
        $w  = $this->world;
        $rm = $w['rm'][$rmId] ?? null;
        if ($rm === null) {
            return $this->rmSigMemo[$rmId] = 'missing';
        }
        $parts = [
            $rm['internal_code'], $rm['physical_state'], $rm['hazardous_no_cas'], $rm['is_prop65'], $rm['prop65_data'],
            $rm['prop65_chemical_name'], $rm['prop65_toxicity_types'], $rm['updated_at'], $rm['sds_not_required'],
        ];
        $cas = [];
        foreach ($w['cons'][$rmId] ?? [] as $c) {
            $parts[] = implode('~', [$c['cas_number'], $c['chemical_name'], $c['pct_min'], $c['pct_max'], $c['pct_exact'], $c['is_trade_secret'], $c['updated_at']]);
            $cas[trim((string) $c['cas_number'])] = true;
        }
        foreach (self::storedManualEntries($rm, true) as $e) {
            if (is_array($e)) {
                $cas[trim((string) ($e['cas_number'] ?? ''))] = true;
                $n = mb_strtolower(trim((string) ($e['chemical_name'] ?? '')));
                if (trim((string) ($e['cas_number'] ?? '')) === '' && $n !== '') {
                    // the list rows of that name (nameListCas(): which chemical a name-only entry is)
                    $rows = array_map(static fn (string $lc): ?array => $w['list'][$lc] ?? null, (array) ($w['listByName'][$n] ?? []));
                    $parts[] = 'N' . $n . '=' . json_encode($rows);
                }
            }
        }
        foreach (array_keys($cas) as $c) {
            $c = (string) $c;
            if ($c === '') {
                continue;
            }
            // the exact list row (what the edit page matches), the row the SDS matches when the text differs
            // (collationMatches()) and the row of the canonical CAS (the name and toxicity shown)
            $canon   = $w['listCanon'][TSCAService::normaliseCas($c)] ?? null;
            $col     = $w['collate'][$c] ?? null;
            $parts[] = 'L' . $c . '=' . json_encode($w['list'][$c] ?? null) . '=' . json_encode($canon !== null ? $w['list'][$canon] : null)
                . '=' . json_encode($col !== null ? ($w['list'][$col] ?? null) : null) . '=' . ($w['cpd'][$c] ?? '');
        }
        return $this->rmSigMemo[$rmId] = sha1(implode('|', array_map('strval', $parts)));
    }

    /** False until migration 073 has created prop65_trace_cache: nothing computed is kept then. */
    public function cacheAvailable(): bool
    {
        return $this->hasCacheTable();
    }

    private function hasCacheTable(): bool
    {
        if (self::$hasCacheTable === null) {
            try {
                $this->db->fetch("SELECT 1 FROM prop65_trace_cache LIMIT 1");
                self::$hasCacheTable = true;
            } catch (\Throwable $e) {
                self::$hasCacheTable = false;   // migration 073 not run yet: compute without a cache
            }
        }
        return self::$hasCacheTable;
    }

    /** @return array<string, array{signature: string, result_json: string}> */
    private function cacheRead(array $sources): array
    {
        if ($sources === [] || !$this->hasCacheTable()) {
            return [];
        }
        $out = [];
        foreach (array_chunk($sources, 500) as $chunk) {
            foreach ($this->db->fetchAll(
                "SELECT source_key, signature, result_json FROM prop65_trace_cache WHERE source_key IN ("
                . implode(',', array_fill(0, count($chunk), '?')) . ")",
                $chunk
            ) as $r) {
                $out[(string) $r['source_key']] = $r;
            }
        }
        return $out;
    }

    private function cacheWrite(string $source, string $signature, array $result, int $ms): void
    {
        if (!$this->hasCacheTable()) {
            return;
        }
        try {
            $this->db->query(
                "REPLACE INTO prop65_trace_cache (source_key, signature, result_json, computed_at, compute_ms)
                 VALUES (?, ?, ?, UTC_TIMESTAMP(), ?)",
                [$source, $signature, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $ms]
            );
        } catch (\Throwable $e) {
            // a failed cache write only costs a recomputation next time
        }
    }

    /**
     * Every chemistry source with something listed, stale ones computed
     * (cron/prop65-lookup-warm.php). Entries of sources that no longer exist
     * are deleted. $force recomputes everything.
     *
     * @return array{sources: int, cached: int, computed: int, errors: list<string>, seconds: float, deleted: int}
     */
    public function warm(bool $force = false, ?callable $progress = null, ?int $limit = null): array
    {
        $t0      = microtime(true);
        $sources = [];
        foreach ($this->items() as $item) {
            $sources[$item['source']] = true;
        }
        $sources = array_keys($sources);
        $listed  = array_values(array_filter($sources, fn (string $s): bool => $this->sourceHasListing($s)));
        if ($force && $this->hasCacheTable()) {
            $this->db->query("DELETE FROM prop65_trace_cache");
        }
        $deleted = 0;
        if ($this->hasCacheTable()) {
            $keep = array_flip($listed);
            foreach ($this->db->fetchAll("SELECT source_key FROM prop65_trace_cache") as $r) {
                if (!isset($keep[(string) $r['source_key']])) {
                    $this->db->query("DELETE FROM prop65_trace_cache WHERE source_key = ?", [$r['source_key']]);
                    $deleted++;
                }
            }
        }
        $cached = 0;
        $computed = 0;
        $errors = [];
        foreach (array_chunk($listed, 50) as $chunk) {
            if ($limit !== null && $computed >= $limit) {
                break;
            }
            $r = $this->chemistries($chunk);
            $cached   += $this->stats['cached'];
            $computed += $this->stats['computed'];
            foreach ($r['results'] as $src => $res) {
                if (($res['error'] ?? null) !== null) {
                    $errors[] = $src . ': ' . $res['error'];
                }
            }
            if ($progress !== null) {
                $progress($cached + $computed, count($listed), $computed);
            }
            gc_collect_cycles();
        }
        return [
            'sources' => count($listed), 'cached' => $cached, 'computed' => $computed, 'errors' => $errors,
            'seconds' => round(microtime(true) - $t0, 1), 'deleted' => $deleted,
        ];
    }

    /* ==================================================================
     *  7. Resolving a code (shipments, the search box)
     * ================================================================*/

    /**
     * What a shipped (or typed) code gets, resolved as the reports and the
     * send path resolve it (ReportController::resolveToProductCode(),
     * SDSAutoSendService::resolveSendTarget()): an exact alias code, an exact
     * finished good code, an exact private label custom code, the finished
     * good or alias code before a pack extension, a private label custom code
     * followed by a pack extension; then the product code is a finished good
     * with a current formula, else (not a No SDS required base) a resale item
     * of its base: for an alias the alias representative; for the code of a
     * resale raw material itself, that raw material's own resale SDS;
     * otherwise the send path's pick for the shipped code
     * (resaleItemForCode()).
     *
     * A private label custom code that several active private label items
     * share gives the lowest id here, with all of them in 'pl_ids': the
     * report and the shipped tick box take every one (shipmentTargets()).
     *
     * @return array{item: ?string, source: ?string, product: ?string, alias: ?int, pl: ?int, pl_ids: list<int>, how: string, display: ?string, rm: ?int, send_rm: ?int}
     *   item: item key (finished good / private label items also when left
     *   out of items()); source: chemistry source, null = nothing to
     *   evaluate; display: the code the shipping report shows instead of the
     *   pack-stripped code (a private label custom code, a resale item shown
     *   under a code of its own); how: plain words for the page; rm: for a
     *   resale item, the raw material whose resale SDS the code gets (a pack
     *   variant folded into the item: the variant); send_rm: the raw material
     *   whose published sheet the send path takes today (differs from rm only
     *   when a sibling of the shipped raw material has a published sheet).
     */
    public function resolveShipment(string $raw): array
    {
        $w   = $this->world();
        $raw = trim($raw);
        $out = ['item' => null, 'source' => null, 'product' => null, 'alias' => null, 'pl' => null, 'pl_ids' => [], 'how' => '', 'display' => null,
                'rm' => null, 'send_rm' => null];
        if ($raw === '') {
            return $out;
        }
        $up       = self::upper($raw);
        $stripped = strip_pack_extension($raw);
        $stUp     = self::upper($stripped);

        $aliasId = $w['aliasByCode'][$up] ?? null;
        $fgId    = $aliasId === null ? ($w['fgByCode'][$up] ?? null) : null;
        if ($aliasId === null && $fgId === null) {
            $plId = $this->plForCode($up, false);
            if ($plId === null && $stripped !== $raw) {
                $fgId = $w['fgByCode'][$stUp] ?? null;
                if ($fgId === null) {
                    $aliasId = $w['aliasByCode'][$stUp] ?? null;
                }
            }
            if ($plId === null && $aliasId === null && $fgId === null && !$this->isResaleBaseCode($raw)) {
                // A private label custom code followed by a pack extension, unless the send path
                // resolves the code to a resale sheet (RS710-5, a resale raw material's own code,
                // while a private label item has custom code RS710): the shipment then counts as
                // the resale item, as the send path sends it (verifier, 2026-12-16, round 4; the
                // page offers both, exactCodeTargets()).
                $plId = $this->plForCode($up, true);
            }
            if ($plId !== null) {
                return $this->plResolution($plId, false) + $out;
            }
        }
        if ($aliasId !== null) {
            $a = $w['alias'][$aliasId];
            $r = $this->productResolution((string) $a['internal_code_base'], $raw, true);
            $r['alias'] = $aliasId;
            $r['how']   = 'alias ' . $a['customer_code'] . ' of ' . $a['internal_code_base'];
            // The report shows an alias under the code its SDS prints, the alias
            // code without its pack size: each alias code is its own row
            // (UV49-8500 and UV49-9800), its pack sizes one row.
            $r['display'] = PackExtensions::strip((string) $a['customer_code']);
            return $r;
        }
        $product = $fgId !== null ? $w['fg'][$fgId]['code'] : $stripped;
        return $this->productResolution($product, $raw, false) + ['alias' => null];
    }

    /** True when the send path resolves this code's pack-stripped base to a resale sheet (a resale base that is not No SDS required). */
    private function isResaleBaseCode(string $code): bool
    {
        $w    = $this->world();
        $base = self::codeKey($code);
        return isset($w['resaleCands'][$base]) && !isset($w['noSds'][$base]);
    }

    /**
     * resolveShipment() for an active private label item: its finished good's
     * chemistry, under its own code. 'pl_ids': every active private label
     * item with the same custom code (lowest id first). $labelled: the code
     * shown with the manufacturer and the finished good it is made from (one
     * of several items sharing the code, shipmentTargets()).
     */
    private function plResolution(int $plId, bool $labelled): array
    {
        $w    = $this->world();
        $pl   = $w['pl'][$plId];
        $plFg = (int) $pl['finished_good_id'];
        $item = $this->plItem($plId);
        $fromRm = $item['made_from']['type'] === 'rm';   // migration 077: the raw material's own chemistry
        $who  = $item['manufacturer'] . ', made from ' . ($fromRm ? 'raw material ' : '') . $item['made_from']['code'];
        return ['item' => 'pl:' . $plId,
                'source' => $fromRm ? ($this->plRawMaterialUsable($item['made_from']['id']) ? $item['source'] : null) : (isset($w['chosen'][$plFg]) ? 'fg:' . $plFg : null),
                'product' => $fromRm ? $item['made_from']['code'] : ($w['fg'][$plFg]['code'] ?? null), 'alias' => null, 'pl' => $plId,
                'pl_ids' => $w['plByCode'][self::upper($pl['custom_code'] ?? '')] ?? [$plId],
                'how' => 'private label code ' . $item['code'] . ' (' . $who . ')',
                'display' => $labelled ? $item['code'] . ' (' . $who . ')' : $item['code']];
    }

    /**
     * Every item a shipped code counts as: resolveShipment()'s one item, or,
     * for a private label custom code that several active private label
     * items share (two manufacturers, one code), each of them (lead,
     * 2026-12-16: the shipment does not say which one it was, so it counts
     * as shipping all of them, never one picked at random). Each of those is
     * shown under the code with its manufacturer and finished good
     * ('display'), so the Prop 65 Report gives one row group per item, and
     * the page's shipped tick box marks each.
     *
     * @return list<array> resolveShipment() results
     */
    public function shipmentTargets(string $raw): array
    {
        $r   = $this->resolveShipment($raw);
        $ids = (array) ($r['pl_ids'] ?? []);
        if ($r['pl'] === null || count($ids) < 2) {
            return [$r];
        }
        return array_map(fn (int $plId): array => $this->plResolution($plId, true) + $r, $ids);
    }

    /** resolveShipment() once the product code is known: a finished good with a current formula, else a resale item. */
    private function productResolution(string $product, string $raw, bool $viaAlias): array
    {
        $w    = $this->world();
        $out  = ['item' => null, 'source' => null, 'product' => $product, 'pl' => null, 'pl_ids' => [], 'how' => '', 'display' => null, 'rm' => null, 'send_rm' => null];
        $fgId = $w['fgByCode'][self::upper($product)] ?? null;
        if ($fgId !== null && isset($w['chosen'][$fgId])) {
            return ['item' => 'fg:' . $fgId, 'source' => 'fg:' . $fgId, 'how' => 'finished good ' . $w['fg'][$fgId]['code']] + $out;
        }
        $hit = isset($w['noSds'][self::codeKey($product)]) ? null : $this->resaleItemForCode($viaAlias ? $product : $raw, $viaAlias);
        if ($hit !== null) {
            $key  = $hit['key'];
            $item = $this->items()[$key];
            $rmCode = (string) $w['rm'][$hit['rm']]['internal_code'];
            $how  = $hit['rm'] !== $item['id']
                ? 'raw material ' . $rmCode . ', same Prop 65 data as resale item ' . $item['code'] . ' (' . $item['rm_code'] . ')'
                : 'resale item ' . $item['code'] . ($item['rm_code'] !== $item['code'] ? ' (raw material ' . $item['rm_code'] . ')' : '');
            return ['item' => $key, 'source' => $item['source'], 'how' => $how,
                    // the report row's code: the pack-stripped shipped code, unless the item is shown under a code of its own
                    'display' => (!$viaAlias && strcasecmp($item['code'], strip_pack_extension($raw)) !== 0) ? $item['code'] : null,
                    'rm' => $hit['rm'], 'send_rm' => $hit['send_rm']] + $out;
        }
        // A finished good without a current formula (nothing to evaluate), or nothing.
        return ['item' => $fgId !== null ? 'fg:' . $fgId : null, 'how' => $fgId !== null ? 'finished good ' . $w['fg'][$fgId]['code'] : ''] + $out;
    }

    /**
     * The resale item a code of a resale base gets, or null:
     *  - an alias: the base's alias representative (lowest id, AliasResolver:
     *    the alias sheet comes from it);
     *  - the code of a resale raw material itself (a candidate): that raw
     *    material's own resale SDS. The owner's rule is the raw material's
     *    own data (verifier, 2026-12-16): the send path would take a
     *    sibling's published sheet first, which is reported in 'send_rm';
     *  - any other code: the send path's pick (a published resale sheet
     *    first, then the raw material with this code, then the lowest id).
     * 'rm' is the raw material whose SDS that is; 'key' the item it belongs
     * to (a pack variant with the same data is folded into another item).
     *
     * @return array{key: string, rm: int, send_rm: int}|null
     */
    private function resaleItemForCode(string $code, bool $viaAlias): ?array
    {
        $w     = $this->world();
        $base  = self::codeKey($code);
        $cands = $w['resaleCands'][$base] ?? null;
        if ($cands === null) {
            return null;
        }
        if ($viaAlias) {
            $rm = $w['resaleByBase'][$base];
            return ['key' => 'resale:' . $w['resaleItemOf'][$rm], 'rm' => $rm, 'send_rm' => $rm];
        }
        $send = self::sendPick($w, $cands, self::upper($code));
        $own  = $w['rmByCode'][self::upper($code)] ?? null;
        $rm   = ($own !== null && in_array($own, $cands, true)) ? $own : $send;
        return ['key' => 'resale:' . $w['resaleItemOf'][$rm], 'rm' => $rm, 'send_rm' => $send];
    }

    /**
     * Active private label item whose custom code is this code (upper case),
     * or with $withPack, whose custom code is followed by a pack extension
     * ("ACME-100-5": the longest custom code before a '-'). The lowest id
     * when several share a code.
     */
    private function plForCode(string $up, bool $withPack): ?int
    {
        $w = $this->world();
        if (!$withPack) {
            return $w['plByCode'][$up][0] ?? null;
        }
        $pos = strlen($up);
        while (($pos = strrpos(substr($up, 0, $pos), '-')) !== false && $pos > 0) {
            $prefix = rtrim(substr($up, 0, $pos));
            if (isset($w['plByCode'][$prefix])) {
                return $w['plByCode'][$prefix][0];
            }
        }
        return null;
    }

    /**
     * Shipments since $years ago, resolved with shipmentTargets() (the item
     * code and the alias / customer code of each line; as the Prop 65 Report
     * resolves them): the item keys shipped (every private label item of a
     * custom code they share), and the alias groups shipped (aliasShipKey():
     * internal base and alias code without its pack size; a private label
     * item named after an alias). 'rm_bases': the codes before the first
     * hyphen (codeKey()) of shipped codes that are raw materials' codes (a
     * private label item made from a raw material and printing its code,
     * migration 077: that raw material need not be a resale item).
     *
     * @return array{items: array<string, true>, aliases: array<string, true>, rm_bases: array<string, true>}
     */
    public function shippedKeys(int $years = self::SHIPPED_YEARS): array
    {
        if ($this->shippedKeys !== null) {
            return $this->shippedKeys;
        }
        $w     = $this->world();
        $keys  = ['items' => [], 'aliases' => [], 'rm_bases' => []];
        $since = gmdate('Y-m-d', strtotime('-' . $years . ' years'));
        $seen  = [];
        foreach ($this->db->fetchAll(
            "SELECT DISTINCT item_code, item_name FROM shipment_detail WHERE date_shipped >= ?",
            [$since]
        ) as $r) {
            foreach ([(string) ($r['item_name'] ?? ''), (string) ($r['item_code'] ?? '')] as $code) {
                $up = self::upper($code);
                if ($up === '' || isset($seen[$up])) {
                    continue;
                }
                $seen[$up] = true;
                if (isset($w['rmByBase'][self::codeKey($code)])) {
                    $keys['rm_bases'][self::codeKey($code)] = true;
                }
                // every item the code counts as (a custom code several private label items share: each)
                foreach ($this->shipmentTargets($code) as $res) {
                    if ($res['item'] !== null) {
                        $keys['items'][$res['item']] = true;
                    }
                    if ($res['alias'] !== null) {
                        $a = $w['alias'][$res['alias']];
                        $keys['aliases'][self::aliasShipKey((string) $a['customer_code'], (string) $a['internal_code_base'])] = true;
                    }
                }
            }
        }
        return $this->shippedKeys = $keys;
    }

    /**
     * True when the item shipped in the window: a shipment resolves to it
     * (its code, a pack variant of it, one of its aliases). A private label
     * item: its custom code (full code, pack extension allowed), the alias it
     * is named after (any pack size of that alias code, 'alias_key'), or
     * (named after its finished good) the finished good; made from a raw
     * material and printing its code (migration 077): a code of that raw
     * material's base shipped (any pack size, 'rm_bases'), or its resale item.
     */
    public function itemShipped(array $item, int $years = self::SHIPPED_YEARS): bool
    {
        $keys = $this->shippedKeys($years);
        if ($item['type'] === 'pl') {
            $aliasKey = (string) ($item['alias_key'] ?? '');
            return match ($item['identity'] ?? 'custom') {
                // the alias group (any pack size of its alias code): aliasShipKey()
                'shared_alias' => $aliasKey !== '' && isset($keys['aliases'][$aliasKey]),
                // made from a raw material (migration 077): its code (any pack size) shipped, or its resale item if it is one
                'base'         => ($item['made_from']['type'] ?? 'fg') === 'rm'
                    ? isset($keys['rm_bases'][self::codeKey((string) $item['made_from']['code'])])
                        || isset($keys['items']['resale:' . ($this->world()['resaleItemOf'][(int) $item['made_from']['id']] ?? 0)])
                    : isset($keys['items']['fg:' . $item['made_from']['id']]),
                default        => isset($keys['items'][$item['key']]),
            };
        }
        return isset($keys['items'][$item['key']]);
    }

    /* ==================================================================
     *  8. The lookup page
     * ================================================================*/

    /**
     * Answer the search box. $q: CAS number, item code, alias / customer
     * code (pack extension or not) or raw material code. $target: an exact
     * choice from a pick list ('fg:12', 'resale:5', 'pl:3', 'rawmaterial:7').
     * With $budgetSeconds the SDS computations stop after that long and
     * 'pending' says how many items still need it (the page reloads itself).
     */
    public function lookup(string $q, ?string $target, bool $shippedOnly, ?float $budgetSeconds = null): array
    {
        $q = trim($q);
        if ($target !== null && $target !== '') {
            return $this->lookupTarget($target, $q, $shippedOnly, $budgetSeconds);
        }
        if ($q === '') {
            return ['mode' => 'empty'];
        }
        $cas = self::queryCas($q);
        if ($cas !== null && (!preg_match('/^\d+$/', $q) || $this->exactCodeTargets($q) === [])) {
            return $this->casResult($cas, $shippedOnly, $budgetSeconds) + ['query' => $q];
        }
        $targets = $this->exactCodeTargets($q);
        if (count($targets) === 1) {
            return $this->lookupTarget(array_key_first($targets), $q, $shippedOnly, $budgetSeconds, reset($targets));
        }
        if ($targets === []) {
            $targets = $this->partialTargets($q);
            if ($targets === []) {
                return ['mode' => 'none', 'query' => $q];
            }
            return ['mode' => 'pick', 'query' => $q, 'exact' => false, 'choices' => $targets];
        }
        return ['mode' => 'pick', 'query' => $q, 'exact' => true, 'choices' => $targets];
    }

    /**
     * Exact matches of a code, one entry per target:
     * target => ['label' => ..., 'how' => [...]]. First what a shipment of
     * the code gets (resolveShipment(): finished good, alias, private label
     * code, resale item); the finished good whose own product code it is
     * when the code is also an alias customer code; an alias typed without
     * its pack extension; every private label item with this custom code
     * (every one, when several share it); a raw material code: a
     * resale candidate resolves to its own resale item (pack variants with
     * the same data: the item they are folded into), another raw material
     * to itself. Private label items made from a matched finished good are
     * folded into that finished good (same chemistry, same SDS column).
     */
    public function exactCodeTargets(string $q): array
    {
        $w     = $this->world();
        $items = $this->items();
        $up    = self::upper($q);
        $base  = self::codeKey($q);
        $out   = [];
        $add   = function (string $target, string $how) use (&$out, $items): void {
            if (!in_array($how, $out[$target]['how'] ?? [], true)) {
                $out[$target]['how'][] = $how;
            }
            $out[$target]['label'] ??= $this->targetLabel($target, $items);
        };

        $res = $this->resolveShipment($q);
        if ($res['item'] !== null) {
            $add($res['item'], $res['how']);
        } elseif ($res['alias'] !== null) {
            // An alias whose base has nothing to evaluate (No SDS required, or no SDS
            // source at all): say what it points at instead of "Nothing found".
            $a     = $w['alias'][$res['alias']];
            $noSds = isset($w['noSds'][self::codeKey((string) $a['internal_code_base'])]);
            $tgt   = $this->aliasTarget($a) ?? ('alias:' . $res['alias']);
            $add($tgt, $res['how'] . ($noSds ? ' (No SDS required)' : (str_starts_with($tgt, 'rawmaterial:') ? ' (no resale SDS)' : '')));
        }
        if ($res['alias'] !== null && isset($w['fgByCode'][$up])) {
            // The code is an alias customer code and also a finished good's own product
            // code (a shipment gets the alias's SDS): both are offered, the alias first (P3: a pick list).
            $ownFg = (int) $w['fgByCode'][$up];
            $add('fg:' . $ownFg, 'finished good ' . $w['fg'][$ownFg]['code']);
        }
        if ($res['alias'] !== null || $res['pl'] !== null || $res['pl_ids'] !== []) {
            // The code is an alias or private label custom code and also the code a resale item
            // is shown under (its bare base, e.g. QRS10 for QRS10-1): both are offered
            // (lead, 2026-12-16, round 4; the same as a finished good's own code above).
            $ri = $this->resaleItemForCode($q, false);
            if ($ri !== null && isset($items[$ri['key']]) && self::upper((string) $items[$ri['key']]['code']) === $up && !isset($out[$ri['key']])) {
                $it = $items[$ri['key']];
                $add($ri['key'], 'resale item ' . $it['code'] . ($it['rm_code'] !== $it['code'] ? ' (raw material ' . $it['rm_code'] . ')' : ''));
            }
        }
        if ($res['pl'] === null && str_starts_with((string) $res['item'], 'resale:') && ($plPack = $this->plForCode($up, true)) !== null) {
            // A resale code that is also a private label custom code followed by a pack
            // extension (RS710-5 with custom code RS710): resolveShipment() takes the resale
            // item, as the send path; the private label item(s) are offered too.
            foreach ($w['plByCode'][self::upper((string) $w['pl'][$plPack]['custom_code'])] ?? [$plPack] as $plId) {
                $it = $this->plItem($plId);
                $add('pl:' . $plId, 'private label code ' . $it['code'] . ' (' . $it['manufacturer'] . ', made from ' . self::madeFromText($it) . ')');
            }
        }
        // An alias typed without its pack extension (AliasResolver::resolveByCustomerCode):
        // the alias code without its pack size (UV49-9800 finds UV49-9800-2G), else
        // the code before the first hyphen.
        if ($res['alias'] === null) {
            $typed = self::upper(PackExtensions::strip($q));
            $hit   = null;
            foreach ($w['alias'] as $id => $a) {
                if (self::upper(PackExtensions::strip((string) $a['customer_code'])) === $typed) {
                    $hit = $id;
                    break;
                }
            }
            if ($hit === null) {
                foreach ($w['alias'] as $id => $a) {
                    if (self::codeKey((string) $a['customer_code']) === $base) {
                        $hit = $id;
                        break;
                    }
                }
            }
            if ($hit !== null) {
                $a = $w['alias'][$hit];
                $add($this->aliasTarget($a) ?? ('alias:' . $hit), 'alias ' . $a['customer_code'] . ' of ' . $a['internal_code_base']);
            }
        }
        // Every active private label item with this custom code (typed with a pack
        // extension too: every item sharing the custom code it resolved to)
        foreach (array_unique(array_merge($w['plByCode'][$up] ?? [], (array) $res['pl_ids'])) as $plId) {
            $it = $this->plItem($plId);
            $add('pl:' . $plId, 'private label code ' . $it['code'] . ' (' . $it['manufacturer'] . ', made from ' . self::madeFromText($it) . ')');
        }
        // A raw material code
        $rmId = $w['rmByCode'][$up] ?? null;
        if ($rmId !== null) {
            $rm = $w['rm'][$rmId];
            if (isset($w['resaleItemOf'][$rmId])) {
                // Its own resale SDS (resolveShipment() already gives it for the code itself).
                $key = 'resale:' . $w['resaleItemOf'][$rmId];
                if (!isset($out[$key])) {
                    $add($key, $w['resaleItemOf'][$rmId] === $rmId
                        ? 'resale item ' . $items[$key]['code'] . ' (raw material ' . $rm['internal_code'] . ')'
                        : 'raw material ' . $rm['internal_code'] . ', same Prop 65 data as resale item ' . $items[$key]['code'] . ' (' . $items[$key]['rm_code'] . ')');
                }
            } else {
                $add('rawmaterial:' . $rmId, 'raw material ' . $rm['internal_code']);
            }
        } elseif ($out === [] && isset($w['rmByBase'][$base])) {
            $first = $w['rmByBase'][$base][0];
            $add('rawmaterial:' . $first, 'raw material ' . $w['rm'][$first]['internal_code']);
        }
        // A private label item whose finished good also matched folds into it; one made from a
        // raw material (migration 077), into that raw material's resale item (the same chemistry).
        foreach (array_keys($out) as $t) {
            if (str_starts_with($t, 'pl:')) {
                $pl   = $w['pl'][(int) substr($t, 3)] ?? [];
                $rmId = (int) ($pl['raw_material_id'] ?? 0);
                $fgId = (int) ($pl['finished_good_id'] ?? 0);
                if ($rmId > 0 ? isset($w['resaleItemOf'][$rmId], $out['resale:' . $w['resaleItemOf'][$rmId]]) : isset($out['fg:' . $fgId])) {
                    unset($out[$t]);
                }
            }
        }
        return $out;
    }

    /** Where an alias's SDS comes from (AliasResolver): its finished good with a current formula, else the resale item of its base (the alias representative). */
    private function aliasTarget(array $alias): ?string
    {
        $r = $this->productResolution((string) $alias['internal_code_base'], (string) $alias['customer_code'], true);
        if ($r['item'] !== null) {
            return $r['item'];
        }
        $ids = $this->world()['rmByBase'][self::codeKey((string) $alias['internal_code_base'])] ?? [];
        return $ids !== [] ? 'rawmaterial:' . $ids[0] : null;
    }

    private function targetLabel(string $target, array $items): string
    {
        $w = $this->world();
        [$kind, $id] = self::splitSource($target);
        $it = $items[$target] ?? (in_array($kind, ['fg', 'pl'], true) ? $this->itemForTarget($target) : null);
        if ($it !== null) {
            return self::TYPE_LABELS[$it['type']] . ' ' . $it['code'] . ($it['description'] !== '' ? ' — ' . $it['description'] : '')
                . ($it['type'] === 'pl' ? ' (' . $it['manufacturer'] . ', made from ' . self::madeFromText($it) . ')' : '')
                . (!empty($it['inactive']) ? ' (inactive)' : '');
        }
        if ($kind === 'fg' && isset($w['fg'][$id])) {
            $fg = $w['fg'][$id];
            return 'Finished good ' . $fg['code'] . ($fg['description'] !== '' ? ' — ' . $fg['description'] : '') . ' (no current formula)';
        }
        if ($kind === 'pl' && isset($w['pl'][$id])) {
            $pl = $this->plItem($id);
            if ($pl['made_from']['type'] === 'rm') {   // migration 077
                return 'Private label ' . $pl['code'] . ' (' . $pl['manufacturer'] . ', made from raw material ' . $pl['made_from']['code'] . ', ' . $this->plRawMaterialUnusableText($pl['made_from']['id']) . ')';
            }
            return 'Private label ' . $pl['code'] . ' (' . $pl['manufacturer'] . ', made from ' . $pl['made_from']['code'] . ', which has no current formula)';
        }
        if ($kind === 'rawmaterial' && isset($w['rm'][$id])) {
            $rm = $w['rm'][$id];
            return 'Raw material ' . $rm['internal_code'] . (trim((string) $rm['supplier_product_name']) !== '' ? ' — ' . $rm['supplier_product_name'] : '');
        }
        if ($kind === 'alias' && isset($w['alias'][$id])) {
            return 'Alias ' . $w['alias'][$id]['customer_code'] . ' (points at ' . $w['alias'][$id]['internal_code_base'] . ', which has no SDS source)';
        }
        return $target;
    }

    /** Partial matches (code or description contains the text), at most 60. */
    public function partialTargets(string $q): array
    {
        $w     = $this->world();
        $items = $this->items();
        $needle = mb_strtolower(trim($q));
        if (mb_strlen($needle) < 2) {
            return [];
        }
        $hit = static fn (string ...$hay): bool => array_filter($hay, static fn (string $h): bool => str_contains(mb_strtolower($h), $needle)) !== [];
        $out = [];
        foreach ($items as $key => $it) {
            $aliasText   = implode(' ', array_map(static fn (array $a): string => $a['code'] . ' ' . $a['description'], $it['aliases']));
            $variantText = implode(' ', array_map(static fn (array $v): string => $v['code'], (array) ($it['variants'] ?? [])));
            if ($hit($it['code'], $it['description'], $aliasText, $variantText, (string) ($it['rm_code'] ?? ''))) {
                $out[$key] = ['label' => $this->targetLabel($key, $items), 'how' => ['contains "' . $q . '"']];
            }
        }
        foreach ($w['rm'] as $id => $rm) {
            if (count($out) >= 60) {
                break;
            }
            if (isset($w['resaleItemOf'][$id])) {
                continue;   // a resale item (or folded into one): listed above
            }
            if ($hit((string) $rm['internal_code'], (string) $rm['supplier_product_name'])) {
                $out['rawmaterial:' . $id] = ['label' => $this->targetLabel('rawmaterial:' . $id, $items), 'how' => ['contains "' . $q . '"']];
            }
        }
        return array_slice($out, 0, 60, true);
    }

    private function lookupTarget(string $target, string $q, bool $shippedOnly, ?float $budget, ?array $match = null): array
    {
        $w   = $this->world();
        [$kind, $id] = self::splitSource($target);
        $how = $match['how'] ?? [];
        if ($kind === 'rawmaterial') {
            return $this->rawMaterialResult($id, $shippedOnly, $budget) + ['query' => $q, 'how' => $how];
        }
        if ($kind === 'alias') {
            return ['mode' => 'unresolved', 'query' => $q, 'how' => $how, 'message' => $this->targetLabel($target, $this->items())];
        }
        if ($this->itemForTarget($target) === null) {
            if ($kind === 'fg' && isset($w['fg'][$id])) {
                $fg = $w['fg'][$id];
                return ['mode' => 'unresolved', 'query' => $q, 'how' => $how,
                        'message' => 'Finished good ' . $fg['code'] . (!$fg['active'] ? ' is inactive and' : '')
                            . ' has no current formula, so its Prop 65 chemicals cannot be evaluated (the Prop 65 Report lists its shipments under "could not be evaluated").',
                        'link' => '/finished-goods/' . $id . '/edit'];
            }
            if ($kind === 'pl' && isset($w['pl'][$id]) && $this->plItem($id)['made_from']['type'] === 'rm') {   // migration 077
                $pl = $this->plItem($id);
                return ['mode' => 'unresolved', 'query' => $q, 'how' => $how,
                        'message' => 'Private label item ' . $pl['code'] . ' of ' . $pl['manufacturer'] . ' is made from raw material '
                            . $pl['made_from']['code'] . ', ' . $this->plRawMaterialUnusableText($pl['made_from']['id']) . ', so its Prop 65 chemicals are not evaluated.',
                        'link' => $pl['link']];
            }
            if ($kind === 'pl' && isset($w['pl'][$id])) {
                $pl = $this->plItem($id);
                return ['mode' => 'unresolved', 'query' => $q, 'how' => $how,
                        'message' => 'Private label item ' . $pl['code'] . ' of ' . $pl['manufacturer'] . ' is made from finished good '
                            . $pl['made_from']['code'] . ', which has no current formula, so its Prop 65 chemicals cannot be evaluated.',
                        'link' => $pl['link']];
            }
            return ['mode' => 'none', 'query' => $q];
        }
        // The raw material whose resale SDS the typed code gets (a folded pack variant), and the send path's pick.
        $res = $q !== '' ? $this->resolveShipment($q) : null;
        $via = ($res !== null && $res['item'] === $target) ? $res : null;
        return $this->itemResult($target, $shippedOnly, $budget, $via['rm'] ?? null, $via['send_rm'] ?? null) + ['query' => $q, 'how' => $how];
    }

    /**
     * One item: every Prop 65 chemical listed by its raw materials, with the
     * SDS column. Also an item left out of the lists because its finished
     * good is inactive (itemForTarget(); 'inactive' set). For a resale item
     * reached through a code: $viaRm, the raw material whose resale SDS it
     * is (a pack variant folded into the item is named in its sources and
     * as 'variant'); $sendRm, the send path's pick ('send' when that sheet is
     * another item's).
     */
    public function itemResult(string $itemKey, bool $shippedOnly, ?float $budget = null, ?int $viaRm = null, ?int $sendRm = null): array
    {
        $w     = $this->world();
        $items = $this->items();
        $item  = $this->itemForTarget($itemKey);
        if ($item === null) {
            return ['mode' => 'none'];
        }
        $chem  = $this->chemistries([$item['source']], $budget);
        if ($chem['pending'] !== []) {
            return ['mode' => 'pending', 'pending' => count($chem['pending']), 'total' => 1];
        }
        $res = $chem['results'][$item['source']];
        if (empty($res['evaluated'])) {
            // None of its raw materials lists anything: the SDS is still run for the one item
            // shown, so the page never says what its SDS prints without asking it (verifier, 2026-12-16).
            $t0  = microtime(true);
            $res = $this->computeFresh($item['source'], true);
            $this->stats['computed']++;
            $this->stats['compute_ms'] += (int) round((microtime(true) - $t0) * 1000);
        }
        $variant = null;
        $send    = null;
        if ($item['type'] === 'resale') {
            if ($viaRm !== null && $viaRm !== $item['id'] && isset($w['rm'][$viaRm])) {
                $variant = ['id' => $viaRm, 'code' => trim((string) $w['rm'][$viaRm]['internal_code'])];
                $res['chemicals'] = $this->relabelFoldedVariants((array) $res['chemicals'], (int) $item['id'], [$viaRm]);
            }
            if ($sendRm !== null && ($w['resaleItemOf'][$sendRm] ?? null) !== $item['id'] && isset($w['rm'][$sendRm])) {
                $send = ['id' => $sendRm, 'code' => trim((string) $w['rm'][$sendRm]['internal_code']), 'item' => 'resale:' . ($w['resaleItemOf'][$sendRm] ?? $sendRm)];
            }
        }
        $related = [];
        foreach ($items as $k => $it) {
            if ($k !== $itemKey && $it['source'] === $item['source']) {
                $related[] = $it;
            }
        }
        return [
            'mode'      => 'item',
            'item'      => $item,
            'related'   => $related,
            'result'    => $res,
            'shipped'   => $this->itemShipped($item),
            'shippedOnly' => $shippedOnly,
            'variant'   => $variant,
            'send'      => $send,
        ];
    }

    /**
     * A resale item's sources named after the raw materials actually shipped
     * or searched when they are pack variants folded into it (same Prop 65
     * data, same result): "RS500-5 (same data as RS500-1)", or with the
     * item's own raw material among them "RS500-1, RS500-5 (same data)".
     * $headRm: the item's raw material; $rmIds: the raw materials reached.
     */
    public function relabelFoldedVariants(array $chemicals, int $headRm, array $rmIds): array
    {
        $w     = $this->world();
        $rmIds = array_values(array_unique(array_map('intval', $rmIds)));
        if ($rmIds === [] || $rmIds === [$headRm] || !isset($w['rm'][$headRm])) {
            return $chemicals;
        }
        $codes = [];
        foreach ($rmIds as $id) {
            if (isset($w['rm'][$id])) {
                $codes[] = trim((string) $w['rm'][$id]['internal_code']);
            }
        }
        sort($codes, SORT_STRING);
        $label = implode(', ', $codes) . (in_array($headRm, $rmIds, true)
            ? ' (same data)'
            : ' (same data as ' . trim((string) $w['rm'][$headRm]['internal_code']) . ')');
        foreach ($chemicals as $k => $c) {
            foreach ((array) ($c['sources'] ?? []) as $i => $s) {
                if ((int) ($s['rm'] ?? 0) === $headRm) {
                    $chemicals[$k]['sources'][$i]['code'] = $label;
                    if (count($rmIds) === 1) {
                        $chemicals[$k]['sources'][$i]['rm'] = $rmIds[0];   // its link opens the variant
                    }
                }
            }
        }
        return $chemicals;
    }

    /** A CAS number: the list entry, the raw materials that list it, every item containing one of them. */
    public function casResult(string $cas, bool $shippedOnly, ?float $budget = null): array
    {
        $w      = $this->world();
        $listCas = $w['listCanon'][$cas] ?? null;
        $entry  = $listCas !== null ? $w['list'][$listCas] : null;
        $rms    = $this->rawMaterialsListingCas($cas, $entry['chemical_name'] ?? null);
        $keys   = $this->itemsContainingRawMaterials(array_keys($rms));
        $items  = $this->items();
        if ($shippedOnly) {
            $keys = array_values(array_filter($keys, fn (string $k): bool => $this->itemShipped($items[$k])));
        }
        $sources = array_values(array_unique(array_map(static fn (string $k): string => $items[$k]['source'], $keys)));
        $nameKey = $entry !== null ? self::chemicalKey('', $entry['chemical_name']) : null;
        $chem    = $this->chemistries($sources, $budget, array_values(array_filter(['cas:' . $cas, $nameKey])));
        if ($chem['pending'] !== []) {
            return ['mode' => 'pending', 'pending' => count($chem['pending']), 'total' => count($sources)];
        }
        $rows   = [];
        // Counted per item (an item whose raw materials list the chemical under its CAS
        // and under a name only it shares with another list row has two rows): named
        // when the SDS names it in any of them, else the reason of its first row.
        $counts = ['fg' => 0, 'resale' => 0, 'pl' => 0, 'named' => 0, 'not_named' => 0, 'reasons' => []];
        foreach ($keys as $k) {
            $it    = $items[$k];
            $res   = $chem['results'][$it['source']];
            $hit   = false;
            $named = false;
            $why   = null;
            foreach ($res['chemicals'] as $ck => $c) {
                if ($ck !== 'cas:' . $cas && $ck !== $nameKey) {
                    continue;
                }
                $hit    = true;
                $rows[] = ['item' => $it, 'chemical' => $c, 'error' => $res['error']];
                $named  = $named || $c['sds']['named'];
                $why  ??= $c['sds']['text'];
            }
            if ($hit) {
                $counts[$it['type']]++;
                if ($named) {
                    $counts['named']++;
                } else {
                    $counts['not_named']++;
                    $counts['reasons'][$why] = ($counts['reasons'][$why] ?? 0) + 1;
                }
            }
        }
        usort($rows, static fn (array $a, array $b): int =>
            [array_search($a['item']['type'], ['fg', 'resale', 'pl'], true), $a['item']['code']]
            <=> [array_search($b['item']['type'], ['fg', 'resale', 'pl'], true), $b['item']['code']]);
        arsort($counts['reasons']);
        $rmRows = [];
        foreach ($rms as $rmId => $hits) {
            $rm = $w['rm'][$rmId];
            foreach ($hits as $h) {
                $rmRows[] = ['rm' => $rmId, 'code' => (string) $rm['internal_code'], 'name' => (string) $rm['supplier_product_name'], 'hit' => $h];
            }
        }
        usort($rmRows, static fn (array $a, array $b): int => strcmp($a['code'], $b['code']));
        return [
            'mode'        => 'cas',
            'cas'         => $cas,
            'entry'       => $entry,
            'rawMaterials'=> $rmRows,
            'rows'        => $rows,
            'counts'      => $counts,
            'shippedOnly' => $shippedOnly,
        ];
    }

    /** A plain raw material: its listing and the items it is in (with the SDS column per chemical it brings). */
    public function rawMaterialResult(int $rmId, bool $shippedOnly, ?float $budget = null): array
    {
        $w = $this->world();
        if (!isset($w['rm'][$rmId])) {
            return ['mode' => 'none'];
        }
        $rm      = $w['rm'][$rmId];
        $listing = $this->rawMaterialListing($rmId);
        $items   = $this->items();
        $keys    = $this->itemsContainingRawMaterials([$rmId]);
        if ($shippedOnly) {
            $keys = array_values(array_filter($keys, fn (string $k): bool => $this->itemShipped($items[$k])));
        }
        $rows = [];
        $used = [];
        if (self::listingHasAny($listing)) {
            $sources = array_values(array_unique(array_map(static fn (string $k): string => $items[$k]['source'], $keys)));
            $chem    = $this->chemistries($sources, $budget);
            if ($chem['pending'] !== []) {
                return ['mode' => 'pending', 'pending' => count($chem['pending']), 'total' => count($sources)];
            }
            $folded = $w['resaleItemOf'][$rmId] ?? $rmId;   // a pack variant folded into a resale item: that item's raw material
            foreach ($keys as $k) {
                $it   = $items[$k];
                $res  = $chem['results'][$it['source']];
                $same = $it['type'] === 'resale' ? $folded : $rmId;
                foreach ($res['chemicals'] as $c) {
                    $mine = array_values(array_filter($c['sources'], static fn (array $s): bool => (int) $s['rm'] === $rmId || (int) $s['rm'] === $same));
                    if ($mine === []) {
                        continue;
                    }
                    if ($same !== $rmId) {   // named after the searched pack variant, not the raw material it is folded into
                        $mine = $this->relabelFoldedVariants([['sources' => $mine]], $same, [$rmId])[0]['sources'];
                    }
                    // Concentration of what this raw material brings (verifier, 2026-12-16), the item's total kept aside.
                    [$conc, $basis] = self::rawMaterialShare($mine);
                    $rows[] = ['item' => $it, 'chemical' => ['sources' => $mine, 'conc' => $conc, 'conc_basis' => $basis,
                               'conc_item' => $c['conc'], 'conc_item_basis' => $c['conc_basis']] + $c, 'error' => $res['error']];
                }
            }
        } else {
            foreach ($keys as $k) {
                $used[] = $items[$k];
            }
        }
        usort($rows, static fn (array $a, array $b): int =>
            [array_search($a['item']['type'], ['fg', 'resale', 'pl'], true), $a['item']['code'], $a['chemical']['name']]
            <=> [array_search($b['item']['type'], ['fg', 'resale', 'pl'], true), $b['item']['code'], $b['chemical']['name']]);
        return [
            'mode'        => 'rawmaterial',
            'rm'          => ['id' => $rmId, 'code' => (string) $rm['internal_code'], 'name' => (string) $rm['supplier_product_name'],
                              'is_prop65' => (int) $rm['is_prop65'], 'threshold' => (float) $w['threshold'],
                              'no_sds' => (int) $rm['sds_not_required'] === 1 || isset($w['noSds'][self::codeKey((string) $rm['internal_code'])])],
            'listing'     => $listing,
            // The resale item it is (its own resale SDS, or folded into a pack variant with the same data); null: a
            // plain raw material, which gets no resale SDS of its own (the Prop 65 Report cannot evaluate a shipment of it).
            'resaleItem'  => isset($w['resaleItemOf'][$rmId]) ? ($items['resale:' . $w['resaleItemOf'][$rmId]] ?? null) : null,
            'shipment'    => $this->resolveShipment((string) $rm['internal_code']),   // what a shipment of its code gets
            'rows'        => $rows,
            'usedIn'      => $used,
            'itemCount'   => count($keys),
            'shippedOnly' => $shippedOnly,
        ];
    }

    /**
     * What one raw material's sources bring into an item: the SDS composition
     * value it contributes for an auto-detected CAS (summed over its lines
     * and sub-components), else its own % of the product for a manual entry
     * (as the SDS uses it), else unknown.
     *
     * @return array{0: ?float, 1: ?string} [concentration, 'composition' | 'raw material' | null]
     */
    public static function rawMaterialShare(array $sources): array
    {
        $sum = null;
        foreach ($sources as $s) {
            if (($s['kind'] ?? '') === 'auto' && isset($s['contrib']) && $s['contrib'] !== null) {
                $sum = ($sum ?? 0.0) + (float) $s['contrib'];
            }
        }
        if ($sum !== null) {
            return [round($sum, 6), 'composition'];
        }
        $max = null;
        foreach ($sources as $s) {
            if (($s['kind'] ?? '') === 'manual' && isset($s['rm_pct']) && $s['rm_pct'] !== null) {
                $max = max($max ?? 0.0, (float) $s['rm_pct']);
            }
        }
        return $max !== null ? [round($max, 6), 'raw material'] : [null, null];
    }

    /**
     * The note of a CAS the SDS matches although the edit page does not
     * ('hidden_chars': 'raw material' or 'list'). $kind: 'auto' (a
     * constituent), 'manual' (a Manual entry) or 'override' (an Override
     * entry); hiddenKind() gives it for a listing row or source.
     */
    public static function hiddenNote(mixed $where, string $kind = 'auto'): string
    {
        if ($kind === 'override') {
            return self::HIDDEN_OVERRIDE_NOTE;
        }
        if ($kind === 'manual') {
            return $where === 'list' ? self::HIDDEN_MANUAL_LIST_NOTE : self::HIDDEN_MANUAL_NOTE;
        }
        return $where === 'list' ? self::HIDDEN_LIST_NOTE : self::HIDDEN_CHARS_NOTE;
    }

    /** hiddenNote()'s $kind of a listing row, CAS-search hit or item source ('kind', 'is_override' / 'override'). */
    public static function hiddenKind(array $row, bool $auto = false): string
    {
        if ($auto || ($row['kind'] ?? '') === 'auto') {
            return 'auto';
        }
        return !empty($row['is_override']) || !empty($row['override']) ? 'override' : 'manual';
    }

    /**
     * True when a CAS text has characters you cannot see or tell apart from
     * the plain ones: a space before or after it, a no-break, zero-width or
     * other Unicode space, a format character (BOM, soft hyphen, direction
     * marks, joiners, variation selectors), full-width digits / hyphen or a
     * hyphen that looks like '-' (U+2010, U+2011, U+2212, U+FE63). A
     * visible odd character (an inner ASCII space, an en dash) is not one:
     * such a CAS keeps "CAS entered as ...".
     */
    public static function hasHiddenChars(string $cas): bool
    {
        if ($cas !== trim($cas)) {
            return true;
        }
        // ... plus hyphens that look like '-' (U+2010, U+2011, U+2212, U+FE63)
        return preg_match('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\p{Cf}\x{034F}\x{180B}-\x{180D}\x{FE00}-\x{FE0F}\x{FF10}-\x{FF19}\x{FF0D}\x{2010}\x{2011}\x{2212}\x{FE63}]/u', $cas) === 1;
    }

    /** What to do about it: where to re-enter the CAS. */
    public static function hiddenFix(mixed $where): string
    {
        return $where === 'list' ? 'Re-enter the CAS on the Prop 65 List page.' : 'Re-enter the CAS on the raw material.';
    }

    /** Short "where it comes from" text of a source row (CSV / PDF): "R123 (auto, 2.5% in raw material) via SUB1 > SUB2". */
    public static function sourceText(array $s): string
    {
        $kind = $s['kind'] === 'auto'
            ? 'auto, ' . self::formatPct($s['pct_in_rm'] !== null ? (float) $s['pct_in_rm'] : null, self::UNKNOWN_PCT_PLAIN) . ' in raw material'
            : 'manual' . (!empty($s['override']) ? ', override' : '') . (!empty($s['legacy']) ? ', name only' : '');
        if (!empty($s['rm_trace'])) {
            $kind .= ', trace';
        }
        if (!empty($s['trade_secret'])) {
            $kind .= ', trade secret';
        }
        if (!empty($s['hidden_chars'])) {
            $kind .= ', ' . self::hiddenNote($s['hidden_chars'], self::hiddenKind($s));
        }
        $via = self::pathTexts((array) ($s['paths'] ?? []));
        return $s['code'] . ' (' . $kind . ')' . ($via !== [] ? ' via ' . implode('; ', $via) : '');
    }

    /**
     * Sub-component paths of a source as text ("SUB1 > SUB2"); [] when the
     * raw material is only a direct line of the item ("direct" is named only
     * when it is also inside a sub-component).
     *
     * @return list<string>
     */
    public static function pathTexts(array $paths): array
    {
        $out    = [];
        $direct = false;
        foreach ($paths as $p) {
            if (($p['via'] ?? []) === []) {
                $direct = true;
            } else {
                $out[implode(' > ', $p['via'])] = true;
            }
        }
        if ($out === []) {
            return [];
        }
        return array_merge($direct ? ['direct'] : [], array_keys($out));
    }
}
