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
 * 🏓 Go2My.Link — API v1 Handler: GET /api/v1/ping (#38)
 * ============================================================================
 *
 * Scope-free exerciser endpoint — reachable by ANY authenticated, non-rate-
 * limited key, purely to prove the framework (auth + rate limit + envelope +
 * logging) works end to end without touching product data.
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
 * Handle GET /api/v1/ping.
 *
 * @param  array $keyRow   The verified API key row (unused — ping is scope-free).
 * @param  array $context  Request-scoped context; 'requestId' is echoed into
 *                          the payload so it matches the envelope's meta.requestId.
 * @return array            The success payload.
 */
function g2ml_apiHandlePing(array $keyRow, array $context): array
{
    $requestId = ''; // Default to an empty request id when the context has none.

    // Echo the request id back only when it is a string.
    if (isset($context['requestId']) && is_string($context['requestId']))
    {
        $requestId = $context['requestId']; // Use the id the front controller gave us.
    }

    // Reply with the fixed pong payload plus the request id.
    return [
        'pong'      => true,
        'requestId' => $requestId,
    ];
}
