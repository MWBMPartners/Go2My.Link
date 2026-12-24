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
 * 📊 Go2My.Link — API v1 Handlers: /api/v1/analytics (#41)
 * ============================================================================
 *
 * Implements:
 *   - GET /api/v1/analytics         g2ml_apiHandleAnalyticsSummary()  scope analytics:read
 *   - GET /api/v1/analytics/{code}  g2ml_apiHandleAnalyticsGet()      scope analytics:read
 *
 * Both handlers are thin: every aggregate is computed by
 * web/_functions/analytics.php (prepared statements, whitelisted
 * dimension/bucket strings, org-scoped SQL). This file's own job is
 * request-shape validation (query parameters) and org-scoping the {code}
 * route parameter, mirroring the pattern established by
 * web/Go2My.Link/public_html/api/v1/handlers/urls.php (#39).
 *
 * ----------------------------------------------------------------------------
 * BOLA / org-scoping (OWASP API1:2023)
 * ----------------------------------------------------------------------------
 * GET /analytics/{code} first confirms the code exists in the AUTHENTICATED
 * KEY'S OWN org (`s.orgHandle = ?` bound from $keyRow, never from client
 * input) before running a single aggregate query — a code that exists but
 * belongs to a different organisation is indistinguishable from one that
 * does not exist at all: both return the identical generic 404, exactly like
 * g2ml_apiHandleUrlsGet(). GET /analytics (the org summary) never accepts a
 * client-suppliable identifier at all — every aggregate is scoped to
 * $keyRow['orgHandle'] alone.
 *
 * ----------------------------------------------------------------------------
 * Query parameters (both endpoints)
 * ----------------------------------------------------------------------------
 *   ?from=, ?to=    'YYYY-MM-DD' or 'YYYY-MM-DD HH:MM:SS' (a 'T' separator is
 *                   also accepted). Defaults: to=now (UTC), from=to-30 days.
 *                   A date-only 'from' is treated as 00:00:00 that day; a
 *                   date-only 'to' is treated as 23:59:59 that day (an
 *                   inclusive whole-day range).
 *
 *   The range is then shortened to the plan's statistics window (#259). The
 *   response says what was used in meta.range (from, to, clamped,
 *   earliestAllowed). A range wholly before the window is empty, not an error.
 *
 *   ?bucket=        {code} only. One of day|week|month (default day).
 *   ?dimension=     {code} only. One of browserName|osName|deviceType|
 *                   requestReferer|scanSource|countryCode — when supplied,
 *                   adds a `breakdown` block to the response.
 *   ?limit=         Caps top_links (org summary) / breakdown items ({code}),
 *                   default 10, clamped 1-100.
 *
 * @package    Go2My.Link
 * @subpackage API
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#41)
 *
 * 📖 References:
 *     - web/_functions/analytics.php — the data layer this file calls into
 *     - web/Go2My.Link/public_html/api/v1/handlers/urls.php — the #39 handler pattern mirrored here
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
$g2mlGuardScriptPath = ''; // Not reported: treat it as empty so the guard does nothing (it must stay the first code line, the test-site gate test looks for it).
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Use the reported path, always as a string for the comparison below.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_linkNotErasedSQL(): an erased link has no statistics to ask for (#447).
require_once dirname(__DIR__, 5) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'link_erasure.php'; // The erased-link condition.

// ============================================================================
// 🔧 Internal helpers (shared by both handlers in this file)
// ============================================================================

/**
 * Extract and RE-validate the {code} route parameter for the
 * analytics/{code} route — mirrors _g2ml_apiUrlsRequireRouteCode() in
 * urls.php (defence in depth: never trust a route parameter even though the
 * front controller's g2ml_apiMatchParamRoute() already validated it).
 *
 * @param  array $context
 * @return string
 *
 * @throws RuntimeException  Should never happen in normal operation — maps
 *                             to the front controller's generic 500 path.
 */
function _g2ml_apiAnalyticsRequireRouteCode(array $context): string
{
    if (!isset($context['routeParams']) || !is_array($context['routeParams']) || !isset($context['routeParams']['code']))
    {
        throw new RuntimeException('Route code parameter missing.');
    }

    // Read the code from the route parameters as text.
    $code = (string) $context['routeParams']['code'];

    // Only letters, digits, underscore and hyphen, 1 to 50 long, are a valid code; anything else is a server fault (the route was already checked).
    if (preg_match('/^[A-Za-z0-9_-]{1,50}$/', $code) !== 1)
    {
        throw new RuntimeException('Route code parameter failed re-validation.');
    }

    return $code;
}

/**
 * Whose links a key's statistics are limited to (#165, #453).
 *
 * A key of the shared "[default]" organisation counts only its owner's links,
 * because everybody without an organisation sits in it. A key of any other
 * organisation counts all of that organisation's links. A shared-organisation
 * key that names no owner counts nothing.
 *
 * @param  array $keyRow  The verified API key row.
 * @return int|null       null for no limit; the owner's user number; or
 *                        G2ML_ANALYTICS_OWNER_NOBODY when there is no owner.
 */
function g2ml_apiAnalyticsUserScope(array $keyRow): ?int
{
    if (!g2ml_orgHandlesMatch((string) $keyRow['orgHandle'], '[default]')) // A real organisation's key (capitals ignored, as the database does).
    {
        return null; // No limit.
    }

    if (isset($keyRow['userUID']) && (int) $keyRow['userUID'] > 0) // The key row names its owning user.
    {
        return (int) $keyRow['userUID']; // Only that user's links.
    }

    return G2ML_ANALYTICS_OWNER_NOBODY; // No owner: nobody's links.
}

/**
 * Validate a single 'from'/'to' query parameter into a normalised
 * 'Y-m-d H:i:s' string, or null when the raw value is absent/empty.
 *
 * Accepts 'YYYY-MM-DD' (expanded to the start or end of that day, per
 * $endOfDayWhenDateOnly) or 'YYYY-MM-DD HH:MM:SS'/'YYYY-MM-DDTHH:MM:SS'.
 *
 * @param  string|null $raw                    The raw $_GET value, or null when absent.
 * @param  string      $fieldName              Used in the error message/field ('from' or 'to').
 * @param  bool        $endOfDayWhenDateOnly   True for 'to' (23:59:59), false for 'from' (00:00:00).
 * @return string|null
 *
 * @throws G2mlApiHandlerException  422 when the value is present but malformed.
 */
function _g2ml_apiAnalyticsValidateDateParam(?string $raw, string $fieldName, bool $endOfDayWhenDateOnly): ?string
{
    if ($raw === null)
    {
        return null;
    }

    // Remove leading and trailing blank characters.
    $trimmedValue = trim($raw);

    // A value that is empty after trimming counts as absent.
    if ($trimmedValue === '')
    {
        return null;
    }

    // A date or time of the right shape that cannot happen, such as 31 February, is refused (#454).
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2}))?$/', $trimmedValue, $parts) === 1) // The right shape.
    {
        $isRealDate = checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]); // Month, day, year.
        $isRealTime = true; // No time given.

        if (isset($parts[4])) // A time was given.
        {
            $isRealTime = ((int) $parts[4] <= 23 && (int) $parts[5] <= 59 && (int) $parts[6] <= 59); // Within a day.
        }

        if (!$isRealDate || !$isRealTime) // It cannot happen.
        {
            throw new G2mlApiHandlerException(422, $fieldName . ' is a date or time that does not exist.', $fieldName); // Name the field.
        }
    }

    // A date only: widen it to the end or the start of that day.
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmedValue) === 1)
    {
        if ($endOfDayWhenDateOnly === true)
        {
            return $trimmedValue . ' 23:59:59';
        }

        // Used for 'from': the start of the day.
        return $trimmedValue . ' 00:00:00';
    }

    // A full date and time, with a space or a T between them: return it with a space.
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', $trimmedValue) === 1)
    {
        return str_replace('T', ' ', $trimmedValue);
    }

    // Anything else is not a valid date: refuse with 422 and name the field.
    throw new G2mlApiHandlerException(422, $fieldName . ' must be a date (YYYY-MM-DD) or datetime (YYYY-MM-DD HH:MM:SS).', $fieldName);
}

