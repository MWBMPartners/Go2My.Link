-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the help answer about display settings (#354)
-- =============================================================================
-- One question and its answer on the Help page.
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

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'help.home.qa_display_q', 'Can I have dark colours, more contrast or less movement?', 'Help page', 1),
('en-GB', 'help.home.qa_display_a', 'Yes. On go2my.link and in the dashboard, open Display settings. You can choose light or dark, high contrast, colour-blind friendly colours and less movement, with or without an account. Short-link pages on g2my.link and pages on lnks.page follow your device''s own settings instead. A person''s own LinksPage keeps the colours they chose, and follows only your device''s reduced movement and Windows high-contrast settings.', 'Help page', 1);
