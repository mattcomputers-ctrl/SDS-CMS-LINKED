#!/usr/bin/env php
<?php
/**
 * SDS file names without version numbers (owner, 2026-12-15) — DB-free.
 *
 * "We need to remove version number from the file name. I also need to add
 * SDS. So it should read R1234_SDS.pdf or R1234_ESP_SDS.pdf." Names people
 * see (downloads, previews, email attachments, ZIP entries) are built by one
 * helper, sds_file_name():
 *
 *   [{Manufacturer}_]{code}[_{n}][_v{n} | _DRAFT][_{language}]_SDS.pdf
 *
 * Checks:
 *   a. sds_pack_code(): the pack extension list (PackExtensions, owner
 *      2026-12-17; strip_pack_extension() and AliasResolver::stripPack()
 *      unchanged)
 *   b. sds_transliterate() / sds_manufacturer_file_part()
 *   c. sds_file_name() and the blank-code rule
 *   d. sds_unique_file_name(): R1234_2_SDS.pdf for a second, different sheet
 *   e. the printed code: finished goods, resale, alias groups, private label
 *   f. SdsFileName with a fake database: current / older / draft, alias
 *      group, resale, private label (printed manufacturer)
 *   g. every naming site uses the helpers; what must not change did not
 *
 * Run: php tests/Services/SdsFileNameTest.php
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

use SDS\Core\Database;
use SDS\Services\AliasPublisher;
use SDS\Services\AliasResolver;
use SDS\Services\PrivateLabelPublisher;
use SDS\Services\SDSAutoSendService;
use SDS\Services\SdsFileName;
use SDS\Services\SDSGenerator;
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
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

echo "a. Pack size (sds_pack_code)\n";
$pack = [
    'R1055-84' => 'R1055', 'E4846-3G' => 'E4846', 'AB-12-5G' => 'AB', 'ABC-12345' => 'ABC-12345',
    '-84' => '-84', ' R1055-84 ' => 'R1055', 'R1055' => 'R1055', 'ABC-1234' => 'ABC-1234', 'e4846-3g' => 'e4846',
    'UV00-9500-2G' => 'UV00-9500', 'E6391-50' => 'E6391', 'KT25-024U-01HA-5GR' => 'KT25-024U-01HA',
    'BK1080-2G' => 'BK1080', 'AB-1/2' => 'AB-1/2', '' => '', 'UV49-9800' => 'UV49-9800', '56-330' => '56-330', 'UVBP-2020' => 'UVBP-2020',
];
$got = [];
foreach (array_keys($pack) as $in) {
    $got[(string) $in] = sds_pack_code((string) $in);
}
check($got === array_map('strval', $pack), 'the pack extension list: every listed ending is cut (AB-12-5G -> AB: -5G and -12 are pack sizes); a code part that is not listed stays (UV49-9800, 56-330, ABC-1234); kept whole when nothing would be left', $got);
check(strip_pack_extension('AB-12-5G') === 'AB' && AliasResolver::stripPack('UV00-9500-2G') === 'UV00',
    'matching keys unchanged: strip_pack_extension() and AliasResolver::stripPack() still cut at the first hyphen');

echo "\nb. Manufacturer part\n";
check(sds_manufacturer_file_part('Acme') === 'Acme', 'Acme');
check(sds_manufacturer_file_part('Acme Inks, Inc.') === 'Acme_Inks_Inc', 'spaces and punctuation -> one "_", trimmed', sds_manufacturer_file_part('Acme Inks, Inc.'));
check(sds_manufacturer_file_part('Société Générale') === 'Societe_Generale', 'accents simplified: Société Générale -> Societe_Generale', sds_manufacturer_file_part('Société Générale'));
check(sds_manufacturer_file_part('Großhandel Ærø Œuvre Ștefan') === 'Grosshandel_AEro_OEuvre_Stefan' && sds_manufacturer_file_part('Łódź Ñandú') === 'Lodz_Nandu',
    'ß -> ss, Æ -> AE, Œ -> OE, Ș -> S, Ł -> L, Ñ -> N', [sds_manufacturer_file_part('Großhandel Ærø Œuvre Ștefan'), sds_manufacturer_file_part('Łódź Ñandú')]);
check(sds_manufacturer_file_part('  ') === '' && sds_manufacturer_file_part('—') === '', 'blank (or nothing usable) -> no prefix');
$long = sds_manufacturer_file_part(str_repeat('Abcdefghi ', 6));
check($long === 'Abcdefghi_Abcdefghi_Abcdefghi_Abcdefghi' && strlen($long) <= 40, 'cut to 40 characters, no trailing "_"', $long);
check(sds_manufacturer_file_part('株式会社 Acme') === 'Acme', 'letters outside the table are dropped like punctuation', sds_manufacturer_file_part('株式会社 Acme'));
check(sds_transliterate('é') === 'e' && sds_transliterate('ÄÖÜäöü') === 'AOUaou', 'a fixed table, not the server locale');
// Verifier (r16 names, round 3): decomposed accents, Vietnamese letters and the capital sharp S.
$nfd = "Socie\u{0301}te\u{0301} Ge\u{0301}ne\u{0301}rale";
check(sds_manufacturer_file_part($nfd) === 'Societe_Generale', 'decomposed (NFD) accents dropped: same result as precomposed', sds_manufacturer_file_part($nfd));
check(sds_manufacturer_file_part('Công ty Mực in Việt') === 'Cong_ty_Muc_in_Viet', 'Vietnamese letters simplified', sds_manufacturer_file_part('Công ty Mực in Việt'));
check(sds_manufacturer_file_part('ẞ GROSS') === 'SS_GROSS', 'capital sharp S -> SS', sds_manufacturer_file_part('ẞ GROSS'));
check(sds_transliterate("Bad\xC3(utf8") === "Bad\xC3(utf8", 'malformed UTF-8 is passed through, not blanked');
check(sds_manufacturer_file_part("Acme\xC3( Inks") === 'Acme_Inks', 'malformed UTF-8 byte becomes a separator, name kept', sds_manufacturer_file_part("Acme\xC3( Inks"));
// Verifier (r18 hand fixes): letters that were not in the table (pinyin
// caron, Yoruba dot below, stroke letters) became "_" when typed precomposed
// but kept their letter when typed decomposed ("Huǎng" -> Hu_ng vs Huang).
$pairs = [
    ['Huǎng', "Hua\u{030C}ng", 'Huang'],                       // pinyin a with caron
    ['Lǚ Lǜ', "Lu\u{0308}\u{030C} Lu\u{0308}\u{0300}", 'Lu Lu'],   // pinyin u with diaeresis and caron / grave
    ['Ṣọlá', "S\u{0323}o\u{0323}la\u{0301}", 'Sola'],           // Yoruba dot below
    ['Ǿrsted', "\u{00D8}\u{0301}rsted", 'Orsted'],              // O with stroke and acute
    ['Ḉa', "C\u{0327}\u{0301}a", 'Ca'],
];
foreach ($pairs as [$nfc, $nfd, $want]) {
    check(sds_transliterate($nfc) === $want && sds_transliterate($nfd) === $want, "precomposed and decomposed give the same: {$nfc} -> {$want}", [sds_transliterate($nfc), sds_transliterate($nfd)]);
}
check(sds_manufacturer_file_part('Huǎng Inks') === 'Huang_Inks' && sds_file_name('R1', 'en', 'Huǎng') === 'Huang_R1_SDS.pdf', 'Huǎng -> Huang_R1_SDS.pdf (was Hu__ng)');
check(sds_transliterate('ǄǅǆĲ Ǥǥ Ƶƶ Ⱥ Ɇ') === 'DZDzdzIJ Gg Zz A E', 'digraphs and stroke letters', sds_transliterate('ǄǅǆĲ Ǥǥ Ƶƶ Ⱥ Ɇ'));
check(sds_manufacturer_file_part('Ελλάδα Inks') === 'Inks', 'non-Latin letters are still left for the caller (dropped like punctuation)');

echo "\nc. sds_file_name\n";
$names = [
    sds_file_name('R1234'), sds_file_name('R1234', 'es'), sds_file_name('R1234', 'fr'), sds_file_name('R1234', 'de'),
    sds_file_name('R1234', 'en', '', 2), sds_file_name('R1234', 'es', '', 2), sds_file_name('R1234', 'de', '', 0, true),
    sds_file_name('R1234', 'en', '', 0, false, 2), sds_file_name('R1234', 'fr', 'Acme'), sds_file_name('R1234', 'es', 'Acme', 3),
];
check($names === ['R1234_SDS.pdf', 'R1234_ESP_SDS.pdf', 'R1234_FRA_SDS.pdf', 'R1234_DEU_SDS.pdf', 'R1234_v2_SDS.pdf', 'R1234_v2_ESP_SDS.pdf',
                  'R1234_DRAFT_DEU_SDS.pdf', 'R1234_2_SDS.pdf', 'Acme_R1234_FRA_SDS.pdf', 'Acme_R1234_v3_ESP_SDS.pdf'],
    'current / Spanish / French / German / older / older Spanish / draft German / clash / private label / older private label', $names);
check(sds_file_name('R1234', ' EN ') === 'R1234_SDS.pdf' && sds_file_name('R1234', 'it') === 'R1234_IT_SDS.pdf', 'English in any case: no tag; another language: its code upper-cased');
check(sds_file_name('R1234', 'en', '', 4, true) === 'R1234_DRAFT_SDS.pdf', 'a draft carries no version');
check(sds_file_name('ABC-123', 'en', 'Acme', 0, true) === 'Acme_ABC-123_DRAFT_SDS.pdf', 'hyphen kept (a private-label custom code)');
check(sds_file_name('A/B C') === 'A_B_C_SDS.pdf' && sds_file_name('Café-1') === 'Cafe-1_SDS.pdf', 'unsafe characters -> "_", accents simplified', [sds_file_name('A/B C'), sds_file_name('Café-1')]);
$blank = [sds_file_name(''), sds_file_name('', 'es'), sds_file_name('', 'en', '', 2), sds_file_name('', 'en', 'Acme'), sds_file_name('///'), sds_file_name('', 'en', '', 0, true)];
check($blank === ['SDS.pdf', 'ESP_SDS.pdf', 'v2_SDS.pdf', 'Acme_SDS.pdf', 'SDS.pdf', 'DRAFT_SDS.pdf'], 'blank code (or nothing usable) is left out: SDS.pdf, ESP_SDS.pdf, ...', $blank);
$bad = [];
foreach (['R1234', 'Ü/ß "x"', "A\r\nB", '../../etc', 'x;y', ''] as $c) {
    foreach (['en', 'es', 'xx"y'] as $l) {
        $n = sds_file_name($c, $l, 'Ac"me/' . $c, 2);
        if (!preg_match('/^[A-Za-z0-9_-]+\.pdf$/', $n)) {
            $bad[] = $n;
        }
    }
}
check($bad === [], 'only ASCII letters, digits, "_" and "-" (safe in a Content-Disposition header and a ZIP)', $bad);

echo "\nd. Clashes (sds_unique_file_name)\n";
$used = [];
$seq = [
    sds_unique_file_name($used, 'R1055'), sds_unique_file_name($used, 'R1055'), sds_unique_file_name($used, 'R1055', 'es'),
    sds_unique_file_name($used, 'R1055', 'es'), sds_unique_file_name($used, 'r1055'), sds_unique_file_name($used, 'R1055_2'),
];
check($seq === ['R1055_SDS.pdf', 'R1055_2_SDS.pdf', 'R1055_ESP_SDS.pdf', 'R1055_2_ESP_SDS.pdf', 'r1055_3_SDS.pdf', 'R1055_2_2_SDS.pdf'],
    'second sheet R1055_2_SDS.pdf (before the language), case ignored, never a name already used', $seq);
check(array_keys($used) === ['r1055_sds.pdf', 'r1055_2_sds.pdf', 'r1055_esp_sds.pdf', 'r1055_2_esp_sds.pdf', 'r1055_3_sds.pdf', 'r1055_2_2_sds.pdf'], 'every name used is recorded (lower case)', array_keys($used));
$used = [];
check(SDSAutoSendService::attachmentName(' R1055-84 ', 'ES', $used) === 'R1055_ESP_SDS.pdf'
    && SDSAutoSendService::attachmentName('R1055-50', 'es', $used) === 'R1055_2_ESP_SDS.pdf'
    && SDSAutoSendService::attachmentName('-84', 'en', $used) === '-84_SDS.pdf'
    && SDSAutoSendService::attachmentName('AB/12 X', 'en', $used) === 'AB_12_X_SDS.pdf',
    'email attachments: shipped code without its pack size, R1055_ESP_SDS.pdf, numbered clash, whole code when nothing is left');
$fgTarget     = ['id' => 9, 'product_code' => 'E6391-50', 'is_active' => 1];
$resaleTarget = ['id' => 0, 'product_code' => 'E7000', 'is_active' => 1, 'resale_rm_id' => 4, 'resale_code' => 'E7000-22'];
$codes = [
    SDSAutoSendService::fileCode('E6391-50-50', $fgTarget), SDSAutoSendService::fileCode('E6391-50', $fgTarget),
    SDSAutoSendService::fileCode('E7000-22-22', $resaleTarget), SDSAutoSendService::fileCode('KT25-024U-01HA-5GR', ['id' => 0, 'product_code' => 'KT25', 'resale_rm_id' => 5, 'resale_code' => 'KT25-024U-01HA-5GR']),
    SDSAutoSendService::fileCode('R1055-84', ['id' => 3, 'product_code' => 'R1055']), SDSAutoSendService::fileCode('UV00-9500-2G'),
    SDSAutoSendService::fileCode('AB-12-5G', ['id' => 0, 'resale_rm_id' => 6]), SDSAutoSendService::fileCode('AB-12-5G', ['id' => 3, 'product_code' => ' ']),
];
check($codes === ['E6391', 'E6391', 'E7000', 'KT25-024U-01HA', 'R1055', 'UV00-9500', 'AB', 'AB'],
    'fileCode(): a product\'s own sheet -> the code it prints (pack rule once, on the product or resale code: shipped E6391-50-50 -> E6391, E7000-22-22 -> E7000); an alias -> its own code without the pack; no code on the target -> the shipped code', $codes);

echo "\ne. The printed code\n";
check(SDSGenerator::printedProductCode(['product_code' => 'E6391-50']) === 'E6391', 'finished good E6391-50 prints E6391');
check(SDSGenerator::printedProductCode(['product_code' => 'R1055']) === 'R1055', 'finished good without a pack: unchanged');
check(SDSGenerator::printedProductCode(['product_code' => 'KT25-024U-01HA', 'is_resale' => true]) === 'KT25-024U-01HA', 'a resale base already carries its printed code: not cut twice');
$gen = (string) file_get_contents($basePath . '/src/Services/SDSGenerator.php');
check(substr_count($gen, "'product_code'     => self::printedProductCode(\$fg),") === 2
    && str_contains($gen, "self::productIdentifier(self::printedProductCode(\$fg), (string) (\$fg['description'] ?? ''))")
    && str_contains($gen, "\$printCode = sds_pack_code((string) (\$rmModel['internal_code'] ?? ''));")
    && str_contains($gen, "'product_code'               => \$printCode,"),
    'SDSGenerator: meta code (footer, PDF Title, stored name) and Section 1 use the printed code; resale prints sds_pack_code(internal code)');
$pc = static fn(string $c): string => AliasPublisher::printedCode(['customer_code' => $c]);
check($pc('UV00-9500-2G') === 'UV00-9500', 'alias UV00-9500-2G prints UV00-9500 (was UV00)');
check($pc('UV49-9800-2G') === 'UV49-9800' && $pc('UV49-8500-2G') === 'UV49-8500',
    'UV49-8500 and UV49-9800 are two products (owner, 2026-12-17): each prints its own code (they shared one sheet printing UV49)');
check($pc('BK1080-2G') === 'BK1080' && $pc('-84') === '-84' && $pc('56-330-50') === '56-330' && $pc('UV49-9800-2G') === sds_pack_code('UV49-9800-2G'),
    'the pack rule (sds_pack_code()); nothing left: whole code; 56-330 prints in full (it printed 56)');
check(AliasPublisher::printedCode(['customer_code' => 'UV49-9800-50']) === 'UV49-9800' && AliasPublisher::printedCode(['customer_code' => 'H-CS-500']) === 'H-CS-500',
    'AliasPublisher::printedCode(): the alias code without its pack size, no database needed');
$rows = [
    ['id' => 3, 'customer_code' => 'UV49-8500-2G', 'description' => 'Plastech'],
    ['id' => 4, 'customer_code' => 'UV49-9800-2G', 'description' => 'M/IQ'],
    ['id' => 5, 'customer_code' => 'UV00-9500-2G', 'description' => 'Tint'],
    ['id' => 6, 'customer_code' => 'UV00-9500-84', 'description' => 'Tint'],
    ['id' => 7, 'customer_code' => 'BK1080-2G', 'description' => 'Black'],
];
$dedup = AliasPublisher::dedupeRows($rows);
check(array_column($dedup, 'id') === [3, 4, 5, 7], 'one row per alias code without its pack size, first row kept (UV49-8500 and UV49-9800 two groups; UV00-9500 pack sizes one)', array_column($dedup, 'id'));
check(array_column($dedup, 'customer_code') === ['UV49-8500', 'UV49-9800', 'UV00-9500', 'BK1080'] && array_column($dedup, 'member_code') === ['UV49-8500-2G', 'UV49-9800-2G', 'UV00-9500-2G', 'BK1080-2G'],
    'customer_code = the code the group\'s sheet prints; member_code = the row\'s own code', $dedup);
foreach (['src/Controllers/BulkPublishController.php', 'src/Controllers/SDSController.php', 'src/Controllers/SDSUpdateController.php'] as $rel) {
    check(str_contains((string) file_get_contents($basePath . '/' . $rel), "return \\SDS\\Services\\AliasPublisher::dedupeRows(\$rows);"), basename($rel) . ': deduplicateAliasesByBaseCode() is AliasPublisher::dedupeRows()');
}
$ap = (string) file_get_contents($basePath . '/src/Services/AliasPublisher.php');
check(str_contains($ap, '$code = self::printedCode($alias, $db);'), 'AliasPublisher::publish() prints printedCode()');
$sc = (string) file_get_contents($basePath . '/src/Controllers/SDSController.php');
check(substr_count($sc, 'AliasPublisher::printedCode($alias, ') === 2 && !str_contains($sc, 'AliasResolver::stripPack((string) $alias[\'customer_code\'])'),
    'resale alias preview and publish print printedCode()');
$pl = static fn(array $i): string => PrivateLabelPublisher::resolveIdentity($i)['code'];
check($pl(['custom_code' => 'ABC-123', 'alias_id' => 5, 'alias_customer_code' => 'UV00-9500-2G', 'fg_product_code' => 'E6391-50']) === 'ABC-123', 'private label custom code: never cut (a customer code)');
check($pl(['alias_id' => 5, 'alias_customer_code' => 'UV00-9500-2G', 'fg_product_code' => 'E6391-50']) === 'UV00-9500', 'private label shared alias: the pack rule (UV00-9500, was UV00)');
check($pl(['alias_id' => 4, 'alias_customer_code' => 'UV49-9800-2G', 'fg_product_code' => '2UG0188']) === 'UV49-9800',
    'private label shared alias UV49-9800-2G: the alias code without its pack size (UV49-9800), as the alias sheet');
check($pl(['fg_product_code' => 'E6391-50']) === 'E6391' && $pl(['fg_product_code' => 'R1055']) === 'R1055', 'private label base: the finished good\'s printed code');

echo "\nf. SdsFileName (fake database)\n";

/** Answers the queries SdsFileName and AliasPublisher::group() send. */
final class NamesFakeDb extends Database
{
    /** @param list<array> $sheets sds_versions rows @param list<array> $aliases @param list<array> $pl private_label_sds rows */
    public function __construct(public array $sheets, public array $aliases, public array $pl)
    {
        // no connection
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS') && str_contains($sql, 'customer_code_base')) {
            return ['x' => 1];   // migration 074 is in (PackExtensions::hasBaseColumn())
        }
        if (str_contains($sql, 'FROM aliases WHERE id = ?')) {
            foreach ($this->aliases as $a) {
                if ((int) $a['id'] === (int) $params[0]) {
                    return $a;
                }
            }
            return null;
        }
        if (str_contains($sql, 'FROM sds_versions')) {
            [$lang, $last] = array_slice($params, -2);
            $byId = str_contains($sql, 'AND id > ?');   // alias sheets: a later row with a PDF
            foreach ($this->sheets as $s) {
                $same = match (true) {
                    str_contains($sql, 'alias_id IN (')   => $s['alias_id'] !== null && in_array((int) $s['alias_id'], array_map('intval', array_slice($params, 0, -2)), true),
                    str_contains($sql, 'finished_good_id = ? AND alias_id IS NULL') => (int) $s['finished_good_id'] === (int) $params[0] && $s['alias_id'] === null,
                    str_contains($sql, 'raw_material_id = ?') => (int) $s['raw_material_id'] === (int) $params[0] && $s['finished_good_id'] === null && $s['alias_id'] === null,
                    default => false,
                };
                $newer = $byId
                    ? (int) $s['id'] > (int) $last && (string) ($s['pdf_path'] ?? '') !== ''
                    : (int) $s['version'] > (int) $last;
                if ($same && $newer && strcasecmp($s['language'], (string) $lang) === 0 && $s['status'] === 'published' && (int) $s['is_deleted'] === 0) {
                    return ['newer' => 1];
                }
            }
            return null;
        }
        if (str_contains($sql, 'FROM private_label_sds')) {
            $byItem = str_contains($sql, 'WHERE item_id = ?');
            [$lang, $version] = array_slice($params, -2);
            foreach ($this->pl as $r) {
                $same = $byItem
                    ? (int) $r['item_id'] === (int) $params[0]
                    : $r['item_id'] === null && (int) $r['finished_good_id'] === (int) $params[0] && (int) $r['manufacturer_id'] === (int) $params[1] && $r['alias_id'] === $params[2];
                if ($same && strcasecmp($r['language'], (string) $lang) === 0 && $r['status'] === 'published' && (int) $r['version'] > (int) $version) {
                    return ['newer' => 1];
                }
            }
            return null;
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        if (str_contains($sql, 'AND customer_code_base = COALESCE(NULLIF((SELECT own.customer_code_base FROM aliases own WHERE own.id = ?), \'\'), ?)')) {
            // AliasPublisher::group(): the alias's stored code without its pack size (here strip() of its code), else params[2].
            $stored = static fn(array $a): string => (string) ($a['customer_code_base'] ?? \SDS\Services\PackExtensions::strip((string) $a['customer_code']));
            $base   = (string) $params[2];
            foreach ($this->aliases as $a) {
                if ((int) $a['id'] === (int) $params[1] && $stored($a) !== '') {
                    $base = $stored($a);
                }
            }
            $out = array_values(array_filter($this->aliases, static fn(array $a): bool =>
                strcasecmp((string) $a['internal_code_base'], (string) $params[0]) === 0
                && strcasecmp($stored($a), $base) === 0));
            usort($out, static fn(array $x, array $y): int => [$x['customer_code'], $x['id']] <=> [$y['customer_code'], $y['id']]);
            return $out;
        }
        throw new \RuntimeException('unexpected fetchAll: ' . $sql);
    }
}

