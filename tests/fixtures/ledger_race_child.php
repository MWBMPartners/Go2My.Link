<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Helper for tests/integration/ledger_test.php (W3, #383). NOT a test: it is
 * started as a separate PHP process, once for each competing caller, so the
 * run lock is tried by real parallel connections. It opens its own connection
 * to the throwaway database named in the G2ML_W3_CONNECTION environment
 * variable, waits until the shared start time, tries to take the lock over
 * from a stale holder, and prints one line: "WON", "LOST:<reason>" or "ERROR".
 * It lives in tests/fixtures so the integration runner does not run it.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php';
require_once dirname(__DIR__) . '/database_helpers.php';

$settings = json_decode((string) getenv('G2ML_W3_CONNECTION'), true); // Connection details.

if (!is_array($settings))
{
    echo "ERROR\n";
    exit(1);
}

mysqli_report(MYSQLI_REPORT_OFF); // Failures come back as false.

$socket = false;

if (isset($settings['socket']) && $settings['socket'] !== '')
{
    $socket = (string) $settings['socket'];
}

$connection = g2ml_test_connect($socket, (string) $settings['host'], (int) $settings['port'], (string) $settings['database'], (string) $settings['user'], (string) $settings['password']);

if ($connection === null)
{
    echo "ERROR\n";
    exit(1);
}

mysqli_set_charset($connection, 'utf8mb4');

// Wait for the shared start time, so the callers really do run together.
$startAt = (float) $settings['startAt'];

while (microtime(true) < $startAt)
{
    usleep(200);
}

$answer = g2ml_runLockAcquire($connection, array('via' => 'command_line', 'copyName' => 'race'), true);

if ($answer['acquired'] === true)
{
    echo "WON\n";
}
else
{
    echo 'LOST:' . $answer['reason'] . "\n";
}
