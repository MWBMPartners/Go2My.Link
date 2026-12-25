-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: what the "urls:write" permission allows (#441)
-- =============================================================================
-- The API help page said a key with urls:write can create links and change
-- where they go. Since #441 the same permission can also change a link's start
-- and end dates and switch links off and on again, including for keys made
-- before. Seed 022 now holds the true wording, but seed 022 never changes a row
-- that already exists, so this file corrects that one row on an existing
-- database (help.api.s4_urls_write_desc).
--
-- It matches only the exact old sentence, so wording someone changed by hand is
-- kept. Safe to run more than once: after the first run nothing matches. Works
-- on MySQL and MariaDB.
--
-- Dependencies: seed 022.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #441
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- Replace only when it is exactly the old sentence.
UPDATE `tblTranslations`
SET `translationValue` = 'create new links and change existing ones: where they go, their title, tags and start and end dates, and switch them off and on again.'
WHERE `localeCode` = 'en-GB'
  AND `translationKey` = 'help.api.s4_urls_write_desc'
  AND BINARY `translationValue` = BINARY 'create new links and change the destination of existing ones.';
