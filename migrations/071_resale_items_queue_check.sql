-- ============================================================
-- Migration 071: resale items flag + "SDSs Not Sent" check (2026-12-14)
--
-- 1. raw_materials.is_resale: the raw material is a CMS Resale GL item
--    (owner, 2026-12-14). The hourly CMS sync sets it, in step with CMS, on
--    the row the import keeps per resale product (lowest id for the
--    pack-stripped base). Bulk publish treats every flagged raw material as
--    a resale candidate, so it creates the item's first resale SDS once the
--    resale rules let it publish (reviewed, with a composition), not only
--    for items an alias points at or that already have a resale SDS.
--    Nothing is flagged here: the first sync after this migration does it.
-- 2. sds_send_queue.check_status / check_reasons / checked_at: the result of
--    the last "Re-check" on the SDSs Not Sent page (and of the hourly
--    auto-send): ready to send, not ready, held, or a customer the automatic
--    send skips, with the reasons (JSON list).
--
-- Nothing is bumped. Re-runnable: INFORMATION_SCHEMA + PREPARE guard
-- (045/046 pattern).
-- ============================================================

SET NAMES utf8mb4;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'raw_materials' AND COLUMN_NAME = 'is_resale');
SET @sql = IF(@has = 0,
    'ALTER TABLE `raw_materials` ADD COLUMN `is_resale` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''CMS Resale GL item (071)'', ADD INDEX `idx_rm_is_resale` (`is_resale`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_queue' AND COLUMN_NAME = 'check_status');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_send_queue` ADD COLUMN `check_status` VARCHAR(20) NULL COMMENT ''ready / not_ready / held / customer (071)'', ADD COLUMN `check_reasons` TEXT NULL COMMENT ''JSON list (071)'', ADD COLUMN `checked_at` DATETIME NULL COMMENT ''UTC (071)''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('071_resale_items_queue_check');
