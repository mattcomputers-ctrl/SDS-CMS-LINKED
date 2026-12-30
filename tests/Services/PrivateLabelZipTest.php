#!/usr/bin/env php
<?php
/**
 * Private label "Download all SDSs (.zip)" (owner, 2026-12-21) — DB-free.
 *
 * "From /private-label I can click on a manufacturer and then have the
 * option to download every SDS for that manufacturer in all languages as a
 * .zip file." The manufacturer page gets a button; the ZIP holds the latest
 * published PDF of every active item in every language (the PDFs the
 * page's language columns link to), each named as its single download.
 * Owner, 2026-12-30: "give me a dropdown to select downloading just one
 * language if I just want one language."
 *
 * Checks:
 *   a. PrivateLabelZip::entries() with a fake database: active items only,
 *      latest version per language, drafts and missing files left out,
 *      the printed manufacturer, the frozen code, _2 for a clash, order;
 *      one language only: the same PDFs under the same names
 *   b. PrivateLabelZip::zipName(), with and without a language
 *   c. PrivateLabelZip::write(): the ZIP holds the PDFs under those names
 *      (needs the PHP zip extension; skipped without it)
 *   d. wiring: route, read permission, button, language dropdown, audit, session lock
 *
 * Run: php tests/Services/PrivateLabelZipTest.php
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Core\Database;
use SDS\Services\PrivateLabelZip;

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

// A throw-away base path holding the stored PDFs.
$tmpBase = sys_get_temp_dir() . '/plzip_' . getmypid();
@mkdir($tmpBase . '/public/generated-pdfs', 0777, true);
$ref = new ReflectionClass(\SDS\Core\App::class);
$bp  = $ref->getProperty('basePath');
$bp->setAccessible(true);
$bp->setValue(null, $tmpBase);
$cfg = $ref->getProperty('config');
$cfg->setAccessible(true);
$cfg->setValue(null, ['paths' => [], 'sds' => ['supported_languages' => ['en', 'es', 'fr', 'de'], 'default_language' => 'en']]);

$pdf = static function (string $file, string $body) use ($tmpBase): string {
    file_put_contents($tmpBase . '/public/generated-pdfs/' . $file, "%PDF-1.7\n" . $body . "\n%%EOF\n");
    return 'public/generated-pdfs/' . $file;
};
$snap = static fn(string $mfg): string => json_encode(['sections' => [1 => ['manufacturer_name' => $mfg]]]);

/** Answers the queries PrivateLabelItem::forManufacturer(), latestByItem() and PrivateLabelZip send. */
final class ZipFakeDb extends Database
{
    public array $log = [];

    /** @param list<array> $items private_label_items rows @param list<array> $pl private_label_sds rows */
    public function __construct(public array $items, public array $pl)
    {
        // no connection
    }

    public function fetch(string $sql, array $params = []): ?array
    {
        $this->log[] = $sql;
        if (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
            return ['x' => 1];
        }
        if (str_contains($sql, 'pl.snapshot_json') && str_contains($sql, 'WHERE pl.id = ?')) {
            foreach ($this->pl as $r) {
                if ((int) $r['id'] === (int) $params[0]) {
                    return [
                        'product_code'    => $r['product_code'],
                        'snapshot_json'   => $r['snapshot_json'],
                        'alias_code'      => null,
                        'fg_product_code' => $r['fg_product_code'],
                    ];
                }
            }
            return null;
        }
        throw new \RuntimeException('unexpected fetch: ' . $sql);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->log[] = $sql;
        if (str_contains($sql, 'FROM private_label_items i')) {
            $activeOnly = str_contains($sql, 'i.is_active = 1');
            return array_values(array_filter(
                $this->items,
                static fn(array $i): bool => (int) $i['manufacturer_id'] === (int) $params[0] && (!$activeOnly || (int) $i['is_active'] === 1)
            ));
        }
        if (str_contains($sql, 'MAX(version) AS max_ver')) {
            $max = [];
            foreach ($this->pl as $r) {
                if (in_array((int) $r['item_id'], array_map('intval', $params), true)) {
                    $k       = $r['item_id'] . '|' . $r['language'];
                    $max[$k] = max($max[$k] ?? 0, (int) $r['version']);
                }
            }
            $out = array_values(array_filter($this->pl, static fn(array $r): bool => ($max[$r['item_id'] . '|' . $r['language']] ?? -1) === (int) $r['version']));
            usort($out, static fn(array $a, array $b): int => [$a['item_id'], $a['language'], -$a['id']] <=> [$b['item_id'], $b['language'], -$b['id']]);
            return $out;
        }
        throw new \RuntimeException('unexpected fetchAll: ' . $sql);
    }
}

$row = static fn(int $id, int $item, string $lang, int $v, string $status, ?string $path, ?string $code, string $fg, ?string $snapshot): array => [
    'id' => $id, 'item_id' => $item, 'language' => $lang, 'version' => $v, 'status' => $status, 'pdf_path' => $path,
    'product_code' => $code, 'fg_product_code' => $fg, 'snapshot_json' => $snapshot,
    'published_at' => '2026-12-01 10:00:00', 'created_at' => '2026-12-01 10:00:00', 'source_fg_version' => 1,
    'product_description' => 'x', 'published_by' => 1,
];

