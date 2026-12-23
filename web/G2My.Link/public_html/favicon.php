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
 * 🎨 Go2My.Link — Dynamic Favicon Handler (Component B)
 * ============================================================================
 *
 * Serves favicon.ico dynamically — org-specific favicons for custom domains,
 * or the default Go2My.Link favicon for g2my.link.
 *
 * Settings:
 *   - indexer.allow_favicon  — Whether to serve favicon (else 404)
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 3
 * ============================================================================
 */

// Show no PHP errors on screen, even if this file stops before the application
// has started. A signed-in global administrator gets them back later (#319).
if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

// Do not name the PHP version in the response headers either.
if (function_exists('header_remove'))
{
    header_remove('X-Powered-By');
}

// ============================================================================
// 📦 Bootstrap — Minimal application loading
// ============================================================================

// Where this component's shared database settings file would be.
$componentAuthPath = dirname(__DIR__)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

// Load the settings file only when it exists, so a missing file does not stop the page.
if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}

define('G2ML_COMPONENT',        'B');
define('G2ML_COMPONENT_NAME',   'Shortlink Redirect');
define('G2ML_COMPONENT_DOMAIN', 'g2my.link');
// Has its own defaults, so it answers without a database too. A 503 on
// robots.txt can make search engines stop visiting altogether (#292).
define('G2ML_ALLOW_NO_DATABASE', true);
define('G2ML_ROOT', dirname(__DIR__, 2));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// Load domain resolver for org-specific favicon lookup
$componentFunctionsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions';
require_once $componentFunctionsDir . DIRECTORY_SEPARATOR . 'domain_resolver.php';

// ============================================================================
// 🎨 Serve Favicon
// ============================================================================

// Check if favicon serving is enabled
$allowFavicon = getSetting('indexer.allow_favicon', true);

// When the setting switches favicon serving off, answer as if the file does not exist.
if (!$allowFavicon)
{
    http_response_code(404);
    exit;
}

// ============================================================================
// 🌐 Determine the requesting domain's organisation
// ============================================================================

// The host name the visitor asked for; the short-link domain when the request names none.
if (isset($_SERVER['HTTP_HOST']))
{
    $requestDomain = $_SERVER['HTTP_HOST'];
}
else
{
    $requestDomain = 'g2my.link';
}

// Strip port number if present
// 📖 Reference: https://www.php.net/manual/en/function.strpos.php
if (strpos($requestDomain, ':') !== false)
{
    $requestDomain = explode(':', $requestDomain)[0];
}

// Find the organisation that owns this host name (null when it is not verified yet).
$orgHandle = getOrgByDomain($requestDomain);

// ============================================================================
// 🏢 Try org-specific favicon
// ============================================================================
// getOrgByDomain() returns null (#91) when this host has been claimed as a
// custom short domain but has not passed DNS-TXT ownership verification yet.
// Treat that exactly like '[default]' here — fall through to the site-wide
// favicon rather than guessing at branding for an unverified claim.

// Only a verified, non-default organisation can have its own favicon.
if ($orgHandle !== null && $orgHandle !== '[default]')
{
    $orgFaviconPath = getOrgFavicon($orgHandle);

    if ($orgFaviconPath !== null)
    {
        // Build the full filesystem path to the org's favicon
        // Org favicons are stored in the _uploads/ directory
        $uploadsDir  = G2ML_ROOT . DIRECTORY_SEPARATOR . '_uploads';

        // --------------------------------------------------------------------
        // 🛡️ Path-traversal confinement (F-006 / #101)
        // --------------------------------------------------------------------
        // orgFaviconPath is DB-sourced and could contain traversal sequences
        // ("../../.auth/auth_creds.php"). basename() strips any directory
        // component so only the bare filename survives, then realpath() is used
        // to confirm the resolved file genuinely sits inside the uploads dir.
        // Anything that escapes the uploads dir falls through to the default
        // favicon below. Legitimate filenames ("org-fav.ico") are unaffected.
        //
        // 📖 Reference: https://www.php.net/manual/en/function.basename.php
        // 📖 Reference: https://www.php.net/manual/en/function.realpath.php
        // --------------------------------------------------------------------
        $safeName    = basename($orgFaviconPath);
        $faviconFile = $uploadsDir . DIRECTORY_SEPARATOR . $safeName;

        // The real paths of the uploads folder and the file; false when either does not exist.
        $resolvedUploadsDir = realpath($uploadsDir);
        $resolvedFavicon    = realpath($faviconFile);

        // Assume the file is outside the uploads folder until the check below shows otherwise.
        $isConfined = false;

        // Both paths must exist before the file's location can be compared with the folder's.
        if ($resolvedUploadsDir !== false && $resolvedFavicon !== false)
        {
            $prefix = $resolvedUploadsDir . DIRECTORY_SEPARATOR;

            // The file counts as inside the folder only when its path starts with the folder's path.
            if (strncmp($resolvedFavicon, $prefix, strlen($prefix)) === 0)
            {
                $isConfined = true;
            }
        }

        if ($isConfined === true && file_exists($faviconFile) && is_file($faviconFile))
        {
            // Detect MIME type
            // 📖 Reference: https://www.php.net/manual/en/function.mime-content-type.php
            $mimeType = mime_content_type($faviconFile);

            // When the type cannot be worked out, fall back to the icon type.
            if ($mimeType === false)
            {
                $mimeType = 'image/x-icon';
            }

            header('Content-Type: ' . $mimeType);
            header('Cache-Control: public, max-age=86400'); // 24 hours
            header('Content-Length: ' . filesize($faviconFile));
            readfile($faviconFile);
            exit;
        }
    }
}

// ============================================================================
// 🔗 Serve default favicon
// ============================================================================

// The icon that ships with the site.
$defaultFavicon = __DIR__ . DIRECTORY_SEPARATOR . 'favicon_default.ico';

if (file_exists($defaultFavicon) && is_file($defaultFavicon))
{
    header('Content-Type: image/x-icon');
    header('Cache-Control: public, max-age=86400'); // 24 hours
    header('Content-Length: ' . filesize($defaultFavicon));
    readfile($defaultFavicon);
    exit;
}

// If favicon_default.ico is missing, the next step is a 404. It used to serve
// this web root's 262 KB img/logo.png instead; that file was removed (#285).

// ============================================================================
// ❌ No favicon available
// ============================================================================

// No favicon of any kind: answer 404 and stop.
http_response_code(404);
exit;
