-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: saved contact-form messages (#352, D-067, D-073)
-- ============================================================================
--
-- The period after which the clean-up deletes saved messages (12 months; a
-- global administrator changes it on the staff Timed Jobs page; 0 means never),
-- and the words for the contact page, the staff Contact Messages page, the
-- Timed Jobs page and the Privacy Policy.
--
-- WARNING: on a database where the clean-up is already switched on, the next
-- run deletes saved messages older than 12 months. What is deleted cannot be
-- brought back. This file does not switch the clean-up on.
--
-- Apply this file to every EXISTING database, with migration
-- 055_contact_messages.sql (or this file's table is missing and the clean-up
-- reports a problem). Without this file saved messages are never deleted (a
-- missing period means never) and the pages show key names for the new words.
--
-- INSERT IGNORE, so it is safe to run more than once on MySQL and MariaDB, and
-- a period already chosen is kept.
--
-- THE PRIVACY POLICY WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- Dependencies: 010_core_settings.sql and 035_translations.sql (schema),
-- 005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #352
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add the period once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblSettings`
    (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
VALUES
-- retention.contact_message_months: 12 by default.
('retention.contact_message_months', 'System', NULL, '12', '12',
 'Months after which the clean-up of old records deletes saved contact form messages (tblContactMessages). 0 means never (#352, D-073).',
 'integer', 0, 1);

-- Add each text once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The text for contact.sent_not_saved.
('en-GB', 'contact.sent_not_saved', 'Your message has been sent to our team by email. We could not also save a copy on our website.', 'Contact form', 1),
-- The text for contact.saved_not_sent.
('en-GB', 'contact.saved_not_sent', 'We have saved your message, but we could not email it to our team. Our staff can read saved messages, but a reply may take longer. You do not need to send it again.', 'Contact form', 1),
-- The text for errors.contact_name_long.
('en-GB', 'errors.contact_name_long', 'Please shorten your name. It can be up to {max} characters.', 'Contact form', 1),
-- The text for errors.contact_subject_long.
('en-GB', 'errors.contact_subject_long', 'Please shorten the subject. It can be up to {max} characters.', 'Contact form', 1),
-- The text for errors.contact_message_long.
('en-GB', 'errors.contact_message_long', 'Please shorten your message. It can be up to {max} characters.', 'Contact form', 1),
-- The text for nav.staff_contact_messages.
('en-GB', 'nav.staff_contact_messages', 'Staff: contact messages', 'Navigation', 1),
-- The text for staff_messages.back.
('en-GB', 'staff_messages.back', 'Back to the list', 'Staff — contact messages', 1),
-- The text for staff_messages.button_delete.
('en-GB', 'staff_messages.button_delete', 'Delete', 'Staff — contact messages', 1),
-- The text for staff_messages.button_handled.
('en-GB', 'staff_messages.button_handled', 'Mark as handled', 'Staff — contact messages', 1),
-- The text for staff_messages.cancel.
('en-GB', 'staff_messages.cancel', 'Cancel', 'Staff — contact messages', 1),
-- The text for staff_messages.confirm_button.
('en-GB', 'staff_messages.confirm_button', 'Yes, delete it', 'Staff — contact messages', 1),
-- The text for staff_messages.confirm_heading.
('en-GB', 'staff_messages.confirm_heading', 'Delete this message?', 'Staff — contact messages', 1),
-- The text for staff_messages.confirm_text.
('en-GB', 'staff_messages.confirm_text', 'The saved message is deleted for good. The copy sent by e-mail is not affected.', 'Staff — contact messages', 1),
-- The text for staff_messages.count.
('en-GB', 'staff_messages.count', 'Saved messages: {count}', 'Staff — contact messages', 1),
-- The text for staff_messages.denied_heading.
('en-GB', 'staff_messages.denied_heading', 'Access Denied', 'Staff — contact messages', 1),
-- The text for staff_messages.denied_text.
('en-GB', 'staff_messages.denied_text', 'You do not have permission to see this page.', 'Staff — contact messages', 1),
-- The text for staff_messages.description.
('en-GB', 'staff_messages.description', 'Staff only: read the messages sent with the contact form.', 'Staff — contact messages', 1),
-- The text for staff_messages.email_failed.
('en-GB', 'staff_messages.email_failed', 'The e-mail failed', 'Staff — contact messages', 1),
-- The text for staff_messages.email_pending.
('en-GB', 'staff_messages.email_pending', 'E-mail result not recorded', 'Staff — contact messages', 1),
-- The text for staff_messages.email_sent.
('en-GB', 'staff_messages.email_sent', 'E-mailed to the team', 'Staff — contact messages', 1),
-- The text for staff_messages.empty.
('en-GB', 'staff_messages.empty', 'There are no saved messages.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_failed.
('en-GB', 'staff_messages.error_failed', 'The message could not be changed. Please try again.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_invalid.
('en-GB', 'staff_messages.error_invalid', 'That change is not known.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_no_change.
('en-GB', 'staff_messages.error_no_change', 'Nothing changed: the message was already handled, or no longer exists.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_not_found.
('en-GB', 'staff_messages.error_not_found', 'That message could not be found. It may have been deleted.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_session.
('en-GB', 'staff_messages.error_session', 'Your session has expired. Please try again.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_test_copy.
('en-GB', 'staff_messages.error_test_copy', 'Nothing changed. This is not the live copy of the site, so messages can only be read here. Make changes on the live site.', 'Staff — contact messages', 1),
-- The text for staff_messages.error_unreadable.
('en-GB', 'staff_messages.error_unreadable', 'The messages cannot be read. Check that migration 055 has been applied to the database.', 'Staff — contact messages', 1),
-- The text for staff_messages.from_test_copy.
('en-GB', 'staff_messages.from_test_copy', 'Sent from a test site', 'Staff — contact messages', 1),
-- The text for staff_messages.handled_on.
('en-GB', 'staff_messages.handled_on', 'Handled on {date} by {who}', 'Staff — contact messages', 1),
-- The text for staff_messages.intro.
('en-GB', 'staff_messages.intro', 'Staff only. Messages sent with the contact form, newest first.', 'Staff — contact messages', 1),
-- The text for staff_messages.label_delivery.
('en-GB', 'staff_messages.label_delivery', 'E-mail', 'Staff — contact messages', 1),
-- The text for staff_messages.label_email.
('en-GB', 'staff_messages.label_email', 'Email address', 'Staff — contact messages', 1),
-- The text for staff_messages.label_message.
('en-GB', 'staff_messages.label_message', 'Message', 'Staff — contact messages', 1),
-- The text for staff_messages.label_name.
('en-GB', 'staff_messages.label_name', 'Name', 'Staff — contact messages', 1),
-- The text for staff_messages.label_received.
('en-GB', 'staff_messages.label_received', 'Received', 'Staff — contact messages', 1),
-- The text for staff_messages.label_source.
('en-GB', 'staff_messages.label_source', 'Source', 'Staff — contact messages', 1),
-- The text for staff_messages.label_status.
('en-GB', 'staff_messages.label_status', 'Status', 'Staff — contact messages', 1),
-- The text for staff_messages.newer.
('en-GB', 'staff_messages.newer', 'Newer', 'Staff — contact messages', 1),
-- The text for staff_messages.no_subject.
('en-GB', 'staff_messages.no_subject', '(no subject)', 'Staff — contact messages', 1),
-- The text for staff_messages.older.
('en-GB', 'staff_messages.older', 'Older', 'Staff — contact messages', 1),
-- The text for staff_messages.page_of.
('en-GB', 'staff_messages.page_of', 'Page {page} of {pages}', 'Staff — contact messages', 1),
-- The text for staff_messages.pages_label.
('en-GB', 'staff_messages.pages_label', 'Pages of messages', 'Staff — contact messages', 1),
-- The text for staff_messages.status_handled.
('en-GB', 'staff_messages.status_handled', 'Handled', 'Staff — contact messages', 1),
-- The text for staff_messages.status_open.
('en-GB', 'staff_messages.status_open', 'Not handled', 'Staff — contact messages', 1),
-- The text for staff_messages.success_deleted.
('en-GB', 'staff_messages.success_deleted', 'The message is deleted.', 'Staff — contact messages', 1),
-- The text for staff_messages.success_handled.
('en-GB', 'staff_messages.success_handled', 'The message is marked as handled.', 'Staff — contact messages', 1),
-- The text for staff_messages.test_copy_notice.
('en-GB', 'staff_messages.test_copy_notice', 'This is not the live copy of the site. Messages can be read here, but not changed.', 'Staff — contact messages', 1),
-- The text for staff_messages.title.
('en-GB', 'staff_messages.title', 'Contact Messages', 'Staff — contact messages', 1),
-- The text for staff_messages.warning_not_logged.
('en-GB', 'staff_messages.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.', 'Staff — contact messages', 1),
-- The text for timed_jobs.period_contact_message_months_label.
('en-GB', 'timed_jobs.period_contact_message_months_label', 'Months to keep saved contact form messages', 'Staff — timed jobs', 1),
-- The text for timed_jobs.period_contact_message_months_help.
('en-GB', 'timed_jobs.period_contact_message_months_help', 'The clean-up of old records deletes saved contact form messages older than this, whether or not they are marked handled. The copy sent by e-mail is not affected. What is deleted cannot be brought back. 0 means never. From 0 to 1200 months.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_retention_on_contact_text.
('en-GB', 'timed_jobs.confirm_retention_on_contact_text', 'Months saved contact form messages are kept: {contact_months}. 0 means never.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.confirm_retention_off_contact_text.
('en-GB', 'timed_jobs.confirm_retention_off_contact_text', 'Old saved contact form messages are no longer deleted either.', 'Staff — timed jobs', 1),
-- The text for timed_jobs.switch_retention_contact.
('en-GB', 'timed_jobs.switch_retention_contact', 'It also deletes old saved contact form messages, after the period set there.', 'Staff — timed jobs', 1),
-- The text for legal.privacy_s2_contact_title.
('en-GB', 'legal.privacy_s2_contact_title', 'Contact Form Messages', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_s2_contact_desc.
('en-GB', 'legal.privacy_s2_contact_desc', 'When you send us a message with the contact form, we collect your name, email address, subject (if you give one) and message. We email it to our team and also save a copy, so that we can read it and reply. Our global administrators can read saved messages. Section 7 says how long they are kept.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_label.
('en-GB', 'legal.privacy_retention_messages_label', 'Contact form messages', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_period.
('en-GB', 'legal.privacy_retention_messages_period', 'Months kept: {contact_months}', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_period_pending.
('en-GB', 'legal.privacy_retention_messages_period_pending', 'No time limit at present', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_period_kept.
('en-GB', 'legal.privacy_retention_messages_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_notes.
('en-GB', 'legal.privacy_retention_messages_notes', 'A contact form message holds the name, email address, subject and message you typed, when it was received, whether it was emailed to our team, whether our staff have marked it handled, and which copy of the site (live or test) took it. We do not store your IP address or browser details with it. An automatic clean-up deletes a saved message once it is older than the number of months kept ({contact_months}). The clean-up runs from time to time, so this can happen later than that. Our staff can also delete a message. Erasing your account deletes the saved messages sent from your account''s confirmed email address. The copy sent by email to our team is not deleted by these steps.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_notes_pending.
('en-GB', 'legal.privacy_retention_messages_notes_pending', 'A contact form message holds the name, email address, subject and message you typed, when it was received, whether it was emailed to our team, whether our staff have marked it handled, and which copy of the site (live or test) took it. We do not store your IP address or browser details with it. The automatic clean-up is not running at present, so saved messages are kept with no time limit at present. Our staff can also delete a message. Erasing your account deletes the saved messages sent from your account''s confirmed email address. The copy sent by email to our team is not deleted by these steps.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_messages_notes_kept.
('en-GB', 'legal.privacy_retention_messages_notes_kept', 'A contact form message holds the name, email address, subject and message you typed, when it was received, whether it was emailed to our team, whether our staff have marked it handled, and which copy of the site (live or test) took it. We do not store your IP address or browser details with it. Saved messages are not deleted automatically. Our staff can also delete a message. Erasing your account deletes the saved messages sent from your account''s confirmed email address. The copy sent by email to our team is not deleted by these steps.', 'Legal — Privacy Policy', 1);
