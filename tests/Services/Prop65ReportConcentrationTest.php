#!/usr/bin/env php
<?php
/**
 * Prop 65 shipping report: the Conc. column (owner request 2026-12-17; DB-free).
 *
 * "On the customer prop65 report, list concentration of the cas number in the
 * finished good in the Conc. column. List trace if it's listed as a trace
 * amount. Remove the raw materials listing it column."
 *
 *   a. Prop65TraceService::reportConcentration(): the composition value
 *      (formatted like the other percentages: no trailing zeros); "trace" as
 *      the SDS's Prop 65 warning marks it when the SDS names the chemical,
 *      and the same rule (every composition row below the Auto-Trace
 *      Threshold on its own, every Manual entry the SDS reads marked trace)
 *      when it does not (below 0.01 %, bound in liquid, trade secret, not on
 *      the list); Manual entries the SDS ignores do not count; the threshold
 *      boundary and a changed threshold; "up to X%" for a chemical only
 *      Manual entries bring in (X = the share of the product of those raw
 *      materials, each once), the composition value when its CAS is in the
 *      composition all the same; "n/a"; the Conc. note states the
 *      every-source rule (verifiers, 2026-12-17). Second round: a raw
 *      material that lists the chemical without a percentage gives
 *      "unknown" / "at least X%" (not "trace" or "0%"), unless the SDS marks
 *      it trace; the note says that and that a manual entry the SDS does not
 *      use does not count.
 *   b. The same on chemicals assembled from a snapshot and an SDS result
 *      (Prop65TraceService::buildChemistry(), as the report reads them): lead
 *      at 0.05 % "trace", carbon black at 5 % bound in a liquid "5%",
 *      formaldehyde at 0.005 % "trace", benzene from two Manual entries "up
 *      to 10%", ethylbenzene exactly at the threshold "0.1%"; the SDS results
 *      of a lower and a higher threshold setting. A second item (verifier
 *      cases): benzene at 0.005 % with Manual entries the SDS ignores
 *      (raw material not marked Prop 65, CAS typed "071-43-2") "trace";
 *      carbon black typed two ways (0.06 % + 0.06 %) bound in a liquid
 *      "trace"; a CAS not on the list with an Override entry, in the
 *      composition at 0.2 %, "0.2%"; which Manual entries the SDS reads.
 *      A third (second round): lead from a raw material with 5 % and one
 *      without a percentage "at least 0.5%" (trace when the SDS prints "Lead
 *      (trace)"), cadmium only without one "unknown"; trade-secret DEHP at
 *      0.06 % with a Manual entry the SDS skips (trade-secret conflict:
 *      sds_reads false) "trace". Third round (D1, D2): carbon black at
 *      0.05 % bound in a liquid with a Manual entry without Trace "0.05%"
 *      whether the entry is on the carbon black raw material (R3CBSAME,
 *      hidden behind its auto row) or another one (QCBMAN): the mark of the
 *      warning before the liquid filter ('trace_unfiltered'); lead listed
 *      twice on one raw material (5 % and blank) "at least 0.25%" in either
 *      order (R3PBTW1 / R3PBTW2, 'no_pct_row'). The note (D3), docs (D4).
 *      Fourth round: the note says carbon black / titanium dioxide bound in
 *      a liquid follow the mark of the warning before the SDS leaves them
 *      out (a threshold below 0.01 %: 0.008 % plus a Manual entry with Trace
 *      ticked is "trace", VCC1).
 *   c. CSV rows (ReportController::prop65CsvRows()): no Raw Material(s)
 *      Listing It column, the Concentration line (only with the table), the
 *      same cell texts as the PDF.
 *   d. PDF (ReportPDFService::generateProp65()), read back from the file:
 *      eight columns, none narrower than before (b2f3867), the Conc. cells
 *      on one line, no Raw Material(s) Listing It text, the note.
 *   e. Wiring and docs.
 *
 * Run:
 *   php tests/Services/Prop65ReportConcentrationTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

// As the other PDF tests: TCPDF errors throw instead of die() (exit 0).
define('K_TCPDF_EXTERNAL_CONFIG', true);
define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
define('PDF_IMAGE_SCALE_RATIO', 1.25);

require_once $basePath . '/vendor/autoload.php';
require_once $basePath . '/tests/Support/PdfText.php';

use SDS\Controllers\ReportController;
use SDS\Services\PdfTextMetrics;
use SDS\Services\Prop65TraceService as P;
use SDS\Services\ReportPDFService;
use SDS\Tests\Support\PdfText;

$failures = 0;
$checks   = 0;

function check(bool $ok, string $label, $actual = null): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . var_export($actual, true) . "\n";
    }
}

$src = static fn (string $rel): string => (string) @file_get_contents($basePath . '/' . $rel);

/* ======================================================================
 *  a. reportConcentration()
 * ====================================================================*/

echo "a. Conc. column rule\n";
$yes      = ['named' => true, 'trace' => false, 'text' => P::SDS_YES];
$yesTrace = ['named' => true, 'trace' => true, 'text' => P::SDS_YES_TRACE];
$no       = static fn (string $why): array => ['named' => false, 'trace' => false, 'text' => $why];
$auto     = static fn (int $rm = 1): array => ['rm' => $rm, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => 50.0];
$man      = static fn (int $rm, ?float $rmPct, bool $trace = false, bool $reads = true): array => ['rm' => $rm, 'kind' => 'manual', 'rm_trace' => $trace, 'rm_pct' => $rmPct,
    'sds_reads' => $reads];
$comp     = static fn (?float $conc, array $sds, array $sources = []): array => ['conc' => $conc, 'conc_basis' => $conc !== null ? 'composition' : null,
    'sources' => $sources !== [] ? $sources : [['rm' => 1, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => 50.0]], 'sds' => $sds];
$manOnly  = static fn (?float $conc, array $sds, array $sources): array => ['conc' => $conc, 'conc_basis' => $conc !== null ? 'raw material' : null, 'sources' => $sources, 'sds' => $sds];
$rc       = static fn (array $chem, float $t = 0.1): string => P::reportConcentration($chem, $t);

// Named on the SDS: exactly as the warning marks it.
check($rc($comp(0.05, $yesTrace)) === 'trace', 'lead at 0.05 %, the SDS prints "Lead (trace)": trace');
check($rc($comp(0.25, $yes)) === '0.25%', 'named without the trace mark: the composition value, 0.25%');
check($rc($comp(0.1, $yes)) === '0.1%', 'exactly at the 0.1 % threshold (the SDS: not below it): 0.1%');
check($rc($comp(0.05, $yes, [$auto(1), $man(2, 4.0)])) === '0.05%',
    'named without the mark although below the threshold (a Manual entry not marked trace): the SDS decides, 0.05%');
check($rc($comp(0.5, $yesTrace)) === 'trace', 'the SDS\'s mark wins over the summed figure (a CAS typed two ways, each row below the threshold)');
// Not named on the SDS: the same rule on the concentration in the product.
check($rc($comp(5.0, $no(P::REASON_BOUND))) === '5%', 'carbon black at 5 % bound in a liquid: 5%');
check($rc($comp(0.05, $no(P::REASON_BOUND))) === 'trace', 'carbon black at 0.05 % bound in a liquid: trace');
check($rc($comp(0.005, $no(P::REASON_BELOW))) === 'trace', '0.005 % (below 0.01 %, the SDS does not name it): trace');
check($rc($comp(0.0999, $no(P::REASON_TRADE_SECRET))) === 'trace' && $rc($comp(0.1, $no(P::REASON_TRADE_SECRET))) === '0.1%'
    && $rc($comp(0.1001, $no(P::REASON_NO_TYPE))) === '0.1001%',
    'threshold boundary: 0.0999 % trace, 0.1 % and 0.1001 % the number (below the threshold only)');
check($rc($comp(0.08, $no(P::REASON_BOUND)), 0.05) === '0.08%' && $rc($comp(0.3, $no(P::REASON_BOUND)), 0.5) === 'trace'
    && $rc($comp(0.04, $no(P::REASON_BOUND)), 0.05) === 'trace',
    'a changed Auto-Trace Threshold: 0.08 % is a number at 0.05, 0.3 % is trace at 0.5');
check($rc($comp(0.05, $no(P::REASON_BOUND), [$auto(1), $man(2, 4.0)])) === '0.05%'
    && $rc($comp(0.05, $no(P::REASON_BOUND), [$auto(1), $man(2, 4.0, true)])) === 'trace',
    'not named, a Manual entry of it too: trace only when that entry is marked trace (the SDS: every entry trace)');
// Verifiers, 2026-12-17: a Manual entry the SDS ignores is not an entry of the chemical on the SDS.
check($rc($comp(0.005, $no(P::REASON_BELOW), [$auto(1), $man(2, 5.0, false, false)])) === 'trace'
    && $rc($comp(0.004, $no(P::REASON_BELOW), [$auto(1), $man(2, 5.0, false, false), $man(3, 5.0, false, false)])) === 'trace',
    'not named, below the threshold, Manual entries the SDS ignores (raw material not marked Prop 65, CAS typed "071-43-2") without Trace: trace');
check($rc($comp(0.05, $no(P::REASON_BOUND), [$auto(1), $man(2, 4.0, false, false), $man(3, 1.0)])) === '0.05%',
    'not named, an ignored entry and one the SDS reads without Trace: the number (the one it reads counts)');
// The SDS tests each composition row on its own (a CAS typed two ways is two rows); the figure shown is their sum.
$rows = static fn (array $r, array $sds, float $conc): array => ['conc' => $conc, 'conc_basis' => 'composition', 'conc_rows' => $r, 'sds' => $sds,
    'sources' => [['rm' => 1, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => 50.0]]];
check($rc($rows([0.06, 0.06], $no(P::REASON_BOUND), 0.12)) === 'trace' && $rc($rows([0.06, 0.12], $no(P::REASON_BOUND), 0.18)) === '0.18%'
    && $rc($rows([0.0999, 0.0999], $no(P::REASON_TRADE_SECRET), 0.1998)) === 'trace' && $rc($rows([0.1, 0.01], $no(P::REASON_TRADE_SECRET), 0.11)) === '0.11%',
    'not named, a CAS typed two ways: trace when each row is below the threshold (0.06 + 0.06 = 0.12: trace), else the sum (0.18%)');
check($rc($rows([0.06, 0.06], $yesTrace, 0.12)) === 'trace' && $rc($rows([0.06, 0.06], $no(P::REASON_BOUND), 0.12), 0.05) === '0.12%',
    'named: the SDS\'s mark; rows above a lower threshold (0.05): the sum');
// Only Manual entries bring it in: "up to X%" (X = the raw materials' share of the product), or trace.
check($rc($manOnly(4.0, $yes, [$man(4, 4.0)])) === 'up to 4%', 'a Manual entry, the SDS names it: up to 4% (the raw material\'s share of the product)');
check($rc($manOnly(2.0, $yesTrace, [$man(5, 2.0, true)])) === 'trace', 'a Manual entry marked trace, the SDS prints "(trace)": trace');
check($rc($manOnly(5.0, $no(P::REASON_NOT_ON_LIST), [$man(6, 5.0, false, false)])) === 'up to 5%'
    && $rc($manOnly(5.0, $no(P::REASON_RM_FLAG_OFF), [$man(6, 5.0, true, false)])) === 'trace',
    'a Manual entry the SDS does not use (not on the list, raw material not marked Prop 65), nothing else lists it: up to 5%, or trace when marked trace');
check($rc($manOnly(5.0, $no(P::REASON_NOT_ON_LIST), [$man(6, 5.0, true, false), $man(7, 2.0, false, false)])) === 'up to 7%',
    'two raw materials, one entry not marked trace: up to 7% (5 + 2)');
