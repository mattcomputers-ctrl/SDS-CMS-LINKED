<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<p class="page-intro">
    Supplier SDSs older than <strong><?= (int) $staleDays ?> days</strong>,
    or never confirmed, grouped by supplier.
</p>
<details class="help-details">
<summary>How this list works</summary>
<p class="text-muted">
    One row per raw material <em>and</em> supplier &mdash;
    a material sourced from two vendors appears under each. Grouped by
    supplier so one email per vendor can cover all their stale SDSs. Change
    the threshold in <a href="/admin/settings">Admin &gt; Settings</a>.
    Items marked No SDS required (not chemicals) are not listed.
</p>
</details>
<?php
// Migration 064: quick "Not a chemical" button (POST to the flag endpoint,
// which checks the capability and CSRF, then comes back here).
$canFlagNoSds = can_edit('rm_sds_not_required');
// Dates as m/d/Y: a DATE column is a local date (no time zone shift).
$mdY = static function (?string $date): string {
    $date = trim((string) $date);
    $ts = $date !== '' && !str_starts_with($date, '0000-00-00') ? strtotime($date) : false;
    return $ts !== false ? date('m/d/Y', $ts) : $date;
};
?>

<?php if ($total === 0): ?>
    <div class="alert alert-success"><strong>All caught up.</strong> No raw materials currently exceed the staleness threshold.</div>
<?php else: ?>

<p class="text-muted"><?= (int) $total ?> stale SDS<?= $total === 1 ? '' : 's' ?> across <?= count($grouped) ?> supplier<?= count($grouped) === 1 ? '' : 's' ?>.</p>

<?php foreach ($grouped as $supplier => $items): ?>
    <div class="card" style="margin-bottom: 1rem;">
        <h3 style="margin-top: 0;"><?= e($supplier) ?> <span class="text-muted" style="font-weight: normal; font-size: 0.85rem;">(<?= count($items) ?>)</span></h3>

        <table class="table table-sm">
            <thead>
                <tr>
                    <th>Internal Code</th>
                    <th>Product Description</th>
                    <th>Supplier Product Code</th>
                    <th>Last Confirmed</th>
                    <th class="num">Age</th>
                    <th>SDS on File</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $rm): ?>
                <?php
                    $confirmed = $rm['sds_last_confirmed_at'];
                    $ageDays   = $confirmed
                        ? (int) ((time() - strtotime($confirmed)) / 86400)
                        : null;
                ?>
                <tr>
                    <td><strong><?= e($rm['internal_code']) ?></strong></td>
                    <td><?= e($rm['supplier_product_name'] ?? '') ?></td>
                    <td><?= e($rm['supplier_product_code'] ?? '') ?: '<span class="text-muted">—</span>' ?></td>
                    <td>
                        <?php if ($confirmed): ?>
                            <?= e($mdY($confirmed)) ?>
                        <?php else: ?>
                            <span class="text-muted">Never</span>
                        <?php endif; ?>
                    </td>
                    <td class="num">
                        <?php if ($ageDays !== null): ?>
                            <?= $ageDays ?> day<?= $ageDays === 1 ? '' : 's' ?>
                        <?php else: ?>
                            <em class="text-muted">unknown</em>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($rm['file_date_received'])): ?>
                            <?= e($mdY($rm['file_date_received'])) ?>
                        <?php elseif (!empty($rm['file_uploaded_at'])): ?>
                            <small class="text-muted">uploaded <?= e(\SDS\Services\PublishClock::display($rm['file_uploaded_at'], 'm/d/Y')) ?></small>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td style="white-space: nowrap;">
                        <a href="/raw-materials/<?= (int) $rm['id'] ?>/edit" class="btn btn-sm btn-primary">Edit RM</a>
                        <?php // Per-supplier confirm: stamps only this supplier's current
                              // SDS row. No button when the RM has no SDS on file at all —
                              // there is nothing to confirm; upload one instead. ?>
                        <?php if (can_edit('raw_materials') && !empty($rm['sds_id'])): ?>
                        <form method="POST"
                              action="/raw-materials/sds-version/<?= (int) $rm['sds_id'] ?>/confirm-current"
                              style="display: inline;"
                              onsubmit="return confirm('Confirm the <?= e($supplier) ?> SDS for <?= e($rm['internal_code']) ?> is still current?');">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline">Mark Current</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($canFlagNoSds): ?>
                        <?php $noSdsMsg = 'Mark ' . (string) $rm['internal_code'] . ' as not a chemical (No SDS required)? It stays in the system, but it is left off'
                                        . ' SDS publishing, GHS labels, the SDS send queue and the SDS worklists, including this list.'; ?>
                        <form method="POST"
                              action="/raw-materials/<?= (int) $rm['id'] ?>/sds-requirement"
                              style="display: inline;"
                              onsubmit="return confirm(<?= e((string) json_encode($noSdsMsg, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>);">
                            <?= csrf_field() ?>
                            <input type="hidden" name="sds_not_required" value="1">
                            <input type="hidden" name="return_to" value="/stale-rm-sds">
                            <button type="submit" class="btn btn-sm btn-outline" title="Mark No SDS required: pails, lids, colour guides, tools">Not a chemical</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>

<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
