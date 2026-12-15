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

$acceptHeaderValue = '';

if (isset($_SERVER['HTTP_ACCEPT']) && is_string($_SERVER['HTTP_ACCEPT']))
{
    $acceptHeaderValue = $_SERVER['HTTP_ACCEPT'];
}

$isStructuredRequest = g2ml_apiCreateWantsStructured($isAjax, $_GET, $acceptHeaderValue);

// ============================================================================
// 🛡️ Step 3: Enforce POST method
// ============================================================================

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

$csrfToken = $_POST['_csrf_token'] ?? '';

if (!g2ml_validateCSRFToken($csrfToken, 'shorten_url'))
{
    $errorMsg = 'Your session has expired. Please reload the page and try again.';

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

$captchaOutcome = 'unavailable';

if (function_exists('g2ml_captchaCheck'))
{
    $captchaOutcome = g2ml_captchaCheck($_POST);
}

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

$rateCheck = g2ml_anonymousLinkReserve();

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

$longURL = trim($_POST['longURL'] ?? '');

if ($longURL === '')
{
    g2ml_formRateLimitRelease($rateCheck['attemptUID']);

    $errorMsg = 'Please enter a URL to shorten.';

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

$result = createShortURL($longURL, [
    'orgHandle' => '[default]',
    'userUID'   => $_SESSION['user_uid'] ?? null, // null for anonymous users
]);

if (!$result['success'])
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
        g2ml_apiRespond([
            'success' => false,
            'error'   => $result['error'],
        ], 422);
    }
    else
    {
        // No-JS fallback: redirect back with error
        g2ml_flashSet('shorten_error', $result['error']);
        header('Location: /', true, 303);
    }
}
exit;
