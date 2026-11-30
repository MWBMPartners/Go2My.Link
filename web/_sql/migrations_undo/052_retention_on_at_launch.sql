-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 052: switching the clean-up on (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. RECORDS THE CLEAN-UP HAS ALREADY REMOVED CANNOT BE
-- BROUGHT BACK, except from the backup. The old values of the anonymising
-- period and its recorded default are unknown (90 was changed to 0), so they
-- are LEFT AS THEY ARE: putting 90 back could anonymise records. If the
-- clean-up was already on before the migration, that cannot be known either;
-- this file still switches it off, which removes nothing.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Switches the automatic clean-up off. Running migration
-- 052 again switches it on. Check the Privacy Policy afterwards, because it
-- reads these settings.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests) and with each server's own command-line program. Not
-- tested in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #340
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure, so that success is only reported when it ran to the end.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_052`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_052`()
BEGIN
    -- Switch the clean-up off, only where it is on.
    UPDATE `tblSettings`
       SET `settingValue` = '0'
     WHERE `settingID` = 'retention.enforcement_enabled'
       AND `settingScope` = 'System'
       AND `settingValue` = '1';
    -- Say what happened.
    IF ROW_COUNT() > 0 THEN
        -- It was on.
        SET @g2ml_undo_result = 'Undone: the clean-up was switched off. The periods were left unchanged.';
    ELSE
        -- It was already off.
        SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_052`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_052`;

-- Show the values to the person running this.
SELECT 'Undo 052: current values' AS `report`,
       `settingID`,
       `settingValue`,
       `settingDefault`
FROM `tblSettings`
WHERE `settingScope` = 'System'
  AND `settingID` IN ('retention.enforcement_enabled', 'retention.activity_log_anonymise_days', 'retention.activity_log_purge_days')
ORDER BY `settingID`;

-- Print what happened.
SELECT 'Undo 052' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
