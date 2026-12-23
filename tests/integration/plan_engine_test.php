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
 * Integration tests — the plan engine on a real database (piece W4, #383;
 * web/_functions/setup/plan_engine.php)
 * ============================================================================
 *
 * Makes throwaway databases with made-up names (all starting g2ml_w4_) on the
 * test server, never touching the test database itself, and checks:
 *
 *   - a fresh install through the engine ends with the same tables, columns,
 *     indexes, procedures, setting keys and wording keys as the command-line
 *     import, and the same rows (a hash of every row of every table). The
 *     strongest reference is a database the caller filled with the mysql or
 *     mariadb client using --default-character-set=utf8mb4, named in
 *     G2ML_W4_REFERENCE_DB; without one the reference is a database filled
 *     straight from the files by the W1 runner (which W1's own tests compare
 *     with the client), and the structure is also compared with the test
 *     database (a client import);
 *   - the record afterwards: every install step done, every upgrade step
 *     baseline, no data-move or action step, the lock given back;
 *   - running the engine again changes nothing (in both mysqli reporting
 *     modes, and the caller's mode is put back);
 *   - stopping after a few steps, and cutting files part way, then carrying on
 *     each time on a NEW connection, gives the same database;
 *   - an older database (made by undoing migrations 056 to 059 and dropping the
 *     record) is adopted by the checks, and the upgrade brings it to the same
 *     shape as a fresh install;
 *   - a test copy applies only the steps that add, and never one that changes
 *     a row that is there (every row that was there is still there, unchanged);
 *   - two runs on two connections: one is refused by the run lock; a stale run
 *     is taken over only when asked;
 *   - a step that fails part way stops the run and is recorded as failed with a
 *     plain sentence, and carries on from the failed statement when retried;
 *   - steps that were cut off: run again when safe, recorded as done when the
 *     check shows them complete, left for a person otherwise, and waited for
 *     while the server still runs them; a stale "resume" is never trusted;
 *   - review fixes: a finished install is never installed again (S1); the
 *     engine sets the session the files are written for (S2); a step inside a
 *     stored procedure is seen as running through the step lock, while the
 *     site's own busy queries are not (S3, with a second PHP process from
 *     tests/fixtures/plan_engine_step_child.php).
 *
 * Helper names start g2ml_w4_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W4)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $database, $user,
// $password) come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';

$g2mlW4Suffix = bin2hex(random_bytes(5));
$g2mlW4       = array(
    'fresh'  => 'g2ml_w4_fr_' . $g2mlW4Suffix, // A fresh install through the engine.
    'runner' => 'g2ml_w4_rn_' . $g2mlW4Suffix, // Filled straight from the files by the W1 runner.
    'resume' => 'g2ml_w4_rs_' . $g2mlW4Suffix, // Stopped and carried on many times.
    'adopt'  => 'g2ml_w4_ad_' . $g2mlW4Suffix, // An older database adopted by the checks.
    'copy'   => 'g2ml_w4_tc_' . $g2mlW4Suffix, // A test copy.
    'lock'   => 'g2ml_w4_lk_' . $g2mlW4Suffix, // Two runs at once.
    'fail'   => 'g2ml_w4_fl_' . $g2mlW4Suffix, // A failing step, and cut-off steps.
    'cut'    => 'g2ml_w4_ct_' . $g2mlW4Suffix, // A stale resume.
    'again'  => 'g2ml_w4_ag_' . $g2mlW4Suffix, // A finished install asked to install again (S1).
    'sess'   => 'g2ml_w4_ss_' . $g2mlW4Suffix, // The session the engine sets (S2).
    'call'   => 'g2ml_w4_cl_' . $g2mlW4Suffix, // A step that calls a slow procedure (S3).
    'root'   => dirname(__DIR__, 2),
    'sql'    => dirname(__DIR__, 2) . '/web/_sql',
    'tmp'    => sys_get_temp_dir() . '/g2ml_w4_' . $g2mlW4Suffix,
    'admin'  => g2ml_test_connect($socket, $host, $port, '', $user, $password),
);

/**
 * Open a connection to one throwaway database, sending text as utf8mb4.
 *
 * @param  string $name The database name.
 * @return mysqli
 */
function g2ml_w4_connect(string $name): mysqli
{
    global $socket, $host, $port, $user, $password;

    // Connect to the named throwaway database.
    $connection = g2ml_test_connect($socket, $host, $port, $name, $user, $password);

    // Stop when the connection could not be made.
    if ($connection === null)
    {
        throw new RuntimeException('Could not connect to the throwaway database ' . $name);
    }

    // Use four-byte Unicode on the connection.
    mysqli_set_charset($connection, 'utf8mb4');

    return $connection;
}

/**
 * Create an empty throwaway database with the project's collation.
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w4_create(string $name): void
{
    global $g2mlW4;

    // Drop any earlier database of this name.
    g2ml_w4_drop($name);

    // Make the database with the project's character set and collation, or stop.
    if (mysqli_query($g2mlW4['admin'], 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') === false)
    {
        throw new RuntimeException('Could not create the throwaway database ' . $name);
    }
}

/**
 * Drop a throwaway database (only one of this file's own).
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w4_drop(string $name): void
{
    global $g2mlW4;

    // Only databases whose names start with the test prefix may be dropped.
    if (strncmp($name, 'g2ml_w4_', 8) !== 0)
    {
        return;
    }

    // Drop the database.
    mysqli_query($g2mlW4['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');
}

/**
 * Remove a temporary folder this file made, and everything in it.
 *
 * @param  string $folder The folder.
 * @return void
 */
function g2ml_w4_removeFolder(string $folder): void
{
    global $g2mlW4;

    // Only a folder inside the test's own temporary folder may be removed.
    if (strpos($folder, $g2mlW4['tmp']) !== 0 || !is_dir($folder))
    {
        return;
    }

    // Remove each entry in the folder, going into sub-folders first.
    foreach (scandir($folder) as $entry)
    {
        if ($entry === '.' || $entry === '..')
        {
            continue;
        }

        // Work out the entry's path.
        $path = $folder . '/' . $entry;

        // A folder is emptied first; a file is deleted.
        if (is_dir($path))
        {
            g2ml_w4_removeFolder($path);
        }
        else
        {
            unlink($path);
        }
    }

    // Remove the folder itself.
    rmdir($folder);
}

// Whatever happens, the throwaway databases and folders go when the run ends.
register_shutdown_function(function () use (&$g2mlW4)
{
    foreach (array('fresh', 'runner', 'resume', 'adopt', 'copy', 'lock', 'fail', 'cut', 'again', 'sess', 'call') as $key)
    {
        g2ml_w4_drop($g2mlW4[$key]);
    }

    // Remove the test's temporary folder.
    g2ml_w4_removeFolder($g2mlW4['tmp']);
});

/**
 * Run a function with the mysqli reporting mode set to $mode, and put back the
 * mode that was set before, whatever it was.
 *
 * @param  int      $mode The mode to use inside.
 * @param  callable $body The code to run.
 * @return mixed
 */
function g2ml_w4_inMode(int $mode, callable $body)
{
    $driver = new mysqli_driver();
    $before = $driver->report_mode;
    mysqli_report($mode);

    // Run the body, then always put the earlier reporting mode back.
    try
    {
        return $body();
    }
    finally
    {
        mysqli_report($before);
    }
}

/**
 * Run a query and return all rows as text.
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return array<int, array<int, string>>
 */
function g2ml_w4_rows(mysqli $connection, string $sql): array
{
    $result = mysqli_query($connection, $sql);

    // Stop with the database's message when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection));
    }

    // Start the list of rows.
    $rows = array();

    // Turn each row into a list of text values.
    while ($row = mysqli_fetch_row($result))
    {
        $line = array();

        // Show a null as the word null inside angle brackets.
        foreach ($row as $cell)
        {
            if ($cell === null)
            {
                $line[] = '<null>';
            }
            else
            {
                $line[] = (string) $cell;
            }
        }

        // Add the row to the list.
        $rows[] = $line;
    }

    // Free the result.
    mysqli_free_result($result);

    return $rows;
}

/**
 * Reduce a stored routine body to its words (the mysql client keeps comments
 * inside a body and the mariadb client removes them).
 *
 * @param  string $body
 * @return string
 */
function g2ml_w4_bodyWords(string $body): string
{
    $pattern = '~(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`)|(--[ \t][^\n]*|\#[^\n]*|/\*.*?\*/)~s';
    $kept    = preg_replace_callback($pattern, function (array $m): string
    {
        if (isset($m[2]) && $m[2] !== '')
        {
            return ' ';
        }

        // Anything else is kept as it is.
        return $m[1];
    }, $body);

    return (string) preg_replace('/\s+/', ' ', trim((string) $kept));
}

/**
 * Describe a database: tables, columns, indexes, foreign keys, routines with
 * their bodies, and the setting and wording keys.
 *
 * @param  mysqli $connection
 * @param  string $name            The database name.
 * @param  bool   $columnPositions False to compare columns without their order.
 * @return array<string, array<int, array<int, string>>>
 */
function g2ml_w4_fingerprint(mysqli $connection, string $name, bool $columnPositions = true): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";
    $order  = '`TABLE_NAME`, `ORDINAL_POSITION`';

    // Without column positions, order the columns by name.
    if ($columnPositions === false)
    {
        $order = '`TABLE_NAME`, `COLUMN_NAME`';
    }

    // Start the fingerprint of the database.
    $print = array();

    // Read the tables, columns, indexes, foreign keys, routines, routine bodies, setting keys and wording keys.
    $print['tables']        = g2ml_w4_rows($connection, "SELECT `TABLE_NAME`, `TABLE_TYPE`, `ENGINE`, `TABLE_COLLATION` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`");
    $print['columns']       = g2ml_w4_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, IFNULL(`COLUMN_DEFAULT`, '<null>'), `EXTRA`, IFNULL(`COLLATION_NAME`, '') FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY " . $order);
    $print['indexes']       = g2ml_w4_rows($connection, "SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE`, `INDEX_TYPE` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`");
    $print['foreignKeys']   = g2ml_w4_rows($connection, "SELECT `CONSTRAINT_NAME`, `TABLE_NAME`, `REFERENCED_TABLE_NAME`, `UPDATE_RULE`, `DELETE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = " . $quoted . " ORDER BY `CONSTRAINT_NAME`");
    $print['routines']      = g2ml_w4_rows($connection, "SELECT `ROUTINE_NAME`, `ROUTINE_TYPE` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");
    $print['routineBodies'] = g2ml_w4_rows($connection, "SELECT `ROUTINE_NAME`, `ROUTINE_DEFINITION` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");
    $print['settingKeys']   = g2ml_w4_rows($connection, 'SELECT `settingID`, `settingScope` FROM `' . $name . '`.`tblSettings` ORDER BY `settingID`, `settingScope`');
    $print['wordingKeys']   = g2ml_w4_rows($connection, 'SELECT `localeCode`, `translationKey` FROM `' . $name . '`.`tblTranslations` ORDER BY `localeCode`, `translationKey`');

    // Reduce each routine body to its words, so comments and spacing do not matter.
    foreach ($print['routineBodies'] as $key => $row)
    {
        $print['routineBodies'][$key][1] = g2ml_w4_bodyWords($row[1]);
    }

    return $print;
}

