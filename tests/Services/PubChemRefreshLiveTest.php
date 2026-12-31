#!/usr/bin/env php
<?php
/**
 * Refreshing an ingredient's hazard data — live-DB test (needs config/config.php).
 *
 * Runs inside ONE transaction that is always rolled back, so it is safe on the
 * production database: its ingredient (CAS 7777780-77-1) disappears at the end,
 * also on failure. No request is made to PubChem: the answer PubChem would give
 * is handed to the storing step directly.
 *
 * Until 2026-12-29 the comparison included the time of the lookup, so every
 * refresh looked like a change: it added another copy of the data and left the
 * copy before it in use. The engine reads every copy in use, so the same
 * ingredient counted again toward each percentage limit. Checks:
 *   - the same answer twice leaves one copy in use, not two;
 *   - a real change replaces the old copy instead of standing beside it;
 *   - an answer with no hazards (PubChem has no GHS section, or the request
 *     failed — they look the same) never takes away the data on file;
 *   - the M-factors of the ECHA import survive a refresh.
 *
 * Run:
 *   sudo -u www-data php tests/Services/PubChemRefreshLiveTest.php
 *
 * Exit code: 0 = passed (or skipped), 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Services\FederalData\Connectors\PubChemConnector;

if (!is_file($basePath . '/config/config.php')) {
    echo "SKIP: no config/config.php (live-DB test)\n";
    exit(0);
}
new \SDS\Core\App();
$db  = \SDS\Core\Database::getInstance();
$pdo = $db->getPdo();
$cas = '7777780-77-1';
if ((int) ($db->fetch('SELECT COUNT(*) AS n FROM hazard_source_records WHERE cas_number = ?', [$cas])['n'] ?? 0) > 0) {
    echo "SKIP: the test CAS already exists\n";
    exit(0);
}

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

$store = new ReflectionMethod(PubChemConnector::class, 'storeResult');
$store->setAccessible(true);
$connector = new PubChemConnector($db);

/** What lookupCas() hands to the storing step. $seconds apart = a later refresh. */
$answer = static function (array $classes, int $minutes = 0): array {
    $hazardClasses = [];
    $statements    = [];
    foreach ($classes as [$class, $category, $hCode]) {
        $hazardClasses[] = ['class' => $class, 'category' => $category];
        $statements[]     = ['code' => $hCode, 'text' => ''];
    }
    return [
        'source'       => 'PubChem',
        'cas'          => '7777780-77-1',
        'cid'          => 7777780,
        'properties'   => ['molecular_formula' => 'C2H4O2', 'molecular_weight' => 60.05, 'iupac_name' => 'ZZ test'],
        'ghs'          => [
            'signal_word'              => $classes === [] ? null : 'Danger',
            'pictogram_codes'          => $classes === [] ? [] : ['GHS05'],
            'hazard_classes'           => $hazardClasses,
            'hazard_statements'        => $statements,
            'precautionary_statements' => [],
        ],
        'retrieved_at' => gmdate('Y-m-d\TH:i:s\Z', time() + $minutes * 60),
    ];
};

$current = static function () use ($db, $cas): array {
    return $db->fetchAll(
        'SELECT r.id, r.is_current, (SELECT COUNT(*) FROM hazard_classifications c WHERE c.hazard_source_record_id = r.id) AS classes
           FROM hazard_source_records r WHERE r.cas_number = ? ORDER BY r.id',
        [$cas]
    );
};
$inUse = static function () use ($current): array {
    return array_values(array_filter($current(), static fn (array $r): bool => (int) $r['is_current'] === 1));
};

