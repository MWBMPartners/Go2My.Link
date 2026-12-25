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
 * 🚪 Go2My.Link — Public API v1 Front Controller (#38)
 * ============================================================================
 *
 * Entry point for every /api/v1/* request. The component .htaccess rewrites
 * ^api/v1/(.*)$ here with the remainder of the path in ?_apiroute=.
 *
 * Request pipeline (each step's failure short-circuits to a response — every
 * exit point still logs the request via g2ml_apiLogRequest() so the audit
 * trail is complete regardless of outcome):
 *
 *   1. HTTPS enforcement            -> 403
 *   2. Route sanitisation            -> 404 (malformed route treated as unknown)
 *   3. api.public_enabled gate       -> 503 (also when the settings, and so
 *                                       the switch, cannot be read, #450)
 *   4. Pre-auth IP failed-auth backoff -> 429 (#39 — BEFORE key verification)
 *   5. Bearer/X-API-Key extraction   -> 401 (missing)
 *   6. g2ml_apiVerifyKey()           -> 401 (invalid/expired/revoked/suspended,
 *                                       or paused until a new password, #344)
 *   7. g2ml_apiCheckRateLimit()      -> 429 + Retry-After /
 *                                       503 + Retry-After (not readable, #434)
 *   8. g2ml_apiPlanAccess()          -> 403 (plan has no API access, #328) /
 *                                       503 + Retry-After (plan not readable)
 *   9. Route + scope dispatch        -> 404 (unknown) / 403 (missing scope)
 *  10. Request body decode (POST/PUT)-> 413 (over 1 MB) / 400 (malformed JSON)
 *  11. Idempotency-Key (the creates) -> the stored reply again / 400 / 409 /
 *                                       503 (the name cannot be tracked, #440)
 *  12. Handler invocation (try/catch)-> expected 4xx, or 503 when the database
 *                                       cannot be read or cannot save (#434),
 *                                       via G2mlApiHandlerException, else 500
 *                                       (never leaks the underlying cause)
 *
 * Steps 4 and 6 also answer 503 when the database cannot be read (#434).
 * Every call has one request id (#437), sent as X-Request-Id, put in "meta" of
 * every reply and kept in the request log.
 *
 * #38 shipped ONLY the framework and two exerciser endpoints (ping, account).
 * #39 adds the full urls CRUD/bulk surface, org read, the {code} route
 * parameter, and the pre-auth backoff — extending this same pipeline rather
 * than replacing it. #41 adds the analytics surface (org summary + per-code
 * detail), reusing the SAME {code}-shaped parameterised route matcher
 * generalised to a prefix whitelist (see g2ml_apiMatchParamRoute() in
 * api_response.php) rather than a second bespoke matcher (domains remains
 * for a later issue).
 *
 * @package    Go2My.Link
 * @subpackage API
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.1.0
 * @since      v1.1.0 — Phase 7 (#38, extended #39)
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
// Same bootstrap pattern as api/consent/index.php: component constants ->
// auth_creds.php -> page_init.php (which loads api_auth.php + api_ratelimit.php
// as part of its Layer 2 function load order).
// ============================================================================
define('G2ML_COMPONENT', 'A');
// Nothing here uses a session: page_init.php starts none for the API, so it
// never reads or replaces a signed-in browser's session or sign-in cookie and
// leaves no session files (#337, #368 review).
define('G2ML_NO_LONG_SESSION', true);
define('G2ML_COMPONENT_NAME', 'Main Website');
define('G2ML_COMPONENT_DOMAIN', 'go2my.link');
// A 500 or 503 from here is an API error body, not a web page (#292).
define('G2ML_ERROR_FORMAT', 'api-v1');

// One id for this call (#437): in the X-Request-Id header, in the reply and in
// the request log. Made here, before the application starts, so that even a
// refusal made while starting carries it. An id sent by the caller is never used.
define('G2ML_API_REQUEST_ID', bin2hex(random_bytes(8))); // Sixteen hexadecimal characters.
header('X-Request-Id: ' . G2ML_API_REQUEST_ID); // Sent with every reply.

// The largest request body read, in bytes: one megabyte (#439).
define('G2ML_API_MAX_BODY_BYTES', 1048576); // A full bulk call is far smaller.

// api/v1/index.php -> v1 -> api -> public_html -> Go2My.Link -> web
define('G2ML_ROOT', dirname(__DIR__, 4));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// Where the shared database credentials file lives.
$g2mlApiAuthCredsPath = G2ML_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($g2mlApiAuthCredsPath))
{
    require_once $g2mlApiAuthCredsPath;
}
else
{
    // Plain error_log(): the application is not loaded yet, and the line holds no personal data (#347).
    error_log('[Go2My.Link] CRITICAL: api/v1 auth_creds.php not found');
}

require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'page_init.php';

// shorturl_create.php is Component-A-specific (not part of page_init.php's
// shared web/_functions/*.php load order), so it must be required explicitly
// here — createShortURL(), g2ml_attachTagsToShortURL() and g2ml_slugifyTag()
// are used by the #39 urls handlers below.
require_once G2ML_ROOT . DIRECTORY_SEPARATOR . 'Go2My.Link' . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'shorturl_create.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'ping.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'account.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'org.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'urls.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'urls_bulk.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'analytics.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'handlers' . DIRECTORY_SEPARATOR . 'erasures.php'; // Erasing a link for good (#447).

// ============================================================================
// ⏱️ Step 2: Start the response-time clock
// ============================================================================
$g2mlApiRequestStart = microtime(true);

// ============================================================================
// 🧾 Step 3: Every /api/v1 response is uncacheable (it may be authenticated)
// ============================================================================
header('Cache-Control: no-store, private');

// ============================================================================
// 📝 Helper: log the request, emit the envelope, and terminate.
// ============================================================================
// Centralises the "always log, then respond" contract so every exit path
// below is a single call instead of repeated boilerplate.
// ============================================================================

/**
 * Log this request and emit the given envelope, then terminate.
 *
 * @param  array       $envelope       The envelope array (success or error shape).
 * @param  int         $statusCode     The HTTP status code to send.
 * @param  int|null    $apiKeyUID      The authenticated key's UID, or null.
 * @param  string      $endpoint       The endpoint path being logged.
 * @param  string      $httpMethod     The HTTP method being logged.
 * @param  float       $startTime      microtime(true) captured at request start.
 * @param  array|null  $requestBody    The decoded request body to log (redacted), or null.
 * @param  array<string,string>|null $extraHeaders  Extra headers to send before the body (e.g. Retry-After).
 * @return never
 */
function g2mlApiV1FinishRequest(array $envelope, int $statusCode, ?int $apiKeyUID, string $endpoint, string $httpMethod, float $startTime, ?array $requestBody, ?array $extraHeaders = null): never
{
    $responseTimeMs = (int) round((microtime(true) - $startTime) * 1000);

    // Start with no user agent.
    $userAgent = null;

    // Use the browser's user agent only when it is a plain string.
    if (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']))
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT'];
    }

    // Write this request to the API request log (the key id, route, method, status, time taken, client address, user agent and the redacted body).
    g2ml_apiLogRequest(
        $apiKeyUID,
        $endpoint,
        $httpMethod,
        $statusCode,
        $responseTimeMs,
        g2ml_getClientIP(),
        $userAgent,
        $requestBody, // Redacted before it is stored.
        G2ML_API_REQUEST_ID // The same id the header and the reply carry (#437).
    );

    // An error reply carries "meta" as a success does, so it can be quoted (#437).
    if (isset($envelope['status']) && $envelope['status'] === 'error') // A refusal or a fault.
    {
        $envelope['meta'] = ['timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'requestId' => G2ML_API_REQUEST_ID]; // When, and which call.
    }

    // Send any extra headers (for example Retry-After) before the body.
    if ($extraHeaders !== null)
    {
        foreach ($extraHeaders as $headerName => $headerValue)
        {
            header($headerName . ': ' . $headerValue);
        }
    }

    // Send the reply and stop.
    g2ml_apiRespond($envelope, $statusCode);
}

/**
 * Refuse with 503 because the database could not be read (#434). The answer is
 * logged like any other, but it is not a 401, so it never counts as a failed
 * sign-in.
 *
 * @param  int|null $apiKeyUID   The key, when it is already known.
 * @param  string   $endpoint    The endpoint path being logged.
 * @param  string   $httpMethod  The HTTP method being logged.
 * @param  float    $startTime   When the request started.
 * @return never
 */
function g2mlApiV1FinishUnreadable(?int $apiKeyUID, string $endpoint, string $httpMethod, float $startTime): never
{
    $unreadable = g2ml_apiUnreadableError(); // The one message and name for this.

    // Log the call and answer 503 with a wait time.
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(503, $unreadable->getMessage(), null, $unreadable->getErrorCode()),
        503,
        $apiKeyUID,
        $endpoint,
        $httpMethod,
        $startTime,
        null,
        ['Retry-After' => (string) G2ML_API_UNAVAILABLE_RETRY_SECONDS]
    );
}

// ============================================================================
// 🌐 Step 4: Resolve request basics
// ============================================================================
$g2mlApiMethod = 'GET';

// Use the request method only when it is a plain string, in capitals; otherwise it stays GET.
if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']))
{
    $g2mlApiMethod = strtoupper($_SERVER['REQUEST_METHOD']);
}

// Start with an empty route.
$g2mlApiRawRoute = '';

// Use the route the web server passed in only when it is a plain string.
if (isset($_GET['_apiroute']) && is_string($_GET['_apiroute']))
{
    $g2mlApiRawRoute = $_GET['_apiroute'];
}

// Clean the route up; null means it is not a route we can serve.
$g2mlApiSanitisedRoute = g2ml_apiSanitiseRoute($g2mlApiRawRoute);

// Anything in the route that looks like a token or key is replaced (#323).
// The endpoint deliberately embeds the RAW (unsanitised) route so a malformed
// attempt stays auditable, but it also flows into error_log() on the 500 path
// below — so bound it to the tblAPIRequestLog.endpoint column width and strip
// control characters here (g2ml_apiBoundLogValue(), loaded via page_init.php's
// api_ratelimit.php) so an over-length route can never fail the audit INSERT
// and a percent-decoded newline can never inject a forged server-log line.
$g2mlApiEndpointForLog = g2ml_apiBoundLogValue(g2ml_redactLogURL('/api/v1/' . $g2mlApiRawRoute), 255);

// ============================================================================
// 🔒 Step 5: Enforce HTTPS
// ============================================================================
// Dreamhost's .htaccess already 301-redirects HTTP -> HTTPS before PHP ever
// runs; this is defence-in-depth for any path that reaches this script over
// plain HTTP regardless (e.g. a misconfigured proxy). Local/alpha/beta dev
// environments are exempt, mirroring the session-cookie 'secure' flag
// precedent in _includes/page_init.php.
// ============================================================================
$g2mlApiHttpsValue = '';

// Read the HTTPS flag from the web server when it is a plain string, in lower case.
if (isset($_SERVER['HTTPS']) && is_string($_SERVER['HTTPS']))
{
    $g2mlApiHttpsValue = strtolower($_SERVER['HTTPS']);
}

// A non-empty value other than 'off' means the request came over HTTPS.
$g2mlApiIsSecure = ($g2mlApiHttpsValue !== '' && $g2mlApiHttpsValue !== 'off');

// g2ml_getEnvironment() (page_init.php) is a typed wrapper around
// G2ML_ENVIRONMENT — see its docblock for why this file reads the
// constant through that function rather than directly: it is defined
// conditionally (per-hostname) in page_init.php's if/elseif/elseif/else
// chain, which would otherwise make PHPStan (incorrectly) treat this
// necessary 'local' comparison as dead code.
if (!$g2mlApiIsSecure && g2ml_getEnvironment() !== 'local')
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(403, 'HTTPS is required.', null, 'https_required'),
        403,
        null,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null
    );
}

