-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: clicks counted in the day's total only (en-GB)
-- ============================================================================
--
-- Issue #256, owner decision D-044 and #243 decision 30: a click from a
-- visitor who asked not to be tracked now adds 1 to that link's total for the
-- day, with nothing else about the visitor, so counts over a period include
-- it. Four help paragraphs said or implied such clicks were not counted at
-- all, so the help page now uses new keys. The old keys stay in the
-- database, unused.
--
-- It also rewrites the descriptions of two retention settings, which no
-- longer said what the purge does (see the end of this file). Their values
-- are left alone.
--
-- Checked against the code:
--   * web/G2My.Link/public_html/index.php and web/_functions/dnt.php
--     (g2ml_redirectShouldLog()): Do Not Track and Global Privacy Control are
--     treated alike while analytics.respect_dnt is on (the default); nothing
--     is logged and the IP address is not looked up.
--   * web/_functions/analytics.php (g2ml_analyticsCountUnloggedClick() and
--     the counting functions): one number per link per UTC day, added to
--     every count over a period; none of the breakdowns.
--   * Clicks before migration 050 from visitors who asked not to be tracked
--     were never dated, so only the all-time counter holds them.
--
-- ⚖️ THE TWO PRIVACY POLICY LINES (legal.privacy_s12_*_daily_total) ARE NEW
-- AND NEED THE OWNER'S LEGAL REVIEW (PRE_LAUNCH_CHECKLIST.md A3, A45).
--
-- New key names are used, so an existing database picks up the new words
-- although this file never overwrites a row.
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it the pages show key names. It is INSERT IGNORE, so re-running it
-- is safe.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB),
-- 020_cron_gdpr_settings.sql (the two settings whose descriptions change).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#256)
-- ============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'help.analytics.s2_intro_v2', 'When a click is recorded in detail, we store the following about that one visit. A click from a visitor who asked not to be tracked is only added to that day''s total for the link (see section 3):', 'Help — Click statistics', 1),
('en-GB', 'help.analytics.s3_p2_v2', 'Declining analytics cookies in the cookie banner is a different thing, and it is worth being clear about the difference: a cookie banner controls what is stored in a visitor''s own browser, not what is written to your statistics on our server. This service does not currently set any analytics cookies at all, so, right now, declining them makes no difference to your figures. Whether a click is recorded in detail, or only added to the day''s total, is decided by the Do Not Track / Global Privacy Control setting described above. Either way the click is counted.', 'Help — Click statistics', 1),
('en-GB', 'help.analytics.s3_p1_v2', 'Some browsers send a "Do Not Track" signal, or the newer "Global Privacy Control" signal, to say the visitor does not want to be tracked. When this feature is switched on for the site (it is switched on by default), a click from a visitor sending either signal is counted, but only as one more click on that link for that day. Nothing else about the visitor is kept: not their IP address, location, browser, device or the page they came from, and their location is not looked up. So these clicks are in your click counts and in the chart of clicks over time, but not in the human and bot figures, the visitor figure or the breakdowns. The link works the same either way.', 'Help — Click statistics', 1),
('en-GB', 'help.analytics.s4_window_v2', 'How far back you can look depends on your plan. The Free plan, which includes accounts without an organisation, shows the last 30 days, counted from midnight UTC. This covers the Analytics page, CSV downloads, the click counts on your dashboard and links, and the click counts in your data download. Those counts include clicks from visitors who asked not to be tracked, and clicks made while the site operator had detailed records switched off, which are kept as a total for each day. Before this was added, such clicks had no date, so they appear only in a link''s all-time count. Asking for older dates shortens the range, and the Analytics page says so. If your plan cannot be checked, the last 30 days are shown. The limit only changes what you can see: it does not delete anything. Paid plans are coming and cannot be bought yet.', 'Help — Click statistics', 1),
('en-GB', 'analytics.total_only_note', '{count} of these clicks are counted in the daily totals only, with no other details, because the visitor asked not to be tracked or detailed records were not kept. They are not in the human, bot or visitor figures, or in the breakdowns below.', 'Analytics dashboard', 1),
('en-GB', 'legal.privacy_s12_dnt_daily_total', 'Still count your click on a short link, by adding one to that link''s total for the day. Nothing else about the visit is stored with it: not your IP address, your location, your browser or device, or the page you came from, and we do not look up where your IP address is', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s12_gpc_daily_total', 'A request not to be tracked, handled in the same way as Do Not Track above: a click on a short link is only added to that link''s total for the day', 'Legal — Privacy Policy', 1);

-- The retention settings' own descriptions, as an administrator reads them
-- (#256, D-050). Seed 020 holds the older wording; this file runs after it,
-- so a fresh install ends with these too.
UPDATE `tblSettings`
SET    `settingDescription` = 'Age (days) after which tblActivityLog ROWS are permanently deleted. Defaults to 0 (never). Rows go one whole UTC day at a time, once all of that day is older than this, so a row can stay up to one day longer (decision D-050); each day''s click counts are first kept in tblDailyClickCounts, and a day whose counts cannot be kept is not deleted. Runs only from the scheduled job, never from a visitor''s page load. If enabled, must be >= retention.activity_log_anonymise_days or the sweep skips itself with a logged warning.'
WHERE  `settingID` = 'retention.activity_log_purge_days';

UPDATE `tblSettings`
SET    `settingDescription` = 'Rows per UPDATE/DELETE chunk for the retention sweeps (the anonymising of old activity-log rows, and the clearing of old form attempt records). The activity-log purge does not use it: it deletes one whole day per step, so that the day''s counts and its deletion stay together. Clamped to [50, 2000].'
WHERE  `settingID` = 'retention.batch_size';
