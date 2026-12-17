#!/usr/bin/env php
<?php
/**
 * "No SDS required" for any shipped item (owner, 2026-12-17; migration 075),
 * DB-free.
 *
 * Owner: "Packaging items like 5LBPT and 3.5GP do not have/need SDSs. So,
 * have a way to mark items as SDS not needed items. They should then be
 * ignored in the SDS not sent page and on reports." Checks:
 *   - keys (RawMaterial::baseKey(): the code before the first hyphen,
 *     trimmed, upper case), the combined set (raw-material flag + list),
 *     what a mark does (classify(): invalid, refused for a product with a
 *     formula, already marked, a raw material's own flag, the list), the add
 *     form's parsing and validation;
 *   - with a stand-in database: before migration 075 nothing fails and the
 *     list is empty; listKeys() reads and normalises the keys and leaves out
 *     formula products in SQL (also by the code before the first hyphen) and
 *     our products without a formula; target() refuses a formula product
 *     found via the code, its base, an alias or a hyphenated product code
 *     (E6391 for E6391-50) and one of our products without a formula;
 *     targets() answers many codes in a fixed number of queries;
 *     isMarkedItem() looks a shipped item up as auto-send does;
 *   - migration 075 and update.sh;
 *   - wiring: every shipped-item consumer reads NoSdsItems::bases(); the
 *     raw-material-only places keep the raw-material flag; the SDSs Not Sent
 *     button, the list page, routes, permission, CSRF, escaping; the
 *     explanations, checks and emails leave marked items out; Order History
 *     leaves them out while its box is ticked;
 *   - Remove on every list page row (owner, 2026-12-17): a raw material's
 *     Remove clears its flag through the edit page's path (write, audit
 *     sds_not_required_cleared, messages); permission, then CSRF; the one
 *     table (pageRows()), the confirm texts and messages.
 *
 * Run:
 *   php tests/Services/NoSdsItemsTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);

require_once $basePath . '/vendor/autoload.php';

use SDS\Core\Database;
use SDS\Services\NoSdsItems as N;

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
        echo '       actual: ' . var_export($actual, true) . "\n";
    }
}

function fn_body(string $src, string $signature): string
{
    $src = str_replace("\r\n", "\n", $src);
    preg_match('/' . preg_quote($signature, '/') . '.*?\n    }\n/s', $src, $m);
    return $m[0] ?? '';
}

/** Both present and $first before $then. */
function before(string $hay, string $first, string $then): bool
{
    return str_contains($hay, $first) && str_contains($hay, $then) && strpos($hay, $first) < strpos($hay, $then);
}

$src = static fn (string $rel): string => str_replace("\r\n", "\n", (string) @file_get_contents($basePath . '/' . $rel));

/**
 * A stand-in database: answers by the first rule whose needle is in the SQL;
 * a rule value that is a Throwable is thrown. Every query is logged.
 */
final class FakeDb extends Database
{
    public array $log = [];

    /** @param array<string, mixed> $rules needle => fetch row / fetchAll rows / Throwable */
    public function __construct(private array $rules = [])
    {
    }

    private function answer(string $sql, array $params)
    {
        $this->log[] = [$sql, $params];
        foreach ($this->rules as $needle => $value) {
            if (str_contains($sql, $needle)) {
                if ($value instanceof \Throwable) {
                    throw $value;
                }
                return is_callable($value) ? $value($sql, $params) : $value;
            }
        }
        return null;
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $r = $this->answer($sql, $params);
        return is_array($r) ? $r : null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $r = $this->answer($sql, $params);
        return is_array($r) ? $r : [];
    }

    public function query(string $sql, array $params = []): \PDOStatement
    {
        $this->answer($sql, $params);
        throw new \RuntimeException('FakeDb: no writes');
    }

    public function delete(string $table, string $where, array $whereParams = []): int
    {
        $this->answer("DELETE FROM {$table} WHERE {$where}", $whereParams);
        throw new \RuntimeException('FakeDb: no writes');
    }

    public function queried(string $needle): bool
    {
        foreach ($this->log as [$sql]) {
            if (str_contains($sql, $needle)) {
                return true;
            }
        }
        return false;
    }
}

/* ======================================================================
 *  Pure helpers
 * ====================================================================*/

echo "key(): what a mark covers\n";
foreach ([
    ['5LBPT', '5LBPT'],
    ['5LBPT-50', '5LBPT'],
    ['5lbpt-50', '5LBPT'],
    ['3.5GP', '3.5GP'],
    ['3.5GP LID', '3.5GP LID'],
    ['  cc fee ', 'CC FEE'],
    ['SHIPPING CHARGE', 'SHIPPING CHARGE'],
    ['55GM-SS', '55GM'],
    ['1GPF - LID', '1GPF'],
    ['-5', ''],
    ['   ', ''],
] as [$in, $want]) {
    check(N::key($in) === $want, "key('{$in}') = '{$want}'", N::key($in));
}
check(N::key('GG1504C-1') === \SDS\Models\RawMaterial::baseKey('GG1504C-1'), 'the same key as the raw-material flag (RawMaterial::baseKey())');

echo "\ncombine(): raw-material flag + list\n";
$c = N::combine(['GG1504C' => true, 5562 => true], ['5lbpt', ' 3.5GP LID ', '', '-5', 'CC FEE']);
check(array_keys($c) === ['GG1504C', 5562, '5LBPT', '3.5GP LID', 'CC FEE'], 'keys normalised, blanks dropped, raw-material keys kept', array_keys($c));
check(isset($c['5562']) && isset($c[N::key('5562-5')]), 'an all-digit key is found by its string key');
check(N::combine([], []) === [], 'nothing marked: empty');
check(N::combine(['A' => true], ['a']) === ['A' => true], 'a key in both counts once');

