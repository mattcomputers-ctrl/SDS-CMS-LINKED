<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<p><a href="/finished-goods/<?= (int) $finishedGood['id'] ?>/edit">&larr; Back to <?= e($finishedGood['product_code']) ?></a></p>

<div class="toolbar">
    <div class="d-flex align-center">
        <div>
            <span class="seg-label">Preview</span>
            <nav class="seg-tabs" aria-label="Preview the SDS">
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/preview" title="Preview the English SDS">EN</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/preview?lang=es" title="Preview the Spanish SDS">ES</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/preview?lang=fr" title="Preview the French SDS">FR</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/preview?lang=de" title="Preview the German SDS">DE</a>
            </nav>
        </div>
        <?php if (can_edit('sds')): ?>
        <div>
            <span class="seg-label">Edit text</span>
            <nav class="seg-tabs" aria-label="Edit the SDS text">
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/edit" title="Edit the English SDS text">EN</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/edit?lang=es" title="Edit the Spanish SDS text">ES</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/edit?lang=fr" title="Edit the French SDS text">FR</a>
                <a href="/sds/<?= (int) $finishedGood['id'] ?>/edit?lang=de" title="Edit the German SDS text">DE</a>
            </nav>
        </div>
        <?php endif; ?>
    </div>
    <?php if (can_edit('sds')): ?>
    <form method="POST" action="/sds/<?= (int) $finishedGood['id'] ?>/publish" class="inline-form">
        <?= csrf_field() ?>
        <input type="text" name="change_summary" placeholder="Change summary (optional)" class="input-md">
        <button type="submit" class="btn btn-primary" onclick="return confirm('Publish SDS for all languages (EN, ES, FR, DE)? This will generate a PDF for each language and create a new version.')">Publish All Languages</button>
    </form>
    <?php endif; ?>
</div>

<?php if (empty($versions)): ?>
    <div class="card">
        <p class="text-muted">No SDS versions published yet. Use "Preview" to review, then "Publish" to create the first version.</p>
    </div>
<?php else: ?>
    <div class="card">
    <h3 class="card-title">Product SDS Versions</h3>
    <?php
        // Group versions by version number
        $grouped = [];
        foreach ($versions as $v) {
            $ver = (int) $v['version'];
            if (!isset($grouped[$ver])) {
                $grouped[$ver] = [
                    'version'     => $ver,
                    'status'      => $v['status'],
                    'published_by' => $v['published_by_name'] ?? $v['created_by_name'] ?? '—',
                    'date'        => $v['published_at'] ?? $v['created_at'],
                    'change_summary' => $v['change_summary'] ?? '',
                    'languages'   => [],
                ];
            }
            $grouped[$ver]['languages'][$v['language']] = $v;
        }
    ?>
    <table class="table">
        <thead>
            <tr><th>Version</th><th>Status</th><th>Published By</th><th>Date</th><th>Downloads</th><th>Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($grouped as $ver => $group): ?>
            <tr>
                <td>v<?= $ver ?></td>
                <td><span class="badge badge-<?= $group['status'] ?>"><?= e($group['status']) ?></span></td>
                <td><?= e($group['published_by']) ?></td>
                <td><?= \SDS\Services\PublishClock::display($group['date'], 'm/d/Y H:i') ?></td>
                <td>
                    <?php
                        $langLabels = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];
                        $links = [];
                        foreach ($langLabels as $langCode => $langName) {
                            if (!isset($group['languages'][$langCode])) {
                                continue;
                            }
                            if ($group['languages'][$langCode]['pdf_path']) {
                                $links[] = '<a href="/sds/version/' . (int) $group['languages'][$langCode]['id'] . '/download" class="btn btn-sm btn-outline pdf-link">' . $langName . ' PDF</a>';
                            } else {
                                $links[] = '<span class="badge badge-muted">' . $langName . ' — ARCHIVED</span>';
                            }
                        }
                        echo implode(' ', $links);
                    ?>
                </td>
                <td>
                    <?php
                        // Use the first available language record for trace
                        $firstLangVersion = reset($group['languages']);
                    ?>
                    <a href="/sds/version/<?= (int) $firstLangVersion['id'] ?>/trace" class="btn btn-sm btn-outline">Trace</a>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>

