-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: data downloads on test copies, and stray download files
-- (#371)
-- =============================================================================
-- Three sentences for the Export page on a copy that makes no data downloads
-- (a test copy, a copy nothing identifies, and a form sent there), and one for
-- the staff Timed Jobs page saying which download files are removed even with
-- the clean-up off.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too. Without it the Export page shows key names on a copy that
-- makes no downloads; the Timed Jobs page shows the English written in the code.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #371
-- =============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- Shown on a test copy.
('en-GB', 'export.notice_test_copy', 'This copy of the site cannot make or send data downloads. Sign in on the live site, admin.go2my.link, and use the Export Your Data page there.', 'Data export page', 1),
-- Shown on a copy nothing identifies.
('en-GB', 'export.notice_unidentified', 'Data downloads cannot be made or sent here at the moment. Please contact us.', 'Data export page', 1),
-- Shown when the request form is sent where downloads are refused.
('en-GB', 'export.nothing_done', 'Nothing was done.', 'Data export page', 1),
-- Shown beside the clean-up switch and when switching it off.
('en-GB', 'timed_jobs.stray_export_files', 'Half-written data download files, and download files that no request points to, are removed once they are {hours} hours old, even with the clean-up off. This happens on timer calls and now and then on ordinary page visits.', 'Staff — timed jobs', 1);
