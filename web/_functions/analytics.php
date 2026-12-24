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
 * 📊 Go2My.Link — Analytics Data Layer (#41)
 * ============================================================================
 *
 * Org-scoped aggregate query functions over tblActivityLog (click/redirect
 * analytics) and tblAPIRequestLog (per-API-key usage). Every function takes
 * an $orgHandle that MUST be bound from a TRUSTED source — the caller's own
 * authenticated session orgHandle, or a verified API key row's orgHandle —
 * NEVER from raw, unchecked client input. The short-code-specific functions
 * additionally bind BOTH shortCode AND orgHandle together, mirroring the
 * BOLA/IDOR discipline already used throughout
 * web/Go2My.Link/public_html/api/v1/handlers/urls.php: a short code
 * belonging to a different organisation can never leak another tenant's
 * click data through these functions.
 *
 * ----------------------------------------------------------------------------
 * What counts as a "click"
 * ----------------------------------------------------------------------------
 * A click is a tblActivityLog row with logAction = 'redirect' AND
 * logStatus = 'success' — confirmed by reading the actual write site,
 * web/G2My.Link/public_html/index.php (the successful-redirect branch calls
 * logActivity('redirect', 'success', $redirectCode, [...])). Every other
 * logStatus value written against the 'redirect' action ('not_found',
 * 'expired', 'inactive', 'not_yet_active', 'no_destination',
 * 'domain_not_configured', 'validation_failed', 'error', etc. — see
 * web/G2My.Link/public_html/index.php) is a FAILED resolution attempt, not a
 * click, and is excluded from every aggregate in this file.
 *
 * ----------------------------------------------------------------------------
 * Clicks counted in the day's total only (#256, D-044)
 * ----------------------------------------------------------------------------
 * Some clicks write no tblActivityLog row: a visitor who asked not to be
 * tracked (Do Not Track or Global Privacy Control), any click while
 * analytics.log_activity is off, and a click whose log row could not be
 * written. The redirect counts each of these in tblDailyClickCounts instead:
 * one number per link per UTC day, with nothing else about the visitor
 * (g2ml_analyticsCountUnloggedClick() below; #243 decision 30). The purge
 * sweep also moves a day's click count there before it deletes that day's
 * log rows (web/_functions/cron.php), so counts are kept for ever (#243
 * decision 7).
 *
 * So a click COUNT over a period is the log rows PLUS those daily numbers,
 * and every counting function below adds both: g2ml_analyticsTotals(),
 * g2ml_analyticsClicksOverTime(), g2ml_analyticsTopLinks(),
 * g2ml_analyticsLinkClicksSince() and g2ml_analyticsUserClicksSince(). A
 * daily number has no time of day, so a period takes the whole of each UTC
 * day from the day "from" falls on to the day "to" falls on. Every plan's
 * statistics window starts at midnight, so this never reaches before it.
 * The breakdowns (browser, device, referrer, country, scan source) and the
 * distinct-IP figure come from the log only: these clicks have no such
 * details. If the daily table cannot be read (for example migration 050 has
 * not been run), the error log says so and the log rows alone are counted.
 *
 * ----------------------------------------------------------------------------
 * Geographic breakdown (#43)
 * ----------------------------------------------------------------------------
 * countryCode is a whitelisted breakdown dimension (see
 * g2ml_analyticsValidDimensions() below), populated by the redirect hot path
 * ONLY when analytics.geolocation_enabled is on AND a GeoIP database is
 * deployed (web/_functions/geolocation.php). When geolocation has never run
 * (the common case until an operator opts in), every row's countryCode is
 * NULL and this dimension simply returns an empty breakdown — the same
 * "IS NOT NULL" exclusion every other dimension already applies. There is
 * still no regionCode/cityName/latitude/longitude breakdown here — the
 * GeoLite2-Country database this project provisions by default never
 * populates those finer-grained columns; add a dimension for them only if a
 * City-tier database is later adopted.
 *
 * ----------------------------------------------------------------------------
 * Performance (#125 — tblActivityLog has 429K+ rows in production)
 * ----------------------------------------------------------------------------
 * Every query here is bounded by orgHandle (or shortCode+orgHandle) AND a
 * createdAt range, and aggregates entirely in SQL (COUNT/SUM/GROUP BY) —
 * never pulling raw rows into PHP for aggregation. Two composite indexes
 * back these queries (added by
 * web/_sql/migrations/014_activitylog_analytics_indexes.sql and folded into
 * web/_sql/schema/030_analytics.sql for fresh installs):
 *   - IDX_log_shortcode_created (shortCode, createdAt) — the per-code
 *     date-range queries (every function below when $shortCode is supplied).
 *   - IDX_log_org_created (orgHandle, createdAt) — the whole-org date-range
 *     queries (every function below when $shortCode is null, plus
 *     g2ml_analyticsTopLinks(), which is always org-wide).
 * The pre-existing single-column IDX_log_org/IDX_log_shortcode indexes are
 * left in place for now rather than dropped — see the migration file's
 * header comment for the reasoning (a documented "keep for now, revisit"
 * decision, per #125's "review whether standalone indexes remain
 * justified" ask).
 *
 * Dependencies: db_query.php (dbSelect/dbSelectOne); the statistics window at
 * the end of the file also uses entitlements.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.1.0 — Phase 7 (#41)
 *
 * 📖 References:
 *     - tblActivityLog schema:   web/_sql/schema/030_analytics.sql
 *     - tblAPIRequestLog schema: web/_sql/schema/031_api.sql
 *     - Composite indexes:       web/_sql/migrations/014_activitylog_analytics_indexes.sql
 *     - Consumer:                web/Go2My.Link/public_html/api/v1/handlers/analytics.php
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

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// ============================================================================
// 🔒 Whitelists — dimension/bucket string => fixed, literal SQL fragment
// ============================================================================
// NEVER build a column or table name directly from client input anywhere in
// this file. Every place a "dimension" reaches SQL text has FIRST been
// looked up in g2ml_analyticsValidDimensions()/_g2ml_analyticsDimensionColumn()
// below; an unrecognised value always falls back to a safe default (or an
// empty result) rather than ever reaching string concatenation with the raw
// input. The "bucket" string works the same way via
// _g2ml_analyticsBucketFormat() — it maps to one of exactly three literal
// DATE_FORMAT() pattern strings, which are then bound as an ordinary VALUE
// parameter (DATE_FORMAT(createdAt, ?)), never concatenated into the SQL text.
// ============================================================================

/**
 * The canonical, whitelisted set of breakdown dimensions this file supports.
 *
 * Each entry is BOTH the client-facing dimension name and the exact
 * tblActivityLog column name — see _g2ml_analyticsDimensionColumn(), the
 * only place this list is consulted before a column name ever reaches SQL.
 *
 * @return array<int, string>
 */
function g2ml_analyticsValidDimensions(): array
{
    return [
        'browserName',
        'osName',
        'deviceType',
        'requestReferer',
        'scanSource',
        'countryCode',
    ];
}

/**
 * Resolve a client-facing dimension name to its tblActivityLog column name,
 * or null when the dimension is not on the whitelist.
 *
 * @param  string $dimension
 * @return string|null
 */
function _g2ml_analyticsDimensionColumn(string $dimension): ?string
{
    $allowedDimensions = g2ml_analyticsValidDimensions();

    if (in_array($dimension, $allowedDimensions, true))
    {
        // Every whitelisted dimension name IS its own column name.
        return $dimension;
    }

    return null;
}

/**
 * Resolve a bucket name to a MySQL DATE_FORMAT() pattern string.
 *
 * The returned pattern is bound as an ordinary parameter value
 * (DATE_FORMAT(createdAt, ?)) — it never touches SQL text directly. An
 * unrecognised bucket name falls back to 'day' rather than erroring, so this
 * function is safe to call defensively even after the API handler has
 * already validated the bucket against the same whitelist.
 *
 * @param  string $bucket  One of 'day', 'week', 'month'.
 * @return string          A DATE_FORMAT() pattern string.
 */
function _g2ml_analyticsBucketFormat(string $bucket): string
{
    $bucketFormats = [
        'day'   => '%Y-%m-%d',
        'week'  => '%x-W%v',
        'month' => '%Y-%m',
    ];

    // A bucket name in the list gives its own date format.
    if (isset($bucketFormats[$bucket]))
    {
        return $bucketFormats[$bucket];
    }

    return $bucketFormats['day'];
}

/**
 * Clamp a caller-supplied LIMIT to a sane range, defensively — even though
 * the API handler validates its own ?limit= parameter before calling in
 * here, this file must never trust that every future caller (e.g. a
 * dashboard page, #42) will have already done so.
 *
 * @param  int $limit    The requested limit (may be <= 0 or absurdly large).
 * @param  int $default  The value to use when $limit is not positive.
 * @param  int $max      The hard ceiling.
 * @return int
 */
function _g2ml_analyticsClampLimit(int $limit, int $default, int $max): int
{
    if ($limit <= 0)
    {
        return $default;
    }

    // A limit above the maximum is cut down to the maximum.
    if ($limit > $max)
    {
        return $max;
    }

    return $limit;
}

/**
 * Passed as $createdByUserUID to count nobody's links: no user has a negative
 * number (#453). Null and 0 still mean "no limit", as the dashboard uses them.
 */
const G2ML_ANALYTICS_OWNER_NOBODY = -1;

// ============================================================================
// 🧱 Internal — shared WHERE-clause builder for the "click" queries
// ============================================================================

/**
 * Build the shared WHERE-clause fragment, bound types, and bound params for
 * every "click" query in this file (logAction='redirect' AND
 * logStatus='success', scoped to orgHandle + a createdAt range, and
 * optionally ALSO a specific shortCode within that org).
 *
 * @param  string      $orgHandle  The organisation to scope to (trusted source only).
 * @param  string|null $shortCode  A specific short code within that org, or null for org-wide.
 * @param  string      $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @param  int|null    $createdByUserUID  Count only links this user made; null or 0 means
 *                                        no limit, -1 (G2ML_ANALYTICS_OWNER_NOBODY) means nobody's.
 * @return array{where: string, types: string, params: array<int, mixed>}
 */
function _g2ml_analyticsClickWhere(string $orgHandle, ?string $shortCode, string $from, string $to, ?int $createdByUserUID = null): array
{
    $conditions = [
        "`logAction` = 'redirect'",
        "`logStatus` = 'success'",
        // Every name is backticked: this text goes into newer statements (#256).
        '`orgHandle` = ?',
        '`createdAt` >= ?',
        '`createdAt` <= ?',
    ];

    // Start with the organisation and the two dates, each bound as text.
    $types  = 'sss';
    $params = [$orgHandle, $from, $to];

    // When a short code was given, narrow the clicks to that one link.
    if ($shortCode !== null && $shortCode !== '')
    {
        $conditions[] = '`shortCode` = ?';
        $types        = $types . 's';
        $params[]     = $shortCode;
    }

    // #165: per-user scoping for the shared "[default]" bucket org. Every
    // unassigned user shares orgHandle '[default]', so an org-wide aggregate
    // would leak OTHER users' clicks. When a createdByUserUID other than null or
    // 0 is supplied, additionally restrict to the activity rows whose short code
    // the user OWNS, resolved via a subquery on tblShortURLs (shortCode is
    // unique per org — UQ_shortcode_org — so a '[default]' user sees only their
    // own links). G2ML_ANALYTICS_OWNER_NOBODY therefore matches no link at all.
    // Uses IDX_url_creator (createdByUserUID). Callers pass null for a real org,
    // which keeps the existing org-wide behaviour unchanged.
    if ($createdByUserUID !== null && $createdByUserUID !== 0)
    {
        $conditions[] = '`shortCode` IN (SELECT `shortCode` FROM `tblShortURLs` WHERE `orgHandle` = ? AND `createdByUserUID` = ?)';
        $types        = $types . 'si';
        $params[]     = $orgHandle;
        $params[]     = $createdByUserUID;
    }

    return [
        'where'  => implode(' AND ', $conditions),
        'types'  => $types,
        'params' => $params,
    ];
}

/**
 * The same scope as _g2ml_analyticsClickWhere(), for tblDailyClickCounts
 * (#256). A daily row has a date and no time, so the range takes every UTC
 * day from the day $from falls on to the day $to falls on.
 *
 * @param  string      $orgHandle         The organisation to scope to (trusted source only).
 * @param  string|null $shortCode         A specific short code within that org, or null for org-wide.
 * @param  string      $from              Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to                Inclusive range end, 'Y-m-d H:i:s'.
 * @param  int|null    $createdByUserUID  As for _g2ml_analyticsClickWhere().
 * @return array{where: string, types: string, params: array<int, mixed>}
 */
function _g2ml_analyticsDailyWhere(string $orgHandle, ?string $shortCode, string $from, string $to, ?int $createdByUserUID = null): array
{
    $conditions = [
        '`orgHandle` = ?',
        '`statDate` >= DATE(?)',
        '`statDate` <= DATE(?)',
    ];

    // Start with the organisation and the two dates, each bound as text.
    $types  = 'sss';
    $params = [$orgHandle, $from, $to];

    // When a short code was given, narrow the totals to that one link.
    if ($shortCode !== null && $shortCode !== '')
    {
        $conditions[] = '`shortCode` = ?';
        $types        = $types . 's';
        $params[]     = $shortCode;
    }

    // #165: the same per-user scope as the log queries (see above).
    if ($createdByUserUID !== null && $createdByUserUID !== 0)
    {
        $conditions[] = '`shortCode` IN (SELECT `shortCode` FROM `tblShortURLs` WHERE `orgHandle` = ? AND `createdByUserUID` = ?)';
        $types        = $types . 'si';
        $params[]     = $orgHandle;
        $params[]     = $createdByUserUID;
    }

    return [
        'where'  => implode(' AND ', $conditions),
        'types'  => $types,
        'params' => $params,
    ];
}

/**
 * Write one line to the error log when the daily counts cannot be read, so a
 * count that has quietly fallen back to the log rows alone is visible. The
 * figure is also counted as unreadable, so the API does not give it (#434).
 *
 * @param  string $where  Which function was reading.
 * @return void
 */
function _g2ml_analyticsDailyReadFailed(string $where): void
{
    g2ml_serverLog('[Go2My.Link] ERROR: ' . $where . ' could not read tblDailyClickCounts, so clicks from visitors who asked not to be tracked were left out of this count. Has migration 050 been run?');
    _g2ml_analyticsNoteUnreadable(); // Incomplete: the API answers 503, the dashboard shows it (#434).
}

// ============================================================================
// 🚫 Unreadable figures (#434)
// ============================================================================
// The query functions below answer zeros or an empty list when the database
// cannot be read, which the dashboard relies on. The API must not pass that off
// as "no clicks", so each such answer is also counted here.
// ============================================================================

/**
 * How many figures have been answered as zero or empty because a read failed.
 *
 * @return int
 */
function g2ml_analyticsUnreadableCount(): int
{
    if (!isset($GLOBALS['_g2ml_analytics_unreadable'])) // Nothing has failed yet.
    {
        return 0;
    }

    return (int) $GLOBALS['_g2ml_analytics_unreadable']; // The count so far.
}

/**
 * Count one figure that could not be read.
 *
 * @return void
 */
function _g2ml_analyticsNoteUnreadable(): void
{
    $GLOBALS['_g2ml_analytics_unreadable'] = g2ml_analyticsUnreadableCount() + 1; // One more.
}

// ============================================================================
// ➕ g2ml_analyticsCountUnloggedClick() — the redirect's daily count (#256)
// ============================================================================

/**
 * Add 1 to today's (UTC) count for a link, for a click that wrote no
 * activity-log row. Called by the redirect (web/G2My.Link/public_html/index.php)
 * when the visitor asked not to be tracked, when activity logging is off, or
 * when the log row could not be written.
 *
 * WHAT IS STORED: the organisation, the short code, the date and a number.
 * Nothing about the visitor: no IP address, location, browser, device,
 * referring page or time of day, and no lookup is made (#243 decision 30,
 * D-044).
 *
 * ONE STATEMENT, ON THE PRIMARY KEY, SO THE REDIRECT STAYS FAST. A popular
 * link updates the same row all day; InnoDB holds that row's lock only for
 * this one statement.
 *
 * NEVER STOPS A REDIRECT. Every failure (no database, no table, a value too
 * long) is written to the error log and answered false. Nothing is thrown.
 *
 * @param  string|null $orgHandle  The organisation that owns the link.
 * @param  string|null $shortCode  The short code that was followed.
 * @return bool                    True when the count was added.
 */
function g2ml_analyticsCountUnloggedClick(?string $orgHandle, ?string $shortCode): bool
{
    if ($orgHandle === null || $orgHandle === '' || $shortCode === null || $shortCode === '')
    {
        return false;
    }

    // Add one to today's count for this link; the first click of the day creates the row.
    try
    {
        $affected = dbUpdate(
            'INSERT INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`, `unloggedClicks`) '
            . 'VALUES (?, ?, UTC_DATE(), 1) '
            . 'ON DUPLICATE KEY UPDATE `unloggedClicks` = `unloggedClicks` + 1',
            'ss',
            [$orgHandle, $shortCode]
        );
    }
    catch (\Throwable $countError)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: the daily click count could not be added (' . get_class($countError) . ').');

        // The count was not added.
        return false;
    }

    // -1 is what a failed statement reports when errors are not thrown.
    if ($affected === false || $affected < 0)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: the daily click count could not be added; the visitor was still sent on.');

        // The count was not added, and the visitor is still sent on.
        return false;
    }

    return true;
}

// ============================================================================
// 📈 g2ml_analyticsClicksOverTime() — time series
// ============================================================================

/**
 * Aggregate click counts into a time series, bucketed by day/week/month.
 *
 * @param  string      $orgHandle  The organisation to scope to.
 * @param  string|null $shortCode  A specific short code within that org, or null for org-wide.
 * @param  string      $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @param  string      $bucket     'day' (default), 'week', or 'month'.
 * @return array<int, array{bucket: string, clicks: int}>  Ordered ascending by bucket.
 */
function g2ml_analyticsClicksOverTime(string $orgHandle, ?string $shortCode, string $from, string $to, string $bucket = 'day', ?int $createdByUserUID = null): array
{
    $bucketFormat = _g2ml_analyticsBucketFormat($bucket);
    $whereClause  = _g2ml_analyticsClickWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);
    $dailyWhere   = _g2ml_analyticsDailyWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);

    // The query for the logged clicks, grouped by date bucket.
    $logSql = 'SELECT DATE_FORMAT(`createdAt`, ?) AS `bucketLabel`, COUNT(*) AS `clicks` '
        . 'FROM `tblActivityLog` '
        . 'WHERE ' . $whereClause['where'] . ' '
        . 'GROUP BY `bucketLabel`';

    // The detailed rows and the day's totals (#256) in ONE statement, so a
    // purge that moves a day from one to the other is seen before or after,
    // never half way.
    $rows = dbSelect(
        'SELECT `combined`.`bucketLabel`, SUM(`combined`.`clicks`) AS `clicks` FROM ('
        . $logSql
        . ' UNION ALL '
        . 'SELECT DATE_FORMAT(`statDate`, ?) AS `bucketLabel`, SUM(`unloggedClicks` + `purgedClicks`) AS `clicks` '
        . 'FROM `tblDailyClickCounts` '
        . 'WHERE ' . $dailyWhere['where'] . ' '
        . 'GROUP BY `bucketLabel`'
        . ') AS `combined` '
        . 'GROUP BY `combined`.`bucketLabel` '
        . 'ORDER BY `combined`.`bucketLabel` ASC',
        's' . $whereClause['types'] . 's' . $dailyWhere['types'],
        array_merge([$bucketFormat], $whereClause['params'], [$bucketFormat], $dailyWhere['params'])
    );

    if ($rows === false)
    {
        // Most likely the daily table is missing: the log rows alone.
        _g2ml_analyticsDailyReadFailed('g2ml_analyticsClicksOverTime');

        // Read the logged rows alone.
        $rows = dbSelect(
            $logSql . ' ORDER BY `bucketLabel` ASC',
            's' . $whereClause['types'],
            array_merge([$bucketFormat], $whereClause['params'])
        );
    }

    // If that read failed as well, there is nothing to show.
    if ($rows === false)
    {
        _g2ml_analyticsNoteUnreadable(); // The API answers 503 rather than an empty list (#434).
        return [];
    }

    // The list of date buckets with their click counts.
    $series = [];

    // Go through each bucket the database returned.
    foreach ($rows as $row)
    {
        if ((int) $row['clicks'] <= 0)
        {
            continue;
        }

        // Keep the bucket and its click count.
        $series[] = [
            'bucket' => (string) $row['bucketLabel'],
            'clicks' => (int) $row['clicks'],
        ];
    }

    return $series;
}

// ============================================================================
// 🔢 g2ml_analyticsTotals() — total clicks + distinct-IP approx + bot/human split
// ============================================================================

/**
 * Aggregate total clicks, a distinct-IP approximation, and a bot-vs-human
 * split over a date range.
 *
 * "Distinct-IP approx" is a COUNT(DISTINCT ipAddress) over the SAME rows the
 * other totals count — it is an approximation of unique visitors, not a
 * deduplicated-visitor metric (no visitor/device fingerprinting exists in
 * this schema), and is named accordingly in the return shape.
 *
 * totalClicks includes totalOnlyClicks (#256): clicks counted in the day's
 * total only, with no other details (the visitor asked not to be tracked,
 * logging was off, or the purge later deleted the click's log row). They are
 * not in botClicks, humanClicks, unknownClicks or uniqueIPs, because nothing
 * is known about who made them.
 *
 * @param  string      $orgHandle  The organisation to scope to.
 * @param  string|null $shortCode  A specific short code within that org, or null for org-wide.
 * @param  string      $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @return array{totalClicks: int, uniqueIPs: int, botClicks: int, humanClicks: int, unknownClicks: int, totalOnlyClicks: int}
 */
function g2ml_analyticsTotals(string $orgHandle, ?string $shortCode, string $from, string $to, ?int $createdByUserUID = null): array
{
    $whereClause = _g2ml_analyticsClickWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);
    $dailyWhere  = _g2ml_analyticsDailyWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);

    // The counts taken from the logged click rows: all clicks, distinct addresses, bots, humans and unknown.
    $logColumns = 'COUNT(*) AS `loggedClicks`, '
        . 'COUNT(DISTINCT `ipAddress`) AS `uniqueIPs`, '
        . 'SUM(CASE WHEN `isBot` = 1 THEN 1 ELSE 0 END) AS `botClicks`, '
        . 'SUM(CASE WHEN `isBot` = 0 THEN 1 ELSE 0 END) AS `humanClicks`, '
        . 'SUM(CASE WHEN `isBot` IS NULL THEN 1 ELSE 0 END) AS `unknownClicks`';

    // The detailed rows and the day's totals (#256) in ONE statement, so a
    // purge that moves a day from one to the other is seen before or after,
    // never half way. The daily part is the first placeholder group because
    // it comes first in the text.
    $row = dbSelectOne(
        'SELECT (SELECT COALESCE(SUM(`unloggedClicks` + `purgedClicks`), 0) FROM `tblDailyClickCounts` WHERE ' . $dailyWhere['where'] . ') AS `totalOnlyClicks`, '
        . $logColumns . ' '
        . 'FROM `tblActivityLog` '
        . 'WHERE ' . $whereClause['where'],
        $dailyWhere['types'] . $whereClause['types'],
        array_merge($dailyWhere['params'], $whereClause['params'])
    );

    if ($row === false)
    {
        // Most likely the daily table is missing: the log rows alone.
        _g2ml_analyticsDailyReadFailed('g2ml_analyticsTotals');

        // Read the logged rows alone, with no daily totals.
        $row = dbSelectOne(
            'SELECT 0 AS `totalOnlyClicks`, ' . $logColumns . ' FROM `tblActivityLog` WHERE ' . $whereClause['where'],
            $whereClause['types'],
            $whereClause['params']
        );
    }

    // If no row came back or the database failed, report zero for everything.
    if ($row === null || $row === false)
    {
        if ($row === false) // A read failure, not an empty range.
        {
            _g2ml_analyticsNoteUnreadable(); // The API answers 503 rather than zeros (#434).
        }

        // Every figure is zero.
        return [
            'totalClicks'     => 0,
            'uniqueIPs'       => 0,
            'botClicks'       => 0,
            'humanClicks'     => 0,
            'unknownClicks'   => 0,
            'totalOnlyClicks' => 0,
        ];
    }

    return [
        'totalClicks'     => (int) $row['loggedClicks'] + (int) $row['totalOnlyClicks'],
        'uniqueIPs'       => (int) $row['uniqueIPs'],
        'botClicks'       => (int) $row['botClicks'],
        'humanClicks'     => (int) $row['humanClicks'],
        'unknownClicks'   => (int) $row['unknownClicks'],
        'totalOnlyClicks' => (int) $row['totalOnlyClicks'],
    ];
}

