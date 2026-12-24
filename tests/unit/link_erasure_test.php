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
 * 🧪 Unit tests — erasing a short link: the parts that need no database (#447)
 * ============================================================================
 *
 * The two checks the owner decided (D-170), the route and its permission, and
 * the security record. tests/integration/zz_link_erasure_447_test.php covers
 * the rest against a real database.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #447
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_auth.php';
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php';
require_once dirname(__DIR__, 2) . '/web/_functions/link_erasure.php';

test('#447: a link staff have blocked may not be erased (D-170)', function (): void // The test runner's case.
{
    assert_true(g2ml_linkErasureRefusedForStaffBlock(['staffDisabledAt' => '2026-12-24 00:00:00'])); // Blocked: refused.
    assert_false(g2ml_linkErasureRefusedForStaffBlock(['staffDisabledAt' => null])); // Not blocked.
});

test('#447: only links made through the API may be erased (D-170)', function (): void // The test runner's case.
{
    foreach (['api', 'cuercode'] as $how) // Made by an app.
    {
        assert_false(g2ml_linkErasureRefusedForHowMade(['createdVia' => $how]), $how); // Allowed.
    }

    foreach (['web', 'import', 'admin', '', null] as $how) // Made by a person, or unknown.
    {
        assert_true(g2ml_linkErasureRefusedForHowMade(['createdVia' => $how]), var_export($how, true)); // Refused.
    }
});

test('#447: urls:erase is a permission of its own, which urls:delete does not include', function (): void // The test runner's case.
{
    assert_true(in_array('urls:erase', g2ml_apiValidScopesList(), true)); // A known permission.
    assert_false(g2ml_apiKeyHasScope(['permissions' => ['urls:delete', 'urls:write', 'urls:read']], 'urls:erase')); // Not implied.
    assert_true(g2ml_apiKeyHasScope(['permissions' => ['urls:erase']], 'urls:erase')); // Given.
});

test('#447: the route is POST erasures/{code} and nothing else', function (): void // The test runner's case.
{
    $table = ['POST erasures/{code}' => ['scope' => 'urls:erase', 'handler' => 'g2ml_apiHandleLinkErase']]; // The one route.

    assert_same('abc', g2ml_apiMatchParamRoute('POST', 'erasures/abc', $table)['code']); // Matched.

    foreach (['GET', 'PUT', 'DELETE'] as $method) // No other method.
    {
        assert_same(null, g2ml_apiMatchParamRoute($method, 'erasures/abc', $table), $method); // Not a route.
    }

    $front = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/index.php'); // The front controller.

    assert_contains("'POST erasures/{code}'", $front); // Listed there.
    assert_contains("'scope'   => 'urls:erase'", $front); // Behind its permission.
});

test('#447: a refusal can say how long to wait', function (): void // The test runner's case.
{
    $waiting = new G2mlApiHandlerException(429, 'Full.', null, 'erase_limit_daily', [], 120); // With a wait.
    $plain   = new G2mlApiHandlerException(404, 'No.'); // Without one.

    assert_same(120, $waiting->getRetryAfter()); // Kept.
    assert_same(null, $plain->getRetryAfter()); // None.
});

test('#447: the record of an erasure is kept even with "Do Not Track" on', function (): void // The test runner's case.
{
    assert_true(g2ml_activityIsSecurityRecord('link_erased', 'success', [])); // Always written.
});

test('#447: the "not erased" condition names the column, with or without a table alias', function (): void // The test runner's case.
{
    assert_same('`s`.`erasedAt` IS NULL', g2ml_linkErasedCondition('s', true)); // With an alias.
    assert_same('`erasedAt` IS NULL', g2ml_linkErasedCondition('', true)); // Without.
    assert_same('1 = 1', g2ml_linkErasedCondition('s', false)); // Before the migration.
});