echo "\nclassify(): what a mark does\n";
$rm = ['id' => '12', 'internal_code' => 'GG1504C'];
$k = N::classify('5LBPT-50', '5LBPT', null, null, []);
check($k['kind'] === N::KIND_ITEM && $k['key'] === '5LBPT' && $k['code'] === '5LBPT-50' && $k['rm_id'] === null, 'not a raw material or product: the list, under the base', $k);
$k = N::classify(' 3.5GP LID ', '3.5GP LID', null, null, []);
check($k['kind'] === N::KIND_ITEM && $k['key'] === '3.5GP LID' && $k['code'] === '3.5GP LID', 'a code with spaces and no hyphen is its own key', $k);
$k = N::classify('GG1504C', 'GG1504C', null, $rm, []);
check($k['kind'] === N::KIND_RAW_MATERIAL && $k['rm_id'] === 12 && $k['rm_code'] === 'GG1504C', 'a raw material: its own flag', $k);
$k = N::classify('R1055-84', 'R1055', 'R1055', null, []);
check($k['kind'] === N::KIND_FORMULA && $k['formula'] === 'R1055', 'a product with a current formula: refused', $k);
$k = N::classify('R1055', 'R1055', 'R1055', $rm, ['R1055' => true]);
check($k['kind'] === N::KIND_FORMULA, 'refused even when a raw material shares the base or the key is listed', $k);
$k = N::classify('5LBPT', '5LBPT', null, null, ['5LBPT' => true]);
check($k['kind'] === N::KIND_MARKED, 'already marked: nothing to add', $k);
$k = N::classify('GG1504C-1', 'GG1504C', null, $rm, ['GG1504C' => true]);
check($k['kind'] === N::KIND_MARKED, 'a raw material already flagged: already marked', $k);
$k = N::classify('-5', '-5', null, null, []);
check($k['kind'] === N::KIND_INVALID && $k['key'] === '', 'nothing before the hyphen: invalid', $k);
$k = N::classify('-5', '-5', 'X', null, []);
check($k['kind'] === N::KIND_INVALID, 'invalid is decided first', $k);
$k = N::classify('ACME-PAIL', '5LBPT', null, null, []);
check($k['kind'] === N::KIND_ITEM && $k['key'] === '5LBPT' && $k['code'] === 'ACME-PAIL', 'an alias code: marked under the base it resolves to', $k);
$k = N::classify('ZZB-5', 'ZZB', null, null, [], 'ZZB');
check($k['kind'] === N::KIND_PRODUCT && $k['product'] === 'ZZB', 'one of our products without a formula, no raw material of the base: refused (the senders hold it)', $k);
$k = N::classify('ZZB-5', 'ZZB', null, null, ['ZZB' => true], 'ZZB');
check($k['kind'] === N::KIND_PRODUCT, 'refused even when its key is listed (the list entry is ignored)', $k);
$k = N::classify('GG1504C', 'GG1504C', null, $rm, [], 'GG1504C');
check($k['kind'] === N::KIND_RAW_MATERIAL && $k['product'] === 'GG1504C', 'a product without a formula that a raw material shares: that raw material\'s flag (the senders send it as resale)', $k);
$k = N::classify('R1055', 'R1055', 'R1055', null, [], 'R1055');
check($k['kind'] === N::KIND_FORMULA, 'with a formula: formula (decided first)', $k);

echo "\nparseCodes(): the add form\n";
$p = N::parseCodes("5LBPT\r\n\r\n  3.5GP LID  \n5lbpt\nCC FEE\r3.5GP");
check($p['codes'] === ['5LBPT', '3.5GP LID', 'CC FEE', '3.5GP'] && $p['errors'] === [], 'one per line (CRLF, LF, CR); trimmed; blank lines skipped; a code given twice counts once (case ignored)', $p);
$p = N::parseCodes("5LBPT\n5LBPT-50");
check($p['codes'] === ['5LBPT', '5LBPT-50'], 'pack codes are kept (marking them is harmless: already marked)', $p);
$p = N::parseCodes("ACME-1\nACME-2");
check($p['codes'] === ['ACME-1', 'ACME-2'], 'two codes with one base are both kept (aliases may resolve to different items)', $p);
$p = N::parseCodes("-50\nOK1");
check($p['codes'] === ['OK1'] && count($p['errors']) === 1 && str_contains($p['errors'][0], '"-50" was not marked: there is no code before its first hyphen.'), 'nothing before the hyphen: refused with a reason', $p);
$long = str_repeat('X', N::MAX_CODE + 1);
$p = N::parseCodes($long . "\n" . str_repeat('Y', N::MAX_CODE));
check($p['codes'] === [str_repeat('Y', N::MAX_CODE)] && count($p['errors']) === 1 && str_contains($p['errors'][0], 'longer than 100 characters'), '100 characters fit, 101 are refused', $p);
$p = N::parseCodes("A\tB\nC");
check($p['codes'] === ['C'] && str_contains($p['errors'][0] ?? '', 'tab or another control character') && str_contains($p['errors'][0] ?? '', '"A B"'), 'a tab inside a code: refused, shown without the tab', $p);
$p = N::parseCodes("\xC3\x28");
check($p['codes'] === [] && str_contains($p['errors'][0] ?? '', 'not UTF-8'), 'invalid UTF-8: refused, nothing marked', $p);
$p = N::parseCodes(implode("\n", array_map(static fn (int $i): string => 'C' . $i, range(1, N::MAX_LINES + 5))));
check(count($p['codes']) === N::MAX_LINES && str_contains(end($p['errors']) ?: '', 'Only the first ' . N::MAX_LINES . ' codes were read'), 'at most ' . N::MAX_LINES . ' codes at once, and it says so', count($p['codes']));
check(N::parseCodes("\n \n") === ['codes' => [], 'errors' => []], 'only blank lines: nothing, no error (the controller asks for a code)');

echo "\nexplanation()\n";
check(N::explanation(' 5LBPT-50 ') === '5LBPT-50 is marked No SDS required, so no SDS is sent for it. Its rows on SDSs Not Sent are cleared.', 'plain text naming the item', N::explanation(' 5LBPT-50 '));

/* ======================================================================
 *  With a stand-in database
 * ====================================================================*/

echo "\nBefore migration 075 (no table): nothing fails, the list is empty\n";
N::resetCache();
$missing = new \PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'sds.no_sds_items' doesn't exist");
$pre = new FakeDb([
    'INFORMATION_SCHEMA.TABLES' => null,
    'no_sds_items'              => $missing,
    'GROUP BY SUBSTRING_INDEX'  => [['internal_code' => 'GG1504C']],   // RawMaterial::sdsNotRequiredBases()
]);
check(N::available($pre) === false, 'available(): false');
check(N::listKeys($pre) === [], 'listKeys(): []');
check(N::bases($pre) === ['GG1504C' => true], 'bases(): the raw-material flag still works', N::bases($pre));
check(N::all($pre) === [], 'all(): []');
check(N::remove($pre, 1) === null, 'remove(): null, no query on the table');
check(!$pre->queried('FROM no_sds_items'), 'the missing table is never queried');
check(N::isMarkedItem($pre, 'GG1504C-1') === true && N::isMarkedItem($pre, '5LBPT') === false, 'isMarkedItem(): flagged raw materials only');
N::resetCache();
$broken = new FakeDb(['INFORMATION_SCHEMA.TABLES' => new \PDOException('gone away')]);
check(N::available($broken) === false && N::listKeys($broken) === [], 'a failing schema check counts as "not there"');

