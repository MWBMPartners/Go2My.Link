-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- ✅ Go2My.Link — Old data move: the check after moving (#317)
-- ============================================================================
--
-- READ-ONLY. Changes nothing. Run it after the old data move, and again after
-- any later run (for example with an updated export, D-018). The program
-- web/_sql/move_old_data.php runs it at the end and fails when it says FAIL.
-- By hand: select the NEW database and run this file (see dry_run.sql for
-- how the old database is named).
--
-- WHAT IT SHOWS
--   1. For each kind of old row: how many there are, how many were brought
--      across, how many were left behind and listed, and how many are
--      neither. "Neither" must be 0.
--   2. Every old row left behind, with its reason and the old details beside
--      it (read from the old database; the record tables hold no plain names).
--   3. Things the owner needs to look at, though nothing is missing:
--      links that now differ from the old row, links with no owner, links
--      left off g2my.link because another link holds the code, names
--      that were empty and were filled in, and (3f) the old [default]
--      organisation, which joined the new '[default]' (#403, D-138) and
--      counts as brought across in section 1.
--   4. The activity history: every copied row compared with its old row,
--      value by value (owner decision D-018: all of it, copied exactly). The
--      deliberate clean-ups after the move are allowed for, only on the rows
--      they apply to, and counted: the age clean-up (rows older than its
--      limit), erasing a moved person (that person's rows; D-038, #247), and
--      erasure's replacing of an erased person's email address on any row.
--      Section 4 says exactly what each may change.
--   5. One overall line:
--        FAIL                 an old row is neither brought nor listed, or
--                             the history is not complete and exact;
--        NEEDS YOUR DECISION  every row is accounted for, but an old link
--                             that worked does not work here (left behind
--                             for a reason other than having no code or no
--                             destination, or left off g2my.link), or a moved
--                             link has no owner (owner decisions D-028 and
--                             D-140 rule that out), or history
--                             rows look cleaned by the age clean-up while
--                             its switch is off, or copied history rows are
--                             gone (section 4). The program
--                             then exits with 3. The two kinds are accepted
--                             separately, once the owner has read the lists:
--                             the link questions with --accept-link-decisions
--                             (by hand: SET @g2ml_verify_accept_links = 1;
--                             first), the history questions with
--                             --accept-history-decisions (by hand:
--                             SET @g2ml_verify_accept_history = 1;). When
--                             every kind that has questions is accepted, it
--                             says PASS (accepted);
--        PASS                 nothing is left to decide.
--
-- WHAT IT COMPARES AFTER AN UPDATED EXPORT (section 3a). For links: code,
-- destination and alias. For organisations: name, web address, domain and
-- fallback address (not for the old [default], which joined the new one and
-- whose details were never copied). For short web addresses: the address. For accounts:
-- email, first and last name, organisation. For categories: name,
-- description and fallback address. For settings: the value. It does NOT
-- compare notes, dates, UTM values, yes/no flags, titles, categories of
-- links, roles or owners, and it cannot see a change made to an old row that
-- was left behind (that row is simply listed again in section 2).
--
-- RUN WHOLE OR IN PIECES (#389). By hand and from the command line the file
-- is run whole, in one go, as before. The setup wizard cannot do that: a web
-- request on shared hosting may be stopped after 30 seconds, and on a large
-- history the whole file takes minutes. So the file is cut into pieces by
-- lines that start "-- @@piece NAME". The wizard runs the part before the
-- first such line (the setup) and then ONE piece per step, saving each
-- piece's answers as it goes. The history pieces can also be run on a range
-- of numbers: the wizard sets @g2ml_verify_old_from and @g2ml_verify_old_to
-- (old history numbers) or @g2ml_verify_new_from and @g2ml_verify_new_to
-- (this site's history numbers), adds up the counts of every range, and puts
-- the totals back into the same variables before it runs the last piece
-- (overall). When those variables are empty (NULL), as they are by hand,
-- every row is read. The wizard's result is therefore worked out by this
-- same text, and both ways give the same result
-- (web/_functions/setup/old_verify.php; tests/integration/
-- legacy_data_move_test.php checks it, with planted faults of every kind).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #317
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

-- Safety check: the selected database must be one the move has prepared.
SET @g2ml_verify_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLES
     WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportSkipped') = 1
    AND DATABASE() <> 'mwtools_mwlink',
    'DO 0',
    'SELECT 1 FROM `STOP: select the new database the move was run in`'
);
PREPARE g2ml_verify_statement FROM @g2ml_verify_sql;
EXECUTE g2ml_verify_statement;
DEALLOCATE PREPARE g2ml_verify_statement;

-- A history record from the first version of step 007 (one row per batch)
-- cannot be compared; step 007's header says what to do.
SET @g2ml_verify_sql = IF(
    EXISTS (SELECT 1 FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog')
    AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog:format'),
    'SELECT 1 FROM `STOP: the history record is in the old format (see 007)`',
    'DO 0'
);
PREPARE g2ml_verify_statement FROM @g2ml_verify_sql;
EXECUTE g2ml_verify_statement;
DEALLOCATE PREPARE g2ml_verify_statement;

-- The history clean-up's settings, which section 4 allows for (see there).
SET @g2ml_verify_clean_days = LEAST(3650, CAST(COALESCE(
    (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'System'),
    (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'Default'),
    '0') AS UNSIGNED));
SET @g2ml_verify_purge_days = LEAST(3650, CAST(COALESCE(
    (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.activity_log_purge_days' AND `settingScope` = 'System'),
    (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.activity_log_purge_days' AND `settingScope` = 'Default'),
    '0') AS UNSIGNED));
SET @g2ml_verify_clean_up_on = CASE
    WHEN LOWER(COALESCE(
        (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.enforcement_enabled' AND `settingScope` = 'System'),
        (SELECT MIN(`settingValue`) FROM `tblSettings` WHERE `settingID` = 'retention.enforcement_enabled' AND `settingScope` = 'Default'),
        '0')) IN ('1', 'true', 'yes', 'on')
    THEN 1 ELSE 0 END;

-- @@piece counts
-- ============================================================================
-- 1. Counts: old rows against what happened to them
-- ============================================================================
SELECT '1. Counts' AS `section`,
       `t`.`what`,
       `t`.`oldRows`,
       `t`.`broughtAcross`,
       `t`.`leftBehind`,
       `t`.`neither`,
       `t`.`stillInNewSite`,
       CASE WHEN `t`.`neither` = 0 THEN 'PASS' ELSE 'FAIL' END AS `status`
FROM (
    SELECT 'Organisations' AS `what`,
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`) AS `oldRows`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg') AS `broughtAcross`,
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomerOrg') AS `leftBehind`,
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomerOrg'
                              AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCustomerOrg'
                              AND `s`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)) AS `neither`,
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblCustomerOrg') AS `stillInNewSite`
    UNION ALL
    SELECT 'Organisation short web addresses',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`
            WHERE `custOrgShortURLDomain` IS NOT NULL AND TRIM(`custOrgShortURLDomain`) <> ''),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain'),
           -- an address is also left behind when its organisation is
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain')
           + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
              INNER JOIN `tblLegacyImportSkipped` `s`
                      ON `s`.`legacyTable` = 'tblCustomerOrg'
                     AND `s`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
              WHERE `o`.`custOrgShortURLDomain` IS NOT NULL AND TRIM(`o`.`custOrgShortURLDomain`) <> ''),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
            WHERE `o`.`custOrgShortURLDomain` IS NOT NULL AND TRIM(`o`.`custOrgShortURLDomain`) <> ''
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
                              AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` IN ('tblCustomerOrg', 'tblCustomerOrg:shortURLDomain')
                              AND `s`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblOrgShortDomains` `d` ON `d`.`shortDomain` = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain')
    UNION ALL
    SELECT 'Accounts',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomers'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomers'),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomers'
                              AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256))
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCustomers'
                              AND `s`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256))),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblUsers` `n` ON CAST(`n`.`userUID` AS CHAR) = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblCustomers')
    UNION ALL
    SELECT 'Categories',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCategories`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCategories'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCategories'),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCategories` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCategories'
                              AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCategories'
                              AND `s`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin)),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblCategories` `n` ON CAST(`n`.`categoryUID` AS CHAR) = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblCategories')
    UNION ALL
    SELECT 'Short links',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblShortURLs'),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblShortURLs'
                              AND `m`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblShortURLs'
                              AND `s`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin)),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblShortURLs` `n` ON CAST(`n`.`urlUID` AS CHAR) = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblShortURLs')
    UNION ALL
    SELECT 'Setting definitions',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettingsDictionary'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettingsDictionary'),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblSettingsDictionary'
                              AND `m`.`legacyKey` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblSettingsDictionary'
                              AND `s`.`legacyKey` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin)),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblSettings` `n` ON CAST(`n`.`settingUID` AS CHAR) = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblSettingsDictionary')
    UNION ALL
    SELECT 'Setting values',
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings`),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblSettings'),
           (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblSettings'),
           (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings` `o`
            WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblSettings'
                              AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin)
              AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblSettings'
                              AND `s`.`legacyKey` = CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin)),
           (SELECT COUNT(*) FROM `tblLegacyImportMap` `m`
            INNER JOIN `tblSettings` `n` ON CAST(`n`.`settingUID` AS CHAR) = `m`.`newKey`
            WHERE `m`.`legacyTable` = 'tblSettings')
) `t`;