// ============================================================================
// 🧯 Step 6: api.public_enabled master switch
// The switch is a setting. When the settings cannot be read, nobody can know
// whether it is off, so the call is refused with 503 rather than let in (#450).
// ============================================================================
if (!g2ml_settingsReadNow()) // Tried once more, and still unreadable.
{
    g2mlApiV1FinishUnreadable(null, $g2mlApiEndpointForLog, $g2mlApiMethod, $g2mlApiRequestStart); // "Try again".
}

// The settings are read, so the switch can be trusted; it is on unless it says off.
$g2mlApiPublicEnabled = getSetting('api.public_enabled', true);

// The master switch is off: refuse every call with 503.
if ($g2mlApiPublicEnabled === false)
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(503, 'The public API is temporarily unavailable.' . g2ml_testCopyLiveNote('api.public_enabled'), null, 'api_disabled'),
        503,
        null,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null
    );
}

// ============================================================================
// 🧯 Step 6b: Pre-auth IP failed-auth backoff (#39 — residual #1 from #38 review)
// ============================================================================
// Runs BEFORE any Bearer/X-API-Key extraction or g2ml_apiVerifyKey() call, so
// a flood of missing OR invalid keys from the same IP cannot cheaply keep
// growing tblAPIRequestLog or repeatedly pay the cost of key verification —
// see g2ml_apiCheckPreAuthBackoff() in api_ratelimit.php for the full
// rationale (it counts this IP's OWN 401 responses, so once the guard trips,
// further requests get 429 instead of 401 and stop feeding the count).
// ============================================================================
$g2mlApiClientIP       = g2ml_getClientIP();
$g2mlApiPreAuthBackoff = g2ml_apiCheckPreAuthBackoff($g2mlApiClientIP);

