#!/usr/bin/env php
<?php
/**
 * Resale items in auto-send, the SDS send queue and the Shipped SDS ZIP
 * (owner, 2026-12-14; migration 070) — DB-free source checks.
 *
 * A shipped code is resolved to what is sent as AliasResolver and bulk
 * publish resolve it: a finished good with a current formula, else a raw
 * material with that base code (a resale item: its own resale SDS, or an
 * alias sheet of it), else a finished good without a formula (held).
 * Before this, a resale item shipped under its own code was "Product not
 * found", a resale alias with no finished-good row "Finished good not
 * found", and a code with a formula-less finished-good row looked for a
 * finished-good sheet that never exists: none was ever sent.
 *
 * Run: php tests/Services/ResaleAutoSendTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\SDSAutoSendService as A;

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

echo "a. Own-sheet condition (pure)\n";
check(A::baseSheetWhere(['id' => 7, 'product_code' => 'R1']) === ['finished_good_id = ?', 7], 'a finished good: its own sheets');
check(A::baseSheetWhere(['id' => 0, 'product_code' => 'RS5', 'resale_rm_id' => 42]) === ['raw_material_id = ? AND finished_good_id IS NULL', 42], 'a resale item: the raw material\'s resale sheets');

echo "\nb. Resolution\n";
$auto = $src('src/Services/SDSAutoSendService.php');
$rst  = $fnBody($auto, 'public static function sendTargetForCode(');
$fo   = strpos($rst, 'is_current = 1');
$rmAt = strpos($rst, "FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1");
$lastReturn = strrpos($rst, 'return $fg;');
check($fo !== false && $rmAt !== false && $fo < $rmAt && str_contains($rst, "'resale_rm_id' => (int) \$rm['id'],") && $lastReturn !== false && $lastReturn > $rmAt,
    'a finished good with a current formula first, then the resale raw material (lowest id, as AliasResolver), then a formula-less finished good');
check(str_contains($fnBody($auto, 'public static function resolveSendTarget('), 'return self::sendTargetForCode($db, $code ?? $stripped, $isAlias ? null : $item);'), 'the code is an alias\'s base, else the pack-stripped item code');
check(str_contains($rst, 'ORDER BY EXISTS (SELECT 1 FROM sds_versions sv') && str_contains($rst, '(rm.internal_code = ?) DESC, rm.id ASC'),
    'shipped under its own code: the raw material owning a published resale sheet first (a base can have several rows), then the one with that code');
check(str_contains($fnBody($auto, 'public static function bulkHoldReasonFor('), "\$rm = !empty(\$fg['resale_rm_id']) ? ['id' => (int) \$fg['resale_rm_id']] :"), 'the hold judges the raw material whose sheet is sent');
check(str_contains($src('src/Controllers/ReportController.php'), 'sendTargetForCode($db, (string) $productCode, (string) $plainItems[0])'), 'the ZIP picks the sheet owner the same way');

echo "\nc. Every send path uses it\n";
foreach (['private function processUnsentShipments(', 'private function retryPendingQueue(', 'public function catchUpCustomer(', 'public function sendForOrderKeys('] as $sig) {
    $body = $fnBody($auto, $sig);
    $name = explode('(', substr($sig, strpos($sig, 'function ') + 9))[0];
    check(str_contains($body, '$this->sendTarget(') && !str_contains($body, 'FinishedGood::findByProductCode('), "auto-send {$name}(): resolves with sendTarget(), no finished-good-only lookup");
}
foreach (['private function processUnsentShipments(', 'public function catchUpCustomer(', 'public function sendForOrderKeys('] as $sig) {
    check(str_contains($fnBody($auto, $sig), "(!empty(\$fg['resale_rm_id']) && \$this->isNoSdsItem(\$itemName, (string) \$fg['product_code']))"),
        explode('(', substr($sig, strpos($sig, 'function ') + 9))[0] . '(): a resale item marked No SDS required is skipped');
}
check(str_contains($fnBody($auto, 'private function getLatestPublishedSds('), "return self::publishedBaseSheet(\$this->db, \$fg, 'en');"), 'the gate sheet of a non-alias item: the finished good\'s or the resale item\'s');
check(str_contains($fnBody($auto, 'private function sendOrderEmail('), '$langVersion = self::publishedBaseSheet($this->db, $fg, (string) $lang);'), 'the email attaches the resale sheet in each customer language');
check(str_contains($fnBody($auto, 'private function languagesCatchingUp('), '[$where, $id] = self::baseSheetWhere($fg);'), 'the language wait reads the resale sheets too');
check(str_contains($fnBody($auto, 'private function currentPublishedId('), "self::publishedBaseSheet(\$this->db, \$fg, 'en')"), 'a held line\'s due check reads the resale sheet');
check(str_contains($fnBody($auto, 'private function sendOrderEmail('), "\$this->db->insert('sds_send_log', self::sendLogProduct(\$this->db, \$orderItem['fg']) + ["), 'the send log records the resale item');
$slp = $fnBody($auto, 'public static function sendLogProduct(');
check(str_contains($slp, "['finished_good_id' => null, 'raw_material_id' => (int) \$fg['resale_rm_id']]") && str_contains($slp, ": ['finished_good_id' => 0];"), '... with its raw material (070), or finished_good_id 0 before 070');

$queue = $src('src/Controllers/SDSSendQueueController.php');
foreach (['public function send(string $id)', 'private function sendRows('] as $sig) {
    $body = $fnBody($queue, $sig);
    check(str_contains($body, 'SDSAutoSendService::resolveSendTarget($db, $itemIdentifier)') && !str_contains($body, 'FinishedGood::findByProductCode('), 'queue ' . explode('(', substr($sig, 16))[0] . '(): resolves resale items as auto-send does');
}
check(str_contains($fnBody($queue, 'private function findPublishedSds('), "SDSAutoSendService::publishedBaseSheet(\$db, \$fg, 'en')")
    && str_contains($fnBody($queue, 'private function sendEmail('), 'SDSAutoSendService::publishedBaseSheet($db, $fg, (string) $lang)')
    && str_contains($fnBody($queue, 'private function sendEmail('), "SDSAutoSendService::sendLogProduct(\$db, \$fg) + ["), 'queue: resale sheets attached and logged');

$report = $src('src/Controllers/ReportController.php');
check(str_contains($report, "\$target = \\SDS\\Services\\SDSAutoSendService::resolveSendTarget(\$db, \$itemName);") && str_contains($report, '$fg = \SDS\Services\SDSAutoSendService::sendTargetForCode($db, (string) $productCode, (string) $plainItems[0]);')
    && str_contains($report, 'WHERE sv.{$ownWhere}'), 'Shipped SDS ZIP: a resale item shipped under its own code exports its resale sheets');

check(str_contains($src('src/Controllers/CustomerController.php'), "COALESCE(fg.product_code, rm.internal_code)") && str_contains($src('src/Controllers/CustomerController.php'), 'SDSAutoSendService::sendLogHasRawMaterial($db)'), 'customer send history shows the resale code (only once 070 has run)');

echo "\nd. Explanations\n";
$x = $src('src/Services/NotSentExplainer.php');
check(str_contains($x, 'SDSAutoSendService::resolveSendTarget($this->db, $item)') && !str_contains($x, 'resaleNotSentReasons'), 'the SDS Not Sent email resolves items as the sender does; no "resale items are not sent" text');
check(str_contains($x, 'is a resale item with no resale SDS yet, and bulk publish only creates one for items in the CMS Resale GL group') && str_contains($x, '&& $glRm === null) {'), 'a resale item bulk publish never publishes (not a Resale GL item, no alias, no sheet): publish its first resale SDS');

echo "\ne. Migration 070\n";
$mig = $src('migrations/070_send_log_resale.sql');
check(str_contains($mig, "'ALTER TABLE `sds_send_log` MODIFY COLUMN `finished_good_id` INT UNSIGNED NULL'") && str_contains($mig, 'ADD COLUMN `raw_material_id` INT UNSIGNED NULL') && str_contains($mig, "('070_send_log_resale')"), 'finished_good_id optional, raw_material_id added, recorded');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