$sheet = static fn(int $id, ?int $fg, ?int $alias, ?int $rm, string $lang, int $v, string $status = 'published', int $deleted = 0, string $pdf = 'x.pdf'): array => [
    'id' => $id, 'finished_good_id' => $fg, 'alias_id' => $alias, 'raw_material_id' => $rm, 'language' => $lang,
    'version' => $v, 'status' => $status, 'is_deleted' => $deleted, 'pdf_path' => $pdf,
];
$sheets = [
    $sheet(1, 10, null, null, 'en', 1), $sheet(2, 10, null, null, 'es', 1),
    $sheet(3, 10, null, null, 'en', 2), // English v2; Spanish still at v1
    $sheet(4, 10, null, null, 'en', 3, 'published', 1), // v3 deleted: v2 is current
    $sheet(5, 10, null, null, 'fr', 1, 'draft'),
    $sheet(20, 11, 30, null, 'en', 1), $sheet(21, 11, 31, null, 'en', 2), // aliases 30 (UV49-8500) and 31 (UV49-9800): two groups since 2026-12-17
    $sheet(40, null, null, 50, 'en', 1), $sheet(41, null, null, 50, 'en', 2),
];
$aliases = [
    ['id' => 30, 'customer_code' => 'UV49-8500-2G', 'description' => 'Plastech', 'internal_code_base' => '2UG0188'],
    ['id' => 31, 'customer_code' => 'UV49-9800-2G', 'description' => 'M/IQ', 'internal_code_base' => '2UG0188'],
    ['id' => 32, 'customer_code' => 'UV00-9500-2G', 'description' => 'Tint', 'internal_code_base' => '3UC4791'],
];
$sheets[] = $sheet(22, 12, 32, null, 'de', 4);
$db = new NamesFakeDb($sheets, $aliases, [
    ['id' => 1, 'item_id' => 7, 'finished_good_id' => 10, 'manufacturer_id' => 2, 'alias_id' => null, 'language' => 'en', 'version' => 1, 'status' => 'published'],
    ['id' => 2, 'item_id' => 7, 'finished_good_id' => 10, 'manufacturer_id' => 2, 'alias_id' => null, 'language' => 'en', 'version' => 2, 'status' => 'published'],
    ['id' => 3, 'item_id' => null, 'finished_good_id' => 10, 'manufacturer_id' => 2, 'alias_id' => null, 'language' => 'es', 'version' => 1, 'status' => 'published'],
]);
$row = static fn(array $s, ?string $fgCode, ?string $rmCode = null): array => $s + ['fg_product_code' => $fgCode, 'rm_internal_code' => $rmCode];
$fgNames = [
    SdsFileName::forSheet($db, $row($sheets[0], 'R1055-84')), SdsFileName::forSheet($db, $row($sheets[1], 'R1055-84')),
    SdsFileName::forSheet($db, $row($sheets[2], 'R1055-84')), SdsFileName::forSheet($db, $row($sheets[4], 'R1055-84')),
];
check($fgNames === ['R1055_v1_SDS.pdf', 'R1055_ESP_SDS.pdf', 'R1055_SDS.pdf', 'R1055_DRAFT_FRA_SDS.pdf'],
    'finished good: older English v1 keeps _v1; Spanish v1 is current (languages judged one by one); English v2 current (v3 deleted); a draft row', $fgNames);
