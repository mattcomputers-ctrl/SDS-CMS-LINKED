<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * GHS Labels > Manage lists (owner, 2026-12-18; migration 076).
 * SpanishLabelListsController::index(). The importers (IMPORTADOR) and the
 * product types (PRODUCTO) the Mexico / South America label is printed
 * from. Add and Remove for admins and users with full access to Label
 * Templates.
 */
$available    = $available ?? false;
$importers    = $importers ?? [];
$productTypes = $productTypes ?? [];
$canEdit      = $canEdit ?? false;
$confirm = static fn(string $text): string => e((string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
?>

<p class="text-muted" style="margin-top:0">
    <a href="/labels">&larr; GHS Labels</a>
</p>

<p>
    The Mexico / South America label (the box on GHS Labels, OL835 template only) prints the importer and the product type picked from these lists.
    The importer's name prints after IMPORTADOR:, then its address, one line per line as typed here.
    Include the importer's telephone number on a line (GHS labels name the importer with its address and telephone number).
    The product type prints after PRODUCTO:.
    Type them as they should print, in Spanish, with accents (for example TINTAS PARA LITOGRAFÍA).
    Removing an entry does not change labels already printed.
</p>

<?php if (!$available): ?>
    <div class="alert alert-warning">These lists need migration 076: run <code>update.sh</code>.</div>
<?php elseif (!$canEdit): ?>
    <p class="text-muted">Only admins and users with full access to Label Templates can add or remove entries.</p>
<?php endif; ?>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0">Importers (IMPORTADOR) (<?= count($importers) ?>)</h3>
    <?php if ($importers === []): ?>
        <p class="text-muted">No importers yet.</p>
    <?php else: ?>
    <table class="table table-sm">
        <thead><tr><th>Name</th><th>Address (as printed)</th><th>Added</th><?php if ($canEdit): ?><th>Actions</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($importers as $imp): ?>
            <tr>
                <td><strong><?= e((string) $imp['name']) ?></strong></td>
                <td><?= implode('<br>', array_map('e', \SDS\Services\SpanishLabelLists::addressLines((string) $imp['address']))) ?></td>
                <td style="white-space:nowrap">
                    <?= e(\SDS\Services\PublishClock::display((string) ($imp['created_at'] ?? ''), 'm/d/Y')) ?>
                    <?php if (!empty($imp['created_by_name'])): ?><br><small class="text-muted"><?= e((string) $imp['created_by_name']) ?></small><?php endif; ?>
                </td>
                <?php if ($canEdit): ?>
                <td style="white-space:nowrap">
                    <form method="POST" action="/labels/es-lists/importers/<?= (int) $imp['id'] ?>/remove" style="display:inline"
                          onsubmit="return confirm(<?= $confirm('Remove importer ' . $imp['name'] . ' from the list? It can no longer be picked for a Mexico / South America label. Labels already printed are not affected.') ?>);">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline">Remove</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <?php if ($canEdit && $available): ?>
    <form method="POST" action="/labels/es-lists/importers" style="margin-top:12px">
        <?= csrf_field() ?>
        <h4 style="margin:0 0 6px">Add an importer</h4>
        <div class="form-group">
            <label for="es-imp-name">Name</label>
            <input type="text" id="es-imp-name" name="name" class="input" maxlength="<?= (int) \SDS\Services\SpanishLabelLists::MAX_NAME ?>" required
                   placeholder="IMPORTADORA EJEMPLO S.A. DE C.V." style="min-width:320px">
        </div>
        <div class="form-group">
            <label for="es-imp-address">Address, one line per printed line (up to <?= (int) \SDS\Services\SpanishLabelLists::MAX_ADDRESS_LINES ?> lines), with a telephone line</label>
            <textarea id="es-imp-address" name="address" rows="4" style="font-size:0.9rem;min-width:320px"
                      placeholder="AV. EJEMPLO 123, COL. CENTRO&#10;06000 CIUDAD DE MÉXICO, CDMX&#10;MÉXICO  TEL. +52 55 0000 0000"></textarea>
        </div>
        <button type="submit" class="btn btn-primary">Add importer</button>
    </form>
    <?php endif; ?>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0">Product types (PRODUCTO) (<?= count($productTypes) ?>)</h3>
    <?php if ($productTypes === []): ?>
        <p class="text-muted">No product types yet.</p>
    <?php else: ?>
    <table class="table table-sm">
        <thead><tr><th>Product type (as printed)</th><th>Added</th><?php if ($canEdit): ?><th>Actions</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($productTypes as $pt): ?>
            <tr>
                <td><strong><?= e((string) $pt['name']) ?></strong></td>
                <td style="white-space:nowrap">
                    <?= e(\SDS\Services\PublishClock::display((string) ($pt['created_at'] ?? ''), 'm/d/Y')) ?>
                    <?php if (!empty($pt['created_by_name'])): ?><br><small class="text-muted"><?= e((string) $pt['created_by_name']) ?></small><?php endif; ?>
                </td>
                <?php if ($canEdit): ?>
                <td style="white-space:nowrap">
                    <form method="POST" action="/labels/es-lists/product-types/<?= (int) $pt['id'] ?>/remove" style="display:inline"
                          onsubmit="return confirm(<?= $confirm('Remove product type ' . $pt['name'] . ' from the list? It can no longer be picked for a Mexico / South America label. Labels already printed are not affected.') ?>);">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline">Remove</button>
                    </form>
                </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <?php if ($canEdit && $available): ?>
    <form method="POST" action="/labels/es-lists/product-types" style="margin-top:12px">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="es-pt-name">Add a product type</label>
            <input type="text" id="es-pt-name" name="name" class="input" maxlength="<?= (int) \SDS\Services\SpanishLabelLists::MAX_PRODUCT_TYPE ?>" required
                   placeholder="TINTAS PARA LITOGRAFÍA" style="min-width:320px">
        </div>
        <button type="submit" class="btn btn-primary">Add product type</button>
    </form>
    <?php endif; ?>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
