-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 049: what statistics each plan shows (#259)
-- =============================================================================
-- Needed on every EXISTING database. The features 'analytics.retention_days'
-- (default 30 days) and 'analytics.geo_country' (default off) were registered
-- with no row for any plan. Now that the code reads them, a database without
-- these rows shows EVERY plan 30 days and no country figures.
--
-- Free 30 days, Basic 90, Premium 365, Enterprise unlimited (owner decision
-- D-025; #243 decision 38). Adds rows only. Safe to run more than once, and a
-- value an operator has changed is kept. Nothing is deleted.
--
-- REQUIRES migration 020 (the pricing tables) to have been run. Without those
-- tables there is no window at all. Fresh installs do not need this file (seed
-- 018 writes the same rows).
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      v1.0.0 (#259)
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT INTO `tblTierFeatures` (`tierID`, `featureUID`, `valueInt`, `isUnlimited`)
SELECT `t`.`tierID`, `f`.`featureUID`,
       CASE `t`.`tierID`
           WHEN 'free'       THEN 30
           WHEN 'basic'      THEN 90
           WHEN 'premium'    THEN 365
           ELSE NULL
       END,
       CASE `t`.`tierID`
           WHEN 'enterprise' THEN 1
           ELSE 0
       END
FROM   `tblSubscriptionTiers` AS `t`
INNER JOIN `tblFeatures` AS `f` ON `f`.`featureSlug` = 'analytics.retention_days'
WHERE  `t`.`tierID` IN ('free', 'basic', 'premium', 'enterprise')
ON DUPLICATE KEY UPDATE `tierFeatureUID` = `tblTierFeatures`.`tierFeatureUID`;

-- Country figures (owner decision D-046): not on Free; on the other shipped
-- plans. A plan with no row has none.
INSERT INTO `tblTierFeatures` (`tierID`, `featureUID`, `valueBoolean`)
SELECT `t`.`tierID`, `f`.`featureUID`,
       CASE `t`.`tierID`
           WHEN 'free' THEN 0
           ELSE 1
       END
FROM   `tblSubscriptionTiers` AS `t`
INNER JOIN `tblFeatures` AS `f` ON `f`.`featureSlug` = 'analytics.geo_country'
WHERE  `t`.`tierID` IN ('free', 'basic', 'premium', 'enterprise')
ON DUPLICATE KEY UPDATE `tierFeatureUID` = `tblTierFeatures`.`tierFeatureUID`;
