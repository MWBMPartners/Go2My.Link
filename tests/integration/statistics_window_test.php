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

    if ($urlUID === false)
    {
        throw new RuntimeException('Could not make a link');
    }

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

        assert_same($days, g2ml_analyticsWindowDays($orgHandle, g2mlWindowTest_user($orgHandle, 'Admin')), $label . ' ' . $tierID);
    }

    $individual = g2mlWindowTest_user('[default]', 'User');
    assert_same(30, g2ml_analyticsWindowDays('[default]', $individual), $label . ' no organisation');

    $staff = g2mlWindowTest_user('w259free', 'GlobalAdmin');
    assert_same(null, g2ml_analyticsWindowDays('w259free', $staff), $label . ' a global administrator\'s key');
    assert_same(null, g2ml_analyticsWindowDays('[default]', $staff), $label . ' a global administrator outside any organisation');
}

test('statistics window (#259): each seeded plan has its number, with the pricing engine off and on', function (): void
{
    $setting = "SELECT `settingValue` AS `v` FROM `tblSettings` WHERE `settingID` = 'billing.pricing_engine_enabled' AND `settingScope` = 'System'";
    $change  = "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'billing.pricing_engine_enabled' AND `settingScope` = 'System'";
    $wasOn   = (string) dbSelectOne($setting)['v'];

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

test('statistics window (#259): changing the plan row changes the window; a plan with no row gets 30', function (): void
{
    $row = "SELECT `tf`.`tierFeatureUID` AS `id` FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` "
        . "WHERE `tf`.`tierID` = 'free' AND `f`.`featureSlug` = 'analytics.retention_days'";
    $id  = (int) dbSelectOne($row)['id'];

    g2mlWindowTest_org('w259free', 'free');
    g2mlWindowTest_run(
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`, `sortOrder`, `isActive`) VALUES ('w259own', 'Own', 997, 1) ON DUPLICATE KEY UPDATE `isActive` = 1"
    );
    g2mlWindowTest_org('w259ownorg', 'w259own');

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

test('statistics window (#259): migration 049 adds the rows, can run twice and keeps a changed value', function () use ($db): void
{
    $count  = "SELECT COUNT(*) AS `rowsFound`, SUM(COALESCE(`tf`.`valueInt`, 0)) AS `days`, SUM(COALESCE(`tf`.`valueBoolean`, 0)) AS `countries` "
        . "FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` "
        . "WHERE `f`.`featureSlug` IN ('analytics.retention_days', 'analytics.geo_country')";
    $remove = "DELETE `tf` FROM `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` WHERE `f`.`featureSlug` IN ('analytics.retention_days', 'analytics.geo_country')";
    $change = "UPDATE `tblTierFeatures` AS `tf` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `tf`.`featureUID` SET `tf`.`valueInt` = ? WHERE `f`.`featureSlug` = 'analytics.retention_days' AND `tf`.`tierID` = 'free'";
    $sql    = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/049_statistics_window_plan_rows.sql');

    assert_same(2, preg_match_all('/INSERT INTO `tblTierFeatures`.*?;/s', $sql, $statements));

    $run = function () use ($db, $statements): void
    {
        foreach ($statements[0] as $statement)
        {
            assert_true(mysqli_query($db, $statement) !== false, mysqli_error($db));
        }
    };

    g2mlWindowTest_run($remove);

    try
    {
        $run();
        assert_same([8, 485, 3], array_map('intval', array_values(dbSelectOne($count))));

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

test('statistics window (#259, D-045): a plan that cannot be read gives 30 days and no country figures', function (): void
{
    g2mlWindowTest_org('w259fault', 'enterprise');
    $userUID = g2mlWindowTest_user('w259fault', 'Admin');
    $staff   = g2mlWindowTest_user('w259fault', 'GlobalAdmin');
    g2mlWindowTest_link('w259fault', $userUID);

    assert_same(null, g2ml_analyticsWindowDays('w259fault', $userUID));
    assert_true(g2ml_analyticsCountryAllowed('w259fault', $userUID));

    $GLOBALS['g2ml_entitlements_tier_lookup_override'] = function (string $orgHandle): array|null|false
    {
        return false;
    };
    g2ml_clearPricingCache();

    try
    {
        assert_same(30, g2ml_analyticsWindowDays('w259fault', $userUID));
        assert_false(g2ml_analyticsCountryAllowed('w259fault', $userUID));
        assert_same(null, g2ml_analyticsWindowDays('w259fault', $staff), 'A global administrator is still unlimited');

        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => 'w259fault', 'userUID' => $userUID], ['from' => '2000-01-01']);
        assert_same(2, $summary['totals']['total_clicks']);
    }
    finally
    {
        unset($GLOBALS['g2ml_entitlements_tier_lookup_override']);
        g2ml_clearPricingCache();
    }
});

test('statistics window (#259, D-045): a registry feature that cannot be found gives 30 days', function (): void
{
    g2mlWindowTest_org('w259gone', 'enterprise');
    $change = "UPDATE `tblFeatures` SET `isActive` = ? WHERE `featureSlug` = 'analytics.retention_days'";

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

    $status = 0;

    try
    {
        $ask();
    }
    catch (G2mlApiHandlerException $refused)
    {
        $status = $refused->getHttpStatusCode();
    }

    assert_same(403, $status);

    $other = g2mlWindowTest_api('g2ml_apiHandleAnalyticsGet', $keyRow, [], ['code' => $link['code']]);
    assert_false(str_contains((string) json_encode($other), 'QZ'), 'No country elsewhere in the reply');

    g2mlWindowTest_org('w259geo', 'basic');
    assert_same('QZ', $ask()['breakdown']['items'][0]['value']);
});

test('statistics window (#259, D-048): the data download holds 30-day counts on Free, all-time without a limit', function (): void
{
    $export = function (int $userUID): array
    {
        $result = g2ml_requestDataExport($userUID);
        assert_true($result['success'], (string) ($result['error'] ?? ''));

        $row  = dbSelectOne('SELECT `exportFilePath` AS `p` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', 'i', [(int) $result['requestUID']]);
        $json = json_decode((string) file_get_contents($row['p']), true);
        unlink($row['p']);

        return $json['data']['short_urls'];
    };

    $person = g2mlWindowTest_user('[default]', 'User');
    $link   = g2mlWindowTest_link('[default]', $person);
    $urls   = $export($person);

    assert_same(1, count($urls));
    assert_same($link['code'], $urls[0]['shortCode']);
    assert_same(2, (int) $urls[0]['clickCount']);
    assert_true($urls[0]['clickCountSince'] !== null);
    assert_false(array_key_exists('urlUID', $urls[0]));

    $staff = g2mlWindowTest_user('[default]', 'GlobalAdmin');
    g2mlWindowTest_link('[default]', $staff);
    $urls = $export($staff);

    assert_same(77, (int) $urls[0]['clickCount']);
    assert_same(null, $urls[0]['clickCountSince']);
});

test('statistics window (#259): the API summary and link routes never return older data, however it is asked', function (): void
{
    g2mlWindowTest_org('w259apifree', 'free');
    $userUID = g2mlWindowTest_user('w259apifree', 'Admin');
    $link    = g2mlWindowTest_link('w259apifree', $userUID);
    $keyRow  = ['orgHandle' => 'w259apifree', 'userUID' => $userUID];
    $old     = gmdate('Y-m-d', time() - 100 * 86400);

    $queries = [
        'default'            => [],
        'from long ago'      => ['from' => '2000-01-01'],
        'around the old one' => ['from' => $old, 'to' => $old],
        'impossible date'    => ['from' => '2020-02-30'],
        'zero date'          => ['from' => '0000-00-00'],
        'both invalid'       => ['from' => '2020-99-99', 'to' => '9999-99-99'],
    ];

    foreach ($queries as $label => $query)
    {
        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', $keyRow, $query);
        $detail  = g2mlWindowTest_api('g2ml_apiHandleAnalyticsGet', $keyRow, $query + ['dimension' => 'browserName'], ['code' => $link['code']]);

        assert_true($summary['totals']['total_clicks'] <= 2, $label . ': summary totals');
        assert_true($detail['totals']['total_clicks'] <= 2, $label . ': link totals');
        assert_false(str_contains((string) json_encode($detail), 'OldBrowser259'), $label . ': breakdown');
        assert_false(str_contains((string) json_encode($detail['clicks_over_time']), $old), $label . ': series');

        foreach ($summary['top_links'] as $top)
        {
            assert_true($top['clicks'] <= 2, $label . ': top links');
        }

        assert_true($summary['period']['from'] >= $summary['_meta']['range']['earliestAllowed'], $label . ': period');
    }

    $asked = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', $keyRow, ['from' => '2000-01-01']);
    assert_true($asked['_meta']['range']['clamped']);
    assert_same(2, $asked['totals']['total_clicks']);
});

test('statistics window (#259): the API shows a paid plan its own window and a global administrator everything', function (): void
{
    $query = ['from' => '2000-01-01'];

    foreach (['basic' => 2, 'premium' => 3, 'enterprise' => 3] as $tierID => $expected)
    {
        $orgHandle = 'w259api' . $tierID;
        g2mlWindowTest_org($orgHandle, $tierID);
        $userUID = g2mlWindowTest_user($orgHandle, 'Admin');
        g2mlWindowTest_link($orgHandle, $userUID);

        $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => $orgHandle, 'userUID' => $userUID], $query);
        assert_same($expected, $summary['totals']['total_clicks'], $tierID);
    }

    g2mlWindowTest_org('w259apistaff', 'free');
    $staff = g2mlWindowTest_user('w259apistaff', 'GlobalAdmin');
    g2mlWindowTest_link('w259apistaff', $staff);

    $summary = g2mlWindowTest_api('g2ml_apiHandleAnalyticsSummary', ['orgHandle' => 'w259apistaff', 'userUID' => $staff], $query);
    assert_same(3, $summary['totals']['total_clicks']);
    assert_false($summary['_meta']['range']['clamped']);
    assert_same(null, $summary['_meta']['range']['earliestAllowed']);
});

test('statistics window (#259): the API link routes give the click count inside the window', function (): void
{
    g2mlWindowTest_org('w259urlfree', 'free');
    $userUID = g2mlWindowTest_user('w259urlfree', 'Admin');
    $link    = g2mlWindowTest_link('w259urlfree', $userUID);
    $keyRow  = ['orgHandle' => 'w259urlfree', 'userUID' => $userUID];

    $one  = g2mlWindowTest_api('g2ml_apiHandleUrlsGet', $keyRow, [], ['code' => $link['code']]);
    $list = g2mlWindowTest_api('g2ml_apiHandleUrlsList', $keyRow);

    assert_same(2, $one['click_count']);
    assert_true($one['click_count_since'] !== null);
    assert_same(2, $list['items'][0]['click_count']);

    g2mlWindowTest_org('w259urlfree', 'enterprise');
    $all = g2mlWindowTest_api('g2ml_apiHandleUrlsGet', $keyRow, [], ['code' => $link['code']]);

    assert_same(77, $all['click_count'], 'No limit: the stored counter');
    assert_same(null, $all['click_count_since']);
    assert_same(77, (int) dbSelectOne('SELECT `clickCount` AS `c` FROM `tblShortURLs` WHERE `urlUID` = ?', 'i', [$link['urlUID']])['c'], 'Nothing is changed');
});

test('statistics window (#259): over HTTP the API reports the range in meta', function (): void
{
    g2mlWindowTest_org('w259httporg', 'basic');
    $userUID = g2mlWindowTest_user('w259httporg', 'Admin');
    g2mlWindowTest_link('w259httporg', $userUID);
    $made = g2ml_apiGenerateKey($userUID, 'w259httporg', 'Window', ['analytics:read'], null);

    assert_true($made['success'], (string) ($made['error'] ?? ''));

    $answer = g2mlApiPlanTest_call($made['plaintextKey'], 'analytics&from=2000-01-01');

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

test('statistics window (#259): the CSV download never holds older data on Free', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'User');
    $old     = gmdate('Y-m-d', time() - 100 * 86400);

    $asks = [
        'range=90'                                                   => true,
        'from=2000-01-01&to=' . gmdate('Y-m-d')                      => true,
        'from=' . $old . '&to=' . $old                               => true,
        ''                                                           => false,
        'range=7&code=' . $visitor['link']['code']                   => false,
    ];

    foreach ($asks as $ask => $clamped)
    {
        $csv = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=browserName&' . $ask, $visitor['session']);

        assert_contains('200', $csv['status'], $ask);
        assert_false(str_contains($csv['body'], 'OldBrowser259'), $ask . ': old data downloaded');
        assert_same($clamped, str_contains($csv['headers'], 'X-G2ML-Range-Clamped: 1'), $ask . ': header');
    }

    $totals = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=totals&from=2000-01-01&to=' . gmdate('Y-m-d'), $visitor['session']);
    $lines  = explode("\n", trim($totals['body']));

    assert_same('2', trim(str_getcsv((string) end($lines), ',', '"', '')[0]), $totals['body']);
});

test('statistics window (#259): the dashboard pages show Free only the window', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'User');
    $session = $visitor['session'];

    $analytics = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=analytics&from=2000-01-01&to=' . gmdate('Y-m-d'), $session);

    assert_contains('NewBrowser259', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'OldBrowser259'), 'Old data on the analytics page');
    assert_contains('id="analytics-window-clamped"', $analytics['body']);
    assert_contains('id="analytics-window-note"', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'range=90'), 'A 90-day choice is offered');
    assert_contains('min="' . gmdate('Y-m-d', time() - 30 * 86400) . '"', $analytics['body']);

    $pages = [
        'home'  => '/index.php',
        'links' => '/index.php?route=links',
        'edit'  => '/index.php?route=links/edit&id=' . $visitor['link']['code'],
    ];

    foreach ($pages as $name => $path)
    {
        $page = g2mlDebugTest_get('admin', 'localhost', $path, $session);

        assert_contains($visitor['link']['code'], $page['body'], $name . ' did not show the link');
        assert_false(preg_match('/>\s*77( clicks)?\s*</', $page['body']) === 1, $name . ' shows the all-time counter');
        assert_contains('30 days', $page['body'], $name . ' does not say what the figure covers');
    }

    $edit = g2mlDebugTest_get('admin', 'localhost', $pages['edit'], $session);
    assert_contains('>2 clicks in the last 30 days<', $edit['body']);

    assert_contains('id="analytics-country-not-in-plan"', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'QZ'), 'A country is on the Free analytics page');

    $countries = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=countryCode', $session);
    assert_contains('403', $countries['status']);
    assert_false(str_contains($countries['body'], 'QZ'), 'A country was downloaded');
});

test('statistics window (#259): a global administrator sees everything on the dashboard', function () use ($db): void
{
    $visitor = g2mlWindowTest_visitor($db, 'GlobalAdmin');
    $session = $visitor['session'];

    $analytics = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=analytics&from=' . gmdate('Y-m-d', time() - 200 * 86400) . '&to=' . gmdate('Y-m-d'), $session);

    assert_contains('OldBrowser259', $analytics['body']);
    assert_false(str_contains($analytics['body'], 'id="analytics-window-note"'));

    $edit = g2mlDebugTest_get('admin', 'localhost', '/index.php?route=links/edit&id=' . $visitor['link']['code'], $session);
    assert_contains('>77 clicks<', $edit['body']);
    assert_contains('QZ', $analytics['body']);

    $countries = g2mlDebugTest_get('admin', 'localhost', '/analytics-export.php?type=breakdown&dimension=countryCode', $session);
    assert_contains('200', $countries['status']);
    assert_contains('QZ', $countries['body']);
});