echo "\nAfter migration 075\n";
N::resetCache();
$post = new FakeDb([
    'INFORMATION_SCHEMA.TABLES' => ['x' => 1],
    'SELECT n.item_key'         => [['item_key' => '5lbpt'], ['item_key' => '3.5GP LID'], ['item_key' => ' cc fee']],
    'GROUP BY SUBSTRING_INDEX'  => [['internal_code' => 'GG1504C-1']],
]);
check(N::available($post) === true, 'available(): true');
check(N::listKeys($post) === ['5LBPT' => true, '3.5GP LID' => true, 'CC FEE' => true], 'listKeys(): normalised keys', N::listKeys($post));
$lk = '';
foreach ($post->log as [$sql]) {
    if (str_contains($sql, 'SELECT n.item_key')) {
        $lk = $sql;
    }
}
check(str_contains($lk, 'WHERE NOT (EXISTS') && str_contains($lk, 'f.is_current = 1') && str_contains($lk, "WHERE SUBSTRING_INDEX(fg.product_code, '-', 1) = n.item_key"),
    'listKeys(): a key that is a product with a current formula, as its code or its code before the first hyphen (E6391 for E6391-50), is left out (as sdsNotRequiredBases())');
check(str_contains($lk, 'WHERE fg.product_code = n.item_key') && str_contains($lk, "AND NOT EXISTS (SELECT 1 FROM raw_materials rm WHERE SUBSTRING_INDEX(rm.internal_code, '-', 1) = n.item_key)"),
    'listKeys(): so is one of our products without a formula that no raw material shares');
$b = N::bases($post);
check(isset($b['5LBPT'], $b['3.5GP LID'], $b['CC FEE'], $b['GG1504C']) && count($b) === 4, 'bases(): the flag and the list together', $b);
check(N::isMarkedItem($post, '5LBPT-50', $b) && N::isMarkedItem($post, ' 3.5gp lid', $b) && N::isMarkedItem($post, 'CC FEE', $b), 'a shipped pack code, any case, spaces: marked');
check(!N::isMarkedItem($post, '3.5GP', $b) && !N::isMarkedItem($post, '5LBPTX', $b) && !N::isMarkedItem($post, '', $b), '3.5GP is not 3.5GP LID; 5LBPTX is not 5LBPT; blank is nothing');
check(!N::isMarkedItem($post, '5LBPT-50', []), 'nothing marked: never marked (and no lookup)');

echo "\nisMarkedItem(): an alias is looked up as auto-send does\n";
$alias = new FakeDb([
    'INFORMATION_SCHEMA.TABLES' => ['x' => 1],
    'FROM aliases WHERE customer_code = ?' => static fn (string $sql, array $p): ?array => strtoupper((string) $p[0]) === 'ACME-PAIL-5' ? ['internal_code_base' => '5LBPT'] : null,
]);
check(N::itemBase($alias, 'ACME-PAIL-5') === '5LBPT', 'itemBase(): an alias code gives its internal_code_base');
check(N::itemBase($alias, '1GP-12') === '1GP', 'itemBase(): otherwise the code before the first hyphen');
check(N::isMarkedItem($alias, 'ACME-PAIL-5', ['5LBPT' => true]) && !N::isMarkedItem($alias, 'ACME-OTHER', ['5LBPT' => true]), 'an alias of a marked item is marked; another code with the same prefix is not');

echo "\ntarget(): one of our products is refused\n";
N::resetCache();
// A stand-in for the few queries targets() makes: rows whose code (as MySQL compares it: case and
// trailing spaces ignored) is among the parameters.
$in = static fn (array $p, string $code): bool => in_array(strtoupper($code), array_map(static fn ($x): string => strtoupper(rtrim((string) $x, ' ')), $p), true);
$fgDb = new FakeDb([
    'INFORMATION_SCHEMA.TABLES' => ['x' => 1],
    'FROM aliases WHERE customer_code IN (' => static fn (string $sql, array $p): array => $in($p, 'CUSTX-50') ? [['code' => 'custx-50', 'base' => 'R1055']] : [],
    'product_code AS base FROM finished_goods' => static fn (string $sql, array $p): array => array_values(array_filter([['code' => 'R1055', 'base' => 'R1055'], ['code' => 'ZZB', 'base' => 'ZZB']], static fn (array $r): bool => $in($p, $r['code']))),
    'i.custom_code IN (' => static fn (string $sql, array $p): array => $in($p, 'PLX9') ? [['custom_code' => 'PLX9', 'product_code' => 'R2000']] : [],
    'JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1' => static fn (string $sql, array $p): array
        => array_values(array_filter([['product_code' => 'R1055'], ['product_code' => 'E6391-50']], static fn (array $r): bool => $in($p, $r['product_code']) || $in($p, strtok($r['product_code'], '-')))),
    'SELECT product_code FROM finished_goods WHERE product_code IN (' => static fn (string $sql, array $p): array => array_values(array_filter([['product_code' => 'R1055'], ['product_code' => 'ZZB'], ['product_code' => 'GG1504C']], static fn (array $r): bool => $in($p, $r['product_code']))),
    'first_rm ON first_rm.id = rm.id' => static fn (string $sql, array $p): array => $in($p, 'GG1504C') ? [['id' => 7, 'internal_code' => 'GG1504C']] : [],
]);
foreach (['R1055' => 'its own code', 'R1055-84' => 'a pack code', 'CUSTX-50' => 'an alias of it', 'r1055 ' => 'another case'] as $code => $how) {
    $t = N::target($fgDb, $code, []);
    check($t['kind'] === N::KIND_FORMULA && $t['formula'] === 'R1055', "refused: {$how} ({$code})", $t);
}
foreach (['E6391', 'E6391-50-50', 'E6391-20'] as $code) {
    $t = N::target($fgDb, $code, []);
    check($t['kind'] === N::KIND_FORMULA && $t['formula'] === 'E6391-50' && $t['key'] === 'E6391', "refused: {$code} (E6391-50 has a formula; its key is E6391)", $t);
}
$t = N::target($fgDb, 'ZZB-5', []);
check($t['kind'] === N::KIND_PRODUCT && $t['product'] === 'ZZB', 'refused: one of our products without a formula (ZZB-5)', $t);
$t = N::target($fgDb, 'PLX9-5', []);
check($t['kind'] === N::KIND_FORMULA && $t['formula'] === 'R2000', 'refused: an active private label custom code of a product with a formula', $t);
$t = N::target($fgDb, 'PLY9', []);
check($t['kind'] === N::KIND_ITEM, 'another code: not refused', $t);
$plGone = new FakeDb(['i.custom_code IN (' => new \PDOException("Table 'private_label_items' doesn't exist")]);
check(N::target($plGone, 'PLX9', [])['kind'] === N::KIND_ITEM, 'before migration 051 (no private label table): no failure');
$t = N::target($fgDb, 'GG1504C-1', []);
check($t['kind'] === N::KIND_RAW_MATERIAL && $t['rm_id'] === 7 && $t['key'] === 'GG1504C', 'a raw material pack code: the first raw material of the base (a product without a formula with that code too)', $t);
$t = N::target($fgDb, '3.5GP LID', []);
check($t['kind'] === N::KIND_ITEM && $t['key'] === '3.5GP LID', 'packaging: the list', $t);
$t = N::target($fgDb, '5LBPT', ['5LBPT' => true]);
check($t['kind'] === N::KIND_MARKED, 'already marked', $t);

