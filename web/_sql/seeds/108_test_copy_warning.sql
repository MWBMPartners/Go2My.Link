-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: the test site warning shown to staff (#158, D-071)
-- ============================================================================
--
-- Contents: 3 strings: the red warning a global administrator sees when a test
-- site cannot read its own values, and the sentence added to a refusal that
-- comes from a live limit (D-086).
--
-- Apply this file to EVERY existing database, not only a new install. Until it
-- is applied, the warning shows in the English written in the code. Safe to run
-- more than once on MySQL and MariaDB.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #158 (owner decision D-071)
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each string once; a row that is already there is left as it is.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'test_copy.unreadable_heading', 'Test site warning:', 'Staff warning on a test site', 1),
('en-GB', 'test_copy.unreadable_message', 'this test site cannot read some of its own values, so live values are shown where they are missing. Changes to this test site are refused until this is fixed.', 'Staff warning on a test site', 1),
('en-GB', 'test_copy.live_limit_note', 'This refusal comes from the live site: a test site uses the stricter of its own limit and the live one.', 'Added to a refusal on a test site', 1);
