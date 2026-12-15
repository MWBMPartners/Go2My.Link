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
 * 📥 Go2My.Link — Analytics CSV Export Endpoint (Admin Dashboard) (#44)
 * ============================================================================
 *
 * A GET-only file download endpoint alongside
 * pages/analytics/index.php (#42) — streams the SAME #41 data-layer
 * aggregates the dashboard renders as charts/tables, as a CSV file.
 *
 * ----------------------------------------------------------------------------
 * Why this is a standalone script, not a pages/analytics/* route
 * ----------------------------------------------------------------------------
 * The router (index.php) wraps every page in the site header, navigation and
 * footer. A CSV export needs none of that: it sends its own Content-Type and
 * Content-Disposition headers and the file, then stops.
 *
 * This file is therefore a second, independent entry point placed directly in
 * public_html — exactly like favicon.php in Component B
 * (web/G2My.Link/public_html/favicon.php) — which the .htaccess "Clean URLs"
 * rule serves directly (RewriteCond %{REQUEST_FILENAME} !-f) without ever
 * routing through index.php, header.php, or nav.php. It runs its own minimal
 * bootstrap (mirroring index.php's Steps 1–4) and never requires header.php.
 *
 * ----------------------------------------------------------------------------
 * Authentication & org-scoping (BOLA / IDOR discipline)
 * ----------------------------------------------------------------------------
 * requireAuth('User') enforces session authentication exactly like
 * index.php's own Step 4. orgHandle is then resolved from
 * getCurrentUser()['orgHandle'] — i.e. the AUTHENTICATED SESSION — never from
 * any client-supplied parameter; there is no "orgHandle" or "org" query
 * parameter accepted anywhere in this file. This is the exact same
 * org-resolution pattern pages/analytics/index.php uses (see that file's own
 * docblock), including the same narrowing for the shared "[default]"
 * organisation: those users export only the links they created themselves,
 * not other people's clicks (#165, see Step 5 below).
 *
 * The optional ?code= drill-down is re-validated by shape and then confirmed
 * to exist WITHIN THE CALLER'S OWN ORG before it is ever passed to an
 * aggregate function — copied verbatim from pages/analytics/index.php's own
 * ?code= handling (same regex, same query, same non-disclosure fallback: an
 * unrecognised shape and a code owned by a different org are indistinguishable
 * from the response — both just fall back to the org-wide export).
 *
 * ----------------------------------------------------------------------------
 * Parameters
 * ----------------------------------------------------------------------------
 *   ?type=       REQUIRED. One of 'top-links' | 'clicks-over-time' |
 *                'breakdown' | 'scan-sources' | 'totals'. Any other value is
 *                rejected (400) rather than silently falling back — unlike
 *                the dashboard page's own tolerant-degradation style, an
 *                export the caller cannot see the result of must not guess.
 *   ?dimension=  REQUIRED when type=breakdown; validated against
 *                g2ml_analyticsValidDimensions() — an unrecognised dimension
 *                is rejected (400), exactly like the type check above.
 *   ?range=/?from=/?to=  Same as the dashboard —
 *                resolved via g2ml_analyticsDashboardResolveRange(), which
 *                never throws (bad input degrades to the 30-day default,
 *                matching the dashboard's own tolerant style for the parts of
 *                the request that are not security-relevant). The range is then
 *                shortened to the plan's statistics window (#259), and the
 *                header "X-G2ML-Range-Clamped: 1" says when it was.
 *   ?bucket=     Optional, for type=clicks-over-time only. One of 'day' |
 *                'week' | 'month'; an absent/unrecognised value falls back to
 *                g2ml_analyticsDashboardBucketForRangeDays() — the same
 *                auto-bucket the dashboard's own chart uses for the same
 *                range.
 *   ?limit=      Optional, for top-links/breakdown. A non-digit value is
 *                ignored; the underlying #41 functions apply their own
 *                default/clamp (_g2ml_analyticsClampLimit(), 1–100) exactly
 *                as they do for every other caller.
 *   ?code=       Optional short-code drill-down (see above).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#44)
 *
 * 📖 References:
 *     - Data layer:      web/_functions/analytics.php (#41, #42)
 *     - CSV helpers:     web/_functions/export.php (#44)
 *     - Mirrored from:   pages/analytics/index.php (#42) — org-resolution,
 *                        ?code= drill-down, date-range handling
 *     - Standalone-entry-point precedent: web/G2My.Link/public_html/favicon.php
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
// 📦 Step 1: Load Component Auth Credentials (mirrors index.php Step 1)
// ============================================================================

// Work out where this component's credentials file is (two folders up, in .auth).
$componentAuthPath = dirname(__DIR__, 2)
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
// 🏷️ Step 2: Define Component Constants (mirrors index.php Step 2)
// ============================================================================

// Say which part of the site this is, for the shared code that follows.
define('G2ML_COMPONENT',        'Admin');
define('G2ML_COMPONENT_NAME',   'Admin Dashboard');
define('G2ML_COMPONENT_DOMAIN', 'admin.go2my.link');
define('G2ML_ROOT', dirname(__DIR__, 3));

// 🩹 If the update button's swap of the site's folders was cut off part-way,
// it is put right before anything from the shared folders is loaded (#384, U7).
if (is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file(G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Kept outside the release folders by the switch; stops this request if the shared folders are not in place.
}

// ============================================================================
// 🚀 Step 3: Bootstrap the Application (mirrors index.php Step 3)
// ============================================================================

require_once G2ML_ROOT
    . DIRECTORY_SEPARATOR . '_includes'
    . DIRECTORY_SEPARATOR . 'page_init.php';

require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'export.php';

// ============================================================================
// 🔐 Step 4: Authentication Check (mirrors index.php Step 4)
// ============================================================================

// Turn away anyone who is not signed in; requireAuth redirects or stops the request.
requireAuth('User');

// ============================================================================
// 🏢 Step 5: Resolve the organisation from the SESSION — never from a
// client-supplied parameter (BOLA guard). Identical to
// pages/analytics/index.php's own org resolution.
// ============================================================================

// Find the signed-in person and their organisation, both taken from the session.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// The person's user number, or 0 when the session record has none.
$exportUserUID = 0;
if (isset($currentUser['userUID']))
{
    $exportUserUID = (int) $currentUser['userUID']; // Whole number, as before.
}

// #165: scope the shared "[default]" bucket org to the caller's OWN links
// (mirrors pages/analytics/index.php) instead of blocking the export outright,
// so individually-registered users can export their own analytics. A real-org
// user keeps the org-wide export ($analyticsUserScope stays null).
$analyticsUserScope = null;

// For the shared "[default]" organisation, limit the export to the caller's own links.
if ($orgHandle === '[default]')
{
    $analyticsUserScope = $exportUserUID; // The caller's own user number.
}

// ============================================================================
// 🔎 Step 6: Validate ?type= — reject anything not on the whitelist (400)
// ============================================================================

// The export types that are allowed.
$validExportTypes = ['top-links', 'clicks-over-time', 'breakdown', 'scan-sources', 'totals'];

// The type asked for; it stays empty unless the address gives text.
$rawType = '';

// Take the type from the address when it is text, with blank characters trimmed.
if (isset($_GET['type']) && is_string($_GET['type']))
{
    $rawType = trim($_GET['type']);
}

// Refuse a missing or unknown type with a 400 and stop.
if (!in_array($rawType, $validExportTypes, true))
{
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid or missing "type" parameter. Expected one of: ' . implode(', ', $validExportTypes) . '.';
    exit;
}

// Keep the checked type for the rest of the script.
$exportType = $rawType;

// ============================================================================
// 🔗 Step 7: ?code= drill-down — validate shape, then confirm org ownership.
// Copied verbatim from pages/analytics/index.php's own ?code= handling.
// ============================================================================

// No drill-down code yet; it is set below only when every check passes.
$shortCode = null;

// The code asked for; it stays empty unless the address gives text.
$rawCode = '';

// Take the code from the address when it is text, with blank characters trimmed.
if (isset($_GET['code']) && is_string($_GET['code']))
{
    $rawCode = trim($_GET['code']);
}

if ($rawCode !== '')
{
    if (preg_match('/^[A-Za-z0-9_-]{1,50}$/', $rawCode) === 1)
    {
        if ($analyticsUserScope !== null)
        {
            // #165: a '[default]' user may only export a code they OWN.
            $codeRow = dbSelectOne(
                'SELECT shortCode FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? AND createdByUserUID = ? LIMIT 1',
                'ssi',
                [$rawCode, $orgHandle, $analyticsUserScope]
            );
        }
        else
        {
            $codeRow = dbSelectOne(
                'SELECT shortCode FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? LIMIT 1',
                'ss',
                [$rawCode, $orgHandle]
            );
        }

        // Use the code only when the lookup found a row; no row or a database failure leaves it null.
        if ($codeRow !== null && $codeRow !== false)
        {
            $shortCode = (string) $codeRow['shortCode'];
        }
    }

    // An unrecognised shape, or a code that does not exist in THIS org, is
    // NOT distinguished any further — $shortCode simply stays null and the
    // export falls back to the org-wide aggregate, same as the dashboard.
}

// ============================================================================
// 🧩 Step 8: ?dimension= — REQUIRED (and validated) only for type=breakdown
// ============================================================================

// The dimension asked for; it stays empty unless the address gives text.
$rawDimension = '';

// Take the dimension from the address when it is text, with blank characters trimmed.
if (isset($_GET['dimension']) && is_string($_GET['dimension']))
{
    $rawDimension = trim($_GET['dimension']);
}

// For a breakdown, refuse a missing or unknown dimension with a 400 and stop.
if ($exportType === 'breakdown' && !in_array($rawDimension, g2ml_analyticsValidDimensions(), true))
{
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Invalid or missing "dimension" parameter for type=breakdown. Expected one of: '
        . implode(', ', g2ml_analyticsValidDimensions()) . '.';
    exit;
}

// Keep the checked dimension for the rest of the script.
$dimension = $rawDimension;

// Country figures only on a plan that includes them (#259, D-046).
if ($exportType === 'breakdown' && $dimension === 'countryCode'
    && !g2ml_analyticsCountryAllowed((string) $orgHandle, $exportUserUID))
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');

    // Say in words that the plan has no country figures, when translation is available.
    if (function_exists('__'))
    {
        echo __('analytics.country_not_in_plan');
    }
    else
    {
        echo 'Country figures are not included in your plan.';
    }

    // Stop here: this person may not export country figures.
    exit;
}

// ============================================================================
// 📆 Step 9: Date range — same preset/custom resolution as the dashboard.
// ============================================================================

// No range text yet; it is set below when the address gives text.
$rawRangeParam = null;

// Take the range preset from the address when it is text.
if (isset($_GET['range']) && is_string($_GET['range']))
{
    $rawRangeParam = $_GET['range'];
}

// No start date yet; it is set below when the address gives text.
$rawFromParam = null;

// Take the start date from the address when it is text.
if (isset($_GET['from']) && is_string($_GET['from']))
{
    $rawFromParam = $_GET['from'];
}

// No end date yet; it is set below when the address gives text.
$rawToParam = null;

// Take the end date from the address when it is text.
if (isset($_GET['to']) && is_string($_GET['to']))
{
    $rawToParam = $_GET['to'];
}

// Work out the date range from those three values; unusable dates are ignored, and an unknown period becomes 30 days.
$range = g2ml_analyticsDashboardResolveRange($rawRangeParam, $rawFromParam, $rawToParam);

// The plan's statistics window (#259): older dates are never exported.
$windowDays = g2ml_analyticsWindowDays((string) $orgHandle, $exportUserUID);
$range      = g2ml_analyticsDashboardApplyWindow($range, $windowDays, time());

// Say in a header when the range was shortened to the plan's window.
if ($range['clamped'] === true)
{
    header('X-G2ML-Range-Clamped: 1');
}

// ============================================================================
// 🪣 Step 10: ?bucket= — only meaningful for type=clicks-over-time; falls
// back to the same auto-bucket the dashboard's own chart uses.
// ============================================================================

// The bucket sizes that are allowed, and the bucket from the address (empty to start).
$validBuckets = ['day', 'week', 'month'];
$rawBucket    = '';

// Take the bucket from the address when it is text, with blank characters trimmed.
if (isset($_GET['bucket']) && is_string($_GET['bucket']))
{
    $rawBucket = trim($_GET['bucket']);
}

// Use the bucket asked for when it is allowed; otherwise choose one to suit the range.
if (in_array($rawBucket, $validBuckets, true))
{
    $bucket = $rawBucket;
}
else
{
    $bucket = g2ml_analyticsDashboardBucketForRangeDays($range['rangeDays']);
}

// ============================================================================
// 🔢 Step 11: ?limit= — a non-digit value is ignored (0 signals "no
// caller-supplied limit"); the #41 functions apply their own clamp/default.
// ============================================================================

// No limit yet; 0 means the address gave none.
$rawLimit = 0;

// Take the limit from the address only when it is made of digits.
if (isset($_GET['limit']) && is_string($_GET['limit']) && ctype_digit($_GET['limit']))
{
    $rawLimit = (int) $_GET['limit'];
}

// ============================================================================
// 📊 Step 12: Fetch the requested aggregate + build the CSV rows/headers.
// Every branch calls one of the already-tested #41 data-layer functions —
// this file adds NO new SQL of its own (mirrors pages/analytics/index.php).
// ============================================================================

// Start with no headings or rows; the file name starts as the export type.
$csvHeaders   = [];
$csvRows      = [];
$filenameSlug = $exportType;

// Fetch the figures for the chosen type, then build the CSV headings and rows.
if ($exportType === 'top-links')
{
    $topLinks = g2ml_analyticsTopLinks($orgHandle, $range['from'], $range['to'], $rawLimit, $analyticsUserScope);

    // Two column headings: the short code and its clicks.
    $csvHeaders = [g2ml_csvHumaniseHeader('shortCode'), g2ml_csvHumaniseHeader('clicks')];

    // Add one row for each link.
    foreach ($topLinks as $topLinkRow)
    {
        $csvRows[] = [$topLinkRow['shortCode'], $topLinkRow['clicks']];
    }
}
elseif ($exportType === 'clicks-over-time')
{
    $clicksSeries = g2ml_analyticsClicksOverTime($orgHandle, $shortCode, $range['from'], $range['to'], $bucket, $analyticsUserScope);

    // The periods are UTC days, weeks or months, and the column says so (#353).
    $csvHeaders = [g2ml_words('analytics.csv_period_utc', 'Period (UTC)'), g2ml_csvHumaniseHeader('clicks')];

    // Add one row for each period.
    foreach ($clicksSeries as $seriesRow)
    {
        $csvRows[] = [$seriesRow['bucket'], $seriesRow['clicks']];
    }
}
elseif ($exportType === 'breakdown')
{
    $breakdownRows = g2ml_analyticsBreakdown($orgHandle, $shortCode, $dimension, $range['from'], $range['to'], $rawLimit, $analyticsUserScope);

    // Two column headings, and the file name gains the dimension.
    $csvHeaders   = [g2ml_csvHumaniseHeader($dimension), g2ml_csvHumaniseHeader('clicks')];
    $filenameSlug = $filenameSlug . '-' . $dimension;

    // Add one row for each value.
    foreach ($breakdownRows as $breakdownRow)
    {
        $csvRows[] = [$breakdownRow['value'], $breakdownRow['clicks']];
    }
}
elseif ($exportType === 'scan-sources')
{
    $scanSourceRows = g2ml_analyticsScanSources($orgHandle, $shortCode, $range['from'], $range['to'], $analyticsUserScope);

    // Two column headings: the scan source and its scans.
    $csvHeaders = [g2ml_csvHumaniseHeader('scanSource'), g2ml_csvHumaniseHeader('scans')];

    foreach ($scanSourceRows as $scanSourceRow)
    {
        $csvRows[] = [$scanSourceRow['scanSource'], $scanSourceRow['scans']];
    }
}
else
{
    // 'totals' — a single summary row (validated above; this is the only
    // remaining branch of $validExportTypes).
    $totalsRow = g2ml_analyticsTotals($orgHandle, $shortCode, $range['from'], $range['to'], $analyticsUserScope);

    // Add one column heading for each total.
    foreach (array_keys($totalsRow) as $totalsKey)
    {
        $csvHeaders[] = g2ml_csvHumaniseHeader($totalsKey);
    }

    // Add the single row of totals.
    $csvRows[] = array_values($totalsRow);
}

// ============================================================================
// 📤 Step 13: Build the CSV, then stream it. exit afterwards — this script
// never requires header.php/nav.php/footer.php.
// ============================================================================

// Build the CSV text from the rows and headings.
$csv = g2ml_buildCsv($csvRows, $csvHeaders);

// Name the file after the type and the current UTC date and time.
$exportFilename = 'analytics-' . $filenameSlug . '-' . gmdate('Ymd-His') . '.csv';

// Send the file to the browser as a download.
g2ml_streamCsvDownload($csv, $exportFilename);

// Stop here, so nothing else is printed after the file.
exit;
