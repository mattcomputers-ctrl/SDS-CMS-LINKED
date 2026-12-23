<?php include dirname(__DIR__) . '/layouts/main.php'; ?>
<?php
/**
 * SDSs Not Sent (owner, 2026-12-14): every shipment whose SDS has not gone
 * to the customer, who it should have gone to, whether it is ready to send
 * now (Re-check), and why not. Send / Send all ready / Dismiss.
 */
$counts      = $counts ?? ['all' => count($items), 'ready' => 0, 'waiting' => 0, 'unchecked' => 0];
$show        = $show ?? 'all';
$canCheck    = $canCheck ?? false;
$bulkRunning = $bulkRunning ?? false;
$canEdit     = can_edit('sds_send_queue');
// Owner, 2026-12-17: "No SDS required" on each row (SDSSendQueueController::index()
// worked out what it would do per item; the rm_sds_not_required permission).
$noSdsTargets   = $noSdsTargets ?? [];
$noSdsListReady = $noSdsListReady ?? false;
$noSdsConfirm = static function (array $t): ?string {
    $covers = ' It covers ' . $t['key'] . ' and its pack sizes (' . $t['key'] . '-...).'
        . ' Its shipments are not sent, it is left off the reports, and its rows here are cleared.';
    return match ($t['kind']) {
        'raw_material' => 'Mark raw material ' . $t['rm_code'] . ' "No SDS required"?'
            . ' Only for an item that is not a chemical: no resale SDS or GHS label is made for it.' . $covers,
        'item'         => 'Mark ' . $t['code'] . ' "No SDS required"?' . $covers,
        default        => null,
    };
};

$statusBadge = static function (?string $st): string {
    return match ($st) {
        'ready'     => '<span class="badge badge-success">Ready to send</span>',
        'held'      => '<span class="badge badge-held" title="Bulk SDS Publish cannot publish this product yet, so the send waits">Held</span>',
        'customer'  => '<span class="badge badge-error" title="The customer is inactive, has no regulatory email, or the shipment is before its &quot;send from&quot; date: the automatic send skips it">Customer issue</span>',
        'not_ready' => '<span class="badge badge-draft">Not ready</span>',
        default     => '<span class="badge badge-muted">Not checked</span>',
    };
};
$modeLabel = static fn (?string $m): string => match ($m) {
    'every_order' => 'every order',
    'osha_6mo'    => 'when updated, or after 6 months',
    default       => 'when updated',
};
$ago = static function (?string $utc): string {
    if (empty($utc)) {
        return '';
    }
    $t = strtotime($utc . ' UTC');
    if ($t === false) {
        return '';
    }
    $m = (int) floor((time() - $t) / 60);
    return $m < 1 ? 'just now' : ($m < 60 ? "{$m} min ago" : ($m < 1440 ? floor($m / 60) . ' h ago' : floor($m / 1440) . ' d ago'));
};
?>

<p class="text-muted page-intro">
    Shipments whose SDS has not gone to the customer yet. <strong>Re-check</strong> looks again at whether each SDS is
    generated and ready to send (nothing is sent); <strong>Send all ready</strong> sends the ready ones to each
    customer's regulatory email, in the customer's languages. The hourly auto-send also re-checks and sends them.
    Items that need no SDS (packaging, services): <a href="/sds-send-queue/no-sds-items">No SDS required items</a>.
</p>

<?php if ($bulkRunning): ?>
    <div class="alert alert-warning">A bulk publish is running. Sending waits until it has finished, so customers get the sheets it is publishing.</div>
<?php endif; ?>
<?php if (!$canCheck): ?>
    <div class="alert alert-warning">Ready-to-send checks need migration 071: run <code>update.sh</code>.</div>
<?php endif; ?>

<div class="card" style="display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px">
    <div class="d-flex align-center">
        <nav class="seg-tabs" aria-label="Show">
            <a href="/sds-send-queue"<?= $show === 'all' ? ' class="active" aria-current="page"' : '' ?>>All (<?= (int) $counts['all'] ?>)</a>
            <a href="/sds-send-queue?show=ready"<?= $show === 'ready' ? ' class="active" aria-current="page"' : '' ?>>Ready to send (<?= (int) $counts['ready'] ?>)</a>
            <a href="/sds-send-queue?show=waiting"<?= $show === 'waiting' ? ' class="active" aria-current="page"' : '' ?>>Not ready (<?= (int) $counts['waiting'] ?>)</a>
        </nav>
        <?php if ($counts['unchecked'] > 0): ?><span class="text-muted"><?= (int) $counts['unchecked'] ?> not checked yet</span><?php endif; ?>
    </div>
    <div style="display:flex;gap:8px">
        <?php if ($canCheck): ?>
        <form method="POST" action="/sds-send-queue/recheck">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-outline">Re-check all</button>
        </form>
        <?php if ($canEdit): ?>
        <form method="POST" action="/sds-send-queue/send-ready" onsubmit="return confirm('Re-check, then email every SDS that is ready to send to its customer?');">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-primary" <?= ($bulkRunning || (int) $counts['ready'] === 0) ? 'disabled' : '' ?>>Send all ready (<?= (int) $counts['ready'] ?>)</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($items)): ?>
    <div class="alert alert-success">
        <?= $show === 'all' ? 'Every shipped SDS has been sent. Nothing is waiting.' : 'Nothing in this view.' ?>
    </div>
