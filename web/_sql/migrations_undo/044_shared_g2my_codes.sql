-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 044: shared g2my.link codes (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Which link holds each g2my.link code. Running the
-- migration again can choose differently. THE REDIRECT LOOKUP AND THE SITE
-- CODE READ THIS COLUMN: put back the older procedure and code first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the column, its key and its rule only when no
-- link holds a value.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_044`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_044`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the migration is in place.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') THEN
        -- Count the rows that would lose information.
        SET @g2ml_undo_rows = 0;
        -- Links holding a shared code.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `sharedShortCode` IS NOT NULL);
        -- Refuse when there is anything to lose; otherwise carry out the undo.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of rows in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' links hold a g2my.link code. To go back, restore the backup taken before the migration.');
        ELSE
            -- Only if the rule CK_url_shared_code_matches is there.
            IF EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `CONSTRAINT_NAME` = 'CK_url_shared_code_matches') THEN
                -- Remove it.
                ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_shared_code_matches`;
            END IF;
            -- Only if the index UQ_url_shared_code is there.
            IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'UQ_url_shared_code') THEN
                -- Remove it.
                ALTER TABLE `tblShortURLs` DROP INDEX `UQ_url_shared_code`;
            END IF;
            -- Only if the column tblShortURLs.sharedShortCode is there.
            IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') THEN
                -- Remove it.
                ALTER TABLE `tblShortURLs` DROP COLUMN `sharedShortCode`;
            END IF;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the shared code column was removed.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_044`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_044`;

-- Print what happened.
SELECT 'Undo 044' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
