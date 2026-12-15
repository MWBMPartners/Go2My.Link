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
 * 📊 Go2My.Link — Analytics Dashboard (Admin Dashboard) (#42)
 * ============================================================================
 *
 * Org-wide (or single-link drill-down) click analytics: totals, a
 * clicks-over-time line chart, a top-links ranking, browser/OS/device-type/
 * country breakdowns, top referrers, and CueRCode QR scan-source
 * attribution. The country breakdown (#43) is populated only when IP
 * geolocation is enabled AND a GeoIP database is deployed — otherwise it
 * renders the same empty "no data" state as any other zero-row breakdown.
 *
 * Every aggregate is computed by the already-tested #41 data layer
 * (web/_functions/analytics.php) — this page adds NO new SQL. Its own job is
 * the date-range UI (?range=/?from=/?to=, resolved by the #42 pure helpers
 * appended to the bottom of that same file), the ?code= drill-down's
 * validation/org-scoping, and rendering (Chart.js + an accessible data table
 * per chart).
 *
 * ----------------------------------------------------------------------------
 * Authentication & org-scoping
 * ----------------------------------------------------------------------------
 * Authentication itself is enforced once, globally, by the router
 * (requireAuth('User') in web/Go2My.Link/_admin/public_html/index.php)
 * before ANY page file — including this one — is required; this page does
 * not call requireAuth() again, exactly like
 * web/Go2My.Link/_admin/public_html/pages/links/index.php.
 *
 * Every analytics function takes an $orgHandle, so — unlike links/index.php,
 * which scopes to createdByUserUID — this page scopes to
 * getCurrentUser()['orgHandle'], mirroring
 * web/Go2My.Link/_admin/public_html/pages/api-keys/index.php. orgHandle is
 * ALWAYS read from the authenticated session, never from client input.
 *
 * The shared "[default]" organisation holds every user who has not yet
 * joined a real one, so an organisation-wide total there would show other
 * people's clicks. For those users every query is narrowed to the links they
 * created themselves (createdByUserUID, as links/index.php does); see
 * "Per-user scope" below (#165). Viewing your own organisation's analytics
 * needs membership only, not canManageOrg().
 *
 * ----------------------------------------------------------------------------
 * ?code= drill-down (BOLA / IDOR discipline)
 * ----------------------------------------------------------------------------
 * ?code= is re-validated by shape (same [A-Za-z0-9_-]{1,50} pattern the #41
 * API handler re-checks a route parameter with) and then confirmed to exist
 * WITHIN THE CALLER'S OWN ORG before any aggregate runs — a code that exists
 * but belongs to a different organisation is treated identically to one
 * that does not exist at all: both silently fall back to the org-wide view
 * (never disclosing which case applied), the same non-disclosure the
 * generic-404 in web/Go2My.Link/public_html/api/v1/handlers/analytics.php
 * (g2ml_apiHandleAnalyticsGet()) achieves via an HTTP redirect.
 *
 * This page renders the fallback IN PLACE rather than issuing an HTTP
 * redirect, matching the tolerant style of links/index.php's own ?filter=
 * handling (an unrecognised value there doesn't redirect either — it just
 * doesn't filter).
 *
 * ----------------------------------------------------------------------------
 * Chart rendering (CSP-safe)
 * ----------------------------------------------------------------------------
 * The admin CSP (web/Go2My.Link/_admin/public_html/.htaccess) is
 * script-src 'self' 'unsafe-inline' cdn.jsdelivr.net cdnjs.cloudflare.com —
 * but this page deliberately does NOT rely on
 * 'unsafe-inline' or any CDN for Chart.js: every chart is instantiated by a
 * same-origin external file, js/analytics.js, reading a
 * <script type="application/json"> data island this page writes via
 * json_encode() (JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS |
 * JSON_HEX_QUOT — belt-and-braces against a "</script>"-shaped value ever
 * breaking out of the block, on top of json_encode()'s own default "/" →
 * "\/" escaping). Chart.js itself is vendored locally at
 * js/vendor/chart.umd.min.js (copied from the shared
 * web/_libraries/chartjs/chart.umd.min.js — the shared _libraries/ tree
 * deploys OUTSIDE every component's web root per docs/DEPLOYMENT.md, so a
 * page-servable copy has to live inside public_html itself; this mirrors
 * the existing vendor/ convention at
 * web/Go2My.Link/public_html/api/docs/vendor/redoc.standalone.js). No
 * external CDN is used for either file.
 *
 * ----------------------------------------------------------------------------
 * Accessibility (WCAG 2.1 AA)
 * ----------------------------------------------------------------------------
 * Every chart is wrapped in a <figure> with an aria-label'd <canvas> and a
 * <figcaption>, and is followed by a native <details>/<summary> disclosure
 * containing the SAME numbers as a plain HTML <table> — this works with NO
 * JavaScript at all (native browser behaviour), is keyboard-operable by
 * default, and means the chart's information is never lost if Chart.js
 * fails to load. Categorical colours come from the validated
 * --g2ml-chart-series-* palette (css/analytics.css) rather than being
 * eyeballed; three light-mode slots sit in the "relief band" (sub-3:1
 * contrast) per that palette's own validation notes, which is exactly why
 * the data table is not optional. Chart.js animation is disabled outright
 * under prefers-reduced-motion (see js/analytics.js).
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @version    1.1.0
 * @since      v1.1.0 — Phase 7 (#42)
 *
 * 📖 References:
 *     - Data layer:   web/_functions/analytics.php (#41, #42 date-range helpers appended)
 *     - Modelled on:  web/Go2My.Link/_admin/public_html/pages/api-keys/index.php (#40)
 *     - API precedent for BOLA discipline: web/Go2My.Link/public_html/api/v1/handlers/analytics.php (#41)
 * ============================================================================
 */

// Use the translated page title and description when translation is available, otherwise plain ones.
if (function_exists('__')) {
    $pageTitle = __('analytics.title');
} else {
    $pageTitle = 'Analytics';
}
if (function_exists('__')) {
    $pageDesc = __('analytics.description');
} else {
    $pageDesc = 'View click analytics and performance for your organisation\'s short links.';
}

// Find the signed-in person and their organisation.
$currentUser = getCurrentUser();
$orgHandle   = $currentUser['orgHandle'];

// The person's user number, or 0 when the session record has none.
$analyticsUserUID = 0;
if (isset($currentUser['userUID']))
{
    $analyticsUserUID = (int) $currentUser['userUID']; // Kept as a whole number.
}

// ============================================================================
// 🔒 Local helpers — link-building only (no SQL, no external calls)
// ============================================================================

/**
 * Build the query args that preserve the CURRENTLY ACTIVE date-range
 * selection, for links that only change the ?code= drill-down (a Top Links
 * row, or "back to overview").
 *
 * @param  array $range  The resolved range from g2ml_analyticsDashboardResolveRange().
 * @return array<string, string>
 */
function _analyticsCurrentRangeQueryArgs(array $range): array
{
    if ($range['rangeLabel'] === 'custom')
    {
        return [
            'from' => substr($range['from'], 0, 10),
            'to'   => substr($range['to'], 0, 10),
        ];
    }

    return [
        'range' => $range['rangeLabel'],
    ];
}

/**
 * Build a same-page analytics URL for a given short code (or the org-wide
 * view when null) plus a set of extra query args, safely encoded.
 *
 * @param  string|null           $shortCode
 * @param  array<string, string> $extraArgs
 * @return string
 */
function _analyticsPageURL(?string $shortCode, array $extraArgs): string
{
    $args = $extraArgs;

    // Add the short code to the query when one was given.
    if ($shortCode !== null)
    {
        $args['code'] = $shortCode;
    }

    // With no query at all, the address is just the analytics page.
    if (count($args) === 0)
    {
        return '/analytics';
    }

    return '/analytics?' . http_build_query($args);
}

/**
 * Build the clean address for the standalone CSV export endpoint (#44) for
 * a given export ?type=, preserving the CURRENTLY ACTIVE date-range (and,
 * where relevant, the ?code= drill-down) — mirrors _analyticsPageURL()'s
 * own query-arg construction so a download always reflects exactly what
 * the visitor is looking at. The address carries no ".php": the admin's
 * .htaccess "Clean URLs" rule serves it from analytics-export.php on disk
 * with an internal rewrite (no redirect), and because that rewrite target
 * has no query string of its own, the query string built here reaches the
 * file untouched. That endpoint re-resolves the org from the session
 * itself (never from a URL parameter), so nothing here needs to (or
 * should) pass orgHandle explicitly.
 *
 * @param  string|null           $shortCode
 * @param  array                 $range      The resolved range from g2ml_analyticsDashboardResolveRange().
 * @param  string                $type       One of the endpoint's ?type= selectors.
 * @param  array<string, string> $extraArgs  Additional args (e.g. ['dimension' => 'browserName']).
 * @return string
 */
function _analyticsExportURL(?string $shortCode, array $range, string $type, array $extraArgs = []): string
{
    $args = array_merge(['type' => $type], _analyticsCurrentRangeQueryArgs($range), $extraArgs);

    // Add the short code to the query when one was given.
    if ($shortCode !== null)
    {
        $args['code'] = $shortCode;
    }

    return '/analytics-export?' . http_build_query($args);
}

/**
 * Render an accessible "Download CSV" link for a given export ?type=
 * (see _analyticsExportURL()). A plain, real <a href> — natively
 * keyboard-focusable and operable with no extra ARIA required — styled with
 * the same theme-aware Bootstrap button classes used throughout this page.
 *
 * @param  string|null           $shortCode
 * @param  array                 $range
 * @param  string                $type
 * @param  array<string, string> $extraArgs
 * @return void
 */
function _analyticsRenderCsvLink(?string $shortCode, array $range, string $type, array $extraArgs = []): void
{
    $exportURL = _analyticsExportURL($shortCode, $range, $type, $extraArgs);

    // Use the translated link label when translation is available, otherwise a plain one.
    if (function_exists('__')) {
        $csvLinkLabel = __('analytics.export_csv');
    } else {
        $csvLinkLabel = 'Download CSV';
    }

    // Print the link: its address, the CSV icon and the label.
    echo '<a href="' . g2ml_sanitiseOutput($exportURL) . '" class="btn btn-sm btn-outline-secondary g2ml-csv-export-link">';
    echo '<i class="fas fa-file-csv" aria-hidden="true"></i> ';
    echo g2ml_sanitiseOutput($csvLinkLabel);
    echo '</a>';
}

// ============================================================================
// 🔐 Per-user scope for the shared "[default]" bucket org (#165)
// ============================================================================
// Every user not yet in a real organisation shares orgHandle '[default]', so an
// org-wide aggregate would show OTHER users' clicks. Rather than BLOCK the
// dashboard (the old behaviour — every individually-registered user saw
// nothing), scope every query below to the caller's own createdByUserUID,
// exactly as links/index.php does. A real-org user keeps org-wide analytics
// ($analyticsUserScope stays null). See web/_functions/analytics.php (#165).

// No narrowing to one person's links unless the next check says so.
$analyticsUserScope = null;

// For the shared "[default]" organisation, limit the figures to the caller's own links.
if ($orgHandle === '[default]')
{
    $analyticsUserScope = $analyticsUserUID; // The caller's own user number.
}

// ============================================================================
// 🔗 ?code= drill-down — validate shape, then confirm org ownership
// ============================================================================

// No drill-down code yet, and no title for one.
$shortCode      = null;
$shortCodeTitle = '';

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
            // #165: a '[default]' user may only drill into a code they OWN —
            // the orgHandle check alone would let one '[default]' user view
            // another '[default]' user's code by guessing it.
            $codeRow = dbSelectOne(
                'SELECT shortCode, title FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? AND createdByUserUID = ? LIMIT 1',
                'ssi',
                [$rawCode, $orgHandle, $analyticsUserScope]
            );
        }
        else
        {
            $codeRow = dbSelectOne(
                'SELECT shortCode, title FROM tblShortURLs WHERE shortCode = ? AND orgHandle = ? LIMIT 1',
                'ss',
                [$rawCode, $orgHandle]
            );
        }

        // Use the code only when the lookup found a row; no row or a database failure leaves it null.
        if ($codeRow !== null && $codeRow !== false)
        {
            $shortCode      = (string) $codeRow['shortCode'];
            // Use the link's title when it has one.
            if (isset($codeRow['title']))
            {
                $shortCodeTitle = (string) $codeRow['title']; // The stored title.
            }
        }
    }

    // An unrecognised shape, or a code that does not exist in THIS org, is
    // NOT distinguished any further — $shortCode simply stays null and the
    // rest of this page renders its normal org-wide view (see the docblock
    // above). A notice says so, in the same words for every reason.
}

// A code was asked for and is not being shown (#293).
$linkNotFound = (isset($_GET['code']) && $shortCode === null && ($rawCode !== '' || !is_string($_GET['code'])));

// ============================================================================
// 📆 Date range — presets (7/30/90, default 30) or a validated custom range
// ============================================================================

// No range preset yet; it is set below when the address gives text.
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

// Work out the date range from those three values; bad input falls back to the default.
$range  = g2ml_analyticsDashboardResolveRange($rawRangeParam, $rawFromParam, $rawToParam);

// What to say where the dates shown are not the dates asked for (#293).
$rangeProblems = g2ml_analyticsDashboardRangeProblems($rawRangeParam, $rawFromParam, $rawToParam);

// The plan's statistics window (#259): applied here, on the server, so that no
// address typed by hand can reach older figures.
$windowDays = g2ml_analyticsWindowDays((string) $orgHandle, $analyticsUserUID);
$range      = g2ml_analyticsDashboardApplyWindow($range, $windowDays, time());
$bucket = g2ml_analyticsDashboardBucketForRangeDays($range['rangeDays']);

// ============================================================================
// 📊 Fetch every aggregate from the #41 data layer — org-scoped throughout
// ============================================================================

// Fetch the totals, the clicks over time and the scan sources.
$totals         = g2ml_analyticsTotals($orgHandle, $shortCode, $range['from'], $range['to'], $analyticsUserScope);
$clicksOverTime = g2ml_analyticsClicksOverTime($orgHandle, $shortCode, $range['from'], $range['to'], $bucket, $analyticsUserScope);
$scanSources    = g2ml_analyticsScanSources($orgHandle, $shortCode, $range['from'], $range['to'], $analyticsUserScope);

// No top links yet; they are fetched below only for the overall view.
$topLinks = [];

if ($shortCode === null)
{
    // Ranking a single code against itself is meaningless — org-wide only,
    // exactly like g2ml_analyticsTopLinks()'s own contract.
    $topLinks = g2ml_analyticsTopLinks($orgHandle, $range['from'], $range['to'], 8, $analyticsUserScope);
}

// Fetch the breakdowns by browser, operating system, device and referrer.
$browserBreakdown  = g2ml_analyticsBreakdown($orgHandle, $shortCode, 'browserName', $range['from'], $range['to'], 6, $analyticsUserScope);
$osBreakdown       = g2ml_analyticsBreakdown($orgHandle, $shortCode, 'osName', $range['from'], $range['to'], 6, $analyticsUserScope);
$deviceBreakdown   = g2ml_analyticsBreakdown($orgHandle, $shortCode, 'deviceType', $range['from'], $range['to'], 6, $analyticsUserScope);
$refererBreakdown  = g2ml_analyticsBreakdown($orgHandle, $shortCode, 'requestReferer', $range['from'], $range['to'], 10, $analyticsUserScope);

// countryCode (#43) — empty whenever geolocation has never run (the default,
// until an operator turns analytics.geolocation_enabled on AND deploys a
// GeoIP database). Read only when the plan includes country figures (#259,
// D-046); otherwise the widget below says they are not included.
$countryAllowed   = g2ml_analyticsCountryAllowed((string) $orgHandle, $analyticsUserUID);
$countryBreakdown = [];

// Fetch the country breakdown only when the plan includes country figures.
if ($countryAllowed === true)
{
    $countryBreakdown = g2ml_analyticsBreakdown($orgHandle, $shortCode, 'countryCode', $range['from'], $range['to'], 8, $analyticsUserScope);
}

// ============================================================================
// 🧮 Human/bot percentages for the totals cards (guard divide-by-zero)
// ============================================================================

// Work out the human and bot percentages; with no clicks both are 0.
if ($totals['totalClicks'] > 0)
{
    $humanPercent = round(($totals['humanClicks'] / $totals['totalClicks']) * 100, 1);
    $botPercent   = round(($totals['botClicks'] / $totals['totalClicks']) * 100, 1);
}
else
{
    $humanPercent = 0.0;
    $botPercent   = 0.0;
}

// ============================================================================
// 🔗 Get default short domain (for a friendly link label in Top Links)
// ============================================================================

// Find the default short domain for the link labels, or use a plain fallback.
if (function_exists('getDefaultShortDomain')) {
    $shortDomain = getDefaultShortDomain($orgHandle);
} else {
    $shortDomain = 'g2my.link';
}

// ============================================================================
// 📦 JSON data island for js/analytics.js — json_encode() only, never
// string-concatenated. HEX_TAG/HEX_AMP/HEX_APOS/HEX_QUOT close off any
// "</script>"-shaped value in attacker-influenced fields (requestReferer,
// browserName, osName, deviceType, scanSource all ultimately derive from a
// request's User-Agent/Referer headers).
// ============================================================================

// The data the charts are drawn from.
$chartPayload = [
    'clicksOverTime' => $clicksOverTime,
    'topLinks'       => $topLinks,
    'breakdown'      => [
        'browserName' => $browserBreakdown,
        'osName'      => $osBreakdown,
        'deviceType'  => $deviceBreakdown,
        'countryCode' => $countryBreakdown,
    ],
    'scanSources' => $scanSources,
];

// Turn it into JSON that is safe to put inside a script block.
$chartPayloadJSON = json_encode(
    $chartPayload,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);

// If that failed, use an empty JSON object.
if ($chartPayloadJSON === false)
{
    $chartPayloadJSON = '{}';
}
?>

<link rel="stylesheet" href="<?php echo g2ml_sanitiseOutput(g2ml_assetURL('/css/analytics.css')); // A new address per release. ?>">

<!-- ====================================================================== -->
<!-- Analytics Header                                                        -->
<!-- ====================================================================== -->
<section class="py-4" aria-labelledby="analytics-heading">
    <div class="container">

        <?php if ($shortCode !== null) { // Show a link back to all links when one link is being viewed. ?>
        <p class="mb-2">
            <a href="<?php echo g2ml_sanitiseOutput(_analyticsPageURL(null, _analyticsCurrentRangeQueryArgs($range))); ?>" class="text-decoration-none">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('analytics.back_to_overview'); } else { echo 'Back to all links'; } ?>
            </a>
        </p>
        <?php } ?>

        <div class="d-flex justify-content-between align-items-center mb-2">
            <h1 id="analytics-heading" class="h2 mb-0">
                <i class="fas fa-chart-line" aria-hidden="true"></i>
                <?php if (function_exists('__')) { echo __('analytics.heading'); } else { echo 'Analytics'; } // The page heading, translated when possible. ?>
            </h1>
        </div>

        <?php if ($shortCode !== null) { // One link is being viewed, so say which. ?>
        <p class="text-body-secondary mb-4">
            <?php
            if (function_exists('__')) {
                echo g2ml_sanitiseOutput(__('analytics.viewing_link', ['code' => $shortDomain . '/' . $shortCode]));
            } else {
                echo 'Viewing analytics for ' . g2ml_sanitiseOutput($shortDomain . '/' . $shortCode);
            }
            if ($shortCodeTitle !== '') {
                echo ' — ' . g2ml_sanitiseOutput($shortCodeTitle);
            }
            ?>
        </p>
        <?php } else { ?>
        <p class="text-body-secondary mb-4">
            <?php if (function_exists('__')) { echo __('analytics.subheading_org'); } else { echo 'Org-wide performance across all your short links.'; } ?>
        </p>
        <?php } ?>

        <?php if ($linkNotFound) { // Say so when the link asked for was not found. ?>
        <div class="alert alert-warning" role="status" id="analytics-link-not-found">
            <?php echo g2ml_sanitiseOutput(g2ml_words('analytics.link_not_found', 'That link was not found among your links, so the figures below are for all of them. Choose a link from the list below.')); ?>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Date Range Selector                                             -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body py-3">
                <h2 class="h6 mb-2">
                    <?php if (function_exists('__')) { echo __('analytics.range_heading'); } else { echo 'Date range'; } // The heading, translated when possible. ?>
                </h2>

                <p class="small text-body-secondary mb-2" id="analytics-utc-days-note">
                    <?php echo g2ml_sanitiseOutput(g2ml_words('analytics.utc_days_note', 'Statistics are counted by UTC day, not by your profile time zone. The dates here are UTC dates, so a click near midnight may count on the day before or after the one you saw.')); // Daily figures are not shifted (#353). ?>
                </p>

                <?php if ($windowDays !== null) { // Say how far back the plan's window goes, when it has one. ?>
                <p class="small text-body-secondary mb-2" id="analytics-window-note">
                    <?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.window_note', ['days' => $windowDays])); } else { echo g2ml_sanitiseOutput('Your plan shows the last ' . $windowDays . ' days of statistics. This limits what you can see; it does not delete older figures.'); } ?>
                </p>
                <?php } ?>

                <?php if (in_array('dates_unusable', $rangeProblems, true)) { // Warn when the dates could not be used. ?>
                <div class="alert alert-warning py-2" role="status" id="analytics-dates-unusable">
                    <?php echo g2ml_sanitiseOutput(g2ml_words('analytics.dates_unusable', 'Those dates could not be used, so the figures below do not use them. Choose both a From and a To date, with From no later than To.')); ?>
                </div>
                <?php } ?>

                <?php if (in_array('dates_shortened', $rangeProblems, true)) { // Warn when the start date was moved later. ?>
                <div class="alert alert-warning py-2" role="status" id="analytics-dates-shortened">
                    <?php echo g2ml_sanitiseOutput(g2ml_words('analytics.dates_shortened', 'One view can cover at most 366 days, so the start date has been moved later.')); ?>
                </div>
                <?php } ?>

                <?php if (in_array('preset_unknown', $rangeProblems, true)) { // Warn when the period asked for is not one on offer. ?>
                <div class="alert alert-warning py-2" role="status" id="analytics-preset-unknown">
                    <?php echo g2ml_sanitiseOutput(g2ml_words('analytics.preset_unknown', 'That period is not one on offer, so the figures below are for the default period. Choose one of the periods below.')); ?>
                </div>
                <?php } ?>

                <?php if ($range['clamped'] === true) { ?>
                <div class="alert alert-info py-2" role="status" id="analytics-window-clamped">
                    <?php
                    // A UTC day, like every statistics date (see the note above).
                    $earliestShown = g2ml_userDate($range['earliestAllowed'], 'UTC');
                    if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.window_clamped', ['date' => $earliestShown])); } else { echo g2ml_sanitiseOutput('The dates you asked for go back further than your plan shows, so nothing before ' . $earliestShown . ' is included.'); }
                    ?>
                </div>
                <?php } ?>

                <div class="btn-group mb-2" role="group" aria-label="<?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.range_heading')); } else { echo 'Date range'; } // The label for the group of range buttons, translated when possible. ?>">
                    <?php
                    $presetLabels = [
                        '7'  => 'analytics.range_7',
                        '30' => 'analytics.range_30',
                        '90' => 'analytics.range_90',
                    ];
                    $presetFallbacks = [
                        '7'  => 'Last 7 days',
                        '30' => 'Last 30 days',
                        '90' => 'Last 90 days',
                    ];

                    foreach ($presetLabels as $presetValue => $presetKey)
                    {
                        // PHP casts decimal-integer string array keys ('7',
                        // '30', '90') to int automatically, so $presetValue
                        // arrives here as int even though $presetLabels was
                        // written with string keys. g2ml_analyticsDashboardResolveRange()
                        // always returns a STRING 'rangeLabel' ('7'/'30'/'90'/'custom'),
                        // and _analyticsPageURL() expects string query args —
                        // cast back to string so the active-preset comparison
                        // and the generated link both match the real types.
                        $presetValueString = (string) $presetValue;

                        // A choice longer than the plan's window is not offered.
                        if ($windowDays !== null && (int) $presetValue > $windowDays)
                        {
                            continue;
                        }

                        // Whether this choice is the one now shown.
                        $isActivePreset = ($range['rangeLabel'] === $presetValueString);

                        // Start with the outline style for this button.
                        $presetClass = 'btn btn-outline-primary';

                        // Use the solid style for the active choice.
                        if ($isActivePreset)
                        {
                            $presetClass = 'btn btn-primary';
                        }

                        // Print the link for this choice, keeping the chosen code.
                        echo '<a href="' . g2ml_sanitiseOutput(_analyticsPageURL($shortCode, ['range' => $presetValueString])) . '"';
                        echo ' class="' . $presetClass . '"';

                        // Mark the active choice for screen readers.
                        if ($isActivePreset)
                        {
                            echo ' aria-current="true"';
                        }

                        // Close the link's opening tag.
                        echo '>';

                        // Print the choice's label, translated when possible.
                        if (function_exists('__')) {
                            echo g2ml_sanitiseOutput(__($presetKey));
                        } else {
                            echo g2ml_sanitiseOutput($presetFallbacks[$presetValue]);
                        }

                        // Close the link.
                        echo '</a>';
                    }
                    ?>
                </div>

                <?php
                // The date boxes offer only dates the plan shows. The server
                // applies the same limit whatever is sent.
                $dateLimitAttributes = '';
                if ($range['earliestAllowed'] !== null)
                {
                    $dateLimitAttributes = ' min="' . g2ml_sanitiseOutput(substr($range['earliestAllowed'], 0, 10)) . '"'
                        . ' max="' . g2ml_sanitiseOutput(gmdate('Y-m-d')) . '"';
                }
                ?>
                <details class="mt-1">
                    <summary>
                        <?php if (function_exists('__')) { echo __('analytics.range_custom_toggle'); } else { echo 'Custom range'; } ?>
                    </summary>
                    <form method="GET" action="/analytics" class="row g-2 align-items-end mt-2">
                        <?php if ($shortCode !== null) { ?>
                        <input type="hidden" name="code" value="<?php echo g2ml_sanitiseOutput($shortCode); ?>">
                        <?php } ?>
                        <div class="col-auto">
                            <label for="analytics-range-from" class="form-label">
                                <?php if (function_exists('__')) { echo __('analytics.range_from'); } else { echo 'From'; } ?>
                            </label>
                            <input type="date" class="form-control" id="analytics-range-from" name="from"<?php echo $dateLimitAttributes; ?>
                                   value="<?php echo g2ml_sanitiseOutput(substr($range['from'], 0, 10)); ?>">
                        </div>
                        <div class="col-auto">
                            <label for="analytics-range-to" class="form-label">
                                <?php if (function_exists('__')) { echo __('analytics.range_to'); } else { echo 'To'; } ?>
                            </label>
                            <input type="date" class="form-control" id="analytics-range-to" name="to"<?php echo $dateLimitAttributes; ?>
                                   value="<?php echo g2ml_sanitiseOutput(substr($range['to'], 0, 10)); ?>">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-outline-primary">
                                <?php if (function_exists('__')) { echo __('analytics.range_apply'); } else { echo 'Apply'; } ?>
                            </button>
                        </div>
                    </form>
                </details>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- Totals Cards                                                    -->
        <!-- ============================================================== -->
        <div class="row g-4 mb-4">
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-mouse-pointer fa-2x text-primary mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totals['totalClicks']); // The total number of clicks. ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('analytics.stat_total_clicks'); } else { echo 'Total Clicks'; } ?>
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-user fa-2x text-success mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totals['humanClicks']); ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('analytics.stat_human_clicks'); } else { echo 'Human Clicks'; } ?>
                            (<?php echo g2ml_sanitiseOutput((string) $humanPercent); ?>%)
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-robot fa-2x text-secondary mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totals['botClicks']); ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('analytics.stat_bot_clicks'); } else { echo 'Bot Clicks'; } ?>
                            (<?php echo g2ml_sanitiseOutput((string) $botPercent); ?>%)
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card shadow-sm h-100">
                    <div class="card-body text-center">
                        <i class="fas fa-users fa-2x text-info mb-2" aria-hidden="true"></i>
                        <p class="display-6 fw-bold mb-0"><?php echo number_format($totals['uniqueIPs']); ?></p>
                        <p class="text-body-secondary mb-0">
                            <?php if (function_exists('__')) { echo __('analytics.stat_unique_ips'); } else { echo 'Unique Visitors (approx.)'; } ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($totals['totalOnlyClicks'] > 0) { ?>
        <?php
            // Clicks counted in the day's total only (#256, D-044): part of
            // Total Clicks, but not of the human, bot or visitor figures, so
            // the percentages above do not add up to 100 without them.
            if (function_exists('__')) {
                $totalOnlyNote = __('analytics.total_only_note', ['count' => number_format($totals['totalOnlyClicks'])]);
            } else {
                $totalOnlyNote = number_format($totals['totalOnlyClicks']) . ' of these clicks are counted in the daily totals only, with no other details, because the visitor asked not to be tracked or detailed records were not kept. They are not in the human, bot or visitor figures, or in the breakdowns below.';
            }
        ?>
        <p class="text-body-secondary small mb-4"><?php echo g2ml_sanitiseOutput($totalOnlyNote); ?></p>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Clicks Over Time                                                -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <figure class="g2ml-chart-figure">
                    <h2 class="h5">
                        <?php if (function_exists('__')) { echo __('analytics.chart_clicks_over_time'); } else { echo 'Clicks Over Time'; } // The chart heading, translated when possible. ?>
                    </h2>
                    <figcaption class="g2ml-chart-figcaption text-body-secondary mb-2">
                        <?php if (function_exists('__')) { echo __('analytics.chart_clicks_over_time_desc'); } else { echo 'Line chart of click counts across the selected date range.'; } ?>
                    </figcaption>
                    <?php if (count($clicksOverTime) === 0) { ?>
                    <p class="text-body-secondary">
                        <?php if (function_exists('__')) { echo __('analytics.no_data'); } else { echo 'No data for this period.'; } ?>
                    </p>
                    <?php } else { ?>
                    <div class="g2ml-chart-canvas-wrap">
                        <canvas id="g2ml-chart-clicks-over-time"
                                role="img"
                                aria-label="<?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.chart_clicks_over_time')); } else { echo 'Clicks over time line chart'; } ?>"></canvas>
                    </div>
                    <?php } ?>
                </figure>

                <?php if (count($clicksOverTime) > 0) { // Offer the data table only when there is data. ?>
                <details class="g2ml-chart-datatable-toggle">
                    <summary>
                        <?php if (function_exists('__')) { echo __('analytics.table_toggle'); } else { echo 'View data table'; } ?>
                    </summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm table-striped mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?php if (function_exists('__')) { echo __('analytics.table_col_period_utc'); } else { echo 'Period (UTC)'; } ?></th>
                                    <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.table_col_clicks'); } else { echo 'Clicks'; } ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($clicksOverTime as $point) { ?>
                                <tr>
                                    <td><?php echo g2ml_sanitiseOutput($point['bucket']); ?></td>
                                    <td class="text-end"><?php echo number_format($point['clicks']); ?></td>
                                </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </details>
                <p class="mt-2 mb-0">
                    <?php _analyticsRenderCsvLink($shortCode, $range, 'clicks-over-time'); ?>
                </p>
                <?php } ?>
            </div>
        </div>

        <?php if ($shortCode === null) { // Top links only make sense for the overall view. ?>
        <!-- ============================================================== -->
        <!-- Top Links                                                       -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <figure class="g2ml-chart-figure">
                    <h2 class="h5">
                        <?php if (function_exists('__')) { echo __('analytics.chart_top_links'); } else { echo 'Top Links'; } ?>
                    </h2>
                    <figcaption class="g2ml-chart-figcaption text-body-secondary mb-2">
                        <?php if (function_exists('__')) { echo __('analytics.chart_top_links_desc'); } else { echo 'Bar chart ranking your organisation\'s short links by click count in the selected date range.'; } ?>
                    </figcaption>
                    <?php if (count($topLinks) === 0) { ?>
                    <p class="text-body-secondary">
                        <?php if (function_exists('__')) { echo __('analytics.no_data'); } else { echo 'No data for this period.'; } ?>
                    </p>
                    <?php } else { ?>
                    <div class="g2ml-chart-canvas-wrap">
                        <canvas id="g2ml-chart-top-links"
                                role="img"
                                aria-label="<?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.chart_top_links')); } else { echo 'Top links bar chart'; } ?>"></canvas>
                    </div>
                    <?php } ?>
                </figure>

                <?php if (count($topLinks) > 0) { // Offer the data table only when there are links. ?>
                <details class="g2ml-chart-datatable-toggle" open>
                    <summary>
                        <?php if (function_exists('__')) { echo __('analytics.table_toggle'); } else { echo 'View data table'; } ?>
                    </summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm table-hover mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?php if (function_exists('__')) { echo __('analytics.table_col_short_code'); } else { echo 'Short Code'; } ?></th>
                                    <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.table_col_clicks'); } else { echo 'Clicks'; } ?></th>
                                    <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.view_link'); } else { echo 'View'; } ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($topLinks as $topLink) { ?>
                                <tr>
                                    <td><?php echo g2ml_sanitiseOutput($shortDomain . '/' . $topLink['shortCode']); ?></td>
                                    <td class="text-end"><?php echo number_format($topLink['clicks']); ?></td>
                                    <td class="text-end">
                                        <a href="<?php echo g2ml_sanitiseOutput(_analyticsPageURL($topLink['shortCode'], _analyticsCurrentRangeQueryArgs($range))); ?>"
                                           class="btn btn-sm btn-outline-primary">
                                            <?php if (function_exists('__')) { echo __('analytics.view_link'); } else { echo 'View'; } ?>
                                        </a>
                                    </td>
                                </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </details>
                <p class="mt-2 mb-0">
                    <?php _analyticsRenderCsvLink($shortCode, $range, 'top-links'); ?>
                </p>
                <?php } ?>
            </div>
        </div>
        <?php } ?>

        <!-- ============================================================== -->
        <!-- Breakdown Charts — Browser / OS / Device                        -->
        <!-- ============================================================== -->
        <div class="row g-4 mb-4">
            <?php
            // The four breakdown charts to draw: each has its canvas, dimension, figures and words.
            $breakdownWidgets = [
                [
                    'canvasID'    => 'g2ml-chart-browser',
                    'dimension'   => 'browserName',
                    'items'       => $browserBreakdown,
                    'headingKey'  => 'analytics.chart_browser',
                    'headingText' => 'Browser Breakdown',
                    'descKey'     => 'analytics.chart_browser_desc',
                    'descText'    => 'Doughnut chart of clicks grouped by browser.',
                ],
                [
                    'canvasID'    => 'g2ml-chart-os',
                    'dimension'   => 'osName',
                    'items'       => $osBreakdown,
                    'headingKey'  => 'analytics.chart_os',
                    'headingText' => 'Operating System Breakdown',
                    'descKey'     => 'analytics.chart_os_desc',
                    'descText'    => 'Doughnut chart of clicks grouped by operating system.',
                ],
                [
                    'canvasID'    => 'g2ml-chart-device',
                    'dimension'   => 'deviceType',
                    'items'       => $deviceBreakdown,
                    'headingKey'  => 'analytics.chart_device',
                    'headingText' => 'Device Type Breakdown',
                    'descKey'     => 'analytics.chart_device_desc',
                    'descText'    => 'Doughnut chart of clicks grouped by device type.',
                ],
                [
                    'canvasID'    => 'g2ml-chart-country',
                    'dimension'   => 'countryCode',
                    'items'       => $countryBreakdown,
                    'headingKey'  => 'analytics.chart_country',
                    'headingText' => 'Country Breakdown',
                    'descKey'     => 'analytics.chart_country_desc',
                    'descText'    => 'Doughnut chart of clicks grouped by country (requires IP geolocation to be enabled).',
                ],
            ];

            // Draw one chart card for each breakdown.
            foreach ($breakdownWidgets as $widget)
            {
                if (function_exists('__')) {
                    $widgetHeading = __($widget['headingKey']);
                } else {
                    $widgetHeading = $widget['headingText'];
                }
                if (function_exists('__')) {
                    $widgetDesc = __($widget['descKey']);
                } else {
                    $widgetDesc = $widget['descText'];
                }
                ?>
                <div class="col-md-4">
                    <div class="card shadow-sm h-100">
                        <div class="card-body">
                            <figure class="g2ml-chart-figure">
                                <h2 class="h6"><?php echo g2ml_sanitiseOutput($widgetHeading); ?></h2>
                                <figcaption class="g2ml-chart-figcaption text-body-secondary mb-2">
                                    <?php echo g2ml_sanitiseOutput($widgetDesc); ?>
                                </figcaption>
                                <?php if ($widget['dimension'] === 'countryCode' && $countryAllowed === false) { ?>
                                <p class="text-body-secondary small" id="analytics-country-not-in-plan">
                                    <?php if (function_exists('__')) { echo __('analytics.country_not_in_plan'); } else { echo 'Country figures are not included in your plan.'; } ?>
                                </p>
                                <?php } elseif (count($widget['items']) === 0) { ?>
                                <p class="text-body-secondary small">
                                    <?php if (function_exists('__')) { echo __('analytics.no_data'); } else { echo 'No data for this period.'; } ?>
                                </p>
                                <?php } else { ?>
                                <div class="g2ml-chart-canvas-wrap" style="height:220px;">
                                    <canvas id="<?php echo g2ml_sanitiseOutput($widget['canvasID']); ?>"
                                            role="img"
                                            aria-label="<?php echo g2ml_sanitiseOutput($widgetHeading); ?>"></canvas>
                                </div>
                                <?php } ?>
                            </figure>

                            <?php if (count($widget['items']) > 0) { // Offer the data table only when there are figures. ?>
                            <details class="g2ml-chart-datatable-toggle">
                                <summary>
                                    <?php if (function_exists('__')) { echo __('analytics.table_toggle'); } else { echo 'View data table'; } ?>
                                </summary>
                                <div class="table-responsive mt-2">
                                    <table class="table table-sm table-striped mb-0">
                                        <thead>
                                            <tr>
                                                <th scope="col"><?php if (function_exists('__')) { echo __('analytics.table_col_value'); } else { echo 'Value'; } ?></th>
                                                <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.table_col_clicks'); } else { echo 'Clicks'; } ?></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($widget['items'] as $breakdownItem) { ?>
                                            <tr>
                                                <td><?php echo g2ml_sanitiseOutput($breakdownItem['value']); ?></td>
                                                <td class="text-end"><?php echo number_format($breakdownItem['clicks']); ?></td>
                                            </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                            </details>
                            <p class="mt-2 mb-0">
                                <?php _analyticsRenderCsvLink($shortCode, $range, 'breakdown', ['dimension' => $widget['dimension']]); ?>
                            </p>
                            <?php } ?>
                        </div>
                    </div>
                </div>
                <?php
            }
            ?>
        </div>

        <!-- ============================================================== -->
        <!-- Top Referrers (table only — long, variable-length URL values    -->
        <!-- do not read well as chart labels/legend entries)                -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5">
                    <?php if (function_exists('__')) { echo __('analytics.chart_referrers'); } else { echo 'Top Referrers'; } // The heading, translated when possible. ?>
                </h2>
                <?php if (count($refererBreakdown) === 0) { ?>
                <p class="text-body-secondary mb-0">
                    <?php if (function_exists('__')) { echo __('analytics.no_referrers'); } else { echo 'No referrer data for this period.'; } ?>
                </p>
                <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped mb-0">
                        <thead>
                            <tr>
                                <th scope="col"><?php if (function_exists('__')) { echo __('analytics.table_col_referrer'); } else { echo 'Referrer'; } ?></th>
                                <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.table_col_clicks'); } else { echo 'Clicks'; } ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($refererBreakdown as $refererItem) { ?>
                            <tr>
                                <td class="text-break"><?php echo g2ml_sanitiseOutput($refererItem['value']); ?></td>
                                <td class="text-end"><?php echo number_format($refererItem['clicks']); ?></td>
                            </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <p class="mt-2 mb-0">
                    <?php _analyticsRenderCsvLink($shortCode, $range, 'breakdown', ['dimension' => 'requestReferer']); ?>
                </p>
                <?php } ?>
            </div>
        </div>

        <!-- ============================================================== -->
        <!-- CueRCode Scan Sources                                           -->
        <!-- ============================================================== -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <figure class="g2ml-chart-figure">
                    <h2 class="h5">
                        <i class="fas fa-qrcode" aria-hidden="true"></i>
                        <?php if (function_exists('__')) { echo __('analytics.chart_scan_sources'); } else { echo 'QR Scan Sources'; } // The heading, translated when possible. ?>
                    </h2>
                    <figcaption class="g2ml-chart-figcaption text-body-secondary mb-2">
                        <?php if (function_exists('__')) { echo __('analytics.chart_scan_sources_desc'); } else { echo 'Bar chart of clicks attributed to CueRCode QR scans, grouped by source.'; } ?>
                    </figcaption>
                    <?php if (count($scanSources) === 0) { ?>
                    <p class="text-body-secondary">
                        <?php if (function_exists('__')) { echo __('analytics.no_scan_sources'); } else { echo 'No QR scans recorded in this period.'; } ?>
                    </p>
                    <?php } else { ?>
                    <div class="g2ml-chart-canvas-wrap" style="height:200px;">
                        <canvas id="g2ml-chart-scan-sources"
                                role="img"
                                aria-label="<?php if (function_exists('__')) { echo g2ml_sanitiseOutput(__('analytics.chart_scan_sources')); } else { echo 'QR scan sources bar chart'; } ?>"></canvas>
                    </div>
                    <?php } ?>
                </figure>

                <?php if (count($scanSources) > 0) { // Offer the data table only when there are sources. ?>
                <details class="g2ml-chart-datatable-toggle">
                    <summary>
                        <?php if (function_exists('__')) { echo __('analytics.table_toggle'); } else { echo 'View data table'; } ?>
                    </summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm table-striped mb-0">
                            <thead>
                                <tr>
                                    <th scope="col"><?php if (function_exists('__')) { echo __('analytics.table_col_source'); } else { echo 'Source'; } ?></th>
                                    <th scope="col" class="text-end"><?php if (function_exists('__')) { echo __('analytics.table_col_scans'); } else { echo 'Scans'; } ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($scanSources as $scanSourceItem) { ?>
                                <tr>
                                    <td><?php echo g2ml_sanitiseOutput($scanSourceItem['scanSource']); ?></td>
                                    <td class="text-end"><?php echo number_format($scanSourceItem['scans']); ?></td>
                                </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </details>
                <p class="mt-2 mb-0">
                    <?php _analyticsRenderCsvLink($shortCode, $range, 'scan-sources'); ?>
                </p>
                <?php } ?>
            </div>
        </div>

    </div>
</section>

<!-- ====================================================================== -->
<!-- Chart data (JSON island, read by js/analytics.js) + chart scripts       -->
<!-- ====================================================================== -->
<script type="application/json" id="g2ml-analytics-data"><?php echo $chartPayloadJSON; /* nosemgrep: g2ml-request-echoed-unescaped -- JSON made with the JSON_HEX flags, so it cannot leave its script block */ ?></script>
<script src="/js/vendor/chart.umd.min.js" defer></script>
<script src="<?php echo g2ml_sanitiseOutput(g2ml_assetURL('/js/analytics.js')); // A new address per release. ?>" defer></script>