check(SdsFileName::forSheet($db, $row($sheets[5], 'X', null)) === 'UV49-8500_SDS.pdf' && SdsFileName::forSheet($db, $row($sheets[6], 'X', null)) === 'UV49-9800_SDS.pdf',
    'two alias codes of one product: each sheet is named with its own code, and a newer sheet of the other alias code does not make it older',
    [SdsFileName::forSheet($db, $row($sheets[5], 'X')), SdsFileName::forSheet($db, $row($sheets[6], 'X'))]);
check(SdsFileName::forSheet($db, $row($sheets[9], 'E1043')) === 'UV00-9500_DEU_SDS.pdf', 'alias: UV00-9500_DEU_SDS.pdf (not the product code)', SdsFileName::forSheet($db, $row($sheets[9], 'E1043')));
check(SdsFileName::forSheet($db, $row($sheets[7], null, 'KT25-024U-01HA-5GR')) === 'KT25-024U-01HA_v1_SDS.pdf'
    && SdsFileName::forSheet($db, $row($sheets[8], null, 'KT25-024U-01HA-5GR')) === 'KT25-024U-01HA_SDS.pdf', 'resale: the raw material code without its pack size');
check(SdsFileName::forSheet($db, $row($sheet(99, 10, 777, null, 'en', 9), 'R1055')) === 'R1055_SDS.pdf', 'an alias row whose alias is gone: the product code, as before');

