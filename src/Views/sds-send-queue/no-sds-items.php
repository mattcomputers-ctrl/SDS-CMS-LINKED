<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * SDSs Not Sent > No SDS required items (owner, 2026-12-17; migration 075).
 * NoSdsItemsController::index(). One table (NoSdsItems::pageRows()): the
 * list entries and the raw materials marked with their own flag. Both have
 * Remove for users with the rm_sds_not_required capability (owner,
 * 2026-12-17: "Make it so an admin can go and remove things from the no sds
 * required list if we need to do that.").
 */
$available = $available ?? false;
$rows      = $rows ?? [];
$coverage  = $coverage ?? [];
$flagBases = $flagBases ?? [];
$canEdit   = $canEdit ?? false;
$codeList = static function (array $codes, int $max = 8): string {
    $shown = array_slice($codes, 0, $max);
    return e(implode(', ', $shown)) . (count($codes) > $max ? ' and ' . (count($codes) - $max) . ' more' : '');
};
?>

<p class="text-muted" style="margin-top:0">
    <a href="/sds-send-queue">&larr; SDSs Not Sent</a>
</p>

<p class="page-intro">
    Items here need no SDS: packaging, services and other things that are not chemicals.
    Their shipments are never sent an SDS and never listed on SDSs Not Sent.
    They are left out of the SDS Not Sent emails and of every report.
</p>
<details class="help-details">
<summary>What a mark covers, and what Remove does</summary>
<p class="text-muted">
    A mark covers the code's pack sizes: 5LBPT also covers 5LBPT-50. The part before the first hyphen counts, so 55GM-SS is marked as 55GM.
    A code with no hyphen, such as 3.5GP LID, is marked as it is.
    A product with a formula cannot be marked. A raw material's code sets the raw material's own "No SDS required" flag instead (kind "Raw material" below).
    Admins can add or remove items. Remove on a raw material clears its flag, the same as on its edit page.
    After a Remove, new shipments of the item are queued for an SDS again. Shipments already checked are not queued again.
    For a resale raw material whose resale SDS cannot be published yet (no composition, or not reviewed), new shipments are held on SDSs Not Sent until it is published. The confirm box says which case applies.
</p>
</details>

<?php if (!$available): ?>
    <div class="alert alert-warning">This list needs migration 075: run <code>update.sh</code>. Raw materials can still be marked on their edit page.</div>
<?php endif; ?>

<?php if ($canEdit && $available): ?>
<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0">Add items</h3>
    <form method="POST" action="/sds-send-queue/no-sds-items" onsubmit="return confirm('Mark these items &quot;No SDS required&quot;? Their shipments are not sent an SDS, they are left off the reports, and their rows on SDSs Not Sent are cleared.');">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="no-sds-codes">Item codes, one per line</label>
            <textarea id="no-sds-codes" name="codes" rows="6" style="max-width:420px" placeholder="5LBPT&#10;3.5GP&#10;3.5GP LID&#10;CC FEE" required></textarea>
        </div>
        <div class="form-group">
            <label for="no-sds-note">Note (optional)</label>
            <input type="text" id="no-sds-note" name="note" maxlength="<?= (int) \SDS\Services\NoSdsItems::MAX_NOTE ?>" placeholder="e.g. packaging" style="max-width:420px">
        </div>
        <button type="submit" class="btn btn-primary">Mark No SDS required</button>
    </form>
</div>
<?php elseif (!$canEdit): ?>
    <p class="text-muted">Only admins and users with the "Mark items No SDS required" permission can add or remove items.</p>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0">No SDS required items (<?= count($rows) ?>)</h3>
    <?php if ($rows === []): ?>
        <p class="text-muted" style="margin-bottom:0">No items yet.</p>
    <?php else: ?>
    <table class="table table-sm">
        <thead>
            <tr>
                <th>Item</th>
                <th>Kind</th>
                <th>Covers</th>
                <th>Note</th>
                <th>Added</th>
                <?php if ($canEdit): ?><th>Actions</th><?php endif; ?>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <?php
            $isRm = $row['kind'] === \SDS\Services\NoSdsItems::KIND_RAW_MATERIAL;
            $key  = (string) $row['key'];
            $cov  = $coverage[$key] ?? ['shipped' => [], 'aliases' => []];
            // A raw material's flag covers the shipments of its base only on the first raw material of the base,
            // and never when the base is a product with a formula (RawMaterial::sdsNotRequiredBases()).
            $isRep      = $isRm && (int) ($row['rep_id'] ?? 0) === (int) $row['id'];
            $coversBase = !$isRm || ($isRep && isset($flagBases[$key]));
            $removeUrl  = $isRm
                ? '/sds-send-queue/no-sds-items/raw-material/' . (int) $row['id'] . '/remove'
                : '/sds-send-queue/no-sds-items/' . (int) $row['id'] . '/remove';
            $confirmText = \SDS\Services\NoSdsItems::removeConfirmText((string) $row['kind'], (string) $row['code'], !empty($row['is_resale']), !empty($row['resale_blocked']), ($isRm && !$isRep) ? (string) ($row['rep_code'] ?? '') : null);
            ?>
            <tr>
                <td>
                    <?php if ($isRm): ?>
                        <a href="/raw-materials/<?= (int) $row['id'] ?>/edit"><strong><?= e((string) $row['code']) ?></strong></a>
                        <?php if (!empty($row['supplier_product_name'])): ?><br><small class="text-muted"><?= e((string) $row['supplier_product_name']) ?></small><?php endif; ?>
                    <?php else: ?>
                        <strong><?= e((string) $row['code']) ?></strong>
                        <?php if (!empty($row['description'])): ?><br><small class="text-muted"><?= e((string) $row['description']) ?></small><?php endif; ?>
                        <?php if (!empty($row['formula_product'])): ?>
                            <br><span class="badge badge-error" title="A product with a formula always needs an SDS">Ignored: <?= e((string) $row['formula_product']) ?> is a product with a formula</span>
                        <?php elseif (!empty($row['own_product'])): ?>
                            <br><span class="badge badge-error" title="Our own products always need an SDS">Ignored: <?= e((string) $row['own_product']) ?> is one of our products</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
                <td style="white-space:nowrap"><?= $isRm ? (!empty($row['is_resale']) ? 'Resale raw material' : 'Raw material') : 'Item' ?></td>
                <td>
                    <?php if ($coversBase): ?>
                        <?= e($key) ?> and every <?= e($key) ?>-... code
                        <?php if ($cov['shipped'] !== []): ?><br><small>Shipped as: <?= $codeList($cov['shipped']) ?></small><?php endif; ?>
                        <?php if ($cov['aliases'] !== []): ?><br><small>Aliases: <?= $codeList($cov['aliases']) ?></small><?php endif; ?>
                    <?php elseif (!$isRep): ?>
                        <small class="text-muted">This raw material only. Shipments of <?= e($key) ?> follow raw material <?= e((string) ($row['rep_code'] ?? '')) ?>.</small>
                    <?php else: ?>
                        <small class="text-muted">This raw material only. <?= e($key) ?> is a product with a formula, so its shipments still need an SDS.</small>
                    <?php endif; ?>
                </td>
                <td><?= e((string) ($row['note'] ?? '')) ?></td>
                <td style="white-space:nowrap">
                    <?= e(\SDS\Services\PublishClock::display((string) ($row['created_at'] ?? ''), 'm/d/Y')) ?>
                    <?php if (!empty($row['created_by_name'])): ?><br><small class="text-muted"><?= e((string) $row['created_by_name']) ?></small><?php endif; ?>
                </td>
                <?php if ($canEdit): ?>
                <td style="white-space:nowrap">
                    <form method="POST" action="<?= e($removeUrl) ?>" style="display:inline"
                          onsubmit="return confirm(<?= e((string) json_encode($confirmText, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>);">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
