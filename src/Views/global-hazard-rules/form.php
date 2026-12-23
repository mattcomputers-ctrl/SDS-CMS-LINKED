<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * Global hazard rule form (owner, 2026-12-22; migration 078).
 * GlobalHazardRuleController::create() / edit(). No Active field: a rule is
 * saved as a draft and activated only from its preview. An active rule's
 * changes go to its preview first ("Preview changes"; the form posts
 * there). The conditions are built by public/js/global-hazard-rules.js
 * into the hidden only_apply_json / exemptions_json fields; the server
 * validates everything again (GlobalHazardRules::validateRule()).
 */
$rule     = $rule ?? null;
$data     = $data ?? [];
$hCodes   = $hCodes ?? [];
$isEdit   = $rule !== null;
$isActive = $isEdit && !empty($rule['is_active']);
$rid      = $isEdit ? (int) $rule['id'] : 0;
$old      = (array) ($_SESSION['_flash']['_old_input'] ?? []);
$val      = static fn(string $k, string $default): string => array_key_exists($k, $old) && is_scalar($old[$k]) ? (string) $old[$k] : $default;
$name     = $val('name', (string) ($rule['name'] ?? ''));
$sort     = $val('sort_order', (string) ($isEdit ? (int) $rule['sort_order'] : (int) ($nextSortOrder ?? 10)));
$key      = $val('classification_key', (string) ($rule['classification_key'] ?? ''));
$unless   = $val('unless_codes', implode(', ', (array) ($rule['unless_codes'] ?? [])));
$only     = $val('only_apply_json', \SDS\Services\GlobalHazardRules::canonicalRowsJson((array) ($rule['only_apply'] ?? [])));
$exempt   = $val('exemptions_json', \SDS\Services\GlobalHazardRules::canonicalRowsJson((array) ($rule['exemptions'] ?? [])));
$notes    = $val('notes', (string) ($rule['notes'] ?? ''));
$base     = '/global-hazard-rules';
$previewAction = $isEdit ? $base . '/' . $rid . '/preview' : $base . '/preview';
$action   = $isEdit ? ($isActive ? $previewAction : $base . '/' . $rid) : $base;
$json     = static fn($v): string => (string) json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
?>

<p><a href="<?= $base ?>">&larr; Global Hazard Rules</a></p>

<?php if ($isActive): ?>
    <div class="alert alert-info" style="max-width: 900px;">
        This rule is <strong>active</strong>: it is on SDSs and labels now. Your changes are saved from the preview, after it shows which products change. Press <strong>Preview changes</strong>.
    </div>
<?php elseif ($isEdit): ?>
    <p><span class="badge badge-draft">Draft</span> Drafts are never applied. Preview a draft to activate it.</p>
<?php else: ?>
    <p class="text-muted" style="max-width: 900px;">A new rule is saved as a <strong>draft</strong>: it changes nothing until you activate it from its preview, which lists every finished good and what the rule does to it.</p>
<?php endif; ?>

