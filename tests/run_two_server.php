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
 * 🧪 Go2My.Link — Two-server Test Runner (L6 of the installer live import)
 * ============================================================================
 *
 * Runs every tests/two_server/*_test.php against TWO separate database
 * servers: one standing in for the OLD MWlink server (with a self-signed
 * certificate) and one for the NEW site's server. Normally it is started by
 * scripts/test-two-server.sh, which makes the servers on a private Docker
 * network and gives their details through these environment variables:
 *
 *   G2ML_TS_OLD_HOST, G2ML_TS_OLD_PORT, G2ML_TS_OLD_ROOT_PASS   the old server
 *   G2ML_TS_NEW_HOST, G2ML_TS_NEW_PORT                          the new server
 *                                                               (root, no password)
 *   G2ML_TS_PLAIN_HOST, G2ML_TS_PLAIN_PORT, G2ML_TS_PLAIN_ROOT_PASS
 *                                                               a server with no encryption
 *   G2ML_TS_CA_FILE                                             the old server's certificate
 *
 * When the first two servers are not both reachable, it prints "SKIPPED (no
 * two-server test environment)" and exits 0, the same way
 * tests/run_integration.php does, so it never fails a machine that has no
 * second server. A result is only worth something when its output starts with
 * the "Old server:" and "New server:" lines.
 *
 * It is NOT run by tests/run.php (unit) or tests/run_integration.php: those
 * never look in tests/two_server/.
 *
 * Usage:  sh scripts/test-two-server.sh
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

// Throwaway encryption constants of valid length, as tests/run.php makes them.
if (!defined('ENCRYPTION_SALT'))
{
    define('ENCRYPTION_SALT', str_repeat('a1b2c3d4', 8));
}

// Define a made-up second encryption key of valid length when none is set.
if (!defined('ENCRYPTION_KEY_SECONDARY'))
{
    define('ENCRYPTION_KEY_SECONDARY', str_repeat('9f8e7d6c', 8));
}

// Use the live copy channel when none is set.
if (!defined('G2ML_COPY_CHANNEL'))
{
    define('G2ML_COPY_CHANNEL', 'live');
}

// Start with an empty session, as a command-line run has none.
$_SESSION = array();

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/database_helpers.php';

// Make database calls return false on failure instead of throwing, so the tests can look at the result.
mysqli_report(MYSQLI_REPORT_OFF);

// Read the host names of the old and new test servers from the environment.
$g2mlTsOldHost = getenv('G2ML_TS_OLD_HOST');
$g2mlTsNewHost = getenv('G2ML_TS_NEW_HOST');

// Without both host names there is no test environment, so say so and stop without a failure.
if ($g2mlTsOldHost === false || $g2mlTsOldHost === '' || $g2mlTsNewHost === false || $g2mlTsNewHost === '')
{
    echo 'SKIPPED (no two-server test environment)' . PHP_EOL;
    exit(0);
}

require_once __DIR__ . '/two_server/helpers.php';

// Connect to the old and new servers as the administrator account.
$g2mlTsOldRoot = g2ml_ts_root('old');
$g2mlTsNewRoot = g2ml_ts_root('new');

// If either server cannot be reached, say so and stop without a failure.
if ($g2mlTsOldRoot === null || $g2mlTsNewRoot === null)
{
    echo 'SKIPPED (no two-server test environment: a server is not reachable)' . PHP_EOL;
    exit(0);
}

// Say which servers this run used, so a saved result says what it was run against.
echo 'Old server: ' . mysqli_get_server_info($g2mlTsOldRoot) . PHP_EOL;
echo 'New server: ' . mysqli_get_server_info($g2mlTsNewRoot) . PHP_EOL;

// Try the third, plain server, which is optional.
$g2mlTsPlainRoot = g2ml_ts_root('plain');

// Say which version the plain server runs, when it is there.
if ($g2mlTsPlainRoot !== null)
{
    echo 'Plain server: ' . mysqli_get_server_info($g2mlTsPlainRoot) . PHP_EOL;
}

// Find every two-server test file.
$testFiles = glob(__DIR__ . '/two_server/*_test.php');

// Stop with a failure when there are none, because that would hide a broken setup.
if ($testFiles === false || count($testFiles) === 0)
{
    echo 'No two-server tests found' . PHP_EOL;
    exit(1);
}

// Run the files in name order.
sort($testFiles);

// Load each test file, which registers its tests.
foreach ($testFiles as $testFile)
{
    require_once $testFile;
}

// Run every registered test and count the failures.
$failureCount = g2ml_test_run_all();

// Exit with a failure code when any test failed.
if ($failureCount > 0)
{
    exit(1);
}

// Every test passed.
exit(0);