check($rc($manOnly(2.0, $no(P::REASON_BOUND), [$man(6, 2.0, true), $man(7, 3.0, false, false)])) === 'trace'
    && $rc($manOnly(2.0, $no(P::REASON_BOUND), [$man(6, 2.0), $man(7, 3.0, true, false)])) === 'up to 5%',
    'Manual entries only, the SDS reads one (bound in liquid): as that entry is marked; an entry it ignores does not count');
check($rc($manOnly(6.0, $yes, [$man(4, 4.0), $man(8, 6.0)])) === 'up to 10%' && $rc($manOnly(4.0, $yes, [$man(4, 4.0), $man(4, 4.0)])) === 'up to 4%',
    'two raw materials list it: up to 10% (4 + 6, the upper bound); one raw material with two entries counts once');
check($rc($comp(0.5, $yes, [$auto(1), $man(4, 4.0)])) === '0.5%', 'in the composition and a Manual entry: the composition value (0.5%, not up to 4%)');
$ovr = static fn (array $r, array $sds, bool $trace = false, bool $reads = true): array => ['conc' => 10.0, 'conc_basis' => 'raw material', 'conc_rows' => $r,
    'sds' => $sds, 'sources' => [['rm' => 9, 'kind' => 'manual', 'rm_trace' => $trace, 'rm_pct' => 10.0, 'sds_reads' => $reads]]];
check($rc($ovr([0.2], $yes)) === '0.2%' && $rc($ovr([0.15, 0.05], $yes)) === '0.2%' && $rc($ovr([0.2], $yesTrace, true)) === 'trace'
    && $rc($ovr([], $yes)) === 'up to 10%',
    'a CAS not on the list, only an Override entry lists it, in the composition at 0.2 %: 0.2% (not up to 10%); not in the composition: up to 10%');
check($rc($ovr([0.05], $no(P::REASON_RM_FLAG_OFF), false, false)) === 'trace' && $rc($ovr([0.2], $no(P::REASON_RM_FLAG_OFF), false, false)) === '0.2%',
    'the same, not named: its composition rows against the threshold (0.05 % trace, 0.2 % the number)');
check($rc($manOnly(3.0, $yes, [])) === 'up to 3%', 'a chemical the SDS names without a listing (safety net, no sources): its entry\'s figure');
check($rc(['conc' => null, 'conc_basis' => null, 'sources' => [$auto(3)], 'sds' => $no(P::REASON_NOT_IN_COMP)]) === 'n/a'
    && $rc(['conc' => null, 'conc_basis' => null, 'sources' => [$auto(3)], 'sds' => $no(P::REASON_ERROR . 'Boom')]) === 'n/a',
    'unknown (not in the SDS composition, SDS not computed): n/a (plain text)');
check($rc($comp(12.345678, $yes)) === '12.3457%' && $rc($comp(2.0, $yes)) === '2%' && $rc($comp(0.00005, $no(P::REASON_BELOW)), 0.00001) === '<0.0001%'
    && $rc($manOnly(12.5, $yes, [$man(4, 12.5)])) === 'up to 12.5%',
    'formatting: up to 4 decimals, no trailing zeros, <0.0001% only below that');
// Verifiers, 2026-12-17 (second round): a raw material lists it in its composition without a percentage (pct_exact,
// pct_min and pct_max blank: 'pct_in_rm' null). The SDS counts that as 0 %, so the amount is not known: "unknown",
// or "at least X%" for what its other rows and raw materials give; "trace" only when the SDS warning marks it so.
$noPct = static fn (int $rm = 7, ?float $rmPct = 20.0): array => ['rm' => $rm, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => $rmPct, 'pct_in_rm' => null];
$known = static fn (int $rm = 1, float $pctInRm = 5.0): array => ['rm' => $rm, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => 10.0, 'pct_in_rm' => $pctInRm];
check($rc($comp(0.0, $no(P::REASON_BELOW), [$noPct()])) === 'unknown' && $rc($comp(0.0, $no(P::REASON_BELOW), [$noPct()]), 1.0) === 'unknown',
    'lead listed without a percentage (the SDS: 0 %, below 0.01 %, not named): unknown, not trace (was "trace"; at b2f3867 "0%"), at any threshold');
check($rc($comp(0.0, $no(P::REASON_TRADE_SECRET), [$noPct()])) === 'unknown' && $rc($comp(0.0, $no(P::REASON_BOUND), [$noPct()])) === 'unknown',
    'the same, trade secret or bound in a liquid: unknown');
check($rc($comp(0.0, $yes, [$noPct(), $man(2, 2.0)])) === 'unknown',
    'without a percentage, the SDS names it from a Manual entry of another raw material (no Trace): unknown (was "0%")');
check($rc($comp(0.5, $yes, [$known(), $noPct()])) === 'at least 0.5%' && $rc($comp(0.005, $no(P::REASON_BELOW), [$known(), $noPct()])) === 'at least 0.005%'
    && $rc($comp(12.345678, $yes, [$known(), $noPct()])) === 'at least 12.3457%',
    'another raw material gives 0.5 % (0.005 %): at least 0.5% (at least 0.005%; was "0.5%" and "trace")');
check($rc($comp(0.05, $yesTrace, [$known(), $noPct()])) === 'trace' && $rc($comp(0.0, $yesTrace, [$noPct(), $man(2, 2.0, true)])) === 'trace',
    'the SDS warning prints "Lead (trace)" all the same: trace (the SDS\'s mark, as for every named chemical)');
check($rc($comp(0.00004, $no(P::REASON_BELOW), [$known(), $noPct()])) === 'unknown',
    'what the others give rounds to nothing (below 0.0001 %): unknown, not "at least <0.0001%"');
check($rc($comp(0.05, $no(P::REASON_BELOW), [$known(), $noPct(7, 0.0)])) === 'trace' && $rc($comp(0.5, $yes, [$known(), $noPct(7, 0.0)])) === '0.5%'
    && $rc($comp(0.05, $no(P::REASON_BELOW), [$known(), $known(2, 0.0)])) === 'trace',
    'a raw material at 0 % of the product, or a percentage of 0 given: known, the rule as before');
check($rc(['conc' => null, 'conc_basis' => null, 'sources' => [$noPct()], 'sds' => $no(P::REASON_ERROR . 'Boom')]) === 'n/a',
    'without a percentage and the SDS not computed: n/a (as any chemical of an SDS that could not be computed)');
// Verifiers, 2026-12-17 (third round, D2): a raw material lists the CAS twice, one row blank. 'no_pct_row' says so
// whatever the order; 'pct_in_rm' (the last row's, the Lookup page's figure) can be the other row's percentage.
$twice = static fn (?float $pctInRm, bool $blankRow, float $rmPct = 5.0): array => ['rm' => 45, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => $rmPct,
    'pct_in_rm' => $pctInRm, 'no_pct_row' => $blankRow];
check($rc($comp(0.25, $yes, [$twice(null, true)])) === 'at least 0.25%' && $rc($comp(0.25, $yes, [$twice(5.0, true)])) === 'at least 0.25%',
    'lead twice on one raw material (5 % and blank): at least 0.25% whichever row is last (was "0.25%" when the 5 % row was last)');
check($rc($comp(0.25, $yesTrace, [$twice(5.0, true)])) === 'trace' && $rc($comp(0.0, $no(P::REASON_BELOW), [$twice(5.0, true, 0.0)])) === 'trace'
    && $rc($comp(0.25, $yes, [$twice(5.0, false)])) === '0.25%',
    'a blank row: trace when the SDS marks it so; a raw material at 0 % of the product, or no blank row: the rule as before');
// Verifiers, 2026-12-17 (third round, D1): named only before the liquid filter (bound in a liquid), the trace mark that
// warning gives it ('trace_unfiltered'), whichever raw material a Manual entry is on.
$bound = static fn (array $r, ?bool $mark, array $sources = []): array => ['conc' => round(array_sum($r), 6), 'conc_basis' => 'composition', 'conc_rows' => $r,
    'sds' => $no(P::REASON_BOUND), 'trace_unfiltered' => $mark, 'sources' => $sources !== [] ? $sources : [$auto(1)]];
check($rc($bound([0.05], false)) === '0.05%' && $rc($bound([0.05], true)) === 'trace' && $rc($bound([0.05], null)) === 'trace'
    && $rc($bound([5.0], false)) === '5%' && $rc($bound([0.06, 0.06], true)) === 'trace' && $rc($bound([0.06, 0.06], false), 0.05) === '0.12%',
    'bound in a liquid: as the warning before the liquid filter marks it (0.05 % without the mark: 0.05%; not named there either: the rule on its own entries)');
check($rc($bound([0.05], false, [$auto(1), $man(2, 4.0, true)])) === '0.05%' && $rc($bound([0.05], true, [$auto(1), $man(2, 4.0)])) === 'trace',
    'the SDS\'s mark wins over the entries the report sees (a Manual entry hidden behind its raw material\'s auto row counts on the SDS)');
check($rc($bound([0.05], true, [$auto(1), $twice(5.0, true)])) === 'trace' && $rc($bound([0.05], false, [$auto(1), $twice(5.0, true)])) === 'at least 0.05%',
    'bound, a raw material without a percentage: trace when the warning before the liquid filter marks it so, else at least X%');
check($rc(['trace_unfiltered' => false] + $comp(0.05, $yesTrace)) === 'trace',
    'named on the printed SDS: its printed mark (trace_unfiltered is only for a chemical the printed warning leaves out)');
// A Manual entry on a raw material that lists the CAS as a constituent is not a source (the edit page hides it behind
// the auto row) but the SDS reads it: 'hidden_manual' counts in the rule for a chemical no warning names.
$hid = static fn (bool $trace, bool $reads = true): array => ['hidden_manual' => [['rm' => 1, 'rm_trace' => $trace, 'sds_reads' => $reads]]];
check($rc($hid(false) + $comp(0.05, $no(P::REASON_NO_TYPE))) === '0.05%' && $rc($hid(true) + $comp(0.05, $no(P::REASON_NO_TYPE))) === 'trace'
    && $rc($hid(false, false) + $comp(0.05, $no(P::REASON_NO_TYPE))) === 'trace' && $rc($hid(false) + $comp(0.05, $yesTrace)) === 'trace',
    'not named anywhere: a hidden Manual entry the SDS reads without Trace drops the mark (0.05%); with Trace, or one the SDS ignores: trace; named: the SDS\'s mark');
$note = P::reportConcentrationNote(0.1);
check(str_contains($note, 'below the Auto-Trace Threshold in Admin Settings (0.1%)') && str_contains($note, '"up to X%"') && str_contains($note, 'has Trace ticked')
    && mb_check_encoding($note, 'ASCII') && !str_contains(P::reportConcentrationNote(null), '(0.1%)') && str_contains(P::reportConcentrationNote(0.05), '(0.05%)'),
    'the Conc. note names the threshold setting and its value (plain ASCII)', $note);
// Verifiers, 2026-12-17: "(below 0.1%, or a manual entry with Trace ticked)" read as if either were enough. Third round
// (D3): the rule as applied, the SDS's own mark (per printed name), else per composition row (all raw materials added up).
// Fourth round: carbon black / titanium dioxide bound in a liquid take the mark of the warning before the SDS leaves them
// out, which the note now says (it read as if the per-row rule applied to them).
check(str_contains($note, '"trace": the SDS marks it "(trace)" in its Prop 65 warning (carbon black / titanium dioxide bound in a liquid: as marked there '
        . 'before the SDS leaves them out); when the SDS does not name it at all, each of its composition rows '
        . '(all raw materials added up) is below the Auto-Trace Threshold in Admin Settings (0.1%) and each manual entry the SDS uses has Trace ticked.')
    && !str_contains($note, ', or a manual entry') && !str_contains($note, 'every source'),
    'the Conc. note states the rule as applied: the SDS\'s mark (bound in a liquid: before it leaves them out); else each composition row (all raw materials added up) and each manual entry the SDS uses', $note);
