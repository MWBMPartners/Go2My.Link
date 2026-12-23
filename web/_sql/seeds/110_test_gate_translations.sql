-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: only named people may use the test sites (#357, D-087)
-- =============================================================================
-- The words of the test-site gate (the sign-in page shown on alpha, beta and
-- release-candidate to anyone not yet let in), the staff page
-- /staff/test-access, the page that hands a sign-in over to a test site's
-- other addresses, their two menu entries, and the API's answer for a key
-- whose owner may not use a test site.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too, with migration 057; without it those places show
-- English, or key names in the menu.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #357
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'api.error_key_test_copy', 'This API key cannot be used on this test site. Its owner is not named for it.', 'API', 1),
('en-GB', 'nav.staff_test_access', 'Staff: who may use the test sites', 'Main navigation', 1),
('en-GB', 'nav.test_sites', 'Other addresses of this test site', 'Main navigation', 1),
('en-GB', 'test_access.account_closed', 'Account closed or suspended: cannot sign in', 'Staff: test sites', 1),
('en-GB', 'test_access.add', 'Add', 'Staff: test sites', 1),
('en-GB', 'test_access.already', 'That person was already named for {copy}.', 'Staff: test sites', 1),
('en-GB', 'test_access.copy_alpha', 'Alpha', 'Staff: test sites', 1),
('en-GB', 'test_access.copy_beta', 'Beta', 'Staff: test sites', 1),
('en-GB', 'test_access.copy_rc', 'Release candidate', 'Staff: test sites', 1),
('en-GB', 'test_access.denied_heading', 'Access Denied', 'Staff: test sites', 1),
('en-GB', 'test_access.denied_text', 'You do not have permission to see this page.', 'Staff: test sites', 1),
('en-GB', 'test_access.description', 'Staff only: name the people who may use the alpha, beta and release-candidate test sites.', 'Staff: test sites', 1),
('en-GB', 'test_access.empty', 'Nobody is named. Only global administrators may use this test site.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_email', 'Type the e-mail address of the person''s account.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_failed', 'The list could not be changed. Check that migration 057 has been applied, then try again.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_invalid', 'That change is not known.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_no_account', 'No account uses that e-mail address. The person must have an account first.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_session', 'Your session has expired. Please try again.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_test_copy', 'Nothing changed. This is not the live copy of the site, so the list can only be read here. Make changes on the live site.', 'Staff: test sites', 1),
('en-GB', 'test_access.error_unreadable', 'The list cannot be read. Check that migration 057 has been applied to the database. Until then only global administrators may use the test sites.', 'Staff: test sites', 1),
('en-GB', 'test_access.granted', 'Added on {date} by {who}', 'Staff: test sites', 1),
('en-GB', 'test_access.granted_by_unknown', 'an account that no longer exists', 'Staff: test sites', 1),
('en-GB', 'test_access.intro', 'Staff only. The test sites work on the live data, so only the people named here, and every global administrator, may use them.', 'Staff: test sites', 1),
('en-GB', 'test_access.intro_keys', 'The same list decides whose API keys work on each test site.', 'Staff: test sites', 1),
('en-GB', 'test_access.label_email', 'E-mail address of the account to add', 'Staff: test sites', 1),
('en-GB', 'test_access.not_named', 'That person was not named for {copy}.', 'Staff: test sites', 1),
('en-GB', 'test_access.remove', 'Remove', 'Staff: test sites', 1),
('en-GB', 'test_access.success_added', 'The person was added to {copy}.', 'Staff: test sites', 1),
('en-GB', 'test_access.success_removed', 'The person was removed from {copy}.', 'Staff: test sites', 1),
('en-GB', 'test_access.test_copy_notice', 'This is not the live copy of the site. The list can be read here, but not changed.', 'Staff: test sites', 1),
('en-GB', 'test_access.title', 'Who may use the test sites', 'Staff: test sites', 1),
('en-GB', 'test_gate.api_refused', 'This account may not use this test site.', 'Test site gate', 1),
('en-GB', 'test_gate.api_sign_in', 'This is a private test site. Sign in, or send an API key whose owner may use it.', 'Test site gate', 1),
('en-GB', 'test_gate.error_csrf', 'This page had been open too long. Please try again.', 'Test site gate', 1),
('en-GB', 'test_gate.error_hand_over', 'That link to this test site could not be used. Sign in here instead.', 'Test site gate', 1),
('en-GB', 'test_gate.intro', 'This is the {copy} test copy of Go2My.Link. It works on real data, so only people named for it can use it.', 'Test site gate', 1),
('en-GB', 'test_gate.label_email', 'Email address', 'Test site gate', 1),
('en-GB', 'test_gate.label_password', 'Password', 'Test site gate', 1),
('en-GB', 'test_gate.live_hint', 'Looking for Go2My.Link itself?', 'Test site gate', 1),
('en-GB', 'test_gate.live_link', 'Go to the live site', 'Test site gate', 1),
('en-GB', 'test_gate.refused', 'You are signed in, but your account is not on the list for this test site. Ask an administrator to add you, or sign in with another account.', 'Test site gate', 1),
('en-GB', 'test_gate.sign_in', 'Sign in with an account that is named for this test site.', 'Test site gate', 1),
('en-GB', 'test_gate.static_open', 'This test site''s pictures, styles and scripts are open to anyone: the rule that protects them is missing or out of date. Only the upload script writes it. Run the upload for this test site again.', 'Test site gate', 1),
('en-GB', 'test_gate.submit', 'Sign in', 'Test site gate', 1),
('en-GB', 'test_gate.title', 'Private test site', 'Test site gate', 1),
('en-GB', 'test_gate.unavailable', 'We cannot check who may use this test site just now. Please try again in a few minutes.', 'Test site gate', 1),
('en-GB', 'test_sites.admin', 'The dashboard', 'Test site addresses', 1),
('en-GB', 'test_sites.continue', 'Continue', 'Test site addresses', 1),
('en-GB', 'test_sites.description', 'Carry your sign-in to the dashboard, short-link and LinksPage addresses of this test site.', 'Test site addresses', 1),
('en-GB', 'test_sites.error_failed', 'The sign-in could not be handed over. Sign in on that address instead.', 'Test site addresses', 1),
('en-GB', 'test_sites.error_session', 'This page had been open too long. Please try again.', 'Test site addresses', 1),
('en-GB', 'test_sites.error_unknown', 'That address is not part of this test site.', 'Test site addresses', 1),
('en-GB', 'test_sites.going', 'Taking you to {address}. If nothing happens, press the button within a minute.', 'Test site addresses', 1),
('en-GB', 'test_sites.intro', 'Each address of this test site has its own sign-in. Choose where to go, and your sign-in goes with you. It works once, for about a minute.', 'Test site addresses', 1),
('en-GB', 'test_sites.linkspage', 'LinksPage', 'Test site addresses', 1),
('en-GB', 'test_sites.not_here', 'This page exists only on the test sites.', 'Test site addresses', 1),
('en-GB', 'test_sites.not_here_title', 'Page not found', 'Test site addresses', 1),
('en-GB', 'test_sites.shortlinks', 'Short links', 'Test site addresses', 1),
('en-GB', 'test_sites.title', 'Open the other test addresses', 'Test site addresses', 1);
