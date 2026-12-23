-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 019: one row for each setting (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. THE DUPLICATE SETTING ROWS THE MIGRATION DELETED
-- ARE GONE FOR GOOD; only the backup has them. After this undo duplicates can
-- appear again, and migration 020 must not be run again until 019 is back.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Puts back the old unique key and removes the
-- settingScopeRefKey column, which the database works out itself.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_019`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_019`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the migration is in place.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSettings' AND `COLUMN_NAME` = 'settingScopeRefKey') THEN
        -- Swap the key and remove the worked-out column in one step.
        ALTER TABLE `tblSettings`
            DROP INDEX `UQ_setting_scope`,
            DROP COLUMN `settingScopeRefKey`,
            ADD UNIQUE KEY `UQ_setting_scope` (`settingID`, `settingScope`, `settingScopeRef`);
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the old key is back. Deleted duplicate rows were not restored.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_019`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_019`;

-- Print what happened.
SELECT 'Undo 019' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