// Fourth round (verifiers, 2026-12-17, VCC1 / VCC2 / VCT1): Auto-Trace Threshold 0.005 %, carbon black at 0.008 % bound in a
// liquid. Both warnings skip a composition row below 0.01 %, so with a Manual entry with Trace ticked (on the carbon black
// raw material or another one) the warning before the liquid filter prints "Carbon black ... (trace)": trace, although
// 0.008 % is not below 0.005 % (the note's first clause). With no entry that warning does not name it (VCC0): the
// per-row rule, 0.008%. A named chemical the same way (lead 0.008 % plus a Trace entry, "Lead (trace)"): trace.
check($rc($bound([0.008], true), 0.005) === 'trace' && $rc($bound([0.008], true, [$auto(1), $man(2, 1.0, true)]), 0.005) === 'trace'
    && $rc($bound([0.008], null), 0.005) === '0.008%' && $rc($comp(0.008, $no(P::REASON_BELOW)), 0.005) === '0.008%'
    && $rc($comp(0.008, $yesTrace, [$auto(1), $man(2, 1.0, true)]), 0.005) === 'trace',
    'threshold 0.005 %: carbon black 0.008 % bound, the warning before the liquid filter marks it trace: trace; not named anywhere: 0.008%; lead named "(trace)": trace');
check(str_contains($note, '"unknown" or "at least X%": a raw material lists it without a percentage; X is the least its other rows and raw materials give.'),
    'the Conc. note: "unknown" / "at least X%"', $note);

/* ======================================================================
 *  b. Chemicals from a snapshot and an SDS result
 * ====================================================================*/

echo "b. Chemicals of one item\n";
$ref = new ReflectionClass(P::class);
$svc = $ref->newInstanceWithoutConstructor();
$wp  = $ref->getProperty('world');
$wp->setAccessible(true);
$list = [
    '7439-92-1' => ['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'toxicity_type' => 'cancer, developmental'],
    '1333-86-4' => ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black', 'toxicity_type' => 'cancer'],
    '50-00-0'   => ['cas_number' => '50-00-0', 'chemical_name' => 'Formaldehyde (gas)', 'toxicity_type' => 'cancer'],
    '71-43-2'   => ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'toxicity_type' => 'cancer'],
    '108-88-3'  => ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'toxicity_type' => 'developmental'],
    '100-41-4'  => ['cas_number' => '100-41-4', 'chemical_name' => 'Ethylbenzene', 'toxicity_type' => 'cancer'],
];
$rmRow = static fn (string $code, int $p65 = 0, ?string $data = null): array => ['internal_code' => $code, 'supplier_product_name' => $code, 'is_prop65' => $p65,
    'hazardous_no_cas' => 0, 'prop65_data' => $data];
$cons1 = static fn (string $cas, string $pct): array => [['cas_number' => $cas, 'pct_exact' => $pct, 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$manJson = static fn (string $cas, int $trace): string => json_encode([['cas_number' => $cas, 'chemical_name' => '', 'toxicity_types' => '', 'is_trace' => $trace, 'is_override' => 0]]);
$wp->setValue($svc, [
    'list' => $list, 'listCanon' => array_combine(array_keys($list), array_keys($list)), 'threshold' => 0.1, 'fg' => [10 => ['code' => 'PINK']],
    'rm' => [
        1 => $rmRow('RLEAD'), 2 => $rmRow('RCB'), 3 => $rmRow('RFORM'), 7 => $rmRow('REB'), 9 => $rmRow('RSOLV'),
        4 => $rmRow('RMANBZ', 1, $manJson('71-43-2', 0)), 8 => $rmRow('RMANBZ2', 1, $manJson('71-43-2', 0)),
        5 => $rmRow('RMANTOL', 1, $manJson('108-88-3', 1)), 6 => $rmRow('RMANTOL2', 1, $manJson('108-88-3', 1)),
    ],
    'cons' => [1 => $cons1('7439-92-1', '1'), 2 => $cons1('1333-86-4', '100'), 3 => $cons1('50-00-0', '0.05'), 7 => $cons1('100-41-4', '0.5'),
               9 => $cons1('67-63-0', '100')],
]);
// PINK: lead 1 % x 5 % = 0.05 %, carbon black 100 % x 5 % = 5 % (a liquid ink), formaldehyde 0.05 % x 10 % = 0.005 %,
// ethylbenzene 0.5 % x 20 % = 0.1 %; benzene: Manual entries on RMANBZ (4 %) and RMANBZ2 (6 %); toluene: Manual entries
// marked trace on RMANTOL (2 %) and RMANTOL2 (3 %).
$lines = [[1, 5.0], [2, 5.0], [3, 10.0], [7, 20.0], [4, 4.0], [8, 6.0], [5, 2.0], [6, 3.0], [9, 45.0]];
$occ   = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines);
$compRow = static fn (string $cas, float $pct, int $rm): array => ['cas_number' => $cas, 'concentration_pct' => $pct,
    'contributing_materials' => [['raw_material_id' => $rm, 'pct_in_formula' => $pct]]];
$calc = ['composition' => [
        $compRow('7439-92-1', 0.05, 1), $compRow('1333-86-4', 5.0, 2), $compRow('50-00-0', 0.005, 3), $compRow('100-41-4', 0.1, 7), $compRow('67-63-0', 45.0, 9)],
    'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines)]];
/**
 * The SDS result (Prop65Service::analyse() shape) of PINK with Auto-Trace Threshold $t: a composition row
 * from 0.01 % up is listed, trace below $t; Manual entries trace when marked; the name carries "(trace)" when
 * every entry of it is trace. Carbon black is named before the liquid filter only.
 */
$sdsBase = static function (float $t) use ($calc): array {
    $tr = static fn (string $n, bool $trace): string => $trace ? $n . ' (trace)' : $n;
    $listed = [
        ['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'concentration_pct' => 0.05, 'toxicity_type' => ['cancer', 'developmental']],
        ['cas_number' => '100-41-4', 'chemical_name' => 'Ethylbenzene', 'concentration_pct' => 0.1, 'toxicity_type' => ['cancer']],
        ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'concentration_pct' => 4.0, 'toxicity_type' => ['cancer'], 'is_trace' => false, 'source' => 'manual'],
        ['cas_number' => '71-43-2', 'chemical_name' => 'Benzene', 'concentration_pct' => 6.0, 'toxicity_type' => ['cancer'], 'is_trace' => false, 'source' => 'manual'],
        ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'concentration_pct' => 2.0, 'toxicity_type' => ['developmental'], 'is_trace' => true, 'source' => 'manual'],
        ['cas_number' => '108-88-3', 'chemical_name' => 'Toluene', 'concentration_pct' => 3.0, 'toxicity_type' => ['developmental'], 'is_trace' => true, 'source' => 'manual'],
    ];
    $after = ['listed_chemicals' => $listed, 'cancer_chemicals' => [$tr('Lead', 0.05 < $t), $tr('Ethylbenzene', 0.1 < $t), 'Benzene'],
        'repro_chemicals' => [$tr('Lead', 0.05 < $t), 'Toluene (trace)'], 'trade_secret_conflicts' => [], 'warning_text' => 'WARNING: ...'];
    $before = $after;
    $before['listed_chemicals'][] = ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black', 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer']];
    $before['cancer_chemicals'][] = $tr('Carbon black', 5.0 < $t);
    return ['calcResult' => $calc, 'prop65Result' => $after, 'prop65Unfiltered' => $before];
};
$bm = $ref->getMethod('buildChemistry');
$bm->setAccessible(true);
$concs = static function (float $t) use ($bm, $svc, $occ, $sdsBase): array {
    $out = [];
    foreach ($bm->invoke($svc, 'fg:10', $occ, $sdsBase($t), null)['chemicals'] as $key => $c) {
        $out[$key] = P::reportConcentration($c, $t) . ' | ' . $c['sds']['text'];
    }
    ksort($out);
    return $out;
};
$c01 = $concs(0.1);
check($c01 === [
    'cas:100-41-4'  => '0.1% | Yes',
    'cas:108-88-3'  => 'trace | Yes (trace)',
    'cas:1333-86-4' => '5% | ' . P::REASON_BOUND,
    'cas:50-00-0'   => 'trace | ' . P::REASON_BELOW,
    'cas:71-43-2'   => 'up to 10% | Yes',
    'cas:7439-92-1' => 'trace | Yes (trace)',
], 'threshold 0.1 %: lead 0.05 % trace, carbon black 5 % bound "5%", formaldehyde 0.005 % trace, benzene (two Manual entries) "up to 10%", toluene (Manual, trace) trace, ethylbenzene at 0.1 % "0.1%"', $c01);
$c005 = $concs(0.05);
check($c005['cas:7439-92-1'] === '0.05% | Yes' && $c005['cas:50-00-0'] === 'trace | ' . P::REASON_BELOW && $c005['cas:100-41-4'] === '0.1% | Yes',
    'Auto-Trace Threshold changed to 0.05 %: lead at 0.05 % is no longer trace (the SDS prints "Lead"), formaldehyde 0.005 % still is', $c005);
$c02 = $concs(0.2);
check($c02['cas:100-41-4'] === 'trace | Yes (trace)' && $c02['cas:1333-86-4'] === '5% | ' . P::REASON_BOUND && $c02['cas:71-43-2'] === 'up to 10% | Yes',
    'changed to 0.2 %: ethylbenzene at 0.1 % trace; carbon black 5 % and the Manual-only benzene unchanged', $c02);

// PINK2 (verifiers, 2026-12-17): benzene 0.02 % x 25 % = 0.005 %, with a Manual benzene entry (no Trace) on RFLAGOFF
// (not marked Prop 65) and one typed "071-43-2" on RZEROBZ: the SDS reads neither (getManualProp65() / analyse()).
// Carbon black typed "1333-86-4" and "1333-86-4 " at 0.06 % each in a liquid: before the liquid filter the SDS prints
// "Carbon black (trace)" (each row below 0.1 %). 1234-56-6 (not on the list): 2 % x 10 % = 0.2 % in the composition
// from ROVRSRC, listed only by ROVRNL's Override entry (10 %). A legacy name-only entry (RLEGACY, 2 %) and an Override
// entry without a name (ROVRNONAME, 1 %).
$svc2 = $ref->newInstanceWithoutConstructor();
$manOne = static fn (string $cas, string $name = '', string $types = '', int $over = 0): string => json_encode([['cas_number' => $cas, 'chemical_name' => $name,
    'toxicity_types' => $types, 'is_trace' => 0, 'is_override' => $over]]);
