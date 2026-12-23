-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 020: the pricing engine tables (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Any price plan, coupon, override, usage figure,
-- added or edited feature or plan value, or changed billing setting. THE SITE
-- CODE READS THESE TABLES: roll it back first. "Edited" is judged by each
-- row's change time, so a row replaced outright by hand within the same
-- second as it was made cannot be spotted.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Undo migrations 049 and 021 first. Then removes the
-- ten tables, the view and the nine billing settings only when nothing beyond
-- the migration's own untouched rows is present. Otherwise nothing is
-- changed.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_020`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_020`()
BEGIN
    -- The answer if there turns out to be nothing to do.
    SET @g2ml_undo_result = 'Nothing to undo: nothing was changed.';
    -- Only if the migration is in place.
    IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblFeatures') OR EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblPricePlans') OR EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures') THEN
        -- Count the rows that would lose information.
        SET @g2ml_undo_rows = 0;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblPricePlans') THEN
            -- Rows in tblPricePlans, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblPricePlans`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgFeatureOverrides') THEN
            -- Rows in tblOrgFeatureOverrides, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblOrgFeatureOverrides`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblCoupons') THEN
            -- Rows in tblCoupons, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblCoupons`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblCouponRedemptions') THEN
            -- Rows in tblCouponRedemptions, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblCouponRedemptions`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSubscriptionPlans') THEN
            -- Rows in tblSubscriptionPlans, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblSubscriptionPlans`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsageCounters') THEN
            -- Rows in tblUsageCounters, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblUsageCounters`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsageCredits') THEN
            -- Rows in tblUsageCredits, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblUsageCredits`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsageEvents') THEN
            -- Rows in tblUsageEvents, which the migration leaves empty.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblUsageEvents`);
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblFeatures') THEN
            -- Features added or edited since.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblFeatures`
            WHERE `featureSlug` NOT IN ('links.max', 'domains.custom_max', 'api.requests_per_day', 'linkspage.pages_max', 'redirects.advanced', 'analytics.enabled', 'qr.dynamic', 'api.access', 'support.priority', 'linkspage.custom_html', 'links.custom_alias', 'redirects.scheduled', 'redirects.device', 'redirects.geo', 'redirects.agegate', 'analytics.retention_days', 'analytics.export_csv', 'analytics.geo_country', 'api.bulk_endpoints', 'qr.scan_attribution', 'linkspage.all_templates', 'linkspage.custom_domain', 'linkspage.agegate', 'org.seats', 'clicks.tracked_per_month', 'qr.scans_per_month')
               OR NOT (`updatedAt` <=> `createdAt`));
        END IF;
        -- Only if the table is there.
        IF EXISTS (SELECT 1 FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures') THEN
            -- Plan values added or edited since.
            SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblTierFeatures` AS `t`
            INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID`
            WHERE `f`.`legacyColumn` IS NULL
               OR `t`.`effectiveFrom` IS NOT NULL
               OR `t`.`effectiveUntil` IS NOT NULL
               OR NOT (`t`.`updatedAt` <=> `t`.`createdAt`));
        END IF;
        -- Billing settings changed since.
        SET @g2ml_undo_rows = @g2ml_undo_rows + (SELECT COUNT(*) FROM `tblSettings`
        WHERE `settingID` IN ('billing.pricing_engine_enabled', 'billing.payg_enabled', 'billing.usage_metering_enabled', 'billing.usage_event_log_enabled', 'billing.usage_event_retention_days', 'billing.lifetime_plans_enabled', 'billing.coupon_stacking_enabled', 'billing.default_currency', 'billing.default_region')
          AND (`settingScope` <> 'System' OR NOT (`settingValue` <=> `settingDefault`)));
        -- Refuse when there is anything to lose; otherwise carry out the undo.
        IF @g2ml_undo_rows > 0 THEN
            -- Say why nothing was changed, with the number of rows in the way.
            SET @g2ml_undo_result = CONCAT('REFUSED: nothing was changed. ', @g2ml_undo_rows, ' rows were added or changed since the migration (undo 049 and 021 first if you have not). To go back, restore the backup taken before the migration.');
        ELSE
            -- Remove the view first.
            DROP VIEW IF EXISTS `vwSubscriptionTierEntitlements`;
            -- Remove the tables, those that point at others first. MariaDB can
            -- stop part way through this list. No information is lost then,
            -- because this line is only reached when the tables hold nothing
            -- beyond the migration's own untouched rows (checked above, with
            -- the site closed). Running the file again finishes the job.
            DROP TABLE IF EXISTS `tblUsageEvents`, `tblUsageCredits`, `tblUsageCounters`, `tblSubscriptionPlans`, `tblCouponRedemptions`, `tblCoupons`, `tblOrgFeatureOverrides`, `tblTierFeatures`, `tblPricePlans`, `tblFeatures`;
            -- Remove the unchanged billing settings.
            DELETE FROM `tblSettings`
            WHERE `settingScope` = 'System'
              AND `settingID` IN ('billing.pricing_engine_enabled', 'billing.payg_enabled', 'billing.usage_metering_enabled', 'billing.usage_event_log_enabled', 'billing.usage_event_retention_days', 'billing.lifetime_plans_enabled', 'billing.coupon_stacking_enabled', 'billing.default_currency', 'billing.default_region');
            -- Say what happened.
            SET @g2ml_undo_result = 'Undone: the pricing tables, view and billing settings were removed.';
        END IF;
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_020`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_020`;

-- Print what happened.
SELECT 'Undo 020' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
