<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Services\Prop65TraceService;
use SDS\Services\TSCAService;

/**
 * Prop65LookupController — /prop65-lookup, "Prop 65 Lookup" (owner,
 * 2026-12-16): which items trip California Prop 65 and which raw material
 * lists the chemical. One search box: a CAS number, or an internal code
 * (finished good, resale, private label), an alias / customer code (with or
 * without a pack extension) or a raw material code. A "Shipped in the last 3
 * years" tick box and a CSV download of the current result. Read access to
 * Reports (AuthMiddleware maps /prop65-lookup to 'reports').
 *
 * All rules live in Prop65TraceService.
 */
class Prop65LookupController
{
    /**
     * Seconds of SDS computation one page load may spend on items whose data
     * changed since they were last computed; the rest is done by the next
     * load (the page reloads itself), so no request runs into a time-out.
     */
    private const PAGE_BUDGET_SECONDS = 15.0;

    public function index(): void
    {
        session_release();   // read-only page; other tabs need not wait

        $q       = trim((string) ($_GET['q'] ?? ''));
        $target  = trim((string) ($_GET['item'] ?? ''));
        if ($target !== '' && !preg_match('/^(fg|resale|pl|rawmaterial|alias):\d+$/', $target)) {
            $target = '';
        }
        $shipped = !empty($_GET['shipped']);
        $csv     = ($_GET['format'] ?? '') === 'csv';

        Prop65TraceService::ensureMemory();
        $t0      = microtime(true);
        $service = new Prop65TraceService();
        // Without the cache table (migration 073 not run yet, or it failed) nothing computed is
        // kept, so a page that reloads itself would start over every time: answer in one go.
        $noCache = !$service->cacheAvailable();
        $budget  = ($csv || $noCache) ? null : self::PAGE_BUDGET_SECONDS;
        if ($budget === null) {
            set_time_limit(0);
        }
        $result  = $service->lookup($q, $target !== '' ? $target : null, $shipped, $budget);
        $seconds = microtime(true) - $t0;

        if ($csv && in_array($result['mode'] ?? '', ['cas', 'item', 'rawmaterial'], true)) {
            $this->outputCsv($result, $q, $shipped);
            return;
        }

        view('prop65-lookup/index', [
            'pageTitle' => 'Prop 65 Lookup',
            'query'     => $q,
            'target'    => $target,
            'shipped'   => $shipped,
            'result'    => $result,
            'noCache'   => $noCache,
            'stats'     => $service->stats,
            'seconds'   => $seconds,
            'years'     => Prop65TraceService::SHIPPED_YEARS,
        ]);
    }

    /** Query string for a link on the page (keeps the tick box). */
    public static function url(array $params, bool $shipped): string
    {
        if ($shipped) {
            $params['shipped'] = 1;
        }
        return '/prop65-lookup?' . http_build_query($params);
    }

