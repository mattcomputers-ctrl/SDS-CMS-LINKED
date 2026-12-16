<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="card" style="margin-bottom: 20px;">
    <h3>Import Complete</h3>

    <table class="table" style="max-width: 550px;">
        <tbody>
            <tr>
                <td><strong>Finished goods created</strong></td>
                <td><span class="badge badge-success"><?= count($results['fg_created']) ?></span></td>
            </tr>
            <tr>
                <td><strong>Finished goods skipped (already existed)</strong></td>
                <td><span class="badge badge-muted"><?= count($results['fg_skipped']) ?></span></td>
            </tr>
            <tr>
                <td><strong>Formulas created (new)</strong></td>
                <td><span class="badge badge-success"><?= (int) $results['formulas_created'] ?></span></td>
            </tr>
            <tr>
                <td><strong>Formulas updated (revised in CMS)</strong></td>
                <td><span class="badge badge-warning"><?= (int) $results['formulas_updated'] ?></span></td>
            </tr>
            <tr>
                <td><strong>Formulas skipped (unchanged)</strong></td>
                <td><span class="badge badge-muted"><?= (int) $results['formulas_skipped'] ?></span></td>
            </tr>
            <tr>
                <td><strong>Raw materials created</strong></td>
                <td><span class="badge badge-success"><?= count($results['rm_created']) ?></span>
                    <?php if (!empty($results['rm_gl_group_created_by_group'])): ?><small class="text-muted"> &middot; not in formulas: <?php
                        $parts = [];
                        foreach ($results['rm_gl_group_created_by_group'] as $group => $n) {
                            $parts[] = (int) $n . ' ' . e((string) $group);
                        }
                        echo implode(', ', $parts);
                    ?></small><?php endif; ?></td>
            </tr>
            <tr>
                <td><strong>Raw materials skipped (already existed)</strong></td>
                <td><span class="badge badge-muted"><?= count($results['rm_skipped']) ?></span></td>
            </tr>
            <tr>
                <td><strong>Raw materials refreshed (description / supplier / code)</strong></td>
                <td><span class="badge badge-muted"><?= number_format((int) ($results['rm_refreshed'] ?? 0)) ?></span></td>
            </tr>
            <tr>
                <td><strong>Product families changed (raw materials + finished goods)</strong></td>
                <td><span class="badge badge-muted"><?= number_format((int) ($results['families_changed'] ?? 0)) ?></span>
                    <?php if (!empty($results['families_bumped_rms'])): ?><small class="text-muted"> &middot; <?= (int) $results['families_bumped_rms'] ?> raw material(s) flagged for re-publish</small><?php endif; ?></td>
            </tr>
            <tr>
                <td><strong>Aliases created</strong></td>
                <td><span class="badge badge-success"><?= (int) ($results['aliases_created'] ?? 0) ?></span></td>
            </tr>
            <tr>
                <td><strong>Aliases updated</strong></td>
                <td><span class="badge badge-muted"><?= (int) ($results['aliases_updated'] ?? 0) ?></span></td>
            </tr>
            <tr>
                <td><strong>Shipment records imported</strong></td>
                <td><span class="badge badge-success"><?= number_format((int) ($results['shipments_imported'] ?? 0)) ?></span></td>
            </tr>
            <tr>
                <td><strong>Customers created</strong></td>
                <td><span class="badge badge-success"><?= (int) ($results['customers_created'] ?? 0) ?></span></td>
            </tr>
        </tbody>
    </table>
</div>

<?php if (!empty($results['errors'])): ?>
<!-- Owner, 2026-12-16: stays until closed (x), so the errors can be read and copied. -->
<div class="alert alert-warning alert-dismissible" id="import-errors" style="margin-bottom: 20px;">
    <button type="button" class="btn-close" aria-label="Close" title="Close">&times;</button>
    <strong><?= count($results['errors']) ?> error(s) during import:</strong>
    <ul style="margin-top: 8px;">
        <?php foreach ($results['errors'] as $error): ?>
            <li><?= e($error) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if (!empty($results['rm_flagged_in_formula'])): ?>
<!-- Migration 064: recipes that use raw materials marked No SDS required -->
<div class="alert alert-warning" style="margin-bottom: 20px;">
    <strong>CMS recipes use <?= count($results['rm_flagged_in_formula']) ?> item(s) marked No SDS required:</strong>
    <?= e(implode(', ', $results['rm_flagged_in_formula'])) ?>.
    Formulas are not changed by the mark, so their data still feeds those finished goods' SDSs. Check that each one belongs in the recipe
    (<a href="/cms-import/incomplete">Incomplete Raw Materials</a> lists the products).
</div>
<?php endif; ?>

<?php if (!empty($results['incomplete_materials'])): ?>
<div class="card">
    <h3>Raw Materials Needing Details</h3>
    <p class="text-muted">These raw materials were imported but have no constituents saved yet. Sorted by the number of finished goods that depend on them — highest impact first.</p>

    <table class="table">
        <thead>
            <tr>
                <th>Internal Code</th>
                <th>Product Name</th>
                <th title="Finished goods whose formula tree transitively contains this raw material">FGs Using</th>
                <th title="Finished goods that reference this raw material directly in their formula">Direct</th>
                <th>Imported</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($results['incomplete_materials'] as $rm): ?>
            <tr>
                <td><strong><?= e($rm['internal_code']) ?></strong>
                    <?php if (!empty($rm['sds_not_required'])): ?>
                        <span class="badge badge-muted" title="Marked No SDS required, but a current formula uses it: its data still feeds that finished good's SDS">No SDS required</span>
                    <?php endif; ?></td>
                <td><?= e($rm['supplier_product_name'] ?? '—') ?></td>
                <td><strong><?= (int) ($rm['fg_total_count'] ?? 0) ?></strong></td>
                <td><span class="text-muted"><?= (int) ($rm['fg_direct_count'] ?? 0) ?></span></td>
                <td><?= e(\SDS\Services\PublishClock::display($rm['created_at'] ?? null, 'Y-m-d H:i:s')) ?></td>
                <td>
                    <a href="/raw-materials/<?= (int) $rm['id'] ?>/edit" class="btn btn-sm btn-primary">Add Details</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div style="margin-top: 20px;">
    <a href="/cms-import" class="btn btn-outline">Back to CMS Import</a>
    <a href="/finished-goods" class="btn btn-outline">View Finished Goods</a>
    <a href="/raw-materials" class="btn btn-outline">View Raw Materials</a>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
