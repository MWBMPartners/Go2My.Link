-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 000: get the new database ready (#317)
-- =============================================================================
-- The first of the files that bring the old MWlink data across (owner
-- decisions D-002, D-010, D-018). The order, and the program that runs them
-- all, are in docs/MIGRATION_PLAN.md ("Phase D"). In short:
--
--   php web/_sql/move_old_data.php --old-db=NAME_OF_OLD_DATABASE
--
-- WHICH DATABASES. None of the data-move files names the NEW database. They
-- work on whichever database is selected when they run (the program selects
-- it; in phpMyAdmin it is the database chosen on the left; with the mysql
-- program it is the name given after the options). The OLD database is
-- written as `mwtools_mwlink`; the program swaps that for the name you give
-- it, so nothing has to be edited by hand. Every file first checks that the
-- selected database really is a Go2My.Link database, and stops before
-- changing anything if it is not.
--
-- WHAT THIS FILE DOES. It creates two small record-keeping tables, only if
-- they are not there yet:
--
--   tblLegacyImportMap      one row for every old row that has been brought
--                           across: which old table, its old key, and the key
--                           of the row it became here. This is what makes the
--                           move safe to run again (a row already brought
--                           across is never brought twice, and never brought
--                           back after someone deletes it here), and what
--                           tells an old account's links who their owner is.
--                           An old account is recorded by a SHA-256 of its old
--                           username, not the username itself. That is STILL
--                           personal data: anyone who knows the old username
--                           can match it. It is kept on purpose, so that a
--                           second run never brings an erased person back;
--                           erasing an account does not remove it.
--   tblLegacyImportSkipped  the old rows that could NOT be brought across, each
--                           with a short reason. It is worked out afresh every
--                           time the move runs. The verification script
--                           (web/_sql/verify_old_data_move.sql) prints it with
--                           the old details beside each row.
--
-- Both tables can be dropped once the move is finished for good, and should
-- be, because of the account fingerprints above. Keep them
-- while an updated export of the old data may still be brought in (D-018):
-- without them a second run cannot tell old rows already brought from new
-- ones.
--
-- NO SPECIAL PRIVILEGES: plain CREATE TABLE, SELECT and PREPARE only. Written
-- for MySQL 8.0 or newer and MariaDB 10.3 or newer.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #317
-- =============================================================================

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

-- -----------------------------------------------------------------------------
-- Safety check: stop unless the selected database is a Go2My.Link database
-- (it must have the tblShortURLs.sharedShortCode column that today's schema
-- creates) and is not the old database.
-- -----------------------------------------------------------------------------
SET @g2ml_move_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') = 1
    AND DATABASE() <> 'mwtools_mwlink',
    'DO 0',
    'SELECT 1 FROM `STOP: select the new Go2My.Link database first`'
);
PREPARE g2ml_move_statement FROM @g2ml_move_sql;
EXECUTE g2ml_move_statement;
DEALLOCATE PREPARE g2ml_move_statement;

-- -----------------------------------------------------------------------------
-- The record of what has been brought across
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLegacyImportMap` (
    `legacyTable`   VARCHAR(64)     NOT NULL
        COMMENT 'The old MWlink table the row came from (with a :part suffix for a piece of a row, such as an organisation''s short domain; tblShortURLs:noOwner marks a link brought with no owner, keyed by its new number)',
    `legacyKey`     VARCHAR(255)    CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
        COMMENT 'The row''s key in the old table, exactly (capitals count); for an account, a SHA-256 of the old username',
    `newKey`        VARCHAR(255)    NOT NULL
        COMMENT 'The key of the row it became in this database (orgHandle, userUID, categoryUID, urlUID, settingUID); for the activity log, the old number again (the copy carries it as logData.legacy_logUID); for tblShortURLs:noOwner, a fingerprint of the link as the move left it',
    `movedAt`       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When it was brought across (UTC)',

    PRIMARY KEY (`legacyTable`, `legacyKey`),
    INDEX `IDX_legacy_map_new` (`legacyTable`, `newKey`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Old MWlink data move (#317): which old rows have been brought across, and what they became';

-- -----------------------------------------------------------------------------
-- The old rows that could not be brought across
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tblLegacyImportSkipped` (
    `skippedUID`    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `legacyTable`   VARCHAR(64)     NOT NULL
        COMMENT 'The old MWlink table the row is in',
    `legacyKey`     VARCHAR(255)    CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL
        COMMENT 'The row''s key in the old table (as in tblLegacyImportMap)',
    `reason`        VARCHAR(50)     NOT NULL
        COMMENT 'Short reason, for example handle-taken or email-taken; docs/MIGRATION_PLAN.md lists them all',
    `detail`        VARCHAR(255)    DEFAULT NULL
        COMMENT 'A little more, with no personal data (for example the number of the new account that already has the email)',
    `checkedAt`     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When the move last worked this out (UTC)',

    PRIMARY KEY (`skippedUID`),
    INDEX `IDX_legacy_skipped_key` (`legacyTable`, `legacyKey`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Old MWlink data move (#317): old rows that were not brought across, and why';

SELECT 'Old data move 000 — ready' AS `report`,
       DATABASE() AS `newDatabase`,
       'mwtools_mwlink' AS `oldDatabase`;