$db = new ZipFakeDb(
    [
        // forManufacturer() order: the page's order (custom code, alias base, FG code)
        ['id' => 11, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 1],
        ['id' => 12, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 2],
        ['id' => 13, 'manufacturer_id' => 7, 'is_active' => 0, 'finished_good_id' => 3],   // retired
        ['id' => 14, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 4],   // never published
        ['id' => 15, 'manufacturer_id' => 7, 'is_active' => 1, 'finished_good_id' => 5],   // clashes with item 11
        ['id' => 21, 'manufacturer_id' => 8, 'is_active' => 1, 'finished_good_id' => 1],   // another manufacturer
    ],
    [
        // item 11: en v1 + v2, es v2, fr v2 missing on disk, de v2 a draft
        $row(101, 11, 'en', 1, 'published', $pdf('a_en_v1.pdf', 'A en v1'), 'ACME-100', 'R1234', $snap('Acme Inks, Inc.')),
        $row(102, 11, 'en', 2, 'published', $pdf('a_en_v2.pdf', 'A en v2'), 'ACME-100', 'R1234', $snap('Acme Inks, Inc.')),
        $row(103, 11, 'es', 2, 'published', $pdf('a_es_v2.pdf', 'A es v2'), 'ACME-100', 'R1234', $snap('Acme Inks, Inc.')),
        $row(104, 11, 'fr', 2, 'published', 'public/generated-pdfs/gone.pdf', 'ACME-100', 'R1234', $snap('Acme Inks, Inc.')),
        $row(105, 11, 'de', 2, 'draft', $pdf('a_de_v2.pdf', 'A de draft'), 'ACME-100', 'R1234', $snap('Acme Inks, Inc.')),
        // item 12: legacy row (no frozen code, no snapshot) -> FG code, live name
        $row(111, 12, 'de', 1, 'published', $pdf('b_de_v1.pdf', 'B de v1'), null, 'E6391', null),
        $row(112, 12, 'en', 1, 'published', $pdf('b_en_v1.pdf', 'B en v1'), null, 'E6391', null),
        // retired item 13
        $row(121, 13, 'en', 1, 'published', $pdf('c_en_v1.pdf', 'C en v1'), 'OLD-1', 'R9', $snap('Acme Inks, Inc.')),
        // item 15: prints the same code as item 11 (different case)
        $row(131, 15, 'en', 1, 'published', $pdf('d_en_v1.pdf', 'D en v1'), 'acme-100', 'R5', $snap('Acme Inks, Inc.')),
        // manufacturer 8
        $row(141, 21, 'en', 1, 'published', $pdf('e_en_v1.pdf', 'E en v1'), 'OTHER', 'R1234', $snap('Other Co')),
    ]
);
$inst = new ReflectionProperty(Database::class, 'instance');
$inst->setAccessible(true);
$inst->setValue(null, $db);

echo "a. entries()\n";
$entries = PrivateLabelZip::entries($db, 7, 'Acme Inks', ['en', 'es', 'fr', 'de']);
$ids     = array_map(static fn(array $e): int => $e['id'], $entries);
$names   = array_map(static fn(array $e): string => $e['name'], $entries);
check($ids === [102, 103, 112, 111, 131], 'latest published PDF per item and language, page order then en/es/fr/de; retired, draft, missing file, never published and other manufacturers left out', $ids);
check($names === ['Acme_Inks_Inc_ACME-100_SDS.pdf', 'Acme_Inks_Inc_ACME-100_ESP_SDS.pdf', 'Acme_Inks_E6391_SDS.pdf', 'Acme_Inks_E6391_DEU_SDS.pdf', 'Acme_Inks_Inc_acme-100_2_SDS.pdf'],
    'names as the single downloads: printed manufacturer (live name without a snapshot), frozen code (else FG code), language tag, no version; a clash gets _2', $names);
