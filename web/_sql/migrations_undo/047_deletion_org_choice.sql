-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 047: organisation choice on erasure (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. People's answers, blocked web addresses, removed
-- organisations and kept links. Code that reads these columns must be rolled
-- back first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the eight columns and the index only when none
-- of the columns holds a value anywhere.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_047`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_047`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoice') THEN
        -- Rows holding a value in tblDataDeletionRequests.orgChoice.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoice` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceTokenHash') THEN
        -- Rows holding a value in tblDataDeletionRequests.orgChoiceTokenHash.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceTokenHash` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceDeadline') THEN
        -- Rows holding a value in tblDataDeletionRequests.orgChoiceDeadline.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceDeadline` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceSendFailedAt') THEN
        -- Rows holding a value in tblDataDeletionRequests.orgChoiceSendFailedAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceSendFailedAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'lastAttemptAt') THEN
        -- Rows holding a value in tblDataDeletionRequests.lastAttemptAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `lastAttemptAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgShortDomains' AND `COLUMN_NAME` = 'blockedAt') THEN
        -- Rows holding a value in tblOrgShortDomains.blockedAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblOrgShortDomains` WHERE `blockedAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'removedAt') THEN
        -- Rows holding a value in tblOrganisations.removedAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblOrganisations` WHERE `removedAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'keptByDeletionRequestUID') THEN
        -- Rows holding a value in tblShortURLs.keptByDeletionRequestUID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `keptByDeletionRequestUID` IS NOT NULL);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of rows in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' values are recorded in the erasure columns. To go back, restore the backup taken before the migration.');
    ELSE
        -- Only if the index IDX_deletion_org_choice_token is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `INDEX_NAME` = 'IDX_deletion_org_choice_token') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP INDEX `IDX_deletion_org_choice_token`;
        END IF;
        -- Only if the column tblDataDeletionRequests.orgChoice is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoice') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoice`;
        END IF;
        -- Only if the column tblDataDeletionRequests.orgChoiceTokenHash is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceTokenHash') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceTokenHash`;
        END IF;
        -- Only if the column tblDataDeletionRequests.orgChoiceDeadline is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceDeadline') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceDeadline`;
        END IF;
        -- Only if the column tblDataDeletionRequests.orgChoiceSendFailedAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceSendFailedAt') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceSendFailedAt`;
        END IF;
        -- Only if the column tblDataDeletionRequests.lastAttemptAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'lastAttemptAt') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `lastAttemptAt`;
        END IF;
        -- Only if the column tblOrgShortDomains.blockedAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgShortDomains' AND `COLUMN_NAME` = 'blockedAt') THEN
            -- Remove it.
            ALTER TABLE `tblOrgShortDomains` DROP COLUMN `blockedAt`;
        END IF;
        -- Only if the column tblOrganisations.removedAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'removedAt') THEN
            -- Remove it.
            ALTER TABLE `tblOrganisations` DROP COLUMN `removedAt`;
        END IF;
        -- Only if the column tblShortURLs.keptByDeletionRequestUID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'keptByDeletionRequestUID') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `keptByDeletionRequestUID`;
        END IF;
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the erasure columns are not there.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_047`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_047`;

-- Print what happened.
SELECT 'Undo 047' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
