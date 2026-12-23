-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- 🧪 TEST DATA ONLY — an invented copy in the shape of the old MWlink tables
--    as they were in the export of 2026-12-08 (plan: installer live import,
--    docs/plans/2026-12-08-installer-live-import-from-old-database.md, section 3)
-- =============================================================================
-- EVERYTHING IN THIS FILE IS MADE UP. No row, name, e-mail address, link, IP
-- address or key comes from the real old database. Every e-mail address uses
-- example.com or example.test, every link uses example.com or example.test,
-- and every IP address is in a range set aside for documentation
-- (198.51.100.x, 203.0.113.x). Keys and password-like values say "fixture".
--
-- THE SHAPE COPIES THE TABLE DEFINITIONS (not the data) of the 2026-12-08
-- export, so that the tests see what the real export looks like:
--   - all ten tables, with the same names, column names, column order, column
--     types, NULL / NOT NULL rules, default values, primary keys and unique
--     keys;
--   - every table is MyISAM with utf8mb4_unicode_ci;
--   - every date is TIMESTAMP (none is DATETIME), except the two licence dates
--     in tblLicenses, which the move never reads;
--   - tblActivityLog has NO primary key; its unique key is logUID;
--   - settingsScope is the enum '', '[Default]', 'System', 'Organisation',
--     'User';
--   - tblCustomerOrg.custOrgHandle may be NULL (the rows below include one).
-- Left out on purpose: the FULLTEXT indexes, the AUTO_INCREMENT counters, the
-- ROW_FORMAT options and the table and column COMMENT texts. None of them
-- changes what the move reads.
--
-- THE TWO NEW FACTS ABOUT THE OLD HISTORY (tblActivityLog) are in this shape:
-- toolVerBuildTime, logReqIPHex, logReqData and requestLastUpdate. The move
-- does not read them yet; work item L2 will copy them into logData.
--
-- HOW IT IS USED: tests/unit/legacy_data_move_test.php checks this file against
-- the column list web/_sql/dry_run.sql expects, and checks the shape rules
-- above. The database test (later work item L6) will load it into a
-- throwaway database with a made-up name. It has no USE line and creates no
-- database. The comments beside the rows say what each row is for.
-- =============================================================================

SET SESSION sql_mode = '';
SET NAMES utf8mb4;

