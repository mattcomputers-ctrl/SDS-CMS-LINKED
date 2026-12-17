#!/usr/bin/env php
<?php
/**
 * Alias group version numbers (owner, 2026-12-17; DB-free)
 *
 * An alias group (AliasPublisher::group(): one product, one alias code
 * without its pack size) can hold sheets under several alias ids. Every
 * alias publisher numbers the group's next sheet over ALL its members and
 * writes it under the group's sheet owner (AliasPublisher::nextWrite()), so
 * the sheet written last, the one customers are sent, has the highest
 * number. Before, most publishers numbered per alias id: a pack size that
 * sorts first (Y1711UV-3G next to Y1711UV-50) got v1 next to the group's v3.
 *   a. nextGroupVersionFrom(): a pack size that sorts first joins (v4, not
 *      v1); two groups merged by a list change (v6, not v3); a group with
 *      no sheet (v1).
 *   b. representativeId() with the newest rows nextWrite() reads;
 *      dedupeRows() member_ids (the first member's description is printed).
 *   c. BulkPublishController::mergeAliasSheetTimes(): a stopped run is
 *      judged over the whole group (aliasMissingLanguages()), whichever
 *      member its sheets sit under; a finished run leaves nothing to do; a
 *      lower number written under another member is never completed with
 *      more low numbers (the 'number' plan of e. publishes it again).
 *   d. Source: every alias publisher numbers and writes through
 *      nextWrite(); no MAX(version) per alias id is left; the worker's
 *      superseded check goes over the group (publishedVersionFor(), the
 *      only version read in the worker); the resale SDS page path takes the
 *      first member by code, not the lowest id; the SDS page and FG SDS
 *      Lookup show the description the sheet prints.
 *   e. A newest sheet numbered below an older one (sheets numbered per
 *      alias before this fix, or two groups merged by a list change whose
 *      newer sheets carry the lower number), or level with another
 *      member's sheet (two members' v1 mix by language): AliasPublisher::
 *      newestIsNumberedLower() and the plan's 'number'
 *      (BulkPublishController::aliasRepublishPlan()); gone once the group's
 *      next number is written (no loop); ensurePublished() checks it too.
 *   f. A re-pointed alias (the CMS sync changed its internal code): only
 *      sheets published from the product the group resolves to now are its
 *      sheets (AliasPublisher::fromSource(), sourceSql(), fromSourceRows(),
 *      newestFromOtherSource()); the plan's 'source'; the numbers still
 *      count every product's sheets, also for 'number' (a pack size re-pointed
 *      into a group with a higher or equal old number: T2-T4); the senders,
 *      bulk publish and FG SDS Lookup read them that way.
 *
 * Run:
 *   php tests/Services/AliasGroupVersionTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

// Bootstrap App static properties without a DB connection
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);

$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\AliasPublisher;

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

/** Body of a function in a source file, from its signature to the next top-level "    }" line. */
function fn_body(string $src, string $signature): string
{
    $at = strpos($src, $signature);
    if ($at === false) {
        return '';
    }
    $end = strpos($src, "\n    }\n", $at);
    return substr($src, $at, $end === false ? null : $end - $at);
}

$languages = ['en', 'es', 'fr', 'de'];

// ---------------------------------------------------------------------
echo "a. The group's next number\n";
// A: ZZA-50 (#20) holds v3; ZZA-3G (#10, sorts first) joins with no sheet.
check(AliasPublisher::nextGroupVersionFrom([10, 20], [20 => 3]) === 4, 'a pack size that sorts first joins a group at v3: the next sheet is v4 (was v1 under the new member)');
check(AliasPublisher::nextGroupVersionFrom([20, 10], [20 => 3, 10 => 0]) === 4, 'member order does not matter');
// C: ZZC-50 (#30) v5 and ZZC-330 (#31) v2, merged by adding -330 to the list.
check(AliasPublisher::nextGroupVersionFrom([31, 30], [31 => 2, 30 => 5]) === 6, 'two groups merged by a list change: v6 (was v3 under ZZC-330)');
check(AliasPublisher::nextGroupVersionFrom([40, 41], []) === 1 && AliasPublisher::nextGroupVersionFrom([40], [99 => 7]) === 1,
    'a group with no sheet of its own starts at v1 (the 5 split groups); another alias\'s rows do not count');