<?php
    // Group alias versions by alias, then by version number
    $aliasGrouped = [];
    if (!empty($aliasVersions)) {
        foreach ($aliasVersions as $av) {
            $aliasKey = (int) $av['alias_id'];
            if (!isset($aliasGrouped[$aliasKey])) {
                $aliasGrouped[$aliasKey] = [
                    'alias_code'        => $av['alias_code'],
                    'alias_description' => $av['alias_description'],
                    'versions'          => [],
                ];
            }
            $ver = (int) $av['version'];
            if (!isset($aliasGrouped[$aliasKey]['versions'][$ver])) {
                $aliasGrouped[$aliasKey]['versions'][$ver] = [
                    'version'      => $ver,
                    'status'       => $av['status'],
                    'published_by' => $av['published_by_name'] ?? $av['created_by_name'] ?? '—',
                    'date'         => $av['published_at'] ?? $av['created_at'],
                    'change_summary' => $av['change_summary'] ?? '',
                    'languages'    => [],
                ];
            }
            $aliasGrouped[$aliasKey]['versions'][$ver]['languages'][$av['language']] = $av;
        }
    }
?>

<?php if (!empty($aliasGrouped)): ?>
    <h3>Alias SDS Versions</h3>
    <p class="text-muted">Each alias has its own SDS listing the alias product code and description. All prior versions are retained.</p>

    <?php foreach ($aliasGrouped as $aliasId => $aliasInfo): ?>
        <?php
            // The code the alias sheet prints, without the pack size — the
            // SDS covers the whole product (e.g. BK1008), not a specific pack
            // size (BK1008-50). AliasPublisher::printedCode() (the pack
            // extension list). The full code with extension is still the
            // stored identifier for download URLs and audit.
            $displayAliasCode = ($aliasPrintCodes ?? [])[(int) $aliasId] ?? \SDS\Services\PackExtensions::strip((string) $aliasInfo['alias_code']);
            // The description the group's sheet prints (its first alias by
            // code: AliasPublisher::printedDescription()), not that of the
            // alias the rows are stored under.
            $displayAliasDescription = ($aliasPrintDescriptions ?? [])[(int) $aliasId] ?? (string) $aliasInfo['alias_description'];
        ?>
        <div class="card">
            <h4 class="card-title"><?= e($displayAliasCode) ?> — <?= e($displayAliasDescription) ?></h4>
            <table class="table">
                <thead>
                    <tr><th>Version</th><th>Status</th><th>Published By</th><th>Date</th><th>Downloads</th><th>Actions</th></tr>
                </thead>
                <tbody>
                <?php foreach ($aliasInfo['versions'] as $ver => $group): ?>
                    <tr>
                        <td>v<?= $ver ?></td>
                        <td><span class="badge badge-<?= $group['status'] ?>"><?= e($group['status']) ?></span></td>
                        <td><?= e($group['published_by']) ?></td>
                        <td><?= \SDS\Services\PublishClock::display($group['date'], 'm/d/Y H:i') ?></td>
                        <td>
                            <?php
                                $langLabels = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];
                                $links = [];
                                foreach ($langLabels as $langCode => $langName) {
                                    if (!isset($group['languages'][$langCode])) {
                                        continue;
                                    }
                                    if ($group['languages'][$langCode]['pdf_path']) {
                                        $links[] = '<a href="/sds/version/' . (int) $group['languages'][$langCode]['id'] . '/download" class="btn btn-sm btn-outline pdf-link">' . $langName . ' PDF</a>';
                                    } else {
                                        $links[] = '<span class="badge badge-muted">' . $langName . ' — ARCHIVED</span>';
                                    }
                                }
                                echo implode(' ', $links);
                            ?>
                        </td>
                        <td>
                            <?php $firstLangVersion = reset($group['languages']); ?>
                            <a href="/sds/version/<?= (int) $firstLangVersion['id'] ?>/trace" class="btn btn-sm btn-outline">Trace</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
