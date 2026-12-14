-- ============================================================
-- Migration 072: sds_versions indexes for "latest published sheet" lookups
-- (2026-12-14)
--
-- Almost every query on sds_versions filters on alias_id (IS NULL or = ?),
-- language, status = 'published' and is_deleted = 0 and wants the highest
-- version or latest published_at. No index held those columns together, so
-- each query walked the clustered index over the whole history (664k rows,
-- tens of GB on the live server, about 47k more per Publish All): the bulk
-- publish planner the dashboard runs at login, the FG SDS Lookup (3-7 passes
-- per page), SDS Update Required and the publish worker. These indexes
-- answer them from the index alone.
--
-- Online: ALGORITHM=INPLACE, LOCK=NONE keeps the table readable and
-- writable while the index builds (it reads the table once; minutes on a
-- large history). Run outside a bulk publish if you can. Nothing is bumped.
-- Re-runnable: INFORMATION_SCHEMA + PREPARE guard (045/046 pattern).
-- ============================================================

SET NAMES utf8mb4;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_versions' AND INDEX_NAME = 'idx_sv_alias_cur');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_versions` ADD INDEX `idx_sv_alias_cur` (`alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`), ALGORITHM=INPLACE, LOCK=NONE',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_versions' AND INDEX_NAME = 'idx_sv_fg_cur');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_versions` ADD INDEX `idx_sv_fg_cur` (`finished_good_id`, `alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`), ALGORITHM=INPLACE, LOCK=NONE',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_versions' AND INDEX_NAME = 'idx_sv_rm_cur');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_versions` ADD INDEX `idx_sv_rm_cur` (`raw_material_id`, `alias_id`, `language`, `status`, `is_deleted`, `version`, `published_at`), ALGORITHM=INPLACE, LOCK=NONE',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

ANALYZE TABLE `sds_versions`;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('072_sds_versions_lookup_indexes');
