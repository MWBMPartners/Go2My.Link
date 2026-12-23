<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Helper for tests/integration/plan_engine_test.php (W4, #383). NOT a test: it
 * is started as a separate PHP process, so that one run of the plan engine
 * really is working on a step (a migration that calls a slow stored procedure)
 * while the test looks at the database from its own connection. It reads the
 * connection, the folder and the list of steps from the G2ML_W4_CHILD
 * environment variable (JSON), runs one upgrade call and prints one line: the
 * status the engine answered with, or "ERROR". It lives in tests/fixtures so
 * the integration runner does not run it.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';
require_once dirname(__DIR__) . '/database_helpers.php';

$settings = json_decode((string) getenv('G2ML_W4_CHILD'), true); // Connection details, folder and list of steps.

if (!is_array($settings)) // Nothing usable was passed.
{
    echo "ERROR\n";
    exit(1);
}

mysqli_report(MYSQLI_REPORT_OFF); // Failures come back as false.

$socket = false; // No socket unless one is given.

if (isset($settings['socket']) && $settings['socket'] !== '') // A socket was given.
{
    $socket = (string) $settings['socket'];
}

$connection = g2ml_test_connect($socket, (string) $settings['host'], (int) $settings['port'], (string) $settings['database'], (string) $settings['user'], (string) $settings['password']); // Its own connection.

if ($connection === null) // Could not connect.
{
    echo "ERROR\n";
    exit(1);
}

mysqli_set_charset($connection, 'utf8mb4'); // Text as utf8mb4.

$answer = g2ml_planRun($connection, (string) $settings['root'], 'upgrade', array('manifest' => $settings['manifest'], 'sqlRoot' => (string) $settings['root'], 'budgetSeconds' => 60)); // One call.

echo $answer['status'] . "\n"; // What the engine said.
exit(0);
