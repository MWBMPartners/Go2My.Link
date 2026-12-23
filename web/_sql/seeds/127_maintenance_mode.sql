-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: maintenance mode (#383, work item W5)
-- =============================================================================
-- One new setting and the words of the maintenance page and e-mail:
--
--   maintenance.until   When a pause ends, as Unix seconds. 0 means no end
--                       time. "maintenance.enabled" (seed 003) switches it.
--
-- No table change. Safe to run again: the setting is added only when it is
-- missing, and INSERT IGNORE keeps a translation already chosen. An EXISTING
-- database needs this file too; without it the pages show the English written
-- in the code.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #383
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- The end time. A row already there is kept (the unique key counts an empty
-- scope reference too, #150).
INSERT IGNORE INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
('maintenance.until', 'Default', NULL, '0', '0', 'When maintenance mode ends, in Unix seconds; 0 means until it is switched off', 'integer', 0, 1);

-- The words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'maintenance.title', 'Down for maintenance', 'Maintenance page', 1),
('en-GB', 'maintenance.message', 'We are doing some maintenance, so nothing can be changed just now. If you were sending a form, nothing was saved. Short links keep working. Please try again shortly.', 'Maintenance page', 1),
('en-GB', 'maintenance.email_subject', 'Go2My.Link: the site reopened by itself after maintenance', 'Maintenance e-mail', 1),
('en-GB', 'maintenance.email_heading', 'A maintenance pause ran out', 'Maintenance e-mail', 1),
('en-GB', 'maintenance.email_reopened', 'An upgrade paused the site and then stopped sending news, so after 30 minutes the main site and dashboard reopened by themselves.', 'Maintenance e-mail', 1),
('en-GB', 'maintenance.email_check', 'The upgrade may be only part done. Open the setup wizard and finish it.', 'Maintenance e-mail', 1),
('en-GB', 'maintenance.email_button', 'Open the setup wizard', 'Maintenance e-mail', 1);
