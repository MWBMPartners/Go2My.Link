-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: sign-out failures and cancelled organisation links (#351)
-- =============================================================================
-- Words shown when other sessions cannot be signed out, and what the breach
-- screen says about e-mailed organisation-choice links.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too; without it those places show key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #351
-- =============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'auth.error_sessions_not_ended', 'Your password has not changed, because we could not sign out your other sessions. Please try again. If it keeps happening, contact us.', 'Password forms', 1),
('en-GB', 'errors.sessions_revoke_all', 'Your other devices were not signed out. Please try again. If it keeps happening, contact us.', 'Sessions page', 1),
('en-GB', 'breach.failed_org_links_what', 'Cancelling e-mailed organisation-choice links FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_org_links_exposed', 'Some or all of those links, which need no sign-in, may still work.', 'Breach response page', 1),
('en-GB', 'breach.failed_org_links_todo', 'Ask whoever runs the database to check the error log and to run these two statements in order, the second only if the first worked. First: UPDATE `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` SET `r`.`orgChoiceTokenHash` = NULL, `r`.`orgChoiceSendFailedAt` = NULL WHERE `r`.`orgChoiceTokenHash` IS NOT NULL AND `r`.`requestType` = ''deletion'' AND `r`.`status` = ''pending'' AND `u`.`email` NOT LIKE ''%@anonymised.go2my.link'' ; Second: UPDATE `tblDataDeletionRequests` SET `orgChoiceTokenHash` = NULL WHERE `orgChoiceTokenHash` IS NOT NULL', 'Breach response page', 1),
('en-GB', 'breach.result_org_links', 'Organisation-choice links cancelled. To be sent again when that erasure is next tried: {resend}. Cannot be sent again, so the details are removed when the waiting time ends: {lapsing}.', 'Breach response page', 1),
('en-GB', 'breach.warning_org_links', 'Cancel ALL e-mailed organisation-choice links: those for accounts not yet erased are sent again; for erased accounts they cannot be, so the details are removed when the waiting time ends.', 'Breach response page', 1);
