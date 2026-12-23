-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: Privacy Policy words for masked addresses in logs (#347)
-- ============================================================================
--
-- New log records hold a shortened form of an e-mail address, so the retention
-- table's rows for the activity log and invitations change. They replace rows
-- of seeds 094 and 098, so this file updates a row that already exists. A
-- wording edited by hand for these keys is overwritten.
--
-- ALL OF THE PRIVACY POLICY WORDING NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- Safe to run more than once on MySQL and MariaDB. Without it the page keeps
-- the older wording.
--
-- Dependencies: 094_privacy_retention_translations.sql, 098_old_record_periods.sql.
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each text, or replace the older one.
INSERT INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The words for legal.privacy_retention_activity_notes_kept.
('en-GB', 'legal.privacy_retention_activity_notes_kept', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records are not deleted automatically. Apart from the IP address and browser details, covered in the row above, they are kept with no time limit. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_activity_notes_kept_all.
('en-GB', 'legal.privacy_retention_activity_notes_kept_all', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records, including the IP address and browser details, are kept with no time limit: they are not deleted automatically, and nothing is removed from them because of their age. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_activity_notes_purged.
('en-GB', 'legal.privacy_retention_activity_notes_purged', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. The scheduled clean-up deletes them once the whole day they were made on is more than {purge_days} days old, so a record can stay a little longer. The number of clicks on each link on each day is saved first. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_invitations_notes.
('en-GB', 'legal.privacy_retention_invitations_notes', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. An automatic clean-up deletes an invitation that was not accepted, including a cancelled one, once the number of days after its expiry date is more than the number shown ({invitation_days}). We do not record when an invitation was cancelled, so the expiry date is used for those too. The clean-up runs from time to time, so this can happen later than that. Accepted invitations are kept with no time limit. The activity log may also note that an invitation was sent, with a shortened form of the email address (older records may hold it in full): see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_invitations_notes_pending.
('en-GB', 'legal.privacy_retention_invitations_notes_pending', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. The automatic clean-up is not running at present, so these records are kept with no time limit at present. Accepted invitations are kept with no time limit. The activity log may also note that an invitation was sent, with a shortened form of the email address (older records may hold it in full): see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_invitations_notes_kept.
('en-GB', 'legal.privacy_retention_invitations_notes_kept', 'An invitation to join an organisation holds the email address it was sent to, the role offered and who sent it. Invitations are not deleted automatically, whether or not they were accepted. The activity log may also note that an invitation was sent, with a shortened form of the email address (older records may hold it in full): see the activity log row. Erasing your account deletes the invitations sent to your email address.', 'Legal — Privacy Policy', 1)
-- A row already there takes the new words.
ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);
