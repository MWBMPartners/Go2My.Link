-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 066: when a key was withdrawn (#438)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Removing the two columns would lose when each key
-- was withdrawn and by whom. So this file refuses while any is stored.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval. The site code works
-- without the columns.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. It is safe to run twice. Read the
-- "outcome" line it prints: REFUSED means nothing was changed. NOT COMPLETED
-- means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests). Not tested in phpMyAdmin or with either server's own
-- command-line program.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #438
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_066`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_066`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if the date column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedAt') THEN
        -- Keys with a date of withdrawal.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblAPIKeys` WHERE `revokedAt` IS NOT NULL);
    END IF;
    -- Only if the person column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedByUserUID') THEN
        -- Keys with a person who withdrew them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblAPIKeys` WHERE `revokedByUserUID` IS NOT NULL);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' stored dates or names of who withdrew a key would be lost.');
    ELSE
        -- Only if the link to the account is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `CONSTRAINT_NAME` = 'FK_apikey_revoked_by') THEN
            -- Remove it.
            ALTER TABLE `tblAPIKeys` DROP FOREIGN KEY `FK_apikey_revoked_by`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the withdrawal columns are not there.';
        END IF;
        -- Only if the index is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `INDEX_NAME` = 'IDX_api_key_revoked_by') THEN
            -- Remove it.
            ALTER TABLE `tblAPIKeys` DROP INDEX `IDX_api_key_revoked_by`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the withdrawal columns are not there.';
        END IF;
        -- Only if the person column is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedByUserUID') THEN
            -- Remove it.
            ALTER TABLE `tblAPIKeys` DROP COLUMN `revokedByUserUID`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the withdrawal columns are not there.';
        END IF;
        -- Only if the date column is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedAt') THEN
            -- Remove it.
            ALTER TABLE `tblAPIKeys` DROP COLUMN `revokedAt`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the withdrawal columns are not there.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_066`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_066`;

-- Print what happened.
SELECT 'Undo 066' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
