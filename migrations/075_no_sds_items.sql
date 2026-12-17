-- ============================================================
-- Migration 075: "No SDS required" items list (2026-12-17)
--
-- Owner: "Packaging items like 5LBPT and 3.5GP do not have/need SDSs. So,
-- have a way to mark items as SDS not needed items. They should then be
-- ignored in the SDS not sent page and on reports."
--
-- Shipped items that are not raw materials (pails, lids, drums, fees,
-- shipping charges) can now be marked "No SDS required" too. A raw material
-- keeps its own flag (raw_materials.sds_not_required, migration 064); any
-- other shipped code goes on this list. Marked from the SDSs Not Sent page
-- (the "No SDS required" button on a row) or on its own page, SDSs Not Sent
-- > No SDS required items. Never set automatically.
--
--   item_code  the code as entered (or as shipped, from a queue row);
--   item_key   what the mark covers: the code before its first hyphen,
--              trimmed, upper case (RawMaterial::baseKey()), so 5LBPT
--              covers 5LBPT-50; "3.5GP LID" is its own key. One row per key.
--              A key that is a finished good with a current formula is
--              ignored when read (NoSdsItems::listKeys()), as for the flag.
--
-- Additive: a new table, nothing else changes, nothing is marked.
-- Re-runnable: CREATE TABLE IF NOT EXISTS.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `no_sds_items` (
    `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `item_code`   VARCHAR(100) NOT NULL COMMENT 'Code as entered or as shipped',
    `item_key`    VARCHAR(100) NOT NULL COMMENT 'RawMaterial::baseKey(): code before the first hyphen, trimmed, upper case',
    `description` VARCHAR(500) NULL COMMENT 'Item description from the shipment, when known',
    `note`        VARCHAR(255) NULL,
    `created_by`  INT UNSIGNED NULL,
    `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC',
    UNIQUE KEY `uq_no_sds_items_key` (`item_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('075_no_sds_items');
