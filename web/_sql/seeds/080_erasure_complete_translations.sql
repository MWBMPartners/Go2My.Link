-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: what account erasure removes and keeps (#247)
-- =============================================================================
-- Account erasure now removes the person's personal data from every place it
-- was left behind before (web/_functions/data_rights.php,
-- g2ml_anonymiseUserData()). The wording changes to say so:
--
--   - the Privacy Policy's retention row for account data, which said only
--     that the name and sign-in details are removed, and its short-links row,
--     which now says that every link keeps its short code and destination
--     address, even when switched off (owner decision D-030);
--   - a new line on the Delete Account page saying which records are kept,
--     with nothing that identifies the person, and one saying that switched-off
--     links keep their addresses (D-030);
--   - the organisation question on the Delete Account page, asked only of a
--     person who is the only member of an organisation (D-031), with its
--     options, notes, error message and the summary shown while the request
--     waits, and what happens to that organisation's links and custom domains
--     (D-039, D-041);
--   - the one-off page and e-mail that ask a person who was never asked
--     (D-040), and the Delete Account line that says so.
--
-- It also adds three System settings a global administrator can change
-- (ON DUPLICATE KEY UPDATE keeps a value already chosen):
--   gdpr.org_choice_wait_days                (30)  days to answer the e-mail
--   gdpr.org_choice_send_retry_days          (7)   days to retry an e-mail
--                                                   that cannot be sent
--   security.org_choice_max_per_ip_per_hour  (10)  visits to that page per
--                                                   IP address per hour
--
-- All of it is NEW legal wording and needs the owner's legal review before
-- launch (PRE_LAUNCH_CHECKLIST.md A3 and A35).
--
-- Changed wording uses new key names, so INSERT IGNORE is enough. The old keys
-- legal.privacy_s7_account_notes_links and legal.privacy_s7_urls_erasure
-- (seed 077) stay in place but are no longer used.
--
-- Apply this file to an EXISTING database too. Without it those places show key
-- names instead of words. Safe to run more than once.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql (tblTranslations, en-GB).
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @version    1.0.0
-- @since      v1.2.0 — Phase 8 (#247)
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('gdpr.org_choice_wait_days', 'System', NULL, '30', '30',
 'Days a person being erased has to answer the e-mailed question about an organisation they were the only member of (#247, decision D-040). With no answer by then, the organisation''s details are removed by the scheduled job. Between 1 and 365.',
 'integer', 0, 1),
('gdpr.org_choice_send_retry_days', 'System', NULL, '7', '7',
 'Days to keep retrying the e-mail that asks a person being erased about their organisation when it cannot be sent (#247, decision D-047). While retrying, that person''s erasure waits; afterwards the account is erased anyway, the question counts as unanswered, and the details are removed after gdpr.org_choice_wait_days. Between 1 and 90.',
 'integer', 0, 1),
('security.org_choice_max_per_ip_per_hour', 'System', NULL, '10', '10',
 'How many times one IP address may open or submit the one-off organisation-choice page (go2my.link/organisation-choice) in an hour (#247). 0 means no limit.',
 'integer', 0, 1)
ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'delete.warning_kept_records', 'A few records are kept with nothing that identifies you: the record of your request to be erased, your cookie choices (without your IP address or browser details), and counts of activity and clicks that cannot be connected to you.', 'Delete account page', 1),
('en-GB', 'legal.privacy_s7_account_notes_erasure', 'After you ask us to close your account there is a 30-day grace period in which you can cancel. We then erase your account. Your name, email address, username, password, sign-in sessions, API keys, any notes our staff wrote about you, and the internet (IP) addresses and browser details recorded about you are removed. Records of what was done with your account, such as sign-ins and changes, are kept only with everything that identifies you removed. We keep a record that you accepted or refused cookies (which kind, when, and under which version of our notice), without your IP address or browser details, so that we can show we asked you properly. We also keep the record of your request to be erased. If you are the only member of an organisation, you choose whether its name, description, notes, web addresses and custom domains are removed or kept. If you were not asked when you made your request, we e-mail you a one-off link to choose when your account is erased, and if you do not answer in the time given in that e-mail, they are removed. Its links are kept, with any QR codes connected to them; only the links you chose to keep working stay on, for the time you chose, and all its other links are switched off. Its custom domains stay while any of its links still works; after that, a custom domain is kept only as a blocked entry, so it shows "not found" and nobody else can claim it. What happens to your short links is described in the next row.', 'Legal — Privacy Policy', 1),
('en-GB', 'delete.links_address_note', 'Every link keeps its short code and the address it points to, including a link that is switched off, so check that those addresses contain nothing personal.', 'Delete account page', 1),
('en-GB', 'delete.org_legend', 'What should happen to your organisation {orgName}?', 'Delete account page', 1),
('en-GB', 'delete.org_help', 'You are its only active member, so you decide what happens to its details when your account is erased: its name, description, notes, web addresses and custom domains.', 'Delete account page', 1),
('en-GB', 'delete.org_option_remove', 'Remove its details (default)', 'Delete account page', 1),
('en-GB', 'delete.org_option_keep', 'Keep its details', 'Delete account page', 1),
('en-GB', 'delete.org_domains_note', 'Its links are kept, with any QR codes connected to them. Only the links you chose to keep working stay on, for the time you chose; all its other links are switched off. Its custom domains stay while any of its short links still works, so those links keep working; after that, a custom domain is kept only as a blocked entry, so visits to it show "not found" and nobody else can claim it.', 'Delete account page', 1),
('en-GB', 'delete.org_recheck_note', 'If somebody else becomes an active member before your account is erased, the organisation stays with them and nothing about it changes.', 'Delete account page', 1),
('en-GB', 'delete.org_error_invalid', 'Please choose what should happen to your organisation''s details.', 'Delete account page', 1),
('en-GB', 'delete.org_summary_remove', 'Your organisation''s details are removed when your account is erased, if you are still its only member then.', 'Delete account page', 1),
('en-GB', 'delete.org_summary_keep', 'Your organisation''s details are kept when your account is erased.', 'Delete account page', 1),
('en-GB', 'legal.privacy_s7_urls_erasure_addresses', 'When your account is erased your links are switched off, unless you chose to keep them working for 30 days, 90 days, 1 year or for ever. Every link is disconnected from your account and its title and notes are removed. Its short code and the address it points to are kept, including for a link that is switched off. Links belonging to an organisation with other active members stay with that organisation.', 'Legal — Privacy Policy', 1),
('en-GB', 'delete.warning_org_later', 'If you are the only member of an organisation when your account is erased and we have not asked you what should happen to its details, we e-mail you a one-off link to choose. If you do not answer within {days} days, the details are removed.', 'Delete account page', 1),
('en-GB', 'org_choice.title', 'Your organisation', 'Organisation choice page', 1),
('en-GB', 'org_choice.description', 'Choose what happens to the details of your organisation.', 'Organisation choice page', 1),
('en-GB', 'org_choice.heading', 'Your organisation', 'Organisation choice page', 1),
('en-GB', 'org_choice.form_heading', 'What should happen to its details?', 'Organisation choice page', 1),
('en-GB', 'org_choice.intro', 'Your account is being erased, as you asked. You are the only member of the organisation {orgName}, so you decide what happens to its name, description, notes, web addresses and custom domains.', 'Organisation choice page', 1),
('en-GB', 'org_choice.deadline_note', 'This link works once. If you do not answer in time, the details are removed.', 'Organisation choice page', 1),
('en-GB', 'org_choice.submit', 'Save my answer', 'Organisation choice page', 1),
('en-GB', 'org_choice.done_remove', 'Thank you. Your organisation''s details have been removed.', 'Organisation choice page', 1),
('en-GB', 'org_choice.done_remove_later', 'Thank you. Your answer is saved. Your organisation''s details will be removed when your account is erased, if you are still its only member then.', 'Organisation choice page', 1),
('en-GB', 'org_choice.done_team', 'Thank you. Your organisation now has another active member, so its details stay with them and nothing has been removed.', 'Organisation choice page', 1),
('en-GB', 'org_choice.done_keep', 'Thank you. Your organisation''s details are kept.', 'Organisation choice page', 1),
('en-GB', 'org_choice.error_invalid', 'This link is not valid, or it has already been used.', 'Organisation choice page', 1),
('en-GB', 'org_choice.error_rate_limit', 'Too many attempts. Please try again later.', 'Organisation choice page', 1),
('en-GB', 'org_choice.error_expired', 'The time to answer has passed, so the answer is taken as remove. The details are removed once your account is erased, unless the organisation now has another active member.', 'Organisation choice page', 1),
('en-GB', 'org_choice.error_csrf', 'Your session has expired. Please reload the page and try again.', 'Organisation choice page', 1),
('en-GB', 'org_choice.email_subject', 'What should happen to your organisation on Go2My.Link?', 'Organisation choice e-mail', 1),
('en-GB', 'org_choice.email_heading', 'What should happen to your organisation?', 'Organisation choice e-mail', 1),
('en-GB', 'org_choice.email_intro', 'Your Go2My.Link account is being erased, as you asked. You are the only member of the organisation {orgName}, so you decide whether its name, description, notes, web addresses and custom domains are removed or kept.', 'Organisation choice e-mail', 1),
('en-GB', 'org_choice.email_button', 'Choose', 'Organisation choice e-mail', 1),
('en-GB', 'org_choice.email_copy_link', 'If the button does not work, copy and paste this link into your browser:', 'Organisation choice e-mail', 1),
('en-GB', 'org_choice.email_expiry', 'This link works once, for {days} days. If you do not answer by then, the details are removed.', 'Organisation choice e-mail', 1);
