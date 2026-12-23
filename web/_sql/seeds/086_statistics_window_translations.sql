-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: the statistics window (en-GB)
-- ============================================================================
--
-- Issue #259, decisions D-025, D-043, D-045, D-046 and D-048: each plan shows
-- only so many days of statistics, and Free shows no country figures.
--
-- Checked against web/_functions/analytics.php (g2ml_analyticsWindowDays() and
-- the functions after it):
--   * The window starts at midnight UTC, that many days ago.
--   * {days} comes from the plan data. The pricing and help texts say 30 for
--     Free (seed 018).
--   * Country figures need the plan feature analytics.geo_country (seed 018).
--   * The data download's counts follow the window (data_rights.php).
--   * Nothing is deleted or changed by the limit.
--
-- New key names are used, so an existing database picks up the new words
-- although this file never overwrites a row.
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it the pages show key names. It is INSERT IGNORE, so re-running it
-- is safe.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#259)
-- ============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'analytics.window_note', 'Your plan shows the last {days} days of statistics. This limits what you can see; it does not delete older figures.', 'Analytics dashboard', 1),
('en-GB', 'analytics.window_clamped', 'The dates you asked for go back further than your plan shows, so nothing before {date} is included.', 'Analytics dashboard', 1),
('en-GB', 'dashboard.stat_clicks_window', 'Clicks in the last {days} days', 'Dashboard', 1),
('en-GB', 'links.col_clicks_window', 'Clicks (last {days} days)', 'My Links', 1),
('en-GB', 'edit_link.clicks_window', '{count} clicks in the last {days} days', 'Edit link', 1),
('en-GB', 'pricing.free_statistics_v2', 'Click statistics for your links, showing the last 30 days, without country figures. This limits what you can see; it does not delete older figures.', 'Pricing page', 1),
('en-GB', 'help.analytics.s4_p1_v2', 'At the top of the Analytics page you can pick a quick range: the last 7 days, the last 30 days (the one shown by default), or the last 90 days. Choices longer than your plan shows are not offered.', 'Help — Click statistics', 1),
('en-GB', 'help.analytics.s4_window', 'How far back you can look depends on your plan. The Free plan, which includes accounts without an organisation, shows the last 30 days, counted from midnight UTC. This covers the Analytics page, CSV downloads, the click counts on your dashboard and links, and the click counts in your data download. Those counts leave out visits that were not recorded, either because the visitor asked not to be tracked or because the site operator had recording switched off. Asking for older dates shortens the range, and the Analytics page says so. If your plan cannot be checked, the last 30 days are shown. The limit only changes what you can see: it does not delete anything. Paid plans are coming and cannot be bought yet.', 'Help — Click statistics', 1),
('en-GB', 'help.api.s2_stats_desc_v2', 'Get an overview of clicks across all your links, or the click details for one specific link. How far back the figures and click counts go depends on your plan, and the reply says which dates it covers.', 'Help — API', 1),
('en-GB', 'analytics.country_not_in_plan', 'Country figures are not included in your plan.', 'Analytics dashboard', 1),
('en-GB', 'help.analytics.s5_item_country_desc_v2', 'a breakdown by visitor country. The Free plan, which includes accounts without an organisation, does not show it. On plans that do, it only has anything in it when the site operator has switched on location lookup.', 'Help — Click statistics', 1),
('en-GB', 'help.home.qa5_a_v3', 'Sign in and open Analytics in your dashboard. It shows your total clicks over time, your best-performing links, and a breakdown by browser and device, for the period your plan shows. The Free plan does not show country figures. On plans that do, they appear only where the site operator has switched on location lookup.', 'Help — Home', 1),
('en-GB', 'home.feature_analytics_desc_v3', 'Track clicks, devices, referrers and more.', 'Homepage', 1),
('en-GB', 'features.analytics_desc_v3', 'Track clicks, device types, referrers and more on a clear dashboard.', 'Features page', 1),
('en-GB', 'about.offer_analytics_desc_v3', 'Understand your audience with click tracking, device breakdowns and referrer insights.', 'About page', 1),
('en-GB', 'export.includes_links_v2', 'All short URLs you have created (codes, destinations, dates and click counts). The counts cover the period your plan shows, which is the last 30 days on the Free plan.', 'Data export page', 1);
