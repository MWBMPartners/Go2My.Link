-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 063: Enterprise API requests a day (D-169)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Nothing is lost. A number somebody has chosen since
-- is KEPT. A description the migration changed beside a number it kept stays
-- changed. A 75,000 that came from a fresh install, or was typed by hand in the
-- fixed column, cannot be told apart from the migration's and is removed too.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Acts only while BOTH places hold 75,000, the plan value
-- row untouched (on a database without the pricing tables, or without that row,
-- the fixed column alone). Then it makes Enterprise unlimited again in both (the
-- limiter then uses api.default_daily_limit) and puts the old description back
-- if the description still holds the new words. In every other case it changes
-- nothing, the description included, and says why.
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
    -- Whether the fixed column holds the number.
    DECLARE ours INT DEFAULT 0;
    -- Whether the fixed column is empty (already unlimited).
    DECLARE columnEmpty INT DEFAULT 0;
    -- Plan value rows that are not as the migration left them.
    DECLARE changedRows INT DEFAULT 0;
    -- Plan value rows that are not as seeded before it.
    DECLARE unseededRows INT DEFAULT 0;
    -- Whether the pricing tables are there.
    DECLARE priced INT DEFAULT 0;

    -- A statement that fails takes back every change made here, then reports its
    -- error, so a half-done undo cannot stop a second run from finishing.
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        -- Take the changes back.
        ROLLBACK;
        -- Pass the error on.
        RESIGNAL;
    END;

    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';

    -- Look for the pricing tables.
    SELECT COUNT(*) INTO priced FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures';

    -- What the fixed column holds.
    SELECT COUNT(*) INTO ours FROM `tblSubscriptionTiers` WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` = 75000;
    SELECT COUNT(*) INTO columnEmpty FROM `tblSubscriptionTiers` WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` IS NULL;

    -- What the plan value row holds.
    IF priced = 1 THEN
        -- Count rows that are edited, dated or hold anything but what is expected.
        SELECT
            COALESCE(SUM(NOT (`t`.`isUnlimited` = 0 AND `t`.`valueInt` <=> 75000 AND `t`.`updatedAt` <=> `t`.`createdAt` AND `t`.`effectiveFrom` IS NULL AND `t`.`effectiveUntil` IS NULL)), 0),
            COALESCE(SUM(NOT (`t`.`isUnlimited` = 1 AND `t`.`valueInt` IS NULL AND `t`.`updatedAt` <=> `t`.`createdAt` AND `t`.`effectiveFrom` IS NULL AND `t`.`effectiveUntil` IS NULL)), 0)
        INTO changedRows, unseededRows
        FROM `tblTierFeatures` AS `t`
        INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
        WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day';
    END IF;

    -- Both places hold the number.
    IF ours = 1 AND changedRows = 0 THEN
        -- All of the changes, or none of them.
        START TRANSACTION;

        -- The fixed column.
        UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = NULL WHERE `tierID` = 'enterprise';

        -- The plan value row, its change time kept.
        IF priced = 1 THEN
            -- The number becomes unlimited.
            UPDATE `tblTierFeatures` AS `t`
            INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
            SET `t`.`valueInt` = NULL, `t`.`isUnlimited` = 1, `t`.`updatedAt` = `t`.`updatedAt`
            WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day';
        END IF;

        -- The old description, only while it holds the new words.
        UPDATE `tblSubscriptionTiers`
        SET `tierDescription` = 'Unlimited everything with dedicated support. For large organisations.'
        WHERE `tierID` = 'enterprise' AND BINARY `tierDescription` = BINARY 'Unlimited links, domains and pages with dedicated support. For large organisations.';

        -- Keep all the changes.
        COMMIT;

        -- Say what happened.
        SET @g2ml_undo_result = 'Undone: Enterprise has no daily limit of its own again.';
    ELSEIF NOT (columnEmpty = 1 AND unseededRows = 0) THEN
        -- Anything else that is not already as before is somebody's choice.
        SET @g2ml_undo_result = 'Kept: nothing was changed, because the two places do not both hold 75,000 as the migration left them.';
    END IF;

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
