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
 * 🧪 One erasure, in its own process (#461)
 * ============================================================================
 *
 * Started by tests/integration/zz_global_admin_457_test.php while the test
 * holds the global-administrator lock, so a request can be cancelled while the
 * erasure waits. Arguments: the request's number and the account recorded as
 * carrying it out. Prints the outcome: erased, held or failed.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #461
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// Only from the command line.
if (PHP_SAPI !== 'cli') // Not from the web.
{
    exit(1); // Stop.
}

require_once dirname(__DIR__) . '/bootstrap.php'; // The throwaway keys the site's code needs.

// Each constant, the environment variable it comes from, and what to use when that is empty.
foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $constant => [$variable, $default]) // Each setting.
{
    $value = getenv($variable); // As the runner was given it.

    if ($value === false || $value === '') // Not set.
    {
        $value = $default; // The usual one.
    }

    if ($constant === 'DB_PORT') // A number.
    {
        $value = (int) $value; // As a number.
    }

    define($constant, $value); // The site's own name for it.
}

define('DB_CHARSET', 'utf8mb4'); // The character set the site uses.

// The code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url', 'admin_account_events', 'data_rights'] as $name) // Each file.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $name . '.php'; // Loaded.
}

$outcome = null; // Set by the call.
g2ml_processDataDeletion((int) $argv[1], (int) $argv[2], $outcome); // The erasure.
echo $outcome; // What happened.