check(AliasPublisher::nextGroupVersionFrom([10, 20], [10 => 1, 20 => 3]) === 4, 'an older v1 written under the new member (before this fix) does not hold the number back');

// ---------------------------------------------------------------------
echo "b. The member a sheet is written under, and what it prints\n";
$group = [['id' => 10, 'customer_code' => 'ZZA-3G', 'description' => 'Desc 3G'], ['id' => 20, 'customer_code' => 'ZZA-50', 'description' => 'Desc 50']];
check(AliasPublisher::representativeId($group, [['id' => 500, 'alias_id' => 20]]) === 20, 'A: written under ZZA-50, the member holding the group\'s newest sheet (not the new first member)');
check(AliasPublisher::representativeId($group, []) === 10, 'no sheet yet: the first member by code');
check(AliasPublisher::representativeId([['id' => 31], ['id' => 30]], [['id' => 900, 'alias_id' => 30], ['id' => 950, 'alias_id' => 31]]) === 31,
    'C: written under ZZC-330, whose sheets are newer');
$d = AliasPublisher::dedupeRows([
    ['id' => 10, 'customer_code' => 'ZZA-3G', 'description' => 'Desc 3G'],
    ['id' => 20, 'customer_code' => 'ZZA-50', 'description' => 'Desc 50'],
    ['id' => 21, 'customer_code' => 'ZZB-50', 'description' => 'Desc B'],
]);
check(array_column($d, 'member_ids') === [[10, 20], [21]] && array_column($d, 'description') === ['Desc 3G', 'Desc B'] && array_column($d, 'id') === [10, 21],
    'dedupeRows(): every member of a group (member_ids); the first member by code is kept (its description is printed)', $d);

// ---------------------------------------------------------------------
echo "c. A stopped run is judged over the whole group\n";
$since = '2026-12-17 08:00:00';
$old   = '2026-10-19 08:01:00';
$at    = '2026-12-17 09:00:00';
$v3all = [];
foreach ($languages as $l) {
    $v3all[$l] = ['v' => 3, 'last' => $old];
}
// A run stopped after English: v4 English under ZZA-50 (#20); the first member ZZA-3G (#10) has nothing.
$byAlias = [20 => ['en' => ['v' => 4, 'last' => $at]] + $v3all];
$merged  = BP::mergeAliasSheetTimes([10, 20], $byAlias);
$run     = 0;
check(BP::aliasMissingLanguages($merged, $since, $languages, $run) === ['es', 'fr', 'de'] && $run === 4,
    'a run stopped after English, its sheets under the second member: Spanish, French and German still need v4', [$merged, $run]);
check(BP::aliasesIncomplete([10 => $merged], $since, $languages) && !BP::aliasesIncomplete([10 => $byAlias[10] ?? []], $since, $languages),
    'the product is listed to complete (judging only the first member\'s own sheets missed it)');
// The run finished: every language at v4 under #20; #10 still has none.
$done = [20 => array_map(static fn(array $p): array => ['v' => 4, 'last' => $at], $v3all)];
check(BP::aliasMissingLanguages(BP::mergeAliasSheetTimes([10, 20], $done), $since, $languages) === [] && !BP::aliasesIncomplete([10 => BP::mergeAliasSheetTimes([10, 20], $done)], $since, $languages),
    'a finished run: nothing to do the next hour (no loop)');
// Before this fix: v1 English under the new member #10 (since the run began) next to v3 under #20.
$legacy = [10 => ['en' => ['v' => 1, 'last' => $at]], 20 => $v3all];
$runL   = 0;
check(BP::aliasMissingLanguages(BP::mergeAliasSheetTimes([10, 20], $legacy), $since, $languages, $runL) === [] && $runL === 3
    && BP::aliasMissingLanguages($legacy[10], $since, $languages) === ['es', 'fr', 'de'],
    'a v1 written under another member before this fix is not completed with more v1 sheets (each language already has v3 or more; the \'number\' plan of e. publishes the group again at v4)', $runL);
