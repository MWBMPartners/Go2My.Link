-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words of the staff screens added for CueRCode (#359, #362)
-- =============================================================================
-- The menu entry and the page /staff/api-key-limits (#359), and two words of
-- the page /staff/links (#362). INSERT IGNORE: a wording
-- already there is kept, so the file is safe to run again.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #359
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'staff_qr.search_help', 'You can also enter the id of a QR code made with CueRCode.', 'Staff: find a link', 1),
('en-GB', 'staff_qr.label_id', 'QR code id', 'Staff: find a link', 1),
('en-GB', 'nav.staff_api_key_limits', 'Staff: limits for one API key', 'Navigation', 1),
('en-GB', 'key_limit.title', 'Limits for one API key', 'Staff: API key limits', 1),
('en-GB', 'key_limit.description', 'Staff only: give one API key its own number of requests each minute.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.denied_heading', 'Access Denied', 'Staff: API key limits', 1),
('en-GB', 'key_limit.denied_text', 'You do not have permission to see this page.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.intro', 'Every API key may make {limit} requests each minute. Here one key can be given its own number, higher or lower. Other keys are not changed. The daily limit still applies.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.test_copy_notice', 'This is not the live copy of the site. Limits can be read here, but not changed.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.no_column', 'The database does not have migration 062 yet, so every key uses the ordinary limit. Apply migration 062.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.find_label', 'The first 8 characters of the key, after g2ml_', 'Staff: API key limits', 1),
('en-GB', 'key_limit.find_help', 'Do not paste a whole key. The person who holds it can read the first characters from their API keys page.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.find_button', 'Find key', 'Staff: API key limits', 1),
('en-GB', 'key_limit.error_search', 'Enter the 8 characters that follow g2ml_ and nothing else.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.not_found', 'No API key starts with those characters.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.label_name', 'Name of the key', 'Staff: API key limits', 1),
('en-GB', 'key_limit.label_organisation', 'Organisation', 'Staff: API key limits', 1),
('en-GB', 'key_limit.label_state', 'State', 'Staff: API key limits', 1),
('en-GB', 'key_limit.state_on', 'Switched on', 'Staff: API key limits', 1),
('en-GB', 'key_limit.state_off', 'Switched off', 'Staff: API key limits', 1),
('en-GB', 'key_limit.label_limit', 'Requests each minute for this key', 'Staff: API key limits', 1),
('en-GB', 'key_limit.help_limit', 'A whole number from 1 to 10000. Leave it empty to use the ordinary limit.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.save', 'Save', 'Staff: API key limits', 1),
('en-GB', 'key_limit.error_session', 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.error_number', 'Nothing changed. Enter a whole number from 1 to 10000, or leave the box empty.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.error_test_copy', 'Nothing changed. This is not the live copy of the site. Make changes on the live site.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.error_failed', 'The limit could not be saved. Please try again.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.saved', 'Saved. This key may now make {limit} requests each minute.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.cleared', 'Saved. This key uses the ordinary limit again.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.list_heading', 'Keys with their own limit', 'Staff: API key limits', 1),
('en-GB', 'key_limit.list_none', 'No key has its own limit.', 'Staff: API key limits', 1),
('en-GB', 'key_limit.label_start', 'Key starts with', 'Staff: API key limits', 1);
