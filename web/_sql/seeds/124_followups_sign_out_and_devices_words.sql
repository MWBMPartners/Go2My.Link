-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: follow-ups to sign-out, signed-in devices, the anti-robot
-- check, organisations and the test-site sign-in choice (#372, #376, #377, #380)
-- =============================================================================
-- Words only, one row per sentence, in British English:
--
--   signout.*            #372: the /logout page on the main site and on the
--                        dashboard, which now signs out only from a form with
--                        its token and otherwise shows a "Sign out" button.
--   sessions.*           #372: the signed-in devices page, whose messages were
--                        English written in the code; #380: its note that a
--                        test site lists and signs out only its own sign-ins.
--   captcha_settings.warning_open_forms
--                        #377: the staff page says a form open while the
--                        service is switched is refused once.
--   org.members_error_remove_global_admin
--                        #376: an organisation administrator cannot remove a
--                        global administrator from the organisation.
--   test_access.signin_* #380: the staff page /staff/test-access says how many
--                        sign-ins were ended when a test site goes back to its
--                        own sign-in, and what an unreadable choice now does.
--                        test_access.signin_unreadable replaces
--                        test_signin.staff_unreadable (seed 123), whose words
--                        ("keeps its own sign-in") stopped being true.
--
-- No table change and no setting. Safe to run again (INSERT IGNORE keeps a
-- translation already chosen). An EXISTING database needs this file too;
-- without it those places show the English written in the code.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #372, #376, #377, #380
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- The words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'captcha_settings.warning_open_forms', 'When the service in use changes, a form that someone already has open still shows the old service''s check, so it is refused once. The form then shows the new check, and sending it again works.', 'Staff: anti-robot check', 1),
('en-GB', 'org.members_error_remove_global_admin', 'A global administrator can only be removed from an organisation by another global administrator.', 'Organisation members', 1),
('en-GB', 'sessions.address', 'Internet address: {address}', 'Sessions page', 1),
('en-GB', 'sessions.back', 'Back to your profile', 'Sessions page', 1),
('en-GB', 'sessions.breadcrumb_here', 'Signed-in devices', 'Sessions page', 1),
('en-GB', 'sessions.breadcrumb_label', 'Where you are', 'Sessions page', 1),
('en-GB', 'sessions.breadcrumb_profile', 'Profile', 'Sessions page', 1),
('en-GB', 'sessions.count', 'Signed-in devices shown: {count}.', 'Sessions page', 1),
('en-GB', 'sessions.current', 'You are using this one', 'Sessions page', 1),
('en-GB', 'sessions.error_expired', 'This page had been open too long, so nothing was changed. Please try again.', 'Sessions page', 1),
('en-GB', 'sessions.error_no_current', 'This device''s sign-in could not be identified, so nothing was changed. Sign out, sign in again and try once more.', 'Sessions page', 1),
('en-GB', 'sessions.expiry_note', 'A sign-in ends by itself when it is not used for a while.', 'Sessions page', 1),
('en-GB', 'sessions.hours_ago', '{count} hr ago', 'Sessions page', 1),
('en-GB', 'sessions.just_now', 'Just now', 'Sessions page', 1),
('en-GB', 'sessions.last_active', 'Last used:', 'Sessions page', 1),
('en-GB', 'sessions.minutes_ago', '{count} min ago', 'Sessions page', 1),
('en-GB', 'sessions.none', 'No signed-in devices were found.', 'Sessions page', 1),
('en-GB', 'sessions.revoke_all_button', 'Sign out all other devices', 'Sessions page', 1),
('en-GB', 'sessions.revoke_all_confirm', 'Sign out of all other devices? You will stay signed in on this device.', 'Sessions page', 1),
('en-GB', 'sessions.revoke_button', 'Sign out', 'Sessions page', 1),
('en-GB', 'sessions.revoke_one_confirm', 'Sign this device out?', 'Sessions page', 1),
('en-GB', 'sessions.revoked_many', '{count} other devices were signed out.', 'Sessions page', 1),
('en-GB', 'sessions.revoked_none', 'No other device was signed in.', 'Sessions page', 1),
('en-GB', 'sessions.revoked_one', 'That device has been signed out.', 'Sessions page', 1),
('en-GB', 'sessions.revoked_other_one', '1 other device was signed out.', 'Sessions page', 1),
('en-GB', 'sessions.signed_in', 'Signed in:', 'Sessions page', 1),
('en-GB', 'sessions.test_site_note', 'This is a test site, so only the sign-ins made on this test site are shown and signed out here. To see or sign out your other devices, use this page on the live site.', 'Sessions page', 1),
('en-GB', 'sessions.this_device', 'This device', 'Sessions page', 1),
('en-GB', 'sessions.unknown', 'Unknown', 'Sessions page', 1),
('en-GB', 'sessions.unknown_device', 'Unknown device', 'Sessions page', 1),
('en-GB', 'signout.button', 'Sign out', 'Sign-out page', 1),
('en-GB', 'signout.description', 'Sign out of Go2My.Link on this browser.', 'Sign-out page', 1),
('en-GB', 'signout.done_text', 'You are not signed in on this browser.', 'Sign-out page', 1),
('en-GB', 'signout.done_title', 'You are signed out', 'Sign-out page', 1),
('en-GB', 'signout.heading', 'Sign out?', 'Sign-out page', 1),
('en-GB', 'signout.home', 'Go to the home page', 'Sign-out page', 1),
('en-GB', 'signout.intro', 'Press the button to sign out of Go2My.Link on this browser.', 'Sign-out page', 1),
('en-GB', 'signout.refused', 'You are still signed in. We could not tell that the request came from our own page, so nothing was changed. Press the button below to sign out.', 'Sign-out page', 1),
('en-GB', 'signout.sign_in_again', 'Sign in again', 'Sign-out page', 1),
('en-GB', 'signout.stay', 'Stay signed in', 'Sign-out page', 1),
('en-GB', 'signout.title', 'Sign out', 'Sign-out page', 1),
('en-GB', 'test_access.signin_end_failed', 'The choice is saved, but the sign-ins on {copy} could not be ended, so people who came in through go2my.link stay signed in until each sign-in runs out. The reason is in the server''s error log.', 'Test sites: staff page', 1),
('en-GB', 'test_access.signin_ended', 'Sign-ins ended on {copy}: {count}. Everyone signs in again with the test site''s own form.', 'Test sites: staff page', 1),
('en-GB', 'test_access.signin_unreadable', 'The choice cannot be read just now. Until it can, this test site lets nobody sign in, and go2my.link cannot open it.', 'Test sites: staff page', 1);
