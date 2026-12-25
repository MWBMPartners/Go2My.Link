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
 * 🛠️ Go2My.Link — Admin Dashboard Entry Point (Component A — Admin)
 * ============================================================================
 *
 * Entry point for admin.go2my.link — the user/org dashboard.
 * Uses file-based routing via ?route= parameter (set by .htaccess).
 *
 * Authentication is required for all admin pages. Unauthenticated users
 * are redirected to the login page on go2my.link.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.5.0
 * @since      Phase 2 (auth added Phase 4)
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
// Admin uses Component A's auth_creds.php (same database).
// Path: Go2My.Link/.auth/auth_creds.php (two levels up from _admin/public_html)
// ============================================================================

// Work out where this component's credentials file is (two folders up, in .auth).
$componentAuthPath = dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

// Load the credentials when the file exists; otherwise write a line to the error log.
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

// Say which part of the site this is, for the shared code that follows.
define('G2ML_COMPONENT',        'Admin');
define('G2ML_COMPONENT_NAME',   'Admin Dashboard');
define('G2ML_COMPONENT_DOMAIN', 'admin.go2my.link');

// This file is the page router (pages are chosen by ?route=). Saying so here
// lets the Terms check (terms.php, #365) know which page is asked for without
// trusting the web server's SCRIPT_NAME, which differs between hosts.
define('G2ML_PAGE_ROUTER', true);

// Define G2ML_ROOT before page_init.php (web/ directory)
// From _admin/public_html → _admin → Go2My.Link → web
define('G2ML_ROOT', dirname(__DIR__, 3));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// ============================================================================
// 🚀 Step 3: Bootstrap the Application
// ============================================================================

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// Load accessibility helpers
require_once G2ML_INCLUDES
    . DIRECTORY_SEPARATOR . 'accessibility.php';

// ============================================================================
// 🔐 Step 4: Authentication Check
// ============================================================================
// All admin pages require at least the 'User' role. Unauthenticated users
// are redirected to the login page on the main go2my.link domain.
//
// One page is the exception: the sign-out page (#372). It must answer someone
// who is not signed in, because it is where the browser lands just after
// signing out, and the dashboard's security policy does not let that landing
// be on another site. The route is worked out first (finding the page file
// changes nothing), so the check below knows which page was asked for.
// ============================================================================

// The page asked for; none means the dashboard's home page.
$route = '';

// Only text counts (#292 already turns other shapes into nothing).
if (isset($_GET['route']) && is_string($_GET['route']))
{
    $route = $_GET['route']; // As the server's rewrite rule passed it on.
}

$pagesDir = __DIR__ . DIRECTORY_SEPARATOR . 'pages'; // Where the pages are.
$resolved = resolveRoute($route, $pagesDir); // The page file, if any.

// The sign-out page, and only that page, is open to everyone (#372).
$isSignOutPage = ($resolved['file'] !== null && $resolved['segments'] === ['logout']);

// Every other page needs a signed-in person.
if (!$isSignOutPage)
{
    requireAuth('User'); // Redirects to the sign-in page and stops when nobody is signed in.
}

// ============================================================================
// 🔀 Step 5: Route the Request
// ============================================================================

// ============================================================================
// 📥 Step 5b: GDPR Data Export Download (#162)
// ============================================================================
// A GET ?download=<requestUID> request against /privacy/export sends the
// file, or a redirect, with its own headers, then exits, so it is handled
// here, before any page HTML is produced. See
// web/_functions/data_rights.php's section docblock for the rationale.
// ============================================================================

// A data export download is sent here, with its own headers, and nothing else is printed.
if ($resolved['segments'] === ['privacy', 'export'] && isset($_GET['download']))
{
    g2ml_handleDataExportDownloadRequest();
    exit;
}

// ============================================================================
// 📄 Step 6: Render the Page
// ============================================================================

