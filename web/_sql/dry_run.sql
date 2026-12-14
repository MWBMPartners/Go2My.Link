-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🧪 Go2My.Link — Old data move: the check before moving (dry run)
-- ============================================================================
--
-- READ-ONLY. Changes nothing in either database. Run it before the old data
-- move (#317), and again whenever an updated export of the old data arrives
-- (D-018). web/_sql/move_old_data.php always runs it first and will not move
-- anything when it stops.
--
-- WHY IT IS SO STRICT. Nothing in this repository describes the old MWlink
-- tables except the move scripts themselves. Every table, column and kind of
-- value listed below is what those scripts ASSUME. Nobody has checked them
-- against the real old database yet (the export is still to come, D-010).
-- So this file checks each one precisely, and STOPS WITH AN ERROR, naming
-- the problem, when the old database is not shaped the way the scripts need.
-- A stop here is the safe outcome: the move would otherwise fail half-way or,
-- worse, copy something wrongly.
--
-- IT STOPS WHEN (each with a table of results above the error):
--   1. the old database cannot be found, or the selected database is not a
--      Go2My.Link database (select the new database first);
--   2. a table or column the move reads is missing, or holds the wrong kind
--      of value (for example a date column that is not a date);
--   3. a key the move relies on is empty or repeated (an organisation handle
--      or short web address, a username, a category ID, a setting name, a
--      link number, an activity number);
--   4. an old value is longer than the new column it goes into, counting
--      the "[Migrated from MWlink]" put in front of notes. Nothing is ever
--      cut short (owner decision D-018), so the column must be made bigger,
--      or the value dealt with, first;
--   5. an old column no script reads looks as if it says whether a link,
--      account, organisation or category is switched off, deleted,
--      suspended or confirmed (its name holds a word such as active,
--      status, deleted or verified), and nobody has accepted it with
--      --accept-columns. Accounts arrive switched on and confirmed whatever
--      it says (owner decision D-034); links are switched on too, so a link
--      column must be read first (see section 2).
--   6. some old history rows' request data (logReqData, copied exactly,
--      D-018) holds a password-like word and nobody has accepted that with
--      --accept-request-data (only the COUNT is shown, never a value).
-- IT ALSO LISTS, WITHOUT STOPPING: the old columns no script reads (the real
-- export may hold, for example, a column saying who made each link), and the
-- rows the move will leave behind and list (the reasons are in
-- docs/MIGRATION_PLAN.md).
--
-- HOW TO RUN IT
--   The program:  php web/_sql/move_old_data.php --old-db=OLD_NAME --step=check
--   By hand:      select the NEW database, then run this file. The old
--                 database is written below as `mwtools_mwlink`; with any
--                 other name, use the program (it swaps the name in), or its
--                 --write-sql option to get copies with the name filled in.
--
-- If you change a list below, change its second copy too: the unit test
-- tests/unit/legacy_data_move_test.php checks that each pair is identical,
-- and that the test copy of the old tables matches the first list.
--
-- @version    1.0.0
-- @since      Phase 6; made precise and loud in #317
-- ============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

-- MariaDB only: switch off its subquery cache for this session. MariaDB can
-- reuse a subquery's answer for another row whose old value differs only in
-- capitals (FX_ZED and fx_zed), which would give one account the other's
-- answer. MySQL has no such cache, so nothing changes there.
SET @g2ml_engine_sql = IF(VERSION() LIKE '%MariaDB%', 'SET SESSION optimizer_switch = ''subquery_cache=off''', 'DO 0');
PREPARE g2ml_engine_statement FROM @g2ml_engine_sql;
EXECUTE g2ml_engine_statement;
DEALLOCATE PREPARE g2ml_engine_statement;

SELECT '=== OLD DATA MOVE — DRY RUN ===' AS `section`,
       DATABASE() AS `newDatabase`,
       'mwtools_mwlink' AS `oldDatabase`;

-- ============================================================================
-- 1. Both databases
-- ============================================================================
SELECT '1. Databases' AS `section`,
       (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` = 'mwtools_mwlink') AS `oldDatabaseFound`,
       (SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') AS `newDatabaseIsGo2MyLink`;

SET @g2ml_dry_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'sharedShortCode') = 1
    AND DATABASE() <> 'mwtools_mwlink',
    'DO 0',
    'SELECT 1 FROM `STOP: select the new Go2My.Link database first`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

SET @g2ml_dry_sql = IF(
    (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` = 'mwtools_mwlink') = 1,
    'DO 0',
    'SELECT 1 FROM `STOP: the old database cannot be found`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

-- Every table in the old database, for the record (the move reads seven of
-- them; tblQRCodes, tblLicenses and tblCustomerAPIs stay behind on purpose,
-- see docs/DATABASE.md).
SELECT '1. Old tables' AS `section`,
       `TABLE_NAME` AS `oldTable`,
       `ENGINE` AS `engine`,
       `TABLE_COLLATION` AS `collation`,
       `TABLE_ROWS` AS `roughRowCount`
FROM information_schema.TABLES
WHERE `TABLE_SCHEMA` = 'mwtools_mwlink'
ORDER BY `TABLE_NAME`;

-- ============================================================================
-- 2. Every table and column the move reads, and the kind of value it needs
-- ============================================================================
-- kind: key    text that identifies the row (must not be binary)
--       text   copied as text (must not be binary, so it can be copied exactly)
--       number a whole number (link and activity numbers)
--       flag   a whole number used as yes (1) or no (0)
--       date   a date or date and time
--       exact-date  a date and time with no fractions of a second (they
--              would be rounded, and the activity history is copied exactly,
--              D-018)
SELECT '2. Old shape' AS `section`,
       `e`.`oldTable`,
       `e`.`oldColumn`,
       `e`.`kind`,
       `c`.`COLUMN_TYPE` AS `oldType`,
       `c`.`CHARACTER_SET_NAME` AS `oldCharacterSet`,
       CASE
           WHEN `c`.`COLUMN_NAME` IS NULL THEN 'MISSING'
           WHEN `e`.`kind` IN ('number', 'flag')
                AND `c`.`DATA_TYPE` NOT IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint')
           THEN 'WRONG TYPE: must be a whole number'
           WHEN `e`.`kind` IN ('date', 'exact-date')
                AND `c`.`DATA_TYPE` NOT IN ('date', 'datetime', 'timestamp')
           THEN 'WRONG TYPE: must be a date'
           WHEN `e`.`kind` = 'exact-date' AND `c`.`DATA_TYPE` NOT IN ('datetime', 'timestamp')
           THEN 'WRONG TYPE: must be a date and time'
           WHEN `e`.`kind` = 'exact-date' AND IFNULL(`c`.`DATETIME_PRECISION`, 0) > 0
           THEN 'WRONG TYPE: fractions of a second would be rounded'
           WHEN `e`.`kind` IN ('key', 'text')
                AND `c`.`DATA_TYPE` IN ('binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon')
           THEN 'WRONG TYPE: binary, so it cannot be copied as text exactly'
           ELSE 'ok'
       END AS `status`
