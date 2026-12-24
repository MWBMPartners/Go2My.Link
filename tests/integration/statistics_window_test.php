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
 * 🧪 Integration tests — each plan sees only its window of statistics (#259)
 * ============================================================================
 *
 * Covers the window read from the seeded plan data (pricing engine off and on),
 * the API routes (direct and over HTTP), and the dashboard pages and the CSV
 * download, requested over HTTP from a temporary copy of the site (the helpers
 * in debug_access_test.php and api_plan_access_test.php).
 *
 * Each case makes its own links with a click 100 days old and clicks 2 days
 * old, so "older data" is always visible when it leaks.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #259
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when there is no database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_connect.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_query.php';
require_once dirname(__DIR__, 2) . '/web/_functions/settings.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_auth.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php';
require_once dirname(__DIR__, 2) . '/web/_functions/pricing.php';
require_once dirname(__DIR__, 2) . '/web/_functions/entitlements.php';
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php';
require_once dirname(__DIR__, 2) . '/web/_functions/session.php';
require_once dirname(__DIR__, 2) . '/web/_functions/auth.php';
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';
require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/analytics.php';
require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/urls.php';

/**
 * Run a statement or stop the case.
 */
function g2mlWindowTest_run(string $sql, string $types = '', array $params = []): void
{
    if (dbUpdate($sql, $types, $params) === false)
    {
        throw new RuntimeException('Setup statement failed: ' . $sql);
    }
}

/**
 * Make an organisation on a plan.
 */
function g2mlWindowTest_org(string $orgHandle, string $tierID): void
{
    g2mlWindowTest_run(
        'INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1) '
        . 'ON DUPLICATE KEY UPDATE `tierID` = VALUES(`tierID`)',
        'sss',
        [$orgHandle, 'Window test ' . $orgHandle, $tierID]
    );

    // Forget the cached pricing so the new plan is read.
    g2ml_clearPricingCache();
}

/**
 * Make a user.
 */
function g2mlWindowTest_user(string $orgHandle, string $role): int
{
    $marker  = 'w259' . bin2hex(random_bytes(6));
    $userUID = dbInsert(
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`) '
        . "VALUES (?, ?, ?, 'x', ?, 1, 0, 1, NOW())",
        'ssss',
        [$orgHandle, $marker, $marker . '@window259.test', $role]
    );

    // Stop with an error when the user could not be made.
    if ($userUID === false)
    {
        throw new RuntimeException('Could not make a user');
    }

    return (int) $userUID;
}

/**
 * Make a link with an all-time counter of 77, one click 100 days ago and two
 * clicks 2 days ago. The browser names say which is which.
 *
 * @return array{urlUID: int, code: string}
 */
function g2mlWindowTest_link(string $orgHandle, int $userUID): array
{
    $code   = 'w' . bin2hex(random_bytes(5));
    $urlUID = dbInsert(
        'INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `isActive`, `createdByUserUID`, `clickCount`) '
        . "VALUES (?, ?, 'https://example.com/', 1, ?, 77)",
        'ssi',
        [$orgHandle, $code, $userUID]
    );

    // Stop with an error when the link could not be made.
    if ($urlUID === false)
    {
        throw new RuntimeException('Could not make a link');
    }

    // Add clicks to the log: one old one and two new ones, each with a browser name.
    foreach ([[100, 'OldBrowser259'], [2, 'NewBrowser259'], [2, 'NewBrowser259']] as $click)
    {
        g2mlWindowTest_run(
            'INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `statusCode`, `orgHandle`, `shortCode`, `ipAddress`, `browserName`, `countryCode`, `createdAt`) '
            . "VALUES ('redirect', 'success', 302, ?, ?, '192.0.2.1', ?, 'QZ', DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY))",
            'sssi',
            [$orgHandle, $code, $click[1], $click[0]]
        );
    }

    return ['urlUID' => (int) $urlUID, 'code' => $code];
}

/**
 * Run a handler with the given query parameters.
 */
function g2mlWindowTest_api(string $handler, array $keyRow, array $query = [], array $routeParams = []): array
{
    $saved = $_GET;
    $_GET  = $query;

    // Run the handler with the query values set, and always put the old query values back.
    try
    {
        return $handler($keyRow, ['requestId' => 'w259', 'routeParams' => $routeParams, 'body' => null]);
    }
    finally
    {
        $_GET = $saved;
    }
}

/**
 * The window of every seeded plan, for the current engine setting.
 */
function g2mlWindowTest_assertPlans(string $label): void
{
    foreach (['free' => 30, 'basic' => 90, 'premium' => 365, 'enterprise' => null] as $tierID => $days)
    {
        $orgHandle = 'w259' . $tierID;
        g2mlWindowTest_org($orgHandle, $tierID);

        // Check the window for an administrator of the organisation.
        assert_same($days, g2ml_analyticsWindowDays($orgHandle, g2mlWindowTest_user($orgHandle, 'Admin')), $label . ' ' . $tierID);
    }

    // Check an individual with no organisation gets the 30-day window.
    $individual = g2mlWindowTest_user('[default]', 'User');
    assert_same(30, g2ml_analyticsWindowDays('[default]', $individual), $label . ' no organisation');

    // Check a global administrator has no limit, in or out of an organisation.
    $staff = g2mlWindowTest_user('w259free', 'GlobalAdmin');
    assert_same(null, g2ml_analyticsWindowDays('w259free', $staff), $label . ' a global administrator\'s key');
    assert_same(null, g2ml_analyticsWindowDays('[default]', $staff), $label . ' a global administrator outside any organisation');
}

// Test: statistics window (#259): each seeded plan has its number, with the pricing engine off and on
test('statistics window (#259): each seeded plan has its number, with the pricing engine off and on', function (): void
{
    $setting = "SELECT `settingValue` AS `v` FROM `tblSettings` WHERE `settingID` = 'billing.pricing_engine_enabled' AND `settingScope` = 'System'";
    $change  = "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'billing.pricing_engine_enabled' AND `settingScope` = 'System'";
    $wasOn   = (string) dbSelectOne($setting)['v'];

    // Switch the pricing engine off, then on, checking the plans each time; always put the setting back.
    try
    {
        foreach (['0', '1'] as $switch)
        {
            g2mlWindowTest_run($change, 's', [$switch]);
            loadSettingsCache();
            g2ml_clearPricingCache();
            g2mlWindowTest_assertPlans('Engine ' . $switch . ':');
        }
    }
    finally
    {
        g2mlWindowTest_run($change, 's', [$wasOn]);
        loadSettingsCache();
        g2ml_clearPricingCache();
    }
});

// Test: statistics window (#259): changing the plan row changes the window; a plan with no row gets 30
test('statistics window (#259): changing the plan row changes the window; a plan with no row gets 30', function (): void
{
    $row = "SELECT `tf`.`tierFeatureUID` AS `id` FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` "
        . "WHERE `tf`.`tierID` = 'free' AND `f`.`featureSlug` = 'analytics.retention_days'";
    $id  = (int) dbSelectOne($row)['id'];

    // Make a free organisation and one on a plan of its own that has no row.
    g2mlWindowTest_org('w259free', 'free');
    g2mlWindowTest_run(
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`, `sortOrder`, `isActive`) VALUES ('w259own', 'Own', 997, 1) ON DUPLICATE KEY UPDATE `isActive` = 1"
    );
    g2mlWindowTest_org('w259ownorg', 'w259own');

    // Check the plan with no row gets 30, then that changing the free plan's row changes its window; always put the row back.
    try
    {
        assert_same(30, g2ml_analyticsWindowDays('w259ownorg', null));
        g2mlWindowTest_run('UPDATE `tblTierFeatures` SET `valueInt` = 7 WHERE `tierFeatureUID` = ?', 'i', [$id]);
        g2ml_clearPricingCache();
        assert_same(7, g2ml_analyticsWindowDays('w259free', null));
    }
    finally
    {
        g2mlWindowTest_run('UPDATE `tblTierFeatures` SET `valueInt` = 30 WHERE `tierFeatureUID` = ?', 'i', [$id]);
        g2ml_clearPricingCache();
    }
});

// Test: statistics window (#259): migration 049 adds the rows, can run twice and keeps a changed value
test('statistics window (#259): migration 049 adds the rows, can run twice and keeps a changed value', function () use ($db): void
{
    $count  = "SELECT COUNT(*) AS `rowsFound`, SUM(COALESCE(`tf`.`valueInt`, 0)) AS `days`, SUM(COALESCE(`tf`.`valueBoolean`, 0)) AS `countries` "
        . "FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` "
        . "WHERE `f`.`featureSlug` IN ('analytics.retention_days', 'analytics.geo_country')";
    $remove = "DELETE `tf` FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` WHERE `f`.`featureSlug` IN ('analytics.retention_days', 'analytics.geo_country')";
    $change = "UPDATE `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` SET `tf`.`valueInt` = ? WHERE `f`.`featureSlug` = 'analytics.retention_days' AND `tf`.`tierID` = 'free'";
    $sql    = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/049_statistics_window_plan_rows.sql');

    // Read the two insert statements from the migration file.
    assert_same(2, preg_match_all('/INSERT INTO `tblTierFeatures`.*?;/s', $sql, $statements));

    // Make a helper that runs those statements.
    $run = function () use ($db, $statements): void
    {
        foreach ($statements[0] as $statement)
        {
            assert_true(mysqli_query($db, $statement) !== false, mysqli_error($db));
        }
    };

    // Remove the rows the migration adds.
    g2mlWindowTest_run($remove);

    // Run the migration and check the row counts and totals, and that it can be run again.
    try
    {
        $run();
        assert_same([8, 485, 3], array_map('intval', array_values(dbSelectOne($count))));

        // Change one value, run the migration again and check the changed value is kept.
        g2mlWindowTest_run($change, 'i', [31]);
        $run();
        assert_same([8, 486, 3], array_map('intval', array_values(dbSelectOne($count))));
    }
    finally
    {
        g2mlWindowTest_run($change, 'i', [30]);
        g2ml_clearPricingCache();
    }
});

// Test: statistics window (#259, D-045): a plan that cannot be read gives 30 days and no country figures
test('statistics window (#259, D-045): a plan that cannot be read gives 30 days and no country figures', function (): void
{
    g2mlWindowTest_org('w259fault', 'enterprise');
    $userUID = g2mlWindowTest_user('w259fault', 'Admin');
    $staff   = g2mlWindowTest_user('w259fault', 'GlobalAdmin');
    g2mlWindowTest_link('w259fault', $userUID);

    // Check an enterprise organisation has no limit and may see countries.
    assert_same(null, g2ml_analyticsWindowDays('w259fault', $userUID));
    assert_true(g2ml_analyticsCountryAllowed('w259fault', $userUID));

    // Make the plan lookup fail on purpose and forget the cached pricing.
    $GLOBALS['g2ml_entitlements_tier_lookup_override'] = function (string $orgHandle): array|null|false
    {
        return false;
    };
    g2ml_clearPricingCache();

    // Check the safe values are used when the plan cannot be read: 30 days, no countries, and still no limit for staff.
    try
    {
        assert_same(30, g2ml_analyticsWindowDays('w259fault', $userUID));
        assert_false(g2ml_analyticsCountryAllowed('w259fault', $userUID));
        assert_same(null, g2ml_analyticsWindowDays('w259fault', $staff), 'A global administrator is still unlimited');

        // Check the API summary still counts both recent clicks.
        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => 'w259fault', 'userUID' => $userUID], ['from' => '2000-01-01']);
        assert_same(2, $summary['totals']['total_clicks']);
    }
    finally
    {
        unset($GLOBALS['g2ml_entitlements_tier_lookup_override']);
        g2ml_clearPricingCache();
    }
});