// The failed sign-ins could not be counted: 503, not 429 (#434).
if (isset($g2mlApiPreAuthBackoff['unreadable']))
{
    g2mlApiV1FinishUnreadable(null, $g2mlApiEndpointForLog, $g2mlApiMethod, $g2mlApiRequestStart);
}

// This address has had too many failed API-key checks recently: refuse with 429 and say when to try again.
if ($g2mlApiPreAuthBackoff['allowed'] === false)
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(429, 'Too many failed authentication attempts from this address. Try again shortly.' . g2ml_testCopyLiveNote('api.preauth_fail_per_minute'), null, 'too_many_failed_attempts'),
        429,
        null,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null,
        ['Retry-After' => (string) $g2mlApiPreAuthBackoff['retryAfter']]
    );
}

// ============================================================================
// 🔑 Step 7: Authenticate
// ============================================================================
$g2mlApiAuthorizationHeader = null;

if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION']))
{
    $g2mlApiAuthorizationHeader = $_SERVER['HTTP_AUTHORIZATION'];
}
elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION']))
{
    // Some FastCGI/PHP-FPM configurations strip the Authorization header
    // unless it is re-exposed under this REDIRECT_ prefix.
    $g2mlApiAuthorizationHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}

// Start with no X-API-Key header.
$g2mlApiKeyHeader = null;

// Use the X-API-Key header only when it is a plain string.
if (isset($_SERVER['HTTP_X_API_KEY']) && is_string($_SERVER['HTTP_X_API_KEY']))
{
    $g2mlApiKeyHeader = $_SERVER['HTTP_X_API_KEY'];
}

