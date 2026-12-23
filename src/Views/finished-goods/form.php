<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<?php
$isEdit = $mode === 'edit';
$action = $isEdit ? '/finished-goods/' . (int) $item['id'] : '/finished-goods';
$lines  = $formula ? ($formula['lines'] ?? []) : [];
$selfId = $isEdit ? (int) $item['id'] : 0;
?>

<?php if ($isEdit): ?>
<div class="page-actions">
    <a href="/formulas/<?= (int) $item['id'] ?>" class="btn btn-sm btn-outline">Formula History</a>
    <a href="/formulas/<?= (int) $item['id'] ?>/calculate" class="btn btn-sm btn-outline">Run Calculations</a>
    <a href="/sds/<?= (int) $item['id'] ?>" class="btn btn-sm btn-outline">View SDS</a>
</div>
<?php endif; ?>

<div class="card">
    <form method="POST" action="<?= $action ?>" id="finishedGoodForm">
        <?= csrf_field() ?>
        <?php if ($isEdit && !empty($item['updated_at'])): ?>
            <input type="hidden" name="expected_updated_at" value="<?= e($item['updated_at']) ?>">
        <?php endif; ?>

        <!-- Product Information -->
        <h3>Product Information</h3>
        <div class="form-grid-2col">
            <div class="form-group">
                <label for="product_code">Product Code <span class="text-danger" aria-hidden="true">*</span></label>
                <input type="text" id="product_code" name="product_code"
                       value="<?= e(old('product_code', $item['product_code'] ?? '')) ?>" required>
            </div>
            <div class="form-group">
                <label for="is_active">Status</label>
                <select id="is_active" name="is_active">
                    <option value="1" <?= ((int) old('is_active', (string) ($item['is_active'] ?? 1))) === 1 ? 'selected' : '' ?>>Active</option>
                    <option value="0" <?= ((int) old('is_active', (string) ($item['is_active'] ?? 1))) === 0 ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="form-group full-width">
                <label for="description">Description</label>
                <input type="text" id="description" name="description"
                       value="<?= e(old('description', $item['description'] ?? '')) ?>">
            </div>
            <div class="form-group full-width">
                <label for="family_id">Product Family</label>
                <?php $familyIdVal = old('family_id', (($item['family_source'] ?? '') === 'manual') ? (string) ($item['family_id'] ?? '') : ''); ?>
                <select id="family_id" name="family_id">
                    <option value="">Auto — resolve from family rules / formula content</option>
                    <?php foreach ($families as $f): if (empty($f['is_active']) && $familyIdVal !== (string) $f['id']) continue; // inactive: listed only when it is the current manual pick (raw-materials/form.php rule) ?>
                        <option value="<?= (int) $f['id'] ?>" <?= $familyIdVal === (string) $f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?><?= !empty($f['is_uv']) ? ' (UV/LED)' : '' ?><?= empty($f['is_active']) ? ' (inactive)' : '' ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="text-muted">
                    <?php if ($isEdit): ?>
                        Currently: <?= !empty($item['family']) ? e($item['family']) . ' (' . e((string) ($item['family_source'] ?? 'manual')) . ')' : 'unresolved' ?>.
                    <?php endif; ?>
                    A chosen family is a manual override; Auto re-resolves on save. The family supplies the Section 1 defaults below when they are blank. Managed under <a href="/admin/product-families">Settings &rarr; Product Families</a>.
                </small>
            </div>
        </div>

        <!-- Recommended Use & Restrictions -->
        <h3 class="form-section-title">SDS Product Use</h3>
        <p class="text-muted">These fields appear in SDS Section 1 — Product Identification. Leave them blank: the product family's text then prints in each sheet language (or the standard translated sentence). Text typed here prints as typed on every language.</p>
        <div class="form-grid-2col">
            <div class="form-group full-width">
                <label for="recommended_use">Recommended Use</label>
                <input type="text" id="recommended_use" name="recommended_use"
                       value="<?= e(old('recommended_use', $item['recommended_use'] ?? '')) ?>"
                       placeholder="Blank = product family text">
            </div>
            <div class="form-group full-width">
                <label for="restrictions_on_use">Restrictions on Use</label>
                <input type="text" id="restrictions_on_use" name="restrictions_on_use"
                       value="<?= e(old('restrictions_on_use', $item['restrictions_on_use'] ?? '')) ?>"
                       placeholder="Blank = product family text">
            </div>
        </div>

        <!-- Physical Properties (SDS Section 9) -->
        <h3 class="form-section-title">Physical Properties</h3>
        <p class="text-muted">These fields appear in SDS Section 9 — Physical and Chemical Properties.</p>
        <div class="form-grid-2col">
            <div class="form-group">
                <label for="physical_state">Physical State</label>
                <select id="physical_state" name="physical_state">
                    <option value="">— Select —</option>
                    <?php foreach ($physicalStates as $ps): ?>
                        <option value="<?= e($ps) ?>" <?= (old('physical_state', $item['physical_state'] ?? '') === $ps) ? 'selected' : '' ?>><?= e($ps) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="text-muted">Blank: the product family's default physical state (SDS profile), else the physical state of the largest raw material, else Liquid. Used in Sections 6, 8, 9 and 14 and in the flammability classification.</small>
            </div>
            <div class="form-group">
                <label for="color">Color</label>
                <select id="color" name="color">
                    <option value="">— Select —</option>
                    <?php foreach ($colorOptions as $co): ?>
                        <option value="<?= e($co) ?>" <?= (old('color', $item['color'] ?? '') === $co) ? 'selected' : '' ?>><?= e($co) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="transport_product_type">Transport Product Type (SDS Section 14)</label>
                <select id="transport_product_type" name="transport_product_type">
                    <option value="">— Automatic (keywords in description / family) —</option>
                    <?php foreach (\SDS\Services\TransportClassifier::PRODUCT_TYPE_LABELS as $tptVal => $tptLabel): ?>
                        <option value="<?= e($tptVal) ?>" <?= (old('transport_product_type', $item['transport_product_type'] ?? '') === $tptVal) ? 'selected' : '' ?>><?= e($tptLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="form-hint text-muted">Chooses the DOT entry when the product is a flammable liquid. Changing it marks this product's SDS for republishing.</small>
                <details class="field-help"><summary>Automatic keyword rules</summary><p>Automatic: COATING / VARNISH / OPV / LACQUER / PRIMER / PAINT / ENAMEL → Paint (UN1263); ADDITIVE / REDUCER / THINNER / EXTENDER / RETARDER / DILUENT / CATALYST / HARDENER → "related material"; WASH / CLEANER / FOUNTAIN / DEGREASER → n.o.s. (UN1993); otherwise Printing ink (UN1210).</p></details>
            </div>
            <!-- Substance / Mixture (SDS Section 3, audit #6) -->
            <div class="form-group">
                <label for="substance_mixture">Substance / Mixture (SDS Section 3)</label>
                <select id="substance_mixture" name="substance_mixture">
                    <?php foreach (['auto' => 'Auto (derive from formula)', 'substance' => 'Substance', 'mixture' => 'Mixture'] as $smVal => $smLabel): ?>
                        <option value="<?= e($smVal) ?>" <?= (old('substance_mixture', $item['substance_mixture'] ?? 'auto') === $smVal) ? 'selected' : '' ?>><?= e($smLabel) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="form-hint text-muted">Printed as the "Type:" line in SDS Section 3. <strong>Auto</strong> prints "Substance" only when the formula is a single raw material that is itself marked Substance; everything else prints "Mixture". Changing this changes the SDS, so the product is republished on the next bulk publish.</small>
            </div>
        </div>

        <!-- Formula -->
        <h3 class="form-section-title">Formula</h3>
        <?php if ($isEdit && $formula): ?>
            <p class="text-muted">Current formula version: v<?= (int) $formula['version'] ?>.
                Saving changes here creates a new version. Previous versions are preserved.
                <a href="/formulas/<?= (int) $item['id'] ?>">View formula history</a>
            </p>
        <?php else: ?>
            <p class="text-muted">Define the formula by adding components and their weight percentages (must total 100%).</p>
        <?php endif; ?>

        <table class="table table-edit" id="formulaLinesTable">
            <colgroup>
                <col style="width: 2.5rem;">
                <col style="width: 12rem;">
                <col>
                <col style="width: 9rem;">
                <col style="width: 3.75rem;">
            </colgroup>
            <thead>
                <tr><th>#</th><th>Component Code</th><th>Description</th><th class="num">Weight %</th><th></th></tr>
            </thead>
            <tbody>
            <?php
            if (empty($lines)) {
                $lines = [['component_code' => '', 'pct' => '', 'component_description' => '']];
            }
            foreach ($lines as $i => $line):
                // Resolve component code and description from existing formula lines
                $componentCode = $line['component_code'] ?? '';
                $componentDesc = $line['component_description'] ?? '';
                if ($componentCode === '') {
                    if (!empty($line['internal_code'])) {
                        $componentCode = $line['internal_code'];
                        $componentDesc = $line['supplier_product_name'] ?? '';
                    } elseif (!empty($line['component_product_code'])) {
                        $componentCode = $line['component_product_code'];
                        $componentDesc = $line['component_description'] ?? '';
                    }
                }
            ?>
                <tr class="formula-line">
                    <td><?= $i + 1 ?></td>
                    <td>
                        <input type="text" name="component_code[<?= $i ?>]" value="<?= e($componentCode) ?>"
                               class="input-sm component-code" placeholder="e.g. VEC3218"
                               autocomplete="off" spellcheck="false">
                    </td>
                    <td>
                        <span class="component-desc"><?= e($componentDesc) ?></span>
                    </td>
                    <td><input type="number" name="pct[<?= $i ?>]" value="<?= e((string) ($line['pct'] ?? '')) ?>" step="0.0001" min="0" max="100" class="input-sm formula-pct"></td>
                    <td><button type="button" class="btn btn-sm btn-danger remove-line" aria-label="Remove line" title="Remove line">&times;</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th colspan="3" class="text-right">Total:</th>
                    <th id="totalPct" class="num">0.00%</th>
                    <th></th>
                </tr>
            </tfoot>
        </table>

        <div class="table-add-row">
            <button type="button" id="addLine" class="btn btn-sm btn-outline">+ Add Line</button>
        </div>

        <div class="form-group">
            <label for="formula_notes">Formula Notes</label>
            <textarea id="formula_notes" name="formula_notes" rows="2" placeholder="Optional notes about this formula version..."><?= e(old('formula_notes', $formula['notes'] ?? '')) ?></textarea>
        </div>

        <div class="form-actions form-actions-sticky">
            <button type="submit" class="btn btn-primary"><?= $isEdit ? 'Update' : 'Create' ?> Finished Good</button>
            <a href="/finished-goods" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</div>

<?php if ($isEdit && is_array($globalRules ?? null)): // Global hazard rules (2026-12-22, migration 078): read only ?>
<div class="card">
    <h3>Global hazard rules</h3>
    <?php if (!empty($globalRules['halted'])): ?>
        <p class="alert alert-danger" style="margin:0;"><?= e((string) $globalRules['halted']) ?></p>
    <?php else: ?>
        <p class="text-muted" style="margin-top:0;">
            What each active rule does to this product<?= !empty($globalRules['published']) ? ', checked against its current SDS' : ' (not published yet: only "Only apply to" and the exemptions are decided now; the codes are checked when it is first published)' ?>.
            <?php $ghrAliases = (array) ($globalRules['aliases'] ?? []); // the codes its alias SDSs print (2026-12-22) ?>
            The result is on its SDS in every language, its alias SDSs<?= $ghrAliases !== [] ? ' (' . e(\SDS\Services\GlobalHazardRulePreview::aliasText($ghrAliases, 10)) . ')' : '' ?>, its private label SDSs and its labels.
        </p>
        <ul style="margin: 0 0 0.5rem 1.2rem;">
            <?php foreach ($globalRules['lines'] as $line): ?>
                <li><strong><?= e((string) $line['rule']) ?></strong> (<?= e((string) $line['key']) ?>): <?= e((string) $line['text']) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php $ghrChange = (string) ($globalRules['change'] ?? ''); ?>
        <?php if ($ghrChange === \SDS\Services\GlobalHazardRules::MIXED_CHANGE_TEXT): ?>
            <p style="margin:0.25rem 0;">The languages of its current SDS carry different rule results: the next bulk publish republishes it.</p>
        <?php elseif ($ghrChange !== ''): ?>
            <p style="margin:0.25rem 0;">Its current SDS does not match the rules yet: the next bulk publish <?= e($ghrChange) ?>.</p>
        <?php endif; ?>
        <?php foreach ($globalRules['overrides'] as $field): ?>
            <p style="margin:0.25rem 0; color:#b36b00;"><?= e((string) $field) ?> is a text override: it keeps its typed text. Check it.</p>
        <?php endforeach; ?>
    <?php endif; ?>
    <?php if (can_read('global_hazard_rules')): ?><p style="margin:0;"><a href="/global-hazard-rules">Open Global Hazard Rules &rarr;</a></p><?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isEdit && can_edit('hazard_override')): ?>
<?php
    $ovMode      = (string) ($item['hazard_override_mode']      ?? 'none');
    $ovRationale = (string) ($item['hazard_override_rationale'] ?? '');
    $ovJson      = $item['hazard_override_json'] ?? null;
    $ovPayload   = is_string($ovJson) ? (json_decode($ovJson, true) ?: []) : (is_array($ovJson) ? $ovJson : []);
    $ovClassesText = '';
    foreach ($ovPayload['hazard_classes'] ?? [] as $hc) {
        if (!is_array($hc) || empty($hc['class'])) continue;
        $ovClassesText .= $hc['class'] . ($hc['category'] ?? '' ? ' | ' . $hc['category'] : '') . "\n";
    }
    $ovHCodes      = (string) ($ovPayload['h_statements']  ?? '');
    $ovPCodes      = (string) ($ovPayload['p_statements']  ?? '');
    $ovPictograms  = (string) ($ovPayload['pictograms']    ?? '');
    $ovSignal      = (string) ($ovPayload['signal_word']   ?? '');
    $ovModeLabel   = ['none' => 'none set', 'additive' => 'Additive', 'replace' => 'Replace'][$ovMode] ?? $ovMode;
?>
<details class="card card-warning" id="hazard-override"<?= $ovMode !== 'none' ? ' open' : '' ?>>
    <summary><h3 style="display: inline; margin: 0; color: inherit;">Hazard Classification Override</h3> &mdash; <?= e($ovModeLabel) ?></summary>
    <p class="text-muted" style="margin-top: 0.75rem;">
        For competent-person use only. Overrides the engine's computed
        classification for this finished good. Leave mode as <strong>None</strong>
        for normal automatic classification. Changes take effect on the next
        SDS generation / republish for this product.
    </p>
    <?php if ($ovMode !== 'none'): ?>
        <p class="text-muted" style="background: #fff3cd; padding: 0.5rem 0.75rem; border-left: 3px solid #b58105;">
            Override is currently <strong><?= e($ovMode) ?></strong>
            <?php if (!empty($item['hazard_override_set_at'])): ?>
                — last updated <?= e($item['hazard_override_set_at']) ?>
            <?php endif; ?>.
        </p>
    <?php endif; ?>

    <form method="POST" action="/finished-goods/<?= (int) $item['id'] ?>/hazard-override">
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="hazard_override_mode">Mode</label>
            <select id="hazard_override_mode" name="hazard_override_mode">
                <option value="none"     <?= $ovMode === 'none'     ? 'selected' : '' ?>>None — use engine classification as-is</option>
                <option value="additive" <?= $ovMode === 'additive' ? 'selected' : '' ?>>Additive — merge override into computed</option>
                <option value="replace"  <?= $ovMode === 'replace'  ? 'selected' : '' ?>>Replace — use only the override, discard computed</option>
            </select>
        </div>

        <div class="form-group">
            <label for="hazard_override_classes">Hazard Classes</label>
            <textarea id="hazard_override_classes" name="hazard_override_classes" rows="3"
                placeholder="One per line. Format: Class Name | Category &#10;e.g. Flammable Liquids | Category 3"><?= e($ovClassesText) ?></textarea>
        </div>

        <div class="form-grid-2col">
            <div class="form-group">
                <label for="hazard_override_h_codes">H-Codes (comma-separated)</label>
                <input type="text" id="hazard_override_h_codes" name="hazard_override_h_codes"
                       value="<?= e($ovHCodes) ?>" placeholder="e.g. H226, H302">
            </div>
            <div class="form-group">
                <label for="hazard_override_p_codes">P-Codes (comma-separated)</label>
                <input type="text" id="hazard_override_p_codes" name="hazard_override_p_codes"
                       value="<?= e($ovPCodes) ?>" placeholder="e.g. P210, P233">
            </div>
            <div class="form-group">
                <label for="hazard_override_pictograms">Pictograms (comma-separated codes)</label>
                <input type="text" id="hazard_override_pictograms" name="hazard_override_pictograms"
                       value="<?= e($ovPictograms) ?>" placeholder="e.g. GHS02, GHS07">
            </div>
            <div class="form-group">
                <label for="hazard_override_signal">Signal Word</label>
                <select id="hazard_override_signal" name="hazard_override_signal">
                    <option value=""        <?= $ovSignal === ''        ? 'selected' : '' ?>>— unchanged —</option>
                    <option value="Warning" <?= $ovSignal === 'Warning' ? 'selected' : '' ?>>Warning</option>
                    <option value="Danger"  <?= $ovSignal === 'Danger'  ? 'selected' : '' ?>>Danger</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label for="hazard_override_rationale">Rationale <span class="text-muted">(required when mode ≠ None)</span></label>
            <textarea id="hazard_override_rationale" name="hazard_override_rationale" rows="2"
                placeholder="Why is this override needed? e.g. 'Flash point tested at 55 °C per ASTM D93; override Flammable Liquids to Cat 3.'"><?= e($ovRationale) ?></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">Save Override</button>
        </div>
    </form>
</details>
<?php endif; ?>

<script>
var lookupTimers = {};

function lookupComponent(input) {
    var code = input.value.trim();
    var row = input.closest('tr');
    var descSpan = row.querySelector('.component-desc');

    if (code === '') {
        descSpan.textContent = '';
        descSpan.style.color = '';
        return;
    }

    // Debounce: wait 300ms after typing stops
    var key = input.name;
    clearTimeout(lookupTimers[key]);
    lookupTimers[key] = setTimeout(function() {
        fetch('/finished-goods/component-lookup?code=' + encodeURIComponent(code))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.found) {
                    // Migration 064: an item marked No SDS required still feeds this SDS.
                    descSpan.textContent = data.description + (data.sds_not_required ? ' (marked No SDS required; its data still feeds this SDS)' : '');
                    descSpan.style.color = data.sds_not_required ? '#b36b00' : '';
                    input.style.borderColor = '';
                } else {
                    descSpan.textContent = 'Not found';
                    descSpan.style.color = '#dc3545';
                    input.style.borderColor = '#dc3545';
                }
            })
            .catch(function() {
                descSpan.textContent = 'Lookup error';
                descSpan.style.color = '#dc3545';
            });
    }, 300);
}