$wp->setValue($svc2, [
    'list' => $list, 'listCanon' => array_combine(array_keys($list), array_keys($list)), 'threshold' => 0.1, 'fg' => [20 => ['code' => 'PINK2']],
    'rm' => [
        11 => $rmRow('RLOWBZ'), 12 => $rmRow('RFLAGOFF', 0, $manOne('71-43-2')), 13 => $rmRow('RZEROBZ', 1, $manOne('071-43-2')),
        14 => $rmRow('RCBA'), 15 => $rmRow('RCBB'), 16 => $rmRow('ROVRSRC'), 17 => $rmRow('ROVRNL', 1, $manOne('1234-56-6', 'Proprietary Amine X', 'cancer', 1)),
        19 => ['prop65_chemical_name' => 'Lead and lead compounds', 'prop65_toxicity_types' => 'cancer, developmental'] + $rmRow('RLEGACY', 1),
        21 => $rmRow('ROVRNONAME', 1, $manOne('7440-43-9', '', 'cancer', 1)), 9 => $rmRow('RSOLV'),
    ],
    'cons' => [11 => $cons1('71-43-2', '0.02'), 14 => $cons1('1333-86-4', '100'), 15 => $cons1('1333-86-4 ', '100'), 16 => $cons1('1234-56-6', '2'),
               9 => $cons1('67-63-0', '100')],
]);
$lines2 = [[11, 25.0], [12, 5.0], [13, 5.0], [14, 0.06], [15, 0.06], [16, 10.0], [17, 10.0], [19, 2.0], [21, 1.0], [9, 41.88]];
$calc2  = ['composition' => [$compRow('71-43-2', 0.005, 11), $compRow('1333-86-4', 0.06, 14), $compRow('1333-86-4 ', 0.06, 15), $compRow('1234-56-6', 0.2, 16),
        $compRow('67-63-0', 41.88, 9)],
    'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines2)]];
$sdsBase2 = static function (float $t) use ($calc2): array {
    $listed = [
        ['cas_number' => '1234-56-6', 'chemical_name' => 'Proprietary Amine X', 'concentration_pct' => 10.0, 'toxicity_type' => ['cancer'], 'is_trace' => false,
         'is_override' => true, 'source' => 'manual'],
        ['cas_number' => '', 'chemical_name' => 'Lead and lead compounds', 'concentration_pct' => 2.0, 'toxicity_type' => ['cancer', 'developmental'], 'is_trace' => false,
         'is_override' => true, 'source' => 'manual'],
    ];
    $after = ['listed_chemicals' => $listed, 'cancer_chemicals' => ['Proprietary Amine X', 'Lead and lead compounds'], 'repro_chemicals' => ['Lead and lead compounds'],
        'trade_secret_conflicts' => [], 'warning_text' => 'WARNING: ...'];
    $before = $after;
    $before['listed_chemicals'][] = ['cas_number' => '1333-86-4', 'chemical_name' => 'Carbon black', 'concentration_pct' => 0.06, 'toxicity_type' => ['cancer']];
    $before['listed_chemicals'][] = ['cas_number' => '1333-86-4 ', 'chemical_name' => 'Carbon black', 'concentration_pct' => 0.06, 'toxicity_type' => ['cancer']];
    $before['cancer_chemicals'][] = 0.06 < $t ? 'Carbon black (trace)' : 'Carbon black';
    return ['calcResult' => $calc2, 'prop65Result' => $after, 'prop65Unfiltered' => $before];
};
$occ2 = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines2);
$pink2 = static fn (float $t): array => $bm->invoke($svc2, 'fg:20', $occ2, $sdsBase2($t), null)['chemicals'];
$concs2 = static function (float $t) use ($pink2): array {
    $out = [];
    foreach ($pink2($t) as $key => $c) {
        $out[$key] = P::reportConcentration($c, $t) . ' | ' . $c['sds']['text'];
    }
    ksort($out);
    return $out;
};
$p01 = $concs2(0.1);
check(($p01['cas:71-43-2'] ?? null) === 'trace | ' . P::REASON_BELOW,
    'benzene at 0.005 % plus Manual entries the SDS ignores (RFLAGOFF not marked Prop 65, RZEROBZ "071-43-2"), no Trace: trace (was "0.005%")', $p01);
check(($p01['cas:1333-86-4'] ?? null) === 'trace | ' . P::REASON_BOUND,
    'carbon black typed two ways, 0.06 % + 0.06 % bound in a liquid: trace, as the SDS marks it before the liquid filter (was "0.12%")', $p01);
check(($p01['cas:1234-56-6'] ?? null) === '0.2% | Yes',
    'a CAS not on the list with an Override entry, in the composition at 0.2 %: 0.2% (was "up to 10%")', $p01);
check(($p01['name:lead and lead compounds'] ?? null) === 'up to 2% | Yes' && ($p01['cas:7440-43-9'] ?? null) === 'up to 1% | ' . P::REASON_NO_NAME,
    'a legacy name-only entry: up to 2%; an Override entry without a name (the SDS ignores it, nothing else lists it): up to 1%', $p01);
$reads = [];
foreach ($pink2(0.1) as $c) {
    foreach ($c['sources'] as $s) {
        if ($s['kind'] === 'manual') {
            $reads[$s['code']] = $s['sds_reads'];
        }
    }
}
ksort($reads);
check($reads === ['RFLAGOFF' => false, 'RLEGACY' => true, 'ROVRNL' => true, 'ROVRNONAME' => false, 'RZEROBZ' => false],
    'sds_reads: the SDS reads an Override entry with a name and a name-only entry; not a raw material not marked Prop 65, a CAS not as on the list, an Override entry without a name', $reads);
$cbRows = $pink2(0.1)['cas:1333-86-4']['conc_rows'] ?? null;
check($cbRows === [0.06, 0.06] && ($pink2(0.1)['cas:1333-86-4']['conc'] ?? null) === 0.12 && ($pink2(0.1)['cas:1234-56-6']['conc_rows'] ?? null) === [0.2]
    && ($pink2(0.1)['cas:1234-56-6']['conc_basis'] ?? null) === 'raw material' && ($pink2(0.1)['cas:1234-56-6']['conc'] ?? null) === 10.0,
    'conc_rows: each composition row (the Lookup page\'s conc and basis unchanged)', $cbRows);
$p005 = $concs2(0.05);
check(($p005['cas:1333-86-4'] ?? null) === '0.12% | ' . P::REASON_BOUND && ($p005['cas:71-43-2'] ?? null) === 'trace | ' . P::REASON_BELOW,
    'Auto-Trace Threshold 0.05 %: carbon black rows 0.06 % are not below it, so the sum 0.12%; benzene 0.005 % still trace', $p005);

