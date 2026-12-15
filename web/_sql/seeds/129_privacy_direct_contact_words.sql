-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: who a visitor's browser contacts directly (D-152)
-- =============================================================================
-- The Privacy Policy sentence of seed 111 named Redocly, because the API
-- reference page fetched its logo. The logo is now blocked, so this is the same
-- sentence without it, under a new name. The old row is left in place and is
-- unused. NEW LEGAL WORDING: needs legal review (D-014).
--
-- No table change. INSERT IGNORE, so safe to run again. Run it BEFORE the new
-- code is uploaded: with the code in place and these rows missing, the page
-- shows the translation key instead of the words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #421
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'legal.privacy_s5_direct_v2', 'Your browser also contacts some companies directly, which gives them your IP address and details of your browser: jsDelivr and cdnjs (Cloudflare), which deliver design files for our pages; whoever hosts a picture or icon that a LinksPage owner has added to their page; Gravatar, only if we switch on its profile pictures; and, when a CAPTCHA check is switched on for a form, Cloudflare or Google.', 'Legal — Privacy Policy', 1);
