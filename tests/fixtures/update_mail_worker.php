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
 * 🧪 One request that reports an install on the Updates screen (#460)
 * ============================================================================
 *
 * Used only by tests/integration/zz_update_mail_460_test.php. It runs in its
 * own PHP process so that the order of events at the end of a request is the
 * real one: the database connection is opened first, then the report is made
 * with "send the e-mail after the page", then the front controller's last step
 * runs (when the code has one), then the process ends.
 *
 * Usage:  php -d sendmail_path=... update_mail_worker.php <work folder>
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #460
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// Default test database settings, used when no G2ML_TEST_ variable is set.
$g2mlDefaults = [ // Name => default.
    'DB_HOST' => '127.0.0.1', // Server.
    'DB_PORT' => '3306', // Port.
    'DB_USER' => 'root', // User.
    'DB_PASS' => '', // Password.
    'DB_NAME' => 'mwtools_Go2MyLink', // Database.
];

foreach ($g2mlDefaults as $constant => $default) // Define each database constant.
{
    $value = getenv('G2ML_TEST_' . $constant); // From the environment.

    if ($value === false || $value === '') // Not set.
    {
        $value = $default; // The default.
    }

    if ($constant === 'DB_PORT') // The port must be a whole number.
    {
        $value = (int) $value; // As one.
    }

    define($constant, $value); // As the real site does.
}

define('DB_CHARSET', 'utf8mb4'); // Always this character set.

$_SESSION = []; // An empty session.
$web      = dirname(__DIR__, 2) . '/web/_functions/'; // The site's functions.

foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'effective_role', 'update_admin'] as $file) // What the report needs.
{
    require_once $web . $file . '.php'; // Load it.
}

getDB(); // Connect, which also arranges for the connection to be closed at the end.

g2ml_updateAdminReport($argv[1], 'installed', 1, ['version' => '9.9.9', 'build' => 460], true, true); // As the Updates page does after an install.

if (function_exists('g2ml_sendPendingUpdateNotices')) // The front controller's last step.
{
    g2ml_sendPendingUpdateNotices(); // Sent while the database is still open.
}
