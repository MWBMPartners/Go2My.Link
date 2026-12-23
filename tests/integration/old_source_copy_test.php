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
 * 🧪 Integration tests — the copier for the old MWlink tables (L5, D-131)
 * ============================================================================
 *
 * What it does: makes three throwaway databases with made-up names on the one
 * test server — a stand-in for the OLD database (filled from the invented
 * fixture tests/fixtures/legacy_mwlink_2026_12_08_shape.sql plus more invented
 * history rows), a stand-in for the new site's own database (it must never be
 * touched), and temporary databases to copy into. One server standing in for
 * two is enough for this work item; real two-server tests are work item L6.
 *
 * It then checks, in order: unsafe targets are refused with nothing written; a
 * full copy equals the old tables, whatever time zone the old session was set
 * to and including the old zero dates; a batch that is cut off leaves nothing
 * behind and the next request resumes to the same result; running again adds
 * nothing twice; "Bring newer records" picks up new and changed rows; rows
 * gone from the old database are counted and never removed from the copy;
 * copying the history again from the start works; a missing "changed" column
 * is handled; and emptying at Finish leaves nothing of the copy behind and
 * touches nothing that is not the copier's own.
 *
 * Every value is invented. Helper names start g2ml_ocp_ so they cannot clash
 * with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L5)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php, which includes this file at its top
// level.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source_copy.php';

// Make unique names for the made-up databases and list the settings the tests share.
$g2mlOcpSuffix = bin2hex(random_bytes(5));
$g2mlOcp       = [
    'old'      => 'g2ml_ocp_old_' . $g2mlOcpSuffix,
    'site'     => 'g2ml_ocp_site_' . $g2mlOcpSuffix,
    'tempA'    => 'g2ml_ocp_tmpa_' . $g2mlOcpSuffix,
    'tempB'    => 'g2ml_ocp_tmpb_' . $g2mlOcpSuffix,
    'foreign'  => 'g2ml_ocp_frgn_' . $g2mlOcpSuffix,
    'fixture'  => dirname(__DIR__) . '/fixtures/legacy_mwlink_2026_12_08_shape.sql',
    'socket'   => $socket,
    'host'     => $host,
    'port'     => $port,
    'user'     => $user,
    'password' => $password,
    'admin'    => null,
    'oldLink'  => null,
    'newLink'  => null,
    'allow'    => [],
];

/**
 * Open a connection to the test server (no database selected), set to UTC and
 * utf8mb4.
 *
 * @return mysqli
 */
function g2ml_ocp_connect(): mysqli
{
    global $g2mlOcp;

    // Connect to the test server.
    $connection = g2ml_test_connect($g2mlOcp['socket'], $g2mlOcp['host'], $g2mlOcp['port'], '', $g2mlOcp['user'], $g2mlOcp['password']);

    // Stop with an error when the connection could not be opened.
    if ($connection === null)
    {
        throw new RuntimeException('Could not open a connection to the test server');
    }

    // Use the site's character set and put the session on UTC.
    mysqli_set_charset($connection, 'utf8mb4');
    mysqli_query($connection, "SET SESSION time_zone = '+00:00'");

    return $connection;
}

/**
 * The test's own connection that sets things up and reads results.
 *
 * @return mysqli
 */
function g2ml_ocp_admin(): mysqli
{
    global $g2mlOcp;

    if (!($g2mlOcp['admin'] instanceof mysqli))
    {
        $g2mlOcp['admin'] = g2ml_ocp_connect();
        mysqli_query($g2mlOcp['admin'], "SET SESSION sql_mode = ''"); // The invented old tables hold zero dates, which tests may need to rebuild.
    }

    return $g2mlOcp['admin'];
}

/**
 * Run a statement on the admin connection, stopping loudly when it fails.
 *
 * @param  string $sql
 * @return void
 */
function g2ml_ocp_exec(string $sql): void
{
    $result = mysqli_query(g2ml_ocp_admin(), $sql);

    // Stop with an error, showing the start of the SQL, when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error(g2ml_ocp_admin()) . ' — SQL: ' . substr($sql, 0, 300));
    }

    // Free the result when there is one.
    if ($result instanceof mysqli_result)
    {
        mysqli_free_result($result);
    }
}

/**
 * Read rows on the admin connection.
 *
 * @param  string $sql
 * @return array<int, array<string, mixed>>
 */
function g2ml_ocp_rows(string $sql): array
{
    $result = mysqli_query(g2ml_ocp_admin(), $sql);

    // Stop with an error when the query did not give rows.
    if (!($result instanceof mysqli_result))
    {
        throw new RuntimeException('Query failed: ' . mysqli_error(g2ml_ocp_admin()) . ' — SQL: ' . substr($sql, 0, 300));
    }

    // Start an empty list of rows.
    $rows = [];

    // Read the rows one by one.
    while (true)
    {
        $row = mysqli_fetch_assoc($result);

        // Stop reading when there are no more rows.
        if (!is_array($row))
        {
            break;
        }

        // Keep the row.
        $rows[] = $row;
    }

    // Free the result.
    mysqli_free_result($result);

    return $rows;
}

/**
 * The first value of the first row, as text.
 *
 * @param  string $sql
 * @return string|null
 */
