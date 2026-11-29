-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: data export that could not be saved (en-GB)
-- ============================================================================
--
-- Issue #311: when the export file cannot be saved in full, the person is told
-- it is not ready, instead of being told it is.
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it the Export page shows the key name. It is INSERT IGNORE, so
-- re-running it is safe.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#311)
-- ============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'export.error_write', 'Your export file could not be saved, so it is not ready. Please try again. If this keeps happening, please contact us.', 'Data export page', 1);
