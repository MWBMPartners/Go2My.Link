-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 047: what happens to an organisation when its only
-- member is erased (#247)
-- =============================================================================
-- Adds eight things:
--
--   tblDataDeletionRequests.orgChoice — the person's answer, 'remove' or
--     'keep', about the details (name, description, notes, web addresses,
--     custom domains) of an organisation they are the only member of (owner
--     decision D-031). NULL means not answered yet.
--   tblDataDeletionRequests.orgChoiceTokenHash and .orgChoiceDeadline — when
--     the person was never asked (they became the only member after asking to
--     be erased, or asked before this question existed), their account is
--     erased on time and they are e-mailed a one-off link to answer (D-040).
--     Only the SHA-256 of that link's token and the deadline are stored, never
--     the e-mail address. No answer by the deadline counts as 'remove'.
--   tblDataDeletionRequests.orgChoiceSendFailedAt — when that e-mail first
--     failed to send. It is retried for gdpr.org_choice_send_retry_days
--     (default 7); then the account is erased anyway and the question counts
--     as unanswered (D-047).
--   tblDataDeletionRequests.lastAttemptAt — when an erasure last failed, so
--     the scheduled job tries the others first and a stuck request can never
--     fill its batch.
--   tblOrgShortDomains.blockedAt — a custom short web address removed with its
--     organisation is kept only as a blocked entry, so a visit to it answers
--     "not found" and nobody else can claim it (D-039).
--   tblOrganisations.removedAt — set only when an organisation's details are
--     removed this way, so the scheduled job that finishes a removed
--     organisation (switching its links and itself off, blocking its web
--     addresses) finds it by this marker, never by its name (D-041).
--   tblShortURLs.keptByDeletionRequestUID — the deletion request whose person
--     chose to keep the link working. When that person's organisation is
--     removed, only links they kept stay on; every other link of the
--     organisation, including links left by members erased earlier, is
--     switched off, never deleted (D-041).
--
-- Requests that are already waiting get NULL in all three request columns, so
-- at erasure their person is asked by e-mail if the question applies.
--
-- tblShortURLs is a large table, so run this at a quiet time.
--
-- ⚠️  RUN THIS BEFORE UPLOADING THE #247 CODE. The code reads and writes these
--     columns; without them the Delete Account page cannot record requests and
--     the scheduled erasure job cannot run.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the columns are already part of the
--     base schema (web/_sql/schema/034_legal_compliance.sql,
--     012_core_organisations.sql and 020_shorturls_categories_tags.sql).
--
-- IDEMPOTENT BY DESIGN (mirrors migration 045): checks information_schema
-- first and only adds what is absent, via a throwaway stored procedure that
-- drops itself afterwards. Safe to re-run any number of times. Works on MySQL
-- 8.4 and MariaDB 11.4.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @version    1.0.0
-- @since      v1.2.0 — Phase 8 (#247)
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_047_deletion_org_choice`//

CREATE PROCEDURE `sp_migration_047_deletion_org_choice`()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoice'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoice` ENUM('remove', 'keep') DEFAULT NULL
                COMMENT 'Deletion requests only (#247, D-031, D-040): whether the details of an organisation the person was the only member of are removed or kept. NULL = not answered (yet)'
                AFTER `linkChoice`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceTokenHash'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceTokenHash` CHAR(64) DEFAULT NULL
                COMMENT 'D-040: SHA-256 of the one-off link e-mailed at erasure to ask about the organisation. Set only while the answer is awaited; the e-mail address is never stored'
                AFTER `orgChoice`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceDeadline'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceDeadline` DATETIME DEFAULT NULL
                COMMENT 'D-040: UTC time after which an unanswered organisation question counts as remove (gdpr.org_choice_wait_days)'
                AFTER `orgChoiceTokenHash`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'orgChoiceSendFailedAt'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceSendFailedAt` DATETIME DEFAULT NULL
                COMMENT 'D-047: when the organisation question e-mail first failed to send. After gdpr.org_choice_send_retry_days the account is erased anyway and the question counts as unanswered'
                AFTER `orgChoiceDeadline`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `COLUMN_NAME` = 'lastAttemptAt'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `lastAttemptAt` DATETIME DEFAULT NULL
                COMMENT 'When the erasure was last tried and did not complete. The scheduled job takes requests never tried first, then the longest-waiting, so a request that keeps failing never blocks the others'
                AFTER `orgChoiceSendFailedAt`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`STATISTICS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblDataDeletionRequests' AND `INDEX_NAME` = 'IDX_deletion_org_choice_token'
    ) THEN
        ALTER TABLE `tblDataDeletionRequests`
            ADD INDEX `IDX_deletion_org_choice_token` (`orgChoiceTokenHash`);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgShortDomains' AND `COLUMN_NAME` = 'blockedAt'
    ) THEN
        ALTER TABLE `tblOrgShortDomains`
            ADD COLUMN `blockedAt` DATETIME DEFAULT NULL
                COMMENT 'D-039 (#247): when this address was removed with its organisation. A blocked row is kept only so the address answers "not found" and nobody else can claim it; it can never be verified, switched on or deleted through the dashboard'
                AFTER `linksPageUID`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrganisations' AND `COLUMN_NAME` = 'removedAt'
    ) THEN
        ALTER TABLE `tblOrganisations`
            ADD COLUMN `removedAt` DATETIME DEFAULT NULL
                COMMENT 'D-031/D-041 (#247): when this organisation''s details were removed because its only member was erased. Set only by that removal (g2ml_removeOrganisationDetails()); the scheduled job finishes removed organisations by this column, never by their name'
                AFTER `orgNotes`;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM `information_schema`.`COLUMNS`
        WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblShortURLs' AND `COLUMN_NAME` = 'keptByDeletionRequestUID'
    ) THEN
        ALTER TABLE `tblShortURLs`
            ADD COLUMN `keptByDeletionRequestUID` BIGINT UNSIGNED DEFAULT NULL
                COMMENT 'D-041 (#247): the deletion request whose person chose to keep this link working (30 days, 90 days, 1 year or for ever). When that person''s organisation is removed, only links kept by the remover stay on; every other link of the organisation is switched off'
                AFTER `qrCodeLinkedAt`;
    END IF;
END//

DELIMITER ;

CALL `sp_migration_047_deletion_org_choice`();

DROP PROCEDURE IF EXISTS `sp_migration_047_deletion_org_choice`;