/**
 * Resolve the ?from=/?to= query parameters into a validated, defaulted
 * ['from' => ..., 'to' => ...] pair. Defaults: to=now (UTC), from=to-30 days.
 *
 * @return array{from: string, to: string}
 *
 * @throws G2mlApiHandlerException  422 (malformed date, or from after to).
 */
function _g2ml_apiAnalyticsResolveRange(): array
{
    $rawFrom = null;

    // Use ?from= only when it is a plain string.
    if (isset($_GET['from']) && is_string($_GET['from']))
    {
        $rawFrom = $_GET['from'];
    }

    // Start with no 'to' value.
    $rawTo = null;

    // Use ?to= only when it is a plain string.
    if (isset($_GET['to']) && is_string($_GET['to']))
    {
        $rawTo = $_GET['to'];
    }

    // Check the 'to' value; a date alone means the end of that day.
    $to = _g2ml_apiAnalyticsValidateDateParam($rawTo, 'to', true);

    // No 'to' given: use the current time (UTC).
    if ($to === null)
    {
        $to = gmdate('Y-m-d H:i:s');
    }

    // Check the 'from' value; a date alone means the start of that day.
    $from = _g2ml_apiAnalyticsValidateDateParam($rawFrom, 'from', false);

    // No 'from' given: default to 30 days before 'to'.
    if ($from === null)
    {
        $defaultRangeSeconds = 30 * 24 * 60 * 60;
        $fromTimestamp       = strtotime($to) - $defaultRangeSeconds;
        $from                = gmdate('Y-m-d H:i:s', $fromTimestamp);
    }

    // A range that ends before it starts is refused with 422.
    if (strtotime($from) > strtotime($to))
    {
        throw new G2mlApiHandlerException(422, 'from must not be after to.', 'from');
    }

    return [
        'from' => $from,
        'to'   => $to,
    ];
}

