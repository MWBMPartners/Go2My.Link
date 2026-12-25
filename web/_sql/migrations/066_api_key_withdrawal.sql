-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 066: when an API key was withdrawn, and by whom (#438)
-- =============================================================================
-- Adds tblAPIKeys.revokedAt and tblAPIKeys.revokedByUserUID (with its index and
-- its link to tblUsers, which empties it if that account goes). updatedAt moves
-- every time a key is used, so it cannot show this. Keys withdrawn before this
-- file have both columns empty.
--
-- WHEN TO RUN IT. Before or after the code. Without it a key is withdrawn as
-- before, with no date. tblAPIKeys is small.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE: the base schema already has all of it
-- (web/_sql/schema/031_api.sql).
--
-- IDEMPOTENT: each part is added only while it is missing. Works on MySQL 8.4
-- and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/066_api_key_withdrawal.sql (it refuses while
-- any withdrawal is dated or named).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #438
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_066_api_key_withdrawal`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_066_api_key_withdrawal`()
BEGIN
    -- When it was withdrawn, only while missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedAt') THEN
        -- The same definition as the base schema.
        ALTER TABLE `tblAPIKeys`
            ADD COLUMN `revokedAt` DATETIME DEFAULT NULL
                COMMENT 'When the key was withdrawn (UTC); NULL while it has not been, or before #438'
                AFTER `isActive`;
    END IF;

    -- Who withdrew it, only while missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `COLUMN_NAME` = 'revokedByUserUID') THEN
        -- The same type as tblUsers.userUID.
        ALTER TABLE `tblAPIKeys`
            ADD COLUMN `revokedByUserUID` BIGINT UNSIGNED DEFAULT NULL
                COMMENT 'tblUsers.userUID of who withdrew the key (#438); NULL if not known'
                AFTER `revokedAt`;
    END IF;

    -- The index the link below uses.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `INDEX_NAME` = 'IDX_api_key_revoked_by') THEN
        -- One column.
        ALTER TABLE `tblAPIKeys`
            ADD INDEX `IDX_api_key_revoked_by` (`revokedByUserUID`);
    END IF;

    -- The link to the account, only while missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIKeys' AND `CONSTRAINT_NAME` = 'FK_apikey_revoked_by') THEN
        -- Emptied, never followed by a delete of the key.
        ALTER TABLE `tblAPIKeys`
            ADD CONSTRAINT `FK_apikey_revoked_by`
                FOREIGN KEY (`revokedByUserUID`)
                REFERENCES `tblUsers` (`userUID`)
                ON UPDATE CASCADE
                ON DELETE SET NULL;
    END IF;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_066_api_key_withdrawal`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_066_api_key_withdrawal`;
