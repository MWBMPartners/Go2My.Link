-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 000: the old data move record tables (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Once the data move has run, these two tables are
-- the only record of which old rows came across. Without them a second run
-- could bring an erased person back. This file never removes them while they
-- hold anything.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes tblLegacyImportMap and tblLegacyImportSkipped
-- only when both are empty (or one is already gone).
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_000`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_000`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if tblLegacyImportMap is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap') THEN
        -- Rows in tblLegacyImportMap.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblLegacyImportMap`);
    END IF;
    -- Only if tblLegacyImportSkipped is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportSkipped') THEN
        -- Rows in tblLegacyImportSkipped.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblLegacyImportSkipped`);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of rows in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' rows are recorded in the data move tables. To go back, restore the backup taken before the migration.');
    ELSE
        -- Only if there is a table to remove.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap') OR EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportSkipped') THEN
            -- Remove the empty tables.
            DROP TABLE IF EXISTS `tblLegacyImportMap`, `tblLegacyImportSkipped`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the empty data move tables were removed.';
        END IF;
        -- Nothing more to do.
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_000`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_000`;

-- Print what happened.
SELECT 'Undo 000' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
