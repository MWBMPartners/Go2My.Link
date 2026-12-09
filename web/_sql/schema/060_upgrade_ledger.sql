-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — The upgrade ledger and the run lock (#383, W3; owner decisions
-- D-121, D-125 to D-130, D-133)
-- =============================================================================
-- tblUpgradeLedger records which SQL files (steps) have been applied to this
-- database, when, by whom, with what checksum of the file, and how it went
-- (started, done, failed, interrupted, baseline, adopted or skipped). It never
-- holds statement text or data values.
--
-- tblUpgradeRuns has one row per install or upgrade run. The row that holds
-- lockSlot = 1 IS the run lock: its unique key lets only one run hold it, and
-- its heartbeat time shows the holder is still alive. This does not use the
-- server's GET_LOCK, which a shared host may refuse and which ends with the
-- connection. See web/_functions/setup/ledger.php.
--
-- The library also creates both tables itself with these same statements
-- (CREATE TABLE IF NOT EXISTS), so the wizard can start on a database that has
-- not run migration 060 yet.
--
-- Existing databases: migration 060_upgrade_ledger.sql (the same statements).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #383 (W3)
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblUpgradeRuns` (
    `runID`             BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT
        COMMENT 'Unique row identifier',

    `lockSlot`          TINYINT UNSIGNED    DEFAULT NULL
        COMMENT '1 while this run holds the run lock, NULL once it has ended. Its unique key lets only ONE row hold the lock at a time (many rows may hold NULL)',

    `lockTokenHash`     CHAR(64)            NOT NULL
        COMMENT 'SHA-256 of the secret the run holder keeps. Only the holder can renew or release the lock; the secret itself is never stored',

    `runStatus`         VARCHAR(20)         NOT NULL DEFAULT 'running'
        COMMENT 'running, finished, failed, stopped or taken_over (a stale lock another run took over)',

    `startedByUserUID`  BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'The administrator who started the run; NULL for the installer or the command line. The account number is kept (as in other audit records) even if that account is later erased; it is a number, not a name. No foreign key, on purpose',

    `startedVia`        VARCHAR(20)         NOT NULL DEFAULT 'manual'
        COMMENT 'installer, wizard, token, command_line or manual',

    `copyName`          VARCHAR(20)         NOT NULL DEFAULT ''
        COMMENT 'The copy of the site that started the run (production, alpha, beta, rc or local); empty if unknown',

    `startedAt`         DATETIME            NOT NULL
        COMMENT 'When the run started (UTC, database clock)',

    `heartbeatAt`       DATETIME            NOT NULL
        COMMENT 'The last time the run holder said it was still working (UTC, database clock). No heartbeat for the stale time (10 minutes) lets another run take the lock over',

    `heartbeatCount`    INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'How many times the holder has renewed the lock. Goes up on every renewal, so a renewal always changes the row',

    `finishedAt`        DATETIME            DEFAULT NULL
        COMMENT 'When the run ended (UTC); NULL while it runs',

    `fromVersion`       VARCHAR(50)         DEFAULT NULL
        COMMENT 'The code version the run started from',

    `toVersion`         VARCHAR(50)         DEFAULT NULL
        COMMENT 'The code version the run is going to',

    `maintenanceWasOn`  TINYINT(1)          NOT NULL DEFAULT 0
        COMMENT '1 if the run switched maintenance mode on',

    `backupNote`        VARCHAR(255)        DEFAULT NULL
        COMMENT 'Which backup was used or made for the run; a short plain note, never a password or a path to a secret',

    `outcomeMessage`    VARCHAR(500)        DEFAULT NULL
        COMMENT 'A plain sentence saying how the run ended. Never statement text or a data value',

    PRIMARY KEY (`runID`),

    -- The run lock: only one row may hold 1 here at a time.
    UNIQUE KEY `UQ_upgrade_runs_lock_slot` (`lockSlot`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='One row per install or upgrade run; the row that holds lockSlot = 1 is the run lock (#383, W3). Works without GET_LOCK, which shared hosts may refuse.';

CREATE TABLE IF NOT EXISTS `tblUpgradeLedger` (
    `stepID`            VARCHAR(190)        NOT NULL
        COMMENT 'The step, for example migration:060_upgrade_ledger',

    `stepKind`          VARCHAR(20)         NOT NULL
        COMMENT 'schema, procedure, seed, migration, data-move or action',

    `fileName`          VARCHAR(190)        NOT NULL
        COMMENT 'The SQL file the step is, without its folder',

    `fileChecksum`      CHAR(64)            NOT NULL DEFAULT ''
        COMMENT 'SHA-256 of the file when the step was recorded, with line endings made the same. Empty if the file could not be read',

    `stepStatus`        VARCHAR(20)         NOT NULL
        COMMENT 'started, done, failed, interrupted, baseline (an existing database was taken as already having it), adopted (found already in place) or skipped',

    `startedAt`         DATETIME            DEFAULT NULL
        COMMENT 'When the step started (UTC); NULL for baseline, adopted and skipped',

    `finishedAt`        DATETIME            DEFAULT NULL
        COMMENT 'When the step ended (UTC); NULL while it is started or interrupted',

    `durationMs`        INT UNSIGNED        DEFAULT NULL
        COMMENT 'How long the step took, in milliseconds',

    `statementsDone`    INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'How many of the file statements had run. Lets a stopped step be resumed from there',

    `appliedByUserUID`  BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'The administrator who ran the step; NULL for the installer or the command line. The account number is kept (as in other audit records) even if that account is later erased; it is a number, not a name. No foreign key, on purpose',

    `appliedVia`        VARCHAR(20)         NOT NULL DEFAULT 'manual'
        COMMENT 'installer, wizard, token, command_line or manual',

    `copyName`          VARCHAR(20)         NOT NULL DEFAULT ''
        COMMENT 'The copy of the site that ran the step; empty if unknown',

    `runID`             BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'The tblUpgradeRuns row this step ran in; NULL if recorded outside a run',

    `codeVersion`       VARCHAR(50)         DEFAULT NULL
        COMMENT 'The code version that ran the step',

    `codeCommit`        VARCHAR(64)         DEFAULT NULL
        COMMENT 'The code commit that ran the step',

    `outcomeMessage`    VARCHAR(500)        DEFAULT NULL
        COMMENT 'A plain sentence about the outcome, with quoted values and addresses masked. NEVER statement text or a data value',

    `recordedAt`        DATETIME            NOT NULL
        COMMENT 'When this row was last changed (UTC)',

    PRIMARY KEY (`stepID`),

    -- Finding steps that are started, failed or interrupted.
    INDEX `IDX_upgrade_ledger_status` (`stepStatus`),

    -- Finding the steps of one run.
    INDEX `IDX_upgrade_ledger_run` (`runID`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Which SQL steps have been applied to this database, and how it went (#383, W3). Holds no statement text and no data values.';
