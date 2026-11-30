-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — UNDO of migration 021: LinksPage features and plan values (#340)
-- =============================================================================
-- WHAT CANNOT BE RESTORED. Values somebody has changed, dated values, custom
-- plans, organisation overrides and edited or used features are all KEPT. An
-- unchanged row is removed even if a fresh install, not this migration,
-- created it. Removing these rows takes the LinksPage extras away from every
-- organisation at once.
--
-- THE REAL UNDO IS THE BACKUP taken just before the migration was run. Use
-- this file only as docs/DEPLOYMENT.md describes ("Undoing a migration"),
-- never on a live database without the owner's approval.
--
-- WHAT THIS FILE DOES. Removes only the unchanged plan values for the
-- thirteen LinksPage features, then the eleven new features that are unedited
-- and used by nothing. Running migration 021 again puts them back.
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
DROP PROCEDURE IF EXISTS `sp_migration_undo_021`//

-- Create the helper.
CREATE PROCEDURE `sp_migration_undo_021`()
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
                (`f`.`featureSlug` = 'linkspage.hide_branding' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.hide_branding' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.seo' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.seo' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.click_tracking' AND `t`.`tierID` IN ('free', 'basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.scheduled_links' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.scheduled_links' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.password_protect' AND `t`.`tierID` IN ('premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.password_protect' AND `t`.`tierID` IN ('free', 'basic') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.image_upload' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.image_upload' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.verified_badge' AND `t`.`tierID` IN ('premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.verified_badge' AND `t`.`tierID` IN ('free', 'basic') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.lead_capture' AND `t`.`tierID` IN ('premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.lead_capture' AND `t`.`tierID` IN ('free', 'basic') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.tracking_pixels' AND `t`.`tierID` IN ('premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.tracking_pixels' AND `t`.`tierID` IN ('free', 'basic') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.embeds' AND `t`.`tierID` IN ('premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.embeds' AND `t`.`tierID` IN ('free', 'basic') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.all_templates' AND `t`.`tierID` IN ('free', 'basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.agegate' AND `t`.`tierID` IN ('free', 'basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.custom_domain' AND `t`.`tierID` IN ('basic', 'premium', 'enterprise') AND `t`.`valueBoolean` <=> 1 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.custom_domain' AND `t`.`tierID` IN ('free') AND `t`.`valueBoolean` <=> 0 AND `t`.`valueInt` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.analytics_retention_days' AND `t`.`tierID` = 'free' AND `t`.`valueInt` <=> 30 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.analytics_retention_days' AND `t`.`tierID` = 'basic' AND `t`.`valueInt` <=> 90 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.analytics_retention_days' AND `t`.`tierID` = 'premium' AND `t`.`valueInt` <=> 365 AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 0)
             OR (`f`.`featureSlug` = 'linkspage.analytics_retention_days' AND `t`.`tierID` = 'enterprise' AND `t`.`valueInt` <=> NULL AND `t`.`valueBoolean` IS NULL AND `t`.`isUnlimited` = 1)
              );
        -- Remember how many plan values went.
        SET @g2ml_undo_rows = ROW_COUNT();
        -- Remove the new features only if unedited and used by nothing.
        DELETE FROM `tblFeatures`
        WHERE `featureSlug` IN ('linkspage.hide_branding', 'linkspage.seo', 'linkspage.click_tracking', 'linkspage.scheduled_links', 'linkspage.password_protect', 'linkspage.image_upload', 'linkspage.verified_badge', 'linkspage.lead_capture', 'linkspage.tracking_pixels', 'linkspage.embeds', 'linkspage.analytics_retention_days')
          AND `updatedAt` <=> `createdAt`
          AND NOT EXISTS (SELECT 1 FROM `tblTierFeatures` AS `r` WHERE `r`.`featureUID` = `tblFeatures`.`featureUID`)
          AND NOT EXISTS (SELECT 1 FROM `tblOrgFeatureOverrides` AS `r` WHERE `r`.`featureUID` = `tblFeatures`.`featureUID`)
          AND NOT EXISTS (SELECT 1 FROM `tblPricePlans` AS `r` WHERE `r`.`meteredFeatureUID` = `tblFeatures`.`featureUID`)
          AND NOT EXISTS (SELECT 1 FROM `tblUsageCounters` AS `r` WHERE `r`.`featureUID` = `tblFeatures`.`featureUID`)
          AND NOT EXISTS (SELECT 1 FROM `tblUsageCredits` AS `r` WHERE `r`.`featureUID` = `tblFeatures`.`featureUID`)
          AND NOT EXISTS (SELECT 1 FROM `tblUsageEvents` AS `r` WHERE `r`.`featureUID` = `tblFeatures`.`featureUID`);
        -- Say what went and that changed rows stayed.
        SET @g2ml_undo_result = CONCAT('Undone: ', @g2ml_undo_rows, ' unchanged plan values and ', ROW_COUNT(), ' unused features were removed. Anything changed or in use was kept.');
    END IF;
    -- Reached only when every statement above worked: report the answer.
    SET @g2ml_undo_outcome = @g2ml_undo_result;
END//

-- Back to the normal end of statement.
DELIMITER ;

-- Run the helper.
CALL `sp_migration_undo_021`();

-- Remove the helper.
DROP PROCEDURE IF EXISTS `sp_migration_undo_021`;

-- Print what happened.
SELECT 'Undo 021' AS `report`, DATABASE() AS `database`, @g2ml_undo_outcome AS `outcome`;
