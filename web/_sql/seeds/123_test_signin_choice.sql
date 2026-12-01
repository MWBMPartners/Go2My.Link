-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: how people sign in on each test site (#158)
-- =============================================================================
-- Owner decisions D-057 (staying on the test site is the default, with a
-- warning when another choice is made), D-072 (two other choices: sign in on
-- go2my.link, or one sign-in shared with go2my.link) and D-111 (what those two
-- do).
--
-- 1. Three System settings, one per test site, changed on the LIVE staff page
--    /staff/test-access:
--      auth.test_signin.alpha   stay
--      auth.test_signin.beta    stay
--      auth.test_signin.rc      stay
--    Each holds stay, live or shared. They start with "auth.", so every copy
--    reads the live value and no test copy can change it. Anything else, a
--    missing row, or a database that cannot be read counts as "stay" in the
--    code (test_gate.php → g2ml_testSignInMode()). A value already chosen is
--    kept (INSERT IGNORE).
-- 2. The words of the staff page's new part, the test-site gate's go2my.link
--    buttons, go2my.link's /test-sites page and the note on its sign-in page
--    (INSERT IGNORE: a translation already chosen is kept).
--
-- No table change. An EXISTING database needs this file too; without it every
-- test site keeps its own sign-in (the settings are missing, so "stay"), and
-- the new places show the English written in the code.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql (tblSettings),
-- web/_sql/schema/035_translations.sql + web/_sql/seeds/005_languages.sql
-- (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #158
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- 1: the settings. A choice already made is kept.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
('auth.test_signin.alpha', 'System', NULL, 'stay', 'stay', 'How people sign in on the alpha test site: stay (its own sign-in, the default), live (sign in on go2my.link and be brought back) or shared (the same, plus one press for someone already signed in on go2my.link, and signing out there signs them out here). Set on the staff page /staff/test-access on the live site (#158, D-057, D-072, D-111).', 'string', 0, 1),
('auth.test_signin.beta', 'System', NULL, 'stay', 'stay', 'How people sign in on the beta test site: stay (its own sign-in, the default), live (sign in on go2my.link and be brought back) or shared (the same, plus one press for someone already signed in on go2my.link, and signing out there signs them out here). Set on the staff page /staff/test-access on the live site (#158, D-057, D-072, D-111).', 'string', 0, 1),
('auth.test_signin.rc', 'System', NULL, 'stay', 'stay', 'How people sign in on the release-candidate test site: stay (its own sign-in, the default), live (sign in on go2my.link and be brought back) or shared (the same, plus one press for someone already signed in on go2my.link, and signing out there signs them out here). Set on the staff page /staff/test-access on the live site (#158, D-057, D-072, D-111).', 'string', 0, 1);

-- 2: the words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'test_signin.choice_live', 'Sign in on go2my.link', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.choice_live_help', 'The test site shows only a button. People type their password on go2my.link each time and are brought straight back. Signing out of the test site leaves them signed in on go2my.link.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.choice_shared', 'One sign-in shared with go2my.link', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.choice_shared_help', 'As above, and someone already signed in on go2my.link gets in with one press of a button. Signing out on go2my.link signs them out of the test site too.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.choice_stay', 'Its own sign-in (the default)', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.choice_stay_help', 'People sign in on the test site itself, with their e-mail address and password. go2my.link plays no part.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.gate_continue', 'Continue with your go2my.link sign-in', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.gate_live', 'This test site uses your go2my.link account. Sign in on go2my.link and you will be brought straight back here.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.gate_no_password', 'This test site does not take passwords. Sign in on go2my.link instead.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.gate_shared', 'Already signed in on go2my.link? Continue with that sign-in. Signing out on go2my.link also signs you out here.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.gate_sign_in', 'Sign in on go2my.link', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_description', 'Open a test site you are named for with your go2my.link sign-in.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_empty', 'No test site that you may use takes go2my.link sign-ins.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_failed', 'The test site could not be opened just now. Please try again.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_intro', 'These test sites let you in with your go2my.link sign-in. They work on the live data.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_not_offered', 'That test site cannot be opened from here. It keeps its own sign-in, or your account is not named for it.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_note', 'This test site asks for your password each time.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_open', 'Open {copy} with your go2my.link sign-in', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_shared_note', 'Signing out on go2my.link also signs you out there.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_sign_in_again', 'Sign in again to open {copy}', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.live_title', 'Open a test site', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.login_return', 'After you sign in, you will be taken back to the {copy} test site.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_confirm', 'Only needed for a choice other than the test site''s own sign-in: I have read the warning and understand what this choice does.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_current', 'In use now: {choice}', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_error_confirm', 'Nothing changed. Choosing anything other than the test site''s own sign-in needs the box ticked. Read the warning, tick the box and save again.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_failed', 'The choice could not be saved. Please try again.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_heading', 'How people sign in on each test site', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_intro', 'Choose, for each test site, whether people sign in on the test site itself or with their go2my.link sign-in. Either way, only the people named above and global administrators get in.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_legend', 'Sign-in for {copy}', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_save', 'Save the choice for {copy}', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_saved', 'The sign-in choice for {copy} is now: {choice}.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_unchanged', 'Nothing changed: {copy} was already set that way.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_unreadable', 'The choice cannot be read just now, so this test site keeps its own sign-in.', 'Test sites: sign-in choice', 1),
('en-GB', 'test_signin.staff_warning', 'Warning: with either go2my.link choice, a go2my.link sign-in opens this test site, which works on the live data, and the test site''s own sign-in form is switched off. With the shared sign-in, anyone using a browser that is signed in on go2my.link can open it with one press.', 'Test sites: sign-in choice', 1);