check(BP::mergeAliasSheetTimes([10, 20], [10 => ['en' => ['v' => 1, 'last' => $at]], 20 => ['en' => ['v' => 3, 'last' => $old]]]) === ['en' => ['v' => 3, 'last' => $at]]
    && BP::mergeAliasSheetTimes([10, 20], [10 => ['en' => ['v' => 3, 'last' => $old]], 20 => ['en' => ['v' => 1, 'last' => $at]]]) === ['en' => ['v' => 3, 'last' => $at]]
    && BP::mergeAliasSheetTimes([10], [20 => $v3all]) === [],
    'per language: the highest version and the newest time of any member (whichever member holds them); members only');

// ---------------------------------------------------------------------
echo "d. Source\n";
$src = static fn(string $rel): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $rel));
$bpc = $src('src/Controllers/BulkPublishController.php');
$sdc = $src('src/Controllers/SDSController.php');
$suc = $src('src/Controllers/SDSUpdateController.php');
$aps = $src('src/Services/AliasPublisher.php');
$wkr = $src('scripts/publish-worker.php');
$perId = [];
foreach (['src', 'scripts', 'cron', 'public'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (str_ends_with((string) $f, '.php') && preg_match('/MAX\(version\)[^"]*FROM sds_versions\s+WHERE alias_id = \?/', $src(substr((string) $f, strlen($basePath) + 1)), $m)) {
            $perId[] = substr((string) $f, strlen($basePath) + 1);
        }
    }
}
check($perId === [], 'no publisher numbers an alias sheet by MAX(version) of one alias id', $perId);
$bwi = fn_body($bpc, 'public static function buildWorkItems(');
check(str_contains($bwi, "\$next = \\SDS\\Services\\AliasPublisher::nextWrite(\$alias, \$db, null, ['fg' => (int) \$fg['id'], 'rm' => null]);")
    && str_contains($bwi, "\$next = \\SDS\\Services\\AliasPublisher::nextWrite(\$alias, \$db, null, ['fg' => null, 'rm' => \$rmId]);")
    && substr_count($bwi, "'version'           => \$next['version'],") === 2 && substr_count($bwi, "'alias_id'          => \$next['alias_id'],") === 2
    && substr_count($bwi, "'alias_description' => \$alias['description'],") === 2,
    'bulk publish (finished good and resale alias items): the group\'s next number, under the group\'s sheet owner, the first member\'s description');
$ci = fn_body($bpc, 'private static function completionItems(');
check(str_contains($ci, '$next = \SDS\Services\AliasPublisher::nextWrite($alias, $db, null, $source);') && str_contains($ci, "\$runVersion = \$next['version'];")
    && str_contains($ci, "'alias_id'          => \$next['alias_id'],") && str_contains($ci, "\$next['ids']"),
    'bulk publish completions: judged over every member, at the group\'s next number when the run gave it none, under the group\'s sheet owner');
check(str_contains(fn_body($bpc, 'private static function aliasSheetData('), "self::mergeAliasSheetTimes(\$rep['member_ids'], \$byAlias)"),
    'the planner judges a stopped run over the whole group');
$pa = fn_body($sdc, 'private function publishAliases(');
$pr = fn_body($sdc, 'private function publishResaleAliases(');
foreach (['SDS page (finished good)' => $pa, 'SDS page (resale)' => $pr] as $label => $body) {
    check(str_contains($body, '\SDS\Services\AliasPublisher::nextWrite($alias, $db);') && substr_count($body, '=> $targetId,') === 2 && !str_contains($body, "(int) \$alias['id'],\n                    'language'"),
        $label . ': the group\'s next number, rows and audit under the group\'s sheet owner');
}
check(!str_contains($pr, 'MIN(id)') && str_contains($pr, 'self::deduplicateAliasesByBaseCode($db->fetchAll(') && str_contains($pr, 'ORDER BY customer_code ASC, id ASC'),
    'SDS page (resale): one alias per group, the first by code (its description), as everywhere else (was the lowest id)');
$pu = fn_body($suc, 'private function publishAliasSDSs(');
check(str_contains($pu, '$next        = \SDS\Services\AliasPublisher::nextWrite($alias, $db);') && str_contains($pu, "'alias_id'         => \$next['alias_id'],")
    && str_contains($pu, 'SELECT id, customer_code, description, internal_code_base FROM aliases'),
    'SDS Update Required: the group\'s next number, under the group\'s sheet owner');
