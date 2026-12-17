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
 *   - split() keeps the order;
 *   - ReportController::orderHistory(): the GL group join, the box read
 *     before the query, rows left out before netting only while ticked,
 *     netting unchanged (reversed lines net to zero); the report never
 *     says anything was left out (owner, 2026-12-17: "I don't want there
 *     to be reference to things being left off the list."): the CSV header
 *     lines are the ones from before the box, and with every row left out
 *     the message is the usual "No records match ..."; the reports page's
 *     box.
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

echo "\nNo reference to lines left out\n";
check(!method_exists(F::class, 'csvHeaderLine') && !method_exists(F::class, 'allLeftOutMessage'), 'no CSV line and no message about lines left out');
check(!method_exists(\SDS\Controllers\ReportController::class, 'countOrderHistoryLines'), 'nothing counts the lines left out');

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

echo "\nPartial and reversed lines left out\n";
$partial = [   // one packaging order line shipped in two partial shipments
    $cms(21, '1GP', null, '2026-11-02 10:00:00', 1, 'PO1', 4.0),
    $cms(21, '1GP', null, '2026-11-06 10:00:00', 1, 'PO1', 4.0),
];
$reversed = [  // a fee line and its reversal on the same order line
    ['GLGroupName' => 'Services'] + $cms(22, 'CC FEE', null, '2026-11-03 10:00:00', 1, 'PO1', 25.0),
    ['GLGroupName' => 'Services'] + $cms(22, 'CC FEE', null, '2026-11-07 10:00:00', -1, 'PO1', 25.0),
];
[$keptP, $outP] = F::split(array_merge($all, $partial, $reversed), [], []);
check(count($outP) === 5, 'ticked: both rows of the partial pail line and both rows of the reversed fee are left out, with pail line 13', count($outP));
check(array_column($net->invoke(null, $keptP), 'item_code') === ['R1055-84', 'CUSTINK-1'], 'the kept lines are the same as before');

echo "\nReportController::orderHistory()\n";
$rp = $src('src/Controllers/ReportController.php');
$oh = fn_body($rp, 'public function orderHistory()');
check(str_contains($oh, 'inv_gl.Description AS GLGroupName') && str_contains($oh, 'LEFT JOIN CMS.dbo.GLGroup inv_gl ON inv_gl.GLGroup = inv_item.GLGroup'), 'the inventory item\'s GL group (LEFT JOIN: items without a group stay)');
check(before($oh, '$excludeNoSds = OrderHistoryFilter::excludeRequested($_POST);', '$rows = $cms->fetchAll('), 'the box is read from the form');
check(before($oh, 'if ($excludeNoSds && !empty($rows)) {', '[$rows] = OrderHistoryFilter::split($rows, $bases, $itemBases);')
    && substr_count($oh, 'OrderHistoryFilter::split(') === 1, 'rows are left out only while the box is ticked (unticked: as before)');
check(str_contains($oh, '$bases = NoSdsItems::bases($db);') && str_contains($oh, '$itemBases = $bases === [] ? [] : NoSdsItems::itemBases($db, OrderHistoryFilter::codesOf($rows));'),
    'marked items: NoSdsItems::bases() (flag + list), looked up as auto-send does (itemBases())');
check(before($oh, '[$rows] = OrderHistoryFilter::split(', '$lines = self::netOrderHistoryLines($rows);'), 'left out before netting');
check(str_contains($oh, 'if ($excludeNoSds && !empty($rows)) {')
    && before($oh, '[$rows] = OrderHistoryFilter::split($rows, $bases, $itemBases);', "if (empty(\$rows)) {\n            \$_SESSION['_flash']['error'] = 'No records match the selected customer and date range.';\n            redirect('/reports');")
    && before($oh, "if (empty(\$rows)) {", 'header(\'Content-Type: text/csv')
    && substr_count($oh, 'No records match the selected customer and date range.') === 1,
    'every row left out: the usual "No records match" message, no file');
check(str_contains($oh, "        fputcsv(\$output, ['Order History Report'], escape: '\\\\');\n        fputcsv(\$output, ['Customer:', \$customerValue], escape: '\\\\');\n        fputcsv(\$output, ['Date Range:', \$dateFrom . ' to ' . \$dateTo], escape: '\\\\');\n        fputcsv(\$output, ['Generated:', date('m/d/Y H:i')], escape: '\\\\');\n        fputcsv(\$output, [], escape: '\\\\');\n        fputcsv(\$output, ['Ship Date',"),
    'the CSV header lines are the ones from before the box');
check(!str_contains($oh, 'csvHeaderLine') && !str_contains($oh, 'allLeftOutMessage') && !str_contains($oh, '$leftOut') && !preg_match('/lines? left out|Excluded \\(|\'Included\'/', $oh),
    'nothing in the report about lines left out');
check(substr_count($oh, "\$_SESSION['_flash']['error'] =") === 4 && substr_count($oh, 'fputcsv(') === 7 && !str_contains($oh, 'OrderHistoryFilter::LABEL'),
    'no other message or CSV line: the four messages (permission, customer and dates, CMS query, no records), the six header lines and the data rows; the box is not named',
    [substr_count($oh, "\$_SESSION['_flash']['error'] ="), substr_count($oh, 'fputcsv(')]);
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
check(str_contains($ops, '- **The CSV** does not mention them') && !str_contains($ops, 'Excluded (N lines left out)'), 'docs/operations.md: the CSV does not mention them');
check(!str_contains($ops, 'The Order History report still lists every shipped line'), 'docs/operations.md: the old sentence is gone');
$cl = $src('docs/post-update-checklist.md');
$x = substr($cl, (int) strpos($cl, '### 3.8x '), (int) strpos($cl, '### 3.9 Finish') - (int) strpos($cl, '### 3.8x '));
check(str_contains($x, 'Order History (CSV)') && str_contains($x, 'the CSV says nothing about them') && !str_contains($x, 'lines left out') && !str_contains($x, '"Included"'), 'checklist 3.8x: try the box');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
