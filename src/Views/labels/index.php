<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<?php if (!empty($aliasRefusal)): ?>
<div class="alert alert-danger" role="alert">
    <?= e((string) $aliasRefusal['message']) ?>
    <a href="<?= e((string) $aliasRefusal['link']) ?>">Print the <?= e((string) $aliasRefusal['own_code']) ?> label.</a>
</div>
<?php endif; ?>

<div class="card">
    <p class="text-muted">Generate GHS-compliant product labels with hazard information, pictograms, and lot tracking.</p>

    <form method="POST" action="/labels/generate" id="labelForm" target="_blank">
        <?= csrf_field() ?>
        <input type="hidden" name="finished_good_id" id="resolved_fg_id">
        <input type="hidden" name="resale_code" id="resolved_resale_code">
        <input type="hidden" name="label_source" id="resolved_label_source">

        <div class="form-group">
            <label for="product_search">Product <span class="text-danger">*</span></label>
            <select id="product_search" class="searchable-select">
                <option value="">— Select a product code or resale code —</option>
                <?php $preselected = false; ?>
                <?php foreach ($products as $p): ?>
                    <?php $isSelected = !$preselected && ($selectedCode ?? '') !== '' && strcasecmp((string) $p['code'], (string) $selectedCode) === 0; ?>
                    <?php $preselected = $preselected || $isSelected; ?>
                    <option value="<?= e($p['type'] . ':' . ($p['type'] === 'fg' ? (string) $p['fg_id'] : $p['resale_code'])) ?>"
                            data-fg-id="<?= $p['type'] === 'fg' ? (int) $p['fg_id'] : '' ?>"
                            data-resale-code="<?= e($p['type'] === 'fg' ? '' : $p['resale_code']) ?>"
                            data-source="<?= e((string) $p['type']) ?>"
                            <?= $isSelected ? 'selected' : '' ?>
                            ><?= e($p['code']) ?> — <?= e($p['description']) ?><?php if ($p['type'] === 'rm'): ?> (resale)<?php endif; ?></option>
                <?php endforeach; ?>
            </select>
            <small class="text-muted">
                Finished goods and resale raw materials, under our own codes.
                GHS labels are the manufacturing labels: they never show a customer code (alias).
                Pack extensions are ignored &mdash; DSS0100 and DSS0100-20 produce identical labels.
            </small>
        </div>

        <?php /* Private label (owner, 2026-12-23/24): product, then the private label manufacturer (if any), then the item; both lists come from /labels/private-label-items when the product changes. */ ?>
        <div id="privateLabelGroup">
            <div class="form-row" style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                <div class="form-group" style="flex: 1 1 240px;">
                    <label for="private_label_manufacturer_id">Private Label Manufacturer</label>
                    <select name="private_label_manufacturer_id" id="private_label_manufacturer_id" class="input" autocomplete="off" disabled>
                        <option value="">Select a product first</option>
                    </select>
                    <small class="text-muted">For a private label only. None prints our own label.</small>
                </div>
                <div class="form-group" style="flex: 1 1 280px;">
                    <label for="private_label_item_id">Private Label Item</label>
                    <select name="private_label_item_id" id="private_label_item_id" class="input" autocomplete="off" disabled>
                        <option value="">&mdash;</option>
                    </select>
                    <small class="text-muted">Prints this item code and description. Our own code stays after the lot number.</small>
                </div>
            </div>
        </div>

        <div class="form-row" style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
            <div class="form-group" style="flex: 0 0 140px;">
                <label for="lot_number">Lot Number <span class="text-danger">*</span></label>
                <input type="text" name="lot_number" id="lot_number" class="input" required
                       pattern="\d{1,12}" maxlength="12" inputmode="numeric"
                       placeholder="e.g. 123456789"
                       title="Lot number must be 1 to 12 digits">
                <small class="text-muted" id="lotHint">Up to 12 digits</small>
            </div>

            <div class="form-group" style="flex: 1; min-width: 180px;">
                <label for="template_id">Label Template <span class="text-danger">*</span></label>
                <select name="template_id" id="template_id" class="input" required>
                    <?php foreach ($templates as $t): ?>
                        <option value="<?= (int) $t['id'] ?>" <?= $t['is_default'] ? 'selected' : '' ?>>
                            <?= e($t['name']) ?> — <?= e($t['description']) ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if (empty($templates)): ?>
                        <option value="" disabled>No templates — create one first</option>
                    <?php endif; ?>
                </select>
                <small class="text-muted"><a href="/label-templates">Manage templates</a></small>
                <?php if (empty($esTemplateIds) && !empty($esArchived)): ?>
                    <small class="text-muted" id="esTemplateMissing" style="display: block;">
                        Mexico / South America (Spanish) labels print on <?= e(\SDS\Services\SpanishLabel::TEMPLATE_NAME) ?>, which is archived:
                        restore it on <a href="/label-templates">Label Templates</a>.
                    </small>
                <?php elseif (empty($esTemplateIds) && !empty($templates)): ?>
                    <?php /* The Mexico / South America label finds the template named OL835 (SpanishLabel::isTemplate()): say so when none has that name. */ ?>
                    <small class="text-muted" id="esTemplateMissing" style="display: block;">
                        Mexico / South America (Spanish) labels print on the template named <?= e(\SDS\Services\SpanishLabel::TEMPLATE_NAME) ?>, and none has that name now:
                        rename it back to <?= e(\SDS\Services\SpanishLabel::TEMPLATE_NAME) ?> on <a href="/label-templates">Label Templates</a>.
                    </small>
                <?php endif; ?>
            </div>

            <div class="form-group" style="flex: 0 0 170px;">
                <label for="net_weight_value">Net Weight</label>
                <div style="display: flex; gap: 0.35rem;">
                    <input type="text" name="net_weight_value" id="net_weight_value" class="input"
                           placeholder="e.g. 5" maxlength="10" inputmode="decimal"
                           style="flex: 1; min-width: 50px;">
                    <?php if (!empty($netWeightUnits)): ?>
                    <select name="net_weight_unit" id="net_weight_unit" class="input" style="flex: 0 0 70px; width: 70px;">
                        <?php foreach ($netWeightUnits as $unit): ?>
                            <option value="<?= e($unit) ?>"><?= e($unit) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <input type="text" name="net_weight_unit" id="net_weight_unit" class="input"
                           placeholder="Unit" maxlength="10" style="flex: 0 0 70px;">
                    <?php endif; ?>
                </div>
                <small class="text-muted" id="netWeightHint">Optional<?php if (empty($netWeightUnits)): ?> — <a href="/admin/settings">configure units</a><?php endif; ?></small>
            </div>

            <div class="form-group" style="flex: 0 0 120px;">
                <label for="sheets">Sheets</label>
                <input type="number" name="sheets" id="sheets" class="input" value="1" min="1" max="500">
                <small class="text-muted">Number of pages</small>
                <small id="totalUnitsHelper" class="text-muted" style="display: none; margin-top: 0.25rem;"></small>
            </div>
        </div>

        <?php /* Mexico / South America (Spanish) label: OL835 only; shown while an OL835 template is picked (owner, 2026-12-17/18). */ ?>
        <div class="form-group" id="esBox" style="margin-top: 0.5rem; display: none;">
            <label style="display: inline-flex; align-items: center; gap: 0.5rem; cursor: pointer;">
                <input type="checkbox" name="es_label" id="es_label" value="1" disabled>
                <span>Mexico / South America (Spanish)</span>
            </label>
            <small class="text-muted" style="display: block;">
                OL835 only. Prints the label in Spanish for Mexico and South America: product type, importer, made in USA, product code, lot,
                manufacturing date (from the lot number) and net contents in kg, with the GHS elements in Spanish. No Prop 65 warning, no company block, no color block.
            </small>
            <div id="esFields" style="display: none; margin-top: 0.5rem; padding: 0.75rem; border: 1px solid #ddd; border-radius: 4px;">
                <?php if (empty($esAvailable)): ?>
                    <div class="alert alert-warning" style="margin: 0;">
                        Mexico / South America labels need migration 076 (the importer and product type lists): run <code>update.sh</code>.
                    </div>
                <?php else: ?>
                <div class="form-row" style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                    <div class="form-group" style="flex: 1; min-width: 200px;">
                        <label for="es_product_code">Product code (CLAVE DEL PRODUCTO) <span class="text-danger">*</span></label>
                        <select name="es_product_code" id="es_product_code" class="input" required disabled>
                            <option value="">— Select a product first —</option>
                        </select>
                        <small class="text-muted" id="esCodeNote">Our code or one of its aliases, without the pack size.</small>
                    </div>
                    <div class="form-group" style="flex: 1; min-width: 200px;">
                        <label for="es_product_type_id">Product type (PRODUCTO) <span class="text-danger">*</span></label>
                        <select name="es_product_type_id" id="es_product_type_id" class="input" required disabled>
                            <?php if (count($esProductTypes) !== 1): ?><option value="">— Select a product type —</option><?php endif; ?>
                            <?php foreach ($esProductTypes as $pt): ?>
                                <option value="<?= (int) $pt['id'] ?>"><?= e((string) $pt['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="flex: 1; min-width: 240px;">
                        <label for="es_importer_id">Importer (IMPORTADOR) <span class="text-danger">*</span></label>
                        <select name="es_importer_id" id="es_importer_id" class="input" required disabled>
                            <?php if (count($esImporters) !== 1): ?><option value="">— Select an importer —</option><?php endif; ?>
                            <?php foreach ($esImporters as $imp): ?>
                                <option value="<?= (int) $imp['id'] ?>"><?= e((string) $imp['name']) ?><?php $first = \SDS\Services\SpanishLabelLists::addressLines((string) $imp['address'])[0] ?? ''; ?><?= $first !== '' ? ' — ' . e($first) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (empty($esImporters)): ?><small class="text-muted">No importers yet: add one on Manage lists.</small><?php endif; ?>
                    </div>
                </div>
                <small class="text-muted">
                    <a href="/labels/es-lists">Manage lists</a> (importers and product types<?= !empty($esCanManage) ? '' : '; admins can add or remove them' ?>).
                    Net weight: a weight in <?= e(\SDS\Services\SpanishLabel::WEIGHT_UNITS_HINT) ?>, printed in kg. The lot number gives the manufacturing date (YYMMDD...).
                </small>
                <?php endif; ?>
            </div>
        </div>

        <div style="display: flex; gap: .75rem 1.5rem; flex-wrap: wrap; align-items: flex-start;">
        <div class="form-group" id="colorBlockGroup" style="flex: 0 0 280px;">
            <label for="color_code">Color Block</label>
            <div style="display: flex; gap: 0.5rem; align-items: center;">
                <span id="colorSwatch" aria-hidden="true"
                      style="display: inline-block; width: 2.4rem; height: 2.4rem; border-radius: 6px; border: 2px solid #000; background: #fff; flex: 0 0 auto;"></span>
                <select name="color_code" id="color_code" class="input" style="max-width: 220px;">
                    <?php foreach ($colorOptions as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <small class="text-muted">A colored ID block printed on the label to help shipping and production identify the product. "No Color" prints no block.</small>
        </div>

        <div class="form-group" id="manufacturerGroup" style="flex: 1 1 280px; max-width: 480px;">
            <label for="manufacturer_id">Manufacturer on Label</label>
            <select name="manufacturer_id" id="manufacturer_id" class="input" autocomplete="off">
                <option value="">None</option>
                <option value="company"><?= e($companyName) ?></option>
                <?php foreach ($manufacturers as $mfg): ?>
                    <option value="<?= (int) $mfg['id'] ?>">
                        <?= e($mfg['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <small class="text-muted">Prints the name, address and phone. Picking a private label manufacturer selects it here; you can change it.</small>
        </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Generate Label PDF</button>
        </div>
    </form>
</div>

<?php if (!empty($templates)): ?>
<div class="card">
    <h3>Available Templates</h3>
    <table class="table">
        <thead>
            <tr><th>Name</th><th>Dimensions</th><th>Labels/Sheet</th><th>Layout</th><th>Default Font</th></tr>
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
                <td><?= number_format((float) $t['label_width'] / 25.4, 4) ?>" &times; <?= number_format((float) $t['label_height'] / 25.4, 4) ?>"</td>
                <td><?= (int) $t['cols'] * (int) $t['rows'] ?></td>
                <td><?= (int) $t['cols'] ?> cols &times; <?= (int) $t['rows'] ?> rows</td>
                <td><?= number_format((float) $t['default_font_size'], 1) ?>pt</td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<details class="card">
    <summary class="card-title">GHS label elements (reference)</summary>
    <ul>
        <li><strong>Product Identifier</strong> — Our item code, after the lot number. On a private label also the customer's item code and description, in their own space</li>
        <li><strong>Signal Word</strong> — "DANGER" or "WARNING", in bold black</li>
        <li><strong>Hazard and Precautionary Statements</strong> — One combined statement area: "Hazard Statements:" and the hazard statements, then on the same line "Precautionary Statements:" and the precautionary statements (prevention, response, storage, disposal). Words only, no H- or P-codes; 6 pt or larger; as many as fit, with a note to see the SDS when some do not. A template has one Hazard &amp; Precautionary Statements field for them. An older template that still has separate hazard and precautionary fields (another field is in the way) fills them as one area, hazard field first. A product with no statements, no signal word and no pictograms prints "Hazard Statements: None required. Precautionary Statements: None required.", and when it is not classified, "Not classified as hazardous under OSHA 29 CFR 1910.1200." Not when its classification calls for statements (for example a hazard override that lists Skin Corrosion but no H-codes): the area then stays blank.</li>
        <li><strong>Pictograms</strong> — GHS hazard pictograms (red diamond symbols). A product with none prints "No GHS pictograms required." in their place. A classified product does not when its classification calls for a pictogram (for example a hazard override that lists Skin Corrosion but no pictogram) or uses a hazard class the system does not know, or when its hazard override has only a Signal Word (no Hazard Class and no H-Code).</li>
        <li><strong>Supplier Identification</strong> — Company name, address, and phone number of the manufacturer picked under Manufacturer on Label. A private label starts with its own manufacturer picked; otherwise none is printed unless you pick one</li>
        <li><strong>Lot Number</strong> — Up to 12-digit production lot identifier</li>
    </ul>
</details>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Unified product search → resolve to the hidden finished_good_id /
    // resale_code inputs the generate endpoint expects.
    var productSelect = document.getElementById('product_search');
    var fgIdInput     = document.getElementById('resolved_fg_id');
    var resaleInput   = document.getElementById('resolved_resale_code');
    var sourceInput   = document.getElementById('resolved_label_source');
    var labelForm     = document.getElementById('labelForm');

    function syncProduct() {
        if (!productSelect) return;
        var opt = productSelect.options[productSelect.selectedIndex];
        if (!opt || !opt.value) {
            fgIdInput.value = '';
            resaleInput.value = '';
            sourceInput.value = '';
            return;
        }
        fgIdInput.value = opt.getAttribute('data-fg-id') || '';
        resaleInput.value = opt.getAttribute('data-resale-code') || '';
        sourceInput.value = opt.getAttribute('data-source') || '';
    }

    if (productSelect) productSelect.addEventListener('change', syncProduct);
    syncProduct();   // a product selected by /labels?code=...

    if (labelForm) {
        labelForm.addEventListener('submit', function(e) {
            if (!fgIdInput.value && !resaleInput.value) {
                e.preventDefault();
                alert('Please select a product.');
            }
        });
    }

    // Color block swatch preview: the block as it prints; dashed for no block.
    var colorSelect = document.getElementById('color_code');
    var colorSwatch = document.getElementById('colorSwatch');
    var colorHex = <?= json_encode($colorHex) ?>;
    function updateSwatch() {
        if (!colorSelect || !colorSwatch) return;
        var hex = colorHex[colorSelect.value];
        colorSwatch.style.background = hex || 'transparent';
        colorSwatch.style.border = hex ? '2px solid #000' : '2px dashed #b5bcc4';
    }
    if (colorSelect) colorSelect.addEventListener('change', updateSwatch);
    updateSwatch();

    // Only allow digits in lot number field
    var lotInput = document.getElementById('lot_number');
    if (lotInput) {
        lotInput.addEventListener('input', function() {
            this.value = this.value.replace(/\D/g, '').slice(0, 12);
        });
    }

    // Template data for labels-per-sheet calculation
    var templateData = <?= json_encode(array_combine(
        array_map(fn($t) => (string) $t['id'], $templates),
        array_map(fn($t) => (int) $t['cols'] * (int) $t['rows'], $templates)
    ), JSON_FORCE_OBJECT) ?>;

    var templateSelect = document.getElementById('template_id');
    var sheetsInput = document.getElementById('sheets');
    var weightInput = document.getElementById('net_weight_value');
    var unitInput = document.getElementById('net_weight_unit');
    var helper = document.getElementById('totalUnitsHelper');

    function updateTotalUnits() {
        var templateId = templateSelect ? templateSelect.value : '';
        var sheets = parseInt(sheetsInput ? sheetsInput.value : '0', 10) || 0;
        var weight = parseFloat(weightInput ? weightInput.value : '') || 0;
        var unit = unitInput ? unitInput.value.trim() : '';

        if (weight > 0 && unit && sheets > 0 && templateId && templateData[templateId]) {
            var labelsPerSheet = templateData[templateId];
            var total = weight * labelsPerSheet * sheets;
            // Format number: remove trailing zeros after decimal
            var formatted = total % 1 === 0 ? total.toString() : total.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
            helper.textContent = 'Total: ' + formatted + ' ' + unit + ' (' + labelsPerSheet + ' labels/sheet × ' + sheets + ' sheets)';
            helper.style.display = 'block';
        } else {
            helper.style.display = 'none';
        }
    }

    if (templateSelect) templateSelect.addEventListener('change', updateTotalUnits);
    if (sheetsInput) sheetsInput.addEventListener('input', updateTotalUnits);
    if (weightInput) weightInput.addEventListener('input', updateTotalUnits);
    if (unitInput) unitInput.addEventListener('change', updateTotalUnits);
    if (unitInput) unitInput.addEventListener('input', updateTotalUnits);

    updateTotalUnits();

    // ── Private label: product, manufacturer, item ─────────────────────
    // The manufacturers are those with an item of the product, the items
    // those of the manufacturer picked; the only item is picked at once.
    // With a manufacturer picked, "Manufacturer on Label" goes to them and
    // offers them, us and None only (the server checks it all again).
    var plMfgSelect = document.getElementById('private_label_manufacturer_id');
    var plSelect = document.getElementById('private_label_item_id');
    var mfgSelect = document.getElementById('manufacturer_id');
    var plRequest = 0;
    var plItems = [];       // the product's items
    var plOff = false;      // the Spanish label is on: no private label
    var plMfg = '';         // the private label manufacturer picked

    function setPlOptions(text, items) {
        plItems = items || [];
        plMfgSelect.innerHTML = '';
        plMfgSelect.add(new Option(text, ''));
        var seen = {};
        plItems.forEach(function(it) {
            if (seen[it.manufacturer_id]) return;
            seen[it.manufacturer_id] = true;
            plMfgSelect.add(new Option(it.manufacturer, it.manufacturer_id));
        });
        fillPlItems();
    }
    function fillPlItems() {
        var own = plMfgSelect.value;
        var mine = plItems.filter(function(it) { return String(it.manufacturer_id) === own; });
        plSelect.innerHTML = '';
        if (mine.length !== 1) {
            plSelect.add(new Option(own ? 'Select the item' : (plItems.length ? 'Select the manufacturer first' : '\u2014'), ''));
        }
        mine.forEach(function(it) {
            plSelect.add(new Option(it.code + (it.description ? ' \u2014 ' + it.description : ''), it.id));
        });
        enablePl();
        syncManufacturers();
        syncColorBlock();
    }
    // No color block on a private label (owner, 2026-12-28) or on the
    // Spanish label (2026-12-18): it hides and is not posted.
    function syncColorBlock() {
        var group = document.getElementById('colorBlockGroup');
        if (!group) return;
        var off = plOff || !!plMfgSelect.value;
        group.style.display = off ? 'none' : '';
        colorSelect.disabled = off;
    }
    // A disabled list is not posted; the item is a must once a manufacturer is picked.
    function enablePl() {
        plMfgSelect.disabled = plOff || !plItems.length;
        plSelect.disabled = plOff || !plMfgSelect.value;
        plSelect.required = !plSelect.disabled;
    }
    function syncManufacturers() {
        if (!mfgSelect) return;
        var own = plMfgSelect.value;
        if (plMfg !== own) {
            if (own) {
                // A customer picked: their name goes on the label (owner,
                // 2026-12-28); None or our company can still be picked after.
                mfgSelect.value = own;
                if (mfgSelect.selectedIndex < 0) mfgSelect.value = '';
            } else if (mfgSelect.value === plMfg) {
                // Dropped (None, or another product): the name goes from the
                // label too, or it would print on the next label of our own.
                mfgSelect.value = '';
            }
            plMfg = own;
        }
        Array.prototype.forEach.call(mfgSelect.options, function(o) {
            var other = !!own && o.value !== '' && o.value !== 'company' && o.value !== own;
            o.disabled = other;
            if (other && o.selected) mfgSelect.value = '';
        });
    }
    function loadPrivateLabels() {
        var req = ++plRequest;
        if (!fgIdInput.value && !resaleInput.value) {
            setPlOptions('Select a product first');
            return;
        }
        setPlOptions('Loading…');
        var q = 'finished_good_id=' + encodeURIComponent(fgIdInput.value) + '&resale_code=' + encodeURIComponent(resaleInput.value) + '&label_source=' + encodeURIComponent(sourceInput.value);
        fetch('/labels/private-label-items?' + q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (req !== plRequest) return;
                if (!d.ok) { setPlOptions(d.message || 'Could not load the private label items'); return; }
                setPlOptions(d.items.length ? 'None (our own label)' : 'None for this product', d.items);
            })
            .catch(function() {
                if (req === plRequest) setPlOptions('Could not load the private label items. Pick the product again.');
            });
    }
    plMfgSelect.addEventListener('change', fillPlItems);
    if (productSelect) productSelect.addEventListener('change', loadPrivateLabels);

    // ── Mexico / South America (Spanish) label ─────────────────────────
    // The box shows only while an OL835 template is picked. Ticked: the
    // three lists show (their fields are posted only then: a disabled
    // field is not sent), the unit list keeps the weight units, the
    // Manufacturer and private label fields hide (no company block and no
    // private label on that label), the Color Block hides and is not posted (no colour block on
    // that label, owner 2026-12-18), and the Product code list is asked for
    // again whenever the product changes. Unticked, the form is as it
    // always was.
    var esTemplateIds = <?= json_encode(array_map('strval', $esTemplateIds ?? [])) ?>;
    var esWeightUnits = <?= json_encode(array_values($esWeightUnits ?? []), JSON_UNESCAPED_UNICODE) ?>;
    var esBox = document.getElementById('esBox');
    var esCheck = document.getElementById('es_label');
    var esFields = document.getElementById('esFields');
    var esCode = document.getElementById('es_product_code');
    var esCodeNote = document.getElementById('esCodeNote');
    var mfgGroup = document.getElementById('manufacturerGroup');
    var plGroup = document.getElementById('privateLabelGroup');
    var netHint = document.getElementById('netWeightHint');
    var lotHint = document.getElementById('lotHint');
    var netHintHtml = netHint ? netHint.innerHTML : '';
    var lotHintText = lotHint ? lotHint.textContent : '';
    var unitSelect = (unitInput && unitInput.tagName === 'SELECT') ? unitInput : null;
    var allUnits = unitSelect ? Array.prototype.map.call(unitSelect.options, function(o) { return o.value; }) : [];
    var unitsFiltered = false;
    var codesRequest = 0;

    function isOl835() {
        return !!templateSelect && esTemplateIds.indexOf(String(templateSelect.value)) !== -1;
    }
    function setFieldsDisabled(group, disabled) {
        if (!group) return;
        Array.prototype.forEach.call(group.querySelectorAll('input, select, textarea'), function(el) { el.disabled = disabled; });
    }
    function fillUnits(list, keep) {
        unitSelect.innerHTML = '';
        list.forEach(function(u) { unitSelect.add(new Option(u, u)); });
        if (keep && list.indexOf(keep) !== -1) unitSelect.value = keep;
    }
    function loadCodes() {
        if (!esCode) return;
        var fg = fgIdInput ? fgIdInput.value : '';
        var rc = resaleInput ? resaleInput.value : '';
        var keep = esCode.value;
        var req = ++codesRequest;
        if (!fg && !rc) {
            esCode.innerHTML = '<option value="">— Select a product first —</option>';
            return;
        }
        esCode.innerHTML = '<option value="">Loading…</option>';
        var q = 'finished_good_id=' + encodeURIComponent(fg) + '&resale_code=' + encodeURIComponent(rc) + '&label_source=' + encodeURIComponent(sourceInput ? sourceInput.value : '');
        fetch('/labels/es-codes?' + q, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function(r) { return r.json(); })
            .then(function(d) {
                if (req !== codesRequest) return;
                esCode.innerHTML = '';
                if (!d.ok) {
                    esCode.add(new Option('— ' + (d.message || 'No codes') + ' —', ''));
                    if (esCodeNote) esCodeNote.textContent = d.message || '';
                    return;
                }
                d.codes.forEach(function(c, i) { esCode.add(new Option(c + (i === 0 ? ' (our code)' : ' (alias)'), c)); });
                if (keep && d.codes.indexOf(keep) !== -1) esCode.value = keep;
                if (esCodeNote) esCodeNote.textContent = d.codes.length > 1
                    ? 'Our code first, then its ' + (d.codes.length - 1) + ' alias code' + (d.codes.length > 2 ? 's' : '') + ', without the pack size.'
                    : 'This product has no aliases: our code, without the pack size.';
            })
            .catch(function() {
                if (req !== codesRequest) return;
                esCode.innerHTML = '<option value="">— Could not load the codes —</option>';
            });
    }
    function applySpanish() {
        if (!esBox) return;
        var on = !!(esCheck && esCheck.checked && isOl835());
        if (esFields) esFields.style.display = on ? '' : 'none';
        setFieldsDisabled(esFields, !on);
        if (mfgGroup) { mfgGroup.style.display = on ? 'none' : ''; setFieldsDisabled(mfgGroup, on); }
        if (plGroup) { plGroup.style.display = on ? 'none' : ''; plOff = on; enablePl(); }
        syncColorBlock();
        if (unitSelect) {
            if (on && !unitsFiltered && esWeightUnits.length > 0) {
                fillUnits(esWeightUnits, unitSelect.value);
                unitsFiltered = true;
            } else if (!on && unitsFiltered) {
                fillUnits(allUnits, unitSelect.value);
                unitsFiltered = false;
            }
        }
        if (weightInput) weightInput.required = on;
        if (netHint) {
            if (on) netHint.textContent = 'Required: a weight (' + <?= json_encode(\SDS\Services\SpanishLabel::WEIGHT_UNITS_HINT) ?> + '), printed in kg';
            else netHint.innerHTML = netHintHtml;
        }
        if (lotHint) lotHint.textContent = on ? 'YYMMDD and the sequence (9 or 10 digits)' : lotHintText;
        if (on) loadCodes();
        updateTotalUnits();
    }
    function syncTemplateBox() {
        if (!esBox || !esCheck) return;
        var show = isOl835();
        esBox.style.display = show ? '' : 'none';
        esCheck.disabled = !show;
        if (!show) esCheck.checked = false;
        applySpanish();
    }
    if (esCheck) esCheck.addEventListener('change', applySpanish);
    if (templateSelect) templateSelect.addEventListener('change', syncTemplateBox);
    if (productSelect) productSelect.addEventListener('change', function() {
        if (esCheck && esCheck.checked && isOl835()) loadCodes();
    });
    syncTemplateBox();
    loadPrivateLabels();   // a product selected by /labels?code=...
});
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
