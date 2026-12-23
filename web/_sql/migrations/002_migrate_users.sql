-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 002: accounts
-- =============================================================================
-- Brings the old accounts (mwtools_mwlink.tblCustomers) into tblUsers. Part of
-- the old data move (#317, D-002, D-010); run after 001, normally through
-- web/_sql/move_old_data.php.
--
-- PASSWORDS. The old service stored passwords as plain text, so none comes
-- across. Every account gets a password value that can never match and must
-- set a new password through "forgot password" (forcePasswordReset = 1). The
-- email address is treated as already confirmed, so that reset email can be
-- used straight away.
--
-- ROLE. The account named as its organisation's administrator
-- (custAdminUsername) becomes Admin of that organisation; every other account
-- is a User. Nobody becomes a GlobalAdmin. Accounts without an organisation
-- go into the default one ('[default]'). The old service's own '[default]'
-- organisation joins the new '[default]' (step 001, #403, D-138): its
-- accounts come into '[default]' too, all as User, because an Admin of the
-- new '[default]' would be an administrator of the service's own
-- organisation.
--
-- WHAT DOES NOT COME ACROSS, AND IS LISTED INSTEAD (tblLegacyImportSkipped).
-- Nothing is ever merged into an account that already exists: before #317 an
-- old account with the same email as the installer's administrator would have
-- quietly renamed that administrator. Now it is left behind and listed, and
-- the owner decides what to do with it.
--   no-username       the old account has no username
--   org-not-moved     its organisation did not come across (step 001)
--   no-email          it has no email address, so it could never set a
--                     password (every password must be reset)
--   username-taken    an account made in the new site has this username
--                     (ignoring capitals)
--   email-taken       an account made in the new site has this email address
--                     (ignoring capitals); the detail gives that account's
--                     number, so the owner can find it
--   duplicate-in-old  another account has the same username or email
--                     (ignoring capitals) and wins: one brought by an earlier
--                     run always does; otherwise the one whose username sorts
--                     first (exact characters) among those that can come
--                     across. An account left behind for another reason
--                     never wins.
--
-- NO PLAIN NAMES IN THE RECORD TABLES. An account is recorded by a SHA-256
-- of its old username. That is still personal data (it can be matched
-- against the old username) and erasure does not remove it: it is what stops
-- a second run bringing an erased person back. Drop the record tables once
-- the move is finished for good. The verification script shows the old
-- username and email beside each row by reading them from the old database.
--
-- SAFE TO RUN AGAIN: an account brought across once is never brought again
-- and never overwritten from the old data (a later change in an updated
-- export is listed by the verification, section 3a), even after it has been deleted in the new site (a deleted
-- person is not brought back by a second run).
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
-- Step 1: the old accounts that cannot come across, and why
-- =========================================================================
DELETE FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomers';

INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblCustomers',
       `k`.`legacyKey`,
       `k`.`reason`,
       CASE WHEN `k`.`reason` = 'email-taken' THEN `k`.`detail` ELSE NULL END
FROM (
    SELECT
        SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256) AS `legacyKey`,
        CASE
            WHEN `old`.`custUsername` IS NULL OR TRIM(`old`.`custUsername`) = ''
            THEN 'no-username'
            WHEN NULLIF(`old`.`custOrgHandle`, '') IS NOT NULL
                 AND NOT EXISTS (
                     SELECT 1 FROM `tblLegacyImportMap` `mo`
                     WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                       AND `mo`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 )
            THEN 'org-not-moved'
            WHEN `old`.`custContactEmail` IS NULL OR TRIM(`old`.`custContactEmail`) = ''
            THEN 'no-email'
            WHEN EXISTS (
                     SELECT 1 FROM `tblUsers` `n`
                     WHERE `n`.`username` = CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND NOT EXISTS (
                           SELECT 1 FROM `tblLegacyImportMap` `mu`
                           WHERE `mu`.`legacyTable` = 'tblCustomers'
                             AND `mu`.`newKey` = CAST(`n`.`userUID` AS CHAR)
                       )
                 )
            THEN 'username-taken'
            WHEN EXISTS (
                     SELECT 1 FROM `tblUsers` `n`
                     WHERE `n`.`email` = CONVERT(`old`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                       AND NOT EXISTS (
                           SELECT 1 FROM `tblLegacyImportMap` `mu`
                           WHERE `mu`.`legacyTable` = 'tblCustomers'
                             AND `mu`.`newKey` = CAST(`n`.`userUID` AS CHAR)
                       )
                 )
            THEN 'email-taken'
            ELSE NULL
        END AS `reason`,
        CASE
            WHEN `old`.`custContactEmail` IS NOT NULL AND TRIM(`old`.`custContactEmail`) <> ''
            THEN CONCAT('The new account with this email is number ',
                        IFNULL((SELECT MIN(`n`.`userUID`) FROM `tblUsers` `n`
                                WHERE `n`.`email` = CONVERT(`old`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci),
                               'none'))
            ELSE NULL
        END AS `detail`
    FROM `mwtools_mwlink`.`tblCustomers` `old`
    WHERE NOT EXISTS (
              SELECT 1 FROM `tblLegacyImportMap` `m`
              WHERE `m`.`legacyTable` = 'tblCustomers'
                AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
          )
) `k`
WHERE `k`.`reason` IS NOT NULL;

-- Second pass: duplicates. Worked out only now, so that an account left
-- behind above can never win over one that can come across (#317 review).
-- An account is a duplicate when its username or email (ignoring capitals)
-- already belongs to an account an earlier run brought, or is shared with
-- another old account that was brought before or can come across and whose
-- username sorts first (exact characters). In a chain of such clashes this
-- can leave one account more behind than strictly needed; it is then
-- listed, never lost.
INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`, `detail`)
SELECT 'tblCustomers', SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256), 'duplicate-in-old', NULL
FROM `mwtools_mwlink`.`tblCustomers` `old`
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomers' AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomers' AND `s`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      )
  AND (
          EXISTS (
              SELECT 1
              FROM `tblUsers` `n`
              INNER JOIN `tblLegacyImportMap` `mu`
                      ON `mu`.`legacyTable` = 'tblCustomers'
                     AND `mu`.`newKey` = CAST(`n`.`userUID` AS CHAR)
              WHERE `n`.`username` = CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                 OR `n`.`email` = CONVERT(`old`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci
          )
          OR EXISTS (
              SELECT 1 FROM `mwtools_mwlink`.`tblCustomers` `o2`
              WHERE (
                        CONVERT(`o2`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            = CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                        OR CONVERT(`o2`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            = CONVERT(`old`.`custContactEmail` USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    )
                AND CONVERT(`o2`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                    <> CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                AND (
                        EXISTS (
                            SELECT 1 FROM `tblLegacyImportMap` `m2`
                            WHERE `m2`.`legacyTable` = 'tblCustomers' AND `m2`.`legacyKey` = SHA2(CONVERT(IFNULL(`o2`.`custUsername`, '') USING utf8mb4), 256)
                        )
                        OR (
                            NOT EXISTS (
                                SELECT 1 FROM `tblLegacyImportSkipped` `s2`
                                WHERE `s2`.`legacyTable` = 'tblCustomers' AND `s2`.`legacyKey` = SHA2(CONVERT(IFNULL(`o2`.`custUsername`, '') USING utf8mb4), 256)
                            )
                            AND CONVERT(`o2`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                                < CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
                        )
                    )
          )
      );

-- =========================================================================
-- Step 2: bring the others across, with passwords that must be reset
-- =========================================================================
-- The password value cannot match any Argon2id or bcrypt hash, so nobody can
-- sign in until they have set a new password.
INSERT INTO `tblUsers` (
    `orgHandle`,
    `username`,
    `email`,
    `emailVerified`,
    `passwordHash`,
    `forcePasswordReset`,
    `firstName`,
    `lastName`,
    `role`,
    `isActive`,
    `userNotes`,
    `createdAt`,
    `updatedAt`
)
SELECT
    CASE
        WHEN NULLIF(`old`.`custOrgHandle`, '') IS NULL THEN '[default]'
        -- the organisation's own spelling of its handle (old rows may name it
        -- in other capitals, which the old database treated as the same)
        ELSE (SELECT MIN(`mo`.`newKey`) FROM `tblLegacyImportMap` `mo`
              WHERE `mo`.`legacyTable` = 'tblCustomerOrg'
                AND `mo`.`legacyKey` = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci)
    END,
    `old`.`custUsername`,
    `old`.`custContactEmail`,
    1,                                        -- treated as confirmed, so the reset email works
    '$INVALID$migrated$password$must$reset$',
    1,
    IFNULL(`old`.`custFirstName`, ''),        -- the column's own default when empty
    IFNULL(`old`.`custLastName`, ''),
    CASE
        WHEN `org`.`custAdminUsername` IS NOT NULL
             AND CONVERT(`org`.`custAdminUsername` USING utf8mb4) COLLATE utf8mb4_bin
                 = CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_bin
             -- never an administrator of the new '[default]' (#403)
             AND CONVERT(`org`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci <> '[default]'
        THEN 'Admin'
        ELSE 'User'
    END,
    1,
    CONCAT('[Migrated from MWlink] Password force-reset required. ', IFNULL(`old`.`custNotes`, '')),
    IFNULL(NULLIF(NULLIF(CAST(`old`.`custDateCreated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), NOW()),
    NULLIF(NULLIF(CAST(`old`.`custLastUpdated` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00')
FROM `mwtools_mwlink`.`tblCustomers` `old`
LEFT JOIN `mwtools_mwlink`.`tblCustomerOrg` `org`
       ON CONVERT(`org`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
          = CONVERT(`old`.`custOrgHandle` USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomers'
            AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomers'
            AND `s`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      );

-- Record what was brought across (the same rows as step 2).
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblCustomers',
       SHA2(CONVERT(`old`.`custUsername` USING utf8mb4), 256),
       CAST(`n`.`userUID` AS CHAR)
FROM `mwtools_mwlink`.`tblCustomers` `old`
INNER JOIN `tblUsers` `n`
        ON `n`.`username` = CONVERT(`old`.`custUsername` USING utf8mb4) COLLATE utf8mb4_unicode_ci
WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblCustomers'
            AND `m`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      )
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportSkipped` `s`
          WHERE `s`.`legacyTable` = 'tblCustomers'
            AND `s`.`legacyKey` = SHA2(CONVERT(IFNULL(`old`.`custUsername`, '') USING utf8mb4), 256)
      );

COMMIT;

-- =========================================================================
-- Report
-- =========================================================================
SELECT 'Old data move 002 — accounts' AS `report`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblCustomers`) AS `oldRows`,
       (SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomers') AS `broughtAcross`,
       (SELECT COUNT(*) FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblCustomers') AS `skipped`;