// PINK3 (verifiers, 2026-12-17, second round). Lead: RPB 5 % x 10 % = 0.5 %, and RPBNOPCT lists lead with no
// percentage (the SDS counts 0 %). Cadmium: only RCDNOPCT lists it, with no percentage (0 % in the composition: the
// SDS does not name it). DEHP: 3 % trade secret on RTSDEHP x 2 % = 0.06 %, and a Manual DEHP entry without Trace on
// RMANDEHP (marked Prop 65): Prop65Service::analyse() records both as a trade-secret conflict and reads neither.
$svc3  = $ref->newInstanceWithoutConstructor();
$list3 = $list + [
    '7440-43-9' => ['cas_number' => '7440-43-9', 'chemical_name' => 'Cadmium', 'toxicity_type' => 'cancer, developmental'],
    '117-81-7'  => ['cas_number' => '117-81-7', 'chemical_name' => 'Di(2-ethylhexyl)phthalate (DEHP)', 'toxicity_type' => 'cancer, developmental'],
];
$blank = static fn (string $cas): array => [['cas_number' => $cas, 'pct_exact' => null, 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$wp->setValue($svc3, [
    'list' => $list3, 'listCanon' => array_combine(array_keys($list3), array_keys($list3)), 'threshold' => 0.1, 'fg' => [30 => ['code' => 'PINK3']],
    'rm' => [31 => $rmRow('RPB'), 32 => $rmRow('RPBNOPCT'), 33 => $rmRow('RCDNOPCT'), 34 => $rmRow('RTSDEHP'), 35 => $rmRow('RMANDEHP', 1, $manJson('117-81-7', 0)),
             9 => $rmRow('RSOLV')],
    'cons' => [31 => $cons1('7439-92-1', '5'), 32 => $blank('7439-92-1'), 33 => $blank('7440-43-9'),
               34 => [['cas_number' => '117-81-7', 'pct_exact' => '3', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 1]], 9 => $cons1('67-63-0', '100')],
]);
$lines3 = [[31, 10.0], [32, 10.0], [33, 5.0], [34, 2.0], [35, 5.0], [9, 68.0]];
$occ3   = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines3);
$calc3  = ['composition' => [
        ['cas_number' => '7439-92-1', 'concentration_pct' => 0.5, 'contributing_materials' => [['raw_material_id' => 31, 'pct_in_formula' => 0.5], ['raw_material_id' => 32, 'pct_in_formula' => 0.0]]],
        $compRow('7440-43-9', 0.0, 33), $compRow('117-81-7', 0.06, 34) + ['is_trade_secret' => true], $compRow('67-63-0', 68.0, 9)],
    'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines3)]];
$sdsBase3 = static function (float $t) use ($calc3): array {
    $lead  = 0.5 < $t ? 'Lead (trace)' : 'Lead';
    $after = ['listed_chemicals' => [['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer', 'developmental']]],
        'cancer_chemicals' => [$lead], 'repro_chemicals' => [$lead],
        'trade_secret_conflicts' => [['cas_number' => '117-81-7', 'chemical_name' => 'Di(2-ethylhexyl)phthalate (DEHP)', 'raw_materials' => ['RTSDEHP']]],
        'warning_text' => 'WARNING: ...'];
    return ['calcResult' => $calc3, 'prop65Result' => $after, 'prop65Unfiltered' => $after];
};
$pink3  = static fn (float $t): array => $bm->invoke($svc3, 'fg:30', $occ3, $sdsBase3($t), null)['chemicals'];
$concs3 = static function (float $t) use ($pink3): array {
    $out = [];
    foreach ($pink3($t) as $key => $c) {
        $out[$key] = P::reportConcentration($c, $t) . ' | ' . $c['sds']['text'];
    }
    ksort($out);
    return $out;
};
$q01 = $concs3(0.1);
check($q01 === [
    'cas:117-81-7'  => 'trace | ' . P::REASON_TRADE_SECRET,
    'cas:7439-92-1' => 'at least 0.5% | Yes',
    'cas:7440-43-9' => 'unknown | ' . P::REASON_BELOW,
], 'threshold 0.1 %: lead "at least 0.5%" (a raw material without a percentage), cadmium only without one "unknown", DEHP 0.06 % trade secret with a Manual entry the SDS skips "trace" (was "0.06%")', $q01);
check(preg_match('/foreach \(\$manualEntries as \$manual\) \{.{0,600}?if \(\$cas !== \'\' && isset\(\$tradeSecretCas\[\$cas\]\)\) \{.{0,300}?continue;/s',
        $src('src/Services/Prop65Service.php')) === 1 && str_contains($src('src/Services/Prop65TraceService.php'), '!isset($tsCas[trim((string) $m[\'cas_number\'])])'),
    'Prop65Service::analyse() skips a manual entry whose CAS is a trade-secret CAS of the composition, before anything else; sds_reads follows it');
$dehpReads = array_values(array_map(static fn (array $s): bool => $s['sds_reads'], array_filter($pink3(0.1)['cas:117-81-7']['sources'], static fn (array $s): bool => $s['kind'] === 'manual')));
check($dehpReads === [false], 'sds_reads: false for the Manual DEHP entry (a trade-secret CAS of the composition), although its raw material is marked Prop 65 and DEHP is on the list', $dehpReads);
$q1 = $concs3(1.0);
$q005 = $concs3(0.05);
check(($q1['cas:7439-92-1'] ?? null) === 'trace | Yes (trace)' && ($q1['cas:7440-43-9'] ?? null) === 'unknown | ' . P::REASON_BELOW
    && ($q005['cas:117-81-7'] ?? null) === '0.06% | ' . P::REASON_TRADE_SECRET && ($q005['cas:7439-92-1'] ?? null) === 'at least 0.5% | Yes',
    'threshold 1 %: the SDS prints "Lead (trace)", so trace; cadmium still unknown; threshold 0.05 %: DEHP 0.06 % is not below it, so 0.06%', [$q1, $q005]);

// Third round (verifiers, 2026-12-17), one product each, the SDS results as Prop65Service::analyse() and the liquid
// filter give them. D1: carbon black at 0.05 % bound in a liquid with a Manual carbon black entry without Trace.
// R3CBSAME: the entry is on the carbon black raw material itself (the edit page and the sources hide it behind the
// auto row; the SDS reads it). QCBMAN: on another raw material (RMANCB4). The SDS's warning before the liquid filter
// prints "Carbon black" without "(trace)" for both, so both are "0.05%". R3CBSAMETR: the same entry with Trace ticked
// ("Carbon black (trace)"): trace. The same pattern for a chemical no warning names (a list row without a cancer or
// reproductive type, selenium at 0.05 %): R3SESAME (entry on the selenium raw material) and QSEMAN (on another one)
// "0.05%", R3SESAMETR (Trace ticked) and R3SEFLAGOFF (raw material not marked Prop 65: the SDS ignores the entry)
// "trace". D2: R3PBTW1 lists lead at 5 % then blank, R3PBTW2 blank then 5 %; each at 5 % of its product (lead 0.25 %
// in the composition, the SDS prints "Lead"): "at least 0.25%" for both.
$svc4 = $ref->newInstanceWithoutConstructor();
$list4 = $list + ['7782-49-2' => ['cas_number' => '7782-49-2', 'chemical_name' => 'Selenium (no type on list)', 'toxicity_type' => '']];
$manOf = static fn (string $cas, int $trace): string => json_encode([['cas_number' => $cas, 'chemical_name' => '', 'toxicity_types' => '', 'is_trace' => $trace, 'is_override' => 0]]);
$twoPb = static fn (array $first, array $second): array => [
    ['cas_number' => '7439-92-1', 'pct_exact' => $first[0], 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0],
    ['cas_number' => '7439-92-1', 'pct_exact' => $second[0], 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0],
    ['cas_number' => '1309-37-1', 'pct_exact' => '95', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0]];
$fg4 = ['R3CBSAME' => 41, 'QCBMAN' => 42, 'R3CBSAMETR' => 43, 'R3PBTW1' => 44, 'R3PBTW2' => 45, 'R3SESAME' => 46, 'QSEMAN' => 47, 'R3SESAMETR' => 48,
        'R3SEFLAGOFF' => 49];
$wp->setValue($svc4, [
    'list' => $list4, 'listCanon' => array_combine(array_keys($list4), array_keys($list4)), 'threshold' => 0.1,
    'fg' => array_map(static fn (string $code): array => ['code' => $code], array_flip($fg4)),
    'rm' => [41 => $rmRow('R3CBSAME', 1, $manOf('1333-86-4', 0)), 42 => $rmRow('RCB4'), 43 => $rmRow('RMANCB4', 1, $manOf('1333-86-4', 0)),
             44 => $rmRow('R3CBSAMETR', 1, $manOf('1333-86-4', 1)), 45 => $rmRow('R3PBTW1'), 46 => $rmRow('R3PBTW2'),
             51 => $rmRow('R3SESAME', 1, $manOf('7782-49-2', 0)), 52 => $rmRow('RSE4'), 53 => $rmRow('RMANSE4', 1, $manOf('7782-49-2', 0)),
             54 => $rmRow('R3SESAMETR', 1, $manOf('7782-49-2', 1)), 55 => $rmRow('R3SEFLAGOFF', 0, $manOf('7782-49-2', 0)), 9 => $rmRow('RSOLV')],
    'cons' => [41 => $cons1('1333-86-4', '100'), 42 => $cons1('1333-86-4', '100'), 43 => $cons1('67-63-0', '100'), 44 => $cons1('1333-86-4', '100'),
               45 => $twoPb(['5'], [null]), 46 => $twoPb([null], ['5']), 51 => $cons1('7782-49-2', '100'), 52 => $cons1('7782-49-2', '100'),
               53 => $cons1('67-63-0', '100'), 54 => $cons1('7782-49-2', '100'), 55 => $cons1('7782-49-2', '100'), 9 => $cons1('67-63-0', '100')],
]);
/** One product of PINK4: its chemicals and Conc. texts ("conc | SDS column") at threshold $t. */
$item4 = static function (string $fg, float $t) use ($bm, $svc4, $compRow, $fg4): array {
    // a listed entry: composition row, or a Manual entry (the SDS's figure: its raw material's share of the product)
    $ent = static fn (string $cas, string $name, array $types, float $pct, ?bool $manTrace = null): array => ['cas_number' => $cas, 'chemical_name' => $name,
        'concentration_pct' => $pct, 'toxicity_type' => $types] + ($manTrace !== null ? ['is_trace' => $manTrace, 'is_override' => false, 'source' => 'manual'] : []);
    $cb = static fn (float $pct, ?bool $manTrace = null): array => $ent('1333-86-4', 'Carbon black', ['cancer'], $pct, $manTrace);
    $se = static fn (float $pct, ?bool $manTrace = null): array => $ent('7782-49-2', 'Selenium (no type on list)', [], $pct, $manTrace);
    $pb = $ent('7439-92-1', 'Lead', ['cancer', 'developmental'], 0.25);
    [$lines, $comp, $listed] = match ($fg) {
        'R3CBSAME'    => [[[41, 0.05], [9, 99.95]], [$compRow('1333-86-4', 0.05, 41)], [$cb(0.05), $cb(0.05, false)]],
        'QCBMAN'      => [[[42, 0.05], [43, 5.0], [9, 94.95]], [$compRow('1333-86-4', 0.05, 42)], [$cb(0.05), $cb(5.0, false)]],
        'R3CBSAMETR'  => [[[44, 0.05], [9, 99.95]], [$compRow('1333-86-4', 0.05, 44)], [$cb(0.05), $cb(0.05, true)]],
        'R3PBTW1'     => [[[45, 5.0], [9, 95.0]], [$compRow('7439-92-1', 0.25, 45), $compRow('1309-37-1', 4.75, 45)], [$pb]],
        'R3PBTW2'     => [[[46, 5.0], [9, 95.0]], [$compRow('7439-92-1', 0.25, 46), $compRow('1309-37-1', 4.75, 46)], [$pb]],
        'R3SESAME'    => [[[51, 0.05], [9, 99.95]], [$compRow('7782-49-2', 0.05, 51)], [$se(0.05), $se(0.05, false)]],
        'QSEMAN'      => [[[52, 0.05], [53, 3.0], [9, 96.95]], [$compRow('7782-49-2', 0.05, 52)], [$se(0.05), $se(3.0, false)]],
        'R3SESAMETR'  => [[[54, 0.05], [9, 99.95]], [$compRow('7782-49-2', 0.05, 54)], [$se(0.05), $se(0.05, true)]],
        'R3SEFLAGOFF' => [[[55, 0.05], [9, 99.95]], [$compRow('7782-49-2', 0.05, 55)], [$se(0.05)]],   // getManualProp65(): not marked Prop 65
    };
    // analyse(): a name is "(trace)" when every entry under it is (a composition row below $t, a Manual entry marked
    // trace); printed in the cancer / reproductive list only with such a type
    $allTrace = true;
    foreach ($listed as $e) {
        $allTrace = $allTrace && (($e['source'] ?? '') === 'manual' ? $e['is_trace'] : $e['concentration_pct'] < $t);
    }
    $name   = $listed[0]['chemical_name'] . ($allTrace ? ' (trace)' : '');
    $types  = $listed[0]['toxicity_type'];
    $before = ['listed_chemicals' => $listed, 'cancer_chemicals' => in_array('cancer', $types, true) ? [$name] : [],
        'repro_chemicals' => in_array('developmental', $types, true) ? [$name] : [], 'trade_secret_conflicts' => [], 'warning_text' => 'WARNING: ...'];
    // the liquid filter drops carbon black (entries by CAS, printed names by name)
    $after = str_starts_with($name, 'Carbon black')
        ? ['listed_chemicals' => [], 'cancer_chemicals' => [], 'repro_chemicals' => [], 'trade_secret_conflicts' => [], 'warning_text' => '']
        : $before;
    $occ  = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines);
    $calc = ['composition' => array_merge($comp, [$compRow('67-63-0', 94.95, 9)]),
        'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines)]];
    $chems = $bm->invoke($svc4, 'fg:' . $fg4[$fg], $occ, ['calcResult' => $calc, 'prop65Result' => $after, 'prop65Unfiltered' => $before], null)['chemicals'];
    $out = [];
    foreach ($chems as $key => $c) {
        $out[$key] = P::reportConcentration($c, $t) . ' | ' . $c['sds']['text'];
    }
    return [$chems, $out];
};
[$cbSame, $cbSameTxt] = $item4('R3CBSAME', 0.1);
[$cbMan4, $cbManTxt]  = $item4('QCBMAN', 0.1);
[, $cbSameTrTxt]      = $item4('R3CBSAMETR', 0.1);
$kinds = static fn (array $chem): array => array_column($chem['sources'], 'kind');
check($kinds($cbSame['cas:1333-86-4']) === ['auto'] && $kinds($cbMan4['cas:1333-86-4']) === ['auto', 'manual'],
    'R3CBSAME: the Manual entry on the carbon black raw material is not a source (hidden behind its auto row); QCBMAN: on another raw material it is');
check(($cbSameTxt['cas:1333-86-4'] ?? null) === '0.05% | ' . P::REASON_BOUND && ($cbManTxt['cas:1333-86-4'] ?? null) === '0.05% | ' . P::REASON_BOUND,
    'D1: carbon black 0.05 % bound in a liquid plus a Manual entry without Trace: 0.05% whether the entry is on the same raw material (was "trace") or another one',
    [$cbSameTxt, $cbManTxt]);
check(($cbSame['cas:1333-86-4']['trace_unfiltered'] ?? 'unset') === false && ($cbSameTrTxt['cas:1333-86-4'] ?? null) === 'trace | ' . P::REASON_BOUND,
    'D1: the mark of the warning before the liquid filter ("Carbon black", trace_unfiltered false); with Trace ticked on that entry ("Carbon black (trace)"): trace',
    $cbSameTrTxt);
check(($cbSame['cas:1333-86-4']['hidden_manual'] ?? null) === [['rm' => 41, 'rm_trace' => false, 'sds_reads' => true]]
    && !isset($cbMan4['cas:1333-86-4']['hidden_manual']) && array_key_exists('trace_unfiltered', $pbChem = $item4('R3PBTW1', 0.1)[0]['cas:7439-92-1']) && $pbChem['trace_unfiltered'] === null,
    'D1: hidden_manual keeps the hidden entry (raw material, Trace, read by the SDS); trace_unfiltered null for a chemical the printed SDS names');
check(($item4('R3CBSAME', 0.01)[1]['cas:1333-86-4'] ?? null) === '0.05% | ' . P::REASON_BOUND && ($item4('R3CBSAMETR', 0.01)[1]['cas:1333-86-4'] ?? null) === '0.05% | ' . P::REASON_BOUND,
    'D1: Auto-Trace Threshold 0.01 %: 0.05 % is not below it, so 0.05% even with Trace ticked on the entry (the composition row drops the mark)');
$se4 = [];
foreach (['R3SESAME', 'QSEMAN', 'R3SESAMETR', 'R3SEFLAGOFF'] as $code) {
    $se4[$code] = $item4($code, 0.1)[1]['cas:7782-49-2'] ?? null;
}
check($se4 === ['R3SESAME' => '0.05% | ' . P::REASON_NO_TYPE, 'QSEMAN' => '0.05% | ' . P::REASON_NO_TYPE, 'R3SESAMETR' => 'trace | ' . P::REASON_NO_TYPE,
    'R3SEFLAGOFF' => 'trace | ' . P::REASON_NO_TYPE],
    'D1, a chemical no warning names (selenium 0.05 %, no type on the list): a Manual entry without Trace gives 0.05% on the same raw material or another; Trace ticked, or a raw material not marked Prop 65: trace', $se4);
[$pb1, $pb1Txt] = $item4('R3PBTW1', 0.1);
[$pb2, $pb2Txt] = $item4('R3PBTW2', 0.1);
check(($pb1Txt['cas:7439-92-1'] ?? null) === 'at least 0.25% | Yes' && ($pb2Txt['cas:7439-92-1'] ?? null) === 'at least 0.25% | Yes',
    'D2: lead listed twice on one raw material, 5 % and blank, in either order: at least 0.25% for both (R3PBTW2 was "0.25%")', [$pb1Txt, $pb2Txt]);
$pbSrc = static fn (array $chems): array => array_intersect_key($chems['cas:7439-92-1']['sources'][0], ['pct_in_rm' => 1, 'no_pct_row' => 1]);
check($pbSrc($pb1) === ['pct_in_rm' => null, 'no_pct_row' => true] && $pbSrc($pb2) === ['pct_in_rm' => 5.0, 'no_pct_row' => true]
    && ($cbSame['cas:1333-86-4']['sources'][0]['no_pct_row'] ?? null) === false,
    'D2: no_pct_row on both (false with no blank row); pct_in_rm stays the last row\'s (the Prop 65 Lookup page is unchanged)', [$pbSrc($pb1), $pbSrc($pb2)]);
foreach ([0.05, 0.2, 0.005, 1.0] as $t4) {
    $a = $item4('R3PBTW1', $t4)[1]['cas:7439-92-1'] ?? null;
    $b = $item4('R3PBTW2', $t4)[1]['cas:7439-92-1'] ?? null;
    check($a === $b && $a === ($t4 > 0.25 ? 'trace | Yes (trace)' : 'at least 0.25% | Yes'), "D2: threshold {$t4} %: the same text in either order", [$a, $b]);
}

// Fourth round (verifiers, 2026-12-17): a CAS not on the list that only an Override entry brings in (ROVRNL), in the
// composition through another raw material that lists it without a percentage. VLO1: VLAMBL lists it blank only (the
// SDS: 0 %): unknown (was "0%"). VLO3: VLAMBL2 lists it blank and at 2 % (0.2 % of the product): at least 0.2% (was
// "0.2%"). VLO2: VLAM2 lists it at 2 % only: 0.2%. VLO5: the blank row is on a raw material at 0 % of the product: 0.2%.
$svc5 = $ref->newInstanceWithoutConstructor();
$ovr  = json_encode([['cas_number' => '1234-56-6', 'chemical_name' => 'Proprietary Amine X', 'toxicity_types' => 'cancer', 'is_trace' => 0, 'is_override' => 1]]);
$amRow = static fn (?string $pct): array => ['cas_number' => '1234-56-6', 'pct_exact' => $pct, 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0];
$ipa   = ['cas_number' => '67-63-0', 'pct_exact' => '100', 'pct_min' => null, 'pct_max' => null, 'is_trade_secret' => 0];
$fg5 = ['VLO1' => 71, 'VLO2' => 72, 'VLO3' => 73, 'VLO5' => 75];
$wp->setValue($svc5, [
    'list' => $list, 'listCanon' => array_combine(array_keys($list), array_keys($list)), 'threshold' => 0.1,
    'fg' => array_map(static fn (string $code): array => ['code' => $code], array_flip($fg5)),
    'rm' => [61 => $rmRow('ROVRNL', 1, $ovr), 62 => $rmRow('VLAMBL'), 63 => $rmRow('VLAMBL2'), 64 => $rmRow('VLAM2'), 9 => $rmRow('RSOLV')],
    'cons' => [61 => $cons1('67-63-0', '100'), 62 => [$amRow(null), $ipa], 63 => [$amRow(null), $amRow('2'), $ipa], 64 => [$amRow('2'), $ipa],
               9 => $cons1('67-63-0', '100')],
]);
$item5 = static function (string $fg) use ($bm, $svc5, $compRow, $fg5): array {
    [$lines, $comp] = match ($fg) {
        'VLO1' => [[[61, 5.0], [62, 10.0], [9, 85.0]], [$compRow('1234-56-6', 0.0, 62)]],
        'VLO2' => [[[61, 5.0], [64, 10.0], [9, 85.0]], [$compRow('1234-56-6', 0.2, 64)]],
        'VLO3' => [[[61, 5.0], [63, 10.0], [9, 85.0]], [$compRow('1234-56-6', 0.2, 63)]],
        'VLO5' => [[[61, 5.0], [64, 10.0], [62, 0.0], [9, 85.0]], [$compRow('1234-56-6', 0.2, 64)]],
    };
    // analyse(): the Override entry is listed under its own name at its raw material's share (5 %), not trace
    $listed = [['cas_number' => '1234-56-6', 'chemical_name' => 'Proprietary Amine X', 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer'],
        'is_trace' => false, 'is_override' => true, 'source' => 'manual']];
    $res  = ['listed_chemicals' => $listed, 'cancer_chemicals' => ['Proprietary Amine X'], 'repro_chemicals' => [], 'trade_secret_conflicts' => [],
        'warning_text' => 'WARNING: ...'];
    $occ  = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines);
    $calc = ['composition' => array_merge($comp, [$compRow('67-63-0', 94.8, 9)]),
        'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines)]];
    $chems = $bm->invoke($svc5, 'fg:' . $fg5[$fg], $occ, ['calcResult' => $calc, 'prop65Result' => $res, 'prop65Unfiltered' => $res], null)['chemicals'];
    $c = $chems['cas:1234-56-6'] ?? [];
    return [$c, $c === [] ? null : P::reportConcentration($c, 0.1) . ' | ' . $c['sds']['text']];
};
$vlo = [];
foreach (array_keys($fg5) as $code) {
    $vlo[$code] = $item5($code)[1];
}
check($vlo === ['VLO1' => 'unknown | Yes', 'VLO2' => '0.2% | Yes', 'VLO3' => 'at least 0.2% | Yes', 'VLO5' => '0.2% | Yes'],
    'an Override-only CAS with a raw material that lists it without a percentage: unknown (VLO1, was "0%"), at least 0.2% (VLO3, blank and 2 %, was "0.2%"); '
    . 'with no blank row, or the blank row on a raw material at 0 % of the product: 0.2%', $vlo);
$c1 = $item5('VLO1')[0];
check(($c1['conc_basis'] ?? null) === 'raw material' && ($c1['no_pct_comp'] ?? null) === true && ($item5('VLO2')[0]['no_pct_comp'] ?? null) === false
    && array_column($c1['sources'] ?? [], 'kind') === ['manual'],
    'VLO1: the Override entry is the only source (the raw material with the blank row is none); no_pct_comp true, false without a blank row');
check(($item4('R3PBTW1', 0.1)[0]['cas:7439-92-1']['no_pct_comp'] ?? null) === false,
    'a chemical the auto sources bring in keeps no_pct_comp false (their no_pct_row decides)');

// Combined review (2026-12-17): "at least X%" takes X from the composition rows' lower bound (concentration_min,
// Formula::constituentBounds(): a range's % Min, 0 for % Max only), not concentration_pct (a range's top).
// RVR1: lead 1-5 % at 10 % + lead blank at 5 %: at least 0.1% (was "at least 0.5%"). RVR2: lead "% Max 5" at 10 % +
// blank: unknown (was "at least 0.5%"). RVR3: one raw material, lead "% Max 5" and a blank row: unknown. RVR4: lead
// 1-5 % alone, no blank row: 0.5% (the composition value, unchanged). VLO6: the Override-only CAS at 1-2 % plus a
// blank row on one raw material at 10 %: at least 0.1%.
$svc6 = $ref->newInstanceWithoutConstructor();
$pbRow = static fn (?string $exact, ?string $min, ?string $max): array => ['cas_number' => '7439-92-1', 'pct_exact' => $exact, 'pct_min' => $min,
    'pct_max' => $max, 'is_trade_secret' => 0];
$fg6 = ['RVR1' => 91, 'RVR2' => 92, 'RVR3' => 93, 'RVR4' => 94, 'RVR5' => 95, 'VLO6' => 96, 'PDB1' => 97, 'PDB3' => 98, 'V3H1' => 99];
$wp->setValue($svc6, [
    'list' => $list, 'listCanon' => array_combine(array_keys($list), array_keys($list)), 'threshold' => 0.1,
    'fg' => array_map(static fn (string $code): array => ['code' => $code], array_flip($fg6)),
    'rm' => [81 => $rmRow('RVPBRANGE'), 82 => $rmRow('RVPBBLANK'), 83 => $rmRow('RVPBMAXONLY'), 84 => $rmRow('RVPBTWICE'),
             61 => $rmRow('ROVRNL', 1, $ovr), 85 => $rmRow('VLAMRANGE'), 86 => $rmRow('VFINV'), 87 => $rmRow('VPMAX'), 88 => $rmRow('VFINV3'),
             89 => ['hazardous_no_cas' => 1] + $rmRow('V3HAZPB5'), 9 => $rmRow('RSOLV')],
    'cons' => [81 => [$pbRow(null, '1', '5'), $ipa], 82 => [$pbRow(null, null, null), $ipa], 83 => [$pbRow(null, null, '5'), $ipa],
               84 => [$pbRow(null, null, '5'), $pbRow(null, null, null), $ipa], 61 => $cons1('67-63-0', '100'),
               85 => [['cas_number' => '1234-56-6', 'pct_exact' => null, 'pct_min' => '1', 'pct_max' => '2', 'is_trade_secret' => 0], $amRow(null), $ipa],
               86 => [$pbRow(null, '5', '1'), $ipa], 87 => [$pbRow(null, null, '4'), $ipa],
               88 => [$pbRow(null, '5', '1'), $pbRow(null, null, '4'), $pbRow(null, null, null), $ipa], 89 => [$pbRow('5', null, null)],
               9 => $cons1('67-63-0', '100')],
]);
$item6 = static function (string $fg) use ($bm, $svc6, $fg6): ?string {
    // one composition bucket per CAS (Formula::calculate()): concentration_pct the top, concentration_min the floor
    $bucket = static fn (string $cas, float $pct, float $min, array $rms): array => ['cas_number' => $cas, 'concentration_pct' => $pct,
        'concentration_min' => $min, 'contributing_materials' => array_map(static fn (int $rm): array => ['raw_material_id' => $rm, 'pct_in_formula' => 0.0], $rms)];
    [$lines, $comp, $key, $name] = match ($fg) {
        'RVR1' => [[[81, 10.0], [82, 5.0], [9, 85.0]], [$bucket('7439-92-1', 0.5, 0.1, [81, 82])], 'cas:7439-92-1', 'Lead'],
        'RVR2' => [[[83, 10.0], [82, 5.0], [9, 85.0]], [$bucket('7439-92-1', 0.5, 0.0, [83, 82])], 'cas:7439-92-1', 'Lead'],
        'RVR3' => [[[84, 10.0], [9, 90.0]], [$bucket('7439-92-1', 0.5, 0.0, [84])], 'cas:7439-92-1', 'Lead'],
        'RVR4' => [[[81, 10.0], [9, 90.0]], [$bucket('7439-92-1', 0.5, 0.1, [81])], 'cas:7439-92-1', 'Lead'],
        // % Min typed above % Max (5 and 1): the composition row's floor 0.5 is above its value 0.1
        'RVR5' => [[[81, 10.0], [82, 5.0], [9, 85.0]], [$bucket('7439-92-1', 0.1, 0.5, [81, 82])], 'cas:7439-92-1', 'Lead'],
        'VLO6' => [[[61, 5.0], [85, 10.0], [9, 85.0]], [$bucket('1234-56-6', 0.2, 0.1, [85])], 'cas:1234-56-6', 'Proprietary Amine X'],
        // % Min 5 / % Max 1 sharing the lead row with a "% Max 4" row (another raw material, or the same one) and a blank row:
        // Formula's floor is 0.5 (5 % x 10 %) + 0, its value 0.1 + 0.4; row by row the floor is 0.1 (the lower bound 1 %)
        'PDB1' => [[[86, 10.0], [87, 10.0], [82, 5.0], [9, 75.0]], [$bucket('7439-92-1', 0.5, 0.5, [86, 87, 82])], 'cas:7439-92-1', 'Lead'],
        'PDB3' => [[[88, 10.0], [9, 90.0]], [$bucket('7439-92-1', 0.5, 0.5, [88])], 'cas:7439-92-1', 'Lead'],
        // PDB1 plus a raw material marked hazardous without a CAS that lists lead at 5 %: the composition leaves it out, so does the floor
        'V3H1' => [[[86, 10.0], [87, 10.0], [82, 5.0], [89, 10.0], [9, 65.0]], [$bucket('7439-92-1', 0.5, 0.5, [86, 87, 82])], 'cas:7439-92-1', 'Lead'],
    };
    $listed = $name === 'Lead'
        ? [['cas_number' => '7439-92-1', 'chemical_name' => 'Lead', 'concentration_pct' => 0.5, 'toxicity_type' => ['cancer', 'developmental']]]
        : [['cas_number' => '1234-56-6', 'chemical_name' => $name, 'concentration_pct' => 5.0, 'toxicity_type' => ['cancer'],
            'is_trace' => false, 'is_override' => true, 'source' => 'manual']];
    $res  = ['listed_chemicals' => $listed, 'cancer_chemicals' => [$name], 'repro_chemicals' => $name === 'Lead' ? [$name] : [],
        'trade_secret_conflicts' => [], 'warning_text' => 'WARNING: ...'];
    $occ  = array_map(static fn (array $l): array => ['rm' => $l[0], 'path' => [], 'pct' => $l[1]], $lines);
    $calc = ['composition' => array_merge($comp, [$bucket('67-63-0', 90.0, 90.0, [9])]),
        'formula_props' => ['enriched_lines' => array_map(static fn (array $l): array => ['raw_material_id' => $l[0], 'pct' => $l[1]], $lines)]];
    $c = $bm->invoke($svc6, 'fg:' . $fg6[$fg], $occ, ['calcResult' => $calc, 'prop65Result' => $res, 'prop65Unfiltered' => $res], null)['chemicals'][$key] ?? null;
    return $c === null ? null : P::reportConcentration($c, 0.1) . ' | ' . $c['sds']['text'] . ' | min ' . var_export($c['conc_min'] ?? null, true);
};
$rv6 = [];
foreach (array_keys($fg6) as $code) {
    $rv6[$code] = $item6($code);
}
check($rv6 === ['RVR1' => 'at least 0.1% | Yes | min 0.1', 'RVR2' => 'unknown | Yes | min 0.0', 'RVR3' => 'unknown | Yes | min 0.0',
    'RVR4' => '0.5% | Yes | min 0.1', 'RVR5' => 'at least 0.1% | Yes | min 0.1', 'VLO6' => 'at least 0.1% | Yes | min 0.1',
    'PDB1' => 'at least 0.1% | Yes | min 0.1', 'PDB3' => 'at least 0.1% | Yes | min 0.1', 'V3H1' => 'at least 0.1% | Yes | min 0.1'],
    'at least X%: X is the rows\' lower bound (lead 1-5 % at 10 % + a blank row: at least 0.1%, was 0.5%; "% Max" only + blank: unknown); '
    . 'no blank row: the composition value as before (0.5%); a floor above the row\'s value (% Min typed above % Max) is capped at it (RVR5: at least 0.1%, not 0.5%), also when it shares the composition row with other rows of the CAS (PDB1 / PDB3, worked out row by row, without a raw material marked hazardous without a CAS: V3H1); the Override-only path the same (VLO6)', $rv6);
$noMin = static fn (array $extra): string => P::reportConcentration(['conc' => 0.5, 'conc_basis' => 'composition', 'conc_rows' => [0.5],
    'sources' => [['rm' => 7, 'kind' => 'auto', 'rm_trace' => false, 'rm_pct' => 10.0, 'pct_in_rm' => null, 'no_pct_row' => true]],
    'sds' => ['named' => true, 'trace' => false]] + $extra, 0.1);
check($noMin([]) === 'at least 0.5%' && $noMin(['conc_min' => null]) === 'at least 0.5%' && $noMin(['conc_min' => 0.25]) === 'at least 0.25%'
    && $noMin(['conc_min' => 0.0]) === 'unknown' && $noMin(['conc_min' => 0.00004]) === 'unknown',
    'reportConcentration(): conc_min when present (0.25 -> at least 0.25%, 0 or below 0.0001 -> unknown); a chemical without it (older cache shape): the composition value');

/* ======================================================================
 *  c. CSV rows
 * ====================================================================*/

echo "c. CSV\n";
$rowsFrom = static function (array $concByKey): array {
    $names = ['cas:7439-92-1' => ['Lead', '7439-92-1'], 'cas:1333-86-4' => ['Carbon black', '1333-86-4'], 'cas:71-43-2' => ['Benzene', '71-43-2'],
              'cas:100-41-4' => ['Ethylbenzene', '100-41-4'], 'cas:50-00-0' => ['Formaldehyde (gas)', '50-00-0'], 'cas:108-88-3' => ['Toluene', '108-88-3']];
    $rows = [];
    foreach ($concByKey as $k => $v) {
        [$conc, $sds] = explode(' | ', $v, 2);
        $rows[] = ['item_code' => 'PINK', 'description' => 'Black liquid ink', 'qty_shipped' => 25.0, 'chem_name' => $names[$k][0], 'cas' => $names[$k][1],
                   'toxicity' => 'cancer, developmental', 'pct' => 0.0, 'pct_display' => $conc, 'sds' => $sds, 'sds_named' => str_starts_with($sds, 'Yes')];
    }
    return $rows;
};
$data = ['customer_value' => 'Acme Packaging Co.', 'date_from' => '2026-01-01', 'date_to' => '2026-12-17', 'rows' => $rowsFrom($c01),
    'chem_summary' => ['7439-92-1' => ['name' => 'Lead', 'cas' => '7439-92-1', 'toxicity' => 'cancer, developmental', 'items' => ['PINK' => true], 'sds_items' => ['PINK' => true]]],
    'unevaluated' => ['R777' => 'No formula'], 'trace_threshold' => 0.1];
$csv = ReportController::prop65CsvRows($data, '12/17/2026 09:00');
$hdrIdx = array_search('Item', array_map(static fn (array $r): string => (string) ($r[0] ?? ''), $csv), true);
check($hdrIdx !== false && $csv[$hdrIdx] === ['Item', 'Description', 'Total Qty Shipped (lbs)', 'Prop 65 Chemical', 'CAS Number', 'Toxicity', 'Concentration', 'SDS Prop 65 Warning'],
    'CSV header: eight columns, no Raw Material(s) Listing It', $hdrIdx !== false ? $csv[$hdrIdx] : $csv);
$csvConc = array_map(static fn (array $r): string => (string) $r[6], array_slice($csv, (int) $hdrIdx + 1, count($data['rows'])));
check($csvConc === array_column($data['rows'], 'pct_display') && in_array('up to 10%', $csvConc, true) && in_array('trace', $csvConc, true),
    'CSV Concentration cells: the report rows\' Conc. texts (the PDF prints the same field)', $csvConc);
check(count(array_filter($csv, static fn (array $r): bool => count($r) > 8)) === 0, 'no CSV row has more than eight cells');
$conLine = array_values(array_filter($csv, static fn (array $r): bool => ($r[0] ?? null) === 'Concentration:'));
check(count($conLine) === 1 && $conLine[0][1] === P::reportConcentrationNote(0.1), 'CSV header lines: "Concentration:" with the Conc. note (threshold 0.1%)', $conLine);
$flat = implode("\n", array_map(static fn (array $r): string => implode(',', array_map('strval', $r)), $csv));
check(!str_contains($flat, 'Listing It') && !str_contains($flat, '(raw material)') && mb_check_encoding($flat, 'ASCII'),
    'CSV: no "Listing It", no "(raw material)" suffix; plain ASCII');
check(str_contains($flat, 'Prop 65 Chemical Summary') && str_contains($flat, 'Items that could not be evaluated') && str_contains($flat, 'R777,No formula'),
    'CSV: chemical summary and the could-not-be-evaluated list kept');
$empty = ReportController::prop65CsvRows(['rows' => [], 'chem_summary' => [], 'unevaluated' => []] + $data, 'x');
check(in_array(['No shipped item has a raw material that lists a Prop 65 chemical for this period.'], $empty, true), 'CSV: nothing listed says so');
// Verifiers, 2026-12-17 (second round): no Concentration column, no Concentration line (the PDF prints no Conc. note either).
check(array_filter($empty, static fn (array $r): bool => ($r[0] ?? null) === 'Concentration:') === [] && in_array(['Lists:', $csv[4][1]], $empty, true),
    'CSV with nothing listed: no "Concentration:" line, as the PDF has no Conc. note; the other header lines kept', $empty);

/* ======================================================================
 *  d. PDF
 * ====================================================================*/

echo "d. PDF\n";
$appRef = new ReflectionClass(\SDS\Core\App::class);
$bp = $appRef->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $appRef->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['company' => ['name' => 'Test Co'], 'paths' => ['generated_pdfs' => $basePath . '/storage/temp']]);

