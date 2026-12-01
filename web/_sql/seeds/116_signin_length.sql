-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: "Keep me signed in" and how long sign-ins last (#368)
-- =============================================================================
-- Owner decisions D-099 (30 days, renewed by use, set by a global
-- administrator), D-100 (an unticked "Keep me signed in" box) and D-101 (global
-- administrators have their own, shorter length).
--
-- 1. Two System settings, changed on the staff page /staff/sign-in-length:
--      security.signin_lifetime_days         30  (whole days, 1 to 365)
--      security.signin_lifetime_admin_hours  24  (whole hours, 1 to 720)
--    A value already changed is kept: only the description is rewritten when
--    this file runs again. Missing or bad values fall back to 30 and 24 in
--    the code (session.php → g2ml_signInDaysFrom(), g2ml_signInAdminHoursFrom()).
-- 2. security.session_lifetime gets a new description: it now governs only
--    sign-ins made without the tick. Its value is not touched.
-- 3. The words of the tick box, the staff page, its menu entry, the cookie
--    list and the gate links in 5 (INSERT IGNORE: a translation already chosen
--    is kept).
-- 4. Two sentences seed 113 added about sign-in times are rewritten, because
--    they said the change was still to come (ON DUPLICATE KEY UPDATE).
-- 5. Three words for the test-site gate's sign-in page (#357 follow-up, found
--    in review while building #368): links to the live site to set a new
--    password or get a new confirmation link, because the gate stops anyone
--    who cannot sign in. The e-mails for both now link to the live site too.
--
-- No table change: apply migration 058 for the two new tblUserSessions
-- columns. An EXISTING database needs this file too; without it the settings
-- use their starting values from the code, and the new places show the
-- English written in the code, or key names in the menu.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql (tblSettings),
-- web/_sql/schema/035_translations.sql + web/_sql/seeds/005_languages.sql
-- (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #368
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- 1 and 2: the settings. Values already changed are kept.
INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('security.signin_lifetime_days', 'System', NULL,
 '30', '30', 'How many days a sign-in made with "Keep me signed in" ticked lasts after it was last used. Using the site renews it, at most once a day. Whole days from 1 to 365. Global administrators use security.signin_lifetime_admin_hours instead. Set on the staff page "How long sign-ins last" (#368, D-099).',
 'integer', 0, 1),
('security.signin_lifetime_admin_hours', 'System', NULL,
 '24', '24', 'How many hours a global administrator''s sign-in lasts, ticked or not: with the tick, after it was last used; without it, at most this long after signing in. Whole hours from 1 to 720. Set on the staff page "How long sign-ins last" (#368, D-101).',
 'integer', 0, 1),
('security.session_lifetime', 'Default', NULL,
 '86400', '86400', 'How long, in seconds, a sign-in made WITHOUT "Keep me signed in" lasts after signing in (default 24 hours). It also ends when the browser is closed. Ticked sign-ins use security.signin_lifetime_days (#368).',
 'integer', 0, 1),
('security.session_lifetime', 'System', NULL,
 '86400', '86400', 'How long, in seconds, a sign-in made WITHOUT "Keep me signed in" lasts after signing in (default 24 hours). It also ends when the browser is closed. Ticked sign-ins use security.signin_lifetime_days (#368).',
 'integer', 0, 1)
ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

-- 3: new words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'login.stay_signed_in', 'Keep me signed in', 'Login page', 1),
('en-GB', 'login.stay_signed_in_help', 'You stay signed in on this browser, even after closing it, until you sign out or have not used the site for {days} days. Staff accounts are signed out sooner. Do not tick this on a shared or public computer.', 'Login page', 1),
('en-GB', 'nav.staff_signin_length', 'Staff: how long sign-ins last', 'Navigation', 1),
('en-GB', 'signin_length.title', 'How long sign-ins last', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.description', 'Staff only: how long a sign-in lasts when "Keep me signed in" is ticked, for everyone and for global administrators.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.denied_heading', 'Access Denied', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.denied_text', 'You do not have permission to see this page.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.length_hours', '{hours} hours', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.length_minutes', '{minutes} minutes', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_test_copy', 'Nothing changed. This is not the live copy of the site, so the lengths can only be read here. Make changes on the live site.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_days', 'Days must be a whole number from 1 to 365.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_admin_hours', 'Hours must be a whole number from 1 to 720.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_nothing_changed', 'Nothing changed.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.unchanged', 'Nothing to change: those are the lengths already set.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.saved', 'Saved. Everyone else: {days} days. Global administrators: {hours} hours.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_shorten_failed', 'The new lengths were saved, but sign-ins already running could not be shortened, so some may last longer than the new length until they are next used. Save again to retry.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.error_failed', 'The lengths could not all be saved. Check the values shown and try again.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.intro', 'When someone ticks "Keep me signed in", they stay signed in on that browser until they sign out or stop using the site for the length set here. Using the site renews it, at most once a day.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.intro_admins', 'Global administrators have their own length, ticked or not. It applies to every global administrator, including someone made one while signed in.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.intro_unticked', 'Without the tick, a sign-in ends when the browser is closed, or {length} after signing in, whichever comes first. That time is the setting security.session_lifetime and is not changed here.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.test_copy_notice', 'This is not the live copy of the site. The lengths can be read here, but not changed.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.no_columns', 'The database does not have migration 058 yet, so "Keep me signed in" works as if it were not ticked. Apply migration 058.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.form_heading', 'Lengths with "Keep me signed in"', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.label_days', 'Everyone else: days', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.help_days', 'A whole number of days, from 1 to 365. Starting value: 30.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.label_admin_hours', 'Global administrators: hours', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.help_admin_hours', 'A whole number of hours, from 1 to 720 (30 days). Starting value: 24.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.note_shorter', 'A shorter length applies at once: sign-ins already running end no later than their last use plus the new length. A longer one applies to each sign-in the next time it is renewed.', 'Staff: sign-in length', 1),
('en-GB', 'signin_length.save', 'Save', 'Staff: sign-in length', 1),
('en-GB', 'legal.storage_signin_purpose', 'Keeps you signed in on this browser after you close it, when you tick "Keep me signed in". It holds a random code that matches a record of your sign-in on our server, not your name, email address or password.', 'Legal — cookie list', 1),
('en-GB', 'legal.storage_signin_duration', 'Until you sign out, or until you have not used the site for {days} days ({hours} hours for global administrators). Using the site renews it, at most once a day. Signing out deletes it.', 'Legal — cookie list', 1),
('en-GB', 'legal.storage_signin_condition', 'Only when you tick "Keep me signed in" as you sign in. Never set otherwise. The cookie choice does not switch it off.', 'Legal — cookie list', 1),
('en-GB', 'test_gate.account_help', 'Forgotten your password, or not confirmed your email address yet? Do that on the live site, which uses the same accounts:', 'Test-site gate', 1),
('en-GB', 'test_gate.forgot_password', 'Set a new password', 'Test-site gate', 1),
('en-GB', 'test_gate.resend_confirmation', 'Send a new confirmation link', 'Test-site gate', 1);

-- 4: sentences seed 113 added, rewritten now that the change has been made.
INSERT INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'accessibility.known_idle', 'Unless you tick "Keep me signed in", you are signed out 24 hours after you sign in, even while you are using the dashboard, and when you close your browser. If you tick it, you stay signed in on that browser until you sign out or have not used the site for 30 days; global administrators are signed out after 24 hours. There is no warning. If it happens while you are filling in a dashboard form, sign in again within an hour and that form is filled in again for you. We have not yet checked these times on the live server.', 'Accessibility statement', 1),
('en-GB', 'help.home.qa_form_time_a', 'A form stays usable for 24 hours. If you sign in without ticking "Keep me signed in", you stay signed in for 24 hours after you sign in, or until you close your browser. If you tick it, you stay signed in on that browser until you sign out or have not used the site for 30 days. If a form is refused because it was open longer, or because you were signed out, we put back what you typed, apart from passwords, so you can check it and send it again. On the dashboard, sign in again within an hour for this to work.', 'Help page', 1)
ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);
