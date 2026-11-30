-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 046: staff switching links off (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Which links staff switched off, who did it and
-- why. THE REDIRECT LOOKUP AND THE SITE CODE READ THESE COLUMNS: put back the
-- older procedure and code first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the rule and the four columns only when no
-- link has a staff block recorded.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_046`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_046`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisabledAt') THEN
        -- Rows holding a value in tblShortURLs.staffDisabledAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `staffDisabledAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisabledByUserUID') THEN
        -- Rows holding a value in tblShortURLs.staffDisabledByUserUID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `staffDisabledByUserUID` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisableReason') THEN
        -- Rows holding a value in tblShortURLs.staffDisableReason.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `staffDisableReason` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffPreviousIsActive') THEN
        -- Rows holding a value in tblShortURLs.staffPreviousIsActive.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `staffPreviousIsActive` IS NOT NULL);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of rows in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' values record a staff block. To go back, restore the backup taken before the migration.');
    ELSE
        -- Only if the rule CK_url_staff_disabled_off is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `CONSTRAINT_NAME` = 'CK_url_staff_disabled_off') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_staff_disabled_off`;
        END IF;
        -- Only if the column tblShortURLs.staffDisabledAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisabledAt') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `staffDisabledAt`;
        END IF;
        -- Only if the column tblShortURLs.staffDisabledByUserUID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisabledByUserUID') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `staffDisabledByUserUID`;
        END IF;
        -- Only if the column tblShortURLs.staffDisableReason is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffDisableReason') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `staffDisableReason`;
        END IF;
        -- Only if the column tblShortURLs.staffPreviousIsActive is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'staffPreviousIsActive') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `staffPreviousIsActive`;
        END IF;
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the staff block columns are not there.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_046`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_046`;

-- Print what happened.
SELECT 'Undo 046' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