// ============================================================================
// 🏆 g2ml_analyticsTopLinks() — top short codes by clicks, org-wide
// ============================================================================

/**
 * Rank an organisation's short codes by click count over a date range.
 *
 * Always org-wide (there is no $shortCode parameter — ranking a single code
 * against itself is meaningless); use g2ml_analyticsTotals() for a single
 * code's own totals.
 *
 * @param  string $orgHandle  The organisation to scope to.
 * @param  string $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @param  int    $limit      Maximum rows to return (default 10, clamped 1-100).
 * @param  int|null $createdByUserUID  Rank only links this user made; null or 0 means no
 *                             limit, -1 (G2ML_ANALYTICS_OWNER_NOBODY) means nobody's.
 * @return array<int, array{shortCode: string, clicks: int}>  Ordered descending by clicks.
 */
function g2ml_analyticsTopLinks(string $orgHandle, string $from, string $to, int $limit = 10, ?int $createdByUserUID = null): array
{
    $clampedLimit = _g2ml_analyticsClampLimit($limit, 10, 100);

    // #165: this function builds its SQL directly (not via the shared WHERE
    // builder), so it applies the same per-user scope inline. See
    // _g2ml_analyticsClickWhere() for the rationale.
    $userScopeSql = '';
    $types        = 'sss';
    $params       = [$orgHandle, $from, $to];

    // A user number limits the ranking to links that user owns; null or 0 means no limit.
    if ($createdByUserUID !== null && $createdByUserUID !== 0)
    {
        $userScopeSql = 'AND `shortCode` IN (SELECT `shortCode` FROM `tblShortURLs` WHERE `orgHandle` = ? AND `createdByUserUID` = ?) ';
        $types        = $types . 'si';
        $params[]     = $orgHandle;
        $params[]     = $createdByUserUID;
    }

    // The query for the logged clicks of each short code.
    $logSql = 'SELECT `shortCode`, COUNT(*) AS `clicks` '
        . 'FROM `tblActivityLog` '
        . "WHERE `logAction` = 'redirect' AND `logStatus` = 'success' "
        . 'AND `orgHandle` = ? AND `createdAt` >= ? AND `createdAt` <= ? '
        . 'AND `shortCode` IS NOT NULL '
        . $userScopeSql
        . 'GROUP BY `shortCode`';

    // The ranking adds the clicks counted in the day's total only (#256), so
    // a link most of whose visitors asked not to be tracked is still ranked
    // by all its clicks. Both halves are grouped by short code, then added.
    $dailyWhere = _g2ml_analyticsDailyWhere($orgHandle, null, $from, $to, $createdByUserUID);

    // Add the logged clicks to the daily totals for each short code, most clicks first, up to the limit.
    $combinedSql = 'SELECT `combined`.`shortCode`, SUM(`combined`.`clicks`) AS `clicks` FROM ('
        . $logSql
        . ' UNION ALL '
        . 'SELECT `shortCode`, SUM(`unloggedClicks` + `purgedClicks`) AS `clicks` '
        . 'FROM `tblDailyClickCounts` '
        . 'WHERE ' . $dailyWhere['where'] . ' '
        . 'GROUP BY `shortCode`'
        . ') AS `combined` '
        . 'GROUP BY `combined`.`shortCode` '
        . 'ORDER BY `clicks` DESC '
        . 'LIMIT ?';

    // Run the combined query.
    $rows = dbSelect(
        $combinedSql,
        $types . $dailyWhere['types'] . 'i',
        array_merge($params, $dailyWhere['params'], [$clampedLimit])
    );

    if ($rows === false)
    {
        // Most likely the daily table is missing: rank by the log alone.
        _g2ml_analyticsDailyReadFailed('g2ml_analyticsTopLinks');

        // Rank by the logged rows alone.
        $rows = dbSelect(
            $logSql . ' ORDER BY `clicks` DESC LIMIT ?',
            $types . 'i',
            array_merge($params, [$clampedLimit])
        );
    }

    // If that failed as well, there is no ranking.
    if ($rows === false)
    {
        _g2ml_analyticsNoteUnreadable(); // The API answers 503 rather than an empty list (#434).
        return [];
    }

    // The list of short codes with their click counts.
    $topLinks = [];

    // Keep each short code with its click count.
    foreach ($rows as $row)
    {
        $topLinks[] = [
            'shortCode' => (string) $row['shortCode'],
            'clicks'    => (int) $row['clicks'],
        ];
    }

    return $topLinks;
}

