#!/usr/bin/env php
<?php
/**
 * Owner's requests of 2026-12-14 (migration 071) — DB-free.
 *
 *   a. Resale GL items: which raw material is marked a resale item (pure),
 *      the CMS sync keeping the marks in step, bulk publish treating marked
 *      items as resale candidates (first resale SDS once they can publish).
 *   b. The SDSs Not Sent page (the rebuilt SDS Send Queue): who each SDS
 *      should go to, ready / not ready with the reasons, Re-check (read-only),
 *      Send all ready, refreshed by the hourly auto-send.
 *   c. MariaDB buffer pool sized to the RAM by update.sh and the installers.
 *
 * Run: php tests/Services/SdsNotSentPageTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Models\RawMaterial;
use SDS\Services\SendQueueCheck;

$failures = 0;
$checks   = 0;
function check(bool $ok, string $label, $actual = null): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . json_encode($actual) . "\n";
    }
}

$src = static fn (string $rel): string => (string) file_get_contents($basePath . '/' . $rel);
$fnBody = static function (string $code, string $sig): string {
    $at = strpos($code, $sig);
    if ($at === false) {
        return '';
    }
    $next = preg_match('/\n    (?:public|private|protected)(?: static)? function /', $code, $m, PREG_OFFSET_CAPTURE, $at + strlen($sig))
        ? $m[0][1] : strlen($code);
    return substr($code, $at, $next - $at);
};

echo "a. Resale GL items\n";
$cms = [
    ['ItemCode' => 'CTA100-1G', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'CTA100-5G', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'RS200', 'GLGroupName' => 'Resale'],
    ['ItemCode' => 'R1055-84', 'GLGroupName' => 'Resale'],     // a formula product's code: the product wins
    ['ItemCode' => 'RM900', 'GLGroupName' => 'Raw Material'],  // an ingredient, not resale
    ['ItemCode' => '  ', 'GLGroupName' => 'Resale'],
];
$rms = [
    ['id' => 12, 'internal_code' => 'CTA100-5G'],
    ['id' => 7, 'internal_code' => 'CTA100-1G'],
    ['id' => 30, 'internal_code' => 'RS200'],
    ['id' => 40, 'internal_code' => 'R1055'],
    ['id' => 50, 'internal_code' => 'RM900'],
    ['id' => 60, 'internal_code' => 'NOTINCMS'],
];
$ids = RawMaterial::resaleRawMaterialIds($cms, $rms, ['R1055' => true]);
check($ids === [7, 30], 'one raw material per resale product (lowest id for the base); not a formula product\'s code, not an ingredient', $ids);
check(RawMaterial::resaleRawMaterialIds([], $rms, []) === [], 'no Resale rows: nothing marked');

$imp = $fnBody($src('src/Services/CMSImportService.php'), 'private function importRawMaterialsByGLGroup(');
check(str_contains($imp, 'RawMaterial::hasIsResaleColumn($this->db)') && str_contains($imp, '"UPDATE raw_materials SET is_resale = 1, updated_at = updated_at WHERE is_resale = 0 AND id IN ({$ph})"')
    && str_contains($imp, '"UPDATE raw_materials SET is_resale = 0, updated_at = updated_at WHERE is_resale = 1 AND id NOT IN ({$ph})"'),
    'the CMS sync marks Resale GL items and unmarks items that left the group, without moving updated_at (no republish storm)');
check(str_contains($imp, '} else {') && str_contains($imp, '$unmarked = 0;   // no Resale rows from CMS: leave the marks alone')
    && strpos($imp, 'if (empty($cmsRMs)) {') < strpos($imp, 'RawMaterial::hasIsResaleColumn'), 'a CMS failure or empty answer never clears the marks');
check(str_contains($imp, 'JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1'), 'only a finished good WITH a formula keeps its code from being a resale item');
$res = $fnBody($src('src/Controllers/BulkPublishController.php'), 'public static function computeEligibleResaleItems(');
check(str_contains($res, "AND (rep.rep_id IS NOT NULL\" . (\\SDS\\Models\\RawMaterial::hasIsResaleColumn(\$db) ? \"\n                    OR rm.is_resale = 1\" : '') . \""),
    'bulk publish: every marked resale item is a candidate (its first resale SDS once the resale rules let it publish); before 071 unchanged');
check(str_contains($res, "\$resaleBlocks = \\SDS\\Services\\SDSReadinessService::resaleAutoPublishBlocks(\$rmIds, \$db, \$reviewed);"), '... still held by the resale rules (not reviewed, no composition)');
$x = $src('src/Services/NotSentExplainer.php');
check(str_contains($x, '&& $glRm === null) {') && str_contains($x, 'only creates one for items in the CMS Resale GL group')
    && str_contains($x, "if (\$glRm !== null && \$glRm !== \$rmId && isset(\$this->resaleBlocked()[\$glRm])) {"),
    'SDS Not Sent: "publish its first resale SDS by hand" only for products outside the Resale GL group (any pack row); a marked sibling\'s block is shown');

echo "\nb. SDSs Not Sent page\n";
$app = $src('src/Core/App.php');
check(str_contains($app, "\$router->post('/sds-send-queue/recheck',       'SDSSendQueueController@recheck');")
    && str_contains($app, "\$router->post('/sds-send-queue/send-ready',    'SDSSendQueueController@sendReady');"), 'routes: Re-check, Send all ready');
check(str_contains($src('src/Views/layouts/main.php'), '</span> SDSs Not Sent</a></li>'), 'menu: SDSs Not Sent');
$q = $src('src/Controllers/SDSSendQueueController.php');
$rc = $fnBody($q, 'public function recheck()');
check(str_contains($rc, 'SendQueueCheck::checkAll($db, $customerId > 0 ? $customerId : null);') && !str_contains($rc, 'sendEmail') && !str_contains($rc, 'ensurePublished'), 'Re-check: checks every row (or one customer\'s), sends and publishes nothing');
$sr = $fnBody($q, 'public function sendReady()');
check(strpos($sr, 'if (!can_edit(\'sds_send_queue\')) {') !== false && strpos($sr, 'BulkPublishQueue::isRunning()') < strpos($sr, 'SendQueueCheck::checkAll(')
    && strpos($sr, 'SendQueueCheck::checkAll(') < strpos($sr, '$this->sendRows($customer, $items, $db);')
    && str_contains($sr, "AND check_status = ?"), 'Send all ready: edit rights, waits for a bulk publish, re-checks first, sends only rows found ready');
check(str_contains($fnBody($q, 'public function sendForCustomer()'), '$c = $this->sendRows($customer, $items, $db);'), 'Send all for a customer uses the same send loop');
$ck = $src('src/Services/SendQueueCheck.php');
$row = $fnBody($ck, 'public static function checkRow(');
$a1 = strpos($row, 'NotSentExplainer::customerSkipReason($row)');
$a2 = strpos($row, 'SDSAutoSendService::resolveSendTarget($db, $item)');
$a3 = strpos($row, 'SDSAutoSendService::bulkHoldReasonFor($fg, $db, $blocked)');
$a4 = strpos($row, 'self::publishedOnDisk(');
check($a1 !== false && $a1 < $a2 && $a2 < $a3 && $a3 < $a4, 'a row is checked as the send does it: customer, product, bulk publish hold, published sheet on disk');
check(!str_contains($ck, 'ensurePublished(') && !str_contains($ck, 'MailService::send('), 'the check never publishes or emails');
check(str_contains($fnBody($ck, 'public static function publishedOnDisk('), 'AliasPublisher::onDisk(AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($alias, $db), $langs))'), 'an alias is ready when its own sheet is published with the PDF on disk');
check(SendQueueCheck::reasonsOf(['check_reasons' => '["A","B"]']) === ['A', 'B'] && SendQueueCheck::reasonsOf(['check_reasons' => null]) === [], 'stored reasons are read back');
check(SendQueueCheck::item(['item_code' => 'R1-5', 'item_name' => 'ACME-1']) === 'ACME-1' && SendQueueCheck::item(['item_code' => 'R1-5', 'item_name' => 'R1-5']) === 'R1-5', 'the shipped item code: the alias when there is one');
$view = $src('src/Views/sds-send-queue/index.php');
check(str_contains($view, 'Sends to:') && str_contains($view, 'Re-check all') && str_contains($view, 'Send all ready (') && str_contains($view, "'ready'     => '<span class=\"badge badge-success\">Ready to send</span>'"),
    'the page shows who each goes to, the status, Re-check all and Send all ready');
check(str_contains($view, '<?= $bulkRunning ? \'disabled\' : \'\' ?>'), 'send buttons are disabled while a bulk publish runs');
check(str_contains($view, "onsubmit=\"return confirm(<?= e(json_encode('Re-check, then email the ready SDSs to ' . \$group['email'] . '?')) ?>);\""), 'the confirmation text is JSON-encoded (an apostrophe in an email cannot break out)');
foreach (['public function send(string $id)', 'public function sendForCustomer()', 'public function sendReady()'] as $sig) {
    $b = $fnBody($q, $sig);
    check(strpos($b, 'if (!self::takeSendLock($db)) {') !== false && strpos($b, 'if (!self::takeSendLock($db)) {') > strpos($b, 'BulkPublishQueue::isRunning()'), 'queue ' . explode('(', substr($sig, 16))[0] . '(): takes the auto-send lock (no double send with the hourly retry)');
}
$rows = $fnBody($q, 'private function sendRows(');
check(str_contains($rows, "SELECT id FROM sds_send_queue WHERE id = ? AND status = 'pending'") && str_contains($rows, "], \"id = ? AND status = 'pending'\", [(int) \$item['id']]);"), 'each row is re-checked as pending before it is emailed');
$ck2 = $fnBody($ck, 'public static function checkAll(');
check(strpos($ck2, 'NotSentExplainer::customerSkipReason($row)') < strpos($ck2, '$key = implode(') && !str_contains($ck2, "substr((string) (\$row['shipment_date']"), 'the check caches per item (not per date) and never across customers');
$cr = $fnBody($ck, 'public static function checkRow(');
check(str_contains($cr, '$sendable = array_intersect_key($have, array_flip($langs));') && str_contains($cr, "No published SDS PDF in the customer\\'s language(s)"), 'ready only with a sheet in one of the customer\'s languages');
check(str_contains($cr, 'SDSAutoSendService::publishedBaseSheet($db, $fg, \'en\') !== null;') && str_contains($cr, "' sheet is published from '"), 'an alias is ready when its product\'s sheet is published (Send publishes the alias sheet)');
$auto = $src('src/Services/SDSAutoSendService.php');
check(str_contains($auto, '$results[\'checked\'] = SendQueueCheck::checkAll($this->db, null, $explainer)[\'checked\'];')
    && str_contains($auto, '$results[\'notified\'] = NotificationService::notifyNotSent($this->db, $explainer, $results[\'errors\']);'), 'the hourly auto-send refreshes the statuses with the explainer the email used');
$mig = $src('migrations/071_resale_items_queue_check.sql');
check(str_contains($mig, 'ADD COLUMN `is_resale` TINYINT(1) NOT NULL DEFAULT 0') && str_contains($mig, 'ADD COLUMN `check_status` VARCHAR(20) NULL')
    && str_contains($mig, "('071_resale_items_queue_check')"), 'migration 071: resale mark and check columns');

echo "\nc. MariaDB buffer pool\n";
$tune = $src('scripts/tune-mariadb.sh');
check(str_contains($tune, 'TARGET_MB=$(( MEM_MB * 2 / 5 ))') && str_contains($tune, 'TARGET_MB=$(( TARGET_MB / 128 * 128 ))'), '40% of the RAM (the web server and publish workers share the VM), in 128 MB chunks');
check(str_contains($tune, 'SET GLOBAL innodb_buffer_pool_size = ${TARGET_BYTES}') && str_contains($tune, 'if [ "$CURRENT" -ge "$TARGET_BYTES" ]; then'), 'applied live, never shrunk live');
check(str_contains($tune, 'grep -rlE \'^\s*innodb[_-]buffer[_-]pool[_-]size\' /etc/mysql'), 'an admin\'s own setting is left alone');
check(str_contains($src('update.sh'), 'bash "$INSTALL_DIR/scripts/tune-mariadb.sh" || print_warn'), 'update.sh runs it');
foreach (['install.sh', 'install-ubuntu.sh'] as $f) {
    check(str_contains($src($f), 'bash "$INSTALL_DIR/scripts/tune-mariadb.sh" || true'), "{$f} runs it");
}

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
