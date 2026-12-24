-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 064: erasing a short link (#447)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. What an erasure removed is gone for good; this file
-- cannot bring it back. Removing erasedAt and tblLinkErasures would also lose
-- which links were erased and who asked. THE REDIRECT LOOKUP AND THE SITE CODE
-- READ THE COLUMN: put back the older procedure and code first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the rule, the column and the table only when no
-- link has been erased, no erasure is recorded, and the installed redirect
-- lookup can be read and does not use the column.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests). Not tested in phpMyAdmin or with either server's own
-- command-line program.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #447
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_064`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_064`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'erasedAt') THEN
        -- Links that have been erased.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `erasedAt` IS NOT NULL);
    END IF;
    -- Only if the table is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLinkErasures') THEN
        -- Records of erasures.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblLinkErasures`);
    END IF;
    -- A redirect lookup that reads the column, or one whose text cannot be read.
    SET @g2ml_undo_lookup = (SELECT COUNT(*) FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = 'sp_lookupShortURL' AND (`ROUTINE_DEFINITION` IS NULL OR `ROUTINE_DEFINITION` LIKE '%erasedAt%'));
    -- Refuse when there is anything to lose or break; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of rows in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' rows record an erased link. To go back, restore the backup taken before the migration.');
    ELSEIF @g2ml_undo_lookup > 0 THEN
        -- Removing the column now would stop every short link.
        SET @g2ml_undo_result = 'REFUSED: nothing was changed. The redirect lookup sp_lookupShortURL uses erasedAt, or its text cannot be read. Import the older procedure first.';
    ELSE
        -- Only if the rule CK_url_erased_empty is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `CONSTRAINT_NAME` = 'CK_url_erased_empty') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_erased_empty`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the erasure column and table are not there.';
        END IF;
        -- Only if the column tblShortURLs.erasedAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'erasedAt') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `erasedAt`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the erasure column and table are not there.';
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLinkErasures') THEN
            -- Remove it.
            DROP TABLE `tblLinkErasures`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the erasure column and table are not there.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_064`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_064`;

-- Print what happened.
SELECT 'Undo 064' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
