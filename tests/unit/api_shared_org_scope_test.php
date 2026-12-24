<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Unit tests — the limit on a shared-organisation API key (#453)
 * ============================================================================
 *
 * The database ignores capitals, accents and trailing spaces in an
 * organisation's handle. The key check asks the database whether a key's handle
 * is the shared one (tested in the database suite); the handlers also compare
 * without capitals or trailing spaces, which is what is tested here.
 * A shared-organisation key with no owner must see no statistics at all.
 *
 * Needs no database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #453
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php';
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';
require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/urls.php';
require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/analytics.php';

test('#453: the shared organisation is recognised whatever its capitals', function (): void // The test runner's case.
{
    foreach (['[default]', '[DEFAULT]', '[Default] '] as $handle) // Other capitals and a trailing space.
    {
        $keyRow = ['orgHandle' => $handle, 'userUID' => 7]; // A key of the shared organisation.

        assert_same([' AND createdByUserUID = ?', 'i', [7]], g2ml_apiUrlsOwnerLimit($keyRow), 'links of ' . $handle); // Limited to its owner.
        assert_same(7, g2ml_apiAnalyticsUserScope($keyRow), 'statistics of ' . $handle); // The same limit.
        assert_same('https://own.example/abc', g2ml_apiShortAddress('abc', true, $handle, 'own.example'), 'address of ' . $handle); // As the create reply said.
    }

    assert_same(['', '', []], g2ml_apiUrlsOwnerLimit(['orgHandle' => 'acme', 'userUID' => 7])); // A real organisation: no limit.
    assert_same(null, g2ml_apiAnalyticsUserScope(['orgHandle' => 'acme', 'userUID' => 7])); // The same for statistics.
});

test('#453: a shared-organisation key with no owner is limited to nothing, not to everything', function (): void // The test runner's case.
{
    foreach ([['orgHandle' => '[default]'], ['orgHandle' => '[default]', 'userUID' => 0]] as $keyRow) // No owner named.
    {
        $scope = g2ml_apiAnalyticsUserScope($keyRow); // What the handlers pass on.

        foreach ([_g2ml_analyticsClickWhere('[default]', null, 'a', 'b', $scope), _g2ml_analyticsDailyWhere('[default]', null, 'a', 'b', $scope)] as $where) // Both tables.
        {
            assert_contains('`createdByUserUID` = ?', $where['where']); // The owner condition is there.
            assert_same($scope, $where['params'][4]); // With a number no user has.
            assert_true($scope < 0); // Negative, so it matches no row.
        }
    }

    // The dashboard passes null (a real organisation) or 0, and both keep their old meaning.
    assert_same(3, count(_g2ml_analyticsClickWhere('acme', null, 'a', 'b', null)['params'])); // No owner condition.
    assert_same(3, count(_g2ml_analyticsDailyWhere('acme', null, 'a', 'b', 0)['params'])); // No owner condition.
});
