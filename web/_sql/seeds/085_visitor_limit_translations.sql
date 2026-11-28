-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: Privacy Policy words about attempt records (#332)
-- =============================================================================
-- Failed sign-ins and links made on the home page are now counted in
-- tblFormAttempts, as the sign-up, contact and password-reset forms already
-- were (#212). Two Privacy Policy lines from seed 057 no longer described
-- everything that table holds, or how long it is looked at, so the page now
-- uses these two new keys instead. The old keys stay in the database, unused.
--
-- THE WORDING NEEDS THE OWNER'S LEGAL REVIEW.
--
-- No table change: tblFormAttempts already exists (schema 044 / migration 043).
-- Safe to run again (INSERT IGNORE). Apply it to an existing database too
-- (PRE_LAUNCH_CHECKLIST.md A41); without it these two lines show key names.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #332
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'legal.privacy_s3_security_attempts', 'Limiting how often the sign-up, contact, password-reset and home page link forms can be used from one connection, and asking for a CAPTCHA after repeated failed sign-ins, using a scrambled (keyed hash) form of your IP address. This is recorded even if your browser sends Do Not Track or Global Privacy Control', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s7_attempts_notes', 'Kept for the sign-up, contact, password-reset and home page link forms and for failed sign-ins. Counted for up to 1 hour, or up to 24 hours for the home page link form. Deleted after a day, when one of these records is next made or when the scheduled clean-up runs.', 'Legal — Privacy Policy', 1);