// Before 2026-12-17 alias version numbers were counted per alias id by most
// publishers (since then over the group: AliasPublisher::nextWrite()). Such
// rows remain: a pack variant that sorts first (ZZ-9500-1G, id 10) joined a
// group whose sheets are v1-v3 under ZZ-9500-2G (id 1) and got v1 under id 10.
$zzAliases = [
    ['id' => 1, 'customer_code' => 'ZZ-9500-2G', 'description' => 'VF Customer Tint', 'internal_code_base' => 'VX100'],
    ['id' => 2, 'customer_code' => 'ZZ-9500-5G', 'description' => 'VF Customer Tint', 'internal_code_base' => 'VX100'],
    ['id' => 10, 'customer_code' => 'ZZ-9500-1G', 'description' => 'VF Customer Tint', 'internal_code_base' => 'VX100'],
];
$zz = [
    $sheet(17, 3, 1, null, 'en', 1), $sheet(57, 3, 1, null, 'en', 2), $sheet(97, 3, 1, null, 'en', 3), $sheet(98, 3, 1, null, 'es', 3),
    $sheet(117, 3, 10, null, 'en', 1), $sheet(118, 3, 10, null, 'es', 1),
    $sheet(129, 3, 1, null, 'de', 4), $sheet(130, 3, 2, null, 'de', 1, 'published', 0, ''),   // newest German row has no PDF
];
$zzDb = new NamesFakeDb($zz, $zzAliases, []);
$zzNames = [];
foreach ($zz as $s) {
    if ($s['pdf_path'] !== '') {   // a row with no PDF cannot be downloaded
        $zzNames[$s['id']] = SdsFileName::forSheet($zzDb, $row($s, 'VX100'));
    }
}
check($zzNames === [17 => 'ZZ-9500_v1_SDS.pdf', 57 => 'ZZ-9500_v2_SDS.pdf', 97 => 'ZZ-9500_v3_SDS.pdf', 98 => 'ZZ-9500_v3_ESP_SDS.pdf',
                    117 => 'ZZ-9500_SDS.pdf', 118 => 'ZZ-9500_ESP_SDS.pdf', 129 => 'ZZ-9500_DEU_SDS.pdf'],
    'alias group with overlapping version numbers: the newest row (v1 under the new member) is current, the old v3 keeps _v3; a newer row with no PDF does not make the German v4 older', $zzNames);
