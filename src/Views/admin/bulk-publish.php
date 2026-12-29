<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="d-flex justify-between align-center mb-1">
    <p class="page-intro" style="margin:0">Generate and publish a new SDS version for every eligible finished good <em>and</em> resale item (all languages, English first).</p>
    <a href="/bulk-publish/queue" class="btn btn-outline">View Queue</a>
</div>

<details class="help-details">
<summary>Which items are published, and when</summary>
<p class="text-muted mb-1">Every worker publishes its English sheets before Spanish, German and French. An item is eligible only when:</p>
<ul class="text-muted" style="margin-top: 0; margin-bottom: 0.75rem;">
    <li><strong>Every</strong> raw material in its formula (or for a resale item, the source raw material itself) has been edited by a user at least once (any audit-log entry qualifies — even just adding a note). RMs that have only been imported from CMS and never reviewed block their item. A resale item also needs its composition entered, or a first resale SDS published by hand from the SDS Creation Readiness Check; otherwise its sheet would say it is not hazardous.</li>
    <li>The item <strong>doesn't already have an up-to-date SDS</strong>. If the latest published SDS was published after the most recent change to the formula, raws, constituents, or CAS determinations, there's nothing to republish and it's skipped.</li>
    <?php if ((int) ($ageMonths ?? 0) > 0): ?>
    <li>Or its current SDS is <strong><?= e($agePeriod) ?> old or more</strong> (the 2-year republish, below): it gets a new version anyway, if it shipped in the last <?= (int) \SDS\Controllers\BulkPublishController::AGE_SHIPPED_YEARS ?> years.</li>
    <?php endif; ?>
    <?php if (!empty($hazardRulesAvailable)): ?>
    <li>Or a <strong>global hazard rule</strong> now gives a finished good different hazards than its current SDS (Regulatory Data &rarr; Global Hazard Rules). Only those products are republished, <?= (int) ($ruleCap ?? 0) > 0 ? 'at most ' . (int) $ruleCap . ' per run' : 'all in one run' ?> (Admin Settings), after the other products.</li>
    <?php endif; ?>
</ul>
<p class="text-muted" style="margin-top: 0; margin-bottom: 0.75rem;">If a publish run is stopped or interrupted, products that already got their new English (or Spanish, German) sheets get the remaining languages at the same version on the next run. An alias SDS older than its product's current SDS (an earlier publish could not write it) is published again, in every language, at its next number.</p>
<p class="text-muted" style="margin-top: 0; margin-bottom: 0.75rem;">Resale raw materials marked <strong>No SDS required</strong> (non-chemicals such as pails, lids and colour guides) are skipped: they are never published here and are not listed as blocked.</p>
<p class="text-muted" style="margin-top: 0; margin-bottom: 0.75rem;">Private label documents made from a raw material are built from that raw material's own data. No SDS is ever published under the raw material's own code for them. One is published here when it was never published, the raw material's data changed since, a language is missing, or it is due for the 2-year republish. The raw material must be reviewed, and have its composition entered unless the document was already published by hand.</p>
</details>

<?php $totalEligible = (int) $fgCount + (int) ($resaleCount ?? 0); ?>
<?php $totalAliases  = (int) ($aliasCount ?? 0) + (int) ($resaleAliasCount ?? 0); ?>
<?php $totalPlItems  = (int) ($plItemCount ?? 0); ?>

