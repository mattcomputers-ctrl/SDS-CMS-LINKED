-- ============================================================
-- Migration 068: sds_send_log.language holds a language list (2026-12-14)
--
-- A send log row records every language attached to the email as a comma
-- list ("en,es,fr"). The column was VARCHAR(5), so a customer with three or
-- four SDS languages ("de,en,es,fr" = 11 characters) made the log insert
-- fail under strict SQL mode AFTER the email had gone out: the shipment was
-- then queued as failed and sent again. Shipment emails have logged the
-- customer's languages this way since migration 032 (per-customer SDS
-- languages); the SDS send queue does
-- too from 2026-12-14 (it used to send English only). 50 characters matches
-- customers.sds_languages.
--
-- DDL only: nothing is bumped. Re-runnable: INFORMATION_SCHEMA + PREPARE
-- guard (045/046 pattern); it only widens a column that is shorter.
-- ============================================================

SET NAMES utf8mb4;

SET @len = (SELECT CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_log' AND COLUMN_NAME = 'language');
SET @sql = IF(@len IS NOT NULL AND @len < 50,
    'ALTER TABLE `sds_send_log` MODIFY COLUMN `language` VARCHAR(50) NOT NULL DEFAULT ''en''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('068_send_log_language_list');
