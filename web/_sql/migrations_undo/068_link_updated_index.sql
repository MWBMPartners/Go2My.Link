-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 068: the "what changed" index (#441)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing is lost: an index holds no data of its own.
--
-- WHAT THIS FILE DOES. Removes IDX_url_org_updated. The code works without it.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #441
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_068`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_068`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the index is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'IDX_url_org_updated') THEN
        -- Remove it.
        ALTER TABLE `tblShortURLs` DROP INDEX `IDX_url_org_updated`;
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the index is not there.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_068`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_068`;

-- Print what happened.
SELECT 'Undo 068' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