-- @@piece lists
-- ============================================================================
-- 2. Every old row left behind, and why (docs/MIGRATION_PLAN.md explains
--    each reason)
-- ============================================================================
SELECT '2. Organisations left behind' AS `section`,
       `o`.`custOrgHandle` AS `oldHandle`,
       `o`.`custOrgName` AS `oldName`,
       `s`.`reason`,
       `s`.`detail`
FROM `tblLegacyImportSkipped` `s`
INNER JOIN `mwtools_mwlink`.`tblCustomerOrg` `o`
        ON CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
WHERE `s`.`legacyTable` = 'tblCustomerOrg'
ORDER BY `o`.`custOrgHandle`;

SELECT '2. Short web addresses left behind' AS `section`,
       `o`.`custOrgHandle` AS `oldHandle`,
       `o`.`custOrgShortURLDomain` AS `oldShortDomain`,
       `s`.`reason`,
       `s`.`detail`
FROM `tblLegacyImportSkipped` `s`
INNER JOIN `mwtools_mwlink`.`tblCustomerOrg` `o`
        ON CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
WHERE `s`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
ORDER BY `o`.`custOrgHandle`;

SELECT '2. Accounts left behind' AS `section`,
       `o`.`custUsername` AS `oldUsername`,
       `o`.`custContactEmail` AS `oldEmail`,
       `o`.`custOrgHandle` AS `oldOrganisation`,
       `s`.`reason`,
       `s`.`detail`
FROM `tblLegacyImportSkipped` `s`
INNER JOIN `mwtools_mwlink`.`tblCustomers` `o`
        ON SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256) = `s`.`legacyKey`
WHERE `s`.`legacyTable` = 'tblCustomers'
ORDER BY `o`.`custUsername`;

SELECT '2. Categories left behind' AS `section`,
       `o`.`categoryID` AS `oldCategoryID`,
       `o`.`custOrgHandle` AS `oldOrganisation`,
       `o`.`categoryName` AS `oldName`,
       `s`.`reason`
FROM `tblLegacyImportSkipped` `s`
INNER JOIN `mwtools_mwlink`.`tblCategories` `o`
        ON CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
WHERE `s`.`legacyTable` = 'tblCategories'
ORDER BY `o`.`categoryID`;

SELECT '2. Short links left behind' AS `section`,
       `o`.`urlUID` AS `oldNumber`,
       `o`.`urlOrgID` AS `oldOrganisation`,
       `o`.`urlID` AS `oldCode`,
       `o`.`urlLong` AS `oldDestination`,
       `s`.`reason`
FROM `tblLegacyImportSkipped` `s`
INNER JOIN `mwtools_mwlink`.`tblShortURLs` `o`
        ON CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
WHERE `s`.`legacyTable` = 'tblShortURLs'
ORDER BY `o`.`urlUID`;

SELECT '2. Settings left behind' AS `section`,
       `s`.`legacyTable` AS `oldTable`,
       `s`.`legacyKey` AS `oldSetting`,
       `s`.`reason`
FROM `tblLegacyImportSkipped` `s`
WHERE `s`.`legacyTable` IN ('tblSettingsDictionary', 'tblSettings')
ORDER BY `s`.`legacyTable`, `s`.`legacyKey`;

-- @@piece look
-- ============================================================================
-- 3. Things to look at (nothing is missing)
-- ============================================================================

-- 3a. Links brought across that no longer match the old row: changed in the
-- old database since (an updated export) or edited in the new site. The move
-- never overwrites a link, so each one needs a person to decide.
SELECT '3a. Links that now differ from the old row' AS `section`,
       `o`.`urlUID` AS `number`,
       `o`.`urlID` AS `oldCode`,
       `n`.`shortCode` AS `newCode`,
       `o`.`urlLong` AS `oldDestination`,
       `n`.`destinationURL` AS `newDestination`,
       `o`.`urlRedirAlias` AS `oldAlias`,
       `n`.`redirectAlias` AS `newAlias`
FROM `mwtools_mwlink`.`tblShortURLs` `o`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
INNER JOIN `tblShortURLs` `n`
        ON CAST(`n`.`urlUID` AS CHAR) = `m`.`newKey`
