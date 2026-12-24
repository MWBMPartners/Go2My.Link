-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: erasing a short link through the API (#447, D-170)
-- =============================================================================
-- The daily limit per organisation, and the words for the API keys page, the
-- API help page and the staff "Find a Short Link" page. A value somebody has chosen is kept. Safe to
-- run more than once.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #447
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('api.link_erasures_per_day', 'System', NULL,
 '500', '500', 'The most short links one organisation may erase through the API in any 24 hours. 0 switches erasing off.',
 'integer', 0, 1)
ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'api_keys.scope_urls_erase', 'Permanently erase short links (cannot be undone)', 'API keys', 1),
('en-GB', 'help.api.s4_urls_erase_label', 'Permanently erase short links', 'Help — API', 1),
('en-GB', 'help.api.s4_urls_erase_desc', 'remove a link and what it held, for good, for example when a person asks your app to. This cannot be undone. Only links made through the API can be erased, and the permission above does not include this one.', 'Help — API', 1),
('en-GB', 'staff_links.error_erased', 'That link has been erased. There is nothing left to block.', 'Staff — find a link', 1),
('en-GB', 'staff_links.status_erased', 'Erased at an app''s request', 'Staff — find a link', 1);
