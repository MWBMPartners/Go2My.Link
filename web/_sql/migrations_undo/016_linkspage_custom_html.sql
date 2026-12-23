-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 016: custom HTML entitlement and switch (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. A custom HTML switch that somebody turned on is
-- kept. Plan values that differ from the ones the migration gives cannot be
-- put back by running it again, so the column is then kept. Code that reads
-- the column must be rolled back first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the hasCustomHTML column only when every plan
-- holds exactly what the migration would give it, and removes the switch only
-- when it is still off.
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

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_016`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_016`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the migration is in place.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSubscriptionTiers' AND `COLUMN_NAME` = 'hasCustomHTML') THEN
        -- Count the rows that would lose information.
        SET @g2ml_undo_rows = 0;
        -- Plans changed since the migration.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblSubscriptionTiers` WHERE (`tierID` IN ('premium', 'enterprise') AND `hasCustomHTML` <> 1) OR (`tierID` NOT IN ('premium', 'enterprise') AND `hasCustomHTML` <> 0));
        -- Refuse when there is anything to lose; otherwise carry out the undo.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of rows in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' plans hold a custom HTML value somebody changed. To go back, restore the backup taken before the migration.');
        ELSE
            -- Only if the column tblSubscriptionTiers.hasCustomHTML is there.
            IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSubscriptionTiers' AND `COLUMN_NAME` = 'hasCustomHTML') THEN
                -- Remove it.
                ALTER TABLE `tblSubscriptionTiers` DROP COLUMN `hasCustomHTML`;
            END IF;
            -- Remove the switch only if it is still off, as the migration left it.
            DELETE FROM `tblSettings`
            WHERE `settingID` = 'linkspage.custom_html_enabled'
              AND `settingScope` = 'Default'
              AND `settingScopeRef` IS NULL
              AND `settingValue` = '0'
              AND `settingDefault` = '0';
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the column was removed, and the switch if it was still off.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_016`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_016`;

-- Print what happened.
SELECT 'Undo 016' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
