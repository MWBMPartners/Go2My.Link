-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — What each test copy has changed (#158)
-- =============================================================================
-- The alpha, beta and release-candidate copies share the live database (D-029).
-- This table holds only what was deliberately changed on a test copy; anything
-- else follows live (D-070). PHP lays these rows over the live rows
-- (web/_functions/test_copy.php). The live tables are unchanged, and the live
-- copy never reads this table. Deleting a copy's rows puts it back to live.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      v1.0.0 — Launch (#158)
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblTestCopyValues` (
    `testCopyValueUID`      BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `copyName`              ENUM('alpha', 'beta', 'rc') NOT NULL
        COMMENT 'The test copy this difference belongs to',

    `dataKind`              VARCHAR(30)         NOT NULL
        COMMENT 'setting, wording, plan, plan_feature, feature or linkspage_design',

    `rowKey`                VARCHAR(255)        NOT NULL
        COMMENT 'Readable natural key of the live row, such as System|site.name',

    `changedColumns`        MEDIUMTEXT          NOT NULL
        COMMENT 'JSON object holding only the columns that differ from live; read in PHP',

    `changedByUserUID`      BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'Account that made the change, when one was signed in',

    `changedAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        COMMENT 'When the difference last changed (UTC)',

    `note`                  VARCHAR(255)        DEFAULT NULL
        COMMENT 'Optional note about why it was changed',

    PRIMARY KEY (`testCopyValueUID`),

    -- One difference per copy, kind of data and live row.
    UNIQUE KEY `UQ_test_copy_value` (`copyName`, `dataKind`, `rowKey`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='What each test copy has changed, laid over the live rows in PHP. The live copy never reads it (#158, D-056, D-070).';
