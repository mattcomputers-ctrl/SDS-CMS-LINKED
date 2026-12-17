-- ============================================================
-- Migration 074: pack extension list and alias groups (2026-12-17)
--
-- Owner: "If a product was sent to a customer in multiple different packs,
-- they should only get one SDS because the package doesn't change the SDS's
-- content. If the same item was sent under multiple different aliases, each
-- alias should be treated as a different product. Make sure that the pack
-- extensions are not showing up on the SDSs."
--
-- 1. settings 'sds.pack_extensions': the pack sizes a product code or alias
--    can end in, one per line (Admin > Settings, "Pack extensions";
--    PackExtensions::DEFAULT). A code that ends in one has it left off the
--    SDS and its file names: UV49-9800-50 prints UV49-9800.
--    Seeded only when missing (INSERT IGNORE).
-- 2. aliases.customer_code_base: the alias code without its pack size
--    (PackExtensions::strip(customer_code)). An alias group, the aliases
--    that share one SDS, is the same internal_code_base and the same
--    customer_code_base: the pack sizes of one alias code. It used to be the
--    code before the first hyphen, so UV49-8500-* and UV49-9800-* (both
--    2UG0188) shared one sheet that printed UV49.
--    Kept current by the CMS sync (CMSImportService::importAliases()), by
--    Admin > Settings when the list changes, and by
--    scripts/refresh-alias-code-bases.php, which update.sh runs after the
--    migrations (the PHP rule is the one that counts).
-- 3. The backfill below is PackExtensions::strip() with the default list in
--    SQL: every list entry the code ends in is cut (case ignored); the code
--    is kept whole when nothing would be left. The pattern is
--    PackExtensions::sqlPattern(PackExtensions::DEFAULT). It fills only
--    aliases whose customer_code_base is still blank, so running the file
--    again never puts the default list back over a list saved on Admin >
--    Settings. After running it again by hand, run
--    scripts/refresh-alias-code-bases.php (or wait for the next CMS sync,
--    which writes the column for every alias).
--
-- Additive: one column, one index, one settings row. Re-runnable.
-- ============================================================

SET NAMES utf8mb4;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND COLUMN_NAME = 'customer_code_base');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `aliases`
        ADD COLUMN `customer_code_base` VARCHAR(100) NOT NULL DEFAULT ''''
            COMMENT ''Customer code without its pack size (pack extension list, PackExtensions::strip); alias group = internal_code_base + customer_code_base''
            AFTER `customer_code`',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aliases' AND INDEX_NAME = 'idx_alias_group');
SET @sql = IF(@idx_exists = 0,
    'ALTER TABLE `aliases` ADD INDEX `idx_alias_group` (`internal_code_base`, `customer_code_base`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- PackExtensions::sqlPattern(PackExtensions::DEFAULT); the collation of the
-- column, so REGEXP_REPLACE() does not mix collations.
SET @pack_re = _utf8mb4'(?i)(?:-(?:5GNR|5GWR|SEM6|30GF|55GF|01QE|S52|S82|S21|55M|S40|1GT|55F|S20|5GR|30F|55P|5GL|5GP|50|3G|84|2G|10|54|82|41|80|1G|5G|12|20|23|53|85|83|40|ST|22|21|11|13|51|81))+$' COLLATE utf8mb4_unicode_ci;

UPDATE `aliases`
   SET `customer_code_base` = IF(REGEXP_REPLACE(TRIM(`customer_code`), @pack_re, '') = '',
                                 TRIM(`customer_code`),
                                 REGEXP_REPLACE(TRIM(`customer_code`), @pack_re, ''))
 WHERE `customer_code_base` = '';

INSERT IGNORE INTO `settings` (`key`, `value`) VALUES (
    'sds.pack_extensions',
    CONCAT_WS(CHAR(10 USING utf8mb4),
        '-50', '-3G', '-84', '-2G', '-10', '-54', '-82', '-41', '-80', '-1G', '-S52', '-S82', '-5G', '-5GNR', '-S21',
        '-55M', '-S40', '-12', '-20', '-1GT', '-23', '-53', '-85', '-55F', '-S20', '-83', '-40', '-ST', '-5GWR', '-22',
        '-SEM6', '-21', '-5GR', '-30F', '-11', '-13', '-55P', '-5GL', '-5GP', '-30GF', '-55GF', '-51', '-81', '-01QE')
);

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('074_alias_code_base');
