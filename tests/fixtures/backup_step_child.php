<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Runs one g2ml_backupStep() in a process of its own, so that
 * tests/integration/backup_test.php can kill it part way (#383 W6).
 *
 * Arguments: database name, copy folder, run ID, and how many pieces to
 * finish before the process kills itself between doing the next piece and
 * recording it (0 = never).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W6)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/database_helpers.php';                  // Connecting.
require_once dirname(__DIR__, 2) . '/web/_functions/setup/backup.php';    // The library.

define('G2ML_COPY_CHANNEL', 'live'); // Acts as the live copy.

$connection = g2ml_test_connect(
    getenv('G2ML_TEST_DB_SOCKET'),
    g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'),
    (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'),
    (string) $argv[1],
    g2ml_test_env('G2ML_TEST_DB_USER', 'root'),
    g2ml_test_env('G2ML_TEST_DB_PASS', '')
); // The source database.

$dieAfter = (int) $argv[4]; // Pieces to finish first.
$done     = 0;              // Pieces done so far.
$options  = array('chunkRows' => 40, 'partBytes' => 6000, 'budgetSeconds' => 20); // Small, so there are many pieces.

if ($dieAfter > 0) // Kill the process at the chosen moment.
{
    $options['faultHook'] = function () use (&$done, $dieAfter): void
    {
        $done++;

        if ($done >= $dieAfter)
        {
            posix_kill(getmypid(), 9); // No tidying up of any kind, like a host stopping PHP.
        }
    };
}

$answer = g2ml_backupStep($connection, (string) $argv[2], (string) $argv[3], $options); // The work.
echo $answer['status'];
