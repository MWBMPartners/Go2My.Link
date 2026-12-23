-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: leaked passwords (#351, point 1)
-- =============================================================================
-- Owner decision D-120: every new password is looked up in the Have I Been
-- Pwned list of leaked passwords, and a listed one is refused.
--
-- 1. The System setting security.password_leak_check, on ('1'). A global
--    administrator switches it off by setting it to '0' in the database. A
--    missing row counts as on. A choice already made is kept (INSERT IGNORE).
-- 2. The refusal sentence and the Privacy Policy's addition (INSERT IGNORE:
--    wording already chosen is kept).
--
-- THE PRIVACY WORDING IS NEW AND NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- No table change. An EXISTING database should have this file too; without it
-- the check is on and the sentences show the English written in the code.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql (tblSettings),
-- web/_sql/schema/035_translations.sql + web/_sql/seeds/005_languages.sql
-- (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #351
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- 1: the switch. A choice already made is kept.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
('security.password_leak_check', 'System', NULL, '1', '1', 'Whether every new password is checked against the Have I Been Pwned list of leaked passwords (api.pwnedpasswords.com), and refused when listed. Only the first five characters of the password''s SHA-1 hash are sent. If the service cannot be asked, the password is accepted and the server log says so. On unless a global administrator sets it to 0 (#351, D-120).', 'boolean', 0, 1);

-- 2: the words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'password.error_leaked', 'This password is on a list of passwords leaked from other websites, so it cannot be used. Please choose a different password.', 'Passwords', 1),
('en-GB', 'legal.privacy_s5_leaked', 'When you choose a new password (when you sign up, change it or reset it), our server asks the Have I Been Pwned service (api.pwnedpasswords.com) whether that password is on its list of passwords leaked from other websites. We send it only the first five characters of a scrambled form of the password (a SHA-1 hash) and compare the rest ourselves. We do not send it your password, your name, your email address or your internet address; like any web request, ours shows it our server''s internet address. We do not check passwords when you sign in.', 'Legal — Privacy Policy', 1);
