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
 * 📡 Go2My.Link — Internal API: Create Short URL (Component A)
 * ============================================================================
 *
 * JSON API endpoint for creating short URLs. Accepts POST requests with
 * a longURL parameter and returns the created short URL.
 *
 * This endpoint handles:
 *   - CSRF token validation (for form submissions)
 *   - Bot protection verification (Turnstile/reCAPTCHA, conditional;
 *     web/_functions/captcha.php)
 *   - IP-based rate limiting
 *   - URL validation and creation
 *   - No-JS fallback (redirect to the homepage with a one-time session
 *     message for non-AJAX requests, #281)
 *
 * Foundation for Phase 6 public API (will add API key auth as alternative
 * to CSRF tokens).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA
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
// 📦 Step 1: Bootstrap the Application
// ============================================================================
// Same auth/bootstrap pattern as the main index.php entry point.
// This file is four folders below web/ (Go2My.Link/public_html/api/create/),
// the same depth as api/consent/ and api/v1/, which also use
// dirname(__DIR__, 4) for web/ (#277).
// ============================================================================

// Work out where this component's credentials file is.
$componentAuthPath = dirname(__DIR__, 3)
    . DIRECTORY_SEPARATOR . '.auth'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($componentAuthPath))
{
    require_once $componentAuthPath;
}
else
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] CRITICAL: Component A auth_creds.php not found');
}

// This is a standalone HTTP entry point (never require()'d by another
// script), so — matching every other entry point in the codebase (e.g.
// web/Go2My.Link/public_html/index.php, web/Go2My.Link/public_html/api/v1/index.php)
// — these constants are defined unconditionally rather than guarded behind
// a defined() check that could never actually be true in practice.
define('G2ML_COMPONENT',        'A');
define('G2ML_COMPONENT_NAME',   'Main Website');
define('G2ML_COMPONENT_DOMAIN', 'go2my.link');
// Tells the 500 and 503 answers what kind of reply to send (#292).
define('G2ML_ERROR_FORMAT', 'api-create');
define('G2ML_ROOT', dirname(__DIR__, 4));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// Load the short URL creation functions
$componentFunctionsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_functions';
require_once $componentFunctionsDir . DIRECTORY_SEPARATOR . 'shorturl_create.php';

// ============================================================================
// 🔀 Step 2: Determine if this is an AJAX or standard form POST
// ============================================================================
// For non-AJAX requests (no-JS fallback), we redirect back to the homepage
// and hand over the result as a one-time session message (g2ml_flashSet()),
// never in the address (#281).
//
// 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/API/XMLHttpRequest
// ============================================================================

// An XHR call says so in the X-Requested-With header (a fetch call only does if the script adds it).
$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
    && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// ============================================================================
// 🔎 Step 2b: Determine whether to emit a STRUCTURED response
// ============================================================================
// A structured response (JSON by default, XML on request) is returned to any
// XHR/fetch caller (X-Requested-With) AND to any API client that explicitly
// asks for XML via "?format=xml" or an "Accept: application/xml" header, even
// when X-Requested-With is absent. Everything else keeps the no-JS redirect
// fallback. Format selection itself lives in g2ml_apiRespond().
//
// A browser submitting the homepage form with JavaScript off also names
// application/xml in its Accept header, but names text/html too. That is a
// person, not an API client, so the Accept header does not count for it and
// it gets the redirect (#306). "?format=xml" still selects XML.
//
// 📖 Reference: web/_functions/api_response.php —
//    g2ml_apiCreateWantsStructured()
// ============================================================================

// Start with an empty Accept header, in case the request sent none.
$acceptHeaderValue = '';

// Use the Accept header only when it is text.
if (isset($_SERVER['HTTP_ACCEPT']) && is_string($_SERVER['HTTP_ACCEPT']))
{
    $acceptHeaderValue = $_SERVER['HTTP_ACCEPT'];
}

// Ask whether this caller wants a structured (JSON or XML) answer instead of a redirect.
$isStructuredRequest = g2ml_apiCreateWantsStructured($isAjax, $_GET, $acceptHeaderValue);

// ============================================================================
// 🛡️ Step 3: Enforce POST method
// ============================================================================

// Only POST may create a link; anything else is refused or sent to the home page.
if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    if ($isStructuredRequest)
    {
        header('Allow: POST');
        g2ml_apiRespond(['success' => false, 'error' => 'Method not allowed.'], 405);
    }
    else
    {
        // Redirect non-POST to homepage
        header('Location: /', true, 302);
    }
    exit;
}