echo "\ntargets(): every pending item at once, in a fixed number of queries\n";
$many = ['R1055-84', 'CUSTX-50', '5LBPT-50', '5LBPT-50', 'GG1504C-1', 'ZZB-5', 'E6391', '', 'PLX9'];
for ($i = 0; $i < 300; $i++) {
    $many[] = 'PAIL' . $i . '-5';
}
$fgDb->log = [];
$all = N::targets($fgDb, $many, []);
check(count($fgDb->log) <= 7, 'at most 7 queries for ' . count($many) . ' codes (was up to six per code)', count($fgDb->log));
check(str_contains(implode("\n", array_column($fgDb->log, 0)), "OR SUBSTRING_INDEX(fg.product_code, '-', 1) IN ("), 'a product\'s code before its first hyphen is looked up too');
check(count($all) === count(array_unique($many)) && $all['5LBPT-50']['kind'] === N::KIND_ITEM && $all['R1055-84']['kind'] === N::KIND_FORMULA && $all['CUSTX-50']['kind'] === N::KIND_FORMULA
    && $all['GG1504C-1']['kind'] === N::KIND_RAW_MATERIAL && $all['ZZB-5']['kind'] === N::KIND_PRODUCT && $all['E6391']['kind'] === N::KIND_FORMULA
    && $all['']['kind'] === N::KIND_INVALID && $all['PLX9']['kind'] === N::KIND_FORMULA && $all['PAIL299-5']['kind'] === N::KIND_ITEM && $all['PAIL299-5']['key'] === 'PAIL299',
    'each code gets the answer target() gives it alone', array_map(static fn (array $t): string => $t['kind'], array_slice($all, 0, 9, true)));
$same = true;
foreach (['R1055-84', 'CUSTX-50', 'GG1504C-1', 'ZZB-5', 'E6391', 'PLX9', 'PAIL7-5'] as $c) {
    $same = $same && N::target($fgDb, $c, []) === $all[$c];
}
check($same, 'targets() and target() agree');

N::resetCache();

/* ======================================================================
 *  Migration 075 and update.sh
 * ====================================================================*/

echo "\nMigration 075\n";
$files = glob($basePath . '/migrations/075_*.sql') ?: [];
check(count($files) === 1, 'exactly one 075 migration', array_map('basename', $files));
$ver = basename($files[0] ?? '', '.sql');
$sql = (string) @file_get_contents($files[0] ?? '');
check($ver === '075_no_sds_items' && strlen($ver) <= 50, 'version 075_no_sds_items fits schema_migrations.version', $ver);
check(str_contains($sql, 'CREATE TABLE IF NOT EXISTS `no_sds_items`'), 're-runnable: CREATE TABLE IF NOT EXISTS');
check(str_contains($sql, 'UNIQUE KEY `uq_no_sds_items_key` (`item_key`)'), 'one row per key');
check(str_contains($sql, '`item_code`   VARCHAR(100) NOT NULL') && str_contains($sql, '`item_key`    VARCHAR(100) NOT NULL')
    && str_contains($sql, '`note`        VARCHAR(255) NULL') && str_contains($sql, '`description` VARCHAR(500) NULL')
    && str_contains($sql, '`created_by`  INT UNSIGNED NULL') && str_contains($sql, '`created_at`  DATETIME     NOT NULL'), 'columns: item_code, item_key, description, note, created_by, created_at');