    /**
     * One flat table (one row per item and chemical), then the raw materials
     * (the ones that list the CAS, or the searched raw material's listing).
     */
    private function outputCsv(array $r, string $q, bool $shipped): void
    {
        $name = match ($r['mode']) {
            'cas'         => 'CAS_' . $r['cas'],
            'item'        => $r['item']['code'],
            'rawmaterial' => $r['rm']['code'],
        };
        $filename = 'Prop65_Lookup_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $name) . '_' . date('Ymd') . '.csv';
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-cache, no-store, must-revalidate');

        $out = fopen('php://output', 'w');
        $put = static fn (array $row) => fputcsv($out, $row, escape: '\\');

        $put(['Prop 65 Lookup']);
        $put(['Search:', $q !== '' ? $q : $name]);
        $put(['Items:', $shipped ? 'Shipped in the last ' . Prop65TraceService::SHIPPED_YEARS . ' years' : 'All active items']);
        $put(['Generated:', date('m/d/Y H:i')]);
        if ($r['mode'] === 'cas') {
            $put(['CAS Number:', $r['cas']]);
            $put(['Prop 65 List:', $r['entry'] !== null
                ? $r['entry']['chemical_name'] . ' (' . $r['entry']['toxicity_type'] . ')'
                : 'Not on the Prop 65 list (a manual Override entry can still list it)']);
        } elseif ($r['mode'] === 'item') {
            $it = $r['item'];
            $put(['Item:', Prop65TraceService::TYPE_LABELS[$it['type']] . ' ' . $it['code'] . ' - ' . $it['description']
                . (!empty($it['inactive']) ? ' (inactive: left out of the item lists)' : '')]);
            if (!empty($r['variant'])) {
                $put(['SDS:', 'Resale SDS of raw material ' . $r['variant']['code'] . ', same Prop 65 data as ' . $it['rm_code'] . ' (same result)']);
            }
            if (!empty($r['send'])) {
                $put(['Note:', 'Today a shipment of ' . $q . ' is sent the published resale sheet of ' . $r['send']['code']
                    . ' (the send path takes a published sheet of the same base first); this file shows the SDS of the raw material itself.']);
            }
            if ($r['result']['error'] !== null) {
                $put(['SDS:', 'Could not be evaluated: ' . $r['result']['error']]);
            } elseif ($r['result']['warning_text'] !== '') {
                $put(['SDS Prop 65 Warning:', $r['result']['warning_text']]);
            }
        } else {
            $put(['Raw Material:', $r['rm']['code'] . ' - ' . $r['rm']['name']]);
        }
        $put([]);

        $put([
            'Item Type', 'Item Code', 'Description', 'Aliases', 'Manufacturer', 'Made From',
            'CAS Number', 'Prop 65 Chemical', 'Toxicity', 'Concentration in Item', 'Concentration Basis',
            'Raw Material(s) Listing It', 'SDS Prop 65 Warning',
        ]);
        $rows = [];
        if ($r['mode'] === 'item') {
            foreach ($r['result']['chemicals'] as $c) {
                $rows[] = ['item' => $r['item'], 'chemical' => $c];
            }
            foreach ($r['related'] as $rel) {
                foreach ($r['result']['chemicals'] as $c) {
                    $rows[] = ['item' => $rel, 'chemical' => $c];
                }
            }
        } else {
            $rows = $r['rows'];
        }
        if ($rows === []) {
            $put(['No item in this result has a raw material that lists a Prop 65 chemical.']);
        }
        foreach ($rows as $row) {
            $it    = $row['item'];
            $c     = $row['chemical'];
            $basis = $c['conc_basis'] === 'raw material' ? 'Raw material % (manual entry)' : ($c['conc_basis'] === 'composition' ? 'SDS composition' : '');
            if ($r['mode'] === 'rawmaterial' && ($c['conc_item'] ?? null) !== null
                && ($c['conc'] === null || abs((float) $c['conc_item'] - (float) $c['conc']) > 1e-9 || $c['conc_item_basis'] !== $c['conc_basis'])) {
                // raw material mode: what this raw material brings; the item's total next to it
                $basis .= ($basis !== '' ? '; ' : '') . 'from ' . $r['rm']['code'] . '; '
                    . Prop65TraceService::formatPct((float) $c['conc_item'], Prop65TraceService::UNKNOWN_PCT_PLAIN)
                    . ($c['conc_item_basis'] === 'raw material' ? ' (raw material %)' : '') . ' in the item in total';
            }
            $put([
                Prop65TraceService::TYPE_LABELS[$it['type']],
                $it['code'],
                $it['description'],
                implode(', ', array_map(static fn (array $a): string => $a['code'], $it['aliases'])),
                (string) ($it['manufacturer'] ?? ''),
                (string) ($it['made_from']['code'] ?? ''),
                $c['cas'],
                Prop65TraceService::chemicalLabel($c),
                $c['toxicity'],
                Prop65TraceService::formatPct($c['conc'], Prop65TraceService::UNKNOWN_PCT_PLAIN),
                $basis,
                implode('; ', array_map([Prop65TraceService::class, 'sourceText'], $c['sources'])),
                $c['sds']['text'],
            ]);
        }

        if ($r['mode'] === 'cas' || $r['mode'] === 'rawmaterial') {
            $put([]);
            $put([$r['mode'] === 'cas' ? 'Raw Materials That List It' : 'Prop 65 Listing of the Raw Material']);
            $put(['Raw Material', 'Name', 'CAS Number', 'Prop 65 Chemical', 'Listed As', '% in Raw Material', 'Trace', 'Trade Secret']);
            $listRows = [];
            if ($r['mode'] === 'cas') {
                foreach ($r['rawMaterials'] as $rm) {
                    $listRows[] = [$rm['code'], $rm['name'], $rm['hit']];
                }
            } else {
                foreach ($r['listing']['auto'] as $a) {
                    $listRows[] = [$r['rm']['code'], $r['rm']['name'], ['kind' => 'auto'] + $a];
                }
                foreach ($r['listing']['sds_only'] ?? [] as $a) {
                    $listRows[] = [$r['rm']['code'], $r['rm']['name'], ['kind' => 'auto'] + $a];
                }
                foreach ($r['listing']['manual'] as $m) {
                    $listRows[] = [$r['rm']['code'], $r['rm']['name'], ['kind' => 'manual'] + $m];
                }
            }
            foreach ($listRows as [$code, $rmName, $h]) {
                $auto = $h['kind'] === 'auto';
                $put([
                    $code,
                    $rmName,
                    !empty($h['hidden_chars']) ? TSCAService::normaliseCas((string) $h['list_cas']) : $h['cas_number'],
                    $auto ? $h['chemical_name'] : $h['display_name'],
                    ($auto ? 'Auto (composition)' : 'Manual' . (!empty($h['is_override']) ? ', Override' : '') . (!empty($h['is_legacy']) ? ', name only' : ''))
                        . (!empty($h['hidden_chars']) ? ', ' . Prop65TraceService::hiddenNote($h['hidden_chars'], Prop65TraceService::hiddenKind($h, $auto)) . '. ' . Prop65TraceService::hiddenFix($h['hidden_chars']) : ''),
                    $auto ? Prop65TraceService::formatPct($h['effective_pct'] !== null ? (float) $h['effective_pct'] : null, Prop65TraceService::UNKNOWN_PCT_PLAIN) : '',
                    !empty($h['is_trace']) ? 'Yes' : '',
                    !empty($h['is_trade_secret']) ? 'Yes' : '',
                ]);
            }
        }
        fclose($out);
        exit;
    }
}
