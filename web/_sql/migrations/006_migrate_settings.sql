-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 006: settings
-- =============================================================================
-- Brings the old setting definitions (mwtools_mwlink.tblSettingsDictionary)
-- and the old setting values (mwtools_mwlink.tblSettings) into tblSettings.
-- Part of the old data move (#317, D-002, D-010); run after 001, normally
-- through web/_sql/move_old_data.php.
--
-- THE NEW SETTINGS ALWAYS WIN. An old setting comes across only when the new
-- site has no setting of that name at all. Before #317 an old value quietly
-- replaced the new one. Now the new one is kept and the old one is listed.
--
-- WHAT COMES ACROSS
--   each old definition  → a 'Default' row holding its default value
--   each old value       → a 'System' row (no reference, the same as every
--                          other System row here) or an 'Organisation' row for
--                          that organisation. An old System value's group is
--                          kept in the description.
--
-- WHAT DOES NOT, AND IS LISTED INSTEAD (tblLegacyImportSkipped):
--   setting-exists    the new site already has a setting with this name; it
--                     is not changed
--   user-scope        an old per-account value: it refers to an account by
--                     its old number, which means somebody else here
--   org-not-moved     an old per-organisation value whose organisation did not
--                     come across
--   duplicate-in-old  another old value would become the same row (for
--                     example two System values in different groups). A value
--                     brought by an earlier run always keeps the row;
--                     otherwise the one that sorts first (name|scope|group,
--                     exact characters) among those that can come across
--
-- SAFE TO RUN AGAIN: a setting brought across once is never brought again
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

DELETE FROM `tblLegacyImportSkipped`
WHERE `legacyTable` IN ('tblSettingsDictionary', 'tblSettings');

-- =========================================================================
-- Step 1: the old definitions, as Default rows
-- =========================================================================
-- setting-exists: the new site has its own setting of this name (any scope).
-- duplicate-in-old: an earlier run already brought a definition of this name
-- (for example spelt with other capitals in a fresher export); it is kept.
INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblSettingsDictionary', `k`.`legacyKey`, `k`.`reason`, `k`.`detail`
FROM (
    SELECT
        CONVERT(`old`.`settingsID` USING utf8mb4) AS `legacyKey`,
        CASE
            WHEN EXISTS (
                     SELECT 1 FROM `tblSettings` `n`
                     WHERE `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND NOT EXISTS (
                           SELECT 1 FROM `tblLegacyImportMap` `mn`
                           WHERE `mn`.`legacyTable` IN ('tblSettingsDictionary', 'tblSettings')
                             AND `mn`.`newKey` = CAST(`n`.`settingUID` AS CHAR)
                       )
                 )
            THEN 'setting-exists'
            WHEN EXISTS (
                     SELECT 1 FROM `tblSettings` `n`
                     INNER JOIN `tblLegacyImportMap` `mn`
                             ON `mn`.`legacyTable` = 'tblSettingsDictionary'
                            AND `mn`.`newKey` = CAST(`n`.`settingUID` AS CHAR)
                     WHERE `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'duplicate-in-old'
            ELSE NULL
        END AS `reason`,
        'The new site already has this setting; it was kept' AS `detail`
    FROM `mwtools_mwlink`.`tblSettingsDictionary` `old`
    WHERE NOT EXISTS (
              SELECT 1 FROM `tblLegacyImportMap` `m`
              WHERE `m`.`legacyTable` = 'tblSettingsDictionary'
                AND `m`.`legacyKey` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
          )
) `k`
WHERE `k`.`reason` IS NOT NULL;

INSERT INTO `tblSettings` (
    `settingID`,
    `settingScope`,
    `settingScopeRef`,
    `settingValue`,
    `settingDefault`,
    `settingValuesAllowed`,
    `settingDescription`,
    `settingDataType`,
    `isSensitive`,
    `createdAt`,
    `updatedAt`
)
SELECT
    `old`.`settingsID`,
    'Default',
    NULL,
    `old`.`settingsValueDefault`,
    `old`.`settingsValueDefault`,
    `old`.`settingValuesAllowed`,
    `old`.`settingsDesc`,
    'string',
    0,
    IFNULL(NULLIF(NULLIF(CAST(`old`.`settingsDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`settingsLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblSettingsDictionary` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblSettingsDictionary'
            AND `m`.`legacyKey` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblSettingsDictionary'
            AND `s`.`legacyKey` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
      );

INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblSettingsDictionary',
       CONVERT(`old`.`settingsID` USING utf8mb4),
       CAST(`n`.`settingUID` AS CHAR)
FROM `mwtools_mwlink`.`tblSettingsDictionary` `old`
INNER JOIN `tblSettings` `n`
        ON `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND `n`.`settingScope` = 'Default'
       AND `n`.`settingScopeRef` IS NULL
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblSettingsDictionary'
            AND `m`.`legacyKey` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblSettingsDictionary'
            AND `s`.`legacyKey` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
      );

-- =========================================================================
-- Step 2: the old values
-- =========================================================================
-- Each old value is known by its name, scope and group together.
INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblSettings', `k`.`legacyKey`, `k`.`reason`, NULL
FROM (
    SELECT
        CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) AS `legacyKey`,
        CASE
            WHEN `old`.`settingsScope` = 'User'
            THEN 'user-scope'
            WHEN `old`.`settingsScope` = 'Organisation'
                 AND NOT EXISTS (
                     SELECT 1 FROM `tblLegacyImportMap` `mo`
                     WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                       AND `mo`.`legacyKey` = CONVERT(IFNULL(`old`.`settingsGroup`, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'org-not-moved'
            WHEN EXISTS (
                     SELECT 1 FROM `tblSettings` `n`
                     WHERE `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND NOT EXISTS (
                           SELECT 1 FROM `tblLegacyImportMap` `mn`
                           WHERE `mn`.`legacyTable` IN ('tblSettingsDictionary', 'tblSettings')
                             AND `mn`.`newKey` = CAST(`n`.`settingUID` AS CHAR)
                       )
                 )
            THEN 'setting-exists'
            -- The row this value would become is already held by a value an
            -- earlier run brought (it always wins, whatever its group), or
            -- another old value becomes the same row and wins: one already
            -- brought, or one that can come across and sorts first. A value
            -- that is itself left behind never wins (#317 review).
            WHEN EXISTS (
                     SELECT 1
                     FROM `tblSettings` `n`
                     INNER JOIN `tblLegacyImportMap` `mn`
                             ON `mn`.`legacyTable` = 'tblSettings'
                            AND `mn`.`newKey` = CAST(`n`.`settingUID` AS CHAR)
                     WHERE `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND `n`.`settingScope` = CASE WHEN `old`.`settingsScope` = 'Organisation' THEN 'Organisation' ELSE 'System' END
                       AND `n`.`settingScopeRefKey` = CASE
                               WHEN `old`.`settingsScope` = 'Organisation'
                               THEN CONVERT(IFNULL(`old`.`settingsGroup`, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                               ELSE ''
                           END
                 )
                 OR EXISTS (
                     SELECT 1 FROM `mwtools_mwlink`.`tblSettings` `o2`
                     WHERE CONVERT(`o2`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                           = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND CASE WHEN `o2`.`settingsScope` = 'Organisation' THEN 'Organisation' ELSE 'System' END
                           = CASE WHEN `old`.`settingsScope` = 'Organisation' THEN 'Organisation' ELSE 'System' END
                       AND (
                               IFNULL(`old`.`settingsScope`, '') <> 'Organisation'
                               OR CONVERT(IFNULL(`o2`.`settingsGroup`, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                  = CONVERT(IFNULL(`old`.`settingsGroup`, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                           )
                       AND CONVERT(CONCAT_WS('|', `o2`.`settingsID`, IFNULL(`o2`.`settingsScope`, ''), IFNULL(`o2`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin <> CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
                       AND (
                               EXISTS (
                                   SELECT 1 FROM `tblLegacyImportMap` `m2`
                                   WHERE `m2`.`legacyTable` = 'tblSettings'
                                     AND `m2`.`legacyKey` = CONVERT(CONCAT_WS('|', `o2`.`settingsID`, IFNULL(`o2`.`settingsScope`, ''), IFNULL(`o2`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
                               )
                               OR (
                                   IFNULL(`o2`.`settingsScope`, '') <> 'User'
                                   AND (
                                       IFNULL(`o2`.`settingsScope`, '') <> 'Organisation'
                                       OR EXISTS (
                                           SELECT 1 FROM `tblLegacyImportMap` `mo2`
                                           WHERE `mo2`.`legacyTable` = 'tblCustomerOrg'
                                             AND `mo2`.`legacyKey` = CONVERT(IFNULL(`o2`.`settingsGroup`, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                       )
                                   )
                                   AND CONVERT(CONCAT_WS('|', `o2`.`settingsID`, IFNULL(`o2`.`settingsScope`, ''), IFNULL(`o2`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin < CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
                               )
                           )
                 )
            THEN 'duplicate-in-old'
            ELSE NULL
        END AS `reason`
    FROM `mwtools_mwlink`.`tblSettings` `old`
    WHERE NOT EXISTS (
              SELECT 1 FROM `tblLegacyImportMap` `m`
              WHERE `m`.`legacyTable` = 'tblSettings'
                AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
          )
) `k`
WHERE `k`.`reason` IS NOT NULL;

INSERT INTO `tblSettings` (
    `settingID`,
    `settingScope`,
    `settingScopeRef`,
    `settingValue`,
    `settingDescription`,
    `settingDataType`,
    `createdAt`,
    `updatedAt`
)
SELECT
    `old`.`settingsID`,
    CASE
        WHEN `old`.`settingsScope` = 'Organisation' THEN 'Organisation'
        ELSE 'System'
    END,
    CASE
        WHEN `old`.`settingsScope` = 'Organisation'
        THEN (SELECT MIN(`mo`.`newKey`) FROM `tblLegacyImportMap` `mo`
              WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                AND `mo`.`legacyKey` = CONVERT(`old`.`settingsGroup` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
        ELSE NULL
    END,
    `old`.`settingsValue`,
    CASE
        WHEN IFNULL(`old`.`settingsScope`, '') <> 'Organisation' AND `old`.`settingsGroup` IS NOT NULL AND `old`.`settingsGroup` <> ''
        THEN CONCAT('Brought from MWlink (old group: ', `old`.`settingsGroup`, ')')
        ELSE 'Brought from MWlink'
    END,
    'string',
    IFNULL(NULLIF(NULLIF(CAST(`old`.`settingsDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`settingsLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblSettings` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblSettings'
            AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblSettings'
            AND `s`.`legacyKey` = CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
      );

INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblSettings',
       CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4),
       CAST(`n`.`settingUID` AS CHAR)
FROM `mwtools_mwlink`.`tblSettings` `old`
INNER JOIN `tblSettings` `n`
        ON `n`.`settingID` = CONVERT(`old`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND (
               (`old`.`settingsScope` = 'Organisation'
                AND `n`.`settingScope` = 'Organisation'
                AND `n`.`settingScopeRef` = CONVERT(`old`.`settingsGroup` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
            OR (IFNULL(`old`.`settingsScope`, '') <> 'Organisation'
                AND `n`.`settingScope` = 'System'
                AND `n`.`settingScopeRef` IS NULL)
           )
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblSettings'
            AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblSettings'
            AND `s`.`legacyKey` = CONVERT(CONCAT_WS('|', `old`.`settingsID`, IFNULL(`old`.`settingsScope`, ''), IFNULL(`old`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
      );

COMMIT;

-- =========================================================================
-- Report
-- =========================================================================
SELECT 'Old data move 006 — settings' AS `report`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary`) AS `oldDefinitions`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettingsDictionary') AS `definitionsBroughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettingsDictionary') AS `definitionsKeptNew`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings`) AS `oldValues`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettings') AS `valuesBroughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettings') AS `valuesSkipped`;
