-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: confirming an e-mail address before signing in (en-GB)
-- ============================================================================
--
-- Issue #350, owner decision D-063: nobody signs in until their e-mail address
-- is confirmed, and the API keys of an unconfirmed account are refused. These
-- are the words the sign-in page, the registration page, the confirmation pages,
-- the API, the API Keys page and the help page show, and the setting for the
-- waiting time between two confirmation links for one account. A reset link sent
-- by e-mail also confirms the address (D-066).
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it those places show key names. Re-running it is safe.
--
-- Dependencies: 035_translations.sql and 010_core_settings.sql (schema),
-- 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#350)
-- ============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- How long one account waits between two confirmation links.
INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
-- Fifteen minutes; a value already chosen is kept.
('security.verify_resend_cooldown_seconds', 'System', NULL,
 '900', '900', 'Shortest time, in seconds, between two email-confirmation links for one account. 0 means no waiting.',
 'integer', 0, 1)
ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

-- Add each sentence once; a sentence already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The API's answer to a key of an unconfirmed account.
('en-GB', 'api.error_key_unconfirmed', 'This API key is paused until the account that owns it confirms its email address.', 'Public API', 1),
-- The status shown on the API Keys page.
('en-GB', 'apikeys.status_unconfirmed', 'Paused: email not confirmed', 'API Keys page', 1),
-- The question and answer on the help page.
('en-GB', 'help.home.qa_confirm_a', 'You must confirm your email address first, by clicking the link we send when you register. The link works for 24 hours. Setting a new password from a password reset link we email you also confirms it. Until it is confirmed you cannot sign in, and any API keys on the account are paused. Confirming signs out any browser that was already signed in. A new confirmation link can be sent once every 15 minutes.', 'Help home page', 1),
('en-GB', 'help.home.qa_confirm_q', 'Why can I not sign in to my new account?', 'Help home page', 1),
-- The sign-in page, after a right password on an unconfirmed account.
('en-GB', 'login.error_email_unconfirmed', 'You cannot sign in yet because your email address is not confirmed. Click the link in the email we sent you, or ask for a new one.', 'Login page', 1),
-- The registration page, when the confirmation e-mail could not be sent.
('en-GB', 'resend.success_wait', 'If an account with that address is waiting to be confirmed, we send it a new link, unless one was sent in the last few minutes. Please check your inbox and spam folder. If nothing arrives, wait a few minutes and try again, or contact us.', 'Confirmation link', 1),
('en-GB', 'verify_email.error_not_saved', 'Your email address could not be confirmed just now. Please click the link again in a few minutes.', 'Email confirmation page', 1),
('en-GB', 'register.success_not_sent', 'Your account was created, but we could not send the confirmation email. You cannot log in until your address is confirmed. Ask for a new link in a few minutes, or contact us if it still does not arrive.', 'Registration page', 1);