/**
 * Say what differs between two fingerprints, in one short sentence.
 *
 * @param  array<string, array<int, array<int, string>>> $expected
 * @param  array<string, array<int, array<int, string>>> $actual
 * @return string '' when they are the same
 */
function g2ml_w4_difference(array $expected, array $actual): string
{
    foreach ($expected as $part => $rows)
    {
        if (isset($actual[$part]) && $rows === $actual[$part])
        {
            continue;
        }

        // The rows of the other side for this part, or none.
        $other = array();

        // Use the other side's rows for this part when it has them.
        if (isset($actual[$part]))
        {
            $other = $actual[$part];
        }

        // Compare two rows by their serialised text.
        $compare = function ($a, $b): int
        {
            return strcmp(serialize($a), serialize($b));
        };

        // The rows only on one side and only on the other.
        $missing = array_map('serialize', array_udiff($rows, $other, $compare));
        $extra   = array_map('serialize', array_udiff($other, $rows, $compare));

        // Report the first part that differs, with a sample of each side.
        return $part . ': ' . count($rows) . ' expected, ' . count($other) . ' found. Only in expected: ' . substr(implode(' | ', array_slice($missing, 0, 3)), 0, 300) . '. Only in actual: ' . substr(implode(' | ', array_slice($extra, 0, 3)), 0, 300);
    }

    return '';
}

/**
 * A hash of every row of every base table, by table, leaving out the date-time
 * columns (seed rows carry the time they were inserted) and the record's own
 * two tables (only the engine writes those).
 *
 * @param  mysqli $connection
 * @param  string $name
 * @return array<string, string>
 */
function g2ml_w4_rowHashes(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";
    $tables = g2ml_w4_rows($connection, "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_TYPE` = 'BASE TABLE' AND `TABLE_NAME` NOT IN ('tblUpgradeLedger', 'tblUpgradeRuns') ORDER BY `TABLE_NAME`");
    $hashes = array();

    // Allow very long hash lists.
    mysqli_query($connection, 'SET SESSION group_concat_max_len = 1000000000');

    // Hash each table's rows.
    foreach ($tables as $table)
    {
        $columns = g2ml_w4_rows($connection, "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_NAME` = '" . mysqli_real_escape_string($connection, $table[0]) . "' AND `DATA_TYPE` NOT IN ('timestamp', 'datetime') ORDER BY `COLUMN_NAME`");
        $parts   = array();

        // Turn each column into a hashable piece of text, with a marker for null.
        foreach ($columns as $column)
        {
            $parts[] = "IFNULL(HEX(`" . $column[0] . "`), '<N>')";
        }

        // A table with no columns has nothing to hash.
        if (count($parts) === 0)
        {
            continue;
        }

        // Hash each row, then hash the sorted list of row hashes and record the count with it.
        $inner = 'SELECT MD5(CONCAT_WS(CHAR(31), ' . implode(', ', $parts) . ')) AS `h` FROM `' . $name . '`.`' . $table[0] . '`';
        $rows  = g2ml_w4_rows($connection, "SELECT COUNT(*), MD5(IFNULL(GROUP_CONCAT(`h` ORDER BY `h` SEPARATOR ''), '')) FROM (" . $inner . ") `x`");
        $hashes[$table[0]] = $rows[0][0] . ':' . $rows[0][1];
    }

    return $hashes;
}

/**
 * Every row of every table (except the record's own two), each reduced to a
 * hash over the columns it has NOW, sorted. Used to prove that rows which
 * were there are still there, unchanged, after steps that may only add.
 *
 * @param  mysqli $connection
 * @param  string $name
 * @return array<string, array{columns: array<int, string>, rows: array<int, string>}>
 */
function g2ml_w4_rowSets(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";
    $tables = g2ml_w4_rows($connection, "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_TYPE` = 'BASE TABLE' AND `TABLE_NAME` NOT IN ('tblUpgradeLedger', 'tblUpgradeRuns') ORDER BY `TABLE_NAME`");
    $sets   = array();

    // Read each table's columns and row hashes.
    foreach ($tables as $table)
    {
        $columns = array();

        // Collect the column names.
        foreach (g2ml_w4_rows($connection, "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_NAME` = '" . mysqli_real_escape_string($connection, $table[0]) . "' ORDER BY `COLUMN_NAME`") as $column)
        {
            $columns[] = $column[0];
        }

        // Keep the columns and the hashes of the rows.
        $sets[$table[0]] = array('columns' => $columns, 'rows' => g2ml_w4_rowsOver($connection, $name, $table[0], $columns));
    }

    return $sets;
}

/**
 * The sorted row hashes of one table over the given columns.
 *
 * @param  mysqli             $connection
 * @param  string             $name
 * @param  string             $table
 * @param  array<int, string> $columns
 * @return array<int, string>
 */
function g2ml_w4_rowsOver(mysqli $connection, string $name, string $table, array $columns): array
{
    $parts = array();

    // Turn each column into a hashable piece of text, with a marker for null.
    foreach ($columns as $column)
    {
        $parts[] = "IFNULL(HEX(`" . $column . "`), '<N>')";
    }

    // Hash each row and keep the hashes.
    $hashes = array();

    // Add each row's hash.
    foreach (g2ml_w4_rows($connection, 'SELECT MD5(CONCAT_WS(CHAR(31), ' . implode(', ', $parts) . ')) FROM `' . $name . '`.`' . $table . '`') as $row)
    {
        $hashes[] = $row[0];
    }

    // Sort the hashes, so the order of rows does not matter.
    sort($hashes);

    return $hashes;
}

/**
 * Run the engine until it stops for good, carrying the run lock and the resume
 * from each answer to the next call, as the wizard will. Checks that no call
 * prints anything.
 *
 * @param  string               $name          The database.
 * @param  string               $mode          The mode.
 * @param  array<string, mixed> $options       Options for every call.
 * @param  bool                 $newConnection A NEW connection for every call.
 * @param  int                  $limit         The most calls.
 * @return array{last: array<string, mixed>, calls: int, cuts: int, answers: array<int, array<string, mixed>>}
 */
function g2ml_w4_runAll(string $name, string $mode, array $options = array(), bool $newConnection = false, int $limit = 400): array
{
    global $g2mlW4;

    // Connect, and start with no carried-over run.
    $connection = g2ml_w4_connect($name);
    $carry      = array();
    $answers    = array();
    $cuts       = 0;
    $answer     = array();

    // Call the engine again and again until it finishes, up to the call limit.
    for ($call = 1; $call <= $limit; $call = $call + 1)
    {
        if ($newConnection === true && $call > 1)
        {
            mysqli_close($connection);
            $connection = g2ml_w4_connect($name);
        }

        // Call the engine and keep what it printed, which must be nothing.
        ob_start();
        $answer  = g2ml_planRun($connection, $g2mlW4['root'], $mode, $carry + $options);
        $printed = ob_get_clean();

        // Remember the answer.
        assert_same('', $printed, 'the engine printed something');
        $answers[] = $answer;

        // Count the calls that cut a file part way.
        if ($answer['progress'] !== null)
        {
            $cuts = $cuts + 1;
        }

        // When a phase is done, start the next one with nothing carried.
        if ($answer['status'] === 'phase-done')
        {
            $carry = array();
            continue;
        }

        // Stop unless the run is only paused.
        if ($answer['status'] !== 'paused')
        {
            break;
        }

        // Carry the run's identity into the next call.
        $carry = array('runID' => $answer['runID'], 'runToken' => $answer['runToken']);

        // Also carry how far a cut file got.
        if ($answer['progress'] !== null)
        {
            $carry['resume'] = $answer['progress'];
        }
    }

    // Close the connection and hand back the last answer, the number of calls and cuts, and every answer.
    mysqli_close($connection);

    return array('last' => $answer, 'calls' => count($answers), 'cuts' => $cuts, 'answers' => $answers);
}

/**
 * The record, by step: status and statements done.
 *
 * @param  mysqli $connection
 * @return array<string, string>
 */
function g2ml_w4_ledger(mysqli $connection): array
{
    $record = array();

    // Make a map from each step to its status.
    foreach (g2ml_w4_rows($connection, 'SELECT `stepID`, `stepStatus`, `statementsDone`, IFNULL(`outcomeMessage`, \'\') FROM `tblUpgradeLedger` ORDER BY `stepID`') as $row)
    {
        $record[$row[0]] = $row[1];
    }

    return $record;
}

/**
 * Run one SQL file on a connection with the W1 runner, whole.
 *
 * @param  mysqli $connection
 * @param  string $path
 * @return void
 */
function g2ml_w4_runFile(mysqli $connection, string $path): void
{
    $read = g2ml_sqlReadFile($path);
    assert_true($read['ok'], basename($path) . ': ' . $read['error']);
    $ran = g2ml_sqlRunStatements($connection, $read['statements']);
    assert_true($ran['finished'], basename($path) . ' did not run to its end');
}

/**
 * The real list of steps, decoded.
 *
 * @return array<string, mixed>
 */
function g2ml_w4_manifest(): array
{
    $loaded = g2ml_stepsLoad();
    assert_true($loaded['ok'], implode(' ', $loaded['errors']));

    return $loaded['manifest'];
}

/**
 * Write a small list of steps and its SQL files into a temporary folder, for
 * the tests that need a step to fail or to be cut off on purpose.
 *
 * @param  string                                       $folder  The folder (under the test's temporary folder).
 * @param  array<int, array{file: string, sql: string, entry: array<string, mixed>}> $files The files and their entries.
 * @return array<string, mixed>                          The decoded list.
 */
