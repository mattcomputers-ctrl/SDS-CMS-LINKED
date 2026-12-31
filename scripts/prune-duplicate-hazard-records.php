#!/usr/bin/env php
<?php
/**
 * Ingredient hazard data that is on file more than once (owner, 2026-12-29).
 *
 * A fault in the PubChem refresh (fixed in PubChemConnector on 2026-12-29) put
 * the time of the lookup inside what it compared, so every refresh looked like
 * a change: it added another copy of the ingredient's data and left the copy
 * before it in use. The engine reads every copy that is in use, so the same
 * ingredient counted again toward each percentage limit and products came out
 * MORE hazardous than they are.
 *
 * This takes the older copies out of use (is_current = 0). Nothing is deleted,
 * so it can be undone, and the M-factors of the ECHA import are kept: the copy
 * that is kept is the newest one that still has hazard rows, and any M-factor
 * only an older copy has is copied onto it.
 *
 * It CHANGES what new SDSs say for the products using those ingredients: a
 * hazard that only the double counting reached goes away. Run
 * scripts/hazard-limits-report.php first — it marks every product that uses
 * such an ingredient — and republish those products afterwards.
 *
 * Usage:
 *   php scripts/prune-duplicate-hazard-records.php              (shows what it would do)
 *   php scripts/prune-duplicate-hazard-records.php --apply
 *   php scripts/prune-duplicate-hazard-records.php --source=PubChem --apply
 *
 * Exit codes: 0 = ran, 1 = could not start.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__);
require_once $basePath . '/vendor/autoload.php';

new \SDS\Core\App();

use SDS\Core\Database;

$options = ['apply' => false, 'source' => null, 'quiet' => false];
foreach (array_slice($argv ?? [], 1) as $argument) {
    if ($argument === '--apply' || $argument === '--quiet') {
        $options[substr($argument, 2)] = true;
        continue;
    }
    if (preg_match('/^--source=(.+)$/', $argument, $m) === 1) {
        $options['source'] = $m[1];
        continue;
    }
    fwrite(STDERR, "Unknown option: {$argument}\n");
    exit(1);
}
$apply = (bool) $options['apply'];
$say   = static function (string $line) use ($options): void {
    if (!$options['quiet']) {
        echo $line . "\n";
    }
};

$db  = Database::getInstance();
$pdo = $db->getPdo();

$where = $options['source'] !== null ? ' AND source_name = ?' : '';
$args  = $options['source'] !== null ? [$options['source']] : [];

$groups = $db->fetchAll(
    'SELECT cas_number, source_name, COUNT(*) AS copies FROM hazard_source_records
      WHERE is_current = 1' . $where . '
      GROUP BY cas_number, source_name HAVING copies > 1
      ORDER BY copies DESC, cas_number',
    $args
);

if ($groups === []) {
    $say('No ingredient has its hazard data on file more than once. Nothing to do.');
    exit(0);
}

$say(sprintf('%s%d ingredients have their hazard data on file more than once.', $apply ? '' : 'Showing what would change. ', count($groups)));
$say('');

$hasMFactors = (int) ($db->fetch(
    "SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hazard_classifications'
        AND COLUMN_NAME IN ('m_factor_acute', 'm_factor_chronic')"
)['n'] ?? 0) === 2;

$retired  = 0;
$moved    = 0;
/**
 * How many rows of one record read as a hazard class, the way HazardEngine
 * reads them: the stored canonical name, else a class name the alias table
 * knows, else a class one of the row's own statements names
 * (HazardRowNormalizer::expandRows() rescues the last case at read time).
 */
$readableClasses = static function (int $recordId) use ($db): int {
    $n = 0;
    foreach ($db->fetchAll(
        'SELECT class_name, class_name_canonical, h_statements_json FROM hazard_classifications WHERE hazard_source_record_id = ?',
        [$recordId]
    ) as $row) {
        if (trim((string) ($row['class_name_canonical'] ?? '')) !== ''
            || \SDS\Services\HazardClassAliases::normalize((string) ($row['class_name'] ?? '')) !== null) {
            $n++;
            continue;
        }
        $codes = json_decode((string) ($row['h_statements_json'] ?? '[]'), true);
        foreach (is_array($codes) ? $codes : [] as $code) {
            $code = is_array($code) ? (string) ($code['code'] ?? '') : (string) $code;
            if (trim($code) !== '' && \SDS\Services\HazardRowNormalizer::canonicalsForCode('h_codes', trim($code)) !== []) {
                $n++;
                break;
            }
        }
    }
    return $n;
};

$kept     = 0;
$skipped  = 0;
$stranded = 0;

