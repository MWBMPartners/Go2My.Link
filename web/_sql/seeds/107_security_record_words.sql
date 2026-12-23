-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- ============================================================================
-- Go2My.Link — Seed: Privacy Policy words for security records (#348)
-- ============================================================================
--
-- Failed sign-ins for addresses with no account are now recorded, and security
-- records are written even when activity logging is switched off. The activity
-- log rows of the retention table say so. They replace rows of seed 103, so
-- this file updates rows that already exist. A wording edited by hand for
-- these keys is overwritten.
--
-- ⚖️ THIS WORDING IS NEW AND NEEDS THE OWNER'S LEGAL REVIEW (D-014).
--
-- Safe to run more than once on MySQL and MariaDB. Without it the page keeps
-- the older wording. No table change.
--
-- Dependencies: 103_masked_log_address_words.sql.
-- ============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each text, or replace the older one.
INSERT INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The words for legal.privacy_retention_activity_notes_kept.
('en-GB', 'legal.privacy_retention_activity_notes_kept', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records are not deleted automatically. Apart from the IP address and browser details, covered in the row above, they are kept with no time limit. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. Security events (such as failed sign-ins, including those using an address that has no account and so no account number, cases where a form''s security check failed, and reached limits) are also recorded when general activity logging is switched off or your browser asks not to be tracked; those records then leave out the page you came from, your browser details and your location, but keep your IP address. Repeats from one connection are not all recorded. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_activity_notes_kept_all.
('en-GB', 'legal.privacy_retention_activity_notes_kept_all', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records, including the IP address and browser details, are kept with no time limit: they are not deleted automatically, and nothing is removed from them because of their age. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. Security events (such as failed sign-ins, including those using an address that has no account and so no account number, cases where a form''s security check failed, and reached limits) are also recorded when general activity logging is switched off or your browser asks not to be tracked; those records then leave out the page you came from, your browser details and your location, but keep your IP address. Repeats from one connection are not all recorded. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The words for legal.privacy_retention_activity_notes_purged.
('en-GB', 'legal.privacy_retention_activity_notes_purged', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. The scheduled clean-up deletes them once the whole day they were made on is more than {purge_days} days old, so a record can stay a little longer. The number of clicks on each link on each day is saved first. Records of signing up and signing in hold the account number and sometimes a shortened form of the email address used: the first unaccented letter or digit before the @ sign (if there is one), the domain and, normally, a code that lets account erasure find it. Records made before this was introduced may hold the address in full. Security events (such as failed sign-ins, including those using an address that has no account and so no account number, cases where a form''s security check failed, and reached limits) are also recorded when general activity logging is switched off or your browser asks not to be tracked; those records then leave out the page you came from, your browser details and your location, but keep your IP address. Repeats from one connection are not all recorded. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1)
ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);
