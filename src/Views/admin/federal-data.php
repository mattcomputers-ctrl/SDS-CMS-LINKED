<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="card">
    <h2 class="card-title">Data Sources</h2>
    <table class="table">
        <thead>
            <tr><th>Source</th><th class="num">Records</th><th>Last Refresh</th><th class="col-actions">Actions</th></tr>
        </thead>
        <tbody>
        <?php if (empty($sources)): ?>
            <tr><td colspan="4" class="table-empty">No federal data loaded yet.</td></tr>
        <?php else: ?>
            <?php foreach ($sources as $src): ?>
            <tr>
                <td><strong><?= e($src['source_name']) ?></strong></td>
                <td class="num"><?= number_format((int) $src['record_count']) ?></td>
                <td><?= $src['last_refresh'] ? format_date($src['last_refresh'], 'm/d/Y H:i') : 'Never' ?></td>
                <td class="col-actions">
                    <form method="POST" action="/admin/federal-data/refresh" class="inline-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="source" value="<?= e(strtolower($src['source_name'])) ?>">
                        <button type="submit" class="btn btn-sm" onclick="return confirm('Refresh <?= e($src['source_name']) ?> data? This may take several minutes.')">Refresh</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>

    <form method="POST" action="/admin/federal-data/refresh" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="source" value="">
        <button type="submit" class="btn btn-primary" onclick="return confirm('Refresh ALL sources? This may take a long time.')">Refresh All Sources</button>
    </form>
</div>

<div class="card">
    <h2 class="card-title">ECHA CLP Annex VI M-Factors</h2>
    <p class="text-muted">
        Aquatic-hazard M-factor values from ECHA CLP Annex VI Table 3.1.
        Uploaded as CSV (download ECHA's .xlsx, Save As CSV in Excel).
        Drives the Phase 4 aquatic summation math for any substance with
        a harmonised M &gt; 1.
    </p>
    <a href="/admin/echa-import" class="btn btn-primary">Upload ECHA CSV…</a>
</div>

<div class="card">
    <h2 class="card-title">Refresh Log</h2>
    <?php if (empty($refreshLog)): ?>
        <p class="text-muted">No refresh history.</p>
    <?php else: ?>
        <table class="table table-sm">
            <thead>
                <tr><th>Source</th><th>Started</th><th>Finished</th><th>Status</th><th class="num">Processed</th><th class="num">Updated</th></tr>
            </thead>
            <tbody>
            <?php foreach ($refreshLog as $log): ?>
                <tr>
                    <td><?= e($log['source_name']) ?></td>
                    <td><?= format_date($log['started_at'], 'm/d/Y H:i') ?></td>
                    <td><?= $log['finished_at'] ? format_date($log['finished_at'], 'H:i:s') : '—' ?></td>
                    <td><span class="badge badge-<?= $log['status'] ?>"><?= e($log['status']) ?></span></td>
                    <td class="num"><?= (int) $log['records_processed'] ?></td>
                    <td class="num"><?= (int) $log['records_updated'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
