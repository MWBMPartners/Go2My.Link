-- Copyright (c) 2026 MWBM Partners Ltd (MWservices).
-- All rights reserved.
--
-- This source code is proprietary and confidential.
-- Unauthorised copying, modification, or distribution is strictly prohibited.

-- =============================================================================
-- Go2My.Link — Seed: words for emergency access (#456, D-172)
-- =============================================================================
-- The words for the staff page that gives an organisation a new administrator,
-- its menu entry and e-mail, and the two warnings on the dashboard. Only adds
-- missing rows, so a wording somebody changed is kept. Safe to run more than
-- once.
--
-- Dependencies: web/_sql/schema/035_translations.sql and
-- web/_sql/seeds/005_languages.sql.
--
-- @package    Go2My.Link
-- @subpackage Database
-- @since      #456
-- =============================================================================

USE `mwtools_Go2MyLink`;

INSERT IGNORE INTO `tblTranslations`
    (`localeCode`, `translationKey`, `translationValue`, `context`, `isVerified`)
VALUES
('en-GB', 'org_restore.check_known_contact',
 'A person we already know as their contact', 'org_restore', 1),
('en-GB', 'org_restore.check_company_email',
 'A message from the organisation''s own e-mail domain', 'org_restore', 1),
('en-GB', 'org_restore.check_phone_on_file',
 'A call to a telephone number we already held', 'org_restore', 1),
('en-GB', 'org_restore.check_other',
 'Another way', 'org_restore', 1),
('en-GB', 'org_restore.error_test_copy',
 'Nothing changed. This is not the live copy of the site. Make changes on the live site.', 'org_restore', 1),
('en-GB', 'org_restore.error_not_allowed',
 'Nothing changed. Only a global administrator can do this.', 'org_restore', 1),
('en-GB', 'org_restore.error_default',
 'Nothing changed. That is not an organisation that can have its own administrator.', 'org_restore', 1),
('en-GB', 'org_restore.error_check',
 'Nothing changed. Choose how you checked this request.', 'org_restore', 1),
('en-GB', 'org_restore.error_not_member',
 'Nothing changed. That person is not a member of this organisation.', 'org_restore', 1),
('en-GB', 'org_restore.error_member_state',
 'Nothing changed. Only a member whose account is switched on, not suspended and has a confirmed e-mail address can be made an administrator.', 'org_restore', 1),
('en-GB', 'org_restore.error_global_admin',
 'Nothing changed. That person is a global administrator.', 'org_restore', 1),
('en-GB', 'org_restore.error_already',
 'Nothing changed. That person is already an administrator of this organisation.', 'org_restore', 1),
('en-GB', 'org_restore.error_locked',
 'Nothing changed. There have been too many wrong passwords. Wait a while, then try again.', 'org_restore', 1),
('en-GB', 'org_restore.error_unavailable',
 'Nothing changed. Your password could not be checked just now.', 'org_restore', 1),
('en-GB', 'org_restore.error_password',
 'Nothing changed. Your password is not right.', 'org_restore', 1),
('en-GB', 'org_restore.error_record',
 'Nothing changed, because this could not be written to the activity log.', 'org_restore', 1),
('en-GB', 'org_restore.mail_heading',
 'A new administrator for your organisation', 'org_restore', 1),
('en-GB', 'org_restore.mail_who',
 'Go2My.Link staff made {name} an administrator of the organisation {org}. Nobody was removed or signed in as somebody else.', 'org_restore', 1),
('en-GB', 'org_restore.mail_worry',
 'If you did not expect this, reply to this e-mail at once.', 'org_restore', 1),
('en-GB', 'org_restore.denied_heading',
 'Access Denied', 'org_restore', 1),
('en-GB', 'org_restore.denied_text',
 'You do not have permission to see this page.', 'org_restore', 1),
('en-GB', 'org_restore.title',
 'Give an organisation a new administrator', 'org_restore', 1),
('en-GB', 'org_restore.description',
 'Staff only: make a member of an organisation its administrator when the administrator is lost.', 'org_restore', 1),
('en-GB', 'org_restore.error_session',
 'Nothing changed, because this form was open too long or was not sent from this page. Please try again.', 'org_restore', 1),
('en-GB', 'org_restore.done',
 'Done. That member is now an administrator of the organisation, and e-mails for them and any other administrators have been handed to the mail system.', 'org_restore', 1),
('en-GB', 'org_restore.done_email_failed',
 'Done. That member is now an administrator of the organisation, but at least one e-mail could not be sent. Tell them another way.', 'org_restore', 1),
('en-GB', 'org_restore.not_found',
 'No organisation has that handle.', 'org_restore', 1),
('en-GB', 'org_restore.intro',
 'Use this when an organisation has lost its administrator. Check the request first. You can only choose somebody who is already a member. Nobody is removed or demoted, and the change is recorded and e-mailed.', 'org_restore', 1),
('en-GB', 'org_restore.test_copy_notice',
 'This is not the live copy of the site. Members can be read here, but not changed.', 'org_restore', 1),
('en-GB', 'org_restore.find_label',
 'The organisation''s handle', 'org_restore', 1),
('en-GB', 'org_restore.find_button',
 'Find organisation', 'org_restore', 1),
('en-GB', 'org_restore.cut',
 'Only the first 200 members are shown. Search by user name or e-mail address to reach the others.', 'org_restore', 1),
('en-GB', 'org_restore.search_label',
 'Part of a member''s user name or e-mail address', 'org_restore', 1),
('en-GB', 'org_restore.search_button',
 'Search members', 'org_restore', 1),
('en-GB', 'org_restore.search_none',
 'No member of this organisation matches that.', 'org_restore', 1),
('en-GB', 'org_restore.no_members',
 'This organisation has no members, so there is nobody to choose.', 'org_restore', 1),
('en-GB', 'org_restore.members_legend',
 'Member to make an administrator', 'org_restore', 1),
('en-GB', 'org_restore.member_unusable',
 'Switched off, suspended or unconfirmed', 'org_restore', 1),
('en-GB', 'org_restore.check_label',
 'How did you check this request?', 'org_restore', 1),
('en-GB', 'org_restore.check_choose',
 'Choose one', 'org_restore', 1),
('en-GB', 'org_restore.password_label',
 'Your own password', 'org_restore', 1),
('en-GB', 'org_restore.submit',
 'Make this member an administrator', 'org_restore', 1),
('en-GB', 'dashboard.admin_restored',
 'On {date} somebody used the setup wizard to ask for a password reset link for the global administrator account {name}. If you did not expect this, change the server''s passwords and check that account.', 'dashboard', 1),
('en-GB', 'dashboard.one_global_admin',
 'Only one global administrator can sign in at the moment. If that account is lost, the server''s files are the only way back in. Add a second one: the steps are in docs/DEPLOYMENT.md, under "Adding a second global administrator".', 'dashboard', 1),
('en-GB', 'nav.staff_org_admins',
 'Staff: organisation administrators', 'nav', 1);
