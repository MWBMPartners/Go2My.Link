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
 * Integration tests — the SQL runner on a real database (piece W1, #383)
 * ============================================================================
 *
 * What it does: makes throwaway databases with made-up names on the test
 * server and runs the project's REAL schema, stored procedure and seed files
 * through the new reader and runner (web/_functions/setup/sql_runner.php). It
 * then compares the result with:
 *
 *   - the test database itself, which the test script filled with the mysql
 *     or mariadb command-line client (the way CI has always imported): the
 *     table list, the columns, the indexes, the stored procedure names and
 *     bodies, and the setting keys must be the same;
 *   - a second throwaway database filled by the retired installer's old splitter: the
 *     number of rows in every table, the setting keys and the wording keys
 *     must be the same.
 *
 * It also checks stopping after k statements and resuming (same result as one
 * run), a failing statement (plain sentence, no value from the data, resume
 * point stays on it, "carry on" mode), the skipping of USE and CREATE
 * DATABASE, the time limit, and that no multi-statement call is used.
 *
 * Nothing in the test database itself is changed. Helper names start
 * g2ml_w1_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W1)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $database, $user,
// $password) come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// The runner under test. G2ML_W1_RUNNER_FILE names another copy of it (the
// check that this test can fail loads a deliberately broken copy this way).
$g2mlW1RunnerFile = (string) getenv('G2ML_W1_RUNNER_FILE');

// Without a named runner file, use the real one in the repository.
if ($g2mlW1RunnerFile === '')
{
    $g2mlW1RunnerFile = dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php';
}

require_once $g2mlW1RunnerFile;
// The old splitter, for the comparison only.
require_once dirname(__DIR__) . '/install_support.php';

// A random suffix and the names of the throwaway databases, the SQL folder and an administrator connection.
$g2mlW1Suffix = bin2hex(random_bytes(5));
$g2mlW1       = [
    'one'    => 'g2ml_w1_one_' . $g2mlW1Suffix,
    'old'    => 'g2ml_w1_old_' . $g2mlW1Suffix,
    'resume' => 'g2ml_w1_res_' . $g2mlW1Suffix,
    'small'  => 'g2ml_w1_sml_' . $g2mlW1Suffix,
    'sql'    => dirname(__DIR__, 2) . '/web/_sql',
    'admin'  => g2ml_test_connect($socket, $host, $port, '', $user, $password),
];

/**
 * Open a connection to one throwaway database.
 *
 * @param  string $name The database name.
 * @return mysqli
 */
