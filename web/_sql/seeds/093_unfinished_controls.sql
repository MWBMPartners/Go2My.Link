-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: controls that looked finished but were not (#293)
-- =============================================================================
-- One System setting, the limit on asking for a new address-confirmation
-- e-mail (0 means no limit), and the words for:
--   - the "send a new confirmation link" page and the profile button
--   - error messages that now say what to do next
--   - messages shown under the field they are about
--   - the analytics notices shown when the period or link asked for cannot be
--     shown
--
-- No table change. Safe to run again: the setting keeps a value already chosen
-- and the words use INSERT IGNORE. An EXISTING database needs this file too;
-- without it the pages show key names instead of words.
--
-- Dependencies: web/_sql/schema/010_core_settings.sql (tblSettings),
-- web/_sql/schema/035_translations.sql + web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #293
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT INTO `tblSettings` (
    `settingID`, `settingScope`, `settingScopeRef`,
    `settingValue`, `settingDefault`, `settingDescription`,
    `settingDataType`, `isSensitive`, `isEditable`
) VALUES
('security.verify_resend_max_per_ip_per_hour', 'System', NULL,
 '5', '5', 'Most times one IP address may ask for a new email-confirmation link in an hour. 0 means no limit.',
 'integer', 0, 1)
ON DUPLICATE KEY UPDATE
    `settingDescription` = VALUES(`settingDescription`);

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'analytics.dates_shortened', 'One view can cover at most 366 days, so the start date has been moved later.', 'Analytics page', 1),
('en-GB', 'analytics.dates_unusable', 'Those dates could not be used, so the figures below do not use them. Choose both a From and a To date, with From no later than To.', 'Analytics page', 1),
('en-GB', 'analytics.link_not_found', 'That link was not found among your links, so the figures below are for all of them. Choose a link from the list below.', 'Analytics page', 1),
('en-GB', 'analytics.preset_unknown', 'That period is not one on offer, so the figures below are for the default period. Choose one of the periods below.', 'Analytics page', 1),
('en-GB', 'errors.account_type_assign', 'The account type was not given. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.account_type_revoke', 'The account type was not removed. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.api_key_create', 'The API key was not created. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.contact_send', 'We could not send your message. It is still in the form below: copy it somewhere safe, then try again later.', 'Error messages', 1),
('en-GB', 'errors.data_export', 'Your data export was not made. Please try again later. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.deletion_cancel', 'Your deletion request was not cancelled. Please try again now. If it keeps happening, contact us before the date it is due.', 'Error messages', 1),
('en-GB', 'errors.deletion_submit', 'Your deletion request was not submitted. Please try again later. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.domain_add', 'The domain was not added. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.field_email', 'Enter an email address, for example name@example.com.', 'Error messages', 1),
('en-GB', 'errors.field_required', 'Please fill in this field.', 'Error messages', 1),
('en-GB', 'errors.invitation_create', 'The invitation was not created or sent. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.link_create', 'Your link was not created. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.link_update', 'Your changes to the link were not saved. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.member_remove', 'The member was not removed. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.member_role', 'The member''s role was not changed. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.org_create', 'Your organisation was not created. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.org_join', 'You have not joined the organisation. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.org_update', 'Your changes to the organisation were not saved. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.profile_update', 'Your profile changes were not saved. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.session_revoke', 'That device was not signed out. It may already have been signed out: reload this page to check.', 'Error messages', 1),
('en-GB', 'errors.session_unknown', 'That device could not be identified. Reload this page and try again.', 'Error messages', 1),
('en-GB', 'errors.short_domain_add', 'The short domain was not added. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.short_domain_linkspage', 'The LinksPage choice for this domain was not saved. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.short_domain_remove', 'The short domain was not removed. Please try again. If it keeps happening, contact us.', 'Error messages', 1),
('en-GB', 'errors.timezone', 'Choose a time zone from the list.', 'Error messages', 1),
('en-GB', 'errors.unknown_action', 'That action was not recognised, so nothing was changed. Reload the page and try again.', 'Error messages', 1),
('en-GB', 'resend.already_confirmed', 'Your email address is already confirmed, so no new link is needed.', 'Confirmation link', 1),
('en-GB', 'resend.contact', 'Contact Us', 'Confirmation link', 1),
('en-GB', 'resend.description', 'Get a new link to confirm your email address.', 'Confirmation link', 1),
('en-GB', 'resend.error_csrf', 'Your session has expired. Please reload the page and try again.', 'Confirmation link', 1),
('en-GB', 'resend.error_rate_limit', 'Too many requests from your network in the last hour. Please try again later.', 'Confirmation link', 1),
('en-GB', 'resend.error_send', 'The e-mail was not sent. Please try again later. If it keeps happening, contact us.', 'Confirmation link', 1),
('en-GB', 'resend.heading', 'Confirm Your Email', 'Confirmation link', 1),
('en-GB', 'resend.label_email', 'Email Address', 'Confirmation link', 1),
('en-GB', 'resend.link', 'Send a new link', 'Confirmation link', 1),
('en-GB', 'resend.profile_heading', 'Confirm your email address', 'Confirmation link', 1),
('en-GB', 'resend.profile_help', 'Your email address is not confirmed yet. Sending a new link reloads this page, so save any changes to your details first.', 'Confirmation link', 1),
('en-GB', 'profile.error_name_required', 'First name and last name are required.', 'Profile', 1),
('en-GB', 'resend.profile_sent', 'We have e-mailed you a new link. It works for 24 hours.', 'Confirmation link', 1),
('en-GB', 'resend.submit', 'Send New Link', 'Confirmation link', 1),
('en-GB', 'resend.subtitle', 'Enter the email address you registered with.', 'Confirmation link', 1),
('en-GB', 'resend.success', 'If an account with that address is waiting to be confirmed, we have sent it a new link. Please check your inbox and spam folder. If nothing arrives, try again later or contact us.', 'Confirmation link', 1),
('en-GB', 'resend.title', 'Send a New Confirmation Link', 'Confirmation link', 1),
('en-GB', 'verify_email.error_expired', 'This verification link has expired. Please request a new one.', 'Email verification page', 1),
('en-GB', 'verify_email.error_invalid', 'Invalid or expired verification link.', 'Email verification page', 1);
