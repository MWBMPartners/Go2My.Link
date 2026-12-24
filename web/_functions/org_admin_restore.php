<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🏢 Go2My.Link — Give an organisation a new administrator (#456, D-172)
 * ============================================================================
 *
 * For an organisation whose administrator is lost. A global administrator
 * picks a person who is ALREADY a member, says how they checked the request,
 * types their own password again, and that member becomes an administrator.
 * Nobody from outside the organisation can be brought in (owner's answer,
 * D-172), nobody is demoted and nobody is signed in as anybody else.
 *
 * The change itself is made by changeMemberRole() (org.php); this file only
 * adds the checks around it, the record and the e-mails. How the person was
 * checked is chosen from a fixed list, so no personal details are typed into
 * the record.
 *
 * Dependencies: db_query.php, effective_role.php, org.php, auth.php,
 * account_types.php, environment.php, update_admin.php (the password check),
 * admin_account_events.php, email.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #456
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
$g2mlGuardScriptPath = ''; // Not reported: nothing to compare.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Asked for directly.
{
    header('Location: https://go2my.link'); // Send them to the site.
    exit; // Run nothing here.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_account_events.php'; // Who is told, and how.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_admin.php'; // g2ml_updateAdminReauthFromDatabase().

/**
 * The ways a request can have been checked. The key is what is recorded.
 *
 * @return array<string, string>  Key => words for the screen.
 */
function g2ml_orgAdminCheckMethods(): array
{
    return [ // Fixed: no free text.
        'known_contact' => g2ml_words('org_restore.check_known_contact', 'A person we already know as their contact'),
        'company_email' => g2ml_words('org_restore.check_company_email', 'A message from the organisation\'s own e-mail domain'),
        'phone_on_file' => g2ml_words('org_restore.check_phone_on_file', 'A call to a telephone number we already held'),
        'other'         => g2ml_words('org_restore.check_other', 'Another way'),
    ];
}

/**
 * A refusal, in the shape g2ml_staffGiveOrgAdmin() answers with.
 *
 * @param  string $error  The sentence to show.
 * @return array{success: bool, error: string, emailFailed: int}
 */
function g2ml_orgAdminRefusal(string $error): array
{
    return ['success' => false, 'error' => $error, 'emailFailed' => 0]; // Nothing was done.
}

/**
 * Make a member of an organisation one of its administrators, on the word of a
 * global administrator.
 *
 * @param  string    $copyRoot     This copy's folder (for the count of wrong passwords).
 * @param  string    $orgHandle    The organisation.
 * @param  int       $userUID      The member to promote.
 * @param  string    $password     The signed-in global administrator's own password.
 * @param  string    $checkMethod  A key of g2ml_orgAdminCheckMethods().
 * @param  int       $now          The time (Unix seconds).
 * @param  bool|null $liveCopy     Tests only; worked out from the copy when null.
 * @return array{success: bool, error: string, emailFailed: int}
 */
function g2ml_staffGiveOrgAdmin(string $copyRoot, string $orgHandle, int $userUID, #[\SensitiveParameter] string $password, string $checkMethod, int $now, ?bool $liveCopy = null): array
{
    if ($liveCopy === null) // The real answer.
    {
        $liveCopy = g2ml_cleanupAllowed(); // Only the live copy may change anything (D-029).
    }

    if ($liveCopy !== true) // A test copy shares the live database.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_test_copy', 'Nothing changed. This is not the live copy of the site. Make changes on the live site.'));
    }

    $actor = getCurrentUser(); // Who is signed in.

    if ($actor === null) // Nobody.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_not_allowed', 'Nothing changed. Only a global administrator can do this.'));
    }

    $actorUID = (int) $actor['userUID']; // Their number.
    $actorRow = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$actorUID]); // Their role from the database, not the session.

    if (!is_array($actorRow) || $actorRow['role'] !== 'GlobalAdmin') // Not a global administrator, or not known.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_not_allowed', 'Nothing changed. Only a global administrator can do this.'));
    }

    if ($orgHandle === '' || $orgHandle === '[default]') // The shared place every new account starts in.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_default', 'Nothing changed. That is not an organisation that can have its own administrator.'));
    }

    if (!array_key_exists($checkMethod, g2ml_orgAdminCheckMethods())) // Not on the list.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_check', 'Nothing changed. Choose how you checked this request.'));
    }

    $member = dbSelectOne(
        'SELECT `u`.`username`, `u`.`email`, `u`.`passwordHash`, `u`.`isActive`, `u`.`isSuspended`, `u`.`emailVerified`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role` ' // The role in effect (#382).
        . 'FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `u`.`orgHandle` = ? LIMIT 1', // Only a member of this organisation.
        'is',
        [$userUID, $orgHandle]
    );

    if (!is_array($member)) // Not a member, or not known.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_not_member', 'Nothing changed. That person is not a member of this organisation.'));
    }

    $erased = ((string) $member['passwordHash'] === '' || str_starts_with((string) $member['username'], '[erased-')); // As the erasure code leaves an account.

    if ($erased || (int) $member['isActive'] !== 1 || (int) $member['isSuspended'] !== 0 || (int) $member['emailVerified'] !== 1) // Not somebody who can use the role.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_member_state', 'Nothing changed. Only a member whose account is switched on, not suspended and has a confirmed e-mail address can be made an administrator.'));
    }

    if ($member['role'] === 'GlobalAdmin' || getEffectiveRole($userUID) === 'GlobalAdmin') // Their role is not an organisation role.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_global_admin', 'Nothing changed. That person is a global administrator.'));
    }

    if ($member['role'] === 'Admin') // Nothing to do.
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_already', 'Nothing changed. That person is already an administrator of this organisation.'));
    }

    $proof = g2ml_updateAdminReauthFromDatabase($copyRoot, $actorUID, $password, $now); // Their password again, with wrong tries counted (#384).

    if ($proof['ok'] !== true) // Not proved.
    {
        if ($proof['reason'] === 'locked') // Too many wrong ones.
        {
            return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_locked', 'Nothing changed. There have been too many wrong passwords. Wait a while, then try again.'));
        }

        if ($proof['reason'] === 'unavailable') // Wrong tries cannot be counted.
        {
            return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_unavailable', 'Nothing changed. Your password could not be checked just now.'));
        }

        // Otherwise the password was wrong.
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_password', 'Nothing changed. Your password is not right.'));
    }

    $details = ['targetUserUID' => $userUID, 'checkedBy' => $checkMethod]; // What the record holds: numbers and a fixed word.

    // The record first: without it nothing is changed.
    if (logActivity('org_admin_given', 'started', 200, ['userUID' => $actorUID, 'orgHandle' => $orgHandle, 'logData' => $details]) !== true)
    {
        return g2ml_orgAdminRefusal(g2ml_words('org_restore.error_record', 'Nothing changed, because this could not be written to the activity log.'));
    }

    $changed = changeMemberRole($orgHandle, $userUID, 'Admin'); // The ordinary way of changing a role.

    if ($changed['success'] !== true) // It said no.
    {
        logActivity('org_admin_given', 'failed', 500, ['userUID' => $actorUID, 'orgHandle' => $orgHandle, 'logData' => $details]); // The end of the story.

        return g2ml_orgAdminRefusal((string) $changed['error']); // Its own words.
    }

    logActivity('org_admin_given', 'success', 200, ['userUID' => $actorUID, 'orgHandle' => $orgHandle, 'logData' => $details]); // Done.

    $told = g2ml_orgAdminTell($orgHandle, $userUID, (string) $member['username'], (string) $member['email']); // Everyone concerned.

    return ['success' => true, 'error' => '', 'emailFailed' => $told['failed']];
}

