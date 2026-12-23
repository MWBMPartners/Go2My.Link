-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Saved contact-form messages (#352, D-067)
-- =============================================================================
-- Every message sent with the public contact form is saved here as well as
-- e-mailed. Only what the visitor typed is kept, with the time, whether the
-- e-mail went and which copy of the site took it (the live site and the test
-- sites share one database, D-029). No IP address, browser details or account
-- number are stored.
--
-- Read by the staff page /staff/contact-messages (global administrators) and
-- by account export and erasure, which match on the sender's address. Rows are
-- deleted by the clean-up of old records after retention.contact_message_months
-- (12; 0 means never), by a global administrator, or by account erasure.
--
-- @package    Go2My.Link
-- @subpackage Database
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
