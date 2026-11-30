-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: accepting the Terms at sign-up (#355, D-084, D-085)
-- =============================================================================
-- The words of the two sign-up boxes and their messages, and the new age
-- statements in the Terms and the Privacy Policy (new legal wording, needs
-- legal review).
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
-- @since      #355
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'register.accept_terms', 'I accept the {terms} and have read the {privacy}', 'Registration', 1),
('en-GB', 'register.terms_link', 'Terms', 'Registration', 1),
('en-GB', 'register.privacy_link', 'Privacy Policy', 'Registration', 1),
('en-GB', 'register.confirm_age', 'I confirm that I am 16 or over', 'Registration', 1),
('en-GB', 'register.error_terms', 'Tick the box to accept the Terms and confirm that you have read the Privacy Policy.', 'Registration', 1),
('en-GB', 'register.error_age', 'Tick the box to confirm that you are 16 or over. You must be 16 or over to create an account.', 'Registration', 1),
('en-GB', 'legal.terms_s3_age', 'You must be 16 or over to create an account. When you register you must confirm this, accept these Terms and confirm that you have read the Privacy Policy. We save on your account the date you accepted and the version of the Terms.', 'Legal — Terms of Use', 1),
('en-GB', 'legal.privacy_s2_account_age', 'You must be 16 or over to create an account, and we ask you to confirm this. We do not ask for or store your date of birth. When you register we also record the date and time you accepted the Terms and the version you accepted.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.account_age_review', 'The minimum age of 16 for an account needs legal review, including how it fits with the other ages stated in the Terms and the Privacy Policy.', 'Legal — shared', 1);
