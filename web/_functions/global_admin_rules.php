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
 * 🛂 Go2My.Link — Which global administrators count, and the lock (#457, #461)
 * ============================================================================
 *
 * The one place that says who is a global administrator that can be relied on,
 * and the one database lock under which anything that depends on that is done:
 * adding and removing (global_admin.php), asking to be erased and carrying an
 * erasure out (data_rights.php, D-173), and the dashboard's warning
 * (admin_account_events.php).
 *
 * Dependencies: db_query.php (the database), effective_role.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #461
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php'; // The role in effect now (#382).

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
 * Take the lock that changes to the global administrators are made under. It
 * waits G2ML_GLOBAL_ADMIN_LOCK_SECONDS for another request to finish.
 *
 * @return bool  False when it was not given: change nothing.
 * @phpstan-impure It asks the database, so the answer changes between calls.
 */
function g2ml_globalAdminLock(): bool
{
    $lock = dbSelectOne('SELECT GET_LOCK(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . ', ?) AS `got`', 'i', [G2ML_GLOBAL_ADMIN_LOCK_SECONDS]); // 1 means this request has it.

    return (is_array($lock) && (int) $lock['got'] === 1); // Only a clear yes counts.
}

/**
 * Give the lock back.
 *
 * @return void
 */
function g2ml_globalAdminUnlock(): void
{
    dbSelectOne('SELECT RELEASE_LOCK(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . ') AS `released`'); // The next request may go on.
}

/**
 * Whether an account is a global administrator now, and whether erasing it must
 * wait: it must when no OTHER global administrator who can be relied on would be
 * left (#461, D-173). Ask with the lock held, and keep it until what depends on
 * the answer is done.
 *
 * @param  int $userUID
 * @return array{admin: bool, held: bool}|null  Null when it cannot be read: erase nothing.
 * @phpstan-impure It reads the database, so the answer changes between calls.
 */
function g2ml_globalAdminErasureState(int $userUID): ?array
{
    $account = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$userUID]); // The role in effect now.

    if ($account === false) // Not read.
    {
        return null; // Not known.
    }

    if ($account === null || $account['role'] !== 'GlobalAdmin') // Anybody else.
    {
        return ['admin' => false, 'held' => false]; // Nothing to protect.
    }

    $others = dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblUsers` AS `u` WHERE `u`.`userUID` <> ? AND ' . g2ml_globalAdminUsableSQL('u'), 'i', [$userUID]); // Who would be left.

    if (!is_array($others)) // Not read.
    {
        return null; // Not known.
    }

    return ['admin' => true, 'held' => ((int) $others['total'] < 1)]; // Held when nobody else counts.
}
