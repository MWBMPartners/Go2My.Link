-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 009: CueRCode QR columns and settings (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Which links or clicks came from where, once
-- recorded. A setting changed since the migration is kept. A setting that
-- still has its first value is removed even if a fresh install, not this
-- migration, created it. Code that reads these columns must be rolled back
-- first.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes the new columns, indexes and the link to
-- tblAPIKeys only when none of the columns holds information (every link says
-- it was made on the web page and every other new column is empty). Then
-- removes unchanged settings.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests) and with each server's own command-line program. Not
-- tested in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #340
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_009`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_009`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Count the rows that would lose information.
    SET @g2ml_undo_rows = 0;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'createdVia') THEN
        -- Links made some other way than the web page.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `createdVia` <> 'web');
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'createdViaAPIKeyUID') THEN
        -- Rows holding a value in tblShortURLs.createdViaAPIKeyUID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `createdViaAPIKeyUID` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeExternalID') THEN
        -- Rows holding a value in tblShortURLs.qrCodeExternalID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `qrCodeExternalID` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeExternalUUID') THEN
        -- Rows holding a value in tblShortURLs.qrCodeExternalUUID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `qrCodeExternalUUID` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeLinkedAt') THEN
        -- Rows holding a value in tblShortURLs.qrCodeLinkedAt.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblShortURLs` WHERE `qrCodeLinkedAt` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'scanSource') THEN
        -- Rows holding a value in tblActivityLog.scanSource.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblActivityLog` WHERE `scanSource` IS NOT NULL);
    END IF;
    -- Only if the column is there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'qrCodeExternalID') THEN
        -- Rows holding a value in tblActivityLog.qrCodeExternalID.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblActivityLog` WHERE `qrCodeExternalID` IS NOT NULL);
    END IF;
    -- Refuse when there is anything to lose; otherwise carry out the undo.
    IF @g2ml_undo_rows > 0 THEN
        -- Say why nothing was changed, with the number of rows in the way.
        SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' rows hold information in the CueRCode columns. To go back, restore the backup taken before the migration.');
    ELSE
        -- Only if the link between tables FK_url_apikey is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `CONSTRAINT_NAME` = 'FK_url_apikey') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP FOREIGN KEY `FK_url_apikey`;
        END IF;
        -- Only if the index IDX_url_created_via is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'IDX_url_created_via') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP INDEX `IDX_url_created_via`;
        END IF;
        -- Only if the index IDX_url_apikey is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'IDX_url_apikey') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP INDEX `IDX_url_apikey`;
        END IF;
        -- Only if the index IDX_url_qr_extid is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'IDX_url_qr_extid') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP INDEX `IDX_url_qr_extid`;
        END IF;
        -- Only if the index UQ_url_qr_uuid is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `INDEX_NAME` = 'UQ_url_qr_uuid') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP INDEX `UQ_url_qr_uuid`;
        END IF;
        -- Only if the column tblShortURLs.createdVia is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'createdVia') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `createdVia`;
        END IF;
        -- Only if the column tblShortURLs.createdViaAPIKeyUID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'createdViaAPIKeyUID') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `createdViaAPIKeyUID`;
        END IF;
        -- Only if the column tblShortURLs.qrCodeExternalID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeExternalID') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `qrCodeExternalID`;
        END IF;
        -- Only if the column tblShortURLs.qrCodeExternalUUID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeExternalUUID') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `qrCodeExternalUUID`;
        END IF;
        -- Only if the column tblShortURLs.qrCodeLinkedAt is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'qrCodeLinkedAt') THEN
            -- Remove it.
            ALTER TABLE `tblShortURLs` DROP COLUMN `qrCodeLinkedAt`;
        END IF;
        -- Only if the index IDX_log_scan_source is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `INDEX_NAME` = 'IDX_log_scan_source') THEN
            -- Remove it.
            ALTER TABLE `tblActivityLog` DROP INDEX `IDX_log_scan_source`;
        END IF;
        -- Only if the index IDX_log_qr_extid is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `INDEX_NAME` = 'IDX_log_qr_extid') THEN
            -- Remove it.
            ALTER TABLE `tblActivityLog` DROP INDEX `IDX_log_qr_extid`;
        END IF;
        -- Only if the column tblActivityLog.scanSource is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'scanSource') THEN
            -- Remove it.
            ALTER TABLE `tblActivityLog` DROP COLUMN `scanSource`;
        END IF;
        -- Only if the column tblActivityLog.qrCodeExternalID is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'qrCodeExternalID') THEN
            -- Remove it.
            ALTER TABLE `tblActivityLog` DROP COLUMN `qrCodeExternalID`;
        END IF;
        -- Remove the five settings, only where they still hold the value the
        -- migration gave them.
        DELETE FROM `tblSettings`
        WHERE `settingScope` = 'System'
          AND `settingScopeRef` IS NULL
          AND ((`settingID` = 'cuercode.integration_enabled' AND `settingValue` = '0' AND `settingDefault` = '0')
               OR (`settingID` = 'cuercode.allow_external_shortcode' AND `settingValue` = '0' AND `settingDefault` = '0')
               OR (`settingID` = 'cuercode.api_base_url' AND `settingValue` = '' AND `settingDefault` = '')
               OR (`settingID` = 'cuercode.scan_source_param' AND `settingValue` = 'src' AND `settingDefault` = 'src')
               OR (`settingID` = 'cuercode.scan_source_value' AND `settingValue` = 'qr' AND `settingDefault` = 'qr'));
        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: the CueRCode columns and unchanged settings were removed.';
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_009`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_009`;

-- Print what happened.
SELECT 'Undo 009' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