// ============================================================================
// 🧩 g2ml_analyticsBreakdown() — group by a whitelisted dimension
// ============================================================================

/**
 * Break clicks down by a single whitelisted dimension (browser, OS, device
 * type, referrer, scan source, or country).
 *
 * The dimension name is resolved through _g2ml_analyticsDimensionColumn()
 * FIRST; an unrecognised dimension returns an empty array rather than ever
 * reaching SQL text. Once resolved, the column name is one of exactly six
 * fixed literal strings — it is never derived from arbitrary client input.
 *
 * @param  string      $orgHandle  The organisation to scope to.
 * @param  string|null $shortCode  A specific short code within that org, or null for org-wide.
 * @param  string      $dimension  One of g2ml_analyticsValidDimensions().
 * @param  string      $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @param  int         $limit      Maximum distinct values to return (clamped 1-100).
 * @return array<int, array{value: string, clicks: int}>  Ordered descending by clicks; empty when $dimension is not whitelisted.
 */
function g2ml_analyticsBreakdown(string $orgHandle, ?string $shortCode, string $dimension, string $from, string $to, int $limit = 10, ?int $createdByUserUID = null): array
{
    $column = _g2ml_analyticsDimensionColumn($dimension);

    // A dimension that is not in the fixed list gives an empty result.
    if ($column === null)
    {
        return [];
    }

    // Keep the limit between 1 and 100 and build the click filter.
    $clampedLimit = _g2ml_analyticsClampLimit($limit, 10, 100);
    $whereClause  = _g2ml_analyticsClickWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);

    // The query for the chosen column; its name came from the fixed list, so it is safe in the query text.
    $sql = 'SELECT `' . $column . '` AS dimensionValue, COUNT(*) AS clicks '
        . 'FROM tblActivityLog '
        . 'WHERE ' . $whereClause['where'] . ' '
        . 'AND `' . $column . '` IS NOT NULL '
        . 'GROUP BY `' . $column . '` '
        . 'ORDER BY clicks DESC '
        . 'LIMIT ?';

    // Bind the filter values and the limit.
    $types  = $whereClause['types'] . 'i';
    $params = array_merge($whereClause['params'], [$clampedLimit]);

    // Run the query.
    $rows = dbSelect($sql, $types, $params);

    // On a database failure there is nothing to show.
    if ($rows === false)
    {
        _g2ml_analyticsNoteUnreadable(); // The API answers 503 rather than an empty list (#434).
        return [];
    }

    // The list of values with their click counts.
    $breakdown = [];

    // Keep each value with its click count.
    foreach ($rows as $row)
    {
        $breakdown[] = [
            'value'  => (string) $row['dimensionValue'],
            'clicks' => (int) $row['clicks'],
        ];
    }

    return $breakdown;
}