function g2ml_w1_connect(string $name): mysqli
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
function g2ml_w1_create(string $name): void
{
    global $g2mlW1;

    // Drop any earlier database of this name, then make it with the project's character set and collation.
    mysqli_query($g2mlW1['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');
    $made = mysqli_query($g2mlW1['admin'], 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    // Stop when the database could not be made.
    if ($made === false)
    {
        throw new RuntimeException('Could not create the throwaway database ' . $name . ': ' . mysqli_error($g2mlW1['admin']));
    }
}

/**
 * Drop a throwaway database.
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w1_drop(string $name): void
{
    global $g2mlW1;

    // Only databases whose names start with the test prefix may be dropped.
    if (strncmp($name, 'g2ml_w1_', 8) !== 0)
    {
        return;
    }

    // Drop the database.
    mysqli_query($g2mlW1['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');
}

// Whatever happens, the throwaway databases go when the run ends.
register_shutdown_function(function () use (&$g2mlW1)
{
    foreach (['one', 'old', 'resume', 'small'] as $key)
    {
        g2ml_w1_drop($g2mlW1[$key]);
    }
});

/**
 * Every schema, procedure and seed file, in the order the installer imports
 * them, each read with the new reader. The runner takes one file's statements
 * at a time, as the wizard will.
 *
 * @return array<int, array{name: string, statements: array<int, string>}>
 */
function g2ml_w1_fileLists(): array
{
    global $g2mlW1;

    // Start the list of files.
    $lists = [];

    // For each folder, read each SQL file in name order and keep its statements.
    foreach (['schema', 'procedures', 'seeds'] as $folder)
    {
        $files = glob($g2mlW1['sql'] . '/' . $folder . '/*.sql');
        sort($files);

        // Read each file and keep its statements.
        foreach ($files as $file)
        {
            $read = g2ml_sqlReadFile($file);
            assert_true($read['ok'], basename($file) . ': ' . $read['error']);
            $lists[] = ['name' => $folder . '/' . basename($file), 'statements' => $read['statements']];
        }
    }

    return $lists;
}

/**
 * Run a function with the mysqli reporting mode set to $mode, and put back the
 * mode that was set before, whatever it was. A test must never force a mode:
 * the application's own code sets one and keeps it for the rest of the run.
 *
 * @param  int      $mode The mode to use inside.
 * @param  callable $body The code to run.
 * @return mixed    What $body returns.
 */
function g2ml_w1_inMode(int $mode, callable $body)
{
    $driver = new mysqli_driver();
    $before = $driver->report_mode;
    mysqli_report($mode);

    // Run the body under the given error-reporting mode, and always put the old mode back.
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
 * Every schema, procedure and seed statement, kept for the checks that only
 * need the count.
 *
 * @return array<int, string>
 */
function g2ml_w1_allStatements(): array
{
    $all = [];

    // Go through every statement of every file.
    foreach (g2ml_w1_fileLists() as $list)
    {
        foreach ($list['statements'] as $statement)
        {
            $all[] = $statement;
        }
    }

    return $all;
}

/**
 * Run a query and return all rows as text.
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return array<int, array<int, string>>
 */
function g2ml_w1_rows(mysqli $connection, string $sql): array
{
    $result = mysqli_query($connection, $sql);

    // Stop with the database's message when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection));
    }

    // Collect each row as a list of text values.
    $rows = [];

    // Turn each result row into a list of text values.
    while ($row = mysqli_fetch_row($result))
    {
        $line = [];

        // Read each cell as text.
        foreach ($row as $cell)
        {
            $line[] = (string) $cell;
        }

        // Add the row to the list.
        $rows[] = $line;
    }

    // Free the result.
    mysqli_free_result($result);

    return $rows;
}

/**
 * Reduce a stored routine body to its words: quoted text kept, comments and
 * white space removed. The mysql client keeps comments inside a routine body
 * and the mariadb client removes them, so bodies are compared by their words.
 *
 * @param  string $body
 * @return string
 */
function g2ml_w1_bodyWords(string $body): string
{
    $pattern = '~(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`)|(--[ \t][^\n]*|\#[^\n]*|/\*.*?\*/)~s';
    $kept    = preg_replace_callback($pattern, function (array $m): string
    {
        if (isset($m[2]) && $m[2] !== '')
        {
            return ' ';
        }

        // Keep strings and quoted names as they are.
        return $m[1];
    }, $body);

    return (string) preg_replace('/\s+/', ' ', trim((string) $kept));
}

/**
 * Describe a database: tables, columns, indexes, routines (with bodies), and
 * the keys of the settings and wording rows. Values of seeded rows are not
 * included here (row counts and keys are compared instead).
 *
 * @param  mysqli $connection
 * @param  string $name       The database name.
 * @return array<string, array<int, array<int, string>>>
 */
function g2ml_w1_fingerprint(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";

    // Start the fingerprint of the database.
    $fingerprint = [];

    // Read the tables, columns, indexes, foreign keys, routines, routine bodies, setting keys and wording keys.
    $fingerprint['tables'] = g2ml_w1_rows($connection, "SELECT `TABLE_NAME`, `TABLE_TYPE`, `ENGINE`, `TABLE_COLLATION` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`");
    $fingerprint['columns'] = g2ml_w1_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, IFNULL(`COLUMN_DEFAULT`, '<null>'), `EXTRA`, IFNULL(`COLLATION_NAME`, '') FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`");
    $fingerprint['indexes'] = g2ml_w1_rows($connection, "SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE`, `INDEX_TYPE` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`");
    $fingerprint['foreignKeys'] = g2ml_w1_rows($connection, "SELECT `CONSTRAINT_NAME`, `TABLE_NAME`, `REFERENCED_TABLE_NAME`, `UPDATE_RULE`, `DELETE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = " . $quoted . " ORDER BY `CONSTRAINT_NAME`");
    $fingerprint['routines'] = g2ml_w1_rows($connection, "SELECT `ROUTINE_NAME`, `ROUTINE_TYPE` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");
    $fingerprint['routineBodies'] = g2ml_w1_rows($connection, "SELECT `ROUTINE_NAME`, `ROUTINE_DEFINITION` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");
    $fingerprint['settingKeys'] = g2ml_w1_rows($connection, 'SELECT `settingID`, `settingScope` FROM `' . str_replace('`', '``', $name) . '`.`tblSettings` ORDER BY `settingID`, `settingScope`');
    $fingerprint['wordingKeys'] = g2ml_w1_rows($connection, 'SELECT `localeCode`, `translationKey` FROM `' . str_replace('`', '``', $name) . '`.`tblTranslations` ORDER BY `localeCode`, `translationKey`');

    // Reduce each routine body to its words, so comments and spacing do not matter.
    foreach ($fingerprint['routineBodies'] as $key => $row)
    {
        $fingerprint['routineBodies'][$key][1] = g2ml_w1_bodyWords($row[1]);
    }

    return $fingerprint;
}

/**
 * The number of rows in every base table of a database, by table name.
 *
 * @param  mysqli $connection
 * @param  string $name
 * @return array<string, string>
 */
function g2ml_w1_rowCounts(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";
    $tables = g2ml_w1_rows($connection, "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_TYPE` = 'BASE TABLE' ORDER BY `TABLE_NAME`");
    $counts = [];

    // Count the rows of each table.
    foreach ($tables as $table)
    {
        $rows = g2ml_w1_rows($connection, 'SELECT COUNT(*) FROM `' . str_replace('`', '``', $name) . '`.`' . str_replace('`', '``', $table[0]) . '`');
        $counts[$table[0]] = $rows[0][0];
    }

    return $counts;
}

/**
 * Say what is different between two fingerprints, as a short sentence.
 *
 * @param  array<string, array<int, array<int, string>>> $expected
 * @param  array<string, array<int, array<int, string>>> $actual
 * @return string "" when they are the same
 */
function g2ml_w1_difference(array $expected, array $actual): string
{
    foreach ($expected as $part => $rows)
    {
        if ($rows === $actual[$part])
        {
            continue;
        }

        // The rows missing from the actual result, and those it holds beyond the expected.
        $missing = array_map('serialize', array_udiff($rows, $actual[$part], function ($a, $b)
        {
            return strcmp(serialize($a), serialize($b));
        }));
        $extra   = array_map('serialize', array_udiff($actual[$part], $rows, function ($a, $b)
        {
            return strcmp(serialize($a), serialize($b));
        }));

        // Report the first part that differs, with a sample of each side.
        return $part . ': ' . count($rows) . ' rows expected, ' . count($actual[$part]) . ' found. Only in expected: ' . substr(implode(' | ', array_slice($missing, 0, 3)), 0, 300) . '. Only in actual: ' . substr(implode(' | ', array_slice($extra, 0, 3)), 0, 300);
    }

    return '';
}

/**
 * A hash of every row of every base table in a database, by table name. Columns
 * that hold a date and time are left out (rows made by the seeds carry the
 * time they were inserted). Each row is reduced to a hash and the hashes are
 * sorted, so the order rows were inserted in does not matter.
 *
 * @param  mysqli $connection
 * @param  string $name
 * @return array<string, string>
 */
function g2ml_w1_rowHashes(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'";
    $tables = g2ml_w1_rows($connection, "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_TYPE` = 'BASE TABLE' ORDER BY `TABLE_NAME`");
    $hashes = [];

    // Allow very long hash lists.
    mysqli_query($connection, 'SET SESSION group_concat_max_len = 1000000000');

    // Hash each table's rows.
    foreach ($tables as $table)
    {
        $columns = g2ml_w1_rows($connection, "SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_NAME` = '" . mysqli_real_escape_string($connection, $table[0]) . "' AND `DATA_TYPE` NOT IN ('timestamp', 'datetime') ORDER BY `ORDINAL_POSITION`");
        $parts   = [];

        // Turn each column into a hashable piece of text, with a marker for null.
        foreach ($columns as $column)
        {
            $parts[] = "IFNULL(HEX(`" . str_replace('`', '``', $column[0]) . "`), '<N>')";
        }

        // A table with no columns has nothing to hash.
        if (count($parts) === 0)
        {
            continue;
        }

        // Hash each row, then hash the sorted list of row hashes and record the count with it.
        $inner = 'SELECT MD5(CONCAT_WS(CHAR(31), ' . implode(', ', $parts) . ')) AS `h` FROM `' . str_replace('`', '``', $name) . '`.`' . str_replace('`', '``', $table[0]) . '`';
        $rows  = g2ml_w1_rows($connection, "SELECT COUNT(*), MD5(IFNULL(GROUP_CONCAT(`h` ORDER BY `h` SEPARATOR ''), '')) FROM (" . $inner . ") `x`");
        $hashes[$table[0]] = $rows[0][0] . ':' . $rows[0][1];
    }

    return $hashes;
}

/**
 * The database the new runner's result is compared with, row by row. If the
 * caller prepared one with the command-line client and named it in
 * G2ML_W1_REFERENCE_DB, that is used (it is the strongest comparison). Otherwise
 * it is the database the installer's old splitter fills, which gives the same
 * rows for every file in the repository today.
 *
 * @return array{name: string, label: string}
 */
function g2ml_w1_referenceName(): array
{
    global $g2mlW1;

    // Use the named reference database when one is given.
    $named = (string) getenv('G2ML_W1_REFERENCE_DB');

    // Use the named database when one is given.
    if ($named !== '')
    {
        return ['name' => $named, 'label' => 'command-line client'];
    }

    return ['name' => $g2mlW1['old'], 'label' => 'old splitter'];
}

// The real schema, procedure and seed files run through the new runner and match the command-line import.
test('sql runner db: the real schema, procedure and seed files run through the new runner and match the command-line import', function ()
{
    global $g2mlW1, $db, $database;

    // Make a throwaway database and connect to it.
    g2ml_w1_create($g2mlW1['one']);
    $connection = g2ml_w1_connect($g2mlW1['one']);

    // Count the skipped and done statements and the total.
    $skipped   = 0;
    $done      = 0;
    $statements = 0;

    // One file at a time, as the wizard will run them.
    foreach (g2ml_w1_fileLists() as $list)
    {
        $answer = g2ml_sqlRunStatements($connection, $list['statements']);
        $detail = '';

        // Look at each statement's result: note the first failure, count skipped and done ones.
        foreach ($answer['results'] as $result)
        {
            if ($result['outcome'] === 'failed')
            {
                $detail = $list['name'] . ' statement ' . $result['index'] . ' (' . $result['kind'] . ') failed: ' . $result['error'];
            }

            // Count a skipped statement.
            if ($result['outcome'] === 'skipped')
            {
                $skipped = $skipped + 1;
            }

            // Count a finished statement.
            if ($result['outcome'] === 'done')
            {
                $done = $done + 1;
            }
        }

        // The file finished, nothing remains, and the counts add up.
        assert_true($answer['finished'], $detail . ' ' . $answer['statefulReason']);
        assert_same(0, $answer['remaining']);
        assert_same(count($list['statements']), $answer['total']);
        assert_same($answer['total'], $answer['nextIndex']);
        $statements = $statements + $answer['total'];
    }

    // Some statements must have been skipped, and every statement is either skipped or done.
    assert_true($skipped > 0, 'The files hold USE or CREATE DATABASE lines that should have been skipped');
    assert_same($statements, $skipped + $done);

    // Take a fingerprint of the real database and of the new one.
    $reference = g2ml_w1_fingerprint($db, $database);
    $new       = g2ml_w1_fingerprint($connection, $g2mlW1['one']);

    // The reference database may hold test rows added by other tests in this
    // run, so for the setting and wording keys the new database's keys must
    // all be in it; everything about the structure must be the same.
    $referenceKeys = ['settingKeys' => $reference['settingKeys'], 'wordingKeys' => $reference['wordingKeys']];
    unset($reference['settingKeys'], $reference['wordingKeys']);
    $newKeys = ['settingKeys' => $new['settingKeys'], 'wordingKeys' => $new['wordingKeys']];
    unset($new['settingKeys'], $new['wordingKeys']);

    // The structure must match the command-line import.
    assert_same('', g2ml_w1_difference($reference, $new), 'The structure differs from the command-line import');

    // Keys the new runner made must all exist in the command-line import.
    foreach ($newKeys as $part => $rows)
    {
        $missing = array_udiff($rows, $referenceKeys[$part], function ($a, $b)
        {
            return strcmp(serialize($a), serialize($b));
        });
        assert_same(0, count($missing), $part . ' from the new runner that the command-line import lacks: ' . substr(serialize(array_slice($missing, 0, 3)), 0, 300));
    }

    // Sanity checks: the new database holds enough settings, wording keys, procedures and tables.
    assert_true(count($newKeys['settingKeys']) > 50, 'Too few setting keys were created');
    assert_true(count($newKeys['wordingKeys']) > 100, 'Too few wording keys were created');
    assert_true(count($new['routines']) >= 2, 'The stored procedures were not created');
    assert_true(count($new['tables']) > 30, 'Too few tables were created');
});

// The new runner gives the same rows as the installer's old splitter, table by table.
test('sql runner db: the new runner gives the same rows as the installer\'s old splitter, table by table', function ()
{
    global $g2mlW1;

    // Make a database with the old splitter and import into it.
    g2ml_w1_create($g2mlW1['old']);
    $old = g2ml_w1_connect($g2mlW1['old']);

    // Import everything with the installer's old splitter.
    $imported = g2ml_test_import($old, $g2mlW1['sql']);
    assert_true($imported['ok'], 'The old splitter failed: ' . substr(serialize($imported['log']), -400));

    // Connect to the new runner's database.
    $new = g2ml_w1_connect($g2mlW1['one']);

    // The row counts must match.
    assert_same(g2ml_w1_rowCounts($old, $g2mlW1['old']), g2ml_w1_rowCounts($new, $g2mlW1['one']), 'Row counts differ');

    // Every row, not just the count: a hash per table over every column except
    // the date-time ones. The reference is the command-line client's import
    // when the caller prepared one, else the old splitter's.
    $reference = g2ml_w1_referenceName();
    $refConnection = $old;

    // Connect to the named reference database when it is not the old splitter's one.
    if ($reference['name'] !== $g2mlW1['old'])
    {
        $refConnection = g2ml_w1_connect($reference['name']);
    }

    // Compare row hashes of the new database with the reference.
    $newHashes = g2ml_w1_rowHashes($new, $g2mlW1['one']);
    $refHashes = g2ml_w1_rowHashes($refConnection, $reference['name']);
    assert_true(count($newHashes) > 30, 'Too few tables were hashed');
    $differ = [];

    // Find the tables whose hashes differ.
    foreach ($refHashes as $table => $hash)
    {
        if (!isset($newHashes[$table]) || $newHashes[$table] !== $hash)
        {
            $differ[] = $table;
        }
    }

    // No table may differ, and the same tables must exist.
    assert_same([], $differ, 'Row hashes differ from the ' . $reference['label'] . ' import in: ' . implode(', ', $differ));
    assert_same(array_keys($refHashes), array_keys($newHashes));

    // And the old splitter agrees with the command-line one on every row.
    assert_same(g2ml_w1_rowHashes($old, $g2mlW1['old']), $newHashes, 'Row hashes differ from the old splitter');

    // Compare the structure of the old and the new database, leaving out routine bodies.
    $oldPrint = g2ml_w1_fingerprint($old, $g2mlW1['old']);
    $newPrint = g2ml_w1_fingerprint($new, $g2mlW1['one']);

    // Procedure bodies differ only by comments the old splitter left in
    // lines that did not start with a comment mark.
    unset($oldPrint['routineBodies'], $newPrint['routineBodies']);

    // The structure must match the old splitter's.
    assert_same('', g2ml_w1_difference($oldPrint, $newPrint), 'The result differs from the old splitter');
});

// Stopping after a few statements and resuming on a fresh connection gives the same result as one run.
test('sql runner db: stopping after a few statements and resuming on a fresh connection gives the same result as one run', function ()
{
    global $g2mlW1;

    // Make a throwaway database for the resumed run.
    g2ml_w1_create($g2mlW1['resume']);

    // Count the rounds and the kinds of file.
    $rounds         = 0;
    $statefulFiles  = 0;
    $statelessFiles = 0;

    // Run each file in rounds of seven statements, on a fresh connection each time.
    foreach (g2ml_w1_fileLists() as $list)
    {
        $next          = 0;
        $lastRemaining = count($list['statements']) + 1;

        while ($next < count($list['statements']))
        {
            // Each round is a new connection, as a web request would be.
            $connection = g2ml_w1_connect($g2mlW1['resume']);
            $answer     = g2ml_sqlRunStatements($connection, $list['statements'], $next, ['maxStatements' => 7]);
            mysqli_close($connection);

            // Each round must work and make progress, and the remaining count must go down.
            assert_false($answer['failed'], $list['name'] . ' failed while resuming: ' . serialize(array_slice($answer['results'], -1)));
            assert_true($answer['nextIndex'] > $next, 'No progress was made');
            assert_same(count($list['statements']) - $answer['nextIndex'], $answer['remaining']);
            assert_true($answer['remaining'] < $lastRemaining, 'The number remaining did not go down');
            assert_same($answer['nextIndex'], $answer['lastSafeIndex']);
            $lastRemaining = $answer['remaining'];
            $next          = $answer['nextIndex'];

            if ($answer['stateful'] === true)
            {
                // A stateful file is never cut: it ran whole in this one call.
                assert_true($answer['finished'], $list['name']);
                $statefulFiles = $statefulFiles + 1;
            }
            else
            {
                $statelessFiles = $statelessFiles + 1;
                $rounds         = $rounds + 1;
            }
        }
    }

    // Many cut rounds must have happened, and at least one file depended on earlier statements.
    assert_true($rounds > 10, 'Expected many cut rounds on stateless files, got ' . $rounds);
    assert_true($statefulFiles > 0, 'Expected at least one stateful file (schema 031 and 032 use a variable)');

    // Compare the resumed database with the one-run database.
    $one         = g2ml_w1_connect($g2mlW1['one']);
    $resume      = g2ml_w1_connect($g2mlW1['resume']);
    $oncePrint   = g2ml_w1_fingerprint($one, $g2mlW1['one']);
    $resumePrint = g2ml_w1_fingerprint($resume, $g2mlW1['resume']);
    assert_same('', g2ml_w1_difference($oncePrint, $resumePrint));
    assert_same(g2ml_w1_rowCounts($one, $g2mlW1['one']), g2ml_w1_rowCounts($resume, $g2mlW1['resume']));
    assert_same(g2ml_w1_rowHashes($one, $g2mlW1['one']), g2ml_w1_rowHashes($resume, $g2mlW1['resume']));
});

// A failing statement gives a plain sentence with no value, stays put and can be retried.
test('sql runner db: a failing statement gives a plain sentence with no value, stays put, and can be retried', function ()
{
    global $g2mlW1;

    // Make a throwaway database and connect to it.
    g2ml_w1_create($g2mlW1['small']);
    $connection = g2ml_w1_connect($g2mlW1['small']);

    // A table, a row, the same row again (a duplicate), and a count.
    $list = [
        'CREATE TABLE `tblW1Probe` (`probeUID` INT NOT NULL AUTO_INCREMENT, `probeEmail` VARCHAR(100) NOT NULL, PRIMARY KEY (`probeUID`), UNIQUE KEY `uqProbeEmail` (`probeEmail`)) ENGINE=InnoDB',
        "INSERT INTO `tblW1Probe` (`probeEmail`) VALUES ('invented.person@example.invalid')",
        "INSERT INTO `tblW1Probe` (`probeEmail`) VALUES ('invented.person@example.invalid')",
        'SELECT COUNT(*) FROM `tblW1Probe`',
    ];

    // Both ways the connection can be set to report a failure are handled.
    foreach ([MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $mode)
    {
        g2ml_w1_inMode(MYSQLI_REPORT_OFF, function () use ($connection)
        {
            mysqli_query($connection, 'DROP TABLE IF EXISTS `tblW1Probe`');
        });

        // Run the list; it must stop at the duplicate row.
        $first = g2ml_w1_inMode($mode, function () use ($connection, $list)
        {
            return g2ml_sqlRunStatements($connection, $list);
        });

        // The run failed, stayed on the failed statement, and gave a plain error that repeats no value or table name.
        assert_true($first['failed']);
        assert_false($first['finished']);
        assert_same(2, $first['nextIndex'], 'The resume point should stay on the failed statement');
        assert_same(2, $first['remaining'], 'The failed statement and the one after it remain');
        assert_same(3, count($first['results']));
        assert_same('failed', $first['results'][2]['outcome']);
        assert_same(2, $first['results'][2]['index']);
        assert_same(1062, $first['results'][2]['errorNumber']);
        assert_same('INSERT', $first['results'][2]['kind']);
        assert_false(str_contains($first['results'][2]['error'], 'invented.person'), 'The error sentence repeated a value');
        assert_false(str_contains($first['results'][2]['error'], 'tblW1Probe'), 'The error sentence repeated a table name');
        assert_false(str_contains(serialize($first), 'invented.person'), 'A value leaked into the answer');

        // Retrying from the same place fails the same way (the row is still there).
        $again = g2ml_sqlRunStatements($connection, $list, $first['nextIndex']);
        assert_same(2, $again['nextIndex']);

        // "Carry on" mode records the failure and runs the rest.
        $carry = g2ml_sqlRunStatements($connection, $list, 2, ['stopOnError' => false, 'seedsOnly' => true]);
        assert_true($carry['failed']);
        assert_same(4, $carry['nextIndex']);
        assert_same(0, $carry['remaining']);
        assert_same('done', $carry['results'][1]['outcome']);
    }

    // A syntax error gets the syntax sentence and no statement text.
    $syntax = g2ml_sqlRunStatements($connection, ['SELEKT secret_word FROM nowhere']);
    assert_same('failed', $syntax['results'][0]['outcome']);
    assert_same(1064, $syntax['results'][0]['errorNumber']);
    assert_false(str_contains(serialize($syntax), 'secret_word'));

    // A missing table.
    $missing = g2ml_sqlRunStatements($connection, ['SELECT * FROM `tblW1NoSuchTable`']);
    assert_same(1146, $missing['results'][0]['errorNumber']);
    assert_false(str_contains(serialize($missing), 'tblW1NoSuchTable'));
});

// USE and CREATE DATABASE are skipped by default and run only when asked.
test('sql runner db: USE and CREATE DATABASE are skipped by default and run only when asked', function ()
{
    global $g2mlW1;

    // Connect and choose a name for a database that must not appear.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $name       = 'g2ml_w1_never_' . bin2hex(random_bytes(4));

    // The two database statements are skipped, and the select runs.
    $answer = g2ml_sqlRunStatements($connection, ['CREATE DATABASE `' . $name . '`', 'USE `' . $name . '`', 'SELECT DATABASE()']);
    assert_same('skipped', $answer['results'][0]['outcome']);
    assert_same('skipped', $answer['results'][1]['outcome']);
    assert_same('done', $answer['results'][2]['outcome']);
    assert_true($answer['finished']);
    assert_same([], g2ml_w1_rows($g2mlW1['admin'], "SHOW DATABASES LIKE '" . $name . "'"), 'The skipped CREATE DATABASE was run');
    assert_same($g2mlW1['small'], g2ml_w1_rows($connection, 'SELECT DATABASE()')[0][0], 'The skipped USE was run');

    // Asked to run them, they run (on the throwaway database, which is dropped at once).
    $asked = g2ml_sqlRunStatements($connection, ['CREATE DATABASE `' . $name . '`'], 0, ['skipDatabaseSwitch' => false]);
    assert_same('done', $asked['results'][0]['outcome']);
    g2ml_w1_drop($name);
    mysqli_query($g2mlW1['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');
});

// A time limit stops a stateless list before the next statement, and a count limit counts only the statements that run.
test('sql runner db: a time limit stops a stateless list before the next statement; a count limit counts only run statements', function ()
{
    global $g2mlW1;

    // Make six table statements.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $list       = [];

    // Add six statements, each making a small table.
    for ($number = 1; $number <= 6; $number = $number + 1)
    {
        $list[] = 'CREATE TABLE IF NOT EXISTS `tblW1Slow' . $number . '` (`a` INT) ENGINE=InnoDB';
    }

    // A limit that is already passed after the first statement.
    $answer = g2ml_sqlRunStatements($connection, $list, 0, ['maxSeconds' => 0.000001]);
    assert_false($answer['failed']);
    assert_false($answer['finished']);
    assert_same(false, $answer['stateful']);
    assert_true($answer['nextIndex'] >= 1 && $answer['nextIndex'] < 6, 'Stopped at ' . $answer['nextIndex']);
    assert_same(6 - $answer['nextIndex'], $answer['remaining']);
    assert_same($answer['nextIndex'], $answer['lastSafeIndex']);

    // Finish the rest on a new connection.
    $rest = g2ml_sqlRunStatements(g2ml_w1_connect($g2mlW1['small']), $list, $answer['nextIndex']);
    assert_true($rest['finished']);

    // Skipped statements do not count towards the limit.
    $mixed = g2ml_sqlRunStatements($connection, ['USE `x`', 'USE `y`', 'SELECT 1', 'SELECT 2', 'SELECT 3'], 0, ['maxStatements' => 2]);
    assert_same(4, $mixed['nextIndex']);
    assert_same(1, $mixed['remaining']);
});

// A start position past the end, or below zero, is handled.
test('sql runner db: a start position past the end, or below zero, is handled', function ()
{
    global $g2mlW1;

    // Connect to the small database.
    $connection = g2ml_w1_connect($g2mlW1['small']);

    // A start past the end does nothing and counts as finished.
    $past = g2ml_sqlRunStatements($connection, ['SELECT 1'], 5);
    assert_same(0, $past['remaining']);
    assert_same([], $past['results']);
    assert_true($past['finished']);

    // A negative start counts from the beginning.
    $below = g2ml_sqlRunStatements($connection, ['SELECT 1'], -3);
    assert_same(1, count($below['results']));
    assert_true($below['finished']);

    // An empty list finishes at once with nothing run.
    $empty = g2ml_sqlRunStatements($connection, []);
    assert_true($empty['finished']);
    assert_same(0, $empty['total']);
});

// The runner never uses a multi-statement call.
test('sql runner db: the runner never uses a multi-statement call', function ()
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php');

    // The runner's source must not mention a multi-statement call.
    assert_false(str_contains($source, 'multi_query'), 'The runner must not call multi_query');
    assert_false(str_contains($source, 'mysqli_multi_query'));
});

// Two statements in one text are not run as one call.
test('sql runner db: a statement list with two statements in one text is not run as one call', function ()
{
    global $g2mlW1;

    // Connect to the small database.
    $connection = g2ml_w1_connect($g2mlW1['small']);

    // One element holding two statements is sent as a single query, and the
    // server refuses it: nothing is run as a second statement.
    $answer = g2ml_sqlRunStatements($connection, ['SELECT 1; SELECT 2']);
    assert_same('failed', $answer['results'][0]['outcome']);
});

// A CALL that returns two result sets finishes, in both reporting modes, and leaves the connection usable.
test('sql runner db: a CALL that returns two result sets finishes, in both reporting modes, and leaves the connection usable', function ()
{
    global $g2mlW1;

    // Make a procedure that returns two result sets.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $setup      = g2ml_sqlRunStatements($connection, [
        'DROP PROCEDURE IF EXISTS `spW1Two`',
        'CREATE PROCEDURE `spW1Two`() BEGIN SELECT 1 AS `a`; SELECT 2 AS `b`; SELECT 3 AS `c`; END',
    ]);
    assert_true($setup['finished']);

    // Run the call under each error-reporting mode.
    foreach ([MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $mode)
    {
        $saved  = null;
        $answer = g2ml_w1_inMode($mode, function () use ($connection, &$saved)
        {
            $result = g2ml_sqlRunStatements($connection, ['CALL `spW1Two`()', 'SELECT 7']);
            $saved  = (new mysqli_driver())->report_mode;

            return $result;
        });

        // The call finished with no failure, and two results are reported.
        assert_true($answer['finished'], 'The CALL did not finish: ' . serialize($answer['results']));
        assert_false($answer['failed']);
        assert_same(2, count($answer['results']));
        assert_same('CALL', $answer['results'][0]['kind']);
        assert_same(true, $answer['stateful'], 'A CALL is never cut');
        assert_same($mode, $saved, 'The reporting mode was not put back');
        assert_same('7', g2ml_w1_rows($connection, 'SELECT 7')[0][0], 'The connection is out of step after the CALL');
    }
});

// A CALL that fails after its first result set is a failure.
test('sql runner db: a CALL that fails after its first result set is a failure', function ()
{
    global $g2mlW1;

    // Make a table and a procedure that fails after its first result set.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $setup      = g2ml_sqlRunStatements($connection, [
        'DROP TABLE IF EXISTS `tblW1Late`',
        'CREATE TABLE `tblW1Late` (`a` INT NOT NULL, PRIMARY KEY (`a`)) ENGINE=InnoDB',
        'DROP PROCEDURE IF EXISTS `spW1Late`',
        'CREATE PROCEDURE `spW1Late`() BEGIN SELECT 1 AS `x`; INSERT INTO `tblW1Late` VALUES (1); INSERT INTO `tblW1Late` VALUES (1); END',
    ]);
    assert_true($setup['finished']);

    // Run the call under each error-reporting mode.
    foreach ([MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $mode)
    {
        mysqli_query($connection, 'DELETE FROM `tblW1Late`');

        // Run the call and one more statement.
        $answer = g2ml_w1_inMode($mode, function () use ($connection)
        {
            return g2ml_sqlRunStatements($connection, ['CALL `spW1Late`()', 'SELECT 1']);
        });

        // The call must be reported as failed, with the duplicate-key error number.
        assert_true($answer['failed'], 'A CALL that failed late was reported as done');
        assert_same('failed', $answer['results'][0]['outcome']);
        assert_same(1062, $answer['results'][0]['errorNumber']);
        assert_same(0, $answer['nextIndex'], 'The resume point must stay on the failed CALL');
        assert_same('7', g2ml_w1_rows($connection, 'SELECT 7')[0][0], 'The connection is out of step after the failed CALL');
    }
});

// A list with a transaction is never cut, even when a limit falls inside it.
test('sql runner db: a list with a transaction is never cut, even when a limit falls inside it', function ()
{
    global $g2mlW1;

    // Make a list that holds a transaction.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $list       = [
        'DROP TABLE IF EXISTS `tblW1Tx`',
        'CREATE TABLE `tblW1Tx` (`a` INT NOT NULL, PRIMARY KEY (`a`)) ENGINE=InnoDB',
        'INSERT INTO `tblW1Tx` VALUES (1)',
        'START TRANSACTION',
        'INSERT INTO `tblW1Tx` VALUES (10)',
        'INSERT INTO `tblW1Tx` VALUES (11)',
        'COMMIT',
        'INSERT INTO `tblW1Tx` VALUES (2)',
    ];

    // The limit of 4 would fall inside the transaction. The list is stateful, so it runs whole.
    $answer = g2ml_sqlRunStatements($connection, $list, 0, ['maxStatements' => 4, 'maxSeconds' => 0.000001]);
    assert_true($answer['finished'], serialize($answer['results']));
    assert_same(true, $answer['stateful']);
    assert_true($answer['statefulReason'] !== '');
    assert_same(8, $answer['nextIndex']);
    assert_same(8, $answer['lastSafeIndex']);

    // Everything is committed: another connection sees all of it.
    assert_same([['1'], ['2'], ['10'], ['11']], g2ml_w1_rows($g2mlW1['admin'], 'SELECT `a` FROM `' . $g2mlW1['small'] . '`.`tblW1Tx` ORDER BY `a`'));
});

