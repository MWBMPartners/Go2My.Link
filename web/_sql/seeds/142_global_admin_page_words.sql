-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words for the global administrators page (#457, D-173)
-- =============================================================================
-- The words for the staff page that adds and removes global administrators, its
-- menu entry and e-mail, plus the words for holding the erasure of the only
-- global administrator (#461, D-173) and for too many wrong passwords on the
-- change-password form (#462). Also changes the dashboard's "only one global
-- administrator" warning to point at that page, only where it is still exactly
-- the sentence seed 141 wrote, so wording somebody changed is kept. Safe to run
-- more than once.
--
-- Dependencies: web/_sql/schema/035_translations.sql,
-- web/_sql/seeds/005_languages.sql and seed 141.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #457
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'global_admins.title',
 'Global administrators', 'global_admins', 1),
('en-GB', 'global_admins.description',
 'Staff only: add or remove a global administrator.', 'global_admins', 1),
('en-GB', 'global_admins.denied_heading',
 'Access Denied', 'global_admins', 1),
('en-GB', 'global_admins.denied_text',
 'You do not have permission to see this page.', 'global_admins', 1),
('en-GB', 'global_admins.intro',
 'A global administrator can do anything on every part of the service. Add only somebody you trust. Each change is recorded and e-mailed to every global administrator, and signs the person out.', 'global_admins', 1),
('en-GB', 'global_admins.test_copy_notice',
 'This is not the live copy of the site. The list can be read here, but not changed.', 'global_admins', 1),
('en-GB', 'global_admins.added',
 'Done. That person is now a global administrator. Every global administrator is being e-mailed.', 'global_admins', 1),
('en-GB', 'global_admins.removed',
 'Done. That person is no longer a global administrator and has been signed out. Every global administrator is being e-mailed.', 'global_admins', 1),
('en-GB', 'global_admins.error_session',
 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.', 'global_admins', 1),
('en-GB', 'global_admins.current_heading',
 'Who is a global administrator', 'global_admins', 1),
('en-GB', 'global_admins.unreadable',
 'The list could not be read just now.', 'global_admins', 1),
('en-GB', 'global_admins.remove_legend',
 'Person to remove', 'global_admins', 1),
('en-GB', 'global_admins.you',
 'You', 'global_admins', 1),
('en-GB', 'global_admins.not_usable',
 'Cannot be relied on: cannot sign in now, or the role has an end date', 'global_admins', 1),
('en-GB', 'global_admins.password_label',
 'Your own password', 'global_admins', 1),
('en-GB', 'global_admins.remove_button',
 'Remove this global administrator', 'global_admins', 1),
('en-GB', 'global_admins.add_heading',
 'Add a global administrator', 'global_admins', 1),
('en-GB', 'global_admins.find_label',
 'Part of the person''s user name or e-mail address', 'global_admins', 1),
('en-GB', 'global_admins.find_button',
 'Find account', 'global_admins', 1),
('en-GB', 'global_admins.find_none',
 'No account that is not already a global administrator matches that.', 'global_admins', 1),
('en-GB', 'global_admins.cut',
 'Only the first 20 matches are shown. Type more of the name or address.', 'global_admins', 1),
('en-GB', 'global_admins.add_legend',
 'Person to add', 'global_admins', 1),
('en-GB', 'global_admins.account_unusable',
 'Switched off, suspended or unconfirmed', 'global_admins', 1),
('en-GB', 'global_admins.add_button',
 'Make this person a global administrator', 'global_admins', 1),
('en-GB', 'global_admins.error_test_copy',
 'Nothing changed. This is not the live copy of the site. Make changes on the live site.', 'global_admins', 1),
('en-GB', 'global_admins.error_not_allowed',
 'Nothing changed. Only a global administrator can do this.', 'global_admins', 1),
('en-GB', 'global_admins.error_locked',
 'Nothing changed. There have been too many wrong passwords. Wait a while, then try again.', 'global_admins', 1),
('en-GB', 'global_admins.error_unavailable',
 'Nothing changed. Your password could not be checked just now.', 'global_admins', 1),
('en-GB', 'global_admins.error_password',
 'Nothing changed. Your password is not right.', 'global_admins', 1),
('en-GB', 'global_admins.error_busy',
 'Nothing changed. Another change to the global administrators is being made. Try again in a moment.', 'global_admins', 1),
('en-GB', 'global_admins.error_no_account',
 'Nothing changed. There is no such account.', 'global_admins', 1),
('en-GB', 'global_admins.error_state',
 'Nothing changed. Only an account that is switched on, not suspended, not waiting to be erased and has a confirmed e-mail address can be made a global administrator.', 'global_admins', 1),
('en-GB', 'global_admins.error_already',
 'Nothing changed. That person is already a global administrator.', 'global_admins', 1),
('en-GB', 'global_admins.error_not_holder',
 'Nothing changed. That person is not a global administrator.', 'global_admins', 1),
('en-GB', 'global_admins.error_last',
 'Nothing changed. At least one other global administrator who can sign in must remain.', 'global_admins', 1),
('en-GB', 'global_admins.error_record',
 'Nothing changed, because this could not be written to the activity log.', 'global_admins', 1),
('en-GB', 'global_admins.error_write',
 'Nothing changed. The change could not be saved. Please try again.', 'global_admins', 1),
('en-GB', 'global_admins.mail_heading',
 'The global administrators have changed', 'global_admins', 1),
('en-GB', 'global_admins.mail_added',
 '{by} made {name} a global administrator of Go2My.Link.', 'global_admins', 1),
('en-GB', 'global_admins.mail_removed',
 '{by} took the global administrator role of Go2My.Link away from {name}.', 'global_admins', 1),
('en-GB', 'global_admins.mail_worry',
 'If you did not expect this, check the list of global administrators on the dashboard at once.', 'global_admins', 1),
('en-GB', 'global_admins.mail_permanent',
 '{by} removed the end date from the global administrator role of {name} on Go2My.Link.', 'global_admins', 1),
('en-GB', 'global_admins.made_permanent',
 'Done. That role no longer has an end date. Every global administrator is being e-mailed.', 'global_admins', 1),
('en-GB', 'global_admins.removed_self',
 'Done. You are no longer a global administrator, and you have been signed out everywhere. Every global administrator is being e-mailed.', 'global_admins', 1),
('en-GB', 'global_admins.permanent_self',
 'Done. Your role no longer has an end date. You have been signed out everywhere, so sign in again. Every global administrator is being e-mailed.', 'global_admins', 1),
('en-GB', 'global_admins.permanent_heading',
 'Make a role permanent', 'global_admins', 1),
('en-GB', 'global_admins.permanent_legend',
 'Person whose role has an end date', 'global_admins', 1),
('en-GB', 'global_admins.permanent_button',
 'Remove the end date', 'global_admins', 1),
('en-GB', 'global_admins.old_keys',
 'Making somebody a global administrator also lets any API keys of theirs that are still switched on work again, including keys that had stopped working when the person lost a role or moved organisation.', 'global_admins', 1),
('en-GB', 'delete.held_message',
 'Your request is recorded, but your account will not be erased yet, because no other global administrator can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. Add another one first. After that your account is erased, but not before the waiting days have passed. You can cancel the request here.', 'Delete account page', 1),
('en-GB', 'delete.held_pending',
 'Your request is waiting, because no other global administrator can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. Add another one first. After that your account is erased, but not before the waiting days have passed. You can cancel the request below.', 'Delete account page', 1),
('en-GB', 'delete.held_link',
 'Appoint another global administrator', 'Delete account page', 1),
('en-GB', 'delete.held_email',
 'No other global administrator can be relied on (able to sign in, with no end date on the role, and not waiting to be erased), so your account will not be erased yet. Add another one first, on the page "Staff: global administrators". After that your account is erased.', 'Delete account page', 1),
('en-GB', 'delete.error_busy',
 'Your deletion request was not submitted. Please try again in a moment.', 'Delete account page', 1),
('en-GB', 'errors.password_locked',
 'There have been too many wrong passwords. Wait a while, then try again.', 'errors', 1),
('en-GB', 'errors.password_unavailable',
 'Your password could not be checked just now. Please try again later.', 'errors', 1),
('en-GB', 'nav.staff_global_admins',
 'Staff: global administrators', 'nav', 1);

-- The warning: point at the page instead of the database steps.
UPDATE `tblTranslations`
SET `translationValue` = 'Fewer than two global administrators can be relied on: able to sign in, with no end date on the role, and not waiting to be erased. If that goes to none, the server''s files are the only way back in. Add one on the staff page: account menu, "Staff: global administrators".'
WHERE `localeCode` = 'en-GB'
  AND `translationKey` = 'dashboard.one_global_admin'
  AND BINARY `translationValue` = BINARY 'Only one global administrator can sign in at the moment. If that account is lost, the server''s files are the only way back in. Add a second one: the steps are in docs/DEPLOYMENT.md, under "Adding a second global administrator".';
