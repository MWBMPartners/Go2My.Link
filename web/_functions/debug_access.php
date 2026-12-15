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
 * 🔏 Go2My.Link — Who May See Debug Output (#319)
 * ============================================================================
 *
 * One rule, on every web address, including test (alpha, beta, rc) and local ones: the
 * debug panel and any error details on screen are shown only to a signed-in
 * global administrator. Everyone else sees a normal page.
 * Decision: docs/decisions/D-011-debug-panel-global-admin.md
 *
 * The rule "fails closed": if we cannot prove who the visitor is (no session,
 * database down, an error early in the request), nothing is shown.
 *
 * On alpha, beta, rc and local addresses a global administrator always gets debug
 * output. On the live site they must also add ?debug=true to the address.
 *
 * Dependencies: db_query.php (dbSelectOne()), environment.php
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#319)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

/**
 * Return the user number of the signed-in global administrator, or 0 when the
 * visitor is not one or this cannot be checked.
 *
 * The answer comes from the database, not from the role copied into the PHP
 * session at sign-in, so an administrator who has since been demoted,
 * suspended or signed out gets nothing. A visitor with no sign-in session
 * costs no database query.
 *
 * @return int  The userUID, or 0
 */
function g2ml_signedInGlobalAdminUID(): int
{
    if (!isset($_SESSION['user_uid']) || (int) $_SESSION['user_uid'] <= 0)
    {
        return 0;
    }

    // Without a session token there is no database session to check, so refuse.
    if (!isset($_SESSION['session_token']) || !is_string($_SESSION['session_token']) || $_SESSION['session_token'] === '')
    {
        return 0;
    }

    // Without the database helper the check cannot be made, so refuse.
    if (!function_exists('dbSelectOne'))
    {
        return 0;
    }

    // Keep the user number as a whole number for the query and the comparison below.
    $sessionUserUID = (int) $_SESSION['user_uid'];

    try
    {
        $row = dbSelectOne(
            // The role is the one that counts now (#382).
            "SELECT `u`.`userUID`
             FROM `tblUserSessions` AS `s`
             INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
             WHERE `s`.`sessionToken` = ?
               AND `s`.`userUID` = ?
               AND `s`.`isActive` = 1
               AND `s`.`expiresAt` > NOW()
               AND " . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin'
               AND `u`.`isActive` = 1
               AND `u`.`isSuspended` = 0
             LIMIT 1",
            'si',
            [hash('sha256', $_SESSION['session_token']), $sessionUserUID]
        );
    }
    catch (\Throwable $e)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: could not check for a global administrator, so debug output stays off: ' . $e->getMessage());
        return 0;
    }

    // The database must return the same user as the session claims; anything else is a refusal.
    if (!is_array($row) || !isset($row['userUID']) || (int) $row['userUID'] !== $sessionUserUID)
    {
        return 0;
    }

    return $sessionUserUID;
}

/**
 * Say whether this request asks for debug output, given who is already known to
 * be a global administrator. This does not decide who the visitor is.
 *
 * @param  string $environment     'alpha', 'beta', 'rc', 'local' or 'production'
 * @param  mixed  $debugParameter  The ?debug= value from the address, if any
 * @return bool
 */
function g2ml_debugWanted(string $environment, mixed $debugParameter): bool
{
    if ($environment === 'local' || g2ml_isTestEnvironment($environment))
    {
        return true;
    }

    return ($debugParameter === 'true');
}

/**
 * Decide debug mode for this request: define G2ML_DEBUG and, for a global
 * administrator only, let PHP show errors on screen.
 *
 * Call it once, after the session has been started and checked.
 *
 * @param  string $environment     'alpha', 'beta', 'rc', 'local' or 'production'
 * @param  mixed  $debugParameter  The ?debug= value from the address, if any
 * @return void
 */
function g2ml_applyDebugMode(string $environment, mixed $debugParameter): void
{
    $adminUID = 0;

    // Only look up who the visitor is when debug output is wanted at all.
    if (g2ml_debugWanted($environment, $debugParameter))
    {
        $adminUID = g2ml_signedInGlobalAdminUID();
    }

    // Remember who was approved (0 for nobody), so printing can be re-checked later.
    $GLOBALS['_g2ml_debug_user_uid'] = $adminUID;

    // Debug mode is on only when a global administrator was found.
    define('G2ML_DEBUG', $adminUID > 0);

    if ($adminUID > 0 && function_exists('ini_set'))
    {
        // 📖 Reference: https://www.php.net/manual/en/function.ini-set.php
        ini_set('display_errors', '1');
        error_reporting(E_ALL);
    }
}

/**
 * Say whether debug output may be printed right now.
 *
 * Checked again at the moment of printing, because the administrator may have
 * signed out during this request. It needs no database, so it also works while
 * reporting a database failure.
 *
 * @return bool
 */
function g2ml_debugOutputAllowed(): bool
{
    if (!defined('G2ML_DEBUG') || G2ML_DEBUG !== true)
    {
        return false;
    }

    if (isset($GLOBALS['_g2ml_debug_user_uid'])) // An administrator number was recorded at the start of the request.
    {
        $recordedAdminUID = $GLOBALS['_g2ml_debug_user_uid']; // Use it.
    }
    else // None recorded.
    {
        $recordedAdminUID = 0; // Zero means nobody.
    }
    $adminUID = (int) $recordedAdminUID; // Always a whole number.

    // No recorded administrator means debug output is not allowed.
    if ($adminUID <= 0)
    {
        return false;
    }

    if (isset($_SESSION['user_uid'])) // A user is signed in.
    {
        $sessionUserUID = $_SESSION['user_uid']; // Use their number.
    }
    else // Nobody signed in.
    {
        $sessionUserUID = 0; // Zero means nobody.
    }

    return ((int) $sessionUserUID === $adminUID);
}