function g2ml_w4_writeManifest(string $folder, array $files): array
{
    foreach (array('', '/schema', '/procedures', '/seeds', '/migrations') as $sub)
    {
        if (!is_dir($folder . $sub))
        {
            mkdir($folder . $sub, 0700, true);
        }
    }

    // Build the list of steps from the files.
    $steps = array();

    // Write each file and describe it as a step.
    foreach ($files as $file)
    {
        file_put_contents($folder . '/' . $file['file'], $file['sql']);

        // The defaults for a test step.
        $entry = array(
            'file'                    => $file['file'],
            'kind'                    => 'migration',
            'when'                    => 'upgrade',
            'rerunnable'              => true,
            'rerunnableBecause'       => 'A test step.',
            'sharedSafe'              => true,
            'automaticallyApplicable' => false,
            'phase'                   => 'any',
            'rerunAfterCode'          => false,
            'needsMaintenance'        => false,
            'existingData'            => 'untouched',
            'allows'                  => array(),
            'allowsBecause'           => '',
            'probe'                   => null,
            'probeBecause'            => 'A test step.',
            'touches'                 => array(),
            'after'                   => array(),
            'note'                    => 'A test step made by tests/integration/plan_engine_test.php.',
        );

        // Replace each default the file gave.
        foreach ($file['entry'] as $key => $value)
        {
            $entry[$key] = $value;
        }

        // A step that cannot be run twice has no reason for running twice.
        if ($entry['rerunnable'] === false)
        {
            $entry['rerunnableBecause'] = '';
        }

        // Add the step to the list.
        $steps[] = $entry;
    }

    // Check the list is sound.
    $manifest = array('manifestVersion' => 1, 'steps' => $steps);
    $errors   = g2ml_stepsValidate($manifest, $folder);
    assert_same(array(), $errors, 'the test list of steps must be sound');

    return $manifest;
}

/**
 * The small test table every small list starts with.
 *
 * @return array{file: string, sql: string, entry: array<string, mixed>}
 */
function g2ml_w4_smallSchema(): array
{
    return array(
        'file'  => 'schema/010_w4_table.sql',
        'sql'   => "CREATE TABLE IF NOT EXISTS `tblW4Probe` (\n  `id` INT NOT NULL,\n  `label` VARCHAR(20) NOT NULL,\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n",
        'entry' => array('kind' => 'schema', 'when' => 'fresh', 'probe' => array(array('check' => 'table', 'table' => 'tblW4Probe')), 'probeBecause' => ''),
    );
}

// ----------------------------------------------------------------------------
// The tests
// ----------------------------------------------------------------------------

// A fresh install through the engine matches the command-line import, table by table and row by row.
test('plan engine db: a fresh install through the engine matches the command-line import, table by table and row by row', function (): void
{
    global $g2mlW4, $db, $database;

    // Make a throwaway database for the fresh install.
    g2ml_w4_create($g2mlW4['fresh']);

    // Run the whole install, remembering the caller's reporting mode first.
    $before = (new mysqli_driver())->report_mode;
    $run    = g2ml_w4_runAll($g2mlW4['fresh'], 'fresh', array('budgetSeconds' => 60));
    assert_same($before, (new mysqli_driver())->report_mode, 'the caller\'s reporting mode is put back');
    assert_same('finished', $run['last']['status'], 'the install ended with: ' . $run['last']['status'] . ' ' . $run['last']['message']);
    assert_true($run['last']['ok']);
    assert_true($run['last']['lockReleased'], 'the lock is given back at the end');
    assert_same(0, $run['last']['runID']);
    assert_same('', $run['last']['runToken'], 'no secret is handed out once the lock is given back');

    // Connect to the installed database.
    $fresh = g2ml_w4_connect($g2mlW4['fresh']);

    // The structure: the same as the test database, which CI fills with the command-line client.
    $reference = g2ml_w4_fingerprint($db, $database);
    $new       = g2ml_w4_fingerprint($fresh, $g2mlW4['fresh']);
    $refKeys   = array('settingKeys' => $reference['settingKeys'], 'wordingKeys' => $reference['wordingKeys']);
    $newKeys   = array('settingKeys' => $new['settingKeys'], 'wordingKeys' => $new['wordingKeys']);
    unset($reference['settingKeys'], $reference['wordingKeys'], $new['settingKeys'], $new['wordingKeys']);

    // The structure must match the command-line import.
    assert_same('', g2ml_w4_difference($reference, $new), 'the structure differs from the command-line import');

    // Other tests add rows to the test database, so its keys must include the new ones.
    foreach ($newKeys as $part => $rows)
    {
        $missing = array_udiff($rows, $refKeys[$part], function ($a, $b): int
        {
            return strcmp(serialize($a), serialize($b));
        });
        assert_same(0, count($missing), $part . ' made by the engine that the command-line import lacks');
    }

    // Sanity checks: enough setting keys, wording keys, procedures and tables were made.
    assert_true(count($newKeys['settingKeys']) > 50, 'too few setting keys');
    assert_true(count($newKeys['wordingKeys']) > 100, 'too few wording keys');
    assert_true(count($new['routines']) >= 2, 'the stored procedures were not made');

    // Row by row, against a clean reference.
    $referenceName = (string) getenv('G2ML_W4_REFERENCE_DB');
    $label         = 'command-line client (' . $referenceName . ')';

    // Without a named reference database, build one with the plain runner straight from the SQL files.
    if ($referenceName === '')
    {
        $referenceName = $g2mlW4['runner'];
        $label         = 'W1 runner straight from the files';
        g2ml_w4_create($referenceName);
        $runner = g2ml_w4_connect($referenceName);

        // Run every schema, procedure and seed file into it, in order.
        foreach (array('schema', 'procedures', 'seeds') as $folder)
        {
            $files = glob($g2mlW4['sql'] . '/' . $folder . '/*.sql');
            sort($files);

            // Run each file.
            foreach ($files as $file)
            {
                g2ml_w4_runFile($runner, $file);
            }
        }
    }

    // Take fingerprints of the reference and the engine's database.
    $refConnection = g2ml_w4_connect($referenceName);
    $refPrint      = g2ml_w4_fingerprint($refConnection, $referenceName);
    $newPrint      = g2ml_w4_fingerprint($fresh, $g2mlW4['fresh']);

    // The two databases must have the same structure and keys.
    assert_same('', g2ml_w4_difference($refPrint, $newPrint), 'the database differs from the ' . $label . ' (structure, setting keys or wording keys)');

    // Hash every table's rows in both databases.
    $refHashes = g2ml_w4_rowHashes($refConnection, $referenceName);
    $newHashes = g2ml_w4_rowHashes($fresh, $g2mlW4['fresh']);
    $differ    = array();

    // Collect the tables whose rows differ.
    foreach ($refHashes as $table => $hash)
    {
        if (!isset($newHashes[$table]) || $newHashes[$table] !== $hash)
        {
            $differ[] = $table;
        }
    }

    // Enough tables were hashed, and no table differs.
    assert_true(count($newHashes) > 30, 'too few tables were hashed');
    assert_same(array(), $differ, 'rows differ from the ' . $label . ' in: ' . implode(', ', $differ));
    assert_same(array_keys($refHashes), array_keys($newHashes));
});

// After a fresh install, the record shows every install step done, every upgrade step as baseline, and nothing from the old-data move or actions.
test('plan engine db: after a fresh install the record shows every install step done, every upgrade step as baseline, and nothing else', function (): void
{
    global $g2mlW4;

    // Read the record of what was done.
    $fresh    = g2ml_w4_connect($g2mlW4['fresh']);
    $record   = g2ml_w4_ledger($fresh);
    $manifest = g2ml_w4_manifest();

    // Every install step must be recorded as done.
    foreach (g2ml_stepsForMode($manifest, 'fresh')['steps'] as $step)
    {
        assert_true(isset($record[$step['stepID']]), $step['stepID'] . ' has no record');
        assert_same('done', $record[$step['stepID']], $step['stepID']);
    }

    // Every upgrade step must be recorded, and each migration is a baseline because the install already holds it.
    foreach (g2ml_stepsForMode($manifest, 'upgrade')['steps'] as $step)
    {
        assert_true(isset($record[$step['stepID']]), $step['stepID'] . ' has no record');

        // Each migration in the upgrade list is recorded as a baseline, because the install already holds it.
        if ($step['kind'] === 'migration')
        {
            assert_same('baseline', $record[$step['stepID']], $step['stepID'] . ' is contained in the install');
        }
    }

    // The old-data move and the actions are never recorded.
    foreach (array_keys($record) as $stepID)
    {
        assert_false(strpos($stepID, 'data-move:') === 0 || strpos($stepID, 'action:') === 0, $stepID . ' must never be recorded by the engine');
    }

    // Nothing that could be a statement or a value is stored.
    $messages = g2ml_w4_rows($fresh, 'SELECT COUNT(*) FROM `tblUpgradeLedger` WHERE `outcomeMessage` IS NOT NULL AND `stepStatus` = \'done\'');
    assert_same('0', $messages[0][0], 'a step that ran cleanly stores no sentence');
    $locks = g2ml_w4_rows($fresh, 'SELECT COUNT(*), SUM(`lockSlot` IS NULL), SUM(`runStatus` = \'finished\') FROM `tblUpgradeRuns`');
    assert_same($locks[0][0], $locks[0][1], 'every run gave the lock back');
    assert_same($locks[0][0], $locks[0][2], 'every run finished');

    // The plan for an upgrade now has nothing to do.
    $plan = g2ml_planBuild($fresh, $g2mlW4['root'], 'upgrade');
    assert_true($plan['ok'], $plan['message']);
    assert_same('tracked', $plan['state']['state']);
    assert_same('upgrade', $plan['state']['suggestedMode']);
    assert_same(0, $plan['summary']['pending']);
    assert_same('', $plan['currentPhase']);
});

