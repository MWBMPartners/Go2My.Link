-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the MaxMind credit on the Copyright page (#341)
-- =============================================================================
-- Adds the credit line for the GeoLite2 country data made by MaxMind, shown in
-- Section 5 of the Copyright page beside the Bootstrap and Font Awesome lines
-- (owner decision D-155). INSERT IGNORE: wording already chosen is kept.
--
-- No table change. An EXISTING database should have this file too; without it
-- the page shows the translation key in place of the credit.
--
-- Dependencies: web/_sql/schema/035_translations.sql + web/_sql/seeds/005_languages.sql
-- (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #341
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'legal.copyright_s5_maxmind', 'This product includes GeoLite2 data created by MaxMind, available from <a href="https://www.maxmind.com" rel="noopener">https://www.maxmind.com</a>. The code that reads the data is MaxMind''s own reader library, used under the Apache Licence 2.0.', 'Legal — Copyright', 1);
