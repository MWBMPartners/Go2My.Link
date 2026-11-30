-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the cookie lists and corrected legal sentences (#349)
-- =============================================================================
-- The words of the cookie and stored-file tables on the Cookie and Privacy
-- Policies, and sentences on those pages corrected to match what the code does.
-- ALL OF IT IS NEW LEGAL WORDING AND NEEDS LEGAL REVIEW (D-014). The old rows
-- are left in place and are unused.
--
-- No table change. Safe to run again (INSERT IGNORE). An EXISTING database
-- needs this file too; without it those places show key names instead of words.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #349
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'legal.cookies_browser_clear_data', 'Clearing a website''s stored data, including files kept for offline use', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_first_party_desc_v2', 'Set by the website you are visiting. The cookies listed in section 3 are all set by our own sites.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_s3_intro_v2', 'Below are the cookies and stored files that our own code places in your browser. On test sites, some names end with the test site''s name.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_s3a_desc_v2', 'These are needed for parts of the service to work, and the cookie banner does not switch them off. They hold a random session number, your cookie answers or a signed age confirmation, not your name or email address.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_s3b_desc_v2', 'These remember your preferences. They are set only while optional cookies are allowed.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_s4_banner_desc_v2', 'While the cookie banner is switched on, the main website and the dashboard show it until you answer, so that you can accept or decline optional cookies. g2my.link and lnks.page show no banner. Essential cookies cannot be switched off in the banner.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_s5_records', 'With either signal we still set the essential cookies, and still keep some records that include your IP address, such as security records, fault records and records of your cookie choices.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.cookies_third_party_desc_v2', 'Set by another company. Our own code sets none. When a CAPTCHA check (Cloudflare Turnstile or Google reCAPTCHA) is switched on for a form, that company''s script runs in the page and may set its own cookies or store its own data. We have not checked which.', 'Legal — Cookie Policy', 1),
('en-GB', 'legal.privacy_s10_csrf_desc_v2', 'Forms on our websites that change something are protected with Cross-Site Request Forgery (CSRF) tokens. The public API is protected by API keys instead, and the address that starts automated maintenance by a secret token.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s10_passwords_desc_v2', 'Passwords are stored only as a one-way hash (Argon2id, or bcrypt on a server where Argon2id is not available). We never store your plaintext password.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s2_cookies_desc_v3', 'We use cookies for your session, your cookie answers, age confirmation on some LinksPages and, only while optional cookies are allowed, your display choice and language. The main website and dashboard also keep a few of their own files in your browser for offline use. We do not store anything in your browser''s local storage. Security tokens for forms are kept on our server, not in cookies. For full details, see our', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s2_dnt_desc_v2', 'We respect Do Not Track (DNT) and Global Privacy Control (GPC) signals sent by your browser. When we detect either, and we are set to honour them (our normal setting), we set no optional cookies. We still keep some records that include your IP address, such as security records, fault records and records of your cookie choices. See Section 12 for more details.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s2_usage_device_v2', 'Type of device, browser and operating system, worked out from what your browser sends', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s5_direct', 'Your browser also contacts some companies directly, which gives them your IP address and details of your browser: jsDelivr and cdnjs (Cloudflare), which deliver design files for our pages; whoever hosts a picture or icon that a LinksPage owner has added to their page; Redocly, which supplies a logo on our API reference page; Gravatar, only if we switch on its profile pictures; and, when a CAPTCHA check is switched on for a form, Cloudflare or Google.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.privacy_s5_direct_review', 'How these companies are described, and the safeguards for sending data to them, needs legal review.', 'Legal — Privacy Policy', 1),
('en-GB', 'legal.storage_agegate_condition', 'Only when you confirm your age on a LinksPage that asks. The cookie choice does not switch it off.', 'Legal — shared', 1),
('en-GB', 'legal.storage_agegate_duration', '24 hours.', 'Legal — shared', 1),
('en-GB', 'legal.storage_agegate_purpose', 'Remembers that you confirmed your age, so age-restricted LinksPages at that address open without asking again. It holds a signed expiry time, not your date of birth.', 'Legal — shared', 1),
('en-GB', 'legal.storage_cache_admin_condition', 'When you open a page on the dashboard in a browser that supports service workers. The cookie choice does not switch it off.', 'Legal — shared', 1),
('en-GB', 'legal.storage_cache_duration', 'Until a newer version replaces it or you clear the site''s data in your browser.', 'Legal — shared', 1),
('en-GB', 'legal.storage_cache_main_condition', 'When you open a page on the main website in a browser that supports service workers. The cookie choice does not switch it off.', 'Legal — shared', 1),
('en-GB', 'legal.storage_cache_purpose', 'Copies of a few of our own files (an offline page, a style sheet, a script, icons and the app description file), so an offline page can be shown. Pages you visit are not stored.', 'Legal — shared', 1),
('en-GB', 'legal.storage_col_condition', 'When it is set', 'Legal — shared', 1),
('en-GB', 'legal.storage_col_scope', 'Where it applies', 'Legal — shared', 1),
('en-GB', 'legal.storage_consent_condition', 'When you answer the cookie banner or save your cookie preferences.', 'Legal — shared', 1),
('en-GB', 'legal.storage_consent_duration', '{days} days from when you choose. You are asked again sooner if we change the policy version.', 'Legal — shared', 1),
('en-GB', 'legal.storage_consent_purpose', 'Remembers your yes or no for functional, analytics and marketing cookies, and the policy version you answered.', 'Legal — shared', 1),
('en-GB', 'legal.storage_desc', 'The main website and the dashboard also keep a few of their own files in your browser. These are not cookies.', 'Legal — shared', 1),
('en-GB', 'legal.storage_display_condition', 'Only while optional cookies are allowed: after you accept them, or, where we have switched the cookie banner off, unless you refused them. Never when your browser sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal setting). Set when you save a display choice, accept optional cookies after choosing, or sign out. g2my.link and lnks.page do not set it.', 'Legal — shared', 1),
('en-GB', 'legal.storage_display_duration', '365 days from when it was last set. Deleted if you refuse optional cookies.', 'Legal — shared', 1),
('en-GB', 'legal.storage_display_purpose', 'Remembers your display choice: colour scheme, contrast, colours and movement. If optional cookies are not allowed, the choice is kept on our server until you close your browser.', 'Legal — shared', 1),
('en-GB', 'legal.storage_heading', 'Files Stored for Offline Use', 'Legal — shared', 1),
('en-GB', 'legal.storage_locale_condition', 'Only while optional cookies are allowed: after you accept them, or, where we have switched the cookie banner off, unless you refused them. Never when your browser sends Do Not Track or Global Privacy Control while we are set to honour those signals (our normal setting).', 'Legal — shared', 1),
('en-GB', 'legal.storage_locale_duration', '30 days from your latest visit to a page. Deleted if you refuse optional cookies.', 'Legal — shared', 1),
('en-GB', 'legal.storage_locale_purpose', 'Remembers your language.', 'Legal — shared', 1),
('en-GB', 'legal.storage_review', 'The list of cookies and stored files, and the wording that goes with it, needs legal review, including which of them need consent.', 'Legal — shared', 1),
('en-GB', 'legal.storage_scope_host', 'The address that set it only.', 'Legal — shared', 1),
('en-GB', 'legal.storage_scope_shared', 'On go2my.link and admin.go2my.link, one cookie is sent to go2my.link and all its subdomains. On g2my.link, lnks.page, custom domains and test sites it belongs to that address only.', 'Legal — shared', 1),
('en-GB', 'legal.storage_session_condition', 'When our program handles a page or request on any of our sites, including opening a short link or a LinksPage. The cookie choice does not switch it off.', 'Legal — shared', 1),
('en-GB', 'legal.storage_session_duration', 'Until you close your browser. Signing out deletes it, and a new one is set straight away.', 'Legal — shared', 1),
('en-GB', 'legal.storage_session_purpose', 'Holds a random number that links your browser to information kept on our server: your sign-in, security tokens for forms, your language, and a display choice made while optional cookies are not allowed.', 'Legal — shared', 1),
('en-GB', 'legal.storage_type_offline', 'Stored files (service worker cache)', 'Legal — shared', 1);
