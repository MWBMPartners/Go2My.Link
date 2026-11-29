-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Daily click counts with no personal detail (#256, D-044)
-- =============================================================================
-- WHAT THIS TABLE IS FOR
-- -----------------------
-- Every click on a short link is normally one row in tblActivityLog, with the
-- visitor's IP address, browser and so on. Two kinds of click leave no row
-- there:
--   1. a visitor who asks not to be tracked (Do Not Track or Global Privacy
--      Control) while analytics.respect_dnt is on, or while
--      compliance.always_assume_dnt is on; and
--   2. any click while activity logging (analytics.log_activity) is off, or
--      when writing the log row failed.
-- Before this table those clicks only raised the link's all-time counter
-- (tblShortURLs.clickCount), which has no date, so every count over a period
-- (the plan's statistics window, #259) left them out. Owner decision D-044
-- (#256) and #243 decision 30: such a click adds 1 to that link's total for
-- that day, and nothing else about the visitor is stored or looked up.
--
-- The table also keeps counts safe from the activity-log purge. When the
-- purge (retention.activity_log_purge_days, off at launch, #243 decision 31)
-- deletes a whole day of tblActivityLog rows, it first adds that day's clicks
-- per link to purgedClicks here, in the same transaction
-- (web/_functions/cron.php, g2ml_retentionPurgeActivityLog()). So counts are
-- kept for ever (#243 decision 7) even when the detailed rows are not. The
-- age clean-up (off unless a number of days is set, D-065) only blanks IP
-- addresses and keeps the rows, so it never changed a count.
--
-- HOW A COUNT IS WORKED OUT
-- --------------------------
-- clicks on a link over a period =
--     rows in tblActivityLog (logAction 'redirect', logStatus 'success')
--   + unloggedClicks + purgedClicks here, for the days in that period.
-- No click is in both places: a click either wrote a log row or was counted
-- here, and the purge moves a day's count here in the same step as it
-- deletes that day's rows. The query functions are in
-- web/_functions/analytics.php.
--
-- WHAT IS NOT STORED
-- -------------------
-- No IP address, no location, no browser or device, no referring page, no
-- time of day, no account and no link to any visitor. A day is a UTC date
-- (the database session runs in UTC, web/_functions/db_connect.php).
--
-- WHY NO FOREIGN KEY TO tblShortURLs
-- -----------------------------------
-- Like tblActivityLog, a row names its link by organisation and short code.
-- A foreign key would make the redirect's write fail, or delete counts, when
-- a link is removed; neither is wanted. Counts are only ever read by joining
-- to a link the reader may already see.
--
-- WHY NOTHING EVER DELETES FROM IT
-- ---------------------------------
-- It holds no personal data, and counts are kept for ever (#243 decision 7).
-- Neither the retention job nor account erasure touches it.
--
-- COLUMNS
-- --------
--   statDate        The UTC day the clicks happened.
--   orgHandle       The organisation that owns the link (as in tblActivityLog).
--   shortCode       The short code that was followed (as in tblActivityLog).
--   unloggedClicks  Clicks that wrote no tblActivityLog row (see above).
--   purgedClicks    Clicks whose tblActivityLog rows the purge later deleted.
--   updatedAt       When the row last changed.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#256)
-- =============================================================================

USE `mwtools_Go2MyLink`;

CREATE TABLE IF NOT EXISTS `tblDailyClickCounts` (
    `orgHandle`             VARCHAR(50)         NOT NULL
        COMMENT 'The organisation that owns the link',

    `shortCode`             VARCHAR(50)         NOT NULL
        COMMENT 'The short code that was followed',

    `statDate`              DATE                NOT NULL
        COMMENT 'The UTC day the clicks happened',

    `unloggedClicks`        INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'Clicks that wrote no activity-log row: Do Not Track or Global Privacy Control, logging off, or a failed log write',

    `purgedClicks`          INT UNSIGNED        NOT NULL DEFAULT 0
        COMMENT 'Clicks whose activity-log rows the purge sweep later deleted',

    `updatedAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    -- One row per link per day. The redirect adds 1 to it, and the purge adds
    -- a day's count to it, both with INSERT ... ON DUPLICATE KEY UPDATE.
    -- Also serves the per-link reads (link lists, a link's own figures).
    PRIMARY KEY (`orgHandle`, `shortCode`, `statDate`),

    -- The whole-organisation reads over a date range (the Analytics page,
    -- the API's overview, the CSV download).
    INDEX `IDX_daily_clicks_org_date` (`orgHandle`, `statDate`)

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Per link per UTC day: clicks with no activity-log row (Do Not Track, logging off) and clicks whose log rows were purged. No personal data; never deleted (#256, D-044).';