// Test: statistics window (#259, D-045): a registry feature that cannot be found gives 30 days
test('statistics window (#259, D-045): a registry feature that cannot be found gives 30 days', function (): void
{
    g2mlWindowTest_org('w259gone', 'enterprise');
    $change = "UPDATE `tblFeatures` SET `isActive` = ? WHERE `featureSlug` = 'analytics.retention_days'";

    // Switch the feature off, check the window falls back to 30, and always switch it back on.
    try
    {
        g2mlWindowTest_run($change, 'i', [0]);
        g2ml_clearPricingCache();
        assert_same(30, g2ml_analyticsWindowDays('w259gone', null));
    }
    finally
    {
        g2mlWindowTest_run($change, 'i', [1]);
        g2ml_clearPricingCache();
    }
});

// Test: country figures (#259, D-046): the API refuses them on Free and gives them on a plan that has them
test('country figures (#259, D-046): the API refuses them on Free and gives them on a plan that has them', function (): void
{
    g2mlWindowTest_org('w259geo', 'free');
    $userUID = g2mlWindowTest_user('w259geo', 'Admin');
    $link    = g2mlWindowTest_link('w259geo', $userUID);
    $keyRow  = ['orgHandle' => 'w259geo', 'userUID' => $userUID];
    $ask     = function () use ($keyRow, $link): array
    {
        return g2mlWindowTest_api('g2ml_apiHandleAnalyticsGet', $keyRow, ['dimension' => 'countryCode'], ['code' => $link['code']]);
    };

    // Start with no status.
    $status = 0;

    // Ask for the country figures and keep the status the API refused them with.
    try
    {
        $ask();
    }
    catch (G2mlApiHandlerException $refused)
    {
        $status = $refused->getHttpStatusCode();
    }

    // Check the API refused with 403.
    assert_same(403, $status);

    // Check the reply for an ordinary request holds no country.
    $other = g2mlWindowTest_api('g2ml_apiHandleAnalyticsGet', $keyRow, [], ['code' => $link['code']]);
    assert_false(str_contains((string) json_encode($other), 'QZ'), 'No country elsewhere in the reply');

    // Move the organisation to a plan with countries and check the country is given.
    g2mlWindowTest_org('w259geo', 'basic');
    assert_same('QZ', $ask()['breakdown']['items'][0]['value']);
});

