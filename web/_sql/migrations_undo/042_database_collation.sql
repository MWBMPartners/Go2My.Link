-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 042: database collation (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. The collation the database had before the
-- migration is not recorded anywhere, so it cannot be put back. THIS FILE
-- CHANGES NOTHING. If the old one is known from the backup, an operator can
-- set it with ALTER DATABASE, then must import the two stored procedures
-- again; the site is known to fail with any collation other than
-- utf8mb4_unicode_ci (#196).
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Prints the current collation.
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

-- Print the current setting and say that nothing was changed.
SELECT 'Undo 042' AS `report`,
       DATABASE() AS `database`,
       'REFUSED: nothing was changed. The old collation is unknown; see the backup.' AS `outcome`,
       (SELECT `DEFAULT_COLLATION_NAME` FROM `information_schema`.`SCHEMATA`
        WHERE `SCHEMA_NAME` = DATABASE()) AS `currentCollation`;