check(str_contains(fn_body($aps, 'public static function publish('), '$next      = self::nextWrite($alias, $db, $group, AliasResolver::sourceOf($res));'), 'AliasPublisher::publish() (sends): the same helper');
$pvf = fn_body($bpc, 'public static function publishedVersionFor(');
check(str_contains($wkr, "\$supRow = ['v' => \\SDS\\Controllers\\BulkPublishController::publishedVersionFor(\$item, \$db)];")
    && !str_contains($wkr, 'FROM sds_versions') && !str_contains($wkr, 'groupPublishedVersion(')
    && str_contains($pvf, "if (isset(\$item['alias_id'])) {\n            return \\SDS\\Services\\AliasPublisher::groupPublishedVersion((int) \$item['alias_id'], \$lang, \$db);"),
    'bulk publish worker: an alias item is skipped when its group already has that number or higher in that language (publishedVersionFor(): the worker reads no version itself)');
check(str_contains(fn_body($aps, 'public static function groupPublishedVersion('), "WHERE alias_id IN (\" . implode(',', array_fill(0, count(\$ids), '?')) . \") AND language = ? AND status = 'published' AND is_deleted = 0\"")
    && str_contains(fn_body($aps, 'public static function groupPublishedVersion('), 'self::group($alias, $db)'),
    'groupPublishedVersion(): every member of the group, published and not deleted, in that language');
$show = fn_body($sdc, 'public function index(');
$view = $src('src/Views/sds/index.php');
check(str_contains($show, '$aliasPrintDescriptions[$aid] = \SDS\Services\AliasPublisher::printedDescription($aliasRow, $db);')
    && str_contains($show, "'aliasPrintDescriptions' => \$aliasPrintDescriptions,")
    && str_contains($view, '<?= e($displayAliasCode) ?> — <?= e($displayAliasDescription) ?>')
    && str_contains($view, "\$displayAliasDescription = (\$aliasPrintDescriptions ?? [])[(int) \$aliasId] ?? (string) \$aliasInfo['alias_description'];"),
    'SDS page: each alias card is headed with the description its sheet prints (the group\'s first member by code), not the sheet owner\'s');
$fgm = $src('src/Models/FinishedGood.php');
check(str_contains(fn_body($fgm, 'private static function aliasGroups('), 'ORDER BY customer_code ASC, id ASC')
    && str_contains(fn_body($fgm, 'private static function aliasGroups('), "'description' => \$group[0]['description'],")
    && str_contains(fn_body($fgm, 'public static function lookupAllAliases('), "\$row['description']  = \$groups[\$aliasId]['description'] ?? \$row['alias_description'];"),
    'FG SDS Lookup: an alias row shows the description its sheet prints (the group\'s first member by code), not the lowest id\'s');
check(str_contains(fn_body($aps, 'public static function printedDescription('), "return (string) (\$group[0]['description'] ?? \$alias['description'] ?? '');"),
    'printedDescription(): the group\'s first member by code');

// ---------------------------------------------------------------------
echo "e. A newest sheet numbered below an older one\n";
$r = static fn(int $id, int $v): array => ['id' => $id, 'version' => $v];
check(AliasPublisher::newestIsNumberedLower([$r(5, 3), $r(6, 3), $r(9, 1)]) && AliasPublisher::newestIsNumberedLower([$r(30, 5), $r(40, 2)]),
    'a newest v1 next to an older v3 (numbered per alias before this fix); a merged group whose newer sheets are v2 next to v5');
check(!AliasPublisher::newestIsNumberedLower([]) && !AliasPublisher::newestIsNumberedLower([$r(5, 3), $r(9, 4)]) && !AliasPublisher::newestIsNumberedLower([$r(5, 3), $r(9, 1), $r(13, 4)])
    && !AliasPublisher::newestIsNumberedLower([$r(5, 3), $r(6, 3), $r(7, 3)]) && !AliasPublisher::newestIsNumberedLower([$r(9, 4), $r(5, 3)]),
    'in order (also after the group\'s next number is written, and with rows in any order): nothing to do');
