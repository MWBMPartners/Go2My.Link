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
 * 🛂 Go2My.Link — Add and remove global administrators (#457, D-173)
 * ============================================================================
 *
 * The work behind the staff page /staff/global-administrators. A global
 * administrator gives an existing account the global administrator role, or
 * takes it away, after typing their own password again.
 *
 * The rules that keep this safe:
 *
 *   - Only the live copy changes anything (the test copies share its
 *     database, D-029).
 *   - The account given the role must exist, be switched on, have a confirmed
 *     e-mail address, and be neither suspended nor erased.
 *   - A removal is refused unless at least one OTHER global administrator is
 *     left who can sign in today and whose role has no end date. "Who can
 *     sign in" is decided by g2ml_globalAdminUsableSQL(), so a grant that ran
 *     out or was switched off never counts.
 *   - Changes are made one at a time, under a database lock, so two removals
 *     at the same moment cannot both pass the check.
 *   - Nothing is deleted. A removed role stays as a switched-off row in
 *     tblUserAccountTypes, and the record of who did it is written first, even
 *     with activity logging switched off.
 *   - Both changes end the account's sign-ins.
 *
 * Dependencies: db_query.php, effective_role.php, account_types.php, auth.php,
 * environment.php, update_admin.php (the password check),
 * admin_account_events.php, email.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #457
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_account_events.php'; // Who is told, and how.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_admin.php'; // g2ml_updateAdminReauthFromDatabase().

/** How long one change waits for another one to finish, in seconds. */
const G2ML_GLOBAL_ADMIN_LOCK_SECONDS = 10;

/** The name of the database lock: one per database, and short enough for MySQL. */
const G2ML_GLOBAL_ADMIN_LOCK_SQL = "CONCAT('g2ml-global-admin-', MD5(DATABASE()))";

/**
 * SQL: the account has a global-administrator grant that is switched on and in
 * date now, in the only organisation where such a grant counts.
 *
 * @param  string $users      The name tblUsers has in the statement (letters only, written in the code).
 * @param  string $condition  More conditions on `g`, starting with ' AND ', or ''.
 * @return string
 */
function g2ml_globalAdminLiveGrantSQL(string $users, string $condition): string
{
    return g2ml_roleGrantExistsSQL($users, 'GlobalAdmin', " AND `g`.`orgHandle` = '[default]' AND `g`.`isActive` = 1 AND (`g`.`expiresAt` IS NULL OR `g`.`expiresAt` > NOW()) AND `t`.`isActive` = 1" . $condition); // Switched on, in date, of an active type, in [default].
}

/**
 * SQL: the account is a global administrator who can be relied on to still be
 * there tomorrow. It can sign in today (switched on, not suspended, not erased,
 * password usable, e-mail confirmed), is not waiting to be erased, and its role
 * does not come from a grant with an end date.
 *
 * @param  string $users  The name tblUsers has in the statement.
 * @return string         A bracketed condition; no '?' values.
 */
function g2ml_globalAdminUsableSQL(string $users): string
{
    $u = '`' . $users . '`.'; // The account's columns.

    return '(' . g2ml_effectiveRoleSQL($users) . " = 'GlobalAdmin'" // The role in effect (#382).
        . ' AND ' . $u . '`isActive` = 1 AND ' . $u . '`isSuspended` = 0 AND ' . $u . '`emailVerified` = 1 AND ' . $u . '`forcePasswordReset` = 0' // Can sign in.
        . ' AND ' . $u . "`passwordHash` NOT IN ('', '[INVALIDATED]') AND " . $u . "`username` NOT LIKE '[erased-%'" // Not erased.
        . " AND NOT EXISTS (SELECT 1 FROM `tblDataDeletionRequests` AS `d` WHERE `d`.`userUID` = " . $u . "`userUID` AND `d`.`requestType` = 'deletion' AND `d`.`status` IN ('pending', 'processing'))" // Not about to be erased.
        . ' AND (NOT ' . g2ml_roleGrantExistsSQL($users, 'GlobalAdmin', '') . ' OR ' . g2ml_globalAdminLiveGrantSQL($users, ' AND `g`.`expiresAt` IS NULL') . '))'; // Set directly, or a grant with no end.
}

/**
 * SQL: the account holds the global administrator role in any form: it counts
 * now, or it is still written down (as the stored role or a live grant) and so
 * can be tidied away.
 *
 * @param  string $users  The name tblUsers has in the statement.
 * @return string
 */
function g2ml_globalAdminHolderSQL(string $users): string
{
    return '(`' . $users . "`.`role` = 'GlobalAdmin' OR " . g2ml_globalAdminLiveGrantSQL($users, '') . ')'; // Stored, or granted.
}

/**
 * Every account that holds the role, erased ones left out, by user name.
 *
 * @return array<int, array<string, mixed>>|null  Null when it cannot be read.
 */
function g2ml_globalAdminList(): ?array
{
    $rows = dbSelect( // Read only.
        'SELECT `u`.`userUID`, `u`.`username`, `u`.`email`, IF(' . g2ml_globalAdminUsableSQL('u') . ', 1, 0) AS `usable` ' // With whether each one counts.
        . "FROM `tblUsers` AS `u` WHERE `u`.`passwordHash` <> '' AND `u`.`username` NOT LIKE '[erased-%' AND " . g2ml_globalAdminHolderSQL('u') // Not erased.
        . ' ORDER BY `u`.`username` LIMIT 200', // By name; far more than there should ever be.
        '', // No values.
        [] // So none are bound.
    );

    if (!is_array($rows)) // Could not be read.
    {
        return null; // Not known.
    }

    return $rows; // All of them.
}

/**
 * The accounts whose user name or e-mail address holds some text, and that are
 * not global administrators now: 20 at most.
 *
 * @param  string $find  The text looked for.
 * @return array{accounts: array<int, array<string, mixed>>, cut: bool}
 */
function g2ml_globalAdminCandidates(string $find): array
{
    $none = ['accounts' => [], 'cut' => false]; // Nothing found.

    if ($find === '') // Never a list of everybody.
    {
        return $none; // Nothing to show.
    }

    $like = '%' . addcslashes($find, '\\%_') . '%'; // The signs LIKE reads are taken as themselves.
    $rows = dbSelect( // Read only.
        'SELECT `u`.`userUID`, `u`.`username`, `u`.`email`, `u`.`isActive`, `u`.`isSuspended`, `u`.`emailVerified` FROM `tblUsers` AS `u` ' // What the page shows about each.
        . "WHERE `u`.`passwordHash` <> '' AND `u`.`username` NOT LIKE '[erased-%' AND (`u`.`username` LIKE ? OR `u`.`email` LIKE ?) " // Not erased, and a match.
        . 'AND ' . g2ml_effectiveRoleSQL('u') . " <> 'GlobalAdmin' ORDER BY `u`.`username` LIMIT 21", // One more than is shown, to know.
        'ss', // The same text,
        [$like, $like] // for both columns.
    );

    if (!is_array($rows)) // Could not be read.
    {
        return $none; // Could not be read: show nothing.
    }

    return ['accounts' => array_slice($rows, 0, 20), 'cut' => count($rows) > 20]; // 20 shown, and whether there are more.
}

/**
 * A refusal.
 *
 * @param  string $error  The sentence to show.
 * @return array{success: bool, error: string, self: bool, tell: array<string, mixed>|null}
 */
function g2ml_globalAdminRefusal(string $error): array
{
    return ['success' => false, 'error' => $error, 'self' => false, 'tell' => null]; // Nothing was done.
}

/**
 * The role in effect now, read from the database.
 *
 * @param  int $userUID
 * @return string  '' when there is no such account or it cannot be read.
 * @phpstan-impure It reads the database, so the answer changes between calls.
 */
function g2ml_globalAdminRoleNow(int $userUID): string
{
    $row = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$userUID]); // Never the session.

    if (!is_array($row)) // Not found, or not read.
    {
        return ''; // No answer, so no role.
    }

    return (string) $row['role']; // As read.
}

