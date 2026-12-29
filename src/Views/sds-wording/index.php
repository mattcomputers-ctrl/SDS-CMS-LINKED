<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * Admin > SDS Wording (owner, 2026-12-28; migration 080): find a text.
 * SdsWordingController::index(). The list, the search and the highlighting are
 * public/js/sds-wording.js, from the JSON below; the address keeps the search
 * (?q= or ?s=), so Back returns to it.
 */
$plural = static fn(int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
$counts = array_count_values(array_column($texts, 'g'));
?>

<?php if (!$available): ?>
    <div class="alert alert-warning">SDS Wording needs migration 080: run <code>update.sh</code>. Until then the texts can be read here but not changed.</div>
<?php endif; ?>

<?php if ($waiting > 0): ?>
    <div class="alert alert-info sdsw-waiting">
        <span><strong><?= $plural($waiting, 'product is', 'products are') ?> waiting</strong> to be republished with new wording at the next bulk publish. <a href="/bulk-publish">Open Bulk SDS Publish</a></span>
        <form method="POST" action="/admin/sds-wording/cancel" onsubmit="return confirm('Take these products off the list? They keep the SDS they have now.');">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm">Cancel republish</button>
        </form>
    </div>
<?php endif; ?>

<div class="card sdsw-search">
    <label for="sdsw-q">Find the text to change</label>
    <input type="search" id="sdsw-q" autocomplete="off" spellcheck="false" autofocus
           placeholder="Type or paste a few words from the SDS, for example: glove failure">
    <small class="text-muted">Searches English, Spanish, French and German.</small>
</div>

<div class="settings-layout sdsw-layout">
    <nav class="settings-nav" aria-label="SDS sections" id="sdsw-nav">
        <a href="?s=changed" data-s="changed">Changed texts</a>
        <?php foreach ($groups as $g => $name): if (empty($counts[$g])) { continue; } ?>
        <a href="?s=<?= e((string) $g) ?>" data-s="<?= e((string) $g) ?>"><?= e(ctype_digit((string) $g) ? preg_replace('/^Section (\d+): /', '$1. ', $name) : $name) ?></a>
        <?php endforeach; ?>
    </nav>
    <div id="sdsw-results" aria-live="polite">
        <noscript><div class="alert alert-warning">This page needs JavaScript.</div></noscript>
    </div>
</div>

<script type="application/json" id="sdsw-data"><?= json_encode([
    'texts'     => $texts,
    'groups'    => $groups,
    'languages' => $languages,
    'canChange' => $available,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
<script src="/js/sds-wording.js?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/js/sds-wording.js') ?>" defer></script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