FROM (
-- BEGIN LIST: old columns
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'key' AS `kind`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDateCreated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgLastUpdated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custAdminUsername', 'text'
        UNION ALL SELECT 'tblCustomers', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'key'
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'text'
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'text'
        UNION ALL SELECT 'tblCustomers', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCustomers', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblCategories', 'categoryID', 'key'
        UNION ALL SELECT 'tblCategories', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryName', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'text'
        UNION ALL SELECT 'tblCategories', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCategories', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlUID', 'number'
        UNION ALL SELECT 'tblShortURLs', 'urlOrgID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'text'
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlValidateRedirURL', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'allowLinksPage', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'urlStartDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlEndDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDateAdded', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlLastUpdated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettings', 'settingsScope', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblActivityLog', 'logUID', 'number'
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorType', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorDebug', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logUser', 'text'
        UNION ALL SELECT 'tblActivityLog', 'custAPIKey', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolVersion', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolDevStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logLicenseID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'activityStart', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'toolVerBuildTime', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'logReqIPHex', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqData', 'text'
        UNION ALL SELECT 'tblActivityLog', 'requestLastUpdate', 'exact-date'
-- END LIST: old columns
) `e`
LEFT JOIN information_schema.COLUMNS `c`
       ON `c`.`TABLE_SCHEMA` = 'mwtools_mwlink'
      AND `c`.`TABLE_NAME`   = `e`.`oldTable`
      AND `c`.`COLUMN_NAME`  = `e`.`oldColumn`
ORDER BY CASE WHEN `c`.`COLUMN_NAME` IS NULL THEN 0 ELSE 1 END, `e`.`oldTable`, `e`.`oldColumn`;

-- The old columns that no script reads. Not a problem by itself, but look
-- at them: one may hold something the move should bring (for example who
-- made each link), or something it must not (old plain-text passwords stay
-- behind on purpose).
SELECT '2. Old columns the move does not read' AS `section`,
       `c`.`TABLE_NAME` AS `oldTable`,
       `c`.`COLUMN_NAME` AS `oldColumn`,
       `c`.`COLUMN_TYPE` AS `oldType`
FROM information_schema.COLUMNS `c`
WHERE `c`.`TABLE_SCHEMA` = 'mwtools_mwlink'
  AND `c`.`TABLE_NAME` IN ('tblCustomerOrg', 'tblCustomers', 'tblCategories', 'tblShortURLs', 'tblSettingsDictionary', 'tblSettings', 'tblActivityLog')
  AND NOT EXISTS (
        SELECT 1
        FROM (
-- BEGIN LIST: old columns
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'key' AS `kind`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDateCreated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgLastUpdated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custAdminUsername', 'text'
        UNION ALL SELECT 'tblCustomers', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'key'
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'text'
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'text'
        UNION ALL SELECT 'tblCustomers', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCustomers', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblCategories', 'categoryID', 'key'
        UNION ALL SELECT 'tblCategories', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryName', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'text'
        UNION ALL SELECT 'tblCategories', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCategories', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlUID', 'number'
        UNION ALL SELECT 'tblShortURLs', 'urlOrgID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'text'
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlValidateRedirURL', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'allowLinksPage', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'urlStartDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlEndDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDateAdded', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlLastUpdated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettings', 'settingsScope', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblActivityLog', 'logUID', 'number'
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorType', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorDebug', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logUser', 'text'
        UNION ALL SELECT 'tblActivityLog', 'custAPIKey', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolVersion', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolDevStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logLicenseID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'activityStart', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'toolVerBuildTime', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'logReqIPHex', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqData', 'text'
        UNION ALL SELECT 'tblActivityLog', 'requestLastUpdate', 'exact-date'
-- END LIST: old columns
        ) `e`
        WHERE `e`.`oldTable` = `c`.`TABLE_NAME`
          AND `e`.`oldColumn` = `c`.`COLUMN_NAME`
  )
ORDER BY `c`.`TABLE_NAME`, `c`.`ORDINAL_POSITION`;

-- An old column no script reads whose name suggests it says whether a row
-- is switched off, deleted, suspended or confirmed STOPS the move (#317
-- review), until someone has looked at it:
--   - an ACCOUNT column (tblCustomers): accounts arrive switched on and with
--     their email treated as confirmed, whatever such a column says (owner
--     decision D-034, which rules out importing accounts switched off). So
--     the answer is NOT to switch accounts off: look at what it says, and
--     accept it (below), or raise it with the owner if it shows something
--     D-034 did not foresee (for example deleted accounts);
--   - a LINK, ORGANISATION or CATEGORY column: the move switches every one
--     on. Read what the column says: teach 004 (or 001, 003) to use it, or
--     accept it as harmless (below).
-- To accept columns without editing this file, name them, as TABLE.COLUMN
-- separated by commas, with the program's
--   --accept-columns=tblCustomers.custIsActive,tblShortURLs.urlStatus
-- or, by hand, put this in front of this file in the same run:
--   SET @g2ml_dry_accept_columns = 'tblCustomers.custIsActive';
SELECT '2. Old columns that may switch rows off' AS `section`,
       `c`.`TABLE_NAME` AS `oldTable`,
       `c`.`COLUMN_NAME` AS `oldColumn`,
       `c`.`COLUMN_TYPE` AS `oldType`,
       CASE
           WHEN FIND_IN_SET(CONCAT(`c`.`TABLE_NAME`, '.', `c`.`COLUMN_NAME`), IFNULL(@g2ml_dry_accept_columns, '')) > 0
           THEN 'accepted'
           WHEN `c`.`TABLE_NAME` = 'tblCustomers'
           THEN 'PROBLEM: accounts arrive switched on and confirmed whatever it says (D-034); look at it, then accept it'
           ELSE 'PROBLEM: the move switches every row on; read it, then teach the move to use it or accept it'
       END AS `status`
FROM information_schema.COLUMNS `c`
WHERE `c`.`TABLE_SCHEMA` = 'mwtools_mwlink'
  AND `c`.`TABLE_NAME` IN ('tblCustomerOrg', 'tblCustomers', 'tblCategories', 'tblShortURLs')
  AND LOWER(`c`.`COLUMN_NAME`) REGEXP 'activ|enabl|disabl|status|delet|remov|suspend|verif|confirm|block|banned|lock|hidden|archiv|approv|valid|publish|expir'
  AND NOT EXISTS (
        SELECT 1
        FROM (
-- BEGIN LIST: old columns
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'key' AS `kind`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDateCreated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgLastUpdated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custAdminUsername', 'text'
        UNION ALL SELECT 'tblCustomers', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'key'
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'text'
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'text'
        UNION ALL SELECT 'tblCustomers', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCustomers', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblCategories', 'categoryID', 'key'
        UNION ALL SELECT 'tblCategories', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryName', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'text'
        UNION ALL SELECT 'tblCategories', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCategories', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlUID', 'number'
        UNION ALL SELECT 'tblShortURLs', 'urlOrgID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'text'
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlValidateRedirURL', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'allowLinksPage', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'urlStartDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlEndDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDateAdded', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlLastUpdated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettings', 'settingsScope', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblActivityLog', 'logUID', 'number'
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorType', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorDebug', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logUser', 'text'
        UNION ALL SELECT 'tblActivityLog', 'custAPIKey', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolVersion', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolDevStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logLicenseID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'activityStart', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'toolVerBuildTime', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'logReqIPHex', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqData', 'text'
        UNION ALL SELECT 'tblActivityLog', 'requestLastUpdate', 'exact-date'
-- END LIST: old columns
        ) `e`
        WHERE `e`.`oldTable` = `c`.`TABLE_NAME`
          AND `e`.`oldColumn` = `c`.`COLUMN_NAME`
  )
