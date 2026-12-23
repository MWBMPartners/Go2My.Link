-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 049: what statistics each plan shows (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Values somebody has changed, dated values and
-- custom plans are KEPT. An unchanged row is removed even if a fresh install,
-- not this migration, created it. While the code that reads them is in place,
-- every plan without a row shows 30 days and no country figures.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes only the unchanged rows for the two statistics
-- features. Running migration 049 again puts them back.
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

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

-- The work is in a helper procedure so that each step can be checked first.
DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_049`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_049`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the pricing tables are there.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures') THEN
        -- Remove only the rows that still hold the value the migration gave them.
        DELETE `t`
        FROM `tblTierFeatures` AS `t`
        INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
        WHERE `t`.`updatedAt` <=> `t`.`createdAt`
          AND `t`.`effectiveFrom` IS NULL
          AND `t`.`effectiveUntil` IS NULL
          AND `t`.`valueString` IS NULL
          AND `t`.`valueJSON` IS NULL
          AND (
                (`f`.`featureSlug` = 'analytics.geo_country' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'analytics.geo_country' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'analytics.retention_days' AND `t`.`tierID` = 'free' AND `t`.`valueInt` <=> 30 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'analytics.retention_days' AND `t`.`tierID` = 'basic' AND `t`.`valueInt` <=> 90 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'analytics.retention_days' AND `t`.`tierID` = 'premium' AND `t`.`valueInt` <=> 365 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'analytics.retention_days' AND `t`.`tierID` = 'enterprise' AND `t`.`valueInt` <=> NULL AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 1)
              );
        -- Say how many went.
        SET @g2ml_undo_result = CONCAT('Undone: ', ROW_COUNT(), ' unchanged statistics values were removed. Changed ones, if any, were kept.');
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_049`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_049`;

-- Print what happened.
SELECT 'Undo 049' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