$pdfRows = $data['rows'];
for ($i = 1; $i <= 30; $i++) {   // a second page
    $pdfRows[] = ['item_code' => "R30{$i}-1G", 'description' => $i % 3 ? "Ink {$i}" : 'HANCO ARCHIVAL PROCESS BLACK ETCHING INK 22-3900 (BLACK)', 'qty_shipped' => 12.5 * $i,
                  'chem_name' => $i % 2 ? 'Toluene' : 'Carbon black (airborne, unbound particles of respirable size)', 'cas' => $i % 2 ? '108-88-3' : '1333-86-4',
                  'toxicity' => $i % 2 ? 'developmental' : 'cancer',
                  'pct_display' => $i % 4 === 0 ? 'up to 12.3457%' : ($i % 10 === 5 ? 'at least 12.3457%' : ($i % 10 === 7 ? 'unknown' : ($i % 2 ? 'trace' : '5%'))),
                  'sds' => $i % 2 ? 'Yes (trace)' : P::REASON_BOUND];
}
$bytes = (new ReportPDFService())->generateProp65(['rows' => $pdfRows] + $data, 'Prop 65 disclaimer.');
$doc   = PdfText::fromString($bytes);
$all   = '';
for ($p = 1; $p <= $doc->pageCount(); $p++) {
    $all .= $doc->text($p) . "\n";
}
check($doc->pageCount() >= 2, 'PDF renders (two pages or more)', $doc->pageCount());
check(!str_contains($all, 'Listing It') && !str_contains($all, 'Raw Material(s)') && !str_contains($all, '(raw material)'), 'PDF: no Raw Material(s) Listing It column, no "(raw material)" suffix');
$flatAll = (string) preg_replace('/\s+/', ' ', $all);
check(str_contains($flatAll, 'Conc.: ' . P::reportConcentrationNote(0.1)) && str_contains($flatAll, 'Auto-Trace Threshold in Admin Settings (0.1%)')
    && str_contains($flatAll, '"trace": the SDS marks it "(trace)" in its Prop 65 warning (carbon black / titanium dioxide bound in a liquid: as marked there before the SDS leaves them out); when the SDS does not name it at all, each of its composition rows (all raw materials added up)')
    && str_contains($flatAll, '"unknown" or "at least X%": a raw material lists it without a percentage'),
    'PDF: the Conc. note under the heading, the CSV\'s Concentration line word for word (fourth round wording)');
