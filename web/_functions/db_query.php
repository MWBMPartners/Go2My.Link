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
 * 📊 Go2My.Link — Database Query Wrappers
 * ============================================================================
 *
 * Prepared statement wrappers for common database operations. All functions
 * use MySQLi prepared statements exclusively for SQL injection prevention.
 *
 * Functions: dbSelect(), dbInsert(), dbUpdate(), dbDelete(), dbCallProcedure()
 *
 * Dependencies: db_connect.php (getDB())
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.3.0
 * @since      Phase 2
 *
 * 📖 References:
 *     - Prepared statements: https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
 *     - bind_param types:    https://www.php.net/manual/en/mysqli-stmt.bind-param.php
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

// ============================================================================
// 🔍 Debug Query Log
// ============================================================================
// In debug mode (a signed-in global administrator only, #319), the text of each
// query is recorded here for the debug panel. For everyone else nothing is
// recorded. The values bound to a query are never recorded.
// ============================================================================

// Global query log for debug panel (populated when G2ML_DEBUG is true)
$GLOBALS['_g2ml_query_log'] = [];

// MySQLi error number from the most recent write (dbInsert/dbUpdate); 0 when none.
$GLOBALS['_g2ml_last_errno'] = 0;

// How many SELECTs have failed during this request (#434).
$GLOBALS['_g2ml_failed_reads'] = 0;

/**
 * How many reads have failed so far in this request (#434).
 *
 * A helper such as getDefaultShortDomain() answers with a fallback when its
 * read fails, so its caller cannot tell. Take this number before the call and
 * compare it afterwards.
 *
 * @return int
 */
function dbFailedReadCount(): int
{
    if (!isset($GLOBALS['_g2ml_failed_reads'])) // Loaded from inside a function, so nothing set it yet.
    {
        return 0; // No failure has been counted.
    }

    return (int) $GLOBALS['_g2ml_failed_reads']; // The count so far.
}

/**
 * Count one failed read (#434).
 *
 * @return void
 */
function _g2ml_noteFailedRead(): void
{
    $GLOBALS['_g2ml_failed_reads'] = dbFailedReadCount() + 1; // One more.
}

/**
 * Return the MySQLi error number from the most recent write operation.
 *
 * dbInsert()/dbUpdate() return false on failure, which hides the underlying
 * cause. Callers that need to distinguish a duplicate-key collision
 * (errno 1062) from other failures — for example the short-code creation
 * retry loop — can read it here immediately after a failed write.
 *
 * @return int  The last MySQLi errno (0 if the last write had no error)
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.errno.php
 * 📖 Reference: https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html (1062 = ER_DUP_ENTRY)
 */
function dbLastErrno(): int
{
    return (int) $GLOBALS['_g2ml_last_errno'];
}

/**
 * Log a query for the debug panel.
 *
 * @param  string $sql       The SQL query or procedure name
 * @param  array  $params    The bound parameters (not recorded)
 * @param  float  $duration  Execution time in milliseconds
 * @param  bool   $success   Whether the query succeeded
 * @return void
 */
function _g2ml_logQuery(string $sql, array $params, float $duration, bool $success): void
{
    if (defined('G2ML_DEBUG') && G2ML_DEBUG === true)
    {
        $GLOBALS['_g2ml_query_log'][] = [
            'sql'      => $sql,
            'duration' => round($duration, 3),
            'success'  => $success,
            'time'     => date('H:i:s.') . substr((string) microtime(true), -3),
        ];
    }
}

// ============================================================================
// 🔍 SELECT Queries
// ============================================================================

/**
 * Execute a SELECT query with prepared statements.
 *
 * Returns an array of associative arrays (one per row). Returns an empty array
 * if no rows are found. Returns false on error.
 *
 * @param  string     $sql    The SELECT query with ? placeholders
 * @param  string     $types  Parameter type string (s=string, i=int, d=double, b=blob)
 * @param  array      $params Values to bind to the placeholders
 * @return array|false        Array of rows (associative), or false on error
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.get-result.php
 *
 * Usage example:
 *   $users = dbSelect(
 *       "SELECT username, email FROM tblUsers WHERE orgHandle = ? AND isActive = ?",
 *       "si",
 *       ["myorg", 1]
 *   );
 */
