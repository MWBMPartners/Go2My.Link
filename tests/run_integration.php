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
 * 🧪 Go2My.Link — Integration Test Runner (DB-backed)
 * ============================================================================
 *
 * Discovers and runs every tests/integration/*.php against a MySQL server
 * described by environment variables:
 *
 *   G2ML_TEST_DB_SOCKET   Unix socket path (preferred on a local throwaway).
 *   G2ML_TEST_DB_HOST     Host name (used when no socket is given).
 *   G2ML_TEST_DB_PORT     Port (defaults to 3306 when a host is used).
 *   G2ML_TEST_DB_NAME     Database/schema name (defaults to mwtools_Go2MyLink).
 *   G2ML_TEST_DB_USER     User (defaults to 'root').
 *   G2ML_TEST_DB_PASS     Password (defaults to empty).
 *
 * If no database is reachable, the runner prints "SKIPPED (no test DB)" and
 * exits 0. It NEVER hard-fails merely because a test DB is unconfigured, so
 * an unconfigured CI environment stays green. A reachable DB whose tests fail
 * DOES exit non-zero.
 *
 * Each integration test file is expected to define a function
 * g2ml_register_integration_tests(mysqli $db) that registers test() cases
 * using the bootstrap harness.
 *
 * Usage:  php tests/run_integration.php
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @author     MWBM Partners Ltd (MWservices)
 * @since      Phase v1.0.0 (autopilot STABILIZE)
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

// Start with an empty session array, as a web request would.
$_SESSION = array();

// The tests that call functions directly act as the live copy, so that its
// clean-ups run (#158). Tests that go through the web server write their own
// .g2ml-channel file instead.
define('G2ML_COPY_CHANNEL', 'live');

// The environment and connection helpers, shared with the page checks (#341).
require_once __DIR__ . '/database_helpers.php';

// ----------------------------------------------------------------------------
// Resolve connection parameters from the environment.
// ----------------------------------------------------------------------------
$socket   = getenv('G2ML_TEST_DB_SOCKET');
$host     = g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1');
$portRaw  = g2ml_test_env('G2ML_TEST_DB_PORT', '3306');
$port     = (int) $portRaw;
$database = g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink');
$user     = g2ml_test_env('G2ML_TEST_DB_USER', 'root');
$password = g2ml_test_env('G2ML_TEST_DB_PASS', '');

// Suppress mysqli exceptions/warnings so we can detect "no DB" gracefully.
mysqli_report(MYSQLI_REPORT_OFF);

// Connect to the test database; the result is null when none is reachable.
$db = g2ml_test_connect($socket, $host, $port, $database, $user, $password);

// With no database the run is skipped, not failed.
if ($db === null)
{
    echo 'SKIPPED (no test DB)' . PHP_EOL;
    exit(0);
}

// Use the full Unicode character set for everything this run reads and writes.
mysqli_set_charset($db, 'utf8mb4');

/**
 * Say whether the test database is MariaDB rather than MySQL (#330). The live
 * host runs MariaDB and the suite runs on both, and a few answers differ by
 * engine in ways the product does not depend on — for example the error
 * number for a broken CHECK rule (MySQL 3819, MariaDB 4025). A test uses this
 * to expect the right one for the engine it is on, never to skip a check.
 *
 * @param  mysqli $connection
 * @return bool
 */
function g2ml_test_db_is_mariadb(mysqli $connection): bool
{
    return str_contains(mysqli_get_server_info($connection), 'MariaDB');
}

// So that no test which loads a whole page can set the page-visit clean-up off
// by chance, that route is closed for the run (#253); a test that wants it sets
// the number itself. The value found here is put back when the run ends.
$g2mlDivisorResult = mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'");

