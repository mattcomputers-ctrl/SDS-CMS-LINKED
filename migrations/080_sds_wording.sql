-- ============================================================
-- Migration 080: SDS Wording (2026-12-28)
--
-- Owner: "I'd like for there to be a tool in the website that allows me to
-- change any hardcoded language like that" and "yes, build the SDS Wording
-- page that way. make it as easy to use as possible."
--
-- Admin > SDS Wording. The built-in texts stay in
-- templates/translations/{language}.php; an update never touches these tables.
--
-- 1. sds_wording: one row = one text the admin changed, in one language. No
--    row = the built-in text. "Reset to original" deletes the row.
--    original_text = the built-in text when it was saved, so the page can say
--    that an update changed the original since.
-- 2. sds_wording_history: every change (new_text NULL = reset). Never trimmed:
--    running publish workers notice a change by it, and "Find published SDSs"
--    looks for the old texts.
-- 3. sds_wording_republish: published products the admin chose to republish
--    because their SDS prints an old text. found_version = the version it was
--    found on: the row stops counting once the product has a newer one.
--    source_type fg = finished good, rm = resale raw material, pl = private
--    label item made from a raw material. text_keys = the texts it was found
--    for: a publish run asks again before the product's first sheet, so one
--    whose text was reset in the meantime is left as it is.
--
-- Additive: new, empty tables; no SDS changes. Re-runnable: CREATE TABLE IF
-- NOT EXISTS. *_by = users.id without a foreign key (as 078). Times are UTC.
-- ============================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `sds_wording` (
    `text_key`      VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'e.g. section8.uv_eye_protection',
    `language`      VARCHAR(5)   NOT NULL COMMENT 'en, es, fr, de',
    `text`          TEXT         NOT NULL,
    `original_text` TEXT         NOT NULL COMMENT 'the built-in text when this was saved',
    `updated_by`    INT UNSIGNED NULL,
    `updated_at`    DATETIME     NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`text_key`, `language`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sds_wording_history` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `text_key`   VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `language`   VARCHAR(5)   NOT NULL,
    `old_text`   TEXT         NOT NULL COMMENT 'what printed before',
    `new_text`   TEXT         NULL COMMENT 'NULL = reset to the original',
    `changed_by` INT UNSIGNED NULL,
    `changed_at` DATETIME     NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`id`),
    KEY `idx_swh_key` (`text_key`, `language`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sds_wording_republish` (
    `source_type`   VARCHAR(2)   NOT NULL COMMENT 'fg, rm or pl',
    `source_id`     INT UNSIGNED NOT NULL,
    `found_version` INT UNSIGNED NOT NULL COMMENT 'counts only while this is the current version',
    `text_keys`     TEXT         NOT NULL COMMENT 'JSON list of sds_wording.text_key',
    `reason`        VARCHAR(500) NOT NULL,
    `queued_by`     INT UNSIGNED NULL,
    `queued_at`     DATETIME     NOT NULL COMMENT 'UTC',
    PRIMARY KEY (`source_type`, `source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `schema_migrations` (`version`) VALUES ('080_sds_wording');
