-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Old data move, step 007: the activity history
-- =============================================================================
-- Copies the old activity history (mwtools_mwlink.tblActivityLog, about
-- 621,000 rows in the 2026-12-08 export, and growing) into tblActivityLog. Part of the old data move (#317); run
-- last, normally through web/_sql/move_old_data.php, which repeats this file
-- until everything is copied.
--
-- ALL OF IT, COPIED EXACTLY (owner decision D-018). Every row comes across.
-- Nothing is removed or changed on the way: old secret keys (custAPIKey), IP
-- addresses and browser details are copied exactly as they are. (They are not
-- removed because of their age, D-065. Only if somebody sets
-- retention.activity_log_anonymise_days above 0 and the clean-up is on does it
-- blank the IP address and browser details of rows older than that. It does
-- not look inside logData, which holds the old key.)
--
-- WHERE EACH OLD VALUE GOES
--   logAction            → logAction
--   logStatus            → logStatus
--   logRequestShortCode  → shortCode
--   logDestinationURL    → destinationURL
--   logRequestDomain     → requestDomain
--   logInitiatingURL     → requestPath
--   logInitiatingMethod  → requestMethod
--   logReqRefURL         → requestReferer
--   logReqUserAgent      → requestUserAgent
--   logReqIP             → ipAddress
--   activityStart        → createdAt
--   logUID, errorCode, errorType, errorDebug, logUser, custAPIKey, toolID,
--   toolVersion, toolDevStatus, logLicenseID → logData, as text exactly as
--   the old database shows it (logUID as a number, under legacy_logUID)
--   toolVerBuildTime, logReqIPHex, logReqData, requestLastUpdate → logData
--   under the same names, as text exactly as the old database shows it (the
--   two times in the UTC form 'YYYY-MM-DD HH:MM:SS', a zero time as
--   '0000-00-00 00:00:00'). The 2026-12-08 export has these four old columns
--   that earlier versions of this file did not read; D-018 (copy complete and
--   unchanged) applies to them too, and so does D-038 (erasure removes a
--   person's identifiers from their old rows). An old empty value (NULL) is stored as a
--   JSON null, like every other value above; an old empty text '' stays ''.
--   logReqData ("all the original data sent as part of the request") may hold
--   sign-in details or keys; the check before moving (dry_run.sql, section 5)
--   shows how many old rows hold a password-like word, and the owner accepts
--   that before anything is moved. logReqIPHex is the old IP address in
--   another form, and logReqData probably repeats the old key, username and
--   browser details, so on a row of an erased account (D-038) both arrive as
--   '[erased]' (when not empty), the whole value replaced. Other people's
--   rows keep logReqData exactly. Like the old key, neither is looked at by
--   the optional age clean-up, which never looks inside logData.
--   A history copied by an earlier version of this file (before these four
--   columns were added) does not have them; the verification then says the
--   rows differ. Such a history can only exist in a test database; start it
--   again as the third safety check below describes.
-- The columns the new site works out for itself (browser name, country and
-- so on) are left empty, and so is orgHandle: the old history does not say
-- which organisation each row belongs to, so the old history does not yet
-- show in the statistics pages (see docs/MIGRATION_PLAN.md, Phase E).
--
-- userUID, ADDED, NOT CHANGED (#317 review). When the old logUser is exactly
-- the old username of an account the move has brought, the row's userUID is
-- set to that account. This adds a link to the person without changing any
-- old value (D-018 still holds: logUser itself stays in logData as it was),
-- and it lets the account's data export and its erasure find the row
-- (owner decision D-038, built in #247: erasing a moved person writes
-- '[erased]' over their old username and key in logData and blanks their
-- rows' IP address and browser details, and on rows other than clicks also
-- the referring page, request path and destination; it also replaces the
-- person's email address with '[erased]' wherever it appears in logData,
-- the request path or the referring page of ANY row. Until #247 is merged,
-- erasure only blanks the IP address.) A row of an already erased account
-- that a later run copies arrives in that erased form (below). The
-- verification allows exactly those changes, only where they can happen
-- (docs/MIGRATION_PLAN.md, Phase E). NOT done at copy time: replacing an
-- erased person's email address inside SOMEONE ELSE's row copied after the
-- erasure; such a mention arrives as it was in the old data. A row copied before its account came across (in an updated
-- export) is not given a userUID afterwards. Whether logUser really holds a
-- username is one of the things only the real export can confirm.
--
-- THREE OLD VALUES THE NEW TABLE CANNOT HOLD AS THEY ARE. Three new columns
-- must have a value. When the old row has none, a stand-in is stored and the
-- old column's name is listed in logData.legacyReplaced, so the original
-- can always be told apart from the stand-in:
--   logAction empty      → 'unknown'
--   logReqIP empty       → '0.0.0.0' (the value the clean-up uses for "no
--                          address")
--   activityStart empty  → '1970-01-01 00:00:00', with the old value (a
--   or a zero date         zero date, or nothing) in
--                          logData.legacyActivityStart. (The other steps use
--                          the time of the move for an empty date; here the
--                          date IS the history, so a made-up recent date
--                          would be wrong.)
-- A value too long for its new column is NOT cut short: the strict mode set
-- below makes the copy stop with an error instead, and dry_run.sql checks
-- every length before the move starts.
--
-- ONE BATCH PER RUN, SAFE TO RUN AGAIN. Each run copies the 10,000
-- lowest-numbered old rows not copied yet, in the order of their old
-- numbers, and records each one's old number in tblLegacyImportMap in the
-- same transaction. A run that fails copies nothing. No row is copied twice,
-- and a row is never copied again after it has been deleted here. An old row
-- with a number below ones already copied (for example one added to an
-- updated export later) is still copied on the next run (#317 review). By
-- hand: run this file until its report says rowsLeft = 0. After an updated
-- export (D-018), run it again. The record holds one small row per history
-- row (about 621,000 in the 2026-12-08 export).

-- The verification script (web/_sql/verify_old_data_move.sql) compares every
-- copied row with its old row, allowing for the deliberate clean-ups after
-- the move (the age clean-up, and erasure under D-038).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      Phase 1; complete, exact and re-runnable in #317 (D-018)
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

-- A third check: a record of the history written by the FIRST version of
-- this file (#317, before review) kept one row per batch (its last old number
-- and its row count), not one row per history row. This version cannot read
-- it and would copy rows twice, so it stops. Such a record can only exist in
-- a test database. To start the history again there: delete the copied rows
--   DELETE FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL;
-- and the old record
--   DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog';
-- then run this file again. (This version writes the mark
-- 'tblActivityLog:format' the first time it runs, which is how it knows.)
SET @g2ml_move_sql = IF(
    EXISTS (SELECT 1 FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog')
    AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog:format'),
    'SELECT 1 FROM `STOP: the history record is in the old format (see 007)`',
    'DO 0'
);
PREPARE g2ml_move_statement FROM @g2ml_move_sql;
EXECUTE g2ml_move_statement;
DEALLOCATE PREPARE g2ml_move_statement;

START TRANSACTION;

-- The mark that this record is in this version's format (one row per
-- history row).
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblActivityLog:format', '2', 'one row per history row'
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog:format');

-- The last old number in this batch: the highest of the 10,000
-- lowest-numbered old rows not copied yet (NULL when nothing is left).
SET @g2ml_move_until = (
    SELECT MAX(`b`.`logUID`)
    FROM (
        SELECT `o`.`logUID`
        FROM `mwtools_mwlink`.`tblActivityLog` `o`
        WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblActivityLog'
            AND `m`.`legacyKey` = CONVERT(`o`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
        ORDER BY `o`.`logUID` ASC
        LIMIT 10000
    ) `b`
);

INSERT INTO `tblActivityLog` (
    `logAction`,
    `logStatus`,
    `shortCode`,
    `destinationURL`,
    `requestDomain`,
    `requestPath`,
    `requestMethod`,
    `requestReferer`,
    `requestUserAgent`,
    `ipAddress`,
    `logData`,
    `userUID`,
    `createdAt`
)
-- A row of an account that has already been ERASED here (a later run, after
-- an updated export) arrives in the erased form straight away, exactly as
-- erasure leaves that person's other rows (owner decision D-038, #247):
-- '[erased]' over a non-empty old username, key, IP address in hex form
-- (logReqIPHex) and request data (logReqData), IP '0.0.0.0', no browser
-- details, no userUID, and, except on a click ('redirect'), no referring
-- page, request path or destination. `ue` below is that account.
SELECT
    IFNULL(`old`.`logAction`, 'unknown'),
    `old`.`logStatus`,
    `old`.`logRequestShortCode`,
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logAction`, '') <> 'redirect' THEN NULL ELSE `old`.`logDestinationURL` END,
    `old`.`logRequestDomain`,
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logAction`, '') <> 'redirect' THEN NULL ELSE `old`.`logInitiatingURL` END,
    `old`.`logInitiatingMethod`,
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logAction`, '') <> 'redirect' THEN NULL ELSE `old`.`logReqRefURL` END,
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) THEN NULL ELSE `old`.`logReqUserAgent` END,
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) THEN '0.0.0.0' ELSE IFNULL(`old`.`logReqIP`, '0.0.0.0') END,
    JSON_OBJECT(
        'legacy_logUID',       `old`.`logUID`,
        'errorCode',           CAST(`old`.`errorCode` AS CHAR),
        'errorType',           CAST(`old`.`errorType` AS CHAR),
        'errorDebug',          CAST(`old`.`errorDebug` AS CHAR),
        'logUser',             CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logUser`, '') <> '' THEN '[erased]' ELSE CAST(`old`.`logUser` AS CHAR) END,
        'custAPIKey',          CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`custAPIKey`, '') <> '' THEN '[erased]' ELSE CAST(`old`.`custAPIKey` AS CHAR) END,
        'toolID',              CAST(`old`.`toolID` AS CHAR),
        'toolVersion',         CAST(`old`.`toolVersion` AS CHAR),
        'toolDevStatus',       CAST(`old`.`toolDevStatus` AS CHAR),
        'logLicenseID',        CAST(`old`.`logLicenseID` AS CHAR),
        'toolVerBuildTime',    CAST(`old`.`toolVerBuildTime` AS CHAR),
        'logReqIPHex',         CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logReqIPHex`, '') <> '' THEN '[erased]' ELSE CAST(`old`.`logReqIPHex` AS CHAR) END,
        'logReqData',          CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) AND IFNULL(`old`.`logReqData`, '') <> '' THEN '[erased]' ELSE CAST(`old`.`logReqData` AS CHAR) END,
        'requestLastUpdate',   CAST(`old`.`requestLastUpdate` AS CHAR),
        'legacyReplaced',      NULLIF(CONCAT_WS(',',
                                   CASE WHEN `old`.`logAction` IS NULL THEN 'logAction' ELSE NULL END,
                                   CASE WHEN `old`.`logReqIP` IS NULL THEN 'logReqIP' ELSE NULL END,
                                   CASE
                                       WHEN NULLIF(NULLIF(CAST(`old`.`activityStart` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00') IS NULL
                                       THEN 'activityStart'
                                       ELSE NULL
                                   END
                               ), ''),
        'legacyActivityStart', CASE
                                   WHEN NULLIF(NULLIF(CAST(`old`.`activityStart` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00') IS NULL
                                   THEN CAST(`old`.`activityStart` AS CHAR)
                                   ELSE NULL
                               END
    ),
    -- the account the move brought under this old username, if any (none
    -- for an erased account)
    CASE WHEN (`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0) THEN NULL ELSE `ue`.`userUID` END,
    IFNULL(NULLIF(NULLIF(CAST(`old`.`activityStart` AS CHAR), '0000-00-00 00:00:00'), '0000-00-00'), '1970-01-01 00:00:00')
FROM `mwtools_mwlink`.`tblActivityLog` `old`
LEFT JOIN `tblLegacyImportMap` `mu`
       ON `mu`.`legacyTable` = 'tblCustomers'
      AND `mu`.`legacyKey` = SHA2(CONVERT(`old`.`logUser` USING utf8mb4), 256)
LEFT JOIN `tblUsers` `ue`
       ON `ue`.`userUID` = CAST(`mu`.`newKey` AS UNSIGNED)
WHERE `old`.`logUID` <= @g2ml_move_until
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblActivityLog'
            AND `m`.`legacyKey` = CONVERT(`old`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin
      )
ORDER BY `old`.`logUID` ASC;

SET @g2ml_move_rows = ROW_COUNT();

-- Record each row copied, in the same transaction as the copy. (The copied
-- row is found again by logData.legacy_logUID, which is why the new key is
-- the old number too.)
INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`)
SELECT 'tblActivityLog',
       CONVERT(`old`.`logUID` USING utf8mb4),
       CONVERT(`old`.`logUID` USING utf8mb4)
FROM `mwtools_mwlink`.`tblActivityLog` `old`
WHERE `old`.`logUID` <= @g2ml_move_until
  AND NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblActivityLog'
            AND `m`.`legacyKey` = CONVERT(`old`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin
      );

COMMIT;

-- =========================================================================
-- Report
-- =========================================================================
SELECT 'Old data move 007 — activity history batch' AS `report`,
       @g2ml_move_until AS `upToOldNumber`,
       CASE WHEN @g2ml_move_until IS NULL THEN 0 ELSE @g2ml_move_rows END AS `rowsCopied`,
       (SELECT COUNT(*) FROM `mwtools_mwlink`.`tblActivityLog` `o`
        WHERE NOT EXISTS (
          SELECT 1 FROM `tblLegacyImportMap` `m`
          WHERE `m`.`legacyTable` = 'tblActivityLog'
            AND `m`.`legacyKey` = CONVERT(`o`.`logUID` USING utf8mb4) COLLATE utf8mb4_bin
      )) AS `rowsLeft`;
