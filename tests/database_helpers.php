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
 * 🧪 Go2My.Link — Test database helpers
 * ============================================================================
 *
 * Reading the G2ML_TEST_DB_* environment variables and opening the test
 * database. Used by tests/run_integration.php and by
 * scripts/ci-rendered-pages.php (#341).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Read an environment variable, returning a default when it is unset or empty.
 *
 * @param  string $name
 * @param  string $default
 * @return string
 */
function g2ml_test_env(string $name, string $default): string
{
    $value = getenv($name);

    // An unset variable means the default applies.
    if ($value === false)
    {
        return $default;
    }

    // An empty value counts as unset, so the default applies here too.
    if ($value === '')
    {
        return $default;
    }

    return $value;
}

/**
 * Attempt a connection. Returns a mysqli instance or null if unreachable.
 *
 * @param  string|false $socket
 * @param  string       $host
 * @param  int          $port
 * @param  string       $database
 * @param  string       $user
 * @param  string       $password
 * @return mysqli|null
 */
function g2ml_test_connect(string|false $socket, string $host, int $port, string $database, string $user, string $password): ?mysqli
{
    $connection = @mysqli_init();

    // If the connection object could not even be created, report no connection.
    if ($connection === false)
    {
        return null;
    }

    // Connect through the socket file when one is given, otherwise over the network host and port.
    if ($socket !== false && $socket !== '')
    {
        $opened = @mysqli_real_connect($connection, null, $user, $password, $database, 0, $socket);
    }
    else
    {
        $opened = @mysqli_real_connect($connection, $host, $user, $password, $database, $port);
    }

    // If the connection attempt failed, report no connection instead of a broken object.
    if ($opened === false)
    {
        return null;
    }

    return $connection;
}