// ============================================================================
// 🔗 g2ml_analyticsScanSources() — CueRCode dynamic-QR scan attribution (#145)
// ============================================================================

/**
 * Count clicks attributed to each scan source (currently only 'qr', written
 * by the Component B redirect hot path when a CueRCode-tagged scan is
 * detected — see web/G2My.Link/_functions/redirect_resolver.php and
 * web/G2My.Link/public_html/index.php). A normal (non-QR) click has
 * scanSource = NULL and is excluded here, same as g2ml_analyticsBreakdown()
 * with dimension='scanSource' would exclude it.
 *
 * @param  string      $orgHandle  The organisation to scope to.
 * @param  string|null $shortCode  A specific short code within that org, or null for org-wide.
 * @param  string      $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string      $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @return array<int, array{scanSource: string, scans: int}>  Ordered descending by scans.
 */
function g2ml_analyticsScanSources(string $orgHandle, ?string $shortCode, string $from, string $to, ?int $createdByUserUID = null): array
{
    $whereClause = _g2ml_analyticsClickWhere($orgHandle, $shortCode, $from, $to, $createdByUserUID);

    // The query for the scans of each scan source, most scans first.
    $sql = 'SELECT scanSource, COUNT(*) AS scans '
        . 'FROM tblActivityLog '
        . 'WHERE ' . $whereClause['where'] . ' '
        . 'AND scanSource IS NOT NULL '
        . 'GROUP BY scanSource '
        . 'ORDER BY scans DESC';

    // Run the query.
    $rows = dbSelect($sql, $whereClause['types'], $whereClause['params']);

    // On a database failure there is nothing to show.
    if ($rows === false)
    {
        _g2ml_analyticsNoteUnreadable(); // The API answers 503 rather than an empty list (#434).
        return [];
    }

    // The list of scan sources with their scan counts.
    $scanSources = [];

    // Keep each scan source with its scan count.
    foreach ($rows as $row)
    {
        $scanSources[] = [
            'scanSource' => (string) $row['scanSource'],
            'scans'      => (int) $row['scans'],
        ];
    }

    return $scanSources;
}