<form method="POST" action="<?= e($action) ?>" id="ghr-form" style="max-width: 1000px;">
    <?= csrf_field() ?>

    <div class="card">
        <h3 style="margin-top:0">1. Name and order</h3>
        <div class="form-grid-2col">
            <div class="form-group">
                <label for="ghr-name">Name *</label>
                <input type="text" id="ghr-name" name="name" required maxlength="150" value="<?= e($name) ?>" placeholder="e.g. Eye irritation for inks">
                <small class="text-muted">For you only; never printed.</small>
            </div>
            <div class="form-group">
                <label for="ghr-order">Order</label>
                <input type="number" id="ghr-order" name="sort_order" step="1" value="<?= e($sort) ?>">
                <small class="text-muted">Rules run from the lowest number up; a later rule sees what earlier rules added. <?= $isEdit ? '' : 'Leave it to put this rule last.' ?> The list's arrows change it too.</small>
            </div>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0">2. Add this classification</h3>
        <div class="form-group">
            <label for="ghr-key">Classification *</label>
            <select id="ghr-key" name="classification_key" required>
                <option value="">Choose the classification to add&hellip;</option>
                <?php foreach ($data as $k => $d): ?>
                    <option value="<?= e((string) $k) ?>" <?= $key === (string) $k ? 'selected' : '' ?>><?= e((string) $d['label']) ?></option>
                <?php endforeach; ?>
            </select>
            <small class="text-muted">Only classifications whose SDS text comes from the H code alone can be added by a rule. For anything else (flammability, toxicity, carcinogens, ...) use the product's hazard override on its finished good page.</small>
        </div>
        <div class="card auto-summary" id="ghr-summary" style="margin: 0.5rem 0 0;">
            <p class="text-muted" style="margin:0">Choose a classification to see what it adds and what changes on the SDS and the labels.</p>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0">3. Unless the product already has any of these H codes</h3>
        <p style="margin-bottom: 0.25rem;"><strong>Always (built in):</strong> <span id="ghr-builtin" class="text-muted">choose a classification first</span></p>
        <p class="text-muted" style="margin-top: 0;">The rule's own code and every classification of the same kind that is as severe or more severe. A product never gets two eye (or two skin) categories.</p>
        <p id="ghr-upgrade-note" style="display:none; background:#fef9e7; padding:0.4rem 0.6rem; border-left:3px solid #f39c12;"></p>
        <div class="form-group">
            <label for="ghr-unless">Also skip products that already have (optional)</label>
            <input type="text" id="ghr-unless" name="unless_codes" value="<?= e($unless) ?>" placeholder="e.g. H317, H334" autocomplete="off" spellcheck="false">
            <div style="display:flex; gap:0.4rem; align-items:center; flex-wrap:wrap; margin-top:0.35rem;">
                <input type="text" id="ghr-unless-add" list="ghr-hcodes" placeholder="Find an H code: type H3 or a word such as allergic" style="max-width: 420px;" autocomplete="off">
                <button type="button" class="btn btn-sm btn-outline" id="ghr-unless-add-btn">Add</button>
            </div>
            <datalist id="ghr-hcodes">
                <?php foreach ($hCodes as $code => $text): ?>
                    <option value="<?= e((string) $code) ?>" label="<?= e((string) $code . ' — ' . $text) ?>"><?= e((string) $code . ' — ' . $text) ?></option>
                <?php endforeach; ?>
            </datalist>
            <div id="ghr-suggest" style="margin-top:0.4rem;"></div>
            <small class="text-muted">Separate codes with commas. Sub-codes count: H350 matches H350i.</small>
            <p id="ghr-unless-note" style="display:none; color:#b36b00; margin:0.35rem 0 0;"></p>
            <p id="ghr-unless-sentence" class="text-muted" style="margin:0.35rem 0 0;"></p>
        </div>
    </div>

    <div class="card">
        <h3 style="margin-top:0">4. Only apply to</h3>
        <p class="text-muted" style="margin-top:0">Leave it empty to apply the rule to every finished good. All conditions in one row must be true (<strong>and</strong>); a product needs to match one row (<strong>or</strong>). Upper and lower case do not matter; a code condition also matches the code without its pack size (E6391 matches E6391-50).
            <?php // Owner, 2026-12-22: aliases follow their product. ?>Conditions check our product code and description only. Every alias (customer code) of a product gets the product's result.</p>
        <div class="ghr-set" data-field="only_apply_json" data-kind="only" data-empty="Every finished good">
            <div class="ghr-rows"></div>
            <button type="button" class="btn btn-sm btn-outline ghr-add-row">+ Add a row of conditions</button>
            <p class="ghr-sentence" style="margin:0.5rem 0 0;"></p>
            <p class="ghr-set-count text-muted" style="margin:0.25rem 0 0;"></p>
        </div>
        <input type="hidden" name="only_apply_json" id="only_apply_json" value="<?= e($only) ?>">
    </div>

    <div class="card">
        <h3 style="margin-top:0">5. Exemptions</h3>
        <p class="text-muted" style="margin-top:0">Products that match any row here never get the rule, even inside "Only apply to". The same and / or as above.</p>
        <div class="ghr-set" data-field="exemptions_json" data-kind="exempt" data-empty="No exemptions">
            <div class="ghr-rows"></div>
            <button type="button" class="btn btn-sm btn-outline ghr-add-row">+ Add a row of conditions</button>
            <p class="ghr-sentence" style="margin:0.5rem 0 0;"></p>
            <p class="ghr-set-count text-muted" style="margin:0.25rem 0 0;"></p>
        </div>
        <input type="hidden" name="exemptions_json" id="exemptions_json" value="<?= e($exempt) ?>">
    </div>

    <div class="card">
        <h3 style="margin-top:0">6. Internal notes</h3>
        <div class="form-group">
            <label for="ghr-notes">Why this rule exists, who approved it (never printed)</label>
            <textarea id="ghr-notes" name="notes" rows="3" maxlength="5000"><?= e($notes) ?></textarea>
        </div>
    </div>

    <div class="form-actions">
        <?php if ($isActive): ?>
            <button type="submit" class="btn btn-primary">Preview changes</button>
            <a href="<?= $base ?>" class="btn btn-outline">Cancel</a>
            <span class="text-muted">Nothing is saved until you press Save these changes on the preview.</span>
        <?php else: ?>
            <button type="submit" name="after" value="preview" class="btn btn-primary">Save and preview</button>
            <button type="submit" name="after" value="list" class="btn btn-outline">Save draft</button>
            <button type="submit" formaction="<?= e($previewAction) ?>" class="btn btn-outline">Preview without saving</button>
            <a href="<?= $base ?>" class="btn btn-outline">Cancel</a>
        <?php endif; ?>
    </div>
