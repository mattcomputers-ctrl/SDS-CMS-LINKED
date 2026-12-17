#!/usr/bin/env php
<?php
/**
 * Order History report: the box "Exclude packaging, services, fees, and
 * other items marked No SDS required." (owner, 2026-12-17: "Change it so it
 * also removes everything marked no sds required."). DB-free.
 *
 * Checks OrderHistoryFilter:
 *   - the box: ticked by default; a hidden 0 tells an unticked box from a
 *     missing field; a missing field means exclude;
 *   - CMS GL groups Packaging and Services are left out (any case); Resale,
 *     Finished Good and no group are not;
 *   - an item marked No SDS required is left out: a Resale raw material
 *     with the flag, a list item by its pack code, by a customer alias, by
 *     the inventory item code under an unknown alias; a Resale item without
 *     a mark and a finished good are kept, also under an alias;
 *   - with nothing marked (before migrations 064 / 075 or no marks) only the
 *     GL groups are left out;
 *   - split() keeps the order; the CSV header line; the "everything left
 *     out" message;
 *   - ReportController::orderHistory(): the GL group join, the box read
 *     before the query, rows left out before netting only while ticked,
 *     netting unchanged (reversed lines net to zero), the lines left out
 *     counted as netted report lines (countOrderHistoryLines(): a line in
 *     two partial shipments once, a reversed line not at all), the message
 *     when every line is left out, the header line; the reports page's box.
 *
 * Run:
 *   php tests/Services/OrderHistoryFilterTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Services\OrderHistoryFilter as F;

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

function fn_body(string $src, string $signature): string
{
    $src = str_replace("\r\n", "\n", $src);
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

/** Both present and $first before $then. */
function before(string $hay, string $first, string $then): bool
{
    return str_contains($hay, $first) && str_contains($hay, $then) && strpos($hay, $first) < strpos($hay, $then);
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

echo "The box\n";
check(F::FIELD === 'exclude_no_sds', 'field name');
check(F::LABEL === 'Exclude packaging, services, fees, and other items marked No SDS required.', 'label', F::LABEL);
check(F::excludeRequested([]) === true, 'no field at all (an older form, another client): exclude');
check(F::excludeRequested(['exclude_no_sds' => '1']) === true, 'ticked (hidden 0 then 1; PHP keeps the last): exclude');
check(F::excludeRequested(['exclude_no_sds' => '0']) === false, 'unticked (only the hidden 0): include');
check(F::excludeRequested(['exclude_no_sds' => ' 0 ']) === false, 'unticked, with spaces: include');
check(F::excludeRequested(['exclude_no_sds' => ['0']]) === true && F::excludeRequested(['exclude_no_sds' => '']) === true, 'anything else: exclude (the default)');

echo "\nCMS GL groups\n";
check(F::GL_GROUPS === ['Packaging', 'Services'], 'Packaging and Services', F::GL_GROUPS);
foreach (['Packaging', 'Services', 'packaging', ' SERVICES '] as $g) {
    check(F::isExcludedGlGroup($g), "\"{$g}\" is left out");
}
foreach (['Resale', 'Finished Good', 'Raw Material', 'Intermediate', '', null] as $g) {
    check(!F::isExcludedGlGroup($g), '"' . var_export($g, true) . '" is not left out by its group');
}

echo "\nWhich rows are left out\n";
// Marked: GG1504C (a Resale raw material with its own flag), 5LBPT and CC FEE (the list).
$bases = ['GG1504C' => true, '5LBPT' => true, 'CC FEE' => true];
// NoSdsItems::itemBases(): an alias resolves to its product; a product code to itself; anything else is not in the map.
$itemBases = [
    'CUSTPAIL-5' => '5LBPT',      // a customer alias of the pail
    'CUSTINK-1'  => 'R1055',      // a customer alias of a finished good
    'R1055-84'   => 'R1055',
    'CUSTGUIDE'  => 'GG1504C',    // a customer alias of the flagged guide
];
$row = static fn (string $itemCode, ?string $itemName, ?string $group): array
    => ['ItemCode' => $itemCode, 'ItemName' => $itemName, 'GLGroupName' => $group, 'OrdDetail' => null, 'QtyShipped' => 1];
$cases = [
    // label => [row, left out?]
    'Packaging 1GP'                                  => [$row('1GP', '1GP', 'Packaging'), true],
    'Packaging 3.5GP LID'                            => [$row('3.5GP LID', null, 'Packaging'), true],
    'Services SHIPPING CHARGE'                       => [$row('SHIPPING CHARGE', '', 'Services'), true],
    'Services WIRE FEE, any case'                    => [$row('WIRE FEE', null, 'services'), true],
    'Resale GG1504C with its own flag'               => [$row('GG1504C', 'GG1504C', 'Resale'), true],
    'Resale GG1504C under a customer alias'          => [$row('GG1504C', 'CUSTGUIDE', 'Resale'), true],
    'Resale GP1601B without a mark'                  => [$row('GP1601B', 'GP1601B', 'Resale'), false],
    'Resale 5562 without a mark'                     => [$row('5562', null, 'Resale'), false],
    'Finished Good R1055-84'                         => [$row('R1055-84', 'R1055-84', 'Finished Good'), false],
    'Finished Good under a customer alias'           => [$row('R1055-84', 'CUSTINK-1', 'Finished Good'), false],
    'list item by its pack code (5LBPT-50)'          => [$row('5LBPT-50', null, null), true],
    'list item by its code'                          => [$row('5LBPT', '5LBPT', null), true],
    'list item by a customer alias'                  => [$row('ZZOTHER', 'CUSTPAIL-5', null), true],
    'list item by the inventory code (unknown alias)' => [$row('5LBPT-50', 'CUSTUNKNOWN', null), true],
    'list item CC FEE (no hyphen, with a space)'     => [$row('CC FEE', null, null), true],
    'an item with no group and no mark'              => [$row('ZZNEW-1', null, null), false],
    'blank codes'                                    => [$row('', '', null), false],
];
foreach ($cases as $label => [$r, $out]) {
    check(F::excludes($r, $bases, $itemBases) === $out, $label . ($out ? ': left out' : ': kept'));
}
check(F::lookupCodes($row('5LBPT-50', 'CUSTPAIL-5', null)) === ['CUSTPAIL-5', '5LBPT-50'], 'looked up under the alias (as auto-send), then the inventory code');
check(F::lookupCodes($row(' R1055-84 ', 'R1055-84', null)) === ['R1055-84'] && F::lookupCodes($row('X', null, null)) === ['X'], 'trimmed, each code once');

echo "\nNothing marked (before migrations 064 / 075, or no marks)\n";
foreach ($cases as $label => [$r]) {
    $gl = F::isExcludedGlGroup($r['GLGroupName']);
    check(F::excludes($r, [], $itemBases) === $gl, $label . ': only its GL group counts');
}

echo "\nsplit()\n";
$rows = array_column(array_values($cases), 0);
[$kept, $out] = F::split($rows, $bases, $itemBases);
$expKept = [];
$expOut = [];
foreach ($cases as [$r, $o]) {
    if ($o) {
        $expOut[] = $r;
    } else {
        $expKept[] = $r;
    }
}
check($kept === $expKept && $out === $expOut, 'kept and left out, each in their order');
check(F::codesOf([$row('5LBPT-50', 'CUSTPAIL-5', null), $row('5LBPT-50', null, null), $row('', null, null)]) === ['CUSTPAIL-5', '5LBPT-50'], 'codesOf(): every code to resolve, once');

echo "\nCSV header line and message\n";
check(F::csvHeaderLine(true, 3) === ['Packaging, services, fees, No SDS required items:', 'Excluded (3 lines left out)'], 'ticked: "Excluded (3 lines left out)"', F::csvHeaderLine(true, 3));
check(F::csvHeaderLine(true, 1)[1] === 'Excluded (1 line left out)' && F::csvHeaderLine(true, 0)[1] === 'Excluded (0 lines left out)', 'one line / none');
check(F::csvHeaderLine(false, 0) === ['Packaging, services, fees, No SDS required items:', 'Included'], 'unticked: "Included"');
check(F::allLeftOutMessage(4) === 'All 4 lines are packaging, services, fees or other items marked No SDS required, so the report would be empty. Untick "Exclude packaging, services, fees, and other items marked No SDS required." to include them.', 'every line left out: says to untick the box', F::allLeftOutMessage(4));
check(str_starts_with(F::allLeftOutMessage(1), 'The only line is packaging'), 'one line');

echo "\nNetting is unchanged\n";
$net = new ReflectionMethod(\SDS\Controllers\ReportController::class, 'netOrderHistoryLines');
$net->setAccessible(true);
$cms = static fn (?int $od, string $code, ?string $name, string $date, float $qty, string $po = 'PO1', ?float $price = 2.5): array => [
    'OrdDetail' => $od, 'ItemCode' => $code, 'ItemName' => $name, 'DateShipped' => $date, 'QtyShipped' => $qty,
    'PoNumber' => $po, 'UnitPrice' => $price, 'Unit' => 'LB', 'AliasDescription' => null, 'InvDescription' => $code . ' desc',
    'GLGroupName' => $code === '1GP' ? 'Packaging' : 'Finished Good',
];
$all = [
    $cms(11, 'R1055-84', null, '2026-11-02 10:00:00', 84),
    $cms(12, 'R2000-50', null, '2026-11-03 10:00:00', 50),
    $cms(12, 'R2000-50', null, '2026-11-05 10:00:00', -50),   // reversed: nets to zero
    $cms(13, '1GP', null, '2026-11-02 10:00:00', 2, 'PO1', 4.0),
    $cms(null, 'R1055-84', 'CUSTINK-1', '2026-11-04 10:00:00', 5),
];
$lines = $net->invoke(null, $all);
check(array_column($lines, 'item_code') === ['1GP', 'R1055-84', 'CUSTINK-1'] && array_column($lines, 'qty') === [2.0, 84.0, 5.0],
    'unticked: every netted line (the pail too), reversed line gone, sorted by date then item', $lines);
[$keptRows] = F::split($all, [], []);
check(array_column($net->invoke(null, $keptRows), 'item_code') === ['R1055-84', 'CUSTINK-1'], 'ticked: the pail line is left out; the rest are the same lines');

echo "\nLines left out are counted as report lines (netted)\n";
$count = new ReflectionMethod(\SDS\Controllers\ReportController::class, 'countOrderHistoryLines');
$count->setAccessible(true);
$partial = [   // one packaging order line shipped in two partial shipments
    $cms(21, '1GP', null, '2026-11-02 10:00:00', 1, 'PO1', 4.0),
    $cms(21, '1GP', null, '2026-11-06 10:00:00', 1, 'PO1', 4.0),
];
$reversed = [  // a fee line and its reversal on the same order line
    ['GLGroupName' => 'Services'] + $cms(22, 'CC FEE', null, '2026-11-03 10:00:00', 1, 'PO1', 25.0),
    ['GLGroupName' => 'Services'] + $cms(22, 'CC FEE', null, '2026-11-07 10:00:00', -1, 'PO1', 25.0),
];
check($count->invoke(null, $partial) === 1, 'two partial shipments of one packaging line: 1 line, not 2 rows');
check($count->invoke(null, $reversed) === 0, 'a reversed fee line (+1 / -1): 0 lines, not 2 rows');
check($count->invoke(null, array_merge($partial, $reversed, [$cms(null, 'WIRE FEE', null, '2026-11-08 10:00:00', 1)])) === 2, 'mixed: the pail line and the wire fee');
check($count->invoke(null, []) === 0, 'nothing left out: 0');
[$keptP, $outP] = F::split(array_merge($all, $partial, $reversed), [], []);
check(count($outP) === 5 && $count->invoke(null, $outP) === 2, 'ticked: 5 rows left out make 2 lines (pail lines 13 and 21; the reversed fee nets to zero)', [count($outP), $count->invoke(null, $outP)]);
check(array_column($net->invoke(null, $keptP), 'item_code') === ['R1055-84', 'CUSTINK-1'], 'the kept lines are the same as before');

echo "\nReportController::orderHistory()\n";
$rp = $src('src/Controllers/ReportController.php');
$oh = fn_body($rp, 'public function orderHistory()');
check(str_contains($oh, 'inv_gl.Description AS GLGroupName') && str_contains($oh, 'LEFT JOIN CMS.dbo.GLGroup inv_gl ON inv_gl.GLGroup = inv_item.GLGroup'), 'the inventory item\'s GL group (LEFT JOIN: items without a group stay)');
check(before($oh, '$excludeNoSds = OrderHistoryFilter::excludeRequested($_POST);', '$rows = $cms->fetchAll('), 'the box is read from the form');
check(before($oh, 'if ($excludeNoSds) {', '[$rows, $leftOut] = OrderHistoryFilter::split($rows, $bases, $itemBases);')
    && substr_count($oh, 'OrderHistoryFilter::split(') === 1, 'rows are left out only while the box is ticked (unticked: as before)');
check(str_contains($oh, '$bases = NoSdsItems::bases($db);') && str_contains($oh, '$itemBases = $bases === [] ? [] : NoSdsItems::itemBases($db, OrderHistoryFilter::codesOf($rows));'),
    'marked items: NoSdsItems::bases() (flag + list), looked up as auto-send does (itemBases())');
check(before($oh, '[$rows, $leftOut] = OrderHistoryFilter::split(', '$lines = self::netOrderHistoryLines($rows);'), 'left out before netting');
check(before($oh, '$leftOutLines = 0;', 'if ($excludeNoSds) {') && substr_count($oh, '$leftOutLines = ') === 2
    && before($oh, '[$rows, $leftOut] = OrderHistoryFilter::split(', '$leftOutLines = self::countOrderHistoryLines($leftOut);'),
    'the left-out rows are counted as netted report lines (countOrderHistoryLines()), not as CMS rows');
check(str_contains(fn_body($rp, 'private static function countOrderHistoryLines('), 'return count(self::netOrderHistoryLines($rows));'), 'countOrderHistoryLines() nets as the report does');
check(before($oh, "if (\$lines === [] && \$leftOutLines > 0) {\n            \$_SESSION['_flash']['error'] = OrderHistoryFilter::allLeftOutMessage(\$leftOutLines);\n            redirect('/reports');", 'header(\'Content-Type: text/csv'),
    'every line left out: a message, no file');
check(before($oh, "fputcsv(\$output, ['Date Range:',", 'fputcsv($output, OrderHistoryFilter::csvHeaderLine($excludeNoSds, $leftOutLines), escape:')
    && before($oh, 'OrderHistoryFilter::csvHeaderLine(', "fputcsv(\$output, ['Generated:',"), 'the CSV says whether they were left out');
$nb = fn_body($rp, 'private static function netOrderHistoryLines(');
check(str_contains($nb, "\$key = \$r['OrdDetail'] !== null") && str_contains($nb, "\$lines = array_values(array_filter(\$lines, fn(\$l) => \$l['qty'] > 0));") && str_contains($nb, 'return $lines;'),
    'netting per order line, as before');
check(str_contains($oh, "CMS.dbo.Invoice iv") && str_contains($oh, 'iv.IsReversed = 1'), 'reversed invoices still excluded in the query');

echo "\nThe reports page\n";
$v = $src('src/Views/reports/index.php');
$ohStart = (int) strpos($v, "<?php if (can_read('order_history_report')): ?>\n            <span");
$ohBlock = substr($v, $ohStart, (int) strpos($v, '<?php endif; ?>', $ohStart) - $ohStart);
check($ohStart > 0 && str_contains($ohBlock, 'formaction="/reports/order-history"'), 'the box sits with the Order History button (same permission)');
check(before($ohBlock, '<input type="hidden" name="exclude_no_sds" value="0">', '<input type="checkbox" name="exclude_no_sds" id="exclude_no_sds" value="1" checked>'), 'hidden 0 before the box; the box ticked by default');
check(str_contains($ohBlock, F::LABEL), 'the label');
check(str_contains($ohBlock, 'While the box next to it is ticked, packaging, services, fees and other items marked No SDS required are left out.'), 'the button title says so');
check(str_contains($v, 'The Order History report leaves out packaging, services, fees and other items marked No SDS required while the box next to its button is ticked (the default).'), 'the page help says so');
check(substr_count($v, 'name="exclude_no_sds"') === 2, 'only the Order History block posts the field');

echo "\nDocs\n";
$ops = $src('docs/operations.md');
check(str_contains($ops, '## Order History report') && str_contains($ops, 'Exclude packaging, services, fees, and other items marked'), 'docs/operations.md: "Order History report"');
check(!str_contains($ops, 'The Order History report still lists every shipped line'), 'docs/operations.md: the old sentence is gone');
$cl = $src('docs/post-update-checklist.md');
$x = substr($cl, (int) strpos($cl, '### 3.8x '), (int) strpos($cl, '### 3.9 Finish') - (int) strpos($cl, '### 3.8x '));
check(str_contains($x, 'Order History (CSV)') && str_contains($x, 'Excluded (N lines left out)') && str_contains($x, '"Included"'), 'checklist 3.8x: try the box');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