// Either render the page the router found, or fall through to the error and home handling below.
if ($resolved['file'] !== null)
{
    // The page runs FIRST, into a buffer, and the header is printed after
    // it, so a page's own title, description, status code and redirects
    // take effect (#278).
    // Use the request method, or GET when the web server did not give one.
    $requestMethod = 'GET';
    if (isset($_SERVER['REQUEST_METHOD']))
    {
        $requestMethod = (string) $_SERVER['REQUEST_METHOD']; // Given by the web server.
    }

    // Use the requested address, or an empty one when the web server did not give it.
    $requestAddress = '';
    if (isset($_SERVER['REQUEST_URI']))
    {
        $requestAddress = (string) $_SERVER['REQUEST_URI']; // Given by the web server.
    }

    // What to show after a redirect that followed a successful change (#293).
    $GLOBALS['_g2ml_saved'] = g2ml_afterSaveTake($requestMethod, $requestAddress);

    // Run the page into a buffer and keep what it printed.
    ob_start();
    require $resolved['file'];
    $pageHtml = ob_get_clean();

    // A change that worked is answered with a redirect to the same address,
    // so that reloading the result does not send the form again.
    $afterSaveAddress = g2ml_afterSaveRedirectAddress($requestMethod, $requestAddress);

    // Send the browser to the redirect address when there is one, and stop here.
    if ($afterSaveAddress !== '')
    {
        header('Location: ' . $afterSaveAddress, true, 303);

        // E-mails a page left to be sent once the answer has gone (#457).
        if (function_exists('g2ml_sendPendingAdminNotices'))
        {
            g2ml_sendPendingAdminNotices(); // Before shutdown closes the database.
        }

        exit; // The redirect is the whole answer.
    }

    // Print the header and navigation, then the page that already ran, then the footer.
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php';
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php';
    echo $pageHtml;
    require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';

    // The same, for a change answered without a redirect (#457).
    if (function_exists('g2ml_sendPendingAdminNotices'))
    {
        g2ml_sendPendingAdminNotices(); // Before shutdown closes the database.
    }

    // The e-mail about an install, kept by the Updates page until it had gone (#460).
    if (function_exists('g2ml_sendPendingUpdateNotices')) // Loaded only when that page ran.
    {
        g2ml_sendPendingUpdateNotices(); // Before shutdown closes the database.
    }
}
else
{
    // Three things can land here: no route at all (only when the router did
    // not already serve pages/home.php for it), one of the four error routes
    // that the .htaccess ErrorDocument lines send Apache's own errors to
    // (errors/400, 403, 404, 500), or a route that matches no page, which is
    // a 404.
    //
    // The error pages are the main site's own files, so the dashboard shows
    // the same branded, translated text instead of a second copy that could
    // drift apart. Their "Go Home" button goes to "/", the dashboard home here.
    // The four error routes, the route with slashes and blanks trimmed, and no error code yet.
    $errorRoutes = ['errors/400', 'errors/403', 'errors/404', 'errors/500'];
    $cleanRoute  = trim($route, '/ ');
    $errorCode   = '';

    // When the route is one of the four error routes, the code is the part after 'errors/'.
    if (in_array($cleanRoute, $errorRoutes, true))
    {
        $errorCode = substr($cleanRoute, strlen('errors/'));
    }

    // With no error code and no route at all, show the dashboard home page.
    if ($errorCode === '' && $route === '')
    {
        // No route — render the dashboard home page (buffered first, #278)
        ob_start();
        require __DIR__ . DIRECTORY_SEPARATOR . 'pages' . DIRECTORY_SEPARATOR . 'home.php';
        $pageHtml = ob_get_clean();

        // Print the header and navigation, then the home page, then the footer.
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php';
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php';
        echo $pageHtml;
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';
    }
    else
    {
        // A route that matched no page has no error code yet, so make it a 404 and log the view.
        if ($errorCode === '')
        {
            // A route that matches no page: a real 404
            $errorCode = '404';

            // Record the missing page in the activity log, with the route that was asked for.
            logActivity('page_view', 'not_found', 404, [
                'logData' => ['route' => $route],
            ]);
        }

        // The error page file sets this status and title itself; they are set
        // here too so the plain fallback below has them as well.
        http_response_code((int) $errorCode);

        // Plain English titles, used when the translation function is not available.
        $errorTitleFallbacks = [
            '400' => '400 — Bad Request',
            '403' => '403 — Forbidden',
            '404' => '404 — Page Not Found',
            '500' => '500 — Server Error',
        ];

        // Use the translated title when translation is available, otherwise the plain one.
        if (function_exists('__'))
        {
            $pageTitle = __('error.' . $errorCode . '_title');
        }
        else
        {
            $pageTitle = $errorTitleFallbacks[$errorCode];
        }

        // Work out where the main site's own page file for this error code is.
        $errorPageFile = G2ML_ROOT
            . DIRECTORY_SEPARATOR . 'Go2My.Link'
            . DIRECTORY_SEPARATOR . 'public_html'
            . DIRECTORY_SEPARATOR . 'pages'
            . DIRECTORY_SEPARATOR . 'errors'
            . DIRECTORY_SEPARATOR . $errorCode
            . DIRECTORY_SEPARATOR . 'index.php';

        // Like every other page, the error page runs into a buffer before
        // the header is printed, so its own status code, title and
        // description take effect (#278).
        ob_start();

        // Run the main site's error page when its file exists; otherwise print a plain fallback.
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- the path is built from an error code checked against a fixed list
        if (file_exists($errorPageFile))
        {
            require $errorPageFile;
        }
        else
        {
            // Plain fallback, used only if the main site's page is missing
            // Use the translated label for the button when translation is available.
            if (function_exists('__'))
            {
                $goHomeLabel = __('error.go_home');
            }
            else
            {
                $goHomeLabel = 'Go Home';
            }

            // Print the code, the title and a link back to the dashboard home.
            echo '<div class="container py-5 text-center">';
            echo '<h1 class="display-4">' . g2ml_sanitiseOutput($errorCode) . '</h1>';
            echo '<p class="lead">' . g2ml_sanitiseOutput($pageTitle) . '</p>';
            echo '<a href="/" class="btn btn-primary">' . g2ml_sanitiseOutput($goHomeLabel) . '</a>';
            echo '</div>';
        }

        // Take what the error page printed out of the buffer.
        $pageHtml = ob_get_clean();

        // Print the header and navigation, then the error page, then the footer.
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'header.php';
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'nav.php';
        echo $pageHtml;
        require_once G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'footer.php';
    }
}
