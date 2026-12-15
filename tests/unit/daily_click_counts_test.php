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
 * 🧪 Unit tests — daily click counts with no personal detail (#256, D-044)
 * ============================================================================
 *
 * The pure merge helpers, and checks on the source text: the redirect uses the
 * same "may we log?" test as the logger, looks nothing up outside that test,
 * and counts an unlogged click; the table holds no personal data; the pages
 * use the corrected words, and those words exist.
 *
 * WHAT THESE CANNOT DO: run a redirect or a query. The behaviour against a
 * real database and a real web server is in
 * tests/integration/daily_click_counts_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #256
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';

/**
 * Read a file given relative to the repository root.
 */
function g2mlDailyUnit_read(string $relativePath): string
{
    $path = dirname(__DIR__, 2) . '/' . $relativePath;

    // Fail the test if the file does not exist.
    assert_true(is_file($path), 'File not found: ' . $relativePath);

    return (string) file_get_contents($path);
}

/**
 * The CREATE TABLE statement for tblDailyClickCounts in a file.
 */
function g2mlDailyUnit_createTable(string $relativePath): string
{
    $matched = preg_match('/CREATE TABLE IF NOT EXISTS `tblDailyClickCounts`.*?;/s', g2mlDailyUnit_read($relativePath), $matches);

    // There must be exactly one CREATE TABLE statement for the daily table.
    assert_same(1, $matched, 'No CREATE TABLE for tblDailyClickCounts in ' . $relativePath);

    return $matches[0];
}

/**
 * The text of one function in web/_functions/analytics.php, up to the next one.
 */
function g2mlDailyUnit_function(string $name): string
{
    $source = g2mlDailyUnit_read('web/_functions/analytics.php');
    $start  = strpos($source, 'function ' . $name . '(');

    // Fail the test if the function is not in the file.
    assert_true($start !== false, 'No function ' . $name);

    // Find where the next function starts.
    $next = strpos($source, "\nfunction ", (int) $start + 10);

    // The last function in the file runs to the end of the file.
    if ($next === false)
    {
        return substr($source, (int) $start);
    }

    return substr($source, (int) $start, $next - (int) $start);
}

test('daily counts (#256): each count reads the log and the daily totals in one statement', function (): void
{
    // Two separate statements could see a purge half done: the day's rows
    // already deleted but its kept count not yet visible, or the other way.
    foreach (['g2ml_analyticsClicksOverTime', 'g2ml_analyticsTopLinks', 'g2ml_analyticsLinkClicksSince'] as $name)
    {
        $body = g2mlDailyUnit_function($name);

        // Each of these reads the log and the daily totals in a single statement.
        assert_contains('UNION ALL', $body, $name . ' adds both in one statement');
        assert_contains('`tblDailyClickCounts`', $body, $name);
    }

    // The totals functions add the daily total inside their own one statement.
    foreach (['g2ml_analyticsTotals', 'g2ml_analyticsUserClicksSince'] as $name)
    {
        $body = g2mlDailyUnit_function($name);

        // Each must add the daily total as a part of the same statement and name the table just once.
        assert_contains('SELECT COALESCE(SUM(', $body, $name . ' adds the daily total as a part of the same statement');
        assert_contains('tblDailyClickCounts', $body, $name);
        assert_same(1, substr_count($body, 'tblDailyClickCounts'), $name . ' names the daily table once, inside the one statement');
    }
});

// The redirect must use the shared "may we log?" test, not the do-not-track header alone.
test('daily counts (#256): the redirect decides with g2ml_redirectShouldLog(), not the DNT header alone', function (): void
{
    $source = g2mlDailyUnit_read('web/G2My.Link/public_html/index.php');

    // The redirect page must call the shared test.
    assert_contains('$shouldLog = g2ml_redirectShouldLog();', $source);

    // Read the file that holds that test.
    $dnt = g2mlDailyUnit_read('web/_functions/dnt.php');

    // The test function must exist and must use the same test as the activity logger.
    assert_contains('function g2ml_redirectShouldLog(): bool', $dnt);
    assert_contains('return g2ml_shouldTrack();', $dnt, 'The same test as logActivity(), which covers Global Privacy Control');
});

// The visitor's IP address may only be looked up when the visit is being logged.
test('daily counts (#256): the IP address is only looked up when the visit is being logged', function (): void
{
    $source = g2mlDailyUnit_read('web/G2My.Link/public_html/index.php');

    // Every call, as opposed to a mention in a comment, passes the client IP.
    assert_same(1, preg_match_all('/g2ml_geolocateIP\(\s*\$|g2ml_geolocateIP\(\s*g2ml_/', $source), 'Exactly one lookup in the redirect');
    assert_same(1, substr_count($source, 'g2ml_geolocateIP(g2ml_getClientIP())'));

    // Work out where each part of the redirect code sits in the file.
    $lookup    = strpos($source, 'g2ml_geolocateIP(g2ml_getClientIP())');
    $flag      = strpos($source, '$clickWasLogged = false;');
    $logged    = strpos($source, '$clickWasLogged = logActivity(');
    $branch    = strrpos(substr($source, 0, (int) $lookup), 'if ($shouldLog)');
    $countCall = strpos($source, 'g2ml_analyticsCountUnloggedClick($orgHandle, $shortCode);');

    // All parts must be found, and they must come in the right order.
    assert_true($flag !== false && $branch !== false && $logged !== false && $countCall !== false, 'The parts of Step 9 are there');
    assert_true($flag < $branch, 'The success branch opens "if ($shouldLog)" after the flag is set');
    assert_true($branch < $lookup && $lookup < $logged, 'The lookup is inside "if ($shouldLog)", before the log row');
    assert_same(0, substr_count(substr($source, (int) $branch, (int) $logged - (int) $branch), "\n    }\n"), 'Nothing closes the logging branch before the log row');
    assert_true($logged < $countCall, 'The daily count comes after the log attempt');
    assert_contains('if ($clickWasLogged !== true && function_exists(\'g2ml_analyticsCountUnloggedClick\'))', $source);
});

// The table must hold no personal data, and the migration must create the same table as the schema.
test('daily counts (#256): the table holds no personal data, and the migration creates exactly the same table', function (): void
{
    $schema    = g2mlDailyUnit_createTable('web/_sql/schema/050_daily_click_counts.sql');
    $migration = g2mlDailyUnit_createTable('web/_sql/migrations/050_daily_click_counts.sql');

    // The schema and the migration must be identical.
    assert_same($schema, $migration, 'Schema 050 and migration 050 must create the same table');

    // Find the column names in the table.
    preg_match_all('/^\s+`([A-Za-z]+)`\s+[A-Z]/m', $schema, $columns);

    // The columns must be exactly the expected ones.
    assert_same(['orgHandle', 'shortCode', 'statDate', 'unloggedClicks', 'purgedClicks', 'updatedAt'], $columns[1]);

    // None of these personal-detail columns may exist.
    foreach (['ipAddress', 'UserAgent', 'Referer', 'countryCode', 'deviceType', 'browserName', 'userUID', 'createdAt'] as $personal)
    {
        assert_false(stripos($schema, '`' . $personal) !== false, 'No ' . $personal . ' column');
    }

    // The table key must be right, and the migration must start with the right database.
    assert_contains('PRIMARY KEY (`orgHandle`, `shortCode`, `statDate`)', $schema);
    assert_contains('USE `mwtools_Go2MyLink`;', g2mlDailyUnit_read('web/_sql/migrations/050_daily_click_counts.sql'));
});

// The help and privacy pages must use the corrected words, and seed 090 must hold them.
test('daily counts (#256): the help and privacy pages use the corrected words, and seed 090 holds them', function (): void
{
    $seed = g2mlDailyUnit_read('web/_sql/seeds/090_daily_click_counts_translations.sql');
    $uses = [
        'web/Go2My.Link/public_html/pages/help/analytics/index.php'     => ['help.analytics.s2_intro_v2', 'help.analytics.s3_p1_v2', 'help.analytics.s3_p2_v2', 'help.analytics.s4_window_v2'],
        'web/Go2My.Link/_admin/public_html/pages/analytics/index.php'   => ['analytics.total_only_note'],
        'web/Go2My.Link/public_html/pages/legal/privacy/index.php'      => ['legal.privacy_s12_dnt_daily_total', 'legal.privacy_s12_gpc_daily_total'],
    ];

    // Each page must use its keys, and the seed must hold the same keys.
    foreach ($uses as $file => $keys)
    {
        $page = g2mlDailyUnit_read($file);

        // Check every key for this page.
        foreach ($keys as $key)
        {
            assert_contains("__('" . $key . "'", $page, $file . ' uses ' . $key);
            assert_contains("('en-GB', '" . $key . "', ", $seed, 'Seed 090 holds ' . $key);
        }
    }

    // Read the help page.
    $help = g2mlDailyUnit_read('web/Go2My.Link/public_html/pages/help/analytics/index.php');

    // The old wording keys must be gone from the help page and the seed.
    assert_false(str_contains($help, "__('help.analytics.s3_p1')"), 'The old paragraph said such clicks were not counted');
    assert_false(str_contains($help, "__('help.analytics.s4_window')"), 'The old paragraph said counts left such visits out');
    assert_false(str_contains($help, "__('help.analytics.s2_intro')"), 'The old line said every counted click is stored in detail');
    assert_false(str_contains($help, "__('help.analytics.s3_p2')"), 'The old paragraph said the signal decides whether a click is counted');
    assert_false(str_contains($seed, 'not added to your figures'), 'The new words must not repeat the old claim');
});

// Only the scheduled job may purge; the page-load fallback must ask for no purge.
test('daily counts (#256): only the scheduled job purges; the page-load fallback asks for no purge', function (): void
{
    $cron = g2mlDailyUnit_read('web/_functions/cron.php');

    // The retention job must take a purge switch, and the fallback must switch it off.
    assert_contains('function g2ml_cronRunRetentionJob(int $timeBudgetSeconds, int $batchSize, bool $includePurge = true): array', $cron);
    assert_contains('g2ml_cronRunRetentionJob($timeBudget, $batchSize, false);', $cron, 'The page-load fallback');
    assert_contains('$jobs[\'retention\'] = g2ml_cronRunRetentionJob($remainingSeconds, $batchSize);', $cron, 'The scheduled endpoint keeps the purge');
    assert_contains("FOR UPDATE'", $cron, 'The purge counts the day with a locking read');
});
