-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — The record of timed-job runs (#178)
-- =============================================================================
-- WHY THIS TABLE EXISTS
-- ----------------------
-- Account erasure and the clean-up of old records run when a timer visits the
-- secret address https://admin.go2my.link/cron with the right token (owner
-- decision D-008: a DreamHost Panel timer, a GitHub scheduled task or an
-- outside web timer). If the timer stops, nothing else notices: the address is
-- silent by design. The staff screen at /staff/timed-jobs reads this table to
-- show the last runs and to warn when none has been recorded for a while.
--
-- WHY NOT tblActivityLog
-- -----------------------
-- The activity log is itself cleaned up by these jobs, can be switched off
-- (analytics.log_activity), and holds visitor details. A run's record needs
-- none of that: it is written by web/_functions/timed_jobs.php whatever the
-- logging setting says, and holds no personal details at all.
--
-- WHAT A ROW HOLDS, AND FOR HOW LONG
-- -----------------------------------
-- When the run started (UTC), how long it took, which jobs were asked for,
-- what started it (the ?via= label on the address; only a label, the token is
-- what lets a call in), the one-word result, and the job reports' counts. A
-- report-only erasure run lists the request numbers it would carry out; the
-- record keeps only how many there were. Rows older than 180 days are removed
-- each time a run is recorded.
--
-- @package    Go2My.Link
-- @subpackage Database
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
