-- ============================================================
-- Migration 069: SDS notification emails (owner, 2026-12-14)
--
-- 1. Two per-user flags, ticked on Admin > Users > Edit:
--    users.notify_sds_not_sent  "SDS Not Sent Notification": emailed when a
--        shipped item's SDS could not be sent automatically, with the reason
--        (which raw material, CAS or component), and the 2am list of every
--        shipment still unsent.
--    users.notify_missing_info  "Missing information notification": the 2am
--        (America/Chicago) list of pending CAS determinations, TSCA and STOT
--        reviews and raw materials that stop a product from being published.
--    Users who had the old hidden users.is_regulatory flag (migration 031,
--    SQL only, used by the "N shipment(s) need SDS attention" email this
--    replaces) get notify_sds_not_sent ticked when the column is added.
-- 2. sds_send_queue.notified_reason / notified_at / notified_keys: what was
--    last emailed for a pending row. A row is emailed once, and again only
--    when its reason changes (the queue reason, or a new raw material, CAS,
--    component or rule in the explanation). Rows already pending when the
--    column is added count as notified (the 2am list still shows them), so
--    the first run does not email the whole backlog.
-- 3. sds_publish_failures: the latest bulk publish failure per sheet code and
--    language (Section 14, missing hazard data, ...), kept so the SDS Not
--    Sent email can say why a product has no published SDS. One row per
--    code + language, replaced on each failure, so the table never grows past
--    the number of products.
--
-- Nothing is bumped. Re-runnable: INFORMATION_SCHEMA + PREPARE guard
-- (045/046 pattern); the one-time copies run only when their column is new.
-- ============================================================

SET NAMES utf8mb4;

-- 1. users.notify_sds_not_sent (+ copy of is_regulatory, first time only)
SET @had = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'notify_sds_not_sent');
SET @sql = IF(@had = 0,
    'ALTER TABLE `users` ADD COLUMN `notify_sds_not_sent` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''SDS Not Sent Notification email (069)''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @reg = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_regulatory');
SET @sql = IF(@had = 0 AND @reg = 1,
    'UPDATE `users` SET `notify_sds_not_sent` = 1 WHERE `is_regulatory` = 1',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 1b. users.notify_missing_info
SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'notify_missing_info');
SET @sql = IF(@has = 0,
    'ALTER TABLE `users` ADD COLUMN `notify_missing_info` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''Missing information notification, daily 2am (069)''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. sds_send_queue.notified_reason / notified_at (+ backlog counted as notified)
SET @had = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_queue' AND COLUMN_NAME = 'notified_reason');
SET @sql = IF(@had = 0,
    'ALTER TABLE `sds_send_queue` ADD COLUMN `notified_reason` VARCHAR(500) NULL COMMENT ''Reason last emailed in the SDS Not Sent notification (069)'', ADD COLUMN `notified_at` DATETIME NULL COMMENT ''UTC (069)''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(@had = 0,
    'UPDATE `sds_send_queue` SET `notified_reason` = `reason`, `notified_at` = UTC_TIMESTAMP() WHERE `status` = ''pending''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2b. sds_send_queue.notified_keys: short keys of the reasons last emailed
-- (raw material, CAS, component, rule), so a new blocker inside the same
-- queue reason is emailed again; a fixed one is not.
SET @has = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sds_send_queue' AND COLUMN_NAME = 'notified_keys');
SET @sql = IF(@has = 0,
    'ALTER TABLE `sds_send_queue` ADD COLUMN `notified_keys` VARCHAR(500) NULL COMMENT ''Keys of the reasons last emailed (069)''',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. sds_publish_failures
CREATE TABLE IF NOT EXISTS `sds_publish_failures` (
    `id`         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `item_code`  VARCHAR(100) NOT NULL COMMENT 'Code printed on the sheet: product, alias, resale or private-label code',
    `language`   VARCHAR(20)  NOT NULL,
    `message`    TEXT         NOT NULL,
    `job_id`     INT UNSIGNED NULL,
    `failed_at`  DATETIME     NOT NULL COMMENT 'UTC',
    UNIQUE KEY `uq_spf_code_lang` (`item_code`, `language`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('069_notifications');
