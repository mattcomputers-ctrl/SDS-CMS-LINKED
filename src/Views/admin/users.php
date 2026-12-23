<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="toolbar">
    <form method="GET" action="/admin/users" class="search-form">
        <input type="text" name="search" value="<?= e($filters['search']) ?>" placeholder="Search users...">
        <button type="submit" class="btn btn-sm">Filter</button>
    </form>
    <a href="/admin/users/create" class="btn btn-primary">+ Add User</a>
</div>

<table class="table">
    <thead>
        <tr><th>Username</th><th>Display Name</th><th>Email</th><th>Permission Group</th><th>Active</th><th>Notifications</th><th>Last Login</th><th class="col-actions">Actions</th></tr>
    </thead>
    <tbody>
    <?php if (empty($items)): ?>
        <tr><td colspan="8" class="table-empty">No users found.</td></tr>
    <?php endif; ?>
    <?php foreach ($items as $item): ?>
        <tr<?= (int) $item['is_active'] ? '' : ' class="row-inactive"' ?>>
            <td><strong><?= e($item['username']) ?></strong></td>
            <td><?= e($item['display_name']) ?></td>
            <td><?= $item['email'] ? e($item['email']) : '<span class="text-muted">—</span>' ?></td>
            <td>
                <?php
                $userGroups = \SDS\Services\PermissionService::getUserGroups((int) $item['id']);
                if ($userGroups) {
                    $g = $userGroups[0];
                    echo e($g['name']);
                    if ((int) $g['is_admin']) {
                        echo ' <span class="badge badge-admin">Admin</span>';
                    }
                } else {
                    echo '<span class="text-muted">—</span>';
                }
                ?>
            </td>
            <td><?= (int) $item['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-muted">Inactive</span>' ?></td>
            <td>
                <?php
                $notes = array_filter([
                    !empty($item['notify_sds_not_sent']) ? 'SDS not sent' : null,
                    !empty($item['notify_missing_info']) ? 'Missing info' : null,
                ]);
                echo $notes ? e(implode(', ', $notes)) : '<span class="text-muted">—</span>';
                ?>
            </td>
            <td><?= $item['last_login'] ? format_date($item['last_login'], 'm/d/Y H:i') : 'Never' ?></td>
            <td class="col-actions"><a href="/admin/users/<?= (int) $item['id'] ?>/edit" class="btn btn-sm">Edit</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php include dirname(__DIR__) . '/partials/pagination.php'; ?>
<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
