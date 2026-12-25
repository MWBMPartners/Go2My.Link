-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Undo migration 067: safe retries of API creates (#440)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing is lost: this file removes the table
-- tblAPIIdempotency only when it holds no row at all, because rows are kept
-- records. Put the older code back first; the older code never uses the table.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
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
-- @since      #440
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_067`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_067`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the table is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIIdempotency') THEN
        -- Count the kept rows.
        SET @g2ml_undo_rows = (SELECT COUNT(*) FROM `tblAPIIdempotency`);
        -- Refuse when there is anything to lose.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of rows in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' rows in tblAPIIdempotency are kept records. The older code never uses the table, so it can stay.');
        ELSE
            -- Remove the empty table.
            DROP TABLE `tblAPIIdempotency`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the table is not there.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_067`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_067`;

-- Print what happened.
SELECT 'Undo 067' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
