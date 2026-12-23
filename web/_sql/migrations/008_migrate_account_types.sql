-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Old data move, step 008: account types for the old accounts
-- ============================================================================
-- Gives each account brought across by step 002 its account type in
-- tblUserAccountTypes, from the role step 002 gave it:
--   Admin → admin (in the account's organisation)
--   User  → user
-- Part of the old data move (#317); run after 002, normally through
-- web/_sql/move_old_data.php.
--
-- ONLY THE OLD ACCOUNTS, AND ONLY WHAT IS MISSING (#317). Before #317 this
-- file went through EVERY active account and switched back on any account
-- type that had been switched off, which could undo a change made in the new
-- site. Now it only adds a type that an old account does not have yet. It
-- never changes or switches on an existing row, and it does not touch
-- accounts made in the new site (the installer and the sign-up page give
-- those their type themselves).
--
-- SAFE TO RUN AGAIN: nothing is added twice.
--
-- The tblUsers.role column is kept: it is the cached "effective role" that
-- hasMinimumRole() reads.
--
-- Needs schema 015 (tblAccountTypes, tblUserAccountTypes) and seed 011 (the
-- system account types).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    2.0.0
-- @since      Phase 7; limited to the old accounts in #317
-- ============================================================================

SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';
SET time_zone = '+00:00';
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- MariaDB only: switch off its subquery cache for this session. MariaDB can
-- reuse a subquery's answer for another row whose old value differs only in
-- capitals (FX_ZED and fx_zed), which would give one account the other's
-- answer. MySQL has no such cache, so nothing changes there.
SET @g2ml_engine_sql = IF(VERSION() LIKE '%MariaDB%', 'SET SESSION optimizer_switch = ''subquery_cache=off''', 'DO 0');
PREPARE g2ml_engine_statement FROM @g2ml_engine_sql;
EXECUTE g2ml_engine_statement;
DEALLOCATE PREPARE g2ml_engine_statement;

-- Safety check (the same in every data-move file).
SET @g2ml_move_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') = 1
    AND (SELECT COUNT(*) FROM information_schema.TABLES
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportSkipped') = 1
    AND DATABASE() <> 'mwtools_mwlink',
    'DO 0',
    'SELECT 1 FROM `STOP: select the new database and run step 000 first`'
);
PREPARE g2ml_move_statement FROM @g2ml_move_sql;
EXECUTE g2ml_move_statement;
DEALLOCATE PREPARE g2ml_move_statement;

START TRANSACTION;

INSERT INTO `tblUserAccountTypes` (
    `userUID`,
    `orgHandle`,
    `accountTypeID`,
    `grantedByUserUID`,
    `grantedAt`,
    `isActive`
)
SELECT
    `u`.`userUID`,
    `u`.`orgHandle`,
    CASE `u`.`role`
        WHEN 'Admin' THEN 'admin'
        ELSE 'user'
    END,
    NULL,
    `u`.`createdAt`,
    1
FROM `tblUsers` `u`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblCustomers'
       AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR)
WHERE `u`.`role` IN ('Admin', 'User')
  AND NOT EXISTS (
        SELECT 1 FROM `tblUserAccountTypes` `a`
        WHERE `a`.`userUID` = `u`.`userUID`
          AND `a`.`orgHandle` = `u`.`orgHandle`
          AND `a`.`accountTypeID` = CASE `u`.`role` WHEN 'Admin' THEN 'admin' ELSE 'user' END
  );

COMMIT;

-- ============================================================================
-- Report
-- ============================================================================
SELECT 'Old data move 008 — account types' AS `report`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomers') AS `oldAccountsBroughtAcross`,
       (SELECT COUNT(*) FROM `tblUserAccountTypes` `a`
        INNER JOIN `tblLegacyImportMap` `m`
                ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`newKey` = CAST(`a`.`userUID` AS CHAR)) AS `accountTypesOfOldAccounts`;