// Pick the key out of the Bearer header or the X-API-Key header.
$g2mlApiPresentedKey = g2ml_apiExtractBearerToken($g2mlApiAuthorizationHeader, $g2mlApiKeyHeader);

// No key was presented: refuse with 401.
if ($g2mlApiPresentedKey === null)
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(401, 'An API key is required (Authorization: Bearer <key> or X-API-Key).', null, 'key_missing'),
        401,
        null,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null, // No body is logged.
        ['WWW-Authenticate' => 'Bearer realm="Go2My.Link API"'] // How to sign in (#439).
    );
}

// Filled in by the check below when a good key is paused (#344, D-060).
$g2mlApiRefusalReason = null;

// Filled in with a paused key's number, for the request log (#351).
$g2mlApiRefusedKeyUID = null;

// Check the key.
$g2mlApiKeyRow = g2ml_apiVerifyKey($g2mlApiPresentedKey, $g2mlApiRefusalReason, $g2mlApiRefusedKeyUID);

// The key could not be checked at all: 503, so the caller keeps its key and tries again (#434).
if ($g2mlApiKeyRow === null && $g2mlApiRefusalReason === 'check_failed')
{
    g2mlApiV1FinishUnreadable(null, $g2mlApiEndpointForLog, $g2mlApiMethod, $g2mlApiRequestStart);
}

// Refuse a key that did not pass.
if ($g2mlApiKeyRow === null)
{
    // Every refusal says the same, apart from a paused key.
    $g2mlApiRefusalMessage = 'Invalid or expired API key.';

    // The stable name of the refusal (#360).
    $g2mlApiRefusalCode = 'key_invalid';

    // A key paused for an unconfirmed address says so (#350).
    if ($g2mlApiRefusalReason === 'email_unconfirmed')
    {
        // Its stable name.
        $g2mlApiRefusalCode = 'key_paused_email_unconfirmed';

        // The sentence about confirming.
        $g2mlApiRefusalMessage = g2ml_apiKeyUnconfirmedMessage();
    }

    // A paused key says what has to happen for it to work again.
    if ($g2mlApiRefusalReason === 'password_reset')
    {
        // Its stable name.
        $g2mlApiRefusalCode = 'key_paused_password_reset';

        // The sentence about the pause.
        $g2mlApiRefusalMessage = g2ml_apiKeyPausedMessage();
    }

    // A key paused until its owner accepts the Terms says so (#365, D-095).
    if ($g2mlApiRefusalReason === 'terms_pending')
    {
        // Its stable name.
        $g2mlApiRefusalCode = 'key_paused_terms_pending';

        // The sentence about accepting the Terms.
        $g2mlApiRefusalMessage = g2ml_apiKeyTermsMessage();
    }

    // A key whose owner may not use this test copy says so (#357).
    if ($g2mlApiRefusalReason === 'test_copy')
    {
        // Its stable name.
        $g2mlApiRefusalCode = 'key_not_allowed_on_test_site';

        // The sentence about the test copy.
        $g2mlApiRefusalMessage = g2ml_testGateText('api.error_key_test_copy', 'This API key cannot be used on this test site. Its owner is not named for it.');
    }

    // Answer 401, which also counts towards the failed-attempt guard.
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(401, $g2mlApiRefusalMessage, null, $g2mlApiRefusalCode),
        401,
        $g2mlApiRefusedKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null, // No body is logged.
        ['WWW-Authenticate' => 'Bearer realm="Go2My.Link API", error="invalid_token"'] // A key was sent and refused (#439).
    );
}

// The verified key's own number, used for the request log only (the rate limit gets the whole key row).
$g2mlApiKeyUID = (int) $g2mlApiKeyRow['apiKeyUID'];

// ============================================================================
// ⏳ Step 8: Rate limit
// ============================================================================
$g2mlApiRateLimit = g2ml_apiCheckRateLimit($g2mlApiKeyRow);

// The request log could not be read: 503 (#434).
if (isset($g2mlApiRateLimit['unreadable']))
{
    g2mlApiV1FinishUnreadable($g2mlApiKeyUID, $g2mlApiEndpointForLog, $g2mlApiMethod, $g2mlApiRequestStart);
}

if ($g2mlApiRateLimit['allowed'] === false)
{
    // Which of the two limits was reached, as a stable name (#360).
    $g2mlApiRateCode = 'rate_limit_minute';

    if (isset($g2mlApiRateLimit['window']) && $g2mlApiRateLimit['window'] === 'daily') // The 24-hour limit.
    {
        $g2mlApiRateCode = 'rate_limit_daily'; // Its own name.
    }

    // Refuse with 429 and tell the caller how long to wait.
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(429, 'Rate limit exceeded.' . g2ml_testCopyLiveNote('api_daily', 'api.default_per_minute'), null, $g2mlApiRateCode),
        429,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null,
        ['Retry-After' => (string) $g2mlApiRateLimit['retryAfter']]
    );
}

