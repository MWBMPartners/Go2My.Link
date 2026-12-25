-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: links one API key may make in an hour (D-174)
-- =============================================================================
-- The one setting, and two sentences for the organisation pages (#451). A value
-- somebody has chosen is kept: only a missing row is added. Safe to run more
-- than once.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      D-174
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('api.link_creates_per_hour', 'System', NULL,
 '1000', '1000', 'The most short links one API key may make in any hour. 0 switches the limit off. Any other number below 100 counts as 100, so that one full bulk call always fits.',
 'integer', 0, 1);

-- The two sentences a dashboard page shows when it cannot load an organisation
-- (#451). Only missing rows are added, so a changed wording is kept.
INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'org.not_found', 'Organisation not found.', 'Organisation pages', 1),
('en-GB', 'org.unreadable', 'The data could not be read just now. Please try again shortly.', 'Organisation pages', 1);
