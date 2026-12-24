-- ============================================================
-- Migration 079: private label GHS labels, archived label templates (2026-12-24)
--
-- Owner, 2026-12-23: "I also need the ability to make private label GHS
-- labels that contain Private label Item Code and Description on the GHS
-- label", "Have a separate space on the private label for their product code
-- and description", and "We're going to be using OL835 so archive the other
-- templates so they don't appear as options to general users. I'd like the
-- ability to bring these templates back to life if needed later."
--
-- 1. label_templates.archived_at: NULL = offered on GHS Labels; a date =
--    archived (Label Templates > Archive / Restore). No template is archived
--    here.
-- 2. OL835 gets the 'private_label_item' field: the customer's item code and
--    description, printed on private label labels only. It goes in the strip
--    under the Prop 65 warning (82% to 100% of the height), which is empty on
--    the stock layout; our own labels use that space for the statements and
--    the Prop 65 warning (LabelPDFService::fillLabelHeight()). Only when the template has no such field and no field
--    reaches into that strip: a layout changed in the editor is never
--    printed over (GHS Labels then says to add the field on Label Templates).
--
-- Re-runnable: the column is guarded, the field is added once.
-- ============================================================

SET NAMES utf8mb4;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'label_templates' AND COLUMN_NAME = 'archived_at');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE `label_templates`
        ADD COLUMN `archived_at` DATETIME NULL DEFAULT NULL
            COMMENT ''NULL = offered on GHS Labels; a date = archived (kept, not offered)''
            AFTER `is_default`',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE `label_templates`
SET `field_layout` = JSON_MERGE_PATCH(
    `field_layout`,
    '{"private_label_item": {"x": 0, "y": 82, "width": 100, "height": 18, "font_size": 10}}'
)
WHERE `name` = 'OL835'
  AND JSON_EXTRACT(`field_layout`, '$.private_label_item') IS NULL
  AND GREATEST(
        COALESCE(JSON_VALUE(`field_layout`, '$.lot_item_code.y')            + JSON_VALUE(`field_layout`, '$.lot_item_code.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.net_weight.y')               + JSON_VALUE(`field_layout`, '$.net_weight.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.signal_word.y')              + JSON_VALUE(`field_layout`, '$.signal_word.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.pictograms.y')               + JSON_VALUE(`field_layout`, '$.pictograms.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.statements.y')               + JSON_VALUE(`field_layout`, '$.statements.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.hazard_statements.y')        + JSON_VALUE(`field_layout`, '$.hazard_statements.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.precautionary_statements.y') + JSON_VALUE(`field_layout`, '$.precautionary_statements.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.prop65_warning.y')           + JSON_VALUE(`field_layout`, '$.prop65_warning.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.supplier_info.y')            + JSON_VALUE(`field_layout`, '$.supplier_info.height'), 0),
        COALESCE(JSON_VALUE(`field_layout`, '$.color_block.y')              + JSON_VALUE(`field_layout`, '$.color_block.height'), 0)
      ) <= 82;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('079_label_private_label_archive');
