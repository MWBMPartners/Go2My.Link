<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * ⏳ Go2My.Link — The role that counts now (#382)
 * ============================================================================
 *
 * tblUsers.role is a stored copy of what an account's type grants
 * (tblUserAccountTypes) give it. The copy is worked out again only when a type
 * is given or taken away, so a grant that simply ran out (expiresAt) left the
 * old role behind, and every place that read the stored role went on trusting
 * it. So every place that decides what an account may do asks the database for
 * the role THAT COUNTS NOW, with the condition built here.
 *
 * The rules only ever LOWER a stored role, never raise it:
 *
 *   GlobalAdmin  No longer counts when the account has at least one
 *                global-administrator grant row (on, off or expired) and none
 *                that counts now: switched on, in date, of an active type and
 *                in the [default] organisation. The same rule as #376
 *                (org.php → g2ml_orgGlobalAdminCondition()). The account then
 *                counts as Admin if it holds a live Admin grant in its own
 *                organisation, otherwise as User.
 *   Admin        No longer counts when an Admin grant for the account's own
 *                organisation has expired, and neither another live Admin
 *                grant there nor a live global-administrator grant stands. It
 *                then counts as User.
 *   Anything     An administrator with no grant row at all for that role (set
 *   else         straight in the database, such as a first administrator made
 *                by hand) keeps it.
 *
 * The answer comes from ONE statement, so a database fault gives no answer at
 * all, never a different role.
 *
 * Dependencies: db_query.php (dbUpdate) for g2ml_roleSyncStored() only.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#382)
 *
 * 📖 References:
 *     - tblUserAccountTypes: web/_sql/schema/015_account_types.sql
 *     - Correlated subqueries: https://dev.mysql.com/doc/refman/8.4/en/correlated-subqueries.html
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The real resolved paths are compared, not just the file names (#198).
$g2mlGuardScriptPath = ''; // Nothing run directly until shown otherwise.

// The server names the script being run.
if (isset($_SERVER['SCRIPT_FILENAME']))
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // As given.
}

// This file itself was asked for.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link'); // Send the visitor to the main site.
    exit; // Stop here.
}
unset($g2mlGuardScriptPath); // Not needed again.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

/**
 * PURE — "does this account hold a grant of this role that meets these
 * conditions?", as SQL.
 *
 * @param  string $users      The name tblUsers has in the surrounding statement.
 * @param  string $roleName   'GlobalAdmin' or 'Admin' (written in the code, never from a request).
 * @param  string $condition  More conditions on `g` (the grant) and `t` (its type), starting with ' AND ', or ''.
 * @return string             An EXISTS (...) condition.
 */
function g2ml_roleGrantExistsSQL(string $users, string $roleName, string $condition): string
{
    // One row is enough.
    return "EXISTS (SELECT 1 FROM `tblUserAccountTypes` AS `g`"
        . ' INNER JOIN `tblAccountTypes` AS `t` ON `t`.`accountTypeID` = `g`.`accountTypeID`' // The grant's type.
        . ' WHERE `g`.`userUID` = `' . $users . '`.`userUID`'                               // This account's.
        . " AND `t`.`roleName` = '" . $roleName . "'"                                       // Of this role.
        . $condition . ')';                                                                 // And whatever else is asked.
}

/**
 * PURE — the SQL expression giving the role that counts now for the account in
 * the surrounding statement. It takes no '?' values.
 *
 * Use it wherever the stored role decides anything, for example:
 *   'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?'
 *
 * @param  string $users  The name tblUsers has in that statement (letters only).
 * @return string         A bracketed CASE expression.
 */
