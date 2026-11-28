-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 003: categories
-- =============================================================================
-- Brings the old link categories (mwtools_mwlink.tblCategories) into
-- tblCategories, each under its organisation ('[default]' when it has none).
-- Part of the old data move (#317, D-002, D-010); run after 001, normally
-- through web/_sql/move_old_data.php.
--
-- An empty old name becomes the category's ID (the verification script lists
-- those).
--
-- WHAT DOES NOT COME ACROSS, AND IS LISTED INSTEAD (tblLegacyImportSkipped):
--   no-id          the old category has no ID
--   org-not-moved  its organisation did not come across (step 001)
--   id-taken       a category made in the new site already has this ID in
--                  the same organisation; it is not changed
--
-- SAFE TO RUN AGAIN: a category brought across once is never brought again
-- and never overwritten from the old data (a later change in an updated
-- export is listed by the verification, section 3a).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      Phase 1; made safe and re-runnable in #317
-- =============================================================================

SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';
SET time_zone = '+00:00';
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- MariaDB only: switch off its subquery cache for this session. MariaDB can
-- reuse a subquery's answer for another row whose old value differs only in
-- capitals (FX_ZED and fx_zed), which would give one account the other's
-- answer. MySQL has no such cache, so nothing changes there.
SET @g2ml_engine_sql = IF(VERSION() LIKE '%MariaDB%', 'SET SESSION optimizer_switch = ''subquery_cache=off''', 'DO 0');
PREPARE g2ml_engine_statement FROM @g2ml_engine_sql;
EXECUTE g2ml_engine_statement;
DEALLOCATE PREPARE g2ml_engine_statement;

-- Safety check (the same in every data-move file).
SET @g2ml_move_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') = 1
    AND (SELECT COUNT(*) FROM information_schema.TABLES
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportSkipped') = 1
    AND DATABASE() <> 'mwtools_mwlink',
    'DO 0',
    'SELECT 1 FROM `STOP: select the new database and run step 000 first`'
);
PREPARE g2ml_move_statement FROM @g2ml_move_sql;
EXECUTE g2ml_move_statement;
DEALLOCATE PREPARE g2ml_move_statement;

START TRANSACTION;

-- =========================================================================
-- Step 1: the old categories that cannot come across, and why
-- =========================================================================
DELETE FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCategories';

INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblCategories', `k`.`legacyKey`, `k`.`reason`, NULL
FROM (
    SELECT
        CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) AS `legacyKey`,
        CASE
            WHEN `old`.`categoryID` IS NULL OR TRIM(`old`.`categoryID`) = ''
            THEN 'no-id'
            WHEN NULLIF(`old`.`custOrgHandle`, '') IS NOT NULL
                 AND NOT EXISTS (
                     SELECT 1 FROM `tblLegacyImportMap` `mo`
                     WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                       AND `mo`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'org-not-moved'
            WHEN EXISTS (
                     SELECT 1 FROM `tblCategories` `n`
                     WHERE `n`.`categoryID` = CONVERT(`old`.`categoryID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`custOrgHandle`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'id-taken'
            ELSE NULL
        END AS `reason`
    FROM `mwtools_mwlink`.`tblCategories` `old`
    WHERE NOT EXISTS (
              SELECT 1 FROM `tblLegacyImportMap` `m`
              WHERE `m`.`legacyTable` = 'tblCategories'
                AND `m`.`legacyKey` = CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
          )
) `k`
WHERE `k`.`reason` IS NOT NULL;

-- =========================================================================
-- Step 2: bring the others across
-- =========================================================================
INSERT INTO `tblCategories` (
    `categoryID`,
    `orgHandle`,
    `categoryName`,
    `categoryDescription`,
    `categoryFallbackURL`,
    `isActive`,
    `createdAt`,
    `updatedAt`
)
SELECT
    `old`.`categoryID`,
    CASE
        WHEN NULLIF(`old`.`custOrgHandle`, '') IS NULL THEN '[default]'
        -- the organisation's own spelling of its handle (old rows may name it
        -- in other capitals, which the old database treated as the same)
        ELSE (SELECT MIN(`mo`.`newKey`) FROM `tblLegacyImportMap` `mo`
              WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                AND `mo`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    END,
    -- The name is required here; an empty old name becomes the ID.
    CASE
        WHEN `old`.`categoryName` IS NULL OR TRIM(`old`.`categoryName`) = ''
        THEN `old`.`categoryID`
        ELSE `old`.`categoryName`
    END,
    `old`.`categoryDesc`,
    `old`.`categoryFallbackURL`,
    1,
    IFNULL(NULLIF(NULLIF(CAST(`old`.`custDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`custLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblCategories` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCategories'
            AND `m`.`legacyKey` = CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCategories'
            AND `s`.`legacyKey` = CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
      );

-- Record what was brought across (the same rows as step 2).
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblCategories',
       CONVERT(`old`.`categoryID` USING utf8mb4),
       CAST(`n`.`categoryUID` AS CHAR)
FROM `mwtools_mwlink`.`tblCategories` `old`
INNER JOIN `tblCategories` `n`
        ON `n`.`categoryID` = CONVERT(`old`.`categoryID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND `n`.`orgHandle`  = CONVERT(IFNULL(NULLIF(`old`.`custOrgHandle`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCategories'
            AND `m`.`legacyKey` = CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCategories'
            AND `s`.`legacyKey` = CONVERT(IFNULL(`old`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
      );

COMMIT;

-- =========================================================================
-- Report
-- =========================================================================
SELECT 'Old data move 003 — categories' AS `report`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCategories`) AS `oldRows`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCategories') AS `broughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCategories') AS `skipped`;