<?php if (!empty($companyPhoneError)): ?>
<div class="alert alert-danger">
    <strong>Standard, alias and resale SDSs will not be published:</strong> <?= e($companyPhoneError) ?>
    Private label SDSs (they print the manufacturer's own number) are still published, except for products due only for the 2-year republish: those wait for the phone.
    <?php if ((int) ($hazardRules['phone_waiting'] ?? 0) > 0): ?>So do products a global hazard rule change brings.<?php endif; ?>
    <a href="/admin/settings">Open Admin Settings &rarr;</a>
</div>
<?php endif; ?>

<?php if (!empty($hazardRules['halted'])): ?>
<div class="alert alert-danger">
    <strong>Global hazard rules are stopped:</strong> <?= e((string) $hazardRules['halted']) ?>
    No product is republished for a rule until this is fixed.
    <a href="/global-hazard-rules">Open Global Hazard Rules &rarr;</a>
</div>
<?php endif; ?>

<div class="grid-2col" style="align-items: start;">
<div class="card" style="min-width: 0;">
    <h2>Publish Summary</h2>
    <table class="table table-sm kv-table">
        <tr><td>Eligible Finished Goods (all raws user-reviewed):</td><td><?= (int) $fgCount ?></td></tr>
        <?php if (($blockedCount ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Blocked FGs (at least one raw is unreviewed):</td><td><?= (int) $blockedCount ?></td></tr>
        <?php endif; ?>
        <?php if (($aliasCount ?? 0) > 0): ?>
        <tr><td>Aliases (for eligible FGs):</td><td><?= (int) $aliasCount ?></td></tr>
        <?php endif; ?>
        <?php if ($totalPlItems > 0): ?>
        <tr><td>Private label documents (for eligible products):</td><td><?= $totalPlItems ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($rmPlBlockedCount ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Private label documents made from raw materials that cannot be published:</td><td><?= (int) $rmPlBlockedCount ?></td></tr>
        <?php endif; ?>
        <?php if (($resaleCount ?? 0) > 0 || ($resaleBlockedCount ?? 0) > 0 || ($resaleAliasCount ?? 0) > 0): ?>
        <tr><td colspan="2" style="text-align: left; padding-left: 0.75rem; padding-top: 0.75rem; font-weight: 600;">Resale items (sold as-is, 100% of source RM):</td></tr>
        <tr><td style="padding-left: 1.75rem;">Eligible resale RMs:</td><td><?= (int) ($resaleCount ?? 0) ?></td></tr>
            <?php if (($resaleBlockedCount ?? 0) > 0): ?>
        <tr class="kv-warn"><td style="padding-left: 1.75rem;">Blocked resale RMs (unreviewed, or no composition):</td><td><?= (int) $resaleBlockedCount ?></td></tr>
            <?php endif; ?>
            <?php if (($resaleAliasCount ?? 0) > 0): ?>
        <tr><td style="padding-left: 1.75rem;">Resale aliases:</td><td><?= (int) $resaleAliasCount ?></td></tr>
            <?php endif; ?>
        <?php endif; ?>
        <tr><td>Languages (publish order):</td><td><?= (int) $langCount ?> (<?= e(strtoupper(implode(', ', $publishOrder ?? $languages))) ?>)</td></tr>
        <?php if (($incompleteCount ?? 0) > 0): ?>
        <tr><td>Products missing languages or alias SDSs of their current version (completed at that version):</td><td><?= (int) $incompleteCount ?></td></tr>
        <?php endif; ?>
        <?php // Alias SDSs left behind by their product's current version (2026-12-22): BulkPublishController::aliasCatchUpReport(). ?>
        <?php if (!empty($aliasCatchUp['due'])): ?>
        <tr><td><strong>Alias SDSs behind their product's current version (<?= !empty($aliasCatchUp['phone_waiting']) ? 'waiting for the company emergency phone' : 'included above; published again at their next number, every language' ?>):</strong></td><td><?= count($aliasCatchUp['due']) ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($aliasCatchUp['held'])): ?>
        <tr><td><strong>Alias SDSs behind their product's current version, held after a failed publish (tried again after <?= (int) \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS ?> hours):</strong></td><td><?= count($aliasCatchUp['held']) ?></td></tr>
        <?php endif; ?>
        <?php $ageDueTotal = (int) ($age['due_fg'] ?? 0) + (int) ($age['due_resale'] ?? 0) + (int) ($age['due_pl'] ?? 0); ?>
        <?php if ($ageDueTotal > 0): ?>
        <tr><td>Due for the 2-year republish (included above):</td><td><?= $ageDueTotal ?> (<?= (int) $age['due_fg'] ?> finished goods, <?= (int) $age['due_resale'] ?> resale items<?= (int) ($age['due_pl'] ?? 0) > 0 ? ', ' . (int) $age['due_pl'] . ' private label documents made from raw materials' : '' ?>)</td></tr>
        <?php endif; ?>
        <?php // Global hazard rules (migration 078): BulkPublishController::hazardRuleReport(). ?>
        <?php if ((int) ($hazardRuleCount ?? 0) > 0): ?>
        <tr><td>Global hazard rule changes (finished goods, included above; published after the others):</td><td><?= (int) $hazardRuleCount ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($hazardRules['deferred'] ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Global hazard rule changes waiting for the next runs (at most <?= (int) $hazardRules['cap'] ?> per run, Admin Settings):</td><td><?= (int) $hazardRules['deferred'] ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($hazardRules['retry'])): ?>
        <tr class="kv-warn"><td>Global hazard rule changes held after a failed republish (tried again after <?= (int) \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS ?> hours):</td><td><?= count($hazardRules['retry']) ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($hazardRules['phone_waiting'] ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Global hazard rule changes waiting for the company emergency phone (nothing is published for them until it is entered):</td><td><?= (int) $hazardRules['phone_waiting'] ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($hazardRules['unchecked'] ?? 0) > 0): ?>
        <tr><td>Published products not checked against the global hazard rules yet (their SDS is being read):</td><td><?= (int) $hazardRules['unchecked'] ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($hazardRules['unreadable'] ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Published products that could not be checked against the global hazard rules (their current SDS has no stored Section 2; a republish records them):</td><td><?= (int) $hazardRules['unreadable'] ?></td></tr>
        <?php endif; ?>
        <?php // SDS Wording (migration 080): BulkPublishController::wordingReport(). ?>
        <?php if (!empty($wordingChanges['due'])): ?>
        <tr><td>New SDS wording (sent for republishing on the SDS Wording page; included above, published last):</td><td><?= count($wordingChanges['due']) ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($wordingChanges['retry'])): ?>
        <tr class="kv-warn"><td>New SDS wording, held after a failed publish (tried again after <?= (int) \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS ?> hours):</td><td><?= count($wordingChanges['retry']) ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($wordingChanges['blocked'])): ?>
        <tr class="kv-warn"><td>New SDS wording waiting, because the product cannot be published now (reasons below):</td><td><?= count($wordingChanges['blocked']) ?></td></tr>
        <?php endif; ?>
        <?php if ((int) ($wordingChanges['phone_waiting'] ?? 0) > 0): ?>
        <tr class="kv-warn"><td>New SDS wording waiting for the company emergency phone:</td><td><?= (int) $wordingChanges['phone_waiting'] ?></td></tr>
        <?php endif; ?>
        <?php // A blank company phone: only the private label documents are generated (buildWorkItems). ?>
        <tr class="kv-total"><td>Total PDFs to Generate:</td><td class="nowrap"><?= (!empty($companyPhoneError) ? $totalPlItems : $totalEligible + $totalAliases + $totalPlItems) * (int) $langCount ?><?= ($incompleteCount ?? 0) > 0 ? ' + missing languages' : '' ?></td></tr>
    </table>

    <?php if (!empty($hazardRuleList) || !empty($hazardRules['retry'])): ?>
    <details style="margin-top: 0.5rem;">
        <summary>Global hazard rule changes (<?= (int) ($hazardRuleCount ?? 0) + count($hazardRules['retry'] ?? []) ?>)</summary>
        <p class="text-muted" style="margin: 0.5rem 0 0;">A global hazard rule gives these finished goods different hazards than their current SDS. Each gets a new version (change summary "<?= e(\SDS\Controllers\BulkPublishController::RULE_CHANGE_SUMMARY) ?>") with its aliases and private label documents. Customers who get SDSs when they change receive it with their next shipment.</p>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <tr><th>Finished good</th><th>Version</th><th>Change</th></tr>
            <?php foreach ($hazardRuleList ?? [] as $r): ?>
            <tr>
                <td><a href="/sds/<?= (int) $r['id'] ?>"><?= e((string) $r['code']) ?></a></td>
                <td>v<?= (int) $r['version'] ?></td>
                <td class="text-muted"><?= e((string) $r['change']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php foreach (array_slice($hazardRules['retry'] ?? [], 0, 200) as $r): ?>
            <tr>
                <td><a href="/sds/<?= (int) $r['id'] ?>"><?= e((string) $r['code']) ?></a></td>
                <td>v<?= (int) $r['version'] ?></td>
                <td class="text-muted"><?= e((string) $r['change']) ?>. Held: its new version failed<?= !empty($r['failed_at']) ? ' ' . e(\SDS\Services\PublishClock::display((string) $r['failed_at'], 'm/d/Y H:i')) : '' ?> (<?= e((string) $r['reason']) ?>); tried again <?= (int) \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS ?> hours after the failure.</td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if ((int) ($hazardRuleCount ?? 0) > count($hazardRuleList ?? []) || count($hazardRules['retry'] ?? []) > 200): ?>
        <p class="text-muted">First 200 shown.</p>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if (!empty($wordingChanges['due']) || !empty($wordingChanges['retry']) || !empty($wordingChanges['blocked'])): ?>
    <details style="margin-top: 0.5rem;">
        <summary>New SDS wording (<?= count($wordingChanges['due']) + count($wordingChanges['retry']) + count($wordingChanges['blocked']) ?>)</summary>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <tr><th>Product</th><th>Why</th></tr>
            <?php foreach (array_slice($wordingChanges['due'], 0, 200) as $r): ?>
            <tr><td><?= e($r['code']) ?></td><td class="text-muted"><?= e($r['reason']) ?></td></tr>
            <?php endforeach; ?>
            <?php foreach (array_slice($wordingChanges['retry'], 0, 200) as $r): ?>
            <tr><td><?= e($r['code']) ?></td><td class="text-muted">Held: its publish failed<?= !empty($r['failed_at']) ? ' ' . e(\SDS\Services\PublishClock::display((string) $r['failed_at'], 'm/d/Y H:i')) : '' ?> (<?= e($r['reason']) ?>).</td></tr>
            <?php endforeach; ?>
            <?php foreach (array_slice($wordingChanges['blocked'], 0, 200) as $r): ?>
            <tr><td><?= e($r['code']) ?></td><td class="text-muted">Waiting: <?= e($r['reason']) ?></td></tr>
            <?php endforeach; ?>
        </table>
        <?php if (max(count($wordingChanges['due']), count($wordingChanges['retry']), count($wordingChanges['blocked'])) > 200): ?><p class="text-muted">First 200 shown.</p><?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if (!empty($aliasCatchUp['due']) || !empty($aliasCatchUp['held'])): ?>
    <details style="margin-top: 0.5rem;">
        <summary>Alias SDSs behind their product's current version (<?= count($aliasCatchUp['due'] ?? []) + count($aliasCatchUp['held'] ?? []) ?>)</summary>
        <p class="text-muted" style="margin: 0.5rem 0 0;">Each alias SDS below is older than its product's current SDS: an earlier publish could not write it. Bulk publish publishes it again in every language at its next number, with the product's current data. Customers who get SDSs when they change receive it with their next shipment.</p>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <tr><th>Alias SDS</th><th>Product</th><th>Note</th></tr>
            <?php foreach (array_slice(array_merge($aliasCatchUp['due'] ?? [], $aliasCatchUp['held'] ?? []), 0, 200) as $r): ?>
            <tr>
                <td><?= e((string) $r['code']) ?></td>
                <td><a href="<?= $r['type'] === 'resale' ? '/sds-review?rm_id=' . (int) $r['id'] : '/sds/' . (int) $r['id'] ?>"><?= e((string) $r['product']) ?></a></td>
                <td class="text-muted"><?php if (array_key_exists('reason', $r)): ?>Held: its publish failed<?= !empty($r['failed_at']) ? ' ' . e(\SDS\Services\PublishClock::display((string) $r['failed_at'], 'm/d/Y H:i')) : '' ?> (<?= e((string) $r['reason']) ?>); tried again <?= (int) \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS ?> hours after the failure.<?php elseif (!empty($aliasCatchUp['phone_waiting'])): ?>Waiting for the company emergency phone.<?php else: ?>Published again at the next run.<?php endif; ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if (count($aliasCatchUp['due'] ?? []) + count($aliasCatchUp['held'] ?? []) > 200): ?>
        <p class="text-muted">First 200 shown.</p>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if (!empty($resaleBlocked)): ?>
    <details style="margin-top: 0.5rem;">
        <summary>Why the <?= (int) $resaleBlockedCount ?> resale item(s) are blocked</summary>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <?php $canFlagNoSds = can_edit('rm_sds_not_required'); ?>
            <?php foreach ($resaleBlocked as $b): ?>
            <tr>
                <td><a href="/sds-review?rm_id=<?= (int) $b['rm_id'] ?>"><?= e((string) ($b['printed_code'] ?? $b['base_code'])) ?></a></td>
                <td class="text-muted"><?= e((string) ($b['reason'] ?? '')) ?></td>
                <?php if ($canFlagNoSds): ?>
                <td style="white-space: nowrap;">
                    <!-- Migration 064: quick "No SDS required" for a non-chemical -->
                    <form method="POST" action="/raw-materials/<?= (int) $b['rm_id'] ?>/sds-requirement" style="display: inline;"
                          onsubmit="return confirm(<?= e(json_encode('Mark ' . ($b['printed_code'] ?? $b['base_code']) . ' as No SDS required (not a chemical)? It will be left off resale SDS publishing, GHS labels, the SDS send queue and the SDS worklists.')) ?>);">
                        <?= csrf_field() ?>
                        <input type="hidden" name="sds_not_required" value="1">
                        <input type="hidden" name="return_to" value="/bulk-publish">
                        <button type="submit" class="btn btn-sm btn-outline" title="Mark this item No SDS required">Not a chemical</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if ((int) $resaleBlockedCount > count($resaleBlocked)): ?>
        <p class="text-muted">First <?= count($resaleBlocked) ?> shown.</p>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if (!empty($rmPlBlocked)): ?>
    <?php // Migration 077: BulkPublishController::computeRawMaterialPrivateLabels() 'blocked'. ?>
    <details style="margin-top: 0.5rem;">
        <summary>Why the <?= (int) $rmPlBlockedCount ?> private label document(s) made from raw materials are not published</summary>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <?php foreach ($rmPlBlocked as $b): ?>
            <tr>
                <td><a href="/private-label/items/<?= (int) $b['pl_item_id'] ?>/history"><?= e((string) $b['code']) ?></a>
                    <br><small class="text-muted"><?= e((string) $b['manufacturer']) ?>, made from raw material
                    <a href="/raw-materials/<?= (int) $b['rm_id'] ?>/edit"><?= e((string) $b['product_code']) ?></a></small></td>
                <td class="text-muted"><?= e((string) ($b['reason'] ?? '')) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if ((int) $rmPlBlockedCount > count($rmPlBlocked)): ?>
        <p class="text-muted">First <?= count($rmPlBlocked) ?> shown.</p>
        <?php endif; ?>
    </details>
    <?php endif; ?>

    <?php if ($totalEligible === 0 && (int) ($incompleteCount ?? 0) === 0 && (int) ($rmPlCount ?? 0) === 0): ?>
        <p class="text-muted">No eligible items. Edit the raw materials used in your formulas (any save counts) to make them eligible. Resale items also need their composition entered.</p>
    <?php else: ?>

        <form id="publish-form" class="form-actions">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-primary" id="start-btn">Publish All SDS</button>
        </form>

        <!-- Progress bar area (hidden initially) -->
        <div id="publish-progress" style="display: none; margin-top: 1.5rem;">
            <div class="progress-head">
                <strong>Publish progress</strong>
                <span id="progress-pct" class="progress-pct">0%</span>
                <button type="button" id="stop-btn" class="btn btn-sm btn-danger">Stop</button>
            </div>
            <div class="progress">
                <div id="progress-bar" class="progress-bar"></div>
            </div>
            <p id="progress-message" class="text-muted" style="margin-top: 0.5rem; font-size: 0.85rem;">Preparing...</p>
        </div>

        <!-- Complete area (hidden until done) -->
        <div id="publish-complete" style="display: none; margin-top: 1.5rem;">
            <!-- These boxes are shown and refilled by the script below, so their
                 x hides the box (data-close-hides) instead of removing it. The
                 summary box's x shows only when the script turns it red (a
                 failed run or failed items); a green summary has none. -->
            <div id="complete-alert" class="alert alert-success">
                <button type="button" class="btn-close" id="complete-close" data-close-hides="complete-alert" aria-label="Close" title="Close" hidden>&times;</button>
                <strong id="complete-heading">Bulk Publish Complete!</strong>
                <span id="complete-message"></span>
            </div>
            <div id="publish-errors" style="display: none; margin-top: 0.5rem;">
                <div class="alert alert-danger alert-dismissible">
                    <button type="button" class="btn-close" data-close-hides="publish-errors" aria-label="Close" title="Close">&times;</button>
                    <strong>Some items failed:</strong>
                    <ul id="error-list" style="margin: 0.5rem 0 0 0; padding-left: 1.5rem;"></ul>
                </div>
            </div>
            <div id="publish-logs" style="display: none; margin-top: 0.5rem;">
                <div class="alert alert-danger alert-dismissible" style="padding-bottom: 0;">
                    <button type="button" class="btn-close" data-close-hides="publish-logs" aria-label="Close" title="Close">&times;</button>
                    <strong>Worker Logs</strong>
                    <div id="log-entries" style="margin-top: 0.5rem;"></div>
                </div>
            </div>
        </div>

        <!-- Error area (hidden unless error) -->
        <div id="publish-error" style="display: none; margin-top: 1.5rem;">
            <div class="alert alert-danger alert-dismissible">
                <button type="button" class="btn-close" data-close-hides="publish-error" aria-label="Close" title="Close">&times;</button>
                <strong>Publish Failed:</strong> <span id="error-message"></span>
            </div>
        </div>

    <?php endif; ?>
</div>

<?php
// 2-year republish (owner, 2026-12-15): BulkPublishController::ageReport().
$ageRowLink = static function (array $r): string {
    return match ($r['type']) {
        'resale' => '/sds-review?rm_id=' . (int) $r['id'],
        'pl'     => '/private-label/items/' . (int) $r['id'] . '/history',   // its Republish button
        default  => '/sds/' . (int) $r['id'],
    };
};
$ageTypeLabel = ['fg' => 'Finished good', 'resale' => 'Resale', 'pl' => 'Private label'];
$ageLists = [
    'due'     => ['Due now', 'SDSs due for the 2-year republish', (int) ($age['phone_waiting'] ?? 0) > 0
        ? 'Waiting for the company emergency phone (Admin Settings): these are not published until it is entered. Then the next bulk publish run publishes them, like any update. Until then customers get the current SDS.'
            . ((int) ($age['due_pl'] ?? 0) > 0 ? ' The private label documents in this list are published anyway: they print the manufacturer\'s number.' : '')
        : 'Published by the next bulk publish run, like any update.'],
    'blocked' => ['Over ' . ($agePeriod ?? '2 years') . ' old but blocked', 'SDSs over ' . ($agePeriod ?? '2 years') . ' old that bulk publish cannot publish', 'Fix what blocks them; the next run then republishes them.'],
    'retry'   => ['Failed, tried again after ' . \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS . ' hours', 'SDSs whose 2-year republish failed', 'Each is tried again ' . \SDS\Controllers\BulkPublishController::AGE_RETRY_HOURS . ' hours after it failed. Until then customers get the current SDS.'],
    'frozen'  => ['Frozen private label documents over ' . ($agePeriod ?? '2 years') . ' old', 'Frozen private label documents over ' . ($agePeriod ?? '2 years') . ' old', '"Automatically republish with the base product" is off for these (Frozen), so bulk publish never republishes them. Use the Republish button on the item, or tick that box. Private label documents are not emailed to customers.'],
];
?>
<div class="card" id="age-republish" style="min-width: 0;">
    <h2>2-year republish</h2>
    <?php if ((int) ($ageMonths ?? 0) <= 0): ?>
    <p class="text-muted">Off. Admin Settings &rarr; <strong>Republish SDSs older than (months)</strong> is 0.</p>
    <?php else: ?>
    <p class="text-muted">An SDS whose current version was first published <?= e($agePeriod) ?> ago or more (on or before <?= e(\SDS\Services\PublishClock::display($age['cutoff'] ?? null, 'm/d/Y H:i')) ?>) gets a new version, when bulk publish can publish the item and it shipped in the last <?= (int) \SDS\Controllers\BulkPublishController::AGE_SHIPPED_YEARS ?> years (its own code, a pack size, an alias or a private label code). Its aliases and private label documents get one too. Customers who get SDSs when they change receive it with their next shipment. The period is set in Admin Settings (<strong>Republish SDSs older than (months)</strong>).</p>
    <?php if (empty($autoBulkPublish) || empty($cmsSyncEnabled)): ?>
    <div class="alert alert-warning">
        <?php if (empty($cmsSyncEnabled)): ?>
        "Enable CMS sync" is off (Admin Settings), so these SDSs are only republished when someone clicks <strong>Publish All SDS</strong>. Shipments are not imported or emailed automatically until it is turned back on.
        <?php else: ?>
        "Auto-run Bulk SDS Publish after every CMS sync" is off (Admin Settings), so these SDSs are only republished when someone clicks <strong>Publish All SDS</strong>. Until then a shipment of such an item is sent its current SDS.
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <table class="table table-sm kv-table">
        <tr><td>Due now:</td><td><?= (int) ($age['due_fg'] ?? 0) + (int) ($age['due_resale'] ?? 0) + (int) ($age['due_pl'] ?? 0) ?></td></tr>
        <?php if ((int) ($age['phone_waiting'] ?? 0) > 0): ?>
        <tr class="kv-warn"><td>Waiting for the company emergency phone (not published until it is entered):</td><td><?= (int) $age['phone_waiting'] ?></td></tr>
        <?php endif; ?>
        <tr<?= count($age['blocked'] ?? []) > 0 ? ' class="kv-warn"' : '' ?>><td><?= e($ageLists['blocked'][0]) ?>:</td><td><?= count($age['blocked'] ?? []) ?></td></tr>
        <tr<?= count($age['retry'] ?? []) > 0 ? ' class="kv-warn"' : '' ?>><td><?= e($ageLists['retry'][0]) ?>:</td><td><?= count($age['retry'] ?? []) ?></td></tr>
        <tr><td><?= e($ageLists['frozen'][0]) ?>:</td><td><?= count($age['frozen'] ?? []) ?></td></tr>
        <tr><td>Over <?= e($agePeriod) ?> old, not shipped in the last <?= (int) \SDS\Controllers\BulkPublishController::AGE_SHIPPED_YEARS ?> years (left as they are):</td><td><?= (int) ($age['unshipped'] ?? 0) ?></td></tr>
    </table>
    <?php foreach ($ageLists as $key => [$short, $title, $note]): ?>
        <?php $rows = $age[$key] ?? []; if ($rows === []) { continue; } ?>
    <details style="margin-top: 0.5rem;">
        <summary><?= e($title) ?> (<?= count($rows) ?>)</summary>
        <p class="text-muted" style="margin: 0.5rem 0 0;"><?= e($note) ?></p>
        <table class="table table-sm" style="margin-top: 0.5rem;">
            <tr><th>Item</th><th>Type</th><th>Version</th><th>First published</th><?= $key === 'due' ? '' : '<th>Why</th>' ?></tr>
            <?php foreach (array_slice($rows, 0, 200) as $r): ?>
            <tr>
                <td><a href="<?= e($ageRowLink($r)) ?>"><?= e((string) $r['code']) ?></a></td>
                <td><?= e($ageTypeLabel[$r['type']] ?? $r['type']) ?></td>
                <td>v<?= (int) $r['version'] ?></td>
                <td><?= e(\SDS\Services\PublishClock::display($r['first_published_at'] ?? null, 'm/d/Y')) ?></td>
                <?php if ($key !== 'due'): ?>
                <td class="text-muted"><?= e((string) ($r['reason'] ?? '')) ?><?= !empty($r['failed_at']) ? ' (failed ' . e(\SDS\Services\PublishClock::display((string) $r['failed_at'], 'm/d/Y H:i')) . ')' : '' ?><?= $key === 'blocked' ? ' ' . e($r['type'] === 'pl' ? 'Private label documents are not emailed.' : (empty($r['sends_held']) ? 'Its current SDS is still sent.' : 'Until then its SDS emails are held in SDSs Not Sent.')) : '' ?></td>
                <?php endif; ?>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if (count($rows) > 200): ?>
        <p class="text-muted">First 200 shown.</p>
        <?php endif; ?>
    </details>
    <?php endforeach; ?>
    <?php endif; ?>
</div>
</div><?php // .grid-2col ?>

<script>
(function() {
    'use strict';

    var form           = document.getElementById('publish-form');
    var btn            = document.getElementById('start-btn');
    var stopBtn        = document.getElementById('stop-btn');
    var progressEl     = document.getElementById('publish-progress');
    var barEl          = document.getElementById('progress-bar');
    var pctEl          = document.getElementById('progress-pct');
    var msgEl          = document.getElementById('progress-message');
    var completeEl     = document.getElementById('publish-complete');
    var completeAlert  = document.getElementById('complete-alert');
    var completeClose  = document.getElementById('complete-close');
    var completeHeading = document.getElementById('complete-heading');
    var completeMsgEl  = document.getElementById('complete-message');
    var errorsEl       = document.getElementById('publish-errors');
    var errorListEl    = document.getElementById('error-list');
    var logsEl         = document.getElementById('publish-logs');
    var logEntriesEl   = document.getElementById('log-entries');
    var errorEl        = document.getElementById('publish-error');
    var errorMsgEl     = document.getElementById('error-message');

    if (!form) return;

    // The start button enqueues a job through BulkPublishQueue and
    // returns its id. We then poll /bulk-publish/queue/{id}/status —
    // reading job row fields instead of token-based progress files —
    // so the UI works the same whether we're the runner or queued
    // behind another active run.
    var currentJobId = null;

    form.addEventListener('submit', function(e) {
        e.preventDefault();
        btn.disabled = true;
        btn.textContent = 'Starting...';
        progressEl.style.display = 'block';
        completeEl.style.display = 'none';
        errorEl.style.display    = 'none';
        errorsEl.style.display   = 'none';
        logsEl.style.display     = 'none';
        msgEl.textContent = 'Queuing job...';
        barEl.style.width = '0%';
        barEl.className = 'progress-bar';
        pctEl.textContent = '0%';

        var formData = new FormData(form);

        fetch('/bulk-publish/start', {
            method: 'POST',
            body: formData
        })
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (data.error) {
                showError(data.error);
                return;
            }
            currentJobId = data.job_id;
            pollJobStatus(currentJobId);
        })
        .catch(function(err) {
            showError('Network error: ' + err.message);
        });
    });

    // Stop button = force-fail the running job + SIGTERM any surviving
    // workers. Takes effect via the queue's force-fail endpoint.
    if (stopBtn) {
        stopBtn.addEventListener('click', function() {
            if (!currentJobId) return;
            if (!confirm('Stop this bulk publish?\n\nAlready-published SDSs are kept. Surviving publish-worker processes are sent SIGTERM — each finishes its current item before exiting.')) return;
            stopBtn.disabled   = true;
            stopBtn.textContent = 'Stopping…';

            var fd = new FormData();
            var csrf = document.querySelector('input[name="_csrf_token"]');
            if (csrf) fd.append('_csrf_token', csrf.value);

            fetch('/bulk-publish/queue/' + currentJobId + '/force-fail', {
                method: 'POST',
                body:   fd,
                redirect: 'manual'
            })
            .catch(function () { /* redirect on success, ignore */ })
            .finally(function () {
                // Poll will pick up the 'failed' status on next tick.
            });
        });
    }

    function pollJobStatus(jobId) {
        var interval = setInterval(function () {
            fetch('/bulk-publish/queue/' + jobId + '/status')
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.error) {
                    clearInterval(interval);
                    showError(data.error);
                    return;
                }
                var job = data.job || {};
                var status   = job.status || 'pending';
                var total    = parseInt(job.work_items_count || 0, 10);
                var pub      = parseInt(job.published_count  || 0, 10);
                var failed   = parseInt(job.failed_count     || 0, 10);
                var done     = pub + failed;
                var pct      = total > 0 ? Math.round((done / total) * 1000) / 10 : 0;

                barEl.style.width = pct + '%';
                pctEl.textContent = pct + '%';
                msgEl.textContent = buildStatusMessage(status, job, done, total, pub, failed);

                if (status === 'completed' || status === 'failed') {
                    clearInterval(interval);
                    var hasProblem = (status === 'failed') || failed > 0;

                    barEl.style.width = '100%';
                    barEl.className = 'progress-bar ' + (hasProblem ? 'is-danger' : 'is-success');
                    pctEl.textContent = '100%';

                    completeHeading.textContent = (status === 'failed') ? 'Bulk Publish Failed' : 'Bulk Publish Complete!';
                    // Red summary: an x (hides this box only; the next run
                    // shows it again). Green summary: no x, like other
                    // success boxes in a page.
                    completeAlert.className = 'alert ' + (hasProblem ? 'alert-danger alert-dismissible' : 'alert-success');
                    completeClose.hidden = !hasProblem;
                    completeAlert.style.display = '';
                    completeMsgEl.textContent = ' ' + pub + ' PDFs published'
                        + (failed > 0 ? ', ' + failed + ' failed' : '') + '.';
                    completeEl.style.display = 'block';

                    if (job.error_message) {
                        errorListEl.innerHTML = '';
                        var li = document.createElement('li');
                        li.textContent = job.error_message;
                        errorListEl.appendChild(li);
                        errorsEl.style.display = 'block';
                    }

                    btn.disabled = false;
                    btn.textContent = 'Publish All SDS';
                }
            })
            .catch(function () { /* network blip — keep polling */ });
        }, 2000);
    }

    function buildStatusMessage(status, job, done, total, pub, failed) {
        if (status === 'pending') {
            return 'Queued as job #' + job.id + ' — waiting for an available runner.';
        }
        if (status === 'running') {
            if (total > 0) {
                var langsDone = doneLanguages(job);
                return 'Running job #' + job.id + ': ' + done + ' / ' + total + ' items ('
                    + pub + ' published, ' + failed + ' failed).'
                    + (langsDone.length ? ' ' + langsDone.join(', ') + ' done.' : '');
            }
            return 'Running job #' + job.id + ': computing eligibility...';
        }
        if (status === 'completed') return 'Job #' + job.id + ' completed.';
        if (status === 'failed')    return 'Job #' + job.id + ' failed: ' + (job.error_message || 'see logs');
        return 'Job #' + job.id + ' — ' + status;
    }

    // Language passes finished so far (bulk_publish_jobs.language_progress,
    // migration 065), in publish order: e.g. ['English'].
    function doneLanguages(job) {
        var names = {en: 'English', es: 'Spanish', de: 'German', fr: 'French'};
        var out = [];
        try {
            var p = job.language_progress ? JSON.parse(job.language_progress) : null;
            (p && p.order ? p.order : []).forEach(function (lang) {
                var pass = p.passes ? p.passes[lang] : null;
                if (pass && pass.done_at) {
                    out.push(names[lang] || String(lang).toUpperCase());
                }
            });
        } catch (e) { /* older job or no data */ }
        return out;
    }

    function showError(msg) {
        errorMsgEl.textContent = msg;
        errorEl.style.display = 'block';
        progressEl.style.display = 'none';
        btn.disabled = false;
        btn.textContent = 'Publish All SDS';
    }
})();
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