// ============================================================================
// 🔒 Step 4: Validate CSRF Token
// ============================================================================
// 📖 Reference: web/_functions/security.php — g2ml_validateCSRFToken()
// ============================================================================

// The token the form sent, or an empty one when none was sent.
if (isset($_POST['_csrf_token'])) // The form sent a token.
{
    $rawCsrfToken = $_POST['_csrf_token']; // Use it as it is.
}
else // No token sent.
{
    $rawCsrfToken = ''; // Use an empty one, which fails the check below.
}
$csrfToken = $rawCsrfToken; // The value that is checked.

// A missing or wrong security token is refused.
if (!g2ml_validateCSRFToken($csrfToken, 'shorten_url'))
{
    $errorMsg = 'Your session has expired. Please reload the page and try again.';

    // Tell an API caller with an error answer, or send a browser back to the home page with a message.
    if ($isStructuredRequest)
    {
        g2ml_apiRespond(['success' => false, 'error' => $errorMsg], 403);
    }
    else
    {
        g2ml_flashSet('shorten_error', $errorMsg);
        header('Location: /', true, 303);
    }
    exit;
}

// ============================================================================
// 🤖 Step 5: Verify Bot Protection (Conditional)
// ============================================================================
// web/_functions/captcha.php. The request goes on only if the answer passed
// or no CAPTCHA keys are set. It is refused if the answer is missing or wrong,
// if the provider cannot be asked, or if that file did not load.
//
// 📖 Reference: web/_functions/captcha.php — g2ml_captchaCheck()
// ============================================================================

// Start by assuming the CAPTCHA could not be checked.
$captchaOutcome = 'unavailable';

// Check the CAPTCHA when its helper is loaded.
if (function_exists('g2ml_captchaCheck'))
{
    $captchaOutcome = g2ml_captchaCheck($_POST);
}

// Refuse the request unless the CAPTCHA passed or none is set up.
if ($captchaOutcome !== 'passed' && $captchaOutcome !== 'not_configured')
{
    if ($captchaOutcome === 'missing')
    {
        $errorKey    = 'captcha.error_missing';
        $errorText   = 'Please complete the CAPTCHA verification.';
        $errorStatus = 422;
    }
    elseif ($captchaOutcome === 'failed')
    {
        $errorKey    = 'captcha.error_failed';
        $errorText   = 'CAPTCHA verification failed. Please try again.';
        $errorStatus = 403;
    }
    else
    {
        $errorKey    = 'captcha.error_unavailable';
        $errorText   = 'We could not check the CAPTCHA just now. Please try again in a few minutes.';
        $errorStatus = 503;
    }

    // Use the translated text when the translator is loaded.
    if (function_exists('__'))
    {
        $errorMsg = __($errorKey);
    }
    else
    {
        $errorMsg = $errorText;
    }

    if ($isStructuredRequest)
    {
        g2ml_apiRespond(['success' => false, 'error' => $errorMsg], $errorStatus);
    }
    else
    {
        g2ml_flashSet('shorten_error', $errorMsg);
        header('Location: /', true, 303);
    }
    exit;
}
// If neither is configured, skip CAPTCHA entirely (rate limiting is the safety net)

// ============================================================================
// ⏱️ Step 6: Check Rate Limit
// ============================================================================
// Takes a place before the link is made; it is handed back below if no link
// is made, so only links actually created count (#332).
// 📖 Reference: web/Go2My.Link/_functions/shorturl_create.php — g2ml_anonymousLinkReserve()
// ============================================================================

// Take a place under the hourly and daily limits for this address (counted for every request to this page).
$rateCheck = g2ml_anonymousLinkReserve();

// The limit could not be checked at all: refuse the request.
if ($rateCheck['outcome'] === 'unavailable')
{
    if (function_exists('__'))
    {
        $errorMsg = __('form.error_unavailable');
    }
    else
    {
        $errorMsg = 'We cannot process this form just now. Please try again later.';
    }

    // Answer an API caller with 503, or send a browser back with a message.
    if ($isStructuredRequest)
    {
        g2ml_apiRespond(['success' => false, 'error' => $errorMsg], 503);
    }
    else
    {
        g2ml_flashSet('shorten_error', $errorMsg);
        header('Location: /', true, 303);
    }
    exit;
}

