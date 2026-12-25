-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 065: the API request log (#449, #437)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. The request ids stored in the log. This file never
-- removes the column while any row has one; those rows go by themselves when
-- the log's retention period (30 days unless changed) passes.
--
-- WHAT THIS FILE DOES. Removes the two indexes and the column when no request
-- id is stored. The code works without them.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #449, #437
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_065`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_065`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- How many rows hold a request id.
    SET @g2ml_undo_rows = 0;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `COLUMN_NAME` = 'requestId') THEN
        -- Count them.
        SET @g2ml_undo_rows = (SELECT COUNT(`requestId`) FROM `tblAPIRequestLog`);
    END IF;
    -- Refuse while any would be lost.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' API request log rows hold a request id. Wait until the retention period has passed, or restore the backup taken before the migration.');
    ELSE
        -- Only if the request id's index is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `INDEX_NAME` = 'IDX_apireq_request_id') THEN
            -- Remove it.
            ALTER TABLE `tblAPIRequestLog` DROP INDEX `IDX_apireq_request_id`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the request id column and the indexes are not there.';
        END IF;
        -- Only if the rate limiter's index is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `INDEX_NAME` = 'IDX_apireq_key_code_created') THEN
            -- Remove it.
            ALTER TABLE `tblAPIRequestLog` DROP INDEX `IDX_apireq_key_code_created`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the request id column and the indexes are not there.';
        END IF;
        -- Only if the column is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `COLUMN_NAME` = 'requestId') THEN
            -- Remove it.
            ALTER TABLE `tblAPIRequestLog` DROP COLUMN `requestId`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the request id column and the indexes are not there.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_065`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_065`;

-- Print what happened.
SELECT 'Undo 065' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