$noteLines = array_values(array_filter($doc->lines(1), static fn (array $l): bool => str_starts_with($l['text'], 'Conc.: ')
    || str_contains($l['text'], 'has Trace ticked') || str_contains($l['text'], 'other rows and raw materials give.')));
check(count($noteLines) >= 2 && count($noteLines) <= 3 && str_starts_with($noteLines[0]['text'], 'Conc.: ')
    && end($noteLines)['y'] - $noteLines[0]['y'] < 9.0,
    'PDF: the Conc. note takes three lines at most (7 pt)', array_column($noteLines, 'text'));
$tn = new \TCPDF('L', 'mm', 'LETTER', true, 'UTF-8');
$tn->AddPage();
$tn->SetFont('helvetica', '', 7);
check(max(array_map(static fn (?float $t): int => $tn->getNumLines('Conc.: ' . P::reportConcentrationNote($t), 249), [0.1, 0.05, 0.0001, 12.3456, null])) <= 3,
    'PDF: three lines at most at the table width (249 mm) for any threshold value');
// Columns, read from the cell borders on page 1: the Conc. column is the only 22 mm one.
$tol = 0.06;
$widths = [];
foreach ($doc->borders(1) as $r) {
    $widths[sprintf('%.1f', $r['w'])] = true;
}
$main = [26, 50, 18, 46, 19, 28, 22, 40];
check(array_sum($main) === 249 && count(array_filter($main, static fn (int $w): bool => isset($widths[sprintf('%.1f', $w)]))) === 8 && !isset($widths['34.0']),
    'PDF: the eight column widths drawn (26, 50, 18, 46, 19, 28, 22, 40 = 249 mm); no 34 mm Raw Material(s) column', array_keys($widths));
