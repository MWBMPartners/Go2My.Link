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
 * 🍪 Go2My.Link — Cookie Consent API Endpoint
 * ============================================================================
 *
 * POST /api/consent/
 *
 * Records cookie consent preferences. Accepts both JSON (AJAX) and form-encoded
 * (no-JS fallback) POST requests. CSRF-protected (a visitor with no session is checked by where the request came from, #369), no auth required.
 *
 * Request body:
 *   {
 *     "csrf_token": "...",
 *     "essential":  true,        // Always true (informational)
 *     "analytics":  true|false,
 *     "functional": true|false,
 *     "marketing":  true|false
 *   }
 *
 * Without JavaScript (#291) the banner's own form is sent instead, form-encoded,
 * with csrf_token and consent_choice ("all" or "essential", from the button
 * that was pressed) in place of the three yes/no answers. The script's
 * fallback form sends csrf_token and the three answers as "1" or "0".
 *
 * Response:
 *   { "success": true, "recorded": true|false, "consent": {...},
 *     "optional_allowed": true|false }
 *   "success" means the choice is now in effect in this browser. "recorded"
 *   says whether all of it was also saved to the consent history; when it is
 *   false, sending the choice again would only save duplicates (#345).
 *   A refused request answers { "success": false, "error": "..." }.
 *   A form-encoded request is sent back to the page it came from, whether it
 *   succeeded or its security token was refused (nothing is recorded then).
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    0.7.0
 * @since      Phase 6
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
// 🚀 Bootstrap (load page_init without template rendering)
// ============================================================================
define('G2ML_COMPONENT', 'A');
define('G2ML_COMPONENT_NAME', 'Main Website');
define('G2ML_COMPONENT_DOMAIN', 'go2my.link');

// This entry point stays usable for someone who has not yet accepted the Terms
// (#365, D-095). The Terms check (terms.php) reads this rather than the web
// server's SCRIPT_NAME, which differs between hosts.
define('G2ML_TERMS_GATE_OPEN', true);
// Tells the 500 and 503 answers what kind of reply to send (#292).
define('G2ML_ERROR_FORMAT', 'api-consent');

// Calculate G2ML_ROOT: api/consent/index.php → public_html → Go2My.Link → web
define('G2ML_ROOT', dirname(__DIR__, 4));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// Load auth credentials
$authCredsPath = G2ML_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'auth_creds.php';
if (file_exists($authCredsPath))
{
    require_once $authCredsPath;
}

// Load page initialisation (functions, session, settings, etc.)
require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'page_init.php';

// ============================================================================
// 📋 Handle Request
// ============================================================================

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    http_response_code(405);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// Determine content type (JSON or form-encoded)
if (isset($_SERVER['CONTENT_TYPE'])) // The browser said what kind of body it sent.
{
    $contentType = $_SERVER['CONTENT_TYPE']; // Use what it said.
}
else // Not stated.
{
    $contentType = ''; // Treat it as empty, so the form-encoded path is taken.
}
$isJSON      = stripos($contentType, 'application/json') !== false;

// A JSON request carries its answers in the request body.
if ($isJSON)
{
    $rawBody = file_get_contents('php://input');
    $data    = json_decode($rawBody, true);

    // A body that is not valid JSON (or not an object or list) is refused with 400.
    if (!is_array($data))
    {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
        exit;
    }
}
else
{
    $data = $_POST;
}

// ============================================================================
// ↩️ Where a form-encoded request is sent back to
// ============================================================================
// The page the form came from, as a path on THIS host only (for example
// "/pricing"), or the home page "/" when the Referer is missing, names
// another host, or looks like a trick ("/\evil.com", "https:evil.com",
// "user@host"). The banner posts to "/api/consent/" on the site it is
// shown on, so the page it came from is always on the same host. Until
// #291 any full address on a list of our hosts was used as it was.
// 📖 Reference: security.php → g2ml_safeSameHostReturnPath()
$refererHeader = null;

// Use the Referer header only when the browser sent one that is text.
if (isset($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER']))
{
    $refererHeader = $_SERVER['HTTP_REFERER'];
}

// Start with no host, in case the request names none.
$requestHost = '';

// Use the Host header only when it is text.
if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']))
{
    $requestHost = $_SERVER['HTTP_HOST'];
}

// Work out a safe same-host path to return to; use the home page if the helper is not loaded.
if (function_exists('g2ml_safeSameHostReturnPath'))
{
    $referer = g2ml_safeSameHostReturnPath($refererHeader, $requestHost);
}
else
{
    $referer = '/';
}

// If the visitor opened the choices again with "Manage Cookie Preferences",
// the page they return to must not open them a second time (#345).
if (function_exists('g2ml_withoutCookiePreferencesRequest'))
{
    $referer = g2ml_withoutCookiePreferencesRequest($referer); // Drop the request from the return address.
}

// ============================================================================
// 🔒 CSRF Validation
// ============================================================================
if (isset($data['csrf_token'])) // The request carries a token.
{
    $csrfToken = $data['csrf_token']; // Use it (it is checked for type just below).
}
else // No token sent, or it was null.
{
    $csrfToken = ''; // Treat it as an empty token, which fails the check.
}

// A token that is not text (a list or a number in the JSON, say) is treated
// as no token, rather than stopping with a type error.
if (!is_string($csrfToken))
{
    $csrfToken = '';
}

// A visitor who has a session must send the token, exactly as before. A visitor
// with no session has none to send (#369, D-159): the answer is accepted only when
// it provably came from our own page, judged by headers a browser sets itself and
// another site's page cannot change (the Origin, Referer and Sec-Fetch-Site headers).
$consentAllowed = false;

if (session_status() === PHP_SESSION_ACTIVE)
{
    // Has a session: the form token decides, as always.
    if (function_exists('g2ml_validateCSRFToken') && g2ml_validateCSRFToken($csrfToken, 'cookie_consent'))
    {
        $consentAllowed = true; // The token matched.
    }
}
else
{
    // No session: the request must have come from one of our own pages.
    if (function_exists('g2ml_requestFromOurOwnPage') && g2ml_requestFromOurOwnPage($_SERVER, $requestHost))
    {
        $consentAllowed = true; // It did.
    }
}

if (!$consentAllowed)
{
    // A form sent by a browser (no JavaScript, or the script's fallback) is
    // sent back to its page rather than shown a page of raw JSON (#291).
    // Nothing is recorded. If consent is still needed there, the banner
    // comes back with a fresh token and the visitor can choose again; if
    // another request has just recorded it, the banner is simply gone.
    if (!$isJSON)
    {
        header('Location: ' . $referer, true, 303);
        exit;
    }

    // Refuse a JSON request with 403 and a JSON error.
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token']);

    // Stop here; nothing is recorded.
    exit;
}

// ============================================================================
// 📝 Record Consent Preferences
// ============================================================================
$categories = ['analytics', 'functional', 'marketing'];
$results    = [];
$allSuccess = true;

// The banner's own buttons, used without JavaScript (#291), name the whole
// choice in one word instead of sending the three answers. Any other value
// is ignored, and the answers below are read as usual.
$bannerChoice = '';

// Take the banner's one-word choice only when it is text.
if (isset($data['consent_choice']) && is_string($data['consent_choice']))
{
    $bannerChoice = $data['consent_choice'];
}

// Always record essential consent
if (!g2ml_recordConsent('essential', true, 'banner'))
{
    $allSuccess = false; // This part of the history was not saved.
}

// Record the answer for each optional category.
foreach ($categories as $category)
{
    $given = false;

    // The button 'all' accepts the category, the button 'essential' refuses it, and otherwise the sent answer is used.
    if ($bannerChoice === 'all')
    {
        $given = true;
    }
    elseif ($bannerChoice === 'essential')
    {
        $given = false;
    }
    elseif (isset($data[$category]))
    {
        $given = filter_var($data[$category], FILTER_VALIDATE_BOOLEAN);
    }

    // Save the answer to the consent history; this is true when it was saved.
    $result = g2ml_recordConsent($category, $given, 'banner');

    // Remember the answer for the response and the cookie.
    $results[$category] = $given;

    // A part of the history that was not saved means the history is not complete.
    if (!$result)
    {
        $allSuccess = false;
    }
}

// Put the choice into effect in this browser: the consent cookie remembers it,
// and the optional cookies are set or removed to match (#345, D-061).
g2ml_applyConsentChoice($results);

// ============================================================================
// 📤 Response
// ============================================================================
if ($isJSON)
{
    header('Content-Type: application/json; charset=utf-8');
    // nosemgrep: g2ml-request-echoed-unescaped -- JSON answer holding only true and false values
    echo json_encode([
        // The choice is in effect: the consent cookie was sent above.
        'success' => true,
        // Whether every part of it was also saved to the consent history.
        'recorded' => $allSuccess,
        'consent' => $results,
        // Whether the page may now store preferences (false under DNT/GPC).
        'optional_allowed' => g2ml_isCookieAllowed('functional'),
    ]);
    exit;
}

// Form POST fallback — redirect back to the previous page (a same-host
// path, worked out above)
header('Location: ' . $referer, true, 303);
exit;
