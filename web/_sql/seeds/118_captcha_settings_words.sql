-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the staff page for the anti-robot check (#374, D-103)
-- =============================================================================
-- The setting captcha.provider (which service is used, D-107), and the words of
-- the staff page /staff/captcha, where a global administrator sets the keys of
-- the "are you human" check and chooses the service, with its menu entry. The
-- host has no command line (D-103), so this is done on that page.
--
-- No table change. The four captcha key settings come from seed
-- 006_phase3_settings.sql. Safe to run again (INSERT IGNORE keeps a choice
-- already made). An EXISTING database needs this file too; without it the page
-- and the menu entry show key names.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql,
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #374
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- The chosen service: empty means "not chosen" (Turnstile first), otherwise
-- turnstile or recaptcha.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
('captcha.provider', 'System', NULL, '', '', 'Which CAPTCHA service is used: turnstile or recaptcha. Empty: Turnstile when both of its keys are set, otherwise reCAPTCHA. Set on the staff page /staff/captcha (#374, D-107).', 'string', 0, 1);

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'captcha_settings.choice_heading', 'Which service to use', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_in_use', 'The chosen service is {provider}.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_incomplete', '{provider} is chosen, but its two keys are not both set, so it is not in use. It will be used again when both are saved.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_legend', 'Service', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_none', 'No service has been chosen, so Cloudflare Turnstile comes first.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_not_ready', '{provider} (save both of its keys first)', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choice_unknown', 'The stored choice is not recognised, so Cloudflare Turnstile comes first. Choose a service to correct it.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.choose', 'Use this service', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.confirm_choice', 'Only needed if this switches the service in use: I have checked its keys, and I understand that a wrong key can stop the forms and sign-in.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.confirm_remove', 'I have read this and want to remove {provider} keys.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.confirm_save', 'Only needed if this save switches the service in use, or leaves the check off or incomplete: I understand that a wrong or incomplete key can stop the forms and sign-in, and that no keys means no check.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.denied_heading', 'Access Denied', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.denied_text', 'You do not have permission to see this page.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.description', 'Staff only: set the keys of the check that stops automated programs using the forms.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_choose_incomplete', 'Nothing changed. {provider} cannot be chosen until both of its keys are saved.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_confirm', 'Nothing changed. This change removes a key, switches the service in use, or would leave the check off or incomplete. Read the warning, tick the box, and send it again. Anything you typed has to be typed again.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_invalid', 'That change is not known.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_no_change', 'Nothing changed: it was already set that way.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_same', 'Nothing changed. The site key and a secret key are the same. The site key is shown to every visitor, so a secret key must never be put there. Check which key is which.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_save_failed', 'The change could not be saved, and nothing was changed. If this happens again, check that the credentials file sets the encryption secret (ENCRYPTION_SALT).', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_secret_format', 'Nothing changed. The secret key may hold only letters, digits, dots, hyphens and underscores, up to 255 of them. Type it again.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_session', 'Your session has expired. Nothing changed. Please try again.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_site_format', 'Nothing changed. The site key may hold only letters, digits, dots, hyphens and underscores, up to 255 of them.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.error_test_copy', 'Nothing changed. This is not the live copy of the site, so these settings can only be looked at here. Make changes on the live site.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.help_secret', 'Leave this empty to keep the secret key that is set. What you type is stored encrypted and is never shown again.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.help_site', 'The public key from the provider. Every visitor can see it, so never put the secret key here. The provider must list this website''s address as allowed for the key.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.intro', 'Staff only. This check asks a visitor to show they are a person. It is used on the sign-up, forgotten password, new confirmation link and contact forms, on the home page link form, and on sign-in after repeated failed tries.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.label_secret', 'New secret key for {provider}', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.label_site', 'Site key for {provider}', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.order', 'Both services can keep their keys. The chosen service is used while both of its keys are set. Otherwise, or while nothing is chosen, Cloudflare Turnstile is used if both of its keys are set, then Google reCAPTCHA v2. A change that would switch the service in use asks you to tick a box.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.remove_both', 'Remove both {provider} keys', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.remove_heading', 'Remove keys for {provider}', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.remove_help', 'If the other service has both of its keys, the check uses that one after a removal here. If it does not, removing only the secret key leaves the keys incomplete and every form with the check is refused. Removing both keys switches the check off, unless the other service has one key filled in, which refuses every form.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.remove_secret', 'Remove the {provider} secret key', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.save', 'Save {provider} keys', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.secret_none', 'No secret key is set.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.secret_set', 'A secret key is set. It is not shown.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.secret_unknown', 'Whether a secret key is set could not be checked.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.secret_unreadable', 'A secret key is stored, but not encrypted the way this site writes it. Type the secret key again and save, so that it is stored properly.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.site_current', 'Site key: {key}', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.site_none', 'No site key is set.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.state_incomplete', 'The keys are incomplete: no provider has both keys. Every form that uses the check is being refused now.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.state_off', 'The check is off: no keys are set, so no form asks for it and automated programs are not stopped by it.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.state_ready', 'The check is on, using {provider}.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.success_both_removed', 'Both keys for {provider} are removed.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.success_chosen', '{provider} is now the chosen service. Its keys have not been tested: try the contact form now.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.success_saved', 'The keys for {provider} are saved. They have not been tested. If this service is in use, try the contact form now.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.success_secret_removed', 'The secret key for {provider} is removed.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.test_copy_notice', 'This is not the live copy of the site. These settings can be looked at here, but not changed.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.title', 'Anti-robot check', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.warning_heading', 'Before you change a key', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.warning_try_it', 'Stay signed in here. Straight after saving, open the contact form in a private window and send a message. If it is refused, correct the keys, or remove both keys to switch the check off.', 'Staff: anti-robot check', 1),
('en-GB', 'captcha_settings.warning_wrong_key', 'A wrong key can stop people signing up, sending the contact form, resetting a password, making a link on the home page, and signing in after failed tries. This page cannot test a key: it does not contact the provider.', 'Staff: anti-robot check', 1),
('en-GB', 'nav.staff_captcha', 'Staff: anti-robot check', 'Main navigation', 1);
