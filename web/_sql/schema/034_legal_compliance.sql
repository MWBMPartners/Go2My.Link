-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Legal & Compliance Tables
-- =============================================================================
-- GDPR/CCPA consent tracking and data deletion requests.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    0.2.0
-- @since      Phase 1
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- =============================================================================
-- Consent Records (GDPR/CCPA cookie and processing consent)
-- =============================================================================
CREATE TABLE IF NOT EXISTS `tblConsentRecords` (
    `consentUID`            BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,

    `userUID`               BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'FK to tblUsers.userUID (NULL for anonymous visitors)',

    `sessionID`             VARCHAR(255)        DEFAULT NULL
        COMMENT 'Session identifier (for anonymous consent tracking)',

    `consentType`           ENUM('essential', 'analytics', 'functional', 'marketing')
                            NOT NULL
        COMMENT 'Type of consent',

    `consentGiven`          TINYINT(1) UNSIGNED NOT NULL
        COMMENT '1 = consent given, 0 = consent refused',

    `consentMethod`         VARCHAR(50)         NOT NULL DEFAULT 'banner'
        COMMENT 'How consent was obtained (banner, settings, registration)',

    `ipAddress`             VARCHAR(45)         DEFAULT NULL
        COMMENT 'IP at time of consent (for audit)',

    `userAgent`             VARCHAR(500)        DEFAULT NULL
        COMMENT 'User agent at time of consent (for audit)',

    `jurisdiction`          VARCHAR(50)         DEFAULT NULL
        COMMENT 'Detected legal jurisdiction (EU, UK, US-CA, etc.)',

    `consentVersion`        VARCHAR(20)         NOT NULL DEFAULT '1.0'
        COMMENT 'Version of the consent policy agreed to',

    `createdAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP
        COMMENT 'When consent was given/refused',

    `expiresAt`             DATETIME            DEFAULT NULL
        COMMENT 'When this consent expires and needs renewal',

    PRIMARY KEY (`consentUID`),
    INDEX `IDX_consent_user` (`userUID`),
    INDEX `IDX_consent_session` (`sessionID`),
    INDEX `IDX_consent_type` (`consentType`),
    INDEX `IDX_consent_created` (`createdAt`),

    CONSTRAINT `FK_consent_user`
        FOREIGN KEY (`userUID`)
        REFERENCES `tblUsers` (`userUID`)
        ON UPDATE CASCADE
        ON DELETE CASCADE

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='GDPR/CCPA consent tracking for cookie and data processing consent';

-- =============================================================================
-- Data Deletion Requests (GDPR Article 17, CCPA right to delete)
-- =============================================================================
CREATE TABLE IF NOT EXISTS `tblDataDeletionRequests` (
    `requestUID`            BIGINT UNSIGNED     NOT NULL AUTO_INCREMENT,

    `userUID`               BIGINT UNSIGNED     NOT NULL
        COMMENT 'FK to tblUsers.userUID (requesting user)',

    `requestType`           ENUM('export', 'deletion', 'anonymisation')
                            NOT NULL DEFAULT 'deletion'
        COMMENT 'Type of data subject request',

    `status`                ENUM('pending', 'processing', 'completed', 'rejected')
                            NOT NULL DEFAULT 'pending',

    `requestReason`         TEXT                DEFAULT NULL
        COMMENT 'User-provided reason for the request',

    `linkChoice`            ENUM('off', '30_days', '90_days', '1_year', 'forever')
                            NOT NULL DEFAULT 'off'
        COMMENT 'Deletion requests only (#246): what happens to the person''s short links when the account is erased',

    `orgChoice`             ENUM('remove', 'keep') DEFAULT NULL
        COMMENT 'Deletion requests only (#247, D-031, D-040): whether the details of an organisation the person was the only member of are removed or kept. NULL = not answered (yet)',

    `orgChoiceOrgHandle`    VARCHAR(50)         DEFAULT NULL
        COMMENT 'Deletion requests only (#379): the organisation the answer in orgChoice, or the waiting e-mailed question, is about. NULL = not recorded (saved before migration 059)',

    `orgChoiceAskedAt`      DATETIME            DEFAULT NULL
        COMMENT 'Deletion requests only (#379, D-119): when the e-mailed question in orgChoiceTokenHash or orgChoiceDeadline was asked. NULL = no question, or asked before migration 059',

    `orgChoiceAnsweredAt`   DATETIME            DEFAULT NULL
        COMMENT 'Deletion requests only (#379, D-115): when the answer in orgChoice was given. NULL = no answer, or saved before migration 059',

    `orgChoiceLeftOrgs`     TEXT                DEFAULT NULL
        COMMENT 'Deletion requests only (#379, D-113, D-115): JSON list of organisations the person has left whose details they asked to remove, each with when they answered. Each is carried out at erasure only if nobody else has been in it since; never applied to another organisation',

    `orgChoiceTokenHash`    CHAR(64)            DEFAULT NULL
        COMMENT 'D-040: SHA-256 of the one-off link e-mailed at erasure to ask about the organisation. Set only while the answer is awaited; the e-mail address is never stored',

    `orgChoiceDeadline`     DATETIME            DEFAULT NULL
        COMMENT 'D-040: UTC time after which an unanswered organisation question counts as remove (gdpr.org_choice_wait_days)',

    `orgChoiceSendFailedAt` DATETIME            DEFAULT NULL
        COMMENT 'D-047: when the organisation question e-mail first failed to send. After gdpr.org_choice_send_retry_days the account is erased anyway and the question counts as unanswered',

    `lastAttemptAt`         DATETIME            DEFAULT NULL
        COMMENT 'When the erasure (for a download request: removing its expired file) was last tried and did not complete. The clean-up takes requests never tried first, then the longest-waiting, so a request that keeps failing never blocks the others',

    `adminNotes`            TEXT                DEFAULT NULL
        COMMENT 'Internal notes from admin processing',

    `processedByUserUID`    BIGINT UNSIGNED     DEFAULT NULL
        COMMENT 'Admin user who processed the request',

    `processedAt`           DATETIME            DEFAULT NULL
        COMMENT 'When the request was processed',

    `exportFilePath`        VARCHAR(500)        DEFAULT NULL
        COMMENT 'Path to export ZIP file (for export requests)',

    `exportExpiresAt`       DATETIME            DEFAULT NULL
        COMMENT 'When the export file expires and should be deleted',

    `createdAt`             DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updatedAt`             DATETIME            DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (`requestUID`),
    INDEX `IDX_deletion_user` (`userUID`),
    INDEX `IDX_deletion_status` (`status`),
    INDEX `IDX_deletion_created` (`createdAt`),
    INDEX `IDX_deletion_org_choice_token` (`orgChoiceTokenHash`),

    CONSTRAINT `FK_deletion_user`
        FOREIGN KEY (`userUID`)
        REFERENCES `tblUsers` (`userUID`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT,

    CONSTRAINT `FK_deletion_admin`
        FOREIGN KEY (`processedByUserUID`)
        REFERENCES `tblUsers` (`userUID`)
        ON UPDATE CASCADE
        ON DELETE SET NULL

) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci
  COMMENT='Data subject requests (GDPR deletion, export, anonymisation)';
