-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the Display settings page (#354, D-077)
-- =============================================================================
-- The words of the Display settings page, its link in the menu and on the
-- profile, and four corrected sentences about cookies and local storage in the
-- legal pages (new legal wording, needs the owner's review). The old rows are
-- left in place and are unused.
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
-- @since      #354
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'display.title', 'Display settings', 'Display settings', 1),
('en-GB', 'display.description', 'Choose light or dark colours, contrast, colour-blind friendly colours and how much the pages move.', 'Display settings', 1),
('en-GB', 'display.heading', 'Display settings', 'Display settings', 1),
('en-GB', 'display.kept_account', 'Your choice is saved to your account and used wherever you are signed in to Go2My.Link.', 'Display settings', 1),
('en-GB', 'display.kept_cookie', 'Your choice is kept in a cookie in this browser for a year.', 'Display settings', 1),
('en-GB', 'display.kept_session', 'Your choice is kept until you close your browser. If you accept optional cookies, it is kept for a year.', 'Display settings', 1),
('en-GB', 'display.saved_account', 'Saved to your account.', 'Display settings', 1),
('en-GB', 'display.saved_cookie', 'Saved in this browser for a year.', 'Display settings', 1),
('en-GB', 'display.saved_session', 'Saved until you close your browser.', 'Display settings', 1),
('en-GB', 'display.save_failed_account', 'Your choice was not saved to your account. It applies in this browser only. Please try again later.', 'Display settings', 1),
('en-GB', 'display.save_failed_kept', 'Your choice was not saved. The choice already saved on your account still applies. Please try again later.', 'Display settings', 1),
('en-GB', 'display.save_expired', 'This page had been open too long, so nothing was saved. Please press Save again.', 'Display settings', 1),
('en-GB', 'display.scheme', 'Colour scheme', 'Display settings', 1),
('en-GB', 'display.scheme_auto', 'Same as my device', 'Display settings', 1),
('en-GB', 'display.scheme_light', 'Light', 'Display settings', 1),
('en-GB', 'display.scheme_dark', 'Dark', 'Display settings', 1),
('en-GB', 'display.contrast', 'Contrast', 'Display settings', 1),
('en-GB', 'display.contrast_auto', 'Same as my device', 'Display settings', 1),
('en-GB', 'display.contrast_more', 'High contrast', 'Display settings', 1),
('en-GB', 'display.colours', 'Colours', 'Display settings', 1),
('en-GB', 'display.colours_standard', 'Standard', 'Display settings', 1),
('en-GB', 'display.colours_cvd', 'Colour-blind friendly', 'Display settings', 1),
('en-GB', 'display.motion', 'Movement', 'Display settings', 1),
('en-GB', 'display.motion_auto', 'Same as my device', 'Display settings', 1),
('en-GB', 'display.motion_reduce', 'Reduce movement', 'Display settings', 1),
('en-GB', 'display.save', 'Save', 'Display settings', 1),
('en-GB', 'nav.display', 'Display settings', 'Main navigation', 1),
('en-GB', 'nav.display_short', 'Display', 'Main navigation', 1),
('en-GB', 'profile.display_heading', 'Display settings', 'Profile', 1),
('en-GB', 'profile.display_text', 'Choose light or dark colours, contrast, colour-blind friendly colours and how much the pages move.', 'Profile', 1),
('en-GB', 'profile.display_button', 'Change', 'Profile', 1),
('en-GB', 'legal.cookies_s1_p2_v2', 'This site does not store anything in your browser''s local storage. If an earlier version saved your theme there, it is deleted on a later visit.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_theme_purpose_v2', 'Remembers your display choice (colour scheme, contrast, colours and movement) for a year. It is set only if you accept optional cookies. If you refuse, the choice is kept on our server until you close your browser. If you are signed in and save it on the Display settings page, it is also kept on your account. After you sign out, your choice is also kept on our server until you close your browser.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.privacy_s2_cookies_desc_v2', 'We use cookies to provide essential functionality. This includes session management, your display choice (such as dark or light mode) and CSRF protection tokens. We do not store anything in your browser''s local storage. For full details, see our', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s11_theme_desc_v2', 'Remembers your display choice for a year, only if you accept optional cookies. Otherwise, and after you sign out, it is kept on our server until you close your browser', 'Legal — Privacy Policy', 1);
