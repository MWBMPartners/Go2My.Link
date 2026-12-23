-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Who may use each test copy (#357, D-087)
-- =============================================================================
-- The alpha, beta and release-candidate copies share the live database
-- (D-029), so only named people may use them. Global administrators always
-- may; anyone else needs a row in tblTestCopyAccess for that copy. Staff add
-- and remove names on the dashboard page /staff/test-access.
--
-- tblTestCopyHandOvers holds one-time hand-overs of a sign-in from a copy's
-- main test site to its other addresses (dashboard, short links, LinksPage).
-- Only a fingerprint of each is stored; each works once, for about a minute.
--
-- The live copy never reads either table. The rules are in
-- web/_functions/test_gate.php.
--
-- @package    Go2My.Link
-- @subpackage Database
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
