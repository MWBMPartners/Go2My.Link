-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 063: Enterprise gets 75,000 API requests a day (D-169)
-- =============================================================================
-- The Enterprise plan was seeded with no daily limit of its own (NULL), so the
-- limiter used the setting api.default_daily_limit (5,000), less than Premium's
-- 50,000. This file gives Enterprise 75,000, in both places the number is held:
-- tblSubscriptionTiers.maxAPIRequestsPerDay and the plan's
-- api.requests_per_day row in tblTierFeatures (which the view
-- vwSubscriptionTierEntitlements reads). It also changes the plan's description,
-- which promised "Unlimited everything", only while it holds the seeded words.
--
-- A CHOSEN NUMBER IS KEPT. If either place holds something other than the seeded
-- value (or what this file writes), NEITHER number is changed, so the two do not
-- come to disagree. A plan value row that was edited, even back to unlimited,
-- or that has dates, counts as chosen. So does a fixed column that is empty
-- while the plan value already holds 75,000: somebody emptied it after this file
-- ran. Without the pricing tables (or a plan value row) that cannot be told from
-- the seeded state, and a second run would write 75,000 again.
-- To see what a database holds:
--   SELECT maxAPIRequestsPerDay FROM tblSubscriptionTiers WHERE tierID = 'enterprise';
--
-- FRESH INSTALLS DO NOT NEED THIS FILE (seed 001 has the number).
--
-- SAFE TO RUN AGAIN: a second run changes nothing, apart from the case above
-- with no plan value row. Works on MySQL 8.4 and
-- MariaDB 11.4. The site does not need to be closed.
--
-- UNDO: web/_sql/migrations_undo/063_enterprise_api_daily_limit.sql
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      D-169
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

-- Remove a helper left behind by a run that stopped.
DROP PROCEDURE IF EXISTS `sp_migration_063_enterprise_api`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_063_enterprise_api`()
BEGIN
    -- Becomes 1 when somebody has chosen the Enterprise number.
    DECLARE chosen INT DEFAULT 0;
    -- Whether the pricing tables (migration 020) are there.
    DECLARE priced INT DEFAULT 0;

    -- Look for them.
    SELECT COUNT(*) INTO priced FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures';

    -- A number in the fixed column that is not the one written here.
    SELECT COUNT(*) INTO chosen FROM `tblSubscriptionTiers`
    WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` IS NOT NULL AND `maxAPIRequestsPerDay` <> 75000;

    -- Or a plan value row that is neither as seeded nor as this file leaves it.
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

    -- Or an emptied fixed column beside a plan value that already holds 75,000.
    IF chosen = 0 AND priced = 1 THEN
        -- Count that pair.
        SELECT COUNT(*) INTO chosen FROM `tblSubscriptionTiers` AS `s`
        INNER JOIN `tblTierFeatures` AS `t` ON `t`.`tierID` = `s`.`tierID`
        INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
        WHERE `s`.`tierID` = 'enterprise' AND `s`.`maxAPIRequestsPerDay` IS NULL
          AND `f`.`featureSlug` = 'api.requests_per_day' AND `t`.`valueInt` <=> 75000;
    END IF;

    -- Only when nobody has chosen.
    IF chosen = 0 THEN
        -- The fixed column.
        UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = 75000
        WHERE `tierID` = 'enterprise' AND `maxAPIRequestsPerDay` IS NULL;

        -- The plan value row. Its change time is kept: nobody edited it by hand,
        -- and this file and the undo of migration 020 judge "edited" by it.
        IF priced = 1 THEN
            -- Unlimited becomes the number.
            UPDATE `tblTierFeatures` AS `t`
            INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
            SET `t`.`valueInt` = 75000, `t`.`isUnlimited` = 0, `t`.`updatedAt` = `t`.`updatedAt`
            WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day' AND `t`.`isUnlimited` = 1;
        END IF;
    END IF;

    -- The description, only while it holds the seeded words.
    UPDATE `tblSubscriptionTiers`
    SET `tierDescription` = 'Unlimited links, domains and pages with dedicated support. For large organisations.'
    WHERE `tierID` = 'enterprise' AND BINARY `tierDescription` = BINARY 'Unlimited everything with dedicated support. For large organisations.';
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_063_enterprise_api`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_063_enterprise_api`;
