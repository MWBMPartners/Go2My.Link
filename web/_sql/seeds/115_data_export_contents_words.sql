-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: what the data download holds and leaves out (#366)
-- =============================================================================
-- Words for the Export page, the privacy dashboard and the "export ready" email
-- (decision D-096). New key names are used, so an existing database picks up
-- the new words although this file never overwrites a row.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too; without it those places show key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #366
-- =============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'email.export_ready_contents', 'Your data export has been generated and is ready for download. It is a JSON file holding your account data, links and other records. It does not hold everything: the export page lists what is left out.', 'Data export ready email', 1),
('en-GB', 'export.includes_account', 'Your account: user name, name and display name, email address and when it was confirmed, picture address, language, time zone, display choice, role, organisation handle, whether the account is active or suspended, when you accepted the Terms and which version, when you last changed your password, whether two-step sign-in is switched on, your last sign-in time and internet (IP) address, and account dates.', 'Data export page', 1),
('en-GB', 'export.includes_account_records', 'Your earlier download and deletion requests (with any reason you gave), your API keys (name, permissions and dates, never the key itself) and your account types.', 'Data export page', 1),
('en-GB', 'export.includes_consent_v2', 'Your cookie choices (type, decision, method, region, version, dates, internet address and browser details).', 'Data export page', 1),
('en-GB', 'export.includes_links_v3', 'Every short link you created: code, destination, title, your private notes, category, tags, campaign tags (UTM), QR code references, settings, whether it is on, the date of any block by our staff, start, end and other dates, and click counts. The counts cover the period your plan shows, which is the last 30 days on the Free plan.', 'Data export page', 1),
('en-GB', 'export.includes_linkspages_v2', 'Your LinksPages, including your own HTML and CSS code, and the links on them (title, bio, avatar address, colours, font, social links, and each link''s title, address, description, icon, order and age check).', 'Data export page', 1),
('en-GB', 'export.includes_messages', 'If your email address is confirmed: contact form messages sent from it, and organisation invitations sent to it.', 'Data export page', 1),
('en-GB', 'export.includes_organisation', 'Your organisation''s name and handle. If you are its only active member, also its details, web addresses and link categories.', 'Data export page', 1),
('en-GB', 'export.includes_sessions_v2', 'Your sign-in records that are still stored: device and browser details, internet addresses and dates. Sign-in codes are left out.', 'Data export page', 1),
('en-GB', 'export.includes_test_sites', 'The test sites you are named for, and when you were added.', 'Data export page', 1),
('en-GB', 'export.intro_v2', 'Under data protection laws such as GDPR and CCPA, you can ask for a copy of the personal data held about you. This page makes a JSON file, a format other programs can read, holding the items listed below. It does not hold everything: what is left out is listed under "What''s Not Included".', 'Data export page', 1),
('en-GB', 'export.left_out_ask', 'To ask about anything left out, contact us.', 'Data export page', 1),
('en-GB', 'export.left_out_elsewhere', 'Copies kept outside this account''s records: emails already sent or received, web server records, backups, other download files, and anything still held by our previous service.', 'Data export page', 1),
('en-GB', 'export.left_out_heading', 'What''s Not Included', 'Data export page', 1),
('en-GB', 'export.left_out_intro', 'The file does not hold everything kept about you or your account. These are left out:', 'Data export page', 1),
('en-GB', 'export.left_out_logs', 'Activity records (such as sign-ins, changes, emails sent to you and links you opened while signed in), error records, and the records of requests made with API keys. These can include internet addresses and browser details.', 'Data export page', 1),
('en-GB', 'export.left_out_organisation', 'Organisation records beyond those listed above: its settings, links and pages your account did not create, special plan arrangements, subscriptions and payments, and, if others are active in it, everything except its name and handle.', 'Data export page', 1),
('en-GB', 'export.left_out_others', 'Details about other people, such as other members of your organisation, links they created, invitations you sent, and records of changes you made to other accounts, including as staff.', 'Data export page', 1),
('en-GB', 'export.left_out_secrets', 'Secrets that protect your account: your password, the codes that keep you signed in, confirm your email address, reset your password or carry an invitation, any two-step sign-in secrets, and your API keys themselves.', 'Data export page', 1),
('en-GB', 'export.left_out_security', 'Security details: counts of failed sign-ins, account locks, forced password changes, domain checking codes, where download files are stored on our server, the short-lived records that limit repeated use of forms, and the one-time records that carry a sign-in between test site addresses.', 'Data export page', 1),
('en-GB', 'export.left_out_staff', 'Notes and reasons written by our staff, such as why an account was suspended or a link blocked, and which staff member did something.', 'Data export page', 1),
('en-GB', 'export.left_out_statistics', 'Visitor statistics about your links and pages: the record of each visit, the time of the last click, daily totals, and clicks older than the period your plan shows.', 'Data export page', 1),
('en-GB', 'export.left_out_unconfirmed', 'Contact form messages and invitations for an email address that is not confirmed on this account, including any other address you use.', 'Data export page', 1),
('en-GB', 'export.no_export_message_v2', 'You have not requested a data export yet. Click the button below to make a copy of the items listed above.', 'Data export page', 1),
('en-GB', 'privacy.export_desc_v2', 'Download a copy of your account data, links, LinksPages and other records as a JSON file. Some records are left out; the export page lists them.', 'Privacy dashboard', 1);