/**
 * Give an existing account the global administrator role.
 *
 * @param  string    $copyRoot  This copy's folder (for the count of wrong passwords).
 * @param  int       $userUID   The account.
 * @param  string    $password  The signed-in global administrator's own password.
 * @param  int       $now       The time (Unix seconds).
 * @param  bool|null $liveCopy  Tests only; worked out from the copy when null.
 * @return array{success: bool, error: string, self: bool, tell: array<string, mixed>|null}
 */
function g2ml_staffAddGlobalAdmin(string $copyRoot, int $userUID, #[\SensitiveParameter] string $password, int $now, ?bool $liveCopy = null): array
{
    return g2ml_staffChangeGlobalAdmin('add', $copyRoot, $userUID, $password, $now, $liveCopy); // The shared checks, then the addition.
}

/**
 * Take the global administrator role away from an account, perhaps one's own.
 *
 * @param  string    $copyRoot
 * @param  int       $userUID
 * @param  string    $password
 * @param  int       $now
 * @param  bool|null $liveCopy
 * @return array{success: bool, error: string, self: bool, tell: array<string, mixed>|null}
 */
function g2ml_staffRemoveGlobalAdmin(string $copyRoot, int $userUID, #[\SensitiveParameter] string $password, int $now, ?bool $liveCopy = null): array
{
    return g2ml_staffChangeGlobalAdmin('remove', $copyRoot, $userUID, $password, $now, $liveCopy); // The shared checks, then the removal.
}

/**
 * The checks both changes share: live copy, who is asking, their password.
 * Then the change itself, one at a time.
 *
 * @param  string    $what  'add' or 'remove'.
 * @param  string    $copyRoot
 * @param  int       $userUID
 * @param  string    $password
 * @param  int       $now
 * @param  bool|null $liveCopy
 * @return array{success: bool, error: string, self: bool, tell: array<string, mixed>|null}
 */
function g2ml_staffChangeGlobalAdmin(string $what, string $copyRoot, int $userUID, #[\SensitiveParameter] string $password, int $now, ?bool $liveCopy): array
{
    if ($liveCopy === null) // The real answer.
    {
        $liveCopy = g2ml_cleanupAllowed(); // Only the live copy may change anything (D-029).
    }

    if ($liveCopy !== true) // A test copy shares the live database.
    {
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_test_copy', 'Nothing changed. This is not the live copy of the site. Make changes on the live site.')); // Said.
    }

    $notAllowed = g2ml_words('global_admins.error_not_allowed', 'Nothing changed. Only a global administrator can do this.'); // Said twice below.
    $actor      = getCurrentUser(); // Who is signed in.

    if ($actor === null) // Nobody.
    {
        return g2ml_globalAdminRefusal($notAllowed); // Refused.
    }

    $actorUID = (int) $actor['userUID']; // Their number.

    if (g2ml_globalAdminRoleNow($actorUID) !== 'GlobalAdmin') // Not one, whatever the session says.
    {
        return g2ml_globalAdminRefusal($notAllowed); // Refused.
    }

    $proof = g2ml_updateAdminReauthFromDatabase($copyRoot, $actorUID, $password, $now); // Their password again, with wrong tries counted (#384).

    if ($proof['ok'] !== true) // Not proved.
    {
        if ($proof['reason'] === 'locked') // Too many wrong ones.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_locked', 'Nothing changed. There have been too many wrong passwords. Wait a while, then try again.')); // Said.
        }

        if ($proof['reason'] === 'unavailable') // Wrong tries cannot be counted.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_unavailable', 'Nothing changed. Your password could not be checked just now.')); // Said.
        }

        // Otherwise the password was wrong.
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_password', 'Nothing changed. Your password is not right.')); // Said.
    }

    // One change at a time: the checks that follow stay true until the change is made.
    $lock = dbSelectOne('SELECT GET_LOCK(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . ', ?) AS `got`', 'i', [G2ML_GLOBAL_ADMIN_LOCK_SECONDS]); // 0 to 1: did this request get the lock?

    if (!is_array($lock) || (int) $lock['got'] !== 1) // Somebody else is still changing.
    {
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_busy', 'Nothing changed. Another change to the global administrators is being made. Try again in a moment.')); // Said.
    }

    try // The lock is always given back.
    {
        if (g2ml_globalAdminRoleNow($actorUID) !== 'GlobalAdmin') // Removed while this request waited.
        {
            return g2ml_globalAdminRefusal($notAllowed); // Refused.
        }

        return g2ml_globalAdminUnderLock($what, $actorUID, $userUID); // The checks and the change.
    }
    finally // Success, refusal or fault.
    {
        dbSelectOne('SELECT RELEASE_LOCK(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . ') AS `released`'); // Next, please.
    }
}

/**
 * Check the account, write the record, make the change. Only called with the
 * lock held.
 *
 * @param  string $what      'add' or 'remove'.
 * @param  int    $actorUID  The global administrator asking.
 * @param  int    $userUID   The account changed.
 * @return array{success: bool, error: string, self: bool, tell: array<string, mixed>|null}
 */
function g2ml_globalAdminUnderLock(string $what, int $actorUID, int $userUID): array
{
    $account = dbSelectOne( // Everything the checks need,
        'SELECT `u`.`username`, `u`.`email`, `u`.`orgHandle`, `u`.`passwordHash`, `u`.`isActive`, `u`.`isSuspended`, `u`.`emailVerified`, ' // in one read:
        . g2ml_effectiveRoleSQL('u') . ' AS `role`, IF(' . g2ml_globalAdminHolderSQL('u') . ', 1, 0) AS `holds`, IF(' . g2ml_globalAdminLiveGrantSQL('u', ' AND `g`.`expiresAt` IS NOT NULL') . ', 1, 0) AS `ends`, ' // the role now, whether it is held, whether it is due to end,
        . "(SELECT COUNT(*) FROM `tblDataDeletionRequests` AS `d` WHERE `d`.`userUID` = `u`.`userUID` AND `d`.`requestType` = 'deletion' AND `d`.`status` IN ('pending', 'processing')) AS `erasing` " // and whether an erasure is waiting.
        . 'FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', // This account only.
        'i', // A number.
        [$userUID] // Which.
    );

    if (!is_array($account)) // No such account, or not read.
    {
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_no_account', 'Nothing changed. There is no such account.')); // Said.
    }

    if ($what === 'add') // Who may be given the role.
    {
        $erased = ((string) $account['passwordHash'] === '' || str_starts_with((string) $account['username'], '[erased-')); // As the erasure code leaves an account.

        if ($erased || (int) $account['isActive'] !== 1 || (int) $account['isSuspended'] !== 0 || (int) $account['emailVerified'] !== 1 || (int) $account['erasing'] !== 0) // Not somebody who can use it.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_state', 'Nothing changed. Only an account that is switched on, not suspended, not waiting to be erased and has a confirmed e-mail address can be made a global administrator.')); // Said.
        }

        if ($account['role'] === 'GlobalAdmin' && (int) $account['ends'] === 0) // Nothing to do.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_already', 'Nothing changed. That person is already a global administrator.')); // Said.
        }

        $action = 'add'; // Checked: add.
    }
    else // Who may lose it.
    {
        if ((int) $account['holds'] !== 1) // Nothing to take away.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_not_holder', 'Nothing changed. That person is not a global administrator.')); // Said.
        }

        $others = dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblUsers` AS `u` WHERE `u`.`userUID` <> ? AND ' . g2ml_globalAdminUsableSQL('u'), 'i', [$userUID]); // Who would be left.

        if (!is_array($others) || (int) $others['total'] < 1) // Nobody, or not known.
        {
            return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_last', 'Nothing changed. At least one other global administrator who can sign in must remain.')); // Said.
        }

        $action = 'remove'; // Checked: remove.
    }

    $record = ['userUID' => $actorUID, 'logData' => ['targetUserUID' => $userUID]]; // Numbers only.

    // The record first: without it nothing is changed. Staff records are kept whatever the logging setting says.
    if ($action === 'add') // The action name is written out, so the list of staff records can be checked.
    {
        $recorded = logActivity('global_admin_given', 'started', 200, $record); // Before the addition.
    }
    else
    {
        $recorded = logActivity('global_admin_removed', 'started', 200, $record); // Before the removal.
    }

    if ($recorded !== true) // Not written.
    {
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_record', 'Nothing changed, because this could not be written to the activity log.')); // Said.
    }

    $done = g2ml_globalAdminWrite($action, $actorUID, $userUID, (string) $account['orgHandle'], (string) $account['role']); // All or nothing.
    $end  = 'failed'; // The end of the story.
    $code = 500; // Until shown otherwise.

    if ($done) // It worked.
    {
        $end  = 'success'; // The status...
        $code = 200; // ...and its code.
    }

    if ($action === 'add') // Written out for the same reason.
    {
        logActivity('global_admin_given', $end, $code, $record); // How the addition ended.
    }
    else
    {
        logActivity('global_admin_removed', $end, $code, $record); // How the removal ended.
    }

    if (!$done) // Rolled back.
    {
        return g2ml_globalAdminRefusal(g2ml_words('global_admins.error_write', 'Nothing changed. The change could not be saved. Please try again.')); // Said.
    }

    return [ // What the page needs.
        'success' => true, // Done.
        'error'   => '', // No error.
        'self'    => ($action === 'remove' && $actorUID === $userUID), // They have just removed themself.
        'tell'    => g2ml_globalAdminMessage($action, (string) $account['username'], (string) $account['email']), // Sent after the page.
    ];
}

/**
 * The database changes of one addition or removal, in one transaction.
 *
 * @param  string $action     'add' or 'remove'.
 * @param  int    $actorUID
 * @param  int    $userUID
 * @param  string $orgHandle  The account's organisation.
 * @param  string $role       The account's role in effect before the change.
 * @return bool               False when nothing was changed.
 */
function g2ml_globalAdminWrite(string $action, int $actorUID, int $userUID, string $orgHandle, string $role): bool
{
    if (!dbBeginTransaction()) // No transaction, no change.
    {
        return false; // Nothing was done.
    }

    $done = false; // Until every step has worked.

    try // A fault undoes the lot.
    {
        if ($action === 'add') // Which change.
        {
            $done = g2ml_globalAdminWriteAdd($actorUID, $userUID, $orgHandle, $role); // The grant and the role.
        }
        else
        {
            $done = g2ml_globalAdminWriteRemove($actorUID, $userUID, $orgHandle); // Switch off and lower.
        }

        // Every sign-in ends: an old one never gains, or keeps, global powers.
        if ($done && dbUpdate('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `isActive` = 1', 'i', [$userUID]) === false) // All of this account's sign-ins.
        {
            $done = false; // Undo everything.
        }

        if ($done) // Keep it.
        {
            $done = dbCommit(); // Saved, or not.
        }
    }
    catch (\Throwable $problem) // Anything at all.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: a global administrator change failed: ' . $problem->getMessage()); // Written down.
        $done = false; // Not done.
    }

    if (!$done) // Undo.
    {
        dbRollback(); // Nothing is left half done.
    }

    return $done; // What happened.
}

/**
 * Give the role: the grant with no end date, and the stored role.
 *
 * @param  int    $actorUID
 * @param  int    $userUID
 * @param  string $orgHandle
 * @param  string $role
 * @return bool
 */
function g2ml_globalAdminWriteAdd(int $actorUID, int $userUID, string $orgHandle, string $role): bool
{
    // An organisation administrator set straight in the database holds no grant; give one, so a later removal gives the role back.
    if ($role === 'Admin' && $orgHandle !== '[default]' && assignAccountType($userUID, 'admin', $orgHandle, $actorUID)['success'] !== true) // Only when the role is an organisation one.
    {
        return false; // Stop: undo.
    }

    if (assignAccountType($userUID, 'global-admin', '[default]', $actorUID)['success'] !== true) // Given, or switched back on.
    {
        return false; // Stop: undo.
    }

    // A grant that was due to end no longer does.
    if (dbUpdate("UPDATE `tblUserAccountTypes` SET `expiresAt` = NULL WHERE `userUID` = ? AND `orgHandle` = '[default]' AND `accountTypeID` = 'global-admin'", 'i', [$userUID]) === false) // This grant only.
    {
        return false; // Stop: undo.
    }

    if (dbUpdate("UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = ?", 'i', [$userUID]) === false) // The stored copy.
    {
        return false; // Stop: undo.
    }

    return g2ml_globalAdminRoleNow($userUID) === 'GlobalAdmin'; // It must count now.
}

/**
 * Take the role away: the grants are switched off (never deleted) and the
 * stored role goes back to the organisation role.
 *
 * @param  int    $actorUID
 * @param  int    $userUID
 * @param  string $orgHandle
 * @return bool
 */
function g2ml_globalAdminWriteRemove(int $actorUID, int $userUID, string $orgHandle): bool
{
    $off = dbUpdate( // Kept, not deleted:
        'UPDATE `tblUserAccountTypes` AS `g` INNER JOIN `tblAccountTypes` AS `t` ON `t`.`accountTypeID` = `g`.`accountTypeID` ' // every grant of a global role,
        . "SET `g`.`isActive` = 0 WHERE `g`.`userUID` = ? AND `t`.`roleName` = 'GlobalAdmin'", // in any organisation, is switched off.
        'i', // A number.
        [$userUID] // Whose.
    );

    if ($off === false) // Not saved.
    {
        return false; // Stop: undo.
    }

    /*
     * A role set straight in the database has no grant row. One switched-off
     * row is written, so the removal is on file and a stale stored role (for
     * example from an organisation change already under way) counts for
     * nothing (effective_role.php).
     */
    $kept = dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `accountTypeID` = 'global-admin'", 'i', [$userUID]); // Is there a row at all?

    if (!is_array($kept)) // Not read.
    {
        return false; // Stop: undo.
    }

    if ((int) $kept['total'] === 0 && dbInsert("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `grantedByUserUID`, `isActive`) VALUES (?, '[default]', 'global-admin', ?, 0)", 'ii', [$userUID, $actorUID]) === false) // Write it switched off.
    {
        return false; // Stop: undo.
    }

    // What is left: the highest grant that counts now in their own organisation.
    $left = dbSelectOne( // Grants that count now,
        'SELECT `t`.`roleName` FROM `tblUserAccountTypes` AS `g` INNER JOIN `tblAccountTypes` AS `t` ON `t`.`accountTypeID` = `g`.`accountTypeID` ' // with their types,
        . 'WHERE `g`.`userUID` = ? AND `g`.`orgHandle` = ? AND `g`.`isActive` = 1 AND (`g`.`expiresAt` IS NULL OR `g`.`expiresAt` > NOW()) AND `t`.`isActive` = 1 ' // in their own organisation only,
        . 'ORDER BY `t`.`roleLevel` DESC LIMIT 1', // highest first.
        'is', // A number and a handle.
        [$userUID, $orgHandle] // Whose, and where.
    );

    if ($left === false) // Not read.
    {
        return false; // Stop: undo.
    }

    $role = 'User'; // With no grant, an ordinary account.

    if ($left === null) // Every account keeps at least the basic type.
    {
        if (assignAccountType($userUID, 'user', $orgHandle, $actorUID)['success'] !== true) // Given in their organisation.
        {
            return false; // Stop: undo.
        }
    }
    else
    {
        $role = (string) $left['roleName']; // The organisation role that is left.
    }

    if (dbUpdate('UPDATE `tblUsers` SET `role` = ? WHERE `userUID` = ?', 'si', [$role, $userUID]) === false) // The stored copy.
    {
        return false; // Stop: undo.
    }

    return g2ml_globalAdminRoleNow($userUID) !== 'GlobalAdmin'; // It must be gone.
}

/**
 * The e-mail about a change: to every global administrator, and to the person
 * changed (who, after a removal, is no longer one of them).
 *
 * @param  string $action    'add' or 'remove'.
 * @param  string $username
 * @param  string $email
 * @return array{addresses: array<int, string>, subject: string, heading: string, lines: array<int, string>}
 */
function g2ml_globalAdminMessage(string $action, string $username, string $email): array
{
    $addresses   = g2ml_globalAdminAddresses(); // Everyone who holds it now.
    $addresses[] = $email; // The person changed.

    if ($action === 'add') // Which sentence.
    {
        $what = g2ml_words('global_admins.mail_added', '{name} was made a global administrator of Go2My.Link.', ['name' => $username]); // Added.
    }
    else
    {
        $what = g2ml_words('global_admins.mail_removed', '{name} is no longer a global administrator of Go2My.Link.', ['name' => $username]); // Removed.
    }

    return [ // The message, ready to send.
        'addresses' => array_values(array_unique($addresses)), // Each person once.
        'subject'   => 'Go2My.Link: the global administrators have changed', // The subject line.
        'heading'   => g2ml_words('global_admins.mail_heading', 'The global administrators have changed'), // The heading inside.
        'lines'     => [ // The sentences.
            $what, // What happened.
            g2ml_words('global_admins.mail_worry', 'If you did not expect this, check the list of global administrators on the dashboard at once.'), // What to do if it was not expected.
        ], // End of the sentences.
    ];
}
