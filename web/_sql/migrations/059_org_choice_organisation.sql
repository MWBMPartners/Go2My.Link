-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Migration 059: which organisation an organisation answer is
-- about (#379, owner decisions D-113, D-115, D-116, D-119)
-- =============================================================================
-- A person who asks for their account to be erased while they are the only
-- member of an organisation is asked whether its details are removed or kept
-- (D-031, D-040). Before this migration nothing said WHICH organisation the
-- answer was about, so it was applied to whatever organisation the person was
-- in when the account was erased, even one they had moved to since and were
-- never asked about. Adds four columns to tblDataDeletionRequests and one to
-- tblOrganisations:
--
--   orgChoiceOrgHandle   the organisation that the answer in orgChoice, or the
--                        waiting e-mailed question, is about.
--   orgChoiceAskedAt     when the e-mailed question was asked (D-119).
--   orgChoiceAnsweredAt  when that answer was given.
--   orgChoiceLeftOrgs    a list (JSON text) of organisations the person has
--                        LEFT whose details they asked to remove, each with when
--                        they answered (D-113). Kept while they are asked about
--                        the organisation they are in now, and carried out at
--                        erasure only if nobody else has been in it since they
--                        answered (D-115). Never applied to any other
--                        organisation.
--   tblOrganisations.lastJoinedAt
--                        when somebody last joined the organisation through an
--                        invitation (stamped by acceptInvitation()), part of how
--                        D-115 is checked.
--
-- Rows already saved keep NULL here: nothing records which organisation they
-- were about. The code reads such a row the safest way: an old "keep" is kept
-- (keeping removes nothing); an old "remove" is not used and the person is
-- asked again by e-mail; an old question answered on its page is saved with
-- the organisation the page showed; one left to its deadline on an erased
-- account removes nothing, and the person is told to contact us if they want
-- it removed (D-114). See g2ml_orgChoiceAppliesTo() and
-- g2ml_orgChoiceSettle() in web/_functions/data_rights.php.
--
-- The code works without the columns: every answer is then read as an old one,
-- so no "remove" answer is carried out until this migration runs. So run it
-- with the upload. Apply seed 122_org_choice_organisation_words.sql with it.
--
-- ⚠️  FRESH INSTALLS DO NOT NEED THIS FILE: the columns are already part of the
--     base schema (web/_sql/schema/034_legal_compliance.sql and
--     012_core_organisations.sql).
--
-- IDEMPOTENT: checks information_schema first and adds each column only when it
-- is absent, through a throwaway stored procedure. Safe to run again. Works on
-- MySQL 8.4 and MariaDB 11.4.
--
-- @package    Go2My.Link
-- @subpackage Migrations
-- @since      #379
-- =============================================================================

USE `mwtools_Go2MyLink`;

DELIMITER //

DROP PROCEDURE IF EXISTS `sp_migration_059_add_org_choice_org`//

CREATE PROCEDURE `sp_migration_059_add_org_choice_org`()
BEGIN
    DECLARE v_exists INT DEFAULT 0;

    -- The organisation the answer or the question is about.
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblDataDeletionRequests'
       AND `COLUMN_NAME`  = 'orgChoiceOrgHandle';

    IF v_exists = 0 THEN

        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceOrgHandle` VARCHAR(50) DEFAULT NULL
                COMMENT 'Deletion requests only (#379): the organisation the answer in orgChoice, or the waiting e-mailed question, is about. NULL = not recorded (saved before migration 059)'
                AFTER `orgChoice`;

    END IF;

    -- When the question was asked (D-119).
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblDataDeletionRequests'
       AND `COLUMN_NAME`  = 'orgChoiceAskedAt';

    IF v_exists = 0 THEN

        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceAskedAt` DATETIME DEFAULT NULL
                COMMENT 'Deletion requests only (#379, D-119): when the e-mailed question in orgChoiceTokenHash or orgChoiceDeadline was asked. NULL = no question, or asked before migration 059'
                AFTER `orgChoiceOrgHandle`;

    END IF;

    -- When the answer was given (D-115).
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblDataDeletionRequests'
       AND `COLUMN_NAME`  = 'orgChoiceAnsweredAt';

    IF v_exists = 0 THEN

        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceAnsweredAt` DATETIME DEFAULT NULL
                COMMENT 'Deletion requests only (#379, D-115): when the answer in orgChoice was given. NULL = no answer, or saved before migration 059'
                AFTER `orgChoiceAskedAt`;

    END IF;

    -- Organisations the person left and asked to have removed (D-113).
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblDataDeletionRequests'
       AND `COLUMN_NAME`  = 'orgChoiceLeftOrgs';

    IF v_exists = 0 THEN

        ALTER TABLE `tblDataDeletionRequests`
            ADD COLUMN `orgChoiceLeftOrgs` TEXT DEFAULT NULL
                COMMENT 'Deletion requests only (#379, D-113, D-115): JSON list of organisations the person has left whose details they asked to remove, each with when they answered. Each is carried out at erasure only if nobody else has been in it since; never applied to another organisation'
                AFTER `orgChoiceAnsweredAt`;

    END IF;

    -- When somebody last joined the organisation (D-115).
    SELECT COUNT(*)
    INTO   v_exists
    FROM   `information_schema`.`COLUMNS`
    WHERE  `TABLE_SCHEMA` = DATABASE()
       AND `TABLE_NAME`   = 'tblOrganisations'
       AND `COLUMN_NAME`  = 'lastJoinedAt';

    IF v_exists = 0 THEN

        ALTER TABLE `tblOrganisations`
            ADD COLUMN `lastJoinedAt` DATETIME DEFAULT NULL
                COMMENT 'When somebody last joined this organisation through an invitation (#379, D-115). A "remove" answer given before this by a person who has since left is not carried out. NULL = nobody since migration 059'
                AFTER `removedAt`;

    END IF;
END//

DELIMITER ;

CALL `sp_migration_059_add_org_choice_org`();

DROP PROCEDURE IF EXISTS `sp_migration_059_add_org_choice_org`;
