-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 061: room for the old history's long values (#402)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing is lost by the migration itself. But once
-- the old history has been moved in, some rows hold a short code longer than
-- 50 characters or a method longer than 10. Narrowing the columns again would
-- cut those values short, which owner decision D-018 forbids (the old history
-- is kept exactly). So this file never narrows a column while any row holds a
-- value that would not fit.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Puts tblActivityLog.shortCode back to VARCHAR(50) and
-- tblActivityLog.requestMethod back to VARCHAR(10), only when no row holds a
-- longer value in either column. Otherwise it changes nothing and says how
-- many rows are in the way.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs (it
-- rebuilds the table). It is safe to run twice. Read the "outcome" line it
-- prints: REFUSED means nothing was changed. NOT COMPLETED means a statement
-- failed part way. Tested on MySQL 8.4 and MariaDB 11.4 through the
-- installer's SQL splitter (the automatic tests). Not tested with each
-- server's own command-line program or in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #402
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_061`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_061`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only when at least one of the two columns is wider than it was before 061.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog'
               AND ((`COLUMN_NAME` = 'shortCode' AND `CHARACTER_MAXIMUM_LENGTH` > 50) OR (`COLUMN_NAME` = 'requestMethod' AND `CHARACTER_MAXIMUM_LENGTH` > 10))) THEN
        -- Count the rows whose values would not fit the old sizes.
        SET @g2ml_undo_rows = (SELECT COUNT(*) FROM `tblActivityLog` WHERE CHAR_LENGTH(`shortCode`) > 50 OR CHAR_LENGTH(`requestMethod`) > 10);
        -- Refuse when any value would be cut short; otherwise carry out the undo.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of rows in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' history rows hold a short code longer than 50 characters or a method longer than 10, which the old sizes would cut short. To go back, restore the backup taken before the migration.');
        ELSE
            -- Put both columns back to the sizes they had before 061.
            ALTER TABLE `tblActivityLog`
                MODIFY `shortCode` VARCHAR(50) DEFAULT NULL COMMENT 'Short code involved (if applicable)',
                MODIFY `requestMethod` VARCHAR(10) DEFAULT NULL COMMENT 'HTTP method (GET, POST, etc.)';
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the two columns have their old sizes again.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_061`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_061`;

-- Print what happened.
SELECT 'Undo 061' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
