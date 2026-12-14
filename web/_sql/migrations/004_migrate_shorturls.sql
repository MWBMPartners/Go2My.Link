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
--   a link of an organisation  → that organisation's administrator (owner
--                                decision D-140): an active, not suspended
--                                account of the organisation whose role is
--                                Admin (an expired staff grant does not
--                                count). With several, the administrator the
--                                old service named (custAdminUsername) wins;
--                                otherwise the lowest account number. An
--                                organisation with no administrator: the
--                                account named for the links with no
--                                organisation (below), so the fallback is the
--                                same account as D-028.
--   a link with no organisation → the account named when the move is run
--                                (move_old_data.php --links-owner=Salem874,
--                                owner decision D-028, which sets
--                                @g2ml_move_links_owner); nobody when no
--                                account is named.
-- An owner must be an active, not suspended account; an administrator must be
-- in the link's organisation, and the named account in '[default]'. Every
-- link is brought with no owner and then given one, so the same rule also
-- runs on a later run, for the links an earlier run brought WITHOUT an owner
-- (for example when --links-owner was left out).
--
-- AN ADMINISTRATOR WHO ARRIVES LATER (owner decision D-144) takes over the
-- links of the organisation that the named account holds only because there
-- was no administrator, unless they have been edited since (step 3b). No
-- other owner is ever changed. It only gives an owner to such a
-- link while nobody has changed it since (its organisation, code,
-- destination, alias and on/off state are as the move left them; a
-- fingerprint is kept in tblLegacyImportMap under 'tblShortURLs:noOwner').
-- So a link whose owner was erased, or that someone has edited, is never
-- handed to anybody. The verification lists every link left with no owner.
-- The real export may hold a column that says who made each link
-- (dry_run.sql lists the old columns no script reads).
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
-- it brought are filling in an empty g2my.link code, giving an owner to an
-- unchanged link it brought with none, and passing an unedited stand-in link
-- to its organisation's administrator (all above). The new site's own
-- "last updated" time of such a link is left as it was.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.2.0
-- @since      Phase 1; made safe, owned and re-runnable in #317; D-140 and D-144 (#405)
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
-- organisation (or no administrator), it must exist, be active and not suspended, and be in the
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
-- 3a. Each organisation's administrator, worked out once and noted for the
-- statements below (the notes are removed again before the COMMIT). Never
-- for '[default]', whose administrators run the whole service (#403).
DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs:orgAdmin';

INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblShortURLs:orgAdmin', `x`.`orgHandle`, CAST(`x`.`userUID` AS CHAR)
FROM (
    SELECT `org`.`orgHandle`,
           (
                SELECT `u`.`userUID`
                FROM `tblUsers` `u`
                -- is this account one the move brought ...
                LEFT JOIN `tblLegacyImportMap` `m`
                       ON `m`.`legacyTable` = 'tblCustomers'
                      AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR)
                -- ... and the one the old service named as administrator?
                LEFT JOIN `mwtools_mwlink`.`tblCustomerOrg` `o`
                       ON CONVERT(`o`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `u`.`orgHandle`
                      AND `m`.`legacyKey` = SHA2(CONVERT(`o`.`custAdminUsername` USING utf8mb4), 256)
                WHERE `u`.`orgHandle` = `org`.`orgHandle`
                  AND `u`.`role` = 'Admin'
                  AND `u`.`isActive` = 1
                  AND `u`.`isSuspended` = 0
                  -- not an administrator whose staff grant has run out with
                  -- no other grant standing (the rule of effective_role.php)
                  AND NOT (
                        EXISTS (
                            SELECT 1 FROM `tblUserAccountTypes` `g`
                            INNER JOIN `tblAccountTypes` `t` ON `t`.`accountTypeID` = `g`.`accountTypeID`
                            WHERE `g`.`userUID` = `u`.`userUID` AND `t`.`roleName` = 'Admin' AND `g`.`orgHandle` = `u`.`orgHandle`
                              AND `g`.`expiresAt` IS NOT NULL AND `g`.`expiresAt` <= NOW()
                        )
                        AND NOT EXISTS (
                            SELECT 1 FROM `tblUserAccountTypes` `g`
                            INNER JOIN `tblAccountTypes` `t` ON `t`.`accountTypeID` = `g`.`accountTypeID`
                            WHERE `g`.`userUID` = `u`.`userUID` AND `t`.`roleName` = 'Admin' AND `g`.`orgHandle` = `u`.`orgHandle`
                              AND `g`.`isActive` = 1 AND (`g`.`expiresAt` IS NULL OR `g`.`expiresAt` > NOW()) AND `t`.`isActive` = 1
                        )
                  )
                -- the old service's named administrator first, then the
                -- lowest account number, so every run picks the same one
                ORDER BY (`o`.`custOrgHandle` IS NOT NULL) DESC, `u`.`userUID` ASC
                LIMIT 1
           ) AS `userUID`
    FROM `tblOrganisations` `org`
    WHERE `org`.`orgHandle` <> '[default]'
) `x`
WHERE `x`.`userUID` IS NOT NULL;

-- 3b. An administrator who has arrived since (owner decision D-144). A link
-- the named account holds ONLY because its organisation had no administrator
-- ('tblShortURLs:standIn') passes to that administrator, when the link is
-- exactly as it was left (every changeable value, its owner and its "last
-- updated" time) and staff have not switched it off. Anything else stays
-- where it is, and the verification lists it (section 3h).
UPDATE `tblShortURLs` `l`
INNER JOIN `tblLegacyImportMap` `a`
        ON `a`.`legacyTable` = 'tblShortURLs:orgAdmin'
       AND CONVERT(`a`.`legacyKey` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `l`.`orgHandle`
INNER JOIN `tblLegacyImportMap` `s`
        ON `s`.`legacyTable` = 'tblShortURLs:standIn'
       AND `s`.`legacyKey` = CONVERT(CAST(`l`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin
SET `l`.`createdByUserUID` = CAST(`a`.`newKey` AS UNSIGNED),
    `l`.`updatedAt` = `l`.`updatedAt`
WHERE `l`.`staffDisabledAt` IS NULL
  AND `s`.`newKey` = SHA2(CONCAT_WS(CHAR(31),
            `l`.`createdByUserUID`, `l`.`orgHandle`, `l`.`shortCode`,
            IFNULL(`l`.`destinationURL`, '\\N'), `l`.`destinationType`, IFNULL(`l`.`redirectAlias`, '\\N'),
            IFNULL(`l`.`title`, '\\N'), IFNULL(`l`.`urlNotes`, '\\N'), IFNULL(`l`.`categoryID`, '\\N'),
            `l`.`isActive`, IFNULL(`l`.`startDate`, '\\N'), IFNULL(`l`.`endDate`, '\\N'),
            IFNULL(`l`.`utmSource`, '\\N'), IFNULL(`l`.`utmMedium`, '\\N'), IFNULL(`l`.`utmCampaign`, '\\N'),
            IFNULL(`l`.`utmTerm`, '\\N'), IFNULL(`l`.`utmContent`, '\\N'),
            `l`.`validateDestination`, `l`.`allowLinksPage`,
            IFNULL(`l`.`createdViaAPIKeyUID`, '\\N'), IFNULL(`l`.`keptByDeletionRequestUID`, '\\N'),
            IFNULL(`l`.`updatedAt`, '\\N'),
            (SELECT COUNT(*) FROM `tblShortURLTags` `tg` WHERE `tg`.`urlUID` = `l`.`urlUID`)
        ), 256);

-- A link its organisation's administrator now owns needs no note any more.
DELETE `s` FROM `tblLegacyImportMap` `s`
INNER JOIN `tblShortURLs` `l`
        ON CONVERT(CAST(`l`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
INNER JOIN `tblLegacyImportMap` `a`
        ON `a`.`legacyTable` = 'tblShortURLs:orgAdmin'
       AND CONVERT(`a`.`legacyKey` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `l`.`orgHandle`
       AND `a`.`newKey` = CAST(`l`.`createdByUserUID` AS CHAR)
WHERE `s`.`legacyTable` = 'tblShortURLs:standIn';

-- 3c. Note which links are about to go to the named account only for lack of
-- an administrator, so that a later run can tell them from all others.
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblShortURLs:standIn', CAST(`l`.`urlUID` AS CHAR), 'pending'
FROM `tblShortURLs` `l`
WHERE `l`.`createdByUserUID` IS NULL
  AND `l`.`orgHandle` <> '[default]'
  AND EXISTS (
        SELECT 1 FROM `tblLegacyImportMap` `mk`
        WHERE `mk`.`legacyTable` = 'tblShortURLs:noOwner'
          AND `mk`.`legacyKey` = CONVERT(CAST(`l`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin
          AND `mk`.`newKey` = SHA2(CONCAT_WS('|', `l`.`orgHandle`, `l`.`shortCode`, IFNULL(`l`.`destinationURL`, '\\N'), IFNULL(`l`.`redirectAlias`, '\\N'), `l`.`isActive`), 256)
  )
  AND NOT EXISTS (
        SELECT 1 FROM `tblLegacyImportMap` `a`
        WHERE `a`.`legacyTable` = 'tblShortURLs:orgAdmin'
          AND CONVERT(`a`.`legacyKey` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `l`.`orgHandle`
  )
  AND EXISTS (
        SELECT 1 FROM `tblUsers` `u`
        WHERE `u`.`username` = CONVERT(@g2ml_move_links_owner USING utf8mb4) COLLATE utf8mb4_unicode_ci
          AND `u`.`isActive` = 1
          AND `u`.`isSuspended` = 0
          AND `u`.`orgHandle` = '[default]'
  );

-- 3d. Give an owner to every link the move brought with none that still has
-- none and still matches its fingerprint: now, and on every later run.
UPDATE `tblShortURLs`
SET `createdByUserUID` = COALESCE(
        -- its organisation's administrator (D-140), noted in 3a
        (
            SELECT CAST(`a`.`newKey` AS UNSIGNED)
            FROM `tblLegacyImportMap` `a`
            WHERE `a`.`legacyTable` = 'tblShortURLs:orgAdmin'
              AND CONVERT(`a`.`legacyKey` USING utf8mb4) COLLATE utf8mb4_unicode_ci = `tblShortURLs`.`orgHandle`
        ),
        -- no organisation (D-028), or an organisation with no administrator
        -- (D-140): the account named when the move was run, if any
        (
            SELECT MIN(`u`.`userUID`)
            FROM `tblUsers` `u`
            WHERE `u`.`username` = CONVERT(@g2ml_move_links_owner USING utf8mb4) COLLATE utf8mb4_unicode_ci
              AND `u`.`isActive` = 1
              AND `u`.`isSuspended` = 0
              AND `u`.`orgHandle` = '[default]'
        )
    ),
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

-- 3e. Record the notes of 3c as the links were left.
UPDATE `tblLegacyImportMap` `s`
INNER JOIN `tblShortURLs` `l`
        ON CONVERT(CAST(`l`.`urlUID` AS CHAR) USING utf8mb4) COLLATE utf8mb4_bin = `s`.`legacyKey`
SET `s`.`newKey` = SHA2(CONCAT_WS(CHAR(31),
            `l`.`createdByUserUID`, `l`.`orgHandle`, `l`.`shortCode`,
            IFNULL(`l`.`destinationURL`, '\\N'), `l`.`destinationType`, IFNULL(`l`.`redirectAlias`, '\\N'),
            IFNULL(`l`.`title`, '\\N'), IFNULL(`l`.`urlNotes`, '\\N'), IFNULL(`l`.`categoryID`, '\\N'),
            `l`.`isActive`, IFNULL(`l`.`startDate`, '\\N'), IFNULL(`l`.`endDate`, '\\N'),
            IFNULL(`l`.`utmSource`, '\\N'), IFNULL(`l`.`utmMedium`, '\\N'), IFNULL(`l`.`utmCampaign`, '\\N'),
            IFNULL(`l`.`utmTerm`, '\\N'), IFNULL(`l`.`utmContent`, '\\N'),
            `l`.`validateDestination`, `l`.`allowLinksPage`,
            IFNULL(`l`.`createdViaAPIKeyUID`, '\\N'), IFNULL(`l`.`keptByDeletionRequestUID`, '\\N'),
            IFNULL(`l`.`updatedAt`, '\\N'),
            (SELECT COUNT(*) FROM `tblShortURLTags` `tg` WHERE `tg`.`urlUID` = `l`.`urlUID`)
        ), 256)
WHERE `s`.`legacyTable` = 'tblShortURLs:standIn'
  AND `s`.`newKey` = 'pending';

DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs:orgAdmin';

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
