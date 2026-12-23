-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 051: the record of timed-job runs (#178)
-- =============================================================================
-- Brings an ALREADY-IMPORTED database up to date with
-- web/_sql/schema/045_scheduled_job_runs.sql: creates tblScheduledJobRuns,
-- which the timed-jobs address writes a row to on every run and the staff
-- screen at /staff/timed-jobs reads. The CREATE TABLE statement below is
-- copied UNCHANGED from that schema file; see its own header for why the table
-- exists and what a row holds.
--
-- Apply seed web/_sql/seeds/092_timed_jobs_screen.sql at the same time: it
-- adds the settings the screen uses and the screen's words.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: schema 045 is part of the base
--     install. Running it anyway is harmless: CREATE TABLE IF NOT EXISTS does
--     nothing when the table is already there, so it is safe to run again.
--
-- WITHOUT IT, the jobs still run when called, but no run is recorded (the
-- server error log says so each time), and the staff screen says the record
-- of runs cannot be read.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      #178
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblScheduledJobRuns` (
    `runUID`                BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,

    `startedAt`             DATETIME            NOT NULL
        COMMENT 'When the run started, UTC',

    `elapsedMs`             INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'How long the run took, in milliseconds',

    `jobName`               VARCHAR(20)         NOT NULL
        COMMENT 'Which jobs were asked for: all, deletion or retention',

    `triggerSource`         VARCHAR(20)         NOT NULL DEFAULT 'unspecified'
        COMMENT 'What started it, from ?via=: dreamhost, github, webcron or unspecified',

    `runResult`             VARCHAR(20)         NOT NULL
        COMMENT 'ok, partial (out of time), error, or skipped (another run was going)',

    `summary`               JSON                DEFAULT NULL
        COMMENT 'Counts only, never request numbers or anything about a person',

    PRIMARY KEY (`runUID`),

    -- Read by the staff screen (newest first) and by the clean-up of records
    -- older than 180 days in g2ml_timedJobsRecordRun().
    INDEX `IDX_job_runs_started` (`startedAt`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='One row per call that ran the timed jobs (#178). Counts only; rows older than 180 days are removed.';
