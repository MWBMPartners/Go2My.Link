-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 007: activity history from the old data (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. The activity history rows this step brought across
-- cannot be removed safely. The owner decided all old history is kept
-- (D-018), and rows may since have been anonymised by an erasure. This file
-- therefore DELETES AND CHANGES NOTHING.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Counts what the step brought across and prints that
-- nothing was removed.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_007`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_007`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the move has been prepared on this database.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap') THEN
        -- How many old rows are recorded as brought across.
        SET @g2ml_undo_rows = (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` IN ('tblActivityLog'));
        -- Say that they are all still there.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' old rows are recorded as brought across by this step and cannot be removed safely. To go back, restore the backup taken before the move.');
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_007`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_007`;

-- Print what happened.
SELECT 'Undo 007' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
