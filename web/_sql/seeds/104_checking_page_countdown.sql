-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: the safety check page's countdown (#337, D-074)
-- ============================================================================
--
-- Owner decision D-074: the safety check page on g2my.link still moves on by
-- itself, but after 30 seconds, with a button that stops the countdown. Without
-- JavaScript it does not move at all.
--
-- Contents:
--   - 5 new shortlink.checking_* strings
--   - the setting redirect.fallback_delay: new default 30, new description
--
-- A value somebody chose is kept. The value changes to 30 only where both the
-- value and the recorded default are still the old 5. The recorded default then
-- becomes 30, so a 5 chosen after this file has run is kept when it is run
-- again. A 5 that somebody chose BEFORE this file ran cannot be told apart from
-- the untouched default, so it becomes 30 too: check the value listed at the
-- end.
--
-- Two older rows of seed 081, shortlink.checking_announce_one and
-- shortlink.checking_safe_noscript, are left in place, unused.
--
-- Apply this file to EVERY existing database, not only a new install. Until it
-- is applied, an existing database still counts down from its old number, and
-- the new words show in the English written in the code. Safe to run more than
-- once on MySQL and MariaDB.
--
-- Dependencies: 010_core_settings.sql and 035_translations.sql (schema),
-- 005_languages.sql (en-GB), 006_phase3_settings.sql (the setting).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #337 (owner decision D-074)
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each string once; a row that is already there is left as it is.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'shortlink.checking_stop', 'Stop the countdown', 'Short link safety check page (g2my.link)', 1),
('en-GB', 'shortlink.checking_stopped_label', 'Countdown stopped', 'Short link safety check page (g2my.link)', 1),
('en-GB', 'shortlink.checking_stopped', 'The countdown is stopped. This page stays here until you choose a button.', 'Short link safety check page (g2my.link)', 1),
('en-GB', 'shortlink.checking_noscript', 'This page does not move on by itself.', 'Short link safety check page (g2my.link)', 1),
('en-GB', 'shortlink.checking_noscript_link', 'Go to a safe page', 'Short link safety check page (g2my.link)', 1);

-- The old default of 5 seconds becomes 30; any other number is kept.
UPDATE `tblSettings`
   SET `settingValue` = '30'
 WHERE `settingID` = 'redirect.fallback_delay'
   AND `settingScope` = 'System'
   AND `settingValue` = '5'
   AND `settingDefault` = '5';

-- Record the new default, so a later run cannot change the value again.
UPDATE `tblSettings`
   SET `settingDefault` = '30',
       `settingDescription` = 'Seconds counted down on the destination safety check page before it moves on, unless the visitor stops it. The pages for links that do not open have no countdown'
 WHERE `settingID` = 'redirect.fallback_delay'
   AND `settingScope` = 'System'
   AND `settingDefault` = '5';

-- Show the value to the person running this.
SELECT `settingID`, `settingScope`, `settingValue`, `settingDefault`
  FROM `tblSettings`
 WHERE `settingID` = 'redirect.fallback_delay';