/**
 * Shorten the requested range to the key's statistics window (#259). The window
 * is the key organisation's plan; a global administrator's key has no limit.
 *
 * @param  array{from: string, to: string} $range
 * @param  array                           $keyRow  The verified API key row.
 * @return array{from: string, to: string, clamped: bool, earliestAllowed: string|null}
 */
function _g2ml_apiAnalyticsApplyWindow(array $range, array $keyRow): array
{
    if (isset($keyRow['userUID'])) // The key row names its owning user.
    {
        $keyRowUserUID = $keyRow['userUID']; // Use that user.
    }
    else // The key row does not name one.
    {
        $keyRowUserUID = 0; // Fall back to 0.
    }

    // Look up how many days of statistics this key's plan allows.
    $windowDays = g2ml_analyticsWindowDays((string) $keyRow['orgHandle'], (int) $keyRowUserUID);

    return g2ml_analyticsClampRangeToWindow($range['from'], $range['to'], $windowDays, time());
}

/**
 * Validate the ?bucket= query parameter against the fixed whitelist,
 * defaulting to 'day' when absent.
 *
 * @param  string|null $raw
 * @return string
 *
 * @throws G2mlApiHandlerException  422 when present but not day|week|month.
 */
function _g2ml_apiAnalyticsValidateBucket(?string $raw): string
{
    if ($raw === null || $raw === '')
    {
        return 'day';
    }

    // The only bucket sizes the API accepts.
    $validBuckets = ['day', 'week', 'month'];

    // Anything outside the list is refused with 422.
    if (!in_array($raw, $validBuckets, true))
    {
        throw new G2mlApiHandlerException(422, 'bucket must be one of: day, week, month.', 'bucket');
    }

    return $raw;
}

/**
 * Validate the ?dimension= query parameter against
 * g2ml_analyticsValidDimensions(), returning null when absent (breakdown is
 * optional).
 *
 * @param  string|null $raw
 * @return string|null
 *
 * @throws G2mlApiHandlerException  422 when present but not on the whitelist.
 */
function _g2ml_apiAnalyticsValidateDimension(?string $raw): ?string
{
    if ($raw === null || $raw === '')
    {
        return null;
    }

    // The dimensions the data layer supports.
    $validDimensions = g2ml_analyticsValidDimensions();

    // Anything outside the list is refused with 422.
    if (!in_array($raw, $validDimensions, true))
    {
        throw new G2mlApiHandlerException(422, 'dimension must be one of: ' . implode(', ', $validDimensions) . '.', 'dimension');
    }

    return $raw;
}

