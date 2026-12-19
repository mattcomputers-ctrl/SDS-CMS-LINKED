-- ============================================================
-- Migration 076: Mexico / South America labels (Spanish) - lists (2026-12-18)
--
-- Owner: "I also need to make GHS compliant labels that will meet the needs
-- of our south american customers. There should be a check box for
-- Mexico/South America." The Spanish OL835 label prints, besides the GHS
-- elements in Spanish:
--   PRODUCTO: <product type>          (label_product_types)
--   IMPORTADOR: <importer and address> (label_importers)
--   HECHO EN: EUA, CLAVE DEL PRODUCTO, LOTE, FECHA DE FABRICACION,
--   CONTENIDO EN KGS (from the GHS Labels page).
--
-- The two lists are picked from on the GHS Labels page (Mexico / South
-- America box, OL835 only) and kept on GHS Labels > Manage lists
-- (/labels/es-lists): add and remove, admins and users with full access to
-- Label Templates, each change audited.
--
--   label_importers      name, and the address as printed: one line per
--                        printed line (a phone number may go on a line).
--   label_product_types  the PRODUCTO text, e.g. TINTAS PARA LITOGRAFIA.
--                        Seeded with TINTAS PARA LITOGRAFÍA (owner). Names
--                        are unique (case and accents ignored, as the
--                        collation compares them).
--
-- Additive: two new tables, one seeded row. Nothing else changes; the
-- English labels print as before. Re-runnable: CREATE TABLE IF NOT EXISTS,
-- INSERT IGNORE.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `label_importers` (
    `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name`        VARCHAR(200)  NOT NULL COMMENT 'Importer name as printed after IMPORTADOR:',
    `address`     VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'Address as printed, one line per printed line',
    `created_by`  INT UNSIGNED NULL,
    `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `label_product_types` (
    `id`          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name`        VARCHAR(200)  NOT NULL COMMENT 'Printed after PRODUCTO:',
    `created_by`  INT UNSIGNED NULL,
    `created_at`  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC',
    UNIQUE KEY `uq_label_product_types_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `label_product_types` (`name`) VALUES ('TINTAS PARA LITOGRAFÍA');

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('076_spanish_label_lists');