// The probe checks answer correctly on a real database, including index columns and missing rows.
test('plan engine db: the probe checks answer correctly on a real database, including indexColumn and noRow', function (): void
{
    global $g2mlW4;

    // Connect to the installed database.
    $fresh = g2ml_w4_connect($g2mlW4['fresh']);

    // Each kind of check says yes or no as it should, and unsafe names or unknown checks give no answer.
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'table', 'table' => 'tblSettings')));
    assert_false(g2ml_planProbeCheck($fresh, array('check' => 'table', 'table' => 'tblNoSuchTable')));
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'column', 'table' => 'tblSettings', 'column' => 'settingScopeRefKey')));
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'indexColumn', 'table' => 'tblSettings', 'index' => 'UQ_setting_scope', 'column' => 'settingScopeRefKey')));
    assert_false(g2ml_planProbeCheck($fresh, array('check' => 'indexColumn', 'table' => 'tblSettings', 'index' => 'UQ_setting_scope', 'column' => 'settingValue')));
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'procedure', 'name' => 'sp_lookupShortURL')));
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'rowValue', 'table' => 'tblSubscriptionTiers', 'where' => array('tierID' => 'free'))));
    assert_false(g2ml_planProbeCheck($fresh, array('check' => 'rowValue', 'table' => 'tblSubscriptionTiers', 'where' => array('tierID' => 'FREE'))), 'text is compared byte for byte');
    assert_false(g2ml_planProbeCheck($fresh, array('check' => 'noRow', 'table' => 'tblSubscriptionTiers', 'where' => array('tierID' => 'free'))));
    assert_true(g2ml_planProbeCheck($fresh, array('check' => 'noRow', 'table' => 'tblSubscriptionTiers', 'where' => array('tierID' => 'no-such-tier'))));
    assert_false(g2ml_planProbeCheck($fresh, array('check' => 'noRow', 'table' => 'tblNoSuchTable', 'where' => array('id' => 1))), 'a missing table means the step has not run');
    assert_same(null, g2ml_planProbeCheck($fresh, array('check' => 'table', 'table' => 'tbl`Settings')), 'never a name of another shape');
    assert_same(null, g2ml_planProbeCheck($fresh, array('check' => 'noSuchCheck')));

    // Every probe of an install or upgrade step in the real list holds on a fresh install.
    $notHolding = array();

    foreach (g2ml_w4_manifest()['steps'] as $entry)
    {
        if (!in_array($entry['kind'], array('schema', 'procedure', 'seed', 'migration'), true)) // The old-data move and the actions are never part of an install.
        {
            continue;
        }

        // Note the steps whose check does not hold.
        if ($entry['probe'] !== null && g2ml_planProbe($fresh, $entry['probe']) !== 'applied')
        {
            $notHolding[] = $entry['file'];
        }
    }

    // No check may fail.
    assert_same(array(), $notHolding, 'these probes do not hold on a fresh install: ' . implode(', ', $notHolding));
});

// Running the engine again changes nothing, in both reporting modes.
test('plan engine db: running the engine again changes nothing, in both reporting modes', function (): void
{
    global $g2mlW4;

    // Note the structure, rows and record before running it again.
    $fresh  = g2ml_w4_connect($g2mlW4['fresh']);
    $before = array(
        'print'  => g2ml_w4_fingerprint($fresh, $g2mlW4['fresh']),
        'rows'   => g2ml_w4_rowHashes($fresh, $g2mlW4['fresh']),
        'ledger' => g2ml_w4_rows($fresh, 'SELECT * FROM `tblUpgradeLedger` ORDER BY `stepID`'),
        'runs'   => g2ml_w4_rows($fresh, 'SELECT * FROM `tblUpgradeRuns` ORDER BY `runID`'),
    );

    // Run the engine in each mode under each reporting mode.
    foreach (array(MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT) as $mode)
    {
        g2ml_w4_inMode($mode, function () use ($fresh, $mode, $g2mlW4): void
        {
            foreach (array('fresh', 'upgrade', 'test-copy') as $engineMode)
            {
                ob_start();
                $answer  = g2ml_planRun($fresh, $g2mlW4['root'], $engineMode);
                $printed = ob_get_clean();

                // The engine printed nothing.
                assert_same('', $printed);

                if ($engineMode === 'fresh') // A finished install is never installed again (S1): refused, and nothing written.
                {
                    assert_same('refused', $answer['status'], $engineMode . ': ' . $answer['message']);
                }
                else
                {
                    assert_same('nothing-to-do', $answer['status'], $engineMode . ': ' . $answer['message']);
                }

                // It ran no steps, and put the caller's reporting mode back.
                assert_same(array(), $answer['stepsRun']);
                assert_same($mode, (new mysqli_driver())->report_mode, 'the engine put the caller\'s mode back');
            }
        });
    }

    // Note the structure, rows and record afterwards.
    $after = array(
        'print'  => g2ml_w4_fingerprint($fresh, $g2mlW4['fresh']),
        'rows'   => g2ml_w4_rowHashes($fresh, $g2mlW4['fresh']),
        'ledger' => g2ml_w4_rows($fresh, 'SELECT * FROM `tblUpgradeLedger` ORDER BY `stepID`'),
        'runs'   => g2ml_w4_rows($fresh, 'SELECT * FROM `tblUpgradeRuns` ORDER BY `runID`'),
    );

    // Nothing changed.
    assert_same($before, $after, 'a second run changed something');
});

// Stopping after a few steps, and cutting files part way, then carrying on on a new connection each time gives the same result as one run.
test('plan engine db: stopping after a few steps, and cutting files part way, then carrying on on a NEW connection each time gives the same database', function (): void
{
    global $g2mlW4;

    // Make a database for the resumed install.
    g2ml_w4_create($g2mlW4['resume']);

    // Stop after three steps: paused, the lock kept, nothing part-done.
    $first = g2ml_planRun(g2ml_w4_connect($g2mlW4['resume']), $g2mlW4['root'], 'fresh', array('maxSteps' => 3));
    assert_same('paused', $first['status'], $first['message']);
    assert_same(3, count($first['stepsRun']));
    assert_same(null, $first['progress']);
    assert_true($first['runID'] > 0);
    assert_same(64, strlen($first['runToken']));

    // Carry on, a NEW connection for every call, cutting every file that can be cut after 5 statements.
    $carry = array('runID' => $first['runID'], 'runToken' => $first['runToken']);
    $run   = g2ml_w4_runAll($g2mlW4['resume'], 'fresh', $carry + array('maxStatements' => 5), true, 2000);

    // It finished, and files were cut and carried on several times.
    assert_same('finished', $run['last']['status'], $run['last']['message']);
    assert_true($run['cuts'] > 3, 'files were cut and carried on only ' . $run['cuts'] . ' times');

    // Every call carried on the same run, and each step was done or cut.
    foreach ($run['answers'] as $answer)
    {
        if ($answer['status'] === 'paused')
        {
            assert_same($first['runID'], $answer['runID'], 'every call carried on the same run');
        }

        // Each step run is done or cut.
        foreach ($answer['stepsRun'] as $step)
        {
            assert_true(in_array($step['outcome'], array('done', 'cut'), true), $step['stepID'] . ' ' . $step['outcome'] . ' ' . $step['message']);
        }
    }

    // The same as the fresh install in one go.
    $fresh  = g2ml_w4_connect($g2mlW4['fresh']);
    $resume = g2ml_w4_connect($g2mlW4['resume']);

    // The resumed install matches the one-run install in structure, rows and record.
    assert_same('', g2ml_w4_difference(g2ml_w4_fingerprint($fresh, $g2mlW4['fresh']), g2ml_w4_fingerprint($resume, $g2mlW4['resume'])));
    assert_same(g2ml_w4_rowHashes($fresh, $g2mlW4['fresh']), g2ml_w4_rowHashes($resume, $g2mlW4['resume']));
    assert_same(g2ml_w4_ledger($fresh), g2ml_w4_ledger($resume), 'the record says the same');
});

