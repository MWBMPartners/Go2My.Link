-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 062: a per-minute limit for one key (#359)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Each key's own per-minute number. This file never
-- removes the column while any key has one: removing it would put those keys
-- back to the ordinary limit. Clear the numbers on /staff/api-key-limits first.
--
-- WHAT THIS FILE DOES. Removes tblAPIKeys.perMinuteLimitOverride when no key
-- has a number of its own. The code works without the column.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. It is safe to run twice. Read the
-- "outcome" line it prints: REFUSED means nothing was changed.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #359
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_062`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_062`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'perMinuteLimitOverride') THEN
        -- How many keys have a number of their own.
        SET @g2ml_undo_rows = (SELECT COUNT(`perMinuteLimitOverride`) FROM `tblAPIKeys`);
        -- Refuse while any would be lost.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' API keys have their own per-minute limit. Clear them first, or restore the backup taken before the migration.');
        ELSE
            -- Remove the column.
            ALTER TABLE `tblAPIKeys` DROP COLUMN `perMinuteLimitOverride`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the column was removed.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_062`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_062`;

-- Print what happened.
SELECT 'Undo 062' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
