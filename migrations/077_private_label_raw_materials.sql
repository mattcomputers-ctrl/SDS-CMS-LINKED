-- ============================================================
-- Migration 077: private label items made from a raw material (2026-12-21)
--
-- Owner, 2026-12-21: "When adding a private label sds item under a
-- manufacturer, in the finished good dropdown - I also need to be able to
-- select raw materials. Change the label to product to be more correct."
-- and "Every raw material - there are items like oils that we sell as is."
-- and "I only want to have generated SDSs for raw materials possible for
-- aliases or private label SDSs. I'd never sell it under the base raw
-- material code."
--
-- a. private_label_items: one row = "manufacturer M sells product P under
--    identity I"; P is a finished good (finished_good_id) or a raw material
--    (raw_material_id), exactly one of the two (CHECK chk_pli_one_base). A
--    raw-material item's documents are built directly from the raw
--    material's data; it has no base sheet, and no SDS is written under the
--    raw material's own code for it (nothing here touches sds_versions).
-- b. identity_key gains 'rm:<raw_material_id>' before the 'fg:' fallback:
--    fg:5 and rm:5 never clash, and CONCAT('fg:', NULL) can never put a NULL
--    key (no uniqueness) on a raw-material item. Existing rows keep their key
--    (raw_material_id is NULL on all of them). The STORED column is dropped
--    and added again with its UNIQUE index in the same ALTER as the new
--    column, so there is no moment without the uniqueness (MODIFY of an
--    indexed generated column is not relied on).
-- c. private_label_sds: raw_material_id (copied from the item at publish),
--    finished_good_id nullable; exactly one is set (application invariant,
--    as 042 on sds_versions: the only writer is PrivateLabelPublisher::
--    publishOne). source_fg_version keeps its meaning (the finished good's
--    base SDS version); it is NULL on a raw-material row (no base sheet).
--
-- private_label_sds holds a JSON snapshot per row, so it is altered online
-- (measured on MariaDB 10.11.19, 0 rows copied): NOT NULL -> NULL on
-- finished_good_id needs one table rebuild, which MariaDB does in place
-- (ALGORITHM=INPLACE, LOCK=NONE: reads and writes go on; it needs free
-- disk space about the size of the table) together with the new column
-- and its index. The foreign key is then added without a copy, which
-- MariaDB only allows with foreign_key_checks off: that is done only when
-- no row names a raw material that does not exist (always so right after
-- the rebuild: the new column is all NULL); otherwise the key is added
-- with the checks on and a bad row fails the migration. With the checks
-- on, adding the key copies the table and blocks writes. No ALGORITHM or
-- LOCK clause is written: MariaDB takes the lightest one it supports (the
-- above), and a server that cannot do it in place copies the table
-- instead of failing the migration. private_label_items is small: one
-- ALTER does all of it (a table copy, atomic: all or nothing).
--
-- Order: private_label_sds first, private_label_items last. update.sh
-- copies the code before it migrates, and the code names raw_material_id
-- (in joins, filters and inserts on either table) only once BOTH tables
-- have it (PrivateLabelItem::hasRawMaterialColumn()). So while the
-- private_label_sds rebuild runs, or after a run that stops part-way,
-- every page keeps its pre-077 queries and raw materials are not offered.
--
-- DDL only: no row changes, nothing becomes stale. Every ALTER is guarded
-- (INFORMATION_SCHEMA + PREPARE/EXECUTE, as 051/074): re-runnable after a
-- partial run.
-- ============================================================

SET NAMES utf8mb4;

-- 1a. private_label_sds: raw_material_id and its index; finished_good_id
--     nullable; source_fg_version re-described. One online rebuild (in place).
--     First, before private_label_items (see Order in the header).
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_sds' AND COLUMN_NAME = 'raw_material_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `private_label_sds`
        MODIFY COLUMN `finished_good_id` INT UNSIGNED NULL
            COMMENT ''Base finished good; NULL when raw_material_id is set (exactly one: PrivateLabelPublisher::publishOne)'',
        ADD COLUMN `raw_material_id` INT UNSIGNED NULL
            COMMENT ''Base raw material: document built from its data, no base sheet (migration 077); NULL for a finished good''
            AFTER `finished_good_id`,
        MODIFY COLUMN `source_fg_version` INT NULL
            COMMENT ''Base finished-good sds_versions.version this document was derived from; NULL = unknown (legacy), or a raw-material document (raw_material_id set: no base sheet)'',
        ADD INDEX `idx_plsds_rm` (`raw_material_id`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 1b. Backstop: the column exists but its index does not (in place, no copy).
SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_sds' AND INDEX_NAME = 'idx_plsds_rm');
SET @sql = IF(@idx_exists = 0,
    'ALTER TABLE `private_label_sds` ADD INDEX `idx_plsds_rm` (`raw_material_id`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 1c. Its foreign key (RESTRICT, the default: written without ON DELETE,
--     because MariaDB stores an explicit RESTRICT added with the checks off
--     as NO ACTION; the two behave the same in InnoDB). Checks off (no copy)
--     only for this statement and only when no row names a missing raw
--     material.
SET @fk_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_sds'
      AND CONSTRAINT_NAME = 'fk_plsds_rm' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @orphans = (SELECT COUNT(*) FROM `private_label_sds` p
    LEFT JOIN `raw_materials` r ON r.`id` = p.`raw_material_id`
    WHERE p.`raw_material_id` IS NOT NULL AND r.`id` IS NULL);
SET @fkc_saved = @@SESSION.foreign_key_checks;
SET SESSION foreign_key_checks = IF(@fk_exists = 0 AND @orphans = 0, 0, @fkc_saved);
SET @sql = IF(@fk_exists = 0,
    IF(@orphans = 0,
       'ALTER TABLE `private_label_sds`
            ADD CONSTRAINT `fk_plsds_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`)',
       'ALTER TABLE `private_label_sds`
            ADD CONSTRAINT `fk_plsds_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`) ON DELETE RESTRICT'),
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET SESSION foreign_key_checks = @fkc_saved;

-- 2. private_label_items, in one ALTER: finished_good_id nullable;
--    raw_material_id with its index and FK; identity_key rebuilt with the
--    rm: branch and its UNIQUE index; CHECK chk_pli_one_base.
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'raw_material_id');
SET @key_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'identity_key');
SET @uq_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND INDEX_NAME = 'uq_pli_mfg_identity');
SET @identity_key_def = 'ADD COLUMN `identity_key` VARCHAR(120) GENERATED ALWAYS AS (
            CASE WHEN `custom_code`     IS NOT NULL THEN CONCAT(''code:'',  `custom_code`)
                 WHEN `alias_id`        IS NOT NULL THEN CONCAT(''alias:'', `alias_id`)
                 WHEN `raw_material_id` IS NOT NULL THEN CONCAT(''rm:'',    `raw_material_id`)
                 ELSE                                    CONCAT(''fg:'',    `finished_good_id`)
            END) STORED
            COMMENT ''DB-enforced uniqueness per manufacturer: one base item per finished good (fg:N) or raw material (rm:N), one per shared alias, one per custom code''
            AFTER `custom_description`,
        ADD UNIQUE INDEX `uq_pli_mfg_identity` (`manufacturer_id`, `identity_key`)';