/**
 * Validate the ?limit= query parameter, defaulting and clamping.
 *
 * @param  string|null $raw
 * @param  int         $default
 * @param  int         $max
 * @return int
 *
 * @throws G2mlApiHandlerException  422 when present but not a whole number, 0 or more.
 */
function _g2ml_apiAnalyticsValidateLimit(?string $raw, int $default, int $max): int
{
    if ($raw === null || $raw === '')
    {
        return $default;
    }

    // Only digits are accepted; anything else (a sign, a decimal, text) is refused with 422.
    if (preg_match('/^[0-9]+$/', $raw) !== 1)
    {
        throw new G2mlApiHandlerException(422, 'limit must be a whole number, 0 or more.', 'limit'); // 0 is accepted (#454).
    }

    // Turn the digits into a number.
    $limitValue = (int) $raw;

    // Zero means use the default.
    if ($limitValue <= 0)
    {
        return $default;
    }

    // Cap the value at the maximum.
    if ($limitValue > $max)
    {
        return $max;
    }

    return $limitValue;
}

/**
 * Format a g2ml_analyticsTotals() row into the API's snake_case totals shape.
 *
 * @param  array $totals
 * @return array
 */
function _g2ml_apiAnalyticsFormatTotals(array $totals): array
{
    return [
        'total_clicks'      => $totals['totalClicks'],
        'unique_ips'        => $totals['uniqueIPs'],
        'bot_clicks'        => $totals['botClicks'],
        'human_clicks'      => $totals['humanClicks'],
        'unknown_clicks'    => $totals['unknownClicks'],
        // Counted in the day's total only, with no other details (#256):
        // part of total_clicks, not of unique_ips or the three figures above.
        'total_only_clicks' => $totals['totalOnlyClicks'],
    ];
}

// ============================================================================
// 🔍 GET /api/v1/analytics/{code} — single short URL (scope analytics:read)
// ============================================================================

/**
 * Handle GET /api/v1/analytics/{code}.
 *
 * @param  array $keyRow   The verified API key row.
 * @param  array $context  Carries routeParams.code.
 * @return array            {short_code, period, totals, clicks_over_time,
 *                           scan_sources, breakdown?}
 *
 * @throws G2mlApiHandlerException  403 (country breakdown not in the plan),
 *                                   404 (code not in this org), 422 (bad query params).
 */