// Without the settings table nothing is changed and the tests report why.
if ($g2mlDivisorResult !== false)
{
    // The one row, if there is one.
    $g2mlDivisorRow = mysqli_fetch_assoc($g2mlDivisorResult);

    // Only a row that exists is changed and put back.
    if (is_array($g2mlDivisorRow))
    {
        // A shutdown function also runs when a test ends the run with a fatal error:
        // https://www.php.net/manual/en/function.register-shutdown-function.php
        register_shutdown_function(function () use ($db, $g2mlDivisorRow): void
        {
            // Prepared statement: the saved value goes back.
            $statement = mysqli_prepare($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'");
            // The saved value, as text.
            mysqli_stmt_bind_param($statement, 's', $g2mlDivisorRow['settingValue']);
            // Write it.
            mysqli_stmt_execute($statement);
            // Release the statement.
            mysqli_stmt_close($statement);
        });

        // Close the page-visit route for the run.
        mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'");
    }
}

// Tests that go through the web server run the site in other processes, where
// the stand-in set in bootstrap.php does not reach. So the leaked password
// check (#351) is switched off for the run, and no test contacts the service; a
// test of the check switches it on itself, with a stand-in. The value found
// here is put back when the run ends.
$g2mlLeakResult = mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'");

// If the setting cannot be read, the check could not be switched off, so the
// run must not go ahead.
if ($g2mlLeakResult === false)
{
    // Say what happened and stop.
    echo 'ERROR: the setting security.password_leak_check could not be read: ' . mysqli_error($db) . PHP_EOL;
    // A failed run.
    exit(1);
}

// The one row, if there is one.
$g2mlLeakRow = mysqli_fetch_assoc($g2mlLeakResult);

// No row would leave the check on, so the run must not go ahead.
if (!is_array($g2mlLeakRow))
{
    // Say what is missing and stop.
    echo 'ERROR: the setting security.password_leak_check is missing (seed 135). Import the seeds first.' . PHP_EOL;
    // A failed run.
    exit(1);
}

// A '0' found here is almost certainly left by a run that was stopped before
// it could put the value back. It is not saved as the value to restore: the
// seeded value, on, goes back instead.
if ($g2mlLeakRow['settingValue'] === '0')
{
    // The value seed 135 starts with.
    $g2mlLeakRow['settingValue'] = '1';
}

// Put that value back at the end.
register_shutdown_function(function () use ($db, $g2mlLeakRow): void
{
    // Prepared statement: the saved value goes back.
    $statement = mysqli_prepare($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'");
    // The saved value, as text.
    mysqli_stmt_bind_param($statement, 's', $g2mlLeakRow['settingValue']);
    // Write it.
    mysqli_stmt_execute($statement);
    // Release the statement.
    mysqli_stmt_close($statement);
});

// Switched off for the run. If that fails, stop.
if (mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'") !== true)
{
    // Say what happened.
    echo 'ERROR: the setting security.password_leak_check could not be switched off for the run: ' . mysqli_error($db) . PHP_EOL;
    // A failed run.
    exit(1);
}

// Print which engine and version this run used, so a saved result says what
// it was run against.
echo 'Database server: ' . mysqli_get_server_info($db) . PHP_EOL;

// ----------------------------------------------------------------------------
// Discover and register integration tests.
// ----------------------------------------------------------------------------
$integrationDirectory = __DIR__ . '/integration';
$pattern              = $integrationDirectory . '/*.php';
$testFiles            = glob($pattern);

// If the search failed or found no test files there is nothing to run.
if ($testFiles === false || count($testFiles) === 0)
{
    echo 'No integration tests found in ' . $integrationDirectory . PHP_EOL;
    exit(0);
}

// Run the test files in a steady, alphabetical order.
sort($testFiles);

// Load every integration test file so each one defines its tests.
foreach ($testFiles as $testFile)
{
    require_once $testFile;
}

// Register the test cases, but only if a loaded file defined the function that does it.
if (function_exists('g2ml_register_integration_tests'))
{
    g2ml_register_integration_tests($db);
}

// ----------------------------------------------------------------------------
// Run and gate.
// ----------------------------------------------------------------------------
$failureCount = g2ml_test_run_all();

// Any failed test makes the whole run exit with a non-zero code.
if ($failureCount > 0)
{
    exit(1);
}

// Every test passed.
exit(0);