// ============================================================================
// 💷 Step 8b: Does the plan include API access? (#328, owner decision D-025)
// ============================================================================
// Asked on EVERY call, so a key made before the rule, or before a change of
// plan, stops working. It runs after the rate limit so that repeated calls with
// a refused key are still limited. It runs before routing, so every route is
// covered, including ping, and none can be added without it. A plan that cannot
// be read refuses the call (503, "try again"), never lets it through.
// ============================================================================
$g2mlApiPlanAccess = g2ml_apiPlanAccess((int) $g2mlApiKeyRow['userUID'], (string) $g2mlApiKeyRow['orgHandle']);

if ($g2mlApiPlanAccess !== 'allowed')
{
    if ($g2mlApiPlanAccess === 'not_included')
    {
        $g2mlApiPlanStatus  = 403;
        $g2mlApiPlanHeaders = null;
        $g2mlApiPlanCode    = 'plan_no_api_access'; // Stable name (#360).
    }
    else
    {
        $g2mlApiPlanStatus  = 503;
        $g2mlApiPlanHeaders = ['Retry-After' => '60'];
        $g2mlApiPlanCode    = 'plan_check_failed'; // Stable name (#360).
    }

    // Refuse with the status for this plan problem (a plan without API access, or a plan that could not be checked).
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody($g2mlApiPlanStatus, g2ml_apiPlanMessage($g2mlApiPlanAccess), null, $g2mlApiPlanCode),
        $g2mlApiPlanStatus,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null,
        $g2mlApiPlanHeaders
    );
}

// ============================================================================
// 🗺️ Step 9: Route + scope dispatch
// ============================================================================
// Two tiny, explicit tables — deliberately not a generic auto-loader:
//
//   - $g2mlApiRouteTable is EXACT "METHOD path" matches (#38's original shape).
//   - $g2mlApiParamRouteTable adds exactly ONE parameterised shape,
//     "METHOD urls/{code}", matched via g2ml_apiMatchParamRoute() (a pure,
//     unit-tested function in api_response.php) — NOT a general path-param
//     router. A literal match always wins first (so "POST urls/bulk" can
//     never be shadowed by the {code} pattern); only when no literal route
//     matches do we attempt the two-segment "urls/<code>" shape.
// ============================================================================
$g2mlApiRouteTable = [
    'GET ping' => [
        'scope'   => null,
        'handler' => 'g2ml_apiHandlePing',
    ],
    'GET account' => [
        'scope'   => 'account:read',
        'handler' => 'g2ml_apiHandleAccount',
    ],
    'GET org' => [
        'scope'   => 'org:read',
        'handler' => 'g2ml_apiHandleOrgRead',
    ],
    'GET urls' => [
        'scope'   => 'urls:read',
        'handler' => 'g2ml_apiHandleUrlsList',
    ],
    'POST urls' => [
        'scope'          => 'urls:write',
        'handler'        => 'g2ml_apiHandleUrlsCreate',
        'successStatus'  => 201,
        'idempotent'     => true, // Takes the Idempotency-Key header (#440).
    ],
    'POST urls/bulk' => [
        'scope'          => 'urls:write',
        'handler'        => 'g2ml_apiHandleUrlsBulkCreate',
        'successStatus'  => 201,
        'idempotent'     => true, // Takes the Idempotency-Key header (#440).
    ],
    'GET analytics' => [
        'scope'   => 'analytics:read',
        'handler' => 'g2ml_apiHandleAnalyticsSummary',
    ],
];

// The one route shape with a parameter: the short code in urls/{code}, analytics/{code} and erasures/{code}.
$g2mlApiParamRouteTable = [
    'GET urls/{code}' => [
        'scope'   => 'urls:read',
        'handler' => 'g2ml_apiHandleUrlsGet',
    ],
    'PUT urls/{code}' => [
        'scope'   => 'urls:write',
        'handler' => 'g2ml_apiHandleUrlsUpdate',
    ],
    'DELETE urls/{code}' => [
        'scope'   => 'urls:delete',
        'handler' => 'g2ml_apiHandleUrlsDelete',
    ],
    'POST erasures/{code}' => [ // Erase a link for good (#447, D-170).
        'scope'   => 'urls:erase', // Its own permission; urls:delete does not include it.
        'handler' => 'g2ml_apiHandleLinkErase', // In handlers/erasures.php.
    ],
    'GET analytics/{code}' => [
        'scope'   => 'analytics:read',
        'handler' => 'g2ml_apiHandleAnalyticsGet',
    ],
];

// A route that could not be cleaned has no lookup key; otherwise the key is the method and the route.
if ($g2mlApiSanitisedRoute === null)
{
    $g2mlApiRouteKey = '';
}
else
{
    $g2mlApiRouteKey = $g2mlApiMethod . ' ' . $g2mlApiSanitisedRoute;
}

// No route parameters unless the {code} shape matches.
$g2mlApiRouteParams = [];

