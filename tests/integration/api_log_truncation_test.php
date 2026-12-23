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
 * 🧪 Integration tests — API audit-log write is robust to oversized input
 * ============================================================================
 *
 * SECURITY REGRESSION (API adversarial audit): tblAPIRequestLog.endpoint is a
 * VARCHAR(255) that embeds the RAW, unsanitised `_apiroute`, and httpMethod is
 * a VARCHAR(10). Before the fix, g2ml_apiLogRequest() bound these values
 * straight into the INSERT with no length cap, so a request carrying a
 * >255-character route made the INSERT throw under MySQL strict mode. That
 * exception is swallowed (logging must never break a request), silently
 * dropping the audit row.
 *
 * That drop is the exploit: the DB-backed rate limiter AND the pre-auth IP
 * failed-auth backoff both COUNT rows in this table, so an unlogged request is
 * an UNCOUNTED one. An attacker could flood invalid-key requests (each still
 * paying the full g2ml_apiVerifyKey() cost) carrying an over-length route, and
 * none of the resulting 401s would ever be logged OR count toward the backoff
 * — defeating the exact control that exists to throttle that flood.
 *
 * These tests drive the REAL g2ml_apiLogRequest() / g2ml_apiCheckPreAuthBackoff()
 * against a freshly imported schema and prove: (1) an oversized endpoint/method
 * now writes a bounded row instead of dropping it, and (2) those 401s DO count
 * toward the pre-auth backoff (the bypass is closed).
 *
 * Registration model mirrors api_v1_urls_test.php: cases register at INCLUDE
 * time using the $db handle from run_integration.php's script scope. Helper
 * names are prefixed g2ml_apilog_test_* to avoid redeclaration alongside
 * sibling integration files. With no reachable test DB the runner skips before
 * this file is ever included.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.1.0 — Phase 7 (API adversarial audit)
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// ----------------------------------------------------------------------------
// Point the application DB layer (getDB) at the same throwaway server. Each
// constant is guarded individually so this file composes with any sibling
// integration file that already defined them.
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlApiLogTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use the local machine when no database host is given.
    if ($g2mlApiLogTestHost === false || $g2mlApiLogTestHost === '')
    {
        $g2mlApiLogTestHost = '127.0.0.1';
    }

    // Tell the application the database host.
    define('DB_HOST', $g2mlApiLogTestHost);
}

// Take the database port from the environment when the application has none yet.
if (!defined('DB_PORT'))
{
    $g2mlApiLogTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Use the standard MySQL port when none is given.
    if ($g2mlApiLogTestPortRaw === false || $g2mlApiLogTestPortRaw === '')
    {
        $g2mlApiLogTestPortRaw = '3306';
    }

    // Tell the application the database port, as a number.
    define('DB_PORT', (int) $g2mlApiLogTestPortRaw);
}

// Take the database user from the environment when the application has none yet.
if (!defined('DB_USER'))
{
    $g2mlApiLogTestUser = getenv('G2ML_TEST_DB_USER');

    // Use the administrator account when none is given.
    if ($g2mlApiLogTestUser === false || $g2mlApiLogTestUser === '')
    {
        $g2mlApiLogTestUser = 'root';
    }

    // Tell the application the database user.
    define('DB_USER', $g2mlApiLogTestUser);
}

// Take the database password from the environment when the application has none yet.
if (!defined('DB_PASS'))
{
    $g2mlApiLogTestPass = getenv('G2ML_TEST_DB_PASS');

    // An unset password means an empty password; an empty value is kept as it is.
    if ($g2mlApiLogTestPass === false)
    {
        $g2mlApiLogTestPass = '';
    }

    // Tell the application the database password.
    define('DB_PASS', $g2mlApiLogTestPass);
}

// Take the database name from the environment when the application has none yet.
if (!defined('DB_NAME'))
{
    $g2mlApiLogTestName = getenv('G2ML_TEST_DB_NAME');

    // Use the project's usual development database name when none is given.
    if ($g2mlApiLogTestName === false || $g2mlApiLogTestName === '')
    {
        $g2mlApiLogTestName = 'mwtools_Go2MyLink';
    }

    // Tell the application the database name.
    define('DB_NAME', $g2mlApiLogTestName);
}

// Use the four-byte Unicode character set when the application has no setting yet.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// Load the real application code under test and its dependencies.
// ----------------------------------------------------------------------------
$g2mlApiLogFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlApiLogFunctionsDir . '/db_connect.php';
require_once $g2mlApiLogFunctionsDir . '/db_query.php';
require_once $g2mlApiLogFunctionsDir . '/security.php';
require_once $g2mlApiLogFunctionsDir . '/settings.php';
require_once $g2mlApiLogFunctionsDir . '/api_ratelimit.php';

