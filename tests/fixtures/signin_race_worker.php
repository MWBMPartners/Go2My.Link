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
 * 🧪 One of several wrong passwords sent at the same moment (#455)
 * ============================================================================
 *
 * Used only by tests/integration/zz_signin_lock_455_test.php. It waits until
 * the given moment, then tries a wrong password with loginUser(), and prints
 * "tried" (the password was looked at) or "locked" (it was refused unseen).
 *
 * Usage:  php signin_race_worker.php <startAt> <email> <address>
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #455
 * ============================================================================
 */

declare(strict_types=1);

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

foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'form_rate_limit', 'auth'] as $file) // What loginUser() needs.
{
    require_once $web . $file . '.php'; // Load it.
}

getDB(); // Connect before waiting, so every process starts its work together.
$startAt = (float) $argv[1]; // The agreed moment.

while (microtime(true) < $startAt) // Wait for it.
{
    usleep(1000); // A thousandth of a second.
}

$_SERVER['REMOTE_ADDR'] = $argv[3]; // Where this visitor is.
$answer = loginUser($argv[2], 'wrong-password'); // One wrong password.

if ($answer['locked']) // Refused unseen.
{
    echo 'locked'; // Say so.
}
else // The password was looked at.
{
    echo 'tried'; // Say so.
}
