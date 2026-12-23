-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the staff Timed Jobs screen (#178, owner decision D-008)
-- =============================================================================
-- Four settings and the words of the staff page at /staff/timed-jobs, where a
-- global administrator sees whether account erasure and the clean-up of old
-- records are running, chooses what starts them (a DreamHost Panel timer, a
-- GitHub scheduled task or an outside web timer), makes the secret token and
-- switches the jobs on and off.
--
-- Apply this file to an EXISTING database too, with migration 051. Without it
-- the page shows key names instead of words, the warning period falls back to
-- 3 hours and is not shown on the page, and a token made on the page is saved
-- in a row with no description. Safe to run more than once.
--
-- NOTHING IS SWITCHED ON HERE. The switches themselves (cron.enabled,
-- gdpr.deletion_job_enabled, gdpr.deletion_job_dry_run,
-- retention.enforcement_enabled) are in seed 020 and are seeded off; switching
-- the clean-up on is a launch step (#253, D-064: migration 052). This file
-- leaves them all as they are.
--
-- THE SETTINGS
--   cron.trigger_method            Which method was chosen: dreamhost, github
--                                  or webcron. Empty until one is chosen. It
--                                  only decides which steps the page opens and
--                                  what it warns about; the address accepts
--                                  the right token from any of them.
--   cron.dispatch_token_hash       The SHA-256 hash of the token made on the
--                                  page (64 hexadecimal characters). The token
--                                  itself is never stored, so it is shown only
--                                  once. Not encrypted: a hash of a 256-bit
--                                  random token cannot be turned back into it.
--                                  While it is set, an older hand-set
--                                  cron.dispatch_token is ignored.
--   cron.dispatch_token_created_at When that token was made, UTC.
--   cron.stale_warning_hours       The page warns when no run has been
--                                  recorded for this many hours (default 3).
--
-- The settings use ON DUPLICATE KEY UPDATE on the description only, so a value
-- already chosen is kept. The words use INSERT IGNORE, followed at the end by
-- four guarded UPDATEs that bring older wording up to date (#253).
--
-- The words for the two period settings of #247 (timed_jobs.period_org_choice_*)
-- are here too. The page shows those two periods only once their settings
-- exist, which they do when #247's seed has been applied.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql (tblSettings),
-- web/_sql/schema/035_translations.sql and web/_sql/seeds/005_languages.sql
-- (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @version    1.0.0
-- @since      #178
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('cron.trigger_method', 'System', NULL, NULL, NULL,
 'What starts the timed jobs (D-008): dreamhost (a DreamHost Panel cron job), github (the GitHub scheduled task .github/workflows/timed-jobs.yml) or webcron (an outside web timer). Chosen on the staff page /staff/timed-jobs. It only decides which steps that page opens and what it warns about: the address accepts the right token from any of them.',
 'string', 0, 1),

('cron.dispatch_token_hash', 'System', NULL, NULL, NULL,
 'The SHA-256 hash of the timed-jobs token made on the staff page /staff/timed-jobs. The token itself is never stored, so it is shown only once, when it is made. While this is set, cron.dispatch_token is ignored. Change it only from that page.',
 'string', 0, 0),

('cron.dispatch_token_created_at', 'System', NULL, NULL, NULL,
 'When the timed-jobs token was made on the staff page, UTC. Shown on that page.',
 'string', 0, 0),

('cron.stale_warning_hours', 'System', NULL, '3', '3',
 'The staff page /staff/timed-jobs warns when no timed-job run has been recorded for this many hours. From 1 to 168.',
 'integer', 0, 1)

ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'nav.staff_timed_jobs', 'Staff: timed jobs', 'Navigation', 1),
('en-GB', 'timed_jobs.actor_help', 'Use a staff account kept for this, not a personal one. It must be an active account.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.actor_inactive', 'Now: {email}. This account is not active, so real erasure cannot start.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.actor_label', 'E-mail address of the account recorded as carrying out erasures', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.actor_none', 'Not set yet, so real erasure cannot start.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.actor_now', 'Now: {email}.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.actor_save', 'Save the account', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.button_dry_run', 'Go back to report-only', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.button_live', 'Start really erasing', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.button_live_waiting', 'Switch report-only off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.button_switch_off', 'Switch off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.button_switch_on', 'Switch on', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.cancel', 'Cancel', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_actor_live_text', 'Timed jobs and account erasure are on and really erase. Once you save an active account here, the next timer call really erases every erasure request that has waited its {days}-day waiting period, and records it against that account. This cannot be undone.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_dry_run_button', 'Yes, go back to report-only', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_dry_run_heading', 'Go back to report-only?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_dry_run_text', 'Runs will only record which requests are due. Nothing is erased, and requests that fall due will wait.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_button', 'Yes, really erase accounts', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_check', 'I understand that this erases accounts for good.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_heading', 'Start really erasing accounts?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_text', 'From the next run, every erasure request that has waited its {days}-day waiting period is carried out: the person''s details are removed for good. This cannot be undone. Look at the report-only results in the activity log first.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_waiting_button', 'Yes, switch report-only off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_waiting_check', 'I understand that once timed jobs and account erasure are both on, accounts are erased for good.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_waiting_heading', 'Switch report-only off?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_live_waiting_text', 'Nothing is erased yet, because timed jobs, account erasure or both are switched off. Once both are on, every erasure request that has waited its {days}-day waiting period is carried out: the person''s details are removed for good. This cannot be undone.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_off_button', 'Yes, switch account erasure off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_off_heading', 'Switch account erasure off?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_off_text', 'Erasure requests that fall due will wait, and the Privacy Policy says meanwhile that accounts are not being erased automatically. The law limits how long a request may wait, so do not leave it off for long.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_on_button', 'Yes, switch account erasure on', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_on_heading', 'Switch account erasure on?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_on_live_text', 'Report-only is switched off, so account erasure will really erase. From the next timer call while timed jobs are on, every erasure request that has waited its {days}-day waiting period is carried out: the person''s details are removed for good. This cannot be undone.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_deletion_on_text', 'Each run then looks for erasure requests whose waiting period is over. While it is set to report-only, it records which requests it would carry out and changes nothing.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_off_button', 'Yes, switch timed jobs off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_off_heading', 'Switch timed jobs off?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_off_text', 'Every timer call will be answered "not found" and no job will run from a timer. Erasure requests that fall due will wait. The clean-up of old records still runs now and then on ordinary page visits, if it is switched on.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_on_button', 'Yes, switch timed jobs on', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_on_heading', 'Switch timed jobs on?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_on_live_text', 'Account erasure is on and really erases. From the next timer call, every erasure request that has waited its {days}-day waiting period is carried out: the person''s details are removed for good. This cannot be undone.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_jobs_on_text', 'From now on, a timer that sends the right token starts the jobs on this page that are switched on. Nothing runs until a timer calls.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_now', 'Now: timed jobs: {jobs}. Account erasure: {erasure}. Erasure mode: {mode}.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_off_button', 'Yes, switch the clean-up off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_off_heading', 'Switch the clean-up of old records off?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_off_text', 'Expired data download files are no longer removed by it, and any number of days set for removing details from activity records, or for deleting them, is not applied until it is switched on again. Form attempt records are still removed after a day.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_button', 'Yes, switch the clean-up on', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_check', 'I understand that this removes information from activity records for good, and that any data moved from the old system has been checked.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_heading', 'Switch the clean-up of old records on?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_keeps_text', 'As the periods are set now, nothing is removed from activity records because of their age: records of clicks, sign-ups, sign-ins and the rest keep their IP address and browser details.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_removes_text', 'As the periods are set now, it also takes information out of activity records, and this cannot be undone. Days before IP addresses and browser details are removed: {ip_days}. Days before whole records are deleted: {purge_days}. 0 means never.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_retention_on_text', 'On a new installation, switch this on only after the data moved from the old system has been checked (the launch checklist says how). It removes expired data download files and old sign-in sessions, and runs on each timer call and now and then on an ordinary page visit.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_create_button', 'Yes, make a new token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_create_heading', 'Make a new secret token?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_create_live_text', 'Timed jobs and account erasure are on and really erase. A timer that is given the new token will really erase accounts: every erasure request that has waited its {days}-day waiting period is carried out, and this cannot be undone.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_create_text', 'A new token is made and shown once, on the next page. If there is a token now, it stops working at once, and every timer must be given the new one or its calls will be refused.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_remove_button', 'Yes, remove the token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_remove_heading', 'Remove the secret token?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.confirm_token_remove_text', 'Every timer call is refused from now on, until a new token is made.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.description', 'Staff only: see whether account erasure and the clean-up of old records are running, and choose what starts them.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step1', 'In the DreamHost panel, check that there is a shell user (a login that may use SSH) on the server that hosts this site. The timer runs as that user.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step2', 'Sign in as that user over SSH or SFTP and make a file called .g2ml-cron-header in its home folder, holding exactly this one line:', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step3', 'Let only that user read the file. Over SSH, run:', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step4', 'In the DreamHost panel, open Cron Jobs (search the panel for "Cron Jobs" if you cannot find it) and add a new cron job. Choose that shell user and give the job a name, such as Go2My.Link timed jobs.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step5', 'Put this in the command box, exactly as it is:', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step6', 'Choose to run it every hour. Tick "use locking" if the panel offers it, so two runs never overlap. To be e-mailed when a run fails, give an e-mail address: only failures print anything. Save.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_step7', 'Within the hour, reload this page. The newest run should say "Started by: DreamHost Panel timer".', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.dreamhost_why_file', 'Why a file: the token then never appears in the panel''s list of cron jobs, or to other programs on the server while the job runs.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_actor_missing', 'First set an active account as the one recorded as carrying out erasures, further down this page.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_actor_not_found', 'No active account has that e-mail address.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_cleanup_not_confirmed', 'Nothing changed. Tick the box to confirm that you understand information will be removed from activity records for good.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_invalid', 'That change is not known.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_no_change', 'Nothing changed: it was already set that way.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_not_confirmed', 'Tick the box to confirm that you understand accounts will be erased for good.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_period_invalid', 'Enter a whole number from {min} to {max} for: {label}', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_save_failed', 'The change could not be saved. Please try again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_session', 'Your session has expired. Please try again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_test_copy', 'Nothing changed. This is not the live copy of the site, so this page can only be looked at here. Make changes on the live site.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_token_create_failed', 'No new token could be made. A token set by hand may already have been cleared, so check what the "Secret token" part of this page says, then try again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.error_token_remove_failed', 'The token could not be removed, so timer calls may still be accepted. Try again. If it still fails, switch timed jobs off and tell whoever looks after the server.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step1', 'On GitHub, open the repository''s Settings, then Environments, and make a new environment named exactly:', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step2', 'In that environment''s deployment branches, choose selected branches only and add main, so that only the main branch can use the token.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step3', 'Still in that environment, add an environment secret. Its name is below; its value is your token.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step4', 'Open Settings, then Secrets and variables, then Actions, then the Variables tab, and add a repository variable with the name and value below. Without it, the scheduled task does nothing.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step5', 'The task is the workflow file .github/workflows/timed-jobs.yml. GitHub runs it at 17 minutes past each hour, but only once that file is on the main branch, and it can start some minutes late.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step6', 'To try it at once, open Actions, choose "Timed jobs", then "Run workflow". Then reload this page: the newest run should say "Started by: GitHub scheduled task".', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step7', 'If you later choose another method, delete the G2ML_TIMED_JOBS_METHOD variable or change its value, so that GitHub stops calling.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.github_step8', 'GitHub switches off scheduled workflows in a public repository after 60 days with no repository activity. Account erasure could then stop without anyone being told. At least every few weeks, check that this page lists recent runs. If it does not, open Actions on GitHub, choose "Timed jobs" and, if GitHub says the workflow is switched off, switch it on again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.health_error', 'The last run reported a problem. Open its counts below. If they mention actor_not_configured, set the account recorded as carrying out erasures.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.health_never', 'Timed jobs are switched on, but no run has been recorded yet. Check the timer, following the steps for your method below.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.health_off', 'Timed jobs are switched off. Every timer call is answered "not found", so nothing runs.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.health_ok', 'Running: a run has been recorded in the last {hours} hours.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.health_stale', 'No run has been recorded for more than {hours} hours. The timer may have stopped: check it, and the token it sends.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.intro', 'Staff only. Account erasure and the clean-up of old records run when a timer visits a secret address with the right token. This page shows whether that is happening, and sets it up.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.job_all', 'All jobs', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.job_deletion', 'Account erasure only', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.job_retention', 'Clean-up only', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_dreamhost', 'DreamHost Panel timer', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_dreamhost_help', 'A cron job set up in the DreamHost panel, on the server that hosts this site.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_github', 'GitHub scheduled task', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_github_help', 'A scheduled task in this project''s GitHub repository (the workflow file timed-jobs.yml).', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_heading', 'What starts the jobs', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_legend', 'Choose one. Set up only that one, so the jobs are not started twice.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_save', 'Save the method', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_webcron', 'Outside web timer', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.method_webcron_help', 'A web timer service, such as cron-job.org, that visits the address every hour.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.new_token_heading', 'Your new token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.new_token_help', 'Copy it now and give it to the timer, following the steps for your method below. It is shown only this once: only a form of it that cannot be turned back into the token is kept. The old token, if there was one, has stopped working.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.new_token_label', 'Token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.no_method', 'No method has been chosen yet. Choose one below.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.no_runs', 'No run has been recorded in the last 180 days.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.not_live_copy', 'This is not the live copy of the site, so timed jobs never run from here. The copies share one database, so this page can only be looked at here: make changes on the live site.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.other_source', 'The last run was started by: {source}. The method chosen here is: {method}. If you have changed methods, switch the old timer off too, or two timers keep calling.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_org_choice_send_retry_days_help', 'After this the account is erased anyway and the question counts as unanswered. From 1 to 90 days.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_org_choice_send_retry_days_label', 'Days to keep trying to send that question when it cannot be e-mailed', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_org_choice_wait_days_help', 'When the only member of an organisation is erased, they are asked by e-mail what should happen to it. With no answer by then, its details are removed. From 1 to 365 days.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_org_choice_wait_days_label', 'Days a person has to answer the e-mailed question about their organisation', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_stale_warning_hours_help', 'With an hourly timer, 3 allows for one or two late or missed runs. From 1 to 168 hours.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.period_stale_warning_hours_label', 'Warn when no run has been recorded for this many hours', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.periods_heading', 'Periods', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.periods_save', 'Save the periods', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.result_error', 'Finished with a problem', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.result_ok', 'Finished', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.result_partial', 'Stopped early: out of time, the rest is done next run', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.result_skipped', 'Not run: another run was still going', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_caption', 'The last runs, newest first. Times are UTC.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_counts', 'Counts', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_counts_show', 'Show counts', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_job', 'Jobs', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_result', 'Result', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_source', 'Started by', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_started', 'Started', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.runs_unreadable', 'The record of runs cannot be read. Apply migration 051 (web/_sql/migrations/051_scheduled_job_runs.sql) to the database.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.source_unspecified', 'Not stated', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.state_dry_run', 'Report-only', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.state_live', 'Really erases', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.state_off', 'Off', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.state_on', 'On', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.status_heading', 'Are the jobs running?', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.steps_heading', 'Steps for each method', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.steps_intro', 'Each one visits the same address once an hour and sends the token in a request header named {header}. Wherever a step says YOUR-TOKEN, put the token from the "Secret token" part of this page.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_actor', 'The account is saved.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_deletion_dry_run', 'Account erasure is back to report-only. Nothing is erased.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_deletion_live', 'From the next run, account erasure really erases accounts.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_deletion_live_waiting', 'Report-only is switched off. Nothing is erased yet, because timed jobs, account erasure or both are switched off. Once both are on, accounts are really erased.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_deletion_off', 'Account erasure is switched off.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_deletion_on', 'Account erasure is switched on.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_jobs_off', 'Timed jobs are switched off. Every timer call is now answered "not found".', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_jobs_on', 'Timed jobs are switched on. A timer that sends the right token can now start them.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_method', 'The method is saved. Follow its steps below.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_periods', 'The periods are saved.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_retention_off', 'The clean-up of old records is switched off.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_retention_on', 'The clean-up of old records is switched on.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_token_create', 'A new token has been made. Copy it now: it is shown below only this once.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.success_token_remove', 'The token is removed. Every timer call is now refused.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_deletion_heading', 'Account erasure', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_deletion_help', 'Carries out erasure requests once their {days}-day waiting period is over. Report-only records which requests it would carry out, in the activity log, and changes nothing.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_jobs_heading', 'Timed jobs (the secret address)', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_jobs_help', 'The main switch. While it is off, every call to the address is answered "not found" and no job runs from a timer.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_retention_heading', 'Clean-up of old records', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switch_retention_help', 'Removes expired data downloads and old sign-in sessions. Activity records are not changed because of their age unless a number of days has been set for that; none is set to start with. Form attempt records are removed after a day whatever this says.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switches_heading', 'Switches', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.switches_intro', 'Everything starts switched off. Each switch asks you to confirm it first. The account below is saved at once.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.title', 'Timed Jobs', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_create_button', 'Make a new token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_heading', 'Secret token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_legacy', 'A token set by hand in the database, the older way, is in use. Make a new token here to replace it: the new one is stored more safely, and the old one stops working.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_none', 'There is no token, so every timer call is refused.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_remove_button', 'Remove the token', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_screen', 'A token is in place. Only a form of it that cannot be turned back into the token is kept, so it cannot be shown again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.token_screen_dated', 'A token is in place, made on {date} (UTC). Only a form of it that cannot be turned back into the token is kept, so it cannot be shown again.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.warning_token_repeat', 'This form was sent twice. The new token was shown only in answer to the first time and cannot be shown again. If you do not have it, make another one.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_no_headers', 'If a service cannot send headers, it can send the token as a form field named token in a POST request instead. As a last resort, add &token=YOUR-TOKEN to the end of the address. That works, but the token is then written into the web server''s access log and the service''s own records, so prefer a header.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step1', 'Choose a web timer service that can send a request header of its own, for example cron-job.org, and make an account.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step2', 'Make a new job that visits this address:', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step3', 'Set it to run every hour.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step4', 'In the job''s advanced or header settings, add a header. Its name is below; its value is your token.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step5', 'Switch on its e-mails about failed runs, if it has them, and save.', 'Staff — timed jobs', 1),
('en-GB', 'timed_jobs.webcron_step6', 'Within the hour, reload this page. The newest run should say "Started by: Outside web timer".', 'Staff — timed jobs', 1);

-- -----------------------------------------------------------------------------
-- A database that imported this file before #253 keeps the old words, because
-- INSERT IGNORE never changes a row. Running the file again replaces each of
-- these four, but only where it still reads exactly as first seeded, so words
-- somebody has edited are kept. A second run changes nothing.
-- -----------------------------------------------------------------------------

-- New words for timed_jobs.confirm_retention_off_text.
UPDATE `tblTranslations`
   SET `translationValue` = 'Expired data download files are no longer removed by it, and any number of days set for removing details from activity records, or for deleting them, is not applied until it is switched on again. Form attempt records are still removed after a day.'
 WHERE `localeCode` = 'en-GB'
   AND `translationKey` = 'timed_jobs.confirm_retention_off_text'
   AND `translationValue` = 'Old records are kept until it is switched on again, so the privacy policy''s promises about how long they are kept are not met meanwhile. Form attempt records are still removed after a day.';

-- New words for timed_jobs.confirm_retention_on_text.
UPDATE `tblTranslations`
   SET `translationValue` = 'On a new installation, switch this on only after the data moved from the old system has been checked (the launch checklist says how). It removes expired data download files and old sign-in sessions, and runs on each timer call and now and then on an ordinary page visit.'
 WHERE `localeCode` = 'en-GB'
   AND `translationKey` = 'timed_jobs.confirm_retention_on_text'
   AND `translationValue` = 'Visitor addresses and browser details in the activity log are blanked once they are older than the period the privacy policy states, and expired data downloads and old sign-in sessions are removed. It runs on each timer call and now and then on an ordinary page visit. Blanked details cannot be brought back.';

-- New words for timed_jobs.switch_retention_help.
UPDATE `tblTranslations`
   SET `translationValue` = 'Removes expired data downloads and old sign-in sessions. Activity records are not changed because of their age unless a number of days has been set for that; none is set to start with. Form attempt records are removed after a day whatever this says.'
 WHERE `localeCode` = 'en-GB'
   AND `translationKey` = 'timed_jobs.switch_retention_help'
   AND `translationValue` = 'Blanks visitor addresses and browser details in the activity log once they are older than the privacy policy allows, and removes expired data downloads and old sign-in sessions. Form attempt records are removed after a day whatever this says.';

-- New words for timed_jobs.confirm_deletion_off_text.
UPDATE `tblTranslations`
   SET `translationValue` = 'Erasure requests that fall due will wait, and the Privacy Policy says meanwhile that accounts are not being erased automatically. The law limits how long a request may wait, so do not leave it off for long.'
 WHERE `localeCode` = 'en-GB'
   AND `translationKey` = 'timed_jobs.confirm_deletion_off_text'
   AND `translationValue` = 'Erasure requests that fall due will wait. The privacy policy promises erasure within 30 days, so do not leave it off for long.';