if ($rateCheck['outcome'] !== 'allowed')
{
    $errorMsg = 'Rate limit exceeded. Please try again later.';
    g2ml_testCopyNoteSettingRefusal('ratelimit.anonymous_per_hour', (int) $rateCheck['hourlyCount']); // A test copy says when live refused (D-086).
    g2ml_testCopyNoteSettingRefusal('ratelimit.anonymous_per_day', (int) $rateCheck['dailyCount']); // The daily limit too.
    $errorMsg .= g2ml_testCopyLiveNote('ratelimit.anonymous_per_hour', 'ratelimit.anonymous_per_day'); // '' on live.

    // Answer an API caller with 429, or send a browser back with a message.
    if ($isStructuredRequest)
    {
        header('Retry-After: 3600');
        g2ml_apiRespond([
            'success'   => false,
            'error'     => $errorMsg,
            'remaining' => 0,
        ], 429);
    }
    else
    {
        g2ml_flashSet('shorten_error', $errorMsg);
        header('Location: /', true, 303);
    }
    exit;
}

// ============================================================================
// 📋 Step 7: Extract and Validate Input
// ============================================================================

// The address the visitor typed, or an empty one when the field is missing.
if (isset($_POST['longURL'])) // The field was sent.
{
    $rawLongURL = $_POST['longURL']; // Use what was sent.
}
else // Field missing.
{
    $rawLongURL = ''; // Treat it as empty.
}
$longURL = trim($rawLongURL); // Remove blank characters from both ends.

// An empty address is refused.
if ($longURL === '')
{
    g2ml_formRateLimitRelease($rateCheck['attemptUID']);

    // Say what was wrong.
    $errorMsg = 'Please enter a URL to shorten.';

    // Answer an API caller with 422, or send a browser back with a message.
    if ($isStructuredRequest)
    {
        g2ml_apiRespond(['success' => false, 'error' => $errorMsg], 422);
    }
    else
    {
        g2ml_flashSet('shorten_error', $errorMsg);
        header('Location: /', true, 303);
    }
    exit;
}

// ============================================================================
// ✨ Step 8: Create the Short URL
// ============================================================================
// 📖 Reference: web/Go2My.Link/_functions/shorturl_create.php — createShortURL()
// ============================================================================

// The signed-in visitor's id, or null for an anonymous visitor.
if (isset($_SESSION['user_uid'])) // Someone is signed in.
{
    $creatorUserUID = $_SESSION['user_uid']; // Credit the link to them.
}
else // Nobody is signed in.
{
    $creatorUserUID = null; // Anonymous link.
}
$result = createShortURL($longURL, [
    'orgHandle' => '[default]',
    'userUID'   => $creatorUserUID, // null for anonymous users
]);

// Whether the database connection was lost, so the link may be there after all (#467).
$createOutcomeUnknown = (isset($result['outcomeUnknown']) && $result['outcomeUnknown'] === true);

// A refused creation gives back the place taken under the limit. When the link
// may have been saved the place is kept, as it is for a link that was made.
if (!$result['success'] && !$createOutcomeUnknown)
{
    g2ml_formRateLimitRelease($rateCheck['attemptUID']);
}

// ============================================================================
// 📤 Step 9: Return the Response
// ============================================================================

if ($result['success'])
{
    if ($isStructuredRequest)
    {
        g2ml_apiRespond([
            'success'   => true,
            'shortURL'  => $result['shortURL'],
            'shortCode' => $result['shortCode'],
        ], 201);
    }
    else
    {
        // No-JS fallback: redirect back to homepage with the created URL
        g2ml_flashSet('shorten_created', $result['shortURL']);
        header('Location: /', true, 303);
    }
}
else
{
    if ($isStructuredRequest)
    {
        // A lost connection is our fault (500, as the API answers); anything else is the request's (422).
        $failureStatus = 422;

        if ($createOutcomeUnknown) // The connection was lost.
        {
            $failureStatus = 500; // Our fault.
        }

        g2ml_apiRespond([
            'success' => false,
            'error'   => $result['error'],
        ], $failureStatus);
    }
    else
    {
        // No-JS fallback: redirect back with error
        g2ml_flashSet('shorten_error', $result['error']);
        header('Location: /', true, 303);
    }
}
exit;
