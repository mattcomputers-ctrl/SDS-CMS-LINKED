<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
use SDS\Controllers\Prop65LookupController as P65L;
use SDS\Services\Prop65TraceService as P65;

$mode  = $result['mode'] ?? 'empty';
$types = P65::TYPE_LABELS;

/** CAS value linking to a CAS search. */
$casLink = static fn (string $cas): string => $cas === ''
    ? '<span class="text-muted">(no CAS)</span>'
    : '<a href="' . e(P65L::url(['q' => $cas], $shipped)) . '"><code>' . e($cas) . '</code></a>';

/** The SDS column: "Yes" (green) or the reason. */
$sdsCell = static function (array $sds): string {
    if (!empty($sds['named'])) {
        return '<span class="badge badge-success">' . e($sds['text']) . '</span>';
    }
    $cls = str_starts_with($sds['text'], P65::REASON_ERROR) || $sds['text'] === P65::REASON_TRADE_SECRET ? 'text-danger' : 'text-muted';
    return '<span class="badge badge-muted">No</span> <span class="' . $cls . '">' . e($sds['text']) . '</span>';
};

/** Raw material(s) that list a chemical, with how and through which sub-components. */
$sourcesCell = static function (array $sources): string {
    $out = [];
    foreach ($sources as $s) {
        $kind = $s['kind'] === 'auto'
            ? 'auto, ' . P65::formatPct($s['pct_in_rm'] !== null ? (float) $s['pct_in_rm'] : null) . ' in raw material'
            : 'manual' . (!empty($s['override']) ? ', Override' : '') . (!empty($s['legacy']) ? ', name only' : '');
        $badges = (!empty($s['rm_trace']) ? ' <span class="badge badge-muted">trace</span>' : '')
            . (!empty($s['trade_secret']) ? ' <span class="badge badge-error">trade secret</span>' : '')
            . (!empty($s['hidden_chars']) ? ' <span class="badge badge-partial" title="' . e(P65::hiddenNote($s['hidden_chars'], P65::hiddenKind($s)) . '. ' . P65::hiddenFix($s['hidden_chars'])) . '">'
                . ($s['hidden_chars'] === 'list' ? 'list CAS has hidden characters' : 'CAS has hidden characters') . '</span>' : '');
        $via = P65::pathTexts((array) ($s['paths'] ?? []));
        $out[] = '<a href="/raw-materials/' . (int) $s['rm'] . '/edit"><strong>' . e($s['code']) . '</strong></a> '
            . '<span class="text-muted">(' . e($kind) . ')</span>' . $badges
            . ($via !== [] ? '<br><small class="text-muted">via ' . e(implode('; ', $via)) . '</small>' : '');
    }
    return implode('<br>', $out);
};

/** Item code with a link, its type, and the private-label manufacturer. */
$itemCell = static function (array $it) use ($shipped): string {
    $html = '<a href="' . e($it['link']) . '"><strong>' . e($it['code']) . '</strong></a>';
    if ($it['type'] === 'pl') {
        $fromRm = ($it['made_from']['type'] ?? 'fg') === 'rm';   // migration 077: made from a raw material
        $html .= '<br><small class="text-muted">' . e((string) $it['manufacturer']) . ', made from '
            . ($fromRm ? 'raw material <a href="/raw-materials/' : '<a href="/finished-goods/')
            . (int) $it['made_from']['id'] . '/edit">' . e($it['made_from']['code']) . '</a></small>';
    }
    $html .= ' <a href="' . e(P65L::url(['item' => $it['key']], $shipped)) . '" title="All Prop 65 chemicals of this item" style="font-size: 0.8rem;">&#128269;</a>';
    return $html;
};

$aliasesText = static fn (array $it): string => implode(', ', array_map(static fn (array $a): string => $a['code'], $it['aliases']));

/** Chemical name as the SDS prints it: an Override entry's own name, the list name next to it. */
$chemName = static function (array $ch): string {
    $html = e($ch['name']);
    if (!empty($ch['override_named']) && !empty($ch['on_list']) && ($ch['list_name'] ?? '') !== '' && strcasecmp((string) $ch['list_name'], (string) $ch['name']) !== 0) {
        $html .= '<br><small class="text-muted">Override entry; on the Prop 65 list as ' . e((string) $ch['list_name']) . '</small>';
    } elseif (!$ch['on_list'] && $ch['cas'] !== '') {
        $html .= ' <small class="text-muted">(not on the Prop 65 list)</small>';
    }
    if (!empty($ch['also_named'])) {
        $html .= '<br><small class="text-muted">Override entry: ' . e(implode(', ', (array) $ch['also_named'])) . '</small>';
    }
    return $html;
};