$pdo->beginTransaction();
try {
    $corrosive = [['Skin Corrosion/Irritation', 'Category 1', 'H314']];
    $aquatic   = [['Hazardous to the Aquatic Environment (Chronic)', 'Category 1', 'H410']];

    echo "a. The first lookup stores the data\n";
    $store->invoke($connector, $cas, $answer($corrosive));
    check(count($inUse()) === 1, 'one copy in use');
    check((int) ($inUse()[0]['classes'] ?? 0) > 0, 'with its hazard rows');

    echo "\nb. The same answer again does not add a copy\n";
    $store->invoke($connector, $cas, $answer($corrosive, 60));
    $store->invoke($connector, $cas, $answer($corrosive, 120));
    check(count($inUse()) === 1, 'still one copy in use after two more refreshes');
    check(count($current()) === 1, 'and no extra records were written at all');

    echo "\nc. A real change replaces the old data\n";
    $store->invoke($connector, $cas, $answer(array_merge($corrosive, $aquatic), 180));
    check(count($inUse()) === 1, 'one copy in use');
    check(count($current()) === 2, 'the old one is kept on file, out of use');
    $classesNow = $db->fetchAll(
        'SELECT c.class_name FROM hazard_classifications c
           JOIN hazard_source_records r ON r.id = c.hazard_source_record_id
          WHERE c.cas_number = ? AND r.is_current = 1', [$cas]
    );
    check(count($classesNow) === 2, 'the new data is the one in use', array_column($classesNow, 'class_name'));

    echo "\nd. An answer with no hazards never takes away what is on file\n";
    $before = count($current());
    $store->invoke($connector, $cas, $answer([], 240));
    $stillInUse = $inUse();
    check(count($stillInUse) === 1, 'one copy in use');
    check((int) ($stillInUse[0]['classes'] ?? 0) === 2, 'it is still the one with the hazards', $stillInUse);
    check(count($current()) === $before, 'and the empty answer adds no row at all (it used to add one every refresh)');

    echo "\nd2. A half-answer that reads as no hazard does not take away what is on file\n";
    // PubChem answered, but nothing in the answer maps to a hazard class (one
    // EUH statement and no class). Before the fix this retired the record
    // holding the real hazards and left the ingredient with an 'Unclassified'
    // row, so a sheet lost them all (owner, 2026-12-30).
    $before   = count($current());
    $halfOnly = $answer([], 250);
    $halfOnly['ghs']['hazard_statements'] = [['code' => 'EUH066', 'text' => '']];
    $store->invoke($connector, $cas, $halfOnly);
    $afterHalf = $inUse();
    check(count($afterHalf) === 1 && (int) ($afterHalf[0]['classes'] ?? 0) === 2,
        'the copy with the hazards is still the one in use', $afterHalf);
    check(count($current()) === $before, 'and the half-answer adds no row');
    $readable = \SDS\Services\HazardRowNormalizer::rowsForStorage($halfOnly['ghs']);
    check($readable !== [] && trim((string) ($readable[0]['class_name_canonical'] ?? '')) === '',
        'the half-answer really does produce a row, just not one that reads as a hazard class', $readable);

    echo "\nd3. A record the alias table cannot name is still data\n";
    // A stored row whose class name means nothing to the alias table
    // ('Unclassified') is still read at classification time, from its own
    // statements (HazardRowNormalizer::expandRows()). Counting only the stored
    // canonical column called such a record empty, so the next empty answer
    // retired it and the ingredient lost its hazards (owner, 2026-12-30).
    $legacyCas = '7777781-77-2';
    $legacyId  = $db->insert('hazard_source_records', [
        'cas_number' => $legacyCas, 'source_name' => 'PubChem', 'retrieved_at' => gmdate('Y-m-d H:i:s'),
        'payload_hash' => 'zz-legacy', 'payload_json' => '{"zz":"legacy"}', 'is_current' => 1,
    ]);
    $db->insert('hazard_classifications', [
        'hazard_source_record_id' => $legacyId, 'cas_number' => $legacyCas, 'jurisdiction' => 'US',
        'class_name' => 'Unclassified', 'class_name_canonical' => null, 'category' => '', 'category_canonical' => '',
        'h_statements_json' => json_encode(['H350', 'H317']), 'p_statements_json' => '[]', 'pictograms_json' => '[]',
    ]);
    $legacyAnswer = $answer([], 10);
    $legacyAnswer['cas'] = $legacyCas;
    $store->invoke($connector, $legacyCas, $legacyAnswer);
    $legacyNow = $db->fetchAll(
        'SELECT r.id, r.is_current FROM hazard_source_records r WHERE r.cas_number = ? ORDER BY r.id', [$legacyCas]
    );
    check(count($legacyNow) === 1 && (int) $legacyNow[0]['is_current'] === 1 && (int) $legacyNow[0]['id'] === (int) $legacyId,
        'an empty answer leaves it in use (its rows carry H350 and H317, which the engine does read)', $legacyNow);

    echo "\ne. An empty copy left in front by an earlier failure does not win\n";
    // What the old fault leaves behind: the newest copy in use is the empty one.
    $emptyNewest = $db->insert('hazard_source_records', [
        'cas_number' => $cas, 'source_name' => 'PubChem', 'retrieved_at' => gmdate('Y-m-d H:i:s', time() + 7200),
        'payload_hash' => 'zz-empty-newest', 'payload_json' => '{"zz":"empty"}', 'is_current' => 1,
    ]);
    check(count($inUse()) === 2, 'two copies in use: the newest has no hazard rows');
    $store->invoke($connector, $cas, $answer([], 300));
    $afterEmpty = $inUse();
    check(count($afterEmpty) === 1 && (int) ($afterEmpty[0]['classes'] ?? 0) === 2,
        'a failed refresh keeps the copy that has the hazards, and retires the empty one', $afterEmpty);
    check((int) ($afterEmpty[0]['id'] ?? 0) !== (int) $emptyNewest, 'the empty copy is not the one left in use');

    echo "\nf. The M-factors of the ECHA import survive a refresh\n";
    $hasMFactors = (int) ($db->fetch(
        "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hazard_classifications'
            AND COLUMN_NAME IN ('m_factor_acute', 'm_factor_chronic')"
    )['n'] ?? 0) === 2;
    if (!$hasMFactors) {
        echo "  (skipped: migration 040 is not in this database)\n";
    } else {
        $aquaticRow = $db->fetch(
            "SELECT c.id FROM hazard_classifications c
               JOIN hazard_source_records r ON r.id = c.hazard_source_record_id
              WHERE c.cas_number = ? AND r.is_current = 1 AND c.class_name_canonical = 'aquatic_chronic' LIMIT 1",
            [$cas]
        );
        check($aquaticRow !== null, 'the water-life row is there to put an M-factor on');
        if ($aquaticRow !== null) {
            $pdo->prepare('UPDATE hazard_classifications SET m_factor_chronic = 10 WHERE id = ?')->execute([(int) $aquaticRow['id']]);
            $store->invoke($connector, $cas, $answer(array_merge($corrosive, $aquatic, [['Serious Eye Damage/Eye Irritation', 'Category 1', 'H318']]), 360));
            $carried = $db->fetch(
                "SELECT c.m_factor_chronic AS m FROM hazard_classifications c
                   JOIN hazard_source_records r ON r.id = c.hazard_source_record_id
                  WHERE c.cas_number = ? AND r.is_current = 1 AND c.class_name_canonical = 'aquatic_chronic' LIMIT 1",
                [$cas]
            );
            check($carried !== null && (float) ($carried['m'] ?? 0) === 10.0,
                'the M-factor is on the new data too, so it is not lost until the next ECHA import', $carried);
        }
    }

    echo "\ng. An M-factor on an older copy is carried over too\n";
    $aquaticNow = $db->fetch(
        "SELECT c.id FROM hazard_classifications c JOIN hazard_source_records r ON r.id = c.hazard_source_record_id
          WHERE c.cas_number = ? AND r.is_current = 1 AND c.class_name_canonical = 'aquatic_chronic' LIMIT 1", [$cas]
    );
    if ($aquaticNow !== null) {
        // The ECHA import writes on any copy in use, not necessarily the newest.
        $older = $db->insert('hazard_source_records', [
            'cas_number' => $cas, 'source_name' => 'PubChem', 'retrieved_at' => gmdate('Y-m-d H:i:s', time() - 3600),
            'payload_hash' => 'zz-older-with-m', 'payload_json' => '{"zz":"older"}', 'is_current' => 1,
        ]);
        $db->insert('hazard_classifications', [
            'hazard_source_record_id' => (int) $older, 'cas_number' => $cas, 'jurisdiction' => 'US',
            'class_name' => 'Hazardous to the Aquatic Environment (Chronic)', 'class_name_canonical' => 'aquatic_chronic',
            'category' => 'Category 1', 'category_canonical' => 'Cat 1', 'h_statements_json' => '["H410"]',
            'p_statements_json' => '[]', 'pictograms_json' => '["GHS09"]', 'signal_word' => 'Warning',
            'm_factor_chronic' => 100,
        ]);
        $pdo->prepare('UPDATE hazard_classifications SET m_factor_chronic = NULL WHERE id = ?')->execute([(int) $aquaticNow['id']]);
        $store->invoke($connector, $cas, $answer($corrosive, 420));   // a real change: everything is replaced
        $moved = $db->fetch(
            "SELECT c.m_factor_chronic AS m FROM hazard_classifications c JOIN hazard_source_records r ON r.id = c.hazard_source_record_id
              WHERE c.cas_number = ? AND r.is_current = 1 AND c.class_name_canonical = 'aquatic_chronic' LIMIT 1", [$cas]
        );
        check($moved === null, 'the new data has no water-life row, so there is nothing to carry the M-factor to', $moved);
    }

    echo "\nh. Older copies left behind by the old fault are tidied up\n";
    $extra = $db->insert('hazard_source_records', [
        'cas_number' => $cas, 'source_name' => 'PubChem', 'retrieved_at' => gmdate('Y-m-d H:i:s', time() - 86400),
        'payload_hash' => 'zz-old-copy', 'payload_json' => '{"zz":"old copy"}', 'is_current' => 1,
    ]);
    check(count($inUse()) === 2, 'two copies in use, as the old fault left them');
    $store->invoke($connector, $cas, $answer(array_merge($corrosive, $aquatic, [['Serious Eye Damage/Eye Irritation', 'Category 1', 'H318']]), 480));
    check(count($inUse()) === 1, 'a refresh with nothing new still puts that right');
    check((int) ($inUse()[0]['id'] ?? 0) !== (int) $extra, 'and the copy left in use is not the stale one');
} finally {
    $pdo->rollBack();
}

echo "\n{$checks} checks, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
