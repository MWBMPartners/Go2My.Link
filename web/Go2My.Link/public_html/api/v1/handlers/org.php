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
 * 🏢 Go2My.Link — API v1 Handler: GET /api/v1/org (#39)
 * ============================================================================
 *
 * Requires the `org:read` scope. Returns ONLY the authenticated key's own
 * organisation summary — every value is derived from getOrganisation() keyed
 * on the verified key row's OWN orgHandle, so there is no user-suppliable
 * identifier anywhere in this handler (no BOLA/IDOR surface: a key can never
 * be used to read another organisation's summary), mirroring the same
 * self-scoped pattern as g2ml_apiHandleAccount() (#38).
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#39)
 *
 * 📖 References:
 *     - web/_functions/org.php — getOrganisation()
 *     - web/Go2My.Link/public_html/api/v1/handlers/account.php — the #38 self-scoped precedent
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
 * Handle GET /api/v1/org.
 *
 * @param  array $keyRow   The verified API key row (already scope-checked by the front controller).
 * @param  array $context  Request-scoped context (unused by this handler).
 * @return array            {org_handle, org_name, tier_id, tier_name, is_verified, created_at}
 *
 * @throws RuntimeException  If the key's own organisation row cannot be
 *                            loaded (should not happen — g2ml_apiVerifyKey()
 *                            already confirmed the org is active — but the
 *                            front controller catches this into a generic
 *                            500, never leaking the underlying cause).
 */
function g2ml_apiHandleOrgRead(array $keyRow, array $context): array
{
    $orgHandle = (string) $keyRow['orgHandle']; // The key's own organisation, from the verified key row.

    $failedReads = dbFailedReadCount(); // Before asking.

    try
    {
        $org = getOrganisation($orgHandle); // Load that organisation.
    }
    catch (TypeError $loadError) // A failed read makes it answer false, which its return type refuses.
    {
        if (dbFailedReadCount() !== $failedReads) // The read failed: 503, try again (#434).
        {
            throw g2ml_apiUnreadableError();
        }

        // Any other type fault is a real fault.
        throw $loadError;
    }

    if ($org === null && dbFailedReadCount() !== $failedReads) // The same, if it ever answers null instead.
    {
        throw g2ml_apiUnreadableError();
    }

    // No organisation came back, so fail (the front controller turns this into a generic 500).
    if ($org === null)
    {
        throw new RuntimeException('The key\'s own organisation could not be loaded.');
    }

    $tierName = null; // Default to no tier name.

    // Use the tier name when the organisation row has one.
    if (isset($org['tierName']))
    {
        $tierName = $org['tierName']; // The name of the plan tier.
    }

    // Reply with the organisation summary.
    return [
        'org_handle'  => $org['orgHandle'],
        'org_name'    => $org['orgName'],
        'tier_id'     => $org['tierID'],
        'tier_name'   => $tierName,
        'is_verified' => ((int) $org['isVerified'] === 1),
        'created_at'  => $org['createdAt'],
    ];
}