$csvUrl = P65L::url(array_filter(['q' => $query, 'item' => $target, 'format' => 'csv'], static fn ($v): bool => $v !== ''), $shipped);
?>

<div style="max-width: 1400px;">
    <form method="GET" action="/prop65-lookup" class="lookup-form" style="margin-bottom: 1rem;" id="p65LookupForm">
        <div class="lookup-search">
            <input type="text" name="q" id="p65q" value="<?= e($query) ?>"
                   placeholder="CAS number, item code, alias / customer code, or raw material code"
                   autofocus autocomplete="off">
            <?php if ($target !== ''): ?>
                <input type="hidden" name="item" id="p65item" value="<?= e($target) ?>">
            <?php endif; ?>
            <button type="submit" class="btn btn-primary">Search</button>
            <?php if ($query !== '' || $target !== ''): ?>
                <a href="/prop65-lookup" class="btn btn-outline">Clear</a>
            <?php endif; ?>
        </div>
        <label class="inline-check" style="margin-top: 0.5rem;">
            <input type="checkbox" name="shipped" value="1" id="p65shipped" <?= $shipped ? 'checked' : '' ?>>
            Shipped in the last <?= (int) $years ?> years
        </label>
    </form>
    <details class="help-details">
    <summary>What is listed, and what the SDS Prop 65 warning column means</summary>
    <p class="text-muted" style="margin-top: 0;">
        A raw material lists a Prop 65 chemical when its edit page shows it: <em>Auto-detected (from composition)</em>
        (any percentage) or a <em>Manual entry</em>. The <strong>SDS Prop 65 warning</strong> column is what the item's SDS
        says today, worked out with the SDS rules from the current formula and raw material data (published or not):
        <em>Yes</em> when the warning names the chemical, otherwise why not.
    </p>
    </details>

<?php if (!empty($noCache)): ?>
    <div class="alert alert-warning">The Prop 65 Lookup result cache (migration 073) is missing, so every search runs all its items through the SDS rules again and can take minutes. Run <code>update.sh</code> to add it.</div>
<?php endif; ?>

<?php if ($mode === 'empty'): ?>
    <p class="text-muted">Type a CAS number (e.g. 1333-86-4) to see every item whose raw materials list it, or an item, alias or raw material code to see its Prop 65 chemicals.</p>

<?php elseif ($mode === 'pending'): ?>
    <div class="alert alert-info">
        <strong>Working&hellip;</strong> The data of some items changed since they were last checked, so they are being run through the SDS rules again:
        <?= (int) $result['pending'] ?> of <?= (int) $result['total'] ?> item(s) still to do. This page reloads itself until it is done.
        <a href="">Continue</a>
    </div>
    <script>setTimeout(function () { window.location.reload(); }, 300);</script>

<?php elseif ($mode === 'none'): ?>
    <div class="alert alert-warning">Nothing found for "<?= e($result['query'] ?? $query) ?>". Try a CAS number, a finished good, resale or private label code, an alias, or a raw material code.</div>

<?php elseif ($mode === 'unresolved'): ?>
    <div class="alert alert-warning">
        <?php if (!empty($result['how'])): ?>"<?= e($query) ?>" is <?= e(implode('; ', $result['how'])) ?>.<br><?php endif; ?>
        <?= e($result['message']) ?>
        <?php if (!empty($result['link'])): ?> <a href="<?= e($result['link']) ?>">Open it</a>.<?php endif; ?>
    </div>

<?php elseif ($mode === 'pick'): ?>
    <p><?= $result['exact'] ? '"' . e($result['query']) . '" matches more than one thing. Pick one:' : 'No exact match for "' . e($result['query']) . '". Did you mean:' ?></p>
    <ul>
        <?php foreach ($result['choices'] as $t => $ch): ?>
            <li><a href="<?= e(P65L::url(['q' => $result['query'], 'item' => $t], $shipped)) ?>"><?= e($ch['label']) ?></a>
                <?php if ($result['exact']): ?><span class="text-muted">(<?= e(implode('; ', $ch['how'])) ?>)</span><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>

