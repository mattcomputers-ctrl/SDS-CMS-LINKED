<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<?php
$isEdit  = $mode === 'edit';
$mid     = (int) $manufacturer['id'];
$action  = $isEdit ? '/private-label/items/' . (int) $item['id'] : '/private-label/manufacturer/' . $mid . '/items';
$backUrl = '/private-label/manufacturer/' . $mid;

// ── Redirect-back after a validation error ──────────────────────────
// The controller flashes the submitted POST as _old_input. Scalars
// repopulate via old(); radios / selects / checkboxes are rebuilt from
// the same array below. With no old input we fall back to the stored
// item (edit) or the defaults (create).
$old    = $_SESSION['_flash']['_old_input'] ?? null;
$hasOld = is_array($old) && $old !== [];

$currentMode = $hasOld ? (string) ($old['identity_mode'] ?? 'base') : (string) $identityMode;
if (!in_array($currentMode, ['base', 'shared_alias', 'custom'], true)) {
    $currentMode = 'base';
}

$itemAliasId   = ($item !== null && $item['alias_id'] !== null) ? (int) $item['alias_id'] : 0;
$sharedAliasId = $hasOld ? (int) ($old['alias_id'] ?? 0)        : ($identityMode === 'shared_alias' ? $itemAliasId : 0);
$borrowAliasId = $hasOld ? (int) ($old['borrow_alias_id'] ?? 0) : ($identityMode === 'custom' ? $itemAliasId : 0);

// The product, "fg:N" / "rm:N" (PrivateLabelItem::parseProductKey()): on
// edit the stored base product (it never changes), on create the one the
// user had picked when the form comes back after a validation error ('' =
// none). $productInfo: PrivateLabelController::productInfoFor() for it
// (aliases, publish-now state); the JS asks /private-label/product-info
// for every other choice.
$selectedKey    = (string) ($productKey ?? '');
$info           = ($selectedKey !== '' && is_array($productInfo ?? null)) ? $productInfo : null;
$initialAliases = $info['aliases'] ?? [];
$selectedKind   = $isEdit ? (string) $product['kind'] : (string) ($info['kind'] ?? '');

$customCode        = old('custom_code', (string) ($item['custom_code'] ?? ''));
$customDescription = old('custom_description', (string) ($item['custom_description'] ?? ''));
$notes             = old('notes', (string) ($item['notes'] ?? ''));

// Checkboxes are absent from POST when unchecked.
$autoRepublish = $hasOld ? !empty($old['auto_republish']) : ($item !== null ? (int) $item['auto_republish'] === 1 : true);

// Operator intent for "Publish SDS now" (default ON on create, OFF on edit;
// redirect-back keeps what was submitted). Kept separate from the rendered
// state so the JS can tick the box as soon as a product that can be
// published is chosen — on a fresh create no product is selected yet,
// so the box starts disabled and the intent would otherwise be lost.
$publishNowWanted = $hasOld ? !empty($old['publish_now']) : !$isEdit;

$canPublish = $info !== null && !empty($info['publish_ok']);
$publishNow = $publishNowWanted && $canPublish;   // rendered state: never checked while disabled

$langList       = implode(', ', array_map('strtoupper', $languages));
$publishHelp    = $info !== null ? (string) ($info['help'] ?? $publishHelpNone) : $publishHelpNone;
$aliasEmptyText = 'No shared aliases for this product.';
$aliasNote      = trim((string) ($info['alias_note'] ?? ''));
$autoHelpFg     = 'Create a new version of this document whenever the base product\'s SDS is republished (manual, SDS Update Required, or bulk publish). Unchecked = frozen: only the Republish button regenerates it.';
$autoHelpRm     = 'Create a new version of this document whenever the raw material\'s data changes (the raw material, its composition, CAS determinations on it, its SDS text edits): bulk publish does it. Unchecked = frozen: only the Republish button regenerates it.';
$sourceLabels   = ['custom' => 'custom code', 'shared_alias' => 'shared alias', 'base' => 'base product'];
$initialPrint   = $identity !== null
    ? $identity['code'] . ((string) $identity['description'] !== '' ? ' — ' . $identity['description'] : '')
        . ' (' . ($sourceLabels[$identity['source']] ?? $identity['source']) . ')'
    : 'select a product';
?>

<p><a href="<?= e($backUrl) ?>">&larr; Back to <?= e($manufacturer['name']) ?></a></p>

