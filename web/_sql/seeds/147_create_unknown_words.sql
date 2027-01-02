-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words for a link that may or may not have been saved (#467)
-- =============================================================================
-- Two sentences the website's create forms show when the database connection is
-- lost while a link is being saved. Only missing rows are added, so a changed
-- wording is kept. Safe to run more than once. Without this file the forms show
-- the same English, built into the code, which cannot then be reworded or
-- translated.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #467
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'links.create_unknown', 'We could not confirm whether your link was saved. Check your list of links before you try again, so that you do not make a second one.', 'Create forms', 1),
('en-GB', 'links.create_unknown_visitor', 'We could not confirm whether your link was saved, so we have no short address to show you. You can try again. If the first one was saved, you will have made a second link.', 'Create forms', 1);