// With members (alias_id): Q1 ZZQ1-50 (#50) v1 in every language (June, the previous product version), ZZQ1-3G (#3) v1 English only (newest).
$m = static fn(int $id, int $v, int $aid): array => ['id' => $id, 'version' => $v, 'alias_id' => $aid];
check(AliasPublisher::newestIsNumberedLower([$m(10, 1, 50), $m(11, 1, 50), $m(12, 1, 50), $m(13, 1, 50), $m(20, 1, 3)]),
    'Q1: the newest sheet (v1, ZZQ1-3G) is level with another member\'s v1: true (the other languages would send ZZQ1-50\'s June v1)');
check(AliasPublisher::newestIsNumberedLower([$m(10, 1, 50), $m(11, 1, 50), $m(20, 1, 3), $m(21, 1, 3)]),
    'Q2: both members complete at v1, one language deleted under the newest member: true (that language would send the other member\'s v1)');
check(!AliasPublisher::newestIsNumberedLower([$m(10, 1, 50), $m(11, 1, 50), $m(20, 2, 3), $m(21, 2, 3), $m(22, 2, 3)])
    && !AliasPublisher::newestIsNumberedLower([$m(20, 1, 3), $m(21, 1, 3), $m(30, 2, 3)]) && !AliasPublisher::newestIsNumberedLower([$m(10, 3, 50), $m(20, 3, 3), $m(21, 4, 3)]),
    'after the one-time republish (v2 under one member), or one member only, or the other member below: false (no loop)');
check(AliasPublisher::numberedLower(1, 3, [3 => 1, 50 => 1]) && AliasPublisher::numberedLower(1, 3, [3 => 3]) && !AliasPublisher::numberedLower(2, 3, [3 => 2, 50 => 1])
    && !AliasPublisher::numberedLower(4, 3, [3 => 4, 50 => 3]) && AliasPublisher::numberedLower(4, 3, [3 => 4, 50 => 5]),
    'numberedLower(): another member at or above the newest number, or any sheet above it');
// The plan. ZZM-3G (#31, sorts first) holds the newer v2 (#950), ZZM-50 (#30) the older v5 (#900); both print ZZM.
$rowsM = [['id' => 31, 'customer_code' => 'ZZM-3G'], ['id' => 30, 'customer_code' => 'ZZM-50']];
$pathM = [900 => 'p/ZZM_v5.pdf', 950 => 'p/ZZM_v2.pdf'];
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 950], $pathM, [900 => 5, 950 => 2], [30 => 5, 31 => 2]) === [31 => 'number'],
    'the plan: the group\'s newest sheet is below its highest number: \'number\' (keyed by the first member, as completionItems() looks it up)');
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 990], $pathM + [990 => 'p/ZZM_v6.pdf'], [900 => 5, 990 => 6], [30 => 5, 31 => 6]) === [],
    'once the group\'s next number (v6) is written it is the newest and the highest: nothing is due (no loop)');
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 950], $pathM, [900 => 5, 950 => 5], [30 => 5, 31 => 5]) === [31 => 'number'],
    'the same number under two members (Q1, Q2: a v1 of the previous product version under ZZM-50 next to the newest v1): \'number\' (was nothing)');
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 950], $pathM, [], [30 => 5, 31 => 2]) === [],
    'the newest sheet\'s version not read: nothing');
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 990], $pathM + [990 => 'p/ZZM_v6.pdf'], [900 => 5, 990 => 6], [30 => 5, 31 => 6]) === []
    && BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 990], $pathM + [990 => 'p/ZZM_v2.pdf'], [900 => 1, 990 => 2], [30 => 1, 31 => 2]) === [],
    'after the one-time republish at the group\'s next number only its member holds that number: nothing due (no loop)');
check(BP::aliasRepublishPlan($rowsM, [30 => 900, 31 => 950], [900 => 'p/ZZM_v5.pdf', 950 => 'p/ZZM-3G_v2.pdf'], [900 => 5, 950 => 2], [30 => 5, 31 => 2]) === [31 => 'code'],
    'a newest sheet that also prints another code: \'code\' (published again either way)');