// Test: statistics window (#259, D-048): the data download holds 30-day counts on Free, all-time without a limit
test('statistics window (#259, D-048): the data download holds 30-day counts on Free, all-time without a limit', function (): void
{
    $export = function (int $userUID): array
    {
        $result = g2ml_requestDataExport($userUID);

        // Take the error text for the failure message, or an empty text when there is none.
        $exportErrorText = ''; // No error text yet.
        if (isset($result['error']))
        {
            $exportErrorText = $result['error']; // The error the export gave.
        }

        // Check the export worked.
        assert_true($result['success'], (string) $exportErrorText);

        // Read the exported file, delete it, and give back the list of links.
        $row  = dbSelectOne('SELECT `exportFilePath` AS `p` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', 'i', [(int) $result['requestUID']]);
        $json = json_decode((string) file_get_contents($row['p']), true);
        unlink($row['p']);

        return $json['data']['short_urls'];
    };

    // Make an ordinary person with a link and export their data.
    $person = g2mlWindowTest_user('[default]', 'User');
    $link   = g2mlWindowTest_link('[default]', $person);
    $urls   = $export($person);

    // Check the export holds one link with its short code, its 30-day count, a since date and no internal number.
    assert_same(1, count($urls));
    assert_same($link['code'], $urls[0]['shortCode']);
    assert_same(2, (int) $urls[0]['clickCount']);
    assert_true($urls[0]['clickCountSince'] !== null);
    assert_false(array_key_exists('urlUID', $urls[0]));

    // Make a global administrator with a link and export their data.
    $staff = g2mlWindowTest_user('[default]', 'GlobalAdmin');
    g2mlWindowTest_link('[default]', $staff);
    $urls = $export($staff);

    // Check the export holds the all-time count with no since date.
    assert_same(77, (int) $urls[0]['clickCount']);
    assert_same(null, $urls[0]['clickCountSince']);
});