function dbSelect(string $sql, string $types = '', array $params = []): array|false
{
    $db = getDB();

    // Without a connection nothing can be read; log it and report failure.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbSelect failed — no database connection.');
        _g2ml_noteFailedRead(); // Callers that fall back can still find out (#434).
        return false;
    }

    // Start the clock so the query's duration can be logged.
    $startTime = microtime(true);

    try
    {
        // Prepare the statement
        // 📖 Reference: https://www.php.net/manual/en/mysqli.prepare.php
        $stmt = $db->prepare($sql);

        // A statement that will not prepare is logged and reported as a failure.
        if ($stmt === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: dbSelect prepare failed: ' . $db->error . ' | SQL: ' . $sql);
            _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
            _g2ml_noteFailedRead(); // Callers that fall back can still find out (#434).
            return false;
        }

        // Bind parameters if provided
        if ($types !== '' && count($params) > 0)
        {
            // 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.bind-param.php
            $stmt->bind_param($types, ...$params);
        }

        // Execute the statement
        // 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.execute.php
        $stmt->execute();

        // Get the result set
        // 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.get-result.php
        $result = $stmt->get_result();

        // If no result set came back, log it, release the statement and report failure.
        if ($result === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: dbSelect get_result failed: ' . $stmt->error . ' | SQL: ' . $sql);
            _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
            $stmt->close();
            _g2ml_noteFailedRead(); // Callers that fall back can still find out (#434).
            return false;
        }

        // Fetch all rows as associative arrays
        // 📖 Reference: https://www.php.net/manual/en/mysqli-result.fetch-all.php
        $rows = $result->fetch_all(MYSQLI_ASSOC);

        // Release the result and the statement now that all rows are copied.
        $result->free();
        $stmt->close();

        // Log the successful query with its duration.
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, true);

        // Hand the rows back to the caller.
        return $rows;
    }
    catch (mysqli_sql_exception $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbSelect exception: ' . $e->getMessage() . ' | SQL: ' . $sql);
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
        _g2ml_noteFailedRead(); // Callers that fall back can still find out (#434).
        return false;
    }
}

/**
 * Execute a SELECT query and return the first row only.
 *
 * Convenience wrapper around dbSelect() for queries that expect a single row.
 *
 * @param  string     $sql    The SELECT query with ? placeholders
 * @param  string     $types  Parameter type string
 * @param  array      $params Values to bind
 * @return array|null|false   Single row (associative), null if not found, false on error
 *
 * Usage example:
 *   $user = dbSelectOne(
 *       "SELECT * FROM tblUsers WHERE userUID = ?",
 *       "i",
 *       [42]
 *   );
 */
function dbSelectOne(string $sql, string $types = '', array $params = []): array|null|false
{
    $result = dbSelect($sql, $types, $params);

    // A failed query is passed on as a failure.
    if ($result === false)
    {
        return false;
    }

    // No rows means the record was not found.
    if (count($result) === 0)
    {
        return null;
    }

    return $result[0];
}

// ============================================================================
// ✏️ INSERT Queries
// ============================================================================

/**
 * Execute an INSERT query with prepared statements.
 *
 * Returns the auto-generated insert ID (for AUTO_INCREMENT columns), or true
 * if the insert succeeded without an auto-increment column.
 *
 * @param  string    $sql    The INSERT query with ? placeholders
 * @param  string    $types  Parameter type string
 * @param  array     $params Values to bind
 * @return int|bool          Insert ID (> 0), true (no auto-increment), or false on error
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.insert-id.php
 *
 * Usage example:
 *   $newID = dbInsert(
 *       "INSERT INTO tblCategories (categoryName, orgHandle) VALUES (?, ?)",
 *       "ss",
 *       ["Marketing", "myorg"]
 *   );
 */