$senders = AliasPublisher::latestPerLanguage(array_values(array_filter($zz, static fn(array $s): bool => $s['pdf_path'] !== '')));
$current = array_keys(array_filter($zzNames, static fn(string $n): bool => !preg_match('/_v\d+_/', $n)));
sort($current);
$picked = array_map(static fn(array $s): int => (int) $s['id'], array_values($senders));
sort($picked);
check($current === $picked, 'the rows named as current are the rows the senders attach (AliasPublisher::latestPerLanguage())', [$current, $picked]);
check(SdsFileName::forSheet($db, $row($sheet(98, null, null, null, 'en', 1), null)) === 'SDS.pdf', 'no code known: SDS.pdf');
$snap = json_encode(['sections' => [1 => ['manufacturer_name' => 'Acmé Inks Ltd'], 16 => []]]);
$plRow = ['id' => 1, 'item_id' => 7, 'finished_good_id' => 10, 'manufacturer_id' => 2, 'alias_id' => null, 'language' => 'en', 'version' => 1, 'status' => 'published', 'snapshot_json' => $snap];
check(SdsFileName::forPrivateLabel($db, $plRow, 'ABC-123', 'Acme Renamed') === 'Acme_Inks_Ltd_ABC-123_v1_SDS.pdf', 'private label: name printed on that document, older version keeps _v1', SdsFileName::forPrivateLabel($db, $plRow, 'ABC-123', 'Acme Renamed'));
check(SdsFileName::forPrivateLabel($db, ['version' => 2, 'snapshot_json' => null] + $plRow, 'ABC-123', 'Acme') === 'Acme_ABC-123_SDS.pdf', 'no snapshot: the live name; newest version: no version');
check(SdsFileName::forPrivateLabel($db, ['id' => 3, 'item_id' => null, 'language' => 'es', 'snapshot_json' => ''] + $plRow, 'R1055', 'Acme') === 'Acme_R1055_ESP_SDS.pdf', 'an unlinked legacy row: judged by product, manufacturer and alias');
check(SdsFileName::printedManufacturer(['sections' => [1 => ['manufacturer_name' => '  ']]], 'Live') === 'Live' && SdsFileName::printedManufacturer(null) === '', 'a blank printed name falls back to the live one');

