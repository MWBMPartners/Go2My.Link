-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 052: switch the clean-up of old records on (#253)
-- =============================================================================
-- THIS IS A LAUNCH STEP. RUN IT ON PURPOSE, NOT AS PART OF A ROUTINE IMPORT,
-- AND ONLY AFTER THE OWNER HAS CONFIRMED THE OLD DATA MOVED CORRECTLY (D-064).
--
-- It does two things, for NEW and EXISTING databases alike:
--
--   1. Stops activity records being anonymised by age (D-065). Where
--      retention.activity_log_anonymise_days still holds the old default (value
--      90 and recorded default 90), the value becomes 0, meaning never. A value
--      somebody chose otherwise is kept. The recorded default becomes 0, so a
--      90 chosen after this has run is also kept when it is run again.
--   2. Switches the automatic clean-up on (retention.enforcement_enabled). Seed
--      020 installs it switched off. The live site and the test sites share one
--      database (D-029). From the moment this runs, the live copy's scheduled
--      job, and its 1-in-500 page-visit fallback (which needs no timer), remove
--      expired data download files and old sign-in sessions. They change
--      activity records only if a number of days above 0 has been set for that
--      (retention.activity_log_anonymise_days, or
--      retention.activity_log_purge_days, which deletes whole records from the
--      timer). What they remove CANNOT BE BROUGHT BACK.
--
-- Where seed 098_old_record_periods.sql has been applied, the clean-up also
-- deletes old fault records, invitations never accepted and old cookie choice
-- records after the periods set (#346, D-062).
--
-- The first step comes first, so the clean-up is never on with the old 90.
-- retention.activity_log_purge_days is left as it is. The last statement shows
-- all three settings: check them.
--
-- Safe to run more than once, on MySQL 8.4 and MariaDB 11.4: a second run
-- changes nothing. But if somebody has switched the clean-up OFF since the
-- first run, running this again switches it back ON.
--
-- If the settings are missing (seed 020 was never applied), nothing is changed
-- and the last statement shows no rows: apply the seed.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#253)
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- The old default of 90 days becomes 0 (never); any other number is kept. A 90
-- that somebody chose before this ran cannot be told apart from the untouched
-- default, so it becomes 0 too: check the values listed at the end.
UPDATE `tblSettings`
   SET `settingValue` = '0'
 WHERE `settingID` = 'retention.activity_log_anonymise_days'
   AND `settingScope` = 'System'
   AND `settingValue` = '90'
   AND `settingDefault` = '90';

-- Record the new default and what the setting means now.
UPDATE `tblSettings`
   SET `settingDefault` = '0',
       `settingDescription` = 'Age (days) after which tblActivityLog.ipAddress is set to 0.0.0.0 and requestUserAgent to NULL. 0, the default, means never: activity records are not anonymised by age (D-065). Rows themselves are kept. The Privacy Policy reads this setting.'
 WHERE `settingID` = 'retention.activity_log_anonymise_days'
   AND `settingScope` = 'System'
   AND `settingDefault` = '90';

-- Switch the clean-up on, only where it is off.
UPDATE `tblSettings`
   SET `settingValue` = '1'
 WHERE `settingID` = 'retention.enforcement_enabled'
   AND `settingScope` = 'System'
   AND `settingValue` = '0';

-- Show the three values to the person running this.
SELECT `settingID`, `settingValue`, `settingDefault`
  FROM `tblSettings`
 WHERE `settingScope` = 'System'
   AND `settingID` IN ('retention.enforcement_enabled', 'retention.activity_log_anonymise_days', 'retention.activity_log_purge_days')
 ORDER BY `settingID`;
