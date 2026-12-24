<?php
/**
 * DB-free checks for the one "Hazard & Precautionary Statements" field of
 * label templates (owner, 2026-12-15: "Shouldn't it just be one field?";
 * side-by-side templates: "One wide block"; existing templates: "Convert
 * all"):
 *
 * a. LabelTemplate::mergeStatementFields(): the four stock templates (exact
 *    rectangles: OL575WR and OL800WX stacked, OL2097WR and OL835 one wide
 *    block), every user template of LabelStatementRulesTest, the hazard
 *    field's font_size carried (not the precautionary field's), one old
 *    field renamed, a Statements field already there, converting twice
 *    (nothing to do), a field inside the rectangle around both (kept; named
 *    by statementFieldsBlockers()), a lot number, net weight or signal word
 *    line that prints into the space the two left (kept), a field touching
 *    it (converted), fields under 1 mm, key order and the JSON written,
 *    numbers kept exactly (x and y never rounded; width and height without
 *    float noise).
 * b. Field types: the palette offers 'statements', not the old two;
 *    legacyFieldTypes() names them.
 * c. Where the rule is used: LabelPDFService::generateFromTemplate() and
 *    LabelTemplateController::edit(); the editor view and JS show and keep
 *    a template's old fields (static checks of the code).
 * d. scripts/convert-label-statement-fields.php: dry run by default,
 *    --apply writes; update.sh (Step 8b) and the installers run it with
 *    --apply.
 *
 * Run:
 *   docker run --rm -v "<repo>:/app" -w /app sds-php:8.4-gd php tests/Services/LabelTemplateStatementsFieldTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Models\LabelTemplate;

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
        echo '       actual: ' . (is_string($actual) ? $actual : json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
    }
}

$merge = static fn(array $tpl): ?array => LabelTemplate::mergeStatementFields($tpl);
$tpl = static fn(string $layout, float $w = 63.5, float $h = 39.6875): array => ['label_width' => (string) $w, 'label_height' => (string) $h, 'field_layout' => $layout];

// ---------------------------------------------------------------------
echo "a. mergeStatementFields()\n";
// The stock label_templates rows (migrations 017-047), as in LabelTopRowTest and LabelStatementRulesTest.
$stock = [
    'OL575WR' => ['label_width' => '95.2500', 'label_height' => '61.9125',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":100,"height":8},"signal_word":{"x":0,"y":9,"width":100,"height":6},"pictograms":{"x":0,"y":15,"width":100,"height":10},"hazard_statements":{"x":0,"y":25,"width":100,"height":30},"precautionary_statements":{"x":0,"y":56,"width":100,"height":30},"net_weight":{"x":70,"y":0,"width":19,"height":8},"supplier_info":{"x":0,"y":87,"width":100,"height":13},"color_block":{"x":90,"y":1,"width":9,"height":12}}'],
    'OL800WX' => ['label_width' => '63.5000', 'label_height' => '39.6875',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":100,"height":10},"signal_word":{"x":0,"y":11,"width":100,"height":6},"pictograms":{"x":0,"y":17,"width":100,"height":11},"hazard_statements":{"x":0,"y":28,"width":100,"height":28},"precautionary_statements":{"x":0,"y":57,"width":100,"height":28},"net_weight":{"x":70,"y":0,"width":19,"height":10},"supplier_info":{"x":0,"y":86,"width":100,"height":14},"color_block":{"x":90,"y":1,"width":9,"height":15}}'],
    'OL2097WR' => ['label_width' => '152.4000', 'label_height' => '50.8000',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":58,"height":12,"font_size":11},"net_weight":{"x":58,"y":0,"width":33,"height":12,"font_size":11},"signal_word":{"x":0,"y":13,"width":30,"height":7},"pictograms":{"x":0,"y":20,"width":30,"height":33},"hazard_statements":{"x":31,"y":13,"width":34,"height":40},"precautionary_statements":{"x":66,"y":13,"width":34,"height":40},"prop65_warning":{"x":0,"y":54,"width":100,"height":24},"supplier_info":{"x":0,"y":79,"width":100,"height":12},"color_block":{"x":92,"y":0,"width":7,"height":12}}'],
    'OL835' => ['label_width' => '152.4000', 'label_height' => '38.1000',
        'field_layout' => '{"lot_item_code":{"x":0,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"net_weight":{"x":25,"y":0,"width":25,"height":14,"font_size":7,"bold":true},"supplier_info":{"x":58,"y":0,"width":42,"height":14,"font_size":6,"align":"R","divider_top":false},"signal_word":{"x":0,"y":15,"width":22,"height":8},"pictograms":{"x":0,"y":23,"width":22,"height":35},"hazard_statements":{"x":23,"y":15,"width":38,"height":43},"precautionary_statements":{"x":62,"y":15,"width":38,"height":43},"prop65_warning":{"x":0,"y":59,"width":100,"height":22},"color_block":{"x":50,"y":0,"width":7,"height":14}}'],
];
$stockWant = [
    'OL575WR'  => ['x' => 0, 'y' => 25, 'width' => 100, 'height' => 61],
    'OL800WX'  => ['x' => 0, 'y' => 28, 'width' => 100, 'height' => 57],
    'OL2097WR' => ['x' => 31, 'y' => 13, 'width' => 69, 'height' => 40],
    'OL835'    => ['x' => 23, 'y' => 15, 'width' => 77, 'height' => 43],
];
$rulesSrc = (string) file_get_contents($basePath . '/tests/Services/LabelStatementRulesTest.php');
foreach ($stock as $name => $t) {
    $out = $merge($t);
    $before = LabelTemplate::decodeLayout($t);
    $others = array_diff_key($before, ['hazard_statements' => 1, 'precautionary_statements' => 1]);
    check($out !== null && $out['statements'] === $stockWant[$name] && array_diff_key($out, ['statements' => 1]) === $others && str_contains($rulesSrc, $t['field_layout']),
        "{$name}: one Statements field " . json_encode($stockWant[$name]) . ' (stacked: top of the hazard field to the bottom of the precautionary field; side by side: one wide block); every other field unchanged', $out['statements'] ?? $out);
}
$out = $merge($stock['OL575WR']);
check(array_keys($out) === ['lot_item_code', 'signal_word', 'pictograms', 'statements', 'net_weight', 'supplier_info', 'color_block']
    && json_encode($out) === '{"lot_item_code":{"x":0,"y":0,"width":100,"height":8},"signal_word":{"x":0,"y":9,"width":100,"height":6},"pictograms":{"x":0,"y":15,"width":100,"height":10},"statements":{"x":0,"y":25,"width":100,"height":61},"net_weight":{"x":70,"y":0,"width":19,"height":8},"supplier_info":{"x":0,"y":87,"width":100,"height":13},"color_block":{"x":90,"y":1,"width":9,"height":12}}',
    'OL575WR: the Statements field takes the hazard field\'s place in the layout; the JSON written (whole numbers stay whole)', json_encode($out));
check($merge($stock['OL2097WR'])['statements'] === $stockWant['OL2097WR'] && !isset($merge($stock['OL2097WR'])['statements']['font_size']),
    'OL2097WR: no font_size on the Statements field (the hazard field has none: the template default, 7 pt, as before)');
check($merge(['label_width' => '95.25', 'label_height' => '61.9125', 'field_layout' => json_decode($stock['OL575WR']['field_layout'], true)])['statements'] === $stockWant['OL575WR'],
    'a layout given as an array (decodeLayout()) converts the same');

// The user templates of LabelStatementRulesTest: converted (the rectangle) or kept (null, and what is in the way).
$user = ['label_width' => '63.5000', 'label_height' => '39.6875'];
$users = [
    'SIDE'        => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":49,"height":70},"precautionary_statements":{"x":51,"y":12,"width":49,"height":70},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}',
                      ['x' => 0, 'y' => 12, 'width' => 100, 'height' => 70]],
    'COLUMNS'     => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":40,"height":70},"pictograms":{"x":41,"y":12,"width":18,"height":70},"precautionary_statements":{"x":60,"y":12,"width":40,"height":70},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}',
                      ['pictograms']],
    'ONLYH'       => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":12,"width":100,"height":72},"supplier_info":{"x":0,"y":86,"width":100,"height":14}}',
                      ['x' => 0, 'y' => 12, 'width' => 100, 'height' => 72]],
    'ONLYP'       => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"precautionary_statements":{"x":0,"y":12,"width":100,"height":72}}',
                      ['x' => 0, 'y' => 12, 'width' => 100, 'height' => 72]],
    'REVERSED'    => [$user, '{"precautionary_statements":{"x":0,"y":12,"width":100,"height":35},"hazard_statements":{"x":0,"y":50,"width":100,"height":35}}',
                      ['x' => 0, 'y' => 12, 'width' => 100, 'height' => 73]],
    'REVERSEDGAP' => [$user, '{"precautionary_statements":{"x":0,"y":12,"width":100,"height":33},"pictograms":{"x":0,"y":46,"width":100,"height":6},"hazard_statements":{"x":0,"y":53,"width":100,"height":33}}',
                      ['pictograms']],
    'OVERLAP'     => [$user, '{"hazard_statements":{"x":0,"y":10,"width":100,"height":50},"precautionary_statements":{"x":0,"y":40,"width":100,"height":50}}',
                      ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 80]],
    'OVERLAPGAP'  => [$user, '{"hazard_statements":{"x":0,"y":10,"width":100,"height":50},"precautionary_statements":{"x":0,"y":40,"width":80,"height":50},"pictograms":{"x":82,"y":62,"width":18,"height":28}}',
                      ['pictograms']],
    'TINY'        => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"hazard_statements":{"x":0,"y":20,"width":60,"height":15},"pictograms":{"x":0,"y":37,"width":60,"height":16},"precautionary_statements":{"x":0,"y":55,"width":60,"height":15}}',
                      ['pictograms']],
    'MICRO'       => [$user, '{"hazard_statements":{"x":0,"y":20,"width":40,"height":7},"pictograms":{"x":0,"y":30,"width":40,"height":17},"precautionary_statements":{"x":0,"y":50,"width":40,"height":7}}',
                      ['pictograms']],
    'FONT9'       => [$user, '{"hazard_statements":{"x":0,"y":0,"width":100,"height":45,"font_size":9},"precautionary_statements":{"x":0,"y":50,"width":100,"height":45,"font_size":6}}',
                      ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 95, 'font_size' => 9]],
    'STMTOLD'     => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"statements":{"x":0,"y":12,"width":100,"height":60,"font_size":8},"hazard_statements":{"x":0,"y":75,"width":100,"height":25}}',
                      []],
    'STMTTINY'    => [$user, '{"signal_word":{"x":0,"y":0,"width":100,"height":10},"statements":{"x":50,"y":45,"width":1,"height":2},"hazard_statements":{"x":0,"y":12,"width":100,"height":35},"precautionary_statements":{"x":0,"y":50,"width":100,"height":35}}',
                      ['x' => 0, 'y' => 12, 'width' => 100, 'height' => 73]],
    'EDGE'        => [['label_width' => '101.6000', 'label_height' => '50.8000'], '{"hazard_statements":{"x":26,"y":11,"width":60.25,"height":16.4}}',
                      ['x' => 26, 'y' => 11, 'width' => 60.25, 'height' => 16.4]],
    'LOTCORNER'   => [['label_width' => '101.6000', 'label_height' => '50.8000'], '{"lot_item_code":{"x":0,"y":0,"width":20,"height":12},"hazard_statements":{"x":40,"y":0,"width":60,"height":30},"precautionary_statements":{"x":20,"y":40,"width":80,"height":30}}',
                      ['lot_item_code']],
    'NWLEFT'      => [['label_width' => '101.6000', 'label_height' => '50.8000'], '{"hazard_statements":{"x":0,"y":0,"width":40,"height":30},"net_weight":{"x":80,"y":0,"width":10,"height":12},"precautionary_statements":{"x":0,"y":40,"width":80,"height":30}}',
                      ['net_weight']],
    'SIGNALNARROW' => [$user, '{"signal_word":{"x":14,"y":48,"width":6,"height":8},"hazard_statements":{"x":20,"y":12,"width":30,"height":35},"precautionary_statements":{"x":20,"y":57,"width":30,"height":30}}',
                      ['signal_word']],
];
$userBad = [];
foreach ($users as $name => [$size, $layout, $want]) {
    $t = $size + ['field_layout' => $layout];
    $out = $merge($t);
    $blockers = LabelTemplate::statementFieldsBlockers($t);
    $ok = str_contains($rulesSrc, $layout);
    if (isset($want['x'])) {
        $ok = $ok && $out !== null && $out['statements'] === $want && !isset($out['hazard_statements']) && !isset($out['precautionary_statements']) && $blockers === [] && $merge($size + ['field_layout' => json_encode($out)]) === null;
    } else {
        $ok = $ok && $out === null && $blockers === $want;
    }
    if (!$ok) {
        $userBad[$name] = ['statements' => $out['statements'] ?? $out, 'blockers' => $blockers];
    }
}
check($userBad === [], 'the user templates of LabelStatementRulesTest: SIDE one wide field, REVERSED / OVERLAP the rectangle around both, ONLYH / ONLYP / EDGE the one field renamed, FONT9 at the hazard field\'s 9 pt; '
    . 'STMTTINY the rectangle around both (its Statements field under 1 mm replaced); COLUMNS, REVERSEDGAP, OVERLAPGAP, TINY, MICRO kept (the pictograms lie between); '
    . 'LOTCORNER, NWLEFT, SIGNALNARROW kept (the lot number, net weight, signal word print into the space between); STMTOLD nothing to do', $userBad);
$out = $merge($user + ['field_layout' => $users['REVERSED'][1]]);
check(array_keys($out) === ['statements'], 'the precautionary field above the hazard field: one Statements field (at the hazard field\'s place)', $out);
$out = $merge($user + ['field_layout' => $users['ONLYP'][1]]);
check(array_keys($out) === ['signal_word', 'statements'], 'one old field: renamed in its place', array_keys($out));

// font_size: the hazard field's, never the precautionary field's.
$h = static fn(array $extra = []): array => ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 30] + $extra;
$p = static fn(array $extra = []): array => ['x' => 0, 'y' => 50, 'width' => 100, 'height' => 30] + $extra;
$two = static fn(array $hp, array $pp, array $more = []): array => $tpl(json_encode(['hazard_statements' => $hp, 'precautionary_statements' => $pp] + $more));
check($merge($two($h(['font_size' => 8.5]), $p(['font_size' => 6])))['statements'] === ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 60, 'font_size' => 8.5],
    'font_size: the hazard field\'s (8.5) carried, the precautionary field\'s (6) not');
check($merge($two($h(), $p(['font_size' => 9])))['statements'] === ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 60],
    'font_size: none on the hazard field: none on the Statements field (the template default, as the area printed before), even when the precautionary field has one');
check($merge($two($h(['font_size' => 0, 'bold' => true, 'align' => 'R']), $p()))['statements'] === ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 60],
    'font_size 0 (the template default) not carried; no other properties carried');
check($merge($tpl(json_encode(['signal_word' => ['x' => 0, 'y' => 0, 'width' => 100, 'height' => 10], 'precautionary_statements' => $p(['font_size' => 6.5, 'bold' => true])])))['statements']
    === ['x' => 0, 'y' => 50, 'width' => 100, 'height' => 30, 'font_size' => 6.5], 'one old field renamed: its rectangle and font_size');

// Fields under 1 mm do not count (the renderer skips them).
$tiny = ['x' => 0, 'y' => 20, 'width' => 1, 'height' => 30];   // 0.615 mm wide on a 63.5 mm label
$out = $merge($two($tiny, $p(['font_size' => 7.5])));
check($out !== null && array_keys($out) === ['statements'] && $out['statements'] === ['x' => 0, 'y' => 50, 'width' => 100, 'height' => 30, 'font_size' => 7.5],
    'a hazard field under 1 mm wide and a precautionary field: the precautionary field renamed, the small one dropped', $out);
check($merge($two($h(), ['x' => 0, 'y' => 50, 'width' => 100, 'height' => 2])) === ['statements' => ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 30]],
    'a precautionary field under 1 mm high (2% of 37.7 mm): the hazard field renamed, the small one dropped');
check($merge(['label_width' => '1.9'] + $two($h(), $p())) === null && $merge($two($tiny, ['x' => 0, 'y' => 50, 'width' => 1, 'height' => 30])) === null,
    'neither old field 1 mm x 1 mm (a label too small; two thin fields): nothing to do');
check($merge($tpl('{"signal_word":{"x":0,"y":0,"width":100,"height":10}}')) === null && $merge($tpl('not json')) === null && $merge($tpl('{}')) === null
    && $merge(['field_layout' => null]) === null && $merge($tpl('{"hazard_statements":{"x":0,"y":20,"width":"wide","height":30}}')) === null,
    'no old fields, a layout that is not JSON, an empty layout, a field without numeric width: nothing to do');

// A Statements field already there.
$conv = $tpl(json_encode(['statements' => ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 60], 'hazard_statements' => $h(), 'precautionary_statements' => $p()]));
check($merge($conv) === null && LabelTemplate::statementFieldsBlockers($conv) === [], 'a Statements field already there: nothing to do (the old fields are left; they do not print)');
$out = $merge($tpl(json_encode(['statements' => ['x' => 0, 'y' => 10, 'width' => 1, 'height' => 60], 'hazard_statements' => $h(), 'precautionary_statements' => $p()])));
check($out === ['statements' => ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 60]], 'a Statements field under 1 mm: the old fields converted in its place', $out);

// Idempotent: converting the result again changes nothing.
$again = [];
foreach (array_merge(array_values($stock), array_map(static fn(array $u): array => $u[0] + ['field_layout' => $u[1]], array_values($users))) as $i => $t) {
    $once = $merge($t);
    if ($once !== null && $merge(['field_layout' => json_encode($once)] + $t) !== null) {
        $again[] = $i;
    }
}
check($again === [], 'converting twice: the second time has nothing to do (every stock and user template)', $again);

// Another field inside the rectangle around both: kept; touching it: converted.
$between = $two($h(), $p(), ['pictograms' => ['x' => 0, 'y' => 45, 'width' => 100, 'height' => 10]]);
check($merge($between) === null && LabelTemplate::statementFieldsBlockers($between) === ['pictograms'], 'a field overlapping the rectangle around both: kept, and named', LabelTemplate::statementFieldsBlockers($between));
$sideGap = $tpl(json_encode(['hazard_statements' => ['x' => 0, 'y' => 20, 'width' => 49, 'height' => 60], 'color_block' => ['x' => 49.2, 'y' => 30, 'width' => 0.5, 'height' => 5],
    'precautionary_statements' => ['x' => 51, 'y' => 20, 'width' => 49, 'height' => 60], 'signal_word' => ['x' => 40, 'y' => 75, 'width' => 20, 'height' => 10]]));
check($merge($sideGap) === null && LabelTemplate::statementFieldsBlockers($sideGap) === ['color_block', 'signal_word'],
    'fields in the gap between the columns (one under 1 mm, too small to print) or over the corner: kept; each named, in layout order', LabelTemplate::statementFieldsBlockers($sideGap));
$touch = $two($h(), $p(), ['pictograms' => ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 10], 'supplier_info' => ['x' => 0, 'y' => 80, 'width' => 100, 'height' => 20],
    'net_weight' => ['x' => 100, 'y' => 20, 'width' => 10, 'height' => 60], 'color_block' => ['x' => 0, 'y' => 45, 'width' => 100, 'height' => 0], 'prop65_warning' => ['x' => 0, 'y' => 45]]);
$out = $merge($touch);
check($out !== null && $out['statements'] === ['x' => 0, 'y' => 20, 'width' => 100, 'height' => 60] && array_keys($out) === ['statements', 'pictograms', 'supplier_info', 'net_weight', 'color_block', 'prop65_warning'],
    'fields touching the rectangle (above, below, beside), one with no area and one without a size: converted; they stay', $out);
$out = $merge($tpl(json_encode(['hazard_statements' => ['x' => 0, 'y' => 12.5, 'width' => 100, 'height' => 30.25], 'precautionary_statements' => ['x' => 0.5, 'y' => 43, 'width' => 99.5, 'height' => 40.125]])));
check($out['statements'] === ['x' => 0, 'y' => 12.5, 'width' => 100, 'height' => 70.625] && json_encode($out) === '{"statements":{"x":0,"y":12.5,"width":100,"height":70.625}}',
    'fractions kept exactly (12.5, 70.625)', $out);
$out = $merge($tpl(json_encode(['hazard_statements' => ['x' => 0.1, 'y' => 0.2, 'width' => 0.7, 'height' => 0.1 + 0.2], 'precautionary_statements' => ['x' => 0.1, 'y' => 0.5, 'width' => 0.7, 'height' => 0.3]]), 2000, 2000));
check($out['statements'] === ['x' => 0.1, 'y' => 0.2, 'width' => 0.7, 'height' => 0.6], 'float noise in the width and height removed (0.6000000000000001 is 0.6)', $out);
// More than 4 decimals (verifier, 2026-12-15): x and y are the fields' own
// values, not rounded, so a field touching the hazard field does not end up
// under the Statements field (net_weight here ends where the hazard field
// starts; at 4.2236 the field overlapped it and the net weight printed over
// the statements). Width and height keep every decimal; PHP 8.1 and 8.4
// give the same numbers (their round() differs for 31.05815 to 4 places).
$fine = ['label_width' => '63.5', 'label_height' => '39.6875', 'field_layout' => '{"precautionary_statements":{"x":39.63361999999999,"y":23.730755,"width":35.41,"height":13.335,"font_size":6},'
    . '"signal_word":{"x":4.22362,"y":37.065754999999996,"width":70.82,"height":5,"font_size":7},"lot_item_code":{"x":0,"y":38.065754999999996,"width":100,"height":61.934245000000004},'
    . '"net_weight":{"x":0,"y":23.730755,"width":4.22362,"height":13.334999999999997},"hazard_statements":{"x":4.22362,"y":23.730755,"width":35.41,"height":13.335}}'];
$out = $merge($fine);
$nw = LabelTemplate::decodeLayout($fine)['net_weight'];
check(($out['statements'] ?? null) === ['x' => 4.22362, 'y' => 23.730755, 'width' => 70.82, 'height' => 13.335] && $out['statements']['x'] >= $nw['x'] + $nw['width']
    && $out['net_weight'] === $nw && $merge(['field_layout' => json_encode($out)] + $fine) === null,
    'fields with 5 or more decimals: x and y kept exactly (4.22362, not 4.2236), so the net weight field touching the hazard field stays clear of the Statements field', $out['statements'] ?? $out);
$out = $merge($tpl('{"hazard_statements":{"x":23.1523,"y":9.28157,"width":18.219,"height":8.02},"precautionary_statements":{"x":25.54788,"y":25.60157,"width":44.14709,"height":14.73815,"font_size":11}}'));
check(($out['statements'] ?? null) === ['x' => 23.1523, 'y' => 9.28157, 'width' => 46.54267, 'height' => 31.05815],
    'width and height keep every decimal (46.54267, 31.05815), the same on PHP ' . PHP_VERSION . ' as on the other engine (no rounding to 4 places)', $out['statements'] ?? $out);

// Lines that print past their own field (review 2026-12-15): merged, the
// Statements field filled empty space a too-long lot number or net weight
// ran into, and printed over it. Their row (full width; they also draw a
// line under it across the label) or a signal word's 12 mm reach must not
// meet the part of the rectangle neither old field covered.
$wide = static fn(string $layout): array => ['label_width' => '101.6', 'label_height' => '50.8', 'field_layout' => $layout];
$reachCases = [
    // [template, blockers (kept) or the Statements field (converted), what]
    [$wide($users['LOTCORNER'][1]), ['lot_item_code'], 'LOTCORNER: the lot number runs past its field into x 20-40 %, where neither old field was'],
    [$wide($users['NWLEFT'][1]), ['net_weight'], 'NWLEFT: "NET WT:" runs left out of its field into x 40-80 %'],
    [$user + ['field_layout' => $users['SIGNALNARROW'][1]], ['signal_word'], 'SIGNALNARROW: a 3.7 mm signal word field beside the gap between stacked fields (its word prints up to 12 mm wide)'],
    [$wide('{"lot_item_code":{"x":0,"y":0,"width":35,"height":10},"hazard_statements":{"x":40,"y":0,"width":60,"height":30},"precautionary_statements":{"x":40,"y":30,"width":60,"height":40}}'),
        ['x' => 40, 'y' => 0, 'width' => 60, 'height' => 70], 'stacked fields in the lot row, nothing left empty between them: converted'],
    [$wide('{"lot_item_code":{"x":0,"y":0,"width":100,"height":10},"net_weight":{"x":70,"y":0,"width":20,"height":10},"hazard_statements":{"x":0,"y":10,"width":49,"height":40},"precautionary_statements":{"x":51,"y":10,"width":49,"height":40}}'),
        ['x' => 0, 'y' => 10, 'width' => 100, 'height' => 40], 'side by side right under the lot / net weight row (touching its line): converted'],
    [$user + ['field_layout' => '{"signal_word":{"x":0,"y":48,"width":20,"height":8},"hazard_statements":{"x":20,"y":12,"width":30,"height":35},"precautionary_statements":{"x":20,"y":57,"width":30,"height":30}}'],
        ['x' => 20, 'y' => 12, 'width' => 30, 'height' => 75], 'a 12.3 mm signal word field beside the gap (its word fits): converted'],
    [$wide('{"hazard_statements":{"x":0,"y":20,"width":40,"height":30},"lot_item_code":{"x":60,"y":0,"width":40,"height":12},"precautionary_statements":{"x":0,"y":50,"width":80,"height":30}}'),
        ['x' => 0, 'y' => 20, 'width' => 80, 'height' => 60], 'a lot row wholly above the rectangle: converted'],
    // Below the field: a line too tall for its field (6 pt needs 2.54 mm) prints below it; a signal word up to a fifth of its height lower.
    [$wide('{"net_weight":{"x":40,"y":10,"width":20,"height":4},"hazard_statements":{"x":0,"y":14,"width":38,"height":40},"precautionary_statements":{"x":40,"y":24,"width":60,"height":40}}'),
        ['net_weight'], 'a 1.95 mm net weight field touching the rectangle from above, the space below it empty: kept (its 6 pt line prints 0.6 mm lower)'],
    [$wide('{"net_weight":{"x":40,"y":8,"width":20,"height":6},"hazard_statements":{"x":0,"y":14,"width":38,"height":40},"precautionary_statements":{"x":40,"y":24,"width":60,"height":40}}'),
        ['x' => 0, 'y' => 14, 'width' => 100, 'height' => 50], 'the same with a 2.9 mm net weight field (its line fits): converted'],
    [['label_width' => '38.1', 'label_height' => '38.1', 'field_layout' => '{"net_weight":{"x":35.572,"y":2.72,"width":33.319,"height":5.244},"hazard_statements":{"x":35.572,"y":10.365,"width":15.543,"height":32.049},'
        . '"precautionary_statements":{"x":53.348,"y":7.964,"width":15.543,"height":34.504},"color_block":{"x":27.754,"y":62.057,"width":23.367,"height":13.583},"supplier_info":{"x":35.572,"y":42.468,"width":33.319,"height":6.89}}'],
        ['net_weight'], 'random layout R127 (a 1.9 mm net weight field right above the space left of the precautionary field; merged, "NET WT:" printed over the "See SDS" note): kept'],
    [$user + ['field_layout' => '{"signal_word":{"x":0,"y":22,"width":30,"height":8},"hazard_statements":{"x":35,"y":30,"width":30,"height":30},"precautionary_statements":{"x":0,"y":60,"width":65,"height":30}}'],
        ['signal_word'], 'a 3 mm signal word field touching the rectangle from above, the space below it empty: kept (its word prints up to 0.6 mm lower)'],
    [$user + ['field_layout' => '{"signal_word":{"x":0,"y":18,"width":30,"height":8},"hazard_statements":{"x":35,"y":30,"width":30,"height":30},"precautionary_statements":{"x":0,"y":60,"width":65,"height":30}}'],
        ['x' => 0, 'y' => 30, 'width' => 65, 'height' => 60], 'the same signal word field 1.5 mm higher: converted'],
];
$reachBad = [];
foreach ($reachCases as $i => [$t, $want, $what]) {
    $out = $merge($t);
    $blockers = LabelTemplate::statementFieldsBlockers($t);
    $ok = isset($want['x']) ? ($out['statements'] ?? null) === $want && $blockers === [] : $out === null && $blockers === $want;
    if (!$ok) {
        $reachBad[$what] = ['statements' => $out['statements'] ?? $out, 'blockers' => $blockers];
    }
}
check($reachBad === [], 'a lot number, net weight or signal word that prints past its field (beside it, or below it) into the space the two old fields left: kept, and named; in their row with nothing left empty, '
    . 'touching it, a signal word field wide enough, or fields tall enough for their line: converted', $reachBad);
$pdf = new \TCPDF();
$pdf->SetFont('helvetica', 'B', 6);
$warnW = $pdf->GetStringWidth('WARNING');
check($warnW > 10 && $warnW <= LabelTemplate::SIGNAL_WORD_REACH_MM && $pdf->GetStringWidth('DANGER') < $warnW,
    sprintf('SIGNAL_WORD_REACH_MM (%.1f mm) covers "WARNING" at the 6 pt floor (%.2f mm), the wider word', LabelTemplate::SIGNAL_WORD_REACH_MM, $warnW));

// ---------------------------------------------------------------------
echo "\nb. Field types\n";
$types = LabelTemplate::fieldTypes();
check(($types['statements'] ?? null) === 'Hazard & Precautionary Statements' && !isset($types['hazard_statements']) && !isset($types['precautionary_statements']),
    'fieldTypes() (the palette): "Hazard & Precautionary Statements" (statements), not the two old fields', $types);
check(LabelTemplate::legacyFieldTypes() === ['hazard_statements' => 'Hazard Statements (old)', 'precautionary_statements' => 'Precautionary Statements (old)']
    && array_intersect_key($types, LabelTemplate::legacyFieldTypes()) === [],
    'legacyFieldTypes(): "Hazard Statements (old)", "Precautionary Statements (old)"', LabelTemplate::legacyFieldTypes());
check(array_keys($types) === ['lot_item_code', 'pictograms', 'signal_word', 'statements', 'net_weight', 'prop65_warning', 'supplier_info', 'private_label_item', 'color_block'],
    'the palette keeps its other fields and order, Statements where the hazard field was (Private Label Item: 2026-12-24)', array_keys($types));

// ---------------------------------------------------------------------
echo "\nc. Where the rule is used\n";
$src = static fn(string $path): string => (string) file_get_contents($basePath . '/' . $path);
$methodSrc = static function (string $class, string $method): string {
    $m = new ReflectionMethod($class, $method);
    $lines = file((string) $m->getFileName());
    return implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
};
$svc = $src('src/Services/LabelPDFService.php');
check(str_contains($methodSrc(\SDS\Services\LabelPDFService::class, 'generateFromTemplate'), '$layout = LabelTemplate::mergeStatementFields($template) ?? LabelTemplate::decodeLayout($template);')
    && !str_contains($svc, 'stackedFrame'),
    'LabelPDFService::generateFromTemplate() prints the converted layout (a template not yet converted in the database prints one field); the interim stacked-frame rule is gone');
$frames = $methodSrc(\SDS\Services\LabelPDFService::class, 'templateStatementFrames');
check(str_contains($frames, "\$layout['statements']") && str_contains($frames, "['hazard_statements', 'precautionary_statements']")
    && str_contains($methodSrc(\SDS\Services\LabelPDFService::class, 'renderTemplateLabel'), "case 'statements':"),
    'the renderer: a Statements field is the area, else the old fields; the field loop draws it at the Statements field');
$edit = $methodSrc(\SDS\Controllers\LabelTemplateController::class, 'edit');
check((bool) preg_match('/\$merged = LabelTemplate::mergeStatementFields\(\$template\);\s*if \(\$merged !== null\) \{\s*\$template\[\'field_layout\'\] = json_encode\(\$merged\);/', $edit)
    && strpos($edit, 'mergeStatementFields') < strpos($edit, "view('label-templates/edit'"),
    'LabelTemplateController::edit() opens the converted layout (saving stores it)');
$view = $src('src/Views/label-templates/edit.php');
check(str_contains($view, 'foreach (\SDS\Models\LabelTemplate::fieldTypes() as $key => $label)') && !str_contains($view, 'legacyFieldTypes() as')
    && str_contains($view, 'var legacyFieldTypes = <?= json_encode(\SDS\Models\LabelTemplate::legacyFieldTypes()) ?>;')
    && str_contains($view, "new LabelTemplateEditor('labelCanvas', 'fieldLayoutInput', 'fieldPalette', initialLayout, fieldTypes, legacyFieldTypes)"),
    'editor view: the palette lists fieldTypes() only; the old field names go to the editor script');
check(str_contains($view, '<script src="/js/label-template-editor.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . \'/public/js/label-template-editor.js\') ?>"></script>')
    && is_file(dirname($basePath . '/src/Views/label-templates', 3) . '/public/js/label-template-editor.js'),
    'editor view: the script URL carries the file\'s time, so after an update a browser does not keep an old copy (one that drops a kept template\'s old fields when saving)');
check(str_contains($view, 'Hazard and precautionary statements print together in the Hazard &amp; Precautionary Statements field.'), 'editor view: the one-line hint');
$js = $src('public/js/label-template-editor.js');
check(str_contains($js, 'function LabelTemplateEditor(canvasId, hiddenInputId, paletteId, initialLayout, fieldTypes, legacyFieldTypes)')
    && str_contains($js, '[fieldTypes, legacyFieldTypes || {}].forEach') && str_contains($js, 'if (initialLayout.hasOwnProperty(key) && this.fieldNames[key])')
    && str_contains($js, 'if (!type || !this.fieldTypes[type]) return;') && str_contains($js, 'var displayText = this.fieldNames[type] || type;')
    && str_contains($js, "item.classList.toggle('placed', !!self.fields[type]);") && str_contains($js, 'if (self.fields[type]) return; // Already placed'),
    'editor script: a layout\'s old fields load (shown by their "(old)" names, kept when saved); a drop adds palette types only; a placed type stays greyed out in the palette');

// ---------------------------------------------------------------------
echo "\nd. The script, update.sh and the installers\n";
$script = $basePath . '/scripts/convert-label-statement-fields.php';
$ss = is_file($script) ? $src('scripts/convert-label-statement-fields.php') : '';
check($ss !== '' && str_contains($ss, "\$apply = in_array('--apply', \$args, true);") && str_contains($ss, 'LabelTemplate::mergeStatementFields($t)')
    && (bool) preg_match('/if \(\$apply\) \{\s*try \{\s*\$db->update\(\'label_templates\', \[\'field_layout\' => json_encode\(\$layout\)\]/', $ss)
    && str_contains($ss, 'kept two fields: ') && str_contains($ss, ': nothing to do') && str_contains($ss, ': converted'),
    'scripts/convert-label-statement-fields.php: dry run unless --apply; writes field_layout only with --apply; one line per template');
$php = escapeshellarg(PHP_BINARY);
exec($php . ' ' . escapeshellarg($script) . ' --help 2>&1', $help, $rcHelp);
exec($php . ' ' . escapeshellarg($script) . ' --aply 2>&1', $bad, $rcBad);
check($rcHelp === 0 && str_contains(implode("\n", $help), '--apply') && $rcBad === 2 && str_contains(implode("\n", $bad), 'Unknown option: --aply'),
    'the script: --help prints its usage; a mistyped option stops it (exit 2) before it touches the database', [$rcHelp, $rcBad, $bad]);
$update = $src('update.sh');
$step8b = strpos($update, '# Step 8b: One statements field on label templates');
$call = strpos($update, 'php "$INSTALL_DIR/scripts/convert-label-statement-fields.php" --apply');
check($step8b !== false && $call !== false && $call > $step8b && $call > strpos($update, 'scripts/register-backups.php') && $call < strpos($update, '# Step 9: Fix file permissions')
    && str_contains($update, 'print_warn "Label template conversion failed (the update continues). Fix the error above, then run: sudo -u www-data php $INSTALL_DIR/scripts/convert-label-statement-fields.php --apply"'),
    'update.sh Step 8b (after the migrations and seed data, before Step 9) runs it with --apply; a failure is a warning, the update continues, and the hint to re-run it says --apply (without it the script only reports)');
foreach (['install.sh', 'install-ubuntu.sh'] as $f) {
    $s = $src($f);
    $c = strpos($s, 'php "$INSTALL_DIR/scripts/convert-label-statement-fields.php" --apply');
    check($c !== false && $c > strpos($s, 'print_success "Database migrations complete."'), "{$f} runs it with --apply after its migrations");
}

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
