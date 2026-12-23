-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 050: daily click counts (#256, D-044)
-- =============================================================================
-- Brings an ALREADY-IMPORTED database up to date with
-- web/_sql/schema/050_daily_click_counts.sql: creates tblDailyClickCounts,
-- where a click from a visitor who asked not to be tracked (or any click while
-- activity logging is off) is counted in that link's total for the day, with
-- nothing else about the visitor. The CREATE TABLE statement below is copied
-- UNCHANGED from that schema file; see its header for what the table holds,
-- what it does not hold, and why nothing deletes from it.
--
-- WHY THIS MATTERS ON AN EXISTING DATABASE. Until this table exists, the
-- redirect cannot record those clicks (it logs the failure and still sends
-- the visitor on), the click counts over a period still leave them out, and
-- the activity-log purge, if it is ever switched on, stops at the first day
-- that holds clicks: it will not delete detailed rows whose counts it cannot
-- keep.
--
-- Clicks made BEFORE this migration ran by visitors who asked not to be
-- tracked cannot be recovered: they were never recorded with a date. They
-- are still in each link's all-time counter.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: schema 050 is part of the base
--     install. Running it anyway is harmless.
--
-- Safe to run more than once, on MySQL 8.4 and MariaDB 11.4: CREATE TABLE IF
-- NOT EXISTS does nothing when the table is already there, and nothing else
-- is changed. No information_schema guard is needed.
--
-- @package    Go2My.Link
-- @subpackage Migrations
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
