#!/usr/bin/env php
<?php
/**
 * Pack extension list (owner, 2026-12-17) — DB-free.
 *
 * "If a product was sent to a customer in multiple different packs, they
 * should only get one SDS because the package doesn't change the SDS's
 * content. If the same item was sent under multiple different aliases, each
 * alias should be treated as a different product. Make sure that the pack
 * extensions are not showing up on the SDSs." ... "UV49-9800-50 contains the
 * pack extension -50, so the list would contain -50. The list would not
 * contain -9800."
 *
 * Checks:
 *   a. PackExtensions::DEFAULT, and the same list in config.example.php and
 *      migration 074 (seed and SQL pattern)
 *   b. parse(): separators, optional hyphen, case, de-duplication, errors
 *   c. strip(): every example, repeated endings, case, idempotence, kept whole,
 *      empty and custom lists; sds_pack_code() (sds_alias_print_code() is gone)
 *   d. list(): settings -> config -> DEFAULT, never throws, cached, resetCache();
 *      the column check before migration 074 (hasBaseColumn(), baseColumnSql())
 *   e. alias groups: printedCode(), dedupeRows(), stale printed codes, stored
 *      file names, bulk publish's republish plan, the Lookup's group key
 *   f. sends: sendOnceKey() and attachment names for the owner's examples; the
 *      send log found by code or sheet; one email per product across orders
 *   g. Admin Settings helper (code endings not on the list, shipped own codes
 *      included), saved note, confirmation of big changes; resale labels
 *   h. source: no alias grouping or alias code uses the first hyphen; the
 *      writers of aliases.customer_code_base; update.sh step; guards before
 *      migration 074; migration 074 fills only blank values
 *
 * Run: php tests/Services/PackExtensionsTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

// App static properties without a DB connection.
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $basePath);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

use SDS\Controllers\AdminController;
use SDS\Controllers\BulkPublishController;
use SDS\Core\Database;
use SDS\Services\AliasPublisher;
use SDS\Services\PackExtensions as PE;
use SDS\Services\SDSAutoSendService;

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
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}
$src = static fn(string $rel): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . '/' . $rel));
// One method's source: from its signature to the next method (LF).
$fnBody = static function (string $file, string $sig): string {
    $start = strpos($file, $sig);
    if ($start === false) {
        return '';
    }
    $ends = array_filter([strpos($file, "\n    public function ", $start + 10), strpos($file, "\n    private function ", $start + 10),
                          strpos($file, "\n    public static function ", $start + 10), strpos($file, "\n    private static function ", $start + 10)], static fn($p) => $p !== false);
    return substr($file, $start, ($ends !== [] ? min($ends) : strlen($file)) - $start);
};

echo "a. The default list\n";
$want = ['-50', '-3G', '-84', '-2G', '-10', '-54', '-82', '-41', '-80', '-1G', '-S52', '-S82', '-5G', '-5GNR', '-S21',
    '-55M', '-S40', '-12', '-20', '-1GT', '-23', '-53', '-85', '-55F', '-S20', '-83', '-40', '-ST', '-5GWR', '-22',
    '-SEM6', '-21', '-5GR', '-30F', '-11', '-13', '-55P', '-5GL', '-5GP', '-30GF', '-55GF', '-51', '-81', '-01QE'];
check(PE::DEFAULT === $want, 'DEFAULT: the 44 pack sizes of the lead\'s list, in that order', PE::DEFAULT);
check(array_intersect(['-330', '-2020', '-500', '-600', '-PY', '-6017', '-9500', '-9501', '-9800', '-8500'], PE::DEFAULT) === [],
    'not pack sizes, not listed: -330, -2020, -500, -600, -PY, -6017, -9500, -9501, -9800, -8500');
check(PE::normalize(PE::DEFAULT) === PE::DEFAULT && PE::parse(PE::toText(PE::DEFAULT)) === PE::DEFAULT, 'DEFAULT is normalised and round-trips through the stored text');
$cfgEx = require $basePath . '/config/config.example.php';
check(($cfgEx['sds']['pack_extensions'] ?? null) === PE::DEFAULT, 'config.example.php sds.pack_extensions is the same list');
$mig = $src('migrations/074_alias_code_base.sql');
preg_match('/CONCAT_WS\(CHAR\(10 USING utf8mb4\),(.*?)\)\s*\);/s', $mig, $m);
preg_match_all("/'([^']*)'/", $m[1] ?? '', $seed);
check(($seed[1] ?? []) === PE::DEFAULT && str_contains($mig, "INSERT IGNORE INTO `settings` (`key`, `value`) VALUES (\n    'sds.pack_extensions',"),
    'migration 074 seeds settings sds.pack_extensions with the same list, one per line, only when missing', $seed[1] ?? null);
check(str_contains($mig, "SET @pack_re = _utf8mb4'" . PE::sqlPattern(PE::DEFAULT) . "' COLLATE utf8mb4_unicode_ci;"),
    'migration 074 backfills with PackExtensions::sqlPattern(DEFAULT)');
check(PE::sqlPattern(PE::DEFAULT) === '(?i)(?:-(?:5GNR|5GWR|SEM6|30GF|55GF|01QE|S52|S82|S21|55M|S40|1GT|55F|S20|5GR|30F|55P|5GL|5GP|50|3G|84|2G|10|54|82|41|80|1G|5G|12|20|23|53|85|83|40|ST|22|21|11|13|51|81))+$'
    && PE::sqlPattern([]) === '' && PE::pattern([]) === null,
    'SQL pattern: longest entries first, repeated, case ignored; empty list: no pattern');

echo "\nb. parse()\n";
check(PE::parse("-50, 3g  5GR\n-50\n\t s52\r\n") === ['-50', '-3G', '-5GR', '-S52'], 'new lines, commas, spaces and tabs separate; hyphen optional; upper case; duplicates once, in the order typed');
check(PE::parse('') === [] && PE::parse(" \n , ") === [], 'empty input: empty list (nothing is cut)');
check(PE::parse('-ABCDEFGHIJ') === ['-ABCDEFGHIJ'], '10 letters or digits: allowed');
$err = null;
try {
    PE::parse("-50 --3G 5/G ABCDEFGHIJK -50.5 é");
} catch (\InvalidArgumentException $e) {
    $err = $e->getMessage();
}
check($err !== null && str_contains($err, '"--3G"') && str_contains($err, '"5/G"') && str_contains($err, '"ABCDEFGHIJK"') && str_contains($err, '"-50.5"') && str_contains($err, '"é"')
    && !str_contains($err, '"-50"') && str_contains($err, '1 to 10 letters or digits'),
    'bad entries are all named in one message (two hyphens, other characters, 11 characters); good ones are not', $err);
check(PE::tryParse('-50 5/G') === null && PE::tryParse('-50') === ['-50'], 'tryParse(): null for an invalid list');
check(PE::normalize([' -5g', '5G', '', 'st', '-ST']) === ['-5G', '-ST'], 'normalize(): upper case, one hyphen, blanks dropped, de-duplicated');

echo "\nc. strip()\n";
$ex = [
    'E6391-50-10' => 'E6391', 'E6391-50-50' => 'E6391', 'E7000-22-22' => 'E7000', 'UV49-9800-50' => 'UV49-9800', 'UV49-9800' => 'UV49-9800',
    '56-330-50' => '56-330', '56-330' => '56-330', 'H-CS-500' => 'H-CS-500', 'UVBP-2020-22' => 'UVBP-2020', 'UVBP-2020' => 'UVBP-2020',
    '00-600-1G' => '00-600', 'B1876-80' => 'B1876', 'B1876-50' => 'B1876', 'KT25-024U-01HA-5GR' => 'KT25-024U-01HA', 'KP50-007U-01QE' => 'KP50-007U',
    'R1055-84' => 'R1055', 'R1055-50' => 'R1055', '009-PY-54' => '009-PY', 'UVC-6017-23' => 'UVC-6017', 'H-CS' => 'H-CS',
    '-50' => '-50', '50' => '50', '-50-50' => '-50-50', 'R1055' => 'R1055', '' => '', '7.5" WAX SKIN PAPER' => '7.5" WAX SKIN PAPER',
    'AB-1/2' => 'AB-1/2', 'X-5GNR' => 'X', 'X-5G' => 'X', 'X-5GN' => 'X-5GN', 'X-50X' => 'X-50X', 'X50' => 'X50',
];
$got = [];
foreach (array_keys($ex) as $c) {
    $got[(string) $c] = PE::strip((string) $c);
}
check($got === array_map('strval', $ex), 'the owner\'s and lead\'s examples (and: only whole endings after a hyphen are cut; kept whole when nothing would be left)', $got);
check(PE::strip(' uv49-9800-2g ') === 'uv49-9800' && PE::strip('r1055-s52') === 'r1055' && PE::strip("R1055-84\n") === 'R1055', 'case ignored, the code\'s own case kept; trimmed');
$idem = true;
foreach (array_merge(array_keys($ex), ['A-50-3G-84', 'Q-5GR-5G', '-3G-50']) as $c) {
    $once = PE::strip((string) $c);
    $idem = $idem && PE::strip($once) === $once;
}
check($idem && PE::strip('A-50-3G-84') === 'A' && PE::strip('-3G-50') === '-3G-50', 'idempotent; every listed ending is cut (A-50-3G-84 -> A)');
check(PE::strip('R1055-84', []) === 'R1055-84' && PE::strip(' R1055-84 ', []) === 'R1055-84', 'empty list: nothing is cut (trimmed only)');
$custom = PE::parse('-9800 50');
check(PE::strip('UV49-9800-50', $custom) === 'UV49' && PE::strip('UV49-9800-84', $custom) === 'UV49-9800-84' && PE::strip('UV49-9800-50', ['-84']) === 'UV49-9800-50',
    'a custom list is used as given (listing -9800 would cut the product code: the help text says not to)');
check(sds_pack_code('UV49-9800-50') === 'UV49-9800' && sds_pack_code('E6391-50-10') === PE::strip('E6391-50-10') && sds_pack_code('56-330') === '56-330',
    'sds_pack_code() is PackExtensions::strip()');
check(!function_exists('sds_alias_print_code'), 'sds_alias_print_code() is gone: alias sheets print AliasPublisher::printedCode() (= sds_pack_code())');
check(strip_pack_extension('UV49-9800-50') === 'UV49' && \SDS\Services\AliasResolver::stripPack('UV49-9800-50') === 'UV49',
    'matching own codes keeps the code before the first hyphen (strip_pack_extension(), AliasResolver::stripPack())');

echo "\nd. list()\n";
PE::resetCache();
check(PE::list() === PE::DEFAULT, 'no database, no config list: DEFAULT (never throws)');
$cfgRef = $cfg->getValue();
$c2 = $cfgRef;
$c2['sds']['pack_extensions'] = "-50\n-3G";
$cfg->setValue(null, $c2);
PE::resetCache();
check(PE::list() === ['-50', '-3G'], 'config sds.pack_extensions as text');
$c2['sds']['pack_extensions'] = ['50', '-3g'];
$cfg->setValue(null, $c2);
PE::resetCache();
check(PE::list() === ['-50', '-3G'], 'config sds.pack_extensions as an array (config.example.php)');
$c2['sds']['pack_extensions'] = '-50 5/G';
$cfg->setValue(null, $c2);
PE::resetCache();
check(PE::list() === PE::DEFAULT, 'an invalid config list: DEFAULT');
$cfg->setValue(null, $cfgRef);

final class ColumnCheckDb extends Database
{
    public int $reads = 0;
    public function __construct(public bool $has)
    {
    }
    public function fetch(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS') && str_contains($sql, "COLUMN_NAME = 'customer_code_base'")) {
            $this->reads++;
            return $this->has ? ['x' => 1] : null;
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }
}
PE::resetCache();
$ccd = new ColumnCheckDb(false);
check(!PE::hasBaseColumn($ccd) && PE::baseColumnSql($ccd, 'a') === 'a.customer_code' && PE::baseColumnSql($ccd) === 'customer_code' && $ccd->reads === 1,
    'before migration 074: no column; alias groups are counted by customer_code (checked once per process)');
PE::resetCache();
$ccd = new ColumnCheckDb(true);
check(PE::hasBaseColumn($ccd) && PE::baseColumnSql($ccd, 'a2') === 'a2.customer_code_base' && $ccd->reads === 1, 'with migration 074: customer_code_base');
PE::assumeBaseColumn(false);
check(!PE::hasBaseColumn($ccd) && $ccd->reads === 1, 'assumeBaseColumn() (tests) answers without the database');
PE::resetCache();
check(PE::hasBaseColumn($ccd) && $ccd->reads === 2, 'resetCache() checks the column again (each auto-send pass, bulk job and alias import)');
PE::resetCache();

final class PackSettingsDb extends Database
{
    public int $reads = 0;
    public array $updates = [];
    public function __construct(public ?string $value, public array $aliases = [])
    {
    }
    public function fetch(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'FROM settings')) {
            $this->reads++;
            if ($params !== [PE::SETTING_KEY]) {
                throw new \RuntimeException('unexpected settings key');
            }
            return $this->value === null ? null : ['value' => $this->value];
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }
    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'SELECT id, customer_code, customer_code_base FROM aliases')) {
            return $this->aliases;
        }
        throw new \RuntimeException('unexpected fetchAll: ' . $sql);
    }
    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if ($table === 'aliases' && array_keys($data) === ['customer_code_base'] && $where === 'id = ?') {
            $this->updates[(int) $whereParams[0]] = $data['customer_code_base'];
            return 1;
        }
        throw new \RuntimeException('unexpected update: ' . $table);
    }
    public function getPdo(): \PDO
    {
        return new class extends \PDO {
            public function __construct() {}
            public function inTransaction(): bool { return true; }
        };
    }
}
PE::resetCache();
$sdb = new PackSettingsDb("-50\n-9800");
check(PE::list($sdb) === ['-50', '-9800'] && PE::list($sdb) === ['-50', '-9800'] && $sdb->reads === 1, 'Admin Settings row wins; read once per process (cached)');
PE::resetCache();
check(PE::list(new PackSettingsDb('')) === [], 'an empty settings value is an empty list (nothing is cut)');
PE::resetCache();
check(PE::list(new PackSettingsDb(null)) === PE::DEFAULT, 'no settings row: config, else DEFAULT');
PE::resetCache();
check(PE::list(new PackSettingsDb('-50 ??')) === PE::DEFAULT, 'an unreadable settings value: config, else DEFAULT');
PE::resetCache();

echo "\n   refreshAliasBases()\n";
$adb = new PackSettingsDb(null, [
    ['id' => 1, 'customer_code' => 'UV49-9800-50', 'customer_code_base' => 'UV49'],
    ['id' => 2, 'customer_code' => 'R1055-84', 'customer_code_base' => 'R1055'],
    ['id' => 3, 'customer_code' => 'H-CS-500', 'customer_code_base' => ''],
]);
$r = PE::refreshAliasBases($adb, PE::DEFAULT, true);
check($r['checked'] === 3 && $r['changed'] === 2 && $adb->updates === [] && array_column($r['examples'], 'to') === ['UV49-9800', 'H-CS-500'],
    'dry run: counts and examples, nothing written', $r);
$r = PE::refreshAliasBases($adb, PE::DEFAULT);
check($r['changed'] === 2 && $adb->updates === [1 => 'UV49-9800', 3 => 'H-CS-500'], 'only rows that differ are written (inside the caller\'s transaction)', $adb->updates);
$adb2 = new PackSettingsDb(null, [['id' => 2, 'customer_code' => 'R1055-84', 'customer_code_base' => 'R1055']]);
check(PE::refreshAliasBases($adb2, [])['changed'] === 1 && $adb2->updates === [2 => 'R1055-84'], 'an empty list makes each code its own base');

echo "\ne. Alias groups\n";
check(AliasPublisher::printedCode(['customer_code' => 'UV49-9800-2G']) === 'UV49-9800' && AliasPublisher::printedCode(['customer_code' => 'UV49-8500-2G']) === 'UV49-8500'
    && AliasPublisher::printedCode(['customer_code' => '56-330-50']) === '56-330' && AliasPublisher::printedCode(['customer_code' => 'UVBP-2020-22']) === 'UVBP-2020',
    'printedCode(): UV49-9800-2G prints UV49-9800 (was UV49), 56-330-50 prints 56-330 (was 56), UVBP-2020-22 prints UVBP-2020');
$rows = [
    ['id' => 1, 'customer_code' => 'UV49-8500-2G', 'description' => 'UV PLASTECH MIXING GREEN'],
    ['id' => 2, 'customer_code' => 'UV49-8500-84', 'description' => 'UV PLASTECH MIXING GREEN'],
    ['id' => 3, 'customer_code' => 'UV49-9800-2G', 'description' => 'UV M/IQ / VINYLCURE LED MIXING GREEN'],
    ['id' => 4, 'customer_code' => 'uv49-9800-50', 'description' => 'UV M/IQ / VINYLCURE LED MIXING GREEN'],
];
$d = AliasPublisher::dedupeRows($rows);
check(array_column($d, 'id') === [1, 3] && array_column($d, 'customer_code') === ['UV49-8500', 'UV49-9800']
    && array_column($d, 'description') === ['UV PLASTECH MIXING GREEN', 'UV M/IQ / VINYLCURE LED MIXING GREEN'],
    'dedupeRows(): one sheet per alias code (case ignored as MySQL does), each with its own code and description', $d);
$st = static fn(string $p, string $c): bool => AliasPublisher::isStalePrintedCode($p, $c);
check($st('UV49', 'UV49-8500') && $st('R1055-84', 'R1055') && $st('UV00', 'UV00-9500') && !$st('uv49-8500', 'UV49-8500 ') && !$st('', 'UV49-8500'),
    'a sheet that prints another code is stale (UV49 on UV49-8500, a pack size R1055-84); the same code or unknown is not');
$stems = [
    'public/generated-pdfs/UV49_v3.pdf' => 'UV49', 'config/../public/generated-pdfs/UV49-8500_v1_ESP.pdf' => 'UV49-8500',
    'public/generated-pdfs/R1055-84_v2_es.pdf' => 'R1055-84', 'x/R1055_v12_DEU_2.pdf' => 'R1055', 'x\\Y_v1_3.pdf' => 'Y',
    'public/generated-pdfs/R1055_SDS_en_20261217_101010.pdf' => null, 'x.pdf' => null, '' => null, 'AB_v1_CD_v3.pdf' => 'AB_v1_CD',
];
$gotStems = [];
foreach (array_keys($stems) as $p) {
    $gotStems[(string) $p] = AliasPublisher::fileStem((string) $p);
}
check($gotStems === $stems, 'fileStem(): the code part of {code}_v{n}[_{LANG}][_{k}].pdf; other forms unknown', $gotStems);
check(AliasPublisher::fileStemPrintsOtherCode('p/UV49_v3.pdf', 'UV49-8500') && !AliasPublisher::fileStemPrintsOtherCode('p/uv49-8500_v4_FRA.pdf', 'UV49-8500')
    && !AliasPublisher::fileStemPrintsOtherCode('p/x.pdf', 'UV49-8500') && AliasPublisher::fileStemPrintsOtherCode('p/A_B_v1.pdf', 'A C') && !AliasPublisher::fileStemPrintsOtherCode('p/A_B_v1.pdf', 'A B'),
    'fileStemPrintsOtherCode(): compared with sanitize_filename() of the printed code, case ignored; unknown names never');

// Bulk publish: alias groups of one product to publish again (aliasRepublishPlan()).
$aliases = [
    ['id' => 10, 'customer_code' => 'UV49-8500-2G'], ['id' => 11, 'customer_code' => 'UV49-8500-84'],
    ['id' => 12, 'customer_code' => 'UV49-9800-2G'], ['id' => 13, 'customer_code' => 'UV49-9800-84'],
    ['id' => 14, 'customer_code' => 'R2-50'], ['id' => 15, 'customer_code' => 'NEW1-50'],
    ['id' => 16, 'customer_code' => 'OK7-50'], ['id' => 17, 'customer_code' => 'OK7-84'],
];
$newest = [11 => 501, 14 => 600, 16 => 700, 17 => 650];
$paths  = [501 => 'public/generated-pdfs/UV49_v3_ESP.pdf', 600 => 'public/generated-pdfs/R2-50_v2.pdf', 700 => 'public/generated-pdfs/OK7_v4.pdf'];
$vers   = [501 => 3, 600 => 2, 700 => 4, 650 => 3];       // sheet id => version (newest sheets: highest numbers)
$high   = [11 => 3, 14 => 2, 16 => 4, 17 => 3];           // alias id => highest version
$plan = BulkPublishController::aliasRepublishPlan($aliases, $newest, $paths, $vers, $high);
check($plan === [10 => 'code', 12 => 'new', 14 => 'code'],
    'UV49-8500 (sheet prints UV49): again under its code; UV49-9800 (no sheet, shared UV49\'s): new; R2 (sheet prints R2-50): again; a never-published alias and a current one: nothing', $plan);
check(BulkPublishController::aliasRepublishPlan($aliases, $newest, [501 => 'p/UV49-8500_v4.pdf', 600 => 'p/R2_v3.pdf', 700 => 'p/old_name.pdf'], $vers, $high) === [12 => 'new'],
    'after the republish (stems match) only the new group is left; a file name in another form says nothing');
check(BulkPublishController::aliasRepublishPlan($aliases, $newest + [12 => 800], array_replace($paths, [800 => 'p/UV49-9800_v1.pdf', 501 => 'p/UV49-8500_v4.pdf', 600 => 'p/R2_v3.pdf']), $vers + [800 => 1], $high + [12 => 1]) === [],
    'once UV49-9800 has its sheet nothing is due: no endless republish');

echo "\nf. Sends\n";
// The FG SDS Lookup's alias groups (FinishedGood::aliasGroupKey()): the stored code without the pack size.
$gk = static fn(array $a): string => \SDS\Models\FinishedGood::aliasGroupKey($a);
check($gk(['internal_code_base' => '2ug0188', 'customer_code' => 'UV49-8500-2G', 'customer_code_base' => 'UV49-8500']) === "2UG0188\0UV49-8500"
    && $gk(['internal_code_base' => '2UG0188', 'customer_code' => 'UV49-9800-2G', 'customer_code_base' => 'UV49-9800']) !== $gk(['internal_code_base' => '2UG0188', 'customer_code' => 'UV49-8500-84', 'customer_code_base' => 'UV49-8500'])
    && $gk(['internal_code_base' => '2UG0188', 'customer_code' => 'UV49-8500-84', 'customer_code_base' => 'UV49-8500']) === $gk(['internal_code_base' => '2UG0188', 'customer_code' => 'uv49-8500-2g', 'customer_code_base' => 'uv49-8500']),
    'Lookup group key: internal base + stored code without the pack size, case ignored; UV49-8500 and UV49-9800 are two groups');
check($gk(['internal_code_base' => 'X', 'customer_code' => 'UV49-9800-2G', 'customer_code_base' => 'UV49']) === "X\0UV49"
    && $gk(['internal_code_base' => 'X', 'customer_code' => 'UV49-9800-2G', 'customer_code_base' => '']) === "X\0UV49-9800"
    && $gk(['internal_code_base' => 'X', 'customer_code' => 'UV49-9800-2G']) === "X\0UV49-9800",
    'Lookup group key: the stored value wins (a list saved elsewhere); blank or no column: strip() of the code');

$k = static fn(string $item, int $sheetId): string => SDSAutoSendService::sendOnceKey($item, ['id' => $sheetId]);
check($k('R1055-50', 5) === $k('R1055-84', 5), 'R1055-50 and R1055-84 (one product, two packs): one key, one SDS');
check($k('UV49-8500-2G', 7) !== $k('UV49-9800-2G', 8) && $k('UV49-8500-2G', 7) === 'UV49-8500#7' && $k('UV49-9800-2G', 8) === 'UV49-9800#8',
    'UV49-8500-2G and UV49-9800-2G (two aliases): two keys, two SDSs');
check($k('B1876-50', 9) !== $k('B1876-80', 10), 'B1876-50 (E5847) and B1876-80 (E4216): two products, two keys');
$used  = [];
$names = [
    SDSAutoSendService::attachmentName('UV49-8500-2G', 'en', $used, null, AliasPublisher::printedCode(['customer_code' => 'UV49-8500-2G'])),
    SDSAutoSendService::attachmentName('UV49-9800-2G', 'en', $used, null, AliasPublisher::printedCode(['customer_code' => 'UV49-9800-2G'])),
    SDSAutoSendService::attachmentName('B1876-50', 'en', $used, null, AliasPublisher::printedCode(['customer_code' => 'B1876-50'])),
    SDSAutoSendService::attachmentName('B1876-80', 'en', $used, null, AliasPublisher::printedCode(['customer_code' => 'B1876-80'])),
    SDSAutoSendService::attachmentName('R1055-84', 'es', $used),
];
check($names === ['UV49-8500_SDS.pdf', 'UV49-9800_SDS.pdf', 'B1876_SDS.pdf', 'B1876_2_SDS.pdf', 'R1055_ESP_SDS.pdf'],
    'attachment names: UV49-8500_SDS.pdf and UV49-9800_SDS.pdf; B1876_SDS.pdf and B1876_2_SDS.pdf; no pack size', $names);
check(SDSAutoSendService::fileCode('UV49-9800-50') === 'UV49-9800' && SDSAutoSendService::fileCode('56-330-50') === '56-330', 'fileCode(): the shipped code without its pack size only');

// The send log (shouldSend()): found by the code shipped OR by the sheet, so another pack size of a product already sent is not sent again.
[$sql, $par] = SDSAutoSendService::sendLogLookup(7, 'R1055-84', 501);
check(str_contains($sql, 'WHERE slog.customer_id = ? AND (slog.item_identifier = ? OR slog.sds_version_id = ?)') && $par === [7, 'R1055-84', 501]
    && str_contains($sql, 'ORDER BY slog.sent_at DESC, slog.id DESC LIMIT 1') && !str_contains($sql, 'shipment_date'),
    'OSHA modes: the newest send of this code or of this sheet (R1055-84 after R1055-50 brought sheet 501: already sent)', [$sql, $par]);
[$sql, $par] = SDSAutoSendService::sendLogLookup(7, 'R1055-84', 501, '2026-12-10 00:00:00');
check(str_contains($sql, '(slog.item_identifier = ? OR slog.sds_version_id = ?) AND slog.shipment_date = ?') && $par === [7, 'R1055-84', 501, '2026-12-10 00:00:00'],
    'every_order: the same code or sheet on the same shipment date', [$sql, $par]);
[$sql, $par] = SDSAutoSendService::sendLogLookup(7, 'R1055-84', null);
check(str_contains($sql, 'AND (slog.item_identifier = ?)') && $par === [7, 'R1055-84'], 'no sheet id: by the code alone (as before)');
$shouldSend = $fnBody($src('src/Services/SDSAutoSendService.php'), 'private function shouldSend(');
check(substr_count($shouldSend, 'self::sendLogLookup((int) $customer[\'id\'], $itemIdentifier, $currentSdsVersionId') === 2 && !str_contains($shouldSend, 'slog.item_identifier = ?'),
    'shouldSend(): both modes look the send up by code or sheet (sendLogLookup())');

// One email per product across the orders of one run (OSHA modes).
$planned = [];
$osha = ['id' => 3, 'sds_send_mode' => 'osha'];
$every = ['id' => 4, 'sds_send_mode' => 'every_order'];
$cov = [
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'R1055#1', 'O5'),
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'R1055#1', 'O5'),   // same order: the email dedupes it
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'R1055#1', 'O6'),   // R1055-84 in a later order
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'UV49-9800#6', 'O7'),
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'UV49-9800#6', 'O8'),
    SDSAutoSendService::coveredByEarlierOrder($planned, $osha, 'UV49-8500#5', 'O8'),   // another alias code: its own SDS
    SDSAutoSendService::coveredByEarlierOrder($planned, ['id' => 9, 'sds_send_mode' => 'osha_6mo'], 'R1055#1', 'O6'),   // another customer
    SDSAutoSendService::coveredByEarlierOrder($planned, $every, 'R1055#1', 'O5'),
    SDSAutoSendService::coveredByEarlierOrder($planned, $every, 'R1055#1', 'O6'),
];
check($cov === [null, null, 'O5', null, 'O7', null, null, null, null],
    'coveredByEarlierOrder(): OSHA modes send a product once per customer and run (the earliest order); another alias code or customer is separate; every_order: each order', $cov);
$auto = $src('src/Services/SDSAutoSendService.php');
foreach (['private function processUnsentShipments(', 'public function catchUpCustomer('] as $sig) {
    $body = $fnBody($auto, $sig);
    $at   = strpos($body, 'if (self::coveredByEarlierOrder($planned, $customer, $sendKey, $orderKey) !== null) {');
    check($at !== false && $at > strpos($body, 'if (!$this->shouldSend(') && $at < strpos($body, 'if (!isset($orders[$orderKey])) {')
        && str_contains($body, '$planned = [];'),
        explode('(', substr($sig, strpos($sig, 'function ') + 9))[0] . '(): a product already planned for an earlier order of this run is skipped (OSHA modes)');
}
check(str_contains($fnBody($auto, 'public function processNewShipments('), 'PackExtensions::resetCache();')
    && str_contains($fnBody($auto, 'public function catchUpCustomer('), 'PackExtensions::resetCache();')
    && str_contains($fnBody($auto, 'public function sendForOrderKeys('), 'PackExtensions::resetCache();')
    && str_contains($src('cron/bulk-publish.php'), "{\n    \$start = microtime(true);\n    // The pack extension list as saved now"),
    'each auto-send pass and bulk publish job reads the pack extension list again (a list saved while the cron process ran)');

echo "\ng. Admin Settings\n";
$u = PE::unlistedSuffixes(['56-330', '62-330', 'UVBP-2020', 'H-CS-500', 'UV49-9800-50', 'R1055-84', 'R1055', '-5', 'X-Y/Z', 'Q-330', 'W-330'], PE::DEFAULT);
check($u === [
    ['suffix' => '-330', 'count' => 4, 'examples' => ['56-330', '62-330', 'Q-330']],
    ['suffix' => '-2020', 'count' => 1, 'examples' => ['UVBP-2020']],
    ['suffix' => '-500', 'count' => 1, 'examples' => ['H-CS-500']],
], 'code endings in use that are not on the list: count and up to 3 examples, most first (-9800 of UV49-9800-50 is not an ending)', $u);
check(PE::unlistedSuffixes(['R1055-84'], []) === [['suffix' => '-84', 'count' => 1, 'examples' => ['R1055-84']]], 'with an empty list every ending shows');
$own = ['R1055' => true, 'KT25' => true, 'E6391' => true];
check(PE::ownShippedCodes(['R1055-99', 'r1055-84', 'R1055', 'KT25-024U-01HA-7Q', 'BOX-5LB', '55P-BLACK', 'E6391-50-50', ' R1055-99 ', 'R1055-50'], $own, ['R1055-50'])
        === ['R1055-99', 'r1055-84', 'KT25-024U-01HA-7Q', 'E6391-50-50'],
    'shipped codes of our own products are checked too (a can size only our inventory items use, R1055-99), once each; packaging and codes already counted are not');
check(PE::unlistedSuffixes(PE::ownShippedCodes(['R1055-99', 'R1055-84'], $own), PE::DEFAULT) === [['suffix' => '-99', 'count' => 1, 'examples' => ['R1055-99']]],
    'a pack size used only on a shipped inventory code shows on Admin Settings (-99 of R1055-99)');
$inUse = $fnBody($src('src/Services/PackExtensions.php'), 'public static function unlistedSuffixesInUse(');
check(str_contains($inUse, "SELECT DISTINCT item_code AS c FROM shipment_detail WHERE item_code LIKE '%-%'") && str_contains($inUse, 'self::ownShippedCodes('),
    'unlistedSuffixesInUse(): the distinct shipped item codes (from their index) of our own products');

// Confirming a pack extension change that re-groups many aliases or empties the list.
$nc = static fn(array $b, array $n, int $c, ?int $conf): bool => AdminController::packChangeNeedsConfirm($b, $n, $c, $conf);
check(AdminController::PACK_CONFIRM_ALIASES === 100 && !$nc(PE::DEFAULT, PE::DEFAULT, 0, null) && !$nc(PE::DEFAULT, array_merge(PE::DEFAULT, ['-99']), 12, null)
    && !$nc(PE::DEFAULT, array_merge(PE::DEFAULT, ['-99']), 100, null) && $nc(PE::DEFAULT, array_merge(PE::DEFAULT, ['-99']), 101, null),
    'a change of up to 100 aliases saves at once; more needs a confirmation');
check($nc(PE::DEFAULT, [], 7798, null) && $nc(PE::DEFAULT, [], 0, null) && !$nc(PE::DEFAULT, [], 7798, 7798) && $nc(PE::DEFAULT, [], 7798, 7797)
    && !$nc([], [], 0, null) && !$nc([], ['-50'], 3, null),
    'an emptied list always needs it; confirmed only with the count the admin was shown (a different count asks again)');
check(str_contains(AdminController::packConfirmMessage([], 7798), '7798 aliases print a different product code') && str_contains(AdminController::packConfirmMessage([], 1), 'the pack extension list is empty')
    && str_contains(AdminController::packConfirmMessage(['-50'], 1), '1 alias prints') && str_contains(AdminController::packConfirmMessage(['-50'], 1), 'tick "Yes, save this list"'),
    'the refusal says how many aliases and how to confirm');

// GHS Labels: a resale raw material under its own code shows the code its SDS prints.
$rmEntries = \SDS\Controllers\LabelController::rawMaterialEntries([
    ['id' => 9, 'internal_code' => 'DSS0100-20', 'supplier_product_name' => 'pack'],
    ['id' => 4, 'internal_code' => 'DSS0100', 'supplier_product_name' => 'Solvent'],
    ['id' => 5, 'internal_code' => 'KT25-024U-01HA-5GR', 'supplier_product_name' => 'Kit'],
    ['id' => 6, 'internal_code' => 'KP50-007U-01QE', 'supplier_product_name' => 'Kp'],
    ['id' => 7, 'internal_code' => 'dss0100-50', 'supplier_product_name' => 'lower'],
]);
check(array_map(static fn(array $e): string => $e['resale_code'] . '=' . $e['code'] . '/' . $e['description'], $rmEntries)
        === ['DSS0100=DSS0100/Solvent', 'KT25=KT25-024U-01HA/Kit', 'KP50=KP50-007U/Kp'],
    'labels list: one entry per base (case ignored), shown with the code the first raw material by id prints: KT25-024U-01HA, not KT25', $rmEntries);
check(\SDS\Services\AliasResolver::rawMaterialPrintCode(['internal_code' => 'KT25-024U-01HA-5GR'], 'KT25') === 'KT25-024U-01HA'
    && \SDS\Services\AliasResolver::rawMaterialPrintCode(['internal_code' => ''], 'KT25') === 'KT25',
    'a resale raw material label prints its code without the pack size (as its resale SDS)');
$ar = $src('src/Services/AliasResolver.php');
check(str_contains($fnBody($ar, 'public static function resolveByRawMaterialCode('), "'display_code' => self::rawMaterialPrintCode(\$rm, \$base),")
    && str_contains($fnBody($ar, 'public static function resolveByRawMaterialCode('), '$rm = self::findRawMaterialByBase($base, $db);'),
    'resolveByRawMaterialCode(): found by the code before the first hyphen, printed as its SDS prints it');
check(AdminController::packExtensionsSavedNote(0) === 'Pack extensions saved. No alias prints a different code with the new list.'
    && str_starts_with(AdminController::packExtensionsSavedNote(3), 'Pack extensions saved. 3 aliases now print a different product code.')
    && str_contains(AdminController::packExtensionsSavedNote(1), '1 alias now prints'),
    'the note after a changed list says how many aliases print another code');
$admin = $src('src/Controllers/AdminController.php');
$save  = $fnBody($admin, 'public function saveSettings(');
check(strpos($save, '\SDS\Services\PackExtensions::parse((string) $_POST[\'sds__pack_extensions\'])') < strpos($save, '$settingsBefore = self::settingsSnapshot($db);')
    && strpos($save, '\SDS\Services\PackExtensions::parse(') < strpos($save, '$this->saveSetting($db, $key, $value);')
    && str_contains($save, "\$_SESSION['_flash']['error'] = 'Settings not saved: ' . \$e->getMessage();")
    && str_contains($save, '$_POST[\'sds__pack_extensions\'] = \SDS\Services\PackExtensions::toText($packNew);')
    && str_contains($save, 'if ($packNew !== null && $packNew !== $packBefore) {') && str_contains($save, '\SDS\Services\PackExtensions::refreshAliasBases($db, $packNew);'),
    'saveSettings(): the list is checked before anything is saved (a bad entry refuses the save); stored normalised; a changed list recomputes the aliases');
$dryAt = strpos($save, '\SDS\Services\PackExtensions::refreshAliasBases($db, $packNew, true)[\'changed\'];');
check($dryAt !== false && $dryAt < strpos($save, '$settingsBefore = self::settingsSnapshot($db);')
    && str_contains($save, 'self::packChangeNeedsConfirm($packBefore, $packNew, $packChanged, $packConfirmed)')
    && str_contains($save, "\$_SESSION['pack_extensions_pending'] = [") && str_contains($save, "'pack_extensions_confirm'], true)) {")
    && str_contains($save, "unset(\$_POST['pack_extensions_confirm']);"),
    'saveSettings(): a big change is counted (dry run) and refused until confirmed, before anything is saved; the confirm box is not stored as a setting');
$view = $src('src/Views/admin/settings.php');
check(str_contains($view, 'name="sds__pack_extensions"') && str_contains($view, 'for UV49-9800-50 list -50, not -9800') && str_contains($view, 'Code endings in use that are not on the list.')
    && str_contains($view, 'name="pack_extensions_confirm" value="<?= (int) $packPending[\'changed\'] ?>"') && !str_contains($view, 'its file names and its labels')
    && strpos($view, 'name="sds__pack_extensions"') > strpos($view, 'name="sds__max_sheet_age_months"'),
    'Settings page: the Pack extensions box under the republish setting, its help text and the endings not on the list');

echo "\nh. Source\n";
$files = [];
foreach (['src', 'scripts', 'cron', 'public'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (str_ends_with((string) $f, '.php')) {
            $files[substr((string) $f, strlen($basePath) + 1)] = $src(substr((string) $f, strlen($basePath) + 1));
        }
    }
}
$firstHyphenAlias = [];
foreach ($files as $rel => $code) {
    if (preg_match('/SUBSTRING_INDEX\(\s*(?:a2?\.)?customer_code|(?:strip_pack_extension|stripPack(?:Extension)?)\([^;\n]*(?:customer_code|alias_code|member_code)/', $code, $hit)) {
        $firstHyphenAlias[] = $rel . ': ' . $hit[0];
    }
}
check($firstHyphenAlias === [], 'no alias grouping, identity or display cuts an alias code at the first hyphen', $firstHyphenAlias);
check(!str_contains(implode('', $files), 'sds_alias_print_code(') && !str_contains($files['src/Controllers/BulkPublishController.php'], 'function stripPackExtension('),
    'sds_alias_print_code() and the unused BulkPublishController::stripPackExtension() are gone');
$ap = $files['src/Services/AliasPublisher.php'];
$grp = $fnBody($ap, 'public static function group(');
check(str_contains($grp, "AND customer_code_base = COALESCE(NULLIF((SELECT own.customer_code_base FROM aliases own WHERE own.id = ?), ''), ?)")
    && str_contains($grp, "[\$internal, (int) (\$alias['id'] ?? 0), PackExtensions::strip(\$code)]")
    && strpos($grp, 'if (!PackExtensions::hasBaseColumn($db)) {') !== false && strpos($grp, 'if (!PackExtensions::hasBaseColumn($db)) {') < strpos($grp, 'COALESCE('),
    'AliasPublisher::group(): same internal base and the alias\'s STORED customer_code_base (strip() only when blank); before migration 074 from the codes');
$fgSrc = $files['src/Models/FinishedGood.php'];
$agBody = $fnBody($fgSrc, 'private static function aliasGroups(');
check(str_contains($agBody, '$key = self::aliasGroupKey($a);') && str_contains($agBody, "\$key   = \$keyOf[(int) \$row['alias_id']] ?? self::aliasGroupKey(\$row);")
    && !str_contains($agBody, 'strip_pack_extension') && !str_contains($agBody, 'stripPack(') && str_contains($agBody, 'customer_code_base, description, internal_code_base'),
    'FG SDS Lookup: each alias row links the sheets of its own group (stored code without the pack size), never by the first hyphen');
check(str_contains($files['src/Services/NotSentExplainer.php'], 'foreach (array_unique([PackExtensions::strip($item), strip_pack_extension($item), (string) $fg[\'product_code\']]) as $c) {')
    && str_contains($files['src/Services/NotSentExplainer.php'], "\$itemIdentifier !== '' ? PackExtensions::strip(\$itemIdentifier) : '',"),
    'SDS Not Sent reasons find publish failures logged under an alias\'s printed code (UV49-9800)');
$cms = $files['src/Services/CMSImportService.php'];
check(str_contains($cms, '$params[] = PackExtensions::strip($customerCode, $packList);') && str_contains($cms, '`customer_code_base` = VALUES(`customer_code_base`),')
    && str_contains($cms, "INSERT INTO `aliases` (`customer_code`, `customer_code_base`, `description`, `internal_code`, `internal_code_base`)"),
    'the CMS sync writes customer_code_base on insert and on update');
check(str_contains($cms, '$withBase = PackExtensions::hasBaseColumn($this->db);') && str_contains($cms, "\$placeholders[] = \$withBase ? '(?, ?, ?, ?, ?)' : '(?, ?, ?, ?)';")
    && str_contains($cms, ": \"INSERT INTO `aliases` (`customer_code`, `description`, `internal_code`, `internal_code_base`)"),
    'before migration 074 the CMS sync imports aliases without the column (the sync goes on to shipments and customers)');
$guarded = [];
foreach (['src/Controllers/BulkPublishController.php', 'src/Controllers/SDSUpdateController.php', 'src/Models/FinishedGood.php', 'src/Models/PrivateLabelItem.php'] as $rel) {
    if (preg_match('/\ba2?\.customer_code_base\b|COUNT\(DISTINCT internal_code_base, customer_code_base\)/', $files[$rel], $hit)) {
        $guarded[] = $rel . ': ' . $hit[0];
    }
}
check($guarded === [] && !str_contains($files['src/Controllers/SDSController.php'], 'customer_code_base')
    && str_contains($files['src/Services/AliasResolver.php'], 'if ($alias === null && PackExtensions::hasBaseColumn($db)) {'),
    'every other query on customer_code_base works before migration 074 too (baseColumnSql() / hasBaseColumn())', $guarded);
$writers = array_keys(array_filter($files, static fn(string $c): bool => (bool) preg_match('/INSERT INTO `?aliases`?|->(?:insert|update)\(\'aliases\'|UPDATE `?aliases`? SET/i', $c)));
sort($writers);
check($writers === ['src/Services/CMSImportService.php', 'src/Services/PackExtensions.php'], 'aliases are written only by the CMS sync and PackExtensions::refreshAliasBases()', $writers);
check(str_contains($mig, 'ADD COLUMN `customer_code_base` VARCHAR(100) NOT NULL DEFAULT') && str_contains($mig, 'ADD INDEX `idx_alias_group` (`internal_code_base`, `customer_code_base`)')
    && str_contains($mig, "INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('074_alias_code_base');") && substr_count($mig, 'INFORMATION_SCHEMA') === 2,
    'migration 074: guarded column and index (re-runnable), recorded in schema_migrations');
check(str_contains($mig, "REGEXP_REPLACE(TRIM(`customer_code`), @pack_re, ''))\n WHERE `customer_code_base` = '';"),
    'migration 074 fills only blank values: run again, it never puts the default list back over a saved one');
$upd = $src('update.sh');
check(strpos($upd, 'scripts/refresh-alias-code-bases.php') > strpos($upd, 'Step 7: Running Database Migrations') && str_contains($upd, 'Step 8c: Alias codes without pack sizes'),
    'update.sh runs scripts/refresh-alias-code-bases.php after the migrations (Step 8c)');
$auto = $files['src/Services/SDSAutoSendService.php'];
check(str_contains($auto, "return PackExtensions::strip(\$itemIdentifier) . '#' . (int) (\$sdsVersion['id'] ?? 0);")
    && substr_count($auto, 'self::sendOnceKey(') === 4 && str_contains($files['src/Controllers/SDSSendQueueController.php'], 'SDSAutoSendService::sendOnceKey($itemIdentifier, $sdsVersion)'),
    'all five send paths dedupe by sendOnceKey() (the code without its pack size)');
$bpc = $files['src/Controllers/BulkPublishController.php'];
check(str_contains($bpc, "|| !empty(\$aliasData['republish'][(string) \$fg['product_code']])") && str_contains($bpc, "|| !empty(\$aliasData['republish'][(string) \$c['base_code']])")
    && str_contains($bpc, 'if ($runVersion === 0 || isset($republish[$aliasId])) {'),
    'bulk publish completes a product whose alias groups need publishing again (finished goods and resale), at the alias\'s next version');
check(str_contains($files['src/Models/FinishedGood.php'], 'GROUP BY a2.internal_code_base, {$cb2}')
    && str_contains($files['src/Models/FinishedGood.php'], 'COUNT(DISTINCT a.internal_code_base, {$cb}) AS cnt')
    && str_contains($files['src/Models/FinishedGood.php'], "\$cb  = \\SDS\\Services\\PackExtensions::baseColumnSql(\$db, 'a');"),
    'FG SDS Lookup: one alias row per alias group (B1876-50 of E5847 and B1876-80 of E4216 are two rows)');

PE::resetCache();
echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
