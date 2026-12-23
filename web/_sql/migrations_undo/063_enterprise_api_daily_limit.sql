-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 063: Enterprise API requests a day (D-169)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing is lost. A number somebody has chosen since
-- is KEPT. A 75,000 that came from a fresh install, or was typed by hand in the
-- fixed column, cannot be told apart from the migration's and is removed too.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Only while BOTH places still hold 75,000 untouched: makes
-- Enterprise unlimited again in both (the limiter then uses
-- api.default_daily_limit). Puts the old description back only while it holds
-- the new words.
--
-- HOW TO RUN IT. Select the Go2My.Link database first: this file names no
-- database and works on the selected one. It is safe to run twice. Read the
-- "outcome" line it prints.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      D-169
-- =============================================================================

-- The line printed at the end, until the helper finishes.
SET @g2ml_undo_outcome = 'NOT COMPLETED: a statement failed or the run stopped. Part of the undo may have been done.';

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_undo_063`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_063`()
BEGIN
    -- Becomes 1 when somebody has chosen the Enterprise number.
    DECLARE chosen INT DEFAULT 0;
    -- Whether the pricing tables are there.
    DECLARE priced INT DEFAULT 0;

    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: the number was not changed.';

    -- Look for the pricing tables.
    SELECT COUNT(*) INTO priced FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures';

    -- A fixed column number that is not the migration's.
    SELECT COUNT(*) INTO chosen FROM `tblSubscriptionTiers`
    WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` IS NOT NULL AND `maxAPIRequestsPerDay` <> 75000;

    -- Or a plan value row that is neither the migration's nor already undone.
    IF chosen = 0 AND priced = 1 THEN
        -- Count such rows.
        SELECT COUNT(*) INTO chosen FROM `tblTierFeatures` AS `t`
        INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
        WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day'
          AND NOT (
                `t`.`updatedAt` <=> `t`.`createdAt`
            AND `t`.`effectiveFrom` IS NULL AND `t`.`effectiveUntil` IS NULL
            AND `t`.`valueBoolean` IS NULL AND `t`.`valueString` IS NULL AND `t`.`valueJSON` IS NULL
            AND ((`t`.`isUnlimited` = 1 AND `t`.`valueInt` IS NULL) OR (`t`.`isUnlimited` = 0 AND `t`.`valueInt` <=> 75000))
          );
    END IF;

    -- A chosen number is kept.
    IF chosen > 0 THEN
        -- Say so.
        SET @g2ml_undo_result = 'Kept: somebody has chosen the Enterprise number since, so it was not changed.';
    ELSE
        -- The fixed column.
        UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = NULL
        WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` = 75000;

        -- Say what happened, if the column changed.
        IF ROW_COUNT() > 0 THEN
            -- The number went.
            SET @g2ml_undo_result = 'Undone: Enterprise has no daily limit of its own again.';
        END IF;

        -- The plan value row, its change time kept.
        IF priced = 1 THEN
            -- The number becomes unlimited.
            UPDATE `tblTierFeatures` AS `t`
            INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
            SET `t`.`valueInt` = NULL, `t`.`isUnlimited` = 1, `t`.`updatedAt` = `t`.`updatedAt`
            WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day' AND `t`.`valueInt` = 75000;
        END IF;
    END IF;

    -- The old description, only while it holds the new words.
    UPDATE `tblSubscriptionTiers`
    SET `tierDescription` = 'Unlimited everything with dedicated support. For large organisations.'
    WHERE `tierID` = 'enterprise' AND BINARY `tierDescription` = BINARY 'Unlimited links, domains and pages with dedicated support. For large organisations.';

    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_063`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_063`;

-- Print what happened.
SELECT 'Undo 063' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
