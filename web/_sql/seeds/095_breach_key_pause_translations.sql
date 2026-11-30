-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- 🌍 Go2My.Link — Seed: API keys paused until a new password (en-GB)
-- ============================================================================
--
-- Issue #344, owner decision D-060: while an account must set a new password
-- (for example after the breach response), its API keys are refused. These are
-- the words the API, the breach screen and the API Keys page show.
--
-- ⚠️ Apply this file to every EXISTING database, not only a fresh install:
-- without it the breach screen and the API Keys page show key names. It is
-- INSERT IGNORE, so re-running it is safe.
--
-- Dependencies: 035_translations.sql (schema), 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.0.0 — Launch (#344)
-- It also holds the words for a breach step or a new password that failed.
-- ============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- Add each sentence once; a sentence already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The API's answer to a paused key.
('en-GB', 'api.error_key_paused', 'This API key is paused until the account that owns it sets a new password.', 'Public API', 1),
-- The status shown on the API Keys page.
('en-GB', 'apikeys.status_paused', 'Paused: new password needed', 'API Keys page', 1),
-- The breach screen, after it has run.
('en-GB', 'breach.result_keys_paused', 'API keys are paused. Each person''s keys work again after that person sets a new password.', 'Breach response page', 1),
-- The breach screen, in the list of what will happen.
('en-GB', 'breach.warning_keys_paused', 'Pause ALL API keys: each person''s keys stop working at once, and work again after that person sets a new password. No key is deleted or changed.', 'Breach response page', 1),
-- Failed steps on the breach screen, and a new password that could not be saved.
('en-GB', 'auth.error_password_not_saved', 'Your new password could not be saved, so it has not changed. Please try again.', 'Password forms', 1),
('en-GB', 'breach.error_steps_failed', 'The breach response did not complete: one or more steps failed.', 'Breach response page', 1),
('en-GB', 'breach.failed_passwords_what', 'Cancelling passwords FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_passwords_exposed', 'Old passwords and older reset links still work, and API keys are not paused.', 'Breach response page', 1),
('en-GB', 'breach.failed_passwords_todo', 'Before running the database command below, check that e-mail sending works: the command also cancels your own password and sends no reset e-mail, so you will have to use the "Forgot password" page to sign in again. Then ask whoever runs the database to check the error log and to run: UPDATE `tblUsers` SET `passwordHash` = ''[INVALIDATED]'', `forcePasswordReset` = 1, `passwordResetToken` = NULL, `passwordResetExpiry` = NULL', 'Breach response page', 1),
('en-GB', 'breach.failed_sessions_what', 'Ending signed-in sessions FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_sessions_exposed', 'Everyone already signed in, including an intruder, is still signed in.', 'Breach response page', 1),
('en-GB', 'breach.failed_sessions_todo', 'Ask whoever runs the database to check the error log and to run: UPDATE `tblUserSessions` SET `isActive` = 0', 'Breach response page', 1),
('en-GB', 'breach.failed_salt_what', 'Changing the ENCRYPTION_SALT FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_salt_exposed', 'Sensitive settings are still protected by the old ENCRYPTION_SALT.', 'Breach response page', 1),
('en-GB', 'breach.failed_salt_todo', 'Do not change auth_creds.php. Check the error log and fix the cause. Running the response again also cancels every password and sends every e-mail a second time, and is only allowed an hour later.', 'Breach response page', 1),
('en-GB', 'breach.failed_emails_what', 'Sending some or all notification e-mails FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_emails_exposed', 'Some people have not been told and have no reset link.', 'Breach response page', 1),
('en-GB', 'breach.failed_emails_todo', 'Check the error log and the e-mail settings. Tell those people to use the "Forgot password" page.', 'Breach response page', 1),
('en-GB', 'breach.failed_unsent_what', 'No notification e-mails were sent, because passwords were not cancelled.', 'Breach response page', 1),
('en-GB', 'breach.failed_unsent_exposed', 'Nobody has been told about the breach.', 'Breach response page', 1),
('en-GB', 'breach.failed_unsent_todo', 'Fix the cause, then run the breach response again: it sends the e-mails. If you cancelled the passwords by hand, first set your own new password with the "Forgot password" page, so that you can sign in.', 'Breach response page', 1),
('en-GB', 'breach.result_failed', 'FAILED', 'Breach response page', 1),
('en-GB', 'breach.result_failed_heading', 'Breach Response FAILED: not everything is secured', 'Breach response page', 1),
('en-GB', 'breach.failed_wait', 'This screen refuses a second run until the waiting time (normally one hour) has passed. Do not wait to deal with the items above.', 'Breach response page', 1),
-- A second run, the note about your own session, and the new salt in the form.
('en-GB', 'breach.failed_wait_lifted', 'No e-mails were sent, so the waiting time has been removed: you can run the breach response again once the cause is fixed. Do not wait to deal with the items above.', 'Breach response page', 1),
('en-GB', 'breach.note_label', 'Note:', 'Breach response page', 1),
('en-GB', 'breach.note_session_ended', 'Your own session has been invalidated. You will need to sign in again.', 'Breach response page', 1),
('en-GB', 'breach.note_password_kept', 'Your password was not cancelled, so your old password still works.', 'Breach response page', 1),
('en-GB', 'breach.note_password_forgot', 'You will need a new password. If no reset e-mail reaches you, use the "Forgot password" page.', 'Breach response page', 1),
('en-GB', 'breach.note_password_new', 'You will need a new password. A reset e-mail has been sent to your e-mail address.', 'Breach response page', 1),
('en-GB', 'breach.salt_label_hint', '(copy it and keep it safe before you run)', 'Breach response page', 1),
('en-GB', 'breach.salt_help', 'Exactly 64 hexadecimal characters. Copy this value before you run. It is changed last; afterwards you must put it in auth_creds.php. If the result page never appears, look in breach_response.log: if it says salt_rotated, use the value you copied. If it does not, but sensitive settings can no longer be read, try the copied value.', 'Breach response page', 1),
('en-GB', 'breach.failed_cooldown_what', 'Saving the time of this run FAILED.', 'Breach response page', 1),
('en-GB', 'breach.failed_cooldown_exposed', 'The waiting time between runs may not apply.', 'Breach response page', 1),
('en-GB', 'breach.failed_cooldown_todo', 'Do not run the response again only to clear this: that cancels every password and sends every e-mail again. Check the error log.', 'Breach response page', 1),
('en-GB', 'breach.error_not_live', 'Nothing was run. This is not the live copy of the site, so the breach response can only be looked at here. Run it from the live site. If this is the live site, its marker file web/.g2ml-channel is missing or does not say live: put the single word live in it.', 'Breach response page', 1),
('en-GB', 'breach.error_salt_required', 'To change the ENCRYPTION_SALT, keep the value shown in the form or enter your own. Nothing was run.', 'Breach response page', 1);
