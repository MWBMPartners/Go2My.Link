-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the product name spelling "Lnks.Page" on older databases (#321)
-- =============================================================================
-- The spelling sweep (D-013, #321) changed the written name of the LinksPage
-- service to its capital-P form in seeds 004, 010 and 023 and in migration 021. Those files
-- never change a row that already exists, so a database set up before the
-- sweep still holds the old spelling in four places. This file corrects exactly
-- those places, so an existing database ends up the same as a fresh install:
--
--   1. The Copyright page sentence (key legal.copyright_s5_p2, from seed 010).
--   2. The name and the description of the feature linkspage.hide_branding
--      (from migration 021 and seed 023).
--   3. The "Powered by" footer line in the five system LinksPage
--      templates (from seed 004).
--
-- Each statement matches only the exact old text, so wording or a template
-- someone changed by hand keeps their change; only the old spelling inside it is
-- corrected, and only where it is exactly the old phrase. Web addresses are
-- not touched. Safe to run more than once: after the first run
-- nothing matches, so a second run changes nothing. Works on MySQL and MariaDB.
--
-- Dependencies: seeds 004, 010 and 023 (or migration 021).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #321
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- 1. The Copyright page sentence: change only the phrase that ends "does not imply".
UPDATE `tblTranslations`
SET `translationValue` = REPLACE(`translationValue`, 'or Lnks.page does not imply', 'or Lnks.Page does not imply')
WHERE `localeCode` = 'en-GB'
  AND `translationKey` = 'legal.copyright_s5_p2'
  AND BINARY `translationValue` LIKE BINARY '%or Lnks.page does not imply%';

-- 2a. The feature's name: only when it is exactly the old name.
UPDATE `tblFeatures`
SET `featureName` = 'Hide Lnks.Page branding'
WHERE `featureSlug` = 'linkspage.hide_branding'
  AND BINARY `featureName` = BINARY 'Hide Lnks.page branding';

-- 2b. The feature's description: only when it is exactly the old description.
UPDATE `tblFeatures`
SET `featureDescription` = 'Leaves the "Powered by Lnks.Page" line off the public LinksPage (LP-03).'
WHERE `featureSlug` = 'linkspage.hide_branding'
  AND BINARY `featureDescription` = BINARY 'Leaves the "Powered by Lnks.page" line off the public LinksPage (LP-03).';

-- 3. The footer line in the system templates: change only the exact old line.
UPDATE `tblLinksPageTemplates`
SET `templateHTML` = REPLACE(`templateHTML`, 'Powered by Lnks.page</a>', 'Powered by Lnks.Page</a>')
WHERE `isSystem` = 1
  AND BINARY `templateHTML` LIKE BINARY '%Powered by Lnks.page</a>%';