// Autocommit off, a variable and a prepared statement each make a list run whole.
test('sql runner db: autocommit off, a variable, and a prepared statement all make a list run whole', function ()
{
    global $g2mlW1;

    // The three kinds of list to try.
    $lists = [
        'autocommit' => [
            'DROP TABLE IF EXISTS `tblW1Ac`',
            'CREATE TABLE `tblW1Ac` (`a` INT NOT NULL) ENGINE=InnoDB',
            'SET autocommit = 0',
            'INSERT INTO `tblW1Ac` VALUES (1)',
            'COMMIT',
            'INSERT INTO `tblW1Ac` VALUES (2)',
            'COMMIT',
            'SET autocommit = 1',
        ],
        'variable' => [
            'SET @g2ml_w1_x = 41',
            'SELECT 1',
            'SELECT @g2ml_w1_x + 1 INTO @g2ml_w1_y',
            'SELECT 2',
        ],
        'prepared' => [
            "PREPARE `stW1` FROM 'SELECT 1'",
            'SELECT 1',
            'EXECUTE `stW1`',
            'DEALLOCATE PREPARE `stW1`',
            'SELECT 2',
        ],
        'built set' => [
            "SET @g2ml_w1_q = 'SET SESSION optimizer_switch = \"index_merge=on\"'",
            'PREPARE `stW1b` FROM @g2ml_w1_q',
            'EXECUTE `stW1b`',
            'DEALLOCATE PREPARE `stW1b`',
            'SELECT 3',
        ],
    ];

    // Run each list with a limit that would otherwise cut it.
    foreach ($lists as $name => $list)
    {
        $connection = g2ml_w1_connect($g2mlW1['small']);
        $answer     = g2ml_sqlRunStatements($connection, $list, 0, ['maxStatements' => 1]);
        assert_true($answer['stateful'], $name . ' should be stateful');
        assert_true($answer['finished'], $name . ': ' . serialize($answer['results']));
        assert_same(count($list), $answer['nextIndex'], $name);
    }

    // The table holds the rows from both inserts.
    assert_same([['1'], ['2']], g2ml_w1_rows($g2mlW1['admin'], 'SELECT `a` FROM `' . $g2mlW1['small'] . '`.`tblW1Ac` ORDER BY `a`'));
});

