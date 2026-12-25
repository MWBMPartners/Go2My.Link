-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words for the e-mails about API keys (#438)
-- =============================================================================
-- The subject, heading and sentences of the e-mail sent when an API key is made
-- or withdrawn. The same English is built into the code. Only adds missing rows,
-- so a wording somebody changed is kept. Safe to run more than once.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #438
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'api_keys.mail_created_heading', 'A new API key was made', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_created', '{who} made a new API key for the organisation {org}.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_created_own', 'A new API key was made on your account.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_revoked_heading', 'An API key was withdrawn', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_revoked', '{who} withdrew an API key of the organisation {org}. It no longer works.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_revoked_own', 'An API key on your account was withdrawn. It no longer works.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_someone', 'An administrator', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_name', 'Name: {name}', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_start', 'It starts: {start}', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_permissions', 'Permissions: {permissions}', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_no_expiry', 'It has no expiry date.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_expiry', 'Expiry: {when} (UTC)', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_last_created', 'We will not e-mail about any more new API keys for the rest of this hour, so check the API keys page.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_last_revoked', 'We will not e-mail about any more withdrawn API keys for the rest of this hour, so check the API keys page.', 'API keys e-mail', 1),
('en-GB', 'api_keys.mail_worry', 'If you did not expect this, sign in, check the API keys page and change your password.', 'API keys e-mail', 1);