function dbInsert(string $sql, string $types = '', array $params = []): int|bool
{
    // Reset the last-errno tracker for this write, before anything can fail, so
    // that an earlier write's number is never read as this one's (#440).
    $GLOBALS['_g2ml_last_errno'] = 0;

    $db = getDB(); // Connect, or reconnect.

    // Without a connection nothing can be written; log it and report failure.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbInsert failed — no database connection.');
        return false;
    }

    // Start the clock so the duration can be logged.
    $startTime = microtime(true);

    // Any database exception below is caught and reported as a failure.
    try
    {
        $stmt = $db->prepare($sql);

        // A statement that will not prepare is logged, with its error number kept for the caller, and reported as a failure.
        if ($stmt === false)
        {
            $GLOBALS['_g2ml_last_errno'] = (int) $db->errno;
            g2ml_serverLog('[Go2My.Link] ERROR: dbInsert prepare failed: ' . $db->error . ' | SQL: ' . $sql);
            _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
            return false;
        }

        // Attach the values to the placeholders when there are any.
        if ($types !== '' && count($params) > 0)
        {
            $stmt->bind_param($types, ...$params);
        }

        // Run the statement.
        $stmt->execute();

        // Keep the new row's number, then release the statement.
        $insertID = $stmt->insert_id;
        $stmt->close();

        // Log the successful query with its duration.
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, true);

        // Return the insert ID if available, otherwise return true for success
        if (($insertID > 0)) {
            return $insertID;
        } else {
            return true;
        }
    }
    catch (mysqli_sql_exception $e)
    {
        $GLOBALS['_g2ml_last_errno'] = (int) $e->getCode();
        g2ml_serverLog('[Go2My.Link] ERROR: dbInsert exception: ' . $e->getMessage() . ' | SQL: ' . $sql);
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
        return false;
    }
}

// ============================================================================
// 🔄 UPDATE Queries
// ============================================================================

/**
 * Execute an UPDATE query with prepared statements.
 *
 * Returns the number of affected rows. Returns 0 if no rows matched the
 * WHERE clause. Returns false on error.
 *
 * @param  string   $sql    The UPDATE query with ? placeholders
 * @param  string   $types  Parameter type string
 * @param  array    $params Values to bind
 * @return int|false        Number of affected rows, or false on error
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.affected-rows.php
 *
 * Usage example:
 *   $affected = dbUpdate(
 *       "UPDATE tblUsers SET isActive = ? WHERE orgHandle = ?",
 *       "is",
 *       [0, "oldorg"]
 *   );
 */
function dbUpdate(string $sql, string $types = '', array $params = []): int|false
{
    $db = getDB();

    // Without a connection nothing can be changed; log it and report failure.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbUpdate failed — no database connection.');
        return false;
    }

    // Start the clock so the duration can be logged.
    $startTime = microtime(true);

    // Reset the last-errno tracker for this write.
    $GLOBALS['_g2ml_last_errno'] = 0; // No error yet.

    // Any database exception below is caught and reported as a failure.
    try
    {
        $stmt = $db->prepare($sql);

        // A statement that will not prepare is logged and reported as a failure.
        if ($stmt === false)
        {
            $GLOBALS['_g2ml_last_errno'] = (int) $db->errno; // Kept for the caller (#451).
            g2ml_serverLog('[Go2My.Link] ERROR: dbUpdate prepare failed: ' . $db->error . ' | SQL: ' . $sql);
            _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
            return false;
        }

        // Attach the values to the placeholders when there are any.
        if ($types !== '' && count($params) > 0)
        {
            $stmt->bind_param($types, ...$params);
        }

        // Run the statement.
        $stmt->execute();

        // Keep the number of rows changed, then release the statement.
        $affectedRows = $stmt->affected_rows;
        $stmt->close();

        // Log the successful query with its duration.
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, true);

        // Hand the number of changed rows back to the caller.
        return $affectedRows;
    }
    catch (mysqli_sql_exception $e)
    {
        $GLOBALS['_g2ml_last_errno'] = (int) $e->getCode(); // Kept for the caller (#451).
        g2ml_serverLog('[Go2My.Link] ERROR: dbUpdate exception: ' . $e->getMessage() . ' | SQL: ' . $sql);
        _g2ml_logQuery($sql, $params, (microtime(true) - $startTime) * 1000, false);
        return false;
    }
}

// ============================================================================
// ❌ DELETE Queries
// ============================================================================

