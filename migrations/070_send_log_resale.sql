-- ============================================================
-- Migration 070: the SDS send log records resale items (2026-12-14)
--
-- Owner, 2026-12-14: auto-send and the SDS send queue now email resale
-- items' SDSs (raw materials sold as-is: the resale SDS published under the
-- raw material, or an alias sheet of it). A resale item has no finished
-- good, so sds_send_log.finished_good_id becomes optional and the new
-- raw_material_id says which resale item was sent. Before this migration
-- runs, a resale send is logged with finished_good_id 0, so the log write
-- (and the "already sent" check, which is keyed on the item code) still
-- works; the customer's send history then shows the item code only.
--
-- DDL only: nothing is bumped. Re-runnable: INFORMATION_SCHEMA + PREPARE
-- guard (045/046 pattern).
-- ============================================================

SET NAMES utf8mb4;

SET @nullable = (SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_log' AND COLUMN_NAME = 'finished_good_id');
SET @sql = IF(@nullable = 'NO',
    'ALTER TABLE `sds_send_log` MODIFY COLUMN `finished_good_id` INT UNSIGNED NULL',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_log' AND COLUMN_NAME = 'raw_material_id');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_send_log` ADD COLUMN `raw_material_id` INT UNSIGNED NULL COMMENT ''Resale item sent (070)'' AFTER `finished_good_id`, ADD INDEX `idx_ssl_rm` (`raw_material_id`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('070_send_log_resale');
