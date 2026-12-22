-- ============================================================
-- Migration 078: Global hazard rules (2026-12-22)
--
-- Owner: "Give me a way to set up global hazards - add this H code (and
-- associated P codes) if none of these H codes are listed. Allow for multiple
-- lines of global logic like this. Then allow for an exemption list for each
-- global H code rule. ... Making it robust and able to be automated. Make it
-- easy to use too." and "Also allow for the ability to only apply a Hazard
-- rule to certain things. So 'Only apply to items with a description
-- containing Ink'."
--
-- global_hazard_rules: one row per rule (Regulatory Data > Global Hazard
--   Rules). Applied, in sort_order, to every finished good's SDS when it is
--   generated (SDSGenerator, after combustible dust), and so to its alias and
--   private label SDSs and its labels. Never to resale or raw-material
--   private label documents. A rule replaces a less severe classification
--   of the same kind (eye H314 > H318 > H319 > H320, skin H314 > H315 >
--   H316; owner decision D4). Conditions are JSON:
--   [[{"field":"code|description","op":"contains|starts_with|ends_with|equals","value":"..."}, ...AND], ...OR]
-- global_hazard_rule_state: per finished good, what its CURRENT published
--   base version was generated with (H codes before any rule + the rule
--   outcome signature). Bulk publish compares it with the rules as they are
--   now: only products whose outcome differs are republished. Written on
--   every base publish; read back from the published snapshot when missing
--   (scripts/backfill-global-hazard-rule-state.php). pre_codes NULL with
--   source 'unreadable' = that version's snapshot has no Section 2 (never
--   rule-checked until it is republished). Only a cache of published facts:
--   emptying it is safe (it is re-read from snapshots).
--
-- Additive: two new tables, nothing else changes, no rule exists.
-- Re-runnable: CREATE TABLE IF NOT EXISTS.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `global_hazard_rules` (
    `id`                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name`               VARCHAR(150) NOT NULL,
    `classification_key` VARCHAR(120) NOT NULL COMMENT 'GHSHazardData::HAZARD_CLASSIFICATIONS key, e.g. Eye Irritation - Category 2B',
    `unless_codes`       JSON         NOT NULL COMMENT 'extra H codes (upper case) beyond the built-in ones; the rule is skipped when the product already has any of them',
    `only_apply_json`    JSON         NOT NULL COMMENT 'rows (OR) of conditions (AND); [] = every finished good',
    `exemptions_json`    JSON         NOT NULL COMMENT 'rows (OR) of conditions (AND); [] = no exemption',
    `is_active`          TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '0 = draft: never applied, only previewed',
    `sort_order`         INT          NOT NULL DEFAULT 0 COMMENT 'evaluation order (then id); later rules see codes added by earlier ones',
    `revision`           INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '+1 whenever what the rule does changes (provenance in traces/snapshots)',
    `notes`              TEXT         NULL     COMMENT 'internal rationale; never printed',
    `created_by`         INT UNSIGNED NULL,
    `updated_by`         INT UNSIGNED NULL,
    `activated_by`       INT UNSIGNED NULL,
    `activated_at`       DATETIME     NULL     COMMENT 'UTC',
    `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'UTC',
    `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT 'UTC',
    INDEX `idx_ghr_order` (`is_active`, `sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `global_hazard_rule_state` (
    `finished_good_id` INT UNSIGNED  NOT NULL PRIMARY KEY,
    `version`          INT UNSIGNED  NOT NULL COMMENT 'base sds_versions.version this describes',
    `pre_codes`        JSON          NULL     COMMENT 'H codes before any global rule (split, upper case, sorted); NULL = unknown (source unreadable)',
    `signature`        VARCHAR(1000) NOT NULL DEFAULT '' COMMENT 'GlobalHazardRules::signature() (add=<keys>[;drop=<codes>]); empty = no rule changed the sheet',
    `mixed`            TINYINT(1)    NOT NULL DEFAULT 0 COMMENT '1 = languages of this version carry different rule outcomes',
    `source`           VARCHAR(10)   NOT NULL DEFAULT 'publish' COMMENT 'publish | snapshot | unreadable',
    `recorded_at`      DATETIME      NOT NULL COMMENT 'UTC'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('078_global_hazard_rules');
