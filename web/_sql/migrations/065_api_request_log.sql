-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 065: the API request log (#449, #437)
-- =============================================================================
-- Changes tblAPIRequestLog, and nothing already in it:
--   - IDX_apireq_key_code_created (apiKeyUID, responseCode, createdAt), so that
--     the rate limiter does not read every refused call of a key that keeps
--     retrying (#449);
--   - the column requestId, the id the reply carried, and its index
--     IDX_apireq_request_id, so that a call can be found by the id a person
--     quotes (#437).
--
-- IDX_apireq_key_created stays: erasing a link names it (link_erasure.php).
--
-- WHEN TO RUN IT. Before or after the code. Without it the log is written as
-- before, with no request id, and the limits work as before. The table is
-- written by every API call: run this at a quiet time. ALGORITHM=INPLACE and
-- LOCK=NONE let calls carry on while it runs.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE: the base schema already has all of it
-- (web/_sql/schema/031_api.sql).
--
-- IDEMPOTENT: each part is added only while it is missing. Works on MySQL 8.4
-- and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/065_api_request_log.sql (it refuses while any
-- request id is stored).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #449, #437
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_065_api_request_log`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_065_api_request_log`()
BEGIN
    -- The column, only while it is missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `COLUMN_NAME` = 'requestId') THEN
        -- The same definition as the base schema.
        ALTER TABLE `tblAPIRequestLog`
            ADD COLUMN `requestId` VARCHAR(16) DEFAULT NULL
                COMMENT 'The meta.requestId and X-Request-Id of the reply (#437): random, made by us'
                AFTER `createdAt`,
            ALGORITHM=INPLACE, LOCK=NONE;
    END IF;

    -- The rate limiter's index, only while it is missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `INDEX_NAME` = 'IDX_apireq_key_code_created') THEN
        -- The columns in exactly this order.
        ALTER TABLE `tblAPIRequestLog`
            ADD INDEX `IDX_apireq_key_code_created` (`apiKeyUID`, `responseCode`, `createdAt`),
            ALGORITHM=INPLACE, LOCK=NONE;
    END IF;

    -- The request id's index, only while it is missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `INDEX_NAME` = 'IDX_apireq_request_id') THEN
        -- One column.
        ALTER TABLE `tblAPIRequestLog`
            ADD INDEX `IDX_apireq_request_id` (`requestId`),
            ALGORITHM=INPLACE, LOCK=NONE;
    END IF;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_065_api_request_log`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_065_api_request_log`;