// ============================================================================
// 🔑 g2ml_analyticsApiKeyUsage() — per-API-key request counts (#40 descope)
// ============================================================================

/**
 * Count tblAPIRequestLog rows per API key, scoped to an organisation.
 *
 * Org-scoped via an INNER JOIN to tblAPIKeys on k.orgHandle = ? — this means
 * an $apiKeyUID belonging to a DIFFERENT organisation than $orgHandle can
 * never leak that other org's usage: the join simply returns zero rows,
 * mirroring the BOLA guard used by g2ml_apiRevokeKey() (api_auth.php).
 *
 * @param  string   $orgHandle  The organisation to scope to.
 * @param  int|null $apiKeyUID  A specific key within that org, or null for every key in the org.
 * @param  string   $from       Inclusive range start, 'Y-m-d H:i:s'.
 * @param  string   $to         Inclusive range end, 'Y-m-d H:i:s'.
 * @return array<int, array{apiKeyUID: int, keyName: string, apiKeyPrefix: string, requestCount: int, successCount: int, errorCount: int}>
 *                              Ordered descending by requestCount.
 */
function g2ml_analyticsApiKeyUsage(string $orgHandle, ?int $apiKeyUID, string $from, string $to): array
{
    $conditions = [
        'k.orgHandle = ?',
        'r.createdAt >= ?',
        'r.createdAt <= ?',
    ];

    // Start with the organisation and the two dates, each bound as text.
    $types  = 'sss';
    $params = [$orgHandle, $from, $to];

    // When one key was given, narrow the counts to that key.
    if ($apiKeyUID !== null && $apiKeyUID > 0)
    {
        $conditions[] = 'k.apiKeyUID = ?';
        $types        = $types . 'i';
        $params[]     = $apiKeyUID;
    }

    // Join the conditions with AND.
    $whereSQL = implode(' AND ', $conditions);

    // The query counts each key's requests, successes (200 to 299) and errors (400 and above), busiest key first.
    $sql = 'SELECT k.apiKeyUID, k.keyName, k.apiKeyPrefix, '
        . 'COUNT(r.requestUID) AS requestCount, '
        . 'SUM(CASE WHEN r.responseCode >= 200 AND r.responseCode < 300 THEN 1 ELSE 0 END) AS successCount, '
        . 'SUM(CASE WHEN r.responseCode >= 400 THEN 1 ELSE 0 END) AS errorCount '
        . 'FROM tblAPIKeys k '
        . 'INNER JOIN tblAPIRequestLog r ON r.apiKeyUID = k.apiKeyUID '
        . 'WHERE ' . $whereSQL . ' '
        . 'GROUP BY k.apiKeyUID, k.keyName, k.apiKeyPrefix '
        . 'ORDER BY requestCount DESC';

    // Run the query.
    $rows = dbSelect($sql, $types, $params);

    // On a database failure there is nothing to show.
    if ($rows === false)
    {
        return [];
    }

    // The list of keys with their request counts.
    $usage = [];

    // Keep each key with its counts.
    foreach ($rows as $row)
    {
        $usage[] = [
            'apiKeyUID'    => (int) $row['apiKeyUID'],
            'keyName'      => (string) $row['keyName'],
            'apiKeyPrefix' => (string) $row['apiKeyPrefix'],
            'requestCount' => (int) $row['requestCount'],
            'successCount' => (int) $row['successCount'],
            'errorCount'   => (int) $row['errorCount'],
        ];
    }

    return $usage;
}

// ============================================================================
// 📊 Dashboard UI helpers (#42) — date-range presets, NOT part of the #41
// aggregate contract above
// ============================================================================
// The functions above (g2ml_analyticsClicksOverTime() through
// g2ml_analyticsApiKeyUsage()) are the tested #41 data layer and are
// UNCHANGED by this section. Everything below is pure, DB-free glue added
// for the #42 dashboard page
// (web/Go2My.Link/_admin/public_html/pages/analytics/index.php): turning its
// ?range=/?from=/?to= query parameters into the 'Y-m-d H:i:s' from/to pair
// every function above expects, plus picking a sensible clicks-over-time
// bucket for the chosen span.
//
// Unlike _g2ml_apiAnalyticsResolveRange() (the API's date-parameter
// validator in
// web/Go2My.Link/public_html/api/v1/handlers/analytics.php), these
// functions never throw: a dashboard page degrades to a safe default on bad
// input instead of failing the request, matching the tolerant style already
// used by web/Go2My.Link/_admin/public_html/pages/links/index.php (an
// unrecognised ?filter= value there silently falls back rather than
// erroring).
// ============================================================================

