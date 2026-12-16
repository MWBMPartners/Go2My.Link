-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: help wording about the /info lookup on older databases (#315)
-- =============================================================================
-- Two sentences in the Short Links help guide said the /info lookup only finds
-- links made from the homepage without signing in. That is not true: the lookup
-- finds any link on g2my.link, and any link on a verified, switched-on short
-- domain, whoever made it. Seed 022 now holds the true wording, but seed 022
-- never changes a row that already exists, so a database set up before the
-- correction still holds the old sentences. This file corrects exactly those
-- two places, so an existing database ends up the same as a fresh install:
--
--   1. help.short_links.s8_p3   (the paragraph under "Checking where a link goes").
--   2. help.short_links.s9_item8 (the item in "Things that can go wrong").
--
-- Each statement matches only the exact old sentence, so wording someone changed
-- by hand is kept. Safe to run more than once: after the first run nothing
-- matches, so a second run changes nothing. Works on MySQL and MariaDB.
--
-- Dependencies: seed 022.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #315
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- 1. The paragraph: replace only when it is exactly the old sentence.
UPDATE `tblTranslations`
SET `translationValue` = 'The lookup finds any link on g2my.link, whoever made it and whether or not they were signed in. It also finds a link on a short domain that belongs to an organisation, once that domain is verified and switched on. A link that staff have switched off is still found, but its destination is not shown.'
WHERE `localeCode` = 'en-GB'
  AND `translationKey` = 'help.short_links.s8_p3'
  AND BINARY `translationValue` = BINARY 'This lookup currently only finds links made from the Go2My.Link homepage without signing in. A link you created in your own signed-in dashboard does not currently appear in this lookup.';

-- 2. The list item: replace only when it is exactly the old sentence.
UPDATE `tblTranslations`
SET `translationValue` = '<strong>The /info lookup says it cannot find a link</strong> — check that the whole short address, or its code, was copied without a typo. For a link on a short domain of an organisation, paste the whole address, not just the code; such a link is only found when that domain is verified and switched on.'
WHERE `localeCode` = 'en-GB'
  AND `translationKey` = 'help.short_links.s9_item8'
  AND BINARY `translationValue` = BINARY '<strong>A link you made while signed in does not show up on the /info lookup page</strong> — this is expected for now (see Checking where a link goes above); it does not mean the link is broken.';
