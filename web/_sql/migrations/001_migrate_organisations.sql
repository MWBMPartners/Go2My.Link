-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 001: organisations
-- =============================================================================
-- Brings the old organisations (mwtools_mwlink.tblCustomerOrg) into
-- tblOrganisations, and each one's own short web address into
-- tblOrgShortDomains. Part of the old data move (#317, owner decisions D-002
-- and D-010): run the files in the order in docs/MIGRATION_PLAN.md, normally
-- through web/_sql/move_old_data.php. Needs step 000 first.
--
-- WHAT COMES ACROSS. Each old organisation keeps its handle (custOrgHandle
-- becomes orgHandle), starts on the Free plan, is marked verified and active,
-- and gets "[Migrated from MWlink]" in front of its notes. An empty old name
-- becomes the handle (the verification script lists those).
--
-- THE OLD [default] ORGANISATION JOINS THE NEW ONE (#403, owner decision
-- D-138). The old service has its own organisation with the handle
-- '[default]', and so does every new site. They are the same thing, so the
-- old one is not left behind as handle-taken: it is recorded as brought
-- across into the new '[default]' (tblLegacyImportMap, newKey '[default]'),
-- and the later steps bring its accounts, categories and links into the new
-- '[default]'. The new '[default]' itself is NOT changed: its name, addresses,
-- plan and notes stay as they are. The old one's short web address is added
-- to it as an extra address (not its main one, which stays g2my.link), so the
-- old service's address keeps belonging to the service and no customer can
-- claim it. Its links are owned as D-028 says (step 004), and its old
-- administrator comes across as an ordinary account, never as an
-- administrator of '[default]' (step 002), because the new '[default]' is the
-- service's own organisation.
--
-- WHAT DOES NOT, AND IS LISTED INSTEAD (tblLegacyImportSkipped):
--   handle-taken   an organisation made in the new site already has this
--                  handle (ignoring capitals), other than '[default]'.
--                  Nothing is merged into it and nothing of it is changed.
--                  Its old members and links stay behind too (reason
--                  org-not-moved in their steps).
--   domain-taken   the organisation came across, but its short web address is
--                  already used here by ANOTHER organisation. That row is not
--                  touched. (An address its own organisation already has is
--                  simply recorded as brought across.)
--
-- SHORT WEB ADDRESSES ARE TRUSTED (#91, #160). They are already live on the
-- old service, so they come across as verificationStatus = 'verified': the
-- redirect only uses a short domain that is verified and active
-- (domain_resolver.php, sp_lookupShortURL). Without this every partner
-- domain would answer "not found" on the day the new site goes live.
--
-- SAFE TO RUN AGAIN. A row already brought across (it is in
-- tblLegacyImportMap) is never brought again and never overwritten from the
-- old data, even if it has been edited or deleted in the new site since (a
-- later change in an updated export is listed by the verification, section
-- 3a). Old rows added to an updated
-- export are brought on the next run.
--
-- WHICH DATABASES: see step 000. The old database is written below as
-- `mwtools_mwlink`; web/_sql/move_old_data.php swaps in the real name.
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

-- Safety check (the same in every data-move file): stop before changing
-- anything unless the selected database is a Go2My.Link database that step
-- 000 has prepared, and is not the old database.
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
-- Step 1: the old organisations that cannot come across, and why
-- =========================================================================
DELETE FROM `tblLegacyImportSkipped`
WHERE `legacyTable` IN ('tblCustomerOrg', 'tblCustomerOrg:shortURLDomain');

INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblCustomerOrg',
       CONVERT(`old`.`custOrgHandle` USING utf8mb4),
       'handle-taken',
       'An organisation made in the new site already has this handle; nothing was merged'
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND EXISTS (
          SELECT 1 FROM `tblOrganisations` `n`
          WHERE `n`.`orgHandle` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
      )
  -- the old [default] joins the new one instead (see the header, #403)
  AND IFNULL(CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci, '') <> '[default]';

-- =========================================================================
-- Step 2: bring the others across
-- =========================================================================
-- The old [default] is not inserted: the new '[default]' is already there
-- and is left as it is. The record below maps the old one to it.
INSERT INTO `tblOrganisations` (
    `orgHandle`,
    `orgName`,
    `orgURL`,
    `orgDomain`,
    `orgFallbackURL`,
    `tierID`,
    `isVerified`,
    `isActive`,
    `orgNotes`,
    `createdAt`,
    `updatedAt`
)
SELECT
    `old`.`custOrgHandle`,
    -- The name is required here; an empty old name becomes the handle.
    CASE
        WHEN `old`.`custOrgName` IS NULL OR TRIM(`old`.`custOrgName`) = ''
        THEN `old`.`custOrgHandle`
        ELSE `old`.`custOrgName`
    END,
    `old`.`custOrgURL`,
    `old`.`custOrgDomain`,
    `old`.`custOrgFallbackURL`,
    'free',                                   -- every old organisation starts on the Free plan
    1,                                        -- existing organisations are trusted
    1,
    CONCAT('[Migrated from MWlink] ', IFNULL(`old`.`custOrgNotes`, '')),
    -- Zero-date/NULL guard: required column → the time of the move (#123)
    IFNULL(NULLIF(NULLIF(CAST(`old`.`custOrgDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    -- Zero-date/NULL guard: optional column → empty (#123)
    NULLIF(NULLIF(CAST(`old`.`custOrgLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomerOrg'
            AND `s`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND IFNULL(CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci, '') <> '[default]';

-- Record what was brought across (the same rows as step 2), and the old
-- [default] as joined to the new one (its newKey is '[default]').
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblCustomerOrg',
       CONVERT(`old`.`custOrgHandle` USING utf8mb4),
       `n`.`orgHandle`
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
INNER JOIN `tblOrganisations` `n`
        ON `n`.`orgHandle` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomerOrg'
            AND `s`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      );

-- =========================================================================
-- Step 3: each organisation's own short web address
-- =========================================================================
-- Only for organisations that came across (now or on an earlier run), whose
-- address has not been brought across before. Taken means held by ANOTHER
-- organisation: an address the organisation already has here (possible only
-- for the old [default], which joins an organisation that exists) is just
-- recorded as brought across below.
INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblCustomerOrg:shortURLDomain',
       CONVERT(`old`.`custOrgHandle` USING utf8mb4),
       'domain-taken',
       CONCAT('The organisation came across, but its short web address is already used here by ',
              (SELECT MIN(`d`.`orgHandle`) FROM `tblOrgShortDomains` `d`
               WHERE `d`.`shortDomain` = CONVERT(`old`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 AND `d`.`orgHandle` <> CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci))
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
WHERE `old`.`custOrgShortURLDomain` IS NOT NULL
  AND TRIM(`old`.`custOrgShortURLDomain`) <> ''
  AND EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND EXISTS (
          SELECT 1 FROM `tblOrgShortDomains` `d`
          WHERE `d`.`shortDomain` = CONVERT(`old`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
            AND `d`.`orgHandle` <> CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
      );

-- The address becomes the organisation's main one (isDefault = 1), unless
-- the organisation already has a main one: then it is an extra address. Only
-- the old [default] can have one already (the new '[default]' has g2my.link).
INSERT INTO `tblOrgShortDomains` (
    `orgHandle`,
    `shortDomain`,
    `isDefault`,
    `isActive`,
    `verificationStatus`,
    `verifiedAt`,
    `createdAt`
)
SELECT
    `old`.`custOrgHandle`,
    `old`.`custOrgShortURLDomain`,
    CASE
        WHEN EXISTS (
                 SELECT 1 FROM `tblOrgShortDomains` `dd`
                 WHERE `dd`.`orgHandle` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                   AND `dd`.`isDefault` = 1
             )
        THEN 0                                -- an extra address of an organisation that already has a main one
        ELSE 1                                -- the organisation's main address
    END,
    1,
    'verified',                               -- grandfathered: already live on the old service
    NOW(),
    IFNULL(NULLIF(NULLIF(CAST(`old`.`custOrgDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW())
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
WHERE `old`.`custOrgShortURLDomain` IS NOT NULL
  AND TRIM(`old`.`custOrgShortURLDomain`) <> ''
  AND EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
            AND `s`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  -- not when its own organisation already has this address
  AND NOT EXISTS (
          SELECT 1 FROM `tblOrgShortDomains` `d`
          WHERE `d`.`shortDomain` = CONVERT(`old`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
      );

INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblCustomerOrg:shortURLDomain',
       CONVERT(`old`.`custOrgHandle` USING utf8mb4),
       `d`.`shortDomain`
FROM `mwtools_mwlink`.`tblCustomerOrg` `old`
INNER JOIN `tblOrgShortDomains` `d`
        ON `d`.`shortDomain` = CONVERT(`old`.`custOrgShortURLDomain` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND `d`.`orgHandle`   = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
            AND `m`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomerOrg:shortURLDomain'
            AND `s`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_bin
      );

COMMIT;

-- =========================================================================
-- Report
-- =========================================================================
SELECT 'Old data move 001 — organisations' AS `report`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomerOrg`) AS `oldRows`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg') AS `broughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomerOrg') AS `skipped`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain') AS `shortDomainsBroughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain') AS `shortDomainsSkipped`;