/**
 * E-mail the new administrator and every other administrator of the
 * organisation, including the one believed lost, so a wrong claim is noticed.
 *
 * @param  string $orgHandle
 * @param  int    $userUID    The new administrator.
 * @param  string $username   Their user name.
 * @param  string $email      Their address.
 * @return array{sent: int, failed: int}
 */
function g2ml_orgAdminTell(string $orgHandle, int $userUID, string $username, string $email): array
{
    $addresses = [$email]; // The new administrator.
    $rows      = dbSelect('SELECT `u`.`email` FROM `tblUsers` AS `u` WHERE `u`.`orgHandle` = ? AND `u`.`userUID` <> ? AND `u`.`passwordHash` <> \'\' AND ' . g2ml_effectiveRoleSQL('u') . " = 'Admin' LIMIT 20", 'si', [$orgHandle, $userUID]); // The others, switched on or not.

    if (is_array($rows)) // Read.
    {
        foreach ($rows as $row) // Each.
        {
            $addresses[] = (string) $row['email']; // Their address.
        }
    }

    return g2ml_sendAdminNotices(
        $addresses,
        'Go2My.Link: a new administrator for your organisation', // The subject.
        g2ml_words('org_restore.mail_heading', 'A new administrator for your organisation'),
        [
            g2ml_words('org_restore.mail_who', 'Go2My.Link staff made {name} an administrator of the organisation {org}. Nobody was removed or signed in as somebody else.', ['name' => $username, 'org' => $orgHandle]),
            g2ml_words('org_restore.mail_worry', 'If you did not expect this, reply to this e-mail at once.'),
        ]
    );
}
