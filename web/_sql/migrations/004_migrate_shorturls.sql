-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 004: short links
-- =============================================================================
-- Brings the old short links (mwtools_mwlink.tblShortURLs) into tblShortURLs.
-- These are LIVE links that people have printed and shared: keeping them
-- working is the point of the whole move. Part of the old data move (#317,
-- D-002, D-010); run after 001, 002 and 003, normally through
-- web/_sql/move_old_data.php.
--
-- WHAT COMES ACROSS. Each link keeps its code, organisation, destination,
-- alias, category, UTM values, start and end dates. It is switched on
-- (isActive = 1) and marked createdVia = 'import'. It keeps its old number
-- (urlUID) when that number is free here; when a link made in the new site
-- already has the number, the old link is still brought, with a new number
-- (#317 review: an updated export and the new site hand out the same
-- numbers). Nothing else refers to a link by its number, and the
-- verification lists every link whose number changed.
--
-- WHO OWNS IT (createdByUserUID), so it shows in "My Links" and in the
-- owner's data export. The old tables, as far as these scripts know them, do
-- not record who made a link, so the owner is worked out like this:
--   a link of an organisation  → the organisation's old administrator
--                                (custAdminUsername), if that account came
--                                across; otherwise the organisation's only
--                                old account, if it had exactly one and it
--                                came across; otherwise nobody;
--   a link with no organisation → the account named when the move is run
--                                (move_old_data.php --links-owner=Salem874,
--                                owner decision D-028, which sets
--                                @g2ml_move_links_owner); nobody when no
--                                account is named.
-- An owner must be an active, not suspended account that is still in the
-- link's organisation ('[default]' for a link with no organisation). Every
-- link is brought with no owner and then given one, so the same rule also
-- runs on a later run, for the links an earlier run brought WITHOUT an owner
-- (for example when --links-owner was left out, or the organisation's
-- administrator came in an updated export). It only gives an owner to such a
-- link while nobody has changed it since (its organisation, code,
-- destination, alias and on/off state are as the move left them; a
-- fingerprint is kept in tblLegacyImportMap under 'tblShortURLs:noOwner').
-- So a link whose owner was erased, or that someone has edited, is never
-- handed to anybody. The verification lists every link left with no owner.
-- This rule is an assumption: the real export may hold a column that says
-- who made each link (dry_run.sql lists the old columns no script reads).
--
-- g2my.link CODES (owner decision D-003, #289). The links are given their
-- g2my.link code (sharedShortCode) here, by the same rule as migration 044:
-- first the default organisation's links, then the links of every
-- organisation with no verified, active, default short domain of its own
-- (switched-on links first, then the lowest number first). A link whose code
-- someone else already holds on g2my.link is left off it and listed by the
-- verification script; each one needs a decision (a new code, or a short
-- domain for its organisation). Links of an organisation with its own
-- verified domain stay on that domain only. Running 044 afterwards is
-- harmless but no longer needed.
--
-- WHAT DOES NOT COME ACROSS, AND IS LISTED INSTEAD (tblLegacyImportSkipped).
-- An existing link is never overwritten: before #317 a clash quietly replaced
-- the destination of a link already in the new site.
--   org-not-moved     its organisation did not come across (step 001)
--   no-code           the old link has no code
--   no-destination    it has neither a destination nor an alias, so it could
--                     never send anybody anywhere
--   code-taken        a link made in the new site already has this code in
--                     the same organisation (ignoring capitals); it is not
--                     changed
--   duplicate-in-old  another link of the same organisation has the same
--                     code ignoring capitals (the new site does not tell
--                     capitals apart in codes) and wins: one brought by an
--                     earlier run always does; otherwise the lowest-numbered
--                     one that can come across. A link left behind for
--                     another reason never wins.
--
-- SAFE TO RUN AGAIN: a link brought across once is never brought again and
-- never overwritten from the old data, even after it has been edited or
-- deleted in the new site. The only later changes this file makes to a link
-- it brought are filling in an empty g2my.link code and giving an owner to
-- an unchanged link it brought with none (both above). The new site's own
-- "last updated" time of such a link is left as it was.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      Phase 1; made safe, owned and re-runnable in #317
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

-- A second check: when an account is named to own the links with no
-- organisation, it must exist, be active and not suspended, and be in the
-- default organisation. (To name one by hand, put
--   SET @g2ml_move_links_owner = 'Salem874';
-- before this file in the same session.)
SET @g2ml_move_sql = IF(
    @g2ml_move_links_owner IS NULL
    OR EXISTS (
        SELECT 1 FROM `tblUsers` `u`
        WHERE `u`.`username` = CONVERT(@g2ml_move_links_owner USING utf8mb4) COLLATE utf8mb4_unicode_ci
          AND `u`.`isActive` = 1
          AND `u`.`isSuspended` = 0
          AND `u`.`orgHandle` = '[default]'
    ),
    'DO 0',
    'SELECT 1 FROM `STOP: the account named to own the links does not exist`'
);
PREPARE g2ml_move_statement FROM @g2ml_move_sql;
EXECUTE g2ml_move_statement;
DEALLOCATE PREPARE g2ml_move_statement;

START TRANSACTION;

-- =========================================================================
-- Step 1: the old links that cannot come across, and why
-- =========================================================================
DELETE FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblShortURLs';

INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblShortURLs', `k`.`legacyKey`, `k`.`reason`, NULL
FROM (
    SELECT
        CONVERT(`old`.`urlUID` USING utf8mb4) AS `legacyKey`,
        CASE
            WHEN NULLIF(`old`.`urlOrgID`, '') IS NOT NULL
                 AND NOT EXISTS (
                     SELECT 1 FROM `tblLegacyImportMap` `mo`
                     WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                       AND `mo`.`legacyKey` = CONVERT(`old`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'org-not-moved'
            WHEN `old`.`urlID` IS NULL OR TRIM(`old`.`urlID`) = ''
            THEN 'no-code'
            WHEN (`old`.`urlLong` IS NULL OR TRIM(`old`.`urlLong`) = '')
                 AND (`old`.`urlRedirAlias` IS NULL OR TRIM(`old`.`urlRedirAlias`) = '')
            THEN 'no-destination'
            WHEN EXISTS (
                     SELECT 1 FROM `tblShortURLs` `n`
                     WHERE `n`.`shortCode` = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND NOT EXISTS (
                           SELECT 1 FROM `tblLegacyImportMap` `ml`
                           WHERE `ml`.`legacyTable` = 'tblShortURLs'
                             AND `ml`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
                       )
                 )
            THEN 'code-taken'
            ELSE NULL
        END AS `reason`
    FROM `mwtools_mwlink`.`tblShortURLs` `old`
    WHERE NOT EXISTS (
              SELECT 1 FROM `tblLegacyImportMap` `m`
              WHERE `m`.`legacyTable` = 'tblShortURLs'
                AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
          )
) `k`
WHERE `k`.`reason` IS NOT NULL;

-- Second pass: duplicates. Worked out only now, so that a link left behind
-- above can never win over one that can come across (#317 review). A link is
-- a duplicate when its code (ignoring capitals) in its organisation already
-- belongs to a link an earlier run brought, or is shared with another old
-- link of that organisation that was brought before or can come across and
-- has a lower number.
INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblShortURLs', CONVERT(`old`.`urlUID` USING utf8mb4), 'duplicate-in-old', NULL
FROM `mwtools_mwlink`.`tblShortURLs` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblShortURLs' AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblShortURLs' AND `s`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND (
          EXISTS (
              SELECT 1
              FROM `tblShortURLs` `n`
              INNER JOIN `tblLegacyImportMap` `ml`
                      ON `ml`.`legacyTable` = 'tblShortURLs'
                     AND `ml`.`newKey` = CAST(`n`.`urlUID` AS CHAR)
              WHERE `n`.`shortCode` = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
          )
          OR EXISTS (
              SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs` `o2`
              WHERE CONVERT(`o2`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                AND CONVERT(IFNULL(NULLIF(`o2`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
                AND `o2`.`urlUID` <> `old`.`urlUID`
                AND (
                        EXISTS (
                            SELECT 1 FROM `tblLegacyImportMap` `m2`
                            WHERE `m2`.`legacyTable` = 'tblShortURLs' AND `m2`.`legacyKey` = CONVERT(`o2`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
                        )
                        OR (
                            NOT EXISTS (
                                SELECT 1 FROM `tblLegacyImportSkipped` `s2`
                                WHERE `s2`.`legacyTable` = 'tblShortURLs' AND `s2`.`legacyKey` = CONVERT(`o2`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
                            )
                            AND `o2`.`urlUID` < `old`.`urlUID`
                        )
                    )
          )
      );

-- =========================================================================
-- Step 2: bring the others across
-- =========================================================================
-- 2a. Those whose old number is free here keep it.
INSERT INTO `tblShortURLs` (
    `urlUID`,
    `orgHandle`,
    `shortCode`,
    `destinationURL`,
    `destinationType`,
    `redirectAlias`,
    `title`,
    `categoryID`,
    `createdByUserUID`,
    `createdVia`,
    `utmSource`,
    `utmMedium`,
    `utmCampaign`,
    `utmTerm`,
    `utmContent`,
    `validateDestination`,
    `allowLinksPage`,
    `isActive`,
    `startDate`,
    `endDate`,
    `urlNotes`,
    `createdAt`,
    `updatedAt`
)
SELECT
    `old`.`urlUID`,
    CASE
        WHEN NULLIF(`old`.`urlOrgID`, '') IS NULL THEN '[default]'
        -- the organisation's own spelling of its handle (old rows may name it
        -- in other capitals, which the old database treated as the same)
        ELSE (SELECT MIN(`mo`.`newKey`) FROM `tblLegacyImportMap` `mo`
              WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                AND `mo`.`legacyKey` = CONVERT(`old`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    END,
    `old`.`urlID`,
    NULLIF(`old`.`urlLong`, ''),
    CASE
        WHEN `old`.`urlRedirAlias` IS NOT NULL AND `old`.`urlRedirAlias` <> ''
        THEN 'alias'
        ELSE 'url'
    END,
    NULLIF(`old`.`urlRedirAlias`, ''),
    `old`.`urlDescription`,
    `old`.`categoryID`,
    NULL,                                     -- the owner is given in step 3
    'import',
    `old`.`utmSource`,
    `old`.`utmMedium`,
    `old`.`utmCampaign`,
    `old`.`utmTerm`,
    `old`.`utmContent`,
    IFNULL(`old`.`urlValidateRedirURL`, 1),
    IFNULL(`old`.`allowLinksPage`, 0),
    1,
    NULLIF(NULLIF(CAST(`old`.`urlStartDate` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'),
    NULLIF(NULLIF(CAST(`old`.`urlEndDate` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'),
    CONCAT('[Migrated from MWlink] ', IFNULL(`old`.`urlNotes`, '')),
    IFNULL(NULLIF(NULLIF(CAST(`old`.`urlDateAdded` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`urlLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblShortURLs` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblShortURLs'
            AND `s`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblShortURLs` `n`
          WHERE `n`.`urlUID` = `old`.`urlUID`
      )
ORDER BY `old`.`urlUID` ASC;

-- 2b. Those whose old number a link made in the new site already has get a
-- new number. (A link brought in 2a has the same code and organisation, so
-- "not there yet" is checked by code and organisation.)
INSERT INTO `tblShortURLs` (
    `orgHandle`,
    `shortCode`,
    `destinationURL`,
    `destinationType`,
    `redirectAlias`,
    `title`,
    `categoryID`,
    `createdByUserUID`,
    `createdVia`,
    `utmSource`,
    `utmMedium`,
    `utmCampaign`,
    `utmTerm`,
    `utmContent`,
    `validateDestination`,
    `allowLinksPage`,
    `isActive`,
    `startDate`,
    `endDate`,
    `urlNotes`,
    `createdAt`,
    `updatedAt`
)
SELECT
    CASE
        WHEN NULLIF(`old`.`urlOrgID`, '') IS NULL THEN '[default]'
        -- the organisation's own spelling of its handle (old rows may name it
        -- in other capitals, which the old database treated as the same)
        ELSE (SELECT MIN(`mo`.`newKey`) FROM `tblLegacyImportMap` `mo`
              WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                AND `mo`.`legacyKey` = CONVERT(`old`.`urlOrgID` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    END,
    `old`.`urlID`,
    NULLIF(`old`.`urlLong`, ''),
    CASE
        WHEN `old`.`urlRedirAlias` IS NOT NULL AND `old`.`urlRedirAlias` <> ''
        THEN 'alias'
        ELSE 'url'
    END,
    NULLIF(`old`.`urlRedirAlias`, ''),
    `old`.`urlDescription`,
    `old`.`categoryID`,
    NULL,                                     -- the owner is given in step 3
    'import',
    `old`.`utmSource`,
    `old`.`utmMedium`,
    `old`.`utmCampaign`,
    `old`.`utmTerm`,
    `old`.`utmContent`,
    IFNULL(`old`.`urlValidateRedirURL`, 1),
    IFNULL(`old`.`allowLinksPage`, 0),
    1,
    NULLIF(NULLIF(CAST(`old`.`urlStartDate` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'),
    NULLIF(NULLIF(CAST(`old`.`urlEndDate` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'),
    CONCAT('[Migrated from MWlink] ', IFNULL(`old`.`urlNotes`, '')),
    IFNULL(NULLIF(NULLIF(CAST(`old`.`urlDateAdded` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`urlLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblShortURLs` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblShortURLs'
            AND `s`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblShortURLs` `n`
          WHERE `n`.`shortCode` = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
            AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
      )
ORDER BY `old`.`urlUID` ASC;

-- 2c. Mark each link just brought as "brought with no owner yet", with a
-- fingerprint of it as the move left it (step 3 gives owners only while the
-- link still matches its fingerprint).
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblShortURLs:noOwner',
       CAST(`n`.`urlUID` AS CHAR),
       SHA2(CONCAT_WS('|', `n`.`orgHandle`, `n`.`shortCode`, IFNULL(`n`.`destinationURL`, '\\N'), IFNULL(`n`.`redirectAlias`, '\\N'), `n`.`isActive`), 256)
FROM `mwtools_mwlink`.`tblShortURLs` `old`
INNER JOIN `tblShortURLs` `n`
        ON `n`.`shortCode` = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblShortURLs'
            AND `s`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      );

-- 2d. Record what was brought across (the same rows), old number → new.
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblShortURLs',
       CONVERT(`old`.`urlUID` USING utf8mb4),
       CAST(`n`.`urlUID` AS CHAR)
FROM `mwtools_mwlink`.`tblShortURLs` `old`
INNER JOIN `tblShortURLs` `n`
        ON `n`.`shortCode` = CONVERT(`old`.`urlID` USING utf8mb4) COLLATE utf8mb4_unicode_ci
       AND `n`.`orgHandle` = CONVERT(IFNULL(NULLIF(`old`.`urlOrgID`, ''), '[default]') USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblShortURLs'
            AND `m`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblShortURLs'
            AND `s`.`legacyKey` = CONVERT(`old`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin
      );

-- =========================================================================
-- Step 3: owners (see the header for the rule)
-- =========================================================================
-- For every link the move brought with no owner, that still has none and
-- still matches its fingerprint: now, and on every later run.
UPDATE `tblShortURLs`
SET `createdByUserUID` = CASE
        WHEN `tblShortURLs`.`orgHandle` <> '[default]'
        THEN COALESCE(
            -- the organisation's old administrator, when that account came
            -- across and is still an active member of the organisation
            (
                SELECT MIN(`u`.`userUID`)
                FROM `mwtools_mwlink`.`tblCustomerOrg` `o`
                INNER JOIN `mwtools_mwlink`.`tblCustomers` `c`
                        ON CONVERT(`c`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                           = CONVERT(`o`.`custAdminUsername` USING utf8mb4) COLLATE utf8mb4_bin
                       AND CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                           = CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                INNER JOIN `tblLegacyImportMap` `m`
                        ON `m`.`legacyTable` = 'tblCustomers'
                       AND `m`.`legacyKey` = SHA2(CONVERT(`c`.`custUsername` USING utf8mb4), 256)
                INNER JOIN `tblUsers` `u`
                        ON CAST(`u`.`userUID` AS CHAR) = `m`.`newKey`
                WHERE CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `tblShortURLs`.`orgHandle`
                  AND `u`.`isActive` = 1
                  AND `u`.`isSuspended` = 0
                  AND `u`.`orgHandle` = `tblShortURLs`.`orgHandle`
            ),
            -- the organisation's only old account, when it had exactly one
            -- and that account came across and is still an active member
            (
                SELECT CASE
                           WHEN COUNT(*) = 1
                           THEN MAX(CASE
                                        WHEN `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND `u`.`orgHandle` = `tblShortURLs`.`orgHandle`
                                        THEN `u`.`userUID`
                                        ELSE NULL
                                    END)
                           ELSE NULL
                       END
                FROM `mwtools_mwlink`.`tblCustomers` `c`
                LEFT JOIN `tblLegacyImportMap` `m`
                       ON `m`.`legacyTable` = 'tblCustomers'
                      AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`c`.`custUsername`, '') USING utf8mb4), 256)
                LEFT JOIN `tblUsers` `u`
                       ON CAST(`u`.`userUID` AS CHAR) = `m`.`newKey`
                WHERE CONVERT(`c`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `tblShortURLs`.`orgHandle`
            )
        )
        ELSE (
            -- the account named when the move was run, if any
            SELECT MIN(`u`.`userUID`)
            FROM `tblUsers` `u`
            WHERE `u`.`username` = CONVERT(@g2ml_move_links_owner USING utf8mb4) COLLATE utf8mb4_unicode_ci
              AND `u`.`isActive` = 1
              AND `u`.`isSuspended` = 0
              AND `u`.`orgHandle` = '[default]'
        )
    END,
    -- keep the new site's own "last updated" time as it was
    `updatedAt` = `updatedAt`
WHERE `createdByUserUID` IS NULL
  AND EXISTS (
        SELECT 1 FROM `tblLegacyImportMap` `mk`
        WHERE `mk`.`legacyTable` = 'tblShortURLs:noOwner'
          AND `mk`.`legacyKey` = CONVERT(CAST(`tblShortURLs`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin
          AND `mk`.`newKey` = SHA2(CONCAT_WS('|', `tblShortURLs`.`orgHandle`, `tblShortURLs`.`shortCode`, IFNULL(`tblShortURLs`.`destinationURL`, '\\N'), IFNULL(`tblShortURLs`.`redirectAlias`, '\\N'), `tblShortURLs`.`isActive`), 256)
  );

-- A link that now has an owner, or is gone, needs no mark any more.
DELETE FROM `tblLegacyImportMap`
WHERE `legacyTable` = 'tblShortURLs:noOwner'
  AND NOT EXISTS (
        SELECT 1 FROM `tblShortURLs` `s`
        WHERE CONVERT(CAST(`s`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin = `tblLegacyImportMap`.`legacyKey`
          AND `s`.`createdByUserUID` IS NULL
  );

-- =========================================================================
-- Step 4: the g2my.link codes (the rule of migration 044, D-003)
-- =========================================================================
-- Only links brought across by the move that have no g2my.link code yet.
-- UPDATE IGNORE skips a link whose code is already held on g2my.link instead
-- of stopping; the verification script lists each one.

-- 4a. the default organisation's links
UPDATE IGNORE `tblShortURLs`
SET    `sharedShortCode` = `shortCode`,
       `updatedAt` = `updatedAt`
WHERE  `sharedShortCode` IS NULL
   AND `orgHandle` = '[default]'
   AND EXISTS (
        SELECT 1 FROM `tblLegacyImportMap` `m`
        WHERE `m`.`legacyTable` = 'tblShortURLs'
          AND `m`.`newKey` = CAST(`tblShortURLs`.`urlUID` AS CHAR)
   )
ORDER BY `urlUID` ASC;

-- 4b. links of organisations with no verified, active, default short domain
UPDATE IGNORE `tblShortURLs`
SET    `sharedShortCode` = `shortCode`,
       `updatedAt` = `updatedAt`
WHERE  `sharedShortCode` IS NULL
   AND `orgHandle` <> '[default]'
   AND EXISTS (
        SELECT 1 FROM `tblLegacyImportMap` `m`
        WHERE `m`.`legacyTable` = 'tblShortURLs'
          AND `m`.`newKey` = CAST(`tblShortURLs`.`urlUID` AS CHAR)
   )
   AND NOT EXISTS (
        SELECT 1
        FROM   `tblOrgShortDomains` `d`
        WHERE  `d`.`orgHandle`          = `tblShortURLs`.`orgHandle`
           AND `d`.`isDefault`          = 1
           AND `d`.`isActive`           = 1
           AND `d`.`verificationStatus` = 'verified'
   )
ORDER BY `isActive` DESC, `urlUID` ASC;

COMMIT;

-- =========================================================================
-- Report (the verification script has the full lists)
-- =========================================================================
SELECT 'Old data move 004 — short links' AS `report`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblShortURLs`) AS `oldRows`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs') AS `broughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblShortURLs') AS `skipped`,
       (SELECT COUNT(*) FROM `tblShortURLs` `s`
        INNER JOIN `tblLegacyImportMap` `m`
                ON `m`.`legacyTable` = 'tblShortURLs' AND `m`.`newKey` = CAST(`s`.`urlUID` AS CHAR)
        WHERE `s`.`createdByUserUID` IS NULL) AS `withNoOwner`,
       (SELECT COUNT(*) FROM `tblShortURLs` `s`
        INNER JOIN `tblLegacyImportMap` `m`
                ON `m`.`legacyTable` = 'tblShortURLs' AND `m`.`newKey` = CAST(`s`.`urlUID` AS CHAR)
        WHERE `s`.`sharedShortCode` IS NOT NULL) AS `onG2myLink`;
