-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 055: saved contact-form messages (#352, D-067)
-- =============================================================================
-- Brings an ALREADY-IMPORTED database up to date with
-- web/_sql/schema/046_contact_messages.sql: creates tblContactMessages. The
-- CREATE TABLE statement below is copied UNCHANGED from that schema file; see
-- its own header for what a row holds and what deletes it.
--
-- RUN THIS BEFORE THE NEW CODE IS USED, and apply seed
-- web/_sql/seeds/099_contact_messages.sql at the same time. Without the table
-- the contact form still e-mails messages but saves none. Account data export
-- and account erasure carry on, treating the missing table as no messages.
--
-- FRESH INSTALLS DO NOT NEED THIS FILE. Running it anyway, or twice, is
-- harmless on MySQL 8.4 and MariaDB 11.4: CREATE TABLE IF NOT EXISTS does
-- nothing when the table is already there.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      #352
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblContactMessages` (
    `messageUID`            BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,

    `senderName`            TEXT                NOT NULL
        COMMENT 'The name the visitor typed',

    `senderEmail`           VARCHAR(320)        NOT NULL
        COMMENT 'The e-mail address the visitor typed',

    `subject`               TEXT                NOT NULL
        COMMENT 'The subject; empty when none was given',

    `messageText`           MEDIUMTEXT          NOT NULL
        COMMENT 'The message',

    `emailStatus`           ENUM('pending', 'sent', 'failed') NOT NULL DEFAULT 'pending'
        COMMENT 'Whether the e-mail to the team went; pending means not recorded',

    `sourceCopy`            ENUM('live', 'test') NOT NULL DEFAULT 'live'
        COMMENT 'Which copy of the site took the message',

    `receivedAt`            DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When it was saved, UTC',

    `handledAt`             DATETIME            DEFAULT NULL
        COMMENT 'When staff marked it handled, UTC',

    `handledByUserUID`      BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'The staff account that marked it handled',

    PRIMARY KEY (`messageUID`),

    -- Read by the staff list (newest first) and by the clean-up by age.
    INDEX `IDX_contact_received` (`receivedAt`),

    -- Read by account export and erasure.
    INDEX `IDX_contact_sender` (`senderEmail`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Messages sent with the contact form (#352). Deleted after the period set, by staff, or by account erasure.';
