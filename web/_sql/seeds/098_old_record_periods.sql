-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: the periods for deleting old records (#346, D-062)
-- ============================================================================
--
-- Three settings the clean-up of old records reads, and the words for them on
-- the staff Timed Jobs page and in the Privacy Policy's retention table. A
-- global administrator changes the periods on the staff page. 0 means never.
--
-- WARNING: on a database where the clean-up is already switched on, applying
-- this file means its next run deletes fault records older than 90 days,
-- unaccepted invitations 30 days past expiry and cookie choice records older
-- than 6 years. What is deleted cannot be brought back. This file does not
-- switch the clean-up on.
--
-- Apply this file to every EXISTING database too. Without it nothing new is
-- deleted (a missing period means never), and the Privacy Policy and the staff
-- page show key names for the new words.
--
-- No table change: each of the three tables already has an index for its
-- delete. INSERT IGNORE, so it is safe to run more than once on MySQL and
-- MariaDB, and a period already chosen is kept.
--
-- The new "timed_jobs" words for the clean-up's tick box and its refusal
-- replace two rows of seed 092 (confirm_retention_on_check and
-- error_cleanup_not_confirmed), which are left in place, unused.
--
-- The new "network_notes" words replace the "other_notes" rows of seed 094,
-- which are left in place, unused.
--
-- ALL OF THE PRIVACY POLICY WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- Dependencies: 010_core_settings.sql and 035_translations.sql (schema),
-- 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #346
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each period once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
-- retention.error_log_days: 90 by default.
('retention.error_log_days', 'System', NULL, '90', '90',
 'Days after which the clean-up of old records deletes fault records (tblErrorLog). 0 means never (#346, D-062).',
 'integer', 0, 1),
-- retention.dead_invitation_days: 30 by default.
('retention.dead_invitation_days', 'System', NULL, '30', '30',
 'Days after its expiry date at which the clean-up of old records deletes an invitation that was not accepted, cancelled ones included. 0 means never (#346, D-062).',
 'integer', 0, 1),
-- retention.consent_record_years: 6 by default.
('retention.consent_record_years', 'System', NULL, '6', '6',
 'Years after which the clean-up of old records deletes a cookie choice record (tblConsentRecords), even a person''s most recent one. 0 means never (#346, D-062).',
 'integer', 0, 1);

-- Add each text once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The text for timed_jobs.confirm_retention_on_deletes_text.
('en-GB', 'timed_jobs.confirm_retention_on_deletes_text', 'It also deletes old records for good. Days fault records are kept: {error_days}. Days unaccepted invitations are kept after expiry: {invitation_days}. Years cookie choice records are kept: {consent_years}. 0 means never.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_retention_off_keeps_text.
('en-GB', 'timed_jobs.confirm_retention_off_keeps_text', 'Old fault records, unaccepted invitations and cookie choice records are no longer deleted either.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_cleanup_check.
('en-GB', 'timed_jobs.confirm_cleanup_check', 'I understand that this removes information or deletes old records for good, and that any data moved from the old system has been checked.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.error_cleanup_delete_not_confirmed.
('en-GB', 'timed_jobs.error_cleanup_delete_not_confirmed', 'Nothing changed. Tick the box to confirm that you understand information will be removed or old records deleted for good.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.error_periods_not_confirmed.
('en-GB', 'timed_jobs.error_periods_not_confirmed', 'Nothing has been saved. Confirm the shorter periods below and tick the box.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_periods_heading.
('en-GB', 'timed_jobs.confirm_periods_heading', 'Delete old records sooner?', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_periods_text.
('en-GB', 'timed_jobs.confirm_periods_text', 'The clean-up of old records is on. These shorter periods make it delete more records from its next run, and what is deleted cannot be brought back. 0 means never.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_periods_change.
('en-GB', 'timed_jobs.confirm_periods_change', '{label}: now {from}, new {to}.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_periods_check.
('en-GB', 'timed_jobs.confirm_periods_check', 'I understand that this deletes old records for good, and that any data moved from the old system has been checked.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_periods_button.
('en-GB', 'timed_jobs.confirm_periods_button', 'Yes, save the shorter periods', 'Staff — timed jobs', 1),
-- The text for timed_jobs.switch_retention_more.
('en-GB', 'timed_jobs.switch_retention_more', 'It also deletes old fault records, unaccepted invitations and cookie choice records, after the periods set further down this page.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_error_log_days_label.
('en-GB', 'timed_jobs.period_error_log_days_label', 'Days to keep fault records', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_error_log_days_help.
('en-GB', 'timed_jobs.period_error_log_days_help', 'The clean-up of old records deletes fault records older than this. What is deleted cannot be brought back. 0 means never. From 0 to 3650 days.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_dead_invitation_days_label.
('en-GB', 'timed_jobs.period_dead_invitation_days_label', 'Days to keep an invitation that was not accepted, after it expires', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_dead_invitation_days_help.
('en-GB', 'timed_jobs.period_dead_invitation_days_help', 'The clean-up of old records deletes expired and cancelled invitations this many days after their expiry date; the date of cancelling is not recorded. Accepted ones are kept. What is deleted cannot be brought back. 0 means never. From 0 to 3650 days.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_consent_record_years_label.
('en-GB', 'timed_jobs.period_consent_record_years_label', 'Years to keep records of cookie choices', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_consent_record_years_help.
('en-GB', 'timed_jobs.period_consent_record_years_help', 'The clean-up of old records deletes a record of a cookie choice older than this, even when it is the person''s most recent choice. What is deleted cannot be brought back. 0 means never. From 0 to 100 years.', 'Staff — timed jobs', 1),
-- The text for legal.privacy_retention_network_notes.
('en-GB', 'legal.privacy_retention_network_notes', 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of faults in the service and records of your cookie choices can also hold an IP address: their own rows say how long they are kept. Erasing your account removes your IP address from the ones that carry your account number. Records of requests to our API are deleted once they are more than {api_days} days old, by a clean-up that runs now and then while the API is being used.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_network_notes_api_kept.
('en-GB', 'legal.privacy_retention_network_notes_api_kept', 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of faults in the service and records of your cookie choices can also hold an IP address: their own rows say how long they are kept. Erasing your account removes your IP address from the ones that carry your account number. Records of requests to our API are not deleted automatically; erasing your account removes your IP address from the ones connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_label.
('en-GB', 'legal.privacy_retention_faults_label', 'Fault records', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_period.
('en-GB', 'legal.privacy_retention_faults_period', 'Days kept: {error_days}', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_period_pending.
('en-GB', 'legal.privacy_retention_faults_period_pending', 'No time limit at present', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_period_kept.
('en-GB', 'legal.privacy_retention_faults_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_notes.
('en-GB', 'legal.privacy_retention_faults_notes', 'A fault record, held in our database, can include your IP address, your account number, your browser details, the address you asked for, the address of the page that referred you and technical details of what went wrong. An automatic clean-up deletes a record once it is older than the number of days kept ({error_days}). The clean-up runs from time to time, so this can happen later than that. Erasing your account removes your IP address and account number from the fault records connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_notes_pending.
('en-GB', 'legal.privacy_retention_faults_notes_pending', 'A fault record, held in our database, can include your IP address, your account number, your browser details, the address you asked for, the address of the page that referred you and technical details of what went wrong. The automatic clean-up is not running at present, so these records are kept with no time limit at present. Erasing your account removes your IP address and account number from the fault records connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_faults_notes_kept.
('en-GB', 'legal.privacy_retention_faults_notes_kept', 'A fault record, held in our database, can include your IP address, your account number, your browser details, the address you asked for, the address of the page that referred you and technical details of what went wrong. These records are not deleted automatically. Erasing your account removes your IP address and account number from the fault records connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_label.
('en-GB', 'legal.privacy_retention_invitations_label', 'Organisation invitations', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_period.
('en-GB', 'legal.privacy_retention_invitations_period', 'Days kept after expiry: {invitation_days}', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_period_pending.
('en-GB', 'legal.privacy_retention_invitations_period_pending', 'No time limit at present', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_period_kept.
('en-GB', 'legal.privacy_retention_invitations_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_notes.
('en-GB', 'legal.privacy_retention_invitations_notes', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. An automatic clean-up deletes an invitation that was not accepted, including a cancelled one, once the number of days after its expiry date is more than the number shown ({invitation_days}). We do not record when an invitation was cancelled, so the expiry date is used for those too. The clean-up runs from time to time, so this can happen later than that. Accepted invitations are kept with no time limit. The activity log may also note that an invitation was sent, with the email address: see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_notes_pending.
('en-GB', 'legal.privacy_retention_invitations_notes_pending', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. The automatic clean-up is not running at present, so these records are kept with no time limit at present. Accepted invitations are kept with no time limit. The activity log may also note that an invitation was sent, with the email address: see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_invitations_notes_kept.
('en-GB', 'legal.privacy_retention_invitations_notes_kept', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. Invitations are not deleted automatically, whether or not they were accepted. The activity log may also note that an invitation was sent, with the email address: see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_label.
('en-GB', 'legal.privacy_retention_consent_label', 'Cookie choice records', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_period.
('en-GB', 'legal.privacy_retention_consent_period', 'Years kept: {consent_years}', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_period_pending.
('en-GB', 'legal.privacy_retention_consent_period_pending', 'No time limit at present', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_period_kept.
('en-GB', 'legal.privacy_retention_consent_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_notes.
('en-GB', 'legal.privacy_retention_consent_notes', 'A record of a cookie choice holds which kind, your answer, when, when it expires, how you made the choice, the version of our notice, the region detected for you, a session ID, your account number if you were signed in, and your IP address and browser details. An automatic clean-up deletes a record once it is older than the number of years kept ({consent_years}), even if it is your most recent choice; you may then be asked again. The clean-up runs from time to time, so this can happen later than that. Erasing your account removes your IP address, browser details and session ID from the records that carry your account number; a choice made while you were signed out is not connected to your account and is not changed. The activity log may also note a choice: see the activity log row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_notes_pending.
('en-GB', 'legal.privacy_retention_consent_notes_pending', 'A record of a cookie choice holds which kind, your answer, when, when it expires, how you made the choice, the version of our notice, the region detected for you, a session ID, your account number if you were signed in, and your IP address and browser details. The automatic clean-up is not running at present, so these records are kept with no time limit at present. Erasing your account removes your IP address, browser details and session ID from the records that carry your account number; a choice made while you were signed out is not connected to your account and is not changed. The activity log may also note a choice: see the activity log row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_consent_notes_kept.
('en-GB', 'legal.privacy_retention_consent_notes_kept', 'A record of a cookie choice holds which kind, your answer, when, when it expires, how you made the choice, the version of our notice, the region detected for you, a session ID, your account number if you were signed in, and your IP address and browser details. These records are not deleted automatically. Erasing your account removes your IP address, browser details and session ID from the records that carry your account number; a choice made while you were signed out is not connected to your account and is not changed. The activity log may also note a choice: see the activity log row.', 'Legal — Privacy Policy', 1);
