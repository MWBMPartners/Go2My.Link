-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 057: who may use each test copy (#357)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. The list of people named for each test copy. This
-- file never removes the tables while that list holds a name. One-time
-- hand-overs are not kept: they stop working after a minute anyway, so they
-- are removed with their table. Put back the older code first: without the
-- table, the newer code lets only global administrators use a test copy.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes tblTestCopyHandOvers, and tblTestCopyAccess
-- only when it is empty.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests). Not tested in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #357
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_057`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_057`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the names that would be lost.
    SET @g2ml_undo_rows = 0;
    -- Only if the list's table is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTestCopyAccess') THEN
        -- Names in the list.
        SET @g2ml_undo_rows = (SELECT COUNT(*) FROM `tblTestCopyAccess`);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of names in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' people are named for test sites. To go back, restore the backup taken before the migration.');
    ELSEIF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('tblTestCopyAccess', 'tblTestCopyHandOvers')) THEN
        -- Remove the hand-overs, which are never worth keeping.
        DROP TABLE IF EXISTS `tblTestCopyHandOvers`;
        -- Remove the empty list.
        DROP TABLE IF EXISTS `tblTestCopyAccess`;
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the empty list and the hand-over table were removed.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_057`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_057`;

-- Print what happened.
SELECT 'Undo 057' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
