-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: two clearer messages about signing out (#382)
-- =============================================================================
-- Words only, one row per sentence, in British English:
--
--   signout.refused_stale          The sign-out page, after a form it refused.
--                                  Replaces signout.refused (seed 124).
--   sessions.test_site_cannot_tell The signed-in devices page on a test site
--                                  whose database lacks migration 058.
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
-- @since      #382
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- The words, one row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'sessions.test_site_cannot_tell', 'This test site cannot yet tell its own sign-ins from those on the live site, because a database update (number 058) has not been applied. So it lists none and signs none out, and nothing was changed. To see or sign out your devices, use this page on the live site.', 'Sessions page', 1),
('en-GB', 'signout.refused_stale', 'You are still signed in. The page you used may have been open too long, or already used, so nothing was changed. Press the "Sign out" button below to sign out.', 'Sign-out page', 1);
