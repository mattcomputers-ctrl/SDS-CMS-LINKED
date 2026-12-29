<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * Admin > SDS Wording (owner, 2026-12-28; migration 080): change one text.
 * SdsWordingController::edit(). Four boxes (one per language), a preview on a
 * real product that follows the typing, the published SDSs with the old
 * wording, the history. public/js/sds-wording.js.
 */
$plural  = static fn(int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
$locked  = $lock !== null;
$holes   = $entry['holes'] ?? [];
$longest = 0;
foreach ($current as $t) { $longest = max($longest, mb_strlen($t)); }
$rows    = max(2, min(12, (int) ceil($longest / 62) + 1));
$places  = array_map('intval', $entry['places'] ?? []);
sort($places);
?>

<p><a href="/admin/sds-wording" id="sdsw-back">&larr; All texts</a></p>

<div class="card sdsw-head">
    <h2 class="card-title"><?= e($title) ?></h2>
    <p><strong>When it prints:</strong> <?= e($entry['when']) ?>
        <?php if (count($places) > 1): ?>Prints in Sections <?= e(implode(', ', array_slice($places, 0, -1)) . ' and ' . end($places)) ?>.<?php endif; ?></p>
    <?php if (!empty($entry['own']) && empty($entry['note'])): ?>
    <p class="text-muted">A product or raw material with its own text typed in for this field keeps its own text.</p>
    <?php endif; ?>
    <?php if (!empty($entry['note'])): ?><p class="text-muted"><?= e($entry['note']) ?></p><?php endif; ?>
    <?php if (!empty($entry['link'])): ?><p><a href="<?= e($entry['link']) ?>"><?= $locked ? 'Change it there' : 'Open that page' ?></a></p><?php endif; ?>
</div>

<?php if ($locked): ?>
<div class="card">
    <div class="alert alert-muted"><strong>&#128274; This text cannot be changed.</strong> <?= e($lock) ?></div>
    <div class="sdsw-boxes">
        <?php foreach ($languages as $code => $name): ?>
        <div class="sdsw-box"><div class="sdsw-box-head"><strong><?= e($name) ?></strong></div><div class="sdsw-fixed" lang="<?= e($code) ?>"><?= e($current[$code]) ?></div></div>
        <?php endforeach; ?>
    </div>
</div>
<?php else: ?>

<form method="POST" action="/admin/sds-wording/save" id="sdsw-form" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="key" value="<?= e($key) ?>">
    <input type="hidden" name="fingerprint" value="<?= e($fingerprint) ?>">

    <?php if ($holes !== []): ?>
    <div class="sdsw-holes">
        <strong>Fill-in spots.</strong> Keep these in the text; the program puts the product's own data in their place:
        <ul>
            <?php foreach ($holes as $hole => $means): ?>
            <li><code>:<?= e((string) $hole) ?></code> <?= e($means) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <div class="sdsw-boxes">
        <?php foreach ($languages as $code => $name):
            $original  = (string) \SDS\Services\SdsWording::original($key, $code);
            $value     = is_string($typed[$code] ?? null) ? $typed[$code] : $current[$code];
            $row       = $stored[$code] ?? null;
            $spots     = array_unique(array_merge(\SDS\Services\SdsWording::holes($original), array_map(static fn (string $h): string => ':' . $h, array_keys($holes))));
            $moved     = $row !== null && (string) $row['original_text'] !== $original;
        ?>
        <div class="sdsw-box" data-lang="<?= e($code) ?>" data-name="<?= e($name) ?>" data-original="<?= e($original) ?>" data-current="<?= e($current[$code]) ?>">
            <div class="sdsw-box-head">
                <label for="sdsw-<?= e($code) ?>"><?= e($name) ?></label>
                <span class="badge sdsw-state"></span>
                <button type="button" class="btn btn-sm sdsw-reset" hidden>Reset to original</button>
            </div>
            <textarea id="sdsw-<?= e($code) ?>" name="text[<?= e($code) ?>]" rows="<?= $rows ?>" lang="<?= e($code) ?>" spellcheck="true"
                      aria-describedby="sdsw-msg-<?= e($code) ?>"><?= e($value) ?></textarea>
            <?php if ($spots !== []): ?>
            <div class="sdsw-chips">Put in: <?php foreach ($spots as $spot): ?><button type="button" class="sdsw-chip" data-hole="<?= e($spot) ?>"><?= e($spot) ?></button> <?php endforeach; ?></div>
            <?php endif; ?>
            <div class="sdsw-msg" id="sdsw-msg-<?= e($code) ?>" role="status"></div>
            <div class="sdsw-original" hidden><span class="text-muted">Original:</span> <span lang="<?= e($code) ?>"><?= e($original) ?></span></div>
            <?php if ($moved): ?>
            <div class="sdsw-moved">A system update changed the original text after you changed yours. Yours still prints. Compare it with the original above.</div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <?php if ($twins !== []): ?>
    <label class="sdsw-twins"><input type="checkbox" name="twins" value="1" <?= $withTwins ? 'checked' : '' ?>>
        <span>Change it here too, where the same text prints: <strong><?= e(implode('; ', $twins)) ?></strong></span></label>
    <?php endif; ?>

    <div class="form-actions form-actions-sticky" id="sdsw-savebar">
        <button type="submit" class="btn btn-primary" id="sdsw-save" disabled>Save</button>
        <button type="button" class="btn" id="sdsw-undo" disabled>Undo changes</button>
        <span class="savebar-status" id="sdsw-status" role="status">No changes</span>
    </div>
</form>

<?php if ($labelOnly): ?>
<div class="card">
    <h2 class="card-title">Where to see it</h2>
    <p>This text is on the GHS label for Mexico and South America, not on the SDS. Labels printed from now on have the saved wording. There is nothing to republish.</p>
</div>
<?php else: ?>

<?php ob_start(); // the published SDSs come first after a save ?>
<div class="card" id="sdsw-published" data-auto="<?= $saved ? '1' : '0' ?>">
    <h2 class="card-title">Published SDSs</h2>
    <p>Published SDSs keep the wording they were made with until they are republished. This finds the ones that still have an older version of this text.</p>
    <?php if ($byName): ?>
    <p class="text-muted">This is a heading or a word that can be on every SDS, so there can be thousands to republish.</p>
    <?php endif; ?>
    <?php if ($waiting > 0): ?>
    <div class="alert alert-info sdsw-waiting">
        <span><strong><?= $plural($waiting, 'product is', 'products are') ?> waiting</strong> to be republished with this wording at the next bulk publish. <a href="/bulk-publish">Open Bulk SDS Publish</a></span>
        <form method="POST" action="/admin/sds-wording/cancel" onsubmit="return confirm('Take these products off the list? They keep the SDS they have now, unless they also wait for another changed text.');">
            <?= csrf_field() ?>
            <input type="hidden" name="key" value="<?= e($key) ?>">
            <button type="submit" class="btn btn-sm">Cancel republish</button>
        </form>
    </div>
    <?php endif; ?>
    <button type="button" class="btn" id="sdsw-find">Find published SDSs with the old wording</button>
    <div id="sdsw-progress" hidden>
        <div class="progress-head"><span id="sdsw-progress-text">Searching&hellip;</span><span class="progress-pct" id="sdsw-progress-pct"></span></div>
        <div class="progress progress-sm"><div class="progress-bar" id="sdsw-progress-bar"></div></div>
    </div>
    <div id="sdsw-found" aria-live="polite"></div>
</div>
<?php $published = ob_get_clean(); ?>

<?= $saved ? $published : '' ?>

<div class="card" id="sdsw-preview">
    <h2 class="card-title">How it looks on the SDS</h2>
    <div class="sdsw-preview-bar">
        <label for="sdsw-product">Product</label>
        <select id="sdsw-product" class="searchable-select">
            <option value="">Pick a product</option>
            <?php foreach ($products as $p): ?><option value="<?= e($p['key']) ?>"><?= e($p['text']) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div id="sdsw-places" aria-live="polite"><p class="text-muted">Looking for a product that prints this text&hellip;</p></div>
    <div class="sdsw-pdfs" id="sdsw-pdfs" hidden>
        Open the whole SDS (PDF, new tab):
        <?php foreach ($languages as $code => $name): ?><button type="button" class="btn btn-sm" data-pdf="<?= e($code) ?>"><?= e($name) ?></button> <?php endforeach; ?>
    </div>
</div>

<?= $saved ? '' : $published ?>
<?php endif; ?>

<?php endif; ?>

<?php if ($history !== []): ?>
<div class="card">
    <h2 class="card-title">History</h2>
    <div class="table-responsive">
    <table class="table table-sm sdsw-history">
        <thead><tr><th>When</th><th>Who</th><th>Language</th><th>Before</th><th>After</th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): $reset = $h['new_text'] === null; ?>
            <tr>
                <td class="nowrap"><?= \SDS\Services\PublishClock::display((string) $h['changed_at'], 'm/d/Y g:i A') ?></td>
                <td class="nowrap"><?= e((string) ($h['changed_by_name'] ?? '')) ?></td>
                <td><?= e(\SDS\Services\SdsWording::languageNames()[$h['language']] ?? (string) $h['language']) ?></td>
                <td><?= e((string) $h['old_text']) ?></td>
                <td><?= $reset ? '<em>Reset to original</em>' : e((string) $h['new_text']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<script type="application/json" id="sdsw-edit"><?= json_encode([
    'autoPublish' => $autoPublish,
], JSON_HEX_TAG) ?></script>
<script src="/js/sds-wording.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/js/sds-wording.js') ?>" defer></script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