// An exact match in the plain table wins first.
if (isset($g2mlApiRouteTable[$g2mlApiRouteKey]))
{
    $g2mlApiRoute = $g2mlApiRouteTable[$g2mlApiRouteKey];
}
elseif ($g2mlApiSanitisedRoute !== null)
{
    $g2mlApiParamMatch = g2ml_apiMatchParamRoute($g2mlApiMethod, $g2mlApiSanitisedRoute, $g2mlApiParamRouteTable);

    // The {code} shape matched: use its route and keep the code as a parameter.
    if ($g2mlApiParamMatch !== null)
    {
        $g2mlApiRoute                 = $g2mlApiParamMatch['route'];
        $g2mlApiRouteParams['code']   = $g2mlApiParamMatch['code'];
    }
    else
    {
        $g2mlApiRoute = null;
    }
}
else
{
    $g2mlApiRoute = null;
}

// No route matched: answer 404.
if ($g2mlApiRoute === null)
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(404, 'The requested endpoint does not exist.', null, 'unknown_endpoint'),
        404,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null
    );
}

// The route needs a scope the key does not have: refuse with 403.
if ($g2mlApiRoute['scope'] !== null && !g2ml_apiKeyHasScope($g2mlApiKeyRow, $g2mlApiRoute['scope']))
{
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(403, 'This API key does not have the required scope.', null, 'scope_missing'),
        403,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        null
    );
}

// Use the status the route asks for on success (201 for the create routes), otherwise 200.
if (isset($g2mlApiRoute['successStatus']))
{
    $g2mlApiSuccessStatus = (int) $g2mlApiRoute['successStatus'];
}
else
{
    $g2mlApiSuccessStatus = 200;
}

// ============================================================================
// 📥 Step 9b: Decode the JSON request body (POST/PUT only) — #39
// ============================================================================
// GET/DELETE endpoints in this API never read a body. A malformed JSON body
// on POST/PUT short-circuits 400 here, BEFORE the handler ever runs, so every
// handler can trust that $context['body'] (when present) is always an array.
// An empty body decodes to [] rather than failing — handlers reject a
// missing REQUIRED field on their own terms (422 with a field name).
// ============================================================================
$g2mlApiDecodedBody = null;
$g2mlApiRawBody     = ''; // The body as sent, once read.

// Only POST and PUT carry a body.
if ($g2mlApiMethod === 'POST' || $g2mlApiMethod === 'PUT')
{
    // The size the caller says the body has, or 0 when it says none.
    $g2mlApiDeclaredSize = 0; // None stated yet.

    if (isset($_SERVER['CONTENT_LENGTH']) && is_numeric($_SERVER['CONTENT_LENGTH'])) // A number was sent.
    {
        $g2mlApiDeclaredSize = (int) $_SERVER['CONTENT_LENGTH']; // As stated.
    }

    // Read at most one byte more than allowed, so an undeclared size is caught too (#439).
    if ($g2mlApiDeclaredSize <= G2ML_API_MAX_BODY_BYTES) // Not already too big.
    {
        $g2mlApiRawBody = file_get_contents('php://input', false, null, 0, G2ML_API_MAX_BODY_BYTES + 1); // One byte over shows it is too big.
    }

    // A body that could not be read counts as empty.
    if ($g2mlApiRawBody === false)
    {
        $g2mlApiRawBody = '';
    }

    // Too big by either measure: refuse with 413. None of it is logged.
    if ($g2mlApiDeclaredSize > G2ML_API_MAX_BODY_BYTES || strlen($g2mlApiRawBody) > G2ML_API_MAX_BODY_BYTES) // Stated or actual size.
    {
        g2mlApiV1FinishRequest( // Log, reply and stop.
            g2ml_apiErrorBody(413, 'The request body is larger than 1 MB.', null, 'body_too_large'), // The refusal.
            413, // Payload too large.
            $g2mlApiKeyUID, // Whose call.
            $g2mlApiEndpointForLog, // Which route.
            $g2mlApiMethod, // Which method.
            $g2mlApiRequestStart, // For the response time.
            null // No body is logged.
        );
    }

    // Remove leading and trailing blank characters from the body.
    $g2mlApiTrimmedRawBody = trim($g2mlApiRawBody);

    // An empty body is accepted and means an empty list of fields.
    if ($g2mlApiTrimmedRawBody === '')
    {
        $g2mlApiDecodedBody = [];
    }
    else
    {
        $g2mlApiJsonDecoded = json_decode($g2mlApiTrimmedRawBody, true);

        // Valid JSON that decodes to an array is accepted; anything else is refused with 400.
        if (json_last_error() === JSON_ERROR_NONE && is_array($g2mlApiJsonDecoded))
        {
            $g2mlApiDecodedBody = $g2mlApiJsonDecoded;
        }
        else
        {
            g2mlApiV1FinishRequest(
                g2ml_apiErrorBody(400, 'Request body must be valid JSON.', null, 'invalid_json'),
                400,
                $g2mlApiKeyUID,
                $g2mlApiEndpointForLog,
                $g2mlApiMethod,
                $g2mlApiRequestStart,
                null
            );
        }
    }
}

// ============================================================================
// 🔁 Step 9c: Safe retries — the Idempotency-Key header (#440)
// ============================================================================
// Only the routes marked 'idempotent' (the two creates) look at the header. A
// repeat is answered from the stored reply here, before the handler runs, so it
// makes nothing and does not meet the limit on links made in an hour.
// ============================================================================
$g2mlApiIdempotency = null; // This call's claimed name, when it sent one.

