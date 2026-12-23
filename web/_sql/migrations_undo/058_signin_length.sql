-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 058: "Keep me signed in" (#368)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Which sign-ins had "Keep me signed in" ticked, and
-- which copy of the site each sign-in belongs to. This file never removes the
-- columns while any sign-in that is still on has the box ticked: those people
-- would be signed out as soon as their browser closed.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes tblUserSessions.copyName and
-- tblUserSessions.staysSignedIn only when no sign-in that is still on and in
-- date has the box ticked. The code works without the columns (every sign-in
-- is then treated as unticked). The two settings that seed 116 added are left;
-- nothing reads them without the columns.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests). Not tested with each server's own command-line
-- program or in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #368
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_058`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_058`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the tick column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUserSessions' AND `COLUMN_NAME` = 'staysSignedIn') THEN
        -- Count the ticked sign-ins that are still on and in date.
        SET @g2ml_undo_rows = (SELECT COUNT(*) FROM `tblUserSessions` WHERE `staysSignedIn` = 1 AND `isActive` = 1 AND `expiresAt` > NOW());
        -- Refuse when anybody would lose their kept sign-in; otherwise carry out the undo.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of sign-ins in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' sign-ins have "Keep me signed in" ticked and are still on. To go back, restore the backup taken before the migration.');
        ELSE
            -- Remove the tick column.
            ALTER TABLE `tblUserSessions` DROP COLUMN `staysSignedIn`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
    END IF;
    -- The copy column goes too, unless the undo refused above.
    IF @g2ml_undo_result NOT LIKE 'REFUSED%' AND EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUserSessions' AND `COLUMN_NAME` = 'copyName') THEN
        -- Remove the copy column.
        ALTER TABLE `tblUserSessions` DROP COLUMN `copyName`;
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the columns were removed.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_058`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_058`;

-- Print what happened.
SELECT 'Undo 058' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
