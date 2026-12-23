-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the "upgrade steps are waiting" banner (#383, W9)
-- =============================================================================
-- The words of the dashboard banner shown to global administrators while
-- database upgrade steps are waiting.
--
-- No table change. INSERT IGNORE, so safe to run again. Without it the banner
-- shows the same words from the code.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #383
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'upgrade_notice.title', 'Database upgrade steps are waiting', 'Dashboard banner', 1),
('en-GB', 'upgrade_notice.body', 'Steps waiting: {count}. Some new features and words may be missing until they have run. Nothing runs by itself.', 'Dashboard banner', 1),
('en-GB', 'upgrade_notice.link', 'Open the setup wizard', 'Dashboard banner', 1);