if ($apply) {
    $pdo->beginTransaction();
}
try {
    foreach ($groups as $group) {
        $cas    = (string) $group['cas_number'];
        $source = (string) $group['source_name'];
        $copies = $db->fetchAll(
            'SELECT r.id, r.retrieved_at,
                    (SELECT COUNT(*) FROM exposure_limits e WHERE e.hazard_source_record_id = r.id) AS limits,
                    (SELECT COUNT(DISTINCT c.cas_number) FROM hazard_classifications c WHERE c.hazard_source_record_id = r.id) AS ingredients
               FROM hazard_source_records r
              WHERE r.cas_number = ? AND r.source_name = ? AND r.is_current = 1
              ORDER BY r.retrieved_at DESC, r.id DESC',
            [$cas, $source]
        );

        // How much each copy carries, counted the way the ENGINE reads it: a
        // row whose class name the alias table does not know is still read
        // from its own statements, so counting the stored canonical column
        // alone called such a copy empty and let a newer empty one win
        // (owner, 2026-12-30).
        foreach ($copies as $i => $copy) {
            $copies[$i]['classes'] = $readableClasses((int) $copy['id']);
        }

        // The ECHA M-factor import writes ONE record per run and hangs the rows
        // of every ingredient in that CSV off it (scripts/import-echa-m-factors.php),
        // stamped with the first ingredient that needed it. Taking such a record
        // out of use would take every other ingredient's M-factor with it, so
        // these are left alone and reported.
        $shared = array_values(array_filter($copies, static fn (array $c): bool => (int) $c['ingredients'] > 1));
        if ($shared !== []) {
            $skipped++;
            $say(sprintf('  %-14s %-10s %d copies -> LEFT ALONE: %d of them hold rows for several ingredients',
                $cas, $source, count($copies), count($shared)));
            continue;
        }

        // Keep the newest copy that still carries something a sheet can use:
        // a hazard class the engine can read, or an exposure limit. A copy
        // holding only a row the normaliser could not place ('Unclassified')
        // carries no hazard, so it must not win over one that does (owner,
        // 2026-12-30). If no copy carries anything, keep the newest (the
        // ingredient simply has nothing on file).
        $keep = null;
        foreach ($copies as $copy) {
            if ((int) $copy['classes'] > 0 || (int) $copy['limits'] > 0) {
                $keep = $copy;
                break;
            }
        }
        $keep ??= $copies[0];
        $kept++;

        $retireIds = [];
        foreach ($copies as $copy) {
            if ((int) $copy['id'] !== (int) $keep['id']) {
                $retireIds[] = (int) $copy['id'];
            }
        }

        $say(sprintf('  %-14s %-10s %d copies -> keeping the one from %s (%d hazard rows, %d exposure limits)',
            $cas, $source, count($copies), (string) $keep['retrieved_at'], (int) $keep['classes'], (int) $keep['limits']));

        // M-factors the ECHA import wrote on a copy being taken out of use.
        if ($hasMFactors && $retireIds !== []) {
            $in = implode(',', array_fill(0, count($retireIds), '?'));
            foreach ($db->fetchAll(
                "SELECT class_name_canonical, category_canonical, MAX(m_factor_acute) AS m_factor_acute, MAX(m_factor_chronic) AS m_factor_chronic
                   FROM hazard_classifications
                  WHERE hazard_source_record_id IN ({$in})
                    AND (m_factor_acute IS NOT NULL OR m_factor_chronic IS NOT NULL)
                  GROUP BY class_name_canonical, category_canonical",
                $retireIds
            ) as $row) {
                foreach (['m_factor_acute', 'm_factor_chronic'] as $column) {
                    if (($row[$column] ?? null) === null || $row[$column] === '') {
                        continue;
                    }
                    $target = $db->fetch(
                        "SELECT id, {$column} AS value FROM hazard_classifications
                          WHERE hazard_source_record_id = ? AND class_name_canonical = ? AND category_canonical = ? LIMIT 1",
                        [(int) $keep['id'], (string) $row['class_name_canonical'], (string) $row['category_canonical']]
                    );
                    if ($target !== null && ($target['value'] ?? null) !== null) {
                        continue;   // the copy being kept has its own value
                    }
                    if ($target === null) {
                        // Nothing to put it on: the copy being kept has no row
                        // for that class. Say so — the M-factor goes out of use
                        // until the ECHA import is run again.
                        $say(sprintf('      [note] %s %s: %s %s cannot be carried over (the copy being kept has no such row); re-run the ECHA import',
                            (string) $row['class_name_canonical'], (string) $row['category_canonical'], $column, (string) $row[$column]));
                        $stranded++;
                        continue;
                    }
                    $say(sprintf('      %s %s: %s %s carried over',
                        (string) $row['class_name_canonical'], (string) $row['category_canonical'], $column, (string) $row[$column]));
                    if ($apply) {
                        $pdo->prepare("UPDATE hazard_classifications SET {$column} = ? WHERE id = ?")
                            ->execute([$row[$column], (int) $target['id']]);
                    }
                    $moved++;
                }
            }
        }

        if ($retireIds !== []) {
            $retired += count($retireIds);
            if ($apply) {
                $in = implode(',', array_fill(0, count($retireIds), '?'));
                $db->query("UPDATE hazard_source_records SET is_current = 0 WHERE id IN ({$in})", $retireIds);
            }
        }
    }
    if ($apply) {
        $pdo->commit();
    }
} catch (\Throwable $e) {
    if ($apply && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Stopped, nothing was changed: ' . $e->getMessage() . "\n");
    exit(1);
}

$say('');
$say(sprintf('Ingredients:             %d', $kept));
$say(sprintf('Copies taken out of use: %d', $retired));
$say(sprintf('M-factors carried over:  %d', $moved));
if ($stranded > 0) {
    $say(sprintf('M-factors with nowhere to go: %d (re-run scripts/import-echa-m-factors.php)', $stranded));
}
if ($skipped > 0) {
    $say(sprintf('Left alone (one record, several ingredients): %d', $skipped));
}
$say('');
if ($apply) {
    $say('Done. Nothing was deleted: an older copy can be put back by setting is_current = 1 on it.');
    $say('New SDSs of the products using these ingredients can now come out differently.');
    $say('Run scripts/hazard-limits-report.php to see which products, then republish them.');
} else {
    $say('Nothing was changed. Add --apply to do it.');
}

exit(0);