// A stateful list longer than the hard cap is refused and nothing is run.
test('sql runner db: a stateful list longer than the hard cap is refused and nothing is run', function ()
{
    global $g2mlW1;

    // Make a list that starts a transaction and holds five inserts.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $list       = ['START TRANSACTION'];

    // Add five inserts into a table that does not exist.
    for ($number = 0; $number < 5; $number = $number + 1)
    {
        $list[] = 'INSERT INTO `tblW1NoSuchTableAtAll` VALUES (' . $number . ')';
    }

    // Close the transaction.
    $list[] = 'COMMIT';

    // Run it with a hard cap of three statements.
    $answer = g2ml_sqlRunStatements($connection, $list, 0, ['hardCap' => 3]);
    assert_true($answer['failed']);
    assert_false($answer['finished']);
    assert_same(0, $answer['nextIndex']);
    assert_same(1, count($answer['results']));
    assert_same(0, $answer['results'][0]['errorNumber'], 'Nothing may have been run (the table does not exist, so running would give 1146)');
    assert_contains('more than', $answer['results'][0]['error']);
    assert_contains('3', $answer['results'][0]['error']);
    assert_same(true, $answer['stateful']);

    // A stateless list is not held to the cap.
    $plain = ['SELECT 1', 'SELECT 2', 'SELECT 3', 'SELECT 4', 'SELECT 5'];
    $ok    = g2ml_sqlRunStatements($connection, $plain, 0, ['hardCap' => 3]);
    assert_true($ok['finished']);
});