function updateTotal() {
    var total = 0;
    document.querySelectorAll('.formula-pct').forEach(function(input) {
        total += parseFloat(input.value) || 0;
    });
    var el = document.getElementById('totalPct');
    el.textContent = total.toFixed(2) + '%';
    el.style.color = Math.abs(total - 100) > 0.1 ? '#dc3545' : '';
    el.style.fontWeight = Math.abs(total - 100) > 0.1 ? 'bold' : '';
}

function escHtml(str) {
    return str.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

document.getElementById('addLine').addEventListener('click', function() {
    var tbody = document.querySelector('#formulaLinesTable tbody');
    var idx = tbody.querySelectorAll('.formula-line').length;
    var tr = document.createElement('tr');
    tr.className = 'formula-line';

    tr.innerHTML = '<td>' + (idx + 1) + '</td>' +
        '<td><input type="text" name="component_code[' + idx + ']" class="input-sm component-code" placeholder="e.g. VEC3218" autocomplete="off" spellcheck="false"></td>' +
        '<td><span class="component-desc"></span></td>' +
        '<td><input type="number" name="pct[' + idx + ']" step="0.0001" min="0" max="100" class="input-sm formula-pct"></td>' +
        '<td><button type="button" class="btn btn-sm btn-danger remove-line" aria-label="Remove line" title="Remove line">&times;</button></td>';
    tbody.appendChild(tr);
    tr.querySelector('.component-code').focus();
});

document.addEventListener('input', function(e) {
    if (e.target.classList.contains('formula-pct')) updateTotal();
    if (e.target.classList.contains('component-code')) lookupComponent(e.target);
});

document.addEventListener('click', function(e) {
    if (e.target.classList.contains('remove-line')) {
        if (document.querySelectorAll('.formula-line').length > 1) {
            e.target.closest('tr').remove();
            updateTotal();
        }
    }
});

// Run initial lookups for pre-populated codes that don't have descriptions yet
document.querySelectorAll('.component-code').forEach(function(input) {
    if (input.value.trim() !== '' && input.closest('tr').querySelector('.component-desc').textContent.trim() === '') {
        lookupComponent(input);
    }
});

updateTotal();
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