function g2ml_effectiveRoleSQL(string $users): string
{
    // Only a plain name is ever put into the statement.
    if (preg_match('/\A[A-Za-z]{1,20}\z/', $users) !== 1)
    {
        throw new InvalidArgumentException('g2ml_effectiveRoleSQL() needs a plain table name.'); // A mistake in the code.
    }

    // A grant counts now: switched on, in date, of an active type.
    $live = ' AND `g`.`isActive` = 1 AND (`g`.`expiresAt` IS NULL OR `g`.`expiresAt` > NOW()) AND `t`.`isActive` = 1';

    // Any global-administrator grant row at all, on, off or expired.
    $anyGlobal = g2ml_roleGrantExistsSQL($users, 'GlobalAdmin', '');

    // A global-administrator grant that counts now: only ever in [default].
    $liveGlobal = g2ml_roleGrantExistsSQL($users, 'GlobalAdmin', $live . " AND `g`.`orgHandle` = '[default]'");

    // The account's own organisation, as the grant must name it.
    $ownOrg = ' AND `g`.`orgHandle` = `' . $users . '`.`orgHandle`';

    // An Admin grant there that counts now.
    $liveAdmin = g2ml_roleGrantExistsSQL($users, 'Admin', $live . $ownOrg);

    // An Admin grant there that has run out.
    $expiredAdmin = g2ml_roleGrantExistsSQL($users, 'Admin', $ownOrg . ' AND `g`.`expiresAt` IS NOT NULL AND `g`.`expiresAt` <= NOW()');

    // The stored role, named once.
    $stored = '`' . $users . '`.`role`';

    // The stored role, lowered only where its grant no longer stands.
    return '(CASE'
        . ' WHEN ' . $stored . " = 'GlobalAdmin' AND " . $anyGlobal . ' AND NOT ' . $liveGlobal           // A stale global administrator.
        . ' THEN (CASE WHEN ' . $liveAdmin . " THEN 'Admin' ELSE 'User' END)"                             // What is left.
        . ' WHEN ' . $stored . " = 'Admin' AND " . $expiredAdmin . ' AND NOT ' . $liveAdmin . ' AND NOT ' . $liveGlobal // An expired administrator.
        . " THEN 'User'"                                                                                  // An ordinary account.
        . ' ELSE ' . $stored . ' END)';                                                                   // Everyone else: as stored.
}

/**
 * Write the role that counts now into tblUsers.role, for one account or for
 * every account whose stored role has fallen out of date. One statement: it
 * only lowers roles, and a database fault changes nothing.
 *
 * The caller decides whether this copy of the site may write it (only the live
 * copy does; see environment.php → g2ml_cleanupAllowed()). Access never
 * depends on this having run: every check uses g2ml_effectiveRoleSQL().
 *
 * @param  int|null $userUID  One account, or null for all.
 * @return int|false          Accounts changed, or false when the database refused.
 */
function g2ml_roleSyncStored(?int $userUID = null): int|false
{
    // The role that counts now.
    $effective = g2ml_effectiveRoleSQL('u');

    // Only administrators can be out of date, and only those that differ are written.
    $sql = 'UPDATE `tblUsers` AS `u` SET `u`.`role` = ' . $effective
        . " WHERE `u`.`role` IN ('GlobalAdmin', 'Admin') AND `u`.`role` <> " . $effective;
    $types  = ''; // No values unless one account is named.
    $params = []; // The same.

    // One account only.
    if ($userUID !== null)
    {
        $sql    .= ' AND `u`.`userUID` = ?'; // This one.
        $types   = 'i'; // A number.
        $params  = [$userUID]; // Which.
    }

    // Written.
    $changed = dbUpdate($sql, $types, $params);

    // Said, so a lost role can be traced; no personal data beyond the account number.
    if (is_int($changed) && $changed > 0)
    {
        // Whose, when only one was asked about.
        $who = 'accounts changed: ' . $changed;

        // One account.
        if ($userUID !== null)
        {
            $who = 'account ' . $userUID; // Its number.
        }

        // Tell the server log which account (or none) had its stored role lowered.
        g2ml_serverLog('[Go2My.Link] NOTICE: a stored role was lowered because its account type grant had run out or been removed (' . $who . ') (#382).');
    }

    // The count, or false.
    return $changed;
}
