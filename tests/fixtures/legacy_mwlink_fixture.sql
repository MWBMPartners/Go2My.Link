-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- 🧪 TEST DATA ONLY — an invented copy of the old MWlink tables (#317)
-- =============================================================================
-- EVERYTHING IN THIS FILE IS MADE UP. No row comes from the real old
-- database, and no real person, address, key or link is in it. Every name
-- starts with "fx" (fixture) or is plainly invented; email addresses use
-- example.test and IP addresses use the ranges set aside for documentation
-- (198.51.100.x, 203.0.113.x, 2001:db8::). The one exception is the old
-- account "salem874", which exists to prove that it does NOT take over the
-- installer's administrator Salem874 (the project's GitHub username, used
-- everywhere instead of a real name).
--
-- THE SHAPE IS A GUESS. Nothing in the repository describes the old tables
-- except the move scripts in web/_sql/migrations/ (001-007), so these tables
-- have exactly the columns those scripts read, with column types that are a
-- reasonable guess, plus a few columns no script reads (custUID,
-- custPassword, settingsUID, and the table tblQRCodes) so that dry_run.sql's
-- "columns the move does not read" list has something to show. The real
-- export (owner decision D-010) must confirm or correct every one of them:
-- see docs/MIGRATION_PLAN.md, "What only the real export can confirm".
-- tests/unit/legacy_data_move_test.php checks that the columns here match
-- the list dry_run.sql checks.
--
-- The engine (MyISAM) and character set (utf8mb4, with a different collation
-- from the new database's) follow docs/DATABASE.md, "Legacy Database".
--
-- HOW IT IS USED: tests/integration/legacy_data_move_test.php loads it into
-- a throwaway database with a made-up name, so that the test also proves the
-- old database can have any name. It has no USE line and creates no
-- database. The comments beside the rows say which case each one tests.
-- =============================================================================

SET SESSION sql_mode = '';
SET NAMES utf8mb4;

CREATE TABLE `tblCustomerOrg` (
    `custOrgHandle`         VARCHAR(50)  NOT NULL,
    `custOrgName`           VARCHAR(255) DEFAULT NULL,
    `custOrgURL`            VARCHAR(500) DEFAULT NULL,
    `custOrgDomain`         VARCHAR(255) DEFAULT NULL,
    `custOrgFallbackURL`    VARCHAR(500) DEFAULT NULL,
    `custOrgShortURLDomain` VARCHAR(255) DEFAULT NULL,
    `custAdminUsername`     VARCHAR(50)  DEFAULT NULL,
    `custOrgNotes`          TEXT,
    `custOrgDateCreated`    DATETIME     DEFAULT NULL,
    `custOrgLastUpdated`    DATETIME     DEFAULT NULL,
    PRIMARY KEY (`custOrgHandle`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblCustomers` (
    `custUID`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `custOrgHandle`    VARCHAR(50)  DEFAULT NULL,
    `custUsername`     VARCHAR(50)  DEFAULT NULL,
    `custPassword`     VARCHAR(255) DEFAULT NULL,
    `custContactEmail` VARCHAR(255) DEFAULT NULL,
    `custFirstName`    VARCHAR(255) DEFAULT NULL,
    `custLastName`     VARCHAR(255) DEFAULT NULL,
    `custNotes`        TEXT,
    `custDateCreated`  DATETIME     DEFAULT NULL,
    `custLastUpdated`  DATETIME     DEFAULT NULL,
    PRIMARY KEY (`custUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblCategories` (
    `categoryID`          VARCHAR(50)  NOT NULL,
    `custOrgHandle`       VARCHAR(50)  DEFAULT NULL,
    `categoryName`        VARCHAR(200) DEFAULT NULL,
    `categoryDesc`        TEXT,
    `categoryFallbackURL` VARCHAR(500) DEFAULT NULL,
    `custDateCreated`     DATETIME     DEFAULT NULL,
    `custLastUpdated`     DATETIME     DEFAULT NULL,
    PRIMARY KEY (`categoryID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblShortURLs` (
    `urlUID`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `urlOrgID`            VARCHAR(50)  DEFAULT NULL,
    `urlID`               VARCHAR(50)  DEFAULT NULL,
    `urlLong`             TEXT,
    `urlRedirAlias`       VARCHAR(50)  DEFAULT NULL,
    `urlDescription`      VARCHAR(255) DEFAULT NULL,
    `categoryID`          VARCHAR(50)  DEFAULT NULL,
    `utmSource`           VARCHAR(255) DEFAULT NULL,
    `utmMedium`           VARCHAR(255) DEFAULT NULL,
    `utmCampaign`         VARCHAR(255) DEFAULT NULL,
    `utmTerm`             VARCHAR(255) DEFAULT NULL,
    `utmContent`          VARCHAR(255) DEFAULT NULL,
    `urlValidateRedirURL` TINYINT(1)   DEFAULT NULL,
    `allowLinksPage`      TINYINT(1)   DEFAULT NULL,
    `urlStartDate`        DATETIME     DEFAULT NULL,
    `urlEndDate`          DATETIME     DEFAULT NULL,
    `urlNotes`            TEXT,
    `urlDateAdded`        DATETIME     DEFAULT NULL,
    `urlLastUpdated`      DATETIME     DEFAULT NULL,
    PRIMARY KEY (`urlUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblSettingsDictionary` (
    `settingsID`           VARCHAR(100) NOT NULL,
    `settingsValueDefault` VARCHAR(500) DEFAULT NULL,
    `settingValuesAllowed` TEXT,
    `settingsDesc`         TEXT,
    `settingsDateCreated`  DATETIME     DEFAULT NULL,
    `settingsLastUpdated`  DATETIME     DEFAULT NULL,
    PRIMARY KEY (`settingsID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblSettings` (
    `settingsUID`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `settingsID`          VARCHAR(100) NOT NULL,
    `settingsScope`       VARCHAR(20)  DEFAULT NULL,
    `settingsGroup`       VARCHAR(100) DEFAULT NULL,
    `settingsValue`       TEXT,
    `settingsDateCreated` DATETIME     DEFAULT NULL,
    `settingsLastUpdated` DATETIME     DEFAULT NULL,
    PRIMARY KEY (`settingsUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `tblActivityLog` (
    `logUID`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `logAction`           VARCHAR(100) DEFAULT NULL,
    `logStatus`           VARCHAR(50)  DEFAULT NULL,
    `logRequestShortCode` VARCHAR(255) DEFAULT NULL,
    `logDestinationURL`   TEXT,
    `logRequestDomain`    VARCHAR(255) DEFAULT NULL,
    `logInitiatingURL`    VARCHAR(500) DEFAULT NULL,
    `logInitiatingMethod` VARCHAR(255) DEFAULT NULL,
    `logReqRefURL`        VARCHAR(500) DEFAULT NULL,
    `logReqUserAgent`     VARCHAR(500) DEFAULT NULL,
    `logReqIP`            VARCHAR(45)  DEFAULT NULL,
    `errorCode`           INT          DEFAULT NULL,
    `errorType`           VARCHAR(50)  DEFAULT NULL,
    `errorDebug`          TEXT,
    `logUser`             VARCHAR(50)  DEFAULT NULL,
    `custAPIKey`          VARCHAR(64)  DEFAULT NULL,
    `toolID`              VARCHAR(50)  DEFAULT NULL,
    `toolVersion`         VARCHAR(20)  DEFAULT NULL,
    `toolDevStatus`       VARCHAR(20)  DEFAULT NULL,
    `logLicenseID`        INT          DEFAULT NULL,
    `activityStart`       DATETIME     DEFAULT NULL,
    `toolVerBuildTime`    DATETIME     DEFAULT NULL,
    `logReqIPHex`         VARCHAR(50)  DEFAULT NULL,
    `logReqData`          LONGTEXT,
    `requestLastUpdate`   DATETIME     DEFAULT NULL,
    PRIMARY KEY (`logUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A table the move does not read on purpose (QR codes live in CueRCode).
CREATE TABLE `tblQRCodes` (
    `qrUID`  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `urlUID` INT UNSIGNED DEFAULT NULL,
    PRIMARY KEY (`qrUID`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- -----------------------------------------------------------------------------
-- Organisations
-- -----------------------------------------------------------------------------
INSERT INTO `tblCustomerOrg`
    (`custOrgHandle`, `custOrgName`, `custOrgURL`, `custOrgDomain`, `custOrgFallbackURL`, `custOrgShortURLDomain`, `custAdminUsername`, `custOrgNotes`, `custOrgDateCreated`, `custOrgLastUpdated`)
VALUES
    -- own short domain (comes across verified); has an administrator
    ('fx-acme',   'Acme Example (fixture)',  'https://acme.example.test', 'acme.example.test', 'https://acme.example.test/missing', 'acme.example.test', 'fx_acme_admin', 'Old note', '2023-01-02 03:04:05', '2023-02-03 04:05:06'),
    -- no short domain, no administrator, exactly one account
    ('fx-beta',   'Beta Example (fixture)',  NULL, NULL, NULL, NULL, NULL, NULL, '2023-01-03 00:00:00', NULL),
    -- its short domain is g2my.link itself, already used by [default]: domain-taken; two accounts, no administrator
    ('fx-gamma',  'Gamma Example (fixture)', NULL, NULL, NULL, 'g2my.link', NULL, NULL, '0000-00-00 00:00:00', '0000-00-00 00:00:00'),
    -- the test makes an organisation with this handle in the new site first: handle-taken
    ('fx-taken',  'Taken Example (fixture)', NULL, NULL, NULL, NULL, NULL, NULL, '2023-01-04 00:00:00', NULL),
    -- empty name: the handle is used
    ('fx-noname', '',                        NULL, NULL, NULL, NULL, NULL, NULL, '2023-01-05 00:00:00', NULL),
    -- the old service's own default organisation, as in the real export (#403,
    -- D-138): it JOINS the new site's [default], whose own name, addresses and
    -- notes stay as they are; its short web address is added to [default] as
    -- an extra address; its administrator comes across as an ordinary User
    ('[default]', 'Old Default (fixture)',   'https://old-default.example.test', 'old-default.example.test', 'https://old-default.example.test/missing', 'old-default.example.test', 'fx_def_admin', 'Old default note', '2023-01-01 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Accounts (custPassword holds made-up text: the move must never read it)
-- -----------------------------------------------------------------------------
INSERT INTO `tblCustomers`
    (`custOrgHandle`, `custUsername`, `custPassword`, `custContactEmail`, `custFirstName`, `custLastName`, `custNotes`, `custDateCreated`, `custLastUpdated`)
VALUES
    ('fx-acme',  'fx_acme_admin', 'fixture-not-a-password', 'acme-admin@example.test', 'Ada',  'Fixture', NULL, '2023-01-02 00:00:00', NULL),
    ('fx-acme',  'fx_acme_staff', 'fixture-not-a-password', 'acme-staff@example.test', 'Ben',  'Fixture', NULL, '2023-01-02 00:00:00', NULL),
    ('fx-beta',  'fx_beta_only',  'fixture-not-a-password', 'beta-only@example.test',  'Cal',  'Fixture', NULL, '2023-01-03 00:00:00', NULL),
    ('fx-gamma', 'fx_gamma_one',  'fixture-not-a-password', 'gamma-one@example.test',  'Dee',  'Fixture', NULL, '2023-01-04 00:00:00', NULL),
    ('fx-gamma', 'fx_gamma_two',  'fixture-not-a-password', 'gamma-two@example.test',  'Eve',  'Fixture', NULL, '2023-01-04 00:00:00', NULL),
    -- its organisation is left behind: org-not-moved
    ('fx-taken', 'fx_taken_user', 'fixture-not-a-password', 'taken-user@example.test', 'Fay',  'Fixture', NULL, '2023-01-05 00:00:00', NULL),
    -- no organisation
    (NULL,       'fx_solo',       'fixture-not-a-password', 'solo@example.test',       NULL,   NULL,      NULL, '2023-01-06 00:00:00', NULL),
    -- same email as the installer's administrator: email-taken, NOT merged
    (NULL,       'fx_owner_old',  'fixture-not-a-password', 'owner@example.test',      'Old',  'Owner',   NULL, '2023-01-07 00:00:00', NULL),
    -- same username as the installer's administrator, in other capitals: username-taken
    (NULL,       'salem874',      'fixture-not-a-password', 'old-salem@example.test',  NULL,   NULL,      NULL, '2023-01-08 00:00:00', NULL),
    -- no email: no-email
    (NULL,       'fx_no_email',   'fixture-not-a-password', '',                        NULL,   NULL,      NULL, '2023-01-09 00:00:00', NULL),
    -- no username: no-username
    (NULL,       '',              'fixture-not-a-password', 'blank@example.test',      NULL,   NULL,      NULL, '2023-01-10 00:00:00', NULL),
    -- two usernames that differ only in capitals: FX_ZED sorts first, fx_zed is duplicate-in-old
    (NULL,       'FX_ZED',        'fixture-not-a-password', 'zed-upper@example.test',  NULL,   NULL,      NULL, '2023-01-11 00:00:00', NULL),
    (NULL,       'fx_zed',        'fixture-not-a-password', 'zed-lower@example.test',  NULL,   NULL,      NULL, '2023-01-11 00:00:00', NULL),
    -- the administrator of the old [default] organisation: comes into the new
    -- [default] as an ordinary User, never as its Admin (#403)
    ('[default]', 'fx_def_admin', 'fixture-not-a-password', 'def-admin@example.test',  'Gil',  'Fixture', NULL, '2023-01-12 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Categories
-- -----------------------------------------------------------------------------
INSERT INTO `tblCategories`
    (`categoryID`, `custOrgHandle`, `categoryName`, `categoryDesc`, `categoryFallbackURL`, `custDateCreated`, `custLastUpdated`)
VALUES
    ('fx-cat-news',   'fx-acme',  'News', 'Acme news links', NULL, '2023-01-02 00:00:00', NULL),
    ('fx-cat-misc',   NULL,       'Misc', NULL,              NULL, '2023-01-02 00:00:00', NULL),
    ('fx-cat-taken',  'fx-taken', 'Gone', NULL,              NULL, '2023-01-02 00:00:00', NULL),
    ('fx-cat-noname', 'fx-beta',  '',     NULL,              NULL, '2023-01-02 00:00:00', NULL),
    -- a category of the old [default] organisation: comes into the new [default] (#403)
    ('fx-cat-def',    '[default]', 'Default things', NULL,       NULL, '2023-01-02 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Short links
-- -----------------------------------------------------------------------------
INSERT INTO `tblShortURLs`
    (`urlUID`, `urlOrgID`, `urlID`, `urlLong`, `urlRedirAlias`, `urlDescription`, `categoryID`, `utmSource`, `utmMedium`, `utmCampaign`, `utmTerm`, `utmContent`, `urlValidateRedirURL`, `allowLinksPage`, `urlStartDate`, `urlEndDate`, `urlNotes`, `urlDateAdded`, `urlLastUpdated`)
VALUES
    -- the test makes a link in the new site first, which takes number 1: id-taken
    (1,   NULL,        'fx-idclash',  'https://example.test/idclash',  NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2023-03-01 00:00:00', NULL),
    -- no organisation: owner is the account named with --links-owner
    (101, NULL,        'fx-home',     'https://example.test/home',     NULL,      'Home (fixture)', 'fx-cat-misc', NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, 'old link note', '2023-03-02 10:11:12', '2023-03-03 10:11:12'),
    -- an alias of fx-home
    (102, NULL,        'fx-alias',    '',                              'fx-home', NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2023-03-02 00:00:00', NULL),
    -- organisation with its own verified short domain: stays off g2my.link; owner = its administrator
    (103, 'fx-acme',   'fx-acme1',    'https://acme.example.test/1',   NULL,      NULL,            'fx-cat-news', NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-04 00:00:00', NULL),
    -- organisation with one account: owner = that account; goes on g2my.link
    (104, 'fx-beta',   'fx-beta1',    'https://beta.example.test/1',   NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-05 00:00:00', NULL),
    -- organisation with two accounts and no administrator: no owner
    (105, 'fx-gamma',  'fx-gamma1',   'https://gamma.example.test/1',  NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-06 00:00:00', NULL),
    -- same code as 101 in another organisation: comes across but is left off g2my.link
    (106, 'fx-gamma',  'fx-home',     'https://gamma.example.test/home', NULL,    NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-07 00:00:00', NULL),
    -- organisation left behind: org-not-moved
    (107, 'fx-taken',  'fx-taken1',   'https://taken.example.test/1',  NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-08 00:00:00', NULL),
    -- no destination and no alias: no-destination
    (108, NULL,        'fx-nodest',   '',                              '',        NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-09 00:00:00', NULL),
    -- no code: no-code
    (109, NULL,        '',            'https://example.test/nocode',   NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-10 00:00:00', NULL),
    -- the test makes a link with this code in the new site first: code-taken, the new destination stays
    (110, NULL,        'fx-precode',  'https://example.test/OLD-must-not-replace', NULL, NULL,     NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-11 00:00:00', NULL),
    -- same code as 104 in other capitals, same organisation: duplicate-in-old
    (111, 'fx-beta',   'FX-BETA1',    'https://beta.example.test/upper', NULL,    NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-12 00:00:00', NULL),
    -- zero dates: added date becomes the time of the move, start date empty
    (112, NULL,        'fx-zerodate', 'https://example.test/zero',     NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, NULL, NULL, '0000-00-00 00:00:00', NULL, NULL, '0000-00-00 00:00:00', '0000-00-00 00:00:00'),
    -- organisation with no accounts: no owner
    (113, 'fx-noname', 'fx-noname1',  'https://noname.example.test/1', NULL,      NULL,            NULL,          NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-13 00:00:00', NULL),
    -- UTM values and flags carried across
    (114, 'fx-acme',   'fx-acme2',    'https://acme.example.test/2',   NULL,      'Acme two',      NULL,          'fxsrc', 'fxmed', 'fxcamp', 'fxterm', 'fxcont', 0, 1, '2023-04-01 00:00:00', '2099-12-31 23:59:59', NULL, '2023-03-14 00:00:00', NULL),
    -- a link of the old [default] organisation, as every old link in the real
    -- export names one: comes into the new [default], on g2my.link, owned by
    -- the account named with --links-owner (#403, D-138, D-028)
    (99,  '[default]', 'fx-def1',     'https://example.test/default-one', NULL,   NULL,            'fx-cat-def',  NULL,  NULL,    NULL,     NULL, NULL, 1,    0,    NULL, NULL, NULL, '2023-03-15 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Settings
-- -----------------------------------------------------------------------------
INSERT INTO `tblSettingsDictionary`
    (`settingsID`, `settingsValueDefault`, `settingValuesAllowed`, `settingsDesc`, `settingsDateCreated`, `settingsLastUpdated`)
VALUES
    ('fx.legacy_only', 'old-default',    NULL, 'A setting only the old site had', '2023-01-01 00:00:00', NULL),
    -- the new site has site.name: setting-exists, the new one is kept
    ('site.name',      'MWlink fixture', NULL, 'Old site name',                   '2023-01-01 00:00:00', NULL);

INSERT INTO `tblSettings`
    (`settingsID`, `settingsScope`, `settingsGroup`, `settingsValue`, `settingsDateCreated`, `settingsLastUpdated`)
VALUES
    ('fx.legacy_only', 'System',       'fxgroup',  'old-value',           '2023-01-01 00:00:00', NULL),
    ('site.name',      'System',       NULL,       'MWlink fixture name', '2023-01-01 00:00:00', NULL),
    ('fx.user_pref',   'User',         '7',        'x',                   '2023-01-01 00:00:00', NULL),
    ('fx.org_pref',    'Organisation', 'fx-acme',  'y',                   '2023-01-01 00:00:00', NULL),
    ('fx.org_taken',   'Organisation', 'fx-taken', 'z',                   '2023-01-01 00:00:00', NULL);

-- -----------------------------------------------------------------------------
-- Activity history: five hand-made rows with awkward values, then 10,050
-- made-up clicks, so the copy needs two batches of 10,000.
-- -----------------------------------------------------------------------------
INSERT INTO `tblActivityLog`
    (`logUID`, `logAction`, `logStatus`, `logRequestShortCode`, `logDestinationURL`, `logRequestDomain`, `logInitiatingURL`, `logInitiatingMethod`, `logReqRefURL`, `logReqUserAgent`, `logReqIP`, `errorCode`, `errorType`, `errorDebug`, `logUser`, `custAPIKey`, `toolID`, `toolVersion`, `toolDevStatus`, `logLicenseID`, `activityStart`)
VALUES
    (1, 'redirect', 'success', 'fx-home', 'https://example.test/home', 'g2my.link', '/fx-home', 'GET', 'https://referrer.example.test/page', 'Mozilla/5.0 (fixture)', '198.51.100.7', NULL, NULL, NULL, 'fx_solo', 'fx-old-secret-key-0001', 'mwlink', '1.2.3', 'live', 42, '2024-05-06 07:08:09'),
    -- no action, outcome, IP address or date: stand-ins, listed in legacyReplaced
    (2, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
    -- a zero date and an IPv6 address
    (3, 'redirect', 'not_found', 'fx-missing', NULL, 'g2my.link', '/fx-missing', 'GET', NULL, 'curl/8.0 (fixture)', '2001:db8::1', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '0000-00-00 00:00:00'),
    -- an empty key (must stay empty, not become nothing), an error number, awkward characters
    (4, 'api', 'error', NULL, NULL, 'go2my.link', '/api', 'POST', NULL, 'fixture-client', '198.51.100.8', 404, 'NotFound', 'Fehler "ü" \\ backslash, comma, | bar', 'fx_acme_admin', '', 'mwlink-api', '0.9', 'beta', NULL, '2024-05-07 00:00:00'),
    -- a long browser string (473 characters, which fits the new 500)
    (5, 'redirect', 'success', 'fx-acme1', 'https://acme.example.test/1', 'acme.example.test', '/fx-acme1', 'GET', NULL, REPEAT('UA-fixture-', 43) , '198.51.100.9', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2024-05-08 00:00:00');

-- The four history columns the 2026-12-08 export has (toolVerBuildTime,
-- logReqIPHex, logReqData, requestLastUpdate). All values invented. Row 1:
-- every one filled in. Row 2: all empty (NULL). Row 3: a zero last-update
-- time. Row 4: an empty hex text and request data with awkward characters.
-- Row 5: empty text in both text columns (stays empty, not NULL).
-- None of the request data holds a password-like word, so the ordinary check
-- does not stop; the tests add one on purpose.
UPDATE `tblActivityLog`
SET `toolVerBuildTime` = '2023-05-06 07:08:09',
    `logReqIPHex`      = 'C6336407',
    `logReqData`       = 'Accept: text/html\nAccept-Language: en-GB',
    `requestLastUpdate` = '2024-05-06 07:08:10'
WHERE `logUID` = 1;
UPDATE `tblActivityLog`
SET `requestLastUpdate` = '0000-00-00 00:00:00'
WHERE `logUID` = 3;
UPDATE `tblActivityLog`
SET `toolVerBuildTime` = '2023-05-06 07:08:09',
    `logReqIPHex`      = '',
    `logReqData`       = 'Line "one"\nLine two \\ backslash, ü, € | bar',
    `requestLastUpdate` = '2024-05-07 00:00:01'
WHERE `logUID` = 4;
UPDATE `tblActivityLog`
SET `logReqIPHex` = '',
    `logReqData`  = ''
WHERE `logUID` = 5;

-- Two old values longer than the new columns were before #402, as in the real
-- export: a "short code" of 157 characters (the old service sometimes logged
-- a whole address there) and a "method" of 16. Both must arrive exactly
-- (D-018), and the checks before moving must see them before anything is
-- copied when the new columns are too short. Row 4 is an API call, so neither
-- touches a link.
UPDATE `tblActivityLog`
SET `logRequestShortCode` = CONCAT(REPEAT('fx-long-code-', 12), 'x'),
    `logInitiatingMethod` = 'FIXTURE-METHOD16'
WHERE `logUID` = 4;

CREATE TABLE `tblFixtureDigits` (`d` TINYINT UNSIGNED NOT NULL) ENGINE=MyISAM;
INSERT INTO `tblFixtureDigits` (`d`) VALUES (0), (1), (2), (3), (4), (5), (6), (7), (8), (9);

INSERT INTO `tblActivityLog`
    (`logUID`, `logAction`, `logStatus`, `logRequestShortCode`, `logDestinationURL`, `logRequestDomain`, `logInitiatingURL`, `logInitiatingMethod`, `logReqRefURL`, `logReqUserAgent`, `logReqIP`, `custAPIKey`, `activityStart`)
SELECT 1000 + `n`.`n`,
       'redirect',
       'success',
       'fx-home',
       'https://example.test/home',
       'g2my.link',
       '/fx-home',
       'GET',
       NULL,
       CONCAT('fixture-agent/', `n`.`n`),
       CONCAT('203.0.113.', MOD(`n`.`n`, 250)),
       CONCAT('fx-key-', `n`.`n`),
       '2025-01-01 00:00:00' + INTERVAL `n`.`n` MINUTE
FROM (
    SELECT `a`.`d` + 10 * `b`.`d` + 100 * `c`.`d` + 1000 * `e`.`d` + 10000 * `f`.`d` AS `n`
    FROM `tblFixtureDigits` `a`
    CROSS JOIN `tblFixtureDigits` `b`
    CROSS JOIN `tblFixtureDigits` `c`
    CROSS JOIN `tblFixtureDigits` `e`
    CROSS JOIN `tblFixtureDigits` `f`
) `n`
WHERE `n`.`n` BETWEEN 1 AND 10050
ORDER BY `n`.`n`;

DROP TABLE `tblFixtureDigits`;