ORDER BY `c`.`TABLE_NAME`, `c`.`ORDINAL_POSITION`;

SET @g2ml_dry_flags = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS `c`
    WHERE `c`.`TABLE_SCHEMA` = 'mwtools_mwlink'
      AND `c`.`TABLE_NAME` IN ('tblCustomerOrg', 'tblCustomers', 'tblCategories', 'tblShortURLs')
      AND LOWER(`c`.`COLUMN_NAME`) REGEXP 'activ|enabl|disabl|status|delet|remov|suspend|verif|confirm|block|banned|lock|hidden|archiv|approv|valid|publish|expir'
      -- The only column the move reads whose name matches; if a read column
      -- is ever added that matches too, add it here as well.
      AND `c`.`COLUMN_NAME` NOT IN ('urlValidateRedirURL')
      AND FIND_IN_SET(CONCAT(`c`.`TABLE_NAME`, '.', `c`.`COLUMN_NAME`), IFNULL(@g2ml_dry_accept_columns, '')) = 0
);

-- Stop here when anything above is not 'ok'.
SET @g2ml_dry_problems = (
    SELECT COUNT(*)
    FROM (
-- BEGIN LIST: old columns
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'key' AS `kind`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDateCreated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgLastUpdated', 'date'
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'text'
        UNION ALL SELECT 'tblCustomerOrg', 'custAdminUsername', 'text'
        UNION ALL SELECT 'tblCustomers', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'key'
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'text'
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'text'
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'text'
        UNION ALL SELECT 'tblCustomers', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCustomers', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblCategories', 'categoryID', 'key'
        UNION ALL SELECT 'tblCategories', 'custOrgHandle', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryName', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'text'
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'text'
        UNION ALL SELECT 'tblCategories', 'custDateCreated', 'date'
        UNION ALL SELECT 'tblCategories', 'custLastUpdated', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlUID', 'number'
        UNION ALL SELECT 'tblShortURLs', 'urlOrgID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'text'
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'text'
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlValidateRedirURL', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'allowLinksPage', 'flag'
        UNION ALL SELECT 'tblShortURLs', 'urlStartDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlEndDate', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'text'
        UNION ALL SELECT 'tblShortURLs', 'urlDateAdded', 'date'
        UNION ALL SELECT 'tblShortURLs', 'urlLastUpdated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'text'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsID', 'key'
        UNION ALL SELECT 'tblSettings', 'settingsScope', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'text'
        UNION ALL SELECT 'tblSettings', 'settingsDateCreated', 'date'
        UNION ALL SELECT 'tblSettings', 'settingsLastUpdated', 'date'
        UNION ALL SELECT 'tblActivityLog', 'logUID', 'number'
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorCode', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorType', 'text'
        UNION ALL SELECT 'tblActivityLog', 'errorDebug', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logUser', 'text'
        UNION ALL SELECT 'tblActivityLog', 'custAPIKey', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolVersion', 'text'
        UNION ALL SELECT 'tblActivityLog', 'toolDevStatus', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logLicenseID', 'text'
        UNION ALL SELECT 'tblActivityLog', 'activityStart', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'toolVerBuildTime', 'exact-date'
        UNION ALL SELECT 'tblActivityLog', 'logReqIPHex', 'text'
        UNION ALL SELECT 'tblActivityLog', 'logReqData', 'text'
        UNION ALL SELECT 'tblActivityLog', 'requestLastUpdate', 'exact-date'
-- END LIST: old columns
    ) `e`
    LEFT JOIN information_schema.COLUMNS `c`
           ON `c`.`TABLE_SCHEMA` = 'mwtools_mwlink'
          AND `c`.`TABLE_NAME`   = `e`.`oldTable`
          AND `c`.`COLUMN_NAME`  = `e`.`oldColumn`
    WHERE `c`.`COLUMN_NAME` IS NULL
       OR (`e`.`kind` IN ('number', 'flag')
           AND `c`.`DATA_TYPE` NOT IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint'))
       OR (`e`.`kind` IN ('date', 'exact-date')
           AND `c`.`DATA_TYPE` NOT IN ('date', 'datetime', 'timestamp'))
       OR (`e`.`kind` = 'exact-date' AND `c`.`DATA_TYPE` NOT IN ('datetime', 'timestamp'))
       OR (`e`.`kind` = 'exact-date' AND IFNULL(`c`.`DATETIME_PRECISION`, 0) > 0)
       OR (`e`.`kind` IN ('key', 'text')
           AND `c`.`DATA_TYPE` IN ('binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon'))
);

SET @g2ml_dry_sql = IF(
    @g2ml_dry_problems = 0 AND @g2ml_dry_flags = 0,
    'DO 0',
    'SELECT 1 FROM `STOP: the old tables are not shaped as expected (see above)`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

-- ============================================================================
-- 3. Keys the move relies on: none empty, none repeated
-- ============================================================================
-- "ignoring capitals": the new database treats Acme and acme as the same.
SELECT '3. Keys' AS `section`, `k`.`check`, `k`.`found`,
       CASE WHEN `k`.`found` = 0 THEN 'ok' ELSE 'PROBLEM' END AS `status`
FROM (
    SELECT 'Organisations with no handle' AS `check`,
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`
            WHERE `custOrgHandle` IS NULL OR TRIM(`custOrgHandle`) = '') AS `found`
    UNION ALL
    SELECT 'Organisation handles used twice (ignoring capitals)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg`
                GROUP BY CONVERT(`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Short web addresses used by two organisations (ignoring capitals)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg`
                WHERE `custOrgShortURLDomain` IS NOT NULL AND TRIM(`custOrgShortURLDomain`) <> ''
                GROUP BY CONVERT(`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Account usernames used twice (exactly)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblCustomers`
                WHERE `custUsername` IS NOT NULL AND TRIM(`custUsername`) <> ''
                GROUP BY CONVERT(`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Category IDs used twice (ignoring capitals)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblCategories`
                WHERE `categoryID` IS NOT NULL AND TRIM(`categoryID`) <> ''
                GROUP BY CONVERT(`categoryID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Links with no number',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` WHERE `urlUID` IS NULL)
    UNION ALL
    SELECT 'Link numbers used twice',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs`
                GROUP BY `urlUID` HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Setting definitions with no name',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary`
            WHERE `settingsID` IS NULL OR TRIM(`settingsID`) = '')
    UNION ALL
    SELECT 'Setting definitions used twice (ignoring capitals)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblSettingsDictionary`
                GROUP BY CONVERT(`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Setting values with no name',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings`
            WHERE `settingsID` IS NULL OR TRIM(`settingsID`) = '')
    UNION ALL
    SELECT 'Setting values used twice (same name, scope and group)',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblSettings`
                GROUP BY CONVERT(CONCAT_WS('|', `settingsID`, IFNULL(`settingsScope`, ''), IFNULL(`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
                HAVING COUNT(*) > 1) `d`)
    UNION ALL
    SELECT 'Activity rows with no number',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog` WHERE `logUID` IS NULL)
    UNION ALL
    SELECT 'Activity numbers used twice',
           (SELECT COUNT(*) FROM (
                SELECT 1 FROM `mwtools_mwlink`.`tblActivityLog`
                GROUP BY `logUID` HAVING COUNT(*) > 1) `d`)
) `k`;

-- ============================================================================
-- 4. Every old value fits its new column (nothing is ever cut short, D-018)
-- ============================================================================
-- The longest value in each old column, worked out once per table. Counted
-- in characters, or in bytes for a column that goes into a TEXT column
-- (whose limit is in bytes).
SELECT
       MAX(CHAR_LENGTH(CONVERT(`custOrgHandle` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custOrgName` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custOrgURL` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custOrgDomain` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custOrgFallbackURL` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custOrgShortURLDomain` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblCustomerOrg`
INTO @g2ml_dry_len_customerorg_custorghandle,
     @g2ml_dry_len_customerorg_custorgname,
     @g2ml_dry_len_customerorg_custorgurl,
     @g2ml_dry_len_customerorg_custorgdomain,
     @g2ml_dry_len_customerorg_custorgfallbackurl,
     @g2ml_dry_len_customerorg_custorgshorturldomain;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`custUsername` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custContactEmail` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custFirstName` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`custLastName` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblCustomers`
INTO @g2ml_dry_len_customers_custusername,
     @g2ml_dry_len_customers_custcontactemail,
     @g2ml_dry_len_customers_custfirstname,
     @g2ml_dry_len_customers_custlastname;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`categoryID` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`categoryName` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`categoryFallbackURL` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblCategories`
INTO @g2ml_dry_len_categories_categoryid,
     @g2ml_dry_len_categories_categoryname,
     @g2ml_dry_len_categories_categoryfallbackurl;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`urlID` USING utf8mb4))),
       MAX(LENGTH(CONVERT(`urlLong` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`urlRedirAlias` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`urlDescription` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`categoryID` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`utmSource` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`utmMedium` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`utmCampaign` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`utmTerm` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`utmContent` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblShortURLs`
INTO @g2ml_dry_len_shorturls_urlid,
     @g2ml_dry_len_shorturls_urllong,
     @g2ml_dry_len_shorturls_urlrediralias,
     @g2ml_dry_len_shorturls_urldescription,
     @g2ml_dry_len_shorturls_categoryid,
     @g2ml_dry_len_shorturls_utmsource,
     @g2ml_dry_len_shorturls_utmmedium,
     @g2ml_dry_len_shorturls_utmcampaign,
     @g2ml_dry_len_shorturls_utmterm,
     @g2ml_dry_len_shorturls_utmcontent;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`settingsID` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`settingsValueDefault` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblSettingsDictionary`
INTO @g2ml_dry_len_settingsdictionary_settingsid,
     @g2ml_dry_len_settingsdictionary_settingsvaluedefault;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`settingsID` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`settingsGroup` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblSettings`
INTO @g2ml_dry_len_settings_settingsid,
     @g2ml_dry_len_settings_settingsgroup;

SELECT
       MAX(CHAR_LENGTH(CONVERT(`logAction` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logStatus` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logRequestShortCode` USING utf8mb4))),
       MAX(LENGTH(CONVERT(`logDestinationURL` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logRequestDomain` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logInitiatingURL` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logInitiatingMethod` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logReqRefURL` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logReqUserAgent` USING utf8mb4))),
       MAX(CHAR_LENGTH(CONVERT(`logReqIP` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblActivityLog`
INTO @g2ml_dry_len_activitylog_logaction,
     @g2ml_dry_len_activitylog_logstatus,
     @g2ml_dry_len_activitylog_logrequestshortcode,
     @g2ml_dry_len_activitylog_logdestinationurl,
     @g2ml_dry_len_activitylog_logrequestdomain,
     @g2ml_dry_len_activitylog_loginitiatingurl,
     @g2ml_dry_len_activitylog_loginitiatingmethod,
     @g2ml_dry_len_activitylog_logreqrefurl,
     @g2ml_dry_len_activitylog_logrequseragent,
     @g2ml_dry_len_activitylog_logreqip;

-- The notes get "[Migrated from MWlink] " (and, for accounts, a sentence
-- about the password) put in front, so those are measured with it. These
-- and the settings' text go into TEXT columns, so they are counted in bytes.
SELECT MAX(LENGTH(CONCAT('[Migrated from MWlink] ', CONVERT(IFNULL(`custOrgNotes`, '') USING utf8mb4))))
FROM `mwtools_mwlink`.`tblCustomerOrg`
INTO @g2ml_dry_len_customerorg_custorgnotes_prefixed;

SELECT MAX(LENGTH(CONCAT('[Migrated from MWlink] Password force-reset required. ', CONVERT(IFNULL(`custNotes`, '') USING utf8mb4))))
FROM `mwtools_mwlink`.`tblCustomers`
INTO @g2ml_dry_len_customers_custnotes_prefixed;

SELECT MAX(LENGTH(CONVERT(`categoryDesc` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblCategories`
INTO @g2ml_dry_len_categories_categorydesc;

SELECT MAX(LENGTH(CONCAT('[Migrated from MWlink] ', CONVERT(IFNULL(`urlNotes`, '') USING utf8mb4))))
FROM `mwtools_mwlink`.`tblShortURLs`
INTO @g2ml_dry_len_shorturls_urlnotes_prefixed;

SELECT MAX(LENGTH(CONVERT(`settingValuesAllowed` USING utf8mb4))),
       MAX(LENGTH(CONVERT(`settingsDesc` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblSettingsDictionary`
INTO @g2ml_dry_len_settingsdictionary_settingvaluesallowed,
     @g2ml_dry_len_settingsdictionary_settingsdesc;

SELECT MAX(LENGTH(CONVERT(`settingsValue` USING utf8mb4)))
FROM `mwtools_mwlink`.`tblSettings`
INTO @g2ml_dry_len_settings_settingsvalue;

SELECT '4. Lengths' AS `section`,
       `p`.`oldTable`,
       `p`.`oldColumn`,
       CONCAT(`p`.`newTable`, '.', `p`.`newColumn`) AS `goesInto`,
       `p`.`longest`,
       CASE WHEN `n`.`DATA_TYPE` LIKE '%text' THEN `n`.`CHARACTER_OCTET_LENGTH` ELSE `n`.`CHARACTER_MAXIMUM_LENGTH` END AS `newLimit`,
       CASE
           WHEN `n`.`COLUMN_NAME` IS NULL THEN 'PROBLEM: new column missing'
           WHEN `p`.`longest` IS NULL THEN 'ok (no values)'
           WHEN `p`.`longest` > CASE WHEN `n`.`DATA_TYPE` LIKE '%text' THEN `n`.`CHARACTER_OCTET_LENGTH` ELSE `n`.`CHARACTER_MAXIMUM_LENGTH` END
           THEN 'PROBLEM: too long'
           ELSE 'ok'
       END AS `status`
FROM (
-- BEGIN LIST: lengths
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'tblOrganisations' AS `newTable`, 'orgHandle' AS `newColumn`, @g2ml_dry_len_customerorg_custorghandle AS `longest`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'tblOrganisations', 'orgName', @g2ml_dry_len_customerorg_custorgname
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'tblOrganisations', 'orgURL', @g2ml_dry_len_customerorg_custorgurl
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'tblOrganisations', 'orgDomain', @g2ml_dry_len_customerorg_custorgdomain
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'tblOrganisations', 'orgFallbackURL', @g2ml_dry_len_customerorg_custorgfallbackurl
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'tblOrgShortDomains', 'shortDomain', @g2ml_dry_len_customerorg_custorgshorturldomain
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'tblUsers', 'username', @g2ml_dry_len_customers_custusername
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'tblUsers', 'email', @g2ml_dry_len_customers_custcontactemail
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'tblUsers', 'firstName', @g2ml_dry_len_customers_custfirstname
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'tblUsers', 'lastName', @g2ml_dry_len_customers_custlastname
        UNION ALL SELECT 'tblCategories', 'categoryID', 'tblCategories', 'categoryID', @g2ml_dry_len_categories_categoryid
        UNION ALL SELECT 'tblCategories', 'categoryName', 'tblCategories', 'categoryName', @g2ml_dry_len_categories_categoryname
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'tblCategories', 'categoryFallbackURL', @g2ml_dry_len_categories_categoryfallbackurl
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'tblShortURLs', 'shortCode', @g2ml_dry_len_shorturls_urlid
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'tblShortURLs', 'destinationURL', @g2ml_dry_len_shorturls_urllong
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'tblShortURLs', 'redirectAlias', @g2ml_dry_len_shorturls_urlrediralias
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'tblShortURLs', 'title', @g2ml_dry_len_shorturls_urldescription
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'tblShortURLs', 'categoryID', @g2ml_dry_len_shorturls_categoryid
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'tblShortURLs', 'utmSource', @g2ml_dry_len_shorturls_utmsource
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'tblShortURLs', 'utmMedium', @g2ml_dry_len_shorturls_utmmedium
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'tblShortURLs', 'utmCampaign', @g2ml_dry_len_shorturls_utmcampaign
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'tblShortURLs', 'utmTerm', @g2ml_dry_len_shorturls_utmterm
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'tblShortURLs', 'utmContent', @g2ml_dry_len_shorturls_utmcontent
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'tblSettings', 'settingID', @g2ml_dry_len_settingsdictionary_settingsid
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'tblSettings', 'settingDefault', @g2ml_dry_len_settingsdictionary_settingsvaluedefault
        UNION ALL SELECT 'tblSettings', 'settingsID', 'tblSettings', 'settingID', @g2ml_dry_len_settings_settingsid
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'tblSettings', 'settingScopeRef', @g2ml_dry_len_settings_settingsgroup
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'tblActivityLog', 'logAction', @g2ml_dry_len_activitylog_logaction
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'tblActivityLog', 'logStatus', @g2ml_dry_len_activitylog_logstatus
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'tblActivityLog', 'shortCode', @g2ml_dry_len_activitylog_logrequestshortcode
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'tblActivityLog', 'destinationURL', @g2ml_dry_len_activitylog_logdestinationurl
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'tblActivityLog', 'requestDomain', @g2ml_dry_len_activitylog_logrequestdomain
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'tblActivityLog', 'requestPath', @g2ml_dry_len_activitylog_loginitiatingurl
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'tblActivityLog', 'requestMethod', @g2ml_dry_len_activitylog_loginitiatingmethod
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'tblActivityLog', 'requestReferer', @g2ml_dry_len_activitylog_logreqrefurl
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'tblActivityLog', 'requestUserAgent', @g2ml_dry_len_activitylog_logrequseragent
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'tblActivityLog', 'ipAddress', @g2ml_dry_len_activitylog_logreqip
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'tblOrganisations', 'orgNotes', @g2ml_dry_len_customerorg_custorgnotes_prefixed
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'tblUsers', 'userNotes', @g2ml_dry_len_customers_custnotes_prefixed
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'tblCategories', 'categoryDescription', @g2ml_dry_len_categories_categorydesc
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'tblShortURLs', 'urlNotes', @g2ml_dry_len_shorturls_urlnotes_prefixed
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'tblSettings', 'settingValuesAllowed', @g2ml_dry_len_settingsdictionary_settingvaluesallowed
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'tblSettings', 'settingDescription', @g2ml_dry_len_settingsdictionary_settingsdesc
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'tblSettings', 'settingValue', @g2ml_dry_len_settings_settingsvalue
-- END LIST: lengths
) `p`
LEFT JOIN information_schema.COLUMNS `n`
       ON `n`.`TABLE_SCHEMA` = DATABASE()
      AND `n`.`TABLE_NAME`   = `p`.`newTable`
      AND `n`.`COLUMN_NAME`  = `p`.`newColumn`
ORDER BY `p`.`oldTable`, `p`.`oldColumn`;

-- Stop here when a key is empty or repeated, or a value is too long.
SET @g2ml_dry_problems =
    (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`
     WHERE `custOrgHandle` IS NULL OR TRIM(`custOrgHandle`) = '')
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg`
        GROUP BY CONVERT(`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg`
        WHERE `custOrgShortURLDomain` IS NOT NULL AND TRIM(`custOrgShortURLDomain`) <> ''
        GROUP BY CONVERT(`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblCustomers`
        WHERE `custUsername` IS NOT NULL AND TRIM(`custUsername`) <> ''
        GROUP BY CONVERT(`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblCategories`
        WHERE `categoryID` IS NOT NULL AND TRIM(`categoryID`) <> ''
        GROUP BY CONVERT(`categoryID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` WHERE `urlUID` IS NULL)
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs`
        GROUP BY `urlUID` HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary`
     WHERE `settingsID` IS NULL OR TRIM(`settingsID`) = '')
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblSettingsDictionary`
        GROUP BY CONVERT(`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings`
     WHERE `settingsID` IS NULL OR TRIM(`settingsID`) = '')
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblSettings`
        GROUP BY CONVERT(CONCAT_WS('|', `settingsID`, IFNULL(`settingsScope`, ''), IFNULL(`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
        HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog` WHERE `logUID` IS NULL)
  + (SELECT COUNT(*) FROM (
        SELECT 1 FROM `mwtools_mwlink`.`tblActivityLog`
        GROUP BY `logUID` HAVING COUNT(*) > 1) `d`)
  + (SELECT COUNT(*)
     FROM (
-- BEGIN LIST: lengths
        SELECT 'tblCustomerOrg' AS `oldTable`, 'custOrgHandle' AS `oldColumn`, 'tblOrganisations' AS `newTable`, 'orgHandle' AS `newColumn`, @g2ml_dry_len_customerorg_custorghandle AS `longest`
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgName', 'tblOrganisations', 'orgName', @g2ml_dry_len_customerorg_custorgname
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgURL', 'tblOrganisations', 'orgURL', @g2ml_dry_len_customerorg_custorgurl
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgDomain', 'tblOrganisations', 'orgDomain', @g2ml_dry_len_customerorg_custorgdomain
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgFallbackURL', 'tblOrganisations', 'orgFallbackURL', @g2ml_dry_len_customerorg_custorgfallbackurl
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgShortURLDomain', 'tblOrgShortDomains', 'shortDomain', @g2ml_dry_len_customerorg_custorgshorturldomain
        UNION ALL SELECT 'tblCustomers', 'custUsername', 'tblUsers', 'username', @g2ml_dry_len_customers_custusername
        UNION ALL SELECT 'tblCustomers', 'custContactEmail', 'tblUsers', 'email', @g2ml_dry_len_customers_custcontactemail
        UNION ALL SELECT 'tblCustomers', 'custFirstName', 'tblUsers', 'firstName', @g2ml_dry_len_customers_custfirstname
        UNION ALL SELECT 'tblCustomers', 'custLastName', 'tblUsers', 'lastName', @g2ml_dry_len_customers_custlastname
        UNION ALL SELECT 'tblCategories', 'categoryID', 'tblCategories', 'categoryID', @g2ml_dry_len_categories_categoryid
        UNION ALL SELECT 'tblCategories', 'categoryName', 'tblCategories', 'categoryName', @g2ml_dry_len_categories_categoryname
        UNION ALL SELECT 'tblCategories', 'categoryFallbackURL', 'tblCategories', 'categoryFallbackURL', @g2ml_dry_len_categories_categoryfallbackurl
        UNION ALL SELECT 'tblShortURLs', 'urlID', 'tblShortURLs', 'shortCode', @g2ml_dry_len_shorturls_urlid
        UNION ALL SELECT 'tblShortURLs', 'urlLong', 'tblShortURLs', 'destinationURL', @g2ml_dry_len_shorturls_urllong
        UNION ALL SELECT 'tblShortURLs', 'urlRedirAlias', 'tblShortURLs', 'redirectAlias', @g2ml_dry_len_shorturls_urlrediralias
        UNION ALL SELECT 'tblShortURLs', 'urlDescription', 'tblShortURLs', 'title', @g2ml_dry_len_shorturls_urldescription
        UNION ALL SELECT 'tblShortURLs', 'categoryID', 'tblShortURLs', 'categoryID', @g2ml_dry_len_shorturls_categoryid
        UNION ALL SELECT 'tblShortURLs', 'utmSource', 'tblShortURLs', 'utmSource', @g2ml_dry_len_shorturls_utmsource
        UNION ALL SELECT 'tblShortURLs', 'utmMedium', 'tblShortURLs', 'utmMedium', @g2ml_dry_len_shorturls_utmmedium
        UNION ALL SELECT 'tblShortURLs', 'utmCampaign', 'tblShortURLs', 'utmCampaign', @g2ml_dry_len_shorturls_utmcampaign
        UNION ALL SELECT 'tblShortURLs', 'utmTerm', 'tblShortURLs', 'utmTerm', @g2ml_dry_len_shorturls_utmterm
        UNION ALL SELECT 'tblShortURLs', 'utmContent', 'tblShortURLs', 'utmContent', @g2ml_dry_len_shorturls_utmcontent
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsID', 'tblSettings', 'settingID', @g2ml_dry_len_settingsdictionary_settingsid
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsValueDefault', 'tblSettings', 'settingDefault', @g2ml_dry_len_settingsdictionary_settingsvaluedefault
        UNION ALL SELECT 'tblSettings', 'settingsID', 'tblSettings', 'settingID', @g2ml_dry_len_settings_settingsid
        UNION ALL SELECT 'tblSettings', 'settingsGroup', 'tblSettings', 'settingScopeRef', @g2ml_dry_len_settings_settingsgroup
        UNION ALL SELECT 'tblActivityLog', 'logAction', 'tblActivityLog', 'logAction', @g2ml_dry_len_activitylog_logaction
        UNION ALL SELECT 'tblActivityLog', 'logStatus', 'tblActivityLog', 'logStatus', @g2ml_dry_len_activitylog_logstatus
        UNION ALL SELECT 'tblActivityLog', 'logRequestShortCode', 'tblActivityLog', 'shortCode', @g2ml_dry_len_activitylog_logrequestshortcode
        UNION ALL SELECT 'tblActivityLog', 'logDestinationURL', 'tblActivityLog', 'destinationURL', @g2ml_dry_len_activitylog_logdestinationurl
        UNION ALL SELECT 'tblActivityLog', 'logRequestDomain', 'tblActivityLog', 'requestDomain', @g2ml_dry_len_activitylog_logrequestdomain
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingURL', 'tblActivityLog', 'requestPath', @g2ml_dry_len_activitylog_loginitiatingurl
        UNION ALL SELECT 'tblActivityLog', 'logInitiatingMethod', 'tblActivityLog', 'requestMethod', @g2ml_dry_len_activitylog_loginitiatingmethod
        UNION ALL SELECT 'tblActivityLog', 'logReqRefURL', 'tblActivityLog', 'requestReferer', @g2ml_dry_len_activitylog_logreqrefurl
        UNION ALL SELECT 'tblActivityLog', 'logReqUserAgent', 'tblActivityLog', 'requestUserAgent', @g2ml_dry_len_activitylog_logrequseragent
        UNION ALL SELECT 'tblActivityLog', 'logReqIP', 'tblActivityLog', 'ipAddress', @g2ml_dry_len_activitylog_logreqip
        UNION ALL SELECT 'tblCustomerOrg', 'custOrgNotes', 'tblOrganisations', 'orgNotes', @g2ml_dry_len_customerorg_custorgnotes_prefixed
        UNION ALL SELECT 'tblCustomers', 'custNotes', 'tblUsers', 'userNotes', @g2ml_dry_len_customers_custnotes_prefixed
        UNION ALL SELECT 'tblCategories', 'categoryDesc', 'tblCategories', 'categoryDescription', @g2ml_dry_len_categories_categorydesc
        UNION ALL SELECT 'tblShortURLs', 'urlNotes', 'tblShortURLs', 'urlNotes', @g2ml_dry_len_shorturls_urlnotes_prefixed
        UNION ALL SELECT 'tblSettingsDictionary', 'settingValuesAllowed', 'tblSettings', 'settingValuesAllowed', @g2ml_dry_len_settingsdictionary_settingvaluesallowed
        UNION ALL SELECT 'tblSettingsDictionary', 'settingsDesc', 'tblSettings', 'settingDescription', @g2ml_dry_len_settingsdictionary_settingsdesc
        UNION ALL SELECT 'tblSettings', 'settingsValue', 'tblSettings', 'settingValue', @g2ml_dry_len_settings_settingsvalue
-- END LIST: lengths
     ) `p`
     LEFT JOIN information_schema.COLUMNS `n`
            ON `n`.`TABLE_SCHEMA` = DATABASE()
           AND `n`.`TABLE_NAME`   = `p`.`newTable`
           AND `n`.`COLUMN_NAME`  = `p`.`newColumn`
     WHERE `n`.`COLUMN_NAME` IS NULL
        OR `p`.`longest` > CASE WHEN `n`.`DATA_TYPE` LIKE '%text' THEN `n`.`CHARACTER_OCTET_LENGTH` ELSE `n`.`CHARACTER_MAXIMUM_LENGTH` END);

SET @g2ml_dry_sql = IF(
    @g2ml_dry_problems = 0,
    'DO 0',
    'SELECT 1 FROM `STOP: an old key is empty or repeated, or a value too long`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

-- ============================================================================
-- 5. What the move will leave behind or change (listed; only the last check here, on request data, can stop)
-- ============================================================================
-- These are counts of the cases the move handles by leaving the row behind
-- and listing it (docs/MIGRATION_PLAN.md has every reason), or by bringing
-- it with a stand-in value. After the move, web/_sql/verify_old_data_move.sql
-- lists each row.
SELECT '5. Expect' AS `section`, `w`.`check`, `w`.`found`
FROM (
    SELECT 'Old organisations' AS `check`,
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`) AS `found`
    UNION ALL
    SELECT 'Old organisations whose handle the new site already uses',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
            WHERE EXISTS (SELECT 1 FROM `tblOrganisations` `n`
                          WHERE `n`.`orgHandle` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
              -- the old [default] joins the new one instead (#403, D-138)
              AND IFNULL(CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci, '') <> '[default]')
    UNION ALL
    SELECT 'Old [default] organisation (joins the new [default], with its accounts, categories and links)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
            WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = '[default]')
    UNION ALL
    SELECT 'Old organisations with no name (the handle is used)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`
            WHERE `custOrgName` IS NULL OR TRIM(`custOrgName`) = '')
    UNION ALL
    SELECT 'Old short web addresses already used in the new site by another organisation',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
            WHERE EXISTS (SELECT 1 FROM `tblOrgShortDomains` `d`
                          WHERE `d`.`shortDomain` = CONVERT(`o`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            AND `d`.`orgHandle` <> CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old accounts',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers`)
    UNION ALL
    SELECT 'Old accounts with no username or no email',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers`
            WHERE `custUsername` IS NULL OR TRIM(`custUsername`) = ''
               OR `custContactEmail` IS NULL OR TRIM(`custContactEmail`) = '')
    UNION ALL
    SELECT 'Old accounts whose username or email the new site already uses',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers` `c`
            WHERE EXISTS (SELECT 1 FROM `tblUsers` `n`
                          WHERE `n`.`username` = CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                             OR `n`.`email` = CONVERT(`c`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old accounts sharing a username or email with another (ignoring capitals)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers` `c`
            WHERE EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblCustomers` `c2`
                          WHERE CONVERT(`c2`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                <> CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                            AND (CONVERT(`c2`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                 = CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                              OR CONVERT(`c2`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                 = CONVERT(`c`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci)))
    UNION ALL
    SELECT 'Old links',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs`)
    UNION ALL
    SELECT 'Old links with no code, or no destination and no alias',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs`
            WHERE `urlID` IS NULL OR TRIM(`urlID`) = ''
               OR ((`urlLong` IS NULL OR TRIM(`urlLong`) = '') AND (`urlRedirAlias` IS NULL OR TRIM(`urlRedirAlias`) = '')))
    UNION ALL
    SELECT 'Old links whose number the new site already uses (they get a new number)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
            WHERE EXISTS (SELECT 1 FROM `tblShortURLs` `n` WHERE `n`.`urlUID` = `o`.`urlUID`))
    UNION ALL
    SELECT 'Old links whose code the same organisation already uses in the new site',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
            WHERE EXISTS (SELECT 1 FROM `tblShortURLs` `n`
                          WHERE `n`.`shortCode` = CONVERT(`o`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`o`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old links of one organisation whose codes differ only in capitals',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
            WHERE EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs` `o2`
                          WHERE `o2`.`urlUID` <> `o`.`urlUID`
                            AND CONVERT(`o2`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                = CONVERT(`o`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            AND CONVERT(IFNULL(NULLIF(`o2`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                = CONVERT(IFNULL(NULLIF(`o`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old links of different organisations sharing a code (one may be left off g2my.link)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
            WHERE EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs` `o2`
                          WHERE CONVERT(`o2`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                = CONVERT(`o`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            AND CONVERT(IFNULL(NULLIF(`o2`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                <> CONVERT(IFNULL(NULLIF(`o`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old links with no organisation (their owner is the account named with --links-owner, or nobody)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs`
            WHERE IFNULL(NULLIF(CONVERT(`urlOrgID` USING utf8mb4), ''), '[default]') COLLATE utf8mb4_unicode_ci = '[default]')
    UNION ALL
    SELECT 'Old links of an organisation with an administrator (that administrator will own them)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `l`
            WHERE IFNULL(NULLIF(CONVERT(`l`.`urlOrgID` USING utf8mb4), ''), '[default]') COLLATE utf8mb4_unicode_ci <> '[default]'
              -- its organisation is in the old data
              AND EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
                          WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
              AND (
                    -- the old named administrator can come across ...
                    EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
                            INNER JOIN `mwtools_mwlink`.`tblCustomers` `c`
                                    ON CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                       = CONVERT(`o`.`custAdminUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                   AND CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                       = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                  = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                              AND TRIM(IFNULL(`c`.`custContactEmail`, '')) <> ''
                              -- not left behind because a new-site account has
                              -- its username or email address. (This check runs
                              -- before the move has made its record tables; on a
                              -- later run the second half below finds the
                              -- administrator already brought.)
                              AND NOT EXISTS (SELECT 1 FROM `tblUsers` `n`
                                              WHERE `n`.`username` = CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                                 OR `n`.`email` = CONVERT(`c`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
                    -- ... or the new site already has one
                    OR EXISTS (SELECT 1 FROM `tblUsers` `a`
                               WHERE `a`.`orgHandle` = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                 AND `a`.`role` = 'Admin' AND `a`.`isActive` = 1 AND `a`.`isSuspended` = 0)
                  ))
    UNION ALL
    SELECT 'Old links of an organisation with no administrator (their owner is the account named with --links-owner, or nobody)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `l`
            WHERE IFNULL(NULLIF(CONVERT(`l`.`urlOrgID` USING utf8mb4), ''), '[default]') COLLATE utf8mb4_unicode_ci <> '[default]'
              -- its organisation is in the old data
              AND EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
                          WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
              AND NOT (
                    -- the old named administrator can come across ...
                    EXISTS (SELECT 1 FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
                            INNER JOIN `mwtools_mwlink`.`tblCustomers` `c`
                                    ON CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                       = CONVERT(`o`.`custAdminUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                   AND CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                       = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                  = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                              AND TRIM(IFNULL(`c`.`custContactEmail`, '')) <> ''
                              -- not left behind because a new-site account has
                              -- its username or email address. (This check runs
                              -- before the move has made its record tables; on a
                              -- later run the second half below finds the
                              -- administrator already brought.)
                              AND NOT EXISTS (SELECT 1 FROM `tblUsers` `n`
                                              WHERE `n`.`username` = CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                                 OR `n`.`email` = CONVERT(`c`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
                    -- ... or the new site already has one
                    OR EXISTS (SELECT 1 FROM `tblUsers` `a`
                               WHERE `a`.`orgHandle` = CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                 AND `a`.`role` = 'Admin' AND `a`.`isActive` = 1 AND `a`.`isSuspended` = 0)
                  ))
    UNION ALL
    SELECT 'Old setting definitions the new site already has (the new one is kept)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary` `o`
            WHERE EXISTS (SELECT 1 FROM `tblSettings` `n`
                          WHERE `n`.`settingID` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
    UNION ALL
    SELECT 'Old activity rows (all are copied, D-018)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog`)
    UNION ALL
    SELECT 'Old activity rows with no action (stored as unknown)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog` WHERE `logAction` IS NULL)
    UNION ALL
    SELECT 'Old activity rows with no IP address (stored as 0.0.0.0)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog` WHERE `logReqIP` IS NULL)
    UNION ALL
    SELECT 'Old activity rows with no date or a zero date (stored as 1970-01-01)',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog`
            WHERE NULLIF(NULLIF(CAST(`activityStart` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00') IS NULL)
) `w`;

-- The old activity actions and outcomes, and how many of each. The new
-- statistics pages count only rows whose action is 'redirect' and outcome
-- 'success' (web/_functions/analytics.php), so this shows how far the old
-- words match.
SELECT '5. Old activity actions' AS `section`,
       `logAction` AS `oldAction`,
       `logStatus` AS `oldOutcome`,
       COUNT(*) AS `rows`
FROM `mwtools_mwlink`.`tblActivityLog`
GROUP BY `logAction`, `logStatus`
ORDER BY COUNT(*) DESC
LIMIT 50;

-- The old request data (tblActivityLog.logReqData, "all the original data
-- sent as part of the request") is copied EXACTLY into the new history's
-- extra data (owner decision D-018, migration 007). It may hold sign-in
-- details or keys that were sent with a request. This shows only HOW MANY old
-- rows hold a password-like word (pass, pwd, secret, token or key, in any
-- capitals, anywhere in the text); it never shows a value. The words also
-- match harmless text such as 'keep-alive', 'monkey', 'keyboard', 'compass'
-- or 'bypass', so the count can be
-- higher than the number of real secrets. When the count is above 0 the
-- check STOPS until the owner has read this and accepts it: with the
-- program's --accept-request-data or, by hand, by putting
--   SET @g2ml_dry_accept_request_data = 1;
-- in front of this file in the same run. If the owner would rather not bring
-- those values across, that is a new decision (D-018 says copy everything).
SET @g2ml_dry_request_data_rows = (
    SELECT COUNT(*)
    FROM `mwtools_mwlink`.`tblActivityLog`
    WHERE `logReqData` IS NOT NULL
      AND LOWER(CONVERT(`logReqData` USING utf8mb4)) REGEXP 'pass|pwd|secret|token|key'
);

SELECT '5. Old request data with password-like words' AS `section`,
       @g2ml_dry_request_data_rows AS `oldRowsWithPasswordLikeWords`,
       CASE
           WHEN @g2ml_dry_request_data_rows = 0
           THEN 'ok: none found'
           WHEN IFNULL(@g2ml_dry_accept_request_data, 0) = 1
           THEN 'accepted'
           ELSE 'PROBLEM: copied exactly (D-018) into the history; read the note above this check, then accept it'
       END AS `status`;

SET @g2ml_dry_sql = IF(
    @g2ml_dry_request_data_rows = 0 OR IFNULL(@g2ml_dry_accept_request_data, 0) = 1,
    'DO 0',
    'SELECT 1 FROM `STOP: old request data holds password-like words and has not been accepted (see above)`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

-- ============================================================================
-- 6. The new database is ready
-- ============================================================================
SELECT '6. New database' AS `section`, `r`.`check`, `r`.`found`, `r`.`status`
FROM (
    SELECT 'Tables' AS `check`,
           (SELECT COUNT(*) FROM information_schema.TABLES
            WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE') AS `found`,
           CASE WHEN (SELECT COUNT(*) FROM information_schema.TABLES
                      WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE') >= 30
                THEN 'ok' ELSE 'PROBLEM: schema incomplete' END AS `status`
    UNION ALL
    SELECT 'Stored procedures (sp_generateShortCode, sp_lookupShortURL)',
           (SELECT COUNT(*) FROM information_schema.ROUTINES
            WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` IN ('sp_generateShortCode', 'sp_lookupShortURL')),
           CASE WHEN (SELECT COUNT(*) FROM information_schema.ROUTINES
                      WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` IN ('sp_generateShortCode', 'sp_lookupShortURL')) = 2
                THEN 'ok' ELSE 'PROBLEM: import web/_sql/procedures' END
    UNION ALL
    SELECT 'Tables not using InnoDB',
           (SELECT COUNT(*) FROM information_schema.TABLES
            WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE' AND `ENGINE` <> 'InnoDB'),
           CASE WHEN (SELECT COUNT(*) FROM information_schema.TABLES
                      WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE' AND `ENGINE` <> 'InnoDB') = 0
                THEN 'ok' ELSE 'PROBLEM' END
    UNION ALL
    SELECT 'Default organisation [default]',
           (SELECT COUNT(*) FROM `tblOrganisations` WHERE `orgHandle` = '[default]'),
           CASE WHEN (SELECT COUNT(*) FROM `tblOrganisations` WHERE `orgHandle` = '[default]') = 1
                THEN 'ok' ELSE 'PROBLEM: import web/_sql/seeds' END
    UNION ALL
    SELECT 'Short domain g2my.link for [default]',
           (SELECT COUNT(*) FROM `tblOrgShortDomains` WHERE `orgHandle` = '[default]' AND `shortDomain` = 'g2my.link'),
           CASE WHEN (SELECT COUNT(*) FROM `tblOrgShortDomains` WHERE `orgHandle` = '[default]' AND `shortDomain` = 'g2my.link') = 1
                THEN 'ok' ELSE 'PROBLEM: import web/_sql/seeds' END
    UNION ALL
    SELECT 'Account types (user, admin)',
           (SELECT COUNT(*) FROM `tblAccountTypes` WHERE `accountTypeID` IN ('user', 'admin')),
           CASE WHEN (SELECT COUNT(*) FROM `tblAccountTypes` WHERE `accountTypeID` IN ('user', 'admin')) = 2
                THEN 'ok' ELSE 'PROBLEM: import web/_sql/seeds' END
    UNION ALL
    SELECT 'Database character set utf8mb4',
           (SELECT COUNT(*) FROM information_schema.SCHEMATA
            WHERE `SCHEMA_NAME` = DATABASE() AND `DEFAULT_CHARACTER_SET_NAME` = 'utf8mb4'),
           CASE WHEN (SELECT COUNT(*) FROM information_schema.SCHEMATA
                      WHERE `SCHEMA_NAME` = DATABASE() AND `DEFAULT_CHARACTER_SET_NAME` = 'utf8mb4') = 1
                THEN 'ok' ELSE 'PROBLEM' END
    UNION ALL
    SELECT 'Record tables from step 000 (made by the move if missing)',
           (SELECT COUNT(*) FROM information_schema.TABLES
            WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN ('tblLegacyImportMap', 'tblLegacyImportSkipped')),
           'info'
) `r`;

SET @g2ml_dry_problems = (
    SELECT COUNT(*)
    FROM (
        SELECT CASE WHEN (SELECT COUNT(*) FROM information_schema.ROUTINES
                          WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` IN ('sp_generateShortCode', 'sp_lookupShortURL')) = 2
                    THEN 0 ELSE 1 END AS `bad`
        UNION ALL
        SELECT CASE WHEN (SELECT COUNT(*) FROM `tblOrganisations` WHERE `orgHandle` = '[default]') = 1 THEN 0 ELSE 1 END
        UNION ALL
        SELECT CASE WHEN (SELECT COUNT(*) FROM `tblOrgShortDomains` WHERE `orgHandle` = '[default]' AND `shortDomain` = 'g2my.link') = 1 THEN 0 ELSE 1 END
        UNION ALL
        SELECT CASE WHEN (SELECT COUNT(*) FROM `tblAccountTypes` WHERE `accountTypeID` IN ('user', 'admin')) = 2 THEN 0 ELSE 1 END
    ) `x`
    WHERE `x`.`bad` = 1
);

SET @g2ml_dry_sql = IF(
    @g2ml_dry_problems = 0,
    'DO 0',
    'SELECT 1 FROM `STOP: the new database is not fully installed (see above)`'
);
PREPARE g2ml_dry_statement FROM @g2ml_dry_sql;
EXECUTE g2ml_dry_statement;
DEALLOCATE PREPARE g2ml_dry_statement;

SELECT '=== DRY RUN PASSED ===' AS `section`,
       'The old database has the shape the move needs. Read section 5 before moving.' AS `result`;