/**
 * Execute a DELETE query with prepared statements.
 *
 * Returns the number of deleted rows. Returns 0 if no rows matched.
 * Returns false on error.
 *
 * @param  string   $sql    The DELETE query with ? placeholders
 * @param  string   $types  Parameter type string
 * @param  array    $params Values to bind
 * @return int|false        Number of deleted rows, or false on error
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.affected-rows.php
 *
 * Usage example:
 *   $deleted = dbDelete(
 *       "DELETE FROM tblUserSessions WHERE userUID = ? AND createdAt < ?",
 *       "is",
 *       [42, "2025-01-01 00:00:00"]
 *   );
 */
function dbDelete(string $sql, string $types = '', array $params = []): int|false
{
    // DELETE uses the same mechanics as UPDATE
    return dbUpdate($sql, $types, $params);
}

// ============================================================================
// 📞 Stored Procedure Calls
// ============================================================================

/**
 * Call a stored procedure with prepared statements.
 *
 * Handles both IN and OUT parameters. OUT parameters are retrieved via
 * a follow-up SELECT query after the procedure call.
 *
 * @param  string $procedureName  The stored procedure name (without CALL keyword)
 * @param  array  $inParams       Array of IN parameter values
 * @param  string $inTypes        Type string for IN parameters
 * @param  array  $outParams      Array of OUT parameter names (e.g., ['@outputDest', '@outputStatus'])
 * @return array|false            Associative array of OUT parameter values, or false on error
 *
 * 📖 Reference: https://dev.mysql.com/doc/refman/8.0/en/call.html
 *
 * Usage example:
 *   $result = dbCallProcedure(
 *       'sp_lookupShortURL',
 *       ['g2my.link', 'abc123'],
 *       'ss',
 *       ['@outputDestination', '@outputStatus', '@outputOrgHandle']
 *   );
 *   // $result = ['@outputDestination' => 'https://...', '@outputStatus' => 'success', ...]
 */
function dbCallProcedure(string $procedureName, array $inParams = [], string $inTypes = '', array $outParams = []): array|false
{
    $db = getDB();

    // Without a connection the procedure cannot be called; log it and report failure.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbCallProcedure failed — no database connection.');
        return false;
    }

    // Start the clock so the duration can be logged.
    $startTime = microtime(true);

    try
    {
        // Build the CALL statement with placeholders for IN params and session vars for OUT params
        $allPlaceholders = [];

        // IN parameters use ? placeholders
        for ($i = 0; $i < count($inParams); $i++)
        {
            $allPlaceholders[] = '?';
        }

        // OUT parameters use session variables (validated to prevent injection)
        foreach ($outParams as $outParam)
        {
            // Validate OUT parameter names follow MySQL session variable naming convention
            if (!preg_match('/^@[a-zA-Z_][a-zA-Z0-9_]*$/', $outParam))
            {
                g2ml_serverLog('[Go2My.Link] ERROR: Invalid OUT parameter name: ' . $outParam);
                return false;
            }

            // Add the checked name to the list of arguments.
            $allPlaceholders[] = $outParam;
        }

        // Validate procedure name to prevent SQL injection via dynamic names
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $procedureName))
        {
            g2ml_serverLog('[Go2My.Link] ERROR: Invalid procedure name rejected: ' . $procedureName);
            return false;
        }

        // Build the CALL statement, with the procedure name in backticks.
        $sql = 'CALL `' . $procedureName . '`(' . implode(', ', $allPlaceholders) . ')';

        // Prepare the statement.
        $stmt = $db->prepare($sql);

        // A statement that will not prepare is logged and reported as a failure.
        if ($stmt === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: dbCallProcedure prepare failed: ' . $db->error . ' | CALL: ' . $procedureName);
            _g2ml_logQuery($sql, $inParams, (microtime(true) - $startTime) * 1000, false);
            return false;
        }

        // Bind IN parameters
        if ($inTypes !== '' && count($inParams) > 0)
        {
            $stmt->bind_param($inTypes, ...$inParams);
        }

        // db_connect.php turns on MYSQLI_REPORT_STRICT, so a failed execute()
        // normally throws mysqli_sql_exception instead of returning false —
        // that is the path the catch block below handles. This check makes
        // the non-exception path safe too, in case mysqli's reporting mode
        // is ever off when this runs, so dbCallProcedure() never silently
        // treats a failed execute() as a successful one (#197).
        if ($stmt->execute() === false)
        {
            g2ml_serverLog('[Go2My.Link] ERROR: dbCallProcedure execute failed: ' . $stmt->error . ' | CALL: ' . $procedureName);
            _g2ml_logQuery('CALL ' . $procedureName, $inParams, (microtime(true) - $startTime) * 1000, false);
            $stmt->close();
            return false;
        }

        // Free any result sets from the procedure
        // 📖 Reference: https://www.php.net/manual/en/mysqli-stmt.close.php
        while ($stmt->more_results())
        {
            $stmt->next_result();
        }
        $stmt->close();

        // Retrieve OUT parameter values via SELECT
        $result = [];

        // Only look up OUT values when the caller asked for some.
        if (count($outParams) > 0)
        {
            $selectSQL = 'SELECT ' . implode(', ', $outParams);
            $selectResult = $db->query($selectSQL);

            // Read the single row holding the OUT values.
            if ($selectResult !== false)
            {
                $row = $selectResult->fetch_assoc();
                $selectResult->free();

                // Keep the row only when one came back.
                if ($row !== null)
                {
                    $result = $row;
                }
            }
            else
            {
                g2ml_serverLog('[Go2My.Link] WARNING: dbCallProcedure OUT param SELECT failed: ' . $db->error);
            }
        }

        // Log the successful call with its duration.
        _g2ml_logQuery('CALL ' . $procedureName, $inParams, (microtime(true) - $startTime) * 1000, true);

        // Hand the OUT values back to the caller.
        return $result;
    }
    catch (mysqli_sql_exception $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbCallProcedure exception: ' . $e->getMessage() . ' | CALL: ' . $procedureName);
        _g2ml_logQuery('CALL ' . $procedureName, $inParams, (microtime(true) - $startTime) * 1000, false);
        return false;
    }
}