$by   = fn_body($bpc, 'private static function aliasRepublishByBase(');
$for  = fn_body($bpc, 'private static function aliasRepublishFor(');
$sd   = fn_body($bpc, 'private static function aliasSheetData(');
$plan = fn_body($bpc, 'public static function aliasRepublishPlan(');
check(str_contains($by, "'SELECT id, pdf_path, version FROM sds_versions WHERE id IN ('") && str_contains($by, 'self::aliasRepublishPlan($rows, $newest, $paths, $versions, $highest, $newestAny, $otherHigh);')
    && str_contains($sd, "\$highest[\$aid] = max(\$highest[\$aid] ?? 0, (int) \$r['v']);") && str_contains($sd, 'self::aliasRepublishByBase($db, $resolvable, $newest, $highest, $newestAny, $otherHigh)')
    && str_contains($sd, "\$otherHigh[\$aid] = max(\$otherHigh[\$aid] ?? 0, (int) \$r['v']);")
    && str_contains($for, 'MAX(CASE WHEN {$srcSql} THEN id END) AS newest_id, MAX(CASE WHEN {$srcSql} THEN version END) AS v, MAX(id) AS any_id') && str_contains($for, "AND status = 'published' AND is_deleted = 0")
    && str_contains($for, 'MAX(CASE WHEN {$srcSql} THEN NULL ELSE version END) AS ov') && str_contains($for, 'array_merge($srcArgs, $srcArgs, $srcArgs, $ids)')
    && str_contains($for, "'SELECT id, pdf_path, version FROM sds_versions WHERE id IN ('") && str_contains($for, 'self::aliasRepublishPlan($rows, $newest, $paths, $versions, $highest, $newestAny, $otherHigh);'),
    'the planner and the completion read the newest sheet\'s version and the highest version (published, not deleted) of every member');
check(str_contains($ci, 'if ($runVersion === 0 || isset($republish[$aliasId])) {') && str_contains($ci, '$republish = $aliases === [] ? [] : self::aliasRepublishFor($db, $code, $source);'),
    'the completion publishes a group the plan names at the group\'s next number in every language');
$ens = fn_body($aps, 'public static function ensurePublished(');
check(str_contains($ens, '$rows   = self::fromSourceRows($all, $source);') && str_contains($ens, '$have   = self::onDisk(self::latestPerLanguage($rows, $wanted));')
    && str_contains($ens, 'if ($have === [] || (!self::newestIsNumberedLower($rows, self::otherSourceHighest($all, $source)) && !self::newestFromOtherSource($all, $source)'),
    'a send publishes such a group again first (ensurePublished(), as for a sheet that prints another code)');
check(str_contains($plan, "} elseif (isset(\$versions[\$g['newest']]) && \\SDS\\Services\\AliasPublisher::numberedLower(\$versions[\$g['newest']], \$g['owner'],")
    && str_contains($plan, "\$g['other'] > 0 ? \$g['members'] + [\\SDS\\Services\\AliasPublisher::OTHER_SOURCE => \$g['other']] : \$g['members'])) {"),
    'the plan uses the same rule as the senders (numberedLower(), another product\'s numbers as another member\'s)');

// ---------------------------------------------------------------------
echo "f. A re-pointed alias: only sheets of the product it points at now\n";
$fgSrc = ['fg' => 7, 'rm' => null];
$rmSrc = ['fg' => null, 'rm' => 9];
check(AliasPublisher::fromSource(['finished_good_id' => 7, 'raw_material_id' => null], $fgSrc) && !AliasPublisher::fromSource(['finished_good_id' => 8, 'raw_material_id' => null], $fgSrc)
    && AliasPublisher::fromSource(['finished_good_id' => null, 'raw_material_id' => 9], $rmSrc) && !AliasPublisher::fromSource(['finished_good_id' => 7, 'raw_material_id' => 9], $rmSrc)
    && !AliasPublisher::fromSource(['finished_good_id' => null, 'raw_material_id' => 9], $fgSrc) && !AliasPublisher::fromSource(['finished_good_id' => 7], null),
    'fromSource(): a formula alias\'s rows carry its finished good, a resale alias\'s its raw material and no finished good; an alias that resolves to nothing has no sheet');