// A stateful list that fails part-way says the only safe place to start again is the start.
test('sql runner db: a stateful list that fails part-way says the only safe place to start again is the start', function ()
{
    global $g2mlW1;

    // Make a table to insert into.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    g2ml_sqlRunStatements($connection, ['DROP TABLE IF EXISTS `tblW1Mid`', 'CREATE TABLE `tblW1Mid` (`a` INT NOT NULL) ENGINE=InnoDB']);

    // A transaction with one good insert and one failing insert.
    $list   = ['START TRANSACTION', 'INSERT INTO `tblW1Mid` VALUES (1)', 'INSERT INTO `tblW1NoSuchTableAtAll` VALUES (2)', 'COMMIT'];
    $answer = g2ml_sqlRunStatements($connection, $list);

    assert_true($answer['failed']);
    assert_same(0, $answer['nextIndex'], 'A stateful list is only ever started again from the beginning');
    assert_same(4, $answer['remaining']);
    assert_true($answer['resumeIsSafe']);
    assert_same(0, $answer['lastSafeIndex'], 'The done results after lastSafeIndex are not durable');
    assert_same(2, $answer['results'][count($answer['results']) - 1]['index'], 'The failed statement is still named');
    // The runner already ended the transaction: the insert is gone with no ROLLBACK from the test.
    assert_same('0', g2ml_w1_rows($connection, 'SELECT COUNT(*) FROM `tblW1Mid`')[0][0]);
});