echo "\n   previews (SDSPreviewResponse::filename)\n";
$plSheet = SDSGenerator::createPrivateLabelVariant(['meta' => ['product_code' => 'X', 'language' => 'es'], 'sections' => [1 => []]], 'ABC-123', 'PL Ink', ['name' => 'Acme Inks']);
check(SDSPreviewResponse::filename($plSheet) === 'Acme_Inks_ABC-123_DRAFT_ESP_SDS.pdf', 'private-label draft: manufacturer printed on it (meta.filename_tag PL_...)', SDSPreviewResponse::filename($plSheet));
$stamped = SDSGenerator::stampPublishedVersion($plSheet, 3, '2026-12-15');
check(SDSPreviewResponse::filename($stamped, 'Acme Inks') === 'Acme_Inks_ABC-123_ESP_SDS.pdf' && SDSPreviewResponse::filename($stamped, 'Acme Inks', true) === 'Acme_Inks_ABC-123_v3_ESP_SDS.pdf',
    'a published version previews under its download name (current / older)');
check(SDSPreviewResponse::filename(['meta' => ['product_code' => 'E6391', 'language' => 'en', 'filename_tag' => 'PLAIN']]) === 'E6391_DRAFT_SDS.pdf', 'a tag that is not PL... adds no manufacturer');

echo "\ng. Every site\n";
$src = static fn(string $rel): string => (string) file_get_contents($basePath . '/' . $rel);
$fnBody = static function (string $file, string $sig): string {
    $start = strpos($file, $sig);
    if ($start === false) {
        return '';
    }
    $ends = array_filter([strpos($file, "\n    public function ", $start + 10), strpos($file, "\n    private function ", $start + 10),
                          strpos($file, "\n    public static function ", $start + 10), strpos($file, "\n    private static function ", $start + 10)], static fn($p) => $p !== false);
    return substr($file, $start, ($ends !== [] ? min($ends) : strlen($file)) - $start);
};
check(str_contains($fnBody($src('src/Controllers/SDSController.php'), 'public function download('), '$filename = \SDS\Services\SdsFileName::forSheet($db, $version);'), 'SDS page download: SdsFileName::forSheet()');
$lookup = $fnBody($src('src/Controllers/LookupController.php'), 'public function download(');
check(str_contains($lookup, '$filename = \SDS\Services\SdsFileName::forSheet($db, $version);') && !str_contains($lookup, 'SELECT sv.*') && str_contains($lookup, "'download'"),
    'FG Lookup download: SdsFileName::forSheet(), still no snapshot read, still audited');
$plc = $src('src/Controllers/PrivateLabelController.php');
check(str_contains($fnBody($plc, 'public function download('), '\SDS\Services\SdsFileName::forPrivateLabel(') && str_contains($fnBody($plc, 'public function download('), "'download'"), 'private-label download: SdsFileName::forPrivateLabel(), still audited');
check(str_contains($fnBody($plc, 'public function preview('), '\SDS\Services\SDSPreviewResponse::send($bytes, \SDS\Services\SdsFileName::forPrivateLabel(')
    && !str_contains($fnBody($plc, 'public function preview('), "\$sdsData['meta']['sds_version']"),
    'private-label preview: the download name (SdsFileName::forPrivateLabel(), judged by the row\'s status, not meta.sds_version: snapshots before 2026-10-08 have none)');
check(str_contains($fnBody($plc, 'public function livePreview('), '\SDS\Services\SdsFileName::printedManufacturer($sdsData, (string) ($manufacturer[\'name\'] ?? \'\'))'),
    'private-label live preview passes the printed manufacturer');
check(!str_contains($plc, "'PL_SDS_'") && !str_contains($plc, 'function slug('), 'no PL_SDS_ names left');
$auto = $src('src/Services/SDSAutoSendService.php');
$queue = $src('src/Controllers/SDSSendQueueController.php');
check(str_contains($auto, "\$attachName = self::attachmentName((string) \$itemIdentifier, (string) \$lang, \$usedAttachNames, \$aliasRows === null ? \$fg : null, \$aliasRows === null ? '' : \$aliasSheetCode);")
    && str_contains($queue, "SDSAutoSendService::attachmentName((string) \$itemIdentifier, \$lang, \$usedNames, \$this->aliasRows === null ? \$fg : null, \$this->aliasRows === null ? '' : \$this->aliasSheetCode)")
    && str_contains($fnBody($auto, 'public static function attachmentName('), "\$code = trim(\$sheetCode) !== '' ? trim(\$sheetCode) : self::fileCode(\$itemCode, \$target);")
    && str_contains($fnBody($auto, 'public static function attachmentName('), 'return sds_unique_file_name($used, $code, $lang);'),
    'shipment emails and the send queue: attachmentName() = sds_unique_file_name() of the alias sheet\'s printed code, else fileCode(); a product\'s own sheet passes its target');