// Test: statistics window (#259): the API summary and link routes never return older data, however it is asked
test('statistics window (#259): the API summary and link routes never return older data, however it is asked', function (): void
{
    g2mlWindowTest_org('w259apifree', 'free');
    $userUID = g2mlWindowTest_user('w259apifree', 'Admin');
    $link    = g2mlWindowTest_link('w259apifree', $userUID);
    $keyRow  = ['orgHandle' => 'w259apifree', 'userUID' => $userUID];
    $old     = gmdate('Y-m-d', time() - 100 * 86400);

    // List the date queries to try.
    $queries = [
        'default'            => [],
        'from long ago'      => ['from' => '2000-01-01'],
        'around the old one' => ['from' => $old, 'to' => $old],
    ];

    // A date that does not exist is refused outright, so it returns no figures at all (#454).
    foreach ([['from' => '2020-02-30'], ['from' => '0000-00-00'], ['from' => '2020-99-99', 'to' => '9999-99-99']] as $query) // Each one.
    {
        assert_throws(function () use ($keyRow, $query): void // It must refuse.
        {
            g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', $keyRow, $query); // Ask.
        }, G2mlApiHandlerException::class, 'impossible date ' . implode(' ', $query)); // With the API's refusal.
    }

    // Ask for the summary and the link detail with each query.
    foreach ($queries as $label => $query)
    {
        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', $keyRow, $query);
        $detail  = g2mlWindowTest_api('g2ml_apiHandleAnalyticsGet', $keyRow, $query + ['dimension' => 'browserName'], ['code' => $link['code']]);

        // Check neither answer counts more than the two recent clicks, and no old data shows in the breakdown or series.
        assert_true($summary['totals']['total_clicks'] <= 2, $label . ': summary totals');
        assert_true($detail['totals']['total_clicks'] <= 2, $label . ': link totals');
        assert_false(str_contains((string) json_encode($detail), 'OldBrowser259'), $label . ': breakdown');
        assert_false(str_contains((string) json_encode($detail['clicks_over_time']), $old), $label . ': series');

        // Check every top link has at most two clicks.
        foreach ($summary['top_links'] as $top)
        {
            assert_true($top['clicks'] <= 2, $label . ': top links');
        }

        // Check the period starts no earlier than the earliest day allowed.
        assert_true($summary['period']['from'] >= $summary['_meta']['range']['earliestAllowed'], $label . ': period');
    }

    // Ask for a date long ago and check the answer says it was clamped and counts only two clicks.
    $asked = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', $keyRow, ['from' => '2000-01-01']);
    assert_true($asked['_meta']['range']['clamped']);
    assert_same(2, $asked['totals']['total_clicks']);
});

