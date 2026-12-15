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
 * 🏠 Go2My.Link — Main Website Entry Point (Component A)
 * ============================================================================
 *
 * Entry point for go2my.link — the public-facing main website.
 * Routes requests via ?route= parameter (set by .htaccess) to PHP files
 * in the pages/ directory using the file-based router.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.4.0
 * @since      Phase 2 (updated Phase 3)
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
// 📦 Step 1: Load Component Auth Credentials
// ============================================================================
// Component-specific auth_creds.php (chains to server-wide via require_once).
// Must be loaded BEFORE page_init.php so DB constants are available.
//
// 📖 Reference: https://www.php.net/manual/en/function.require-once.php
// ============================================================================

// The path of this component's own credentials file, in the .auth folder beside public_html.
$componentAuthPath = dirname(__DIR__)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}
else
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] CRITICAL: Component A auth_creds.php not found at: ' . $componentAuthPath);
}

// ============================================================================
// 🏷️ Step 2: Define Component Constants
// ============================================================================
// These constants identify the current component throughout the application.
// ============================================================================

// Name this component for the rest of the application: its letter, its name and its domain.
define('G2ML_COMPONENT',        'A');
define('G2ML_COMPONENT_NAME',   'Main Website');
define('G2ML_COMPONENT_DOMAIN', 'go2my.link');

// This file is the page router (pages are chosen by ?route=). Saying so here
// lets the Terms check (terms.php, #365) know which page is asked for without
// trusting the web server's SCRIPT_NAME, which differs between hosts.
define('G2ML_PAGE_ROUTER', true);

// Define G2ML_ROOT before page_init.php (web/ directory)
define('G2ML_ROOT', dirname(__DIR__, 2));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// ============================================================================
// 🚀 Step 3: Bootstrap the Application
// ============================================================================
// page_init.php loads all functions, starts session, loads settings, etc.
// ============================================================================

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// Load accessibility helpers
require_once G2ML_INCLUDES
    . DIRECTORY_SEPARATOR . 'accessibility.php';

// ============================================================================
// 📦 Step 3b: Load Component A Function Files
// ============================================================================
// Component-specific functions for URL creation, etc.
// ============================================================================

// The folder of this component's own function files, beside public_html.
$componentFunctionsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions';

// Load this component's own function files, when that folder exists.
if (is_dir($componentFunctionsDir))
{
    $componentFunctionFiles = glob(
        $componentFunctionsDir . DIRECTORY_SEPARATOR . '*.php'
    );

    // glob() gives false when it fails; otherwise load each file once.
    if ($componentFunctionFiles !== false)
    {
        foreach ($componentFunctionFiles as $funcFile)
        {
            require_once $funcFile;
        }
    }
}

// ============================================================================
// 🔀 Step 4: Route the Request
// ============================================================================
// The .htaccess file rewrites clean URLs to index.php?route=path
// The router maps route segments to files in the pages/ directory.
// ============================================================================

if (isset($_GET['route'])) // The web server passed a route.
{
    $route = $_GET['route']; // Use it.
}
else // No route was passed.
{
    $route = ''; // Treat it as empty, which is the home page.
}
$pagesDir = __DIR__ . DIRECTORY_SEPARATOR . 'pages';
$resolved = resolveRoute($route, $pagesDir);

// ============================================================================
// 📄 Step 5: Render the Page
// ============================================================================

if ($resolved['file'] !== null)
{
    // Page found. The page runs FIRST, into a buffer, and the header is
    // printed after it. A page sets its own title, description and status
    // code, or redirects, and none of that works once the header's HTML has
    // been sent: every page used to show the site name as its title, and
    // /logout left a blank page instead of redirecting (#278).
    ob_start();
    require $resolved['file'];
    $pageHtml = ob_get_clean();

    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php';
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php';
    echo $pageHtml;
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';
}
else
{
    // 404 — Page not found
    http_response_code(404);

    // Log the 404
    logActivity('page_view', 'not_found', 404, [
        'logData' => ['route' => $route],
    ]);

    // The 404 page's title: translated, or built-in English when translation is not loaded.
    if (function_exists('__'))
    {
        $pageTitle = __('error.404_title');
    }
    else
    {
        $pageTitle = '404 — Page Not Found';
    }

    // Check for the branded 404 page (pages/errors/404/index.php — same
    // directory + index.php convention as the 400/403/500 siblings, and the
    // same file the ErrorDocument 404 directive resolves to via the router).
    // Buffered before the header, like a normal page (#278).
    $custom404 = $pagesDir . DIRECTORY_SEPARATOR . 'errors' . DIRECTORY_SEPARATOR . '404' . DIRECTORY_SEPARATOR . 'index.php';

    // Run the 404 page into a buffer, like a normal page, so the header can be printed first.
    ob_start();

    if (file_exists($custom404))
    {
        require $custom404;
    }
    else
    {
        // Minimal 404 fallback (used only if the branded page is ever missing)
        echo '<div class="container py-5 text-center">';
        echo '<h1 class="display-4">404</h1>';
        echo '<p class="lead">' . __('error.404_message') . '</p>';
        echo '<a href="/" class="btn btn-primary">' . __('error.back_home') . '</a>';
        echo '</div>';
    }

    // Take what the page printed, so it can follow the header.
    $pageHtml = ob_get_clean();

    // Print the header and navigation, then the page, then the footer.
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php';
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php';
    echo $pageHtml;
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';
}

// Work a page kept until its answer was sent (#350).
if (function_exists('g2ml_runAfterResponse'))
{
    // Send the answer, then do that work.
    g2ml_runAfterResponse();
}