</form>

<template id="ghr-row-tpl">
    <div class="ghr-row" style="border:1px solid var(--border); border-radius:6px; padding:0.5rem 0.75rem; margin:0.25rem 0; background: var(--bg-card);">
        <div class="ghr-conds"></div>
        <div style="display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap; margin-top:0.35rem;">
            <button type="button" class="btn btn-sm btn-outline ghr-add-cond">+ and</button>
            <button type="button" class="btn btn-sm btn-outline ghr-remove-row">Remove row</button>
            <small class="ghr-row-count text-muted"></small>
        </div>
    </div>
</template>
<template id="ghr-cond-tpl">
    <div class="ghr-cond" style="display:flex; gap:0.4rem; align-items:center; flex-wrap:wrap; margin:0.2rem 0;">
        <span class="ghr-and text-muted" style="min-width:2.4rem;">and</span>
        <select class="ghr-field" aria-label="Field">
            <?php foreach (\SDS\Services\GlobalHazardRules::FIELDS as $f => $label): ?>
                <option value="<?= e($f) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <select class="ghr-op" aria-label="Operator">
            <?php foreach (\SDS\Services\GlobalHazardRules::OPS as $op => $label): ?>
                <option value="<?= e($op) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" class="ghr-value" maxlength="<?= (int) \SDS\Services\GlobalHazardRules::MAX_VALUE ?>" placeholder="e.g. ink" aria-label="Value" style="max-width: 260px;">
        <button type="button" class="btn btn-sm btn-outline ghr-remove-cond" title="Remove this condition">&times;</button>
    </div>
</template>

<script>
window.GHR = {
    data: <?= $json($data) ?>,
    originalKey: <?= $json($isEdit ? (string) $rule['classification_key'] : '') ?>,
    unclassifiedNote: <?= $json(\SDS\Services\GlobalHazardRules::OUTPUT_NOTE_UNCLASSIFIED) ?>,
    fields: <?= $json(\SDS\Services\GlobalHazardRules::FIELDS) ?>,
    ops: <?= $json(\SDS\Services\GlobalHazardRules::OPS) ?>,
    matchUrl: '/global-hazard-rules/match-count'
};
</script>
<script src="/js/global-hazard-rules.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/js/global-hazard-rules.js') ?>"></script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