// Test: statistics window (#259): the API shows a paid plan its own window and a global administrator everything
test('statistics window (#259): the API shows a paid plan its own window and a global administrator everything', function (): void
{
    $query = ['from' => '2000-01-01'];

    // For each plan, make an organisation, a user and a link.
    foreach (['basic' => 2, 'premium' => 3, 'enterprise' => 3] as $tierID => $expected)
    {
        $orgHandle = 'w259api' . $tierID;
        g2mlWindowTest_org($orgHandle, $tierID);
        $userUID = g2mlWindowTest_user($orgHandle, 'Admin');
        g2mlWindowTest_link($orgHandle, $userUID);

        // Check the summary counts the clicks the plan allows.
        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => $orgHandle, 'userUID' => $userUID], $query);
        assert_same($expected, $summary['totals']['total_clicks'], $tierID);
    }

    // Make a free organisation with a global administrator and a link.
    g2mlWindowTest_org('w259apistaff', 'free');
    $staff = g2mlWindowTest_user('w259apistaff', 'GlobalAdmin');
    g2mlWindowTest_link('w259apistaff', $staff);

    // Check the administrator sees all three clicks, with no clamping and no earliest day.
    $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => 'w259apistaff', 'userUID' => $staff], $query);
    assert_same(3, $summary['totals']['total_clicks']);
    assert_false($summary['_meta']['range']['clamped']);
    assert_same(null, $summary['_meta']['range']['earliestAllowed']);
});

