-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 057: who may use each test copy (#357, D-087)
-- =============================================================================
-- Creates tblTestCopyAccess and tblTestCopyHandOvers on an ALREADY-IMPORTED
-- database. Both statements are copied UNCHANGED from
-- web/_sql/schema/057_test_copy_access.sql.
--
-- RUN THIS BEFORE THE NEW CODE REACHES A TEST COPY, and apply seed
-- web/_sql/seeds/110_test_gate_translations.sql at the same time. Until the
-- table exists, a test copy lets in global administrators only, and the staff
-- page says the list cannot be read. The live site does not use either table.
--
-- Fresh installs do not need this file. Safe to run more than once, on MySQL
-- 8.4 and MariaDB 11.4: CREATE TABLE IF NOT EXISTS does nothing when the
-- table is already there.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      v1.0.0 — Launch (#357)
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblTestCopyAccess` (
    `testCopyAccessUID`     BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `userUID`               BIGINT UNSIGNED     NOT NULL
        COMMENT 'The account named for the test copy',

    `copyName`              ENUM('alpha', 'beta', 'rc') NOT NULL
        COMMENT 'The test copy the account may use',

    `grantedByUserUID`      BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'The global administrator who added the name; NULL once that account is erased',

    `grantedAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When the name was added (UTC)',

    PRIMARY KEY (`testCopyAccessUID`),

    -- One name per account and copy; also read by the gate on every request.
    UNIQUE KEY `UQ_test_copy_access` (`userUID`, `copyName`),

    -- Read by account erasure.
    INDEX `IDX_test_copy_access_granted_by` (`grantedByUserUID`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Who may use each test copy, besides global administrators (#357, D-087). Removed by staff or account erasure.';

CREATE TABLE IF NOT EXISTS `tblTestCopyHandOvers` (
    `handOverUID`           BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `tokenHash`             CHAR(64)            NOT NULL
        COMMENT 'SHA-256 of the random part of the hand-over; the hand-over itself is never stored',

    `userUID`               BIGINT UNSIGNED     NOT NULL
        COMMENT 'The account being handed over',

    `copyName`              ENUM('alpha', 'beta', 'rc') NOT NULL
        COMMENT 'The test copy it is for',

    `targetHost`            VARCHAR(253)        NOT NULL
        COMMENT 'The one address it may be used on, such as alpha.admin.go2my.link',

    `createdAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When it was made (UTC)',

    `expiresAt`             DATETIME            NOT NULL
        COMMENT 'When it stops working (UTC), about one minute after it was made',

    `usedAt`                DATETIME            DEFAULT NULL
        COMMENT 'When it was used; it works only once',

    PRIMARY KEY (`handOverUID`),

    -- Looked up when it is used.
    UNIQUE KEY `UQ_test_copy_hand_over_token` (`tokenHash`),

    -- Read by account erasure and when a name is removed.
    INDEX `IDX_test_copy_hand_over_user` (`userUID`),

    -- Read when old hand-overs are tidied away.
    INDEX `IDX_test_copy_hand_over_expires` (`expiresAt`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='One-time hand-overs of a sign-in between a test copy''s addresses (#357). Kept one day after they expire.';
