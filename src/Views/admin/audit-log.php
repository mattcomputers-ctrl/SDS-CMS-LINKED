<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="toolbar">
    <form method="GET" action="/admin/audit-log" class="search-form">
        <select name="entity_type">
            <option value="">All Entities</option>
            <?php foreach (['raw_material', 'finished_good', 'formula', 'sds_version', 'manufacturer', 'private_label_item', 'private_label_sds', 'global_hazard_rule', 'sds_wording', 'user', 'settings'] as $et): ?>
                <option value="<?= $et ?>" <?= ($filters['entity_type'] === $et) ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $et))) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="action">
            <option value="">All Actions</option>
            <?php foreach (['create', 'update', 'delete', 'publish', 'login', 'logout'] as $a): ?>
                <option value="<?= $a ?>" <?= ($filters['action'] === $a) ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $a))) ?></option>
            <?php endforeach; ?>
        </select>
        <label class="search-label">From <input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
        <label class="search-label">To <input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
        <button type="submit" class="btn btn-sm">Filter</button>
        <?php if (($filters['entity_type'] ?? '') !== '' || ($filters['action'] ?? '') !== '' || ($filters['from'] ?? '') !== '' || ($filters['to'] ?? '') !== ''): ?>
            <a href="/admin/audit-log" class="btn btn-sm btn-outline">Clear</a>
        <?php endif; ?>
    </form>
</div>

<p class="text-muted"><?= $total ?> entries found.</p>

<table class="table table-sm">
    <thead>
        <tr><th>Time</th><th>User</th><th>Action</th><th>Entity</th><th>ID</th><th>Details</th></tr>
    </thead>
    <tbody>
    <?php if (empty($entries)): ?>
        <tr><td colspan="6" class="table-empty">No audit entries match these filters.</td></tr>
    <?php endif; ?>
    <?php foreach ($entries as $e): ?>
        <tr>
            <td><?= \SDS\Services\PublishClock::display($e['timestamp'], 'm/d/Y H:i:s') ?></td>
            <td><?= e($e['user_display_name'] ?? $e['username'] ?? 'System') ?></td>
            <?php
            $act = (string) $e['action'];
            $actBadge = match (true) {
                str_contains($act, 'delete') || str_contains($act, 'purge') => ' badge-error',
                str_contains($act, 'publish')                                => ' badge-success',
                $act === 'create' || $act === 'activate'                     => ' badge-info',
                default                                                      => '',
            };
            ?>
            <td><span class="badge<?= $actBadge ?>"><?= e($e['action']) ?></span></td>
            <td><?= e($e['entity_type']) ?></td>
            <td><?= e($e['entity_id']) ?></td>
            <td>
                <?php if ($e['diff_json']): ?>
                    <details>
                        <summary>Diff</summary>
                        <pre class="trace-data"><?= e(json_encode(json_decode($e['diff_json'], true), JSON_PRETTY_PRINT)) ?></pre>
                    </details>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php include dirname(__DIR__) . '/partials/pagination.php'; ?>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