// Test: statistics window (#259): the API link routes give the click count inside the window
test('statistics window (#259): the API link routes give the click count inside the window', function (): void
{
    g2mlWindowTest_org('w259urlfree', 'free');
    $userUID = g2mlWindowTest_user('w259urlfree', 'Admin');
    $link    = g2mlWindowTest_link('w259urlfree', $userUID);
    $keyRow  = ['orgHandle' => 'w259urlfree', 'userUID' => $userUID];

    // Fetch the link on its own and in the list.
    $one  = g2mlWindowTest_api('g2ml_apiHandleUrlsGet', $keyRow, [], ['code' => $link['code']]);
    $list = g2mlWindowTest_api('g2ml_apiHandleUrlsList', $keyRow);

    // Check both show two clicks and a since date.
    assert_same(2, $one['click_count']);
    assert_true($one['click_count_since'] !== null);
    assert_same(2, $list['items'][0]['click_count']);

    // Move the organisation to enterprise and fetch the link again.
    g2mlWindowTest_org('w259urlfree', 'enterprise');
    $all = g2mlWindowTest_api('g2ml_apiHandleUrlsGet', $keyRow, [], ['code' => $link['code']]);

    // Check the stored all-time counter is given, with no since date, and that the stored counter was not changed.
    assert_same(77, $all['click_count'], 'No limit: the stored counter');
    assert_same(null, $all['click_count_since']);
    assert_same(77, (int) dbSelectOne('SELECT `clickCount` AS `c` FROM `tblShortURLs` WHERE `urlUID` = ?', 'i', [$link['urlUID']])['c'], 'Nothing is changed');
});

// Test: statistics window (#259): over HTTP the API reports the range in meta
test('statistics window (#259): over HTTP the API reports the range in meta', function (): void
{
    g2mlWindowTest_org('w259httporg', 'basic');
    $userUID = g2mlWindowTest_user('w259httporg', 'Admin');
    g2mlWindowTest_link('w259httporg', $userUID);
    $made = g2ml_apiGenerateKey($userUID, 'w259httporg', 'Window', ['analytics:read'], null);

    // Read the error text for the failure message, or use an empty text.
    $madeErrorText = ''; // No error text yet.
    if (isset($made['error']))
    {
        $madeErrorText = $made['error']; // The error the key making gave.
    }

    // Check the key was made.
    assert_true($made['success'], (string) $madeErrorText);

    // Call the real API with a date long ago.
    $answer = g2mlApiPlanTest_call($made['plaintextKey'], 'analytics&from=2000-01-01');

    // Check the answer is clamped to the earliest day, keeps the internal key out and counts two clicks.
    assert_same(200, $answer['status']);
    assert_true($answer['body']['meta']['range']['clamped']);
    assert_same($answer['body']['meta']['range']['from'], $answer['body']['meta']['range']['earliestAllowed']);
    assert_false(isset($answer['body']['data']['_meta']), 'The internal key must not be sent');
    assert_same(2, $answer['body']['data']['totals']['total_clicks']);
});

/**
 * Sign in a person in no organisation with one link, over the temporary site.
 *
 * @return array{session: string, userUID: int, link: array{urlUID: int, code: string}}
 */
function g2mlWindowTest_visitor(mysqli $db, string $role): array
{
    $session = g2mlDebugTest_signIn($db, $role, $role);
    $row     = dbSelectOne('SELECT `userUID` FROM `tblUsers` WHERE `username` = ?', 's', [$session]);
    $userUID = (int) $row['userUID'];

    return ['session' => $session, 'userUID' => $userUID, 'link' => g2mlWindowTest_link('[default]', $userUID)];
}

