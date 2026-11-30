-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 054: the display choice on the account (#354, D-077)
-- =============================================================================
-- Adds tblUsers.displayPrefs. It holds a signed-in person's display choice as
-- one short value such as "dark.auto.standard.reduce", or NULL for no choice.
--
-- The code works without the column (nothing is saved to the account and the
-- Display settings page says so), so this may run before or after the upload.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the column is already part of the
--     base schema (web/_sql/schema/013_core_users.sql).
--
-- IDEMPOTENT: checks information_schema first and adds the column only when it
-- is absent, through a throwaway stored procedure. Safe to run again. Works on
-- MySQL 8.4 and MariaDB 11.4.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #354
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_054_add_display_prefs`//

CREATE PROCEDURE `sp_migration_054_add_display_prefs`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblUsers'
       AND `COLUMN_NAME`  = 'displayPrefs';

    IF v_exists = 0 THEN

        ALTER TABLE `tblUsers`
            ADD COLUMN `displayPrefs` VARCHAR(32) DEFAULT NULL
                COMMENT 'Display choice (#354): scheme.contrast.colours.motion; NULL for none'
                AFTER `locale`;

    END IF;
END//

DELIMITER ;

CALL `sp_migration_054_add_display_prefs`();

DROP PROCEDURE IF EXISTS `sp_migration_054_add_display_prefs`;
