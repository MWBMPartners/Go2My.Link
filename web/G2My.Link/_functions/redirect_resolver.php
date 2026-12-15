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
 * 🔀 Go2My.Link — Redirect Resolver (Component B)
 * ============================================================================
 *
 * Core redirect resolution logic for the shortlink engine. Wraps the
 * sp_lookupShortURL stored procedure and provides destination validation
 * and redirect response building.
 *
 * Functions:
 *   - resolveShortCode()               — Resolve a short code to its destination
 *   - g2ml_resolveScanSource()         — Detect a CueRCode QR-scan marker (#145)
 *   - g2ml_appendUtmToDestination()    — Forward the link's UTM params onto the destination (#92)
 *   - g2ml_extractTrackingParams()     — Whitelist-extract tracking params from the incoming request (#92)
 *   - g2ml_buildPinnedDestinationUrl() — Rebuild a URL against a resolved IP
 *   - validateDestination()           — HTTP HEAD check for destination URL
 *   - buildRedirectResponse()         — Issue the HTTP redirect and exit
 *
 * Dependencies: db_query.php, settings.php (loaded via page_init.php)
 *
 * @package    Go2My.Link
 * @subpackage ComponentB
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.5.0
 * @since      Phase 3 (UTM capture/forward added v1.1.0 / #92)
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

// Removes secrets in web addresses before they reach the error log (#323)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Cuts captured tracking values without splitting a character (#331)
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'text_fit.php';

// ============================================================================
// 🔀 resolveShortCode — Resolve a short code to its destination URL
// ============================================================================
// Wraps the sp_lookupShortURL stored procedure which handles:
//   - Domain-to-org mapping
//   - Alias chain resolution (max 3 hops)
//   - Date range validation (startDate / endDate)
//   - Active status check (isActive flag)
//   - Fallback URL provision
//
// 📖 Reference: web/_sql/procedures/sp_lookupShortURL.sql
// 📖 Reference: https://www.php.net/manual/en/mysqli.quickstart.stored-procedures.php
//
// @param  string $domain  The requesting domain (e.g., 'g2my.link', 'camsda.link')
// @param  string $code    The short code to resolve (e.g., 'abc123')
// @return array           ['destination' => ?string, 'status' => string, 'orgHandle' => ?string,
//                          'utmSource' => ?string, 'utmMedium' => ?string, 'utmCampaign' => ?string,
//                          'utmTerm' => ?string, 'utmContent' => ?string]
//                         Status values: success, not_found, inactive, expired,
//                         not_yet_active, no_destination, max_hops_exceeded,
//                         domain_not_configured, staff_disabled (#325), error
//
//                         domain_not_configured (#91): the requesting Host has
//                         been claimed as an org's custom short domain but has
//                         NOT passed DNS-TXT ownership verification yet (or has
//                         since failed re-verification). orgHandle is always
//                         null in this case — the caller must NOT treat it as
//                         '[default]' or resolve anything, only show a branded
//                         "domain not configured" page.
//
//                         utmSource/utmMedium/utmCampaign/utmTerm/utmContent
//                         (#92): the link's OWN configured tblShortURLs.utm*
//                         columns (never visitor-supplied). Only ever non-null
//                         when status === 'success' — every other status
//                         returns all five as null. The caller decides whether
//                         to actually forward them onto the destination (see
//                         g2ml_appendUtmToDestination() below), gated by the
//                         redirect.forward_utm_params setting; this function
//                         always returns whatever the stored link has.
// ============================================================================
/**
 * Resolve a short code to its destination by calling the lookup procedure.
 *
 * Returns the procedure's answer in a fixed shape. When the procedure call
 * fails the status is 'error' and every other value is null. The full list of
 * status values and the meaning of each field is in the comment block above.
 *
 * @param  string $domain  The requesting domain.
 * @param  string $code    The short code to resolve.
 * @return array           destination, status, orgHandle and the five utm values.
 */
function resolveShortCode(string $domain, string $code): array
{
    // Call the stored procedure via the framework's dbCallProcedure wrapper
    // 📖 Reference: web/_functions/db_query.php — dbCallProcedure()
    $result = dbCallProcedure(
        'sp_lookupShortURL',
        [$domain, $code],
        'ss',
        [
            '@outputDestination',
            '@outputStatus',
            '@outputOrgHandle',
            '@outputUtmSource',
            '@outputUtmMedium',
            '@outputUtmCampaign',
            '@outputUtmTerm',
            '@outputUtmContent',
        ]
    );

    // Handle SP call failure (database error, connection issue, etc.)
    if ($result === false)
    {
        // Log the failure, with the code's secrets removed.
        g2ml_serverLog(
            '[Go2My.Link] ERROR: sp_lookupShortURL call failed'
            . ' — domain: ' . $domain
            . ', code: ' . g2ml_redactLogURL($code)
        );

        // Report an error status and no values.
        return [
            'destination' => null,
            'status'      => 'error',
            'orgHandle'   => null,
            'utmSource'   => null,
            'utmMedium'   => null,
            'utmCampaign' => null,
            'utmTerm'     => null,
            'utmContent'  => null,
        ];
    }

    // Extract and return the SP output parameters
    if (isset($result['@outputDestination'])) // The procedure gave a destination.
    {
        $outputDestination = $result['@outputDestination']; // Use it.
    }
    else // No destination.
    {
        $outputDestination = null; // None.
    }
    if (isset($result['@outputStatus'])) // The procedure gave a status.
    {
        $outputStatus = $result['@outputStatus']; // Use it.
    }
    else // No status.
    {
        $outputStatus = 'not_found'; // Treat the code as not found.
    }
    if (isset($result['@outputOrgHandle'])) // The procedure gave an organisation.
    {
        $outputOrgHandle = $result['@outputOrgHandle']; // Use it.
    }
    else // No organisation.
    {
        $outputOrgHandle = null; // None.
    }
    if (isset($result['@outputUtmSource'])) // The link has a utm source.
    {
        $outputUtmSource = $result['@outputUtmSource']; // Use it.
    }
    else // No utm source.
    {
        $outputUtmSource = null; // None.
    }
    if (isset($result['@outputUtmMedium'])) // The link has a utm medium.
    {
        $outputUtmMedium = $result['@outputUtmMedium']; // Use it.
    }
    else // No utm medium.
    {
        $outputUtmMedium = null; // None.
    }
    if (isset($result['@outputUtmCampaign'])) // The link has a utm campaign.
    {
        $outputUtmCampaign = $result['@outputUtmCampaign']; // Use it.
    }
    else // No utm campaign.
    {
        $outputUtmCampaign = null; // None.
    }
    if (isset($result['@outputUtmTerm'])) // The link has a utm term.
    {
        $outputUtmTerm = $result['@outputUtmTerm']; // Use it.
    }
    else // No utm term.
    {
        $outputUtmTerm = null; // None.
    }
    if (isset($result['@outputUtmContent'])) // The link has a utm content value.
    {
        $outputUtmContent = $result['@outputUtmContent']; // Use it.
    }
    else // No utm content value.
    {
        $outputUtmContent = null; // None.
    }

    // The answer in the fixed shape callers expect.
    return [
        'destination' => $outputDestination,
        'status'      => $outputStatus,
        'orgHandle'   => $outputOrgHandle,
        'utmSource'   => $outputUtmSource,
        'utmMedium'   => $outputUtmMedium,
        'utmCampaign' => $outputUtmCampaign,
        'utmTerm'     => $outputUtmTerm,
        'utmContent'  => $outputUtmContent,
    ];
}

// ============================================================================
// 🔗 g2ml_resolveScanSource — Detect a CueRCode QR-scan marker (#145)
// ============================================================================
// Pure function — no database access, no state — so it stays unit-testable
// without a database connection. Deliberately separate from the
// qrCodeExternalID lookup (which DOES need the database): the caller only
// pays for that lookup when this function actually reports a scan.
//
// SECURITY (#145): the scan-source query-string parameter is UNTRUSTED input.
// This function never returns the raw query-string value — once it matches
// the operator-configured expected value, it returns THAT configured value
// (capped to the tblActivityLog.scanSource VARCHAR(50) column width), never
// anything an attacker supplied. A mismatch (or either setting being blank)
// returns null, so a normal redirect is unaffected.
//
// 📖 Reference: web/_sql/seeds/013_cuercode_settings.sql — cuercode.scan_source_param / cuercode.scan_source_value
// 📖 Reference: web/_functions/activity_logger.php — logActivity() scanSource column (VARCHAR(50))
//
// @param  string $scanSourceParam          getSetting('cuercode.scan_source_param'), e.g. 'src'.
// @param  string $scanSourceExpectedValue  getSetting('cuercode.scan_source_value'), e.g. 'qr'.
// @param  array  $queryParams              Typically $_GET.
// @return string|null                      The scan-source value to log, or null when this
//                                          request is not a marked QR scan.
// ============================================================================
/**
 * Say whether a request is a marked QR scan, and give the value to log.
 *
 * Returns the configured expected value (never the visitor's own text), cut to
 * 50 bytes, or null when either setting is blank or the request does not match.
 *
 * @param  string $scanSourceParam          The query-string name to look for.
 * @param  string $scanSourceExpectedValue  The value that marks a scan.
 * @param  array  $queryParams              Typically $_GET.
 * @return string|null                      The value to log, or null.
 */
function g2ml_resolveScanSource(string $scanSourceParam, string $scanSourceExpectedValue, array $queryParams): ?string
{
    // Either setting blank means scan detection is off.
    if ($scanSourceParam === '' || $scanSourceExpectedValue === '')
    {
        return null;
    }

    // The marker must be present and a plain string (not an array).
    if (!isset($queryParams[$scanSourceParam]) || !is_string($queryParams[$scanSourceParam]))
    {
        return null;
    }

    // The visitor's value must match the expected value exactly.
    if ($queryParams[$scanSourceParam] !== $scanSourceExpectedValue)
    {
        return null;
    }

    // Log the configured value, not the visitor's text.
    $scanSource = $scanSourceExpectedValue;

    // The log column holds 50 bytes, so cut a longer value to fit.
    if (strlen($scanSource) > 50)
    {
        $scanSource = substr($scanSource, 0, 50);
    }

    // The value to log.
    return $scanSource;
}

// ============================================================================
// 🔗 g2ml_appendUtmToDestination — Forward the link's UTM params onto the
//    destination URL (#92)
// ============================================================================
// Pure function — no database access, no state — so it stays unit-testable
// without a database connection. Appends the link owner's OWN configured
// tblShortURLs.utm* values (NEVER visitor-supplied query-string data — that is
// g2ml_extractTrackingParams()'s job, and it is a completely separate,
// untrusted data path) onto the destination URL's query string.
//
// OVERRIDE SEMANTICS: if the destination already has a same-named query
// parameter (e.g. the owner's destination URL itself contains
// "?utm_source=direct"), the LINK's configured value wins and replaces it.
// This is deliberate — the link owner configured this value on this specific
// short link on purpose, so it is treated as the more specific, more recent
// intent versus whatever happens to already be baked into the destination.
//
// Every other part of the destination (scheme, user/pass, host, port, path,
// fragment) is preserved byte-for-byte from the original — only the query
// string is rebuilt. http_build_query() is used (never string concatenation)
// so every appended value is correctly percent-encoded, which also means a
// value that somehow contained CR/LF or other control characters can never
// break out of the query string or inject additional header lines into the
// eventual `Location:` response.
//
// 📖 Reference: https://www.php.net/manual/en/function.parse-url.php
// 📖 Reference: https://www.php.net/manual/en/function.http-build-query.php
// 📖 Reference: https://www.php.net/manual/en/function.parse-str.php
//
// @param  string $destinationURL  The link's stored destination URL.
// @param  array  $linkUtm         Map with the (possibly absent/empty) keys
//                                 'utmSource', 'utmMedium', 'utmCampaign',
//                                 'utmTerm', 'utmContent' — the SAME shape
//                                 resolveShortCode() returns.
// @return string                  The destination URL with the link's non-empty
//                                 UTM values appended/overridden onto its query
//                                 string. Returns $destinationURL UNCHANGED
//                                 (byte-for-byte) when it cannot be safely
//                                 parsed, or when $linkUtm has no non-empty
//                                 values to apply.
// ============================================================================
/**
 * Add the link's own utm values to its destination address.
 *
 * A same-named value already in the destination is replaced. The address is
 * returned unchanged when it cannot be parsed, has no scheme or host, or the
 * link has no non-empty utm values.
 *
 * @param  string $destinationURL  The link's stored destination.
 * @param  array  $linkUtm         The utmSource, utmMedium, utmCampaign, utmTerm and utmContent values.
 * @return string                  The destination, with the utm values applied when there are any.
 */
function g2ml_appendUtmToDestination(string $destinationURL, array $linkUtm): string
{
    // Split the destination into its parts.
    $urlParts = parse_url($destinationURL);

    // An unparseable destination, or one missing a scheme/host, is left
    // completely untouched rather than risk emitting a corrupted redirect
    // target — this mirrors the defensive posture already used by
    // g2ml_buildPinnedDestinationUrl() below.
    // (parse_url() only ever returns array|false, so once false is
    // eliminated the remaining value is guaranteed to be an array —
    // no separate is_array() check is needed.)
    if ($urlParts === false)
    {
        return $destinationURL;
    }

    // Without a scheme and a host the address is not safe to rebuild.
    if (!isset($urlParts['scheme']) || !isset($urlParts['host']))
    {
        return $destinationURL;
    }

    // Map the tblShortURLs column names (as returned by resolveShortCode())
    // onto the query-string parameter names marketers actually expect.
    $utmColumnToQueryParam = [
        'utmSource'   => 'utm_source',
        'utmMedium'   => 'utm_medium',
        'utmCampaign' => 'utm_campaign',
        'utmTerm'     => 'utm_term',
        'utmContent'  => 'utm_content',
    ];

    // The values that will be added, filled in by the loop below.
    $utmValuesToApply = [];

    // Look at each of the five utm values.
    foreach ($utmColumnToQueryParam as $linkColumnName => $queryParamName)
    {
        // Skip a value the link does not have.
        if (!isset($linkUtm[$linkColumnName]))
        {
            continue;
        }

        // The link's value for this column.
        $linkColumnValue = $linkUtm[$linkColumnName];

        // Skip anything that is not text.
        if (!is_string($linkColumnValue))
        {
            continue;
        }

        // Skip an empty value.
        if ($linkColumnValue === '')
        {
            continue;
        }

        // Keep the value under the name marketers expect.
        $utmValuesToApply[$queryParamName] = $linkColumnValue;
    }

    // Nothing configured on this link — return the destination untouched.
    if (count($utmValuesToApply) === 0)
    {
        return $destinationURL;
    }

    // The destination's own query values, filled in by parse_str() below.
    $existingQueryParams = [];

    // Read the destination's existing query string, when it has one.
    if (isset($urlParts['query']) && $urlParts['query'] !== '')
    {
        parse_str($urlParts['query'], $existingQueryParams);
    }

    // The link's configured value deliberately overrides a same-named
    // parameter already present on the destination (see the override
    // semantics note in the function header above).
    $mergedQueryParams = array_merge($existingQueryParams, $utmValuesToApply);

    // Build the new query string with proper percent-encoding.
    $rebuiltQuery = http_build_query($mergedQueryParams, '', '&', PHP_QUERY_RFC3986);

    // Start the rebuilt address with its scheme.
    $rebuiltUrl = $urlParts['scheme'] . '://';

    // Keep a user name (and password) when the original had one.
    if (isset($urlParts['user']))
    {
        // The user name.
        $rebuiltUrl = $rebuiltUrl . $urlParts['user'];

        // The password, when there is one.
        if (isset($urlParts['pass']))
        {
            $rebuiltUrl = $rebuiltUrl . ':' . $urlParts['pass'];
        }

        // Close the sign-in part.
        $rebuiltUrl = $rebuiltUrl . '@';
    }

    // The host.
    $rebuiltUrl = $rebuiltUrl . $urlParts['host'];

    // Keep the port when the original had one.
    if (isset($urlParts['port']))
    {
        $rebuiltUrl = $rebuiltUrl . ':' . $urlParts['port'];
    }

    // Keep the path when the original had one.
    if (isset($urlParts['path']))
    {
        $rebuiltUrl = $rebuiltUrl . $urlParts['path'];
    }

    // Add the new query string when it is not empty.
    if ($rebuiltQuery !== '')
    {
        $rebuiltUrl = $rebuiltUrl . '?' . $rebuiltQuery;
    }

    // Keep the fragment when the original had one.
    if (isset($urlParts['fragment']))
    {
        $rebuiltUrl = $rebuiltUrl . '#' . $urlParts['fragment'];
    }

    // The destination with the link's utm values applied.
    return $rebuiltUrl;
}

// ============================================================================
// 📥 g2ml_extractTrackingParams — Whitelist-extract tracking params from the
//    INCOMING visit query string (#92)
// ============================================================================
// Pure function — no database access, no state, no rendering — so it stays
// unit-testable without a database connection. The input ($_GET at the
// caller) is UNTRUSTED visitor-controlled data, so this function is
// deliberately conservative:
//
//   - Only a fixed WHITELIST of tracking-related keys is ever inspected —
//     every other query-string parameter is silently ignored, regardless of
//     name or value.
//   - Only scalar (string/int/float/bool) values are accepted; an
//     array-style parameter (e.g. "utm_source[]=x") is ignored rather than
//     coerced, so a crafted request can never smuggle an array into the
//     eventual json_encode() call in logActivity().
//   - Each accepted value is cast to a string, has any bytes that are not
//     valid UTF-8 replaced, and is cut to at most $maxValueLength BYTES
//     without splitting a character (so a value in non-English letters keeps
//     fewer than 255 characters).
//   - The combined size of all captured values, also in bytes, is capped to
//     $maxTotalLength; once adding a further value would exceed that cap, it
//     and the remaining whitelisted keys are dropped rather than cut again.
//
// The caller is responsible for storing the result ONLY (e.g. inside
// logActivity()'s logData JSON column) — this function performs no escaping
// for HTML/attribute contexts, because it never renders anything itself; the
// analytics dashboard that later displays this data is responsible for
// escaping on output.
//
// 📖 Reference: web/_functions/activity_logger.php — logActivity() 'logData' context key
//
// @param  array $queryParams  Typically $_GET.
// @return array               Associative array of whitelisted key => capped
//                             string value. Empty when nothing whitelisted is
//                             present (a normal redirect with no tracking
//                             params at all).
// ============================================================================
/**
 * Pick the allowed tracking values out of a visit's query string.
 *
 * Only a fixed list of names is read. Each value is cut to 255 bytes. The values
 * together may not pass 2000 bytes: the value that would cross the limit, and
 * every name after it, is dropped whole.
 *
 * @param  array $queryParams  Typically $_GET.
 * @return array               Allowed name => capped text value.
 */
function g2ml_extractTrackingParams(array $queryParams): array
{
    // The only names this function will ever read.
    $allowedTrackingKeys = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'gclid',
        'fbclid',
        'msclkid',
    ];

    // The size limits, in bytes.
    $maxValueLength = 255;
    $maxTotalLength = 2000;

    // What has been kept so far, and its total size.
    $extractedParams     = [];
    $accumulatedLength   = 0;

    // Look at each allowed name in turn.
    foreach ($allowedTrackingKeys as $trackingKey)
    {
        // Skip a name the visit did not send.
        if (!isset($queryParams[$trackingKey]))
        {
            continue;
        }

        // The visitor's value, still untrusted.
        $rawValue = $queryParams[$trackingKey];

        // Reject non-scalar values (e.g. utm_source[]=x arrives as an array)
        // outright rather than coercing them — untrusted input must never
        // reach json_encode() as anything other than a plain capped string.
        if (!is_scalar($rawValue))
        {
            continue;
        }

        // Turn the value into text.
        $stringValue = (string) $rawValue;

        // Skip an empty value.
        if ($stringValue === '')
        {
            continue;
        }

        // Valid UTF-8, cut without splitting a character (#331)
        $stringValue = (string) g2ml_fitBytes($stringValue, $maxValueLength);

        // Stop accumulating once the total captured size would exceed the
        // cap. Remaining whitelisted keys (if any) are dropped rather than
        // further truncated, so every value that IS stored is left whole.
        if (($accumulatedLength + strlen($stringValue)) > $maxTotalLength)
        {
            break;
        }

        // Keep this value and add its size to the total.
        $extractedParams[$trackingKey] = $stringValue;
        $accumulatedLength              = $accumulatedLength + strlen($stringValue);
    }

    // Everything that was kept.
    return $extractedParams;
}

// ============================================================================
// 🔎 g2ml_destinationCheckIsOn / g2ml_followTimeDestinationCheck (#308, F1b)
// ============================================================================
// The link check that runs when a short link is followed. It uses the same
// check as link creation (g2ml_destinationProblem() in security.php).
//
// The setting redirect.enforce_destination_check is OFF by default. The
// check always runs and its result is always logged by the caller. The visitor
// is refused only when the setting is on. Both functions are pure, so tests
// can try both settings on every PHP version.
//
// This does not touch validateDestination() or any other safety check.
// ============================================================================

/**
 * Say whether a stored setting value means "on".
 *
 * Only true, 1 and '1' mean on. Anything else, including a missing setting,
 * means off. This is the same rule g2ml_privateDestinationsAllowed() uses.
 *
 * @param  mixed $value  The value read from the settings
 * @return bool          True when the setting is on
 */
function g2ml_destinationCheckIsOn(mixed $value): bool
{
    // Only true, 1 and '1' mean on.
    if ($value === true || $value === 1 || $value === '1')
    {
        return true;
    }

    // Anything else, including a missing setting, means off.
    return false;
}

/**
 * Build the warning line for a destination that fails the link check.
 *
 * The short code comes from the visitor's address, so it is percent-encoded:
 * the line can then never hold a control character or an escape sequence.
 * The address itself is never in the line.
 *
 * @param  string $shortCode  The short code as requested
 * @param  string $problem    The reason from the check
 * @return string             One log line
 */
function g2ml_destinationCheckLogLine(string $shortCode, string $problem): string
{
    return '[Go2My.Link] WARNING: short link ' . rawurlencode($shortCode)
        . ' has a destination that fails the link check (' . rawurlencode($problem) . ').';
}

/**
 * Run the link check on a destination that is about to be followed.
 *
 * The problem is a short reason (never the address) or an empty string when
 * the address passes. The visitor is refused only when the check failed and
 * the setting is on.
 *
 * @param  string $destination  The stored destination address
 * @param  bool   $enforce      True when the setting is on
 * @return array{problem: string, refuse: bool}
 */
function g2ml_followTimeDestinationCheck(string $destination, bool $enforce): array
{
    // No problem until the check says otherwise.
    $problem = '';

    // The check lives in security.php, which may not be loaded.
    if (function_exists('g2ml_destinationProblem'))
    {
        // Run the check; null means the address passed.
        $found = g2ml_destinationProblem($destination);

        // The check gave a reason, so keep it.
        if ($found !== null)
        {
            $problem = $found;
        }
    }

    // Refuse only when the setting is on and the check found a problem.
    $refuse = false;

    // The check failed and the setting is on.
    if ($enforce && $problem !== '')
    {
        $refuse = true;
    }

    // The reason (or empty text) and whether to refuse the visitor.
    return ['problem' => $problem, 'refuse' => $refuse];
}

// ============================================================================
// 🧷 g2ml_buildPinnedDestinationUrl — Rebuild a URL against a resolved IP
// ============================================================================
// Reconstructs a request URL with the host component replaced by an already
// resolved-and-validated IP address, keeping the original scheme, port,
// path, and query string. Used by validateDestination() to pin the outbound
// HEAD request to the exact address that was vetted, closing the
// DNS-rebinding TOCTOU window between the SSRF check and the fetch.
//
// @param  array  $urlParts  parse_url() output for the original destination URL
// @param  string $pinnedIp  The validated IP address to connect to
// @return string            The rebuilt URL, with $pinnedIp as its host
// ============================================================================
/**
 * Rebuild a destination address with a checked IP address as its host.
 *
 * Keeps the original scheme (http when none), port, path ('/' when none) and
 * query string. An IPv6 address is put in square brackets.
 *
 * @param  array  $urlParts  parse_url() output for the original destination.
 * @param  string $pinnedIp  The checked IP address to connect to.
 * @return string            The rebuilt address.
 */
function g2ml_buildPinnedDestinationUrl(array $urlParts, string $pinnedIp): string
{
    // Default to plain http when the original had no scheme.
    $scheme = 'http';

    // Use the original scheme in lower case when there was one.
    if (isset($urlParts['scheme']))
    {
        $scheme = strtolower($urlParts['scheme']);
    }

    // Bracket an IPv6 literal so it is a valid URL host component.
    $hostComponent = $pinnedIp;

    // An address with a colon is IPv6 and needs the brackets.
    if (strpos($pinnedIp, ':') !== false)
    {
        $hostComponent = '[' . $pinnedIp . ']';
    }

    // Start the address with the scheme and the pinned host.
    $pinnedUrl = $scheme . '://' . $hostComponent;

    // Keep the port when the original had one.
    if (isset($urlParts['port']))
    {
        $pinnedUrl .= ':' . $urlParts['port'];
    }

    // Use the original path, or the root path when there was none.
    if (isset($urlParts['path'])) // The original had a path.
    {
        $pinnedPath = $urlParts['path']; // Use it.
    }
    else // No path in the original.
    {
        $pinnedPath = '/'; // Use the root path.
    }
    $pinnedUrl .= $pinnedPath; // Add it to the address.

    // Keep the query string when the original had a non-empty one.
    if (isset($urlParts['query']) && $urlParts['query'] !== '')
    {
        $pinnedUrl .= '?' . $urlParts['query'];
    }

    // The rebuilt address.
    return $pinnedUrl;
}

// ============================================================================
// ✅ validateDestination — Check if a destination URL is accessible
// ============================================================================
// Performs an HTTP HEAD request to verify the destination URL returns a
// successful status code (200–399). Uses PHP streams (no cURL dependency)
// for shared hosting compatibility.
//
// Results are cached in the session to avoid re-validating the same URL
// within a single user session (kept for a fixed 5 minutes).
//
// ⚠️ This adds 100–500ms latency per redirect — OFF by default (see
//     redirect.validate_destination setting). Only enable if needed.
//
// 📖 Reference: https://www.php.net/manual/en/function.get-headers.php
// 📖 Reference: https://www.php.net/manual/en/function.stream-context-create.php
//
// @param  string $url      The destination URL to validate
// @param  int    $timeout  Connection timeout in seconds (default: 5)
// @return array            ['valid' => bool, 'statusCode' => ?int, 'error' => ?string]
// ============================================================================
/**
 * Check that a destination address answers a HEAD request with a good status.
 *
 * Refuses hosts the safety check does not allow, connects only to the address
 * that check approved, and remembers the answer in the session for 5 minutes.
 *
 * @param  string $url      The destination address.
 * @param  int    $timeout  Connection timeout in seconds.
 * @return array            valid (bool), statusCode (?int) and error (?string).
 */
function validateDestination(string $url, int $timeout = 5): array
{
    // ============================================================================
    // 📋 Step 1: Check session cache for previously validated URLs
    // ============================================================================
    $cacheKey  = 'g2ml_validated_' . md5($url);
    $cacheTTL  = 300; // 5 minutes

    // An earlier answer for this address may be saved in the session.
    if (isset($_SESSION[$cacheKey]))
    {
        // The saved entry.
        $cached = $_SESSION[$cacheKey];

        // The entry is still fresh, so return its saved answer.
        if (isset($cached['timestamp']) && (time() - $cached['timestamp']) < $cacheTTL)
        {
            return $cached['result'];
        }

        // Cache expired — remove it
        unset($_SESSION[$cacheKey]);
    }

    // ============================================================================
    // 📋 Step 2: Perform HTTP HEAD request
    // ============================================================================
    // The answer, filled in as the checks run.
    $result = [
        'valid'      => false,
        'statusCode' => null,
        'error'      => null,
    ];

    // ------------------------------------------------------------------------
    // 🛡️ SSRF guard (F-004 / #100): never fetch internal / loopback /
    // link-local / cloud-metadata hosts. Vet the host BEFORE the request so a
    // malicious destination can never make the server issue an outbound HEAD
    // to an internal address. On rejection we return the existing
    // validation-failed shape without touching the network.
    //
    // 📖 Reference: web/_functions/security.php — g2ml_resolveAllowedDestinationIps()
    // ------------------------------------------------------------------------
    $validatedDestinationIPs = g2ml_resolveAllowedDestinationIps($url);

    // The safety check refused the host, so report that without any request.
    if ($validatedDestinationIPs === false)
    {
        // The reason shown to the caller.
        $result['error'] = 'Destination host is not permitted';

        // Save the refusal in the session when there is one.
        if (isset($_SESSION))
        {
            $_SESSION[$cacheKey] = [
                'result'    => $result,
                'timestamp' => time(),
            ];
        }

        // Return the refusal.
        return $result;
    }

    // ------------------------------------------------------------------------
    // 🛡️ DNS-rebinding guard: pin the outbound HEAD request to the EXACT IP
    // just validated above, rather than letting get_headers() perform its own
    // independent DNS resolution. Without this, an attacker controlling DNS
    // for the destination host (e.g. a TTL=0 record) could answer with a
    // public address for the check above and a private/internal one moments
    // later for the actual fetch (TOCTOU). We resolve once, validate once,
    // and connect to that exact address — sending the original Host header
    // and TLS SNI/peer name so virtual-hosted destinations still resolve and
    // verify correctly.
    //
    // 📖 Reference: web/G2My.Link/_functions/redirect_resolver.php — g2ml_buildPinnedDestinationUrl()
    // ------------------------------------------------------------------------
    $urlParts = parse_url($url);

    // (parse_url() only ever returns array|false, so once false is
    // eliminated the remaining value is guaranteed to be an array —
    // no separate is_array() check is needed.)
    if ($urlParts === false || !isset($urlParts['host']) || $urlParts['host'] === '')
    {
        // The reason shown to the caller.
        $result['error'] = 'Destination host is not permitted';

        // Save the refusal in the session when there is one.
        if (isset($_SESSION))
        {
            $_SESSION[$cacheKey] = [
                'result'    => $result,
                'timestamp' => time(),
            ];
        }

        // Return the refusal.
        return $result;
    }

    // The host as written in the address.
    $originalHost = $urlParts['host'];

    // A bracketed IPv6 literal arrives as "[::1]"; strip the brackets for use
    // as the Host header value and TLS peer name.
    if (strlen($originalHost) >= 2 && $originalHost[0] === '[' && $originalHost[strlen($originalHost) - 1] === ']')
    {
        $originalHost = substr($originalHost, 1, -1);
    }

    // The Host header starts as the host name.
    $hostHeaderValue = $originalHost;

    // Add the port to the Host header when the address had one.
    if (isset($urlParts['port']))
    {
        $hostHeaderValue .= ':' . $urlParts['port'];
    }

    // Any one of the returned addresses was already required to be allowed —
    // pin to the first.
    $pinnedIp  = $validatedDestinationIPs[0];
    $pinnedUrl = g2ml_buildPinnedDestinationUrl($urlParts, $pinnedIp);

    // Build the stream context for the HEAD request
    // 📖 Reference: https://www.php.net/manual/en/context.http.php
    $contextOptions = [
        'http' => [
            'method'           => 'HEAD',
            'timeout'          => $timeout,
            'follow_location'  => 0,       // Don't follow redirects — just check initial response
            'max_redirects'    => 0,
            'ignore_errors'    => true,     // Return headers even for error status codes
            'user_agent'       => 'Go2My.Link URL Validator/1.0',
            // A custom Host header here overrides the one the stream wrapper
            // would otherwise derive from the (now IP-literal) request URL.
            'header'           => "Accept: */*\r\nHost: " . $hostHeaderValue . "\r\n",
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
            // Verify the certificate against — and send SNI for — the
            // ORIGINAL hostname, even though the connection target below is
            // the pinned IP address.
            'peer_name'        => $originalHost,
            'SNI_enabled'      => true,
        ],
    ];

    // Turn the options into a stream context.
    $context = stream_context_create($contextOptions);

    // Make the request, catching anything unexpected.
    try
    {
        // get_headers() takes the stream context as its third argument, so the
        // pinned-IP request options apply to this one call only.
        // 📖 Reference: https://www.php.net/manual/en/function.get-headers.php
        $headers = @get_headers($pinnedUrl, true, $context);

        // No headers came back at all.
        if ($headers === false)
        {
            $result['error'] = 'Connection failed or timed out';
        }
        else
        {
            // Extract status code from the first header line
            // Format: "HTTP/1.1 200 OK" or "HTTP/2 200"
            // 📖 Reference: https://www.php.net/manual/en/function.preg-match.php
            // ($headers is guaranteed to be an array here — get_headers()
            // only ever returns array|false, and the false case was already
            // handled above.)
            if (isset($headers[0])) // The response has a first header line.
            {
                $statusLine = $headers[0]; // Use it.
            }
            else // No first line.
            {
                $statusLine = ''; // Treat it as empty so the parse below fails.
            }

            // The first line holds a three-digit status code.
            if (preg_match('/HTTP\/[\d.]+\s+(\d{3})/', $statusLine, $matches))
            {
                // Keep the code in the answer.
                $statusCode = (int) $matches[1];
                $result['statusCode'] = $statusCode;

                // Status 200–399 is considered valid (includes redirects)
                $result['valid'] = ($statusCode >= 200 && $statusCode < 400);

                // A bad status gets an explanation.
                if (!$result['valid'])
                {
                    $result['error'] = 'Destination returned HTTP ' . $statusCode;
                }
            }
            else
            {
                $result['error'] = 'Could not parse response status';
            }
        }
    }
    catch (\Throwable $e)
    {
        $result['error'] = 'Validation error: ' . $e->getMessage();
    }

    // ============================================================================
    // 📋 Step 3: Cache the result in session
    // ============================================================================
    // Save the answer in the session when there is one.
    if (isset($_SESSION))
    {
        $_SESSION[$cacheKey] = [
            'result'    => $result,
            'timestamp' => time(),
        ];
    }

    // The answer.
    return $result;
}

// ============================================================================
// 🚫 g2ml_shortlinkNoStoreHeaders — nothing about a short link is kept (#363)
// ============================================================================
// A browser or proxy that keeps a redirect goes on sending visitors to the old
// address after the destination has changed, or after the link was switched off.
// "noindex" keeps search engines from listing a short address as a page of its
// own. Used for every redirect and for every page shown at a short address.
//
// 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Cache-Control
// 📖 Reference: https://developers.google.com/search/docs/crawling-indexing/robots-meta-tag
//
// @return void
// ============================================================================
/**
 * Tell browsers and search engines not to keep or list a short link's answer.
 *
 * Adds Cache-Control and X-Robots-Tag headers, unless output has already begun.
 *
 * @return void
 */
function g2ml_shortlinkNoStoreHeaders(): void
{
    if (headers_sent()) // Too late to add any.
    {
        return; // Nothing to do.
    }

    header('Cache-Control: no-store, private'); // Never kept.
    header('X-Robots-Tag: noindex'); // Never indexed.
}

// ============================================================================
// 🚀 buildRedirectResponse — Issue the HTTP redirect and exit
// ============================================================================
// Sends the Location header with the appropriate status code and terminates
// script execution. Ensures no output has been sent before the header.
//
// 📖 Reference: https://www.php.net/manual/en/function.header.php
// 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Status/302
//
// @param  string $destination  The URL to redirect to
// @param  int    $statusCode   HTTP status code (default: 302 Found)
// @return void                 Normally does not return: it calls exit() after sending the redirect
// ============================================================================
/**
 * Send the redirect to a destination and stop the script.
 *
 * Writes a warning to the log and returns when headers were already sent; when
 * the address is not http or https the answer is a 404. A status code
 * that is not a redirect code becomes 302.
 *
 * @param  string $destination  The address to send the visitor to.
 * @param  int    $statusCode   Redirect status code (default 302).
 * @return void
 */
function buildRedirectResponse(string $destination, int $statusCode = 302): void
{
    // Validate the status code is a valid redirect code
    $validRedirectCodes = [301, 302, 303, 307, 308];

    // Any other code is replaced by a plain 302.
    if (!in_array($statusCode, $validRedirectCodes, true))
    {
        $statusCode = 302; // Default to 302 Found
    }

    // Ensure no prior output (headers already sent check)
    // 📖 Reference: https://www.php.net/manual/en/function.headers-sent.php
    if (headers_sent($file, $line))
    {
        // Log where the output began, with the address's secrets removed.
        g2ml_serverLog(
            '[Go2My.Link] WARNING: Headers already sent in '
            . $file . ':' . $line
            . ' — cannot redirect to: ' . g2ml_redactLogURL($destination)
        );
        return;
    }

    // Defence-in-depth: verify the destination URL uses a safe scheme
    // Prevents javascript: or data: URLs from being issued as redirect headers
    if (!preg_match('/^https?:\/\//i', $destination))
    {
        // Log the refusal, then answer with a 404 and send no redirect.
        g2ml_serverLog('[Go2My.Link] WARNING: Rejected redirect to non-HTTP URL: ' . g2ml_redactLogURL($destination));
        http_response_code(404);
        return;
    }

    g2ml_shortlinkNoStoreHeaders(); // A redirect is never kept or indexed (#363).
    header('Location: ' . $destination, true, $statusCode);
    exit;
}