<?php else: ?>

    <?php
    $grouped = [];
    foreach ($items as $item) {
        $key = (int) $item['customer_id'];
        $grouped[$key] ??= [
            'customer_id' => $key,
            'name'        => $item['customer_name'] ?: $item['ship_to'],
            'email'       => (string) ($item['regulatory_email'] ?? ''),
            'languages'   => strtoupper(str_replace(',', ', ', (string) ($item['sds_languages'] ?? 'en'))),
            'mode'        => $item['sds_send_mode'] ?? '',
            'active'      => (int) ($item['customer_is_active'] ?? 1) === 1,
            'since'       => $item['customer_active_since'] ?? null,
            'items'       => [],
            'ready'       => 0,
        ];
        $grouped[$key]['items'][] = $item;
        if (($item['check_status'] ?? null) === 'ready') {
            $grouped[$key]['ready']++;
        }
    }
    ?>

    <?php foreach ($grouped as $group): ?>
    <div class="card" id="customer-<?= (int) $group['customer_id'] ?>" style="margin-bottom: 16px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:12px;flex-wrap:wrap">
            <div>
                <h3 style="margin:0;"><?= e($group['name']) ?></h3>
                <div>
                    Sends to:
                    <?= $group['email'] !== '' ? '<strong>' . e($group['email']) . '</strong>' : '<span class="text-danger">no regulatory email</span>' ?>
                    <span class="text-muted">· <?= e($group['languages']) ?> · <?= e($modeLabel($group['mode'])) ?></span>
                </div>
                <?php if (!$group['active']): ?>
                    <small class="text-danger">Customer is inactive: the automatic send skips it.</small>
                <?php elseif (empty($group['since'])): ?>
                    <small class="text-danger">Automatic sending is off for this customer (no "send from" date).</small>
                <?php endif; ?>
            </div>
            <div style="display:flex;gap:8px">
                <?php if ($canCheck): ?>
                <form method="POST" action="/sds-send-queue/recheck">
                    <?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= (int) $group['customer_id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline">Re-check</button>
                </form>
                <?php if ($canEdit && $group['email'] !== '' && $group['ready'] > 0): ?>
                <form method="POST" action="/sds-send-queue/send-ready" onsubmit="return confirm(<?= e(json_encode('Re-check, then email the ready SDSs to ' . $group['email'] . '?')) ?>);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="customer_id" value="<?= (int) $group['customer_id'] ?>">
                    <button type="submit" class="btn btn-sm btn-primary" <?= $bulkRunning ? 'disabled' : '' ?>>Send ready (<?= (int) $group['ready'] ?>)</button>
                </form>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <table class="table">
            <thead>
                <tr>
                    <th>Shipped</th>
                    <th>Item</th>
                    <th>Status</th>
                    <th>Why / details</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($group['items'] as $item): ?>
                <?php
                $reasons = \SDS\Services\SendQueueCheck::reasonsOf($item);
                if ($reasons === []) {
                    $reasons = [\SDS\Services\NotSentExplainer::currentReason((string) ($item['reason'] ?? ''))];
                }
                ?>
                <tr>
                    <td style="white-space:nowrap"><?php $shipDate = substr((string) ($item['shipment_date'] ?? ''), 0, 10); $shipTs = $shipDate !== '' ? strtotime($shipDate) : false; ?><?= e($shipTs !== false ? date('m/d/Y', $shipTs) : $shipDate) ?></td>
                    <td>
                        <strong><?= e($item['item_code'] ?? '') ?></strong>
                        <?php if (!empty($item['item_name']) && $item['item_name'] !== $item['item_code']): ?>
                            <br><small>alias <?= e($item['item_name']) ?></small>
                        <?php endif; ?>
                        <?php if (!empty($item['item_description'])): ?>
                            <br><small class="text-muted"><?= e($item['item_description']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap">
                        <?= $statusBadge($item['check_status'] ?? null) ?>
                        <?php if (!empty($item['checked_at'])): ?>
                            <br><small class="text-muted">checked <?= e($ago($item['checked_at'])) ?></small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (count($reasons) === 1): ?>
                            <small><?= e($reasons[0]) ?></small>
                        <?php else: ?>
                            <ul style="margin:0;padding-left:18px"><?php foreach ($reasons as $r): ?><li><small><?= e($r) ?></small></li><?php endforeach; ?></ul>
                        <?php endif; ?>
                    </td>
                    <td style="white-space: nowrap;">
                        <?php if ($canEdit): ?>
                        <form method="POST" action="/sds-send-queue/<?= (int) $item['id'] ?>/send" style="display: inline;">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-primary" <?= $bulkRunning ? 'disabled' : '' ?>>Send</button>
                        </form>
                        <form method="POST" action="/sds-send-queue/<?= (int) $item['id'] ?>/dismiss" style="display: inline;" onsubmit="return confirm('Dismiss this item? It will not be sent.');">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline-danger">Dismiss</button>
                        </form>
                        <?php endif; ?>
                        <?php
                        $nsTarget  = $noSdsTargets[\SDS\Services\SendQueueCheck::item($item)] ?? null;
                        $nsConfirm = $nsTarget !== null && ($nsTarget['kind'] !== 'item' || $noSdsListReady) ? $noSdsConfirm($nsTarget) : null;
                        ?>
                        <?php if ($nsConfirm !== null): ?>
                        <form method="POST" action="/sds-send-queue/<?= (int) $item['id'] ?>/no-sds-required" style="display: inline;"
                              onsubmit="return confirm(<?= e((string) json_encode($nsConfirm, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>);">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm btn-outline" title="Packaging, services and other items that need no SDS">No SDS required</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endforeach; ?>

<?php endif; ?>

<?php if ($sentCount > 0): ?>
<p class="text-muted"><?= $sentCount ?> item(s) previously sent or dismissed.</p>
<?php endif; ?>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
