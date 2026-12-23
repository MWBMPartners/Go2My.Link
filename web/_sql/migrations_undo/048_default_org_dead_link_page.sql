-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 048: dead link pages (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. The address the migration cleared
-- (https://go2my.link, with or without a slash) is not recorded, and an empty
-- value may always have been empty. THIS FILE CHANGES NOTHING; the owner
-- ruled the old behaviour out for this organisation (D-006).
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Prints the current value.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. Close the site while it runs. It is
-- safe to run twice. Read the "outcome" line it prints: REFUSED means nothing
-- was changed. NOT COMPLETED means a statement failed part way.
-- Tested on MySQL 8.4 and MariaDB 11.4 through the installer's SQL splitter
-- (the automatic tests) and with each server's own command-line program. Not
-- tested in phpMyAdmin.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #340
-- =============================================================================

-- Print the current value and say that nothing was changed.
SELECT 'Undo 048' AS `report`,
       DATABASE() AS `database`,
       'REFUSED: nothing was changed. The old address is unknown; see the backup.' AS `outcome`,
       (SELECT `orgFallbackURL` FROM `tblOrganisations`
        WHERE `orgHandle` = '[default]') AS `currentFallbackURL`;