<?php elseif ($mode === 'cas'): $c = $result['counts']; ?>
    <h2 style="margin-bottom: 0.25rem;">CAS <?= e($result['cas']) ?></h2>
    <?php if ($result['entry'] !== null): ?>
        <p style="margin-top: 0;">Prop 65 list: <strong><?= e($result['entry']['chemical_name']) ?></strong> &mdash; <?= e($result['entry']['toxicity_type']) ?></p>
    <?php else: ?>
        <div class="alert alert-warning"><?= e($result['cas']) ?> is not on the Prop 65 list. A manual entry with Override ticked on a raw material can still list it.</div>
    <?php endif; ?>
    <p>
        <strong><?= count(array_unique(array_column($result['rawMaterials'], 'rm'))) ?></strong> raw material(s) list it.
        It is in <strong><?= (int) ($c['fg'] + $c['resale'] + $c['pl']) ?></strong> item(s)<?= $shipped ? ' shipped in the last ' . (int) $years . ' years' : '' ?>:
        <?= (int) $c['fg'] ?> finished good(s), <?= (int) $c['resale'] ?> resale item(s), <?= (int) $c['pl'] ?> private label item(s).
        The SDS prints the Prop 65 warning for it on <strong><?= (int) $c['named'] ?></strong><?php if ($c['not_named'] > 0): ?>;
        not on <strong><?= (int) $c['not_named'] ?></strong>
        (<?= e(implode('; ', array_map(static fn ($k, $v): string => $k . ': ' . $v, array_keys($c['reasons']), $c['reasons']))) ?>)<?php endif; ?>.
        <a href="<?= e($csvUrl) ?>" class="btn btn-sm btn-outline" style="margin-left: 0.5rem;">Download CSV</a>
    </p>

    <h3>Raw materials that list it</h3>
    <?php if ($result['rawMaterials'] === []): ?>
        <p class="text-muted">No raw material lists it.</p>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table table-sm">
        <thead><tr><th>Raw Material</th><th>Name</th><th>Listed As</th><th>% in Raw Material</th><th>Trace</th><th>Notes</th></tr></thead>
        <tbody>
        <?php foreach ($result['rawMaterials'] as $rr): $h = $rr['hit']; $auto = $h['kind'] === 'auto'; ?>
            <tr>
                <td><a href="/raw-materials/<?= (int) $rr['rm'] ?>/edit"><strong><?= e($rr['code']) ?></strong></a>
                    <a href="<?= e(P65L::url(['item' => 'rawmaterial:' . $rr['rm']], $shipped)) ?>" title="Its Prop 65 listing and where it is used" style="font-size: 0.8rem;">&#128269;</a></td>
                <td><?= e($rr['name']) ?></td>
                <td><?= $auto ? 'Auto (from composition)' : 'Manual entry' . (!empty($h['is_override']) ? ', Override' : '') . (!empty($h['is_legacy']) ? ', name only' : '') ?>
                    <?php if (!empty($h['hidden_chars'])): ?><br><small class="text-danger"><?= e(P65::hiddenNote($h['hidden_chars'], P65::hiddenKind($h, $auto))) ?>. <?= e(P65::hiddenFix($h['hidden_chars'])) ?></small><?php endif; ?>
                    <?php if (!$auto && empty($h['hidden_chars']) && $h['cas_number'] !== '' && $h['cas_number'] !== $result['cas']): ?><br><small class="text-muted">CAS entered as <?= e($h['cas_number']) ?></small><?php endif; ?>
                    <?php if (!$auto && $h['cas_number'] === ''): ?><br><small class="text-muted">"<?= e($h['display_name']) ?>"</small><?php endif; ?></td>
                <td><?= $auto ? e(P65::formatPct($h['effective_pct'] !== null ? (float) $h['effective_pct'] : null)) : '—' ?></td>
                <td><?= !empty($h['is_trace']) ? '<span class="badge badge-muted">trace</span>' : '—' ?></td>
                <td><?= !empty($h['is_trade_secret']) ? '<span class="badge badge-error" title="Trade secret on the Prop 65 list: blocks SDS publishing">trade secret</span>' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

    <h3>Items<?= $shipped ? ' shipped in the last ' . (int) $years . ' years' : '' ?></h3>
    <?php if ($result['rows'] === []): ?>
        <p class="text-muted">No <?= $shipped ? 'shipped ' : '' ?>item contains a raw material that lists it.</p>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table table-sm">
        <thead><tr><th>Type</th><th>Item</th><th>Description</th><th>Aliases</th><th>Raw Material(s) Listing It</th><th>Conc. in Item</th><th>SDS Prop 65 Warning</th></tr></thead>
        <tbody>
        <?php foreach ($result['rows'] as $row): $it = $row['item']; $ch = $row['chemical']; ?>
            <tr>
                <td><?= e($types[$it['type']]) ?></td>
                <td><?= $itemCell($it) ?></td>
                <td><?= e($it['description']) ?></td>
                <td><small><?= e($aliasesText($it)) ?></small></td>
                <td><?php if ($ch['cas'] === ''): ?><small class="text-muted">name-only entry "<?= e($ch['name']) ?>"</small><br><?php endif; ?><?= $sourcesCell($ch['sources']) ?></td>
                <td style="white-space: nowrap;"><?= e(P65::formatPct($ch['conc'])) ?><?= $ch['conc_basis'] === 'raw material' ? '<br><small class="text-muted">raw material %</small>' : '' ?></td>
                <td><?= $sdsCell($ch['sds']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>

<?php elseif ($mode === 'item'): $it = $result['item']; $res = $result['result']; ?>
    <h2 style="margin-bottom: 0.25rem;"><?= e($types[$it['type']]) ?> <a href="<?= e($it['link']) ?>"><?= e($it['code']) ?></a> &mdash; <?= e($it['description']) ?></h2>
    <?php if (!empty($result['how']) && $query !== '' && strcasecmp($query, $it['code']) !== 0): ?>
        <p style="margin-top: 0;">"<?= e($query) ?>" resolves to this item: <?= e(implode('; ', $result['how'])) ?>.</p>
    <?php endif; ?>
    <?php if ($it['type'] === 'pl' && ($it['made_from']['type'] ?? 'fg') === 'rm'): ?>
        <p style="margin-top: 0;">Private label item of <strong><?= e((string) $it['manufacturer']) ?></strong>, made from raw material
            <a href="/raw-materials/<?= (int) $it['made_from']['id'] ?>/edit"><?= e($it['made_from']['code']) ?></a>: built from that raw material's own data.</p>
    <?php elseif ($it['type'] === 'pl'): ?>
        <p style="margin-top: 0;">Private label item of <strong><?= e((string) $it['manufacturer']) ?></strong>, made from finished good
            <a href="/finished-goods/<?= (int) $it['made_from']['id'] ?>/edit"><?= e($it['made_from']['code']) ?></a>: same formula and SDS rules.</p>
    <?php endif; ?>
    <?php if (!empty($it['inactive']) && ($it['made_from']['type'] ?? 'fg') !== 'rm'): ?>
        <div class="alert alert-info">
            <?= $it['type'] === 'pl' ? 'Its finished good ' . e($it['made_from']['code']) . ' is inactive' : 'This finished good is inactive' ?>,
            so it is left out of the item lists (a CAS search lists active items only). The Prop 65 Report still lists its shipments.
        </div>
    <?php endif; ?>
    <?php if ($it['type'] === 'resale'): $variant = $result['variant'] ?? null; ?>
        <p style="margin-top: 0;">Its SDS is the resale SDS of raw material
            <?php if ($variant !== null): ?><a href="/raw-materials/<?= (int) $variant['id'] ?>/edit"><?= e($variant['code']) ?></a>,
                which has the same Prop 65 data as <a href="<?= e($it['link']) ?>"><?= e($it['rm_code']) ?></a> (same result)<?php else: ?><a href="<?= e($it['link']) ?>"><?= e($it['rm_code']) ?></a><?php endif; ?><?php if (empty($it['rep'])): ?>,
            a pack variant of <?= e($it['base']) ?> whose Prop 65 data differs from <?php if (!empty($it['base_row'])): ?><a href="<?= e(P65L::url(['item' => $it['base_row']['key']], $shipped)) ?>"><?= e($it['base_row']['code']) ?></a> (the base's row)<?php else: ?>the other raw materials of <?= e($it['base']) ?><?php endif; ?>, so it is listed on its own<?php endif; ?>.
            <?php if (!empty($it['variants'])): ?>Same Prop 65 data (same result): <?php foreach ($it['variants'] as $i => $v): ?><?= $i > 0 ? ', ' : '' ?><a href="/raw-materials/<?= (int) $v['id'] ?>/edit"><?= e($v['code']) ?></a><?php endforeach; ?>.<?php endif; ?></p>
        <?php if (!empty($result['send'])): ?>
            <div class="alert alert-info">Today a shipment of <?= e($query) ?> is sent the published resale sheet of
                <a href="<?= e(P65L::url(['item' => $result['send']['item']], $shipped)) ?>"><?= e($result['send']['code']) ?></a>
                (the send path takes a published sheet of the same base first). This page shows the SDS of the raw material itself;
                publishing its resale SDS makes the send path use it.</div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($it['aliases'] !== []): ?>
        <p><strong>Aliases:</strong> <?= e(implode(', ', array_map(static fn (array $a): string => $a['code'] . ($a['description'] !== '' ? ' (' . $a['description'] . ')' : ''), $it['aliases']))) ?></p>
    <?php endif; ?>
    <?php if ($result['related'] !== []): ?>
        <p><strong>Same chemistry:</strong>
            <?php foreach ($result['related'] as $i => $rel): ?><?= $i > 0 ? ', ' : '' ?><?= e($types[$rel['type']]) ?> <a href="<?= e(P65L::url(['item' => $rel['key']], $shipped)) ?>"><?= e($rel['code']) ?></a><?= $rel['type'] === 'pl' ? ' (' . e((string) $rel['manufacturer']) . ')' : '' ?><?php endforeach; ?>
        </p>
    <?php endif; ?>
    <p>Shipped in the last <?= (int) $years ?> years: <strong><?= $result['shipped'] ? 'yes' : 'no' ?></strong><?= ($shipped && !$result['shipped']) ? ' (shown because you searched for it)' : '' ?>.</p>

    <?php if ($res['error'] !== null): ?>
        <div class="alert alert-danger">The SDS rules could not be run for this item: <?= e($res['error']) ?></div>
    <?php endif; ?>

    <?php if ($res['chemicals'] === []): ?>
        <?php if ($res['error'] === null && !empty($res['evaluated'])): ?>
            <div class="alert alert-success">No raw material in this item lists a Prop 65 chemical, and its SDS prints no Prop 65 warning.</div>
        <?php else: ?>
            <div class="alert alert-warning">No raw material in this item lists a Prop 65 chemical.</div>
        <?php endif; ?>
    <?php else: ?>
        <p><?= count($res['chemicals']) ?> Prop 65 chemical(s) listed by its raw materials.
            <a href="<?= e($csvUrl) ?>" class="btn btn-sm btn-outline" style="margin-left: 0.5rem;">Download CSV</a></p>
        <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th>CAS</th><th>Chemical</th><th>Toxicity</th><th>Conc. in Item</th><th>Raw Material(s) Listing It</th><th>SDS Prop 65 Warning</th></tr></thead>
            <tbody>
            <?php foreach ($res['chemicals'] as $ch): ?>
                <tr>
                    <td style="white-space: nowrap;"><?= $casLink($ch['cas']) ?></td>
                    <td><?= $chemName($ch) ?></td>
                    <td><?= e($ch['toxicity']) ?></td>
                    <td style="white-space: nowrap;"><?= e(P65::formatPct($ch['conc'])) ?><?= $ch['conc_basis'] === 'raw material' ? '<br><small class="text-muted">raw material %</small>' : '' ?></td>
                    <td><?= $sourcesCell($ch['sources']) ?><?= !empty($ch['unexplained']) ? '<small class="text-danger">No raw material lists it; shown because the SDS prints it.</small>' : '' ?></td>
                    <td><?= $sdsCell($ch['sds']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($res['error'] === null): ?>
            <p class="text-muted"><?= $res['warning_text'] !== '' ? 'The SDS prints: ' . e($res['warning_text']) : 'The SDS prints no Prop 65 warning.' ?></p>
        <?php endif; ?>
    <?php endif; ?>

<?php elseif ($mode === 'rawmaterial'): $rm = $result['rm']; $l = $result['listing']; ?>
    <h2 style="margin-bottom: 0.25rem;">Raw material <a href="/raw-materials/<?= (int) $rm['id'] ?>/edit"><?= e($rm['code']) ?></a> &mdash; <?= e($rm['name']) ?></h2>
    <?php if (!empty($result['how']) && $query !== '' && strcasecmp($query, $rm['code']) !== 0): ?>
        <p style="margin-top: 0;">"<?= e($query) ?>" resolves to this raw material: <?= e(implode('; ', $result['how'])) ?>.</p>
    <?php endif; ?>

    <?php if (!empty($rm['no_sds'])): ?>
        <div class="alert alert-info">Marked <strong>No SDS required</strong>: it gets no resale SDS of its own and is left out of the item lists. Its data still feeds the SDS of any finished good that uses it.</div>
    <?php elseif (!empty($result['resaleItem'])): $ri = $result['resaleItem']; ?>
        <p style="margin-top: 0;">It is a resale item: <a href="<?= e(P65L::url(['item' => $ri['key']], $shipped)) ?>"><?= e($ri['code']) ?></a>
            <?= $ri['id'] === (int) $rm['id'] ? '(its own resale SDS).' : '(same Prop 65 data as ' . e($ri['rm_code']) . ', so the same result).' ?></p>
    <?php elseif (!empty($result['shipment']['item'])): ?>
        <p style="margin-top: 0;">It gets no resale SDS of its own. A shipment of <?= e($rm['code']) ?> gets the SDS of <?= e($result['shipment']['how']) ?>.</p>
    <?php else: ?>
        <p style="margin-top: 0;">It is not a resale item: it gets no resale SDS of its own, so the Prop 65 Report lists a shipment of it under "could not be evaluated".</p>
    <?php endif; ?>

    <h3>Its Prop 65 listing</h3>
    <?php if ($l['auto'] === [] && $l['manual'] === [] && ($l['sds_only'] ?? []) === []): ?>
        <p class="text-muted">It lists no Prop 65 chemical (none auto-detected from its composition, no manual entry).</p>
    <?php else: ?>
        <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th>CAS</th><th>Chemical</th><th>Toxicity</th><th>Listed As</th><th>% in Raw Material</th><th>Trace</th></tr></thead>
            <tbody>
            <?php foreach ($l['auto'] as $a): ?>
                <tr>
                    <td style="white-space: nowrap;"><?= $casLink(\SDS\Services\TSCAService::normaliseCas($a['cas_number'])) ?><?= !empty($a['is_trade_secret']) ? ' <span class="badge badge-error">trade secret</span>' : '' ?></td>
                    <td><?= e($a['chemical_name']) ?></td>
                    <td><?= e($a['toxicity_type']) ?></td>
                    <td>Auto (from composition)</td>
                    <td><?= e(P65::formatPct($a['effective_pct'] !== null ? (float) $a['effective_pct'] : null)) ?></td>
                    <td><?= $a['is_trace'] ? '<span class="badge badge-muted">trace</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($l['sds_only'] ?? [] as $a): ?>
                <tr>
                    <td style="white-space: nowrap;"><?= $casLink(\SDS\Services\TSCAService::normaliseCas($a['list_cas'])) ?><?= !empty($a['is_trade_secret']) ? ' <span class="badge badge-error">trade secret</span>' : '' ?></td>
                    <td><?= e($a['chemical_name']) ?></td>
                    <td><?= e($a['toxicity_type']) ?></td>
                    <td>Auto (from composition)<br><small class="text-danger"><?= e(P65::hiddenNote($a['hidden_chars'])) ?>. <?= e(P65::hiddenFix($a['hidden_chars'])) ?></small></td>
                    <td><?= e(P65::formatPct($a['effective_pct'] !== null ? (float) $a['effective_pct'] : null)) ?></td>
                    <td><?= $a['is_trace'] ? '<span class="badge badge-muted">trace</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($l['manual'] as $m): $mHidden = !empty($m['hidden_chars']); ?>
                <tr>
                    <td style="white-space: nowrap;"><?= $casLink(\SDS\Services\TSCAService::normaliseCas($mHidden ? (string) $m['list_cas'] : $m['cas_number'])) ?></td>
                    <td><?= e($m['display_name']) ?></td>
                    <td><?= e(implode(', ', $m['display_types'])) ?></td>
                    <td>Manual entry<?= $m['is_override'] ? ', Override' : '' ?><?= $m['is_legacy'] ? ', name only' : '' ?><?php if ($mHidden): ?><br><small class="text-danger"><?= e(P65::hiddenNote($m['hidden_chars'], P65::hiddenKind($m))) ?>. <?= e(P65::hiddenFix($m['hidden_chars'])) ?></small><?php elseif (!$m['is_override'] && !$m['is_legacy'] && !$m['list_match']): ?> <small class="text-danger">(CAS not on the Prop 65 list)</small><?php endif; ?></td>
                    <td>—</td>
                    <td><?= $m['is_trace'] ? '<span class="badge badge-muted">trace</span>' : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if (!$rm['is_prop65'] && $l['manual'] !== []): ?>
            <div class="alert alert-warning">This raw material is not marked Prop 65, so the SDS does not use its manual entries. Save it again on its edit page to fix that.</div>
        <?php endif; ?>
    <?php endif; ?>

    <h3>Used in <?= (int) $result['itemCount'] ?> item(s)<?= $shipped ? ' shipped in the last ' . (int) $years . ' years' : '' ?></h3>
    <?php if ($result['rows'] !== []): ?>
        <p><a href="<?= e($csvUrl) ?>" class="btn btn-sm btn-outline">Download CSV</a></p>
        <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th>Type</th><th>Item</th><th>Description</th><th>Chemical</th><th>How It Gets In</th><th>Conc. in Item</th><th>SDS Prop 65 Warning</th></tr></thead>
            <tbody>
            <?php foreach ($result['rows'] as $row): $it = $row['item']; $ch = $row['chemical']; ?>
                <tr>
                    <td><?= e($types[$it['type']]) ?></td>
                    <td><?= $itemCell($it) ?></td>
                    <td><?= e($it['description']) ?></td>
                    <td><span style="white-space: nowrap;"><?= $casLink($ch['cas']) ?></span><br><?= $chemName($ch) ?></td>
                    <td><?= $sourcesCell($ch['sources']) ?></td>
                    <td style="white-space: nowrap;"><?= e(P65::formatPct($ch['conc'])) ?><?= $ch['conc_basis'] === 'raw material' ? '<br><small class="text-muted">raw material %</small>' : '' ?>
                        <?php if (($ch['conc_item'] ?? null) !== null && ($ch['conc'] === null || abs((float) $ch['conc_item'] - (float) $ch['conc']) > 1e-9 || $ch['conc_item_basis'] !== $ch['conc_basis'])): ?>
                            <br><small class="text-muted">from <?= e($rm['code']) ?>; <?= e(P65::formatPct((float) $ch['conc_item'])) ?><?= $ch['conc_item_basis'] === 'raw material' ? ' (raw material %)' : '' ?> in the item in total</small>
                        <?php endif; ?></td>
                    <td><?= $sdsCell($ch['sds']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php elseif ($result['usedIn'] !== []): ?>
        <p><?php foreach ($result['usedIn'] as $i => $it): ?><?= $i > 0 ? ', ' : '' ?><a href="<?= e($it['link']) ?>"><?= e($it['code']) ?></a><?php endforeach; ?></p>
    <?php else: ?>
        <p class="text-muted">It is in no <?= $shipped ? 'shipped ' : '' ?>active item.</p>
    <?php endif; ?>
<?php endif; ?>

<?php if (in_array($mode, ['cas', 'item', 'rawmaterial'], true)): ?>
    <p class="text-muted" style="font-size: 0.8rem;">Worked out in <?= e(number_format((float) $seconds, 2)) ?> s
        (<?= (int) $stats['cached'] ?> item result(s) from the cache, <?= (int) $stats['computed'] ?> run through the SDS rules now).</p>
<?php endif; ?>
</div>

<script>
(function () {
    // A new search text drops the item picked from a list; ticking the box re-runs the search.
    var q = document.getElementById('p65q'), item = document.getElementById('p65item'), box = document.getElementById('p65shipped');
    var start = q ? q.value : '';
    if (q && item) { q.addEventListener('input', function () { item.disabled = (q.value !== start); }); }
    if (box) { box.addEventListener('change', function () { if (q.value.trim() !== '' || (item && !item.disabled)) { document.getElementById('p65LookupForm').submit(); } }); }
})();
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
