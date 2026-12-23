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
 * 🔗 Go2My.Link — Shortlink Redirect Entry Point (Component B)
 * ============================================================================
 *
 * Entry point for g2my.link — the default short URL redirect domain.
 * Also handles custom org domains (camsda.link, tyney.link, etc.).
 *
 * This is the PERFORMANCE-CRITICAL component. Every short URL redirect
 * passes through this file. Minimal overhead, no template rendering.
 *
 * Flow:
 *   1. Extract short code from ?code= (set by .htaccess) — an EMPTY code (a
 *      root/bare-domain request) first checks the custom-domain LinksPage
 *      fallback (#46) before falling back to redirect.fallback_url
 *   2. Resolve the short code via resolver functions (→ sp_lookupShortURL)
 *   3. Optionally validate destination URL accessibility
 *   4. Log the activity (respecting DNT and analytics setting), optionally
 *      capturing whitelisted tracking params from the request (#92, OFF by
 *      default — analytics.capture_tracking_params) and/or the client IP's
 *      country/region/city (#43, OFF by default — analytics.geolocation_enabled,
 *      and a total no-op unless a GeoIP database is also deployed)
 *   5. Optionally forward the link's own configured UTM params onto the
 *      destination (#92, OFF by default — redirect.forward_utm_params)
 *   6. Issue 302 redirect. When the link does not open: go to the owning
 *      organisation's own fallback address if it has set one; otherwise, for
 *      a 'not_found' code on a verified custom domain with a designated
 *      published LinksPage (#46), render that LinksPage; otherwise show a
 *      branded page saying why, with a link to the homepage and a 404 or 410
 *      status (#290, decision D-006). If the lookup itself fails (database
 *      down), answer 503 with Retry-After.
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.6.0
 * @since      Phase 2 (refactored Phase 3; UTM capture/forward added v1.1.0 /
 *             #92; custom-domain LinksPage fallback added v1.2.0 / #46;
 *             IP geolocation added v1.1.0 / #43)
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

// Where this component's shared database settings file would be.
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
    error_log('[Go2My.Link] CRITICAL: Component B auth_creds.php not found at: ' . $componentAuthPath);
}

// ============================================================================
// 🏷️ Step 2: Define Component Constants
// ============================================================================

// Say which component this is (the short-link redirect) and which domain it serves.
define('G2ML_COMPONENT',        'B');
define('G2ML_COMPONENT_NAME',   'Shortlink Redirect');
define('G2ML_COMPONENT_DOMAIN', 'g2my.link');

// With no database this site still answers: it words its own 503 for a link it
// cannot look up (#290), and an empty address still goes to the main site.
define('G2ML_ALLOW_NO_DATABASE', true);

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

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

// The words for this component's own pages (#290). Loaded here because the
// ErrorDocument branch below needs it too.
require_once dirname(__DIR__)
    . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'error_text.php';

// ============================================================================
// 🧯 Step 3b: Apache ErrorDocument Dispatch (#114)
// ============================================================================
// Some errors (e.g. a Require-denied 403 on a blocked directory such as
// .auth/, or a PHP fatal 500 with no output) are generated by Apache itself
// and never reach the short-code resolver below — no request runs through
// this file first. The ErrorDocument directives in .htaccess route those
// straight back here via ?http_error=, so G2ML_COMPONENT and page_init.php
// (above) are already in place before the branded pages' Direct Access Guard
// runs. Whitelisted to a fixed set of codes only; anything else (including
// the normal ?code= short-code requests) falls straight through to Step 4
// below completely untouched — this branch adds zero overhead to the
// successful-redirect hot path.
// ============================================================================

// The error code Apache passed on in the address; empty when there is none.
if (isset($_GET['http_error']))
{
    $httpErrorCode = $_GET['http_error'];
}
else
{
    $httpErrorCode = '';
}

// Only the three codes that have a page here are handled; any other request skips this block.
if ($httpErrorCode === '403' || $httpErrorCode === '404' || $httpErrorCode === '500')
{
    if ($httpErrorCode === '403')
    {
        http_response_code(403);

        // The words for the 403 page.
        $errorTitle   = g2ml_shortlinkText('error.403_title', '403 — Forbidden');
        $errorMessage = g2ml_shortlinkText('error.403_message', 'You do not have permission to access this resource.');

        // Show the 403 page.
        require __DIR__ . DIRECTORY_SEPARATOR . '403.php';
    }
    elseif ($httpErrorCode === '500')
    {
        http_response_code(500);

        // The words for the 500 page.
        $errorTitle   = g2ml_shortlinkText('error.500_title', '500 — Server Error');
        $errorMessage = g2ml_shortlinkText('error.500_message', 'Something went wrong on our end. Please try again later.');

        // Show the 500 page.
        require __DIR__ . DIRECTORY_SEPARATOR . '500.php';
    }
    else
    {
        http_response_code(404);

        // Deliberately does NOT set $errorTitle/$errorMessage here — 404.php
        // already supplies its own 'Link Not Found' default when they are unset
        // (see its "Set Default Values" step below), so leaving both unset
        // reuses that default instead of duplicating the string here.

        require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
    }

    // The error page has been shown, so stop here.
    exit;
}

// ============================================================================
// 📦 Step 4: Load Component B Function Files
// ============================================================================

// The folder that holds this component's own function files.
$componentFunctionsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions';

require_once $componentFunctionsDir
    . DIRECTORY_SEPARATOR . 'domain_resolver.php';

require_once $componentFunctionsDir
    . DIRECTORY_SEPARATOR . 'redirect_resolver.php';

// ============================================================================
// 🔒 Step 5: Determine Logging Behaviour
// ============================================================================
// No detailed record (and no lookup of the visitor's IP address) when
// activity logging is off, or the visitor asked not to be tracked: Do Not
// Track or Global Privacy Control while analytics.respect_dnt is on, or
// compliance.always_assume_dnt is on. g2ml_redirectShouldLog() applies the
// same test as logActivity(). Until #256 this looked only at the DNT header,
// so a Global Privacy Control visitor still had their location looked up.
//
// A click is still counted when nothing is logged: in the link's all-time
// counter and in that day's total, with nothing else about the visitor
// (Step 9 below; #243 decision 30, D-044).
//
// 📖 Reference: web/_functions/dnt.php — g2ml_redirectShouldLog()
// 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/DNT
// ============================================================================

// Decide whether this visit may be recorded: use the shared test when it is loaded, otherwise work it out here.
if (function_exists('g2ml_redirectShouldLog'))
{
    $shouldLog = g2ml_redirectShouldLog();
}
else
{
    $shouldLog = getSetting('analytics.log_activity', true);
    $respectDNT = getSetting('analytics.respect_dnt', true);
    $isDNT = (isset($_SERVER['HTTP_DNT']) && $_SERVER['HTTP_DNT'] === '1');

    // A visitor who asked not to be tracked is not recorded, when the site is set to respect that.
    if ($respectDNT && $isDNT)
    {
        $shouldLog = false;
    }
}

// ============================================================================
// 🌐 Step 6: Determine Requesting Domain
// ============================================================================
// Custom org domains (camsda.link, tyney.link, etc.) are resolved to their
// org handle by the sp_lookupShortURL stored procedure.
//
// Moved AHEAD of short-code extraction (below) so the empty-short-code /
// root-request branch can consult the custom-domain LinksPage fallback
// (#46) — which needs to know the Host — BEFORE falling back to the generic
// redirect.fallback_url setting. This reordering does not touch the
// successful-redirect path at all: $requestDomain was always computed
// unconditionally on every request either way.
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

// Strip port number if present (e.g., localhost:8080)
// 📖 Reference: https://www.php.net/manual/en/function.strpos.php
if (strpos($requestDomain, ':') !== false)
{
    $requestDomain = explode(':', $requestDomain)[0];
}

// ============================================================================
// 🔀 Step 7: Extract Short Code
// ============================================================================

// The short code from the address; empty when there is none.
if (isset($_GET['code']))
{
    $shortCode = $_GET['code'];
}
else
{
    $shortCode = '';
}

// Anything that is not text (such as a list) counts as no code at all.
if (!is_string($shortCode))
{
    $shortCode = '';
}

// A slash on the end is not part of the code: g2my.link/abc/ opens the same
// link as g2my.link/abc (#290). Some programs add one when they copy or
// tidy an address.
$shortCode = rtrim(trim($shortCode), '/');

// No short code provided (a root / bare-domain request).
if ($shortCode === '')
{
    // ------------------------------------------------------------------------
    // 📄 Custom-domain LinksPage fallback (#46) — ONLY reached on this
    // already-off-the-hot-path branch ($shortCode === ''). A normal
    // short-code redirect never enters this if-block at all, so this adds
    // ZERO overhead to the successful-redirect path (Step 9 below).
    //
    // g2ml_renderCustomDomainLinksPageFallback() independently re-checks the
    // domain is verified+active (#91) and the designated page is still
    // published+active (#46) — it returns false instantly, with nothing
    // echoed, unless every condition is met, so falling through to the
    // EXISTING fallback-URL redirect immediately below is always safe.
    // 📖 Reference: web/G2My.Link/_functions/linkspage_fallback.php
    // ------------------------------------------------------------------------
    require_once $componentFunctionsDir . DIRECTORY_SEPARATOR . 'linkspage_fallback.php';

    // Show this domain's LinksPage when it has one set up; if not, carry on to the fallback address below.
    if (g2ml_renderCustomDomainLinksPageFallback($requestDomain))
    {
        if ($shouldLog)
        {
            logActivity('redirect', 'linkspage_fallback', 200, [
                'logData' => ['reason' => 'Custom-domain LinksPage fallback (root request)', 'requestDomain' => $requestDomain],
            ]);
        }

        // The LinksPage has been shown, so stop here.
        exit;
    }

    // Where an empty request goes: the fallback address setting, or the main site.
    $fallbackURL = getSetting('redirect.fallback_url', 'https://go2my.link');

    // Record the empty request when logging is on.
    if ($shouldLog)
    {
        logActivity('redirect', 'no_code', 302, [
            'logData' => ['reason' => 'Empty short code'],
        ]);
    }

    buildRedirectResponse($fallbackURL, 302);
    // buildRedirectResponse calls exit — execution stops here
}

// ============================================================================
// 📞 Step 8: Resolve the Short Code
// ============================================================================
// The resolveShortCode() function wraps sp_lookupShortURL which handles:
//   - Domain-to-org mapping
//   - Alias chain resolution (max 3 hops)
//   - Date range validation (startDate / endDate)
//   - Active status check (isActive flag)
//   - Fallback URL provision (only an address the organisation set itself;
//     the default organisation has none unless an owner sets one, #290)
//
// 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php
// 📖 Reference: web/_sql/procedures/sp_lookupShortURL.sql
// ============================================================================

// From here on the answer is about one short link: a redirect, or a page in its
// place (not found, expired, switched off, checking, a fault). None of them may
// be kept by a browser or listed by a search engine (#363).
g2ml_shortlinkNoStoreHeaders();

// Look the short code up for this domain.
$result = resolveShortCode($requestDomain, $shortCode);

// Pick out the parts of the answer that are used below.
$destination = $result['destination'];
$status      = $result['status'];
$orgHandle   = $result['orgHandle'];

// 🛡️ A link staff have switched off (#325) never sends the visitor anywhere,
// not even to a fallback address its owner may have chosen.
if ($status === 'staff_disabled')
{
    $destination = null;
}

// ============================================================================
// ❌ Handle SP Error (database failure)
// ============================================================================

// The lookup itself failed (a database fault): log it when logging is on, and answer 503.
if ($status === 'error')
{
    if ($shouldLog)
    {
        logActivity('redirect', 'error', 503, [
            'shortCode' => $shortCode,
            'logData'   => ['reason' => 'SP call failed'],
        ]);
    }

    // 503 with Retry-After (#290) tells browsers, search engines and link
    // checkers that the fault is temporary and the link has not gone. A 500
    // says nothing about trying again.
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, private');

    // The words for the 503 answer, then show the page and stop.
    $errorTitle   = g2ml_shortlinkText('shortlink.unavailable_title', 'Service Temporarily Unavailable');
    $errorMessage = g2ml_shortlinkText('shortlink.unavailable_message', 'We cannot look up this link just now. Please try again in a few minutes.');
    require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
    exit;
}

// ============================================================================
// ✅ Step 9: Handle Successful Resolution
// ============================================================================

if ($status === 'success' && $destination !== null && $destination !== '')
{
    // 🔎 The link check (#308). It always runs and always logs a failure.
    // The visitor is refused only when redirect.enforce_destination_check is
    // on (it is off by default). With it off, nothing below changes.
    // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — g2ml_followTimeDestinationCheck()
    // A fault in the check must never break a redirect: on any error the
    // link is treated as passing.
    $destinationCheck = ['problem' => '', 'refuse' => false];

    try
    {
        $destinationCheck = g2ml_followTimeDestinationCheck(
            $destination,
            g2ml_destinationCheckIsOn(getSetting('redirect.enforce_destination_check', '0'))
        );
    }
    catch (\Throwable $checkError)
    {
        // The reason only. The address may hold a token.
        g2ml_serverLog('[Go2My.Link] WARNING: the link check failed to run (' . get_class($checkError) . ').');
    }

    if ($destinationCheck['problem'] !== '')
    {
        // The short code (percent-encoded) and the reason only.
        g2ml_serverLog(g2ml_destinationCheckLogLine($shortCode, $destinationCheck['problem']));
    }

    if ($destinationCheck['refuse'])
    {
        // Not a click: analytics count only logStatus = 'success'.
        if ($shouldLog)
        {
            logActivity('redirect', 'destination_refused', 404, [
                'orgHandle' => $orgHandle,
                'shortCode' => rawurlencode($shortCode),
                'logData'   => ['reason' => $destinationCheck['problem']],
            ]);
        }

        // Answer 404, because the destination was refused.
        http_response_code(404);

        // Use the translated words when the translation function is loaded, otherwise plain English.
        if (function_exists('__'))
        {
            $errorTitle   = __('redirect.destination_refused_title');
            $errorMessage = __('redirect.destination_refused_message');
        }
        else
        {
            $errorTitle   = 'Link Cannot Be Opened';
            $errorMessage = 'This short link\'s destination address is not valid, so we cannot send you there.';
        }

        // Show the not-found page and stop.
        require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
        exit;
    }

    // 🔍 Optional: Validate destination URL accessibility
    // Gated behind setting — OFF by default for performance
    // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — validateDestination()
    $shouldValidate = getSetting('redirect.validate_destination', false);

    // When the setting is on, check the destination before sending the visitor there.
    if ($shouldValidate)
    {
        $validation = validateDestination($destination);

        // A destination that failed the check is logged when logging is on, and the checking page is shown instead of a redirect.
        if (!$validation['valid'])
        {
            if ($shouldLog)
            {
                logActivity('redirect', 'validation_failed', 503, [
                    'orgHandle'      => $orgHandle,
                    'shortCode'      => $shortCode,
                    'destinationURL' => $destination,
                    'logData'        => [
                        'validationError' => $validation['error'],
                        'statusCode'      => $validation['statusCode'],
                    ],
                ]);
            }

            // Show the validation page with countdown to fallback
            require __DIR__ . DIRECTORY_SEPARATOR . 'validating.php';
            exit;
        }
    }

    // 📊 Log the successful redirect
    $redirectCode = (int) getSetting('redirect.default_code', 302);

    // True only once a detailed row for this click has been written.
    $clickWasLogged = false;

    if ($shouldLog)
    {
        // ====================================================================
        // 🔗 CueRCode scan attribution (#145) — only computed when we are
        // actually going to log (never wastes a DB round trip when DNT/GPC or
        // the analytics.log_activity switch has logging off).
        //
        // qrCodeExternalID is NEVER taken from the query string — it is
        // looked up from the STORED short URL row for the code that was
        // actually requested (scoped to the resolved org), so a visitor can
        // never forge attribution to an arbitrary QR id by guessing a
        // qrCodeExternalID in the URL. This adds one indexed lookup
        // (UQ_shortcode_org) ONLY on the scan-tagged path — a normal redirect
        // (no matching scan-source param) never reaches it.
        //
        // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — g2ml_resolveScanSource()
        // ====================================================================
        $scanSource = g2ml_resolveScanSource(
            (string) getSetting('cuercode.scan_source_param', 'src'),
            (string) getSetting('cuercode.scan_source_value', 'qr'),
            $_GET
        );

        // No QR code is known until the stored row says otherwise.
        $qrCodeExternalIDForLog = null;

        // Only a visit tagged as a scan needs the stored QR code looked up.
        if ($scanSource !== null)
        {
            $qrLinkRow = dbSelectOne(
                "SELECT qrCodeExternalID FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? LIMIT 1",
                'ss',
                [$shortCode, $orgHandle]
            );

            // Keep the QR code number only when there is a row for the link that has one (no row or a database failure leaves it empty).
            if ($qrLinkRow !== null && $qrLinkRow !== false && $qrLinkRow['qrCodeExternalID'] !== null)
            {
                $qrCodeExternalIDForLog = (int) $qrLinkRow['qrCodeExternalID'];
            }
        }

        // ====================================================================
        // 📥 Tracking-param capture (#92) — OFF by default
        // (analytics.capture_tracking_params). Only computed when we are
        // actually going to log, exactly like scanSource above. Extraction is
        // a pure in-memory whitelist check ($_GET only) — no additional
        // database round trip either way, so this adds negligible CPU and
        // ZERO extra queries to the hot path even when the setting is on.
        // When the setting is off (default), this block is skipped entirely
        // and $logDataForRedirect stays null, so the INSERT below is
        // byte-for-byte identical to before this feature existed.
        //
        // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — g2ml_extractTrackingParams()
        // ====================================================================
        $logDataForRedirect = null;

        // Read the setting that switches tracking-parameter capture on or off.
        $shouldCaptureTrackingParams = getSetting('analytics.capture_tracking_params', false);

        // When the setting is on, collect the tracking parameters found in the address.
        if ($shouldCaptureTrackingParams)
        {
            $capturedTrackingParams = g2ml_extractTrackingParams($_GET);

            // Keep them only when at least one was found.
            if (count($capturedTrackingParams) > 0)
            {
                $logDataForRedirect = ['trackingParams' => $capturedTrackingParams];
            }
        }

        // ====================================================================
        // 🌍 IP geolocation (#43) — OFF by default (analytics.geolocation_enabled)
        // AND a total no-op unless the configured .mmdb database file is also
        // present — g2ml_geolocationAvailable() (web/_functions/geolocation.php)
        // is the ONLY check made here: one cached getSetting() boolean plus one
        // is_file()/is_readable() call. Computed here, only inside the
        // $shouldLog branch, exactly like scanSource/logData above — a request
        // that is not going to be logged at all (DNT/GPC, or
        // analytics.log_activity off) never triggers a geolocation lookup
        // either, so this adds NO new tracking surface beyond what was already
        // being logged. When the setting is off or the database is absent,
        // these three values stay null and the INSERT below is byte-for-byte
        // identical to before this feature existed.
        //
        // 📖 Reference: web/_functions/geolocation.php — g2ml_geolocateIP()
        // ====================================================================
        $geoCountryCode = null;
        $geoRegionCode  = null;
        $geoCityName    = null;

        // Look up the location only when the feature is on and a location database is present.
        if (function_exists('g2ml_geolocationAvailable') && g2ml_geolocationAvailable())
        {
            $geoResult      = g2ml_geolocateIP(g2ml_getClientIP());
            $geoCountryCode = $geoResult['countryCode'];
            $geoRegionCode  = $geoResult['regionCode'];
            $geoCityName    = $geoResult['cityName'];
        }

        // Write the detailed row for this click; the result is true when the call went through, which does not always mean a row was written (logging may be off, the visitor may have asked not to be tracked, or the record may be capped).
        $clickWasLogged = logActivity('redirect', 'success', $redirectCode, [
            'orgHandle'        => $orgHandle,
            'shortCode'        => $shortCode,
            'destinationURL'   => $destination,
            'scanSource'       => $scanSource,
            'qrCodeExternalID' => $qrCodeExternalIDForLog,
            'logData'          => $logDataForRedirect,
            'countryCode'      => $geoCountryCode,
            'regionCode'       => $geoRegionCode,
            'cityName'         => $geoCityName,
        ]);
    }

    // ========================================================================
    // 🗓️ The day's total for a click that left no detailed row (#256, D-044)
    // ========================================================================
    // The visitor asked not to be tracked, logging is off, or the row could
    // not be written. One is added to this link's count for today (UTC) and
    // nothing else is stored: no IP address, location, browser, device or
    // referring page, and nothing is looked up (#243 decision 30). Without
    // this, counts over a period (the plan's statistics window) would miss
    // the click. One indexed statement; a failure is logged inside the
    // function and never stops the redirect.
    // 📖 Reference: web/_functions/analytics.php — g2ml_analyticsCountUnloggedClick()
    // ========================================================================
    if ($clickWasLogged !== true && function_exists('g2ml_analyticsCountUnloggedClick'))
    {
        g2ml_analyticsCountUnloggedClick($orgHandle, $shortCode);
    }

    // 📈 Update click count and last click timestamp (fire-and-forget)
    // This is aggregate data (not PII) so it runs even when DNT is set.
    // A click is not an edit, so the link's "last updated" time is kept as it
    // was; the old data move relies on that (D-144).
    dbUpdate(
        "UPDATE tblShortURLs
         SET clickCount = clickCount + 1,
             lastClickAt = NOW(),
             `updatedAt` = `updatedAt`
         WHERE shortCode = ?
           AND orgHandle = ?",
        'ss',
        [$shortCode, $orgHandle]
    );

    // ========================================================================
    // 🔗 UTM forwarding (#92) — OFF by default (redirect.forward_utm_params).
    // Computed here, just before emitting the Location header, so the
    // destination logged above and validated earlier (if
    // redirect.validate_destination is on) is always the RAW stored
    // destination — only the actual outbound redirect target is decorated.
    // When the setting is off (default), or the link has no configured UTM
    // values at all, $destinationForRedirect is set to $destination
    // unchanged, so the emitted Location header is byte-for-byte identical
    // to before this feature existed.
    //
    // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — g2ml_appendUtmToDestination()
    // ========================================================================
    $destinationForRedirect = $destination;

    // Read the setting that switches UTM forwarding on or off.
    $shouldForwardUtm = getSetting('redirect.forward_utm_params', false);

    // When the setting is on, check whether the link has any UTM values to add.
    if ($shouldForwardUtm)
    {
        $linkUtm = [
            'utmSource'   => $result['utmSource'],
            'utmMedium'   => $result['utmMedium'],
            'utmCampaign' => $result['utmCampaign'],
            'utmTerm'     => $result['utmTerm'],
            'utmContent'  => $result['utmContent'],
        ];

        // Assume the link has no UTM values until one is found.
        $linkHasAnyUtmValue = false;

        // Look for a UTM value that is set and not empty.
        foreach ($linkUtm as $linkUtmValue)
        {
            if ($linkUtmValue !== null && $linkUtmValue !== '')
            {
                $linkHasAnyUtmValue = true;
                break;
            }
        }

        // Add the link's UTM values to the address only when it has at least one.
        if ($linkHasAnyUtmValue)
        {
            $destinationForRedirect = g2ml_appendUtmToDestination($destination, $linkUtm);
        }
    }

    // 🚀 Issue the redirect
    buildRedirectResponse($destinationForRedirect, $redirectCode);
    // buildRedirectResponse calls exit — execution stops here
}

// ============================================================================
// ❌ Step 10: Handle Error States
// ============================================================================

// Determine HTTP status code and error messaging.
// 404 = there is nothing to go to; 410 = there was, and it has been ended.
switch ($status)
{
    case 'not_found':
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.not_found_title', 'Link Not Found');
        $errorMessage = g2ml_shortlinkText('shortlink.not_found_message', 'This short link does not exist, or it has been removed. Check that the address was typed correctly.');
        break;

    case 'inactive':
    case 'staff_disabled':
        http_response_code(410);
        // A link its owner or Go2My.Link staff switched off (#325). A staff
        // block keeps the wording that does not say who did it.
        $errorTitle = g2ml_shortlinkText('shortlink.inactive_title', 'Link Switched Off');

        // Choose the message: the plain one when the owner switched the link off, the translated one for a staff block, and English when the translation function is not loaded.
        if ($status !== 'staff_disabled')
        {
            $errorMessage = g2ml_shortlinkText('shortlink.inactive_message', 'This short link has been switched off, so it no longer goes anywhere.');
        }
        elseif (function_exists('__'))
        {
            $errorMessage = __('redirect.link_disabled_message');
        }
        else
        {
            $errorMessage = 'This short link has been disabled.';
        }
        break;

    // A link whose start date has not come yet: 404, with its own words.
    case 'not_yet_active':
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.not_yet_active_title', 'Link Not Yet Active');
        $errorMessage = g2ml_shortlinkText('shortlink.not_yet_active_message', 'This short link is not active yet. Please try again later.');
        break;

    // A link past its end date: 410, with its own words.
    case 'expired':
        http_response_code(410);
        $errorTitle   = g2ml_shortlinkText('shortlink.expired_title', 'Link Expired');
        $errorMessage = g2ml_shortlinkText('shortlink.expired_message', 'This short link has expired and is no longer available.');
        break;

    case 'max_hops_exceeded':
        // The link is set up wrongly (it points at other short links too many
        // times), so there is nothing to go to. 404, not 500: our server is
        // working, and a 500 would send people looking for a fault in it.
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.max_hops_title', 'Link Cannot Be Followed');
        $errorMessage = g2ml_shortlinkText('shortlink.max_hops_message', 'This short link points to other short links too many times, so we cannot work out where it should go. Its owner needs to correct it.');
        break;

    // A link with no destination address set: 404, with its own words.
    case 'no_destination':
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.no_destination_title', 'Link Not Configured');
        $errorMessage = g2ml_shortlinkText('shortlink.no_destination_message', 'This short link has no destination address set.');
        break;

    case 'domain_not_configured':
        // 🔒 #91 — a custom short domain that has NOT passed DNS-TXT ownership
        // verification (or has since failed re-verification). orgHandle is
        // always null for this status — sp_lookupShortURL deliberately never
        // fell back to '[default]' here, so this branded message is the only
        // response a caller of this Host can ever see; no short-code lookup
        // in any org's namespace happened at all.
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.domain_not_configured_title', 'Domain Not Configured');
        $errorMessage = g2ml_shortlinkText('shortlink.domain_not_configured_message', 'This domain is not yet verified for use with Go2My.Link. If you own the domain, finish the DNS verification from your dashboard.');

        // A web address removed with its organisation when its only member
        // was erased (#247, owner decision D-039) is kept only as a blocked
        // entry: it answers like a link that does not exist, and never says
        // anything about verifying it.
        $blockedDomain = dbSelectOne(
            "SELECT `blockedAt` FROM `tblOrgShortDomains` WHERE `shortDomain` = ? LIMIT 1",
            's',
            [$requestDomain]
        );

        // A blocked address answers like a link that does not exist.
        if (is_array($blockedDomain) && $blockedDomain['blockedAt'] !== null)
        {
            $errorTitle   = g2ml_shortlinkText('shortlink.not_found_title', 'Link Not Found');
            $errorMessage = g2ml_shortlinkText('shortlink.not_found_message', 'This short link does not exist, or it has been removed. Check that the address was typed correctly.');
        }
        break;

    // Any other status answers like a link that does not exist.
    default:
        http_response_code(404);
        $errorTitle   = g2ml_shortlinkText('shortlink.not_found_title', 'Link Not Found');
        $errorMessage = g2ml_shortlinkText('shortlink.not_found_message', 'This short link does not exist, or it has been removed. Check that the address was typed correctly.');
        break;
}

// A link can be switched back on, or start tomorrow, so no browser or proxy
// may keep this answer (404 and 410 answers can otherwise be cached).
header('Cache-Control: no-store, private');

// Log the error
if ($shouldLog)
{
    $httpCode = http_response_code();
    logActivity('redirect', $status, $httpCode, [
        'orgHandle' => $orgHandle,
        'shortCode' => $shortCode,
        'logData'   => ['spStatus' => $status],
    ]);
}

// If the SP returned a fallback destination, redirect to it. It is only ever
// an address an organisation set for itself: the default organisation has none
// unless an owner chose one (#290, seed 002 and migration 048).
if ($destination !== null && $destination !== '')
{
    buildRedirectResponse($destination, 302);
    // buildRedirectResponse calls exit
}

// ============================================================================
// 📄 Custom-domain LinksPage fallback (#46) — "path does not resolve to a
// short code" branch. Scoped STRICTLY to status === 'not_found' (the short
// code genuinely does not exist in this org's namespace) — every OTHER
// error status (inactive, expired, not_yet_active, no_destination,
// max_hops_exceeded, domain_not_configured) keeps its EXISTING, distinct
// behaviour completely untouched. domain_not_configured in particular can
// never reach this: g2ml_renderCustomDomainLinksPageFallback() performs its
// OWN independent verified+active check against tblOrgShortDomains, so an
// unverified domain claim can never surface a LinksPage this way either.
//
// 🔒 HOT-PATH RULE: this is already inside the error-handling branch — the
// successful-redirect path (Step 9 above) returns/exits long before this
// code is ever reached, so it adds no overhead there.
// 📖 Reference: web/G2My.Link/_functions/linkspage_fallback.php
// ============================================================================
if ($status === 'not_found')
{
    require_once $componentFunctionsDir . DIRECTORY_SEPARATOR . 'linkspage_fallback.php';

    // Show this domain's LinksPage when it has one; if it did, stop here.
    if (g2ml_renderCustomDomainLinksPageFallback($requestDomain))
    {
        exit;
    }
}

// Show the appropriate branded error page
// Variables $errorTitle, $errorMessage, $orgHandle, $status are available
// to the included error page templates
switch ($status)
{
    case 'expired':
    case 'not_yet_active':
        require __DIR__ . DIRECTORY_SEPARATOR . 'expired.php';
        break;

    // Every other status shows the not-found page.
    default:
        require __DIR__ . DIRECTORY_SEPARATOR . '404.php';
        break;
}
exit;
