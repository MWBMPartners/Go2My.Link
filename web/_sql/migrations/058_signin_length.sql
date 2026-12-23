-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 058: "Keep me signed in" (#368, D-099, D-100, D-101)
-- =============================================================================
-- Adds two columns to tblUserSessions:
--
--   copyName       which copy of the site the sign-in was made on
--                  (production, alpha, beta, rc or local). The test copies
--                  share the live database, so a sign-in cookie made on one
--                  copy must never work on another. NULL for older rows.
--   staysSignedIn  1 when "Keep me signed in" was ticked. Only such a sign-in
--                  can be picked up again from the sign-in cookie, and only
--                  such a sign-in is renewed by use. 0 for older rows, so
--                  every sign-in that exists today carries on unticked.
--
-- The code works without the columns: the tick then cannot be kept, so every
-- sign-in is treated as unticked and no sign-in cookie is sent. So this may
-- run before or after the upload. Apply seed 116_signin_length.sql with it.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the columns are already part of the
--     base schema (web/_sql/schema/013_core_users.sql).
--
-- IDEMPOTENT: checks information_schema first and adds each column only when it
-- is absent, through a throwaway stored procedure. Safe to run again. Works on
-- MySQL 8.4 and MariaDB 11.4.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #368
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_058_add_signin_columns`//

CREATE PROCEDURE `sp_migration_058_add_signin_columns`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    -- The copy the sign-in belongs to.
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblUserSessions'
       AND `COLUMN_NAME`  = 'copyName';

    IF v_exists = 0 THEN

        ALTER TABLE `tblUserSessions`
            ADD COLUMN `copyName` VARCHAR(16) DEFAULT NULL
                COMMENT 'Copy of the site the sign-in was made on: production, alpha, beta, rc or local; NULL before migration 058 (#368)'
                AFTER `isActive`;

    END IF;

    -- Whether "Keep me signed in" was ticked.
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblUserSessions'
       AND `COLUMN_NAME`  = 'staysSignedIn';

    IF v_exists = 0 THEN

        ALTER TABLE `tblUserSessions`
            ADD COLUMN `staysSignedIn` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0
                COMMENT '1 when "Keep me signed in" was ticked: kept by the sign-in cookie and renewed by use (#368, D-100)'
                AFTER `copyName`;

    END IF;
END//

DELIMITER ;

CALL `sp_migration_058_add_signin_columns`();

DROP PROCEDURE IF EXISTS `sp_migration_058_add_signin_columns`;