check(AliasPublisher::sourceSql($fgSrc, 'sv.') === ['sv.finished_good_id = ?', [7]] && AliasPublisher::sourceSql($rmSrc) === ['(finished_good_id IS NULL AND raw_material_id = ?)', [9]]
    && AliasPublisher::sourceSql(null) === ['0 = 1', []], 'sourceSql(): the same rule in SQL');
// P: ZZRVX-50 (#7) held v3 of ZZRVE (fg 4); the CMS re-points it to ZZRVF (fg 5).
$pRows = [['id' => 100, 'alias_id' => 7, 'finished_good_id' => 4, 'version' => 3, 'language' => 'en'], ['id' => 101, 'alias_id' => 7, 'finished_good_id' => 4, 'version' => 3, 'language' => 'es']];
$newSrc = ['fg' => 5, 'rm' => null];
check(AliasPublisher::fromSourceRows($pRows, $newSrc) === [] && AliasPublisher::latestPerLanguage(AliasPublisher::fromSourceRows($pRows, $newSrc)) === []
    && AliasPublisher::newestFromOtherSource($pRows, $newSrc) && count(AliasPublisher::fromSourceRows($pRows, ['fg' => 4, 'rm' => null])) === 2,
    'P: the old product\'s v3 is not ZZRVX-50\'s sheet any more: nothing to send, the newest sheet is another product\'s (published again from ZZRVF)');
$pAfter = array_merge($pRows, [['id' => 200, 'alias_id' => 7, 'finished_good_id' => 5, 'version' => 4, 'language' => 'en'], ['id' => 201, 'alias_id' => 7, 'finished_good_id' => 5, 'version' => 4, 'language' => 'es']]);
check(array_column(AliasPublisher::latestPerLanguage(AliasPublisher::fromSourceRows($pAfter, $newSrc), ['en', 'es']), 'id') === [200, 201] && !AliasPublisher::newestFromOtherSource($pAfter, $newSrc)
    && !AliasPublisher::newestIsNumberedLower(AliasPublisher::fromSourceRows($pAfter, $newSrc)),
    'after the publish from ZZRVF (v4, above the old v3): sent, nothing due again');
check(AliasPublisher::newestFromOtherSource(array_merge($pAfter, [['id' => 300, 'alias_id' => 7, 'finished_good_id' => 6, 'version' => 5]]), $newSrc),
    're-pointed again (and back): the newest sheet is another product\'s, so the group is published again');
check(BP::aliasRepublishPlan([['id' => 7, 'customer_code' => 'ZZRVX-50']], [], [], [], [], [7 => 101]) === [7 => 'source']
    && BP::aliasRepublishPlan([['id' => 7, 'customer_code' => 'ZZRVX-50']], [7 => 201], [201 => 'p/ZZRVX_v4.pdf'], [201 => 4], [7 => 4], [7 => 201]) === []
    && BP::aliasRepublishPlan([['id' => 7, 'customer_code' => 'ZZRVX-50']], [7 => 90], [90 => 'p/ZZRVX_v2.pdf'], [90 => 2], [7 => 2], [7 => 101]) === [7 => 'source']
    && BP::aliasRepublishPlan([['id' => 7, 'customer_code' => 'ZZRVX-50']], [], [], [], []) === [],
    'the plan: \'source\' when the group\'s newest sheet is another product\'s (none of its own, or older ones); nothing once it has its own newest; not checked without $newestAny');
check(BP::aliasRepublishPlan([['id' => 7, 'customer_code' => 'UV49-8500-2G'], ['id' => 8, 'customer_code' => 'UV49-9800-2G']], [], [], [], [], [7 => 101]) === [7 => 'source', 8 => 'new'],
    'a split code next to a re-pointed one: \'new\' (its customers had the shared sheet)');