/**
 * Whether a connection is inside a transaction right now. A savepoint can be
 * rolled back to only inside one (the InnoDB transaction list is cached by the
 * server for a tenth of a second, so it is not used).
 *
 * @param  mysqli $connection The connection.
 * @return bool
 */
function g2ml_w1_inTransaction(mysqli $connection): bool
{
    return g2ml_w1_inMode(MYSQLI_REPORT_OFF, function () use ($connection)
    {
        if (mysqli_query($connection, 'SAVEPOINT `g2ml_w1_probe`') === false)
        {
            return false;
        }

        // Going back to the savepoint works only inside a transaction; then end whatever the probe started.
        $inside = (mysqli_query($connection, 'ROLLBACK TO SAVEPOINT `g2ml_w1_probe`') !== false);
        mysqli_query($connection, 'ROLLBACK');

        return $inside;
    });
}

// After a failed stateful run no transaction and no named lock is left on the connection.
test('sql runner db: after a failed stateful run no transaction and no named lock is left on the connection', function ()
{
    global $g2mlW1;

    // Use two connections, one to fail and one to look.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    $other      = g2ml_w1_connect($g2mlW1['small']);
    g2ml_sqlRunStatements($connection, ['DROP TABLE IF EXISTS `tblW1Left`', 'CREATE TABLE `tblW1Left` (`a` INT NOT NULL) ENGINE=InnoDB']);

    // A transaction that takes a named lock, then fails.
    $list   = ['START TRANSACTION', 'INSERT INTO `tblW1Left` VALUES (1)', "SELECT GET_LOCK('g2ml_w1_left', 1)", 'INSERT INTO `tblW1NoSuchTableAtAll` VALUES (2)', 'COMMIT'];
    $answer = g2ml_sqlRunStatements($connection, $list);

    assert_true($answer['failed']);
    assert_same(0, $answer['nextIndex']);
    assert_false(g2ml_w1_inTransaction($connection), 'a transaction was left open');
    assert_same('0', g2ml_w1_rows($other, 'SELECT COUNT(*) FROM `tblW1Left`')[0][0], 'the insert was not rolled back');
    // The named lock is free again, so another connection can take it at once.
    assert_same('1', g2ml_w1_rows($other, "SELECT GET_LOCK('g2ml_w1_left', 0)")[0][0], 'the named lock was left held');
    mysqli_query($other, "DO RELEASE_LOCK('g2ml_w1_left')");

    // A finished stateful run is not touched: the commit stays.
    $good = g2ml_sqlRunStatements($connection, ['START TRANSACTION', 'INSERT INTO `tblW1Left` VALUES (7)', 'COMMIT']);
    assert_true($good['finished']);
    assert_same('1', g2ml_w1_rows($other, 'SELECT COUNT(*) FROM `tblW1Left`')[0][0]);
});