// Test: statistics window (#259): the CSV download never holds older data on Free
test('statistics window (#259): the CSV download never holds older data on Free', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'User');
    $old     = gmdate('Y-m-d', time() - 100 * 86400);

    // List the download requests to try and whether each should be clamped.
    $asks = [
        'range=90'                                                   => true,
        'from=2000-01-01&to=' . gmdate('Y-m-d')                      => true,
        'from=' . $old . '&to=' . $old                               => true,
        ''                                                           => false,
        'range=7&code=' . $visitor['link']['code']                   => false,
    ];

    // Download each request as CSV.
    foreach ($asks as $ask => $clamped)
    {
        $csv = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=browserName&' . $ask, $visitor['session']);

        // Check each download is a 200, holds no old data, and carries the clamped header only when expected.
        assert_contains('200', $csv['status'], $ask);
        assert_false(str_contains($csv['body'], 'OldBrowser259'), $ask . ': old data downloaded');
        assert_same($clamped, str_contains($csv['headers'], 'X-G2ML-Range-Clamped: 1'), $ask . ': header');
    }

    // Download the totals for a long period.
    $totals = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=totals&from=2000-01-01&to=' . gmdate('Y-m-d'), $visitor['session']);
    $lines  = explode("\n", trim($totals['body']));

    // Check the total in the last line is 2.
    assert_same('2', trim(str_getcsv((string) end($lines), ',', '"', '')[0]), $totals['body']);
});

// Test: statistics window (#259): the dashboard pages show Free only the window
test('statistics window (#259): the dashboard pages show Free only the window', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'User');
    $session = $visitor['session'];

    // Open the analytics page for a long period.
    $analytics = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=analytics&from=2000-01-01&to=' . gmdate('Y-m-d'), $session);

    // Check the page shows the new data and not the old, tells the person the period was cut short, and offers no 90-day choice and a 30-day minimum.
    assert_contains('NewBrowser259', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'OldBrowser259'), 'Old data on the analytics page');
    assert_contains('id="analytics-window-clamped"', $analytics['body']);
    assert_contains('id="analytics-window-note"', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'range=90'), 'A 90-day choice is offered');
    assert_contains('min="' . gmdate('Y-m-d', time() - 30 * 86400) . '"', $analytics['body']);

    // List the pages that show a click figure.
    $pages = [
        'home'  => '/index.php',
        'links' => '/index.php?route=links',
        'edit'  => '/index.php?route=links/edit&id=' . $visitor['link']['code'],
    ];

    // Open each page.
    foreach ($pages as $name => $path)
    {
        $page = g2mlDebugTest_get('admin', 'localhost', $path, $session);

        // Check each page shows the link, not the all-time counter, and says the figure covers 30 days.
        assert_contains($visitor['link']['code'], $page['body'], $name . ' did not show the link');
        assert_false(preg_match('/>\s*77( clicks)?\s*</', $page['body']) === 1, $name . ' shows the all-time counter');
        assert_contains('30 days', $page['body'], $name . ' does not say what the figure covers');
    }

    // Check the edit page says 2 clicks in the last 30 days.
    $edit = g2mlDebugTest_get('admin', 'localhost', $pages['edit'], $session);
    assert_contains('>2 clicks in the last 30 days<', $edit['body']);

    // Check the page says countries are not in the plan and shows no country.
    assert_contains('id="analytics-country-not-in-plan"', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'QZ'), 'A country is on the Free analytics page');

    // Check the country download is refused with 403 and holds no country.
    $countries = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=countryCode', $session);
    assert_contains('403', $countries['status']);
    assert_false(str_contains($countries['body'], 'QZ'), 'A country was downloaded');
});

// Test: statistics window (#259): a global administrator sees everything on the dashboard
test('statistics window (#259): a global administrator sees everything on the dashboard', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'GlobalAdmin');
    $session = $visitor['session'];

    // Open the analytics page for a long period on a plan with no limit.
    $analytics = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=analytics&from=' . gmdate('Y-m-d', time() - 200 * 86400) . '&to=' . gmdate('Y-m-d'), $session);

    // Check old data is shown and there is no window note.
    assert_contains('OldBrowser259', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'id="analytics-window-note"'));

    // Check the edit page shows the all-time counter and the analytics page shows a country.
    $edit = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=links/edit&id=' . $visitor['link']['code'], $session);
    assert_contains('>77 clicks<', $edit['body']);
    assert_contains('QZ', $analytics['body']);

    // Check the country download works and holds the country.
    $countries = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=countryCode', $session);
    assert_contains('200', $countries['status']);
    assert_contains('QZ', $countries['body']);
});
