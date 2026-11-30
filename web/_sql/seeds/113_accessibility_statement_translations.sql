-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: the accessibility statement page (#337)
-- =============================================================================
-- The words of /legal/accessibility and its footer link, and the messages
-- shown when a refused form is filled in again (D-094).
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
-- @since      #337
-- =============================================================================

USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'footer.accessibility', 'Accessibility', 'Accessibility statement', 1),
('en-GB', 'accessibility.title', 'Accessibility Statement', 'Accessibility statement', 1),
('en-GB', 'accessibility.description', 'How accessible Go2My.Link is, what has been tested, the problems we know about and how to report one.', 'Accessibility statement', 1),
('en-GB', 'accessibility.updated', 'Last updated: 30 November 2026', 'Accessibility statement', 1),
('en-GB', 'accessibility.standard_heading', 'The standard we aim for', 'Accessibility statement', 1),
('en-GB', 'accessibility.standard_p1', 'We aim to meet the Web Content Accessibility Guidelines (WCAG) 2.2 at level AA on go2my.link, its dashboard, g2my.link and lnks.page.', 'Accessibility statement', 1),
('en-GB', 'accessibility.standard_p2', 'We cannot yet say that the sites meet it. Some problems are still open and several kinds of testing have not been done. Both are listed below.', 'Accessibility statement', 1),
('en-GB', 'accessibility.tested_heading', 'What has been tested', 'Accessibility statement', 1),
('en-GB', 'accessibility.tested_p1', 'On 30 November 2026 a copy of the sites with made-up information was checked in one browser, Microsoft Edge, without a visible window. The checks were scripts we wrote ourselves and a reading of the code. They measured things such as text contrast, the size of buttons and links, the names read out for controls, and where the keyboard focus goes, on many pages but not on every page or in every state.', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_heading', 'What has not been tested', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_screen_readers', 'Screen readers such as VoiceOver, NVDA and TalkBack: not tested.', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_keyboard', 'A full check by a person using only a keyboard: not done.', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_tools', 'Automated accessibility tools such as axe, WAVE and Lighthouse: not run.', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_browsers', 'Safari, Firefox, real phones and tablets, touch, and Windows high-contrast themes: not tested.', 'Accessibility statement', 1),
('en-GB', 'accessibility.untested_other', 'E-mails we send, the "are you a person" check, the automatic translation tool and other languages: not tested.', 'Accessibility statement', 1),
('en-GB', 'accessibility.known_heading', 'Problems we know about', 'Accessibility statement', 1),
('en-GB', 'accessibility.known_form_time', 'A form stays usable for 24 hours. One left open longer, or sent after you were signed out, is refused. On most forms we then put back what you typed, apart from passwords, for you to check and send again. On a few we do not: the name of a new API key, a file chosen for upload, and a form sent from a browser too old to say which site it came from.', 'Accessibility statement', 1),
('en-GB', 'accessibility.known_idle', 'At present you are signed out 24 hours after you sign in, even while you are using the dashboard, and when you close your browser. We plan to change this. There is no warning. If it happens while you are filling in a dashboard form, sign in again within an hour and that form is filled in again for you. We have not yet checked these times on the live server.', 'Accessibility statement', 1),
('en-GB', 'accessibility.known_api', 'The two pages that describe our API for programmers are built with tools made by others. We have corrected the problems we found, but not every part of those pages has been checked. They are in English only, and the reference manual always uses light colours.', 'Accessibility statement', 1),
('en-GB', 'accessibility.known_linkspage', 'People who make a link page on lnks.page choose its colours and may write their own content. We cannot promise that those pages are accessible.', 'Accessibility statement', 1),
('en-GB', 'accessibility.display_heading', 'Changing how the sites look', 'Accessibility statement', 1),
('en-GB', 'accessibility.display_p1', 'On go2my.link and its dashboard you can choose light or dark colours, high contrast, colour-blind friendly colours and less movement. g2my.link and lnks.page follow your device''s light or dark setting.', 'Accessibility statement', 1),
('en-GB', 'accessibility.display_link', 'Open the display settings', 'Accessibility statement', 1),
('en-GB', 'accessibility.report_heading', 'Tell us about a problem', 'Accessibility statement', 1),
('en-GB', 'accessibility.report_p1', 'If something is hard or impossible to use, or you need information in another form, please tell us. Say which page it was, what you were trying to do, and what browser, device and assistive tool you use, if you are happy to.', 'Accessibility statement', 1),
('en-GB', 'accessibility.report_contact', 'Use the contact form', 'Accessibility statement', 1),
-- A form refused because it was open too long, or sent after a sign-in ran
-- out, is filled in again (D-093, D-094).
('en-GB', 'form.refill_after_refusal', 'This copy of the form had been open too long, or was already used, so this send was not saved. We have put back what you typed, apart from any passwords. If you may have sent it twice, check first whether the change is already there. Then send the form again if it is still needed.', 'Forms', 1),
('en-GB', 'form.refill_after_signin', 'You were signed out when you sent this form, so it was not saved then. We have put back what you typed, apart from any passwords. If you may have sent it twice, check first whether the change is already there. Then send the form again if it is still needed.', 'Forms', 1),
('en-GB', 'form.error_session', 'Your session has expired. Please reload the page and try again.', 'Forms', 1),
('en-GB', 'help.home.qa_form_time_q', 'How long can I leave a form open, and how long do I stay signed in?', 'Help page', 1),
('en-GB', 'help.home.qa_form_time_a', 'A form stays usable for 24 hours. At present you stay signed in for 24 hours after you sign in, or until you close your browser. If a form is refused because it was open longer, or because you were signed out, we put back what you typed, apart from passwords, so you can check it and send it again. On the dashboard, sign in again within an hour for this to work.', 'Help page', 1);
