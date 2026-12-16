-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: when the session cookie is set (#369, D-159)
-- =============================================================================
-- The main site (go2my.link) used to start a session, and send the session
-- cookie, on every page. It now does so only when a page has a form, when a
-- person signs in, or when a language or display choice has to be held without
-- optional cookies. The cookie list in the Cookie Policy says when the cookie is
-- set, so its sentence changes. The old rows are left in place and are unused:
-- a row of the same name that is already in a database would otherwise win over
-- the new wording. NEW LEGAL WORDING: needs legal review (D-014).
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
-- @since      #369
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'legal.storage_session_condition_v2', 'On go2my.link: only when a page has a form, when you sign in, or when you choose a language or a display setting while optional cookies are not allowed. On our other sites (g2my.link and lnks.page) and on the dashboard: whenever they handle a page or request, including opening a short link or a LinksPage. The cookie choice does not switch it off.', 'Legal — shared', 1),
('en-GB', 'legal.storage_session_purpose_v2', 'Holds a random number that links your browser to information kept on our server: your sign-in, security tokens for forms, your language, and a display choice (one made while optional cookies are not allowed, your account''s saved choice while you are signed in, or the one carried on after you sign out).', 'Legal — shared', 1);