CREATE TABLE `tblActivityLog` (
    `logUID`              bigint        NOT NULL,
    `logAction`           varchar(255)  DEFAULT NULL,
    `logStatus`           varchar(255)  DEFAULT NULL,
    `errorCode`           varchar(255)  DEFAULT NULL,
    `errorType`           varchar(255)  DEFAULT NULL,
    `errorDebug`          varchar(255)  DEFAULT NULL,
    `logUser`             varchar(255)  DEFAULT NULL,
    `logRequestDomain`    varchar(255)  DEFAULT NULL,
    `logRequestShortCode` varchar(255)  DEFAULT NULL,
    `logDestinationURL`   varchar(255)  DEFAULT NULL,
    `custAPIKey`          varchar(255)  NOT NULL,
    `toolID`              varchar(255)  NOT NULL,
    `toolVersion`         varchar(255)  DEFAULT NULL,
    `toolVerBuildTime`    timestamp     NULL DEFAULT NULL,
    `toolDevStatus`       varchar(255)  DEFAULT NULL,
    `logInitiatingMethod` varchar(255)  DEFAULT NULL,
    `logInitiatingURL`    varchar(255)  DEFAULT NULL,
    `logReqRefURL`        varchar(255)  DEFAULT NULL,
    `logReqUserAgent`     varchar(255)  DEFAULT NULL,
    `logReqIP`            varchar(255)  DEFAULT NULL,
    `logReqIPHex`         varchar(50)   DEFAULT NULL,
    `logLicenseID`        varchar(255)  DEFAULT NULL,
    `logReqData`          longtext,
    `activityStart`       timestamp     NULL DEFAULT CURRENT_TIMESTAMP,
    `requestLastUpdate`   timestamp     NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `activityUID` (`logUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblCategories` (
    `categoryUID`         bigint       NOT NULL AUTO_INCREMENT,
    `categoryID`          varchar(20)  NOT NULL,
    `custOrgHandle`       varchar(50)  NOT NULL,
    `categoryName`        varchar(200) NOT NULL,
    `categoryFallbackURL` varchar(255) DEFAULT NULL,
    `categoryDesc`        longtext,
    `custNotes`           longtext,
    `custDateCreated`     timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `custLastUpdated`     timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`categoryUID`),
    UNIQUE KEY `categoryID` (`categoryID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblCustomerAPIs` (
    `custAPIUID`           bigint       NOT NULL AUTO_INCREMENT,
    `custAPIKey`           varchar(200) DEFAULT NULL,
    `custUsername`         varchar(50)  NOT NULL,
    `custAPIAppPermissions` longtext,
    `custAPINotes`         longtext     NOT NULL,
    `custAPIDateCreated`   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `custAPILastUpdated`   timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`custAPIUID`),
    UNIQUE KEY `custUsername` (`custUsername`),
    UNIQUE KEY `custAPIKey` (`custAPIKey`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblCustomerOrg` (
    `custOrgUID`            bigint       NOT NULL AUTO_INCREMENT,
    `custOrgHandle`         varchar(50)  DEFAULT NULL,
    `custOrgName`           varchar(255) NOT NULL,
    `custOrgURL`            varchar(255) DEFAULT NULL,
    `custOrgDomain`         varchar(255) DEFAULT NULL,
    `custOrgShortURLDomain` varchar(255) DEFAULT NULL,
    `custOrgFallbackURL`    varchar(255) DEFAULT NULL,
    `custAdminUsername`     varchar(255) NOT NULL,
    `custOrgNotes`          longtext     NOT NULL,
    `custOrgDateCreated`    timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `custOrgLastUpdated`    timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`custOrgUID`),
    UNIQUE KEY `custOrgHandle` (`custOrgHandle`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblCustomers` (
    `custUID`          bigint       NOT NULL AUTO_INCREMENT,
    `custOrgHandle`    varchar(50)  NOT NULL,
    `custUsername`     varchar(50)  NOT NULL,
    `custFirstName`    varchar(256) NOT NULL,
    `custLastName`     varchar(256) NOT NULL,
    `custUserSalt`     varchar(256) DEFAULT NULL,
    `custUserPassHash` varchar(256) NOT NULL,
    `custContactEmail` varchar(255) NOT NULL,
    `custNotes`        longtext     NOT NULL,
    `custDateCreated`  timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `custLastUpdated`  timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`custUID`),
    UNIQUE KEY `custUsername` (`custUsername`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblLicenses` (
    `licenseUID`             bigint       NOT NULL AUTO_INCREMENT,
    `userUID`                bigint       NOT NULL DEFAULT '0',
    `licenseeFirstName`      char(255)    NOT NULL,
    `licenseeLastName`       char(255)    NOT NULL,
    `licenseeEmail`          char(255)    NOT NULL,
    `licenseKey`             char(25)     NOT NULL,
    `licenseTypeID`          varchar(255) DEFAULT 'Basic',
    `licenseStatus`          enum('Pending Payment','Pending Email Verification','Pending Admin Approval','Active','Expired','Suspended','Revoked') DEFAULT NULL,
    `licenseStart`           datetime     DEFAULT NULL,
    `licenseExpire`          datetime     DEFAULT NULL,
    `licenseExtraDeviceCount` bigint      DEFAULT '0',
    `MajVer`                 tinyint      DEFAULT NULL,
    `MinVer`                 tinyint      DEFAULT NULL,
    `Newsletter`             tinyint(1)   DEFAULT NULL,
    PRIMARY KEY (`licenseUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblQRCodes` (
    `qrcodeUID`        bigint       NOT NULL AUTO_INCREMENT,
    `qrcodeOrgID`      varchar(50)  NOT NULL DEFAULT '[default]',
    `qrcodeID`         varchar(20)  DEFAULT NULL,
    `qrcodeBase64`     longtext,
    `qrcodeURLSVG`     longtext,
    `qrcodeURLRaster`  longtext     NOT NULL,
    `qrcodeURLStartDate` timestamp  NULL DEFAULT NULL,
    `qrcodeURLEndDate` timestamp    NULL DEFAULT NULL,
    `qrcodeURLDateAdded` timestamp  NULL DEFAULT CURRENT_TIMESTAMP,
    `qrcodeURLLastUpdated` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`qrcodeUID`),
    UNIQUE KEY `urlUID_urlOrgID_urlID` (`qrcodeUID`,`qrcodeOrgID`,`qrcodeID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblSettings` (
    `settingsUID`         bigint       NOT NULL AUTO_INCREMENT,
    `settingsScope`       enum('','[Default]','System','Organisation','User') NOT NULL DEFAULT 'System',
    `settingsGroup`       varchar(20)  DEFAULT NULL,
    `settingsID`          varchar(50)  NOT NULL,
    `settingsValue`       varchar(255) NOT NULL,
    `settingsDateCreated` timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `settingsLastUpdated` timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`settingsUID`),
    UNIQUE KEY `settingsScope_settingsGroup_settingsID` (`settingsScope`,`settingsGroup`,`settingsID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblSettingsDictionary` (
    `settingsUID`          bigint       NOT NULL AUTO_INCREMENT,
    `settingsID`           varchar(50)  NOT NULL,
    `settingsValueDefault` varchar(255) DEFAULT NULL,
    `settingValuesAllowed` longtext,
    `settingsDesc`         longtext,
    `settingsDateCreated`  timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `settingsLastUpdated`  timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`settingsUID`),
    UNIQUE KEY `settingsID` (`settingsID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tblShortURLs` (
    `urlUID`              bigint       NOT NULL AUTO_INCREMENT,
    `urlOrgID`            varchar(50)  NOT NULL DEFAULT '[default]',
    `categoryID`          varchar(255) DEFAULT NULL,
    `urlID`               varchar(50)  DEFAULT NULL,
    `urlRedirAlias`       varchar(50)  DEFAULT NULL,
    `urlLong`             varchar(2000) DEFAULT NULL,
    `urlDescription`      varchar(256) DEFAULT NULL,
    `utmSource`           varchar(256) DEFAULT NULL,
    `utmMedium`           varchar(256) DEFAULT NULL,
    `utmCampaign`         varchar(256) DEFAULT NULL,
    `utmTerm`             varchar(256) DEFAULT NULL,
    `utmContent`          varchar(256) DEFAULT NULL,
    `urlReferer`          varchar(2000) DEFAULT NULL,
    `urlValidateRedirURL` tinyint(1)   DEFAULT '1',
    `allowLinksPage`      tinyint(1)   DEFAULT '0',
    `urlNotes`            longtext,
    `urlStartDate`        timestamp    NULL DEFAULT NULL,
    `urlEndDate`          timestamp    NULL DEFAULT NULL,
    `urlDateAdded`        timestamp    NULL DEFAULT CURRENT_TIMESTAMP,
    `urlLastUpdated`      timestamp    NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`urlUID`),
    UNIQUE KEY `urlUID_urlOrgID_urlID` (`urlUID`,`urlOrgID`,`urlID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- Activity history (tblActivityLog has no primary key, only the unique key on
-- logUID). Every value is invented.
-- -----------------------------------------------------------------------------
INSERT INTO `tblActivityLog`
    (`logUID`, `logAction`, `logStatus`, `errorCode`, `errorType`, `errorDebug`, `logUser`, `logRequestDomain`, `logRequestShortCode`, `logDestinationURL`, `custAPIKey`, `toolID`, `toolVersion`, `toolVerBuildTime`, `toolDevStatus`, `logInitiatingMethod`, `logInitiatingURL`, `logReqRefURL`, `logReqUserAgent`, `logReqIP`, `logReqIPHex`, `logLicenseID`, `logReqData`, `activityStart`, `requestLastUpdate`)
VALUES
    -- an ordinary redirect: every history column filled in
    (1, 'redirect', 'OK', '0', '', '', 'fx_acme_admin', 'go2my.example.test', 'fxdemo1', 'https://www.example.com/page-one', 'fixture-key-0001', 'fx-tool', '1.0.0', '2023-05-06 07:08:09', 'Stable', 'GET', 'https://go2my.example.test/fxdemo1', 'https://referer.example.test/from', 'Fixture Browser/1.0', '198.51.100.7', '3325256711', 'fx-license-0001', 'Accept: text/html\nAccept-Language: en-GB', '2023-03-04 05:06:07', '2023-03-04 05:06:08'),
    -- an error row with a text error code (not a whole number)
    (2, 'redirect', 'Error', 'E-404', 'NotFound', 'Short code not found', 'fx_beta_only', 'g2my.example.test', 'fxmissing', NULL, 'fixture-key-0002', 'fx-tool', '1.0.0', NULL, 'Stable', 'GET', NULL, NULL, 'Fixture Browser/1.0', '203.0.113.9', '3405803785', 'fx-license-0002', NULL, '2023-03-05 06:07:08', '2023-03-05 06:07:08'),
    -- no IP address at all (NULL): the copy gives it a stand-in
    (3, 'redirect', 'OK', '0', '', '', '', 'go2my.example.test', 'fxdemo2', 'https://www.example.com/page-two', 'fixture-key-0001', 'fx-tool', '1.0.0', '2023-05-06 07:08:09', 'Stable', 'GET', NULL, NULL, NULL, NULL, NULL, '0', NULL, '2023-03-06 08:09:10', '2023-03-06 08:09:10'),
    -- an empty API key (the column may hold an empty string) and a zero date in the last-update column
    (4, 'api', 'OK', '0', '', '', 'fx_gamma_one', 'api.example.test', '', 'https://www.example.test/api-target', '', 'fx-tool', '1.0.0', '2023-05-06 07:08:09', 'Beta', 'POST', 'https://api.example.test/v1/urls', NULL, 'Fixture Client/2.0', '198.51.100.44', '3325256748', '', 'Line one\nLine two', '2023-03-07 09:10:11', '0000-00-00 00:00:00'),
    -- a row whose history columns are all empty
    (5, 'redirect', 'OK', '0', '', '', '', 'go2my.example.test', 'fxdemo3', 'https://www.example.org/page-three', 'fixture-key-0003', 'fx-tool', NULL, NULL, '', 'GET', '', '', '', '', NULL, '', NULL, '2023-03-08 10:11:12', NULL);

-- -----------------------------------------------------------------------------
-- Categories
-- -----------------------------------------------------------------------------
INSERT INTO `tblCategories`
    (`categoryID`, `custOrgHandle`, `categoryName`, `categoryFallbackURL`, `categoryDesc`, `custNotes`, `custDateCreated`, `custLastUpdated`)
VALUES
    ('fx-news',  'fx-acme', 'News Fixture',   'https://acme.example.test/fallback', 'Fixture category one', 'Invented note one', '2023-01-02 00:00:00', NULL),
    ('fx-misc',  'fx-beta', 'Misc Fixture',   NULL,                                'Fixture category two', '',                 '2023-01-03 00:00:00', '2023-01-04 00:00:00');

-- -----------------------------------------------------------------------------
-- Organisations. The third row has an EMPTY handle (NULL), which the check
-- before moving must refuse. The third row also has a zero date.
-- -----------------------------------------------------------------------------
INSERT INTO `tblCustomerOrg`
    (`custOrgHandle`, `custOrgName`, `custOrgURL`, `custOrgDomain`, `custOrgShortURLDomain`, `custOrgFallbackURL`, `custAdminUsername`, `custOrgNotes`, `custOrgDateCreated`, `custOrgLastUpdated`)
VALUES
    ('fx-acme', 'Acme Example (fixture)',    'https://acme.example.test', 'acme.example.test', 'acme.example.test', 'https://acme.example.test/missing', 'fx_acme_admin', 'Invented note', '2023-01-02 03:04:05', '2023-02-03 04:05:06'),
    ('fx-beta', 'Beta Example (fixture)',    '',                          '',                  '',                  '',                               '',              '',              '2023-01-03 00:00:00', NULL),
    (NULL,      'No Handle Example (fixture)', NULL,                       NULL,                NULL,                NULL,                             '',              '',              '0000-00-00 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Accounts. The salt and hash values are made-up text. The move must never
-- copy them (plan section 6).
-- -----------------------------------------------------------------------------
INSERT INTO `tblCustomers`
    (`custOrgHandle`, `custUsername`, `custFirstName`, `custLastName`, `custUserSalt`, `custUserPassHash`, `custContactEmail`, `custNotes`, `custDateCreated`, `custLastUpdated`)
VALUES
    ('fx-acme', 'fx_acme_admin', 'Ada',  'Fixture', 'fixture-salt-one',   'fixture-hash-one',   'ada@example.test',  '', '2023-01-02 00:00:00', NULL),
    ('fx-acme', 'fx_acme_staff', 'Ben',  'Fixture', 'fixture-salt-two',   'fixture-hash-two',   'ben@example.com',  '', '2023-01-02 00:00:00', '2023-01-05 00:00:00'),
    ('fx-beta', 'fx_beta_only',  'Cal',  'Fixture', NULL,                 'fixture-hash-three', 'cal@example.test', '', '2023-01-03 00:00:00', NULL),
    ('',        'fx_solo',       'Dee',  'Fixture', 'fixture-salt-four',  'fixture-hash-four',  'dee@example.com',  '', '2023-01-04 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Licences (names and e-mail addresses are invented; the move never reads this
-- table, and it stays behind on purpose).
-- -----------------------------------------------------------------------------
INSERT INTO `tblLicenses`
    (`userUID`, `licenseeFirstName`, `licenseeLastName`, `licenseeEmail`, `licenseKey`, `licenseTypeID`, `licenseStatus`, `licenseStart`, `licenseExpire`, `licenseExtraDeviceCount`, `MajVer`, `MinVer`, `Newsletter`)
VALUES
    (0, 'Licensee', 'Fixture', 'licensee-one@example.test', 'FX00-0000-0000-0001', 'Basic', 'Active',  '2023-01-01 00:00:00', '2030-01-01 00:00:00', 0, 1, 0, 0),
    (0, 'Licensee', 'Sample',  'licensee-two@example.com',  'FX00-0000-0000-0002', 'Basic', 'Expired', '2022-01-01 00:00:00', '2023-01-01 00:00:00', 1, 1, 2, 1);

-- -----------------------------------------------------------------------------
-- QR codes and API key table: left behind on purpose (see plan section 6).
-- -----------------------------------------------------------------------------
INSERT INTO `tblQRCodes`
    (`qrcodeOrgID`, `qrcodeID`, `qrcodeBase64`, `qrcodeURLSVG`, `qrcodeURLRaster`, `qrcodeURLStartDate`, `qrcodeURLEndDate`, `qrcodeURLDateAdded`, `qrcodeURLLastUpdated`)
VALUES
    ('fx-acme', 'fxqr1', 'Zml4dHVyZQ==', '<svg></svg>', 'https://qr.example.test/fxqr1.png', NULL, NULL, '2023-01-02 00:00:00', NULL),
    ('[default]', 'fxqr2', NULL, NULL, 'https://qr.example.test/fxqr2.png', '2023-01-01 00:00:00', '2030-01-01 00:00:00', '2023-01-03 00:00:00', '2023-01-03 00:00:00');

INSERT INTO `tblCustomerAPIs`
    (`custAPIKey`, `custUsername`, `custAPIAppPermissions`, `custAPINotes`, `custAPIDateCreated`, `custAPILastUpdated`)
VALUES
    ('fixture-api-key-one', 'fx_acme_admin', 'fixture-tool', 'Invented note', '2023-01-02 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Short links. urlReferer is not read by the move; it stays behind and the
-- check lists it.
-- -----------------------------------------------------------------------------
INSERT INTO `tblShortURLs`
    (`urlOrgID`, `categoryID`, `urlID`, `urlRedirAlias`, `urlLong`, `urlDescription`, `utmSource`, `utmMedium`, `utmCampaign`, `utmTerm`, `utmContent`, `urlReferer`, `urlValidateRedirURL`, `allowLinksPage`, `urlNotes`, `urlStartDate`, `urlEndDate`, `urlDateAdded`, `urlLastUpdated`)
VALUES
    ('fx-acme', 'fx-news', 'fxdemo1', 'fx-alias-one', 'https://www.example.com/page-one', 'Fixture link one', 'fixture', 'email', 'spring', NULL, NULL, 'https://referer.example.test/from', 1, 1, 'Invented note one', NULL, '2030-01-01 00:00:00', '2023-01-02 00:00:00', '2023-01-03 00:00:00'),
    ('fx-acme', NULL,      'fxdemo2', NULL,         'https://www.example.com/page-two', NULL,              NULL,      NULL,    NULL,     NULL, NULL, NULL,                              0, 0, NULL,              '2023-01-01 00:00:00', NULL,                  '2023-01-04 00:00:00', NULL),
    ('[default]', NULL,    'fxdemo3', NULL,         'https://www.example.org/page-three', 'Fixture link three', NULL,   NULL,    NULL,     NULL, NULL, '',                                1, 0, '',                NULL,                  NULL,                  '2023-01-05 00:00:00', '2023-01-05 00:00:00');

-- -----------------------------------------------------------------------------
-- Settings. The scope '' and '[Default]' are both real values in the export;
-- the move turns both into site-wide settings (006 treats anything other than
-- Organisation or User as System).
-- -----------------------------------------------------------------------------
INSERT INTO `tblSettingsDictionary`
    (`settingsID`, `settingsValueDefault`, `settingValuesAllowed`, `settingsDesc`, `settingsDateCreated`, `settingsLastUpdated`)
VALUES
    ('fxSettingOne', 'Yes', 'Yes\nNo', 'Invented setting one', '2023-01-01 00:00:00', NULL),
    ('fxSettingTwo', '10',  NULL,       'Invented setting two', '2023-01-01 00:00:00', '2023-01-02 00:00:00');

INSERT INTO `tblSettings`
    (`settingsScope`, `settingsGroup`, `settingsID`, `settingsValue`, `settingsDateCreated`, `settingsLastUpdated`)
VALUES
    ('',          NULL,     'fxSettingOne', 'Yes', '2023-01-01 00:00:00', NULL),
    ('[Default]', NULL,     'fxSettingTwo', '10',  '2023-01-01 00:00:00', NULL),
    ('System',    NULL,     'fxSettingTwo', '20',  '2023-01-02 00:00:00', NULL),
    ('Organisation', 'fx-acme', 'fxSettingOne', 'No', '2023-01-03 00:00:00', NULL),
    ('User',      '1',      'fxSettingOne', 'Yes', '2023-01-04 00:00:00', NULL);
