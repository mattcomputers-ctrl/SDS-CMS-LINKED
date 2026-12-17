-- ============================================================
-- Migration 073: Prop 65 Lookup result cache (2026-12-16)
--
-- The Prop 65 Lookup page (/prop65-lookup) and the Prop 65 shipping report
-- show, per item, every Prop 65 chemical its raw materials list and whether
-- its SDS prints the Prop 65 warning for it. The SDS column is worked out
-- with the SDS code itself (SDSGenerator::computeBase /
-- computeBaseForResaleRawMaterial), a fraction of a second per item, too
-- slow for a CAS that is in thousands of items. This table keeps the result
-- per chemistry source:
--   source_key  'fg:<finished_goods.id>' (a finished good, its aliases and
--               its private label items) or 'rm:<raw_materials.id>' (a
--               resale item);
--   signature   sha1 of every input of the result (formula tree and lines,
--               each raw material's row, constituents and Prop 65 entries,
--               updated_at stamps, CAS determinations, the prop65_list rows
--               involved, the Prop 65 settings, the code of the SDS classes).
-- Prop65TraceService recomputes a row whose signature no longer matches
-- before it shows anything, so the page always equals a fresh computation.
-- cron/prop65-lookup-warm.php keeps it warm (hourly). It is only a cache:
-- emptying it is always safe.
--
-- Additive: a new table, nothing else changes. Re-runnable.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `prop65_trace_cache` (
    `source_key`  VARCHAR(40)  NOT NULL COMMENT 'fg:<finished_goods.id> or rm:<raw_materials.id> (resale item)',
    `signature`   CHAR(40)     NOT NULL COMMENT 'sha1 of every input of the result; a different signature = stale',
    `result_json` MEDIUMTEXT   NOT NULL COMMENT 'Prop65TraceService result: chemicals, raw materials, SDS column',
    `computed_at` DATETIME     NOT NULL COMMENT 'UTC',
    `compute_ms`  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'time the SDS computation took',
    PRIMARY KEY (`source_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('073_prop65_trace_cache');
