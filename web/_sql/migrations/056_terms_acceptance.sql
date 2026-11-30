-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 056: acceptance of the Terms (#355, D-084)
-- =============================================================================
-- Adds tblUsers.termsAcceptedAt and tblUsers.termsVersion. Existing accounts
-- are left empty: nothing is made up for them.
--
-- Run BEFORE the new code is uploaded: sign-up writes these columns and fails
-- without them. Needs migration 054 first (the columns follow displayPrefs).
--
-- Fresh installs do not need this file (schema 013 has the columns).
-- Safe to run again, on MySQL 8.4 and MariaDB 11.4.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #355
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_056_add_termsAcceptedAt`//

CREATE PROCEDURE `sp_migration_056_add_termsAcceptedAt`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblUsers'
       AND `COLUMN_NAME`  = 'termsAcceptedAt';

    IF v_exists = 0 THEN

        ALTER TABLE `tblUsers`
            ADD COLUMN `termsAcceptedAt` DATETIME DEFAULT NULL
                COMMENT 'When the Terms were accepted at sign-up (#355); NULL if never recorded'
                AFTER `displayPrefs`;

    END IF;
END//

DROP PROCEDURE IF EXISTS `sp_migration_056_add_termsVersion`//

CREATE PROCEDURE `sp_migration_056_add_termsVersion`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblUsers'
       AND `COLUMN_NAME`  = 'termsVersion';

    IF v_exists = 0 THEN

        ALTER TABLE `tblUsers`
            ADD COLUMN `termsVersion` VARCHAR(50) DEFAULT NULL
                COMMENT 'Which version of the Terms was accepted (#355); NULL if never recorded'
                AFTER `termsAcceptedAt`;

    END IF;
END//

DELIMITER ;

CALL `sp_migration_056_add_termsAcceptedAt`();

DROP PROCEDURE IF EXISTS `sp_migration_056_add_termsAcceptedAt`;
CALL `sp_migration_056_add_termsVersion`();

DROP PROCEDURE IF EXISTS `sp_migration_056_add_termsVersion`;
