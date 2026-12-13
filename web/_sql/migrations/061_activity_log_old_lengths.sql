-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 061: room for the old history's long values (#402)
-- =============================================================================
-- Widens two columns of tblActivityLog so that the old MWlink history fits
-- exactly, as owner decision D-018 requires (all of it, copied exactly):
--
--   shortCode      VARCHAR(50)  -> VARCHAR(255). The real export of 2026-12-08
--                  holds values up to 157 characters here (the old service
--                  sometimes logged a whole address as the "short code").
--   requestMethod  VARCHAR(10)  -> VARCHAR(255). The export holds a value of
--                  16 characters here.
--
-- 255 is the size of both old columns, so any old value fits. Nothing stored
-- is changed: a wider column keeps every value exactly as it was, and the
-- indexes on shortCode stay as they are. New rows still hold at most 50 and
-- 10 characters (web/_functions/activity_logger.php cuts them), because a
-- real code is at most 50 characters and the daily click counts hold 50.
--
-- WHEN TO RUN IT. On an existing database, before the old data move (the move
-- needs it; web/_sql/steps.json says so) and at any time otherwise: the code
-- works with either size. It rebuilds tblActivityLog, which can take a while
-- on a big history; close the site while it runs.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the wider columns are already part
--     of the base schema (web/_sql/schema/030_analytics.sql).
--
-- IDEMPOTENT: each column is widened only while it is narrower than 255,
-- checked in information_schema first, through a throwaway stored procedure.
-- Safe to run again. Works on MySQL 8.4 and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/061_activity_log_old_lengths.sql (it refuses
-- while any stored value would not fit the old sizes).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #402
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_061_widen_history`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_061_widen_history`()
BEGIN
    -- The size each column has now (NULL when the column is not there).
    DECLARE v_size INT DEFAULT NULL;

    -- How long the short code column is now.
    SELECT MAX(`CHARACTER_MAXIMUM_LENGTH`)
    INTO   v_size
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblActivityLog'
       AND `COLUMN_NAME`  = 'shortCode';

    -- Widen it only while it is narrower than the old column.
    IF v_size IS NOT NULL AND v_size < 255 THEN
        -- Same definition as the base schema, only wider.
        ALTER TABLE `tblActivityLog`
            MODIFY `shortCode` VARCHAR(255) DEFAULT NULL
                COMMENT 'Short code involved (if applicable); 255 to hold the old history exactly (#402)';
    END IF;

    -- How long the method column is now.
    SELECT MAX(`CHARACTER_MAXIMUM_LENGTH`)
    INTO   v_size
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblActivityLog'
       AND `COLUMN_NAME`  = 'requestMethod';

    -- Widen it only while it is narrower than the old column.
    IF v_size IS NOT NULL AND v_size < 255 THEN
        -- Same definition as the base schema, only wider.
        ALTER TABLE `tblActivityLog`
            MODIFY `requestMethod` VARCHAR(255) DEFAULT NULL
                COMMENT 'HTTP method (GET, POST, etc.); 255 to hold the old history exactly (#402)';
    END IF;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_061_widen_history`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_061_widen_history`;