function g2ml_apiHandleAnalyticsGet(array $keyRow, array $context): array
{
    $code      = _g2ml_apiAnalyticsRequireRouteCode($context);
    $orgHandle = (string) $keyRow['orgHandle'];

    // #165: a key in the shared "[default]" bucket org must be scoped to its
    // OWN user's links (every unassigned user shares '[default]'); a real-org
    // key keeps org-wide access ($apiUserScope stays null).
    $apiUserScope = g2ml_apiAnalyticsUserScope($keyRow); // Whose links to count, when the key is limited.

    // ------------------------------------------------------------------------
    // Existence + org-scoping check BEFORE running any aggregate — a code
    // belonging to a different org must 404 identically to one that does not
    // exist, exactly like g2ml_apiHandleUrlsGet() (urls.php). For a '[default]'
    // key we ALSO require the code to be owned by the key's user, so one
    // '[default]' user cannot read another's analytics.
    // ------------------------------------------------------------------------
    if ($apiUserScope !== null)
    {
        $existing = dbSelectOne(
            'SELECT urlUID FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? AND createdByUserUID = ? AND ' . g2ml_linkNotErasedSQL() . ' LIMIT 1', // Not an erased link (#447).
            'ssi',
            [$code, $orgHandle, $apiUserScope]
        );
    }
    else
    {
        $existing = dbSelectOne(
            'SELECT urlUID FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? AND ' . g2ml_linkNotErasedSQL() . ' LIMIT 1', // Not an erased link (#447).
            'ss',
            [$code, $orgHandle]
        );
    }

    // A failed read is not "no such link" (#434).
    if ($existing === false)
    {
        throw g2ml_apiUnreadableError();
    }

    // No row: answer 404, the same as for a code in another account.
    if ($existing === null)
    {
        throw new G2mlApiHandlerException(404, 'No such short URL in this account.', null, 'link_not_found');
    }

    // Remember how many reads had failed, so a new failure can be told apart (#434).
    $failedReads      = dbFailedReadCount();
    $unreadableBefore = g2ml_analyticsUnreadableCount();

    // Work out the date range and shorten it to the plan's statistics window.
    $range = _g2ml_apiAnalyticsApplyWindow(_g2ml_apiAnalyticsResolveRange(), $keyRow);

    // The plan could not be read, so the range shown would be a guess.
    if (dbFailedReadCount() !== $failedReads)
    {
        throw g2ml_apiUnreadableError();
    }

    // Start with no bucket given.
    $rawBucket = null;

    // Use ?bucket= only when it is a plain string.
    if (isset($_GET['bucket']) && is_string($_GET['bucket']))
    {
        $rawBucket = $_GET['bucket'];
    }

    // Check the bucket (defaults to 'day').
    $bucket = _g2ml_apiAnalyticsValidateBucket($rawBucket);

    // Start with no dimension given.
    $rawDimension = null;

    // Use ?dimension= only when it is a plain string.
    if (isset($_GET['dimension']) && is_string($_GET['dimension']))
    {
        $rawDimension = $_GET['dimension'];
    }

    // Check the dimension (none when absent).
    $dimension = _g2ml_apiAnalyticsValidateDimension($rawDimension);

    if (isset($keyRow['userUID'])) // The key row names its owning user.
    {
        $keyRowUserUID = $keyRow['userUID']; // Use that user.
    }
    else // The key row does not name one.
    {
        $keyRowUserUID = 0; // Fall back to 0.
    }

    // Country figures only on a plan that includes them (#259, D-046).
    if ($dimension === 'countryCode' && !g2ml_analyticsCountryAllowed($orgHandle, (int) $keyRowUserUID))
    {
        if (dbFailedReadCount() !== $failedReads) // The plan could not be read (#434).
        {
            throw g2ml_apiUnreadableError();
        }

        // The plan was read and does not include it: refuse with 403.
        throw new G2mlApiHandlerException(403, 'Country breakdown is not included in this plan.', 'dimension', 'plan_no_country_breakdown');
    }

    // Fetch the totals, the clicks over time and the scan sources for this link.
    $totals         = g2ml_analyticsTotals($orgHandle, $code, $range['from'], $range['to'], $apiUserScope);
    $clicksOverTime = g2ml_analyticsClicksOverTime($orgHandle, $code, $range['from'], $range['to'], $bucket, $apiUserScope);
    $scanSources    = g2ml_analyticsScanSources($orgHandle, $code, $range['from'], $range['to'], $apiUserScope);

    // Rename the click points into the API's field names.
    $formattedClicksOverTime = [];

    // Copy each point's bucket and click count.
    foreach ($clicksOverTime as $point)
    {
        $formattedClicksOverTime[] = [
            'bucket' => $point['bucket'],
            'clicks' => $point['clicks'],
        ];
    }

    // Rename the scan sources into the API's field names.
    $formattedScanSources = [];

    // Copy each source's name and scan count.
    foreach ($scanSources as $entry)
    {
        $formattedScanSources[] = [
            'scan_source' => $entry['scanSource'],
            'scans'       => $entry['scans'],
        ];
    }

    $result = [
        // Moved into the response's "meta" by the front controller.
        '_meta'      => ['range' => $range],
        'short_code' => $code,
        'period'     => [
            'from'   => $range['from'],
            'to'     => $range['to'],
            'bucket' => $bucket,
        ],
        'totals'           => _g2ml_apiAnalyticsFormatTotals($totals),
        'clicks_over_time' => $formattedClicksOverTime,
        'scan_sources'     => $formattedScanSources,
    ];

    // A breakdown is only built when a dimension was asked for.
    if ($dimension !== null)
    {
        $rawLimit = null;

        // Use ?limit= only when it is a plain string.
        if (isset($_GET['limit']) && is_string($_GET['limit']))
        {
            $rawLimit = $_GET['limit'];
        }

        // Check the limit (default 10, at most 100), then fetch the breakdown.
        $limit     = _g2ml_apiAnalyticsValidateLimit($rawLimit, 10, 100);
        $breakdown = g2ml_analyticsBreakdown($orgHandle, $code, $dimension, $range['from'], $range['to'], $limit, $apiUserScope);

        // Rename the breakdown rows into the API's field names.
        $formattedBreakdownItems = [];

        // Copy each row's value and click count.
        foreach ($breakdown as $entry)
        {
            $formattedBreakdownItems[] = [
                'value'  => $entry['value'],
                'clicks' => $entry['clicks'],
            ];
        }

        // Add the breakdown to the reply.
        $result['breakdown'] = [
            'dimension' => $dimension,
            'items'     => $formattedBreakdownItems,
        ];
    }

    // Any figure that could not be read makes the whole answer untrue (#434).
    if (g2ml_analyticsUnreadableCount() !== $unreadableBefore)
    {
        throw g2ml_apiUnreadableError();
    }

    return $result;
}

