-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: accepting the Terms at the next sign-in (#365, D-095)
-- =============================================================================
-- The words of the /accept-terms page, which asks accounts that never accepted
-- the Terms (moved from the old service, made before the sign-up boxes of #355,
-- or the installer's first administrator) to tick the two sign-up boxes; the
-- menu entry; the answer a script gets while they have not; and the message
-- and label for an API key paused until its owner accepts.
--
-- No table change: the acceptance is saved in the columns of migration 056.
-- Safe to run again (INSERT IGNORE). An EXISTING database needs this file too.
-- Without it the page still works: the code falls back to the same English.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #365
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'terms_accept.title', 'Accept the Terms to carry on', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.description', 'Your account has no record of accepting the Terms. Tick both boxes to carry on using it.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.intro', 'We have no record that you have accepted our Terms. This happens with accounts made before we started asking, and accounts moved from our earlier service. To carry on using your account, read the Terms and the Privacy Policy, then tick both boxes below.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.meanwhile', 'Your short links and LinksPages keep working while you decide. Your API keys are paused until you accept.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.form_heading', 'Your answer', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.accept_terms', 'I accept the {terms} and have read the {privacy}', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.terms_link', 'Terms', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.privacy_link', 'Privacy Policy', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.confirm_age', 'I confirm that I am 16 or over', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.submit', 'Accept and carry on', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.error_terms', 'Tick the box to accept the Terms and confirm that you have read the Privacy Policy.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.error_age', 'Tick the box to confirm that you are 16 or over. You must be 16 or over to use an account.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.error_summary', 'Both boxes must be ticked before you can carry on.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.error_csrf', 'This page had been open too long, so nothing was saved. Please tick both boxes again and press the button.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.error_save', 'We could not save your answer just now, so nothing has changed. Please try again in a few minutes.', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_heading', 'If you do not want to accept', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_intro', 'You do not have to accept. Without accepting you can still:', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_export', 'Download a copy of your data', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_profile', 'Correct your details or change your password', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_delete', 'Delete your account', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.refuse_signout', 'Sign out', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.contact_intro', 'Questions about the Terms?', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.contact_link', 'Contact us', 'Accept the Terms page', 1),
('en-GB', 'terms_accept.nav_link', 'Accept the Terms', 'Navigation', 1),
('en-GB', 'terms_accept.api_refused', 'Accept the Terms first. Open the site in your browser and tick both boxes on the page it shows you.', 'Accept the Terms page', 1),
('en-GB', 'api.error_key_terms', 'This API key is paused until the account that owns it accepts the Terms. The owner can do this by signing in at go2my.link.', 'Public API', 1),
('en-GB', 'apikeys.status_terms', 'Paused: Terms not accepted', 'API Keys page', 1);
