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
 * 👤 Go2My.Link — API v1 Handler: GET /api/v1/account (#38)
 * ============================================================================
 *
 * Requires the `account:read` scope. Returns ONLY the authenticated key's own
 * account/org/key metadata — every value is derived from the verified key row
 * or a lookup keyed on that row's own userUID, so there is no user-suppliable
 * identifier anywhere in this handler (no BOLA/IDOR surface: a key can never
 * be used to read another user's or another org's account).
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#38)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = ''; // Not reported: treat it as empty so the guard does nothing (it must stay the first code line, the test-site gate test looks for it).
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path, always as a string for the comparison below.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

/**
 * Handle GET /api/v1/account.
 *
 * @param  array $keyRow   The verified API key row (already scope-checked by the front controller).
 * @param  array $context  Request-scoped context (unused by this handler).
 * @return array            The success payload: {userUID, email, displayName, orgHandle, keyName, scopes}.
 *
 * @throws RuntimeException  If the key's own owning user row cannot be loaded
 *                            (should not happen — g2ml_apiVerifyKey() already
 *                            confirmed the user is active — but the front
 *                            controller catches this into a generic 500,
 *                            never leaking the underlying cause).
 */
function g2ml_apiHandleAccount(array $keyRow, array $context): array
{
    $userUID = (int) $keyRow['userUID']; // The key's own user, taken from the verified key row.

    // Load this user's name and email from the database.
    $userRow = dbSelectOne(
        'SELECT email, displayName, firstName, lastName FROM tblUsers WHERE userUID = ?',
        'i',
        [$userUID]
    );

    // A failed read: 503, try again (#434).
    if ($userRow === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No row: the owner cannot be shown, so fail (the front controller turns this into a generic 500).
    if ($userRow === null)
    {
        throw new RuntimeException('Account owner could not be loaded.');
    }

    $displayName = $userRow['displayName']; // Start with the name the user chose.

    // With no display name (or only blank characters), build one from first and last name.
    if ($displayName === null || trim((string) $displayName) === '')
    {
        $displayName = trim($userRow['firstName'] . ' ' . $userRow['lastName']);
    }

    $scopes = []; // Default to no scopes.

    // Use the key's permission list when it is an array.
    if (isset($keyRow['permissions']) && is_array($keyRow['permissions']))
    {
        $scopes = $keyRow['permissions']; // The scopes granted to this key.
    }

    // Reply with the key's own account details.
    return [
        'userUID'     => $userUID,
        'email'       => $userRow['email'],
        'displayName' => $displayName,
        'orgHandle'   => $keyRow['orgHandle'],
        'keyName'     => $keyRow['keyName'],
        'scopes'      => $scopes,
    ];
}