<div class="card">
    <form method="POST" action="<?= e($action) ?>" id="plItemForm">
        <?= csrf_field() ?>
        <?php if (!$isEdit): ?>
            <input type="hidden" name="manufacturer_id" value="<?= $mid ?>">
        <?php endif; ?>

        <p class="text-muted">
            Manufacturer: <strong><?= e($manufacturer['name']) ?></strong>
            &mdash; this manufacturer's name, address, and contact details appear in Section 1 of the document.
        </p>

        <h3 class="form-section-title">Product</h3>
        <div class="form-group">
            <label for="product">Product<?php if (!$isEdit): ?> <span class="text-danger">*</span><?php endif; ?></label>
            <?php if ($isEdit): ?>
                <input type="hidden" name="product" id="product"
                       value="<?= e($selectedKey) ?>"
                       data-kind="<?= e((string) $product['kind']) ?>"
                       data-code="<?= e((string) $product['printed_code']) ?>"
                       data-description="<?= e((string) $product['description']) ?>">
                <input type="text" value="<?= e((string) $product['code'] . ((string) $product['description'] !== '' ? ' — ' . $product['description'] : '') . ' (' . $product['label'] . ')') ?>" readonly>
                <small class="text-muted">Changing the base product = create a new item; history stays with this one.</small>
            <?php else: ?>
                <?php /* No `required` here: searchable-select.js hides this <select> (display:none), and
                         browsers silently abort submission on an invalid unfocusable control before
                         the submit event fires. The submit handler below alerts instead, and
                         PrivateLabelItem::validate() enforces the product server-side.
                         The placeholder must start with dashes then "Select" (searchable-select.js
                         skips such an empty option in the list). */ ?>
                <select name="product" id="product" class="searchable-select">
                    <option value="">— Select a product —</option>
                    <?php foreach ($products as $p): ?>
                        <option value="<?= e($p['key']) ?>"
                                data-kind="<?= e($p['kind']) ?>"
                                data-code="<?= e($p['printed_code']) ?>"
                                data-description="<?= e($p['description']) ?>"
                                <?php if ($p['kind'] === 'fg'): ?>data-base-version="<?= (int) (($fgLatestVersions ?? [])[$p['id']] ?? 0) ?>"<?php endif; ?>
                                <?= $selectedKey === $p['key'] ? 'selected' : '' ?>><?= e($p['text']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="text-muted">Finished goods (active, with a current formula) and raw materials (all except those marked No SDS required, and those whose code is a finished good with a current formula). Type to search by code or description.</small>
            <?php endif; ?>
        </div>

        <h3 class="form-section-title">Identity on the document</h3>
        <div class="choice-group">
        <div class="form-group choice-card">
            <label>
                <input type="radio" name="identity_mode" value="base" <?= $currentMode === 'base' ? 'checked' : '' ?>>
                <span><strong>Base product code and description</strong>
                    <small class="text-muted">Prints the product's own code and description with this manufacturer's details.</small></span>
            </label>
        </div>

        <div class="form-group choice-card">
            <label>
                <input type="radio" name="identity_mode" value="shared_alias" <?= $currentMode === 'shared_alias' ? 'checked' : '' ?>>
                <span><strong>Shared alias from the main alias list</strong>
                    <small class="text-muted">Prints the alias code (pack-size suffix stripped) and the alias description.</small></span>
            </label>
            <div id="sharedAliasFields" class="choice-sub">
                <select name="alias_id" id="alias_id">
                    <option value="">— Select a shared alias —</option>
                    <?php foreach ($initialAliases as $a): ?>
                        <option value="<?= (int) $a['id'] ?>"
                                data-code="<?= e($a['code']) ?>"
                                data-description="<?= e($a['description']) ?>"
                                <?= $sharedAliasId === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['code']) ?> — <?= e($a['description']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small class="text-muted" id="sharedAliasEmpty" style="display: <?= ($selectedKey !== '' && $initialAliases === []) ? 'inline' : 'none' ?>;"><?= e($aliasNote !== '' ? $aliasNote : $aliasEmptyText) ?></small>
            </div>
        </div>

        <div class="form-group choice-card">
            <label>
                <input type="radio" name="identity_mode" value="custom" <?= $currentMode === 'custom' ? 'checked' : '' ?>>
                <span><strong>Manufacturer-specific code</strong>
                    <small class="text-muted">A code that exists only for this manufacturer. It is never added to the main alias list.</small></span>
            </label>
            <div id="customFields" class="choice-sub">
                <div class="form-grid-2col">
                    <div class="form-group">
                        <label for="custom_code">Product code <span class="text-danger">*</span></label>
                        <input type="text" name="custom_code" id="custom_code" maxlength="100" value="<?= e($customCode) ?>">
                        <small class="text-muted">Printed exactly as typed — enter the base code without a pack-size suffix.</small>
                    </div>
                    <div class="form-group">
                        <label for="borrow_alias_id">Borrow description from shared alias (optional)</label>
                        <select name="borrow_alias_id" id="borrow_alias_id">
                            <option value="">— None (use the product description) —</option>
                            <?php foreach ($initialAliases as $a): ?>
                                <option value="<?= (int) $a['id'] ?>"
                                        data-code="<?= e($a['code']) ?>"
                                        data-description="<?= e($a['description']) ?>"
                                        <?= $borrowAliasId === (int) $a['id'] ? 'selected' : '' ?>><?= e($a['code']) ?> — <?= e($a['description']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted" id="borrowAliasEmpty" style="display: <?= ($selectedKey !== '' && $initialAliases === []) ? 'inline' : 'none' ?>;"><?= e($aliasNote !== '' ? $aliasNote : $aliasEmptyText) ?></small>
                    </div>
                </div>
            </div>
        </div>
        </div>

        <div class="form-group">
            <label for="custom_description">Description override</label>
            <input type="text" name="custom_description" id="custom_description" maxlength="500" value="<?= e($customDescription) ?>">
            <small class="text-muted">Leave blank to use the alias / base product description.</small>
        </div>

        <div class="alert alert-info" style="margin: 0.5rem 0 1.25rem 0;">
            <strong>Will print as:</strong> <span id="willPrintText"><?= e($initialPrint) ?></span>
        </div>

        <h3 class="form-section-title">Publishing</h3>
        <div class="form-group">
            <label style="display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; font-weight: normal;">
                <input type="checkbox" name="auto_republish" value="1" <?= $autoRepublish ? 'checked' : '' ?>>
                <span>Automatically republish with the base product</span>
            </label>
            <br><small class="text-muted" id="autoRepublishHelp"><?= e($selectedKind === 'rm' ? $autoHelpRm : $autoHelpFg) ?></small>
        </div>
        <div class="form-group">
            <label style="display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer; font-weight: normal;">
                <input type="checkbox" name="publish_now" id="publish_now" value="1" <?= $publishNow ? 'checked' : '' ?> <?= $canPublish ? '' : 'disabled' ?>>
                <span>Publish SDS now after saving</span>
            </label>
            <br><small class="text-muted" id="publishNowHelp"><?= e($publishHelp) ?></small>
        </div>

        <div class="form-group">
            <label for="notes">Notes</label>
            <input type="text" name="notes" id="notes" maxlength="500" value="<?= e($notes) ?>" placeholder="Internal note (not printed on the document)">
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= $isEdit ? 'Save changes' : 'Save item' ?></button>
            <a href="<?= e($backUrl) ?>" class="btn btn-outline">Cancel</a>
            <span class="inline-form" style="margin-left: auto;">
                <label for="preview_lang" class="text-muted" style="margin: 0; font-size: .85rem;">Preview in</label>
                <select id="preview_lang">
                    <?php foreach ($languages as $lang): ?>
                        <option value="<?= e($lang) ?>"><?= e($langNames[$lang] ?? strtoupper($lang)) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" id="livePreviewBtn" class="btn btn-outline" title="Opens a live preview with the current identity in a new tab">Preview</button>
            </span>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var manufacturerId  = <?= $mid ?>;
    var serverInfo      = <?= json_encode($info, JSON_UNESCAPED_UNICODE) ?>;
    var publishHelpNone = <?= json_encode($publishHelpNone) ?>;
    var publishHelpFg   = <?= json_encode((string) ($publishHelpFg ?? '')) ?>;
    var aliasEmptyText  = <?= json_encode($aliasEmptyText) ?>;
    var autoHelp        = { fg: <?= json_encode($autoHelpFg) ?>, rm: <?= json_encode($autoHelpRm) ?> };
    var sourceLabels    = { custom: 'custom code', shared_alias: 'shared alias', base: 'base product' };

    var form          = document.getElementById('plItemForm');
    var productSelect = document.getElementById('product');
    var modeRadios    = document.querySelectorAll('input[name="identity_mode"]');
    var sharedBox     = document.getElementById('sharedAliasFields');
    var customBox     = document.getElementById('customFields');
    var aliasSelect   = document.getElementById('alias_id');
    var borrowSelect  = document.getElementById('borrow_alias_id');
    var aliasEmpty    = document.getElementById('sharedAliasEmpty');
    var borrowEmpty   = document.getElementById('borrowAliasEmpty');
    var customCode    = document.getElementById('custom_code');
    var customDesc    = document.getElementById('custom_description');
    var willPrint     = document.getElementById('willPrintText');
    var publishNow    = document.getElementById('publish_now');
    var publishHelp   = document.getElementById('publishNowHelp');
    var autoHelpText  = document.getElementById('autoRepublishHelp');
    var previewBtn    = document.getElementById('livePreviewBtn');
    var previewLang   = document.getElementById('preview_lang');

    // Seeded from the server-side intent, not the rendered checkbox: on a
    // fresh create the box renders disabled + unchecked (no product selected
    // yet) and setPublish() restores this value once a product that can be
    // published is picked.
    var publishNowWanted = <?= json_encode($publishNowWanted) ?>;

    // Only the answer to the latest product-info request is applied (the
    // user may pick another product before the first answer arrives).
    var infoRequest = 0;
    // A product-info request is on its way (a raw material's "Publish SDS
    // now" state is not known until it answers), and Save was pressed
    // meanwhile with the box wanted: the form is sent once it answers.
    var infoPending     = false;
    var submitWhenReady = false;

    function currentMode() {
        for (var i = 0; i < modeRadios.length; i++) {
            if (modeRadios[i].checked) return modeRadios[i].value;
        }
        return 'base';
    }

    // The chosen product: key "fg:N" / "rm:N", kind, printed code, description;
    // baseVersion: a finished good's latest base SDS version from its option
    // (0 = none), null when the page does not say (raw material, edit form).
    function selectedProduct() {
        var none = { key: '', kind: '', code: '', description: '', baseVersion: null };
        if (!productSelect) return none;
        var el = productSelect;
        if (productSelect.tagName === 'SELECT') {
            el = productSelect.options[productSelect.selectedIndex];
        }
        if (!el || !el.value) return none;
        var bv = el.getAttribute('data-base-version');
        return {
            key: el.value,
            kind: el.getAttribute('data-kind') || 'fg',
            code: el.getAttribute('data-code') || '',
            description: el.getAttribute('data-description') || '',
            baseVersion: bv === null || bv === '' ? null : Number(bv)
        };
    }

    // A finished good's publish state from its option, as before migration
    // 077 (publishable once it has a published base SDS); null = ask the server.
    function knownPublishInfo(p) {
        if (!p || p.kind !== 'fg' || p.baseVersion === null || isNaN(p.baseVersion)) return null;
        var ok = p.baseVersion > 0;
        return { publish_ok: ok, help: ok ? publishHelpFg : publishHelpNone };
    }

    function selectedAlias(select) {
        if (!select || !select.value) return null;
        var opt = select.options[select.selectedIndex];
        if (!opt) return null;
        return { id: select.value, code: opt.getAttribute('data-code') || '', description: opt.getAttribute('data-description') || '' };
    }

    function setBoxEnabled(box, enabled) {
        if (!box) return;
        var controls = box.querySelectorAll('input, select');
        for (var i = 0; i < controls.length; i++) controls[i].disabled = !enabled;
        box.style.opacity = enabled ? '1' : '0.55';
    }

    // Same precedence as PrivateLabelPublisher::resolveIdentity():
    //   code: custom_code -> alias code -> product code
    //   description: custom_description -> alias description -> product description
    function resolveIdentity() {
        var p = selectedProduct();
        if (!p.key) return null;
        var mode  = currentMode();
        var alias = mode === 'shared_alias' ? selectedAlias(aliasSelect) : (mode === 'custom' ? selectedAlias(borrowSelect) : null);
        var customCodeVal = mode === 'custom' && customCode ? (customCode.value || '').trim() : '';
        var customDescVal = customDesc ? (customDesc.value || '').trim() : '';

        var code, source;
        if (customCodeVal) {
            code = customCodeVal; source = 'custom';
        } else if (alias && alias.code) {
            code = alias.code; source = 'shared_alias';
        } else {
            code = p.code; source = 'base';
        }
        var description = customDescVal || (alias && alias.description) || p.description || '';

        return {
            code: code,
            description: description,
            source: source,
            incomplete: (mode === 'custom' && !customCodeVal) ? 'enter a manufacturer-specific code'
                      : (mode === 'shared_alias' && !alias) ? 'select a shared alias'
                      : ''
        };
    }

    function updateWillPrint() {
        if (!willPrint) return;
        var r = resolveIdentity();
        if (!r) { willPrint.textContent = 'select a product'; return; }
        if (r.incomplete) { willPrint.textContent = r.incomplete; return; }
        willPrint.textContent = r.code + (r.description ? ' — ' + r.description : '') + ' (' + (sourceLabels[r.source] || r.source) + ')';
    }

    function applyMode() {
        var mode = currentMode();
        setBoxEnabled(sharedBox, mode === 'shared_alias');
        setBoxEnabled(customBox, mode === 'custom');
        if (customCode)  customCode.required  = (mode === 'custom');
        if (aliasSelect) aliasSelect.required = (mode === 'shared_alias');
        updateWillPrint();
    }

    // "Publish SDS now" from a productInfoFor() answer (null: no product,
    // or its state is not known yet): enabled only when it can publish.
    function setPublish(info, helpText) {
        if (!publishNow) return;
        var ok = !!(info && info.publish_ok);
        publishNow.disabled = !ok;
        publishNow.checked  = ok ? publishNowWanted : false;
        if (publishHelp) publishHelp.textContent = helpText || (info && info.help) || publishHelpNone;
    }

    function setAutoHelp(kind) {
        if (autoHelpText) autoHelpText.textContent = kind === 'rm' ? autoHelp.rm : autoHelp.fg;
    }

    function fillAliasSelects(list, keepShared, keepBorrow, note) {
        var targets = [
            [aliasSelect,  keepShared, aliasEmpty,  '— Select a shared alias —'],
            [borrowSelect, keepBorrow, borrowEmpty, '— None (use the product description) —']
        ];
        targets.forEach(function (cfg) {
            var sel = cfg[0];
            if (!sel) return;
            var keep = cfg[1];
            sel.innerHTML = '';
            var ph = document.createElement('option');
            ph.value = '';
            ph.textContent = cfg[3];
            sel.appendChild(ph);
            list.forEach(function (a) {
                var o = document.createElement('option');
                o.value = String(a.id);
                o.setAttribute('data-code', a.code || '');
                o.setAttribute('data-description', a.description || '');
                o.textContent = (a.code || '') + ' — ' + (a.description || '');
                if (keep && String(keep) === String(a.id)) o.selected = true;
                sel.appendChild(o);
            });
            if (cfg[2]) {
                cfg[2].textContent   = note || aliasEmptyText;
                cfg[2].style.display = list.length ? 'none' : 'inline';
            }
        });
    }

    function hideAliasEmpty() {
        if (aliasEmpty)  aliasEmpty.style.display  = 'none';
        if (borrowEmpty) borrowEmpty.style.display = 'none';
    }

    // The product-info request answered (ok: an answer was applied): send the
    // form if Save was pressed while it was on its way and "Publish SDS now"
    // can publish; else say why it was not sent.
    function infoDone(ok) {
        infoPending = false;
        if (!submitWhenReady) return;
        submitWhenReady = false;
        if (!ok) {
            alert('This product could not be checked, so the item was not saved. Reload the page and try again.');
            return;
        }
        if (publishNow && !publishNow.disabled && publishNow.checked) {
            if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
            return;
        }
        alert('This product cannot be published now: ' + (publishHelp ? publishHelp.textContent : '') + '\nSave again to save the item without publishing it.');
    }

    // Aliases and publish-now state of a product: /private-label/product-info
    // (PrivateLabelController::productInfoFor()). A finished good's publish
    // state comes from its option at once (knownPublishInfo()).
    function loadProduct(key, keepShared, keepBorrow) {
        var req = ++infoRequest;
        // Never leave the previous product's aliases or publish state in place.
        fillAliasSelects([], null, null, null);
        hideAliasEmpty();
        submitWhenReady = false;
        if (!key) {
            infoPending = false;
            setPublish(null);
            updateWillPrint();
            return;
        }
        var known = knownPublishInfo(selectedProduct());
        if (known) {
            setPublish(known);
        } else {
            setPublish(null, 'Checking this product…');
        }
        infoPending = true;
        updateWillPrint();

        var url    = '/private-label/product-info?product=' + encodeURIComponent(key);
        var prefer = keepShared || keepBorrow;
        if (prefer) url += '&prefer_alias_id=' + encodeURIComponent(prefer);
        fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (info) {
                if (req !== infoRequest) return;
                if (!info || typeof info !== 'object' || !Array.isArray(info.aliases)) {
                    loadFailed(known);
                    return;
                }
                fillAliasSelects(info.aliases, keepShared, keepBorrow, info.alias_note || null);
                setPublish(info);
                updateWillPrint();
                infoDone(true);
            })
            .catch(function () {
                if (req !== infoRequest) return;
                loadFailed(known);
            });
    }

    // product-info failed: no aliases offered (as before migration 077); a
    // finished good keeps the publish state of its option, a raw material
    // cannot be published from this form.
    function loadFailed(known) {
        fillAliasSelects([], null, null, null);
        if (!known) {
            setPublish(null, 'Could not load this product (reload the page and try again).');
        }
        updateWillPrint();
        infoDone(!!known);
    }

    // ── Wire up ──────────────────────────────────────────────────────
    for (var i = 0; i < modeRadios.length; i++) {
        modeRadios[i].addEventListener('change', applyMode);
    }
    if (customCode)   customCode.addEventListener('input', updateWillPrint);
    if (customDesc)   customDesc.addEventListener('input', updateWillPrint);
    if (aliasSelect)  aliasSelect.addEventListener('change', updateWillPrint);
    if (borrowSelect) borrowSelect.addEventListener('change', updateWillPrint);
    if (publishNow) {
        publishNow.addEventListener('change', function () { publishNowWanted = publishNow.checked; });
    }

    if (productSelect && productSelect.tagName === 'SELECT') {
        productSelect.addEventListener('change', function () {
            setAutoHelp(selectedProduct().kind);
            loadProduct(productSelect.value, null, null);
        });
        // Redirect-back without a server-rendered product state: fetch it now.
        if (productSelect.value && !serverInfo) {
            loadProduct(productSelect.value, <?= json_encode($sharedAliasId > 0 ? (string) $sharedAliasId : null) ?>, <?= json_encode($borrowAliasId > 0 ? (string) $borrowAliasId : null) ?>);
        }
    }

    if (form) {
        form.addEventListener('submit', function (e) {
            var p = selectedProduct();
            if (!p.key) {
                e.preventDefault();
                alert('Please select a product.');
                return;
            }
            var r = resolveIdentity();
            if (r && r.incomplete) {
                e.preventDefault();
                alert('Please ' + r.incomplete + '.');
                return;
            }
            // "Publish SDS now" is wanted but whether this product can be
            // published is still being checked (a raw material: its box is
            // disabled meanwhile, so it would not be sent and the item would
            // be saved without publishing): send the form once checked. A
            // finished good's state is known at once (knownPublishInfo()).
            if (infoPending && publishNowWanted && !knownPublishInfo(p)) {
                e.preventDefault();
                submitWhenReady = true;
                if (publishHelp) publishHelp.textContent = 'Checking this product… the item is saved as soon as the check is done.';
            }
        });
    }

    if (previewBtn) {
        previewBtn.addEventListener('click', function () {
            var p = selectedProduct();
            if (!p.key) {
                alert('Please select a product before previewing.');
                return;
            }
            // Same incomplete-identity guard as the submit handler: without it
            // the server silently falls back to the base product identity and the
            // preview shows a document this form state can never publish.
            var r = resolveIdentity();
            if (r && r.incomplete) {
                alert('Please ' + r.incomplete + '.');
                return;
            }
            var mode   = currentMode();
            var alias  = mode === 'shared_alias' ? selectedAlias(aliasSelect) : (mode === 'custom' ? selectedAlias(borrowSelect) : null);
            var params = 'product=' + encodeURIComponent(p.key)
                       + '&manufacturer_id=' + encodeURIComponent(manufacturerId)
                       + '&identity_mode=' + encodeURIComponent(mode)
                       + '&lang=' + encodeURIComponent(previewLang ? previewLang.value : '');
            if (alias) params += '&alias_id=' + encodeURIComponent(alias.id);
            if (mode === 'custom' && customCode) params += '&custom_code=' + encodeURIComponent(customCode.value || '');
            if (customDesc) params += '&custom_description=' + encodeURIComponent(customDesc.value || '');
            window.open('/private-label/live-preview?' + params, '_blank');
        });
    }

    applyMode();
    if (!productSelect || !productSelect.value || serverInfo) {
        setPublish(serverInfo);
    }
});
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