check(AliasPublisher::nextGroupVersionFrom([7], [7 => 3]) === 4, 'the numbers count the old product\'s sheets: the new product\'s first sheet for ZZRVX is v4, not v1');
// T2-T4 (reviewer, 2026-12-17): ZZRPY-3G (#1, sorts first) was re-pointed into ZZRPY-50's (#2) group; its
// old product's v5 (#800) is older by id than the group's v2 (#950) from the current product.
$rowsT = [['id' => 1, 'customer_code' => 'ZZRPY-3G'], ['id' => 2, 'customer_code' => 'ZZRPY-50']];
check(AliasPublisher::otherSourceHighest([['finished_good_id' => 4, 'version' => 5], ['finished_good_id' => 5, 'version' => 2], ['finished_good_id' => 4, 'version' => 3]], $newSrc) === 5
    && AliasPublisher::otherSourceHighest([['finished_good_id' => 5, 'version' => 2]], $newSrc) === 0
    && AliasPublisher::otherSourceHighest([['finished_good_id' => null, 'raw_material_id' => 9, 'version' => 7]], $fgSrc) === 7,
    'otherSourceHighest(): the highest number among another product\'s sheets (0: none)');
check(AliasPublisher::newestIsNumberedLower([$m(950, 2, 2), $m(951, 2, 2)], 5) && AliasPublisher::newestIsNumberedLower([$m(950, 1, 2)], 1)
    && !AliasPublisher::newestIsNumberedLower([$m(950, 2, 2)], 1) && !AliasPublisher::newestIsNumberedLower([$m(950, 6, 2), $m(951, 6, 2)], 5),
    'send time: the group\'s v2 below (or level with) another product\'s v5 under a re-pointed pack size: true; v6 above it: false (no loop)');
check(BP::aliasRepublishPlan($rowsT, [2 => 950], [950 => 'p/ZZRPY_v2.pdf'], [950 => 2], [2 => 2], [1 => 800, 2 => 950], [1 => 5]) === [1 => 'number']
    && BP::aliasRepublishPlan($rowsT, [2 => 950], [950 => 'p/ZZRPY_v1.pdf'], [950 => 1], [2 => 1], [1 => 800, 2 => 950], [1 => 1]) === [1 => 'number'],
    'T2/T3/T4: the plan says \'number\' when another product\'s sheet under a re-pointed pack size has a higher or the same number (was: nothing; its customers got v2 after v5, or the completion was skipped every hour)');
check(BP::aliasRepublishPlan($rowsT, [2 => 990], [990 => 'p/ZZRPY_v6.pdf'], [990 => 6], [2 => 6], [1 => 800, 2 => 990], [1 => 5]) === []
    && BP::aliasRepublishPlan($rowsT, [2 => 950], [950 => 'p/ZZRPY_v2.pdf'], [950 => 2], [2 => 2], [1 => 800, 2 => 950]) === [],
    'after the one-time republish at v6 (above the old product\'s v5): nothing due (no loop); without other products\' numbers: as before');
$ar  = $src('src/Services/AliasResolver.php');
$sd2 = fn_body($bpc, 'private static function aliasSheetData(');
$fgl = fn_body($fgm, 'private static function aliasGroupSheets(');
check(str_contains(fn_body($aps, 'public static function publishedRows('), 'self::fromSourceRows(self::groupSheets($alias, $db)')
    && str_contains(fn_body($aps, 'public static function nextWrite('), "AND {\$srcSql} THEN id END) AS newest_id")
    && str_contains(fn_body($aps, 'public static function nextWrite('), 'MAX(version) AS v,')
    && str_contains($sd2, '$sources = \SDS\Services\AliasResolver::sourcesForBases($db);') && str_contains($sd2, 'if (!\SDS\Services\AliasPublisher::fromSource($r, $srcOf[$aid] ?? null)) {')
    && str_contains($sd2, "GROUP BY finished_good_id, alias_id, language") && str_contains($sd2, "GROUP BY raw_material_id, alias_id, language")
    && str_contains($ci, 'AND {$aliasSrcSql}') && str_contains($ci, '$republish = $aliases === [] ? [] : self::aliasRepublishFor($db, $code, $source);')
    && str_contains($fgl, 'AliasPublisher::fromSourceRows($sheets, $source)')
    && str_contains(fn_body($ar, 'public static function sourcesForBases('), 'GROUP BY SUBSTRING_INDEX(internal_code, \'-\', 1)'),
    'publishedRows() (every sender), nextWrite() (the sheet owner; the number over every product), bulk publish\'s plan and completion, and FG SDS Lookup keep the current product\'s sheets; sources in two queries');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