if (isset($g2mlApiRoute['idempotent']) && $g2mlApiRoute['idempotent'] === true) // A create.
{
    ignore_user_abort(true); // A caller who gives up must not stop the work half-way.

    if (isset($_SERVER['HTTP_IDEMPOTENCY_KEY']) && is_string($_SERVER['HTTP_IDEMPOTENCY_KEY'])) // The header was sent.
    {
        $g2mlApiIdempotencyName    = $_SERVER['HTTP_IDEMPOTENCY_KEY']; // As sent.
        $g2mlApiIdempotencyRefusal = null; // Set when the call must not run.
        $g2mlApiIdempotencyHeaders = null; // Extra headers for a refusal.

        if (!g2ml_apiIdempotencyNameValid($g2mlApiIdempotencyName)) // Not usable.
        {
            $g2mlApiIdempotencyRefusal = [400, 'The Idempotency-Key header must be 1 to 255 visible ASCII characters, with no spaces.', 'idempotency_key_invalid']; // Status, words, name.
        }
        else
        {
            $g2mlApiIdempotency = g2ml_apiIdempotencyOpen($g2mlApiKeyUID, $g2mlApiIdempotencyName, g2ml_apiIdempotencyRequestHash($g2mlApiSanitisedRoute, $g2mlApiDecodedBody, $g2mlApiRawBody)); // Claim it.

            if ($g2mlApiIdempotency['state'] === 'replay') // This call was answered before.
            {
                g2mlApiV1FinishRequest( // The same status and data, with this call's own "meta".
                    g2ml_apiEnvelope($g2mlApiIdempotency['data'], [
                        'requestId' => G2ML_API_REQUEST_ID, // This call's id.
                        'rateLimit' => [
                            'limit'     => $g2mlApiRateLimit['limit'], // As it is now.
                            'remaining' => $g2mlApiRateLimit['remaining'], // As it is now.
                            'resetAt'   => $g2mlApiRateLimit['resetAt'], // As it is now.
                        ],
                    ]),
                    $g2mlApiIdempotency['status'], // As first answered.
                    $g2mlApiKeyUID,
                    $g2mlApiEndpointForLog,
                    $g2mlApiMethod,
                    $g2mlApiRequestStart,
                    null, // The body was logged the first time.
                    ['Idempotency-Replayed' => 'true'] // Say that nothing new was made.
                );
            }

            if ($g2mlApiIdempotency['state'] === 'reused') // The name belongs to another request.
            {
                $g2mlApiIdempotencyRefusal = [409, 'This Idempotency-Key was already used for a different request. Use a new value.', 'idempotency_key_reused']; // Status, words, name.
            }
            elseif ($g2mlApiIdempotency['state'] === 'in_progress') // The first call has not finished.
            {
                $g2mlApiIdempotencyRefusal = [409, 'The first call with this Idempotency-Key is still running. Try again shortly.', 'idempotency_in_progress']; // Status, words, name.
                $g2mlApiIdempotencyHeaders = ['Retry-After' => (string) G2ML_API_IDEMPOTENCY_RETRY_SECONDS]; // When to ask again.
            }
            elseif ($g2mlApiIdempotency['state'] === 'unfinished') // It stopped part-way or failed unexpectedly.
            {
                $g2mlApiIdempotencyRefusal = [409, 'The first call with this Idempotency-Key did not finish, so it may or may not have made a link. List your links before sending it again with a new value.', 'idempotency_unfinished']; // Status, words, name.
            }
            elseif ($g2mlApiIdempotency['state'] === 'removed') // It succeeded, but its reply was erased.
            {
                $g2mlApiIdempotencyRefusal = [409, 'This call succeeded before, but its stored reply has been removed. Nothing new was made.', 'idempotency_reply_removed']; // Status, words, name.
            }
            elseif ($g2mlApiIdempotency['state'] !== 'claimed') // The database could not say.
            {
                $g2mlApiIdempotencyUnreadable = g2ml_apiUnreadableError(); // The one "try again" answer.
                $g2mlApiIdempotencyRefusal    = [503, $g2mlApiIdempotencyUnreadable->getMessage(), $g2mlApiIdempotencyUnreadable->getErrorCode()]; // Never ignore the header.
                $g2mlApiIdempotencyHeaders    = ['Retry-After' => (string) G2ML_API_UNAVAILABLE_RETRY_SECONDS]; // When to ask again.
            }
        }

        if ($g2mlApiIdempotencyRefusal !== null) // The call does not run.
        {
            g2mlApiV1FinishRequest( // Log, reply and stop.
                g2ml_apiErrorBody($g2mlApiIdempotencyRefusal[0], $g2mlApiIdempotencyRefusal[1], null, $g2mlApiIdempotencyRefusal[2]), // The refusal.
                $g2mlApiIdempotencyRefusal[0], // Its status.
                $g2mlApiKeyUID,
                $g2mlApiEndpointForLog,
                $g2mlApiMethod,
                $g2mlApiRequestStart,
                $g2mlApiDecodedBody,
                $g2mlApiIdempotencyHeaders
            );
        }
    }
}

