-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 008: account types for old accounts (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. A grant that has been changed since (revoked,
-- given an end date, granted again by a person, or whose account now has a
-- different role) is kept. A grant that looks exactly like one this step
-- makes cannot be told apart from it.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes only the account type grants this step made
-- that are still unchanged, for accounts the move brought across. Running
-- migration 008 again puts them back.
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

-- Compare text the same way the tables do.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_008`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_008`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the move has been prepared on this database.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap') AND EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUserAccountTypes') THEN
        -- Remove the unchanged grants.
        DELETE `a`
        FROM `tblUserAccountTypes` AS `a`
        INNER JOIN `tblUsers` AS `u`
                ON `u`.`userUID` = `a`.`userUID`
               AND `u`.`orgHandle` = `a`.`orgHandle`
        INNER JOIN `tblLegacyImportMap` AS `m`
                ON `m`.`legacyTable` = 'tblCustomers'
               AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR)
        WHERE ((`u`.`role` = 'Admin' AND `a`.`accountTypeID` = 'admin')
               OR (`u`.`role` = 'User' AND `a`.`accountTypeID` = 'user'))
          AND `a`.`grantedByUserUID` IS NULL
          AND `a`.`expiresAt` IS NULL
          AND `a`.`isActive` = 1
          AND `a`.`grantedAt` <=> `u`.`createdAt`;
        -- Say how many went.
        SET @g2ml_undo_result = CONCAT('Undone: ', ROW_COUNT(), ' unchanged account type grants were removed. Changed ones, if any, were kept.');
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_008`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_008`;

-- Print what happened.
SELECT 'Undo 008' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
