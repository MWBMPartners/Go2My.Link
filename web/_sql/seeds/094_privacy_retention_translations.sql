-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the Privacy Policy's retention wording (#253)
-- =============================================================================
-- The words of Section 7 (data retention) and of the IP address line in
-- Section 2.2. The numbers in them ({ip_days}, {purge_days}, {grace_days},
-- {export_hours}, {api_days}) are filled in by the page from the same settings
-- the clean-up job reads (web/_functions/legal_facts.php), which also picks
-- between the wordings: details removed by age (no ending), a period set but
-- the clean-up switched off or nothing able to start it ("_pending"), no period
-- set so nothing is removed ("_kept" and "_kept_all"), whole records being
-- deleted ("_purged") and accounts not being erased ("_waiting"). The choice
-- comes from the settings only, so every copy of the site, which share one
-- database, says the same.
--
-- Activity records are NOT anonymised by age (D-065): the period is 0, so a new
-- install, and an existing one after migration 052, shows the "_kept" wordings.
-- A new install has account erasure OFF, so it shows "_waiting" for that.
--
-- The older rows these replace (legal.privacy_s2_usage_ip and the
-- legal.privacy_s7_* period and note rows) are left in place, unused: seeds
-- never overwrite an existing translation.
--
-- ALL OF THIS WORDING NEEDS THE OWNER'S LEGAL REVIEW before launch (D-014).
--
-- No table change. INSERT IGNORE, so it is safe to run more than once on MySQL
-- and MariaDB. An EXISTING database needs this file too; without it the Privacy
-- Policy shows key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql (en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #253
-- =============================================================================

-- Choose the database.
USE `mwtools_Go2MyLink`;

-- Add each text once; a row that already exists is left as it is.
INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- The text for legal.privacy_retention_ip_collected.
('en-GB', 'legal.privacy_retention_session_notes', 'Signing out ends the session at once. The record of it is deleted later by an automatic clean-up.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_retention_ip_collected', 'IP address, kept with the record of a click or other action and removed by an automatic clean-up once that record is more than {ip_days} days old. The country, region and city worked out from the address when a short link is clicked are kept. Some other records keep an IP address for longer: see Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_nogeo.
('en-GB', 'legal.privacy_retention_ip_collected_nogeo', 'IP address, kept with the record of a click or other action and removed by an automatic clean-up once that record is more than {ip_days} days old. Some other records keep an IP address for longer: see Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_pending.
('en-GB', 'legal.privacy_retention_ip_collected_pending', 'IP address, kept with the record of a click or other action. The automatic clean-up is not running at present, so it is kept there, with your browser details, with no time limit. The country, region and city worked out from the address when a short link is clicked are kept. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_pending_nogeo.
('en-GB', 'legal.privacy_retention_ip_collected_pending_nogeo', 'IP address, kept with the record of a click or other action. The automatic clean-up is not running at present, so it is kept there, with your browser details, with no time limit. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_kept.
('en-GB', 'legal.privacy_retention_ip_collected_kept', 'IP address, kept with your browser details in the record of a click or other action, such as signing up or signing in, with no time limit. Neither is removed because of the age of the record. The country, region and city worked out from the address when a short link is clicked are kept. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_kept_nogeo.
('en-GB', 'legal.privacy_retention_ip_collected_kept_nogeo', 'IP address, kept with your browser details in the record of a click or other action, such as signing up or signing in, with no time limit. Neither is removed because of the age of the record. Erasing your account removes your IP address and browser details from the records connected to you. Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_purged.
('en-GB', 'legal.privacy_retention_ip_collected_purged', 'IP address, kept with your browser details in the record of a click or other action for as long as that record is kept: it is deleted about {purge_days} days after it was made (see Section 7). The country, region and city worked out from the address when a short link is clicked are kept. Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_ip_collected_purged_nogeo.
('en-GB', 'legal.privacy_retention_ip_collected_purged_nogeo', 'IP address, kept with your browser details in the record of a click or other action for as long as that record is kept: it is deleted about {purge_days} days after it was made (see Section 7). Other records that hold an IP address are described in Section 7.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_account_period.
('en-GB', 'legal.privacy_retention_account_period', 'Duration of account + at least {grace_days} days', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_account_period_waiting.
('en-GB', 'legal.privacy_retention_account_period_waiting', 'Until your account is erased', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_account_notes.
('en-GB', 'legal.privacy_retention_account_notes', 'After you ask us to close your account there is a {grace_days}-day grace period in which you can cancel. Once your request is at least {grace_days} days old, a scheduled job erases your account when it next runs. It takes a limited number of requests each time, so this can be later. Your name, email address, username, password, sign-in sessions, API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details recorded about you are removed. Records of what was done with your account, such as sign-ins and changes, are kept only with everything that identifies you removed. We keep a record that you accepted or refused cookies (which kind, when, and under which version of our notice), without your IP address or browser details, so that we can show we asked you properly. We also keep the record of your request to be erased. If you are the only member of an organisation, you choose whether its name, description, notes, web addresses and custom domains are removed or kept. If you were not asked when you made your request, we e-mail you a one-off link to choose when your account is erased, and if you do not answer in the time given in that e-mail, they are removed. Its links are kept, with any QR codes connected to them; only the links you chose to keep working stay on, for the time you chose, and all its other links are switched off. Its custom domains stay while any of its links still works; after that, a custom domain is kept only as a blocked entry, so it shows "not found" and nobody else can claim it. What happens to your short links is described in the next row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_account_notes_waiting.
('en-GB', 'legal.privacy_retention_account_notes_waiting', 'After you ask us to close your account there is a {grace_days}-day grace period in which you can cancel. Accounts are not being erased automatically at present, so after that period your request waits and your account is kept until erasure is running. When your account is erased: Your name, email address, username, password, sign-in sessions, API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details recorded about you are removed. Records of what was done with your account, such as sign-ins and changes, are kept only with everything that identifies you removed. We keep a record that you accepted or refused cookies (which kind, when, and under which version of our notice), without your IP address or browser details, so that we can show we asked you properly. We also keep the record of your request to be erased. If you are the only member of an organisation, you choose whether its name, description, notes, web addresses and custom domains are removed or kept. If you were not asked when you made your request, we e-mail you a one-off link to choose when your account is erased, and if you do not answer in the time given in that e-mail, they are removed. Its links are kept, with any QR codes connected to them; only the links you chose to keep working stay on, for the time you chose, and all its other links are switched off. Its custom domains stay while any of its links still works; after that, a custom domain is kept only as a blocked entry, so it shows "not found" and nobody else can claim it. What happens to your short links is described in the next row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_urls_period.
('en-GB', 'legal.privacy_retention_urls_period', 'No automatic time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_urls.
('en-GB', 'legal.privacy_retention_urls', 'You can set an expiry date on a short link. After that date the link stops working, but it is not deleted automatically.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_period.
('en-GB', 'legal.privacy_retention_clicks_period', '{ip_days} days with the IP address and browser details, then without them', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_period_pending.
('en-GB', 'legal.privacy_retention_clicks_period_pending', 'No time limit at present', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_period_kept.
('en-GB', 'legal.privacy_retention_clicks_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_period_purged.
('en-GB', 'legal.privacy_retention_clicks_period_purged', 'About {purge_days} days', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_notes.
('en-GB', 'legal.privacy_retention_clicks_notes', 'Once a click record is more than {ip_days} days old, an automatic clean-up removes its IP address and browser details (the user agent text your browser sends). The clean-up runs from time to time, so this can happen later than that. The rest of the record is kept, including the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. The next row says how long the record itself is kept.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_notes_pending.
('en-GB', 'legal.privacy_retention_clicks_notes_pending', 'The automatic clean-up is not running at present. Click records, including the IP address and browser details (the user agent text your browser sends), are kept with no time limit. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. Erasing your account removes your IP address and browser details from the records connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_notes_kept.
('en-GB', 'legal.privacy_retention_clicks_notes_kept', 'Click records, including the IP address and browser details (the user agent text your browser sends), are kept with no time limit. Nothing is removed from them because of their age. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. Erasing your account removes your IP address and browser details from the records connected to you.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_clicks_notes_purged.
('en-GB', 'legal.privacy_retention_clicks_notes_purged', 'Click records keep their IP address and browser details (the user agent text your browser sends) for as long as the record is kept. Nothing is removed from a record before the whole record is deleted. A record also holds the date and time, the short link and where it led, the page you came from, the browser and operating system names and versions, the type of device, any country, region and city recorded at the time, and any account number or other details recorded with it. The next row says how long the record itself is kept.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_activity_period_kept.
('en-GB', 'legal.privacy_retention_activity_period_kept', 'No time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_activity_notes_kept.
('en-GB', 'legal.privacy_retention_activity_notes_kept', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records are not deleted automatically. Apart from the IP address and browser details, covered in the row above, they are kept with no time limit. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_activity_notes_kept_all.
('en-GB', 'legal.privacy_retention_activity_notes_kept_all', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. These records, including the IP address and browser details, are kept with no time limit: they are not deleted automatically, and nothing is removed from them because of their age. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_activity_period_purged.
('en-GB', 'legal.privacy_retention_activity_period_purged', 'About {purge_days} days', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_activity_notes_purged.
('en-GB', 'legal.privacy_retention_activity_notes_purged', 'Click records and records of actions such as signing up, signing in or changing a link are held in one log. The scheduled clean-up deletes them once the whole day they were made on is more than {purge_days} days old, so a record can stay a little longer. The number of clicks on each link on each day is saved first. Records of signing up and signing in hold the account number and sometimes the email address used. If your account is erased, the details that identify you are removed as described in the account data row.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_counts_label.
('en-GB', 'legal.privacy_retention_counts_label', 'Daily click counts', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_counts_period.
('en-GB', 'legal.privacy_retention_counts_period', 'No set time limit', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_counts.
('en-GB', 'legal.privacy_retention_counts', 'For a short link and a day (counted in UTC) we may store one total. It holds the organisation the link belongs to, the short code, the date, how many clicks left no detailed record (for example because your browser sent Do Not Track or Global Privacy Control, logging was switched off, or saving the record failed), how many clicks had their detailed record deleted by the clean-up, and when the total last changed. It holds no IP address, location, browser, device, referring page or account. These totals are not deleted.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_exports_label.
('en-GB', 'legal.privacy_retention_exports_label', 'Data export files', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_exports_period.
('en-GB', 'legal.privacy_retention_exports_period', 'Can be downloaded for {export_hours} hours', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_exports_notes.
('en-GB', 'legal.privacy_retention_exports_notes', 'After {export_hours} hours the file can no longer be downloaded, and the automatic clean-up then deletes it. We keep a record that you asked for it.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_exports_notes_pending.
('en-GB', 'legal.privacy_retention_exports_notes_pending', 'After {export_hours} hours the file can no longer be downloaded. The automatic clean-up does not delete it at present. We keep a record that you asked for it.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_other_label.
('en-GB', 'legal.privacy_retention_other_label', 'Other records holding an IP address', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_other_period.
('en-GB', 'legal.privacy_retention_other_period', 'Varies', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_other_notes.
('en-GB', 'legal.privacy_retention_other_notes', 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of your cookie choices, and records of faults in the service, are not deleted automatically; erasing your account removes your IP address from them. Records of requests to our API are deleted once they are more than {api_days} days old, by a clean-up that runs now and then while the API is being used.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_other_notes_api_kept.
('en-GB', 'legal.privacy_retention_other_notes_api_kept', 'Sign-in sessions are deleted some time after they expire. The IP address of your last sign-in is kept on your account until your next sign-in replaces it or your account is erased. Records of your cookie choices, records of faults in the service, and records of requests to our API are not deleted automatically; erasing your account removes your IP address from them.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_deletion.
('en-GB', 'legal.privacy_retention_deletion', 'You may request deletion of your data at any time (see Section 8). Once a request is at least {grace_days} days old, a scheduled job carries it out when it next runs. It takes a limited number of requests each time, so this can be later. This is subject to any legal obligations that require us to retain certain data.', 'Legal — Privacy Policy', 1),
-- The text for legal.privacy_retention_deletion_waiting.
('en-GB', 'legal.privacy_retention_deletion_waiting', 'You may request deletion of your data at any time (see Section 8). Requests are not being carried out automatically at present: after the {grace_days}-day period in which you can cancel, a request waits until erasure is running. This is subject to any legal obligations that require us to retain certain data.', 'Legal — Privacy Policy', 1);
