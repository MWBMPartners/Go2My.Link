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
 * 🗄️ Go2My.Link — Database Connection Manager
 * ============================================================================
 *
 * Provides a MySQLi singleton connection via getDB(). The connection is lazy-
 * initialised on first call and reused for all subsequent queries within the
 * same request.
 *
 * Connection is automatically closed at shutdown via register_shutdown_function().
 *
 * Dependencies: auth_creds.php constants (DB_HOST, DB_USER, DB_PASS, DB_NAME,
 *               DB_CHARSET, DB_PORT)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - MySQLi: https://www.php.net/manual/en/book.mysqli.php
 *     - Singleton: https://www.php.net/manual/en/language.variables.scope.php#language.variables.scope.static
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

/**
 * The error numbers that mean "the connection is gone". A write that fails with
 * one of them may or may not have been saved: the answer was lost, not
 * necessarily the statement.
 */
const G2ML_DB_LOST_CONNECTION_ERRORS = [
    2006, // The server has gone away.
    2013, // The connection was lost while a query was running.
    2055, // The connection to the server was lost (system error).
    4031, // The server disconnected this client for being idle too long.
];

/**
 * Say whether a database connection still answers.
 *
 * Sends the cheapest possible statement ("DO 1"). Only a LOST connection
 * counts as "not alive": that returns false, so getDB() reconnects. Any other
 * database error is a real problem (for example "Commands out of sync" when a
 * result has not been read yet) and is thrown again, so it is never hidden by
 * quietly opening a second connection.
 *
 * This replaces mysqli::ping(), which PHP has marked as deprecated. Note that
 * ping() also throws on a dead connection under strict reporting, and the @
 * sign does not stop an exception, so the old check never reached the
 * reconnect code.
 *
 * @param  mysqli $db  The connection to test
 * @return bool        True if the connection answered, false if it was lost
 * @throws mysqli_sql_exception  For any error that is not a lost connection
 */
function g2ml_dbConnectionIsAlive(mysqli $db): bool
{
    // Send the cheapest possible statement; a lost connection shows up as an exception.
    try
    {
        $answer = $db->query('DO 1');
    }
    catch (mysqli_sql_exception $exception)
    {
        if (in_array($exception->getCode(), G2ML_DB_LOST_CONNECTION_ERRORS, true))
        {
            return false;
        }

        // Any other database error is a real fault, so pass it on instead of hiding it.
        throw $exception;
    }

    // A failed statement without an exception also means the connection did not answer.
    if ($answer === false)
    {
        return false;
    }

    return true;
}

/**
 * Get the MySQLi database connection (singleton).
 *
 * Creates a new connection on first call, then returns the same connection
 * for all subsequent calls within the same request. Uses a static variable
 * to persist the connection across function calls.
 *
 * Registers a shutdown function to close the connection when the script ends.
 *
 * @return mysqli|null  The MySQLi connection object, or null if connection failed
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.construct.php
 */
function getDB(): ?mysqli
{
    // Static variable persists across function calls within the same request
    // 📖 Reference: https://www.php.net/manual/en/language.variables.scope.php#language.variables.scope.static
    static $db = null;

    // Return existing connection if already established
    if ($db !== null && $db instanceof mysqli)
    {
        // Check if the connection is still alive
        if (g2ml_dbConnectionIsAlive($db))
        {
            return $db;
        }
        else
        {
            // Connection was lost — reset and reconnect
            $db = null;
        }
    }

    // Verify required constants are defined
    $requiredConstants = ['DB_HOST', 'DB_USER', 'DB_PASS', 'DB_NAME'];

    // Stop with a logged error if any connection setting is missing.
    foreach ($requiredConstants as $constant)
    {
        if (!defined($constant))
        {
            g2ml_serverLog('[Go2My.Link] CRITICAL: Database constant ' . $constant . ' is not defined. Check auth_creds.php.');
            return null;
        }
    }

    // Suppress connection errors to handle them gracefully
    // 📖 Reference: https://www.php.net/manual/en/mysqli.construct.php
    mysqli_report(MYSQLI_REPORT_OFF);

    // Use the configured port, or the standard MySQL port when none is set.
    if (defined('DB_PORT')) {
        $dbPort = DB_PORT;
    } else {
        $dbPort = 3306;
    }

    // Open the connection quietly; failures are checked just below.
    $db = @new mysqli(
        DB_HOST,
        DB_USER,
        DB_PASS,
        DB_NAME,
        $dbPort
    );

    // Check for connection errors
    // 📖 Reference: https://www.php.net/manual/en/mysqli.connect-error.php
    if ($db->connect_errno)
    {
        g2ml_serverLog(
            '[Go2My.Link] CRITICAL: Database connection failed: ('
            . $db->connect_errno . ') ' . $db->connect_error
        );
        $db = null;
        return null;
    }

    // Set character set to utf8mb4 for full Unicode support
    // 📖 Reference: https://www.php.net/manual/en/mysqli.set-charset.php
    if (defined('DB_CHARSET')) {
        $charset = DB_CHARSET;
    } else {
        $charset = 'utf8mb4';
    }

    // Warn in the log if the character set could not be set; the connection still works.
    if (!$db->set_charset($charset))
    {
        g2ml_serverLog('[Go2My.Link] WARNING: Failed to set charset to ' . $charset . ': ' . $db->error);
    }

    // Set the session timezone to UTC for consistent date/time handling
    // 📖 Reference: https://dev.mysql.com/doc/refman/8.0/en/time-zone-support.html
    $db->query("SET time_zone = '+00:00'");

    // Set SQL mode for strict data handling
    // 📖 Reference: https://dev.mysql.com/doc/refman/8.0/en/sql-mode.html
    $db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

    // Re-enable error reporting for query operations
    // 📖 Reference: https://www.php.net/manual/en/function.mysqli-report.php
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    // Register shutdown function to close the connection
    // Only register once (use a flag)
    // 📖 Reference: https://www.php.net/manual/en/function.register-shutdown-function.php
    static $shutdownRegistered = false;

    // Register the closing function only the first time.
    if (!$shutdownRegistered)
    {
        register_shutdown_function('closeDB');
        $shutdownRegistered = true;
    }

    return $db;
}

/**
 * Close the database connection.
 *
 * Called automatically at script shutdown via register_shutdown_function().
 * Can also be called manually if early cleanup is needed.
 *
 * @return void
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.close.php
 */
function closeDB(): void
{
    // Access the static variable from getDB() by calling it
    // We need to get and close the connection without creating a new one
    $db = getDB();

    // getDB() only ever returns ?mysqli, so once null is eliminated the
    // remaining value is guaranteed to be a mysqli instance — no separate
    // instanceof check is needed.
    if ($db !== null)
    {
        @$db->close();
    }
}

/**
 * Check if a database connection is currently active.
 *
 * @return bool  True if a connection exists and is responsive
 */
function isDBConnected(): bool
{
    $db = getDB();

    // No connection at all means it is not connected.
    if ($db === null)
    {
        return false;
    }

    return g2ml_dbConnectionIsAlive($db);
}
