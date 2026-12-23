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
 * 🗄️ Go2My.Link — Which Pages Must Not Be Stored (#213)
 * ============================================================================
 *
 * A private page must not be saved by the browser or by anything between the
 * server and the browser. Otherwise the next person on a shared computer can
 * press "Back" after sign-out and read it. These pages are sent with
 * "Cache-Control: no-store, private":
 *
 *   - every response to a visitor who arrives signed in, on any component;
 *   - every dashboard (admin.go2my.link) response, signed in or not;
 *   - every page opened from a link that carries a one-time token (password
 *     reset, email verification, invitation), and the sign-in pages that
 *     carry such a link onwards.
 *
 *   - every page that shows a visitor's own display choice (#354).
 *
 * Other public pages are left as they were, and static files (CSS, images,
 * scripts) are sent by the web server without running PHP at all.
 *
 * PHP's own "session cache limiter": session_start() sends its own
 * Cache-Control, Pragma and Expires headers, chosen by the server setting
 * session.cache_limiter. The usual default says "no-store" but not "private",
 * and a server can be set to "public" or "private", which let pages be saved.
 * So the headers here are sent AFTER session_start(), where they replace the
 * limiter's. We do not change the setting itself, so public pages behave as
 * before. (The limiter may still leave its own Expires header behind;
 * Cache-Control takes priority over Expires.)
 *
 * A later header() call with the same name replaces these, so any response
 * that sets its own Cache-Control (the downloads, for example) must also say
 * "no-store, private".
 *
 * 📖 Reference: https://www.php.net/manual/en/function.session-cache-limiter.php
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control
 *
 * Dependencies: none
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#213)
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

/**
 * PURE — does the address of this request carry a one-time token?
 *
 *   - ?token=     password reset, email verification, invitation
 *   - ?forced=    the forced password reset, which takes its token from the
 *                 session and writes it into the page's form
 *   - ?redirect=  the sign-in page, when it carries a token link onwards (an
 *                 invitation opened by someone who is not signed in yet)
 *
 * @param  array $query  The query string values (normally $_GET)
 * @return bool
 */
function g2ml_requestCarriesOneTimeToken(array $query): bool
{
    if (isset($query['token']) || isset($query['forced']))
    {
        return true;
    }

    // A token carried on to another page through the redirect address counts too.
    if (isset($query['redirect']) && is_string($query['redirect']))
    {
        if (strpos($query['redirect'], 'token=') !== false)
        {
            return true;
        }
    }

    return false;
}

/**
 * PURE — the headers that stop this response being stored, or none.
 *
 * @param  bool   $isSignedIn  The visitor arrived with a signed-in session
 * @param  string $component   G2ML_COMPONENT ('A', 'B', 'C' or 'Admin')
 * @param  array  $query       The query string values (normally $_GET)
 * @param  bool   $showsPersonalChoice  The page is drawn with this visitor's
 *                             own display choice (#354)
 * @return array<string, string>  Header name => value; empty for a public page
 */
function g2ml_privatePageCacheHeaders(bool $isSignedIn, string $component, array $query = [], bool $showsPersonalChoice = false): array
{
    $isPrivate = false;

    // A signed-in visitor, or any dashboard page, is private.
    if ($isSignedIn === true || $component === 'Admin')
    {
        $isPrivate = true;
    }
    elseif (g2ml_requestCarriesOneTimeToken($query))
    {
        $isPrivate = true;
    }

    // One visitor's display choice must not be shown to the next (#354).
    if ($showsPersonalChoice === true)
    {
        $isPrivate = true; // Do not store the page.
    }

    // A public page needs no extra headers.
    if ($isPrivate === false)
    {
        return [];
    }

    return [
        'Cache-Control' => 'no-store, private',
        'Pragma'        => 'no-cache',
    ];
}

/**
 * Send those headers for the current request. Call after session_start().
 *
 * @return void
 */
function g2ml_sendPrivatePageCacheHeaders(): void
{
    if (headers_sent())
    {
        return;
    }

    // Start by assuming the visitor is not signed in.
    $isSignedIn = false;

    // A positive user id in the session means a signed-in visitor.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0)
    {
        $isSignedIn = true;
    }

    // The programming interface starts no session (#368 review), so it cannot
    // tell a signed-in browser; its answers may belong to a key, so they are
    // always treated as private.
    if (defined('G2ML_NO_LONG_SESSION'))
    {
        $isSignedIn = true; // Never stored.
    }

    // Start with no component name.
    $component = '';

    // The component constant, when defined, says which site this is.
    if (defined('G2ML_COMPONENT'))
    {
        $component = (string) G2ML_COMPONENT;
    }

    // Set by a dashboard address that runs a main-site file (/api/consent).
    if (isset($GLOBALS['g2mlAdminArea']) && $GLOBALS['g2mlAdminArea'] === true)
    {
        $component = 'Admin';
    }

    // Whether the page is drawn with this visitor's display choice (#354).
    $showsPersonalChoice = false;

    // The display functions are loaded on real requests.
    if (function_exists('g2ml_displayHasPersonalChoice'))
    {
        $showsPersonalChoice = g2ml_displayHasPersonalChoice(); // Cookie, session or account.
    }

    // Send each header that stops this response being stored.
    foreach (g2ml_privatePageCacheHeaders($isSignedIn, $component, $_GET, $showsPersonalChoice) as $name => $value)
    {
        header($name . ': ' . $value);
    }
}

/**
 * The address of one of this site's own scripts, with a version on the end.
 *
 * .htaccess lets a browser keep a script for a week. The version is worked out
 * from the file's contents, so a changed file has a new address and returning
 * visitors fetch it at once. The service worker leaves any address with a
 * query string alone, so it cannot serve an older copy either.
 *
 * @param  string $path  Address from the web root, for example "/js/theme.js".
 * @return string        For example "/js/theme.js?v=0a1b2c3d4e5f", or the path
 *                       unchanged when the file cannot be found.
 */
function g2ml_assetURL(string $path): string
{
    // The web root of the site that is running.
    $root = '';

    // The web server (and the test servers) say where it is.
    if (isset($_SERVER['DOCUMENT_ROOT']))
    {
        $root = (string) $_SERVER['DOCUMENT_ROOT']; // As text.
    }

    // Where the file sits on disk.
    $file = $root . $path;

    // Without a web root or a file there is nothing to take a version from.
    // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- DOCUMENT_ROOT plus fixed file names
    if ($root === '' || !is_file($file))
    {
        return $path; // The plain address still works.
    }

    // A short fingerprint of the contents.
    // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- DOCUMENT_ROOT plus fixed file names
    $version = substr((string) hash_file('sha256', $file), 0, 12);

    // The address the page should ask for.
    return $path . '?v=' . $version;
}
