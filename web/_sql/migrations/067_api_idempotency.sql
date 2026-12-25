-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 067: safe retries of API creates (#440)
-- =============================================================================
-- Adds the table tblAPIIdempotency. Nothing already there changes.
--
-- WHEN TO RUN IT. Before the code. Without it the API works as before, except
-- that a create call that sends an Idempotency-Key header is refused with 503:
-- the header is never silently ignored.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE: the base schema already has the table
-- (web/_sql/schema/067_api_idempotency.sql).
--
-- IDEMPOTENT: CREATE TABLE IF NOT EXISTS. Works on MySQL 8.4 and MariaDB 11.4.
--
-- UNDO: web/_sql/migrations_undo/067_api_idempotency.sql (it refuses while the
-- table holds any row).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #440
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblAPIIdempotency` (
    `idempotencyUID`    BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `apiKeyUID`         BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'tblAPIKeys.apiKeyUID of the key that called; NULL once that key is removed',

    `keyHash`           CHAR(64)            NOT NULL
        COMMENT 'SHA-256 of the Idempotency-Key value; the value itself is not stored',

    `activeKeyHash`     CHAR(64)            DEFAULT NULL
        COMMENT 'keyHash while the name is taken; NULL after 24 hours or after a refusal, so it can be used again',

    `requestHash`       CHAR(64)            NOT NULL
        COMMENT 'SHA-256 of the route and body, to tell a repeat from a different request; blank once the name is freed',

    `state`             VARCHAR(16)         NOT NULL
        COMMENT 'running, done, unfinished or released',

    `statusCode`        SMALLINT UNSIGNED   DEFAULT NULL
        COMMENT 'The HTTP status answered',

    `replyData`         MEDIUMTEXT          DEFAULT NULL
        COMMENT 'The reply''s data as JSON, for a success only; emptied after 24 hours or on erasure. Holds web addresses',

    `createdAt`         DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`         DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    `finishedAt`        DATETIME            DEFAULT NULL
        COMMENT 'When the call ended; NULL while running, or if it stopped part-way',

    `expiresAt`         DATETIME            NOT NULL
        COMMENT '24 hours after the call began',

    `emptiedAt`         DATETIME            DEFAULT NULL
        COMMENT 'When the stored reply was emptied',

    PRIMARY KEY (`idempotencyUID`),

    -- One live row for each key and name; the old ones have NULL, which may repeat.
    UNIQUE KEY `UQ_apiidem_key_name` (`apiKeyUID`, `activeKeyHash`),

    -- The timed job: live names that are over a day old.
    INDEX `IDX_apiidem_expiry` (`activeKeyHash`, `expiresAt`),

    CONSTRAINT `FK_apiidem_key`
        FOREIGN KEY (`apiKeyUID`)
        REFERENCES `tblAPIKeys` (`apiKeyUID`)
        ON UPDATE CASCADE
        ON DELETE SET NULL

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Safe retries of API create calls (#440). Rows are kept; replies are emptied.';