// ============================================================================
// 🎯 Step 10: Invoke the handler
// ============================================================================
$g2mlApiContext = [ // What every handler is given.
    'requestId'   => G2ML_API_REQUEST_ID, // This call's id.
    'routeParams' => $g2mlApiRouteParams,
    'body'        => $g2mlApiDecodedBody,
];

try
{
    // nosemgrep: php.lang.security.injection.tainted-callable.tainted-callable -- the handler comes from the fixed list of routes above
    $g2mlApiResponseData = call_user_func($g2mlApiRoute['handler'], $g2mlApiKeyRow, $g2mlApiContext);

    // A handler may put extra "meta" fields under '_meta' (analytics: range).
    $g2mlApiExtraMeta = [];

    // Take any extra 'meta' fields out of the handler's answer.
    if (is_array($g2mlApiResponseData) && isset($g2mlApiResponseData['_meta']))
    {
        $g2mlApiExtraMeta = $g2mlApiResponseData['_meta'];
        unset($g2mlApiResponseData['_meta']);
    }

    if ($g2mlApiIdempotency !== null) // A named call: keep the reply before sending it (#440).
    {
        g2ml_apiIdempotencyStore($g2mlApiIdempotency, (string) $g2mlApiKeyRow['orgHandle'], $g2mlApiResponseData, $g2mlApiSuccessStatus); // For a repeat.
    }

    // Wrap the answer in the standard reply, with the request id and the rate-limit figures.
    $g2mlApiEnvelope = g2ml_apiEnvelope($g2mlApiResponseData, $g2mlApiExtraMeta + [
        'requestId' => G2ML_API_REQUEST_ID, // The same id as the header.
        'rateLimit' => [
            'limit'     => $g2mlApiRateLimit['limit'],
            'remaining' => $g2mlApiRateLimit['remaining'],
            'resetAt'   => $g2mlApiRateLimit['resetAt'],
        ],
    ]);

    g2mlApiV1FinishRequest(
        $g2mlApiEnvelope,
        $g2mlApiSuccessStatus,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        $g2mlApiDecodedBody
    );
}
catch (G2mlApiHandlerException $g2mlApiHandlerException)
{
    // An EXPECTED client-facing error (404/409/422/etc.) — the handler chose
    // this status and message deliberately, so it is safe to send verbatim
    // (unlike the generic 500 path below, which never leaks its cause).
    $g2mlApiErrorHeaders = null; // No extra headers for most errors.

    if ($g2mlApiIdempotency !== null) // A named call that was refused (#440).
    {
        if ($g2mlApiHandlerException->getHttpStatusCode() === 500) // An unexpected fault: a link may exist.
        {
            g2ml_apiIdempotencyUnfinished($g2mlApiIdempotency, 500); // The name stays taken.
        }
        else
        {
            g2ml_apiIdempotencyRelease($g2mlApiIdempotency, $g2mlApiHandlerException->getHttpStatusCode()); // Nothing was made.
        }
    }

    if ($g2mlApiHandlerException->getHttpStatusCode() === 503) // "Try again": say when (#434).
    {
        $g2mlApiErrorHeaders = ['Retry-After' => (string) G2ML_API_UNAVAILABLE_RETRY_SECONDS];
    }

    if ($g2mlApiHandlerException->getRetryAfter() !== null) // The handler knows how long (#447).
    {
        $g2mlApiErrorHeaders = ['Retry-After' => (string) $g2mlApiHandlerException->getRetryAfter()]; // Say that.
    }

    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(
            $g2mlApiHandlerException->getHttpStatusCode(),
            $g2mlApiHandlerException->getMessage(),
            $g2mlApiHandlerException->getField(),
            $g2mlApiHandlerException->getErrorCode(),
            $g2mlApiHandlerException->getDetails()
        ),
        $g2mlApiHandlerException->getHttpStatusCode(),
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        $g2mlApiDecodedBody,
        $g2mlApiErrorHeaders
    );
}
catch (Throwable $g2mlApiHandlerError)
{
    // Never leak the underlying cause to the client — log it server-side only.
    g2ml_serverLog('[Go2My.Link] API v1 handler exception on ' . $g2mlApiEndpointForLog . ' (request ' . G2ML_API_REQUEST_ID . '): ' . g2ml_redactLogText($g2mlApiHandlerError->getMessage())); // With the id a caller can quote.

    if ($g2mlApiIdempotency !== null) // A named call that failed unexpectedly (#440).
    {
        g2ml_apiIdempotencyUnfinished($g2mlApiIdempotency, 500); // A link may have been made.
    }

    // Never show the cause to the caller: answer a generic 500.
    g2mlApiV1FinishRequest(
        g2ml_apiErrorBody(500, 'An unexpected error occurred.', null, 'internal_error'),
        500,
        $g2mlApiKeyUID,
        $g2mlApiEndpointForLog,
        $g2mlApiMethod,
        $g2mlApiRequestStart,
        $g2mlApiDecodedBody
    );
}