// An older database with no record is adopted by the checks, and the upgrade brings it to the shape of a fresh install.
test('plan engine db: an older database with no record is adopted by the checks, and the upgrade brings it to the shape of a fresh install', function (): void
{
    global $g2mlW4;

    // Install into a database, then take it back to an older shape.
    g2ml_w4_create($g2mlW4['adopt']);
    $install = g2ml_w4_runAll($g2mlW4['adopt'], 'fresh', array('budgetSeconds' => 60));
    assert_same('finished', $install['last']['status'], $install['last']['message']);

    // Make it older: undo migrations 059 to 056, then drop the record (a site from before the ledger).
    $older = g2ml_w4_connect($g2mlW4['adopt']);

    // Undo the four newest migrations, and remove the record's tables.
    foreach (array('059_org_choice_organisation', '058_signin_length', '057_test_copy_access', '056_terms_acceptance') as $undo)
    {
        g2ml_w4_runFile($older, $g2mlW4['sql'] . '/migrations_undo/' . $undo . '.sql');
    }

    // The older database must lack the columns the undone migrations added.
    assert_same('0', g2ml_w4_rows($older, "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers' AND `COLUMN_NAME` = 'termsVersion'")[0][0], 'undo 056 removed its column');
    mysqli_query($older, 'DROP TABLE `tblUpgradeLedger`, `tblUpgradeRuns`');

    // The state is detected as adoptable, with upgrade as the suggested mode.
    $state = g2ml_planDetectState($older, $g2mlW4['root']);
    assert_same('adoptable', $state['state']);
    assert_same('upgrade', $state['suggestedMode']);

    // The plan, before anything runs: the four undone migrations run, the rest are adopted, nothing needs a person.
    $plan  = g2ml_planBuild($older, $g2mlW4['root'], 'upgrade');
    assert_true($plan['ok'], $plan['message']);
    $byID  = array();

    // Index the plan's items by step.
    foreach ($plan['items'] as $item)
    {
        $byID[$item['stepID']] = $item;
    }

    // The four undone migrations must be planned to run.
    foreach (array('migration:056_terms_acceptance', 'migration:057_test_copy_access', 'migration:058_signin_length', 'migration:059_org_choice_organisation') as $stepID)
    {
        assert_same('run', $byID[$stepID]['action'], $stepID);
        assert_same('not-applied', $byID[$stepID]['probeResult'], $stepID);
    }

    // The steps whose changes are already there are adopted.
    foreach (array('migration:009_cuercode_qr_integration', 'migration:044_shared_g2my_codes', 'migration:044_shared_g2my_codes:again-after-code', 'seed:103_masked_log_address_words', 'seed:116_signin_length') as $stepID)
    {
        assert_same('adopt', $byID[$stepID]['action'], $stepID . ': ' . $byID[$stepID]['reason']);
    }

    // A procedure has no check and is run again, and the record's own migration runs because its tables were dropped.
    assert_same('run', $byID['procedure:sp_lookupShortURL']['action'], 'a procedure has no check and is re-imported');
    assert_same('run', $byID['migration:060_upgrade_ledger']['action'], 'the record\'s own tables were dropped, so 060 makes them again');
    $blocking = array();

    // Nothing in the plan may need a person.
    foreach ($plan['summary']['needsPerson'] as $entry)
    {
        if ($entry['blocking'] === true)
        {
            $blocking[] = $entry['stepID'] . ': ' . $entry['reason'];
        }
    }

    // Nothing in the plan may need a person, and no stop point is set.
    assert_same(array(), $blocking, 'nothing in the plan should need a person');
    assert_same('', $plan['summary']['stopsAt']);

    // Nothing was written by making the plan.
    assert_same('0', g2ml_w4_rows($older, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUpgradeLedger'")[0][0], 'making the plan wrote nothing');

    // Run the upgrade through both phases.
    $run = g2ml_w4_runAll($g2mlW4['adopt'], 'upgrade', array('budgetSeconds' => 60));
    assert_same('finished', $run['last']['status'], $run['last']['message']);

    // After the upgrade, the new steps are done and the existing ones adopted.
    $record = g2ml_w4_ledger($older);
    assert_same('done', $record['migration:056_terms_acceptance']);
    assert_same('done', $record['migration:059_org_choice_organisation']);
    assert_same('adopted', $record['migration:009_cuercode_qr_integration']);
    assert_same('done', $record['procedure:sp_lookupShortURL']);

    // The same shape as the fresh install (columns compared by name: a column added back by a migration may sit elsewhere).
    $fresh = g2ml_w4_connect($g2mlW4['fresh']);
    assert_same('', g2ml_w4_difference(g2ml_w4_fingerprint($fresh, $g2mlW4['fresh'], false), g2ml_w4_fingerprint($older, $g2mlW4['adopt'], false)));

    // A second run has nothing to do.
    $again = g2ml_planRun($older, $g2mlW4['root'], 'upgrade');
    assert_same('nothing-to-do', $again['status'], $again['message']);
});

// A test copy applies only the steps that add, and every row that was there is still there, unchanged.
test('plan engine db: a test copy applies only the steps that add, and every row that was there is still there, unchanged', function (): void
{
    global $g2mlW4;

    // Install into a database, then make it look like a test copy with a missing migration and procedure.
    g2ml_w4_create($g2mlW4['copy']);
    $install = g2ml_w4_runAll($g2mlW4['copy'], 'fresh', array('budgetSeconds' => 60));
    assert_same('finished', $install['last']['status'], $install['last']['message']);

    // Connect to the installed database.
    $copy = g2ml_w4_connect($g2mlW4['copy']);

    // A step that only adds is missing (056 undone); a procedure and a seed that replaces wording are waiting too.
    g2ml_w4_runFile($copy, $g2mlW4['sql'] . '/migrations_undo/056_terms_acceptance.sql');
    mysqli_query($copy, 'DROP PROCEDURE `sp_lookupShortURL`');
    mysqli_query($copy, "UPDATE `tblTranslations` SET `translationValue` = CONCAT(`translationValue`, ' (edited by hand)') WHERE `localeCode` = 'en-GB' AND `translationKey` = 'legal.privacy_retention_invitations_notes_kept'");
    mysqli_query($copy, "DELETE FROM `tblUpgradeLedger` WHERE `stepID` IN ('migration:056_terms_acceptance', 'procedure:sp_lookupShortURL', 'seed:103_masked_log_address_words')");

    // Live may not install; a copy whose channel says alpha may not either.
    $refused = g2ml_planRun($copy, $g2mlW4['root'], 'fresh', array('copyChannel' => 'alpha'));
    assert_same('refused', $refused['status']);

    // A folder named "beta" is a test copy by its name alone: the upgrade becomes the test-copy mode.
    $beta = $g2mlW4['tmp'] . '/beta';
    mkdir($beta, 0700, true);
    $plan = g2ml_planBuild($copy, $beta, 'upgrade', array('manifest' => g2ml_w4_manifest(), 'sqlRoot' => $g2mlW4['sql']));
    assert_true($plan['ok'], $plan['message']);
    assert_same('test-copy', $plan['mode']);
    assert_true($plan['state']['testCopy']);
    assert_same('beta', $plan['state']['channel']);

    // Index the plan's items by step.
    $byID = array();

    // Look at each planned item.
    foreach ($plan['items'] as $item)
    {
        $byID[$item['stepID']] = $item;
    }

    // The missing migration is planned to run, but the procedure and the seed wait for the live copy.
    assert_same('run', $byID['migration:056_terms_acceptance']['action']);
    assert_same('waits-for-live', $byID['procedure:sp_lookupShortURL']['action']);
    assert_same('waits-for-live', $byID['seed:103_masked_log_address_words']['action']);

    // Note every row before the run.
    $rowsBefore = g2ml_w4_rowSets($copy, $g2mlW4['copy']);

    // Run the upgrade as a test copy.
    $run = g2ml_planRun($copy, $g2mlW4['root'], 'upgrade', array('copyChannel' => 'alpha'));
    assert_same('test-copy', $run['mode']);
    assert_same('finished', $run['status'], $run['message']);
    assert_contains('wait for the live copy', $run['message']);
    assert_same(1, count($run['stepsRun']), 'only 056 ran');
    assert_same('migration:056_terms_acceptance', $run['stepsRun'][0]['stepID']);

    // 056 is back; the procedure is still missing; the hand-edited wording is still there.
    assert_same('1', g2ml_w4_rows($copy, "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers' AND `COLUMN_NAME` = 'termsVersion'")[0][0]);
    assert_same('0', g2ml_w4_rows($copy, "SELECT COUNT(*) FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = 'sp_lookupShortURL'")[0][0], 'a test copy never makes the live procedure');
    assert_same('1', g2ml_w4_rows($copy, "SELECT COUNT(*) FROM `tblTranslations` WHERE `translationKey` = 'legal.privacy_retention_invitations_notes_kept' AND `translationValue` LIKE '%(edited by hand)'")[0][0], 'a test copy never replaces wording');

    // Nothing was recorded for the procedure or the seed.
    $record = g2ml_w4_ledger($copy);
    assert_false(isset($record['procedure:sp_lookupShortURL']), 'nothing was recorded for the procedure');
    assert_false(isset($record['seed:103_masked_log_address_words']), 'nothing was recorded for the seed');
    assert_same('alpha', g2ml_w4_rows($copy, "SELECT `copyName` FROM `tblUpgradeLedger` WHERE `stepID` = 'migration:056_terms_acceptance'")[0][0], 'the record names the copy');

    // Every row that was there is still there, unchanged, over the columns it had.
    foreach ($rowsBefore as $table => $set)
    {
        $now     = g2ml_w4_rowsOver($copy, $g2mlW4['copy'], $table, $set['columns']);
        $missing = array_diff($set['rows'], $now);
        assert_same(array(), array_values($missing), 'a row of ' . $table . ' was changed or removed by the test copy');
    }
});

// Two runs on two connections: the second is refused by the lock, and a stale run is taken over only when asked.
test('plan engine db: two runs on two connections: the second is refused by the lock, and a stale run is taken over only when asked', function (): void
{
    global $g2mlW4;

    // Make a database and two connections to it.
    g2ml_w4_create($g2mlW4['lock']);
    $first  = g2ml_w4_connect($g2mlW4['lock']);
    $second = g2ml_w4_connect($g2mlW4['lock']);

    // The first run pauses after two steps, holding the lock.
    $a = g2ml_planRun($first, $g2mlW4['root'], 'fresh', array('maxSteps' => 2));
    assert_same('paused', $a['status'], $a['message']);

    // The second run is refused, names the run that holds the lock and does nothing.
    $b = g2ml_planRun($second, $g2mlW4['root'], 'fresh');
    assert_same('refused', $b['status']);
    assert_false($b['ok']);
    assert_contains('Another administrator', $b['message']);
    assert_same($a['runID'], $b['holder']['runID'], 'the refusal names the run that holds the lock');
    assert_same(array(), $b['stepsRun'], 'the refused run did nothing');

    // A wrong secret cannot carry on the first run; it is treated as a new run and refused too.
    $wrong = g2ml_planRun($second, $g2mlW4['root'], 'fresh', array('runID' => $a['runID'], 'runToken' => str_repeat('0', 64)));
    assert_same('refused', $wrong['status']);

    // The first run goes quiet for 11 minutes: refused unless asked to take over.
    mysqli_query($first, 'UPDATE `tblUpgradeRuns` SET `heartbeatAt` = UTC_TIMESTAMP() - INTERVAL 11 MINUTE WHERE `runID` = ' . (int) $a['runID']);
    $stale = g2ml_planRun($second, $g2mlW4['root'], 'fresh');
    assert_same('refused', $stale['status']);
    assert_contains('take over', $stale['message']);

    // With the take-over option the second connection finishes the install and marks the old run as taken over.
    $taken = g2ml_w4_runAll($g2mlW4['lock'], 'fresh', array('takeOverStale' => true, 'budgetSeconds' => 60));
    assert_same('finished', $taken['last']['status'], $taken['last']['message']);
    assert_contains('taken over', $taken['answers'][0]['message'] . ' ' . $taken['last']['message']);
    assert_same('taken_over', g2ml_w4_rows($first, 'SELECT `runStatus` FROM `tblUpgradeRuns` WHERE `runID` = ' . (int) $a['runID'])[0][0]);

    // The first run comes back with its old secret. Asking to install again is refused now the install has finished (S1).
    $refused = g2ml_planRun($first, $g2mlW4['root'], 'fresh', array('runID' => $a['runID'], 'runToken' => $a['runToken']));
    assert_same('refused', $refused['status'], $refused['message']);
    assert_same(array(), $refused['stepsRun']);

    // As an upgrade: it no longer holds the lock, and there is nothing left to do.
    $back = g2ml_planRun($first, $g2mlW4['root'], 'upgrade', array('runID' => $a['runID'], 'runToken' => $a['runToken']));
    assert_same('finished', $back['status'], $back['message']);
    assert_contains('no longer held the lock', $back['message']);
    assert_same(array(), $back['stepsRun']);
});

// A step that fails part way stops the run, is recorded as failed with a plain sentence, and carries on from the failed statement when fixed.
test('plan engine db: a step that fails part way stops the run, is recorded as failed with a plain sentence, and carries on from the failed statement when retried', function (): void
{
    global $g2mlW4;

    // Release one: a table, its rows, and a migration.
    $one = g2ml_w4_writeManifest($g2mlW4['tmp'] . '/one', array(
        g2ml_w4_smallSchema(),
        array('file' => 'seeds/001_w4_rows.sql', 'sql' => "INSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (1, 'one');\nINSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (2, 'two');\n", 'entry' => array('kind' => 'seed', 'when' => 'both', 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 2))), 'probeBecause' => '')),
        array('file' => 'migrations/100_w4_second.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Second` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Second')), 'probeBecause' => '')),
    ));

    // Install the first release into a database.
    g2ml_w4_create($g2mlW4['fail']);
    $connection = g2ml_w4_connect($g2mlW4['fail']);
    $installed  = g2ml_planRun($connection, $g2mlW4['tmp'] . '/one', 'fresh', array('manifest' => $one, 'sqlRoot' => $g2mlW4['tmp'] . '/one'));
    assert_same('finished', $installed['status'], $installed['message']);
    assert_same('baseline', g2ml_w4_ledger($connection)['migration:100_w4_second'], 'the install recorded the migration it already contains');

    // Release two adds a migration whose third statement fails (the table it names is missing), and one after it.
    $failing = "INSERT INTO `tblW4Probe` (`id`, `label`) VALUES (10, 'ten');\nINSERT INTO `tblW4Probe` (`id`, `label`) VALUES (11, 'eleven');\nINSERT INTO `tblW4Missing` (`id`) VALUES (1);\nINSERT INTO `tblW4Probe` (`id`, `label`) VALUES (12, 'twelve');\n";
    $two     = g2ml_w4_writeManifest($g2mlW4['tmp'] . '/two', array(
        g2ml_w4_smallSchema(),
        array('file' => 'seeds/001_w4_rows.sql', 'sql' => "INSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (1, 'one');\nINSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (2, 'two');\n", 'entry' => array('kind' => 'seed', 'when' => 'both', 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 2))), 'probeBecause' => '')),
        array('file' => 'migrations/100_w4_second.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Second` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Second')), 'probeBecause' => '')),
        array('file' => 'migrations/101_w4_fails.sql', 'sql' => $failing, 'entry' => array('rerunnable' => false, 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 12, 'label' => 'twelve'))), 'probeBecause' => '')),
        array('file' => 'migrations/102_w4_after.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Third` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Third')), 'probeBecause' => '')),
    ));
    $options = array('manifest' => $two, 'sqlRoot' => $g2mlW4['tmp'] . '/two');

    // Run the upgrade with a failing step; it stops there and gives the lock back.
    $failed = g2ml_planRun($connection, $g2mlW4['tmp'] . '/two', 'upgrade', $options);
    assert_same('failed', $failed['status'], $failed['message']);
    assert_false($failed['ok']);
    assert_true($failed['lockReleased'], 'a failed run gives the lock back');
    assert_contains('Statement 3 of 4', $failed['message']);
    assert_contains('(INSERT)', $failed['message']);
    assert_contains('A table named in the statement does not exist.', $failed['message']);
    assert_false(strpos($failed['message'], 'tblW4Missing') !== false, 'the sentence never names what the statement holds');
    assert_false(strpos($failed['message'], 'twelve') !== false, 'the sentence never holds a value');

    // The record says the step failed after two statements, and later steps did not run.
    $row = g2ml_w4_rows($connection, "SELECT `stepStatus`, `statementsDone`, `outcomeMessage` FROM `tblUpgradeLedger` WHERE `stepID` = 'migration:101_w4_fails'")[0];
    assert_same('failed', $row[0]);
    assert_same('2', $row[1], 'the record says where it stopped');
    assert_false(strpos($row[2], 'tblW4Missing') !== false);
    assert_false(isset(g2ml_w4_ledger($connection)['migration:102_w4_after']), 'the step after it did not run');
    assert_same('0', g2ml_w4_rows($connection, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblW4Third'")[0][0]);

    // The plan says it carries on from the failed statement.
    $plan = g2ml_planBuild($connection, $g2mlW4['tmp'] . '/two', 'upgrade', $options);

    // Look at the failing step in the plan; it resumes at the third statement.
    foreach ($plan['items'] as $item)
    {
        if ($item['stepID'] === 'migration:101_w4_fails')
        {
            assert_same('run', $item['action']);
            assert_same(2, $item['startIndex']);
        }
    }

    // Retrying before the cause is fixed fails again, at the same place.
    $again = g2ml_planRun($connection, $g2mlW4['tmp'] . '/two', 'upgrade', $options);
    assert_same('failed', $again['status']);
    assert_same('2', g2ml_w4_rows($connection, "SELECT `statementsDone` FROM `tblUpgradeLedger` WHERE `stepID` = 'migration:101_w4_fails'")[0][0]);

    // An administrator fixes the cause; the retry carries on from statement 3, so rows 10 and 11 are not inserted twice (that would fail).
    mysqli_query($connection, 'CREATE TABLE `tblW4Missing` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    $fixed = g2ml_planRun($connection, $g2mlW4['tmp'] . '/two', 'upgrade', $options);
    assert_same('finished', $fixed['status'], $fixed['message']);
    assert_same(2, $fixed['stepsRun'][0]['statementsRun'], 'only the last two statements ran');

    // After the fix, the failing step and the one after it are done, and the record holds no leftover message.
    $record = g2ml_w4_ledger($connection);
    assert_same('done', $record['migration:101_w4_fails']);
    assert_same('done', $record['migration:102_w4_after']);
    assert_same('3', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` IN (10, 11, 12)')[0][0]);
    assert_same('<null>', g2ml_w4_rows($connection, "SELECT `outcomeMessage` FROM `tblUpgradeLedger` WHERE `stepID` = 'migration:101_w4_fails'")[0][0], 'the failure sentence is cleared once the step is done');
});

/**
 * Release three: release two plus three migrations that will be found cut off.
 *
 * @return array<string, mixed>
 */
function g2ml_w4_releaseThree(): array
{
    global $g2mlW4;

    // The folder and the release files for the next test.
    $folder = $g2mlW4['tmp'] . '/three';
    $files  = array(
        g2ml_w4_smallSchema(),
        array('file' => 'seeds/001_w4_rows.sql', 'sql' => "INSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (1, 'one');\nINSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (2, 'two');\n", 'entry' => array('kind' => 'seed', 'when' => 'both', 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 2))), 'probeBecause' => '')),
        array('file' => 'migrations/100_w4_second.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Second` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Second')), 'probeBecause' => '')),
        array('file' => 'migrations/101_w4_fails.sql', 'sql' => (string) file_get_contents($g2mlW4['tmp'] . '/two/migrations/101_w4_fails.sql'), 'entry' => array('rerunnable' => false, 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 12, 'label' => 'twelve'))), 'probeBecause' => '')),
        array('file' => 'migrations/102_w4_after.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Third` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Third')), 'probeBecause' => '')),
        array('file' => 'migrations/110_w4_safe.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Safe` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Safe')), 'probeBecause' => '')),
        array('file' => 'migrations/111_w4_unsafe.sql', 'sql' => "INSERT INTO `tblW4Probe` (`id`, `label`) VALUES (20, 'twenty');\n", 'entry' => array('rerunnable' => false, 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 20))), 'probeBecause' => '')),
        array('file' => 'migrations/112_w4_complete.sql', 'sql' => "INSERT INTO `tblW4Probe` (`id`, `label`) VALUES (30, 'thirty');\n", 'entry' => array('rerunnable' => false, 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 30))), 'probeBecause' => '')),
    );

    return g2ml_w4_writeManifest($folder, $files);
}

