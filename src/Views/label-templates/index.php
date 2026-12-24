<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/** A label side in inches, no trailing zeros: 6", 1.5625". */
$inches = static fn($mm): string => rtrim(rtrim(number_format((float) $mm / 25.4, 4), '0'), '.') . '"';
$perSheet = static fn(array $t): string => (int) $t['cols'] . ' × ' . (int) $t['rows'] . ' (' . (int) $t['cols'] * (int) $t['rows'] . ')';
?>

<div class="toolbar">
    <p class="text-muted" style="margin: 0; flex: 1;">Manage label sheet templates and field layouts for GHS label printing.
       The template marked <span class="badge badge-success">Default</span> is pre-selected on the
       GHS Labels page. <strong>Archive</strong> a template to stop offering it there; it stays here and can be restored.</p>
    <?php if ($canEdit): ?>
    <a href="/label-templates/create" class="btn btn-primary">+ New Template</a>
    <?php endif; ?>
</div>

<div class="card">
    <?php if (empty($templates)): ?>
        <p class="text-muted">No label templates found. Create one to get started.</p>
    <?php else: ?>
        <table class="table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Description</th>
                    <th>Label Size</th>
                    <th title="Columns × rows (labels per sheet)">Per Sheet</th>
                    <th class="col-actions col-actions-wrap">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($templates as $t): ?>
                <tr>
                    <td>
                        <strong><?= e($t['name']) ?></strong>
                        <?php if ($t['is_default']): ?>
                            <span class="badge badge-success">Default</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($t['description']) ?></td>
                    <td class="nowrap"><?= e($inches($t['label_width'])) ?> &times; <?= e($inches($t['label_height'])) ?></td>
                    <td class="nowrap"><?= e($perSheet($t)) ?></td>
                    <td class="col-actions col-actions-wrap"><div class="row-actions">
                        <a href="/label-templates/<?= (int) $t['id'] ?>/edit" class="btn btn-sm btn-outline"><?= $canEdit ? 'Edit' : 'View' ?></a>
                        <?php if ($canEdit): ?>
                        <?php if (!$t['is_default']): ?>
                        <form method="POST" action="/label-templates/<?= (int) $t['id'] ?>/set-default" style="display: inline;">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline">Set as Default</button>
                        </form>
                        <?php endif; ?>
                        <?php if ($canArchive && count($templates) > 1): ?>
                        <form method="POST" action="/label-templates/<?= (int) $t['id'] ?>/archive" style="display: inline;">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline">Archive</button>
                        </form>
                        <?php endif; ?>
                        <form method="POST" action="/label-templates/<?= (int) $t['id'] ?>/delete" style="display: inline;"
                              onsubmit="return confirm('Delete this template for good? Archive keeps it and can be undone.')">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                        </form>
                        <?php endif; ?>
                    </div></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if (!empty($archived)): ?>
<div class="card" id="archivedTemplates">
    <h3>Archived</h3>
    <p class="text-muted">Not offered on the GHS Labels page. Restore brings a template back with its layout as it was.</p>
    <table class="table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Description</th>
                <th>Label Size</th>
                <th title="Columns × rows (labels per sheet)">Per Sheet</th>
                <th>Archived</th>
                <th class="col-actions col-actions-wrap">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($archived as $t): ?>
            <tr>
                <td><strong><?= e($t['name']) ?></strong></td>
                <td><?= e($t['description']) ?></td>
                <td class="nowrap"><?= e($inches($t['label_width'])) ?> &times; <?= e($inches($t['label_height'])) ?></td>
                <td class="nowrap"><?= e($perSheet($t)) ?></td>
                <td class="nowrap"><?= e(format_date((string) $t['archived_at'])) ?></td>
                <td class="col-actions col-actions-wrap"><div class="row-actions">
                    <?php if ($canEdit): ?>
                    <form method="POST" action="/label-templates/<?= (int) $t['id'] ?>/restore" style="display: inline;">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-primary">Restore</button>
                    </form>
                    <?php endif; ?>
                    <a href="/label-templates/<?= (int) $t['id'] ?>/edit" class="btn btn-sm btn-outline"><?= $canEdit ? 'Edit' : 'View' ?></a>
                    <?php if ($canEdit): ?>
                    <form method="POST" action="/label-templates/<?= (int) $t['id'] ?>/delete" style="display: inline;"
                          onsubmit="return confirm('Delete this archived template for good? It cannot be restored after that.')">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                    </form>
                    <?php endif; ?>
                </div></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
