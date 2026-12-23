<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="toolbar">
    <form method="GET" action="/admin/sds-versions" class="search-form">
        <input type="text" name="search" value="<?= e($search ?? '') ?>" placeholder="Search by product code, alias, or description...">
        <button type="submit" class="btn btn-sm">Search</button>
        <?php if (!empty($search)): ?><a href="/admin/sds-versions" class="btn btn-sm btn-outline">Clear</a><?php endif; ?>
    </form>
</div>

<details class="help-details">
    <summary>How Delete and Restore work</summary>
    <p>Delete hides a sheet; Restore brings it back. Bulk SDS Publish treats a deleted sheet of a product's current version as missing: its next run publishes that language again (when it can publish the product). Once it has, Restore is refused for the deleted sheet, so there are never two live sheets of one version. The sheet published again keeps its version number. When the deleted sheet is the English one, a customer who already had that version is sent it again with their next shipment. A Spanish, French or German sheet that bulk publish publishes again is not sent again. An alias sheet still missing a language when it ships is published again by the send itself, as a new version in every language, and is sent.</p>
</details>

<table class="table">
    <thead>
        <tr><th>Product</th><th>Alias</th><th>Version</th><th>Lang</th><th>Status</th><th>Published By</th><th>Date</th><th>Deleted?</th><th class="col-actions">Actions</th></tr>
    </thead>
    <tbody>
    <?php if (empty($versions)): ?>
        <tr><td colspan="9" class="table-empty"><?= !empty($search) ? 'No SDS versions match your search.' : 'No SDS versions found.' ?></td></tr>
    <?php endif; ?>
    <?php foreach ($versions as $v): ?>
        <tr class="<?= (int) $v['is_deleted'] ? 'row-deleted' : '' ?>">
            <td>
                <?php if (!empty($v['finished_good_id'])): ?>
                    <a href="/sds/<?= (int) $v['finished_good_id'] ?>"><?= e($v['product_code']) ?></a>
                <?php else: ?>
                    <a href="/sds-review?rm_id=<?= (int) $v['raw_material_id'] ?>"><?= e($v['product_code']) ?></a>
                    <span class="badge badge-muted" title="Resale SDS made from a raw material">Resale</span>
                    <?php if (!empty($v['rm_sds_not_required'])): ?><span class="badge badge-muted" title="The raw material is marked No SDS required: this sheet is not sent; retire it if it should not be downloadable">No SDS required</span><?php endif; ?>
                <?php endif; ?>
            </td>
            <td><?= !empty($v['alias_customer_code']) ? e($v['alias_customer_code']) : '<span class="text-muted">—</span>' ?></td>
            <td>v<?= (int) $v['version'] ?></td>
            <td><?= e(strtoupper($v['language'])) ?></td>
            <td><span class="badge badge-<?= $v['status'] ?>"><?= e($v['status']) ?></span></td>
            <td><?= e($v['published_by_name'] ?? '—') ?></td>
            <td><?= \SDS\Services\PublishClock::display($v['published_at'] ?? $v['created_at'], 'm/d/Y H:i') ?></td>
            <td><?= (int) $v['is_deleted'] ? '<span class="text-danger">Yes</span>' : '<span class="text-muted">—</span>' ?></td>
            <td class="col-actions">
                <?php if ((int) $v['is_deleted']): ?>
                    <form method="POST" action="/admin/sds-versions/<?= (int) $v['id'] ?>/restore" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline">Restore</button>
                    </form>
                <?php else: ?>
                    <a href="/sds/version/<?= (int) $v['id'] ?>/trace" class="btn btn-sm btn-outline">Trace</a>
                    <form method="POST" action="/admin/sds-versions/<?= (int) $v['id'] ?>/delete" class="inline-form"
                          onsubmit="return confirm('Soft-delete this SDS version? If it is a current sheet, the next bulk publish publishes this language again.')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