SET @sql = IF(@col_exists = 0,
    CONCAT('ALTER TABLE `private_label_items`
        MODIFY COLUMN `finished_good_id` INT UNSIGNED NULL
            COMMENT ''Base product when it is a finished good; NULL when raw_material_id is set (exactly one, chk_pli_one_base)'',
        ADD COLUMN `raw_material_id` INT UNSIGNED NULL
            COMMENT ''Base product when it is a raw material: documents built from its data, no SDS under its own code (migration 077)''
            AFTER `finished_good_id`,
        ADD INDEX `idx_pli_rm_active` (`raw_material_id`, `is_active`, `auto_republish`),
        ADD CONSTRAINT `fk_pli_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`) ON DELETE RESTRICT, ',
        IF(@uq_exists > 0, 'DROP INDEX `uq_pli_mfg_identity`, ', ''),
        IF(@key_exists > 0, 'DROP COLUMN `identity_key`, ', ''),
        @identity_key_def, ',
        ADD CONSTRAINT `chk_pli_one_base` CHECK ((`finished_good_id` IS NULL) <> (`raw_material_id` IS NULL))'),
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 3. Backstops (a database where raw_material_id exists without the rest):
--    identity_key without the rm: branch, or missing -> rebuilt with its
--    UNIQUE index in one ALTER ...
SET @key_rm = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'identity_key'
      AND GENERATION_EXPRESSION LIKE '%rm:%');
SET @key_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'identity_key');
SET @uq_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND INDEX_NAME = 'uq_pli_mfg_identity');
SET @sql = IF(@key_rm = 0,
    CONCAT('ALTER TABLE `private_label_items` ',
        IF(@uq_exists > 0, 'DROP INDEX `uq_pli_mfg_identity`, ', ''),
        IF(@key_exists > 0, 'DROP COLUMN `identity_key`, ', ''),
        @identity_key_def),
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--    ... its UNIQUE index missing -> added ...
SET @uq_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND INDEX_NAME = 'uq_pli_mfg_identity');
SET @sql = IF(@uq_exists = 0,
    'ALTER TABLE `private_label_items` ADD UNIQUE INDEX `uq_pli_mfg_identity` (`manufacturer_id`, `identity_key`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

--    ... the raw_material_id index, foreign key or CHECK missing -> added.
SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND INDEX_NAME = 'idx_pli_rm_active');
SET @sql = IF(@idx_exists = 0,
    'ALTER TABLE `private_label_items` ADD INDEX `idx_pli_rm_active` (`raw_material_id`, `is_active`, `auto_republish`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items'
      AND CONSTRAINT_NAME = 'fk_pli_rm' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @sql = IF(@fk_exists = 0,
    'ALTER TABLE `private_label_items`
        ADD CONSTRAINT `fk_pli_rm` FOREIGN KEY (`raw_material_id`) REFERENCES `raw_materials`(`id`) ON DELETE RESTRICT',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @chk_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND CONSTRAINT_NAME = 'chk_pli_one_base');
SET @sql = IF(@chk_exists = 0,
    'ALTER TABLE `private_label_items`
        ADD CONSTRAINT `chk_pli_one_base` CHECK ((`finished_good_id` IS NULL) <> (`raw_material_id` IS NULL))',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Informational for the deployer: expected 0 and 1.
SELECT
    (SELECT COUNT(*) FROM `private_label_items` WHERE `finished_good_id` IS NULL AND `raw_material_id` IS NULL)
        AS private_label_items_without_base,
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_label_items' AND COLUMN_NAME = 'identity_key'
        AND GENERATION_EXPRESSION LIKE '%rm:%') AS identity_key_has_rm_branch;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('077_private_label_raw_materials');