check(N::MAX_CODE === 100 && N::MAX_NOTE === 255 && N::MAX_DESCRIPTION === 500, 'the service limits match the columns');
check(str_contains($sql, 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'), 'utf8mb4 / utf8mb4_unicode_ci like its neighbours');
check(!preg_match('/\b(UPDATE\s+`?\w+`?\s+SET|DELETE\s+FROM|TRUNCATE|DROP\s+(TABLE|COLUMN)|ALTER\s+TABLE)\b/i', preg_replace('/^--.*$/m', '', $sql)), 'additive: no UPDATE / DELETE / DROP / ALTER');
preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\s+`?(\w+)`?/i', $sql, $ins);
check($ins[1] === ['schema_migrations'], 'nothing is marked: the only INSERT records the migration', $ins[1]);
check(substr_count($sql, "INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('075_no_sds_items');") === 1, 'records itself once');
$upd = $src('update.sh');
check(str_contains($upd, 'for migration in "$INSTALL_DIR"/migrations/*.sql; do') && str_contains($upd, 'print_header "Step 7: Running Database Migrations"'), 'update.sh Step 7 applies every migrations/*.sql (075 included)');

/* ======================================================================
 *  Wiring
 * ====================================================================*/

echo "\nShipped-item consumers read NoSdsItems::bases()\n";
$svc = $src('src/Services/NoSdsItems.php');
check(str_contains(fn_body($svc, 'public static function bases('), 'RawMaterial::sdsNotRequiredBases($db) + self::listKeys($db)'), 'bases() = raw-material flag + list');
check(before(fn_body($svc, 'public static function listKeys('), 'if (!self::available($db)) {', 'FROM no_sds_items n'), 'listKeys() checks the table first');
check(str_contains(fn_body($svc, 'public static function itemBase('), 'SDSAutoSendService::resolveProductCode($db, $item) ?? AliasResolver::stripPack(trim($item))'), 'itemBase(): the resolution of dismissNotRequiredPending()');
$auto = $src('src/Services/SDSAutoSendService.php');
check(str_contains(fn_body($auto, 'private function isNoSdsItem('), '$this->noSdsBases ??= NoSdsItems::bases($this->db);'), 'auto-send (processUnsentShipments, retry, customer catch-up): isNoSdsItem()');
$dis = fn_body($auto, 'public static function dismissNotRequiredPending(');
check(str_contains($dis, '$bases = NoSdsItems::bases($db);') && str_contains($dis, '$bases = array_intersect_key($bases, $onlyKeys);') && str_contains($dis, '?array $onlyKeys = null'), 'dismissNotRequiredPending(): the combined set; one key when asked');
check(!str_contains($auto, 'RawMaterial::sdsNotRequiredBases('), 'auto-send no longer reads the raw-material set alone');
$q = $src('src/Controllers/SDSSendQueueController.php');
check(str_contains(fn_body($q, 'private function isNoSdsBase('), '$this->noSdsBases ??= NoSdsItems::bases($db);'), 'SDSs Not Sent Send / Send all: isNoSdsBase()');
check(before(fn_body($q, 'public function index()'), 'SDSAutoSendService::dismissNotRequiredPending($db);', '$items = $db->fetchAll('), 'SDSs Not Sent clears marked items before listing');
$rp = $src('src/Controllers/ReportController.php');
$rossBody = fn_body($rp, 'private function buildRossData()');
check(str_contains(fn_body($rp, 'private static function withoutNoSdsConsumption('), '$noSdsBases = NoSdsItems::bases($db);')
    && before($rossBody, '$consumed = self::withoutNoSdsConsumption($db, $consumed);', '$totalLbs += $lbs;'), 'Ross report: marked items dropped before lines and totals (withoutNoSdsConsumption())');
foreach ([
    'private function buildProp65Data()' => ['Prop 65 report', 'if (isset($noSdsBases[RawMaterial::baseKey($productCode)])) {', '$unevaluated[$itemCode] = $description;'],
    'private function buildReportData()' => ['HAP/VOC and Regulatory reports', 'if (isset($noSdsBases[RawMaterial::baseKey($productCode)])) {', '$totalShippedLbs += $qtyShipped;'],
    'private function planShippedItems(' => ['shipped-SDS ZIP', 'if (isset($noSdsBases[RawMaterial::baseKey($resolved ?? $this->stripPackExtension($itemName))])) {', '$unresolvedCodes[$itemName] = true;'],
] as $sig => [$name, $skip, $then]) {
    $body = fn_body($rp, $sig);
    check(before($body, 'NoSdsItems::bases($db);', $skip) && before($body, $skip, $then), "{$name}: marked items dropped before lines, totals and missing lists");
}
check(str_contains(fn_body($rp, 'public function exportShippedSds()'), '= $this->planShippedItems($filtered, $db);'), 'the ZIP uses planShippedItems() (its _MISSING_ITEMS.csv comes from the unresolved codes)');
check(!str_contains($rp, 'RawMaterial::sdsNotRequiredBases('), 'no report reads the raw-material set alone');
$ohBody = fn_body($rp, 'public function orderHistory()');
check(before($ohBody, 'if ($excludeNoSds && !empty($rows)) {', '$bases = NoSdsItems::bases($db);') && str_contains($ohBody, 'OrderHistoryFilter::split($rows, $bases, $itemBases);'),
    'Order History: marked items left out while its box is ticked (OrderHistoryFilter; owner 2026-12-17, was: every line)');
check(str_contains($src('src/Services/Prop65TraceService.php'), "\$w['noSds'] = NoSdsItems::bases(\$db);"), 'Prop 65 Lookup and the Prop 65 report resolution');
check(str_contains(fn_body($src('src/Controllers/AliasController.php'), 'public function index()'), '\SDS\Services\NoSdsItems::bases($db)'), 'Product Aliases badges an alias of a marked item');

echo "\nRaw-material-only places keep the raw-material flag\n";
check(str_contains(fn_body($src('src/Controllers/LabelController.php'), 'public function index()'), '\SDS\Models\RawMaterial::sdsNotRequiredBases($db)'), 'GHS labels');
check(str_contains(fn_body($src('src/Models/FinishedGood.php'), 'public static function lookupAllAliases('), 'RawMaterial::sdsNotRequiredBases($db)'), 'FG SDS Lookup badges');
foreach (['src/Services/AliasPublisher.php', 'src/Services/SDSReadinessService.php', 'src/Services/CMSImportService.php', 'src/Controllers/LabelController.php', 'src/Services/HazardEngine.php', 'src/Services/SDSGenerator.php', 'src/Services/FormulaCalcService.php'] as $f) {
    check(!str_contains($src($f), 'NoSdsItems'), "{$f} does not read the list");
}

echo "\nExplanations, checks and emails\n";
$x = fn_body($src('src/Services/NotSentExplainer.php'), 'public function explainQueueRow(');
check(before($x, 'if ($this->isNoSdsItem($item)) {', 'NotSentExplainer::customerSkipReason') || before($x, 'if ($this->isNoSdsItem($item)) {', '$skip = self::customerSkipReason($row);'), 'NotSentExplainer: "No SDS required" first');
check(str_contains($x, 'return [NoSdsItems::explanation($item)];'), 'NotSentExplainer: says No SDS required');
$ck = fn_body($src('src/Services/SendQueueCheck.php'), 'public static function checkAll(');
check(before($ck, 'NoSdsItems::isMarkedItem($db, $item, $noSds)', 'NotSentExplainer::customerSkipReason($row)')
    && str_contains($ck, "SDSAutoSendService::dismissQueueItemNoSds(\$db, (int) \$row['id'], (string) (\$row['reason'] ?? ''));")
    && before($ck, "\$out['not_required']++;\n                    continue;", '$out[\'checked\']++;'), 'SendQueueCheck: marked rows dismissed, not checked or counted');
$ns = $src('src/Services/NotificationService.php');
check(str_contains(fn_body($ns, 'public static function notSentRows('), 'return NoSdsItems::withoutMarked($db, $rows);')
    && before(fn_body($ns, 'public static function notifyNotSent('), '$rows = self::notSentRows($db);', '$explainer ??= new NotSentExplainer($db);'), 'SDS Not Sent email: marked items left out (notSentRows())');
check(str_contains(fn_body($ns, 'public static function dailySections('), '$all = NoSdsItems::withoutMarked($db, $db->fetchAll(self::QUEUE_SQL'), '2am email: marked items left out of the unsent section');

echo "\nThe SDSs Not Sent button\n";
$app = $src('src/Core/App.php');
foreach ([
    "\$router->post('/sds-send-queue/{id}/no-sds-required',      'SDSSendQueueController@markNoSdsRequired');",
    "\$router->get('/sds-send-queue/no-sds-items',               'NoSdsItemsController@index');",
    "\$router->post('/sds-send-queue/no-sds-items',              'NoSdsItemsController@add');",
    "\$router->post('/sds-send-queue/no-sds-items/{id}/remove',  'NoSdsItemsController@remove');",
    "\$router->post('/sds-send-queue/no-sds-items/raw-material/{id}/remove', 'NoSdsItemsController@removeRawMaterial');",
] as $r) {
    check(str_contains($app, $r), 'route: ' . trim(substr($r, 0, 70)));
}
$auth = (new ReflectionClass(\SDS\Middleware\AuthMiddleware::class))->getConstant('URI_TO_PAGE_KEY');
check(($auth['/sds-send-queue'] ?? null) === 'sds_send_queue', 'the list page needs read access to SDSs Not Sent (/sds-send-queue prefix)');
$mk = fn_body($q, 'public function markNoSdsRequired(string $id)');
check(before($mk, "if (!can_edit('rm_sds_not_required')) {", 'CSRF::validateRequest();') && before($mk, 'CSRF::validateRequest();', 'NoSdsItemsController::mark('), 'button action: permission, then CSRF, then the mark');
check(str_contains($mk, "\$item['status'] !== 'pending'") && str_contains($mk, 'SendQueueCheck::item($item)'), 'button action: a pending row, its shipped code (alias when there is one)');
$ix = fn_body($q, 'public function index()');
check(str_contains($ix, "if (can_edit('rm_sds_not_required') && \$items !== []) {") && str_contains($ix, '$noSdsTargets = NoSdsItems::targets($db, array_map([SendQueueCheck::class, \'item\'], $items));')
    && !str_contains($ix, 'NoSdsItems::target('), 'the page works out every button at once (targets()), only for users who may mark');
$view = $src('src/Views/sds-send-queue/index.php');
$form = substr($view, (int) strpos($view, '/no-sds-required"'), 700);
check(str_contains($view, 'action="/sds-send-queue/<?= (int) $item[\'id\'] ?>/no-sds-required"') && str_contains($form, 'csrf_field()') && str_contains($form, '>No SDS required</button>'), 'row button: POST with CSRF, labelled "No SDS required"');
check(str_contains($view, 'onsubmit="return confirm(<?= e((string) json_encode($nsConfirm, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>);"'), 'confirm text JSON-encoded and escaped');
check(str_contains($view, "' Only for an item that is not a chemical: no resale SDS or GHS label is made for it.'"), 'a raw material\'s confirm text says it stops its resale SDS and GHS labels (a resale chemical has the button too)');
check(str_contains($view, "'raw_material' => 'Mark raw material ' . \$t['rm_code'] . ' \"No SDS required\"?'") && str_contains($view, "'item'         => 'Mark ' . \$t['code'] . ' \"No SDS required\"?'")
    && str_contains($view, "default        => null,"), 'confirm names the code; no button for a formula product or an item already marked');
check(str_contains($view, "(\$nsTarget['kind'] !== 'item' || \$noSdsListReady)"), 'no list button before migration 075 (a raw material still gets one)');
check(str_contains($view, '<a href="/sds-send-queue/no-sds-items">No SDS required items</a>'), 'links to the list page');

echo "\nmark(): one rule for the button and the add form\n";
$nc = $src('src/Controllers/NoSdsItemsController.php');
$mark = fn_body($nc, 'public static function mark(');
check(str_contains($mark, '$t = NoSdsItems::target($db, $code);'), 'decided by target()');
check(before($mark, 'case NoSdsItems::KIND_FORMULA:', "is a product with a formula, so it needs an SDS.';\n                return \$out;"), 'a formula product: refused, nothing written');
check(before($mark, 'case NoSdsItems::KIND_PRODUCT:', "' is one of our products, so it needs an SDS.';\n                return \$out;"), 'one of our products without a formula: refused, nothing written');
check(str_contains($mark, '$r = (new RawMaterialController())->markNoSdsRequired($rm, $note);'), 'a raw material: the raw-material flag\'s own save path');
$itemCase = substr($mark, (int) strpos($mark, 'default:   // NoSdsItems::KIND_ITEM'));
check(str_contains($itemCase, 'NoSdsItems::add($db, $code, $key, $note, $description, current_user_id());') && before($itemCase, 'NoSdsItems::add(', '$out[\'cleared\'] = self::clearPending($db, $key);')
    && before($itemCase, 'if (!NoSdsItems::available($db)) {', 'NoSdsItems::add('), 'an item: the list (only once 075 has run), then its pending rows cleared at once');
check(str_contains($mark, "'Marked ' . \$code . ' No SDS required' . \$covers . '; ' . self::rows(\$out['cleared']) . ' cleared.'"), 'flash: "Marked <code> No SDS required; N rows cleared."');
check(str_contains(fn_body($nc, 'private static function clearPending('), 'SDSAutoSendService::dismissNotRequiredPending($db, [$key => true]);'), 'clears that key\'s rows only (its own count)');
$rmc = $src('src/Controllers/RawMaterialController.php');
$mns = fn_body($rmc, 'public function markNoSdsRequired(array $rm');
check(str_contains($mns, '$r = $this->applySdsRequirement($rm, true, $note);'), 'RawMaterialController::markNoSdsRequired(): applySdsRequirement() (write, audit sds_not_required_set, send-queue clean-up)');
check(str_contains(fn_body($rmc, 'public function setSdsRequirement(string $id)'), '$warnings = $flag ? $this->markWarnings($rm, $r) : [];'), 'the edit page and the new paths share the warnings');
foreach (['public function add()' => 'add', 'public function remove(string $id)' => 'remove'] as $sig => $name) {
    $b = fn_body($nc, $sig);
    check(before($b, "if (!can_edit('rm_sds_not_required')) {", 'CSRF::validateRequest();') && before($b, 'CSRF::validateRequest();', $name === 'add' ? 'self::mark(' : 'NoSdsItems::remove('), "list {$name}(): permission, then CSRF, then the change");
}
check(str_contains(fn_body($nc, 'public function add()'), 'NoSdsItems::parseCodes((string) ($_POST[\'codes\'] ?? \'\'))') && str_contains(fn_body($nc, 'public function add()'), 'NoSdsItems::MAX_NOTE'), 'add(): parsed and validated codes, note length checked');
check(str_contains(fn_body($nc, 'public function remove(string $id)'), 'Shipments already checked are not queued again.'), 'remove(): says past shipments are not queued again');

echo "\nRemove on a raw material (owner, 2026-12-17: an admin can remove anything from the list)\n";
$rrm = fn_body($nc, 'public function removeRawMaterial(string $id)');
check(before($rrm, "if (!can_edit('rm_sds_not_required')) {", 'CSRF::validateRequest();') && before($rrm, 'CSRF::validateRequest();', '->clearNoSdsRequired($rm);'),
    'removeRawMaterial(): permission, then CSRF, then the change');
check(str_contains($rrm, "\$_SESSION['_flash']['error'] = RawMaterialController::SDS_FLAG_NO_PERMISSION;") && str_contains($rrm, "\$_SESSION['_flash']['error'] = RawMaterialController::SDS_FLAG_NOT_FOUND;")
    && str_contains($rrm, "\$_SESSION['_flash']['success'] = \$code . ' already needs an SDS.';"), 'refusals use the edit page\'s messages');
$ssr = fn_body($rmc, 'public function setSdsRequirement(string $id)');
check(str_contains($ssr, "\$_SESSION['_flash']['error'] = self::SDS_FLAG_NO_PERMISSION;") && str_contains($ssr, "\$_SESSION['_flash']['error'] = self::SDS_FLAG_NOT_FOUND;")
    && str_contains($ssr, "' already needs an SDS.'"), 'the edit page: the same messages');
check(\SDS\Controllers\RawMaterialController::SDS_FLAG_NO_PERMISSION === 'You do not have permission to mark raw materials as not needing an SDS.'
    && \SDS\Controllers\RawMaterialController::SDS_FLAG_NOT_FOUND === 'Raw material not found.', 'the messages are the edit page\'s old ones');
check(before($rrm, 'if (!RawMaterial::hasSdsNotRequiredColumn($db)) {', 'RawMaterial::findById('), 'before migration 064: refused with a message, nothing written');
check(str_contains(fn_body($rmc, 'public function clearNoSdsRequired(array $rm'), 'return $this->applySdsRequirement($rm, false, $note);'),
    'RawMaterialController::clearNoSdsRequired(): the edit page\'s write and audit (sds_not_required_cleared)');
check(str_contains(fn_body($rmc, 'private function applySdsRequirement('), "\$flag ? 'sds_not_required_set' : 'sds_not_required_cleared'"), 'audited as sds_not_required_cleared');
check(str_contains($rrm, 'NoSdsItems::rawMaterialRemovedMessage(') && str_contains($rrm, '$still = isset(NoSdsItems::bases($db)[$key]);'), 'the message says when the code is still marked by another entry');
check(before($rrm, '->clearNoSdsRequired($rm);', '$resale && isset(NoSdsItems::resaleBlocks($db, [$rmId])[$rmId])')
    && str_contains($rrm, '$resale = NoSdsItems::isResaleRawMaterial($db, $rmId);'), 'the message checks the resale publish gate after the flag is cleared');
$rb = fn_body($svc, 'public static function resaleBlocks(');
check(str_contains($rb, 'SDSReadinessService::resaleAutoPublishBlocks($rmIds, $db, null, true)') && str_contains($rb, 'return array_fill_keys($rmIds, true);'),
    'resaleBlocks(): the resale publish gate with the flag ignored; when it cannot be told, blocked');
$fr = fn_body($svc, 'public static function flaggedRawMaterials(');
check(str_contains($fr, '$blocked = self::resaleBlocks($db,') && str_contains($fr, "\$r['resale_blocked']  = \$r['is_resale'] && isset(\$blocked[(int) \$r['id']]);"), 'the page knows per resale raw material whether its resale SDS can be published');
$rap = fn_body($src('src/Services/SDSReadinessService.php'), 'public static function resaleAutoPublishBlocks(');
check(str_contains($rap, 'bool $ignoreSdsNotRequired = false') && str_contains($rap, 'if (!$ignoreSdsNotRequired && \\SDS\\Models\\RawMaterial::isSdsNotRequired($r)) {'),
    'resaleAutoPublishBlocks(): the flag can be ignored (off by default, so publishing still refuses a flagged item)');
$rs = fn_body($svc, 'public static function resaleSql(');
check(str_contains($rs, "{\$alias}.is_resale = 1 OR ") && str_contains($rs, "sv.status = 'published'") && str_contains($rs, 'FROM aliases al WHERE al.internal_code_base = {$base}')
    && str_contains($rs, '{$alias}.id = (SELECT MIN(r2.id) FROM raw_materials r2') && str_contains($rs, 'AND NOT EXISTS (SELECT 1 FROM finished_goods fg'),
    'resale: as bulk publish picks resale candidates (Resale GL, a published resale SDS, the alias representative; not a formula product)');
$ga = fn_body($src('src/Services/PermissionService.php'), 'public static function getAccess(');
check(before($ga, 'WHERE ugm.user_id = ? AND pg.is_admin = 1', "return 'full';"), 'admins always have the capability');

echo "\nThe list page's rows (DB-free)\n";
$pr = N::pageRows(
    [['id' => 5, 'item_key' => '5LBPT', 'item_code' => '5LBPT-50'], ['id' => 6, 'item_key' => '3.5GP LID', 'item_code' => '3.5GP LID']],
    [['id' => 9, 'internal_code' => 'GG1504C', 'rep_id' => 9, 'is_resale' => true], ['id' => 10, 'internal_code' => '5562', 'rep_id' => 10, 'is_resale' => false]]
);
check(array_column($pr, 'code') === ['3.5GP LID', '5562', '5LBPT-50', 'GG1504C'] && array_column($pr, 'kind') === ['item', 'raw_material', 'item', 'raw_material']
    && array_column($pr, 'key') === ['3.5GP LID', '5562', '5LBPT', 'GG1504C'] && $pr[1]['id'] === 10, 'one table: list entries and raw materials by key, each with its kind', $pr);
check(N::removeConfirmText('item', '5LBPT-50') === 'Remove 5LBPT-50 from the list? New shipments of it are queued for an SDS again. Shipments already checked are not.', 'confirm: a list entry');
check(N::removeConfirmText('raw_material', '5562') === 'Remove raw material 5562 from the list? Its "No SDS required" flag is cleared, as on its edit page. New shipments of it are queued for an SDS again. Shipments already checked are not.', 'confirm: a raw material');
check(N::removeConfirmText('raw_material', 'GG1504C', true) === 'Remove raw material GG1504C from the list? Its "No SDS required" flag is cleared, as on its edit page. Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.', 'confirm: a resale raw material whose resale SDS can be published');
check(N::removeConfirmText('raw_material', 'GG1504C', true, true) === 'Remove raw material GG1504C from the list? Its "No SDS required" flag is cleared, as on its edit page. Its resale SDS cannot be published yet. Enter its composition, then publish it from the SDS Creation Readiness Check. Until then new shipments of it are held on SDSs Not Sent. Shipments already checked are not.',
    'confirm: a resale raw material with no composition or no review: not "published and sent as normal"', N::removeConfirmText('raw_material', 'GG1504C', true, true));
check(N::removeConfirmText('raw_material', '5562', false, true) === N::removeConfirmText('raw_material', '5562') && N::removeConfirmText('item', '5LBPT', false, true) === N::removeConfirmText('item', '5LBPT'),
    'confirm: the resale block counts only for a resale raw material');
check(N::removeConfirmText('raw_material', 'ZZDUP-2', false, false, 'ZZDUP-1') === 'Remove raw material ZZDUP-2 from the list? Its "No SDS required" flag is cleared, as on its edit page. Shipments of ZZDUP follow raw material ZZDUP-1, so no shipments change.',
    'confirm: a raw material that is not the first of its base changes no shipments', N::removeConfirmText('raw_material', 'ZZDUP-2', false, false, 'ZZDUP-1'));
check(N::removeConfirmText('raw_material', 'ZZDUP-2', true, true, 'ZZDUP-1') === N::removeConfirmText('raw_material', 'ZZDUP-2', false, false, 'ZZDUP-1'), 'confirm: following another raw material wins over the resale wording');
check(N::removeConfirmText('raw_material', '5562', false, false, '') === N::removeConfirmText('raw_material', '5562') && N::removeConfirmText('raw_material', '5562', false, false, null) === N::removeConfirmText('raw_material', '5562')
    && N::removeConfirmText('item', '5LBPT', false, false, 'X') === N::removeConfirmText('item', '5LBPT'), 'confirm: no rep code, or a list entry: unchanged');
check(N::rawMaterialRemovedMessage('5562', false) === 'Removed raw material 5562 from the list. It needs an SDS again. New shipments of it are queued for an SDS again. Shipments already checked are not queued again.', 'message: a raw material');
check(N::rawMaterialRemovedMessage('GG1504C', true) === 'Removed raw material GG1504C from the list. It needs an SDS again. Its resale SDS will be published and sent as normal. Shipments already checked are not sent it.', 'message: a resale raw material whose resale SDS can be published');
check(N::rawMaterialRemovedMessage('GG1504C', true, null, true) === 'Removed raw material GG1504C from the list. It needs an SDS again. Its resale SDS cannot be published yet. Enter its composition, then publish it from the SDS Creation Readiness Check. Until then new shipments of it are held on SDSs Not Sent. Shipments already checked are not queued again.',
    'message: a resale raw material with no composition or no review says what to do and where its shipments wait', N::rawMaterialRemovedMessage('GG1504C', true, null, true));
check(N::rawMaterialRemovedMessage('5562', false, null, true) === N::rawMaterialRemovedMessage('5562', false), 'message: the resale block counts only for a resale raw material');
check(N::rawMaterialRemovedMessage('ZZ1-9', false, 'ZZ1') === 'Removed raw material ZZ1-9 from the list. It needs an SDS again. ZZ1 is still marked No SDS required by another entry on this page, so its shipments are still not sent an SDS.', 'message: still marked by another entry');
check(N::rawMaterialRemovedMessage('ZZ1-9', true, 'ZZ1', true) === N::rawMaterialRemovedMessage('ZZ1-9', false, 'ZZ1'), 'message: still marked wins over the resale wording');
check(str_contains(N::RESALE_BLOCKED_TEXT, 'Enter its composition, then publish it from the SDS Creation Readiness Check.')
    && str_contains(fn_body($rmc, 'public function setSdsRequirement(string $id)'), "' needs an SDS again. Enter its composition, then publish it from the SDS Creation Readiness Check.'"),
    'the step is the edit page\'s');

echo "\nThe list page\n";
$lv = $src('src/Views/sds-send-queue/no-sds-items.php');
check(substr_count($lv, 'csrf_field()') === 2 && str_contains($lv, 'action="/sds-send-queue/no-sds-items"') && str_contains($lv, '<form method="POST" action="<?= e($removeUrl) ?>"'), 'add and remove forms POST with CSRF');
check(str_contains($lv, "'/sds-send-queue/no-sds-items/raw-material/' . (int) \$row['id'] . '/remove'") && str_contains($lv, "'/sds-send-queue/no-sds-items/' . (int) \$row['id'] . '/remove'"),
    'Remove on every row: a raw material clears its flag, a list entry leaves the list');
check(str_contains($lv, 'onsubmit="return confirm(<?= e((string) json_encode($confirmText, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>);"')
    && str_contains($lv, "\$confirmText = \\SDS\\Services\\NoSdsItems::removeConfirmText((string) \$row['kind'], (string) \$row['code'], !empty(\$row['is_resale']), !empty(\$row['resale_blocked']), (\$isRm && !\$isRep) ? (string) (\$row['rep_code'] ?? '') : null);"), 'confirm names the code, JSON-encoded and escaped; a resale item says whether its SDS can be published; a second raw material of a base names the one its shipments follow');
check(strpos($lv, '$isRep      = ') < strpos($lv, '$confirmText = '), 'the confirm text is built after $isRep is known');
check(str_contains($lv, '<?php if ($canEdit && $available): ?>') && str_contains($lv, '<?php if ($canEdit): ?><th>Actions</th><?php endif; ?>'), 'add and remove only with the permission');
check(str_contains($lv, 'name="codes"') && str_contains($lv, 'name="note"') && str_contains($lv, 'one per line'), 'add form: codes one per line, optional note');
check(!preg_match('/<\?=\s*\$(?!codeList)\w+\[/', $lv) && !preg_match('/<\?=\s*\(string\)/', $lv), 'every value printed through e() (or the escaping helper)');
check(str_contains($lv, '/raw-materials/<?= (int) $row[\'id\'] ?>/edit') && str_contains($lv, "'Resale raw material' : 'Raw material') : 'Item'"), 'flagged raw materials: in the same table, kind shown, linked to their edit page');
check(str_contains($lv, '$coversBase = !$isRm || ($isRep && isset($flagBases[$key]));'), 'a raw material that is not the first of its base does not claim its shipments');
check(str_contains($lv, 'and every <?= e($key) ?>-... code') && str_contains($lv, 'Shipped as:') && str_contains($lv, 'Aliases:'), 'shows what each mark covers');
check(str_contains($lv, 'Admins can add or remove items. Remove on a raw material clears its flag, the same as on its edit page.')
    && str_contains($lv, 'After a Remove, new shipments of the item are queued for an SDS again. Shipments already checked are not queued again.')
    && str_contains($lv, 'For a resale raw material whose resale SDS cannot be published yet (no composition, or not reviewed), new shipments are held on SDSs Not Sent until it is published.'), 'says what Remove does');
check(str_contains($lv, 'Ignored: <?= e((string) $row[\'formula_product\']) ?> is a product with a formula'), 'an entry that became a formula product is shown as ignored');

echo "\nPermission\n";
$label = \SDS\Services\PermissionService::PAGE_KEYS['rm_sds_not_required'] ?? '';
check($label === 'Mark items "No SDS required" (non-chemicals, packaging, services)', 'the raw-material capability, reworded to cover items (key kept)', $label);

echo "\nAudit\n";
check(N::AUDIT_ENTITY === 'no_sds_item' && N::AUDIT_ADDED === 'no_sds_item_added' && N::AUDIT_REMOVED === 'no_sds_item_removed', 'audit names');
check(str_contains(fn_body($svc, 'public static function add('), 'AuditService::log(self::AUDIT_ENTITY, $key, self::AUDIT_ADDED,') && str_contains(fn_body($svc, 'public static function remove('), 'AuditService::log(self::AUDIT_ENTITY, (string) $row[\'item_key\'], self::AUDIT_REMOVED,'), 'add and remove are audited under the key');
check(str_contains(fn_body($svc, 'public static function add('), 'INSERT IGNORE INTO no_sds_items') && str_contains(fn_body($svc, 'public static function add('), 'if ($added) {'), 'adding a key already there changes nothing and logs nothing');

echo "\nDocs\n";
$ops = $src('docs/operations.md');
check(str_contains($ops, '## No SDS required items'), 'docs/operations.md: "No SDS required items"');
$cl = $src('docs/post-update-checklist.md');
check(before($cl, '### 3.8w ', '### 3.8x ') && before($cl, '### 3.8x ', '### 3.9 Finish'), 'checklist: 3.8x after 3.8w, before 3.9');
foreach (['1GP', '1GP LID', '1LBP', '2GP', '2GP LID', '3.5GP', '3.5GP LID', '55GM-SS', '5LBPT', 'CC FEE', 'SHIPPING CHARGE', 'WIRE FEE'] as $code) {
    check(str_contains(substr($cl, (int) strpos($cl, '### 3.8x '), 6000), $code), "checklist 3.8x lists {$code}");
}

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
