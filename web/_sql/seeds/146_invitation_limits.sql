-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: limits on organisation invitations (#466)
-- =============================================================================
-- Four settings, and the five sentences the invite page shows when a limit is
-- reached. A value somebody has chosen is kept: only a missing row is added.
-- Safe to run more than once. The code uses the same numbers without this file.
--
-- The four are typed 'string' on purpose. An 'integer' setting turns a blank or
-- a word into 0, and 0 switches a limit off; as text, the code can tell a bad
-- value from 0 and keeps the built-in number instead.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #466
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('org.invitations_per_hour', 'System', NULL,
 '20', '20', 'The most invitations one organisation may send in any hour, counting cancelled ones. 0 switches this limit off.',
 'string', 0, 1),
('org.invitations_per_day', 'System', NULL,
 '50', '50', 'The most invitations one organisation may send in any 24 hours, counting cancelled ones. 0 switches this limit off.',
 'string', 0, 1),
('org.invitations_per_person_per_hour', 'System', NULL,
 '20', '20', 'The most invitations one person may send in any hour, across organisations, counting cancelled ones. 0 switches this limit off.',
 'string', 0, 1),
('org.invitations_per_person_per_day', 'System', NULL,
 '50', '50', 'The most invitations one person may send in any 24 hours, across organisations, counting cancelled ones. 0 switches this limit off.',
 'string', 0, 1);

INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'org.invite_limit_hour', 'Your organisation has sent as many invitations as it may in one hour ({limit}, counting cancelled ones). Please try again later.', 'Organisation pages', 1),
('en-GB', 'org.invite_limit_day', 'Your organisation has sent as many invitations as it may in 24 hours ({limit}, counting cancelled ones). Please try again later.', 'Organisation pages', 1),
('en-GB', 'org.invite_limit_person_hour', 'You have sent as many invitations as you may in one hour ({limit}, counting cancelled ones). Please try again later.', 'Organisation pages', 1),
('en-GB', 'org.invite_limit_person_day', 'You have sent as many invitations as you may in 24 hours ({limit}, counting cancelled ones). Please try again later.', 'Organisation pages', 1),
('en-GB', 'org.invite_limit_unchecked', 'We could not check how many invitations have been sent, so none was sent. Please try again shortly.', 'Organisation pages', 1);
