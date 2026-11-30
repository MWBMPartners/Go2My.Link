-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: dates in the person's time zone (#353, D-068)
-- =============================================================================
-- The words that say which time zone a date on screen, or in a date box, is in.
--
-- Four of them replace older sentences that said "(UTC)" where the page now
-- shows the person's own zone. The old rows are left in place and are unused.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too; without it those pages show key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #353
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'time.date_utc', '{date} (UTC)', 'Public link information', 1),
('en-GB', 'profile.timezone_help', 'Used for the dates and times shown on your dashboard, and for the ones you type there. Daily statistics, downloaded files, the API and e-mails use UTC.', 'Profile', 1),
('en-GB', 'links.start_help_zone', 'Link won''t be active before this date and time. Time zone: {zone}.', 'Dashboard — links', 1),
('en-GB', 'links.end_help_zone', 'Link will expire after this date and time. Time zone: {zone}.', 'Dashboard — links', 1),
('en-GB', 'links.start_time_gap', 'Start date: that time does not exist in {zone}, because the clocks go forward. Choose a different time.', 'Dashboard — links', 1),
('en-GB', 'links.start_time_invalid', 'Start date: that is not a date and time we can read.', 'Dashboard — links', 1),
('en-GB', 'links.end_time_gap', 'End date: that time does not exist in {zone}, because the clocks go forward. Choose a different time.', 'Dashboard — links', 1),
('en-GB', 'links.end_time_invalid', 'End date: that is not a date and time we can read.', 'Dashboard — links', 1),
('en-GB', 'api_keys.expiry_help_zone', 'Leave blank for a key that never expires. A key works until the end of the chosen day in your time zone: {zone}.', 'API keys', 1),
('en-GB', 'api_keys.expiry_invalid', 'Invalid expiry date.', 'API keys', 1),
('en-GB', 'api_keys.expiry_past', 'Expiry date must be in the future.', 'API keys', 1),
('en-GB', 'analytics.utc_days_note', 'Statistics are counted by UTC day, not by your profile time zone. The dates here are UTC dates, so a click near midnight may count on the day before or after the one you saw.', 'Analytics', 1),
('en-GB', 'analytics.table_col_period_utc', 'Period (UTC)', 'Analytics', 1),
('en-GB', 'analytics.csv_period_utc', 'Period (UTC)', 'Analytics CSV', 1),
('en-GB', 'export.file_times_utc', 'Dates and times inside the file are in UTC, not your profile time zone.', 'Data export page', 1),
('en-GB', 'staff_links.label_disabled_at_zone', 'Switched off by staff at', 'Staff — find a link', 1),
('en-GB', 'timed_jobs.runs_caption_zone', 'The last runs, newest first. Start times are in your time zone: {zone}. Anything dated inside the counts is in UTC.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_screen_dated_zone', 'A token is in place, made on {date}. Only a form of it that cannot be turned back into the token is kept, so it cannot be shown again.', 'Staff — timed jobs', 1),
('en-GB', 'help.short_links.s4_zone', 'When you are signed in, start and end dates are typed and shown in the time zone chosen on your profile (UTC if none is chosen). A time that does not exist, because the clocks go forward over it, is refused. A time that happens twice, because the clocks go back, means the first of the two. The public information page about a link shows UTC dates.', 'Help — Short links', 1),
('en-GB', 'help.analytics.s4_utc_days', 'Daily, weekly and monthly statistics are counted by UTC day, whatever time zone your profile has, and a custom range is a range of UTC dates. Downloaded files also use UTC.', 'Help — Click statistics', 1);
