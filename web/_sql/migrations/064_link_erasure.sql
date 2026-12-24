-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 064: erasing a short link for good (#447)
-- =============================================================================
-- Owner decision D-170. Adds the table tblLinkErasures (who asked for which
-- link to be erased, and when), the column tblShortURLs.erasedAt, and the check
-- CK_url_erased_empty, which stops an erased link being switched on or filled
-- in again. No existing link changes: every row starts with erasedAt empty.
--
-- ⚠️  ORDER: run this file, THEN re-import
--     web/_sql/procedures/sp_lookupShortURL.sql, THEN upload the code. The new
--     procedure reads erasedAt: imported before this file, EVERY short link
--     would fail. The new code works without this file, and erasing then
--     answers "try again".
--
-- ⚠️  tblShortURLs is large and busy, and adding a check reads every row: run
--     this at a quiet time.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the base schema already has all of
--     it (schema/020_shorturls_categories_tags.sql and
--     schema/064_link_erasures.sql).
--
-- IDEMPOTENT BY DESIGN (as migration 046): checks information_schema first and
-- only adds what is absent. Safe to re-run any number of times.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #447
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- The record table. It changes nothing that is already there.
CREATE TABLE IF NOT EXISTS `tblLinkErasures` (
    `erasureUID`        BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `urlUID`            BIGINT UNSIGNED     NOT NULL
        COMMENT 'tblShortURLs.urlUID of the erased link. No foreign key: the record stands on its own',

    `orgHandle`         VARCHAR(50)         NOT NULL
        COMMENT 'The organisation the link belonged to',

    `shortCode`         VARCHAR(50)         NOT NULL
        COMMENT 'The code of the erased link, which is never given out again',

    `apiKeyUID`         BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'tblAPIKeys.apiKeyUID of the key that asked',

    `keyOwnerUserUID`   BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'tblUsers.userUID of that key''s owner. For the shared organisation, only this person can ask again',

    `requestReference`  VARCHAR(64)         DEFAULT NULL
        COMMENT 'The app''s own reference for the request: letters, digits and . _ : - only. Must not be personal data',

    `requestId`         VARCHAR(64)         DEFAULT NULL
        COMMENT 'The meta.requestId of the reply to the call that erased',

    `erasedAt`          DATETIME            NOT NULL
        COMMENT 'When the link was erased (UTC)',

    `historyErasedAt`   DATETIME            DEFAULT NULL
        COMMENT 'When clearing the link''s activity history and API request log finished (UTC); NULL while some is left',

    `lastAttemptAt`     DATETIME            DEFAULT NULL
        COMMENT 'When clearing the history was last tried (UTC)',

    `attempts`          INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'How many times clearing the history has been tried',

    `requestLogCheckedUID` BIGINT UNSIGNED  NOT NULL DEFAULT 0
        COMMENT 'The last tblAPIRequestLog.requestUID looked at while clearing, so that a later pass carries on',

    PRIMARY KEY (`erasureUID`),

    -- A link is erased once.
    UNIQUE KEY `UQ_link_erasures_url` (`urlUID`),

    -- The daily limit, and finding an earlier erasure of a code.
    INDEX `IDX_link_erasures_org` (`orgHandle`, `erasedAt`),

    -- Finding an earlier erasure when the same request comes again.
    INDEX `IDX_link_erasures_code` (`orgHandle`, `shortCode`),

    -- The timed job: unfinished ones, tried longest ago first.
    INDEX `IDX_link_erasures_pending` (`historyErasedAt`, `lastAttemptAt`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='One row per short link erased through the API (#447). Holds no destination, title or address.';

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_064_add_link_erasure`//

CREATE PROCEDURE `sp_migration_064_add_link_erasure`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblShortURLs'
       AND `COLUMN_NAME`  = 'erasedAt';

    IF v_exists = 0 THEN

        ALTER TABLE `tblShortURLs`
            ADD COLUMN `erasedAt` DATETIME DEFAULT NULL
                COMMENT 'UTC time the link was erased (#447); NULL for every other link'
                AFTER `staffPreviousIsActive`;

    END IF;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`TABLE_CONSTRAINTS`
    WHERE  `CONSTRAINT_SCHEMA` = DATABASE()
       AND `TABLE_NAME`        = 'tblShortURLs'
       AND `CONSTRAINT_NAME`   = 'CK_url_erased_empty';

    IF v_exists = 0 THEN

        ALTER TABLE `tblShortURLs`
            ADD CONSTRAINT `CK_url_erased_empty`
                CHECK (`erasedAt` IS NULL OR (`isActive` = 0
                    AND `destinationURL` IS NULL
                    AND `redirectAlias` IS NULL
                    AND `title` IS NULL
                    AND `urlNotes` IS NULL
                    AND `utmSource` IS NULL
                    AND `utmMedium` IS NULL
                    AND `utmCampaign` IS NULL
                    AND `utmTerm` IS NULL
                    AND `utmContent` IS NULL
                    AND `qrCodeExternalID` IS NULL
                    AND `qrCodeExternalUUID` IS NULL
                    AND `qrCodeLinkedAt` IS NULL));

    END IF;

    -- A tblLinkErasures made by an earlier form of this file is left alone by
    -- CREATE TABLE IF NOT EXISTS, so what it lacks is added here.
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblLinkErasures'
       AND `COLUMN_NAME`  = 'requestLogCheckedUID';

    IF v_exists = 0 THEN

        ALTER TABLE `tblLinkErasures`
            ADD COLUMN `requestLogCheckedUID` BIGINT UNSIGNED NOT NULL DEFAULT 0
                COMMENT 'The last tblAPIRequestLog.requestUID looked at while clearing, so that a later pass carries on'
                AFTER `attempts`;

    END IF;

    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`STATISTICS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblLinkErasures'
       AND `INDEX_NAME`   = 'IDX_link_erasures_code';

    IF v_exists = 0 THEN

        ALTER TABLE `tblLinkErasures`
            ADD INDEX `IDX_link_erasures_code` (`orgHandle`, `shortCode`);

    END IF;
END//

DELIMITER ;

CALL `sp_migration_064_add_link_erasure`();

DROP PROCEDURE IF EXISTS `sp_migration_064_add_link_erasure`;
