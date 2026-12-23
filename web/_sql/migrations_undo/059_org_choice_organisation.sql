-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 059: which organisation an organisation
-- answer is about (#379)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Which organisation each saved organisation answer
-- and each waiting e-mailed question is about, when each question was asked and
-- each answer given, the
-- organisations people left but asked to have removed (D-113), and when
-- somebody last joined each organisation (D-115). Without them the code reads
-- every answer as one saved before the migration, so a "remove" answer is no
-- longer carried out. This file never removes the columns while any of them
-- holds a value.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes tblDataDeletionRequests.orgChoiceOrgHandle,
-- orgChoiceAskedAt, orgChoiceAnsweredAt and orgChoiceLeftOrgs, and tblOrganisations.lastJoinedAt,
-- only when none of them holds a value. The code works without them.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests). Not tested with each server's own command-line
-- program or in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #379
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_059`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_059`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Nothing counted yet.
    SET @g2ml_undo_rows = 0;
    -- Values in tblDataDeletionRequests.orgChoiceLeftOrgs.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceLeftOrgs') THEN
        -- Count them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceLeftOrgs` IS NOT NULL);
    END IF;
    -- Values in tblDataDeletionRequests.orgChoiceAnsweredAt.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceAnsweredAt') THEN
        -- Count them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceAnsweredAt` IS NOT NULL);
    END IF;
    -- Values in tblDataDeletionRequests.orgChoiceAskedAt.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceAskedAt') THEN
        -- Count them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceAskedAt` IS NOT NULL);
    END IF;
    -- Values in tblDataDeletionRequests.orgChoiceOrgHandle.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceOrgHandle') THEN
        -- Count them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceOrgHandle` IS NOT NULL);
    END IF;
    -- Values in tblOrganisations.lastJoinedAt.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'lastJoinedAt') THEN
        -- Count them.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblOrganisations` WHERE `lastJoinedAt` IS NOT NULL);
    END IF;
    -- Refuse when that would be lost; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of values in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' values record which organisation an organisation answer, question or removal is about, when it was given, or when somebody joined an organisation. To go back, restore the backup taken before the migration.');
    ELSE
        -- tblDataDeletionRequests.orgChoiceLeftOrgs, if it is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceLeftOrgs') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceLeftOrgs`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
        -- tblDataDeletionRequests.orgChoiceAnsweredAt, if it is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceAnsweredAt') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceAnsweredAt`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
        -- tblDataDeletionRequests.orgChoiceAskedAt, if it is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceAskedAt') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceAskedAt`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
        -- tblDataDeletionRequests.orgChoiceOrgHandle, if it is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceOrgHandle') THEN
            -- Remove it.
            ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceOrgHandle`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
        -- tblOrganisations.lastJoinedAt, if it is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'lastJoinedAt') THEN
            -- Remove it.
            ALTER TABLE `tblOrganisations` DROP COLUMN `lastJoinedAt`;
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the columns were removed.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_059`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_059`;

-- Print what happened.
SELECT 'Undo 059' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