/**
 * Parse a strict 'YYYY-MM-DD' date-only string into a normalised
 * 'YYYY-MM-DD' string, validating it names a real calendar date — or null
 * when absent/malformed. Internal to
 * g2ml_analyticsDashboardResolveRange(); not part of the public contract.
 *
 * @param  string|null $raw
 * @return string|null
 */
function _g2ml_analyticsDashboardParseDateOnly(?string $raw): ?string
{
    if ($raw === null)
    {
        return null;
    }

    // Remove blank characters (spaces, tabs, line breaks) from either end.
    $trimmedValue = trim($raw);

    // The text must be a year, month and day in the form YYYY-MM-DD.
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmedValue, $matches) !== 1)
    {
        return null;
    }

    // Split out the year, month and day as numbers.
    $year  = (int) $matches[1];
    $month = (int) $matches[2];
    $day   = (int) $matches[3];

    // A date that does not exist, such as 30 February, is refused.
    if (!checkdate($month, $day, $year))
    {
        return null;
    }

    return $trimmedValue;
}

/**
 * Resolve the analytics DASHBOARD's date-range UI parameters (?range=,
 * ?from=, ?to=) into a validated from/to/rangeDays/rangeLabel tuple, in the
 * same 'Y-m-d H:i:s' shape every function above expects.
 *
 * ?range= is one of '7'|'30'|'90' (unrecognised or absent falls back to
 * '30'). ?from=/?to= (both strict 'YYYY-MM-DD') override the preset with a
 * custom range WHEN both are present, well-formed, and from <= to; the
 * custom span is clamped to a maximum of 366 days (anchored at "to") so a
 * single dashboard load cannot request an unbounded date range. Any other
 * combination — only one of the two present, either malformed, or from
 * after to — is ignored entirely and the preset applies instead.
 *
 * @param  string|null $rangeParam  Raw ?range= value, or null when absent.
 * @param  string|null $fromParam   Raw ?from= value ('YYYY-MM-DD'), or null when absent.
 * @param  string|null $toParam     Raw ?to= value ('YYYY-MM-DD'), or null when absent.
 * @return array{from: string, to: string, rangeDays: int, rangeLabel: string}
 */
function g2ml_analyticsDashboardResolveRange(?string $rangeParam, ?string $fromParam, ?string $toParam): array
{
    $nowTimestamp = time();
    $to           = gmdate('Y-m-d H:i:s', $nowTimestamp);

    // The two custom dates, when they are valid dates.
    $customFromDate = _g2ml_analyticsDashboardParseDateOnly($fromParam);
    $customToDate   = _g2ml_analyticsDashboardParseDateOnly($toParam);

    // A custom range needs both dates.
    if ($customFromDate !== null && $customToDate !== null)
    {
        $customFromTimestamp = strtotime($customFromDate . ' 00:00:00');
        $customToTimestamp   = strtotime($customToDate . ' 23:59:59');

        // Use the custom range only when both times were read and the start is not after the end.
        if ($customFromTimestamp !== false && $customToTimestamp !== false && $customFromTimestamp <= $customToTimestamp)
        {
            $maxSpanSeconds = 366 * 24 * 60 * 60;

            // A range longer than 366 days is cut to 366 days, counting back from the end.
            if (($customToTimestamp - $customFromTimestamp) > $maxSpanSeconds)
            {
                $customFromTimestamp = $customToTimestamp - $maxSpanSeconds;
            }

            // The number of days the range covers, rounded up.
            $customRangeDays = (int) ceil(($customToTimestamp - $customFromTimestamp) / (24 * 60 * 60));

            // Hand back the custom range.
            return [
                'from'       => gmdate('Y-m-d H:i:s', $customFromTimestamp),
                'to'         => gmdate('Y-m-d H:i:s', $customToTimestamp),
                'rangeDays'  => max(1, $customRangeDays),
                'rangeLabel' => 'custom',
            ];
        }
    }

    // Otherwise use a preset of 7, 30 or 90 days, with 30 as the default.
    $validPresets = ['7', '30', '90'];
    $preset       = '30';

    // Take the requested preset only when it is one of the three.
    if ($rangeParam !== null && in_array($rangeParam, $validPresets, true))
    {
        $preset = $rangeParam;
    }

    // The preset's number of days, counted back from now.
    $presetRangeDays = (int) $preset;
    $fromTimestamp   = $nowTimestamp - ($presetRangeDays * 24 * 60 * 60);

    return [
        'from'       => gmdate('Y-m-d H:i:s', $fromTimestamp),
        'to'         => $to,
        'rangeDays'  => $presetRangeDays,
        'rangeLabel' => $preset,
    ];
}

/**
 * What the dashboard has to tell the person because it is not showing what
 * they asked for (#293). Pure. The plan's own limit has its own notice and is
 * not repeated here.
 *
 * @param  string|null $rangeParam  Raw ?range= value, or null when absent.
 * @param  string|null $fromParam   Raw ?from= value, or null when absent.
 * @param  string|null $toParam     Raw ?to= value, or null when absent.
 * @return array<int, string>       Any of:
 *                                  'dates_unusable'  dates were given but could
 *                                                    not be used;
 *                                  'dates_shortened' the span was cut to 366 days;
 *                                  'preset_unknown'  ?range= is not one on offer.
 */
function g2ml_analyticsDashboardRangeProblems(?string $rangeParam, ?string $fromParam, ?string $toParam): array
{
    $fromText = trim((string) $fromParam);
    $toText   = trim((string) $toParam);

    // Custom dates are checked first, because they take priority over the preset.
    if ($fromText !== '' || $toText !== '')
    {
        $from = _g2ml_analyticsDashboardParseDateOnly($fromText);
        $to   = _g2ml_analyticsDashboardParseDateOnly($toText);

        // The text compare is safe: both are strict YYYY-MM-DD.
        if ($from === null || $to === null || strcmp($from, $to) > 0)
        {
            return ['dates_unusable'];
        }

        // The number of seconds the custom range covers.
        $span = (int) strtotime($to . ' 23:59:59') - (int) strtotime($from . ' 00:00:00');

        // A range over 366 days will be shortened.
        if ($span > 366 * 24 * 60 * 60)
        {
            return ['dates_shortened'];
        }

        // The custom dates are usable as given.
        return [];
    }

    // A preset that is not 7, 30 or 90 will be replaced by the default.
    if ($rangeParam !== null && !in_array($rangeParam, ['7', '30', '90'], true))
    {
        return ['preset_unknown'];
    }

    return [];
}

/**
 * Choose a sensible clicks-over-time bucket for the dashboard's chosen
 * range span, so a 90-day (or wider, custom) range does not render 90+
 * individual daily points on the line chart. This always returns a member
 * of the bucket whitelist enforced by _g2ml_analyticsBucketFormat() above —
 * it is a UI convenience layered on top, not a second whitelist.
 *
 * @param  int $rangeDays
 * @return string  One of 'day', 'week', 'month'.
 */
function g2ml_analyticsDashboardBucketForRangeDays(int $rangeDays): string
{
    if ($rangeDays <= 45)
    {
        return 'day';
    }

    // Up to 180 days is shown by the week.
    if ($rangeDays <= 180)
    {
        return 'week';
    }

    return 'month';
}