/**
 * Execute a raw SQL query (non-prepared).
 *
 * ⚠️ WARNING: Only use this for queries with NO user input (DDL, SET commands,
 * internal admin queries). NEVER pass user-supplied data to this function.
 *
 * @param  string             $sql  The SQL query to execute
 * @return mysqli_result|bool       Result object for SELECT, true/false for other queries
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.query.php
 */
function dbRawQuery(string $sql): mysqli_result|bool
{
    $db = getDB();

    // Without a connection nothing can be run; log it and report failure.
    if ($db === null)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbRawQuery failed — no database connection.');
        return false;
    }

    // Start the clock so the duration can be logged.
    $startTime = microtime(true);

    // Run the statement and log it, noting whether it worked.
    try
    {
        $result = $db->query($sql);
        _g2ml_logQuery($sql, [], (microtime(true) - $startTime) * 1000, $result !== false);
        return $result;
    }
    catch (mysqli_sql_exception $e)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: dbRawQuery exception: ' . $e->getMessage() . ' | SQL: ' . $sql);
        _g2ml_logQuery($sql, [], (microtime(true) - $startTime) * 1000, false);
        return false;
    }
}

/**
 * Begin a database transaction.
 *
 * @return bool  True if the transaction started successfully
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.begin-transaction.php
 */
function dbBeginTransaction(): bool
{
    $db = getDB();

    // Without a connection no transaction can start.
    if ($db === null)
    {
        return false;
    }

    return $db->begin_transaction();
}

/**
 * Commit the current database transaction.
 *
 * @return bool  True if the commit succeeded
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.commit.php
 */
function dbCommit(): bool
{
    $db = getDB();

    // Without a connection there is nothing to commit.
    if ($db === null)
    {
        return false;
    }

    return $db->commit();
}

/**
 * Roll back the current database transaction.
 *
 * @return bool  True if the rollback succeeded
 *
 * 📖 Reference: https://www.php.net/manual/en/mysqli.rollback.php
 */
function dbRollback(): bool
{
    $db = getDB();

    // Without a connection there is nothing to roll back.
    if ($db === null)
    {
        return false;
    }

    return $db->rollback();
}
