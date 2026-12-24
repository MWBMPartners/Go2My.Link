-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — The record of erased short links (#447, D-170)
-- =============================================================================
-- One row for each link an app has had erased through the API: who asked and
-- when, and nothing that was erased. It is written in the same transaction as
-- the erasure. The daily limit is counted from it, and the timed job reads it
-- to finish clearing a link's history. See web/_functions/link_erasure.php.
--
-- The column tblShortURLs.erasedAt and its rule are in
-- 020_shorturls_categories_tags.sql.
--
-- Existing databases: migration 064_link_erasure.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #447
-- =============================================================================

USE `mwtools_Go2MyLink`;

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