function g2ml_ocp_value(string $sql): ?string
{
    $rows = g2ml_ocp_rows($sql);

    // Give nothing when there are no rows.
    if (count($rows) === 0)
    {
        return null;
    }

    // Take the first value of the first row.
    $first = reset($rows[0]);

    // Give nothing when that value is null.
    if ($first === null)
    {
        return null;
    }

    return (string) $first;
}

/**
 * Everything the copy holds for one table, as one fingerprint, read the same
 * way on both sides (in UTC, ordered by every column).
 *
 * @param  string             $database
 * @param  string             $table
 * @param  array<int, string> $columns
 * @return string
 */
function g2ml_ocp_snapshot(string $database, string $table, array $columns): string
{
    $quoted  = [];
    $numbers = [];

    // Quote each column name and number it for the ordering.
    foreach ($columns as $index => $column)
    {
        $quoted[]  = '`' . $column . '`';
        $numbers[] = (string) ($index + 1);
    }

    // Read every row of the table, in order of its columns.
    $rows = g2ml_ocp_rows('SELECT ' . implode(', ', $quoted) . ' FROM `' . $database . '`.`' . $table . '` ORDER BY ' . implode(', ', $numbers));

    return count($rows) . ':' . md5(json_encode($rows, JSON_THROW_ON_ERROR));
}

/**
 * Do the copy's tables hold exactly what the old tables hold, for every
 * allow-listed column?
 *
 * @param  string $temp
 * @return array<string, array{0: string, 1: string}>  Tables that differ (old, copy). Empty when equal.
 */
function g2ml_ocp_differences(string $temp): array
{
    global $g2mlOcp;

    // Start with no differences.
    $differences = [];

    // Go through each allowed table.
    foreach ($g2mlOcp['allow'] as $table => $columns)
    {
        $names = [];

        // List the column names of the table.
        foreach ($columns as $column)
        {
            $names[] = (string) $column['column'];
        }

        // Take a snapshot of the table in the old database and in the copy.
        $old  = g2ml_ocp_snapshot($g2mlOcp['old'], (string) $table, $names);
        $copy = g2ml_ocp_snapshot($temp, (string) $table, $names);

        // Record the table when the two snapshots differ.
        if ($old !== $copy)
        {
            $differences[(string) $table] = [$old, $copy];
        }
    }

    return $differences;
}

/**
 * The names of the tables that differ, for a failure message.
 *
 * @param  string $temp
 * @return string
 */
function g2ml_ocp_differ_text(string $temp): string
{
    return 'differs: ' . json_encode(g2ml_ocp_differences($temp));
}

/**
 * The connection to the new server the copier is given.
 *
 * @return mysqli
 */
function g2ml_ocp_new(): mysqli
{
    global $g2mlOcp;

    // Open the new-side connection when there is none yet.
    if (!($g2mlOcp['newLink'] instanceof mysqli))
    {
        $g2mlOcp['newLink'] = g2ml_ocp_connect();
    }

    return $g2mlOcp['newLink'];
}

/**
 * The old connection the copier is given, as the library would hand it over:
 * set to read-only. Its time zone is set to something that is NOT UTC on
 * purpose, to prove the copier does not depend on it.
 *
 * @return mysqli
 */
function g2ml_ocp_old(): mysqli
{
    global $g2mlOcp;

    // Open the old-side connection when there is none yet, on another time zone and read-only.
    if (!($g2mlOcp['oldLink'] instanceof mysqli))
    {
        $connection = g2ml_ocp_connect();
        mysqli_select_db($connection, $g2mlOcp['old']);
        mysqli_query($connection, "SET SESSION time_zone = '+05:00'");
        mysqli_query($connection, 'SET SESSION TRANSACTION READ ONLY');
        $g2mlOcp['oldLink'] = $connection;
    }

    return $g2mlOcp['oldLink'];
}

/**
 * Run the copier to the end (or the first failure) with a long time budget.
 *
 * @param  string        $temp
 * @param  callable|null $hook
 * @return array<string, mixed>
 */
function g2ml_ocp_run(string $temp, ?callable $hook = null): array
{
    global $g2mlOcp;

    return g2ml_oldCopyRun(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $temp, $g2mlOcp['site'], $g2mlOcp['allow'], 120.0, $hook);
}

/**
 * Add invented history rows to the old table.
 *
 * @param  int $from  First history number.
 * @param  int $to    Last history number.
 * @return void
 */
function g2ml_ocp_add_history(int $from, int $to): void
{
    global $g2mlOcp;

    // Start an empty list of rows to add.
    $values = [];

    // Build one history row for each number in the range.
    for ($number = $from; $number <= $to; $number = $number + 1)
    {
        $values[] = "($number, 'redirect', 'OK', 'fixture-key-9999', 'fx-tool', '2023-06-01 00:00:00', 'Invented text for row $number with caf\u{e9} and emoji \u{1F600}')";
    }

    // Insert all the rows in one go.
    g2ml_ocp_exec('INSERT INTO `' . $g2mlOcp['old'] . '`.`tblActivityLog` (`logUID`, `logAction`, `logStatus`, `custAPIKey`, `toolID`, `activityStart`, `logReqData`) VALUES ' . implode(', ', $values));
}