/**
 * The plan's items by step.
 *
 * @param  array<string, mixed> $plan From g2ml_planBuild().
 * @return array<string, array<string, mixed>>
 */
function g2ml_w4_items(array $plan): array
{
    $byID = array();

    // Index the plan's items by step.
    foreach ($plan['items'] as $item)
    {
        $byID[$item['stepID']] = $item;
    }

    return $byID;
}

// Steps that were cut off are run again when safe, recorded as done when complete, and left for a person otherwise.
test('plan engine db: steps that were cut off are run again when safe, recorded as done when complete, left for a person otherwise, and waited for while the server still runs them', function (): void
{
    global $g2mlW4;

    // Build the three-step release and connect to the earlier database.
    $three      = g2ml_w4_releaseThree();
    $root       = $g2mlW4['tmp'] . '/three';
    $options    = array('manifest' => $three, 'sqlRoot' => $root);
    $connection = g2ml_w4_connect($g2mlW4['fail']);

    // A request that died part way: its run started the three new steps and has since given the lock back (as a stopped run does).
    $lock = g2ml_runLockAcquire($connection, array('via' => 'wizard'));
    assert_true($lock['acquired'], 'the test took the lock');

    // Pretend a run started three steps and then stopped.
    foreach (array('110_w4_safe', '111_w4_unsafe', '112_w4_complete') as $name)
    {
        $file = 'migrations/' . $name . '.sql';
        assert_true(g2ml_ledgerRecordStart($connection, 'migration:' . $name, 'migration', $file, g2ml_ledgerChecksumFile($root . '/' . $file), array('runID' => $lock['runID'], 'via' => 'wizard'), $lock['runID'], $lock['token']));
    }

    // Give back the lock, as a stopped run would.
    assert_true(g2ml_runLockRelease($connection, $lock['runID'], $lock['token'], 'stopped'));

    // 112's change is in place (it finished just before the request died); 110 and 111 did nothing.
    mysqli_query($connection, "INSERT INTO `tblW4Probe` (`id`, `label`) VALUES (30, 'thirty')");

    // While the server still runs a statement of 111 (on another connection), the plan says wait.
    $busy = g2ml_w4_connect($g2mlW4['fail']);
    mysqli_query($busy, "/* g2ml-upgrade step=migration:111_w4_unsafe run=" . (int) $lock['runID'] . " */\nSELECT SLEEP(3)", MYSQLI_ASYNC);
    usleep(300000);

    // Read which steps the server is still running.
    $running = g2ml_planRunningSteps($connection);
    assert_true($running['ok'], 'the process list can be read on the test server');
    assert_true(isset($running['steps']['migration:111_w4_unsafe']), 'the marked statement is seen');

    // The plan: 110 (safe to run twice) runs again from its top, 112 (its check holds) is recorded as done, 111 waits.
    $waiting = g2ml_w4_items(g2ml_planBuild($connection, $root, 'upgrade', $options));
    assert_same('wait', $waiting['migration:111_w4_unsafe']['action'], $waiting['migration:111_w4_unsafe']['reason']);
    assert_same('run', $waiting['migration:110_w4_safe']['action'], $waiting['migration:110_w4_safe']['reason']);
    assert_same(0, $waiting['migration:110_w4_safe']['startIndex']);
    assert_same('record-done', $waiting['migration:112_w4_complete']['action'], $waiting['migration:112_w4_complete']['reason']);

    // The run does 110 and 112, and stops at 111 without touching it.
    $stopped = g2ml_planRun($connection, $root, 'upgrade', $options);
    assert_same('waiting', $stopped['status'], $stopped['message']);
    assert_true($stopped['lockReleased'], 'the lock is given back while waiting');

    // The safe step ran and the complete one was recorded, while the step the server may still be running is left alone.
    $record = g2ml_w4_ledger($connection);
    assert_same('done', $record['migration:110_w4_safe']);
    assert_same('done', $record['migration:112_w4_complete']);
    assert_same('started', $record['migration:111_w4_unsafe'], 'a step the server may still be running is left alone');
    assert_same('1', g2ml_w4_rows($connection, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblW4Safe'")[0][0]);
    assert_same('1', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` = 30')[0][0], '112 was not run a second time');

    // End the busy query.
    mysqli_reap_async_query($busy);
    mysqli_close($busy);

    // Once the server has stopped, 111 (not safe to run twice, its check does not hold) needs a person.
    $byID = g2ml_w4_items(g2ml_planBuild($connection, $root, 'upgrade', $options));
    assert_same('needs-person', $byID['migration:111_w4_unsafe']['action'], $byID['migration:111_w4_unsafe']['reason']);
    assert_true($byID['migration:111_w4_unsafe']['blocking'], 'a person must decide before the run goes on');

    // With a person needed, the run stops, gives back the lock and leaves the step marked as interrupted without running it.
    $first = g2ml_planRun($connection, $root, 'upgrade', $options);
    assert_same('needs-person', $first['status'], $first['message']);
    assert_true($first['lockReleased'], 'the lock is given back when a person is needed');
    assert_same('interrupted', g2ml_w4_ledger($connection)['migration:111_w4_unsafe'], 'the step a person must check is marked as cut off');
    assert_same('0', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` = 20')[0][0], '111 was never run blindly');

    // A decision for a step that does not need one changes nothing.
    $ignored = g2ml_w4_items(g2ml_planBuild($connection, $root, 'upgrade', $options + array('personDecisions' => array('migration:110_w4_safe' => 'run-again'))));
    assert_same('skip', $ignored['migration:110_w4_safe']['action']);

    // A person checks and asks for 111 to run again.
    $second = g2ml_planRun($connection, $root, 'upgrade', $options + array('personDecisions' => array('migration:111_w4_unsafe' => 'run-again')));
    assert_same('finished', $second['status'], $second['message']);
    assert_same('done', g2ml_w4_ledger($connection)['migration:111_w4_unsafe']);
    assert_same('1', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` = 20')[0][0]);

    // Running again finds nothing to do.
    $again = g2ml_planRun($connection, $root, 'upgrade', $options);
    assert_same('nothing-to-do', $again['status'], $again['message']);
});

// A resume is trusted only while the run has not renewed since the pause; otherwise a safe file starts again from its top.
test('plan engine db: a resume is trusted only while the run has not renewed since the pause; otherwise a safe file starts again from its top', function (): void
{
    global $g2mlW4;

    // Build ten insert statements for a seed that is safe to run twice.
    $lines = '';

    // Add one statement for each of ten rows.
    for ($row = 1; $row <= 10; $row = $row + 1)
    {
        $lines = $lines . 'INSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (' . (100 + $row) . ", 'row " . $row . "');\n";
    }

    // Write a one-seed release into a folder.
    $folder   = $g2mlW4['tmp'] . '/cut';
    $manifest = g2ml_w4_writeManifest($folder, array(
        g2ml_w4_smallSchema(),
        array('file' => 'seeds/001_w4_rows.sql', 'sql' => $lines, 'entry' => array('kind' => 'seed', 'when' => 'both', 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 110))), 'probeBecause' => '')),
    ));
    $options  = array('manifest' => $manifest, 'sqlRoot' => $folder);

    // Make a database and connect to it.
    g2ml_w4_create($g2mlW4['cut']);
    $connection = g2ml_w4_connect($g2mlW4['cut']);

    // The schema file, then three statements of the seed.
    $first = g2ml_planRun($connection, $folder, 'fresh', $options + array('maxStatements' => 3, 'maxSteps' => 2));
    assert_same('paused', $first['status'], $first['message']);
    assert_true(is_array($first['progress']), 'the seed was cut');
    assert_same('seed:001_w4_rows', $first['progress']['stepID']);
    assert_same(3, $first['progress']['nextIndex']);
    assert_true($first['progress']['heartbeatCount'] >= 0, 'the pause says how often the run had renewed');

    // A valid resume carries on at statement 4.
    $carry  = array('runID' => $first['runID'], 'runToken' => $first['runToken'], 'resume' => $first['progress']);
    $second = g2ml_planRun($connection, $folder, 'fresh', $options + $carry + array('maxStatements' => 3));
    assert_same('paused', $second['status'], $second['message']);
    assert_same(3, $second['stepsRun'][0]['statementsRun']);
    assert_same(6, $second['progress']['nextIndex'], 'carried on from where it stopped');

    // Something renewed the run after the pause (a request that died part way would): the resume is no longer trusted.
    assert_true(g2ml_runLockRenew($connection, $second['runID'], $second['runToken']));
    $carry = array('runID' => $second['runID'], 'runToken' => $second['runToken'], 'resume' => $second['progress']);
    $third = g2ml_planRun($connection, $folder, 'fresh', $options + $carry);
    assert_same('finished', $third['status'], $third['message']);
    assert_same(10, $third['stepsRun'][0]['statementsRun'], 'the seed (safe to run twice) ran again from its top');
    assert_same(0, $third['stepsRun'][0]['nextIndex'] - 10, 'and finished');
    assert_same('10', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` > 100')[0][0]);
    assert_same('done', g2ml_w4_ledger($connection)['seed:001_w4_rows']);
});

// A finished install is never installed again, so an upgrade step added later is run and never written off as a baseline.
test('plan engine db: a finished install is never "installed" again, so an upgrade step added later is run, never written off as baseline (S1)', function (): void
{
    global $g2mlW4;

    // The first and a later migration, and the folder for the first release.
    $schema = g2ml_w4_smallSchema();
    $first  = array('file' => 'migrations/130_w4_first.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4First` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4First')), 'probeBecause' => ''));
    $later  = array('file' => 'migrations/131_w4_later.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Later` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Later')), 'probeBecause' => ''));

    // Release one: installed and finished, so 130 is recorded as baseline.
    $oneRoot = $g2mlW4['tmp'] . '/again1';
    $one     = g2ml_w4_writeManifest($oneRoot, array($schema, $first));

    // Install the first release; its migration is recorded as a baseline.
    g2ml_w4_create($g2mlW4['again']);
    $connection = g2ml_w4_connect($g2mlW4['again']);
    $install    = g2ml_planRun($connection, $oneRoot, 'fresh', array('manifest' => $one, 'sqlRoot' => $oneRoot));
    assert_same('finished', $install['status'], $install['message']);
    assert_same('baseline', g2ml_w4_ledger($connection)['migration:130_w4_first']);

    // Release two adds 131. Asking for a NEW installation on the finished database is refused, by the plan and by the run.
    $twoRoot = $g2mlW4['tmp'] . '/again2';
    $two     = g2ml_w4_writeManifest($twoRoot, array($schema, $first, $later));
    $options = array('manifest' => $two, 'sqlRoot' => $twoRoot);

    // A second release with an extra migration cannot be installed over the finished install; planning and running both refuse.
    $plan = g2ml_planBuild($connection, $twoRoot, 'fresh', $options);
    assert_same('refused', $plan['status'], 'a finished install cannot be installed again: ' . $plan['message']);

    // Running as an install is refused too, and the new step is not recorded.
    $again = g2ml_planRun($connection, $twoRoot, 'fresh', $options);
    assert_same('refused', $again['status'], $again['message']);
    assert_false(isset(g2ml_w4_ledger($connection)['migration:131_w4_later']), 'the new upgrade step was written off as baseline without running');

    // The upgrade runs it.
    $upgrade = g2ml_planRun($connection, $twoRoot, 'upgrade', $options);
    assert_same('finished', $upgrade['status'], $upgrade['message']);
    assert_same('done', g2ml_w4_ledger($connection)['migration:131_w4_later']);
    assert_same('1', g2ml_w4_rows($connection, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblW4Later'")[0][0]);
});