// A stateful list is never started half-way.
test('sql runner db: a stateful list is never started half-way', function ()
{
    global $g2mlW1;

    // Make a table to insert into.
    $connection = g2ml_w1_connect($g2mlW1['small']);
    g2ml_sqlRunStatements($connection, ['DROP TABLE IF EXISTS `tblW1Half`', 'CREATE TABLE `tblW1Half` (`a` INT NOT NULL) ENGINE=InnoDB']);
    $list = ['START TRANSACTION', 'INSERT INTO `tblW1Half` VALUES (1)', 'INSERT INTO `tblW1Half` VALUES (2)', 'COMMIT'];

    // Start the list at each position inside the transaction.
    foreach ([1, 2, 3] as $start)
    {
        $answer = g2ml_sqlRunStatements($connection, $list, $start);
        assert_true($answer['failed'], 'start ' . $start);
        assert_false($answer['finished']);
        assert_same(0, $answer['nextIndex']);
        assert_same(1, count($answer['results']));
        assert_contains('from the beginning', $answer['results'][0]['error']);
        assert_same('0', g2ml_w1_rows($connection, 'SELECT COUNT(*) FROM `tblW1Half`')[0][0], 'nothing may have run from start ' . $start);
    }

    // From the start it runs; at the end (nothing left) it is simply finished.
    $whole = g2ml_sqlRunStatements($connection, $list, 0);
    assert_true($whole['finished']);
    $after = g2ml_sqlRunStatements($connection, $list, 4);
    assert_true($after['finished']);
    assert_same('2', g2ml_w1_rows($connection, 'SELECT COUNT(*) FROM `tblW1Half`')[0][0]);
});

// A stateless list is cut and resumed on a new connection.
test('sql runner db: a stateless list is cut and resumed on a NEW connection', function ()
{
    global $g2mlW1;

    // Make a list of table statements and run the first three.
    $first = g2ml_w1_connect($g2mlW1['small']);
    $list  = [
        'DROP TABLE IF EXISTS `tblW1Cut`',
        'CREATE TABLE `tblW1Cut` (`a` INT NOT NULL, PRIMARY KEY (`a`)) ENGINE=InnoDB',
        'INSERT INTO `tblW1Cut` VALUES (1)',
        'INSERT INTO `tblW1Cut` VALUES (2)',
        "UPDATE `tblW1Cut` SET `a` = 20 WHERE `a` = 2",
        'INSERT INTO `tblW1Cut` VALUES (3)',
    ];

    // Run only three statements on the first connection.
    $one = g2ml_sqlRunStatements($first, $list, 0, ['maxStatements' => 3]);
    assert_false($one['stateful'], $one['statefulReason']);
    assert_same(3, $one['nextIndex']);
    assert_same(3, $one['lastSafeIndex']);
    assert_true($one['resumeIsSafe']);
    assert_same(3, $one['remaining']);
    mysqli_close($first);

    // Finish the list on a second connection.
    $second = g2ml_w1_connect($g2mlW1['small']);
    $two    = g2ml_sqlRunStatements($second, $list, $one['nextIndex']);
    assert_true($two['finished']);
    assert_same([['1'], ['3'], ['20']], g2ml_w1_rows($second, 'SELECT `a` FROM `tblW1Cut` ORDER BY `a`'));
});