$concCells = [];
for ($p = 1; $p <= $doc->pageCount(); $p++) {
    foreach ($doc->borders($p) as $r) {
        if (abs($r['w'] - 22) < $tol) {
            $runs = $doc->runsInBox($p, $r['x'], $r['y'], $r['x'] + $r['w'], $r['y'] + $r['h']);
            $concCells[] = ['text' => trim(implode(' ', array_column($runs, 'text'))), 'lines' => count(array_unique(array_map(static fn (array $t): string => sprintf('%.1f', $t['y']), $runs)))];
        }
    }
}
$concTexts = array_column($concCells, 'text');
check(in_array('Conc.', $concTexts, true) && in_array('trace', $concTexts, true) && in_array('up to 10%', $concTexts, true) && in_array('5%', $concTexts, true)
    && in_array('0.1%', $concTexts, true) && in_array('up to 12.3457%', $concTexts, true) && in_array('at least 12.3457%', $concTexts, true)
    && in_array('unknown', $concTexts, true),
    'PDF Conc. column: the header and the CSV\'s texts (trace, 5%, 0.1%, up to 10%, up to 12.3457%, at least 12.3457%, unknown)', array_values(array_unique($concTexts)));
check($concCells !== [] && max(array_column($concCells, 'lines')) === 1, 'PDF: every Conc. cell on one line (up to 12.3457% and at least 12.3457% included)', $concCells);
// None of the kept columns is narrower than at b2f3867 (24, 42, 18, 38, 19, 22, 17, [34], 35): nothing wraps more.
$pdfSrc = $src('src/Services/ReportPDFService.php');
preg_match('/\$w = \[([0-9, ]+)\];\s*\n\s*\/\/ The CSV\'s column names/', $pdfSrc, $m);
$srcW = isset($m[1]) ? array_map('intval', explode(',', $m[1])) : [];
$oldW = [24, 42, 18, 38, 19, 22, 17, 35];
check($srcW === $main && count(array_filter(array_keys($oldW), static fn (int $i): bool => $srcW[$i] >= $oldW[$i])) === 8,
    'PDF widths: every column at least as wide as before the change', $srcW);
$tpdf = new \TCPDF('L', 'mm', 'LETTER', true, 'UTF-8');
$tpdf->setPrintHeader(false);
$tpdf->setPrintFooter(false);
$tpdf->AddPage();
$tpdf->SetFont('helvetica', '', 7);
$one = PdfTextMetrics::stringHeight($tpdf, 100, 'x', 1);
check(PdfTextMetrics::stringHeight($tpdf, 22, 'up to 12.3457%', 1) === $one && PdfTextMetrics::stringHeight($tpdf, 22, 'at least 99.9999%', 1) === $one
    && PdfTextMetrics::stringHeight($tpdf, 28, 'cancer, developmental', 1) === $one,
    'one line: "at least 99.9999%" and "up to 12.3457%" in Conc. (22 mm), "cancer, developmental" in Toxicity (28 mm)');
check(str_contains($all, 'Prop 65 Chemical Summary') && str_contains($all, 'Items That Could Not Be Evaluated') && str_contains($all, 'R777'),
    'PDF: chemical summary and the could-not-be-evaluated list kept');

/* ======================================================================
 *  e. Wiring and docs
 * ====================================================================*/

echo "e. Wiring and docs\n";
$rcSrc = $src('src/Controllers/ReportController.php');
$body  = substr($rcSrc, (int) strpos($rcSrc, 'private function buildProp65Data()'), 12000);
check(str_contains($body, '$traceThreshold = Prop65Service::autoTraceThresholdPct();') && str_contains($body, "'pct_display'   => Prop65TraceService::reportConcentration(\$c, \$traceThreshold),")
    && str_contains($body, "'trace_threshold' => \$traceThreshold,") && !str_contains($body, "'raw_materials'") && !str_contains($body, 'sourceText'),
    'report rows: Conc. from reportConcentration() with the SDS\'s threshold setting; no raw materials text');
check(str_contains($rcSrc, 'foreach (self::prop65CsvRows($data) as $row) {') && str_contains($rcSrc, 'fputcsv($output, $row, escape: \'\\\\\');'),
    'the CSV download writes prop65CsvRows()');
check(str_contains($pdfSrc, "(string) \$r['pct_display'],   // Conc.") && str_contains($pdfSrc, 'foreach ([0, 1, 3, 5, 6, 7] as $i) {')
    && str_contains($pdfSrc, "'Conc.: ' . Prop65TraceService::reportConcentrationNote("),
    'PDF: Conc. cells from the same field as the CSV, row height from every wrapping column, the note');
$lookup = $src('src/Controllers/Prop65LookupController.php') . $src('src/Views/prop65-lookup/index.php');
check(str_contains($lookup, 'Raw Material(s) Listing It') && !str_contains($lookup, 'reportConcentration'), 'the Prop 65 Lookup page and its CSV are unchanged (raw materials column kept)');
check(str_contains($src('src/Views/reports/index.php'), "with each chemical's concentration in the item (or trace)"), 'Reports page button tooltip');
$ops = (string) preg_replace('/\s+/', ' ', $src('docs/operations.md'));
check(str_contains($ops, '**Conc. column (2026-12-17).**') && str_contains($ops, '**up to X%**') && str_contains($ops, '**Auto-Trace Threshold (%)**')
    && str_contains($ops, 'removed on 2026-12-17'), 'operations.md: the Conc. column; the raw materials column removed');
check(str_contains($ops, '- **unknown** or **at least X%**: a raw material lists the chemical under **CAS Constituents** with **% Min**, **% Max** and **% Exact** all blank.')
    && str_contains($ops, 'CAS is a trade-secret CAS of the product\'s composition) does not count.') && str_contains($ops, 'A report with no rows has neither'),
    'operations.md (second round): unknown / at least X%, the trade-secret manual entry, no Concentration line without rows');
$cl = $src('docs/post-update-checklist.md');
$u  = strpos($cl, '### 3.8u Prop 65 report: concentration column (2026-12-17)');
check($u !== false && $u > (int) strpos($cl, '### 3.8r ') && $u < (int) strpos($cl, '### 3.9 Finish'), 'checklist 3.8u after 3.8r, before 3.9 Finish');
$cl8u = substr($cl, (int) $u, (int) strpos($cl, '### 3.9 Finish') - (int) $u);
check(str_contains($cl8u, 'A row that says `unknown` or `at least X%`') && str_contains($cl8u, 'there is no "Concentration:" line'),
    'checklist 3.8u (second round): unknown / at least X%, no Concentration line without rows');
// Third round (verifiers, 2026-12-17): D1 / D3 in operations.md, D4 and the note's wording in 3.8u, D2 in step 5.
check(str_contains($ops, 'A composition row adds up all raw materials: lead at 0.05% from each of two raw materials is one row of 0.1%, so `0.1%`, not `trace`.')
    && str_contains($ops, 'The column follows the mark they had there.') && str_contains($ops, 'on the same raw material or another one → `0.05%`.')
    && str_contains($ops, 'An Override entry that calls carbon black something else (for example "CI Pigment Black 7") stays in the warning, so its **Trace** tick decides the mark')
    && str_contains($ops, 'in either order: `at least 0.25%`') && str_contains($ops, 'One such row is enough, also when the raw material lists the CAS again on another row with a %.')
    && str_contains($ops, '"trace" means the SDS marks the chemical "(trace)" in its Prop 65 warning (carbon black / titanium dioxide bound in a liquid: as marked there before the SDS leaves them out); when the SDS does not name it at all, each of its composition rows (all raw materials added up) is below the threshold and each manual entry the SDS uses has Trace ticked.')
    && !str_contains($ops, '"trace" means every source of the chemical is a trace amount'),
    'operations.md (third / fourth round): per composition row, the mark before the liquid filter, an Override synonym\'s Trace tick, a CAS listed twice, the note');
// Combined review (2026-12-17): "at least X%" takes X from the rows' lower bound, not a range's top.
check(str_contains($ops, 'X is the least they give: a row with a range counts its % Min (lead 1-5% at 10% of the product: `at least 0.1%`), and a row with only % Max counts 0 (with no other amount: `unknown`).')
    && str_contains($ops, 'means a raw material lists it without a percentage, X the least its other rows and raw materials give.')
    && str_contains($cl8u, 'X is the least the other rows give: a row with a range (for example 1-5%) counts its % Min, a row with only % Max counts 0.'),
    'operations.md and checklist 3.8u: X is the lower bound (a range\'s % Min, 0 for % Max only)');
// Fourth round (verifiers, 2026-12-17): the warning skips composition rows below 0.01 %, which matters with a threshold below 0.01 %.
check(str_contains($ops, 'The warning skips a composition row below 0.01%, so that row never drops the mark. This matters only when the threshold is set below 0.01%.')
    && str_contains($ops, 'With the threshold at 0.005%, carbon black at 0.008% plus a manual entry with Trace ticked → `trace`')
    && str_contains($ops, 'with the threshold at 0.005%, lead at 0.008% and no manual entry → `0.008%`'),
    'operations.md (fourth round): a composition row below 0.01 % never drops the mark (bound carbon black 0.008 % at 0.005 %: trace; lead not named: 0.008%)');
check(str_contains($cl8u, 'A carbon black row "bound in liquid: no Prop 65 warning on the SDS" shows its percentage (for example `5%`), or `trace` when it is below the Auto-Trace Threshold')
    && str_contains($cl8u, 'The "Concentration:" line says "trace" means the SDS marks the chemical "(trace)" in its Prop 65 warning (carbon black / titanium dioxide bound in a liquid: as marked there before the SDS leaves them out); when the SDS does not name it at all,')
    && str_contains($cl8u, 'That raw material can list the CAS again on another row with a %') && !str_contains($cl8u, 'every source of the chemical'),
    'checklist 3.8u (third / fourth round): a bound carbon black row below the threshold says trace; the note\'s wording; a CAS listed twice');

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures === 0 ? 0 : 1);