// Every connection the engine uses gets the session the SQL files are written for.
test('plan engine db: every connection the engine uses gets the session the SQL files are written for (S2)', function (): void
{
    global $g2mlW4;

    $root     = $g2mlW4['tmp'] . '/session';
    $manifest = g2ml_w4_writeManifest($root, array(
        g2ml_w4_smallSchema(),
        array('file' => 'procedures/sp_w4_mode.sql', 'sql' => "DELIMITER //\nDROP PROCEDURE IF EXISTS `sp_w4_mode`//\nCREATE PROCEDURE `sp_w4_mode`()\nBEGIN\n    SELECT 1 AS `one`;\nEND//\nDELIMITER ;\n", 'entry' => array('kind' => 'procedure', 'when' => 'both', 'sharedSafe' => false, 'allows' => array('replace_routine'), 'allowsBecause' => 'replace_routine: a test procedure.')),
        array('file' => 'seeds/001_w4_zone.sql', 'sql' => "INSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (1, @@session.time_zone);\nINSERT IGNORE INTO `tblW4Probe` (`id`, `label`) VALUES (2, @@session.character_set_client);\n", 'entry' => array('kind' => 'seed', 'when' => 'fresh', 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 2))), 'probeBecause' => '')),
    ));
    $options  = array('manifest' => $manifest, 'sqlRoot' => $root, 'maxSteps' => 1);
    $expected = array('ERROR_FOR_DIVISION_BY_ZERO', 'NO_ENGINE_SUBSTITUTION', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'STRICT_TRANS_TABLES'); // As web/_sql/schema/000_create_database.sql sets it.

    // Make a database for this test.
    g2ml_w4_create($g2mlW4['sess']);

    // A connection with a session nothing in the files expects.
    $odd = function () use ($g2mlW4): mysqli
    {
        $connection = g2ml_w4_connect($g2mlW4['sess']);
        mysqli_set_charset($connection, 'latin1');
        mysqli_query($connection, "SET SESSION sql_mode = '', SESSION time_zone = '+05:00', SESSION foreign_key_checks = 0");

        return $connection;
    };

    // Making a plan sets the session too.
    $connection = $odd();
    $plan       = g2ml_planBuild($connection, $root, 'fresh', $options);
    assert_same('ready', $plan['status'], $plan['message']);
    $session    = g2ml_w4_rows($connection, 'SELECT @@session.time_zone, @@session.sql_mode, @@session.character_set_client, @@session.foreign_key_checks')[0];
    $modes      = explode(',', $session[1]);
    sort($modes);
    assert_same('+00:00', $session[0], 'the plan set the time zone');
    assert_same($expected, $modes, 'the plan set the SQL mode');
    assert_same('utf8mb4', $session[2], 'the plan set the character set');
    assert_same('1', $session[3], 'the plan set foreign_key_checks');
    mysqli_close($connection);

    // One step per request, each on a NEW connection with the odd session.
    $answer = array();
    $carry  = array();

    // Run the install in steps of one, each on a new connection set up with an odd session.
    for ($call = 1; $call <= 10; $call = $call + 1)
    {
        $connection = $odd();
        $answer     = g2ml_planRun($connection, $root, 'fresh', $carry + $options);
        mysqli_close($connection);

        // Stop when the run is no longer paused.
        if ($answer['status'] !== 'paused')
        {
            break;
        }

        // Carry the run's identity into the next call.
        $carry = array('runID' => $answer['runID'], 'runToken' => $answer['runToken']);
    }

    // The install must have finished.
    assert_same('finished', $answer['status'], $answer['message']);

    // Read back what the seed and the procedure recorded.
    $check  = g2ml_w4_connect($g2mlW4['sess']);
    $labels = g2ml_w4_rows($check, 'SELECT `label` FROM `tblW4Probe` WHERE `id` IN (1, 2) ORDER BY `id`');
    assert_same('+00:00', $labels[0][0], 'the seed ran with the time zone the files expect');
    assert_same('utf8mb4', $labels[1][0], 'the seed ran with the character set the files expect');

    // The procedure must keep the SQL mode the files expect.
    $routine = g2ml_w4_rows($check, "SELECT `SQL_MODE` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = 'sp_w4_mode'");
    assert_same(1, count($routine), 'the procedure was made');
    $modes = explode(',', $routine[0][0]);
    sort($modes);
    assert_same($expected, $modes, 'the procedure keeps the SQL mode the files expect');
});