check($entries[0]['path'] === $tmpBase . '/public/generated-pdfs/a_en_v2.pdf', 'path: base path + stored pdf_path (as download())', $entries[0]['path']);
$perLang = [];
foreach (['en' => [102, 112, 131], 'es' => [103], 'fr' => [], 'de' => [111]] as $one => $wantIds) {
    $only    = PrivateLabelZip::entries($db, 7, 'Acme Inks', [$one]);
    $gotIds  = array_map(static fn(array $e): int => $e['id'], $only);
    $perLang = array_merge($perLang, $only);
    check($gotIds === $wantIds, "one language ({$one}): only its PDFs", $gotIds);
}
$byId = static function (array $list): array {
    usort($list, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
    return $list;
};
check($byId($perLang) === $byId($entries), 'the one-language ZIPs together hold the same PDFs, under the same names, as the ZIP with every language');
check(PrivateLabelZip::entries($db, 99, 'Nobody', ['en']) === [], 'a manufacturer with no items: no entries');
$db->pl = array_values(array_filter($db->pl, static fn(array $r): bool => (int) $r['item_id'] !== 21));
check(PrivateLabelZip::entries($db, 8, 'Other Co', ['en', 'es']) === [], 'items but nothing published: no entries');

echo "\nb. zipName()\n";
check(PrivateLabelZip::zipName('Acme Inks, Inc.', 7, '2026-12-21') === 'Acme_Inks_Inc_SDS_2026-12-21.zip', 'Acme_Inks_Inc_SDS_2026-12-21.zip');
check(PrivateLabelZip::zipName('Société Générale', 3, '2026-12-21') === 'Societe_Generale_SDS_2026-12-21.zip', 'accents simplified');
check(PrivateLabelZip::zipName('***', 3, '2026-12-21') === 'Manufacturer_3_SDS_2026-12-21.zip', 'no letters left: Manufacturer_{id}');
foreach (['en' => 'EN', 'es' => 'ESP', 'fr' => 'FRA', 'de' => 'DEU'] as $one => $tag) {
    $got = PrivateLabelZip::zipName('Acme Inks, Inc.', 7, '2026-12-21', $one);
    check($got === "Acme_Inks_Inc_{$tag}_SDS_2026-12-21.zip", "one language ({$one}): Acme_Inks_Inc_{$tag}_SDS_2026-12-21.zip", $got);
}

echo "\nc. write()\n";
if (!class_exists(\ZipArchive::class)) {
    echo "  SKIP no PHP zip extension here\n";
} else {
    $zipPath = $tmpBase . '/out.zip';
    $n       = PrivateLabelZip::write($entries, $zipPath);
    $zip     = new \ZipArchive();
    $opened  = $zip->open($zipPath) === true;
    $inZip   = [];
    for ($i = 0; $opened && $i < $zip->numFiles; $i++) {
        $inZip[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    if ($opened) {
        $zip->close();
    }
    check($n === 5 && array_keys($inZip) === $names, 'the ZIP holds the 5 PDFs under those names', array_keys($inZip));
    check(($inZip['Acme_Inks_Inc_ACME-100_SDS.pdf'] ?? '') === file_get_contents($tmpBase . '/public/generated-pdfs/a_en_v2.pdf'), 'each entry is the stored PDF, byte for byte (en v2, not v1)');
    $threw = false;
    try {
        PrivateLabelZip::write([['path' => $tmpBase . '/nope.pdf', 'name' => 'x.pdf']], $tmpBase . '/bad.zip');
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    check($threw, 'a PDF that cannot be read stops the ZIP with an error');
}

echo "\nd. wiring\n";
$src  = static fn(string $f): string => str_replace("\r\n", "\n", (string) file_get_contents($basePath . $f));
$app  = $src('/src/Core/App.php');
$ctl  = $src('/src/Controllers/PrivateLabelController.php');
$view = $src('/src/Views/private-label/manufacturer.php');
check(str_contains($app, "\$router->get('/private-label/manufacturer/{id}/download-all',    'PrivateLabelController@downloadAll');"), 'GET /private-label/manufacturer/{id}/download-all route');
$start = strpos($ctl, 'public function downloadAll(');
$body  = $start === false ? '' : substr($ctl, $start, (int) strpos($ctl, "\n    }\n", $start) - $start);
check(str_contains($body, '$this->requireRead();'), 'private label read permission (as the single downloads)');
check(str_contains($body, "AuditService::log('manufacturer', (string) \$mid, 'private_label_zip_download'"), 'audited per download');
check(str_contains($body, 'session_write_close()') && strpos($body, 'session_write_close()') < strpos($body, 'readfile($tmp)'), 'the session lock is released before the ZIP is sent');
check(str_contains($body, '@unlink($tmp);') && str_contains($body, "'No published ' . \$langName . 'private label SDSs for '"), 'temp file removed; nothing published: a message (naming the language picked), no empty ZIP');
check(str_contains($view, 'action="/private-label/manufacturer/<?= $mid ?>/download-all"') && str_contains($view, 'Download all SDSs (.zip'), 'button on the manufacturer page');
check(str_contains($view, '<select name="lang"') && str_contains($view, '<option value="">All languages ('), 'language dropdown next to it; every language unless another is picked');
$guard = strpos($body, '!in_array($lang, $languages, true)');
check($guard !== false && $guard < (int) strpos($body, 'PrivateLabelZip::entries('), 'a language that is not configured: a message, no ZIP');
check(str_contains($body, "\$lang === '' ? \$languages : [\$lang]"), 'the picked language only, else every configured one');
check(str_contains($body, "date('Y-m-d'), \$lang)") && str_contains($body, "'language'     => \$lang === '' ? 'all' : \$lang,"), 'the language is in the ZIP name and in the audit entry');

// clean up
foreach (glob($tmpBase . '/public/generated-pdfs/*') ?: [] as $f) {
    @unlink($f);
}
@unlink($tmpBase . '/out.zip');
@unlink($tmpBase . '/bad.zip');
@rmdir($tmpBase . '/public/generated-pdfs');
@rmdir($tmpBase . '/public');
@rmdir($tmpBase);

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
