-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: telling people when a timed job has a problem (#342)
-- ============================================================================
--
-- One setting (when the global administrators were last e-mailed about a timed
-- job problem, empty to start with) and the words for that e-mail and for the
-- new warnings on the staff Timed Jobs page.
--
-- Apply this file to every EXISTING database. Without it the new warnings and
-- the e-mail show the English written in the code.
--
-- No table change. INSERT IGNORE, so it is safe to run more than once on MySQL
-- and MariaDB.
--
-- Dependencies: 010_core_settings.sql and 035_translations.sql (schema),
-- 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #342
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add the setting once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
-- cron.problem_email_sent_at: empty until an e-mail has been sent.
('cron.problem_email_sent_at', 'System', NULL, NULL, NULL,
 'When global administrators were last e-mailed that a timed job reported a problem (UTC). Set by the software, so that at most one such e-mail is sent a day (#342).',
 'string', 0, 0);

-- Add each text once; a text that already exists is left as it is.
INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The text for timed_jobs.email_subject.
('en-GB', 'timed_jobs.email_subject', 'Go2My.Link: a timed job reported a problem', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_job_deletion.
('en-GB', 'timed_jobs.email_job_deletion', 'account erasure', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_job_retention.
('en-GB', 'timed_jobs.email_job_retention', 'clean-up of old records', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_intro.
('en-GB', 'timed_jobs.email_intro', 'A timed run reported a problem with: {jobs}.', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_actor.
('en-GB', 'timed_jobs.email_actor', 'No further account is being erased: the account recorded as carrying out erasures is missing or not active. Record an active account on the Timed Jobs page.', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_once.
('en-GB', 'timed_jobs.email_once', 'This e-mail is sent at most once a day. The Timed Jobs page lists every run.', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_heading.
('en-GB', 'timed_jobs.email_heading', 'A timed job needs attention', 'Email — timed jobs', 1),
-- The text for timed_jobs.email_button.
('en-GB', 'timed_jobs.email_button', 'Open the Timed Jobs page', 'Email — timed jobs', 1),
-- The text for timed_jobs.warning_actor_missing.
('en-GB', 'timed_jobs.warning_actor_missing', 'Account erasure is set to really erase, but no existing account is recorded as carrying it out. No account is erased until you record an active one further down this page.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.warning_actor_inactive.
('en-GB', 'timed_jobs.warning_actor_inactive', 'The account recorded as carrying out erasures ({email}) is not active, so no account can really be erased. Record another active account further down this page.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.warning_actor_pending.
('en-GB', 'timed_jobs.warning_actor_pending', 'The account recorded as carrying out erasures ({email}) has itself asked to be erased. Once that request is carried out, no other account can be erased. Record another active account further down this page now.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_token_replace_idle_text.
('en-GB', 'timed_jobs.confirm_token_replace_idle_text', 'The account recorded as carrying out erasures is missing or not active, so no account is being erased, and a new token does not change that. Recording an active account further down this page starts real erasure again, and asks you to confirm it.', 'Staff — timed jobs', 1);