WHERE NOT (CONVERT(`o`.`urlID` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`shortCode` COLLATE utf8mb4_bin)
   OR NOT (CONVERT(NULLIF(`o`.`urlLong`, '') USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`destinationURL` COLLATE utf8mb4_bin)
   OR NOT (CONVERT(NULLIF(`o`.`urlRedirAlias`, '') USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`redirectAlias` COLLATE utf8mb4_bin)
ORDER BY `o`.`urlUID`;

-- 3a. The same for the other kinds of row brought across (see the header
-- for exactly what is compared). A difference can be an edit made in the new
-- site (an account changing its email, an erasure) or a change in an updated
-- export; the move never copies it over, so a person decides. The old
-- [default] organisation is not compared: it joined the new '[default]',
-- whose own details were never meant to change (#403; section 3f lists it).
SELECT '3a. Other rows that now differ from the old row' AS `section`, `d`.`what`, `d`.`oldKey`, `d`.`field`, `d`.`oldValue`, `d`.`newValue`
FROM (
    SELECT 'Organisation' AS `what`, CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin AS `oldKey`, CONVERT('name' USING utf8mb4) COLLATE utf8mb4_bin AS `field`,
           CONVERT(CASE WHEN `o`.`custOrgName` IS NULL OR TRIM(`o`.`custOrgName`) = '' THEN `o`.`custOrgHandle` ELSE `o`.`custOrgName` END USING utf8mb4) COLLATE utf8mb4_bin AS `oldValue`,
           CONVERT(`n`.`orgName` USING utf8mb4) COLLATE utf8mb4_bin AS `newValue`
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomerOrg' AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey` AND `m`.`newKey` <> '[default]'
    WHERE NOT (CONVERT(CASE WHEN `o`.`custOrgName` IS NULL OR TRIM(`o`.`custOrgName`) = '' THEN `o`.`custOrgHandle` ELSE `o`.`custOrgName` END USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`orgName` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Organisation', CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('web address' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`custOrgURL` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`orgURL` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomerOrg' AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey` AND `m`.`newKey` <> '[default]'
    WHERE NOT (CONVERT(`o`.`custOrgURL` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`orgURL` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Organisation', CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('domain' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`custOrgDomain` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`orgDomain` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomerOrg' AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey` AND `m`.`newKey` <> '[default]'
    WHERE NOT (CONVERT(`o`.`custOrgDomain` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`orgDomain` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Organisation', CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('fallback address' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`custOrgFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`orgFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomerOrg' AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey` AND `m`.`newKey` <> '[default]'
    WHERE NOT (CONVERT(`o`.`custOrgFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`orgFallbackURL` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Short web address', CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('address' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_bin,
           CONVERT((SELECT MIN(`d`.`shortDomain`) FROM `tblOrgShortDomains` `d` WHERE `d`.`shortDomain` = `m`.`newKey`) USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain' AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    WHERE NOT (CONVERT(`o`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_bin <=> (SELECT MIN(`d`.`shortDomain`) FROM `tblOrgShortDomains` `d` WHERE `d`.`shortDomain` = `m`.`newKey`) COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Account', CONVERT(`o`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('email' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`email` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomers` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256)
    INNER JOIN `tblUsers` `n` ON CAST(`n`.`userUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(`o`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`email` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Account', CONVERT(`o`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('first name' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(IFNULL(`o`.`custFirstName`, '') USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`firstName` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomers` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256)
    INNER JOIN `tblUsers` `n` ON CAST(`n`.`userUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(IFNULL(`o`.`custFirstName`, '') USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`firstName` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Account', CONVERT(`o`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('last name' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(IFNULL(`o`.`custLastName`, '') USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`lastName` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomers` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256)
    INNER JOIN `tblUsers` `n` ON CAST(`n`.`userUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(IFNULL(`o`.`custLastName`, '') USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`lastName` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Account', CONVERT(`o`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('organisation' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(IFNULL(NULLIF(`o`.`custOrgHandle`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`orgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCustomers` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256)
    INNER JOIN `tblUsers` `n` ON CAST(`n`.`userUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(IFNULL(NULLIF(`o`.`custOrgHandle`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci <=> `n`.`orgHandle`)
    UNION ALL
    SELECT 'Category', CONVERT(`o`.`categoryID` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('name' USING utf8mb4) COLLATE utf8mb4_bin,
           CONVERT(CASE WHEN `o`.`categoryName` IS NULL OR TRIM(`o`.`categoryName`) = '' THEN `o`.`categoryID` ELSE `o`.`categoryName` END USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`categoryName` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCategories` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCategories' AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblCategories` `n` ON CAST(`n`.`categoryUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(CASE WHEN `o`.`categoryName` IS NULL OR TRIM(`o`.`categoryName`) = '' THEN `o`.`categoryID` ELSE `o`.`categoryName` END USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`categoryName` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Category', CONVERT(`o`.`categoryID` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('description' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`categoryDesc` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`categoryDescription` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCategories` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCategories' AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblCategories` `n` ON CAST(`n`.`categoryUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(`o`.`categoryDesc` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`categoryDescription` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Category', CONVERT(`o`.`categoryID` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('fallback address' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`categoryFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`categoryFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblCategories` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCategories' AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblCategories` `n` ON CAST(`n`.`categoryUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(`o`.`categoryFallbackURL` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`categoryFallbackURL` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Setting definition', CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('default value' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`settingsValueDefault` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`settingValue` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblSettingsDictionary` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblSettingsDictionary' AND `m`.`legacyKey` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblSettings` `n` ON CAST(`n`.`settingUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(`o`.`settingsValueDefault` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`settingValue` COLLATE utf8mb4_bin)
    UNION ALL
    SELECT 'Setting value', CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin, CONVERT('value' USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`o`.`settingsValue` USING utf8mb4) COLLATE utf8mb4_bin, CONVERT(`n`.`settingValue` USING utf8mb4) COLLATE utf8mb4_bin
    FROM `mwtools_mwlink`.`tblSettings` `o`
    INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblSettings' AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblSettings` `n` ON CAST(`n`.`settingUID` AS CHAR) = `m`.`newKey`
    WHERE NOT (CONVERT(`o`.`settingsValue` USING utf8mb4) COLLATE utf8mb4_bin <=> `n`.`settingValue` COLLATE utf8mb4_bin)
) `d`
ORDER BY `d`.`what`, `d`.`oldKey`, `d`.`field`;

-- 3e. Links that came across with a new number, because a link made in the
-- new site already had the old one. Nothing refers to a link by its number,
-- so nothing breaks; this is for the record.
SELECT '3e. Links with a new number' AS `section`,
       `o`.`urlUID` AS `oldNumber`,
       `n`.`urlUID` AS `newNumber`,
       `n`.`orgHandle` AS `organisation`,
       `n`.`shortCode` AS `code`
FROM `mwtools_mwlink`.`tblShortURLs` `o`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
INNER JOIN `tblShortURLs` `n`
        ON CAST(`n`.`urlUID` AS CHAR) = `m`.`newKey`
WHERE `n`.`urlUID` <> `o`.`urlUID`
ORDER BY `o`.`urlUID`;

-- 3b. Links brought across with no owner, so they are in nobody's "My
-- Links". Running the move again gives an owner to each of these that the
-- move brought with none and that nobody has changed since: an
-- organisation's link goes to its administrator (D-140), and a link with no
-- organisation, or whose organisation has no administrator, to the account
-- named with --links-owner=Salem874 (D-028). A link someone has changed, or
-- whose owner was erased, must be given an owner by hand.
SELECT '3b. Links with no owner' AS `section`,
       `n`.`urlUID` AS `number`,
       `n`.`orgHandle` AS `organisation`,
       `n`.`shortCode` AS `code`
FROM `tblShortURLs` `n`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
WHERE `n`.`createdByUserUID` IS NULL
ORDER BY `n`.`orgHandle`, `n`.`shortCode`;

-- 3g. Who owns the moved links, counted (owner decisions D-028 and D-140).
-- One line per organisation and owner, so it can be seen at a glance which
-- links went to an organisation's administrator and which to another account.
SELECT '3g. Who owns the moved links' AS `section`,
       `n`.`orgHandle` AS `organisation`,
       `u`.`username` AS `owner`,
       CASE
           WHEN `n`.`createdByUserUID` IS NULL THEN 'nobody'
           WHEN `n`.`orgHandle` = '[default]' THEN 'links with no organisation'
           WHEN `u`.`orgHandle` = `n`.`orgHandle` AND `u`.`role` = 'Admin' THEN 'the organisation''s administrator'
           ELSE 'not an administrator of the organisation'
       END AS `ownerIs`,
       COUNT(*) AS `links`
FROM `tblShortURLs` `n`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
LEFT JOIN `tblUsers` `u`
       ON `u`.`userUID` = `n`.`createdByUserUID`
GROUP BY `n`.`orgHandle`, `u`.`username`, `ownerIs`
ORDER BY `n`.`orgHandle`, `u`.`username`;

-- 3h. Links of an organisation that has an administrator now, held by
-- somebody who is not one (owner decision D-144). The move passes a link on
-- only when it can prove the link was given for lack of an administrator and
-- has not changed since; these are all the others. To read, not to decide:
-- each stays with its present owner unless it is changed by hand.
SELECT '3h. Links kept from the administrator' AS `section`,
       `n`.`urlUID` AS `number`,
       `n`.`orgHandle` AS `organisation`,
       `n`.`shortCode` AS `code`,
       `u`.`username` AS `owner`,
       CASE
           WHEN `n`.`staffDisabledAt` IS NOT NULL THEN 'staff have switched it off'
           WHEN EXISTS (SELECT 1 FROM `tblLegacyImportMap` `s`
                        WHERE `s`.`legacyTable` = 'tblShortURLs:standIn'
                          AND `s`.`legacyKey` = CONVERT(CAST(`n`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin)
           THEN 'changed since the move, or the move has not run since the administrator arrived'
           ELSE 'not known to have been given only for lack of an administrator'
       END AS `why`
FROM `tblShortURLs` `n`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
INNER JOIN `tblUsers` `u`
        ON `u`.`userUID` = `n`.`createdByUserUID`
WHERE `n`.`orgHandle` <> '[default]'
  AND NOT (`u`.`orgHandle` = `n`.`orgHandle` AND `u`.`role` = 'Admin')
  AND EXISTS (SELECT 1 FROM `tblUsers` `ad`
              WHERE `ad`.`orgHandle` = `n`.`orgHandle`
                AND `ad`.`role` = 'Admin' AND `ad`.`isActive` = 1 AND `ad`.`isSuspended` = 0)
ORDER BY `n`.`orgHandle`, `n`.`shortCode`;

-- 3c. Links that belong on g2my.link but are not on it, because another link
-- already holds the code there (D-003). Each needs a decision: a new code,
-- or a short web address for its organisation. A default-organisation link
-- here worked on the old service and does NOT work now.
SELECT '3c. Links left off g2my.link' AS `section`,
       `n`.`urlUID` AS `number`,
       `n`.`orgHandle` AS `organisation`,
       `n`.`shortCode` AS `code`,
       `h`.`urlUID` AS `heldByNumber`,
       `h`.`orgHandle` AS `heldByOrganisation`
FROM `tblShortURLs` `n`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblShortURLs'
       AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
LEFT JOIN `tblShortURLs` `h`
       ON `h`.`sharedShortCode` = `n`.`shortCode`
WHERE `n`.`sharedShortCode` IS NULL
  AND (
        `n`.`orgHandle` = '[default]'
        OR NOT EXISTS (
            SELECT 1 FROM `tblOrgShortDomains` `d`
            WHERE `d`.`orgHandle` = `n`.`orgHandle`
              AND `d`.`isDefault` = 1
              AND `d`.`isActive` = 1
              AND `d`.`verificationStatus` = 'verified'
        )
  )
ORDER BY `n`.`shortCode`, `n`.`urlUID`;

-- 3d. Empty old names that were filled in.
SELECT '3d. Names filled in' AS `section`, `f`.`what`, `f`.`oldKey`, `f`.`nameUsed`
FROM (
    SELECT 'Organisation (name is now the handle)' AS `what`,
           `o`.`custOrgHandle` AS `oldKey`,
           `n`.`orgName` AS `nameUsed`
    FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
    INNER JOIN `tblLegacyImportMap` `m`
            ON `m`.`legacyTable` = 'tblCustomerOrg'
           AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblOrganisations` `n` ON `n`.`orgHandle` = `m`.`newKey` AND `m`.`newKey` <> '[default]'
    WHERE `o`.`custOrgName` IS NULL OR TRIM(`o`.`custOrgName`) = ''
    UNION ALL
    SELECT 'Category (name is now the ID)',
           `o`.`categoryID`,
           `n`.`categoryName`
    FROM `mwtools_mwlink`.`tblCategories` `o`
    INNER JOIN `tblLegacyImportMap` `m`
            ON `m`.`legacyTable` = 'tblCategories'
           AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
    INNER JOIN `tblCategories` `n` ON CAST(`n`.`categoryUID` AS CHAR) = `m`.`newKey`
    WHERE `o`.`categoryName` IS NULL OR TRIM(`o`.`categoryName`) = ''
) `f`;

-- 3f. The old [default] organisation, which joined the new '[default]'
-- instead of being made again (#403, owner decision D-138). It counts as
-- brought across in section 1. Listed here with what came with it into the
-- new '[default]': its accounts (all as ordinary accounts), categories and
-- links (owned as D-028 says), and whether its short web address is now an
-- address of '[default]'.
SELECT '3f. Old organisation joined to the new [default]' AS `section`,
       `o`.`custOrgHandle` AS `oldHandle`,
       `m`.`newKey` AS `joinedTo`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers` `c`
        INNER JOIN `tblLegacyImportMap` `mc`
                ON `mc`.`legacyTable` = 'tblCustomers'
               AND `mc`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
        WHERE CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `m`.`newKey`) AS `accountsBrought`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCategories` `c`
        INNER JOIN `tblLegacyImportMap` `mc`
                ON `mc`.`legacyTable` = 'tblCategories'
               AND `mc`.`legacyKey` = CONVERT(IFNULL(`c`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin
        WHERE CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `m`.`newKey`) AS `categoriesBrought`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `l`
        INNER JOIN `tblLegacyImportMap` `ml`
                ON `ml`.`legacyTable` = 'tblShortURLs'
               AND `ml`.`legacyKey` = CONVERT(`l`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
        WHERE CONVERT(`l`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `m`.`newKey`) AS `linksBrought`,
       CASE
           WHEN `o`.`custOrgShortURLDomain` IS NULL OR TRIM(`o`.`custOrgShortURLDomain`) = '' THEN 'none'
           WHEN EXISTS (SELECT 1 FROM `tblLegacyImportMap` `md`
                        WHERE `md`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
                          AND `md`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)
           THEN 'now an address of [default]'
           ELSE 'left behind (section 2)'
       END AS `shortWebAddress`
FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblCustomerOrg'
       AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
WHERE `m`.`newKey` = '[default]';

-- ============================================================================
-- 4. The activity history: every row, copied exactly (D-018)
-- ============================================================================
-- Each copied row is compared with its old row (found by
-- logData.legacy_logUID), value by value. Every old value must arrive
-- unchanged, except for the changes made ON PURPOSE after the move. These are
-- allowed only where they can happen, in exactly the form they take
-- (docs/MIGRATION_PLAN.md, Phase E, has the same list):
--   a. A stand-in listed in logData.legacyReplaced counts as the old empty
--      value (see migration 007).
--   b. The age clean-up (web/_functions/cron.php): IP address '0.0.0.0'
--      and browser details emptied, on rows dated older than
--      retention.activity_log_anonymise_days (0 = never). If the clean-up's
--      master switch retention.enforcement_enabled is off now, it may still
--      have run earlier, so such rows make the result NEEDS YOUR DECISION
--      instead of PASS, never FAIL. Rows NOT older than the limit, with a
--      blanked IP address or browser details and no erasure to explain it,
--      are a difference.
--   c. Erasing a moved person (owner decision D-038, built in #247,
--      web/_functions/data_rights.php): on rows whose old username is that of
--      an account the move brought that is now erased (isActive = 0; erasure
--      removes the userUID from most rows, so the old username is how the
--      row is traced): '[erased]' over a non-empty old username, old key and
--      old IP address in hex form (logReqIPHex) and old request data
--      (logReqData) (exactly that text), IP
--      '0.0.0.0', browser details emptied; and, on
--      rows that are not clicks (logAction 'redirect'), the referring page,
--      request path and destination emptied too.
--   d. Erasure also replaces the erased person's email address with
--      '[erased]' inside logData, the request path and the referring page of
--      ANY row. Accepted when the new value contains '[erased]', the old value
--      contains the old email address of an erased moved account (plain, or
--      with @ written %40), and the two are identical once that address and
--      '[erased]' are taken out, ignoring capitals. (#247's exact boundary
--      rules cannot be repeated in SQL; this is the closest check. A value
--      mentioning two erased people, or an address the person changed to
--      after the move, shows as a difference.)
-- The four old columns that 007 copies into logData under their own names
-- (toolVerBuildTime, logReqIPHex, logReqData, requestLastUpdate) must arrive
-- exactly (a time as the text 'YYYY-MM-DD HH:MM:SS'; empty stays empty); the
-- only allowed changes are (c) for logReqIPHex and logReqData, and (d) for logReqData.
-- A row changed only in those ways counts as "copied, then cleaned", and the
-- counts say how many and why. Anything else is a difference and the result
-- is FAIL. A copied row that is gone here (the move never deletes one) counts
-- as "deleted by the clean-up" when the purge (retention.
-- activity_log_purge_days, off by default) is on and the row is older than
-- its limit; otherwise it makes the result NEEDS YOUR DECISION.

-- @@piece history_old
-- The old history, by old number: how many rows, how many the move has
-- recorded as copied, and how many recorded rows the purge would delete.
SELECT COUNT(*),
       IFNULL(SUM(CASE WHEN EXISTS (
                SELECT 1 FROM `tblLegacyImportMap` `m`
                WHERE `m`.`legacyTable` = 'tblActivityLog'
                  AND `m`.`legacyKey` = CONVERT(`o`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin) THEN 1 ELSE 0 END), 0)
FROM `mwtools_mwlink`.`tblActivityLog` `o`
WHERE (@g2ml_verify_old_from IS NULL OR `o`.`logUID` >= @g2ml_verify_old_from)
  AND (@g2ml_verify_old_to IS NULL OR `o`.`logUID` <= @g2ml_verify_old_to)
INTO @g2ml_verify_old_rows, @g2ml_verify_old_recorded;

-- Recorded (copied once) old rows of an age the purge deletes.
SELECT COUNT(*)
FROM `mwtools_mwlink`.`tblActivityLog` `o`
INNER JOIN `tblLegacyImportMap` `m`
        ON `m`.`legacyTable` = 'tblActivityLog'
       AND `m`.`legacyKey` = CONVERT(`o`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin
WHERE @g2ml_verify_purge_days > 0
  AND (@g2ml_verify_old_from IS NULL OR `o`.`logUID` >= @g2ml_verify_old_from)
  AND (@g2ml_verify_old_to IS NULL OR `o`.`logUID` <= @g2ml_verify_old_to)
  AND IFNULL(NULLIF(NULLIF(CAST(`o`.`activityStart` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), '1970-01-01 00:00:00') < NOW() - INTERVAL @g2ml_verify_purge_days DAY
INTO @g2ml_verify_recorded_past_purge;

-- @@piece history_twice
-- Copied rows, and how many different old rows they come from (a row
-- copied twice shows as a difference). This reads the whole history once;
-- it cannot be cut into ranges, as a second copy can be anywhere.
SELECT COUNT(*),
       COUNT(DISTINCT JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.legacy_logUID')))
FROM `tblActivityLog`
WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL
INTO @g2ml_verify_new_rows, @g2ml_verify_new_distinct;

-- @@piece history_new
-- Every copied row compared with its old row, by this site's history
-- number, then the first rows that differ, then the count for the report
-- on erased addresses.
SELECT COUNT(*),
       IFNULL(SUM(CASE WHEN (`r`.`strictDiffers` = 1 OR NOT ((`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) AND (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) AND (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) AND (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) AND (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) AND (`r`.`toolVerBuildTimeSame` = 1) AND (`r`.`logReqIPHexSame` = 1 OR (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`logReqDataSame` = 1 OR `r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`requestLastUpdateSame` = 1))) THEN 1 ELSE 0 END), 0),
       IFNULL(SUM(CASE WHEN NOT (`r`.`strictDiffers` = 1 OR NOT ((`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) AND (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) AND (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) AND (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) AND (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) AND (`r`.`toolVerBuildTimeSame` = 1) AND (`r`.`logReqIPHexSame` = 1 OR (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`logReqDataSame` = 1 OR `r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`requestLastUpdateSame` = 1))) AND NOT (`r`.`ipSame` = 1 AND `r`.`agentSame` = 1 AND `r`.`refererSame` = 1 AND `r`.`pathSame` = 1 AND `r`.`destinationSame` = 1 AND `r`.`userSame` = 1 AND `r`.`keySame` = 1 AND `r`.`errorTypeSame` = 1 AND `r`.`errorDebugSame` = 1 AND `r`.`toolIDSame` = 1 AND `r`.`toolVersionSame` = 1 AND `r`.`toolDevStatusSame` = 1 AND `r`.`toolVerBuildTimeSame` = 1 AND `r`.`logReqIPHexSame` = 1 AND `r`.`logReqDataSame` = 1 AND `r`.`requestLastUpdateSame` = 1) AND `r`.`erased` = 1 THEN 1 ELSE 0 END), 0),
       IFNULL(SUM(CASE WHEN NOT (`r`.`strictDiffers` = 1 OR NOT ((`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) AND (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) AND (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) AND (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) AND (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) AND (`r`.`toolVerBuildTimeSame` = 1) AND (`r`.`logReqIPHexSame` = 1 OR (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`logReqDataSame` = 1 OR `r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`requestLastUpdateSame` = 1))) AND NOT (`r`.`ipSame` = 1 AND `r`.`agentSame` = 1 AND `r`.`refererSame` = 1 AND `r`.`pathSame` = 1 AND `r`.`destinationSame` = 1 AND `r`.`userSame` = 1 AND `r`.`keySame` = 1 AND `r`.`errorTypeSame` = 1 AND `r`.`errorDebugSame` = 1 AND `r`.`toolIDSame` = 1 AND `r`.`toolVersionSame` = 1 AND `r`.`toolDevStatusSame` = 1 AND `r`.`toolVerBuildTimeSame` = 1 AND `r`.`logReqIPHexSame` = 1 AND `r`.`logReqDataSame` = 1 AND `r`.`requestLastUpdateSame` = 1) AND `r`.`erased` = 0 THEN 1 ELSE 0 END), 0),
       IFNULL(SUM(CASE WHEN NOT (`r`.`strictDiffers` = 1 OR NOT ((`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) AND (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) AND (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) AND (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) AND (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) AND (`r`.`toolVerBuildTimeSame` = 1) AND (`r`.`logReqIPHexSame` = 1 OR (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`logReqDataSame` = 1 OR `r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`requestLastUpdateSame` = 1))) AND (`r`.`erased` = 0 AND (`r`.`ipSame` = 0 OR `r`.`agentSame` = 0) AND `r`.`pastCleanUp` = 1) THEN 1 ELSE 0 END), 0),
       IFNULL(SUM(`r`.`pastPurge`), 0)
FROM (
            SELECT
                `n`.`oldNumber`,
                CASE WHEN CRC32(CONCAT_WS('|',
                CAST(`o`.`logUID` AS CHAR),
                IFNULL(CAST(`o`.`logAction` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logStatus` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logRequestShortCode` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logRequestDomain` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logInitiatingMethod` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`errorCode` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logLicenseID` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`activityStart` AS CHAR), '\\N')
                )) = `n`.`strictSum` THEN 0 ELSE 1 END AS `strictDiffers`,
                -- the row's old username is that of an account the move
                -- brought and that is now erased (switched off)
                CASE WHEN `u`.`userUID` IS NOT NULL AND `u`.`isActive` = 0 THEN 1 ELSE 0 END AS `erased`,
                CASE WHEN IFNULL(`o`.`logAction`, '') = 'redirect' THEN 1 ELSE 0 END AS `isClick`,
                -- older than the age clean-up's limit
                CASE WHEN @g2ml_verify_clean_days > 0 AND `n`.`createdAt` < NOW() - INTERVAL @g2ml_verify_clean_days DAY THEN 1 ELSE 0 END AS `pastCleanUp`,
                -- older than the clean-up's purge limit
                CASE WHEN @g2ml_verify_purge_days > 0 AND `n`.`createdAt` < NOW() - INTERVAL @g2ml_verify_purge_days DAY THEN 1 ELSE 0 END AS `pastPurge`,
                CASE WHEN `n`.`v_ip` = '0.0.0.0' THEN 1 ELSE 0 END AS `ipBlank`,
                CASE WHEN `n`.`v_agent` IS NULL THEN 1 ELSE 0 END AS `agentBlank`,
                CASE WHEN `n`.`v_referer` IS NULL THEN 1 ELSE 0 END AS `refererBlank`,
                CASE WHEN `n`.`v_path` IS NULL THEN 1 ELSE 0 END AS `pathBlank`,
                CASE WHEN `n`.`v_destination` IS NULL THEN 1 ELSE 0 END AS `destinationBlank`,
                CASE WHEN `n`.`v_user` = '[erased]' AND IFNULL(`o`.`logUser`, '') <> '' THEN 1 ELSE 0 END AS `userErased`,
                CASE WHEN `n`.`v_key` = '[erased]' AND IFNULL(`o`.`custAPIKey`, '') <> '' THEN 1 ELSE 0 END AS `keyErased`,
                CASE WHEN CONVERT(`o`.`logReqIP` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_ip` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `ipSame`,
                CASE WHEN CONVERT(`o`.`logReqUserAgent` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_agent` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `agentSame`,
                CASE WHEN CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `refererSame`,
                CASE WHEN CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `refererScrubbed`,
                CASE WHEN CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `pathSame`,
                CASE WHEN CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `pathScrubbed`,
                CASE WHEN CONVERT(`o`.`logDestinationURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_destination` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `destinationSame`,
                CASE WHEN CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `userSame`,
                CASE WHEN CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `userScrubbed`,
                CASE WHEN CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `keySame`,
                CASE WHEN CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `keyScrubbed`,
                CASE WHEN CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `errorTypeSame`,
                CASE WHEN CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `errorTypeScrubbed`,
                CASE WHEN CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `errorDebugSame`,
                CASE WHEN CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `errorDebugScrubbed`,
                CASE WHEN CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolIDSame`,
                CASE WHEN CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolIDScrubbed`,
                CASE WHEN CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolVersionSame`,
                CASE WHEN CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolVersionScrubbed`,
                CASE WHEN CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolDevStatusSame`,
                CASE WHEN CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolDevStatusScrubbed`,
                CASE WHEN CONVERT(CAST(`o`.`toolVerBuildTime` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVerBuildTime` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolVerBuildTimeSame`,
                CASE WHEN CONVERT(`o`.`logReqIPHex` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqIPHex` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `logReqIPHexSame`,
                CASE WHEN `n`.`v_logReqIPHex` = '[erased]' AND IFNULL(`o`.`logReqIPHex`, '') <> '' THEN 1 ELSE 0 END AS `logReqIPHexErased`,
                CASE WHEN `n`.`v_logReqData` = '[erased]' AND IFNULL(`o`.`logReqData`, '') <> '' THEN 1 ELSE 0 END AS `logReqDataErased`,
                CASE WHEN CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `logReqDataSame`,
                CASE WHEN CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `logReqDataScrubbed`,
                CASE WHEN CONVERT(CAST(`o`.`requestLastUpdate` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_requestLastUpdate` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `requestLastUpdateSame`
            FROM (
                SELECT
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID')) AS UNSIGNED) AS `oldNumber`,
                    CRC32(CONCAT_WS('|',
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID')) AS CHAR),
                    CASE WHEN FIND_IN_SET('logAction', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN '\\N' ELSE CAST(`n`.`logAction` AS CHAR) END,
                    IFNULL(CAST(`n`.`logStatus` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`shortCode` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`requestDomain` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`requestMethod` AS CHAR), '\\N'),
                    IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorCode') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorCode')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorCode')) AS CHAR) END, '\\N'),
                    IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logLicenseID') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logLicenseID')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logLicenseID')) AS CHAR) END, '\\N'),
                    CASE WHEN FIND_IN_SET('activityStart', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart')) AS CHAR) END, '\\N') ELSE CAST(`n`.`createdAt` AS CHAR) END
                    )) AS `strictSum`,
                    `n`.`createdAt`,
                    CASE WHEN FIND_IN_SET('logReqIP', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN NULL ELSE `n`.`ipAddress` END AS `v_ip`,
                    `n`.`requestUserAgent` AS `v_agent`,
                    `n`.`requestReferer` AS `v_referer`,
                    `n`.`requestPath` AS `v_path`,
                    `n`.`destinationURL` AS `v_destination`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logUser') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logUser')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logUser')) AS CHAR) END AS `v_user`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.custAPIKey') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.custAPIKey')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.custAPIKey')) AS CHAR) END AS `v_key`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorType') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorType')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorType')) AS CHAR) END AS `v_errorType`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorDebug') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorDebug')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorDebug')) AS CHAR) END AS `v_errorDebug`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolID') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolID')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolID')) AS CHAR) END AS `v_toolID`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolVersion') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolVersion')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolVersion')) AS CHAR) END AS `v_toolVersion`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus')) AS CHAR) END AS `v_toolDevStatus`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime')) AS CHAR) END AS `v_toolVerBuildTime`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex')) AS CHAR) END AS `v_logReqIPHex`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logReqData') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logReqData')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logReqData')) AS CHAR) END AS `v_logReqData`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate')) AS CHAR) END AS `v_requestLastUpdate`
                FROM `tblActivityLog` `n`
                WHERE JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID') IS NOT NULL
                  AND (@g2ml_verify_new_from IS NULL OR `n`.`logUID` >= @g2ml_verify_new_from)
                  AND (@g2ml_verify_new_to IS NULL OR `n`.`logUID` <= @g2ml_verify_new_to)
            ) `n`
            INNER JOIN `mwtools_mwlink`.`tblActivityLog` `o`
                    ON `o`.`logUID` = `n`.`oldNumber`
            LEFT JOIN `tblLegacyImportMap` `mu`
                   ON `mu`.`legacyTable` = 'tblCustomers'
                  AND `mu`.`legacyKey` = SHA2(CONVERT(`o`.`logUser` USING utf8mb4), 256)
            LEFT JOIN `tblUsers` `u`
                   ON `u`.`userUID` = CAST(`mu`.`newKey` AS UNSIGNED)
) `r`
INTO @g2ml_verify_matched, @g2ml_verify_different, @g2ml_verify_cleaned_erasure, @g2ml_verify_cleaned_other,
     @g2ml_verify_cleaned_by_clean_up, @g2ml_verify_matched_past_purge;

-- The first 20 rows that differ, by old number.
SELECT '4. History rows that differ' AS `section`,
       `r`.`oldNumber`,
       CASE WHEN `r`.`strictDiffers` = 1 THEN 'yes' ELSE 'no' END AS `otherValuesDiffer`,
       CASE WHEN `r`.`erased` = 1 THEN 'yes' ELSE 'no' END AS `accountErased`,
       CASE WHEN `r`.`pastCleanUp` = 1 THEN 'yes' ELSE 'no' END AS `olderThanCleanUp`,
       CASE WHEN `r`.`ipSame` = 1 THEN 'same' WHEN (`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) THEN 'cleaned' ELSE 'DIFFERENT' END AS `ipAddress`,
       CASE WHEN `r`.`agentSame` = 1 THEN 'same' WHEN (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) THEN 'cleaned' ELSE 'DIFFERENT' END AS `browserDetails`,
       CASE WHEN `r`.`refererSame` = 1 THEN 'same' WHEN (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) THEN 'cleaned' ELSE 'DIFFERENT' END AS `referringPage`,
       CASE WHEN `r`.`pathSame` = 1 THEN 'same' WHEN (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) THEN 'cleaned' ELSE 'DIFFERENT' END AS `requestPath`,
       CASE WHEN `r`.`destinationSame` = 1 THEN 'same' WHEN (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) THEN 'cleaned' ELSE 'DIFFERENT' END AS `destination`,
       CASE WHEN `r`.`userSame` = 1 THEN 'same' WHEN (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) THEN 'cleaned' ELSE 'DIFFERENT' END AS `oldUsername`,
       CASE WHEN `r`.`keySame` = 1 THEN 'same' WHEN (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) THEN 'cleaned' ELSE 'DIFFERENT' END AS `oldKey`,
       CASE WHEN `r`.`errorTypeSame` = 1 THEN 'same' WHEN (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `errorType`,
       CASE WHEN `r`.`errorDebugSame` = 1 THEN 'same' WHEN (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `errorDebug`,
       CASE WHEN `r`.`toolIDSame` = 1 THEN 'same' WHEN (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `toolID`,
       CASE WHEN `r`.`toolVersionSame` = 1 THEN 'same' WHEN (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `toolVersion`,
       CASE WHEN `r`.`toolDevStatusSame` = 1 THEN 'same' WHEN (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `toolDevStatus`,
       CASE WHEN `r`.`toolVerBuildTimeSame` = 1 THEN 'same' ELSE 'DIFFERENT' END AS `toolVerBuildTime`,
       CASE WHEN `r`.`logReqIPHexSame` = 1 THEN 'same' WHEN (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1) THEN 'cleaned' ELSE 'DIFFERENT' END AS `logReqIPHex`,
       CASE WHEN `r`.`logReqDataSame` = 1 THEN 'same' WHEN (`r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) THEN 'cleaned' ELSE 'DIFFERENT' END AS `logReqData`,
       CASE WHEN `r`.`requestLastUpdateSame` = 1 THEN 'same' ELSE 'DIFFERENT' END AS `requestLastUpdate`
FROM (
            SELECT
                `n`.`oldNumber`,
                CASE WHEN CRC32(CONCAT_WS('|',
                CAST(`o`.`logUID` AS CHAR),
                IFNULL(CAST(`o`.`logAction` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logStatus` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logRequestShortCode` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logRequestDomain` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logInitiatingMethod` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`errorCode` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`logLicenseID` AS CHAR), '\\N'),
                IFNULL(CAST(`o`.`activityStart` AS CHAR), '\\N')
                )) = `n`.`strictSum` THEN 0 ELSE 1 END AS `strictDiffers`,
                -- the row's old username is that of an account the move
                -- brought and that is now erased (switched off)
                CASE WHEN `u`.`userUID` IS NOT NULL AND `u`.`isActive` = 0 THEN 1 ELSE 0 END AS `erased`,
                CASE WHEN IFNULL(`o`.`logAction`, '') = 'redirect' THEN 1 ELSE 0 END AS `isClick`,
                -- older than the age clean-up's limit
                CASE WHEN @g2ml_verify_clean_days > 0 AND `n`.`createdAt` < NOW() - INTERVAL @g2ml_verify_clean_days DAY THEN 1 ELSE 0 END AS `pastCleanUp`,
                -- older than the clean-up's purge limit
                CASE WHEN @g2ml_verify_purge_days > 0 AND `n`.`createdAt` < NOW() - INTERVAL @g2ml_verify_purge_days DAY THEN 1 ELSE 0 END AS `pastPurge`,
                CASE WHEN `n`.`v_ip` = '0.0.0.0' THEN 1 ELSE 0 END AS `ipBlank`,
                CASE WHEN `n`.`v_agent` IS NULL THEN 1 ELSE 0 END AS `agentBlank`,
                CASE WHEN `n`.`v_referer` IS NULL THEN 1 ELSE 0 END AS `refererBlank`,
                CASE WHEN `n`.`v_path` IS NULL THEN 1 ELSE 0 END AS `pathBlank`,
                CASE WHEN `n`.`v_destination` IS NULL THEN 1 ELSE 0 END AS `destinationBlank`,
                CASE WHEN `n`.`v_user` = '[erased]' AND IFNULL(`o`.`logUser`, '') <> '' THEN 1 ELSE 0 END AS `userErased`,
                CASE WHEN `n`.`v_key` = '[erased]' AND IFNULL(`o`.`custAPIKey`, '') <> '' THEN 1 ELSE 0 END AS `keyErased`,
                CASE WHEN CONVERT(`o`.`logReqIP` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_ip` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `ipSame`,
                CASE WHEN CONVERT(`o`.`logReqUserAgent` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_agent` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `agentSame`,
                CASE WHEN CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `refererSame`,
                CASE WHEN CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_referer` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logReqRefURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `refererScrubbed`,
                CASE WHEN CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `pathSame`,
                CASE WHEN CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_path` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logInitiatingURL` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `pathScrubbed`,
                CASE WHEN CONVERT(`o`.`logDestinationURL` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_destination` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `destinationSame`,
                CASE WHEN CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `userSame`,
                CASE WHEN CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_user` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logUser` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `userScrubbed`,
                CASE WHEN CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `keySame`,
                CASE WHEN CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_key` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`custAPIKey` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `keyScrubbed`,
                CASE WHEN CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `errorTypeSame`,
                CASE WHEN CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_errorType` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`errorType` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `errorTypeScrubbed`,
                CASE WHEN CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `errorDebugSame`,
                CASE WHEN CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`errorDebug` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `errorDebugScrubbed`,
                CASE WHEN CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolIDSame`,
                CASE WHEN CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolID` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolID` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolIDScrubbed`,
                CASE WHEN CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolVersionSame`,
                CASE WHEN CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolVersion` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolVersionScrubbed`,
                CASE WHEN CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolDevStatusSame`,
                CASE WHEN CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`toolDevStatus` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `toolDevStatusScrubbed`,
                CASE WHEN CONVERT(CAST(`o`.`toolVerBuildTime` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_toolVerBuildTime` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `toolVerBuildTimeSame`,
                CASE WHEN CONVERT(`o`.`logReqIPHex` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqIPHex` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `logReqIPHexSame`,
                CASE WHEN `n`.`v_logReqIPHex` = '[erased]' AND IFNULL(`o`.`logReqIPHex`, '') <> '' THEN 1 ELSE 0 END AS `logReqIPHexErased`,
                CASE WHEN `n`.`v_logReqData` = '[erased]' AND IFNULL(`o`.`logReqData`, '') <> '' THEN 1 ELSE 0 END AS `logReqDataErased`,
                CASE WHEN CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `logReqDataSame`,
                CASE WHEN CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin THEN 0 ELSE CASE WHEN INSTR(LOWER(CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]') > 0 AND EXISTS (
                        SELECT 1 FROM (
                          SELECT LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin AS `email`
                          FROM `mwtools_mwlink`.`tblCustomers` `c`
                          INNER JOIN `tblLegacyImportMap` `me`
                                  ON `me`.`legacyTable` = 'tblCustomers'
                                 AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                          INNER JOIN `tblUsers` `ux`
                                  ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
                          WHERE `ux`.`isActive` = 0
                            AND IFNULL(`c`.`custContactEmail`, '') <> ''
                        ) `e`
                        WHERE (INSTR(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`) > 0 OR INSTR(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), REPLACE(`e`.`email`, '@', '%40')) > 0)
                          AND REPLACE(LOWER(CONVERT(`n`.`v_logReqData` USING utf8mb4) COLLATE utf8mb4_bin), '[erased]', '') = REPLACE(REPLACE(LOWER(CONVERT(`o`.`logReqData` USING utf8mb4) COLLATE utf8mb4_bin), `e`.`email`, ''), REPLACE(`e`.`email`, '@', '%40'), '')
                    ) THEN 1 ELSE 0 END END AS `logReqDataScrubbed`,
                CASE WHEN CONVERT(CAST(`o`.`requestLastUpdate` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin <=> CONVERT(`n`.`v_requestLastUpdate` USING utf8mb4) COLLATE utf8mb4_bin THEN 1 ELSE 0 END AS `requestLastUpdateSame`
            FROM (
                SELECT
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID')) AS UNSIGNED) AS `oldNumber`,
                    CRC32(CONCAT_WS('|',
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID')) AS CHAR),
                    CASE WHEN FIND_IN_SET('logAction', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN '\\N' ELSE CAST(`n`.`logAction` AS CHAR) END,
                    IFNULL(CAST(`n`.`logStatus` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`shortCode` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`requestDomain` AS CHAR), '\\N'),
                    IFNULL(CAST(`n`.`requestMethod` AS CHAR), '\\N'),
                    IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorCode') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorCode')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorCode')) AS CHAR) END, '\\N'),
                    IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logLicenseID') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logLicenseID')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logLicenseID')) AS CHAR) END, '\\N'),
                    CASE WHEN FIND_IN_SET('activityStart', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN IFNULL(CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyActivityStart')) AS CHAR) END, '\\N') ELSE CAST(`n`.`createdAt` AS CHAR) END
                    )) AS `strictSum`,
                    `n`.`createdAt`,
                    CASE WHEN FIND_IN_SET('logReqIP', IFNULL(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.legacyReplaced')), '')) > 0 THEN NULL ELSE `n`.`ipAddress` END AS `v_ip`,
                    `n`.`requestUserAgent` AS `v_agent`,
                    `n`.`requestReferer` AS `v_referer`,
                    `n`.`requestPath` AS `v_path`,
                    `n`.`destinationURL` AS `v_destination`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logUser') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logUser')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logUser')) AS CHAR) END AS `v_user`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.custAPIKey') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.custAPIKey')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.custAPIKey')) AS CHAR) END AS `v_key`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorType') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorType')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorType')) AS CHAR) END AS `v_errorType`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.errorDebug') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.errorDebug')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.errorDebug')) AS CHAR) END AS `v_errorDebug`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolID') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolID')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolID')) AS CHAR) END AS `v_toolID`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolVersion') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolVersion')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolVersion')) AS CHAR) END AS `v_toolVersion`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolDevStatus')) AS CHAR) END AS `v_toolDevStatus`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.toolVerBuildTime')) AS CHAR) END AS `v_toolVerBuildTime`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logReqIPHex')) AS CHAR) END AS `v_logReqIPHex`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.logReqData') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.logReqData')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.logReqData')) AS CHAR) END AS `v_logReqData`,
                    CASE WHEN JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate') IS NULL OR JSON_TYPE(JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate')) = 'NULL' THEN NULL ELSE CAST(JSON_UNQUOTE(JSON_EXTRACT(`n`.`logData`, '$.requestLastUpdate')) AS CHAR) END AS `v_requestLastUpdate`
                FROM `tblActivityLog` `n`
                WHERE JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID') IS NOT NULL
                  AND (@g2ml_verify_new_from IS NULL OR `n`.`logUID` >= @g2ml_verify_new_from)
                  AND (@g2ml_verify_new_to IS NULL OR `n`.`logUID` <= @g2ml_verify_new_to)
            ) `n`
            INNER JOIN `mwtools_mwlink`.`tblActivityLog` `o`
                    ON `o`.`logUID` = `n`.`oldNumber`
            LEFT JOIN `tblLegacyImportMap` `mu`
                   ON `mu`.`legacyTable` = 'tblCustomers'
                  AND `mu`.`legacyKey` = SHA2(CONVERT(`o`.`logUser` USING utf8mb4), 256)
            LEFT JOIN `tblUsers` `u`
                   ON `u`.`userUID` = CAST(`mu`.`newKey` AS UNSIGNED)
) `r`
WHERE (`r`.`strictDiffers` = 1 OR NOT ((`r`.`ipSame` = 1 OR (`r`.`ipBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`agentSame` = 1 OR (`r`.`agentBlank` = 1 AND (`r`.`erased` = 1 OR `r`.`pastCleanUp` = 1))) AND (`r`.`refererSame` = 1 OR `r`.`refererScrubbed` = 1 OR (`r`.`refererBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`pathSame` = 1 OR `r`.`pathScrubbed` = 1 OR (`r`.`pathBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`destinationSame` = 1 OR (`r`.`destinationBlank` = 1 AND (`r`.`erased` = 1 AND `r`.`isClick` = 0))) AND (`r`.`userSame` = 1 OR `r`.`userScrubbed` = 1 OR (`r`.`userErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`keySame` = 1 OR `r`.`keyScrubbed` = 1 OR (`r`.`keyErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`errorTypeSame` = 1 OR `r`.`errorTypeScrubbed` = 1) AND (`r`.`errorDebugSame` = 1 OR `r`.`errorDebugScrubbed` = 1) AND (`r`.`toolIDSame` = 1 OR `r`.`toolIDScrubbed` = 1) AND (`r`.`toolVersionSame` = 1 OR `r`.`toolVersionScrubbed` = 1) AND (`r`.`toolDevStatusSame` = 1 OR `r`.`toolDevStatusScrubbed` = 1) AND (`r`.`toolVerBuildTimeSame` = 1) AND (`r`.`logReqIPHexSame` = 1 OR (`r`.`logReqIPHexErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`logReqDataSame` = 1 OR `r`.`logReqDataScrubbed` = 1 OR (`r`.`logReqDataErased` = 1 AND `r`.`erased` = 1)) AND (`r`.`requestLastUpdateSame` = 1)))
ORDER BY `r`.`oldNumber`
LIMIT 20;

-- REPORT ONLY: copied history rows that still hold the old email address of
-- an erased moved account in logData, the request path or the referring page.
-- Erasure (#247) replaces such an address in every row present when it runs,
-- but a row copied AFTER the erasure (from an updated export) arrives as it
-- was, unless it is the erased person's own row (migration 007). This counts
-- them so a person can decide whether to run the erasure's clean-up again.
-- It may also count a near miss (jimbob@example.test for bob@example.test),
-- which erasure rightly leaves alone. It does not change the result.
SELECT COUNT(*)
FROM `tblActivityLog` `n`
WHERE JSON_EXTRACT(`n`.`logData`, '$.legacy_logUID') IS NOT NULL
  AND (@g2ml_verify_new_from IS NULL OR `n`.`logUID` >= @g2ml_verify_new_from)
  AND (@g2ml_verify_new_to IS NULL OR `n`.`logUID` <= @g2ml_verify_new_to)
  AND EXISTS (
        SELECT 1
        FROM `mwtools_mwlink`.`tblCustomers` `c`
        INNER JOIN `tblLegacyImportMap` `me`
                ON `me`.`legacyTable` = 'tblCustomers'
               AND `me`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
        INNER JOIN `tblUsers` `ux`
                ON `ux`.`userUID` = CAST(`me`.`newKey` AS UNSIGNED)
        WHERE `ux`.`isActive` = 0
          AND IFNULL(`c`.`custContactEmail`, '') <> ''
          AND (INSTR(LOWER(CONVERT(CONCAT_WS(' ', CAST(`n`.`logData` AS CHAR), `n`.`requestPath`, `n`.`requestReferer`) USING utf8mb4)) COLLATE utf8mb4_bin, LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin) > 0
               OR INSTR(LOWER(CONVERT(CONCAT_WS(' ', CAST(`n`.`logData` AS CHAR), `n`.`requestPath`, `n`.`requestReferer`) USING utf8mb4)) COLLATE utf8mb4_bin, REPLACE(LOWER(CONVERT(`c`.`custContactEmail` USING utf8mb4)) COLLATE utf8mb4_bin, '@', '%40')) > 0)
  )
INTO @g2ml_verify_erased_address_rows;

-- @@piece overall
SET @g2ml_verify_cleaned  = @g2ml_verify_cleaned_erasure + @g2ml_verify_cleaned_other;
-- copied once, gone now
SET @g2ml_verify_gone     = @g2ml_verify_old_recorded - @g2ml_verify_matched;
SET @g2ml_verify_purged   = CASE WHEN @g2ml_verify_clean_up_on = 1
                                 THEN LEAST(@g2ml_verify_gone, @g2ml_verify_recorded_past_purge - @g2ml_verify_matched_past_purge)
                                 ELSE 0 END;
SET @g2ml_verify_not_copied = @g2ml_verify_old_rows - @g2ml_verify_old_recorded;
-- What a person must decide about the history: rows that look cleaned by a
-- clean-up that is switched off now, and copied rows that are gone for no
-- reason the move knows.
SET @g2ml_verify_history_decisions =
      CASE WHEN @g2ml_verify_clean_up_on = 1 THEN 0 ELSE @g2ml_verify_cleaned_by_clean_up END
    + (@g2ml_verify_gone - @g2ml_verify_purged);

SELECT '4. Activity history' AS `section`,
       CAST(@g2ml_verify_old_rows AS UNSIGNED) AS `oldRows`,
       CAST(@g2ml_verify_new_rows AS UNSIGNED) AS `copiedRows`,
       CAST(@g2ml_verify_matched - @g2ml_verify_different - @g2ml_verify_cleaned AS SIGNED) AS `copiedExactly`,
       CAST(@g2ml_verify_cleaned_erasure AS UNSIGNED) AS `cleanedByErasure`,
       CAST(@g2ml_verify_cleaned_by_clean_up AS UNSIGNED) AS `cleanedByCleanUp`,
       CAST(@g2ml_verify_cleaned AS UNSIGNED) AS `copiedThenCleaned`,
       CAST(@g2ml_verify_different AS UNSIGNED) AS `different`,
       CAST(@g2ml_verify_purged AS UNSIGNED) AS `deletedByCleanUp`,
       CAST(@g2ml_verify_gone - @g2ml_verify_purged AS SIGNED) AS `goneForNoKnownReason`,
       CAST(@g2ml_verify_not_copied AS SIGNED) AS `notCopied`,
       CAST(@g2ml_verify_new_rows - @g2ml_verify_matched AS SIGNED) AS `copiedButNotInThisExport`,
       CAST(@g2ml_verify_clean_days AS UNSIGNED) AS `cleanUpDays`,
       CASE WHEN @g2ml_verify_clean_up_on = 1 THEN 'on' ELSE 'off' END AS `cleanUpSwitch`,
       CASE
           WHEN @g2ml_verify_new_rows <> @g2ml_verify_new_distinct
           THEN 'FAIL: an old row was copied twice'
           WHEN @g2ml_verify_different > 0
           THEN 'FAIL: copied rows differ from the old rows (see the list below)'
           WHEN @g2ml_verify_not_copied > 0
           THEN 'FAIL: not all copied yet (run step 007 again)'
           WHEN @g2ml_verify_matched < @g2ml_verify_new_rows
           THEN 'FAIL: rows were copied that this export does not have (is it an older export?)'
           WHEN @g2ml_verify_history_decisions > 0
           THEN 'NEEDS YOUR DECISION: rows look cleaned by the clean-up while it is switched off, or copied rows are gone'
           ELSE 'PASS'
       END AS `status`;

-- The count of copied history rows still holding an erased person's
-- address (worked out in the history_new piece; report only).
SELECT '4. History rows still holding an erased person''s address' AS `section`,
       CAST(@g2ml_verify_erased_address_rows AS UNSIGNED) AS `rows`,
       'Report only; see the comment in verify_old_data_move.sql' AS `note`;

SET @g2ml_verify_activity_ok = (
    @g2ml_verify_new_rows = @g2ml_verify_new_distinct
    AND @g2ml_verify_different = 0
    AND @g2ml_verify_not_copied = 0
    AND @g2ml_verify_matched = @g2ml_verify_new_rows
);

-- ============================================================================
-- 5. Overall
-- ============================================================================
SET @g2ml_verify_neither =
    (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
     WHERE `o`.`custOrgShortURLDomain` IS NOT NULL AND TRIM(`o`.`custOrgShortURLDomain`) <> ''
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
                       AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` IN ('tblCustomerOrg', 'tblCustomerOrg:shortURLDomain')
                       AND `s`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomerOrg'
                       AND `m`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCustomerOrg'
                       AND `s`.`legacyKey` = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCustomers'
                       AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256))
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCustomers'
                       AND `s`.`legacyKey` = SHA2(CONVERT(IFNULL(`o`.`custUsername`, '') USING utf8mb4), 256)))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCategories` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblCategories'
                       AND `m`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblCategories'
                       AND `s`.`legacyKey` = CONVERT(IFNULL(`o`.`categoryID`, '') USING utf8mb4) COLLATE utf8mb4_bin))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblShortURLs'
                       AND `m`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblShortURLs'
                       AND `s`.`legacyKey` = CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettingsDictionary` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblSettingsDictionary'
                       AND `m`.`legacyKey` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblSettingsDictionary'
                       AND `s`.`legacyKey` = CONVERT(`o`.`settingsID` USING utf8mb4) COLLATE utf8mb4_bin))
  + (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblSettings` `o`
     WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` `m` WHERE `m`.`legacyTable` = 'tblSettings'
                       AND `m`.`legacyKey` = CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin)
       AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportSkipped` `s` WHERE `s`.`legacyTable` = 'tblSettings'
                       AND `s`.`legacyKey` = CONVERT(CONCAT_WS('|', `o`.`settingsID`, IFNULL(`o`.`settingsScope`, ''), IFNULL(`o`.`settingsGroup`, '')) USING utf8mb4) COLLATE utf8mb4_bin));

-- Old links that worked and do not work here, or need an owner (D-028, D-140).
SET @g2ml_verify_link_decisions =
    (SELECT COUNT(*) FROM `tblLegacyImportSkipped`
     WHERE `legacyTable` = 'tblShortURLs' AND `reason` NOT IN ('no-code', 'no-destination'))
  + (SELECT COUNT(*) FROM `tblShortURLs` `n`
     INNER JOIN `tblLegacyImportMap` `m`
             ON `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
     WHERE `n`.`sharedShortCode` IS NULL
       AND (
             `n`.`orgHandle` = '[default]'
             OR NOT EXISTS (
                 SELECT 1 FROM `tblOrgShortDomains` `d`
                 WHERE `d`.`orgHandle` = `n`.`orgHandle`
                   AND `d`.`isDefault` = 1
                   AND `d`.`isActive` = 1
                   AND `d`.`verificationStatus` = 'verified'
             )
       ))
  + (SELECT COUNT(*) FROM `tblShortURLs` `n`
     INNER JOIN `tblLegacyImportMap` `m`
             ON `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
     WHERE `n`.`createdByUserUID` IS NULL);

-- Each kind counts unless the owner has accepted it; the history questions
-- come from section 4.
SET @g2ml_verify_needs_decision = @g2ml_verify_link_decisions + @g2ml_verify_history_decisions;
SET @g2ml_verify_unaccepted =
      CASE WHEN IFNULL(@g2ml_verify_accept_links, 0) = 1 THEN 0 ELSE @g2ml_verify_link_decisions END
    + CASE WHEN IFNULL(@g2ml_verify_accept_history, 0) = 1 THEN 0 ELSE @g2ml_verify_history_decisions END;

SELECT '5. Overall' AS `section`,
       CASE
           WHEN @g2ml_verify_neither <> 0 OR @g2ml_verify_activity_ok <> 1
           THEN 'FAIL'
           WHEN @g2ml_verify_unaccepted > 0
           THEN 'NEEDS YOUR DECISION'
           WHEN @g2ml_verify_needs_decision > 0
           THEN 'PASS (accepted)'
           ELSE 'PASS'
       END AS `result`,
       CAST(@g2ml_verify_neither AS UNSIGNED) AS `oldRowsNeitherBroughtNorListed`,
       CASE WHEN @g2ml_verify_activity_ok = 1 THEN 'complete and exact' ELSE 'NOT complete or not exact' END AS `activityHistory`,
       CAST(@g2ml_verify_needs_decision AS UNSIGNED) AS `itemsNeedingDecision`,
       CAST(@g2ml_verify_link_decisions AS UNSIGNED) AS `linkQuestions`,
       CAST(@g2ml_verify_history_decisions AS UNSIGNED) AS `historyQuestions`,
       CASE WHEN IFNULL(@g2ml_verify_accept_links, 0) = 1 THEN 'yes' ELSE 'no' END AS `linkQuestionsAccepted`,
       CASE WHEN IFNULL(@g2ml_verify_accept_history, 0) = 1 THEN 'yes' ELSE 'no' END AS `historyQuestionsAccepted`,
       'Read the lists in sections 2 and 3 whatever the result' AS `note`;
