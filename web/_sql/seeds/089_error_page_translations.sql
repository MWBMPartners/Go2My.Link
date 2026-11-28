-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words on the "something went wrong" pages (#292)
-- =============================================================================
-- The pages shown when a request cannot be finished (500) and when the system
-- cannot be reached (503). The two messages are also what the home page and
-- cookie banner requests get back.
-- See web/_functions/error_page.php, which also holds
-- the same English words for when the database cannot be read: when the
-- database is down from the start of a request, the visitor sees that English
-- text whatever their language.
--
-- No table change. Safe to run again (INSERT IGNORE). Without it the pages
-- show the built-in English words, never key names.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #292
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'errorpage.500_title', 'Something went wrong', 'Error page — request failed', 1),
('en-GB', 'errorpage.500_message', 'We could not finish this request. If you were saving something, check whether it was saved before you try again.', 'Error page — request failed', 1),
('en-GB', 'errorpage.503_title', 'Service temporarily unavailable', 'Error page — system unreachable', 1),
('en-GB', 'errorpage.503_message', 'We cannot reach part of our system just now. Please try again in a few minutes.', 'Error page — system unreachable', 1),
('en-GB', 'errorpage.retry', 'Try again', 'Error page — button', 1),
('en-GB', 'errorpage.home', 'Go to the home page', 'Error page — link', 1);
