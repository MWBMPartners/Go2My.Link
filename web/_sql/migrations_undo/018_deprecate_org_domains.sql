-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 018: the tblOrgDomains deprecation note (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing stored. Anything somebody did by hand from
-- Part 2 of the migration (moving or removing rows) cannot be undone here.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Puts back the table description used before the
-- migration.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_018`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_018`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the table still carries the deprecation note.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgDomains' AND `TABLE_COMMENT` LIKE 'DEPRECATED (GT-6)%') THEN
        -- Restore the old description.
        ALTER TABLE `tblOrgDomains` COMMENT = 'Organisation custom domain DNS verification';
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the old table description is back.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_018`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_018`;

-- Print what happened.
SELECT 'Undo 018' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