// ============================================================================
// 🗓️ The statistics window: how far back a plan may look (#259, D-025)
// ============================================================================
// Each plan may SEE only so many days of statistics. Everything is still
// stored: nothing in this section writes or deletes.
//
// The number is the registry feature below (tblFeatures, tblTierFeatures), read
// with g2ml_featureLimitOrFallback(), so it is the same with the pricing engine off or on
// and no plan name is written in the code. NULL means no limit.
//
// WHO GETS WHAT
//   - People in no organisation ('[default]') get the Free plan's window.
//   - Global administrators have no limit, signed in or (for the API) as the
//     key's owner.
//   - If the plan cannot be read, only the shortest window, 30 days, is shown
//     and country figures are hidden (decision D-045). This differs on purpose
//     from limits on creating things, which allow on a fault (#146, D-037).
//
// COUNTRY FIGURES are shown only on a plan with the registry feature
// 'analytics.geo_country' (decision D-046).
//
// EVERY PLACE THAT SHOWS STATISTICS MUST CALL THIS. The query functions above
// do not apply the window or the country rule themselves.
// ============================================================================

/**
 * The registry names of the window and of the country figures.
 */
const G2ML_ANALYTICS_WINDOW_FEATURE  = 'analytics.retention_days';
const G2ML_ANALYTICS_COUNTRY_FEATURE = 'analytics.geo_country';

/**
 * The window used when the plan cannot be read (D-045).
 */
const G2ML_ANALYTICS_FAULT_WINDOW_DAYS = 30;

/**
 * Is this person a global administrator? A failed lookup answers no.
 *
 * @param  int|null $userUID
 * @return bool
 */
function _g2ml_analyticsIsGlobalAdmin(?int $userUID): bool
{
    if ($userUID === null || $userUID <= 0)
    {
        return false;
    }

    // The role that counts now: an expired grant gives nothing (#382).
    $row = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$userUID]);

    return is_array($row) && $row['role'] === 'GlobalAdmin';
}

/**
 * The organisation whose plan decides what is shown.
 *
 * @param  string $orgHandle
 * @return string  '' for a person in no organisation, which is the Free plan.
 */
function _g2ml_analyticsPlanHandle(string $orgHandle): string
{
    if ($orgHandle === '[default]')
    {
        return '';
    }

    return $orgHandle;
}

/**
 * How many days of statistics may be shown.
 *
 * @param  string   $orgHandle      The organisation whose statistics are shown;
 *                                  '[default]' for a person in no organisation.
 * @param  int|null $viewerUserUID  The person looking (for the API, the key's
 *                                  owner), so a global administrator is found
 *                                  when nobody is signed in.
 * @return int|null                 Days, or null for no limit.
 */
function g2ml_analyticsWindowDays(string $orgHandle, ?int $viewerUserUID): ?int
{
    if (_g2ml_analyticsIsGlobalAdmin($viewerUserUID))
    {
        return null;
    }

    // When the plan lookup is not loaded, say so in the server log and use the shortest window.
    if (!function_exists('g2ml_featureLimitOrFallback'))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: statistics window — entitlements.php is not loaded, so the shortest window was used for org: ' . $orgHandle);

        // Only the shortest window is shown.
        return G2ML_ANALYTICS_FAULT_WINDOW_DAYS;
    }

    return g2ml_featureLimitOrFallback(
        _g2ml_analyticsPlanHandle($orgHandle),
        G2ML_ANALYTICS_WINDOW_FEATURE,
        G2ML_ANALYTICS_FAULT_WINDOW_DAYS
    );
}

/**
 * May country figures be shown? A plan that cannot be read answers no.
 *
 * @param  string   $orgHandle      As for g2ml_analyticsWindowDays().
 * @param  int|null $viewerUserUID  As for g2ml_analyticsWindowDays().
 * @return bool
 */
function g2ml_analyticsCountryAllowed(string $orgHandle, ?int $viewerUserUID): bool
{
    if (_g2ml_analyticsIsGlobalAdmin($viewerUserUID))
    {
        return true;
    }

    // When the plan lookup is not loaded, say so in the server log and hide country figures.
    if (!function_exists('g2ml_featureAllowed'))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: country figures — entitlements.php is not loaded, so they were hidden for org: ' . $orgHandle);

        // Country figures are hidden.
        return false;
    }

    return g2ml_featureAllowed(_g2ml_analyticsPlanHandle($orgHandle), G2ML_ANALYTICS_COUNTRY_FEATURE);
}

/**
 * The oldest moment that may be shown: the start (UTC) of the day that was
 * $windowDays days ago. Pure.
 *
 * @param  int|null $windowDays    Days, or null for no limit. Below 0 counts as 0.
 * @param  int      $nowTimestamp  The current Unix time.
 * @return string|null             'Y-m-d 00:00:00', or null for no limit.
 */
function g2ml_analyticsEarliestAllowed(?int $windowDays, int $nowTimestamp): ?string
{
    if ($windowDays === null)
    {
        return null;
    }

    // A hundred years is the most that is worked out, so that a huge number
    // cannot produce a date the database cannot compare.
    $days = min(max(0, $windowDays), 36500);

    return gmdate('Y-m-d 00:00:00', $nowTimestamp - ($days * 86400));
}

/**
 * Is this a real date and time written exactly as 'Y-m-d H:i:s'?
 *
 * @param  string $value
 * @return bool
 */
function _g2ml_analyticsIsDateTime(string $value): bool
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));

    // A value that is not a date and time in exactly this form is refused.
    if ($parsed === false)
    {
        return false;
    }

    return $parsed->format('Y-m-d H:i:s') === $value;
}

/**
 * Shorten a requested date range to the plan's window. Pure.
 *
 * With a limit, a start that is too old, or is not a real date (the database
 * might read it as "the beginning of time"), becomes the oldest moment allowed.
 * A range that ends before that moment becomes an empty one, not an error.
 *
 * @param  string   $from          'Y-m-d H:i:s'
 * @param  string   $to            'Y-m-d H:i:s'
 * @param  int|null $windowDays    Days, or null for no limit.
 * @param  int      $nowTimestamp  The current Unix time.
 * @return array{from: string, to: string, clamped: bool, earliestAllowed: string|null}
 */
function g2ml_analyticsClampRangeToWindow(string $from, string $to, ?int $windowDays, int $nowTimestamp): array
{
    $earliest = g2ml_analyticsEarliestAllowed($windowDays, $nowTimestamp);
    $clamped  = false;

    // Only a plan with a limit changes the range.
    if ($earliest !== null)
    {
        if (!_g2ml_analyticsIsDateTime($from) || $from < $earliest)
        {
            $from    = $earliest;
            $clamped = true;
        }

        // A "to" that is not a valid date and time becomes now.
        if (!_g2ml_analyticsIsDateTime($to))
        {
            $to      = gmdate('Y-m-d H:i:s', $nowTimestamp);
            $clamped = true;
        }

        // A "to" before the earliest allowed date is moved up to it.
        if ($to < $earliest)
        {
            $to      = $earliest;
            $clamped = true;
        }
    }

    return [
        'from'            => $from,
        'to'              => $to,
        'clamped'         => $clamped,
        'earliestAllowed' => $earliest,
    ];
}

/**
 * Apply the window to a range from g2ml_analyticsDashboardResolveRange(), for
 * the dashboard and the CSV download. A shortened range is labelled 'custom',
 * so links built from it carry the shortened dates.
 *
 * @param  array    $range         from, to, rangeDays, rangeLabel.
 * @param  int|null $windowDays    Days, or null for no limit.
 * @param  int      $nowTimestamp  The current Unix time.
 * @return array                   The same keys, plus clamped and earliestAllowed.
 */
function g2ml_analyticsDashboardApplyWindow(array $range, ?int $windowDays, int $nowTimestamp): array
{
    $window = g2ml_analyticsClampRangeToWindow($range['from'], $range['to'], $windowDays, $nowTimestamp);

    // Copy the cut dates and the flags into the range.
    $range['from']            = $window['from'];
    $range['to']              = $window['to'];
    $range['clamped']         = $window['clamped'];
    $range['earliestAllowed'] = $window['earliestAllowed'];

    // When the range was cut, work out its new length in days.
    if ($window['clamped'] === true)
    {
        $spanSeconds         = (int) strtotime($window['to']) - (int) strtotime($window['from']);
        $range['rangeDays']  = max(1, (int) ceil($spanSeconds / 86400));
        $range['rangeLabel'] = 'custom';
    }

    return $range;
}

