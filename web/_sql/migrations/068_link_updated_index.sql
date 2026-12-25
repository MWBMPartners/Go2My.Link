-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 068: finding what changed (#441)
-- =============================================================================
-- Adds one index, IDX_url_org_updated (orgHandle, updatedAt), to tblShortURLs,
-- so that GET /api/v1/urls?updated_since= does not read every link of an
-- organisation. Nothing already there changes.
--
-- WHEN TO RUN IT. Before or after the code, at a quiet time: tblShortURLs is
-- large, and how long the index takes on the live table has not been measured.
-- The list works without it. ALGORITHM=INPLACE and LOCK=NONE let links be
-- followed and made while it runs.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE: the base schema already has the index
-- (web/_sql/schema/020_shorturls_categories_tags.sql).
--
-- IDEMPOTENT: the index is added only while it is missing. Works on MySQL 8.4
-- and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/068_link_updated_index.sql.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #441
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_068_link_updated_index`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_068_link_updated_index`()
BEGIN
    -- The index, only while it is missing.
    IF NOT EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'IDX_url_org_updated') THEN
        -- The columns in exactly this order.
        ALTER TABLE `tblShortURLs`
            ADD INDEX `IDX_url_org_updated` (`orgHandle`, `updatedAt`),
            ALGORITHM=INPLACE, LOCK=NONE;
    END IF;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_068_link_updated_index`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_068_link_updated_index`;