// When the test run ends, remove the made-up databases.
register_shutdown_function(function (): void
{
    global $g2mlOcp;

    // Drop each made-up database when the admin connection is open.
    if ($g2mlOcp['admin'] instanceof mysqli)
    {
        foreach (['old', 'site', 'tempA', 'tempB', 'foreign'] as $key)
        {
            mysqli_query($g2mlOcp['admin'], 'DROP DATABASE IF EXISTS `' . $g2mlOcp[$key] . '`');
        }
    }
});

// Test: #383 L5 set-up: an old database from the fixture, a new site database, and three empty ones
test('#383 L5 set-up: an old database from the fixture, a new site database, and three empty ones', function () use (&$g2mlOcp): void
{
    foreach (['old', 'site', 'tempA', 'tempB', 'foreign'] as $key)
    {
        g2ml_ocp_exec('CREATE DATABASE `' . $g2mlOcp[$key] . '` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }

    // The fixture, run on a connection that has the old database selected.
    $loader = g2ml_ocp_connect();
    mysqli_select_db($loader, $g2mlOcp['old']);
    $sql = (string) file_get_contents($g2mlOcp['fixture']);

    // Check the fixture file is there and loads.
    assert_true($sql !== '', 'the fixture is there');
    assert_true(mysqli_multi_query($loader, $sql), 'the fixture loads: ' . mysqli_error($loader));

    // Run through every result the fixture gives, freeing each one.
    do
    {
        $result = mysqli_store_result($loader);

        // Free the result when there is one.
        if ($result instanceof mysqli_result)
        {
            mysqli_free_result($result);
        }
    }
    while (mysqli_more_results($loader) && mysqli_next_result($loader));

    // Check there was no error and close the loader.
    assert_same('', mysqli_error($loader), 'no error while loading the fixture');
    mysqli_close($loader);

    g2ml_ocp_add_history(1000, 3004); // 2005 more rows, so the history needs several batches.

    // A table in the "new site" database that the copier must never touch.
    g2ml_ocp_exec('CREATE TABLE `' . $g2mlOcp['site'] . '`.`site_data` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
    g2ml_ocp_exec('INSERT INTO `' . $g2mlOcp['site'] . '`.`site_data` (`id`) VALUES (1)');

    // The allow-list comes from the real check, run on the old database.
    $fit = g2ml_oldSourceFitRun(g2ml_ocp_old(), $g2mlOcp['old'], ['tblCustomerOrg.custNotes']);

    // Check the fit check ran and the old tables fit.
    assert_true($fit['ok'], 'the fit check ran: ' . $fit['message']);
    assert_true($fit['check']['ok'], 'the old tables fit: ' . implode(' ', $fit['check']['sentences']));

    // Keep the allow-list the check made.
    $g2mlOcp['allow'] = $fit['check']['allow_list'];

    // Check the history table is in the allow-list and has the expected row counts.
    assert_true(isset($g2mlOcp['allow']['tblActivityLog']), 'the history table is in the allow-list');
    assert_same('5', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['old'] . '`.`tblActivityLog` WHERE `logUID` < 1000'));
    assert_same('2010', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['old'] . '`.`tblActivityLog`'));
});

test('#383 L5 an unsafe target is refused and nothing is written', function () use (&$g2mlOcp): void
{
    // A database that already holds somebody else's table.
    g2ml_ocp_exec('CREATE TABLE `' . $g2mlOcp['foreign'] . '`.`somebody_elses` (`id` int) ENGINE=InnoDB');

    // Try to prepare a database that holds somebody else's table.
    $refused = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), $g2mlOcp['foreign'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check it was refused and nothing was added.
    assert_false($refused['ok'], 'refused');
    assert_same('1', g2ml_ocp_value("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['foreign'] . "'"), 'only the other table is there');

    // Check the new site database is refused as a target.
    $same = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), $g2mlOcp['site'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($same['ok'], 'the new site database is refused as a target');

    // Check a database that does not exist is refused.
    $missing = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), 'g2ml_ocp_does_not_exist_' . bin2hex(random_bytes(3)), $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($missing['ok'], 'a database that is not there is refused');

    // Check an odd name is refused.
    $odd = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), 'bad`name', $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($odd['ok'], 'an odd name is refused');

    // Check a whole run into the other database is refused and leaves it untouched.
    $run = g2ml_ocp_run($g2mlOcp['foreign']);
    assert_false($run['ok'], 'a run into a database with somebody else\'s table is refused');
    assert_same('1', g2ml_ocp_value("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['foreign'] . "'"), 'still nothing written there');
});

// Test: #383 L5 a full copy equals the old tables, with the old session in another time zone, zero dates and all
test('#383 L5 a full copy equals the old tables, with the old session in another time zone, zero dates and all', function () use (&$g2mlOcp): void
{
    $prepared = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_true($prepared['ok'], $prepared['message']);

    // Smaller batches, so the history takes several.
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['tempA'] . "`.`g2ml_copy_state` SET `batchSize` = 300 WHERE `tableName` = 'tblActivityLog'");

    // Run the whole copy into the first temporary database.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check it finished at 100 percent in several batches.
    assert_true($run['ok'], $run['message']);
    assert_true($run['done'], 'finished');
    assert_same(100, $run['percent']);
    assert_true($run['steps'] > 7, 'the history took several batches (steps: ' . $run['steps'] . ')');

    // Check the copy equals the old tables and the history count and highest numbers match.
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']), g2ml_ocp_differ_text($g2mlOcp['tempA']));
    assert_same('2010', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'));
    assert_same('3004', g2ml_ocp_value('SELECT MAX(`logUID`) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'));
    assert_same('3004', g2ml_ocp_value('SELECT `lastKey` FROM `' . $g2mlOcp['tempA'] . "`.`g2ml_copy_state` WHERE `tableName` = 'tblActivityLog'"));

    // Check the copier put the old session on UTC.
    $zoneResult = mysqli_query(g2ml_ocp_old(), 'SELECT @@session.time_zone');
    $zoneRow    = mysqli_fetch_row($zoneResult);
    assert_same('+00:00', (string) $zoneRow[0], 'the copier put the old session on UTC');

    // Check all the copied tables use InnoDB.
    $engines = g2ml_ocp_rows("SELECT DISTINCT `ENGINE` AS `engine` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['tempA'] . "'");
    assert_same(1, count($engines));
    assert_same('InnoDB', $engines[0]['engine']);

    // Check the old zero date arrived as a zero date.
    $zero = g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblCustomerOrg` WHERE `custOrgDateCreated` = 0');
    assert_same('1', $zero, 'the old zero date arrived as a zero date');

    // Nothing of the old password columns or the left-behind tables arrived.
    $tables = g2ml_ocp_rows("SELECT `TABLE_NAME` AS `t` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['tempA'] . "'");

    // Check the three tables that must never be copied are not in the copy.
    foreach ($tables as $row)
    {
        assert_false(in_array(strtolower((string) $row['t']), ['tblcustomerapis', 'tbllicenses', 'tblqrcodes'], true), 'never-copied table absent: ' . $row['t']);
    }

    // Check there are no password columns in the copy.
    $columns = g2ml_ocp_rows("SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['tempA'] . "' AND (`COLUMN_NAME` LIKE '%PassHash%' OR `COLUMN_NAME` LIKE '%Salt%' OR `COLUMN_NAME` LIKE '%Password%')");
    assert_same(0, count($columns), 'no password columns');

    // Check the new site database is untouched.
    assert_same('1', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['site'] . '`.`site_data`'), 'the new site database is untouched');
    assert_same('1', g2ml_ocp_value("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlOcp['site'] . "'"), 'and has no new table');
});

// Test: #383 L5 the new connection gets its own time zone and mode back when the copier finishes
test('#383 L5 the new connection gets its own time zone and mode back when the copier finishes', function () use (&$g2mlOcp): void
{
    $connection = g2ml_ocp_new();
    mysqli_query($connection, "SET SESSION time_zone = '+03:00'");
    mysqli_query($connection, "SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

    // Prepare the second temporary database.
    $prepared = g2ml_oldCopyPrepareTarget($connection, $g2mlOcp['tempB'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_true($prepared['ok'], $prepared['message']);

    // Run one step and check it worked.
    $step = g2ml_oldCopyStep(g2ml_ocp_old(), $connection, $g2mlOcp['old'], $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($step['ok'], $step['message']);

    // Check the new connection's time zone and mode were put back.
    $now = mysqli_fetch_row(mysqli_query($connection, 'SELECT @@session.time_zone, @@session.sql_mode'));
    assert_same('+03:00', (string) $now[0], 'time zone put back');
    assert_same('NO_ENGINE_SUBSTITUTION', (string) $now[1], 'mode put back');

    // Bring in newer rows and check the time zone is still put back.
    $bring = g2ml_oldCopyBringNewer($connection, $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($bring['ok'], $bring['message']);
    $now = mysqli_fetch_row(mysqli_query($connection, 'SELECT @@session.time_zone, @@session.sql_mode'));
    assert_same('+03:00', (string) $now[0]);

    // Run a whole copy and check the time zone and mode are put back.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($run['done'], $run['message']);
    $now = mysqli_fetch_row(mysqli_query($connection, 'SELECT @@session.time_zone, @@session.sql_mode'));
    assert_same('+03:00', (string) $now[0], 'still put back after a whole run');
    assert_same('NO_ENGINE_SUBSTITUTION', (string) $now[1]);

    // Put this connection back on UTC, as it was before this test, for the tests that follow.
    mysqli_query($connection, "SET SESSION time_zone = '+00:00'");
});

// Test: #383 L5 a batch cut off before it is saved leaves nothing behind, and the next request resumes to the same result
test('#383 L5 a batch cut off before it is saved leaves nothing behind, and the next request resumes to the same result', function () use (&$g2mlOcp): void
{
    $prepared = g2ml_oldCopyPrepareTarget(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_true($prepared['ok'], $prepared['message']);
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['tempB'] . "`.`g2ml_copy_state` SET `batchSize` = 300 WHERE `tableName` = 'tblActivityLog'");

    // Work until the history is part way through.
    $guard = 0;

    // Run steps, up to 50, copying the history in batches.
    while ($guard < 50)
    {
        $guard = $guard + 1;
        $step  = g2ml_oldCopyStep(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempB'], $g2mlOcp['allow']);
        assert_true($step['ok'], $step['message']);
        $read = g2ml_ocp_value('SELECT `rowsCopied` FROM `' . $g2mlOcp['tempB'] . "`.`g2ml_copy_state` WHERE `tableName` = 'tblActivityLog'");

        // Stop once the history has at least 600 rows copied.
        if ($step['table'] === 'tblActivityLog' && (int) $read >= 600)
        {
            break;
        }
    }

    // Note how many rows and which last key the copy holds.
    $countBefore = g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblActivityLog`');
    $keyBefore   = g2ml_ocp_value('SELECT `lastKey` FROM `' . $g2mlOcp['tempB'] . "`.`g2ml_copy_state` WHERE `tableName` = 'tblActivityLog'");

    // Check the copy is part way through.
    assert_true((int) $countBefore > 0 && (int) $countBefore < 2010, 'part way through (' . $countBefore . ' rows)');

    // "Bring newer records" is refused while the copy is part way.
    $early = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['allow']);
    assert_false($early['ok'], 'not while an earlier copy is unfinished');

    // A batch that is cut off after its rows are written but before they are saved.
    $cut = g2ml_oldCopyStep(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempB'], $g2mlOcp['allow'], function (string $table, int $written): void
    {
        throw new RuntimeException('simulated cut-off after ' . $written . ' rows of ' . $table);
    });

    // Check the cut-off step was reported as interrupted and changed nothing saved.
    assert_false($cut['ok']);
    assert_true($cut['interrupted']);
    assert_same($countBefore, g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblActivityLog`'), 'no rows of the cut-off batch were kept');
    assert_same($keyBefore, g2ml_ocp_value('SELECT `lastKey` FROM `' . $g2mlOcp['tempB'] . "`.`g2ml_copy_state` WHERE `tableName` = 'tblActivityLog'"), 'the saved place did not move');

    // The next request resumes.
    $run = g2ml_ocp_run($g2mlOcp['tempB']);
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempB']), 'the resumed copy equals the old tables');

    // Go through each allowed table.
    foreach ($g2mlOcp['allow'] as $table => $columns)
    {
        $names = [];

        // List the column names of the table.
        foreach ($columns as $column)
        {
            $names[] = (string) $column['column'];
        }

        // Check the resumed copy equals the whole copy for this table.
        assert_same(g2ml_ocp_snapshot($g2mlOcp['tempA'], (string) $table, $names), g2ml_ocp_snapshot($g2mlOcp['tempB'], (string) $table, $names), 'the same as the copy that was never cut off: ' . $table);
    }
});

test('#383 L5 a small table cut off while it is reloaded keeps its old copy whole', function () use (&$g2mlOcp): void
{
    // Bring newer is possible (the copy is finished); it marks the small tables to be reloaded.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Note how many rows the table holds before the cut-off.
    $before = g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblCustomerOrg`');

    // Run a step that is cut off by a simulated failure.
    $cut = g2ml_oldCopyStep(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempB'], $g2mlOcp['allow'], function (string $table, int $written): void
    {
        throw new RuntimeException('simulated cut-off');
    });

    // Check the step was reported as interrupted, nothing was saved and the copy still equals the old tables.
    assert_true($cut['interrupted']);
    assert_same($before, g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblCustomerOrg`'), 'the emptying was undone too, so the table is not half there');
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempB']), 'still equal to the old tables');

    // Run the copy to the end and check it equals the old tables.
    $run = g2ml_ocp_run($g2mlOcp['tempB']);
    assert_true($run['done'], $run['message']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempB']));
});

// Test: #383 L5 a fault in the copier itself stops the batch with a clear message instead of being treated as a cut-off
test('#383 L5 a fault in the copier itself stops the batch with a clear message instead of being treated as a cut-off', function () use (&$g2mlOcp): void
{
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Note how many rows the table holds.
    $before = g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblCustomerOrg`');

    // Run a step that is stopped by each kind of coding fault.
    foreach ([new InvalidArgumentException('a mistake'), new TypeError('a wrong type')] as $fault)
    {
        $stopped = g2ml_oldCopyStep(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempB'], $g2mlOcp['allow'], function (string $table, int $written) use ($fault): void
        {
            throw $fault;
        });

        // Check each fault is reported as a fault in the copier, not as a cut-off, and nothing was saved.
        assert_false($stopped['ok']);
        assert_false($stopped['interrupted'], 'not reported as a cut-off that will carry on by itself');
        assert_true(strpos($stopped['message'], 'fault in the copier') !== false, 'a clear message');
        assert_same($before, g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempB'] . '`.`tblCustomerOrg`'), 'nothing was kept');
    }

    // Run the copy to the end and check it finished.
    $run = g2ml_ocp_run($g2mlOcp['tempB']);
    assert_true($run['done'], $run['message']);
});

// Test: #383 L5 running again adds nothing twice
test('#383 L5 running again adds nothing twice', function () use (&$g2mlOcp): void
{
    $before = g2ml_ocp_snapshot($g2mlOcp['tempA'], 'tblActivityLog', ['logUID', 'logAction', 'logStatus']);

    // Run the copy again.
    $again = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check it finished with no rows added and nothing changed.
    assert_true($again['ok'], $again['message']);
    assert_true($again['done']);
    assert_same(0, $again['rows'], 'no work to do');
    assert_same(1, $again['steps']);
    assert_same($before, g2ml_ocp_snapshot($g2mlOcp['tempA'], 'tblActivityLog', ['logUID', 'logAction', 'logStatus']));

    // Bring newer records with nothing new: the same rows, none twice.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Run the copy once more and check the counts and rows are the same and it still equals the old tables.
    $second = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($second['done'], $second['message']);
    assert_same($before, g2ml_ocp_snapshot($g2mlOcp['tempA'], 'tblActivityLog', ['logUID', 'logAction', 'logStatus']));
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']));
    assert_same('2010', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'));

    // Running the same ready-state twice (the same pass resumed) is also harmless.
    $third = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_same(0, $third['rows']);
});

// Test: #383 L5 "Bring newer records" adds new history rows and copies again the rows the old service changed
test('#383 L5 "Bring newer records" adds new history rows and copies again the rows the old service changed', function () use (&$g2mlOcp): void
{
    g2ml_ocp_add_history(5001, 5003);
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['old'] . "`.`tblActivityLog` SET `logAction` = 'changed-later' WHERE `logUID` = 3");
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['old'] . "`.`tblCategories` SET `categoryName` = 'Changed Name' WHERE `categoryID` = 'fx-news'");

    // Compare the old tables with the copy.
    $compare = g2ml_oldCopyCompare(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempA'], $g2mlOcp['allow']);

    // Check the comparison counts three newer history rows and gives a valid old-server time.
    assert_true($compare['ok'], $compare['message']);
    assert_same(3, $compare['newer_than_copy'], 'three old history rows are newer than the copy');
    assert_same(3, $compare['tables']['tblActivityLog']['not_yet_copied']);
    assert_same(0, $compare['tables']['tblActivityLog']['gone_from_old']);
    assert_true(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $compare['old_time']) === 1, 'the old server time is given');

    // Check the copy is now behind and still holds the earlier value.
    assert_true(count(g2ml_ocp_differences($g2mlOcp['tempA'])) > 0, 'the copy is now behind');
    assert_same('redirect', g2ml_ocp_value('SELECT `logAction` FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 3'));

    // Bring the newer rows in.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Run the copy.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check the copy is up to date and holds the changed values and the new rows.
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']), 'the copy is up to date again');
    assert_same('changed-later', g2ml_ocp_value('SELECT `logAction` FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 3'), 'the changed row was copied again');
    assert_same('Changed Name', g2ml_ocp_value('SELECT `categoryName` FROM `' . $g2mlOcp['tempA'] . "`.`tblCategories` WHERE `categoryID` = 'fx-news'"), 'the small table was reloaded');
    assert_same('2013', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'), 'new rows arrived once each');

    // Compare again and check nothing is newer.
    $after = g2ml_oldCopyCompare(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_same(0, $after['newer_than_copy']);
});

// Test: #383 L5 rows gone from the old database are counted and never removed from the copy
test('#383 L5 rows gone from the old database are counted and never removed from the copy', function () use (&$g2mlOcp): void
{
    g2ml_ocp_exec('DELETE FROM `' . $g2mlOcp['old'] . '`.`tblActivityLog` WHERE `logUID` = 5003');

    // Compare the old tables with the copy.
    $compare = g2ml_oldCopyCompare(g2ml_ocp_old(), g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['tempA'], $g2mlOcp['allow']);

    // Check one history row is counted as gone from the old tables and still in the copy.
    assert_true($compare['ok'], $compare['message']);
    assert_same(1, $compare['tables']['tblActivityLog']['gone_from_old']);
    assert_same(2013, $compare['tables']['tblActivityLog']['copy_rows']);

    // Bring newer rows in and run the copy.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);
    $run = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($run['done'], $run['message']);

    // Check the vanished row was not removed from the copy.
    assert_same('2013', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'), 'the row that vanished is still in the copy');
    assert_same('1', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 5003'));
});

// Test: #383 L5 copying the history again from the start gives exactly the old rows
test('#383 L5 copying the history again from the start gives exactly the old rows', function () use (&$g2mlOcp): void
{
    $restart = g2ml_oldCopyRestartHistory(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_true($restart['ok'], $restart['message']);
    assert_same('0', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'), 'emptied');

    // Copy the history again from the start and check the copy equals the old tables.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($run['done'], $run['message']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']), 'equal to the old tables again (the vanished row is gone from the copy because the owner asked for a fresh copy)');
});

// Test: #383 L5 the changed-rows pass steps through the history numbers range by range and finds changed rows far apart
test('#383 L5 the changed-rows pass steps through the history numbers range by range and finds changed rows far apart', function () use (&$g2mlOcp): void
{
    g2ml_ocp_add_history(150000, 150000);
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['old'] . "`.`tblActivityLog` SET `logAction` = 'far-changed' WHERE `logUID` IN (1000, 150000)");

    // Bring the newer rows in.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Run the copy.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check the far-apart changed rows were found and the copy equals the old tables.
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    assert_same('far-changed', g2ml_ocp_value('SELECT `logAction` FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 1000'));
    assert_same('far-changed', g2ml_ocp_value('SELECT `logAction` FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 150000'));
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']));

    // Changed rows in a later pass, below the highest copied number, are found in their own range.
    g2ml_ocp_exec('UPDATE `' . $g2mlOcp['old'] . "`.`tblActivityLog` SET `logAction` = 'changed-again' WHERE `logUID` = 2000");
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);
    $run = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($run['done'], $run['message']);
    assert_same('changed-again', g2ml_ocp_value('SELECT `logAction` FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` WHERE `logUID` = 2000'));
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']));
});

// Test: #383 L5 the history is not copied when its number column is not unique on the old side, and carries on once it is
test('#383 L5 the history is not copied when its number column is not unique on the old side, and carries on once it is', function () use (&$g2mlOcp): void
{
    $old = '`' . $g2mlOcp['old'] . '`.`tblActivityLog`';

    // Make the number column non-unique on the old side and add history rows.
    g2ml_ocp_exec('ALTER TABLE ' . $old . ' DROP INDEX `activityUID`, ADD INDEX `plainNumber` (`logUID`)');
    g2ml_ocp_add_history(7001, 7001);

    // Bring the newer rows in.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Note the row count and run the copy.
    $before = g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`');
    $run    = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check the copy is refused in plain words and nothing was added.
    assert_false($run['ok'], 'refused');
    assert_true(strpos($run['message'], 'not unique') !== false, 'in plain words: ' . $run['message']);
    assert_same($before, g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['tempA'] . '`.`tblActivityLog`'), 'no history row was copied');

    // Make the number column unique again.
    g2ml_ocp_exec('ALTER TABLE ' . $old . ' DROP INDEX `plainNumber`, ADD UNIQUE KEY `activityUID` (`logUID`)');

    // Run the copy and check it finishes and equals the old tables.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']));
});

// Test: #383 L5 when the old history has no "changed" column, the changed-rows pass ends with a plain note and the copy finishes
test('#383 L5 when the old history has no "changed" column, the changed-rows pass ends with a plain note and the copy finishes', function () use (&$g2mlOcp): void
{
    g2ml_ocp_exec('ALTER TABLE `' . $g2mlOcp['old'] . '`.`tblActivityLog` DROP COLUMN `requestLastUpdate`');

    // L2 of the live-import plan put requestLastUpdate on the list the move reads, so the old-database check
    // (L4) now refuses an old database without it before any copying starts. This test is about the copier
    // alone, so it takes that one column off its own list, for this test and the ones after it (the old
    // table no longer has the column).
    $reduced = [];

    // Take the allow-list without the changed column.
    foreach ($g2mlOcp['allow']['tblActivityLog'] as $column)
    {
        if ((string) $column['column'] !== 'requestLastUpdate')
        {
            $reduced[] = $column;
        }
    }

    // Use that allow-list, drop the column from the copy and add history rows.
    $g2mlOcp['allow']['tblActivityLog'] = $reduced;
    g2ml_ocp_exec('ALTER TABLE `' . $g2mlOcp['tempA'] . '`.`tblActivityLog` DROP COLUMN `requestLastUpdate`');
    g2ml_ocp_add_history(160001, 160002);

    // Bring the newer rows in.
    $ready = g2ml_oldCopyBringNewer(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['allow']);
    assert_true($ready['ok'], $ready['message']);

    // Run the copy.
    $run = g2ml_ocp_run($g2mlOcp['tempA']);

    // Check the copy finished and the new rows still arrived.
    assert_true($run['ok'], $run['message']);
    assert_true($run['done']);
    assert_same([], g2ml_ocp_differences($g2mlOcp['tempA']), 'new rows still arrived ' . json_encode(g2ml_ocp_differences($g2mlOcp['tempA'])));

    // Check the progress note tells the owner the history will be copied again from the start.
    $note = g2ml_ocp_value('SELECT `note` FROM `' . $g2mlOcp['tempA'] . "`.`g2ml_copy_state` WHERE `tableName` = 'tblActivityLog'");
    assert_true($note !== null && strpos($note, 'again from the start') !== false, 'the note tells the owner what to do');
});

// Test: #383 L5 emptying refuses, and drops nothing, when pointed at the old database, the new site database or a database with other tables
test('#383 L5 emptying refuses, and drops nothing, when pointed at the old database, the new site database or a database with other tables', function () use (&$g2mlOcp): void
{
    $countTables = function (string $database): string
    {
        return (string) g2ml_ocp_value('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = \'' . $database . '\'');
    };

    // The old database itself: the allow-listed table names are all there, but it is not a copier database.
    $oldBefore = $countTables($g2mlOcp['old']);
    $pointed   = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['old'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check emptying is refused for the old database, drops nothing and leaves the old tables whole.
    assert_false($pointed['ok'], 'refused for the old database');
    assert_same([], $pointed['dropped']);
    assert_same($oldBefore, $countTables($g2mlOcp['old']), 'no old table was dropped');
    assert_true((int) $oldBefore >= 7, 'the old database really holds its tables');

    // The same, with the old name spelled in other capitals.
    $capitals = g2ml_oldCopyEmpty(g2ml_ocp_new(), strtoupper($g2mlOcp['old']), $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($capitals['ok'], 'capitals do not get round it');
    assert_same($oldBefore, $countTables($g2mlOcp['old']));

    // A staging-style database: a progress table and a lookalike table, plus a table that is somebody else's.
    g2ml_ocp_exec('CREATE TABLE `' . $g2mlOcp['foreign'] . '`.`g2ml_copy_state` (`tableName` varchar(64) NOT NULL, PRIMARY KEY (`tableName`)) ENGINE=InnoDB');
    g2ml_ocp_exec('CREATE TABLE `' . $g2mlOcp['foreign'] . '`.`tblSettings` (`id` int) ENGINE=InnoDB');
    $foreignBefore = $countTables($g2mlOcp['foreign']);
    $staging       = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['foreign'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check emptying is refused for a database holding somebody else's table, names that table and drops nothing.
    assert_false($staging['ok'], 'refused for a database holding somebody else\'s table');
    assert_true(strpos($staging['message'], 'somebody_elses') !== false, 'the other table is named');
    assert_same($foreignBefore, $countTables($g2mlOcp['foreign']), 'nothing was dropped there');

    // A database with a copy-shaped table but no row for it in the progress table.
    g2ml_ocp_exec('DROP TABLE `' . $g2mlOcp['foreign'] . '`.`somebody_elses`');
    $noRow = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['foreign'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check emptying is refused when a copied table has no row in the progress table.
    assert_false($noRow['ok'], 'refused when a copied table has no row in the progress table');
    assert_same('2', $countTables($g2mlOcp['foreign']), 'both tables are still there');

    // The new site database.
    $site = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['site'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($site['ok']);
    assert_same('1', g2ml_ocp_value('SELECT COUNT(*) FROM `' . $g2mlOcp['site'] . '`.`site_data`'), 'the new site database is untouched');
    assert_same('1', $countTables($g2mlOcp['site']));

    // A bad or empty protected name is refused too.
    $noName = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['tempB'], '', $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_false($noName['ok']);

    // Restarting the history is refused in the same places.
    foreach (['old' => $g2mlOcp['old'], 'site' => $g2mlOcp['site'], 'foreign' => $g2mlOcp['foreign']] as $label => $database)
    {
        $restart = g2ml_oldCopyRestartHistory(g2ml_ocp_new(), $database, $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
        assert_false($restart['ok'], 'restart refused for the ' . $label . ' database');
    }

    // Check the old database is still whole.
    assert_same($oldBefore, $countTables($g2mlOcp['old']), 'the old database is still whole');
});

// Test: #383 L5 emptying at Finish removes the copy's own tables, repeatably, and refuses a database that holds anything else
test('#383 L5 emptying at Finish removes the copy\'s own tables, repeatably, and refuses a database that holds anything else', function () use (&$g2mlOcp): void
{
    $countTables = function (string $database): string
    {
        return (string) g2ml_ocp_value('SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = \'' . $database . '\'');
    };

    // A proper copier database: everything of the copy goes.
    assert_true((int) $countTables($g2mlOcp['tempB']) >= 8, 'the copy is there to begin with');
    $emptied = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check the copy's tables and the progress table were dropped, the progress table last, and nothing is left.
    assert_true($emptied['ok'], $emptied['message']);
    assert_true(count($emptied['dropped']) >= 8, 'the copied tables and the progress table were dropped');
    assert_same(G2ML_OLD_COPY_STATE_TABLE, end($emptied['dropped']), 'the progress table goes last');
    assert_same('0', $countTables($g2mlOcp['tempB']), 'nothing of the copy is left');

    // Emptying again is harmless.
    $again = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['tempB'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);
    assert_true($again['ok'], $again['message']);
    assert_same([], $again['dropped']);

    // A table the copier did not make: the whole database is left alone and the table is named.
    g2ml_ocp_exec('CREATE TABLE `' . $g2mlOcp['tempA'] . '`.`keep_me` (`id` int) ENGINE=InnoDB');
    $before  = $countTables($g2mlOcp['tempA']);
    $partial = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check a database holding another table is left alone and the table is named.
    assert_false($partial['ok']);
    assert_true(strpos($partial['message'], 'keep_me') !== false, 'the other table is named');
    assert_same($before, $countTables($g2mlOcp['tempA']), 'nothing was dropped');

    // With the other table gone, it empties fully.
    g2ml_ocp_exec('DROP TABLE `' . $g2mlOcp['tempA'] . '`.`keep_me`');
    $last = g2ml_oldCopyEmpty(g2ml_ocp_new(), $g2mlOcp['tempA'], $g2mlOcp['site'], $g2mlOcp['old'], $g2mlOcp['allow']);

    // Check the database is emptied fully once the other table is gone.
    assert_true($last['ok'], $last['message']);
    assert_same('0', $countTables($g2mlOcp['tempA']));
});

// Test: #383 L5 clean-up: every made-up database is removed
test('#383 L5 clean-up: every made-up database is removed', function () use (&$g2mlOcp): void
{
    foreach (['old', 'site', 'tempA', 'tempB', 'foreign'] as $key)
    {
        g2ml_ocp_exec('DROP DATABASE IF EXISTS `' . $g2mlOcp[$key] . '`');
    }

    // Check none of the made-up databases is left.
    assert_same('0', g2ml_ocp_value("SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` IN ('" . $g2mlOcp['old'] . "', '" . $g2mlOcp['site'] . "', '" . $g2mlOcp['tempA'] . "', '" . $g2mlOcp['tempB'] . "', '" . $g2mlOcp['foreign'] . "')"));
});
