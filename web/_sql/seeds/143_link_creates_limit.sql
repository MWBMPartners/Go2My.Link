-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: links one API key may make in an hour (D-174)
-- =============================================================================
-- The one setting. A value somebody has chosen is kept: only a missing row is
-- added. Safe to run more than once.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      D-174
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('api.link_creates_per_hour', 'System', NULL,
 '1000', '1000', 'The most short links one API key may make in any hour. 0 switches the limit off. Any other number below 100 counts as 100, so that one full bulk call always fits.',
 'integer', 0, 1);
