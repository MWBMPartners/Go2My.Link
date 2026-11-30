-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: the display choice on accounts and the contact form's
-- activity records, in the Privacy and Cookie Policies (#367)
-- ============================================================================
--
-- The policies now say that a display choice saved while signed in is stored on
-- the account whatever the cookie choice, and that sending the contact form also
-- makes activity records. Two rows are new. Three replace rows of seed 111, so
-- this file updates rows that already exist. A wording edited by hand for these
-- keys is overwritten.
--
-- ⚖️ THIS WORDING IS NEW AND NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- Safe to run more than once on MySQL and MariaDB. Without it the page keeps
-- the older wording for the three replaced rows and shows key names for the two
-- new ones. No table change.
--
-- Dependencies: web/_sql/schema/035_translations.sql,
-- web/_sql/seeds/005_languages.sql and 111_cookie_list_translations.sql.
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each text, or replace the older one.
INSERT INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The words for legal.privacy_s2_account_display.
('en-GB', 'legal.privacy_s2_account_display', 'Your display choice (colour scheme, contrast, colours and movement), if you save one on the Display settings page while signed in. It is stored on your account whatever your cookie choice, including when your browser sends Do Not Track or Global Privacy Control, and is used on the main website and dashboard while you are signed in, and in the same browser after you sign out (until you close it, or for a year if you allow optional cookies). It is kept until you change it or your account is erased.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_s2_contact_record.
('en-GB', 'legal.privacy_s2_contact_record', 'When you send a message that passes our checks, we also make records in our activity log: one of the message being sent and, normally, one of the email to our team. They are made even if the email or the saved copy then fails. Between them they hold the date and time, your internet (IP) address, your browser details (and the browser, operating system and type of device worked out from them), the address of the page that referred you, the address of our page that received the form, your account number if you are signed in, whether you gave a subject, whether a copy of your message was saved and whether the email was sent. We do not put your name, email address, subject or message into these records. They are not made if activity logging is switched off, if your browser sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal setting), or if we are set to treat every visitor as asking not to be tracked. The "Click/analytics data" and "Activity/audit logs" rows in Section 7 say how long these records and the details in them are kept.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_s2_cookies_desc_v3.
('en-GB', 'legal.privacy_s2_cookies_desc_v3', 'We use cookies for your session, your cookie answers and age confirmation on some LinksPages. Only while optional cookies are allowed, we also use cookies to remember your display choice and language. While they are not allowed, a display choice you make is held on our server, found through the session cookie, and used until you close your browser. If you save a display choice while signed in, it is also stored on your account, whatever your cookie choice. The main website and dashboard also keep a few of their own files in your browser for offline use. We do not store anything in your browser''s local storage. Security tokens for forms are kept on our server, not in cookies. For full details, see our', 'Legal — Privacy Policy', 1),
-- The words for legal.storage_display_purpose.
('en-GB', 'legal.storage_display_purpose', 'Remembers your display choice: colour scheme, contrast, colours and movement. If optional cookies are not allowed, the choice is held on our server and used until you close your browser. If you save a choice while signed in, it is also stored on your account, whatever your cookie choice.', 'Legal — shared', 1),
-- The words for legal.storage_session_purpose.
('en-GB', 'legal.storage_session_purpose', 'Holds a random number that links your browser to information kept on our server: your sign-in, security tokens for forms, your language, and a display choice (one made while optional cookies are not allowed, your account''s saved choice while you are signed in, or the one carried on after you sign out).', 'Legal — shared', 1)
ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);