// ----------------------------------------------------------------------------
// Helpers
// ----------------------------------------------------------------------------

/**
 * Delete all tblAPIRequestLog rows for an IP (cleanup between tests).
 *
 * @param  mysqli $db
 * @param  string $ipAddress
 * @return void
 */
function g2ml_apilog_test_clear(mysqli $db, string $ipAddress): void
{
    $statement = mysqli_prepare($db, 'DELETE FROM `tblAPIRequestLog` WHERE `ipAddress` = ?');
    mysqli_stmt_bind_param($statement, 's', $ipAddress);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
}

/**
 * Count / read back the single stored row for an IP.
 *
 * @param  mysqli $db
 * @param  string $ipAddress
 * @return array|null  ['cnt'=>int, 'endpointLen'=>int, 'methodLen'=>int] or null.
 */
function g2ml_apilog_test_read(mysqli $db, string $ipAddress): ?array
{
    $statement = mysqli_prepare(
        $db,
        'SELECT COUNT(*) AS cnt, MAX(CHAR_LENGTH(`endpoint`)) AS endpointLen, '
        . 'MAX(CHAR_LENGTH(`httpMethod`)) AS methodLen '
        . 'FROM `tblAPIRequestLog` WHERE `ipAddress` = ?'
    );

    // Run the query for this address and read the one result row.
    mysqli_stmt_bind_param($statement, 's', $ipAddress);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    // No row at all means nothing was read back.
    if ($row === null)
    {
        return null;
    }

    return [
        'cnt'         => (int) $row['cnt'],
        'endpointLen' => (int) $row['endpointLen'],
        'methodLen'   => (int) $row['methodLen'],
    ];
}

// ============================================================================
// (1) An oversized endpoint/method must write a BOUNDED row, never drop it.
// ============================================================================

// An over-long endpoint and method must still write an audit row, cut to fit its columns.
test('apiLogRequest: an oversized endpoint + method writes a bounded audit row instead of silently dropping it', function () use ($db): void
{
    $ip = '198.51.100.11';
    g2ml_apilog_test_clear($db, $ip);
    loadSettingsCache();

    // The exact attack shape: a >255-char route and a >10-char HTTP method.
    $oversizedEndpoint = '/api/v1/' . str_repeat('A', 400);
    $oversizedMethod   = str_repeat('G', 40);

    // Log a request whose route is over 255 characters and whose method is over 10.
    g2ml_apiLogRequest(null, $oversizedEndpoint, $oversizedMethod, 401, 5, $ip, 'audit-test-UA', null);

    // Read back what was stored for this address.
    $stored = g2ml_apilog_test_read($db, $ip);

    // The row exists, was written once, and both values fit their columns.
    assert_true(is_array($stored), 'A stored row must be readable');
    assert_same(1, $stored['cnt'], 'The audit row MUST be written (before the fix the INSERT threw and the row was dropped)');
    assert_true($stored['endpointLen'] <= 255, 'The stored endpoint must be bounded to the VARCHAR(255) column width');
    assert_true($stored['methodLen'] <= 10, 'The stored httpMethod must be bounded to the VARCHAR(10) column width');

    // Remove the test rows.
    g2ml_apilog_test_clear($db, $ip);
});

// ============================================================================
// (2) Oversized-endpoint 401s must STILL count toward the pre-auth backoff —
//     i.e. the failed-auth-flood bypass is closed.
// ============================================================================

// Over-long routes on failed sign-ins must still count toward the backoff.
test('apiLogRequest: oversized-endpoint 401s are logged and DO count toward the pre-auth backoff (bypass closed)', function () use ($db): void
{
    $ip = '198.51.100.12';
    g2ml_apilog_test_clear($db, $ip);

    // Lower the threshold to 3 for a deterministic test, then restore it.
    mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '3' WHERE `settingID` = 'api.preauth_fail_per_minute'");
    loadSettingsCache();

    // Precondition: with no logged 401s the IP is allowed.
    $before = g2ml_apiCheckPreAuthBackoff($ip);
    assert_true($before['allowed'], 'Precondition: an IP with no logged 401s must be allowed');

    // Three failed-auth attempts, each carrying an OVER-LENGTH route — exactly
    // the shape that used to escape logging (and therefore the backoff count).
    $oversizedEndpoint = '/api/v1/' . str_repeat('B', 500);

    // Log three failed attempts with the over-long route.
    for ($attempt = 0; $attempt < 3; $attempt++)
    {
        g2ml_apiLogRequest(null, $oversizedEndpoint, 'GET', 401, 3, $ip, 'flood-UA', null);
    }

    // The backoff must now refuse this address and say to wait 60 seconds.
    $after = g2ml_apiCheckPreAuthBackoff($ip);
    assert_false($after['allowed'], 'Three oversized-endpoint 401s MUST be logged and counted — the backoff must now trip (before the fix they were dropped and never counted)');
    assert_same(60, $after['retryAfter'], 'A tripped backoff must report a 60s Retry-After');

    // Restore the seeded default and clean up so this never leaks into siblings.
    mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '20' WHERE `settingID` = 'api.preauth_fail_per_minute'");
    loadSettingsCache();
    g2ml_apilog_test_clear($db, $ip);
});

