-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the cookie choice made real (#345, D-061)
-- =============================================================================
-- The words the cookie banner uses to say how things stand when it is opened
-- again, or when the browser asks not to be tracked, and the dashboard's
-- consent page wording now that the choice belongs to one browser.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too; without it those pages show key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #345
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'cookie.current_allowed', 'At the moment, remembering your language and theme is allowed.', 'Cookie banner', 1),
('en-GB', 'cookie.current_refused', 'At the moment, remembering your language and theme is refused.', 'Cookie banner', 1),
('en-GB', 'cookie.current_signal', 'Your browser asks not to be tracked, so optional cookies stay off whatever you choose here.', 'Cookie banner', 1),
('en-GB', 'consent.intro_browser', 'Choose which types of cookies you allow in this browser. Other browsers and devices keep their own choice. Essential cookies are required for the site to function and cannot be disabled. A browser that asks not to be tracked keeps optional cookies off whatever you choose here.', 'Cookie consent preferences', 1),
('en-GB', 'consent.error_history', 'Your choice now applies in this browser, but we could not save all of it to your consent history. Please try again.', 'Cookie consent preferences', 1);
