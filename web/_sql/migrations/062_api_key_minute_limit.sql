-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 062: a per-minute limit for one API key (#359)
-- =============================================================================
-- Adds tblAPIKeys.perMinuteLimitOverride. NULL (every existing key) keeps the
-- setting api.default_per_minute, so nothing changes until a global
-- administrator sets a number on the staff page /staff/api-key-limits.
--
-- WHEN TO RUN IT. Before or after the code: without the column every key uses
-- the setting, and the staff page says to run this file. Apply seed 128 too.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE: the column is already part of the base
-- schema (web/_sql/schema/031_api.sql).
--
-- IDEMPOTENT: the column is added only while it is missing. Works on MySQL 8.4
-- and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/062_api_key_minute_limit.sql (it refuses while
-- any key has a number of its own).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #359
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_062_key_minute_limit`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_062_key_minute_limit`()
BEGIN
    -- Only while the column is missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'perMinuteLimitOverride') THEN
        -- The same definition and place as the base schema.
        ALTER TABLE `tblAPIKeys`
            ADD COLUMN `perMinuteLimitOverride` INT UNSIGNED DEFAULT NULL
                COMMENT 'Requests each minute for this key only (NULL = the setting api.default_per_minute), set by a global administrator (#359)'
                AFTER `rateLimitOverride`;
    END IF;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_062_key_minute_limit`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_062_key_minute_limit`;
