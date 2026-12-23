<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * Regulatory Data > Global Hazard Rules (owner, 2026-12-22; migration 078).
 * GlobalHazardRuleController::index(): the rules in evaluation order with
 * what each adds, its conditions, status and counts. Activate and
 * deactivate are links to the preview (the only place a rule changes
 * documents), except Deactivate on the red banner of an active rule that
 * cannot run. Up / down and Delete (drafts) are POST forms.
 */
$available = $available ?? false;
$rules     = $rules ?? [];
$problems  = $problems ?? [];
$overview  = $overview ?? null;
$cap       = (int) ($cap ?? 0);
$canEdit   = $canEdit ?? false;
$canDelete = $canDelete ?? false;
$confirm = static fn(string $text): string => e((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
$activeCount = count(array_filter($rules, static fn(array $r): bool => !empty($r['is_active'])));
$plural = static fn(int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
?>

<p style="max-width: 900px;">
    A global hazard rule adds one GHS classification (its H statement, P statements, pictogram and signal word) to every finished good it reaches.
</p>
<details class="help-details" style="max-width: 900px;">
    <summary>How rules are applied</summary>
    <ul style="margin: 0;">
        <li>Rules run in the order below. A later rule sees what earlier rules added.</li>
        <li>Finished goods only (never resale raw materials or private labels made from a raw material). A product whose hazard override is set to <strong>Replace</strong> is skipped.</li>
        <li>The result is on the product's own SDS in every language, its alias SDSs, its private label SDSs and its GHS labels (English and Mexico / South America).</li>
        <li>A product that already has a milder classification of the same kind gets it replaced (for example H320 becomes H319). Section 3 never lists an ingredient because of a rule.</li>
    </ul>
</details>

<?php if (!$available): ?>
    <div class="alert alert-warning">Global hazard rules need migration 078: run <code>update.sh</code>.</div>
<?php endif; ?>

<?php foreach ($problems as $pr): ?>
    <div class="alert alert-danger">
        <strong>Finished-good SDS generation is stopped:</strong> rule #<?= (int) $pr['id'] ?> '<?= e((string) $pr['name']) ?>' cannot run (<?= e((string) $pr['problem']) ?>).
        No finished-good SDS, preview or label can be made until it is deactivated or fixed.
        <?php if ($canEdit): ?>
        <a href="/global-hazard-rules/<?= (int) $pr['id'] ?>/edit" class="btn btn-sm btn-outline">Fix it</a>
        <form method="POST" action="/global-hazard-rules/<?= (int) $pr['id'] ?>/deactivate" style="display:inline"
              onsubmit="return confirm(<?= $confirm("Deactivate '" . $pr['name'] . "'? It cannot run, so finished-good SDSs, previews and labels are stopped until it is deactivated. Products whose current SDS carries it are republished without it at the next bulk publish.") ?>);">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm btn-danger">Deactivate it</button>
        </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>

<?php if ($available): ?>
<div class="toolbar">
    <div class="text-muted">
        <?php if ($rules === []): ?>
            No rules yet.
        <?php else: ?>
            <?= $plural(count($rules), 'rule', 'rules') ?>: <?= $activeCount ?> active, <?= count($rules) - $activeCount ?> <?= count($rules) - $activeCount === 1 ? 'draft' : 'drafts' ?>.
        <?php endif; ?>
    </div>
    <?php if ($canEdit): ?>
    <div><a href="/global-hazard-rules/create" class="btn btn-primary">+ Add rule</a></div>
    <?php endif; ?>
</div>

<?php if (is_array($overview)): ?>
    <?php if (!empty($overview['halted'])): ?>
        <?php if ($problems === []): // an invalid rule already has its banner above ?>
        <div class="alert alert-danger"><strong>Global hazard rules are stopped:</strong> <?= e((string) $overview['halted']) ?></div>
        <?php endif; ?>
    <?php elseif (!empty($overview['checked'])): ?>
        <div class="alert <?= (int) $overview['changes'] > 0 ? 'alert-info' : 'alert-success' ?>" style="max-width: 900px;">
            <?php if ((int) $overview['changes'] > 0): ?>
                <strong><?= $plural((int) $overview['changes'], 'published product gets', 'published products get') ?></strong> different hazards at the next bulk publish (their current SDS was made before the latest rule change).
                <?php if (can_read('bulk_publish')): ?><a href="/bulk-publish">Open Bulk SDS Publish &rarr;</a><?php endif; ?>
            <?php else: ?>
                Every published SDS already carries what the active rules give it.
            <?php endif; ?>
            <?php if ((int) $overview['unchecked'] > 0): ?>
                <br><?= $plural((int) $overview['unchecked'], 'published product is', 'published products are') ?> not checked yet (its current SDS has not been read).
                Bulk publish reads them, 300 per run, or run <code>sudo -u www-data php /var/www/sds-system/scripts/backfill-global-hazard-rule-state.php</code>.
            <?php endif; ?>
            <?php if ((int) $overview['unreadable'] > 0): ?>
                <br><?= $plural((int) $overview['unreadable'], 'published product', 'published products') ?> could not be checked: the current SDS has no stored Section 2. Its next republish records it.
            <?php endif; ?>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($rules === []): ?>
    <div class="card" style="max-width: 900px;">
        <h3 style="margin-top:0">How to start</h3>
        <p>Add a rule, for example: add <strong>Eye Irritation - Category 2B (H320)</strong> to every product whose description contains <em>ink</em>, except codes that end with <em>UV</em>.</p>
        <p>It is saved as a <strong>draft</strong>, which changes nothing. Its preview lists every finished good and what the rule does to it (gets it, already has a code, exempt, ...), with an Excel download. Activate it from the preview when the list is right.</p>
        <?php if (!$canEdit): ?><p class="text-muted">Only admins and users with full access to Global Hazard Rules can add rules.</p><?php endif; ?>
    </div>
<?php else: ?>
<table class="table table-sm">
    <thead>
        <tr>
            <th>#</th><th>Name</th><th>Adds</th><th title="Skipped for a product that already has any of these (grey: built in)">Unless it has</th><th>Only apply to</th><th>Exemptions</th><th>Status</th><th>Applies to</th><th>Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach (array_values($rules) as $i => $r):
        $key     = (string) $r['classification_key'];
        $entry   = \SDS\Services\GHSHazardData::HAZARD_CLASSIFICATIONS[$key] ?? null;
        $active  = !empty($r['is_active']);
        $builtIn = $entry !== null ? \SDS\Services\GlobalHazardRules::builtInBlockingCodes($key) : [];
        $upgr    = $entry !== null ? \SDS\Services\GlobalHazardRules::upgradableCodes($key) : [];
        $rid     = (int) $r['id'];
        $sw      = (string) ($entry['signal_word'] ?? '');
    ?>
        <tr>
            <td class="nowrap">
                <?= $i + 1 ?>
                <?php if ($canEdit): ?>
                    <span class="btn-group" style="margin-left: 0.35rem;">
                    <?php foreach (['up' => '&uarr;', 'down' => '&darr;'] as $dir => $arrow):
                        $disabled = ($dir === 'up' && $i === 0) || ($dir === 'down' && $i === count($rules) - 1); ?>
                        <button type="submit" form="ghr-move-<?= $rid ?>-<?= $dir ?>" class="btn btn-sm btn-outline" title="Move <?= $dir ?>" aria-label="Move <?= $dir ?>" <?= $disabled ? 'disabled' : '' ?>><?= $arrow ?></button>
                    <?php endforeach; ?>
                    </span>
                    <?php foreach (['up', 'down'] as $dir): ?>
                    <form method="POST" action="/global-hazard-rules/<?= $rid ?>/move" id="ghr-move-<?= $rid ?>-<?= $dir ?>" hidden
                          <?php if ($active): ?>onsubmit="return confirm(<?= $confirm('Move an active rule ' . $dir . '? Reordering active rules can change which products get them (a later rule sees what earlier ones added). Open the preview after moving to check.') ?>);"<?php endif; ?>>
                        <?= csrf_field() ?>
                        <input type="hidden" name="direction" value="<?= $dir ?>">
                    </form>
                    <?php endforeach; ?>
                <?php endif; ?>
            </td>
            <td><strong><?= e((string) $r['name']) ?></strong><?php if (!empty($r['notes'])): ?><br><small class="text-muted" title="<?= e((string) $r['notes']) ?>">Has notes</small><?php endif; ?></td>
            <td>
                <?php if ($entry === null): ?>
                    <span class="text-muted"><?= e($key) ?></span>
                <?php else: ?>
                    <?php foreach ((array) $entry['h_codes'] as $h): ?><span class="code-tag" title="<?= e(\SDS\Services\GHSStatements::hText((string) $h)) ?>"><?= e((string) $h) ?></span><?php endforeach; ?>
                    <?= e($entry['class'] . ' (' . $entry['category'] . ')') ?>
                    <?php if ($sw !== ''): ?><span class="hazard-signal hazard-signal-<?= $sw === 'Danger' ? 'danger' : 'warning' ?>"><?= e($sw) ?></span><?php endif; ?>
                    <?php if ($upgr !== []): ?><br><small class="text-muted">Replaces <?= e(implode(', ', $upgr)) ?> (milder)</small><?php endif; ?>
                <?php endif; ?>
            </td>
            <td>
                <?php foreach ($builtIn as $c): ?><span class="code-tag code-tag-builtin" title="Built in"><?= e($c) ?></span><?php endforeach; ?>
                <?php foreach ((array) $r['unless_codes'] as $c): ?><span class="code-tag" title="Added to this rule"><?= e((string) $c) ?></span><?php endforeach; ?>
            </td>
            <td><?= e(\SDS\Services\GlobalHazardRules::describeRows((array) $r['only_apply'], 'All finished goods')) ?></td>
            <td><?= e(\SDS\Services\GlobalHazardRules::describeRows((array) $r['exemptions'], 'None')) ?></td>
            <td>
                <?php if ($r['problem'] !== null): ?>
                    <span class="badge badge-error" title="<?= e((string) $r['problem']) ?>">Cannot run</span>
                <?php elseif ($active): ?>
                    <span class="badge badge-success">Active</span>
                <?php else: ?>
                    <span class="badge badge-draft">Draft</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($active && is_array($overview) && !empty($overview['checked']) && isset($overview['applies'][$rid])): ?>
                    <?= $plural((int) $overview['applies'][$rid], 'published product', 'published products') ?>
                    <?php if ((int) ($overview['pending'][$rid] ?? 0) > 0): ?>
                        <br><small class="text-muted">+<?= (int) $overview['pending'][$rid] ?> not yet published (decided at first publish)</small>
                    <?php endif; ?>
                <?php elseif ($active): ?>
                    <span class="text-muted">&mdash;</span>
                <?php else: ?>
                    <a href="/global-hazard-rules/<?= $rid ?>/preview">Preview</a>
                <?php endif; ?>
            </td>
            <td style="white-space:nowrap">
                <?php if ($canEdit): ?><a href="/global-hazard-rules/<?= $rid ?>/edit">Edit</a> &middot;<?php endif; ?>
                <a href="/global-hazard-rules/<?= $rid ?>/preview"><?= $active ? 'Preview and deactivate' : 'Preview and activate' ?></a>
                <?php if ($canDelete && !$active): ?>
                    <form method="POST" action="/global-hazard-rules/<?= $rid ?>/delete" style="display:inline"
                          onsubmit="return confirm(<?= $confirm("Delete the draft '" . $r['name'] . "'? It is not applied to anything; the audit log keeps its definition.") ?>);">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p class="text-muted" style="max-width: 900px;">
    Activating, deactivating and saving changes to an active rule happen on the rule's preview, after it shows which products change.
    Labels follow at once; bulk publish then republishes the changed SDSs<?= $cap > 0 ? ', at most ' . $cap . ' finished goods per run (Admin Settings)' : '' ?>, after the other products.
</p>
<?php endif; ?>
<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