// ============================================================================
// (3) #330 — a deeply nested request body must not drop the audit row.
//
// The requestBody column is JSON. MariaDB, which the live host runs, refuses
// a JSON value nested 32 or more levels deep (it fails the column's own
// JSON_VALID check, error 4025); MySQL refuses one deeper than 100 (error
// 3157). Before the fix, a body nested that deeply — which any caller can
// send — made the INSERT fail, so the request was never logged and never
// counted by the rate limiter or the failed-sign-in backoff. Now the body is
// replaced by a short note when it is too deeply nested, and the row is kept.
// ============================================================================

/**
 * Build a request body nested $levels levels deep, counting the body itself
 * as the first level: ['a' => ['a' => ... ['a' => 'end'] ...]].
 *
 * @param  int $levels
 * @return array<string, mixed>
 */
function g2ml_apilog_test_nested_body(int $levels): array
{
    $body = ['a' => 'end'];

    // Wrap the body in one more level each time round.
    for ($level = 1; $level < $levels; $level++)
    {
        $body = ['a' => $body];
    }

    return $body;
}

/**
 * Read back the stored request body for an IP (the newest row).
 *
 * @param  mysqli $db
 * @param  string $ipAddress
 * @return string|null
 */
function g2ml_apilog_test_body(mysqli $db, string $ipAddress): ?string
{
    $statement = mysqli_prepare($db, 'SELECT `requestBody` FROM `tblAPIRequestLog` WHERE `ipAddress` = ? ORDER BY `requestUID` DESC LIMIT 1');
    mysqli_stmt_bind_param($statement, 's', $ipAddress);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    // No row means no body was read back.
    if ($row === null)
    {
        return null;
    }

    return $row['requestBody'];
}

// A body nested too deeply for the JSON column is replaced by a note and the row is still written.
test('apiLogRequest (#330): a body nested too deeply for the JSON column is replaced by a note, and the row is still written', function () use ($db): void
{
    $ip = '198.51.100.13';
    g2ml_apilog_test_clear($db, $ip);
    loadSettingsCache();

    // 31 levels: the deepest MariaDB accepts. Stored in full on both engines.
    g2ml_apiLogRequest(null, '/api/v1/urls', 'POST', 401, 3, $ip, 'depth-UA', g2ml_apilog_test_nested_body(31));
    $stored = g2ml_apilog_test_read($db, $ip);
    assert_same(1, $stored['cnt'], 'A body 31 levels deep is logged');
    assert_json_same(g2ml_apilog_test_nested_body(31), g2ml_apilog_test_body($db, $ip), 'A body 31 levels deep is stored in full');

    // 32 levels (MariaDB refuses it), 40, and 120 (MySQL refuses that too).
    $expectedRows = 1;

    // Try three depths that one or both database engines refuse.
    foreach ([32, 40, 120] as $levels)
    {
        g2ml_apiLogRequest(null, '/api/v1/urls', 'POST', 401, 3, $ip, 'depth-UA', g2ml_apilog_test_nested_body($levels));
        $expectedRows = $expectedRows + 1;

        // Read back how many rows there are for this address.
        $stored = g2ml_apilog_test_read($db, $ip);
        assert_same($expectedRows, $stored['cnt'], 'A body ' . $levels . ' levels deep must still write its audit row, so the request is counted');
        assert_json_same(
            ['_note' => 'request body omitted from audit log (nested too deeply)'],
            g2ml_apilog_test_body($db, $ip),
            'A body ' . $levels . ' levels deep is replaced by a short note'
        );
    }

    // Remove the test rows.
    g2ml_apilog_test_clear($db, $ip);
});