// ============================================================================
// 📋 GET /api/v1/analytics — organisation summary (scope analytics:read)
// ============================================================================

/**
 * Handle GET /api/v1/analytics.
 *
 * Self-scoped: every value is derived from $keyRow['orgHandle'] alone — there
 * is no client-suppliable identifier anywhere in this handler, mirroring
 * g2ml_apiHandleOrgRead() (org.php, #39).
 *
 * @param  array $keyRow   The verified API key row.
 * @param  array $context  Unused — this endpoint reads $_GET directly, like
 *                          g2ml_apiHandleUrlsList()'s GET-only, body-free pattern.
 * @return array            {period, totals, top_links}
 *
 * @throws G2mlApiHandlerException  422 on a malformed query parameter.
 */
function g2ml_apiHandleAnalyticsSummary(array $keyRow, array $context): array
{
    $orgHandle = (string) $keyRow['orgHandle'];

    // #165: a "[default]"-bucket key sees only its own user's links (see
    // g2ml_apiHandleAnalyticsGet()); a real-org key stays org-wide.
    $apiUserScope = g2ml_apiAnalyticsUserScope($keyRow); // Whose links to count, when the key is limited.

    // Remember how many reads had failed (#434).
    $failedReads      = dbFailedReadCount();
    $unreadableBefore = g2ml_analyticsUnreadableCount();

    // Work out the date range and shorten it to the plan's statistics window.
    $range = _g2ml_apiAnalyticsApplyWindow(_g2ml_apiAnalyticsResolveRange(), $keyRow);

    // The plan could not be read, so the range shown would be a guess.
    if (dbFailedReadCount() !== $failedReads)
    {
        throw g2ml_apiUnreadableError();
    }

    // Start with no limit given.
    $rawLimit = null;

    // Use ?limit= only when it is a plain string.
    if (isset($_GET['limit']) && is_string($_GET['limit']))
    {
        $rawLimit = $_GET['limit'];
    }

    // Check the limit (default 10, at most 100).
    $limit = _g2ml_apiAnalyticsValidateLimit($rawLimit, 10, 100);

    // Fetch the totals and the most clicked links.
    $totals   = g2ml_analyticsTotals($orgHandle, null, $range['from'], $range['to'], $apiUserScope);
    $topLinks = g2ml_analyticsTopLinks($orgHandle, $range['from'], $range['to'], $limit, $apiUserScope);

    // Zeros or an empty ranking from a failed read are not an answer (#434).
    if (g2ml_analyticsUnreadableCount() !== $unreadableBefore)
    {
        throw g2ml_apiUnreadableError();
    }

    // Rename the top links into the API's field names.
    $formattedTopLinks = [];

    // Copy each link's short code and click count.
    foreach ($topLinks as $entry)
    {
        $formattedTopLinks[] = [
            'short_code' => $entry['shortCode'],
            'clicks'     => $entry['clicks'],
        ];
    }

    return [
        // Moved into the response's "meta" by the front controller.
        '_meta'  => ['range' => $range],
        'period' => [
            'from' => $range['from'],
            'to'   => $range['to'],
        ],
        'totals'    => _g2ml_apiAnalyticsFormatTotals($totals),
        'top_links' => $formattedTopLinks,
    ];
}
