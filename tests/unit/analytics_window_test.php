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
 * 🧪 Unit tests — the statistics window (#259, D-025)
 * ============================================================================
 *
 * The date arithmetic, which needs no database, and checks on the source text:
 * the places that show statistics call the window, and the new words match.
 *
 * WHAT THE SOURCE CHECKS CANNOT DO: they cannot find a new place that shows
 * statistics without using the functions named here. The behaviour of each
 * screen and API route is in tests/integration/statistics_window_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #259
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';

/**
 * A fixed "now": 2026-11-28 15:00:00 UTC.
 */
function g2mlWindowUnit_now(): int
{
    return (int) gmmktime(15, 0, 0, 11, 28, 2026);
}

/**
 * Read a file given relative to the repository root.
 */
function g2mlWindowUnit_read(string $relativePath): string
{
    $path = dirname(__DIR__, 2) . '/' . $relativePath;

    // Check the results.
    assert_true(is_file($path), 'File not found: ' . $relativePath);

    return (string) file_get_contents($path);
}

// Test: statistics window (#259): the oldest moment is midnight UTC that many days ago
test('statistics window (#259): the oldest moment is midnight UTC that many days ago', function (): void
{
    assert_same('2026-10-29 00:00:00', g2ml_analyticsEarliestAllowed(30, g2mlWindowUnit_now()));
    assert_same('2026-11-28 00:00:00', g2ml_analyticsEarliestAllowed(0, g2mlWindowUnit_now()));
    assert_same('2026-11-28 00:00:00', g2ml_analyticsEarliestAllowed(-5, g2mlWindowUnit_now()), 'A negative number is not "no limit"');
    assert_same(null, g2ml_analyticsEarliestAllowed(null, g2mlWindowUnit_now()));
    assert_true(strlen((string) g2ml_analyticsEarliestAllowed(PHP_INT_MAX, g2mlWindowUnit_now())) === 19, 'A huge number still gives a date');
});

// Test: statistics window (#259): no limit leaves the range exactly as asked
test('statistics window (#259): no limit leaves the range exactly as asked', function (): void
{
    $result = g2ml_analyticsClampRangeToWindow('2001-01-01 00:00:00', '2002-01-01 00:00:00', null, g2mlWindowUnit_now());

    // Check the results.
    assert_same(['from' => '2001-01-01 00:00:00', 'to' => '2002-01-01 00:00:00', 'clamped' => false, 'earliestAllowed' => null], $result);
});

// Test: statistics window (#259): a range inside the window is not changed, one starting too early is shortened
test('statistics window (#259): a range inside the window is not changed, one starting too early is shortened', function (): void
{
    $inside = g2ml_analyticsClampRangeToWindow('2026-10-29 00:00:00', '2026-11-28 15:00:00', 30, g2mlWindowUnit_now());

    // Check the results.
    assert_false($inside['clamped']);
    assert_same('2026-10-29 00:00:00', $inside['from']);

    // Read a range that starts one second before the window.
    $early = g2ml_analyticsClampRangeToWindow('2026-10-28 23:59:59', '2026-11-28 15:00:00', 30, g2mlWindowUnit_now());

    // Check the results.
    assert_true($early['clamped']);
    assert_same('2026-10-29 00:00:00', $early['from']);
    assert_same('2026-11-28 15:00:00', $early['to']);
    assert_same('2026-10-29 00:00:00', $early['earliestAllowed']);
});

// Test: statistics window (#259): a range wholly before the window becomes empty
test('statistics window (#259): a range wholly before the window becomes empty', function (): void
{
    $result = g2ml_analyticsClampRangeToWindow('2026-01-01 00:00:00', '2026-02-01 00:00:00', 30, g2mlWindowUnit_now());

    // Check the results.
    assert_true($result['clamped']);
    assert_same('2026-10-29 00:00:00', $result['from']);
    assert_same('2026-10-29 00:00:00', $result['to']);
});

// Test: statistics window (#259): a date that is not a real date never reaches the database
test('statistics window (#259): a date that is not a real date never reaches the database', function (): void
{
    $crafted = ['', 'abc', '0000-00-00 00:00:00', '9999-99-99 99:99:99', '2999-02-30 00:00:00', '2026-11-01', "2026-11-01 00:00:00' OR 1=1", '-1 year'];

    // Go through each crafted value.
    foreach ($crafted as $value)
    {
        $result = g2ml_analyticsClampRangeToWindow($value, $value, 30, g2mlWindowUnit_now());

        // Check the results.
        assert_true($result['clamped'], 'Not flagged: ' . $value);
        assert_same('2026-10-29 00:00:00', $result['from'], 'from for: ' . $value);
        assert_same('2026-11-28 15:00:00', $result['to'], 'to for: ' . $value);
    }
});

// Test: statistics window (#259): the dashboard range is shortened and relabelled
test('statistics window (#259): the dashboard range is shortened and relabelled', function (): void
{
    $asked  = ['from' => '2026-08-30 15:00:00', 'to' => '2026-11-28 15:00:00', 'rangeDays' => 90, 'rangeLabel' => '90'];
    $result = g2ml_analyticsDashboardApplyWindow($asked, 30, g2mlWindowUnit_now());

    // Check the results.
    assert_true($result['clamped']);
    assert_same('custom', $result['rangeLabel']);
    assert_same('2026-10-29 00:00:00', $result['from']);
    assert_same(31, $result['rangeDays']);

    // Apply the window with no limit.
    $unlimited = g2ml_analyticsDashboardApplyWindow($asked, null, g2mlWindowUnit_now());

    // Check the results.
    assert_false($unlimited['clamped']);
    assert_same('90', $unlimited['rangeLabel']);
    assert_same(90, $unlimited['rangeDays']);
});

// Test: statistics window (#259): every file that queries statistics also applies the window
test('statistics window (#259): every file that queries statistics also applies the window', function (): void
{
    $root     = dirname(__DIR__, 2) . '/web';
    $problems = [];
    $checked  = 0;
    $files    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    // Go through every PHP file under the web folder.
    foreach ($files as $file)
    {
        $path = str_replace('\\', '/', $file->getPathname());

        // Skip files that are not PHP, are libraries, or are the helper files.
        if (substr($path, -4) !== '.php' || str_contains($path, '/_libraries/') || str_ends_with($path, '/_functions/analytics.php'))
        {
            continue;
        }

        // Read the file's source.
        $source = (string) file_get_contents($path);

        // Skip files that do not call one of the statistics functions.
        if (preg_match('/g2ml_analytics(Totals|ClicksOverTime|TopLinks|Breakdown|ScanSources|ApiKeyUsage)\(\$/', $source) !== 1)
        {
            continue;
        }

        // Count the file as one that queries statistics.
        $checked++;

        // Record the file when it does not apply the window.
        if (!str_contains($source, 'g2ml_analyticsWindowDays('))
        {
            $problems[] = $path;
        }
    }

    // Exactly three files must have been checked (the dashboard page, the CSV download and the API handler), with no problems found.
    assert_same(3, $checked, 'Expected the dashboard page, the CSV download and the API handler');
    assert_same([], $problems, implode(PHP_EOL, $problems));
});

// Test: country figures (#259, D-046): the dashboard, the CSV download and the API check the plan
test('country figures (#259, D-046): the dashboard, the CSV download and the API check the plan', function (): void
{
    foreach ([
        'web/Go2My.Link/_admin/public_html/pages/analytics/index.php',
        'web/Go2My.Link/_admin/public_html/analytics-export.php',
        'web/Go2My.Link/public_html/api/v1/handlers/analytics.php',
    ] as $file)
    {
        assert_contains('g2ml_analyticsCountryAllowed(', g2mlWindowUnit_read($file), $file);
    }
});

// Test: statistics window (#259): every owner screen and API route showing a click counter applies the window
test('statistics window (#259): every owner screen and API route showing a click counter applies the window', function (): void
{
    foreach ([
        'web/Go2My.Link/_admin/public_html/pages/home.php',
        'web/Go2My.Link/_admin/public_html/pages/links/index.php',
        'web/Go2My.Link/_admin/public_html/pages/links/edit/index.php',
        'web/Go2My.Link/public_html/api/v1/handlers/urls.php',
        'web/_functions/data_rights.php',
    ] as $file)
    {
        assert_contains('g2ml_analyticsWindowDays(', g2mlWindowUnit_read($file), $file);
    }

    // Read the API handler for links.
    $handler = g2mlWindowUnit_read('web/Go2My.Link/public_html/api/v1/handlers/urls.php');

    // A reply about a single link must not apply the date window.
    assert_same(0, preg_match('/_g2ml_apiUrlsFormatRow\(\$(row|updatedRow)\);\n\}/', $handler), 'A single-link reply skips the window');
});

// Test: statistics window (#259): the plan rows are the same in the seed and the migration
test('statistics window (#259): the plan rows are the same in the seed and the migration', function (): void
{
    $statement = '/INSERT INTO `tblTierFeatures` \(`tierID`, `featureUID`, `valueInt`, `isUnlimited`\)\nSELECT `t`.*?`featureSlug` = \'analytics\.retention_days\'.*?;/s';
    $seed      = [];
    $migration = [];

    // Check the results.
    assert_same(1, preg_match($statement, g2mlWindowUnit_read('web/_sql/seeds/018_pricing_feature_registry.sql'), $seed));
    assert_same(1, preg_match($statement, g2mlWindowUnit_read('web/_sql/migrations/049_statistics_window_plan_rows.sql'), $migration));
    assert_same($seed[0], $migration[0]);

    // Describe the country figure rows to look for.
    $countries = '/INSERT INTO `tblTierFeatures` \(`tierID`, `featureUID`, `valueBoolean`\)\nSELECT `t`\.`tierID`.*?`featureSlug` = \'analytics\.geo_country\'.*?;/s';

    // Check the results.
    assert_same(1, preg_match($countries, g2mlWindowUnit_read('web/_sql/seeds/018_pricing_feature_registry.sql'), $seed));
    assert_same(1, preg_match($countries, g2mlWindowUnit_read('web/_sql/migrations/049_statistics_window_plan_rows.sql'), $migration));
    assert_same($seed[0], $migration[0]);
});

// Test: statistics window (#259): every seed 086 text is used, matches the code, uses a new key and offers no upgrade
test('statistics window (#259): every seed 086 text is used, matches the code, uses a new key and offers no upgrade', function (): void
{
    $source = '';

    // Collect the source of every page that uses the new wording.
    foreach ([
        'web/Go2My.Link/_admin/public_html/pages/analytics/index.php',
        'web/Go2My.Link/_admin/public_html/pages/home.php',
        'web/Go2My.Link/_admin/public_html/pages/links/index.php',
        'web/Go2My.Link/_admin/public_html/pages/links/edit/index.php',
        'web/Go2My.Link/public_html/pages/pricing/index.php',
        'web/Go2My.Link/public_html/pages/help/analytics/index.php',
        'web/Go2My.Link/public_html/pages/help/api/index.php',
        'web/Go2My.Link/public_html/pages/help/index.php',
        'web/Go2My.Link/public_html/pages/home.php',
        'web/Go2My.Link/public_html/pages/features/index.php',
        'web/Go2My.Link/public_html/pages/about/index.php',
        'web/Go2My.Link/_admin/public_html/pages/privacy/export/index.php',
        'web/Go2My.Link/_admin/public_html/analytics-export.php',
    ] as $file)
    {
        $source .= g2mlWindowUnit_read($file);
    }

    // Describe the seed rows, and start an empty list of matches.
    $pattern = "/^\('en-GB', '([^']+)', '((?:[^']|'')*)',/m";
    $matches = [];

    // Find every English row in seed 086.
    preg_match_all($pattern, g2mlWindowUnit_read('web/_sql/seeds/086_statistics_window_translations.sql'), $matches, PREG_SET_ORDER);

    // Seed 086 must hold exactly 16 English rows.
    assert_same(16, count($matches), 'Unexpected number of rows in seed 086');

    // Start the lists of problems and of other seeds' text.
    $problems = [];
    $others   = '';

    // Texts a later seed replaced with a new key, so the pages no longer use
    // them. Each is still checked for the other rules below.
    $replaced = [
        'help.analytics.s4_window' => 'help.analytics.s4_window_v2, seed 090 (#256): such visits are now counted',
        'export.includes_links_v2' => 'export.includes_links_v3, seed 115 (#366): the file now holds more about each link',
    ];

    // Collect the text of every seed other than seed 086.
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/seeds/*.sql') as $path)
    {
        if (strpos(basename($path), '086_') !== 0)
        {
            $others .= (string) file_get_contents($path);
        }
    }

    // Go through each seed 086 row.
    foreach ($matches as $match)
    {
        $key     = $match[1];
        $english = str_replace("''", "'", $match[2]);

        // A replaced text must no longer be used; any other text must be used and match.
        if (isset($replaced[$key]))
        {
            if (str_contains($source, "__('" . $key . "'"))
            {
                $problems[] = $key . ' was replaced by ' . $replaced[$key] . ', but is still used';
            }
        }
        else
        {
            if (!str_contains($source, "__('" . $key . "'"))
            {
                $problems[] = $key . ' is not used';
            }

            // The pages build sentences with a number or date in them, so the
            // code holds the words on each side of the placeholder.
            foreach (preg_split('/\{[a-z]+\}/', $english) as $part)
            {
                if (trim($part) !== '' && !str_contains(str_replace("\\'", "'", $source), trim($part)))
                {
                    $problems[] = $key . ' has different English in the code';
                }
            }
        }

        // Record the key when another seed also defines it.
        if (str_contains($others, "('en-GB', '" . $key . "',"))
        {
            $problems[] = $key . ' is already in another seed';
        }

        // Record the key when its English asks for an upgrade.
        if (stripos($english, 'upgrade') !== false)
        {
            $problems[] = $key . ' asks for an upgrade';
        }
    }

    // Check the results.
    assert_same([], $problems, implode(PHP_EOL, $problems));
});
