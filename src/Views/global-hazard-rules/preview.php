<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * Global hazard rule preview (owner, 2026-12-22; migration 078).
 * GlobalHazardRuleController::preview() (a saved rule) and previewDraft()
 * (unsaved edits or a new rule). The only page where a rule changes
 * documents: Activate (a saved draft), Deactivate (a saved active rule) and
 * Save these changes (unsaved edits) are here, after the counts, and carry
 * the rule's fingerprint. GlobalHazardRulePreview::build() computes it.
 */
use SDS\Services\GlobalHazardRulePreview as GhrPreview;
use SDS\Services\GlobalHazardRules as GhrRules;

$p        = $preview ?? [];
$rule     = $rule ?? [];
$saved    = $saved ?? null;
$unsaved  = $unsaved ?? false;
$warnings = $warnings ?? [];
$show     = $show ?? 'all';
$canEdit  = $canEdit ?? false;
$data     = $data ?? [];
$c        = $p['counts'] ?? [];
$by       = $p['by'] ?? [];
$rid      = (int) ($rule['id'] ?? 0);
$isActive = $saved !== null && !empty($saved['is_active']);
$mode     = (string) ($p['mode'] ?? '');
$key      = (string) ($rule['classification_key'] ?? '');
$d        = $data[$key] ?? null;
$cap      = (int) ($p['cap'] ?? 0);
$base     = '/global-hazard-rules';
$previewRoute = $rid > 0 ? $base . '/' . $rid . '/preview' : $base . '/preview';
$confirm = static fn(string $text): string => e((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
$plural   = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$n        = static fn(string $k): int => (int) ($c[$k] ?? 0);
$hidden   = [
    'name'               => (string) ($rule['name'] ?? ''),
    'classification_key' => $key,
    'unless_codes'       => implode(', ', (array) ($rule['unless_codes'] ?? [])),
    'only_apply_json'    => GhrRules::canonicalRowsJson((array) ($rule['only_apply'] ?? [])),
    'exemptions_json'    => GhrRules::canonicalRowsJson((array) ($rule['exemptions'] ?? [])),
    'sort_order'         => (string) (int) ($rule['sort_order'] ?? 0),
    'notes'              => (string) ($rule['notes'] ?? ''),
];
$hiddenFields = static function () use ($hidden): string {
    $html = '';
    foreach ($hidden as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $html;
};
// A filter: a link for a saved rule, a button re-posting the definition for an unsaved one.
$filter = static function (string $show, string $label, string $current) use ($unsaved, $rid, $base): string {
    $cls = $show === $current ? 'btn btn-sm btn-primary" aria-current="true' : 'btn btn-sm btn-outline';
    if ($unsaved) {
        return '<button type="submit" form="ghr-refilter" name="show" value="' . e($show) . '" class="' . $cls . '">' . e($label) . '</button>';
    }
    return '<a href="' . $base . '/' . $rid . '/preview?show=' . e($show) . '" class="' . $cls . '">' . e($label) . '</a>';
};
// The stat card whose Show filter is the one being listed.
$cur = static fn(string $k): string => $k === $show ? ' is-current' : '';
$changeN  = $n('change');
$capText  = $cap > 0 ? 'at most ' . $cap . ' per run' : 'with no limit per run';
$afterText = $changeN === 0
    ? 'No published SDS needs a new version.'
    : 'After this, ' . $plural($changeN, 'published product gets', 'published products get') . ' different hazards than ' . ($changeN === 1 ? 'its' : 'their') . ' current SDS'
      . ($n('waiting') > 0 ? ' (' . $n('waiting') . ' of them wait for a review or a component)' : '') . '. Bulk publish republishes them with their alias and private label SDSs, '
      . $capText . '; customers get the new versions through the normal sends.';
?>

<p><a href="<?= $base ?>">&larr; Global Hazard Rules</a><?php if ($rid > 0 && $canEdit): ?> &middot; <a href="<?= $base . '/' . $rid ?>/edit">Edit this rule</a><?php endif; ?></p>

<?php if (empty($p['available'])): ?>
    <div class="alert alert-warning">Global hazard rules need migration 078: run <code>update.sh</code>.</div>
<?php elseif (!empty($p['halted'])): ?>
    <div class="alert alert-danger"><strong>Global hazard rules are stopped:</strong> <?= e((string) $p['halted']) ?> Deactivate or fix that rule on the <a href="<?= $base ?>">list page</a> first.</div>
<?php else: ?>

<?php foreach ($warnings as $w): ?>
    <div class="alert alert-warning"><?= e((string) $w) ?></div>
<?php endforeach; ?>

<?php if (!empty($p['fixing'])): ?>
    <div class="alert alert-warning" style="max-width: 1000px;"><strong>This active rule cannot run as it is saved</strong> (<?= e((string) $p['fixing']) ?>), so finished-good SDS generation is stopped.
        Below is what it does with your changes, next to the other active rules. Saving them starts generation again.</div>
<?php endif; ?>

<div class="alert alert-info" style="max-width: 1000px;">
    <?php if ($unsaved && $saved === null): ?>
        <strong>Preview of a new rule (not saved).</strong> Nothing has changed. Below is what it would do once saved and activated.
    <?php elseif ($unsaved && !$isActive): ?>
        <strong>Preview of your unsaved changes to a draft.</strong> Saving keeps it a draft: nothing changes on any SDS or label until it is activated. Below is what it would do once active.
    <?php elseif ($unsaved): ?>
        <strong>Preview of your unsaved changes to an active rule.</strong> Saving them changes SDSs and labels as below.
    <?php elseif ($mode === GhrPreview::MODE_ACTIVATE): ?>
        <strong>This rule is a draft:</strong> nothing below has happened yet. Below is what it does once activated.
    <?php else: ?>
        <strong>This rule is active.</strong> "Gets it" are the products it is applied to now. Deactivating it takes it off them.
    <?php endif; ?>
</div>

<?php if (!empty($p['problem'])): ?>
    <div class="alert alert-danger">This rule cannot run: <?= e((string) $p['problem']) ?>. Edit it before activating it.</div>
<?php endif; ?>

<div class="card" style="max-width: 1000px;">
    <h3 style="margin-top:0"><?= e((string) ($rule['name'] ?? '')) ?></h3>
    <?php if ($d !== null): ?>
        <p style="margin:0.2rem 0;"><strong>Adds:</strong>
            <?php foreach ($d['h'] as $h): ?><span class="code-tag" title="<?= e($h['text']) ?>"><?= e($h['code']) ?></span> <?= e($h['text']) ?>; <?php endforeach; ?>
            <?= e($d['class'] . ' (' . $d['category'] . ')') ?>
            <?php if (!empty($d['signal_word'])): ?><span class="hazard-signal hazard-signal-<?= $d['signal_word'] === 'Danger' ? 'danger' : 'warning' ?>"><?= e((string) $d['signal_word']) ?></span><?php endif; ?>
            <?php foreach ($d['p'] as $pp): ?><span class="code-tag code-tag-p" title="<?= e($pp['text']) ?>"><?= e($pp['code']) ?></span><?php endforeach; ?>
            <?php foreach ($d['pictograms'] as $g): ?><span class="code-tag"><?= e($g['code']) ?></span><?php endforeach; ?>
        </p>
        <?php if ($d['upgrades'] !== []): ?>
        <p style="margin:0.2rem 0;"><strong>Replaces milder codes:</strong> <?= e(implode(', ', $d['upgrades'])) ?> &rarr; <?= e(implode(', ', array_column($d['h'], 'code'))) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <p><strong>Adds:</strong> <?= e($key) ?></p>
    <?php endif; ?>
    <p style="margin:0.2rem 0;"><strong>Unless the product already has:</strong>
        <?php foreach (GhrRules::builtInBlockingCodes($key) as $cc): ?><span class="code-tag code-tag-builtin" title="Built in"><?= e($cc) ?></span><?php endforeach; ?>
        <?php foreach ((array) ($rule['unless_codes'] ?? []) as $cc): ?><span class="code-tag"><?= e((string) $cc) ?></span><?php endforeach; ?>
    </p>
    <p style="margin:0.2rem 0;"><strong>Only apply to:</strong> <?= e(GhrRules::describeRows((array) ($rule['only_apply'] ?? []), 'every finished good')) ?></p>
    <p style="margin:0.2rem 0;"><strong>Exemptions:</strong> <?= e(GhrRules::describeRows((array) ($rule['exemptions'] ?? []), 'none')) ?></p>
    <p class="text-muted" style="margin:0.2rem 0;">Order <?= (int) ($rule['sort_order'] ?? 0) ?> &middot; <?= $plural((int) ($p['active_count'] ?? 0), 'active rule', 'active rules') ?> now &middot; <?= $plural($n('total'), 'finished good', 'finished goods') ?> checked (active, with a current formula)</p>
</div>

<?php if (!empty($noProductChange)): ?>
    <div class="alert alert-success" style="max-width: 1000px;"><strong>No product changes:</strong> only the name or the notes differ. Saving changes no SDS or label.</div>
<?php endif; ?>

<div class="stats-grid" style="grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));">
    <div class="stat-card<?= $cur('gets') ?>">
        <div class="stat-label">Gets it</div>
        <div class="stat-value"><?= $n('gets') ?></div>
        <small class="text-muted"><?= $n('new') ?> new on the SDS &middot; <?= $n('already') ?> already on it</small><br>
        <?php if ($n('replaced') > 0): ?><small class="text-muted">Not counted: <?= $n('replaced') ?> where a later rule replaces it ("Replaced by a later rule" below)</small><br><?php endif; ?>
        <?= $filter('gets', 'Show', $show) ?>
    </div>
    <?php if ($n('upgrade') > 0 || ($d['upgrades'] ?? []) !== []): ?>
    <div class="stat-card<?= $cur('upgrade') ?>">
        <div class="stat-label">Upgrades (a milder code replaced)</div>
        <div class="stat-value"><?= $n('upgrade') ?></div>
        <?php foreach ($by['upgrades'] ?? [] as $label => $cnt): ?><small class="text-muted">Upgrades: <?= e((string) $label) ?>: <?= (int) $cnt ?></small><br><?php endforeach; ?>
        <?= $filter('upgrade', 'Show', $show) ?>
    </div>
    <?php endif; ?>
    <div class="stat-card<?= $cur('has') ?>">
        <div class="stat-label">Already has a listed or built-in code</div>
        <div class="stat-value"><?= $n('has') ?></div>
        <?php foreach (array_slice($by['has'] ?? [], 0, 6, true) as $label => $cnt): ?><small class="text-muted"><?= e((string) $label) ?>: <?= (int) $cnt ?></small><br><?php endforeach; ?>
        <?= $filter('has', 'Show', $show) ?>
    </div>
    <div class="stat-card<?= $cur('exempt') ?>">
        <div class="stat-label">Exempt</div>
        <div class="stat-value"><?= $n('exempt') ?></div>
        <?php foreach ($by['exempt'] ?? [] as $row => $cnt): ?><small class="text-muted">Row <?= (int) $row ?>: <?= (int) $cnt ?></small><br><?php endforeach; ?>
        <?= $filter('exempt', 'Show', $show) ?>
    </div>
    <div class="stat-card<?= $cur('outside') ?>">
        <div class="stat-label">Outside "Only apply to"</div>
        <div class="stat-value"><?= $n('outside') ?></div>
        <?= $filter('outside', 'Show', $show) ?>
    </div>
    <?php if ($n('replace') > 0): ?>
    <div class="stat-card<?= $cur('replace') ?>">
        <div class="stat-label">Skipped: hazard override in Replace mode</div>
        <div class="stat-value"><?= $n('replace') ?></div>
        <?= $filter('replace', 'Show', $show) ?>
    </div>
    <?php endif; ?>
    <div class="stat-card<?= $cur('pending') ?>">
        <div class="stat-label">Not published yet</div>
        <div class="stat-value"><?= $n('pending') ?></div>
        <small class="text-muted">Decided when first published</small><br>
        <?= $filter('pending', 'Show', $show) ?>
    </div>
    <?php if ($n('unknown') > 0): ?>
    <div class="stat-card<?= $cur('unknown') ?>">
        <div class="stat-label">Could not be checked</div>
        <div class="stat-value"><?= $n('unknown') ?></div>
        <small class="text-muted">Their current SDS has not been read yet (or has no stored Section 2). Run <code>scripts/backfill-global-hazard-rule-state.php</code>, or let bulk publish read them.</small><br>
        <?= $filter('unknown', 'Show', $show) ?>
    </div>
    <?php endif; ?>
    <div class="stat-card<?= $cur('change') ?>" style="border-color: var(--primary);">
        <div class="stat-label">Change at the next bulk publish<?= $mode === GhrPreview::MODE_DEACTIVATE ? ' if you deactivate it' : ($unsaved && !$isActive ? ' (once active)' : ($unsaved ? ' with your changes' : ' once active')) ?></div>
        <div class="stat-value"><?= $changeN ?></div>
        <?php if ($changeN > 0): ?>
            <?php if ($n('caused') !== $changeN): ?><small class="text-muted"><?= $n('caused') ?> because of this; the others already differ (another rule change not republished yet)</small><br><?php endif; ?>
            <small class="text-muted"><?= $n('next') ?> at the next runs (<?= $capText ?><?= $n('runs') > 1 ? ': about ' . $n('runs') . ' runs' : '' ?>)</small><br>
            <?php if ($n('waiting') > 0): ?><small class="text-muted"><?= $n('waiting') ?> waiting: a raw material is not reviewed or a component is not published</small><br><?php endif; ?>
            <?php if ($n('held') > 0): ?><small class="text-muted"><?= $n('held') ?> held after a failed republish in the last 24 hours</small><br><?php endif; ?>
            <?php foreach (array_slice($by['change'] ?? [], 0, 4, true) as $label => $cnt): ?><small class="text-muted"><?= e(ucfirst((string) $label)) ?>: <?= (int) $cnt ?></small><br><?php endforeach; ?>
        <?php endif; ?>
        <?= $filter('change', 'Show', $show) ?>
    </div>
    <?php if ($n('now') > 0 && ($mode === GhrPreview::MODE_DEACTIVATE || ($unsaved && $isActive))): ?>
    <div class="stat-card<?= $cur('now') ?>">
        <div class="stat-label">Not republished yet</div>
        <div class="stat-value"><?= $n('now') ?></div>
        <small class="text-muted">The active rules already give these products different hazards than their current SDS. Their labels already follow; the next bulk publish republishes their SDSs.</small><br>
        <?= $filter('now', 'Show', $show) ?>
    </div>
    <?php endif; ?>
    <?php if ($n('overrides') > 0): ?>
    <div class="stat-card<?= $cur('overrides') ?>">
        <div class="stat-label">Check text overrides</div>
        <div class="stat-value"><?= $n('overrides') ?></div>
        <small class="text-muted">They get the rule, but a typed SDS text keeps its old words there</small><br>
        <?= $filter('overrides', 'Show', $show) ?>
    </div>
    <?php endif; ?>
</div>

<?php $also = $p['also'] ?? []; ?>
<?php if ($changeN > 0): ?>
<div class="card" style="max-width: 1000px;">
    <p style="margin:0;"><strong>Republished with them:</strong>
        <?= $plural((int) ($also['alias_groups'] ?? 0), 'alias SDS', 'alias SDSs') ?> and <?= $plural((int) ($also['pl_items'] ?? 0), 'private label item', 'private label items') ?>, in <?= (int) ($also['languages'] ?? 0) ?> languages each<?= $n('waiting') + $n('held') > 0 ? ' (for the products republished at the next runs; those of waiting or held products follow when they are republished)' : '' ?>.
        Every alias (customer code) of a product gets the product's result (the Aliases column).
        Labels printed from the moment the change is made already follow it.
    </p>
    <?php if (!empty($also['frozen'])): ?>
        <p style="margin:0.5rem 0 0;"><strong><?= $plural(count($also['frozen']), 'frozen private label item keeps', 'frozen private label items keep') ?> its current SDS</strong> (automatic republish is off). Their labels follow the rule. Republish or unfreeze them on their pages:</p>
        <ul style="margin:0.25rem 0 0 1.2rem;">
            <?php foreach (array_slice($also['frozen'], 0, 100) as $f): ?>
                <li><a href="/private-label/items/<?= (int) $f['id'] ?>/edit"><?= e($f['manufacturer'] . ': ' . ($f['custom_code'] !== '' ? $f['custom_code'] : $f['product_code'])) ?></a> <span class="text-muted">(from <?= e($f['product_code']) ?>)</span></li>
            <?php endforeach; ?>
            <?php if (count($also['frozen']) > 100): ?><li class="text-muted">… and <?= count($also['frozen']) - 100 ?> more.</li><?php endif; ?>
        </ul>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php // Actions: the only places a rule changes documents. ?>
<div class="card" style="max-width:1000px; display:flex; align-items:center; gap:.75rem 1rem; flex-wrap:wrap">
    <?php if (!$canEdit): ?>
        <p class="text-muted" style="margin:0;">Only admins and users with full access to Global Hazard Rules can activate, deactivate or save rules.</p>
    <?php elseif ($unsaved): ?>
        <form method="POST" action="<?= $saved !== null ? $base . '/' . $rid : $base ?>" style="display:inline"
              <?php if ($isActive && empty($noProductChange)): ?>onsubmit="return confirm(<?= $confirm("Save these changes to the active rule '" . ($rule['name'] ?? '') . "'? " . $afterText . ' Labels change immediately.') ?>);"<?php endif; ?>>
            <?= csrf_field() ?>
            <?= $hiddenFields() ?>
            <input type="hidden" name="fingerprint" value="<?= e((string) ($fingerprint ?? '')) ?>">
            <input type="hidden" name="after" value="list">
            <button type="submit" class="btn btn-primary"><?= $saved === null ? 'Save as draft' : 'Save these changes' ?></button>
        </form>
        <button type="submit" form="ghr-refilter" name="back" value="1" class="btn btn-outline">Back to the form</button>
        <span class="text-muted" style="flex:1 1 320px"><?= $saved === null || !$isActive ? 'A draft changes nothing until it is activated from its preview.' : 'Saving applies the changes at once.' ?></span>
    <?php elseif ($mode === GhrPreview::MODE_ACTIVATE): ?>
        <?php if (!empty($p['problem'])): ?>
            <p style="margin:0;">Fix the rule before it can be activated. <a href="<?= $base . '/' . $rid ?>/edit">Edit it</a></p>
        <?php else: ?>
        <form method="POST" action="<?= $base . '/' . $rid ?>/activate" style="display:inline"
              onsubmit="return confirm(<?= $confirm("Activate '" . ($rule['name'] ?? '') . "'? " . $afterText . ' Labels change immediately.') ?>);">
            <?= csrf_field() ?>
            <input type="hidden" name="fingerprint" value="<?= e((string) ($fingerprint ?? '')) ?>">
            <button type="submit" class="btn btn-primary">Activate this rule</button>
        </form>
        <span class="text-muted" style="flex:1 1 320px">Labels follow at once; run Bulk SDS Publish afterwards (or let the hourly run do it).</span>
        <?php endif; ?>
    <?php else: ?>
        <form method="POST" action="<?= $base . '/' . $rid ?>/deactivate" style="display:inline"
              onsubmit="return confirm(<?= $confirm("Deactivate '" . ($rule['name'] ?? '') . "'? It becomes a draft again and is taken off every product it was applied to. " . $afterText . ' Labels change immediately.') ?>);">
            <?= csrf_field() ?>
            <input type="hidden" name="fingerprint" value="<?= e((string) ($fingerprint ?? '')) ?>">
            <button type="submit" class="btn btn-danger">Deactivate this rule</button>
        </form>
        <span class="text-muted" style="flex:1 1 320px">"Gets it" and the other counts are for the rule as it is now; "Change at the next bulk publish if you deactivate it" is what deactivating it changes.</span>
    <?php endif; ?>
</div>

<?php if ($unsaved): ?>
<form method="POST" action="<?= e($previewRoute) ?>" id="ghr-refilter" style="display:none">
    <?= csrf_field() ?>
    <?= $hiddenFields() ?>
</form>
<?php endif; ?>

<?php
$rows  = GhrPreview::rowsFor($p, $show);
$limit = GhrPreview::ROW_LIMIT;
$badge = static fn(string $result): string => match ($result) {
    GhrRules::RESULT_APPLIED  => 'badge-success',
    GhrRules::RESULT_HAS_CODE => 'badge-muted',
    GhrRules::RESULT_EXEMPT, GhrRules::RESULT_OUTSIDE, GhrRules::RESULT_REPLACE => 'badge-muted',
    GhrRules::RESULT_PENDING  => 'badge-draft',
    default                   => 'badge-error',
};
?>
<div style="display:flex; gap:0.35rem; flex-wrap:wrap; align-items:center; margin: 1rem 0 0.5rem;">
    <strong style="margin-right:0.35rem;">Show:</strong>
    <?php foreach (['gets', 'new', 'upgrade', 'replaced', 'has', 'exempt', 'outside', 'replace', 'pending', 'unknown', 'change', 'waiting', 'held', 'now', 'overrides', 'all'] as $f): ?>
        <?php if ($f === 'all' || $f === $show || $n($f) > 0): ?>
            <?= $filter($f, GhrPreview::FILTERS[$f] . ($f === 'all' ? '' : ' (' . $n($f) . ')'), $show) ?>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$unsaved && $rid > 0): ?>
        <a href="<?= $base . '/' . $rid ?>/preview/export" class="btn btn-sm btn-outline" style="margin-left:auto;">Download as Excel (every row)</a>
    <?php endif; ?>
</div>

<?php if ($rows === []): ?>
    <p class="text-muted">No product in "<?= e(GhrPreview::FILTERS[$show] ?? $show) ?>".</p>
<?php else: ?>
<table class="table table-sm">
    <thead><tr><th>Code</th><th>Description</th><th title="Every alias (customer code) of a product gets the product's result">Aliases</th><th>Outcome</th><th>Why</th><th><?= e(GhrPreview::changeHeader($mode)) ?></th><?php if ($mode === GhrPreview::MODE_DEACTIVATE): ?><th><?= e(GhrPreview::NOW_HEADER) ?></th><?php endif; ?><th>Note</th></tr></thead>
    <tbody>
    <?php foreach (array_slice($rows, 0, $limit) as $r): ?>
        <tr>
            <td style="white-space:nowrap"><a href="/finished-goods/<?= (int) $r['id'] ?>/edit"><?= e((string) $r['code']) ?></a><?php if ((int) $r['version'] > 0): ?> <small class="text-muted">v<?= (int) $r['version'] ?></small><?php endif; ?></td>
            <td><?= e((string) $r['description']) ?></td>
            <td><?php $ghrAliases = (array) ($r['aliases'] ?? []); ?><?= $ghrAliases === [] ? '<span class="text-muted">&mdash;</span>' : '<small>' . e(GhrPreview::aliasText($ghrAliases, GhrPreview::ALIAS_LIMIT)) . '</small>' ?></td>
            <td><span class="badge <?= in_array('replaced', $r['buckets'], true) ? 'badge-muted' : $badge((string) $r['result']) ?>" style="white-space:nowrap" title="<?= e((string) $r['outcome']) ?>"><?= e(explode(':', (string) $r['outcome'], 2)[0]) ?></span></td>
            <td><?= e((string) $r['reason']) ?></td>
            <td><?= $r['change'] !== '' ? e(ucfirst((string) $r['change'])) : '<span class="text-muted">&mdash;</span>' ?></td>
            <?php if ($mode === GhrPreview::MODE_DEACTIVATE): ?>
            <td><?= (string) ($r['change_now'] ?? '') !== '' ? e(ucfirst((string) $r['change_now'])) : '<span class="text-muted">&mdash;</span>' ?></td>
            <?php endif; ?>
            <td><small><?= e((string) $r['note']) ?></small></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php if (count($rows) > $limit): ?>
    <p class="text-muted">… and <?= count($rows) - $limit ?> more.<?php if (!$unsaved && $rid > 0): ?> <a href="<?= $base . '/' . $rid ?>/preview/export">Download as Excel</a> for every row.<?php else: ?> Save the rule to download every row as Excel.<?php endif; ?></p>
<?php endif; ?>
<?php endif; ?>

<p class="text-muted" style="max-width: 1000px;">
    Codes are taken from each product's current published SDS. A product whose SDS is already out of date for another reason is checked again when it is republished.
    Inactive products and products without a current formula are not listed. Section 3 never lists an ingredient because of a rule.
</p>

<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
