-- Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: an organisation answer is about one organisation (#379)
-- =============================================================================
-- Seventeen sentences (#379, owner decisions D-113 to D-116 and D-119). On the
-- Delete Account page: what the organisation answer is about, that an answer
-- was not saved, and what a waiting request will really do (for the
-- organisation the person is in, one they have left, or an old answer). On the
-- organisation-choice answer page (reached from the e-mailed link): what an
-- answer, or the deadline, really did, including when somebody else has been a
-- member since the question was asked, when the person has left the
-- organisation, and when nothing records which organisation it was about.
-- Every sentence about a removal says it happens only if that can be
-- confirmed.
--
-- No table change (migration 059 adds the column). Safe to run again (INSERT
-- IGNORE). An EXISTING database needs this file too. Without it those places
-- show key names.
--
-- Dependencies: web/_sql/schema/035_translations.sql
-- and web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @author     MWBM Partners Ltd (MWservices)
-- @since      #379
-- =============================================================================

-- The database these words belong to.
USE `mwtools_Go2MyLink`;

-- One row per sentence, in British English; a row already there is left alone.
INSERT IGNORE INTO `tblTranslations` (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
-- Shown under the organisation question on the Delete Account page.
('en-GB', 'delete.org_moved_note', 'Your answer is only about this organisation and is never used for another. If you leave it before your account is erased, a "remove" still applies to it, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed. If you are then the only member of a different organisation, we e-mail you to ask about that one.', 'Delete account page', 1),
-- Added to the confirmation when the answer was not saved.
('en-GB', 'delete.org_not_stored', 'Your answer about the organisation was not saved, because the page asked about an organisation you are no longer the only member of. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.', 'Delete account page', 1),
-- Waiting request: keep about an organisation they have left.
('en-GB', 'delete.org_summary_left_keep', 'Your answer was about an organisation you have since left, so nothing about it changes. If you are the only member of another organisation when your account is erased, we e-mail you to ask about that one.', 'Delete account page', 1),
-- Waiting request: remove about an organisation they have left.
('en-GB', 'delete.org_summary_left_remove', 'You asked for the details of an organisation you have since left to be removed. They are removed when your account is erased, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed. If you are then the only member of another organisation, we e-mail you to ask about that one.', 'Delete account page', 1),
-- Waiting request: an old remove with no organisation recorded.
('en-GB', 'delete.org_summary_not_used', 'We did not record which organisation your answer was about, so it will not be used to remove anything. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.', 'Delete account page', 1),
-- Waiting request: remove about the organisation they are in (D-119).
('en-GB', 'delete.org_summary_remove_checked', 'Your organisation''s details are removed when your account is erased, but only if you are still its only member then and nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.', 'Delete account page', 1),
-- Answer page: somebody else has been a member since the question was asked.
('en-GB', 'org_choice.done_blocked', 'Thank you. Your answer is saved, but somebody else has been a member of this organisation since you were asked, or that cannot be confirmed, so nothing has been removed.', 'Organisation choice page', 1),
-- Answer page: saved, but not tied to an organisation, account not yet erased.
('en-GB', 'org_choice.done_later_unconfirmed', 'Thank you. Your answer is saved, but we cannot confirm which organisation it is about, so it will not be used to remove anything. If you are the only member of an organisation when your account is erased, we e-mail you to ask about it.', 'Organisation choice page', 1),
-- Answer page: remove about an organisation they have left, not yet erased.
('en-GB', 'org_choice.done_left_later', 'Thank you. Your answer is saved. You are no longer a member of this organisation. Its details are removed when your account is erased, but only if nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.', 'Organisation choice page', 1),
-- Answer page: keep, or the deadline, about an organisation they have left.
('en-GB', 'org_choice.done_moved', 'You are no longer a member of this organisation, so nothing about it has been changed.', 'Organisation choice page', 1),
-- Answer page: remove saved for the erasure, with its condition.
('en-GB', 'org_choice.done_remove_later_checked', 'Thank you. Your answer is saved. Your organisation''s details are removed when your account is erased, but only if you are still its only member then and nobody else has been a member of it since you were asked; if that cannot be confirmed, nothing is removed.', 'Organisation choice page', 1),
-- Answer page: remove that cannot be tied to an organisation.
('en-GB', 'org_choice.done_unconfirmed', 'Thank you. Your answer is saved, but we cannot confirm which organisation it is about, so nothing has been removed. If you want the organisation''s details removed, please contact us.', 'Organisation choice page', 1),
-- Answer page: the deadline passed, and somebody else is or has been a member.
('en-GB', 'org_choice.error_expired_blocked', 'The time to answer has passed. Somebody else is or has been a member of this organisation since you were asked, or that cannot be confirmed, so nothing has been removed.', 'Organisation choice page', 1),
-- Answer page: the deadline passed, account not yet erased.
('en-GB', 'org_choice.error_expired_later', 'The time to answer has passed, so the answer is taken as remove. The details are removed when your account is erased, but only if you are still the only member then and nobody else has been a member since you were asked; if that cannot be confirmed, nothing is removed.', 'Organisation choice page', 1),
-- Answer page: the deadline passed and nothing can be tied to an organisation.
('en-GB', 'org_choice.error_expired_unconfirmed', 'The time to answer has passed. We cannot confirm which organisation this question was about, so nothing has been removed. If you want the organisation''s details removed, please contact us.', 'Organisation choice page', 1),
-- Waiting request: no answer by the deadline about an organisation they have left (D-116).
('en-GB', 'delete.org_summary_left_silence', 'You did not answer our question about an organisation you have since left, so nothing about it changes. If you are the only member of another organisation when your account is erased, we e-mail you to ask about that one.', 'Delete account page', 1),
-- Answer page: the deadline passed and the details were removed.
('en-GB', 'org_choice.error_expired_removed', 'The time to answer has passed, so the answer is taken as remove. Nobody else has been a member of the organisation since you were asked, so its details have been removed.', 'Organisation choice page', 1);
