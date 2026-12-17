#!/usr/bin/env php
<?php
/**
 * Language in SDS PDF file names (2026-10-22) — DB-free.
 *
 * The owner's rule: nothing for English, "_ESP" for Spanish (and _FRA
 * French, _DEU German). Stored files carry it after the version
 * (UVNG009_v3.pdf / UVNG009_v3_ESP.pdf), as do SDS Archive entries. Checks
 * the helper, the stored name, the archive entry of a file stored before the
 * change (_es), and that every place an SDS PDF is named for a user puts the
 * tag in: the three downloads, previews, both export ZIPs, the shipped-SDS
 * ZIP and email attachments.
 *
 * Names people see (owner, 2026-12-15; replaces the 2026-12-14 email and
 * ZIP names R1055_v3_ESP.pdf): no version, the tag before "SDS":
 * R1055_SDS.pdf / R1055_ESP_SDS.pdf (sds_file_name(); SdsFileNameTest
 * covers the whole rule). Both email paths (shipment emails and the SDS
 * send queue) attach every one of the customer's languages.
 *
 * Run: php tests/Services/SdsFileLanguageTest.php
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\SdsArchiveController;
use SDS\Services\PDFService;
use SDS\Services\SDSAutoSendService;
use SDS\Services\SDSPreviewResponse;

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

echo "a. The tag\n";
$tags = array_map('sds_language_suffix', ['en' => 'en', 'es' => 'es', 'fr' => 'fr', 'de' => 'de']);
check($tags === ['en' => '', 'es' => '_ESP', 'fr' => '_FRA', 'de' => '_DEU'], 'nothing for English; _ESP, _FRA, _DEU', $tags);
check(sds_language_suffix('EN') === '' && sds_language_suffix(' Es ') === '_ESP' && sds_language_suffix('') === '', 'any case or spacing; blank = English');
check(sds_language_suffix('it') === '_IT' && sds_language_tag('es') === 'ESP' && sds_language_tag('en') === '', 'another language: its code upper-cased; the bare tag');

echo "\nb. Stored files (PDFService)\n";
check(PDFService::versionedBaseName('UVNG009', 3, 'en') === 'UVNG009_v3', 'English: UVNG009_v3');
check(PDFService::versionedBaseName('UVNG009', 3, 'es') === 'UVNG009_v3_ESP', 'Spanish: UVNG009_v3_ESP', PDFService::versionedBaseName('UVNG009', 3, 'es'));
check(PDFService::versionedBaseName('ACME01_PL_Acme', 2, 'de') === 'ACME01_PL_Acme_v2_DEU', 'private label: ..._v2_DEU');

echo "\nc. Previews\n";
check(SDSPreviewResponse::filename(['meta' => ['product_code' => 'UVNG009', 'language' => 'es', 'sds_version' => 3]]) === 'UVNG009_ESP_SDS.pdf', 'a published version: UVNG009_ESP_SDS.pdf');
check(SDSPreviewResponse::filename(['meta' => ['product_code' => 'UVNG009', 'language' => 'en']]) === 'UVNG009_DRAFT_SDS.pdf', 'a draft: UVNG009_DRAFT_SDS.pdf');
check(SDSPreviewResponse::filename(['meta' => ['product_code' => 'UVNG009', 'language' => 'de']]) === 'UVNG009_DRAFT_DEU_SDS.pdf', 'a German draft: UVNG009_DRAFT_DEU_SDS.pdf');

echo "\nd. SDS Archive entries\n";
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_v2_es.pdf', 2, 'es') === 'UVNG009_v2_ESP.pdf', 'a file stored before the change: _es becomes _ESP');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_v2_fr_2.pdf', 2, 'fr') === 'UVNG009_v2_FRA_2.pdf', '... the clash counter stays after it');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_v2_ESP.pdf', 2, 'es') === 'UVNG009_v2_ESP.pdf', 'a new file keeps its name');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_v2.pdf', 2, 'en') === 'UVNG009_v2.pdf', 'English unchanged');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_SDS_es_20261001_120000.pdf', 2, 'es') === 'UVNG009_v2_ESP.pdf', 'a file stored before 2026-10-08 ({code}_SDS_{lang}_{stamp}) is named from its row');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_SDS_en_20261001_120000_2.pdf', 1, 'en') === 'UVNG009_v1.pdf', '... English loses its _en (clash counter dropped)');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_SDS_de_20260501_090000_a1b2c3d4.pdf', 4, 'de') === 'UVNG009_v4_DEU.pdf', '... also the older form with a random tag');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_SDS_es_20261001_120000.pdf', 2, 'fr') === 'UVNG009_SDS_es_20261001_120000.pdf', '... only when the stored language is the row\'s');
check(SdsArchiveController::archiveEntryName('public/generated-pdfs/UVNG009_v12_es.pdf', 2, 'es') === 'UVNG009_v12_es.pdf', 'only the row\'s own version is matched');

echo "\ne. Email attachments (SDSAutoSendService::attachmentName)\n";
$used = [];
check(SDSAutoSendService::attachmentName('R1055', 'en', $used) === 'R1055_SDS.pdf', 'English: R1055_SDS.pdf');
check(SDSAutoSendService::attachmentName('R1055', 'es', $used) === 'R1055_ESP_SDS.pdf', 'Spanish: R1055_ESP_SDS.pdf');
check(SDSAutoSendService::attachmentName('R1055', 'fr', $used) === 'R1055_FRA_SDS.pdf' && SDSAutoSendService::attachmentName('R1055', 'de', $used) === 'R1055_DEU_SDS.pdf', 'French _FRA, German _DEU');
$used = [];
check(SDSAutoSendService::attachmentName(' R1055-84 ', 'ES', $used) === 'R1055_ESP_SDS.pdf', 'pack extension cut, spaces and case ignored, no version');
check(SDSAutoSendService::attachmentName('AB/12 X', 'en', $used) === 'AB_12_X_SDS.pdf', 'unsafe characters become _');
check(SDSAutoSendService::attachmentName('-84', 'en', $used) === '-84_SDS.pdf', 'nothing left after the cut: the whole code is kept');
$used = [];
$names = [
    SDSAutoSendService::attachmentName('R1055', 'en', $used),
    SDSAutoSendService::attachmentName('R1055-50', 'en', $used),
    SDSAutoSendService::attachmentName('R1055', 'en', $used),
    SDSAutoSendService::attachmentName('R1055', 'es', $used),
];
check($names === ['R1055_SDS.pdf', 'R1055_2_SDS.pdf', 'R1055_3_SDS.pdf', 'R1055_ESP_SDS.pdf'], 'a different sheet with the same name in one email: R1055_2_SDS.pdf, _3', $names);
check(array_keys($used) === ['r1055_sds.pdf', 'r1055_2_sds.pdf', 'r1055_3_sds.pdf', 'r1055_esp_sds.pdf'], '... and every name used is recorded', array_keys($used));
$used = [];
$names = [
    SDSAutoSendService::attachmentName('E6391-50-50', 'en', $used, ['id' => 9, 'product_code' => 'E6391-50']),
    SDSAutoSendService::attachmentName('E7000-22-22', 'es', $used, ['id' => 0, 'product_code' => 'E7000', 'resale_rm_id' => 4, 'resale_code' => 'E7000-22']),
    SDSAutoSendService::attachmentName('UV00-9500-2G', 'en', $used),
];
check($names === ['E6391_SDS.pdf', 'E7000_ESP_SDS.pdf', 'UV00-9500_SDS.pdf'],
    'a product\'s own sheet is named with the code it prints (finished good E6391-50 -> E6391, resale E7000-22 -> E7000); an alias with its own code', $names);
// An alias sheet's printed code (AliasPublisher::printedCode) is used as is: never cut again.
$used = [];
$names = [
    SDSAutoSendService::attachmentName('UV00-9500-2G', 'en', $used, null, 'UV00-9500'),
    SDSAutoSendService::attachmentName('UV49-9800-2G', 'es', $used, null, 'UV49-9800'),
    SDSAutoSendService::attachmentName('UV49-8500-2G', 'en', $used, null, ' UV49-8500 '),
];
check($names === ['UV00-9500_SDS.pdf', 'UV49-9800_ESP_SDS.pdf', 'UV49-8500_SDS.pdf'],
    'alias attachments use the code the alias sheet prints, as given (UV00-9500 is not cut to UV00; UV49-8500 and UV49-9800 are two products with two sheets, 2026-12-17)', $names);

echo "\nf. Every naming site uses the helper\n";
$src = static fn (string $rel): string => (string) file_get_contents($basePath . '/' . $rel);
$sites = [
    'src/Controllers/SDSController.php'        => '$filename = \SDS\Services\SdsFileName::forSheet($db, $version);',
    'src/Controllers/LookupController.php'     => '$filename = \SDS\Services\SdsFileName::forSheet($db, $version);',
    'src/Controllers/PrivateLabelController.php' => '$filename = \SDS\Services\SdsFileName::forPrivateLabel(',
    'src/Services/SdsFileName.php'             => "return sds_file_name(self::sheetCode(\$db, \$row, \$alias), (string) (\$row['language'] ?? 'en'), '', \$older, \$draft);",
    'src/Controllers/ExportController.php'     => "sds_unique_file_name(\$zipNames, sds_pack_code((string) \$v['product_code']), (string) \$v['language'])",
    'scripts/export-worker.php'                => "sds_unique_file_name(\$zipNames, sds_pack_code((string) \$v['product_code']), (string) \$v['language'])",
    'src/Services/SDSAutoSendService.php'      => "self::attachmentName((string) \$itemIdentifier, (string) \$lang, \$usedAttachNames, \$aliasRows === null ? \$fg : null, \$aliasRows === null ? '' : \$aliasSheetCode)",
    'src/Controllers/SDSSendQueueController.php' => "SDSAutoSendService::attachmentName((string) \$itemIdentifier, \$lang, \$usedNames, \$this->aliasRows === null ? \$fg : null, \$this->aliasRows === null ? '' : \$this->aliasSheetCode)",
];
check(str_contains($src('src/Services/SDSAutoSendService.php'), "\$aliasSheetCode = \$alias ? AliasPublisher::printedCode(\$alias, \$this->db) : '';")
    && str_contains($src('src/Controllers/SDSSendQueueController.php'), '$this->aliasSheetCode = AliasPublisher::printedCode($alias, $db);'),
    'emails name an alias sheet after the code it prints (AliasPublisher::printedCode)');
foreach ($sites as $rel => $needle) {
    check(str_contains($src($rel), $needle), basename($rel) . ' names the PDF with the language tag');
}
$queue = $src('src/Controllers/SDSSendQueueController.php');
check(!str_contains($queue, "'_SDS.pdf'") && !str_contains($queue, "'_SDS'") && str_contains($queue, 'foreach ($languages as $lang)') && str_contains($queue, 'Customer::getLanguages($customer)'),
    'SDS send queue: every one of the customer\'s languages, not English only');
check(!str_contains($src('src/Services/SDSAutoSendService.php'), "'_SDS'"), 'shipment emails: no hand-built _SDS (only sds_file_name() writes it)');
check(str_contains($queue, "ensurePublished((int) \$alias['id'], current_user_id(), 'Published for the SDS send queue', \$db, ['en'])")
    && str_contains($queue, 'AliasPublisher::onDisk(AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($full, $db), $wanted)) + $rows'),
    'queue alias: English is the gate; other languages that cannot be published fall back to what is on disk');
$migration = $src('migrations/068_send_log_language_list.sql');
check(str_contains($migration, 'MODIFY COLUMN `language` VARCHAR(50)') && str_contains($migration, "('068_send_log_language_list')"),
    'migration 068 widens sds_send_log.language for the comma list ("de,en,es,fr" = 11 characters)');
check(substr_count($queue . $src('src/Services/SDSAutoSendService.php'), 'email sent but sds_send_log not written') === 2,
    'a failed log write after the email went out is not reported as a failed send (queue and shipment emails)');

echo "\ng. Queue holds (owner, 2026-12-14)\n";
$fnBody = static function (string $file, string $sig): string {
    $start = strpos($file, $sig);
    if ($start === false) {
        return '';
    }
    $next = strpos($file, "\n    public function ", $start + strlen($sig));
    $nextPrivate = strpos($file, "\n    private function ", $start + strlen($sig));
    $ends = array_filter([$next, $nextPrivate], static fn ($p) => $p !== false);
    return substr($file, $start, ($ends !== [] ? min($ends) : strlen($file)) - $start);
};
foreach (['public function send(string $id)', 'public function sendForCustomer()'] as $sig) {
    // Send all: the bulk-running check is in sendForCustomer(), the per-row
    // hold and send in sendRows() (shared with Send all ready, 2026-12-14).
    $body = $fnBody($queue, $sig) . ($sig === 'public function sendForCustomer()' ? $fnBody($queue, 'private function sendRows(') : '');
    $running = strpos($body, 'if (BulkPublishQueue::isRunning()) {');
    $hold    = strpos($body, '$hold = SDSAutoSendService::bulkHoldReasonFor($fg, $db, $this->bulkBlocked);');
    $find    = strpos($body, '$this->findPublishedSds(');
    check($running !== false && $hold !== false && $find !== false && $running < $hold && $hold < $find
        && str_contains($body, 'SDSAutoSendService::holdQueueRow($db, $item, $hold);'),
        'queue ' . explode('(', substr($sig, 16))[0] . '(): waits for a running bulk publish, then holds and flags a product bulk publish cannot publish, before any alias is published or mail sent');
}
$auto = $src('src/Services/SDSAutoSendService.php');
foreach (['private function processUnsentShipments(', 'private function retryPendingQueue(', 'public function catchUpCustomer(', 'public function sendForOrderKeys('] as $sig) {
    $body = $fnBody($auto, $sig);
    $hold = strpos($body, '$hold = $this->bulkHoldReason($fg);');
    $find = strpos($body, '$this->getLatestPublishedSds(');
    check($hold !== false && $find !== false && $hold < $find, 'auto-send ' . explode('(', substr($sig, strpos($sig, 'function ') + 9))[0] . '(): holds a product bulk publish cannot publish before any alias is published or mail sent');
}
check(str_contains($fnBody($auto, 'private function retryPendingQueue('), 'self::holdQueueRow($this->db, $item, $hold);'), 'the cron retry keeps a held item pending and flags it');
check(str_contains($fnBody($auto, 'public function sendForOrderKeys('), "if (BulkPublishQueue::isRunning()) {\n            return ['emails_sent' => 0, 'queued' => 0, 'skipped' => 0, 'errors' => [self::BULK_RUNNING_MESSAGE]];"),
    'send for selected orders: refused while a bulk publish runs');
check(str_contains($fnBody($auto, 'public function catchUpCustomer('), '$deferForBulk = BulkPublishQueue::isRunning();') && str_contains($fnBody($auto, 'public function catchUpCustomer('), '$hold = self::WAITING_FOR_BULK_REASON;'),
    'catch-up: while a bulk publish runs, lines are queued (Waiting) for the next auto-send');
$pns = $fnBody($auto, 'public function processNewShipments(');
check(strpos($pns, 'if (BulkPublishQueue::isRunning()) {') !== false && strpos($pns, 'if (BulkPublishQueue::isRunning()) {') < strpos($pns, '$this->processUnsentShipments(')
    && str_contains($pns, "\$results['deferred'] = 'another bulk publish runner is active"),
    'the cron auto-send is deferred (nothing stamped or retried) while another runner is active');
$lockAt = strpos($pns, 'SELECT GET_LOCK(?, 0) AS g", [self::SEND_LOCK]');
check($lockAt !== false && $lockAt < strpos($pns, '$this->processUnsentShipments(') && str_contains($pns, 'SELECT RELEASE_LOCK(?)", [self::SEND_LOCK]')
    && strpos($pns, '} finally {') !== false,
    'one auto-send at a time: a second sync finishing together defers instead of emailing the same shipments');
$sfc = $fnBody($queue, 'public function sendForCustomer()') . $fnBody($queue, 'private function sendRows(');
check(str_contains($sfc, "ORDER BY shipment_date, id") && str_contains($sfc, 'if (isset($emailed[$sendKey])) {')
    && strpos($sfc, "\$sendKey .= '@' . (string) (\$item['shipment_date'] ?? '');") < strpos($sfc, 'if (isset($emailed[$sendKey])) {')
    && strpos($sfc, '$emailed[$sendKey] = true;') > strpos($sfc, '$result = $this->sendEmail('),
    'queue Send all: an OSHA-mode customer gets one email per product (every_order: per product and shipment date); later rows of it are resolved with that email');
$bpq = $src('src/Services/BulkPublishQueue.php');
check(str_contains($bpq, 'SELECT IS_USED_LOCK(?) AS holder, CONNECTION_ID() AS me') && str_contains($bpq, "(string) \$row['holder'] !== (string) \$row['me']"),
    'a run is detected by its runner lock held by another connection (orphaned rows do not count; the runner\'s own post-job auto-send is not deferred)');
check(str_contains($src('cron/bulk-publish.php'), 'if (!$bp_requiredFromCmsSync && !BulkPublishQueue::hasPending()) {'),
    'a runner emails only after its last queued job, not between jobs');
check(str_contains($src('cron/cms-sync.php'), "if (!empty(\$sendResults['deferred'])) {"), 'cms-sync logs a deferred auto-send');
$holdFn = $fnBody($auto, 'public static function bulkHoldReasonFor(');
check(str_contains($holdFn, "BulkPublishController::computeEligibleFinishedGoods(\$db, true)['blocked']") && str_contains($holdFn, "empty(\$fg['is_active'])")
    && str_contains($holdFn, 'is_current = 1') && !str_contains($holdFn, "['version']"),
    'the hold uses bulk publish\'s own check (blocked, inactive, no current formula), not version numbers');
$noFormula = strpos($holdFn, 'is_current = 1');
check(str_contains($holdFn, "BulkPublishController::computeEligibleResaleItems(\$db)['blocked']") && str_contains($holdFn, "FROM raw_materials WHERE SUBSTRING_INDEX(internal_code, '-', 1) = ? ORDER BY id ASC LIMIT 1")
    && $noFormula < strpos($holdFn, "empty(\$fg['is_active'])"),
    'a code with no current formula that is a raw material is judged by the resale check, as AliasResolver resolves it');
foreach (['private function processUnsentShipments(', 'public function catchUpCustomer('] as $sig) {
    $body = $fnBody($auto, $sig);
    check(str_contains($body, "if (\$this->heldSendDue(\$customer, \$fg, \$itemName, \$row['date_shipped'] ?? null)) {")
        && !str_contains($body, "\$row['date_shipped'] ?? null, null)"),
        'auto-send ' . explode('(', substr($sig, strpos($sig, 'function ') + 9))[0] . '(): a held line is queued when a send is due against the newest published sheet (an OSHA update is not dropped)');
}
$due = $fnBody($auto, 'private function currentPublishedId(');
check(str_contains($due, 'AliasPublisher::latestPerLanguage(AliasPublisher::publishedRows($alias, $this->db)') && !str_contains($due, 'ensurePublished'),
    'the due check reads the published sheet without publishing anything');
$retry = $fnBody($auto, 'private function retryPendingQueue(');
check(str_contains($retry, "\$firstOrder = self::coveredByEarlierOrder(\$planned, \$customer, \$sendKey, \$orderKey);") && str_contains($retry, "\$orders[\$firstOrder]['queue_ids'][] = (int) \$item['id'];"),
    'retry: OSHA modes email an item once per run; its other held rows are resolved with that email');
check(str_contains($retry, '$now = self::clampReason($this->sdsUnavailableReason());'), 'retry: a row that is no longer held but has no sheet shows the real reason');
$sfo = $fnBody($auto, 'public function sendForOrderKeys(');
$sfoHold = substr($sfo, strpos($sfo, '$hold = $this->bulkHoldReason($fg);'), 400);
check(!str_contains($sfoHold, 'queueForReview') && str_contains($sfoHold, "\$results['held']"), 'send for selected orders: a held item is reported, not queued for the mode-based retry');
check(substr_count($src('src/Controllers/CustomerController.php'), "item(s) not sent. Details: ") === 2, 'send for selected orders: the flash names items not sent even when other orders were sent or one failed');
$report = $src('src/Controllers/ReportController.php');
check(!str_contains($report, "'_SDS' . sds_language_suffix(") && !str_contains($report, 'versionedBaseName')
    && substr_count($report, 'sds_unique_file_name($zipNames, \SDS\Services\SDSAutoSendService::fileCode((string) $itemCode') === 1
    && substr_count($report, 'sds_unique_file_name($zipNames, \SDS\Services\AliasPublisher::printedCode($matchedAlias, $db), (string) $lang)') === 1,
    'ReportController: both shipped-SDS ZIP entries are {item}[_ESP]_SDS.pdf (the old {item}_SDS_ESP form never comes back)');
check(str_contains($report, "'_' . (sds_language_tag(\$exportLang) ?: 'EN')") && str_contains($src('scripts/export-worker.php'), "(sds_language_tag(\$language) ?: 'EN')"),
    'ZIP names: _ESP etc., EN kept so an English-only ZIP is told apart');
check(str_contains($src('src/Controllers/SdsArchiveController.php'), 'self::archiveEntryName((string) $v[\'pdf_path\'], (int) $v[\'version\'], (string) $v[\'language\'])'), 'the archive names its entries');
$old = [];
foreach (['src/Controllers/SDSController.php', 'src/Controllers/LookupController.php', 'src/Controllers/PrivateLabelController.php', 'src/Controllers/ExportController.php',
          'scripts/export-worker.php', 'src/Controllers/ReportController.php', 'src/Services/SDSAutoSendService.php', 'src/Controllers/SDSSendQueueController.php',
          'src/Services/SDSPreviewResponse.php', 'src/Services/PDFService.php'] as $rel) {
    if (preg_match('/[\'"]_[\'"] \. strtoupper\(\$(v\[\'language\'\]|lang|exportLang|language)\)|[\'"]_[\'"] \. \$version\[\'language\'\]|sanitize_filename\(\$lang\)/', $src($rel))) {
        $old[] = $rel;
    }
}
check($old === [], 'no site builds the old _es / _ES suffix any more', $old);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