// The file's plain session settings are set again on a new connection, and nothing else is.
test('sql runner db: the file\'s plain session settings are set again on a NEW connection, and nothing else is', function ()
{
    global $g2mlW1;

    // The test refuses queries on purpose, so it reads them as false: it takes
    // the quiet reporting mode and puts back the one it found.
    g2ml_w1_inMode(MYSQLI_REPORT_OFF, function () use ($g2mlW1)
    {
        // (a) The file turns strict mode off. A new connection starts strict, so
        // without the replay the long value below would be refused.
        $list = [
            "SET SESSION sql_mode = ''",
            'DROP TABLE IF EXISTS `tblW1Mode`',
            'CREATE TABLE `tblW1Mode` (`v` VARCHAR(2) NOT NULL) ENGINE=InnoDB',
            "INSERT INTO `tblW1Mode` VALUES ('abcdef')",
        ];

        // Run three statements on the first connection.
        $first = g2ml_w1_connect($g2mlW1['small']);
        $cut   = g2ml_sqlRunStatements($first, $list, 0, ['maxStatements' => 3]);
        assert_false($cut['stateful'], $cut['statefulReason']);
        assert_same(3, $cut['nextIndex']);
        mysqli_close($first);

        // The control: a plain new connection is strict and refuses the value.
        $control = g2ml_w1_connect($g2mlW1['small']);
        assert_false(mysqli_query($control, "INSERT INTO `tblW1Mode` VALUES ('abcdef')"), 'The fresh connection should be strict');
        mysqli_close($control);

        // Finish the list on a second connection.
        $second = g2ml_w1_connect($g2mlW1['small']);
        $rest   = g2ml_sqlRunStatements($second, $list, 3);
        assert_true($rest['finished'], serialize($rest['results']));
        assert_same(1, $rest['replayed']);
        assert_same('ab', g2ml_w1_rows($second, 'SELECT `v` FROM `tblW1Mode`')[0][0]);

        // (b) The file sets strict mode; the new connection was left lax by its
        // own setting. After the replay the long value is refused, not cut short.
        $list = [
            "SET SESSION sql_mode = 'STRICT_ALL_TABLES'",
            'DROP TABLE IF EXISTS `tblW1Mode2`',
            'CREATE TABLE `tblW1Mode2` (`v` VARCHAR(2) NOT NULL) ENGINE=InnoDB',
            "INSERT INTO `tblW1Mode2` VALUES ('abcdef')",
        ];

        // Use a connection with a different SQL mode, run three statements on it, then finish on a new one.
        $lax = g2ml_w1_connect($g2mlW1['small']);
        mysqli_query($lax, "SET SESSION sql_mode = ''");
        $cut = g2ml_sqlRunStatements($lax, $list, 0, ['maxStatements' => 3]);
        assert_same(3, $cut['nextIndex']);

        // Finish the list on a fresh connection with the same different mode.
        $fresh = g2ml_w1_connect($g2mlW1['small']);
        mysqli_query($fresh, "SET SESSION sql_mode = ''");
        $rest = g2ml_sqlRunStatements($fresh, $list, 3);
        assert_true($rest['failed']);
        assert_same(1406, $rest['results'][0]['errorNumber']);
        assert_same('0', g2ml_w1_rows($fresh, 'SELECT COUNT(*) FROM `tblW1Mode2`')[0][0], 'Nothing may have been stored');

        // (c) A SET with a function call or a variable is not replayed, and makes the list stateful.
        $list = [
            'SET NAMES utf8mb4',
            "SET sql_mode = CONCAT('', '')",
            'SET @g2ml_w1_v = 1',
            'SELECT 1',
        ];
        $third = g2ml_w1_connect($g2mlW1['small']);
        $got   = g2ml_sqlRunStatements($third, $list, 3);
        assert_true($got['stateful']);
        // A stateful list is never started half-way, so nothing is replayed and nothing runs.
        assert_true($got['failed']);
        assert_same(0, $got['replayed']);
        assert_same(0, $got['nextIndex']);
        // The replay itself (only plain settings, in order) is unit-tested with g2ml_sqlSessionReplay(); a stateless list resumed on a new connection replays its plain settings.
        $plainList = ['SET NAMES utf8mb4', "SET sql_mode = ''", 'SELECT 1', 'SELECT 2'];
        $fourth    = g2ml_w1_connect($g2mlW1['small']);
        $resumed   = g2ml_sqlRunStatements($fourth, $plainList, 2);
        assert_false($resumed['stateful'], $resumed['statefulReason']);
        assert_same(2, $resumed['replayed'], 'Both plain settings are replayed');
        assert_true($resumed['finished'], json_encode($resumed['results']));
    });
});

// An empty statement is a plain failure, and a USE inside an executable comment is skipped.
test('sql runner db: an empty statement is a plain failure, and a USE inside an executable comment is skipped', function ()
{
    global $g2mlW1;

    // Connect to the small database.
    $connection = g2ml_w1_connect($g2mlW1['small']);

    // Try an empty statement in each error-reporting mode.
    foreach ([MYSQLI_REPORT_OFF, MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT] as $mode)
    {
        $empty = g2ml_w1_inMode($mode, function () use ($connection)
        {
            return g2ml_sqlRunStatements($connection, ['SELECT 1', '', 'SELECT 2']);
        });

        assert_true($empty['failed']);
        assert_same('failed', $empty['results'][1]['outcome']);
        assert_same(1, $empty['results'][1]['index']);
        // An empty statement makes the list stateful (the runner does not know what it is), so a failure sends the caller back to the start.
        assert_same(0, $empty['nextIndex']);
        assert_true($empty['results'][1]['error'] !== '');
    }

    // Choose a database name that must not appear, and send USE statements wrapped in executable comments.
    $name   = 'g2ml_w1_never_' . bin2hex(random_bytes(4));
    $answer = g2ml_sqlRunStatements($connection, ['/*!40000 USE `' . $name . '` */', '/*M!100100 USE `' . $name . '` */', '/*!40100 CREATE DATABASE `' . $name . '` */', 'SELECT DATABASE()']);
    assert_same(['skipped', 'skipped', 'skipped', 'done'], array_column($answer['results'], 'outcome'));
    assert_same($g2mlW1['small'], g2ml_w1_rows($connection, 'SELECT DATABASE()')[0][0]);
    assert_same([], g2ml_w1_rows($g2mlW1['admin'], "SHOW DATABASES LIKE '" . $name . "'"));
});

// A connection lost mid-run says the statement may already have run, and the resume point stays on it.
test('sql runner db: a connection lost mid-run says the statement may already have run, and the resume point stays on it', function ()
{
    global $g2mlW1;

    // Connect and read this connection's number.
    $victim = g2ml_w1_connect($g2mlW1['small']);
    $id     = (int) g2ml_w1_rows($victim, 'SELECT CONNECTION_ID()')[0][0];

    // Another connection ends it, as a restart or a time-out would.
    mysqli_query($g2mlW1['admin'], 'KILL ' . $id);

    // Run two statements on the connection that was closed from outside.
    $answer = g2ml_sqlRunStatements($victim, ['SELECT 1', 'SELECT 2']);
    assert_true($answer['failed']);
    assert_same(0, $answer['nextIndex']);
    assert_true(in_array($answer['results'][0]['errorNumber'], [2006, 2013, 1317, 1927], true), 'Got error ' . $answer['results'][0]['errorNumber']);

    // When the failure is a lost connection, the message says the statement may already have run.
    if (in_array($answer['results'][0]['errorNumber'], [2006, 2013], true))
    {
        assert_contains('may already have run', $answer['results'][0]['error']);
    }
});

// Remove the throwaway databases.
test('sql runner db: remove the throwaway databases', function ()
{
    global $g2mlW1;

    // Drop each throwaway database.
    foreach (['one', 'old', 'resume', 'small'] as $key)
    {
        g2ml_w1_drop($g2mlW1[$key]);
    }

    // None of them may be left.
    $left = g2ml_w1_rows($g2mlW1['admin'], "SHOW DATABASES LIKE 'g2ml\\_w1\\_%" . $g2mlW1['one'] . "'");
    assert_same([], $left);
});