/**
 * The release used by the slow-procedure tests: the small table, then (in the
 * second release) a migration that calls a slow stored procedure, as 13 real
 * migrations call their helper procedures.
 *
 * @param  bool $withCall Include the migration that calls the procedure.
 * @return array{root: string, manifest: array<string, mixed>}
 */
function g2ml_w4_callRelease(bool $withCall): array
{
    global $g2mlW4;

    $files = array(
        g2ml_w4_smallSchema(),
        array('file' => 'migrations/139_w4_base.sql', 'sql' => "CREATE TABLE IF NOT EXISTS `tblW4Base` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n", 'entry' => array('probe' => array(array('check' => 'table', 'table' => 'tblW4Base')), 'probeBecause' => '')),
    ); // A finished install records 139 as baseline, which is how the record shows the install has ended.
    $root  = $g2mlW4['tmp'] . '/call0';

    // With a call, add a migration that calls the slow procedure.
    if ($withCall === true)
    {
        $files[] = array('file' => 'migrations/140_w4_calls.sql', 'sql' => "CALL `sp_w4_slow`();\n", 'entry' => array('rerunnable' => false, 'probe' => array(array('check' => 'rowValue', 'table' => 'tblW4Probe', 'where' => array('id' => 50))), 'probeBecause' => ''));
        $root    = $g2mlW4['tmp'] . '/call1';
    }

    return array('root' => $root, 'manifest' => g2ml_w4_writeManifest($root, $files));
}

// While a step that calls a procedure runs, the server is seen as busy, though the process list shows only the statement inside the procedure.
test('plan engine db: while a step that CALLs a procedure runs, the server is seen as busy, though the process list shows only the statement inside the procedure (S3)', function (): void
{
    global $g2mlW4, $socket, $host, $port, $user, $password;

    // Two releases: one without and one with the call.
    $zero = g2ml_w4_callRelease(false);
    $one  = g2ml_w4_callRelease(true);

    // Install the first release, then make the slow procedure.
    g2ml_w4_create($g2mlW4['call']);
    $connection = g2ml_w4_connect($g2mlW4['call']);
    $install    = g2ml_planRun($connection, $zero['root'], 'fresh', array('manifest' => $zero['manifest'], 'sqlRoot' => $zero['root']));
    assert_same('finished', $install['status'], $install['message']);
    assert_true(mysqli_query($connection, "CREATE PROCEDURE `sp_w4_slow`() BEGIN DO SLEEP(3); INSERT INTO `tblW4Probe` (`id`, `label`) VALUES (50, 'fifty'); END") === true, 'the slow procedure was made');

    // Another PHP process runs the upgrade, which spends three seconds inside the CALL.
    $settings = array('socket' => (string) $socket, 'host' => (string) $host, 'port' => (int) $port, 'database' => $g2mlW4['call'], 'user' => (string) $user, 'password' => (string) $password, 'root' => $one['root'], 'manifest' => $one['manifest']);
    $process  = proc_open(array(PHP_BINARY, dirname(__DIR__) . '/fixtures/plan_engine_step_child.php'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array('G2ML_W4_CHILD' => json_encode($settings)) + getenv());
    assert_true(is_resource($process), 'the second process started');

    $sawInner = false; // The process list showed the statement inside the procedure.
    $sawBusy  = false; // The engine saw that a step is still running.
    $until    = microtime(true) + 8.0;

    // Watch the process list for up to eight seconds until the slow statement shows.
    while (microtime(true) < $until && $sawBusy === false)
    {
        foreach (g2ml_w4_rows($connection, 'SHOW FULL PROCESSLIST') as $row)
        {
            if (isset($row[7]) && is_string($row[7]) && stripos($row[7], 'SLEEP(3)') !== false)
            {
                $sawInner = true;
            }
        }

        // When the inner statement is seen, ask the engine whether it sees a running step.
        if ($sawInner === true)
        {
            $running = g2ml_planRunningSteps($connection);
            assert_true($running['ok'], 'the engine could tell');
            $sawBusy = (isset($running['busy']) && $running['busy'] === true);
            break;
        }

        // Wait a tenth of a second before looking again.
        usleep(100000);
    }

    $printed = trim((string) stream_get_contents($pipes[1])); // Waits for the second process to finish.
    $errors  = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    // The slow statement was seen, and the engine saw a busy server while it ran, and the second process finished.
    assert_true($sawInner, 'the slow statement inside the procedure was seen running (the second process said: ' . $printed . ' ' . $errors . ')');
    assert_true($sawBusy, 'while the CALL ran, the engine did not see that a step was still running');
    assert_same('finished', $printed, $errors);

    // Once that request has ended, nothing is held any more.
    $after = g2ml_planRunningSteps($connection);
    assert_true($after['ok']);
    assert_false($after['busy'], 'the engine still thinks a step is running after the request ended');
});

// A cut-off step is waited for while another connection of the engine still works, and is never started twice.
test('plan engine db: a cut-off step is waited for while another connection of the engine still works, and never started twice (S3)', function (): void
{
    global $g2mlW4;

    // Use the release with the call, and clear what an earlier test left.
    $one        = g2ml_w4_callRelease(true);
    $connection = g2ml_w4_connect($g2mlW4['call']);
    $options    = array('manifest' => $one['manifest'], 'sqlRoot' => $one['root']);

    // Remove the row the procedure writes and the record of the step.
    mysqli_query($connection, 'DELETE FROM `tblW4Probe` WHERE `id` = 50');
    mysqli_query($connection, "DELETE FROM `tblUpgradeLedger` WHERE `stepID` = 'migration:140_w4_calls'");

    // A request that died part way through 140: its run has given the lock back, as a stopped run does.
    $lock = g2ml_runLockAcquire($connection, array('via' => 'wizard'));
    assert_true($lock['acquired'], 'the test took the lock');
    assert_true(g2ml_ledgerRecordStart($connection, 'migration:140_w4_calls', 'migration', 'migrations/140_w4_calls.sql', g2ml_ledgerChecksumFile($one['root'] . '/migrations/140_w4_calls.sql'), array('runID' => $lock['runID'], 'via' => 'wizard'), $lock['runID'], $lock['token']));
    assert_true(g2ml_runLockRelease($connection, $lock['runID'], $lock['token'], 'stopped'));

    // The server is still running its CALL on the dead request's connection, which still holds the engine's step lock.
    $busy = g2ml_w4_connect($g2mlW4['call']);
    assert_true(g2ml_planStepLockTake($busy), 'the step lock was taken as the engine takes it');
    mysqli_query($busy, '/* ' . G2ML_PLAN_MARKER . ' step=migration:140_w4_calls run=' . (int) $lock['runID'] . " */\nCALL `sp_w4_slow`()", MYSQLI_ASYNC);
    usleep(500000);

    // Planning must say to wait for the step.
    $plan = g2ml_w4_items(g2ml_planBuild($connection, $one['root'], 'upgrade', $options));
    assert_same('wait', $plan['migration:140_w4_calls']['action'], $plan['migration:140_w4_calls']['reason']);

    // Running must also wait, and leave the step alone.
    $run = g2ml_planRun($connection, $one['root'], 'upgrade', $options);
    assert_same('waiting', $run['status'], $run['message']);
    assert_same('started', g2ml_w4_ledger($connection)['migration:140_w4_calls'], 'the step is left alone');

    // End the busy query.
    mysqli_reap_async_query($busy);
    mysqli_close($busy);

    // The procedure ran once, not twice.
    assert_same('1', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` = 50')[0][0], 'the procedure ran once, not twice');

    // Once that connection has gone, 140 (not safe to run twice, its check holds) is recorded as done without running again.
    $done = g2ml_planRun($connection, $one['root'], 'upgrade', $options);
    assert_same('finished', $done['status'], $done['message']);
    assert_same('done', g2ml_w4_ledger($connection)['migration:140_w4_calls']);
    assert_same('1', g2ml_w4_rows($connection, 'SELECT COUNT(*) FROM `tblW4Probe` WHERE `id` = 50')[0][0]);
});

// An ordinary busy query of the site, on the same database user, does not hold the engine up.
test('plan engine db: an ordinary busy query of the site, on the same database user, does not hold the engine up (S3)', function (): void
{
    global $g2mlW4;

    $connection = g2ml_w4_connect($g2mlW4['call']);
    $site       = g2ml_w4_connect($g2mlW4['call']);
    mysqli_query($site, 'SELECT SLEEP(2)', MYSQLI_ASYNC); // A slow page of the live site.
    usleep(300000);

    // The engine must not take that query for a running step.
    $running = g2ml_planRunningSteps($connection);
    assert_true($running['ok']);
    assert_false($running['busy'], 'a query that is not the engine\'s is not taken for a running step');

    // End the busy query.
    mysqli_reap_async_query($site);
    mysqli_close($site);
});