/**
 * Clicks on each of some links since a moment: the activity log's rows plus
 * the clicks counted in the day's total only (#256, D-044), so visitors who
 * asked not to be tracked, and times when logging was off, are included.
 * Used where a plan with a window may not be shown a link's all-time counter.
 * The daily numbers are taken from the day $since falls on; every window
 * starts at midnight, so that is exact for a window.
 *
 * The caller must already have checked that the person may see these links.
 *
 * @param  array<int, int> $urlUIDs
 * @param  string          $since    'Y-m-d H:i:s'
 * @return array<int, int>|null      urlUID => clicks; a link with none is
 *                                   absent. Null when the log query fails: a
 *                                   page then shows 0, never the all-time
 *                                   counter. If only the daily numbers cannot
 *                                   be read, the log counts are returned and
 *                                   the error log says so.
 */
function g2ml_analyticsLinkClicksSince(array $urlUIDs, string $since): ?array
{
    $counts = [];

    // In batches, so a person with very many links cannot exceed the number of
    // values one statement may hold. Each batch reads the detailed rows and
    // the day's totals in ONE statement, so a purge that moves a day from one
    // to the other is seen before or after, never half way.
    foreach (array_chunk(array_values($urlUIDs), 1000) as $batch)
    {
        $placeholders = implode(', ', array_fill(0, count($batch), '?'));
        $idTypes      = str_repeat('i', count($batch));

        // Read the click counts for this batch of links from the log and the daily totals together.
        $rows = dbSelect(
            'SELECT `combined`.`urlUID`, SUM(`combined`.`clicks`) AS `clicks` FROM ('
            . 'SELECT `s`.`urlUID`, COUNT(*) AS `clicks` '
            . 'FROM `tblShortURLs` AS `s` '
            . 'INNER JOIN `tblActivityLog` AS `a` ON `a`.`shortCode` = `s`.`shortCode` AND `a`.`orgHandle` = `s`.`orgHandle` '
            . "WHERE `a`.`logAction` = 'redirect' AND `a`.`logStatus` = 'success' AND `a`.`createdAt` >= ? "
            . 'AND `s`.`urlUID` IN (' . $placeholders . ') '
            . 'GROUP BY `s`.`urlUID` '
            . 'UNION ALL '
            . 'SELECT `s`.`urlUID`, SUM(`d`.`unloggedClicks` + `d`.`purgedClicks`) AS `clicks` '
            . 'FROM `tblShortURLs` AS `s` '
            . 'INNER JOIN `tblDailyClickCounts` AS `d` ON `d`.`shortCode` = `s`.`shortCode` AND `d`.`orgHandle` = `s`.`orgHandle` '
            . 'WHERE `d`.`statDate` >= DATE(?) '
            . 'AND `s`.`urlUID` IN (' . $placeholders . ') '
            . 'GROUP BY `s`.`urlUID`'
            . ') AS `combined` '
            . 'GROUP BY `combined`.`urlUID`',
            's' . $idTypes . 's' . $idTypes,
            array_merge([$since], $batch, [$since], $batch)
        );

        if (!is_array($rows))
        {
            // Most likely the daily table is missing: the log rows alone.
            _g2ml_analyticsDailyReadFailed('g2ml_analyticsLinkClicksSince');

            // Count from the log rows alone for the whole list.
            return _g2ml_analyticsLinkLogClicksSince($urlUIDs, $since);
        }

        // Keep each link that has at least one click.
        foreach ($rows as $row)
        {
            if ((int) $row['clicks'] > 0)
            {
                $counts[(int) $row['urlUID']] = (int) $row['clicks'];
            }
        }
    }

    return $counts;
}

/**
 * The activity-log rows alone, for g2ml_analyticsLinkClicksSince() when the
 * daily table cannot be read.
 *
 * @param  array<int, int> $urlUIDs
 * @param  string          $since    'Y-m-d H:i:s'
 * @return array<int, int>|null      urlUID => clicks, or null when a query fails.
 */
function _g2ml_analyticsLinkLogClicksSince(array $urlUIDs, string $since): ?array
{
    $counts = [];

    // In batches, so a person with very many links cannot exceed the number of
    // values one statement may hold.
    foreach (array_chunk(array_values($urlUIDs), 1000) as $batch)
    {
        $placeholders = implode(', ', array_fill(0, count($batch), '?'));
        $types        = 's' . str_repeat('i', count($batch));
        $params       = array_merge([$since], $batch);

        // Count the logged clicks for this batch of links.
        $rows = dbSelect(
            'SELECT `s`.`urlUID`, COUNT(*) AS `clicks` '
            . 'FROM `tblShortURLs` AS `s` '
            . 'INNER JOIN `tblActivityLog` AS `a` ON `a`.`shortCode` = `s`.`shortCode` AND `a`.`orgHandle` = `s`.`orgHandle` '
            . "WHERE `a`.`logAction` = 'redirect' AND `a`.`logStatus` = 'success' AND `a`.`createdAt` >= ? "
            . 'AND `s`.`urlUID` IN (' . $placeholders . ') '
            . 'GROUP BY `s`.`urlUID`',
            $types,
            $params
        );

        // A failed read gives no answer at all.
        if (!is_array($rows))
        {
            return null;
        }

        // Keep the count for each link.
        foreach ($rows as $row)
        {
            $counts[(int) $row['urlUID']] = (int) $row['clicks'];
        }
    }

    return $counts;
}

/**
 * Clicks since a moment on all the links one person created: the activity
 * log's rows plus the clicks counted in the day's total only (#256), as for
 * g2ml_analyticsLinkClicksSince().
 *
 * @param  int    $userUID
 * @param  string $since    'Y-m-d H:i:s'
 * @return int              0 when the log query fails.
 */
function g2ml_analyticsUserClicksSince(int $userUID, string $since): int
{
    $logPart = 'SELECT COUNT(*) '
        . 'FROM `tblShortURLs` AS `s` '
        . 'INNER JOIN `tblActivityLog` AS `a` ON `a`.`shortCode` = `s`.`shortCode` AND `a`.`orgHandle` = `s`.`orgHandle` '
        . "WHERE `s`.`createdByUserUID` = ? AND `a`.`logAction` = 'redirect' AND `a`.`logStatus` = 'success' AND `a`.`createdAt` >= ?";

    // Both parts in ONE statement, as for g2ml_analyticsLinkClicksSince().
    $row = dbSelectOne(
        'SELECT (' . $logPart . ') + ('
        . 'SELECT COALESCE(SUM(`d`.`unloggedClicks` + `d`.`purgedClicks`), 0) '
        . 'FROM `tblShortURLs` AS `s` '
        . 'INNER JOIN `tblDailyClickCounts` AS `d` ON `d`.`shortCode` = `s`.`shortCode` AND `d`.`orgHandle` = `s`.`orgHandle` '
        . 'WHERE `s`.`createdByUserUID` = ? AND `d`.`statDate` >= DATE(?)'
        . ') AS `clicks`',
        'isis',
        [$userUID, $since, $userUID, $since]
    );

    if ($row === false)
    {
        // Most likely the daily table is missing: the log rows alone.
        _g2ml_analyticsDailyReadFailed('g2ml_analyticsUserClicksSince');

        // Read the logged clicks alone.
        $row = dbSelectOne('SELECT (' . $logPart . ') AS `clicks`', 'is', [$userUID, $since]);
    }

    // A failed read counts as zero clicks.
    if (!is_array($row))
    {
        return 0;
    }

    return (int) $row['clicks'];
}