check(str_contains($auto, "'resale_code'  => (string) \$rm['internal_code'],"), 'a resale target carries its raw material code (what its sheet prints)');
check(str_contains($auto, 'if (isset($seenPdfPaths[$pdfPath])) {'), 'emails still attach the same PDF once (by path)');
$report = $src('src/Controllers/ReportController.php');
check(str_contains($report, 'sds_unique_file_name($zipNames, \SDS\Services\AliasPublisher::printedCode($matchedAlias, $db), (string) $lang)')
    && str_contains($report, 'sds_unique_file_name($zipNames, \SDS\Services\SDSAutoSendService::fileCode((string) $itemCode, $fg), $lang)')
    && substr_count($report, 'if (isset($seenPdfs[$pdfFullPath])) ') === 2
    && !str_contains($report, 'versionedBaseName') && !str_contains($report, 'isset($seen[$zipName])'),
    'Shipped SDS ZIP: alias and plain entries R1055_SDS.pdf, the same PDF once, a different sheet _2 (never left out)');
$export = $src('src/Controllers/ExportController.php');
$worker = $src('scripts/export-worker.php');
check(str_contains($export, "sds_unique_file_name(\$zipNames, sds_pack_code((string) \$v['product_code']), (string) \$v['language'])")
    && str_contains($worker, "sds_unique_file_name(\$zipNames, sds_pack_code((string) \$v['product_code']), (string) \$v['language'])")
    && !str_contains($export . $worker, "'-SDS'"),
    'SDS Book export and Bulk SDS Export: R1234_SDS.pdf entries');
check(substr_count($export, "AND alias_id IS NULL") === 3 && substr_count($export, 'AND sv.alias_id IS NULL') === 3
    && substr_count($worker, "AND alias_id IS NULL") === 2 && substr_count($worker, 'AND sv.alias_id IS NULL') === 2,
    'SDS Book / Bulk SDS Export list the products\' own sheets only (an alias sheet is no longer exported under the product code)');
check(str_contains($worker, "\$path   = \$exportDir . '/SDS_Export_' . (sds_language_tag(\$language) ?: 'EN') . \$suffix . '_' . \$timestamp . '.zip';")
    && str_contains($export, "\$exportName = 'SDS_Export_' . date('Y-m-d') . '.zip';") && str_contains($report, "'_' . (sds_language_tag(\$exportLang) ?: 'EN')"),
    'ZIP files keep their own names');
check(str_contains($src('src/Services/SDSPreviewResponse.php'), 'return sds_file_name('), 'previews: sds_file_name()');
$rmc = $src('src/Controllers/RawMaterialController.php');
check(str_contains($rmc, "filename=\"SDS_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', \$item['internal_code']) . '.pdf\"") && str_contains($rmc, "filename=\"SDS_' . \$codeSlug . '_' . \$suffix . '.pdf\""),
    'supplier (raw material) SDS downloads unchanged: vendor documents');
check(str_contains($src('src/Controllers/SdsArchiveController.php'), 'self::archiveEntryName((string) $v[\'pdf_path\'], (int) $v[\'version\'], (string) $v[\'language\'])'), 'SDS Archive entries unchanged (versioned)');
$pdf = $src('src/Services/PDFService.php');
check(str_contains($pdf, "\$base = self::versionedBaseName(\$stem, \$version, (string) \$meta['language']);") && str_contains($pdf, "return \$stem . '_v' . \$version . sds_language_suffix(\$lang);"), 'stored files keep {code}_v{n}[_ESP].pdf');
// Verifier (r18 hand fixes): an order's lines (and, in the OSHA modes, a
// customer's queue rows) are sent once per sheet, not once per code before
// the first hyphen: two products sharing that part are both sent. Owner,
// 2026-12-17: the key is the code without its pack size (pack extension list).
$k = static fn(string $item, int $svId): string => SDSAutoSendService::sendOnceKey($item, ['id' => $svId]);
check($k('Y1011-50', 7) === $k('Y1011-84', 7) && $k('UV49-8500-2G', 9) === $k('UV49-8500-3G', 9) && $k('R1055-50', 3) === $k('R1055-84', 3), 'pack sizes of one product share a key (sent once)');
check($k('B1876-50', 11) !== $k('B1876-80', 12), 'two products whose codes are the same without the pack size get different keys (both sent)');
check($k('UV49-8500-2G', 9) !== $k('UV49-9800-2G', 9) && $k('UV49-8500-2G', 9) === 'UV49-8500#9', 'two alias codes are two products: different keys even for one sheet id');
check($k('R1055', 7) !== $k('ACME', 7) && SDSAutoSendService::sendOnceKey('R1055-84', null) === 'R1055#0', 'the code without its pack size; no sheet = 0');
check(!str_contains($auto, '$alreadyInOrder') && !str_contains($auto, '$strippedName') && substr_count($auto, 'self::sendOnceKey(') === 4
    && substr_count($auto, "['send_keys'][\$sendKey] = true;") === 4,
    'shipment emails, catch-up, send for selected orders and the queue retry dedupe by sendOnceKey()');
$retryBody = $fnBody($auto, 'private function retryPendingQueue(');
check(str_contains($retryBody, "\$firstOrder = self::coveredByEarlierOrder(\$planned, \$customer, \$sendKey, \$orderKey);") && str_contains($retryBody, "\$unsentByKey[(string) \$orderItem['send_key']] = \$why;")
    && str_contains($retryBody, "foreach (\$order['ids_by_item'] ?? [] as \$sendKey => \$ids) {"),
    'queue retry: OSHA merge, sent marking and unsent reasons all keyed by the sheet');
$rows = $fnBody($queue, 'private function sendRows(');
check(str_contains($rows, '$sendKey = SDSAutoSendService::sendOnceKey($itemIdentifier, $sdsVersion);') && str_contains($rows, '$emailed[$sendKey] = true;')
    && str_contains($rows, "if (!\$onePerItem) {\n                \$sendKey .= '@' . (string) (\$item['shipment_date'] ?? '');")
    && !str_contains($rows, '$emailed[$stripped]') && strpos($rows, '$sendKey = SDSAutoSendService::sendOnceKey(') > strpos($rows, '$sdsVersion = $this->findPublishedSds('),
    'SDSs Not Sent (Send all, Send all ready): an OSHA row is covered only by an email of the same sheet');
// Verifier (r18 hand fixes): FG SDS Lookup links the alias group's newest
// sheet per language (as emails, the ZIP and the SDS page) and lists finished
// goods under the code their sheet prints.
$fgm = $src('src/Models/FinishedGood.php');
$laa = $fnBody($fgm, 'public static function lookupAllAliases(');
check(str_contains($fnBody($fgm, 'private static function aliasGroupSheets('), '\SDS\Services\AliasPublisher::latestPerLanguage(\SDS\Services\AliasPublisher::fromSourceRows($sheets, $source))')
    && str_contains($fnBody($fgm, 'private static function aliasGroupSheets('), "AND pdf_path IS NOT NULL AND pdf_path <> ''")
    && str_contains($laa, '$sheets     = self::aliasGroupSheets($groups, $db);') && !str_contains($laa, '$latestVersionJoin'),
    'Lookup alias rows: the group\'s newest sheet with a PDF (latestPerLanguage), not the representative alias\'s highest version');
check(str_contains($laa, "\$row['product_code']    = sds_pack_code((string) \$row['product_code']);"), 'Lookup finished-good rows: the code without its pack size (VX200-50 -> VX200, as its file name)');
// Verifier (r18 hand fixes): the SDS Creation Readiness Check page names a
// resale item by the code its sheet prints everywhere, base_code stays the key.
$rrm = $fnBody($src('src/Services/SDSReadinessService.php'), 'public static function reviewRawMaterial(');
check(str_contains($rrm, "\$printedCode = sds_pack_code((string) \$rm['internal_code']);") && str_contains($rrm, "'product_code' => \$printedCode,")
    && str_contains($rrm, "'printed_code'          => \$printedCode,") && str_contains($rrm, "'base_code'             => \$baseCode,"),
    'Readiness (resale): heading and printed_code use sds_pack_code(); base_code kept');
$rv = $src('src/Views/sds-review/index.php');
check(substr_count($rv, "\$review['resale_rm']['printed_code'] ?? \$review['resale_rm']['base_code']") === 3 && !str_contains($rv, "e(\$review['resale_rm']['base_code'])"),
    'Readiness view: "under code", the confirm and "Branded as" show the printed code');

$sdsOnly = [];
foreach (['src/Controllers/SDSController.php', 'src/Controllers/LookupController.php', 'src/Controllers/PrivateLabelController.php', 'src/Controllers/ReportController.php',
          'src/Controllers/ExportController.php', 'scripts/export-worker.php', 'src/Services/SDSAutoSendService.php', 'src/Controllers/SDSSendQueueController.php',
          'src/Services/SDSPreviewResponse.php', 'src/Services/SdsFileName.php'] as $rel) {
    if (preg_match("/'_SDS|'SDS_'|_draft|'_v' \\. /", $src($rel))) {
        $sdsOnly[] = $rel;
    }
}
check($sdsOnly === [], 'only sds_file_name() writes "_SDS", "_v{n}" or "_DRAFT" into a name people see', $sdsOnly);

// Owner, 2026-12-17 (pack extension list): a sheet that prints any other code than its alias group prints now is
// published again at the next send: UV49 on a UV49-8500 sheet (the old shared group), UV00 on a UV00-9500 sheet
// (published before 2026-12-15), R1055-84 on an old R1055 sheet. Case and spaces are ignored; blank is unknown.
$st = static fn (string $printed, string $current): bool => AliasPublisher::isStalePrintedCode($printed, $current);
check($st('UV49', 'UV49-8500') && $st('UV00', 'UV00-9500') && $st('R1055-84', 'R1055') && $st('UV00-9500', 'UV00') && $st(' UV49-9800 ', 'UV49-8500'),
    'stale: any other code (shorter, longer or different), compared without case after trimming');
check(!$st('UV00', 'UV00') && !$st('uv49-8500 ', ' UV49-8500') && !$st('', 'UV00') && !$st('UV00-9500', '') && !$st(' ', ' '),
    'not stale: the same code (case and spaces ignored), blanks (unknown)');
$ens = $fnBody($ap, 'public static function ensurePublished(');
check(strpos($ens, 'self::printsStaleCode($alias, $have, $db)') !== false
    && strpos($ens, 'self::printsStaleCode($alias, $have, $db)') < strpos($ens, 'self::publish($alias, $userId, $reason, $db);')
    && substr_count($ens, 'return $have;') >= 3 && str_contains($ens, "return count(\$fresh) === count(\$wanted) ? \$fresh : \$have;"),
    'ensurePublished(): a complete group whose sheet prints a stale code is published again; refused or incomplete, the existing sheet is returned');
check(str_contains($fnBody($ap, 'public static function printsStaleCode('), "JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.meta.product_code'))")
    && str_contains($fnBody($ap, 'public static function printsStaleCode('), 'self::isStalePrintedCode(')
    && str_contains($fnBody($ap, 'public static function printsStaleCode('), 'self::fileStemPrintsOtherCode('),
    'printsStaleCode() reads the printed code (meta.product_code), else the stored file name, and compares it with printedCode()');
check(str_contains($fnBody($ap, 'public static function printsStaleCode('), 'FROM sds_versions WHERE id IN ({$ph})') && !str_contains($fnBody($ap, 'public static function printsStaleCode('), '$newest'),
    'printsStaleCode(): every language\'s row counts (a bulk run stopped after English leaves the others at the older code)');
$pub = $fnBody($ap, 'public static function publish(');
check(str_contains($pub, '$description = self::printedDescription($alias, $db, $group);')
    && str_contains($fnBody($ap, 'public static function printedDescription('), "return (string) (\$group[0]['description'] ?? \$alias['description'] ?? '');")
    && str_contains($pub, 'SDSGenerator::createAliasVariant($data, $code, $description)') && !str_contains($pub, "(string) (\$alias['description'] ?? '')"),
    'publish(): the sheet prints the description of the group\'s first member by code (as bulk publish), whichever member triggered it');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
